<?php

namespace App\Services;

use App\Models\House;
use App\Models\LandlordSetting;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Kenya's residential Monthly Rental Income (MRI) tax — an estimate to help
 * a landlord understand their position and prepare for filing, not a filed
 * return. Verified against KRA's own published pages before writing this
 * (not the brief's figures taken on faith, and not an older third-party
 * article):
 *   - https://www.kra.go.ke/en/individual/filing-paying/types-of-taxes/residential-rental-income
 *   - https://www.kra.go.ke/individual/filing-paying/types-of-taxes/paye (individual PAYE bands, for the
 *     commercial-income contrast below)
 *
 * What's settled: the KSh 288,000 lower annual threshold (exempt below it)
 * and KSh 15,000,000 upper threshold (normal income tax above it) are
 * consistent everywhere checked, including KRA's own page. The 20th-of-
 * the-following-month filing deadline is likewise consistent. No expense
 * deduction is allowed under MRI.
 *
 * What is NOT settled, and must not be presented as settled fact: the MRI
 * rate itself. KRA's own page states 7.5% (effective 1 Jan 2024, Finance
 * Act 2023) in its rate section, but states 10% in its filing/computation
 * section — a live self-contradiction on KRA's own site, not a stale
 * third-party article. The Finance Bill 2026 separately proposed raising
 * the rate back to 10% from 1 July 2026; reporting on whether it was
 * actually enacted conflicts. DEFAULT_MRI_RATE_PERCENT reflects the better-
 * documented, stable legal history (7.5%), but this is configurable via
 * Setting::get('kra_mri_rate_percent') precisely so it can be corrected
 * the moment KRA's current position is actually confirmed, without a code
 * deployment — see Admin\Settings\Index's Finance tab. Every view of this
 * estimate must carry a visible disclaimer; never present a bare number as
 * if the rate question were resolved.
 *
 * Non-resident landlords, corporate landlords, commercial rental income,
 * and landlords above the 15,000,000 upper threshold are all explicitly
 * outside MRI (confirmed on the same KRA page, which lists "rental income
 * from commercial property", "non-resident landlords" and the upper
 * threshold as its own named exclusions) and taxed under ordinary income
 * tax rules instead:
 *   - An individual landlord's commercial rental income is added to their
 *     other income and taxed on KRA's graduated PAYE-style bands (10% to
 *     35%, confirmed on KRA's own PAYE page, Finance Act 2023, effective
 *     1 July 2023), after allowable expenses — which this application does
 *     not track reliably enough (no expense-to-property-income matching)
 *     to compute a specific figure.
 *   - A resident company's commercial rental income is taxed at the
 *     standard 30% corporate rate on taxable profit after allowable
 *     expenses (consistent across PwC's tax summary and multiple
 *     professional tax guides; KRA's own corporate-tax page returned 404
 *     when checked, so this one figure rests on secondary sources, not a
 *     KRA page directly — flagged here rather than silently treated as
 *     equally solid).
 * Either way this service presents the applicable *regime*, never a
 * computed commercial liability — see Phase 3.3/3's own instruction to do
 * exactly that rather than invent a flat commercial rate.
 *
 * Classification is done per rentable space (House::isResidentialType()),
 * not per Property — this is what actually fixes the "Villa" misclassification
 * bug this service previously had. The property's own `type` (e.g. 'villas',
 * 'mixed_use') is a portfolio-level label for the wizard/listing UI, not a
 * reliable proxy for what any one unit inside it actually is: a 'villas'
 * property contains houses of House-level type 'villa', which was never in
 * this service's old RESIDENTIAL_PROPERTY_TYPES list (a second, separately
 * maintained copy of a classification House.php already centralizes —
 * exactly the "two lists drift apart" problem Property::TYPES' own docblock
 * warns about). A 'mixed_use' property's houses can be a real mix of
 * villas/apartments and shops/offices, and House::isResidentialType() per
 * payment is what correctly splits that income instead of lumping the
 * whole property into one bucket.
 */
class RentalTaxService
{
    public const DEFAULT_MRI_RATE_PERCENT = '7.5';

    public const LOWER_ANNUAL_THRESHOLD = 288000.0;

    public const UPPER_ANNUAL_THRESHOLD = 15000000.0;

    public function currentMriRatePercent(): float
    {
        return (float) Setting::get('kra_mri_rate_percent', self::DEFAULT_MRI_RATE_PERCENT);
    }

    public function residencyStatus(int $landlordId): string
    {
        return (string) LandlordSetting::get($landlordId, 'tax_residency_status', 'resident');
    }

    public function setResidencyStatus(int $landlordId, string $status): void
    {
        LandlordSetting::set($landlordId, 'tax_residency_status', $status);
    }

    public function legalStructure(int $landlordId): string
    {
        return (string) LandlordSetting::get($landlordId, 'tax_legal_structure', 'individual');
    }

    public function setLegalStructure(int $landlordId, string $structure): void
    {
        LandlordSetting::set($landlordId, 'tax_legal_structure', $structure);
    }

    /** What the landlord says they've already remitted to KRA for this year — not independently verified, there is nowhere else in the app this could come from. */
    public function taxAlreadyPaid(int $landlordId, int $year): float
    {
        return (float) LandlordSetting::get($landlordId, "mri_tax_paid_{$year}", 0);
    }

    public function setTaxAlreadyPaid(int $landlordId, int $year, float $amount): void
    {
        LandlordSetting::set($landlordId, "mri_tax_paid_{$year}", $amount);
    }

    /**
     * Every genuine (confirmed, non-opening-balance) rent payment this
     * landlord received in the calendar year, with enough eager-loaded to
     * classify it per rentable space and per property without N+1 queries.
     * Payment::genuine() already excludes opening-balance backfill rows and
     * anything not yet landlord-confirmed, matching every other real-money
     * figure in the app. This never touches deposit_payments at all (a
     * separate table/model entirely) and never sees a hard-deleted
     * (reverted) payment, so refundable deposits and reversed payments are
     * excluded by the data model itself, not by a filter here that could
     * drift. A manually corrected payment (Tenancies\Show::updatePayment())
     * is read here at its current, corrected amount — there is no separate
     * "original" row to double-count, since the correction updates the
     * same row in place.
     */
    private function paymentsForYear(int $landlordId, int $year): Collection
    {
        $query = Payment::genuine()
            ->whereHas('tenancy.house.block.property', fn ($q) => $q->where('landlord_id', $landlordId))
            ->whereBetween('payment_date', [
                Carbon::create($year, 1, 1)->toDateString(),
                Carbon::create($year, 12, 31)->toDateString(),
            ])
            ->with('tenancy.house.block.property');

        // A sandbox-era M-Pesa test payment must never count as taxable
        // income once the gateway is genuinely live — but only once, since
        // this app is currently still in sandbox for real pre-launch
        // testing (see PropertyFinanceService's identical reasoning).
        if (app(PaymentGatewayService::class)->isProduction()) {
            $query->whereDoesntHave('mpesaTransaction', fn ($q) => $q->where('environment', 'sandbox'));
        }

        return $query->get(['id', 'tenancy_id', 'amount', 'payment_date']);
    }

    /**
     * @return array{
     *   year: int,
     *   residential_gross_received: float,
     *   non_residential_gross_received: float,
     *   monthly_breakdown: array<int, array{month: int, residential: float, non_residential: float}>,
     *   property_breakdown: array<int, array{property_id: int, name: string, residential: float, non_residential: float}>,
     *   residency_status: string,
     *   legal_structure: string,
     *   mri_eligible: bool,
     *   mri_rate_percent: float,
     *   estimated_mri_tax: float|null,
     *   tax_already_paid: float,
     *   estimated_tax_remaining: float|null,
     *   ineligibility_reasons: string[],
     *   calculation_steps: array<int, array{label: string, value: string, note: string}>,
     * }
     */
    public function annualSummary(int $landlordId, int $year): array
    {
        $payments = $this->paymentsForYear($landlordId, $year);

        $residentialByMonth = array_fill(1, 12, 0.0);
        $nonResidentialByMonth = array_fill(1, 12, 0.0);
        $byProperty = [];

        foreach ($payments as $payment) {
            $house = $payment->tenancy?->house;
            $property = $house?->block?->property;

            if (! $house || ! $property) {
                continue;
            }

            $isResidential = House::isResidentialType($house->type);
            $month = (int) $payment->payment_date->format('n');
            $amount = (float) $payment->amount;

            if ($isResidential) {
                $residentialByMonth[$month] += $amount;
            } else {
                $nonResidentialByMonth[$month] += $amount;
            }

            $byProperty[$property->id] ??= [
                'property_id' => $property->id,
                'name' => $property->name,
                'residential' => 0.0,
                'non_residential' => 0.0,
            ];
            $byProperty[$property->id][$isResidential ? 'residential' : 'non_residential'] += $amount;
        }

        $monthlyBreakdown = [];

        for ($month = 1; $month <= 12; $month++) {
            $monthlyBreakdown[] = [
                'month' => $month,
                'residential' => $residentialByMonth[$month],
                'non_residential' => $nonResidentialByMonth[$month],
            ];
        }

        $residentialGross = array_sum($residentialByMonth);
        $nonResidentialGross = array_sum($nonResidentialByMonth);

        $residencyStatus = $this->residencyStatus($landlordId);
        $legalStructure = $this->legalStructure($landlordId);

        $reasons = [];

        if ($legalStructure === 'company') {
            $reasons[] = 'MRI is a regime for resident individuals — a landlord operating as a company is taxed under the standard corporate rate (30% of taxable profit for a resident company) on all rental income instead, after allowable expenses this application does not track.';
        }

        if ($residencyStatus !== 'resident') {
            $reasons[] = 'Non-resident landlords are outside the MRI regime entirely (KRA treats this differently — historically a final withholding tax on gross rent, though the exact current rate is itself unconfirmed for 2026; see your own tax adviser or KRA).';
        }

        if ($residentialGross > 0 && $residentialGross <= self::LOWER_ANNUAL_THRESHOLD) {
            $reasons[] = 'Your residential rental income for this year ('.number_format($residentialGross, 2).') does not exceed the KSh '.number_format(self::LOWER_ANNUAL_THRESHOLD, 0).' annual threshold, so MRI does not apply.';
        }

        if ($residentialGross > self::UPPER_ANNUAL_THRESHOLD) {
            $reasons[] = 'Your residential rental income for this year exceeds the KSh '.number_format(self::UPPER_ANNUAL_THRESHOLD, 0).' upper MRI threshold — it must be declared with your other income under normal income tax rules instead, which need expense and other information this estimate does not have.';
        }

        if ($nonResidentialGross > 0) {
            $reasons[] = 'Rental income from commercial space ('.number_format($nonResidentialGross, 2).' this year — shops, offices, or any other non-residential unit, including within an otherwise residential or mixed-use property) is outside MRI regardless of amount. '
                .($legalStructure === 'company'
                    ? 'Taxed at the standard 30% corporate rate on taxable profit after allowable expenses.'
                    : 'Added to your other income and taxed on KRA\'s graduated bands (10%–35%) after allowable expenses.');
        }

        $eligible = empty($reasons) && $residentialGross > self::LOWER_ANNUAL_THRESHOLD;

        $rate = $this->currentMriRatePercent();
        $estimatedTax = $eligible ? round($residentialGross * $rate / 100, 2) : null;
        $alreadyPaid = $this->taxAlreadyPaid($landlordId, $year);
        $remaining = $eligible ? round($estimatedTax - $alreadyPaid, 2) : null;

        return [
            'year' => $year,
            'residential_gross_received' => $residentialGross,
            'non_residential_gross_received' => $nonResidentialGross,
            'monthly_breakdown' => $monthlyBreakdown,
            'property_breakdown' => array_values($byProperty),
            'residency_status' => $residencyStatus,
            'legal_structure' => $legalStructure,
            'mri_eligible' => $eligible,
            'mri_rate_percent' => $rate,
            'estimated_mri_tax' => $estimatedTax,
            'tax_already_paid' => $alreadyPaid,
            'estimated_tax_remaining' => $remaining,
            'ineligibility_reasons' => $reasons,
            'calculation_steps' => $this->calculationSteps($residentialGross, $eligible, $rate, $estimatedTax, $alreadyPaid, $remaining),
        ];
    }

    /**
     * The "How was my tax estimated?" breakdown — the spec's own 6-point
     * structure (income used, eligible expenses, taxable income/profit,
     * rate/bands, withholding/credits, final estimate), always returned
     * (not just when eligible) so the explanation is visible either way.
     *
     * @return array<int, array{label: string, value: string, note: string}>
     */
    private function calculationSteps(float $residentialGross, bool $eligible, float $rate, ?float $estimatedTax, float $alreadyPaid, ?float $remaining): array
    {
        return [
            [
                'label' => '1. Rental income used',
                'value' => 'KSh '.number_format($residentialGross, 2),
                'note' => 'Residential rent actually received this year (by payment date), not what was invoiced or is still outstanding.',
            ],
            [
                'label' => '2. Eligible expenses',
                'value' => 'KSh 0.00',
                'note' => 'The Monthly Rental Income regime does not allow any expense deduction — repairs, agent fees, loan interest and rates are not deductible against it.',
            ],
            [
                'label' => '3. Taxable income',
                'value' => 'KSh '.number_format($residentialGross, 2),
                'note' => 'Equal to rent received, since no expenses are deductible under MRI.',
            ],
            [
                'label' => '4. Applicable rate',
                'value' => $eligible ? number_format($rate, 2).'%' : 'Not applicable',
                'note' => $eligible
                    ? 'The current Monthly Rental Income rate — see the disclaimer above before relying on this figure.'
                    : 'MRI does not apply this year — see the reasons listed above.',
            ],
            [
                'label' => '5. Already paid / credited',
                'value' => 'KSh '.number_format($alreadyPaid, 2),
                'note' => 'What you told us you\'ve already remitted to KRA this year — this application does not independently track KRA payments, so this is only as accurate as what you enter.',
            ],
            [
                'label' => '6. Final estimate',
                'value' => $eligible ? 'KSh '.number_format($estimatedTax, 2).' total, KSh '.number_format($remaining, 2).' remaining' : 'Not calculated',
                'note' => $eligible
                    ? 'Taxable income × rate, minus what you\'ve already paid.'
                    : 'A full calculation needs information this application does not have — see above.',
            ],
        ];
    }
}
