<?php

namespace Tests\Feature;

use App\Livewire\Utilities\Index as LandlordIndex;
use App\Models\Block;
use App\Models\House;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityTenantAllocation;
use App\Services\TenancyProvisioningService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UtilityWaterAllocationTest extends TestCase
{
    use RefreshDatabase;

    private function setupSharedAccount(): array
    {
        $this->seed(RoleSeeder::class);
        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);
        $property = Property::create(['landlord_id' => $landlord->id, 'name' => 'Alloc Property', 'type' => 'apartment', 'address' => '1 Road', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'Block A']);

        $houses = collect(range(1, 4))->map(fn ($n) => House::create([
            'block_id' => $block->id, 'house_number' => "Shop {$n}", 'type' => 'shop',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'shared', 'status' => 'vacant',
        ]));

        $account = UtilityAccount::create([
            'property_id' => $property->id, 'block_id' => $block->id,
            'utility_type' => 'water', 'arrangement' => 'shared', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        foreach ($houses as $house) {
            $account->addSpace($house);
        }

        // Occupy only 3 of the 4 houses.
        $tenancies = [];
        foreach ($houses->take(3) as $house) {
            $tenant = Tenant::create(['name' => "Tenant {$house->house_number}", 'phone' => '07'.random_int(10000000, 99999999), 'payment_due_day' => 1]);
            $tenancies[$house->id] = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
                'house_id' => $house->id, 'move_in_date' => now()->subMonth()->toDateString(),
                'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
            ]);
        }

        return [$landlord, $account, $houses, $tenancies];
    }

    public function test_equal_split_divides_only_among_occupied_spaces(): void
    {
        [$landlord, $account, $houses] = $this->setupSharedAccount();

        Livewire::actingAs($landlord)->test(LandlordIndex::class)
            ->call('startRecordBill', $account->id)
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '3000')
            ->set('bill_allocation_method', 'equal_split')
            ->call('recordBill')
            ->assertHasNoErrors();

        $allocations = UtilityTenantAllocation::all();
        $this->assertCount(3, $allocations); // only the 3 occupied, not the 4th vacant
        foreach ($allocations as $allocation) {
            $this->assertEqualsWithDelta(1000.0, (float) $allocation->allocated_amount, 0.01);
        }
    }

    public function test_per_unit_fixed_divides_among_all_covered_spaces_including_vacant(): void
    {
        [$landlord, $account, $houses] = $this->setupSharedAccount();

        Livewire::actingAs($landlord)->test(LandlordIndex::class)
            ->call('startRecordBill', $account->id)
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '4000')
            ->set('bill_allocation_method', 'per_unit_fixed')
            ->call('recordBill')
            ->assertHasNoErrors();

        $allocations = UtilityTenantAllocation::all();
        // Still only 3 allocation ROWS (the vacant one gets no tenancy to charge)...
        $this->assertCount(3, $allocations);
        // ...but each pays 4000/4 = 1000, not 4000/3 — the vacant unit's share is simply uncollected.
        foreach ($allocations as $allocation) {
            $this->assertEqualsWithDelta(1000.0, (float) $allocation->allocated_amount, 0.01);
        }
    }

    public function test_manual_allocation_respects_entered_amounts_and_rejects_overallocation(): void
    {
        [$landlord, $account, $houses] = $this->setupSharedAccount();
        $occupiedHouseIds = $houses->take(3)->pluck('id')->values();

        $component = Livewire::actingAs($landlord)->test(LandlordIndex::class)
            ->call('startRecordBill', $account->id)
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '1000')
            ->set('bill_allocation_method', 'manual')
            ->set('bill_manual_amounts.'.$occupiedHouseIds[0], '600')
            ->set('bill_manual_amounts.'.$occupiedHouseIds[1], '500') // 600+500 = 1100 > 1000 total
            ->call('recordBill');

        $component->assertHasErrors('bill_total_amount');
        $this->assertSame(0, UtilityTenantAllocation::count());

        // Now a valid manual split.
        Livewire::actingAs($landlord)->test(LandlordIndex::class)
            ->call('startRecordBill', $account->id)
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '1000')
            ->set('bill_allocation_method', 'manual')
            ->set('bill_manual_amounts.'.$occupiedHouseIds[0], '600')
            ->set('bill_manual_amounts.'.$occupiedHouseIds[1], '400')
            ->call('recordBill')
            ->assertHasNoErrors();

        $this->assertSame(2, UtilityTenantAllocation::count());
    }

    public function test_consumption_proportional_splits_by_entered_weights(): void
    {
        [$landlord, $account, $houses] = $this->setupSharedAccount();
        $occupiedHouseIds = $houses->take(3)->pluck('id')->values();

        Livewire::actingAs($landlord)->test(LandlordIndex::class)
            ->call('startRecordBill', $account->id)
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '1200')
            ->set('bill_allocation_method', 'consumption_proportional')
            ->set('bill_consumption_weights.'.$occupiedHouseIds[0], '1')
            ->set('bill_consumption_weights.'.$occupiedHouseIds[1], '2')
            ->set('bill_consumption_weights.'.$occupiedHouseIds[2], '3')
            ->call('recordBill')
            ->assertHasNoErrors();

        $allocations = UtilityTenantAllocation::orderBy('house_id')->get()->keyBy('house_id');
        $this->assertEqualsWithDelta(200.0, (float) $allocations[$occupiedHouseIds[0]]->allocated_amount, 0.01);
        $this->assertEqualsWithDelta(400.0, (float) $allocations[$occupiedHouseIds[1]]->allocated_amount, 0.01);
        $this->assertEqualsWithDelta(600.0, (float) $allocations[$occupiedHouseIds[2]]->allocated_amount, 0.01);
    }

    public function test_not_allocated_creates_no_allocation_rows(): void
    {
        [$landlord, $account] = $this->setupSharedAccount();

        Livewire::actingAs($landlord)->test(LandlordIndex::class)
            ->call('startRecordBill', $account->id)
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '2000')
            ->set('bill_allocation_method', 'not_allocated')
            ->call('recordBill')
            ->assertHasNoErrors();

        $this->assertSame(0, UtilityTenantAllocation::count());
    }

    public function test_covered_space_snapshot_is_preserved_after_membership_changes(): void
    {
        [$landlord, $account, $houses] = $this->setupSharedAccount();

        Livewire::actingAs($landlord)->test(LandlordIndex::class)
            ->call('startRecordBill', $account->id)
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '3000')
            ->set('bill_allocation_method', 'equal_split')
            ->call('recordBill')
            ->assertHasNoErrors();

        $bill = \App\Models\UtilityMasterBill::first();
        $this->assertSame(4, $bill->coveredSpaces()->count());

        // Remove the 4th (vacant) house from the account.
        $account->removeSpace($houses->last());
        $this->assertSame(3, $account->fresh()->activeSpaces()->count());

        // The bill's own historical snapshot is untouched.
        $this->assertSame(4, $bill->fresh()->coveredSpaces()->count());
    }

    public function test_settlement_can_be_recorded_against_an_allocation(): void
    {
        [$landlord, $account] = $this->setupSharedAccount();

        Livewire::actingAs($landlord)->test(LandlordIndex::class)
            ->call('startRecordBill', $account->id)
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '3000')
            ->set('bill_allocation_method', 'equal_split')
            ->call('recordBill');

        $allocation = UtilityTenantAllocation::first();

        Livewire::actingAs($landlord)->test(LandlordIndex::class)
            ->call('startSettle', $allocation->id)
            ->set('settlement_amount', '500')
            ->set('settlement_date', now()->toDateString())
            ->call('recordSettlement')
            ->assertHasNoErrors();

        $this->assertEqualsWithDelta(500.0, $allocation->fresh()->outstandingBalance(), 0.01);

        // Overpaying beyond what's outstanding is rejected.
        $component = Livewire::actingAs($landlord)->test(LandlordIndex::class)
            ->call('startSettle', $allocation->id)
            ->set('settlement_amount', '9999')
            ->set('settlement_date', now()->toDateString())
            ->call('recordSettlement');

        $component->assertHasErrors('settlement_amount');
    }

    public function test_individual_direct_allocates_the_whole_bill_to_the_one_occupying_tenancy(): void
    {
        $this->seed(RoleSeeder::class);
        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);
        $property = Property::create(['landlord_id' => $landlord->id, 'name' => 'Individual Bill Property', 'type' => 'apartment', 'address' => '1 Road', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'Block A']);
        $house = House::create([
            'block_id' => $block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'separate_meter', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $property->id, 'block_id' => $block->id, 'house_id' => $house->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        $tenant = Tenant::create(['name' => 'Individual Bill Tenant', 'phone' => '0700000001', 'payment_due_day' => 1]);
        $tenancy = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);

        Livewire::actingAs($landlord)->test(LandlordIndex::class)
            ->call('startRecordBill', $account->id)
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '1500')
            ->set('bill_allocation_method', 'individual_direct')
            ->call('recordBill')
            ->assertHasNoErrors();

        $allocations = UtilityTenantAllocation::all();
        $this->assertCount(1, $allocations);
        $this->assertSame($tenancy->id, $allocations->first()->tenancy_id);
        $this->assertEqualsWithDelta(1500.0, (float) $allocations->first()->allocated_amount, 0.01);

        $bill = \App\Models\UtilityMasterBill::first();
        $this->assertSame(1, $bill->coveredSpaces()->count());
    }

    public function test_individual_direct_on_a_vacant_house_creates_no_allocation(): void
    {
        $this->seed(RoleSeeder::class);
        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);
        $property = Property::create(['landlord_id' => $landlord->id, 'name' => 'Vacant Bill Property', 'type' => 'apartment', 'address' => '1 Road', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'Block A']);
        $house = House::create([
            'block_id' => $block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'separate_meter', 'status' => 'vacant',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $property->id, 'block_id' => $block->id, 'house_id' => $house->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);

        Livewire::actingAs($landlord)->test(LandlordIndex::class)
            ->call('startRecordBill', $account->id)
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '1500')
            ->set('bill_allocation_method', 'individual_direct')
            ->call('recordBill')
            ->assertHasNoErrors();

        $this->assertSame(0, UtilityTenantAllocation::count());
    }
}
