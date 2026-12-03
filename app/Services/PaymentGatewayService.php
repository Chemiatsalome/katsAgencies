<?php

namespace App\Services;

use App\Models\LandlordSetting;
use App\Models\MpesaTransaction;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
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
 * "platform" (Kats' own paybill, holding rent for later payout to the
 * landlord) is a DISCONTINUED business model, kept here only as a legacy
 * value a landlord's stored `collection_method` can still contain from
 * before this change. It is no longer selectable (see
 * Settings\Index::saveCollectionMethod()) and no longer yields a working
 * M-Pesa destination (see collectionModeFor() below) — Kats no longer
 * collects, holds or disburses rent on any landlord's behalf. Historical
 * 'platform'-mode Payment/MpesaTransaction rows are preserved (never
 * rewritten or deleted) but the payout-tracking feature that used to sit on
 * top of them (the admin Disbursements screen, the landlord My Payouts
 * page, DisbursementService) has been removed entirely — nothing shipped to
 * a real landlord, so there was no live balance to migrate. Any genuine
 * pre-existing obligation needs an authorized admin's direct resolution,
 * not a self-service page.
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
     * Master kill switch for the ONE shared platform gateway (centralized
     * payment architecture, item 8) — independent of, and checked before,
     * any per-product toggle (SmsWalletService's/SubscriptionPaymentService's
     * own enabled checks). Disabling this blocks every NEW STK initiation
     * across every product, but must never block reconciliation of an
     * already-initiated legitimate callback — see queryStkStatus() and
     * MpesaCallbackController::processResult(), neither of which checks this.
     * Defaults true so a fresh install (or a pre-existing one, via the
     * centralization migration) keeps working exactly as before.
     */
    public function platformEnabled(): bool
    {
        return Setting::get('mpesa_gateway_enabled', '1') === '1';
    }

    public function setPlatformEnabled(bool $enabled): void
    {
        Setting::set('mpesa_gateway_enabled', $enabled ? '1' : '0');
    }

    /** Whether Kats' one shared shortcode is a Paybill (has an account number) or a Till (doesn't) — governs how manual-payment instructions are worded for every product that offers a manual fallback (currently only subscriptions; see SubscriptionPaymentService::paymentInstructionsFor()). */
    public function shortcodeType(): string
    {
        return (string) Setting::get('mpesa_shortcode_type', 'paybill');
    }

    public function platformShortcode(): ?string
    {
        return $this->platformSetting('shortcode') ?: null;
    }

    /**
     * Whether a MANUAL "pay into this shortcode yourself" instruction can
     * be shown at all — deliberately a lighter bar than isPlatformConfigured()
     * (which also requires the Daraja consumer key/secret/passkey, none of
     * which a landlord paying manually ever needs; those exist only so
     * THIS APP can call Safaricom's API for STK push/OAuth). An admin who
     * has only entered the shortcode so far (API credentials not yet
     * obtained) can still correctly offer manual payment — see
     * SubscriptionPaymentService::paybillConfigured()/paymentInstructionsFor(),
     * which this backs. stkPushConfigured() deliberately keeps requiring
     * the full isPlatformConfigured() — a push genuinely cannot be
     * initiated without the API credentials.
     */
    public function manualPaymentAvailable(): bool
    {
        return $this->platformEnabled() && (bool) $this->platformSetting('shortcode');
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

    /**
     * 'sandbox' or 'production' — one single global toggle (see baseUrl())
     * that applies uniformly to every M-Pesa interaction regardless of
     * collection mode or purpose, never per-landlord or per-transaction.
     * Snapshotted onto MpesaTransaction::environment at creation time so a
     * row created while testing in sandbox is permanently distinguishable
     * from a real production payment, even after the admin later flips
     * this setting to 'production' — financial totals must never count a
     * sandbox-era test transaction as real income.
     */
    public function currentEnvironment(): string
    {
        return (string) $this->platformSetting('env');
    }

    /** Whether the gateway is genuinely live right now — the one place reported company financial totals should start excluding sandbox-era data (see PropertyFinanceService/SubscriptionPaymentService). Never true during this app's current pre-launch testing. */
    public function isProduction(): bool
    {
        return $this->currentEnvironment() === 'production';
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
     * The public domain Safaricom's callback is sent to — never hand-built
     * by an admin (see callbackUrl()'s docblock for the incident this
     * replaced). Production uses the app's own trusted APP_URL; an admin
     * may override with a domain-only value (e.g. an ngrok host) for local/
     * sandbox testing, via Admin › Settings › Payments' Advanced section.
     * Deliberately never derived from the inbound request's Host header —
     * that's attacker-controlled and must never influence a URL this app
     * then saves/relies on.
     */
    public function callbackDomain(): string
    {
        $override = trim((string) Setting::get('mpesa_callback_domain', ''));

        return $override !== '' ? rtrim($override, '/') : rtrim((string) config('app.url'), '/');
    }

    /**
     * Validates a domain-only override BEFORE it's saved (item 1b/3) — the
     * UI must never report "saved" for a value that would actually break
     * callbacks. Returns an error message, or null when the value is safe
     * to save. Deliberately strict: scheme must be https, no path/query/
     * fragment (a path is exactly how the secret got pasted in twice in the
     * real incident this closes), and no localhost host when the gateway is
     * set to production.
     */
    public function validateCallbackDomainOverride(?string $domain): ?string
    {
        $domain = trim((string) $domain);

        if ($domain === '') {
            return null; // blank is valid — falls back to config('app.url').
        }

        $parts = parse_url($domain);

        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return 'Enter a domain only, e.g. https://abcd1234.ngrok-free.app — not a full callback path.';
        }

        if ($parts['scheme'] !== 'https') {
            return 'The callback domain must use https:// — Safaricom will not call an http:// URL.';
        }

        if (! empty($parts['path']) && $parts['path'] !== '/') {
            return 'Enter the domain only (no path) — the callback path and secret are generated automatically, never pasted in.';
        }

        if (! empty($parts['query']) || ! empty($parts['fragment'])) {
            return 'Enter the domain only — no query string or fragment.';
        }

        $secret = $this->platformEncryptedSetting('callback_secret');
        if ($secret && str_contains($domain, (string) $secret)) {
            return 'This domain appears to contain the callback secret — enter the domain only; the secret is appended automatically.';
        }

        $host = strtolower($parts['host']);
        $isLocalhost = $host === 'localhost' || $host === '127.0.0.1' || $host === '::1' || str_ends_with($host, '.local');

        if ($isLocalhost && $this->platformSetting('env') === 'production') {
            return 'A localhost domain cannot receive production callbacks — use a public domain, or switch the environment to sandbox.';
        }

        return null;
    }

    /**
     * Structural validity only — a route that actually resolves, an https
     * scheme, and (in production) a non-localhost domain. This is NOT proof
     * the URL is reachable from the internet (see readinessState()'s
     * docblock on why this app never fabricates that evidence); it is the
     * same check validateCallbackDomainOverride() applies at save time,
     * re-run here so a readiness check reflects the config actually in use
     * right now (including the production config('app.url') fallback,
     * which was never validated at save time because it isn't admin input).
     */
    public function callbackConfigValid(): bool
    {
        if (! Route::has('mpesa.callback')) {
            return false;
        }

        if (! $this->platformEncryptedSetting('callback_secret')) {
            return false;
        }

        $domain = $this->callbackDomain();
        $parts = parse_url($domain);

        if (empty($parts['scheme']) || empty($parts['host']) || $parts['scheme'] !== 'https') {
            return false;
        }

        $host = strtolower($parts['host']);
        $isLocalhost = $host === 'localhost' || $host === '127.0.0.1' || $host === '::1';

        return ! ($isLocalhost && $this->platformSetting('env') === 'production');
    }

    /**
     * Auto-generated from the actual registered route (never a hand-built
     * string — see MpesaCallbackController's 'mpesa.callback' route) plus
     * the trusted domain above plus the callback secret. An admin can no
     * longer paste a URL (with or without the secret already in it) into
     * this — there is nothing left to paste it into — which is what closes
     * off the real incident this replaced: an admin pasting the secret into
     * the callback-URL field, this app appending it a second time, and
     * Safaricom's callback 404ing on a URL nobody noticed was broken
     * because the settings page still said "saved successfully."
     */
    private function callbackUrl(): string
    {
        if (! Route::has('mpesa.callback')) {
            throw new RuntimeException('The M-Pesa callback route is not registered — this is a deployment problem, not a settings one.');
        }

        $secret = $this->platformEncryptedSetting('callback_secret');

        if (! $secret) {
            throw new RuntimeException('The M-Pesa callback secret is not configured — the callback endpoint cannot be secured without it. Set it under Admin › Settings › Payments.');
        }

        $path = route('mpesa.callback', ['token' => $secret], false);

        return $this->callbackDomain().$path;
    }

    /**
     * Evidence-based readiness, for the admin Payments panel (item 6) — only
     * ever a state this service actually has proof of, never an optimistic
     * guess. 'operational' specifically requires a real successfully-
     * processed platform-purpose callback (sms_topup or subscription_
     * payment) received AFTER the credentials currently in use were last
     * saved — an OAuth token alone (what the old testPlatformConnection()
     * implied) is not evidence the whole pipeline (route, domain, Safaricom
     * routing it back) actually works end to end.
     *
     * @return array{state: string, label: string}
     */
    public function readinessState(): array
    {
        if (! $this->platformEnabled()) {
            return ['state' => 'disabled', 'label' => 'Disabled'];
        }

        if (! $this->isPlatformConfigured()) {
            return ['state' => 'not_configured', 'label' => 'Not configured'];
        }

        if (! $this->callbackConfigValid()) {
            return ['state' => 'callback_invalid', 'label' => 'Callback configuration invalid'];
        }

        $lastTest = $this->lastConnectionTest();
        if ($lastTest && $lastTest['status'] === 'failed') {
            return ['state' => 'auth_failed', 'label' => 'Authentication failed'];
        }

        $credentialsSince = Setting::get('mpesa_credentials_updated_at');
        $hasRealSuccess = MpesaTransaction::query()
            ->whereIn('purpose', ['sms_topup', 'subscription_payment'])
            ->where('status', 'success')
            ->when($credentialsSince, fn ($q) => $q->where('created_at', '>=', $credentialsSince))
            ->exists();

        if ($hasRealSuccess) {
            return ['state' => 'operational', 'label' => 'Operational — verified by a real completed payment'];
        }

        return $this->platformSetting('env') === 'production'
            ? ['state' => 'production_configured', 'label' => 'Production configured — not yet evidenced by a real payment']
            : ['state' => 'ready_sandbox', 'label' => 'Ready for sandbox testing'];
    }

    /**
     * For the admin Payments panel — the exact URL Safaricom will be sent,
     * with the secret segment masked by default (item 1c/12: never shown
     * in full until an authorized admin explicitly reveals it). Never
     * throws — the panel needs to render even when nothing is configured
     * yet.
     */
    public function maskedCallbackUrlPreview(bool $reveal = false): string
    {
        $secret = $this->platformEncryptedSetting('callback_secret');

        if (! $secret) {
            return $this->callbackDomain().'/mpesa/callback/{secret not yet generated}';
        }

        if (! Route::has('mpesa.callback')) {
            return 'Callback route not registered — deployment problem.';
        }

        $path = route('mpesa.callback', ['token' => $secret], false);

        if ($reveal) {
            return $this->callbackDomain().$path;
        }

        $masked = substr($secret, 0, 4).str_repeat('•', max(0, strlen($secret) - 4));

        return $this->callbackDomain().str_replace((string) $secret, $masked, $path);
    }

    /** @return array{status: string, at: string}|null */
    public function lastConnectionTest(): ?array
    {
        $status = Setting::get('mpesa_last_test_status');

        return $status ? ['status' => $status, 'at' => (string) Setting::get('mpesa_last_test_at')] : null;
    }

    private function recordConnectionTest(bool $success): void
    {
        Setting::set('mpesa_last_test_status', $success ? 'success' : 'failed');
        Setting::set('mpesa_last_test_at', now()->toDateTimeString());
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
    /**
     * "Save & Verify" (item 5) — deliberately returns a breakdown rather
     * than a single pass/fail, so the admin panel can tell "Daraja accepted
     * these credentials" apart from "but the callback is still broken"
     * instead of collapsing both into one opaque success/failure. Only
     * throws when Daraja itself rejects the credentials outright; a
     * callback problem is reported in the return value, not an exception,
     * since the credentials themselves were fine.
     *
     * @return array{auth_ok: bool, callback_ok: bool, message: string}
     *
     * @throws RuntimeException when nothing is configured yet, or Safaricom rejects the credentials.
     */
    public function testPlatformConnection(): array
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
            $this->recordConnectionTest(false);

            throw new RuntimeException($response->json('errorMessage') ?? 'Safaricom rejected these credentials.');
        }

        $this->recordConnectionTest(true);

        // Proves Daraja accepted the Consumer Key/Secret — nothing more.
        // Deliberately does NOT claim the callback domain is reachable from
        // the internet (this app has no way to verify that without either
        // simulating a fake financial callback or initiating a real
        // payment, both explicitly ruled out) and does NOT claim the gateway
        // is "operational" — see readinessState(), which only claims that
        // once a real payment has actually completed.
        $callbackOk = $this->callbackConfigValid();

        return [
            'auth_ok' => true,
            'callback_ok' => $callbackOk,
            'message' => $callbackOk
                ? 'Connected — Safaricom accepted these credentials, and the callback configuration is structurally valid.'
                : 'Connected — Safaricom accepted these credentials, but the callback configuration is invalid (see Advanced Settings). Payments would still fail until that is fixed.',
        ];
    }

    /**
     * @param  int  $landlordId  Whose rent/deposit this is — decides which shortcode actually receives it.
     * @param  string  $phone  MSISDN to prompt, any common Kenyan format.
     * @return array{MerchantRequestID:string,CheckoutRequestID:string,ResponseCode:string,ResponseDescription:string,CustomerMessage:string}
     *
     * @throws RuntimeException when the landlord's own direct collection isn't correctly configured and authorized. Never falls back to Kats' own platform shortcode — see this method's own guard below.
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

        // Pre-Paystack audit finding H-5.3-1: this used to run its own
        // standalone isDirectlyConfigured() credential check and, when that
        // failed, silently fell back to Kats' own platform shortcode — the
        // exact thing this class's docblock says the discontinued
        // 'platform' collection model must never do again. That fallback
        // was only ever unreachable in practice because both real callers
        // (PayRent::pay(), PayDeposit::pay()) happened to check
        // collectionModeFor() themselves first; this method enforces the
        // SAME routing decision independently now, so the guard holds even
        // if called directly. collectionModeFor() is the single source of
        // truth (method genuinely chosen as 'direct', credentials present,
        // not previously marked broken) — a landlord on manual tracking, a
        // legacy discontinued 'platform' value, or a direct setup that's
        // missing/invalid all fail exactly the same way: a clear rejection,
        // never a route to the wrong (or any Kats-owned) destination.
        if ($this->collectionModeFor($landlordId) !== 'direct') {
            throw new RuntimeException('Online payment is not available for this property right now. Please use "Already paid another way", or contact your landlord.');
        }

        $shortcode = (string) LandlordSetting::get($landlordId, 'payout_shortcode');
        $passkey = (string) LandlordSetting::getEncrypted($landlordId, 'mpesa_passkey');

        try {
            return $this->performStkPush($shortcode, $passkey, $phone, $amount, $accountReference, $description);
        } catch (RuntimeException $e) {
            // Safaricom rejecting the request itself (not a later callback
            // outcome — see the docblock on directCollectionStatus()) is the
            // one honest signal this system has that a landlord's own
            // shortcode/passkey don't actually work.
            $this->markDirectCollectionError($landlordId);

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
        if (! $this->platformEnabled()) {
            throw new RuntimeException('Online payment is temporarily disabled. Please try again later.');
        }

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
     * For a Kats subscription-fee payment — a thin, semantic-only wrapper
     * around initiatePlatformStkPush() (centralized payment architecture,
     * item 1/3: subscriptions no longer have their own Paybill/passkey —
     * see SubscriptionPaymentService's own docblock for what was removed
     * and why). Kept as its own method, rather than calling
     * initiatePlatformStkPush() directly from SubscriptionPaymentService,
     * purely so a call site reads as what it's paying for; the mechanics
     * and destination shortcode are now identical to SMS top-ups.
     * Product-level toggles (subscription_payments_enabled/
     * subscription_advance_payments_enabled) are checked by the caller
     * (SubscriptionPaymentService), not here — this method only enforces
     * the shared gateway-level toggle/config, same as every other product.
     *
     * @return array{MerchantRequestID:string,CheckoutRequestID:string,ResponseCode:string,ResponseDescription:string,CustomerMessage:string}
     */
    public function initiateSubscriptionStkPush(string $phone, float $amount, string $accountReference, string $description): array
    {
        return $this->initiatePlatformStkPush($phone, $amount, $accountReference, $description);
    }

    /**
     * The actual STK-push HTTP mechanics, shared by initiateStkPush()
     * (landlord-or-platform shortcode), initiatePlatformStkPush() (always
     * platform) and initiateSubscriptionStkPush() (always the subscription
     * Paybill) — whoever decided the destination shortcode/passkey is the
     * only difference between these callers.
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

        // An SMS top-up or subscription payment always settles into the
        // platform shortcode and has no tenancy to derive a landlord from —
        // each carries its own landlord_id/initiated_by instead (see
        // SmsWalletService::initiateTopUp() /
        // SubscriptionPaymentService::initiateStkPaymentRequest()). Fixes a
        // latent gap (Stage 3-9 item 10): subscription_payment rows used to
        // fall into the tenancy-lookup branch below, which always returns
        // null for them (they have no tenancy), silently skipping
        // reconciliation for every stuck subscription STK push.
        if (in_array($transaction->purpose, ['sms_topup', 'subscription_payment'], true)) {
            $shortcode = (string) $this->platformSetting('shortcode');
            $passkey = (string) $this->platformEncryptedSetting('passkey');
        } else {
            $tenancy = $transaction->tenancy()->with('house.block.property')->first();
            $landlordId = $tenancy?->house?->block?->property?->landlord_id;

            if (! $landlordId) {
                return null;
            }

            $direct = $this->collectionModeFor($landlordId) === 'direct';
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
