<?php

namespace App\Livewire\Tenant\Utilities;

use App\Models\LandlordSetting;
use App\Models\Tenancy;
use App\Models\UtilityAccount;
use App\Models\UtilityBalanceSubmission;
use App\Models\UtilityMeterReading;
use App\Models\UtilityTenantAllocation;
use App\Models\UtilityWaterPaymentReport;
use App\Services\UtilityAccountSubmissionService;
use App\Services\UtilityBalanceReportingService;
use App\Services\UtilityWaterService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Tenant-facing Utilities hub — Utilities Phase 3/4. One page, several
 * sections, mirroring MyTenancy's own shape (several small forms against
 * one current tenancy) rather than splitting electricity/water/account-
 * submission into separate routes.
 *
 * Every write action re-resolves the current tenancy and the specific
 * account/submission/reading through its owning Policy — never trusts
 * that an id in the request actually belongs to this tenant (see
 * UtilityAccountPolicy::submitAsTenant() and the sibling abilities on the
 * other Utilities policies).
 */
#[Layout('layouts.tenant')]
class Index extends Component
{
    use WithFileUploads;

    // Electricity account-number submission
    public bool $showAccountNumberForm = false;

    public string $account_number_input = '';

    public $account_number_evidence;

    // KPLC balance submission
    public bool $showBalanceForm = false;

    public string $balance_amount = '';

    public string $balance_checked_at = '';

    public string $balance_reference = '';

    public $balance_evidence;

    // Mark as Paid — a focused, payment-intent variant of the same balance
    // submission above (see UtilityBalanceReportingService::submit()'s
    // $paymentConfirmed flag), not a separate workflow or model.
    public bool $showMarkAsPaidForm = false;

    public bool $markPaid_confirmed = false;

    public string $markPaid_balance_amount = '0.00';

    public string $markPaid_reference = '';

    public $markPaid_evidence;

    // Water meter reading submission
    public bool $showReadingForm = false;

    public string $reading_value = '';

    public string $reading_date = '';

    public $reading_evidence;

    // Water Mark as Paid — against one specific UtilityTenantAllocation
    // (covers individual, shared and landlord-managed alike, since all
    // three now produce an allocation via UtilityWaterService::recordBill()).
    public ?int $waterMarkPaidAllocationId = null;

    public string $waterMarkPaid_amount = '';

    public string $waterMarkPaid_date = '';

    public string $waterMarkPaid_reference = '';

    public $waterMarkPaid_evidence;

    private function currentTenancy(): Tenancy
    {
        $tenancy = Auth::user()->tenant?->currentTenancy();
        $tenancy?->load('house.block.property');
        abort_if(! $tenancy, 404);

        return $tenancy;
    }

    /** Individual: this house's own account. Shared/landlord-managed: whichever account's current space membership includes this house. Null if the house is plain 'included' (nothing to track) or genuinely not configured yet. */
    private function resolveAccountFor(Tenancy $tenancy, string $utilityType): ?UtilityAccount
    {
        $individual = UtilityAccount::where('utility_type', $utilityType)
            ->where('arrangement', 'individual')
            ->where('house_id', $tenancy->house_id)
            ->whereNull('superseded_by_id')
            ->first();

        if ($individual) {
            return $individual;
        }

        // Deliberately not whereHas('spaces', fn ($q) => ...->wherePivotNull(...)) —
        // wherePivotNull() doesn't apply correctly inside a whereHas()
        // closure (it silently matches nothing rather than erroring,
        // confirmed by direct testing); querying the pivot table first and
        // filtering by id is simple and actually correct.
        $accountIds = DB::table('utility_account_spaces')
            ->where('house_id', $tenancy->house_id)
            ->whereNull('effective_to')
            ->pluck('utility_account_id');

        return UtilityAccount::whereIn('id', $accountIds)
            ->where('utility_type', $utilityType)
            ->whereIn('arrangement', ['shared', 'landlord_managed'])
            ->whereNull('superseded_by_id')
            ->first();
    }

    public function openAccountNumberForm(): void
    {
        $this->account_number_input = '';
        $this->account_number_evidence = null;
        $this->showAccountNumberForm = true;
    }

    public function cancelAccountNumberForm(): void
    {
        $this->reset(['account_number_input', 'account_number_evidence', 'showAccountNumberForm']);
    }

    public function submitAccountNumber(): void
    {
        $tenancy = $this->currentTenancy();
        $account = $this->resolveAccountFor($tenancy, 'electricity');

        abort_if(! $account, 404);
        $this->authorize('submitAsTenant', $account);

        $data = $this->validate([
            // Basic sanity check only — digits, plausible length — never a
            // claim that the account exists at KPLC (no authorised
            // bill-enquiry provider is available to check that against;
            // see the Phase 6 feasibility report).
            'account_number_input' => ['required', 'string', 'max:255', 'regex:/^[0-9]{5,20}$/'],
            'account_number_evidence' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
        ], [
            'account_number_input.regex' => 'KPLC account numbers must be 5-20 digits.',
        ]);

        app(UtilityAccountSubmissionService::class)->submit(
            $account, $tenancy, $data['account_number_input'], Auth::id(), $this->account_number_evidence ?: null,
        );

        $this->cancelAccountNumberForm();
        session()->flash('status', 'Your account number was submitted — your landlord will review it.');
    }

    public function openBalanceForm(): void
    {
        $this->balance_amount = '';
        $this->balance_checked_at = now()->toDateString();
        $this->balance_reference = '';
        $this->balance_evidence = null;
        $this->showBalanceForm = true;
    }

    public function cancelBalanceForm(): void
    {
        $this->reset(['balance_amount', 'balance_checked_at', 'balance_reference', 'balance_evidence', 'showBalanceForm']);
    }

    public function submitBalance(): void
    {
        $tenancy = $this->currentTenancy();
        $account = $this->resolveAccountFor($tenancy, 'electricity');

        abort_if(! $account, 404);
        $this->authorize('submit', [UtilityBalanceSubmission::class, $account]);

        $data = $this->validate([
            'balance_amount' => ['required', 'numeric', 'min:0', 'max:999999'],
            'balance_checked_at' => ['required', 'date', 'before_or_equal:today'],
            'balance_reference' => ['nullable', 'string', 'max:255'],
            'balance_evidence' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
        ]);

        app(UtilityBalanceReportingService::class)->submit(
            $account, $tenancy, (float) $data['balance_amount'], $data['balance_checked_at'], Auth::id(),
            $data['balance_reference'] ?: null, $this->balance_evidence ?: null,
        );

        $this->cancelBalanceForm();
        session()->flash('status', 'Your KPLC balance was reported.');
    }

    public function openMarkAsPaidForm(): void
    {
        $this->markPaid_confirmed = false;
        $this->markPaid_balance_amount = '0.00';
        $this->markPaid_reference = '';
        $this->markPaid_evidence = null;
        $this->showMarkAsPaidForm = true;
    }

    public function cancelMarkAsPaidForm(): void
    {
        $this->reset(['markPaid_confirmed', 'markPaid_balance_amount', 'markPaid_reference', 'markPaid_evidence', 'showMarkAsPaidForm']);
    }

    /**
     * Same underlying submission as submitBalance() above — just the
     * payment-confirmation entry point, defaulting to a cleared balance.
     * Never marks anything "paid"/"verified"/"settled" itself; it only
     * records what the tenant says and notifies the landlord, exactly like
     * every other tenant-reported figure in this app.
     */
    public function submitMarkAsPaid(): void
    {
        $tenancy = $this->currentTenancy();
        $account = $this->resolveAccountFor($tenancy, 'electricity');

        abort_if(! $account, 404);
        $this->authorize('submit', [UtilityBalanceSubmission::class, $account]);

        $data = $this->validate([
            'markPaid_confirmed' => ['accepted'],
            'markPaid_balance_amount' => ['required', 'numeric', 'min:0', 'max:999999'],
            'markPaid_reference' => ['nullable', 'string', 'max:255'],
            'markPaid_evidence' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
        ], [
            'markPaid_confirmed.accepted' => 'Please confirm that you have paid Kenya Power.',
        ]);

        app(UtilityBalanceReportingService::class)->submit(
            $account, $tenancy, (float) $data['markPaid_balance_amount'], now()->toDateString(), Auth::id(),
            $data['markPaid_reference'] ?: null, $this->markPaid_evidence ?: null, true,
        );

        $this->cancelMarkAsPaidForm();
        session()->flash('status', 'Thanks — your payment update was recorded.');
    }

    public function openReadingForm(): void
    {
        $this->reading_value = '';
        $this->reading_date = now()->toDateString();
        $this->reading_evidence = null;
        $this->showReadingForm = true;
    }

    public function cancelReadingForm(): void
    {
        $this->reset(['reading_value', 'reading_date', 'reading_evidence', 'showReadingForm']);
    }

    public function submitReading(): void
    {
        $tenancy = $this->currentTenancy();
        $account = $this->resolveAccountFor($tenancy, 'water');

        abort_if(! $account, 404);
        $this->authorize('submit', [UtilityMeterReading::class, $account]);

        $data = $this->validate([
            'reading_value' => ['required', 'numeric', 'min:0', 'max:999999'],
            'reading_date' => ['required', 'date', 'before_or_equal:today'],
            'reading_evidence' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
        ]);

        app(UtilityWaterService::class)->submitReading(
            $account, $tenancy, (float) $data['reading_value'], $data['reading_date'], Auth::id(), $this->reading_evidence ?: null,
        );

        $this->cancelReadingForm();
        session()->flash('status', 'Your meter reading was submitted.');
    }

    public function openWaterMarkAsPaidForm(int $allocationId): void
    {
        $tenancy = $this->currentTenancy();
        $allocation = UtilityTenantAllocation::where('tenancy_id', $tenancy->id)->findOrFail($allocationId);
        $this->authorize('submit', [UtilityWaterPaymentReport::class, $allocation]);

        $this->waterMarkPaidAllocationId = $allocation->id;
        $this->waterMarkPaid_amount = number_format(max($allocation->outstandingBalance(), 0), 2, '.', '');
        $this->waterMarkPaid_date = now()->toDateString();
        $this->waterMarkPaid_reference = '';
        $this->waterMarkPaid_evidence = null;
    }

    public function cancelWaterMarkAsPaidForm(): void
    {
        $this->reset(['waterMarkPaidAllocationId', 'waterMarkPaid_amount', 'waterMarkPaid_date', 'waterMarkPaid_reference', 'waterMarkPaid_evidence']);
    }

    /**
     * Only ever creates a UtilityWaterPaymentReport — never touches
     * UtilityAllocationSettlement/outstandingBalance() itself. See
     * UtilityWaterPaymentReport's own docblock for why that boundary is
     * structural, not just disciplined query filtering.
     */
    public function submitWaterMarkAsPaid(): void
    {
        $tenancy = $this->currentTenancy();
        $allocation = UtilityTenantAllocation::where('tenancy_id', $tenancy->id)->findOrFail($this->waterMarkPaidAllocationId);
        $this->authorize('submit', [UtilityWaterPaymentReport::class, $allocation]);

        $data = $this->validate([
            'waterMarkPaid_amount' => ['required', 'numeric', 'min:0.01', 'max:999999'],
            'waterMarkPaid_date' => ['required', 'date', 'before_or_equal:today'],
            'waterMarkPaid_reference' => ['nullable', 'string', 'max:255'],
            'waterMarkPaid_evidence' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
        ]);

        app(UtilityWaterService::class)->reportPayment(
            $allocation, $tenancy, (float) $data['waterMarkPaid_amount'], $data['waterMarkPaid_date'], Auth::id(),
            $data['waterMarkPaid_reference'] ?: null, $this->waterMarkPaid_evidence ?: null,
        );

        $this->cancelWaterMarkAsPaidForm();
        session()->flash('status', 'Thanks — your water payment update was recorded.');
    }

    public function render()
    {
        $tenancy = Auth::user()->tenant?->currentTenancy();
        $tenancy?->load('house.block.property');

        $electricityAccount = $tenancy ? $this->resolveAccountFor($tenancy, 'electricity') : null;
        $waterAccount = $tenancy ? $this->resolveAccountFor($tenancy, 'water') : null;

        $lastReading = ($tenancy && $waterAccount && $waterAccount->arrangement === 'individual')
            ? UtilityMeterReading::where('utility_account_id', $waterAccount->id)
                ->where('tenancy_id', $tenancy->id)->latest('id')->first()
            : null;

        $nextWaterReadingDue = ($tenancy && $waterAccount && $waterAccount->arrangement === 'individual')
            ? ($lastReading
                ? $lastReading->reading_date->copy()->addDays(
                    (int) LandlordSetting::get($tenancy->house->block->property->landlord_id, 'water_reading_reminder_period_days', '30')
                )
                : now()->startOfDay())
            : null;

        return view('livewire.tenant.utilities.index', [
            'tenancy' => $tenancy,
            'electricityAccount' => $electricityAccount,
            'electricityArrangementLabel' => $tenancy ? $tenancy->house->electricity_arrangement : null,
            'waterAccount' => $waterAccount,
            'waterArrangementLabel' => $tenancy ? $tenancy->house->water_arrangement : null,
            // "Latest" is the most recently *submitted* report (ordered by
            // id, not the user-entered checked_at date) — see
            // UtilityBalanceReportingService::submit()'s own note on why
            // submission order, not a self-reported date, decides what's
            // current.
            'latestBalanceSubmission' => ($electricityAccount && $tenancy)
                ? UtilityBalanceSubmission::where('utility_account_id', $electricityAccount->id)
                    ->where('tenancy_id', $tenancy->id)->latest('id')->first()
                : null,
            'balanceHistory' => ($electricityAccount && $tenancy)
                ? UtilityBalanceSubmission::where('utility_account_id', $electricityAccount->id)
                    ->where('tenancy_id', $tenancy->id)->latest('checked_at')->latest('id')->get()
                : collect(),
            'readingHistory' => $waterAccount
                ? UtilityMeterReading::where('utility_account_id', $waterAccount->id)
                    ->where('tenancy_id', $tenancy->id)->latest('reading_date')->get()
                : collect(),
            'nextWaterReadingDue' => $nextWaterReadingDue,
            'waterAllocations' => $tenancy
                ? UtilityTenantAllocation::where('tenancy_id', $tenancy->id)
                    ->with(['settlements', 'paymentReports' => fn ($q) => $q->latest('id')])
                    ->latest('period_start')->get()
                : collect(),
        ]);
    }
}
