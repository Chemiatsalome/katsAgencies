<?php

namespace Tests\Feature;

use App\Livewire\Tax\Index as TaxIndex;
use App\Models\Block;
use App\Models\House;
use App\Models\Payment;
use App\Models\Property;
use App\Models\RentCharge;
use App\Models\Setting;
use App\Models\Tenancy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RentalTaxService;
use App\Services\RentScheduleService;
use App\Services\TenancyProvisioningService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class RentalTaxModuleTest extends TestCase
{
    use RefreshDatabase;

    private function makeLandlord(): User
    {
        $this->seed(RoleSeeder::class);
        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);

        return $landlord;
    }

    private function makeProperty(User $landlord, string $propertyType, string $name): Property
    {
        return Property::create(['landlord_id' => $landlord->id, 'name' => $name, 'type' => $propertyType, 'address' => 'A', 'status' => 'active']);
    }

    private function makeTenancyInProperty(Property $property, string $houseType, float $monthlyRent, string $tenantPhone, ?Block $block = null): Tenancy
    {
        $block ??= Block::create(['property_id' => $property->id, 'name' => 'B-'.$tenantPhone]);
        $house = House::create([
            'block_id' => $block->id, 'house_number' => 'A1', 'type' => $houseType,
            'monthly_rent' => $monthlyRent, 'deposit_amount' => $monthlyRent,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'included', 'status' => 'occupied',
        ]);
        $tenant = Tenant::create(['name' => 'Tenant '.$tenantPhone, 'phone' => $tenantPhone, 'payment_due_day' => 1]);

        return app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id, 'move_in_date' => now()->subMonths(2)->toDateString(),
            'monthly_rent' => $monthlyRent, 'deposit_required' => $monthlyRent, 'rent_due_day' => 1,
        ]);
    }

    private function makeTenancy(User $landlord, string $propertyType, string $houseType, float $monthlyRent, string $tenantPhone): Tenancy
    {
        return $this->makeTenancyInProperty($this->makeProperty($landlord, $propertyType, 'P-'.$tenantPhone), $houseType, $monthlyRent, $tenantPhone);
    }

    private function confirmedPayment(Tenancy $tenancy, float $amount, $date, string $source = 'manual_entry', string $status = 'confirmed', ?int $rentChargeId = null): Payment
    {
        return Payment::create([
            'tenancy_id' => $tenancy->id, 'rent_charge_id' => $rentChargeId,
            'amount' => $amount, 'payment_date' => $date, 'method' => 'bank',
            'source' => $source, 'status' => $status,
        ]);
    }

    // ===================== The villa bug, reproduced exactly as reported =====================

    public function test_a_villa_propertys_confirmed_rent_is_classified_as_residential_not_commercial(): void
    {
        $landlord = $this->makeLandlord();
        // Property type 'villas' (plural, Property::TYPES) containing a
        // House of type 'villa' (singular, House::TYPES) — exactly how the
        // wizard actually creates one; the original bug was that neither
        // spelling was ever in RentalTaxService's own hardcoded property-
        // type list.
        $property = $this->makeProperty($landlord, 'villas', 'Sunset Villas');
        $tenancy = $this->makeTenancyInProperty($property, 'villa', 300000, '0700000501');

        $this->confirmedPayment($tenancy, 300000, now()->startOfYear()->addDays(5));

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);

        $this->assertSame(300000.0, $summary['residential_gross_received']);
        $this->assertSame(0.0, $summary['non_residential_gross_received']);
        $this->assertTrue($summary['mri_eligible']);
        $this->assertSame(22500.0, $summary['estimated_mri_tax']); // 300,000 x 7.5%
    }

    // ===================== Classification across every unit type named in the task =====================

    public function test_apartments_and_houses_classify_as_residential(): void
    {
        $landlord = $this->makeLandlord();
        $apartment = $this->makeTenancy($landlord, 'apartment', 'two_bedroom', 40000, '0700000502');
        $house = $this->makeTenancy($landlord, 'individual_house', 'house', 60000, '0700000503');

        $this->confirmedPayment($apartment, 400000, now()->startOfYear()->addDays(1));
        $this->confirmedPayment($house, 600000, now()->startOfYear()->addDays(1));

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);

        $this->assertSame(1000000.0, $summary['residential_gross_received']);
        $this->assertSame(0.0, $summary['non_residential_gross_received']);
    }

    public function test_shops_and_offices_classify_as_commercial_regardless_of_the_property_category(): void
    {
        $landlord = $this->makeLandlord();
        // A 'commercial_building' property is the obvious case; a shop
        // sitting inside an otherwise-residential 'apartment' property
        // (an edge case, but not an impossible one) must classify the
        // same way — by what the unit actually is, not the property label.
        $shop = $this->makeTenancy($landlord, 'commercial_building', 'shop', 100000, '0700000504');
        $officeInApartmentBlock = $this->makeTenancy($landlord, 'apartment', 'office', 80000, '0700000505');

        $this->confirmedPayment($shop, 1000000, now()->startOfYear()->addDays(1));
        $this->confirmedPayment($officeInApartmentBlock, 800000, now()->startOfYear()->addDays(1));

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);

        $this->assertSame(0.0, $summary['residential_gross_received']);
        $this->assertSame(1800000.0, $summary['non_residential_gross_received']);
        $this->assertFalse($summary['mri_eligible']);
        $this->assertNull($summary['estimated_mri_tax']);
    }

    public function test_a_mixed_use_property_splits_income_by_each_units_actual_type_not_the_property_category(): void
    {
        $landlord = $this->makeLandlord();
        $property = $this->makeProperty($landlord, 'mixed_use', 'Riverside Mixed Development');

        $villaUnit = $this->makeTenancyInProperty($property, 'maisonette', 150000, '0700000506');
        $shopUnit = $this->makeTenancyInProperty($property, 'shop', 70000, '0700000507');

        $this->confirmedPayment($villaUnit, 1500000, now()->startOfYear()->addDays(1));
        $this->confirmedPayment($shopUnit, 700000, now()->startOfYear()->addDays(1));

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);

        $this->assertSame(1500000.0, $summary['residential_gross_received']);
        $this->assertSame(700000.0, $summary['non_residential_gross_received']);

        // Not blanket-classified as either — this one property appears in
        // the property-by-property breakdown with both figures of its own.
        $this->assertCount(1, $summary['property_breakdown']);
        $this->assertSame(1500000.0, $summary['property_breakdown'][0]['residential']);
        $this->assertSame(700000.0, $summary['property_breakdown'][0]['non_residential']);
    }

    // ===================== Thresholds, residency, legal structure =====================

    public function test_landlord_within_mri_band_sees_an_estimated_tax_at_the_configured_rate(): void
    {
        $landlord = $this->makeLandlord();
        $tenancy = $this->makeTenancy($landlord, 'apartment', 'two_bedroom', 50000, '0700000401');

        $this->confirmedPayment($tenancy, 600000, now()->startOfYear()->addDays(10));

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);

        $this->assertSame(600000.0, $summary['residential_gross_received']);
        $this->assertTrue($summary['mri_eligible']);
        $this->assertSame(45000.0, $summary['estimated_mri_tax']); // 7.5% of 600,000
        $this->assertEmpty($summary['ineligibility_reasons']);
    }

    public function test_landlord_below_the_lower_threshold_gets_no_computed_tax(): void
    {
        $landlord = $this->makeLandlord();
        $tenancy = $this->makeTenancy($landlord, 'apartment', 'one_bedroom', 10000, '0700000402');

        $this->confirmedPayment($tenancy, 200000, now()->startOfYear()->addDays(5));

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);

        $this->assertSame(200000.0, $summary['residential_gross_received']);
        $this->assertFalse($summary['mri_eligible']);
        $this->assertNull($summary['estimated_mri_tax']);
        $this->assertNotEmpty($summary['ineligibility_reasons']);
    }

    public function test_landlord_above_the_upper_threshold_gets_no_computed_tax(): void
    {
        $landlord = $this->makeLandlord();
        $tenancy = $this->makeTenancy($landlord, 'apartment', 'four_bedroom', 2000000, '0700000403');

        $this->confirmedPayment($tenancy, 16000000, now()->startOfYear()->addDays(5));

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);

        $this->assertSame(16000000.0, $summary['residential_gross_received']);
        $this->assertFalse($summary['mri_eligible']);
        $this->assertNull($summary['estimated_mri_tax']);
    }

    public function test_non_resident_landlord_gets_no_computed_mri_tax_even_within_the_band(): void
    {
        $landlord = $this->makeLandlord();
        $tenancy = $this->makeTenancy($landlord, 'apartment', 'two_bedroom', 50000, '0700000405');

        $this->confirmedPayment($tenancy, 600000, now()->startOfYear()->addDays(5));

        app(RentalTaxService::class)->setResidencyStatus($landlord->id, 'non_resident');

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);

        $this->assertFalse($summary['mri_eligible']);
        $this->assertNull($summary['estimated_mri_tax']);
    }

    public function test_a_company_landlord_gets_no_computed_mri_tax_even_within_the_band(): void
    {
        $landlord = $this->makeLandlord();
        $tenancy = $this->makeTenancy($landlord, 'apartment', 'two_bedroom', 50000, '0700000508');

        $this->confirmedPayment($tenancy, 600000, now()->startOfYear()->addDays(5));

        app(RentalTaxService::class)->setLegalStructure($landlord->id, 'company');

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);

        $this->assertFalse($summary['mri_eligible']);
        $this->assertNull($summary['estimated_mri_tax']);
        $this->assertStringContainsString('30%', implode(' ', $summary['ineligibility_reasons']));
    }

    // ===================== Rate configurability =====================

    public function test_mri_rate_is_configurable_and_not_hardcoded(): void
    {
        $service = app(RentalTaxService::class);

        $this->assertSame(7.5, $service->currentMriRatePercent());

        Setting::set('kra_mri_rate_percent', '10');
        $this->assertSame(10.0, $service->currentMriRatePercent());
    }

    // ===================== Already paid / remaining payable =====================

    public function test_tax_already_paid_reduces_the_remaining_estimated_tax(): void
    {
        $landlord = $this->makeLandlord();
        $tenancy = $this->makeTenancy($landlord, 'apartment', 'two_bedroom', 50000, '0700000509');
        $this->confirmedPayment($tenancy, 600000, now()->startOfYear()->addDays(5));

        app(RentalTaxService::class)->setTaxAlreadyPaid($landlord->id, (int) now()->year, 10000);

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);

        $this->assertSame(45000.0, $summary['estimated_mri_tax']);
        $this->assertSame(10000.0, $summary['tax_already_paid']);
        $this->assertSame(35000.0, $summary['estimated_tax_remaining']);
    }

    // ===================== Cash-received basis, pending claims, reversed and corrected payments =====================

    public function test_income_is_counted_on_cash_received_basis_not_the_rent_charge_period(): void
    {
        $landlord = $this->makeLandlord();
        $tenancy = $this->makeTenancy($landlord, 'apartment', 'two_bedroom', 50000, '0700000406');

        // A payment made in January but tied to a December rent charge from
        // the prior year must count as January income (cash received),
        // never as December's.
        $decemberCharge = RentCharge::create([
            'tenancy_id' => $tenancy->id, 'period_year' => (int) now()->year - 1, 'period_month' => 12,
            'due_date' => now()->subYear()->endOfYear()->toDateString(), 'amount_expected' => 50000, 'amount_paid' => 0, 'status' => 'overdue',
        ]);

        $this->confirmedPayment($tenancy, 50000, now()->startOfYear()->addDays(3), rentChargeId: $decemberCharge->id);

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);
        $priorYearSummary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year - 1);

        $this->assertSame(50000.0, $summary['residential_gross_received']);
        $this->assertSame(0.0, $priorYearSummary['residential_gross_received']);
        $this->assertSame(1, $summary['monthly_breakdown'][0]['month']);
        $this->assertSame(50000.0, $summary['monthly_breakdown'][0]['residential']);
    }

    public function test_a_tenants_pending_unconfirmed_offline_claim_is_not_counted_as_received(): void
    {
        $landlord = $this->makeLandlord();
        $tenancy = $this->makeTenancy($landlord, 'apartment', 'one_bedroom', 50000, '0700000510');

        $this->confirmedPayment($tenancy, 60000, now()->startOfYear()->addDays(1), source: 'tenant_submitted_offline', status: 'awaiting_landlord_confirmation');

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);

        $this->assertSame(0.0, $summary['residential_gross_received']);
    }

    public function test_a_disputed_payment_is_not_counted_as_received(): void
    {
        $landlord = $this->makeLandlord();
        $tenancy = $this->makeTenancy($landlord, 'apartment', 'one_bedroom', 50000, '0700000511');

        $this->confirmedPayment($tenancy, 60000, now()->startOfYear()->addDays(1), source: 'tenant_submitted_offline', status: 'disputed');

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);

        $this->assertSame(0.0, $summary['residential_gross_received']);
    }

    public function test_a_reverted_historical_payment_is_excluded_after_reversal(): void
    {
        $landlord = $this->makeLandlord();
        $tenancy = $this->makeTenancy($landlord, 'apartment', 'two_bedroom', 50000, '0700000512');
        $charge = $tenancy->rentCharges()->first()
            ?? RentCharge::create(['tenancy_id' => $tenancy->id, 'period_year' => (int) now()->year, 'period_month' => (int) now()->month, 'due_date' => now()->toDateString(), 'amount_expected' => 50000, 'amount_paid' => 0, 'status' => 'unpaid']);

        // 'historical_import', not 'opening_balance' — opening_balance is
        // excluded from every genuine-income figure unconditionally
        // (Payment::scopeGenuine()), reverted or not, so it wouldn't
        // actually exercise what this test means to prove: that reversal
        // itself (a hard delete — see RentScheduleService::revertHistoricalPayment())
        // is what removes a *counted* historical payment from the total.
        $payment = $this->confirmedPayment($tenancy, 50000, now()->startOfMonth(), source: 'historical_import', rentChargeId: $charge->id);

        $before = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);
        $this->assertSame(50000.0, $before['residential_gross_received']);

        app(RentScheduleService::class)->revertHistoricalPayment($charge->fresh(), $landlord);

        $this->assertDatabaseMissing('payments', ['id' => $payment->id]);

        $after = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);
        $this->assertSame(0.0, $after['residential_gross_received']);
    }

    public function test_a_manually_corrected_payment_reflects_its_corrected_amount_not_the_original(): void
    {
        $landlord = $this->makeLandlord();
        $tenancy = $this->makeTenancy($landlord, 'apartment', 'two_bedroom', 50000, '0700000513');

        // The exact kind of mistake Edit Payment (Tenancies\Show::updatePayment())
        // exists to fix — see PaymentCorrectionTest.
        $payment = $this->confirmedPayment($tenancy, 1080000, now()->startOfYear()->addDays(1));

        $before = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);
        $this->assertSame(1080000.0, $before['residential_gross_received']);

        $payment->update(['amount' => 108000]);

        $after = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);
        $this->assertSame(108000.0, $after['residential_gross_received']);
    }

    public function test_a_refundable_deposit_payment_is_never_counted_as_rental_income(): void
    {
        $landlord = $this->makeLandlord();
        $tenancy = $this->makeTenancy($landlord, 'apartment', 'two_bedroom', 50000, '0700000514');

        app(\App\Services\DepositService::class)->recordPayment(
            $tenancy, 50000, now()->toDateString(), 'cash', null, 'Security deposit', $landlord->id,
        );

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);

        $this->assertSame(0.0, $summary['residential_gross_received']);
        $this->assertSame(0.0, $summary['non_residential_gross_received']);
    }

    // ===================== Reconciliation =====================

    public function test_displayed_totals_reconcile_with_the_underlying_payment_records(): void
    {
        $landlord = $this->makeLandlord();
        $apartment = $this->makeTenancy($landlord, 'apartment', 'two_bedroom', 40000, '0700000515');
        $shop = $this->makeTenancy($landlord, 'commercial_building', 'shop', 90000, '0700000516');

        $this->confirmedPayment($apartment, 120000, now()->startOfYear()->addDays(1));
        $this->confirmedPayment($apartment, 80000, now()->startOfMonth(1 % 12 + 2)->startOfYear()->addMonths(1));
        $this->confirmedPayment($shop, 270000, now()->startOfYear()->addDays(1));
        // Excluded from every figure: not yet confirmed.
        $this->confirmedPayment($apartment, 999999, now()->startOfYear(), status: 'awaiting_landlord_confirmation');

        $summary = app(RentalTaxService::class)->annualSummary($landlord->id, (int) now()->year);

        $expectedResidential = (float) Payment::genuine()
            ->whereHas('tenancy.house.block.property', fn ($q) => $q->where('landlord_id', $landlord->id)->where('type', 'apartment'))
            ->whereYear('payment_date', (int) now()->year)
            ->sum('amount');
        $expectedCommercial = (float) Payment::genuine()
            ->whereHas('tenancy.house.block.property', fn ($q) => $q->where('landlord_id', $landlord->id)->where('type', 'commercial_building'))
            ->whereYear('payment_date', (int) now()->year)
            ->sum('amount');

        $this->assertSame($expectedResidential, $summary['residential_gross_received']);
        $this->assertSame($expectedCommercial, $summary['non_residential_gross_received']);

        $monthlyTotal = array_sum(array_column($summary['monthly_breakdown'], 'residential'))
            + array_sum(array_column($summary['monthly_breakdown'], 'non_residential'));
        $propertyTotal = array_sum(array_column($summary['property_breakdown'], 'residential'))
            + array_sum(array_column($summary['property_breakdown'], 'non_residential'));
        $headlineTotal = $summary['residential_gross_received'] + $summary['non_residential_gross_received'];

        $this->assertSame($headlineTotal, $monthlyTotal);
        $this->assertSame($headlineTotal, $propertyTotal);
    }

    // ===================== Page access =====================

    public function test_tax_page_is_landlord_only(): void
    {
        $this->seed(RoleSeeder::class);
        $manager = User::factory()->create();
        $manager->assignRole('manager');

        $this->actingAs($manager);

        $this->get(route('manage.tax.index'))->assertForbidden();
    }

    public function test_tax_page_renders_for_a_landlord(): void
    {
        $landlord = $this->makeLandlord();

        $this->actingAs($landlord);

        $this->get(route('manage.tax.index'))
            ->assertOk()
            ->assertSeeLivewire(TaxIndex::class)
            ->assertSee('This is an estimate, not an official KRA assessment or a filed return');
    }
}
