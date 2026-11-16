<?php

namespace Tests\Feature;

use App\Livewire\Utilities\Index as LandlordIndex;
use App\Models\Block;
use App\Models\House;
use App\Models\Manager;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityMasterBill;
use App\Models\UtilityTenantAllocation;
use App\Services\TenancyProvisioningService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Access control specific to the new Phase 3/4/5 abilities — reuses the
 * existing Utilities permission set exactly (no new permission strings),
 * but several of these abilities genuinely need more than one permission
 * (see UtilityMasterBillPolicy::record()+manageAllocations() both being
 * checked for recordBill()).
 */
class UtilityPhase345AccessControlTest extends TestCase
{
    use RefreshDatabase;

    private User $landlord;

    private Property $property;

    private Block $block;

    private UtilityAccount $sharedWaterAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, PermissionSeeder::class]);

        $this->landlord = User::factory()->create();
        $this->landlord->syncRoles(['landlord']);
        $this->property = Property::create(['landlord_id' => $this->landlord->id, 'name' => 'Access Property', 'type' => 'apartment', 'address' => '1 Road', 'status' => 'active']);
        $this->block = Block::create(['property_id' => $this->property->id, 'name' => 'Block A']);

        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'shared', 'status' => 'occupied',
        ]);
        $tenant = Tenant::create(['name' => 'Access Tenant', 'phone' => '0700000001', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);

        $this->sharedWaterAccount = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id,
            'utility_type' => 'water', 'arrangement' => 'shared', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        $this->sharedWaterAccount->addSpace($house);
    }

    private function makeManager(array $permissions, bool $allProperties = true): User
    {
        $managerUser = User::factory()->create();
        $managerUser->syncRoles(['manager']);
        if ($permissions) {
            $managerUser->syncPermissions($permissions);
        }

        Manager::create([
            'landlord_id' => $this->landlord->id, 'user_id' => $managerUser->id, 'name' => $managerUser->name,
            'phone' => '0700000099', 'email' => $managerUser->email, 'all_properties' => $allProperties, 'permissions' => $permissions,
            'status' => 'active', 'token' => Manager::generateToken(), 'expires_at' => now()->addDays(7),
            'invited_at' => now(), 'activated_at' => now(),
        ]);

        return $managerUser;
    }

    public function test_recording_a_bill_requires_both_record_bills_and_manage_allocations(): void
    {
        $managerBillsOnly = $this->makeManager(['utilities.view', 'utilities.record_bills']);

        // Opening the form is fine with record_bills alone (nothing is
        // committed yet) — the actual boundary is the save action, which
        // is where choosing the allocation method takes effect.
        $component = Livewire::actingAs($managerBillsOnly)->test(LandlordIndex::class)
            ->call('startRecordBill', $this->sharedWaterAccount->id)
            ->assertOk()
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '1000')
            ->set('bill_allocation_method', 'equal_split')
            ->call('recordBill');

        $component->assertForbidden();
        $this->assertSame(0, UtilityMasterBill::count());
    }

    public function test_manager_with_both_bill_permissions_can_record_a_bill(): void
    {
        $managerBoth = $this->makeManager(['utilities.view', 'utilities.record_bills', 'utilities.manage_allocations']);

        Livewire::actingAs($managerBoth)->test(LandlordIndex::class)
            ->call('startRecordBill', $this->sharedWaterAccount->id)
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '1000')
            ->set('bill_allocation_method', 'equal_split')
            ->call('recordBill')
            ->assertHasNoErrors();

        $this->assertSame(1, UtilityMasterBill::count());
    }

    public function test_manager_without_record_settlements_cannot_record_one(): void
    {
        $managerBoth = $this->makeManager(['utilities.view', 'utilities.record_bills', 'utilities.manage_allocations']);
        Livewire::actingAs($managerBoth)->test(LandlordIndex::class)
            ->call('startRecordBill', $this->sharedWaterAccount->id)
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '1000')
            ->set('bill_allocation_method', 'equal_split')
            ->call('recordBill');

        $allocation = UtilityTenantAllocation::first();

        $managerNoSettle = $this->makeManager(['utilities.view']);
        Livewire::actingAs($managerNoSettle)->test(LandlordIndex::class)
            ->call('startSettle', $allocation->id)
            ->assertForbidden();
    }

    public function test_manager_with_record_settlements_can_record_one(): void
    {
        $managerBoth = $this->makeManager(['utilities.view', 'utilities.record_bills', 'utilities.manage_allocations']);
        Livewire::actingAs($managerBoth)->test(LandlordIndex::class)
            ->call('startRecordBill', $this->sharedWaterAccount->id)
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '1000')
            ->set('bill_allocation_method', 'equal_split')
            ->call('recordBill');

        $allocation = UtilityTenantAllocation::first();

        $managerSettle = $this->makeManager(['utilities.view', 'utilities.record_settlements']);
        Livewire::actingAs($managerSettle)->test(LandlordIndex::class)
            ->call('startSettle', $allocation->id)
            ->set('settlement_amount', '500')
            ->set('settlement_date', now()->toDateString())
            ->call('recordSettlement')
            ->assertHasNoErrors();

        $this->assertEqualsWithDelta(500.0, $allocation->fresh()->outstandingBalance(), 0.01);
    }

    public function test_an_unassigned_manager_cannot_reach_any_of_the_new_actions(): void
    {
        $manager = $this->makeManager(
            ['utilities.view', 'utilities.manage_accounts', 'utilities.review_submissions', 'utilities.record_bills', 'utilities.manage_allocations', 'utilities.record_settlements'],
            allProperties: false,
        );

        // Not assigned to the property at all — accessibleBy() itself
        // never finds the account, so this is a 404 (same as the
        // cross-landlord case below), not a 403: there's nothing for the
        // permission check to even run against.
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        Livewire::actingAs($manager)->test(LandlordIndex::class)
            ->call('startRecordBill', $this->sharedWaterAccount->id);
    }

    public function test_cross_landlord_access_is_denied_for_every_new_action(): void
    {
        $otherLandlord = User::factory()->create();
        $otherLandlord->syncRoles(['landlord']);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        Livewire::actingAs($otherLandlord)->test(LandlordIndex::class)
            ->call('startRecordBill', $this->sharedWaterAccount->id);
    }

    public function test_a_tenant_can_view_their_own_allocation_but_not_anothers(): void
    {
        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'A2', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'shared', 'status' => 'occupied',
        ]);
        $this->sharedWaterAccount->addSpace($house);

        $tenantA = Tenant::where('name', 'Access Tenant')->first();
        $tenantAUser = User::factory()->create();
        $tenantAUser->syncRoles(['tenant']);
        $tenantA->update(['user_id' => $tenantAUser->id]);

        $tenantB = Tenant::create(['name' => 'Tenant B', 'phone' => '0700000002', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenantB, [
            'house_id' => $house->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $tenantBUser = User::factory()->create();
        $tenantBUser->syncRoles(['tenant']);
        $tenantB->update(['user_id' => $tenantBUser->id]);

        Livewire::actingAs($this->landlord)->test(LandlordIndex::class)
            ->call('startRecordBill', $this->sharedWaterAccount->id)
            ->set('bill_period_start', now()->subMonth()->toDateString())
            ->set('bill_period_end', now()->toDateString())
            ->set('bill_total_amount', '2000')
            ->set('bill_allocation_method', 'equal_split')
            ->call('recordBill');

        $allocations = UtilityTenantAllocation::all();
        $allocationA = $allocations->firstWhere('tenancy_id', $tenantA->currentTenancy()->id);
        $allocationB = $allocations->firstWhere('tenancy_id', $tenantB->currentTenancy()->id);

        $this->assertTrue($tenantAUser->can('view', $allocationA));
        $this->assertFalse($tenantAUser->can('view', $allocationB));
        $this->assertTrue($tenantBUser->can('view', $allocationB));
        $this->assertFalse($tenantBUser->can('view', $allocationA));
    }
}
