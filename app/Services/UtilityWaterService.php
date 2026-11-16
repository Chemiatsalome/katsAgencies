<?php

namespace App\Services;

use App\Models\Document;
use App\Models\House;
use App\Models\Tenancy;
use App\Models\UtilityAccount;
use App\Models\UtilityAllocationSettlement;
use App\Models\UtilityMasterBill;
use App\Models\UtilityMeterReading;
use App\Models\UtilityTenantAllocation;
use App\Models\UtilityWaterPaymentReport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Water meter readings, manual bills and shared-water allocation —
 * Utilities Phase 4/5. Readings are simple CRUD (kept here only for the
 * shared notification/evidence plumbing); recordBill() is the one genuinely
 * new piece of business logic this phase adds: it snapshots which spaces
 * an account covered at billing time (utility_master_bill_spaces — see
 * that table's own migration, added in Phase 2 §7 specifically for this
 * moment) and computes each occupied space's share, independently of
 * whatever utility_account_spaces says later.
 */
class UtilityWaterService
{
    public function submitReading(UtilityAccount $account, Tenancy $tenancy, float $value, string $readingDate, int $tenantUserId, ?UploadedFile $evidence = null): UtilityMeterReading
    {
        $reading = UtilityMeterReading::create([
            'utility_account_id' => $account->id,
            'tenancy_id' => $tenancy->id,
            'reading_value' => $value,
            'reading_date' => $readingDate,
            'submitted_by' => $tenantUserId,
            'submission_source' => 'tenant_submitted',
        ]);

        $this->attachEvidence($reading, $evidence, $tenantUserId);

        app(NotificationService::class)->notifyPropertyStakeholders(
            $tenancy->house->block->property,
            'utility_reading_submitted',
            'Tenant Submitted a Water Meter Reading',
            $tenancy->tenant->name.' submitted a meter reading for '.$tenancy->house->house_number.' — review it under Utilities.',
            ['in_app'],
            $reading,
            'utilities.review_submissions',
        );

        return $reading;
    }

    public function recordReading(UtilityAccount $account, float $value, string $readingDate, int $landlordOrManagerId, ?Tenancy $tenancy = null): UtilityMeterReading
    {
        return UtilityMeterReading::create([
            'utility_account_id' => $account->id,
            'tenancy_id' => $tenancy?->id,
            'reading_value' => $value,
            'reading_date' => $readingDate,
            'submitted_by' => $landlordOrManagerId,
            'submission_source' => 'landlord_recorded',
            // A landlord/manager directly recording it is itself the
            // verification — there's no separate tenant claim to review.
            'verification_status' => 'landlord_verified',
            'verified_by' => $landlordOrManagerId,
            'verified_at' => now(),
        ]);
    }

    public function reviewReading(UtilityMeterReading $reading, int $landlordOrManagerId, bool $verified, ?string $disputeReason = null): UtilityMeterReading
    {
        $reading->update([
            'verification_status' => $verified ? 'landlord_verified' : 'disputed',
            'verified_by' => $landlordOrManagerId,
            'verified_at' => now(),
        ]);

        if ($reading->tenancy && $reading->tenancy->tenant) {
            app(NotificationService::class)->notify(
                $reading->tenancy->tenant,
                'utility_reading_reviewed',
                $verified ? 'Your Meter Reading Was Verified' : 'Your Meter Reading Was Disputed',
                $verified
                    ? 'Your landlord verified your submitted meter reading.'
                    : 'Your landlord disputed your submitted meter reading'.($disputeReason ? ": \"{$disputeReason}\"" : '').' — please check and resubmit.',
                ['in_app'],
                $reading,
            );
        }

        return $reading;
    }

    /**
     * @param  array<int, float>  $manualAllocations  house_id => amount, for allocation_method='manual'.
     * @param  array<int, float>  $consumptionWeights  house_id => weight (e.g. a manually read sub-meter delta), for 'consumption_proportional'.
     */
    public function recordBill(
        UtilityAccount $account,
        string $periodStart,
        string $periodEnd,
        float $totalAmount,
        ?float $meterReadingStart,
        ?float $meterReadingEnd,
        string $allocationMethod,
        int $recordedBy,
        array $manualAllocations = [],
        array $consumptionWeights = [],
    ): UtilityMasterBill {
        if (! in_array($allocationMethod, UtilityMasterBill::ALLOCATION_METHODS, true)) {
            throw new InvalidArgumentException('Unknown allocation method.');
        }

        return DB::transaction(function () use (
            $account, $periodStart, $periodEnd, $totalAmount, $meterReadingStart, $meterReadingEnd,
            $allocationMethod, $recordedBy, $manualAllocations, $consumptionWeights,
        ) {
            $bill = UtilityMasterBill::create([
                'utility_account_id' => $account->id,
                'billing_period_start' => $periodStart,
                'billing_period_end' => $periodEnd,
                'total_amount' => $totalAmount,
                'meter_reading_start' => $meterReadingStart,
                'meter_reading_end' => $meterReadingEnd,
                'allocation_method' => $allocationMethod,
                'recorded_by' => $recordedBy,
            ]);

            $coveredHouses = $this->coveredHouses($account);
            $bill->coveredSpaces()->attach($coveredHouses->pluck('id'));

            $allocations = $this->computeAllocations($bill, $coveredHouses, $allocationMethod, $manualAllocations, $consumptionWeights);

            foreach ($allocations as $allocation) {
                $this->notifyAllocation($allocation);
            }

            return $bill;
        });
    }

    /** @return Collection<int, House> Individual: just the account's own house. Shared/landlord-managed: its current utility_account_spaces membership. */
    private function coveredHouses(UtilityAccount $account): Collection
    {
        if ($account->arrangement === 'individual') {
            return $account->house ? collect([$account->house]) : collect();
        }

        return $account->activeSpaces()->get();
    }

    /** @return Collection<int, UtilityTenantAllocation> */
    private function computeAllocations(UtilityMasterBill $bill, Collection $coveredHouses, string $method, array $manualAllocations, array $consumptionWeights): Collection
    {
        if ($method === 'not_allocated') {
            return collect();
        }

        $occupied = $coveredHouses
            ->mapWithKeys(fn (House $house) => [$house->id => $house->currentTenancy])
            ->filter();

        if ($occupied->isEmpty()) {
            return collect();
        }

        return match ($method) {
            // One bill, one space, no split math — see UtilityMasterBill's
            // own docblock for why this method exists instead of a
            // separate individual-bill table.
            'individual_direct' => $this->allocateIndividualDirect($bill, $occupied),
            // Divided only among spaces actually occupied at billing time —
            // a vacant covered space's share is absorbed into what the
            // occupied ones pay, not left uncollected.
            'equal_split' => $this->allocateEqualAmounts($bill, $occupied, $bill->total_amount / $occupied->count()),
            // A fixed per-space share of the *full* covered set, including
            // vacant ones — unlike equal_split, a vacant space's share is
            // simply never collected, not redistributed onto the occupied
            // ones. This is the genuine behavioural difference between the
            // two methods; see this class's own docblock.
            'per_unit_fixed' => $this->allocateEqualAmounts($bill, $occupied, $bill->total_amount / max($coveredHouses->count(), 1)),
            'manual' => $this->allocateManual($bill, $occupied, $manualAllocations),
            // No genuine per-space consumption data exists without sub-
            // meters this app doesn't model yet (see the Utilities
            // architecture assessment's own deferred-features table) — this
            // weights by whatever the landlord enters per space (e.g. a
            // simple sub-meter they read by hand), not by anything this
            // app measured itself.
            'consumption_proportional' => $this->allocateByWeight($bill, $occupied, $consumptionWeights),
            default => collect(),
        };
    }

    /** @param  Collection<int, Tenancy>  $occupied  house_id => Tenancy */
    private function allocateIndividualDirect(UtilityMasterBill $bill, Collection $occupied): Collection
    {
        return $this->allocateEqualAmounts($bill, $occupied->take(1), (float) $bill->total_amount);
    }

    /** @param  Collection<int, Tenancy>  $occupied  house_id => Tenancy */
    private function allocateEqualAmounts(UtilityMasterBill $bill, Collection $occupied, float $amountEach): Collection
    {
        return $occupied->map(function (Tenancy $tenancy, int $houseId) use ($bill, $amountEach) {
            return $this->createAllocation($bill, $tenancy, $houseId, round($amountEach, 2),
                'Equal share: KSh '.number_format($bill->total_amount, 2).' split across '.($bill->allocation_method === 'per_unit_fixed' ? 'every covered space' : 'occupied spaces').'.');
        })->values();
    }

    /**
     * @param  Collection<int, Tenancy>  $occupied  house_id => Tenancy
     * @param  array<int, float>  $manualAllocations  house_id => amount
     */
    private function allocateManual(UtilityMasterBill $bill, Collection $occupied, array $manualAllocations): Collection
    {
        $sum = array_sum(array_intersect_key($manualAllocations, $occupied->all()));
        if ($sum > (float) $bill->total_amount + 0.01) {
            throw new InvalidArgumentException('Manual allocations cannot add up to more than the total bill amount.');
        }

        return $occupied
            ->filter(fn (Tenancy $tenancy, int $houseId) => isset($manualAllocations[$houseId]) && $manualAllocations[$houseId] > 0)
            ->map(fn (Tenancy $tenancy, int $houseId) => $this->createAllocation(
                $bill, $tenancy, $houseId, round($manualAllocations[$houseId], 2),
                'Manually allocated by the landlord.'
            ))
            ->values();
    }

    /**
     * @param  Collection<int, Tenancy>  $occupied  house_id => Tenancy
     * @param  array<int, float>  $weights  house_id => weight
     */
    private function allocateByWeight(UtilityMasterBill $bill, Collection $occupied, array $weights): Collection
    {
        $relevantWeights = array_intersect_key($weights, $occupied->all());
        $totalWeight = array_sum($relevantWeights);

        if ($totalWeight <= 0) {
            throw new InvalidArgumentException('Enter a reading/weight greater than zero for at least one occupied space to allocate proportionally.');
        }

        return $occupied
            ->filter(fn (Tenancy $tenancy, int $houseId) => ($relevantWeights[$houseId] ?? 0) > 0)
            ->map(function (Tenancy $tenancy, int $houseId) use ($bill, $relevantWeights, $totalWeight) {
                $share = $relevantWeights[$houseId] / $totalWeight;

                return $this->createAllocation($bill, $tenancy, $houseId, round((float) $bill->total_amount * $share, 2),
                    'Proportional to a reported weight of '.$relevantWeights[$houseId].' out of '.$totalWeight.' total across occupied spaces.');
            })
            ->values();
    }

    private function createAllocation(UtilityMasterBill $bill, Tenancy $tenancy, int $houseId, float $amount, string $basis): UtilityTenantAllocation
    {
        return UtilityTenantAllocation::create([
            'utility_master_bill_id' => $bill->id,
            'tenancy_id' => $tenancy->id,
            'house_id' => $houseId,
            'allocated_amount' => $amount,
            'calculation_basis' => $basis,
            'period_start' => $bill->billing_period_start,
            'period_end' => $bill->billing_period_end,
        ]);
    }

    private function notifyAllocation(UtilityTenantAllocation $allocation): void
    {
        if (! $allocation->tenancy || ! $allocation->tenancy->tenant) {
            return;
        }

        app(NotificationService::class)->notify(
            $allocation->tenancy->tenant,
            'utility_bill_allocated',
            'A Water Charge Was Allocated to You',
            'Your water allocation for '.$allocation->period_start->format('d M').' – '.$allocation->period_end->format('d M Y').' is KSh '.number_format((float) $allocation->allocated_amount, 2).'.',
            ['in_app'],
            $allocation,
        );
    }

    public function recordSettlement(UtilityTenantAllocation $allocation, float $amountPaid, string $paymentDate, int $recordedBy, ?string $notes = null): UtilityAllocationSettlement
    {
        if ($amountPaid > $allocation->outstandingBalance() + 0.01) {
            throw new InvalidArgumentException('That amount is more than what is still outstanding on this allocation.');
        }

        return UtilityAllocationSettlement::create([
            'utility_tenant_allocation_id' => $allocation->id,
            'amount_paid' => $amountPaid,
            'payment_date' => $paymentDate,
            'recorded_by' => $recordedBy,
            'notes' => $notes,
        ]);
    }

    private function attachEvidence(UtilityMeterReading $reading, ?UploadedFile $evidence, int $uploadedBy): void
    {
        if (! $evidence) {
            return;
        }

        $path = $evidence->store('documents', 'local');

        Document::create([
            'documentable_type' => $reading->getMorphClass(),
            'documentable_id' => $reading->id,
            'category' => 'utility_reading_evidence',
            'original_filename' => $evidence->getClientOriginalName(),
            'path' => $path,
            'mime_type' => $evidence->getMimeType(),
            'size' => $evidence->getSize(),
            'uploaded_by' => $uploadedBy,
        ]);
    }

    /**
     * Phase 8 — the water equivalent of
     * UtilityBalanceReportingService::submit()/acknowledge()/dispute().
     * Never touches recordSettlement()/UtilityAllocationSettlement — see
     * UtilityWaterPaymentReport's own docblock for why that boundary is
     * structural (a separate table), not just careful filtering.
     */
    public function reportPayment(
        UtilityTenantAllocation $allocation,
        Tenancy $tenancy,
        float $amount,
        string $paymentDate,
        int $tenantUserId,
        ?string $referenceText = null,
        ?UploadedFile $evidence = null,
    ): UtilityWaterPaymentReport {
        // Same guard as UtilityBalanceReportingService::submit() — an exact
        // repeat of this report within the last few seconds is treated as
        // a double-click/retry, not a genuinely new report.
        $recentDuplicate = UtilityWaterPaymentReport::where('utility_tenant_allocation_id', $allocation->id)
            ->where('tenancy_id', $tenancy->id)
            ->where('reported_amount', $amount)
            // whereDate(), not where() — same driver-dependent date-vs-
            // datetime storage mismatch noted in
            // UtilityBalanceReportingService::submit()'s own dedup guard.
            ->whereDate('payment_date', $paymentDate)
            ->where('created_at', '>=', now()->subSeconds(10))
            ->latest('id')
            ->first();

        if ($recentDuplicate) {
            return $recentDuplicate;
        }

        $report = UtilityWaterPaymentReport::create([
            'utility_tenant_allocation_id' => $allocation->id,
            'tenancy_id' => $tenancy->id,
            'submitted_by' => $tenantUserId,
            'reported_amount' => $amount,
            'payment_date' => $paymentDate,
            'reference_text' => $referenceText,
        ]);

        if ($evidence) {
            $path = $evidence->store('documents', 'local');

            Document::create([
                'documentable_type' => $report->getMorphClass(),
                'documentable_id' => $report->id,
                'category' => 'utility_water_payment_evidence',
                'original_filename' => $evidence->getClientOriginalName(),
                'path' => $path,
                'mime_type' => $evidence->getMimeType(),
                'size' => $evidence->getSize(),
                'uploaded_by' => $tenantUserId,
            ]);
        }

        if ($tenancy->house?->block?->property && $tenancy->tenant) {
            app(NotificationService::class)->notifyPropertyStakeholders(
                $tenancy->house->block->property,
                'utility_water_payment_reported',
                'Tenant Reported a Water Payment',
                $tenancy->tenant->name.' reported a water payment of KSh '.number_format($amount, 2).' for '.$tenancy->house->house_number.'.',
                ['in_app'],
                $report,
                'utilities.review_submissions',
            );
        }

        return $report;
    }

    public function acknowledgePaymentReport(UtilityWaterPaymentReport $report, int $landlordOrManagerId): UtilityWaterPaymentReport
    {
        if ($report->status === 'disputed') {
            throw new InvalidArgumentException('This report was already disputed — ask the tenant to resubmit instead.');
        }

        if ($report->status === 'landlord_acknowledged') {
            return $report;
        }

        $report->update([
            'status' => 'landlord_acknowledged',
            'reviewed_by' => $landlordOrManagerId,
            'reviewed_at' => now(),
        ]);

        if ($report->tenancy && $report->tenancy->tenant) {
            app(NotificationService::class)->notify(
                $report->tenancy->tenant,
                'utility_water_payment_acknowledged',
                'Your Water Payment Report Was Acknowledged',
                'Your landlord reviewed your reported water payment of KSh '.number_format((float) $report->reported_amount, 2).'. This means it was reviewed — it is not the same as an actual recorded settlement.',
                ['in_app'],
                $report,
            );
        }

        return $report;
    }

    public function disputePaymentReport(UtilityWaterPaymentReport $report, int $landlordOrManagerId, string $reason): UtilityWaterPaymentReport
    {
        if ($report->status === 'disputed') {
            return $report;
        }

        $report->update([
            'status' => 'disputed',
            'reviewed_by' => $landlordOrManagerId,
            'reviewed_at' => now(),
        ]);

        if ($report->tenancy && $report->tenancy->tenant) {
            app(NotificationService::class)->notify(
                $report->tenancy->tenant,
                'utility_water_payment_disputed',
                'Your Water Payment Report Was Disputed',
                'Your landlord disputed your reported water payment of KSh '.number_format((float) $report->reported_amount, 2).': "'.$reason.'" — please check and resubmit.',
                ['in_app'],
                $report,
            );
        }

        return $report;
    }
}
