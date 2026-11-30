<?php

namespace App\Services;

use App\Models\LandlordSetting;
use App\Models\MpesaTransaction;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * M-Pesa (Safaricom Daraja) STK-push collection for rent, with one
 * supported destination per landlord:
 *
 * - "direct": the landlord has registered their own shortcode + Daraja
 *   passkey (see LandlordSetting payout_shortcode/payout_shortcode_type/
 *   mpesa_passkey) — rent settles straight into their account, Kats never
 *   touches it, nothing to disburse.
 * - "manual": the landlord collects rent outside the platform and records
 *   it (or a tenant reports it for confirmation) — no M-Pesa destination
 *   at all, by design.
 *
 * "platform" (Kats' own paybill, holding rent for later disbursement — see
 * DisbursementService) is a DISCONTINUED business model, kept here only as
 * a legacy value a landlord's stored `collection_method` can still contain
 * from before this change. It is no longer selectable (see
 * Settings\Index::saveCollectionMethod()) and no longer yields a working
 * M-Pesa destination (see collectionModeFor() below) — Kats no longer
 * collects, holds or disburses rent on any landlord's behalf. Historical
 * 'platform'-mode Payment/MpesaTransaction rows and any still-undisbursed
 * balance are preserved and remain visible/resolvable through
 * DisbursementService and the admin Disbursements screen; only the ability
 * to collect *new* rent this way is removed.
 *
 * The Consumer Key/Secret identifying the calling Daraja *app* are always
 * Kats' own shared ones — only the receiving shortcode (and its passkey,
 * which Safaricom ties to that one shortcode) ever needs to be the
 * landlord's. The same shared platform credentials also back
 * initiatePlatformStkPush() below, used for Kats' own SMS wallet top-ups —
 * that use is unrelated to rent collection and is unaffected by this.
 */
class PaymentGatewayService
{
    public function isDirectlyConfigured(int $landlordId): bool
    {
        return (bool) LandlordSetting::get($landlordId, 'payout_shortcode')
            && (bool) LandlordSetting::getEncrypted($landlordId, 'mpesa_passkey');
    }

    public function isPlatformConfigured(): bool
    {
        return (bool) $this->platformSetting('consumer_key')
            && (bool) $this->platformEncryptedSetting('consumer_secret')
            && (bool) $this->platformSetting('shortcode')
            && (bool) $this->platformEncryptedSetting('passkey');
    }

    /**
     * How this landlord has chosen to collect rent — 'manual' (the default
     * for every new landlord until they explicitly confirm otherwise) or
     * 'direct' (their own shortcode). This is a deliberate choice, tracked
     * separately from whether direct-collection credentials happen to be
     * filled in — see isCollectionMethodConfirmed()/collectionModeFor().
     *
     * May still return the legacy 'platform' value for a landlord who
     * chose it before that method was discontinued — never silently
     * rewritten here; see this class's own docblock and the Settings page,
     * which prompts them to choose a supported method instead.
     */
    public function collectionMethod(int $landlordId): string
    {
        return (string) LandlordSetting::get($landlordId, 'collection_method', 'manual');
    }

    /**
     * Whether this landlord has gone through — or been grandfathered past,
     * see the collection-method backfill migration — the mandatory
     * payment-method onboarding step. False blocks payment-dependent
     * navigation (see EnsureCollectionMethodConfirmed) and the dashboard
     * onboarding banner.
     */
    public function isCollectionMethodConfirmed(int $landlordId): bool
    {
        return (bool) LandlordSetting::get($landlordId, 'collection_method_confirmed_at');
    }

    public function confirmCollectionMethod(int $landlordId, string $method): void
    {
        LandlordSetting::set($landlordId, 'collection_method', $method);
        LandlordSetting::set($landlordId, 'collection_method_confirmed_at', now()->toDateTimeString());
    }

    /**
     * Direct collection can't be proven correct the moment credentials are
     * saved — Safaricom has no "verify this passkey" endpoint independent
     * of an actual STK push settling. So this starts 'pending_validation'
     * whenever credentials are (re)saved, flips to 'active' the first time
     * a real direct-mode payment actually settles (see
     * MpesaCallbackController::recordSuccessfulPayment()), and flips to
     * 'error' the moment Safaricom itself rejects a push request at the
     * API level (see initiateStkPush() below) — never on a tenant simply
     * cancelling or mistyping their PIN, which is a callback-level outcome,
     * not a credentials problem.
     */
    public function directCollectionStatus(int $landlordId): string
    {
        return (string) LandlordSetting::get($landlordId, 'direct_collection_status', 'pending_validation');
    }

    public function markDirectCollectionPendingValidation(int $landlordId): void
    {
        LandlordSetting::set($landlordId, 'direct_collection_status', 'pending_validation');
    }

    public function markDirectCollectionActive(int $landlordId): void
    {
        if ($this->directCollectionStatus($landlordId) !== 'active') {
            LandlordSetting::set($landlordId, 'direct_collection_status', 'active');
        }
    }

    public function markDirectCollectionError(int $landlordId): void
    {
        LandlordSetting::set($landlordId, 'direct_collection_status', 'error');
    }

    /**
     * Kats' own paybill credentials — editable live from Admin \> Settings
     * \> Payments (see Admin\Settings\Index), stored in the global Setting
     * store so an admin can change them without touching .env or
     * restarting anything. Falls back to config('services.mpesa.*') (i.e.
     * the .env values) until an admin actually sets one via that panel,
     * so a fresh install keeps working exactly as before.
     */
    private function platformSetting(string $key): mixed
    {
        return Setting::get("mpesa_{$key}", config("services.mpesa.{$key}"));
    }

    private function platformEncryptedSetting(string $key): mixed
    {
        return Setting::getEncrypted("mpesa_{$key}", config("services.mpesa.{$key}"));
    }

    /**
     * Which shortcode a push for this landlord will actually settle into,
     * or null when no M-Pesa option is available at all — the landlord has
     * chosen manual tracking (no gateway involved by design), chosen direct
     * collection but a prior push already proved the credentials don't work
     * (status 'error'; a tenant's STK push must not keep hitting a
     * shortcode already known to reject it), or is still sitting on the
     * discontinued 'platform' value (see this class's docblock) — which
     * never yields a destination here, regardless of when it was chosen.
     * Kats no longer collects new rent on any landlord's behalf.
     */
    public function collectionModeFor(int $landlordId): ?string
    {
        return match ($this->collectionMethod($landlordId)) {
            'direct' => ($this->directCollectionStatus($landlordId) === 'error' || ! $this->isDirectlyConfigured($landlordId))
                ? null
                : 'direct',
            default => null,
        };
    }

    /**
     * The secret path segment callbackUrl() embeds when initiating a push —
     * MpesaCallbackController checks every inbound callback against this
     * same value, so a secret saved live via Admin > Settings > Payments is
     * honored on both ends without needing to also be set in .env.
     */
    public function callbackSecret(): ?string
    {
        return $this->platformEncryptedSetting('callback_secret');
    }

    /**
     * The platform's own M-Pesa credentials (not any one landlord's) are
     * missing — every tenant not covered by their landlord's own direct
     * setup can't pay at all, and nothing ever told an admin that before.
     * Debounced to once a day via cache rather than a DB query, since this
     * runs on every failed STK push attempt while it stays broken.
     */
    private function alertAdminsOfMisconfiguration(): void
    {
        if (Cache::has('mpesa_platform_misconfigured_alert_sent')) {
            return;
        }

        Cache::put('mpesa_platform_misconfigured_alert_sent', true, now()->addDay());

        foreach (User::role('admin')->get() as $admin) {
            app(NotificationService::class)->notify(
                $admin,
                'mpesa_gateway_misconfigured',
                'M-Pesa Platform Payments Are Not Configured',
                'A tenant just tried to pay via M-Pesa, but the platform\'s own M-Pesa credentials are not configured (MPESA_CONSUMER_KEY/SECRET/SHORTCODE/PASSKEY). Every tenant whose landlord hasn\'t set up direct collection cannot pay via M-Pesa until this is fixed.',
                ['in_app', 'email'],
            );
        }
    }

    private function baseUrl(): string
    {
        return $this->platformSetting('env') === 'production'
            ? 'https://api.safaricom.co.ke'
            : 'https://sandbox.safaricom.co.ke';
    }

    /**
     * The secret callback token (see MpesaCallbackController) is appended
     * here, automatically, rather than asking every admin to remember to
     * include it in MPESA_CALLBACK_URL by hand. The Payments settings page
     * shows the composed URL purely as a reference (what Safaricom will
     * actually be sent) — if an admin pastes that reference back into the
     * base Callback URL field by mistake, the secret would otherwise get
     * appended twice, producing a URL with no matching route
     * (/mpesa/callback/{secret}/{secret} — a real incident, see
     * project_sms_wallet_and_at_sandbox memory). Stripped defensively here
     * so a bad save degrades to "still points at the right endpoint"
     * rather than silently breaking every callback.
     */
    private function callbackUrl(): string
    {
        $base = $this->platformSetting('callback_url');

        if (! $base) {
            throw new RuntimeException('The M-Pesa callback URL is not configured — Safaricom needs a public HTTPS URL to send the payment result to. Set it under Admin › Settings › Payments.');
        }

        $secret = $this->platformEncryptedSetting('callback_secret');

        if (! $secret) {
            throw new RuntimeException('The M-Pesa callback secret is not configured — the callback endpoint cannot be secured without it. Set it under Admin › Settings › Payments.');
        }

        $base = rtrim((string) $base, '/');

        if (str_ends_with($base, '/'.$secret)) {
            $base = substr($base, 0, -strlen('/'.$secret));
        }

        return $base.'/'.$secret;
    }

    private function accessToken(): string
    {
        $key = (string) $this->platformSetting('consumer_key');
        $secret = (string) $this->platformEncryptedSetting('consumer_secret');

        if (! $key || ! $secret) {
            throw new RuntimeException('M-Pesa API credentials are not configured.');
        }

        return Cache::remember('mpesa_access_token:'.md5($key), 55 * 60, function () use ($key, $secret) {
            $response = Http::withBasicAuth($key, $secret)
                ->get($this->baseUrl().'/oauth/v1/generate', ['grant_type' => 'client_credentials']);

            if (! $response->successful()) {
                // Truncated — an OAuth failure response can itself carry a
                // partial token/credential echo, and this log has no
                // rotation/retention policy of its own to bound how long it
                // persists.
                Log::warning('M-Pesa OAuth token request failed', ['status' => $response->status(), 'body' => substr($response->body(), 0, 500)]);

                throw new RuntimeException('Could not authenticate with M-Pesa. Please try again shortly.');
            }

            return $response->json('access_token');
        });
    }

    /**
     * Used by the admin Payments settings panel's "Test Connection" button
     * — fetches a fresh OAuth token (bypassing the cached one) so a
     * just-saved credential is validated immediately against Safaricom
     * rather than only discovered broken the next time a tenant pays.
     *
     * @throws RuntimeException when nothing is configured yet, or Safaricom rejects the credentials.
     */
    public function testPlatformConnection(): void
    {
        $key = (string) $this->platformSetting('consumer_key');
        $secret = (string) $this->platformEncryptedSetting('consumer_secret');

        if (! $key || ! $secret) {
            throw new RuntimeException('Enter a Consumer Key and Consumer Secret first.');
        }

        Cache::forget('mpesa_access_token:'.md5($key));

        $response = Http::withBasicAuth($key, $secret)
            ->get($this->baseUrl().'/oauth/v1/generate', ['grant_type' => 'client_credentials']);

        if (! $response->successful()) {
            throw new RuntimeException($response->json('errorMessage') ?? 'Safaricom rejected these credentials.');
        }
    }

    /**
     * @param  int  $landlordId  Whose rent this is — decides which shortcode actually receives it.
     * @param  string  $phone  MSISDN to prompt, any common Kenyan format.
     * @return array{MerchantRequestID:string,CheckoutRequestID:string,ResponseCode:string,ResponseDescription:string,CustomerMessage:string}
     *
     * @throws RuntimeException when neither the landlord's own shortcode nor Kats' platform one is configured.
     */
    public function initiateStkPush(int $landlordId, string $phone, float $amount, string $accountReference, string $description): array
    {
        // Phase 4 (account lifecycle): a suspended landlord's rent
        // collection through Kats is disabled — checked here, the one
        // place every tenant-initiated STK push actually starts, rather
        // than in each calling Livewire component.
        if (User::find($landlordId)?->status === 'suspended') {
            throw new RuntimeException("Online payment is unavailable right now because your landlord's account is suspended. Please contact your landlord directly about paying rent.");
        }

        $direct = $this->isDirectlyConfigured($landlordId);

        if (! $direct && ! $this->isPlatformConfigured()) {
            $this->alertAdminsOfMisconfiguration();

            throw new RuntimeException('M-Pesa is not configured yet. Please try again later or pay another way.');
        }

        $shortcode = $direct
            ? (string) LandlordSetting::get($landlordId, 'payout_shortcode')
            : (string) $this->platformSetting('shortcode');
        $passkey = $direct
            ? (string) LandlordSetting::getEncrypted($landlordId, 'mpesa_passkey')
            : (string) $this->platformEncryptedSetting('passkey');

        try {
            return $this->performStkPush($shortcode, $passkey, $phone, $amount, $accountReference, $description);
        } catch (RuntimeException $e) {
            // Safaricom rejecting the request itself (not a later callback
            // outcome — see the docblock on directCollectionStatus()) is the
            // one honest signal this system has that a landlord's own
            // shortcode/passkey don't actually work. Only meaningful for
            // 'direct' — a platform-side failure means Kats' own credentials
            // are broken, which is a platform problem, not this landlord's.
            if ($direct) {
                $this->markDirectCollectionError($landlordId);
            }

            throw $e;
        }
    }

    /**
     * For a payment that must always settle into Kats' own platform
     * shortcode regardless of this landlord's chosen collection method —
     * e.g. an SMS wallet top-up, which is the landlord paying Kats, never
     * themselves. Deliberately skips isDirectlyConfigured() entirely,
     * unlike initiateStkPush() above.
     *
     * @return array{MerchantRequestID:string,CheckoutRequestID:string,ResponseCode:string,ResponseDescription:string,CustomerMessage:string}
     *
     * @throws RuntimeException when Kats' own platform credentials aren't configured.
     */
    public function initiatePlatformStkPush(string $phone, float $amount, string $accountReference, string $description): array
    {
        if (! $this->isPlatformConfigured()) {
            $this->alertAdminsOfMisconfiguration();

            throw new RuntimeException('M-Pesa is not configured yet. Please try again later.');
        }

        return $this->performStkPush(
            (string) $this->platformSetting('shortcode'),
            (string) $this->platformEncryptedSetting('passkey'),
            $phone,
            $amount,
            $accountReference,
            $description,
        );
    }

    /**
     * The actual STK-push HTTP mechanics, shared by initiateStkPush()
     * (landlord-or-platform shortcode) and initiatePlatformStkPush()
     * (always platform) — whoever decided the destination shortcode/passkey
     * is the only difference between those two callers.
     *
     * @return array{MerchantRequestID:string,CheckoutRequestID:string,ResponseCode:string,ResponseDescription:string,CustomerMessage:string}
     *
     * @throws RuntimeException when Safaricom rejects the request outright.
     */
    private function performStkPush(string $shortcode, string $passkey, string $phone, float $amount, string $accountReference, string $description): array
    {
        $callbackUrl = $this->callbackUrl();

        $timestamp = now()->format('YmdHis');
        $password = base64_encode($shortcode.$passkey.$timestamp);
        $normalizedPhone = app(MpesaService::class)->normalizePhone($phone);

        $response = Http::withToken($this->accessToken())
            ->post($this->baseUrl().'/mpesa/stkpush/v1/processrequest', [
                'BusinessShortCode' => $shortcode,
                'Password' => $password,
                'Timestamp' => $timestamp,
                'TransactionType' => 'CustomerPayBillOnline',
                'Amount' => (int) round($amount),
                'PartyA' => $normalizedPhone,
                'PartyB' => $shortcode,
                'PhoneNumber' => $normalizedPhone,
                'CallBackURL' => $callbackUrl,
                'AccountReference' => substr($accountReference, 0, 12),
                'TransactionDesc' => substr($description, 0, 13),
            ]);

        if (! $response->successful()) {
            Log::warning('M-Pesa STK push failed', ['shortcode' => $shortcode, 'status' => $response->status(), 'body' => substr($response->body(), 0, 500)]);

            throw new RuntimeException($response->json('errorMessage') ?? 'M-Pesa did not accept this payment request.');
        }

        return $response->json();
    }

    /**
     * Asks Safaricom directly what happened to a push that's still sitting
     * 'pending' with no callback ever received — the client-side 3-minute
     * timeout (PayRent/PayDeposit::checkStatus()) only gives up locally; it
     * never actually finds out whether the payment went through. Returns
     * null when Safaricom itself can't be reached or the request fails,
     * never throws — this always runs unattended from a scheduled command.
     *
     * @return array{ResultCode?: int|string, ResultDesc?: string}|null
     */
    public function queryStkStatus(MpesaTransaction $transaction): ?array
    {
        if (! $transaction->checkout_request_id) {
            return null;
        }

        // An SMS top-up always settles into the platform shortcode and has
        // no tenancy to derive a landlord from — it carries its own
        // landlord_id instead (see SmsWalletService::initiateTopUp()).
        if ($transaction->purpose === 'sms_topup') {
            $shortcode = (string) $this->platformSetting('shortcode');
            $passkey = (string) $this->platformEncryptedSetting('passkey');
        } else {
            $tenancy = $transaction->tenancy()->with('house.block.property')->first();
            $landlordId = $tenancy?->house?->block?->property?->landlord_id;

            if (! $landlordId) {
                return null;
            }

            $direct = $this->isDirectlyConfigured($landlordId);
            $shortcode = $direct
                ? (string) LandlordSetting::get($landlordId, 'payout_shortcode')
                : (string) $this->platformSetting('shortcode');
            $passkey = $direct
                ? (string) LandlordSetting::getEncrypted($landlordId, 'mpesa_passkey')
                : (string) $this->platformEncryptedSetting('passkey');
        }

        if (! $shortcode || ! $passkey) {
            return null;
        }

        $timestamp = now()->format('YmdHis');
        $password = base64_encode($shortcode.$passkey.$timestamp);

        try {
            $response = Http::withToken($this->accessToken())
                ->post($this->baseUrl().'/mpesa/stkpushquery/v1/query', [
                    'BusinessShortCode' => $shortcode,
                    'Password' => $password,
                    'Timestamp' => $timestamp,
                    'CheckoutRequestID' => $transaction->checkout_request_id,
                ]);
        } catch (\Throwable $e) {
            Log::warning('M-Pesa STK status query request failed', ['transaction_id' => $transaction->id, 'error' => $e->getMessage()]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('M-Pesa STK status query was not accepted', [
                'transaction_id' => $transaction->id, 'status' => $response->status(), 'body' => substr($response->body(), 0, 500),
            ]);

            return null;
        }

        return $response->json();
    }
}
