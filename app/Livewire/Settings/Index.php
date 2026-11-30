<?php

namespace App\Livewire\Settings;

use App\Livewire\Actions\Logout;
use App\Models\LandlordSetting;
use App\Services\AccountClosureService;
use App\Services\PaymentGatewayService;
use App\Services\SmsWalletService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Attributes\Layout;

#[Layout('layouts.admin')]
class Index extends Component
{
    #[Url]
    public string $tab = 'payout';

    // --- Phase 4, point F: landlord-initiated account closure --------------------------

    public array $closureBlockers = [];

    public string $collection_method = 'manual';

    public bool $collectionMethodConfirmed = false;

    public string $directCollectionStatus = 'pending_validation';

    public string $payout_shortcode_type = 'paybill';

    public string $payout_shortcode = '';

    public string $mpesa_passkey = '';

    public bool $directCollectionConfigured = false;

    public string $reminder_days_before = '7,3,1';

    public string $reminder_days_after = '1,3,7,14,30';

    /** @var string[] */
    public array $reminder_channels = ['in_app'];

    public bool $reminder_weekly_enabled = false;

    public string $reminder_weekly_day = 'monday';

    public string $financial_start_date = '';

    public bool $late_fee_enabled = false;

    public string $late_fee_percentage = '5';

    public string $late_fee_grace_days = '5';

    public string $default_rent_due_day = '5';

    public string $contract_agency_name = '';

    public string $contract_supervisor_name = '';

    public string $contract_supervisor_phone = '';

    public string $contract_drawn_by_name = '';

    public string $renewal_review_cycle_years = '2';

    // Account-wide Settings is landlord-only, full stop — there's no
    // delegable permission for it at all (unlike the groups in
    // PermissionSeeder), so a manager is blocked here even if the route
    // middleware is ever loosened. Payout destination alone is reason
    // enough: it's where tenant rent actually settles.
    public function mount(): void
    {
        abort_unless(Auth::user()->hasRole('landlord'), 403);

        $userId = Auth::id();

        $gateway = app(PaymentGatewayService::class);
        $this->collection_method = $gateway->collectionMethod($userId);
        $this->collectionMethodConfirmed = $gateway->isCollectionMethodConfirmed($userId);
        $this->directCollectionStatus = $gateway->directCollectionStatus($userId);

        $this->payout_shortcode_type = (string) LandlordSetting::get($userId, 'payout_shortcode_type', 'paybill');
        $this->payout_shortcode = (string) LandlordSetting::get($userId, 'payout_shortcode', '');
        $this->directCollectionConfigured = $gateway->isDirectlyConfigured($userId);

        $this->reminder_days_before = (string) LandlordSetting::get($userId, 'reminder_days_before', '7,3,1');
        $this->reminder_days_after = (string) LandlordSetting::get($userId, 'reminder_days_after', '1,3,7,14,30');

        $channels = (string) LandlordSetting::get($userId, 'reminder_channels', 'in_app');
        $this->reminder_channels = array_filter(explode(',', $channels)) ?: ['in_app'];

        $this->reminder_weekly_enabled = LandlordSetting::get($userId, 'reminder_weekly_enabled', '') === '1';
        $this->reminder_weekly_day = (string) LandlordSetting::get($userId, 'reminder_weekly_day', 'monday');

        $this->financial_start_date = (string) LandlordSetting::get(
            $userId, 'financial_start_date', now()->startOfMonth()->format('Y-m-d')
        );

        $this->late_fee_enabled = LandlordSetting::get($userId, 'late_fee_enabled', '') === '1';
        $this->late_fee_percentage = (string) LandlordSetting::get($userId, 'late_fee_percentage', '5');
        $this->late_fee_grace_days = (string) LandlordSetting::get($userId, 'late_fee_grace_days', '5');
        $this->default_rent_due_day = (string) LandlordSetting::get($userId, 'default_rent_due_day', '5');

        $this->contract_agency_name = (string) LandlordSetting::get($userId, 'contract_agency_name', '');
        $this->contract_supervisor_name = (string) LandlordSetting::get($userId, 'contract_supervisor_name', '');
        $this->contract_supervisor_phone = (string) LandlordSetting::get($userId, 'contract_supervisor_phone', '');
        $this->contract_drawn_by_name = (string) LandlordSetting::get($userId, 'contract_drawn_by_name', '');

        $this->renewal_review_cycle_years = (string) LandlordSetting::get($userId, 'renewal_review_cycle_years', '2');
    }

    /**
     * The mandatory, explicit "how do you want to collect rent" choice —
     * separate from the actual Direct Collection credentials below, which
     * only matter once 'direct' is chosen. Manual needs nothing further;
     * only 'direct' leads into the credentials form.
     *
     * 'platform' (Kats collecting rent on a landlord's behalf) is a
     * discontinued method — see PaymentGatewayService's class docblock —
     * and is deliberately excluded from the allowed values below so it can
     * never be (re)selected, including through a manipulated request that
     * bypasses the Settings UI, which no longer offers it as an option.
     */
    public function saveCollectionMethod(): void
    {
        $data = $this->validate([
            'collection_method' => ['required', 'in:manual,direct'],
        ]);

        $userId = Auth::id();
        $gateway = app(PaymentGatewayService::class);

        // Direct can't be confirmed on a bare choice alone — with no
        // shortcode/passkey on file there's nothing for a tenant payment to
        // actually settle into, so this would otherwise silently leave the
        // landlord "confirmed" onto a method that can't collect anything.
        // Until credentials are saved below, only Manual is a valid choice here.
        if ($data['collection_method'] === 'direct' && ! $gateway->isDirectlyConfigured($userId)) {
            $this->collection_method = $data['collection_method'];
            $this->addError(
                'collection_method',
                'Save your Shortcode and Passkey below first — Direct to My Own M-Pesa can only be confirmed once those are on file. Until then, choose Manual Tracking.'
            );

            return;
        }

        $gateway->confirmCollectionMethod($userId, $data['collection_method']);

        $this->collection_method = $data['collection_method'];
        $this->collectionMethodConfirmed = true;
        $this->directCollectionStatus = $gateway->directCollectionStatus($userId);

        session()->flash('status', 'Rent collection method saved.');
    }

    public function savePayout(): void
    {
        $data = $this->validate([
            'payout_shortcode_type' => ['required', 'in:paybill,till'],
            'payout_shortcode' => ['required', 'string', 'max:20'],
            'mpesa_passkey' => ['nullable', 'string'],
        ]);

        $userId = Auth::id();
        $gateway = app(PaymentGatewayService::class);

        LandlordSetting::set($userId, 'payout_shortcode_type', $data['payout_shortcode_type']);
        LandlordSetting::set($userId, 'payout_shortcode', $data['payout_shortcode']);

        if (filled($data['mpesa_passkey'])) {
            LandlordSetting::setEncrypted($userId, 'mpesa_passkey', $data['mpesa_passkey']);

            // New or changed credentials are unproven until a real payment
            // settles through them — never carry an old 'active'/'error'
            // verdict over onto a passkey it was never actually tested
            // against.
            $gateway->markDirectCollectionPendingValidation($userId);
        }

        $this->reset('mpesa_passkey');
        $this->directCollectionConfigured = $gateway->isDirectlyConfigured($userId);
        $this->directCollectionStatus = $gateway->directCollectionStatus($userId);

        session()->flash('status', 'Payout destination saved.');
    }

    public function disableDirectCollection(): void
    {
        $userId = Auth::id();
        $gateway = app(PaymentGatewayService::class);

        LandlordSetting::forget($userId, 'mpesa_passkey');
        LandlordSetting::forget($userId, 'direct_collection_status');
        $this->directCollectionConfigured = false;

        // Matches this action's own message below — if they were on
        // 'direct', they no longer have a working destination for it, so
        // the method they're actually operating under right now reverts to
        // 'manual' rather than being left pointing at a method with no
        // credentials behind it. ('platform' is a discontinued method —
        // see PaymentGatewayService's class docblock — and is never used
        // as a fallback here.)
        if ($gateway->collectionMethod($userId) === 'direct') {
            $gateway->confirmCollectionMethod($userId, 'manual');
            $this->collection_method = 'manual';
        }

        session()->flash('status', 'Direct collection turned off — you\'ll need to record rent payments yourself until you set it up again.');
    }

    public function saveReminders(): void
    {
        $data = $this->validate([
            'reminder_days_before' => ['required', 'string'],
            'reminder_days_after' => ['required', 'string'],
            'reminder_channels' => ['required', 'array', 'min:1'],
            'reminder_channels.*' => ['in:in_app,email,sms'],
            'reminder_weekly_enabled' => ['boolean'],
            'reminder_weekly_day' => ['required', 'in:monday,tuesday,wednesday,thursday,friday,saturday,sunday'],
        ]);

        $userId = Auth::id();

        LandlordSetting::set($userId, 'reminder_days_before', $data['reminder_days_before']);
        LandlordSetting::set($userId, 'reminder_days_after', $data['reminder_days_after']);
        LandlordSetting::set($userId, 'reminder_channels', implode(',', $data['reminder_channels']));
        LandlordSetting::set($userId, 'reminder_weekly_enabled', $data['reminder_weekly_enabled'] ? '1' : '0');
        LandlordSetting::set($userId, 'reminder_weekly_day', $data['reminder_weekly_day']);

        session()->flash('status', 'Rent reminder settings saved.');
    }

    public function saveFinancial(): void
    {
        $data = $this->validate([
            'financial_start_date' => ['required', 'date'],
        ]);

        LandlordSetting::set(Auth::id(), 'financial_start_date', $data['financial_start_date']);

        session()->flash('status', 'Financial start date saved.');
    }

    public function saveLateFees(): void
    {
        $data = $this->validate([
            'late_fee_enabled' => ['boolean'],
            'late_fee_percentage' => ['required', 'numeric', 'min:0', 'max:100'],
            'late_fee_grace_days' => ['required', 'integer', 'min:0', 'max:60'],
            'default_rent_due_day' => ['required', 'integer', 'min:1', 'max:31'],
        ]);

        $userId = Auth::id();

        LandlordSetting::set($userId, 'late_fee_enabled', $data['late_fee_enabled'] ? '1' : '0');
        LandlordSetting::set($userId, 'late_fee_percentage', $data['late_fee_percentage']);
        LandlordSetting::set($userId, 'late_fee_grace_days', $data['late_fee_grace_days']);
        LandlordSetting::set($userId, 'default_rent_due_day', $data['default_rent_due_day']);

        session()->flash('status', 'Late fee settings saved.');
    }

    public function saveContractLetterhead(): void
    {
        $data = $this->validate([
            'contract_agency_name' => ['nullable', 'string', 'max:255'],
            'contract_supervisor_name' => ['nullable', 'string', 'max:255'],
            'contract_supervisor_phone' => ['nullable', 'string', 'max:20'],
            'contract_drawn_by_name' => ['nullable', 'string', 'max:255'],
        ]);

        $userId = Auth::id();
        foreach ($data as $key => $value) {
            LandlordSetting::set($userId, $key, (string) $value);
        }

        session()->flash('status', 'Contract letterhead settings saved.');
    }

    public function saveRenewalPolicy(): void
    {
        $data = $this->validate([
            'renewal_review_cycle_years' => ['required', 'in:1,2'],
        ]);

        LandlordSetting::set(Auth::id(), 'renewal_review_cycle_years', $data['renewal_review_cycle_years']);

        session()->flash('status', 'Tenancy renewal policy saved.');
    }

    /**
     * Distinct from suspension (LandlordSuspensionService, admin-driven) —
     * this is the landlord's own decision, never deletes a property,
     * tenancy, contract or financial record, and is blocked outright while
     * any of that is still genuinely active or unresolved.
     */
    public function closeAccount(Logout $logout): void
    {
        $this->closureBlockers = app(AccountClosureService::class)->closeLandlordAccount(Auth::user());

        if ($this->closureBlockers) {
            return;
        }

        $logout();
        $this->redirect('/', navigate: true);
    }

    public function render()
    {
        $wallet = app(SmsWalletService::class);

        return view('livewire.settings.index', [
            'smsWalletBalance' => $wallet->balance(Auth::id()),
            'smsWalletRate' => $wallet->rate(),
        ]);
    }
}
