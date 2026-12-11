<?php

namespace App\Livewire\Admin\Settings;

use App\Models\ExpenseCategory;
use App\Models\IncomeCategory;
use App\Models\Setting;
use App\Services\PaymentGatewayService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Attributes\Layout;
use RuntimeException;

#[Layout('layouts.admin')]
class Index extends Component
{
    public const TABS = ['general', 'finance', 'property', 'payments', 'legal', 'communications'];

    public string $tab = 'general';

    // General
    public string $org_name = '';

    public string $org_contact_email = '';

    public string $org_contact_phone = '';

    public string $currency = 'KES';

    public string $date_format = 'd M Y';

    // Finance (new category inputs)
    public string $new_expense_category = '';

    public string $new_income_category = '';

    // Payments — Kats' ONE shared M-Pesa gateway (centralized payment
    // architecture): SMS top-ups and subscription purchases both read from
    // here; previously .env-only (see PaymentGatewayService::platformSetting()).
    public bool $mpesa_gateway_enabled = true;

    public string $mpesa_env = 'sandbox';

    public string $mpesa_consumer_key = '';

    public string $mpesa_consumer_secret = '';

    public string $mpesa_shortcode = '';

    public string $mpesa_shortcode_type = 'paybill';

    public string $mpesa_passkey = '';

    // --- Advanced (collapsed in the UI) ---

    /** Domain only (e.g. an ngrok host for local/sandbox testing) — the callback PATH and secret are always generated, never typed in here. Blank uses the app's own trusted URL. */
    public string $mpesa_callback_domain = '';

    public string $mpesa_callback_secret = '';

    public bool $revealCallbackSecret = false;

    public bool $platformConfigured = false;

    public bool $canManageGateway = true;

    /**
     * Kenya's Monthly Rental Income (MRI) tax rate — a matter of law, the
     * same for every landlord, so this lives here (platform-wide) rather
     * than as a per-landlord LandlordSetting. See RentalTaxService's own
     * docblock: KRA's own published page states 7.5% (effective 1 Jan
     * 2024, Finance Act 2023) in one section and 10% in another, and the
     * Finance Bill 2026 separately proposed raising it back to 10% with
     * unconfirmed enactment status as of this writing. Defaults to 7.5 —
     * update here the moment KRA's current position is actually confirmed,
     * without a code deployment.
     */
    public string $kra_mri_rate_percent = '';

    public function mount(): void
    {
        // Rent and Notifications tabs were removed — both wrote to this
        // global Setting store, but nothing in the app ever read those
        // values back. Every actual due-day/grace-period/late-fee/reminder
        // behavior is controlled per-landlord (LandlordSetting, on each
        // landlord's own Settings page), so the admin-level forms did
        // nothing. A stale ?tab=rent or ?tab=notifications link (bookmark,
        // old nav) falls back to General rather than rendering nothing.
        $requestedTab = request()->query('tab', 'general');
        $this->tab = in_array($requestedTab, self::TABS, true) ? $requestedTab : 'general';

        $this->org_name = Setting::get('org_name', 'Kats Agencies');
        $this->org_contact_email = Setting::get('org_contact_email', '');
        $this->org_contact_phone = Setting::get('org_contact_phone', '');
        $this->currency = Setting::get('currency', 'KES');
        $this->date_format = Setting::get('date_format', 'd M Y');

        // Reuses subscriptions.manage rather than a separate permission
        // (Stage 3-9 item 8 / Stage 1-2 item 12a) — the gateway this tab
        // configures is what subscription (and SMS) payments depend on, so
        // the same authorized-admin boundary applies, per explicit
        // instruction not to build a second check for the same boundary.
        $this->canManageGateway = Auth::user()->hasPermissionTo('subscriptions.manage');
        $this->mpesa_gateway_enabled = app(PaymentGatewayService::class)->platformEnabled();
        $this->mpesa_env = (string) Setting::get('mpesa_env', config('services.mpesa.env', 'sandbox'));
        $this->mpesa_consumer_key = (string) Setting::get('mpesa_consumer_key', config('services.mpesa.consumer_key', ''));
        $this->mpesa_shortcode = (string) Setting::get('mpesa_shortcode', config('services.mpesa.shortcode', ''));
        $this->mpesa_shortcode_type = app(PaymentGatewayService::class)->shortcodeType();
        $this->mpesa_callback_domain = (string) Setting::get('mpesa_callback_domain', '');
        // Masked by default (item 1c/12) — never shown in full until an
        // authorized admin explicitly asks via revealSecret(). Not a
        // Safaricom-issued credential (it's generated here, see
        // generateCallbackSecret()), but it IS the one thing standing
        // between the callback endpoint and a forged payment — see
        // MpesaCallbackController::handle().
        $this->mpesa_callback_secret = (string) Setting::getEncrypted('mpesa_callback_secret', config('services.mpesa.callback_secret', ''));

        $this->platformConfigured = app(PaymentGatewayService::class)->isPlatformConfigured();

        $this->kra_mri_rate_percent = (string) Setting::get('kra_mri_rate_percent', \App\Services\RentalTaxService::DEFAULT_MRI_RATE_PERCENT);
    }

    /** Auto-generated — never hand-constructed, never typed by an admin (item 1/4: the exact incident this closes started with a hand-pasted secret). */
    public function generateCallbackSecret(): void
    {
        abort_unless($this->canManageGateway, 403);

        $this->mpesa_callback_secret = Str::random(40);
    }

    /**
     * Rotation restricted to an authorized admin — reuses the same
     * authorization this whole page is already gated by (route middleware
     * role:admin); $canManageGateway is where a finer-grained
     * subscriptions.manage/payments-equivalent permission check (Stage 3-9
     * item 8) plugs in once wired, without this method needing to change.
     * Never auto-rotates a production secret on its own — this only ever
     * runs from an explicit admin click.
     */
    public function rotateCallbackSecret(): void
    {
        abort_unless($this->canManageGateway, 403);

        $this->generateCallbackSecret();
        Setting::setEncrypted('mpesa_callback_secret', $this->mpesa_callback_secret);
        $this->revealCallbackSecret = true;

        session()->flash('status', 'Callback secret rotated. Any payment request already in flight before this change will fail its callback — this does not affect past verified/reconciled payments, only ones still pending at the moment of rotation.');
    }

    public function revealSecret(): void
    {
        abort_unless($this->canManageGateway, 403);

        $this->revealCallbackSecret = true;
    }

    public function hideSecret(): void
    {
        $this->revealCallbackSecret = false;
    }

    public function savePayments(): void
    {
        abort_unless($this->canManageGateway, 403);

        $data = $this->validate([
            'mpesa_gateway_enabled' => ['boolean'],
            'mpesa_env' => ['required', 'in:sandbox,production'],
            'mpesa_consumer_key' => ['required', 'string', 'max:255'],
            'mpesa_consumer_secret' => ['nullable', 'string', 'max:255'],
            'mpesa_shortcode' => ['required', 'string', 'max:20'],
            'mpesa_shortcode_type' => ['required', 'in:paybill,till'],
            'mpesa_callback_domain' => ['nullable', 'string', 'max:255'],
            'mpesa_passkey' => ['nullable', 'string', 'max:255'],
            'mpesa_callback_secret' => ['required', 'string', 'min:20', 'max:255'],
        ]);

        // The exact incident this closes: an admin pasting a full URL
        // (including the secret) into what must stay a domain-only field.
        // Validated BEFORE anything is saved — never "saved successfully"
        // for a value that would actually break callbacks (item 1b/3).
        $domainError = app(PaymentGatewayService::class)->validateCallbackDomainOverride($data['mpesa_callback_domain']);
        if ($domainError) {
            $this->addError('mpesa_callback_domain', $domainError);

            return;
        }

        if ($data['mpesa_env'] === 'production' && trim($data['mpesa_shortcode']) === '174379') {
            $this->addError('mpesa_shortcode', '174379 is Safaricom\'s well-known public SANDBOX test shortcode — it cannot be a real production shortcode. Double-check this against your Daraja production app before saving.');

            return;
        }

        $credentialsChanged = $data['mpesa_consumer_key'] !== Setting::get('mpesa_consumer_key', '')
            || $data['mpesa_shortcode'] !== Setting::get('mpesa_shortcode', '')
            || filled($data['mpesa_consumer_secret']) || filled($data['mpesa_passkey']);

        Setting::set('mpesa_gateway_enabled', $data['mpesa_gateway_enabled'] ? '1' : '0');
        Setting::set('mpesa_env', $data['mpesa_env']);
        Setting::set('mpesa_consumer_key', $data['mpesa_consumer_key']);
        Setting::set('mpesa_shortcode', $data['mpesa_shortcode']);
        Setting::set('mpesa_shortcode_type', $data['mpesa_shortcode_type']);
        Setting::set('mpesa_callback_domain', trim((string) $data['mpesa_callback_domain']));
        Setting::setEncrypted('mpesa_callback_secret', $data['mpesa_callback_secret']);

        // Write-only fields — a blank submission means "keep the existing
        // one", same convention the landlord payout passkey field uses.
        if (filled($data['mpesa_consumer_secret'])) {
            Setting::setEncrypted('mpesa_consumer_secret', $data['mpesa_consumer_secret']);
        }
        if (filled($data['mpesa_passkey'])) {
            Setting::setEncrypted('mpesa_passkey', $data['mpesa_passkey']);
        }

        if ($credentialsChanged) {
            // Anchors readinessState()'s "operational" evidence to payments
            // seen AFTER these credentials, not some earlier, possibly
            // different, configuration.
            Setting::set('mpesa_credentials_updated_at', now()->toDateTimeString());
        }

        $this->reset('mpesa_consumer_secret', 'mpesa_passkey');
        $this->platformConfigured = app(PaymentGatewayService::class)->isPlatformConfigured();

        session()->flash('status', 'Payment settings saved.');
    }

    /**
     * "Save & Verify" (item 5) — distinguishes Daraja-auth-ok from
     * callback-structurally-valid rather than collapsing both into one
     * opaque pass/fail; never claims the gateway is fully operational just
     * because an OAuth token was obtained (that was the real overclaim the
     * old version made).
     */
    public function testConnection(): void
    {
        try {
            $result = app(PaymentGatewayService::class)->testPlatformConnection();
            session()->flash('status', $result['message']);
        } catch (RuntimeException $e) {
            $this->addError('mpesa_consumer_key', $e->getMessage());
        }
    }

    public function saveGeneral(): void
    {
        $this->validate([
            'org_name' => ['required', 'string', 'max:255'],
            'org_contact_email' => ['nullable', 'email'],
            'org_contact_phone' => ['nullable', 'string', 'max:32'],
            'currency' => ['required', 'string', 'max:8'],
            'date_format' => ['required', 'string', 'max:32'],
        ]);

        foreach (['org_name', 'org_contact_email', 'org_contact_phone', 'currency', 'date_format'] as $key) {
            Setting::set($key, $this->$key);
        }

        session()->flash('status', 'General settings saved.');
    }

    public function saveTaxSettings(): void
    {
        $this->validate([
            'kra_mri_rate_percent' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        Setting::set('kra_mri_rate_percent', $this->kra_mri_rate_percent);

        session()->flash('status', 'Tax settings saved.');
    }

    public function addExpenseCategory(): void
    {
        $this->validate(['new_expense_category' => ['required', 'string', 'max:255', 'unique:expense_categories,name']]);
        ExpenseCategory::create(['name' => $this->new_expense_category]);
        $this->new_expense_category = '';
    }

    public function toggleExpenseCategory(int $id): void
    {
        $category = ExpenseCategory::findOrFail($id);
        $category->update(['is_active' => ! $category->is_active]);
    }

    public function addIncomeCategory(): void
    {
        $this->validate(['new_income_category' => ['required', 'string', 'max:255', 'unique:income_categories,name']]);
        IncomeCategory::create(['name' => $this->new_income_category]);
        $this->new_income_category = '';
    }

    public function toggleIncomeCategory(int $id): void
    {
        $category = IncomeCategory::findOrFail($id);
        $category->update(['is_active' => ! $category->is_active]);
    }

    public function render()
    {
        $gateway = app(PaymentGatewayService::class);

        return view('livewire.admin.settings.index', [
            'expenseCategories' => ExpenseCategory::orderBy('name')->get(),
            'incomeCategories' => IncomeCategory::orderBy('name')->get(),
            'gatewayReadiness' => $gateway->readinessState(),
            'lastConnectionTest' => $gateway->lastConnectionTest(),
            'callbackUrlPreview' => $gateway->maskedCallbackUrlPreview($this->revealCallbackSecret),
            'appUrl' => rtrim((string) config('app.url'), '/'),
        ]);
    }
}
