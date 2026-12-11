<?php

namespace App\Livewire\Utilities;

use App\Models\Block;
use App\Models\House;
use App\Models\Property;
use App\Models\UtilityAccount;
use App\Models\UtilityAllocationSettlement;
use App\Models\UtilityBalanceSubmission;
use App\Models\UtilityBillRetrieval;
use App\Models\UtilityMasterBill;
use App\Models\UtilityMeterReading;
use App\Models\UtilityTenantAllocation;
use App\Models\UtilityWaterPaymentReport;
use App\Services\FeatureEntitlementService;
use App\Services\UtilityAccountSubmissionService;
use App\Services\UtilityBalanceReportingService;
use App\Services\UtilityWaterService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Landlord/manager-facing utility account configuration — Utilities Phase 2.
 * Deliberately one component rather than a separate create/edit/manage-
 * spaces page each, mirroring Settings\Index's single-page, several-
 * sections shape: everything here is a small, focused action against one
 * UtilityAccount, not enough distinct surface to justify splitting into
 * several routes.
 *
 * Every action re-verifies the Phase 1 Policy itself — the UI hides a
 * button a user isn't allowed to click, but that's convenience, not the
 * boundary; abort_unless()/authorize() below is what actually stops a
 * crafted request with someone else's account id.
 */
#[Layout('layouts.admin')]
class Index extends Component
{
    #[Url]
    public string $tab = 'accounts';

    #[Url]
    public string $propertyFilter = 'all';

    #[Url]
    public string $utilityTypeFilter = 'all';

    #[Url]
    public bool $showInactive = false;

    // Create-account form
    public bool $showCreateForm = false;

    public ?int $new_property_id = null;

    public ?int $new_block_id = null;

    public ?int $new_house_id = null;

    public string $new_utility_type = 'electricity';

    public string $new_arrangement = 'individual';

    public string $new_provider = '';

    // Complete-setup / routine-edit inline form
    public ?int $editingAccountId = null;

    public string $edit_account_or_meter_number = '';

    public string $edit_provider = '';

    // Manage-spaces panel
    public ?int $managingSpacesAccountId = null;

    /** @var array<int> */
    public array $spaces_selected_house_ids = [];

    // Supersede form
    public ?int $supersedingAccountId = null;

    public string $supersede_account_or_meter_number = '';

    public string $supersede_reason = '';

    // Electricity tab — reviewing a tenant-submitted account number
    public ?int $reviewingAccountNumberId = null;

    public string $account_reject_reason = '';

    // Electricity tab — reviewing a tenant-submitted KPLC balance
    public ?int $reviewingSubmissionId = null;

    public string $submission_dispute_reason = '';

    // Water tab — recording a reading on a tenant's behalf
    public bool $showRecordReadingForm = false;

    public ?int $reading_account_id = null;

    public string $reading_value_input = '';

    public string $reading_date_input = '';

    // Water tab — reviewing a tenant-submitted reading
    public ?int $reviewingReadingId = null;

    public string $reading_dispute_reason = '';

    // Water tab — recording a master bill
    public bool $showRecordBillForm = false;

    public ?int $bill_account_id = null;

    public string $bill_period_start = '';

    public string $bill_period_end = '';

    public string $bill_total_amount = '';

    public string $bill_meter_start = '';

    public string $bill_meter_end = '';

    public string $bill_allocation_method = 'equal_split';

    /** @var array<int, string> house_id => amount, for allocation_method='manual' */
    public array $bill_manual_amounts = [];

    /** @var array<int, string> house_id => weight, for allocation_method='consumption_proportional' */
    public array $bill_consumption_weights = [];

    // Water tab — recording a settlement
    public ?int $settlingAllocationId = null;

    public string $settlement_amount = '';

    public string $settlement_date = '';

    public string $settlement_notes = '';

    // Water tab — reviewing a tenant-submitted water payment report
    public ?int $reviewingWaterPaymentReportId = null;

    public string $water_payment_dispute_reason = '';

    public function mount(): void
    {
        abort_unless(Auth::user()->hasManagerPermission('utilities.view'), 403);
    }

    private function accessibleAccounts()
    {
        $query = UtilityAccount::accessibleBy(Auth::user())
            ->with(['property', 'block', 'house', 'verifiedBy', 'createdBy', 'supersededBy']);

        if (! $this->showInactive) {
            $query->where('status', '!=', 'inactive');
        }

        if ($this->propertyFilter !== 'all') {
            $query->where('property_id', (int) $this->propertyFilter);
        }

        if ($this->utilityTypeFilter !== 'all') {
            $query->where('utility_type', $this->utilityTypeFilter);
        }

        return $query->orderByDesc('created_at')->get();
    }

    /** Houses marked 'shared' with no UtilityAccount covering them yet — same rule as the CLI advisory, scoped to what this user can see. */
    private function unconfiguredSharedHouses()
    {
        $accessibleProperties = Property::accessibleBy(Auth::user())->pluck('id');

        $coveredHouseIds = UtilityAccount::whereIn('property_id', $accessibleProperties)
            ->where('arrangement', 'shared')
            ->with('activeSpaces:houses.id')
            ->get()
            ->pluck('activeSpaces')->flatten()->pluck('id')->unique();

        return House::query()
            ->whereHas('block', fn ($q) => $q->whereIn('property_id', $accessibleProperties))
            ->where(fn ($q) => $q->where('electricity_arrangement', 'shared')->orWhere('water_arrangement', 'shared'))
            ->whereNotIn('id', $coveredHouseIds)
            ->with('block.property')
            ->get();
    }

    public function startCreate(): void
    {
        $this->authorize('create', UtilityAccount::class);

        $this->showCreateForm = true;
        $this->new_property_id = null;
        $this->new_block_id = null;
        $this->new_house_id = null;
        $this->new_utility_type = 'electricity';
        $this->new_arrangement = 'individual';
        $this->new_provider = '';
    }

    public function cancelCreate(): void
    {
        $this->showCreateForm = false;
    }

    /**
     * utilities.manage (Starter+) gates the management actions below, not
     * viewing this page — existing accounts and historical bills/readings
     * must stay visible at every tier, so this is checked inline on each
     * actual write action rather than at the route level.
     */
    private function assertUtilitiesManagementAllowed(): bool
    {
        $landlordId = Auth::user()->landlordId();

        if ($landlordId && app(FeatureEntitlementService::class)->isRestricted('utilities.manage', $landlordId)) {
            session()->flash('status', 'Utility management requires a Starter plan or higher. Upgrade your plan to continue.');

            return false;
        }

        return true;
    }

    public function createAccount(): void
    {
        $this->authorize('create', UtilityAccount::class);

        if (! $this->assertUtilitiesManagementAllowed()) {
            return;
        }

        $data = $this->validate([
            'new_property_id' => ['required', Rule::exists('properties', 'id')],
            'new_block_id' => ['nullable', Rule::exists('blocks', 'id')],
            'new_house_id' => ['nullable', 'required_if:new_arrangement,individual', Rule::exists('houses', 'id')],
            'new_utility_type' => ['required', Rule::in(UtilityAccount::UTILITY_TYPES)],
            'new_arrangement' => ['required', Rule::in(UtilityAccount::ARRANGEMENTS)],
            'new_provider' => ['nullable', 'string', 'max:255'],
        ]);

        if (! Property::accessibleBy(Auth::user())->whereKey($data['new_property_id'])->exists()) {
            abort(403);
        }

        // Block/house must actually belong to the chosen property — never
        // trust that a crafted combination of otherwise-valid-looking ids
        // is internally consistent.
        if ($data['new_block_id'] && ! Block::where('id', $data['new_block_id'])->where('property_id', $data['new_property_id'])->exists()) {
            $this->addError('new_block_id', 'That block does not belong to the selected property.');

            return;
        }

        if ($data['new_house_id'] && ! House::where('id', $data['new_house_id'])->whereHas('block', fn ($q) => $q->where('property_id', $data['new_property_id']))->exists()) {
            $this->addError('new_house_id', 'That house does not belong to the selected property.');

            return;
        }

        $account = UtilityAccount::create([
            'property_id' => $data['new_property_id'],
            'block_id' => $data['new_block_id'] ?: null,
            'house_id' => $data['new_arrangement'] === 'individual' ? $data['new_house_id'] : null,
            'utility_type' => $data['new_utility_type'],
            'arrangement' => $data['new_arrangement'],
            'provider' => $data['new_provider'] ?: null,
            'status' => 'pending_setup',
            'effective_from' => now()->toDateString(),
            'created_by' => Auth::id(),
        ]);

        $this->showCreateForm = false;

        // A freshly created shared account has no covered spaces yet —
        // open the same panel used to adjust an existing one, rather than
        // a separate first-time-only flow.
        if ($account->arrangement === 'shared') {
            $this->startManageSpaces($account->id);
        }

        session()->flash('status', 'Utility account created.');
    }

    /**
     * Basic sanity check only (digits, plausible length) — this can never
     * confirm an account actually exists at KPLC, since no authorised
     * bill-enquiry provider is available to check it against (see the
     * Phase 6 feasibility report). Electricity accounts in this app are
     * always KPLC; water accounts have no equivalent official format to
     * check, so they're left unrestricted beyond length.
     */
    private function accountNumberRules(UtilityAccount $account): array
    {
        $rules = ['nullable', 'string', 'max:255'];

        if ($account->utility_type === 'electricity') {
            $rules[] = 'regex:/^[0-9]{5,20}$/';
        }

        return $rules;
    }

    public function startEdit(int $accountId): void
    {
        $account = UtilityAccount::accessibleBy(Auth::user())->findOrFail($accountId);
        $this->authorize('update', $account);

        $this->editingAccountId = $account->id;
        $this->edit_account_or_meter_number = (string) $account->account_or_meter_number;
        $this->edit_provider = (string) $account->provider;
    }

    public function cancelEdit(): void
    {
        $this->editingAccountId = null;
    }

    public function saveEdit(): void
    {
        $account = UtilityAccount::accessibleBy(Auth::user())->findOrFail($this->editingAccountId);
        $this->authorize('update', $account);

        if (! $this->assertUtilitiesManagementAllowed()) {
            return;
        }

        $data = $this->validate([
            'edit_account_or_meter_number' => $this->accountNumberRules($account),
            'edit_provider' => ['nullable', 'string', 'max:255'],
        ], [
            'edit_account_or_meter_number.regex' => 'KPLC account numbers must be 5-20 digits — this only checks the format, not that the account exists.',
        ]);

        // The model's own saving guard (see UtilityAccount::booted()) is the
        // real protection against overwriting an already-established,
        // verified/historical number — this never bypasses it.
        $account->update([
            'account_or_meter_number' => $data['edit_account_or_meter_number'] ?: null,
            'provider' => $data['edit_provider'] ?: null,
            'account_number_source' => filled($data['edit_account_or_meter_number']) ? 'landlord_entered' : null,
            'status' => filled($data['edit_account_or_meter_number']) && $account->status === 'pending_setup' ? 'active' : $account->status,
        ]);

        $this->editingAccountId = null;
        session()->flash('status', 'Utility account updated.');
    }

    public function verifyAccount(int $accountId): void
    {
        $account = UtilityAccount::accessibleBy(Auth::user())->findOrFail($accountId);
        $this->authorize('update', $account);

        if (blank($account->account_or_meter_number)) {
            $this->addError('verify', 'Enter an account or meter number before marking it verified.');

            return;
        }

        $account->update([
            'account_number_verified_at' => now(),
            'verified_by' => Auth::id(),
        ]);

        session()->flash('status', 'Account marked verified.');
    }

    public function startManageSpaces(int $accountId): void
    {
        $account = UtilityAccount::accessibleBy(Auth::user())->findOrFail($accountId);
        $this->authorize('manageSpaces', $account);

        $this->managingSpacesAccountId = $account->id;
        $this->spaces_selected_house_ids = $account->activeSpaces()->pluck('houses.id')->all();
    }

    public function cancelManageSpaces(): void
    {
        $this->managingSpacesAccountId = null;
    }

    /** @return \Illuminate\Support\Collection<int, House> Candidate houses — same property as the account, never the whole platform. */
    public function candidateSpacesFor(UtilityAccount $account)
    {
        return House::query()
            ->whereHas('block', fn ($q) => $q->where('property_id', $account->property_id))
            ->orderBy('house_number')
            ->get();
    }

    public function saveSpaces(): void
    {
        $account = UtilityAccount::accessibleBy(Auth::user())->findOrFail($this->managingSpacesAccountId);
        $this->authorize('manageSpaces', $account);

        if (! $this->assertUtilitiesManagementAllowed()) {
            return;
        }

        $currentIds = $account->activeSpaces()->pluck('houses.id');
        $selectedIds = collect($this->spaces_selected_house_ids)->map(fn ($id) => (int) $id);

        $validHouseIds = House::whereHas('block', fn ($q) => $q->where('property_id', $account->property_id))
            ->pluck('id');
        $selectedIds = $selectedIds->intersect($validHouseIds);

        foreach ($selectedIds->diff($currentIds) as $houseId) {
            $account->addSpace(House::findOrFail($houseId));
        }

        foreach ($currentIds->diff($selectedIds) as $houseId) {
            $account->removeSpace(House::findOrFail($houseId));
        }

        $this->managingSpacesAccountId = null;
        session()->flash('status', 'Shared account coverage updated.');
    }

    public function startSupersede(int $accountId): void
    {
        $account = UtilityAccount::accessibleBy(Auth::user())->findOrFail($accountId);
        $this->authorize('supersede', $account);

        $this->supersedingAccountId = $account->id;
        $this->supersede_account_or_meter_number = '';
        $this->supersede_reason = '';
    }

    public function cancelSupersede(): void
    {
        $this->supersedingAccountId = null;
    }

    public function supersedeAccount(): void
    {
        $account = UtilityAccount::accessibleBy(Auth::user())->findOrFail($this->supersedingAccountId);
        $this->authorize('supersede', $account);

        $data = $this->validate([
            'supersede_account_or_meter_number' => $this->accountNumberRules($account),
            'supersede_reason' => ['required', 'string', 'max:500'],
        ], [
            'supersede_account_or_meter_number.regex' => 'KPLC account numbers must be 5-20 digits — this only checks the format, not that the account exists.',
        ]);

        $account->supersede([
            'account_or_meter_number' => $data['supersede_account_or_meter_number'] ?: null,
            'account_number_source' => filled($data['supersede_account_or_meter_number']) ? 'landlord_entered' : null,
        ], $data['supersede_reason'], Auth::id());

        $this->supersedingAccountId = null;
        session()->flash('status', 'Account superseded — the replacement is pending setup.');
    }

    // ===================== Electricity tab =====================

    private function pendingAccountSubmissions()
    {
        return UtilityAccount::accessibleBy(Auth::user())
            ->where('utility_type', 'electricity')
            ->where('account_number_source', 'tenant_submitted')
            ->whereNull('account_number_verified_at')
            ->with('house.currentTenancy.tenant')
            ->get();
    }

    /** Flags each row with is_latest_report — the most recent (by id) submission per account+tenancy pair — so the view can distinguish the current figure from history without a second query per row. */
    private function balanceSubmissions()
    {
        $submissions = UtilityBalanceSubmission::whereHas('utilityAccount', fn ($q) => $q->accessibleBy(Auth::user()))
            ->with(['utilityAccount.house', 'tenancy.tenant'])
            ->latest('checked_at')
            ->latest('id')
            ->get();

        $latestIdByGroup = $submissions->groupBy(fn ($s) => $s->utility_account_id.'|'.$s->tenancy_id)
            ->map(fn ($group) => $group->max('id'));

        $submissions->each(function (UtilityBalanceSubmission $submission) use ($latestIdByGroup) {
            $submission->is_latest_report = $latestIdByGroup->get($submission->utility_account_id.'|'.$submission->tenancy_id) === $submission->id;
        });

        return $submissions;
    }

    /** Individual electricity accounts with a current tenancy and no submission within the configured reporting period — the same rule SendUtilityBalanceReminders uses, surfaced here instead of waiting for a landlord to notice nothing arrived. */
    private function missingBalanceSubmissions()
    {
        $today = now()->startOfDay();

        return UtilityAccount::accessibleBy(Auth::user())
            ->where('utility_type', 'electricity')
            ->where('arrangement', 'individual')
            ->where('status', 'active')
            ->whereNotNull('account_or_meter_number')
            ->whereNotNull('house_id')
            ->with('house.currentTenancy.tenant', 'house.block.property')
            ->get()
            ->filter(function (UtilityAccount $account) use ($today) {
                $tenancy = $account->house?->currentTenancy;
                if (! $tenancy) {
                    return false;
                }

                $landlordId = $account->house->block->property->landlord_id;
                $periodDays = (int) \App\Models\LandlordSetting::get($landlordId, 'kplc_reporting_period_days', '30');

                $last = $account->balanceSubmissions()->where('tenancy_id', $tenancy->id)->latest('id')->first();

                if ($last && (float) $last->reported_balance === 0.0) {
                    $newerOutstandingBill = \App\Models\UtilityBillRetrieval::where('utility_account_id', $account->id)
                        ->where('status', 'success')
                        ->where('outstanding_amount', '>', 0)
                        ->where('created_at', '>', $last->created_at)
                        ->exists();

                    if (! $newerOutstandingBill) {
                        return false;
                    }
                }

                return ! $last || $today->diffInDays($last->checked_at, false) * -1 >= $periodDays;
            });
    }

    public function startReviewAccountNumber(int $accountId): void
    {
        $account = UtilityAccount::accessibleBy(Auth::user())->findOrFail($accountId);
        $this->authorize('reviewSubmission', $account);

        $this->reviewingAccountNumberId = $account->id;
        $this->account_reject_reason = '';
    }

    public function cancelReviewAccountNumber(): void
    {
        $this->reviewingAccountNumberId = null;
    }

    public function verifyAccountNumber(int $accountId): void
    {
        $account = UtilityAccount::accessibleBy(Auth::user())->findOrFail($accountId);
        $this->authorize('reviewSubmission', $account);

        app(UtilityAccountSubmissionService::class)->verify($account, Auth::id());

        $this->reviewingAccountNumberId = null;
        session()->flash('status', 'Account number verified.');
    }

    public function rejectAccountNumber(): void
    {
        $account = UtilityAccount::accessibleBy(Auth::user())->findOrFail($this->reviewingAccountNumberId);
        $this->authorize('reviewSubmission', $account);

        $data = $this->validate(['account_reject_reason' => ['required', 'string', 'max:500']]);

        app(UtilityAccountSubmissionService::class)->reject($account, Auth::id(), $data['account_reject_reason']);

        $this->reviewingAccountNumberId = null;
        session()->flash('status', 'Submission declined — the tenant has been notified.');
    }

    public function acknowledgeSubmission(int $submissionId): void
    {
        $submission = UtilityBalanceSubmission::whereHas('utilityAccount', fn ($q) => $q->accessibleBy(Auth::user()))->findOrFail($submissionId);
        $this->authorize('review', $submission);

        app(UtilityBalanceReportingService::class)->acknowledge($submission, Auth::id());

        session()->flash('status', 'Balance report acknowledged.');
    }

    public function startDisputeSubmission(int $submissionId): void
    {
        $submission = UtilityBalanceSubmission::whereHas('utilityAccount', fn ($q) => $q->accessibleBy(Auth::user()))->findOrFail($submissionId);
        $this->authorize('review', $submission);

        $this->reviewingSubmissionId = $submission->id;
        $this->submission_dispute_reason = '';
    }

    public function cancelDisputeSubmission(): void
    {
        $this->reviewingSubmissionId = null;
    }

    public function disputeSubmission(): void
    {
        $submission = UtilityBalanceSubmission::whereHas('utilityAccount', fn ($q) => $q->accessibleBy(Auth::user()))->findOrFail($this->reviewingSubmissionId);
        $this->authorize('review', $submission);

        $data = $this->validate(['submission_dispute_reason' => ['required', 'string', 'max:500']]);

        app(UtilityBalanceReportingService::class)->dispute($submission, Auth::id(), $data['submission_dispute_reason']);

        $this->reviewingSubmissionId = null;
        session()->flash('status', 'Balance report disputed — the tenant has been notified.');
    }

    // ===================== Water tab =====================

    /** @var array<string, \Illuminate\Database\Eloquent\Closure|array> Eager-load shape shared by both individual and shared/landlord-managed accounts — both now go through the same recordBill()/allocation pipeline (individual via 'individual_direct'), so both need the same bills+allocations+settlements+payment-reports depth for the shared water-bills-list partial. */
    private function waterAccountBillsEagerLoad(): array
    {
        return [
            'masterBills' => fn ($q) => $q->latest('billing_period_start'),
            'masterBills.allocations.tenancy.tenant',
            'masterBills.allocations.settlements',
            'masterBills.allocations.paymentReports' => fn ($q) => $q->latest('id'),
        ];
    }

    private function individualWaterAccounts()
    {
        return UtilityAccount::accessibleBy(Auth::user())
            ->where('utility_type', 'water')->where('arrangement', 'individual')
            ->with(array_merge(['house', 'meterReadings' => fn ($q) => $q->latest('reading_date')], $this->waterAccountBillsEagerLoad()))
            ->get();
    }

    private function sharedWaterAccounts()
    {
        return UtilityAccount::accessibleBy(Auth::user())
            ->where('utility_type', 'water')->whereIn('arrangement', ['shared', 'landlord_managed'])
            ->with(array_merge(['activeSpaces'], $this->waterAccountBillsEagerLoad()))
            ->get();
    }

    private function pendingReadingReviews()
    {
        return UtilityMeterReading::whereHas('utilityAccount', fn ($q) => $q->accessibleBy(Auth::user()))
            ->where('submission_source', 'tenant_submitted')
            ->where('verification_status', 'tenant_reported')
            ->with('utilityAccount.house', 'tenancy.tenant')
            ->get();
    }

    /** Flags each row with is_latest_report — the most recent (by id) report per allocation — mirroring balanceSubmissions()'s own pattern. */
    private function waterPaymentReports()
    {
        $reports = UtilityWaterPaymentReport::whereHas('allocation.masterBill.utilityAccount', fn ($q) => $q->accessibleBy(Auth::user()))
            ->with(['allocation.tenancy.tenant', 'allocation.house'])
            ->latest('payment_date')
            ->latest('id')
            ->get();

        $latestIdByAllocation = $reports->groupBy('utility_tenant_allocation_id')
            ->map(fn ($group) => $group->max('id'));

        $reports->each(function (UtilityWaterPaymentReport $report) use ($latestIdByAllocation) {
            $report->is_latest_report = $latestIdByAllocation->get($report->utility_tenant_allocation_id) === $report->id;
        });

        return $reports;
    }

    public function startDisputeWaterPaymentReport(int $reportId): void
    {
        $report = UtilityWaterPaymentReport::accessibleBy(Auth::user())->findOrFail($reportId);
        $this->authorize('review', $report);

        $this->reviewingWaterPaymentReportId = $report->id;
        $this->water_payment_dispute_reason = '';
    }

    public function cancelDisputeWaterPaymentReport(): void
    {
        $this->reviewingWaterPaymentReportId = null;
    }

    public function acknowledgeWaterPaymentReport(int $reportId): void
    {
        $report = UtilityWaterPaymentReport::accessibleBy(Auth::user())->findOrFail($reportId);
        $this->authorize('review', $report);

        app(UtilityWaterService::class)->acknowledgePaymentReport($report, Auth::id());

        session()->flash('status', 'Water payment report acknowledged.');
    }

    public function disputeWaterPaymentReport(): void
    {
        $report = UtilityWaterPaymentReport::accessibleBy(Auth::user())->findOrFail($this->reviewingWaterPaymentReportId);
        $this->authorize('review', $report);

        $data = $this->validate(['water_payment_dispute_reason' => ['required', 'string', 'max:500']]);

        app(UtilityWaterService::class)->disputePaymentReport($report, Auth::id(), $data['water_payment_dispute_reason']);

        $this->reviewingWaterPaymentReportId = null;
        session()->flash('status', 'Water payment report disputed — the tenant has been notified.');
    }

    public function startRecordReading(int $accountId): void
    {
        $account = UtilityAccount::accessibleBy(Auth::user())->findOrFail($accountId);
        $this->authorize('record', UtilityMeterReading::class);

        $this->reading_account_id = $account->id;
        $this->reading_value_input = '';
        $this->reading_date_input = now()->toDateString();
        $this->showRecordReadingForm = true;
    }

    public function cancelRecordReading(): void
    {
        $this->showRecordReadingForm = false;
    }

    public function recordReading(): void
    {
        $account = UtilityAccount::accessibleBy(Auth::user())->findOrFail($this->reading_account_id);
        $this->authorize('record', UtilityMeterReading::class);

        if (! $this->assertUtilitiesManagementAllowed()) {
            return;
        }

        $data = $this->validate([
            'reading_value_input' => ['required', 'numeric', 'min:0', 'max:999999'],
            'reading_date_input' => ['required', 'date', 'before_or_equal:today'],
        ]);

        $tenancy = $account->arrangement === 'individual' ? $account->house?->currentTenancy : null;

        app(UtilityWaterService::class)->recordReading(
            $account, (float) $data['reading_value_input'], $data['reading_date_input'], Auth::id(), $tenancy,
        );

        $this->showRecordReadingForm = false;
        session()->flash('status', 'Reading recorded.');
    }

    public function startReviewReading(int $readingId): void
    {
        $reading = UtilityMeterReading::whereHas('utilityAccount', fn ($q) => $q->accessibleBy(Auth::user()))->findOrFail($readingId);
        $this->authorize('review', $reading);

        $this->reviewingReadingId = $reading->id;
        $this->reading_dispute_reason = '';
    }

    public function cancelReviewReading(): void
    {
        $this->reviewingReadingId = null;
    }

    public function verifyReading(int $readingId): void
    {
        $reading = UtilityMeterReading::whereHas('utilityAccount', fn ($q) => $q->accessibleBy(Auth::user()))->findOrFail($readingId);
        $this->authorize('review', $reading);

        app(UtilityWaterService::class)->reviewReading($reading, Auth::id(), true);

        session()->flash('status', 'Reading verified.');
    }

    public function disputeReading(): void
    {
        $reading = UtilityMeterReading::whereHas('utilityAccount', fn ($q) => $q->accessibleBy(Auth::user()))->findOrFail($this->reviewingReadingId);
        $this->authorize('review', $reading);

        $data = $this->validate(['reading_dispute_reason' => ['required', 'string', 'max:500']]);

        app(UtilityWaterService::class)->reviewReading($reading, Auth::id(), false, $data['reading_dispute_reason']);

        $this->reviewingReadingId = null;
        session()->flash('status', 'Reading disputed — the tenant has been notified.');
    }

    public function startRecordBill(int $accountId): void
    {
        $account = UtilityAccount::accessibleBy(Auth::user())->findOrFail($accountId);
        $this->authorize('record', UtilityMasterBill::class);

        $this->bill_account_id = $account->id;
        $this->bill_period_start = now()->startOfMonth()->toDateString();
        $this->bill_period_end = now()->toDateString();
        $this->bill_total_amount = '';
        $this->bill_meter_start = '';
        $this->bill_meter_end = '';
        $this->bill_allocation_method = $account->arrangement === 'individual' ? 'individual_direct' : 'equal_split';
        $this->bill_manual_amounts = [];
        $this->bill_consumption_weights = [];
        $this->showRecordBillForm = true;
    }

    public function cancelRecordBill(): void
    {
        $this->showRecordBillForm = false;
    }

    /** @return \Illuminate\Support\Collection<int, House> */
    public function coveredHousesForBillForm(): \Illuminate\Support\Collection
    {
        if (! $this->bill_account_id) {
            return collect();
        }

        $account = UtilityAccount::find($this->bill_account_id);

        if (! $account) {
            return collect();
        }

        return $account->arrangement === 'individual'
            ? collect([$account->house])->filter()
            : $account->activeSpaces()->orderBy('house_number')->get();
    }

    public function recordBill(): void
    {
        $account = UtilityAccount::accessibleBy(Auth::user())->findOrFail($this->bill_account_id);
        // Recording a bill decides its allocation method in the same
        // action, so both permissions apply — a manager with only
        // record_bills can log the bill's own facts, but choosing how it's
        // split across tenants additionally needs manage_allocations.
        $this->authorize('record', UtilityMasterBill::class);
        $this->authorize('manageAllocations', UtilityMasterBill::class);

        if (! $this->assertUtilitiesManagementAllowed()) {
            return;
        }

        $data = $this->validate([
            'bill_period_start' => ['required', 'date'],
            'bill_period_end' => ['required', 'date', 'after_or_equal:bill_period_start'],
            'bill_total_amount' => ['required', 'numeric', 'min:0'],
            'bill_meter_start' => ['nullable', 'numeric', 'min:0'],
            'bill_meter_end' => ['nullable', 'numeric', 'min:0'],
            'bill_allocation_method' => ['required', Rule::in(UtilityMasterBill::ALLOCATION_METHODS)],
        ]);

        $manualAmounts = collect($this->bill_manual_amounts)->filter(fn ($v) => $v !== '' && $v !== null)->map(fn ($v) => (float) $v)->all();
        $weights = collect($this->bill_consumption_weights)->filter(fn ($v) => $v !== '' && $v !== null)->map(fn ($v) => (float) $v)->all();

        try {
            app(UtilityWaterService::class)->recordBill(
                $account,
                $data['bill_period_start'],
                $data['bill_period_end'],
                (float) $data['bill_total_amount'],
                $data['bill_meter_start'] !== '' ? (float) $data['bill_meter_start'] : null,
                $data['bill_meter_end'] !== '' ? (float) $data['bill_meter_end'] : null,
                $data['bill_allocation_method'],
                Auth::id(),
                $manualAmounts,
                $weights,
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('bill_total_amount', $e->getMessage());

            return;
        }

        $this->showRecordBillForm = false;
        session()->flash('status', 'Bill recorded.');
    }

    public function startSettle(int $allocationId): void
    {
        $allocation = UtilityTenantAllocation::whereHas('masterBill.utilityAccount', fn ($q) => $q->accessibleBy(Auth::user()))->findOrFail($allocationId);
        $this->authorize('record', UtilityAllocationSettlement::class);

        $this->settlingAllocationId = $allocation->id;
        $this->settlement_amount = '';
        $this->settlement_date = now()->toDateString();
        $this->settlement_notes = '';
    }

    public function cancelSettle(): void
    {
        $this->settlingAllocationId = null;
    }

    public function recordSettlement(): void
    {
        $allocation = UtilityTenantAllocation::whereHas('masterBill.utilityAccount', fn ($q) => $q->accessibleBy(Auth::user()))->findOrFail($this->settlingAllocationId);
        $this->authorize('record', UtilityAllocationSettlement::class);

        if (! $this->assertUtilitiesManagementAllowed()) {
            return;
        }

        $data = $this->validate([
            'settlement_amount' => ['required', 'numeric', 'min:0.01'],
            'settlement_date' => ['required', 'date', 'before_or_equal:today'],
            'settlement_notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            app(UtilityWaterService::class)->recordSettlement(
                $allocation, (float) $data['settlement_amount'], $data['settlement_date'], Auth::id(), $data['settlement_notes'] ?: null,
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('settlement_amount', $e->getMessage());

            return;
        }

        $this->settlingAllocationId = null;
        session()->flash('status', 'Settlement recorded.');
    }

    public function render()
    {
        return view('livewire.utilities.index', [
            'accounts' => $this->accessibleAccounts(),
            'unconfiguredSharedHouses' => $this->unconfiguredSharedHouses(),
            'properties' => Property::accessibleBy(Auth::user())->orderBy('name')->get(),
            'blocksForNewProperty' => $this->new_property_id
                ? Block::where('property_id', $this->new_property_id)->orderBy('name')->get()
                : collect(),
            'housesForNewBlock' => $this->new_block_id
                ? House::where('block_id', $this->new_block_id)->orderBy('house_number')->get()
                : collect(),
            'canManageAccounts' => Auth::user()->hasRole('landlord') || Auth::user()->hasManagerPermission('utilities.manage_accounts'),

            // Electricity tab
            'pendingAccountSubmissions' => $this->tab === 'electricity' ? $this->pendingAccountSubmissions() : collect(),
            'balanceSubmissions' => $this->tab === 'electricity' ? $this->balanceSubmissions() : collect(),
            'missingBalanceSubmissions' => $this->tab === 'electricity' ? $this->missingBalanceSubmissions() : collect(),

            // Water tab
            'individualWaterAccounts' => $this->tab === 'water' ? $this->individualWaterAccounts() : collect(),
            'sharedWaterAccounts' => $this->tab === 'water' ? $this->sharedWaterAccounts() : collect(),
            'pendingReadingReviews' => $this->tab === 'water' ? $this->pendingReadingReviews() : collect(),
            'waterPaymentReports' => $this->tab === 'water' ? $this->waterPaymentReports() : collect(),
            'coveredHousesForBillForm' => $this->showRecordBillForm ? $this->coveredHousesForBillForm() : collect(),
        ]);
    }
}
