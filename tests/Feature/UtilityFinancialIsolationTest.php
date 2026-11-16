<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\Disbursement;
use App\Models\House;
use App\Models\Payment;
use App\Models\Property;
use App\Models\RentCharge;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityAllocationSettlement;
use App\Models\UtilityBalanceSubmission;
use App\Models\UtilityMasterBill;
use App\Models\UtilityMeterReading;
use App\Models\UtilityTenantAllocation;
use App\Services\TenancyProvisioningService;
use App\Services\UtilityAccountBackfillService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every new utility write path must leave Payment/RentCharge/Disbursement
 * completely untouched — not just "not obviously related", but genuinely
 * zero rows written, for every table this phase introduces.
 */
class UtilityFinancialIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_new_utility_write_path_leaves_rent_and_disbursement_tables_unchanged(): void
    {
        $this->seed(RoleSeeder::class);

        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);

        $property = Property::create([
            'landlord_id' => $landlord->id,
            'name' => 'Isolation Test Property',
            'type' => 'apartment',
            'address' => '1 Test Road',
            'status' => 'active',
        ]);
        $block = Block::create(['property_id' => $property->id, 'name' => 'Block A']);
        $house = House::create([
            'block_id' => $block->id,
            'house_number' => 'A1',
            'type' => 'one_bedroom',
            'monthly_rent' => 10000,
            'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter',
            'water_arrangement' => 'shared',
            'status' => 'occupied',
        ]);

        $tenant = Tenant::create(['name' => 'Isolation Tenant', 'phone' => '0700000001', 'payment_due_day' => 1]);
        $tenancy = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id,
            'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000,
            'deposit_required' => 10000,
            'rent_due_day' => 1,
        ]);

        $before = [
            'payments' => Payment::count(),
            'rent_charges' => RentCharge::count(),
            'disbursements' => Disbursement::count(),
        ];

        // 1. Backfill.
        app(UtilityAccountBackfillService::class)->run();

        // 2. Account creation.
        $electricityAccount = UtilityAccount::where('house_id', $house->id)->where('utility_type', 'electricity')->firstOrFail();

        // 3. Electricity balance submission + review.
        $submission = UtilityBalanceSubmission::create([
            'utility_account_id' => $electricityAccount->id,
            'tenancy_id' => $tenancy->id,
            'reported_balance' => 800,
            'checked_at' => now()->toDateString(),
        ]);
        $submission->update(['status' => 'landlord_acknowledged', 'reviewed_at' => now()]);

        // 4. Water meter reading.
        $waterAccount = UtilityAccount::create([
            'property_id' => $property->id,
            'block_id' => $block->id,
            'utility_type' => 'water',
            'arrangement' => 'shared',
            'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        $waterAccount->addSpace($house);
        UtilityMeterReading::create([
            'utility_account_id' => $waterAccount->id,
            'reading_value' => 120.5,
            'reading_date' => now()->toDateString(),
            'submission_source' => 'landlord_recorded',
        ]);

        // 5. Master bill + allocation.
        $bill = UtilityMasterBill::create([
            'utility_account_id' => $waterAccount->id,
            'billing_period_start' => now()->subMonth()->toDateString(),
            'billing_period_end' => now()->toDateString(),
            'total_amount' => 2000,
            'allocation_method' => 'equal_split',
        ]);
        $allocation = UtilityTenantAllocation::create([
            'utility_master_bill_id' => $bill->id,
            'tenancy_id' => $tenancy->id,
            'house_id' => $house->id,
            'allocated_amount' => 500,
            'calculation_basis' => 'equal split across 4 units',
            'period_start' => $bill->billing_period_start,
            'period_end' => $bill->billing_period_end,
        ]);

        // 6. Settlement.
        UtilityAllocationSettlement::create([
            'utility_tenant_allocation_id' => $allocation->id,
            'amount_paid' => 500,
            'payment_date' => now()->toDateString(),
        ]);

        // 7. Supersession.
        $electricityAccount->update(['account_or_meter_number' => '00111222333']);
        $electricityAccount->supersede(['account_or_meter_number' => '00999888777'], 'account number changed');

        $after = [
            'payments' => Payment::count(),
            'rent_charges' => RentCharge::count(),
            'disbursements' => Disbursement::count(),
        ];

        $this->assertSame($before, $after);
        $this->assertSame(0.0, $allocation->fresh()->outstandingBalance());
    }
}
