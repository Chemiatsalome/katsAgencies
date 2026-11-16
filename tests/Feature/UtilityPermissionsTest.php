<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\House;
use App\Models\Manager;
use App\Models\Property;
use App\Models\User;
use App\Models\UtilityAccount;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UtilityPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private User $landlord;

    private Property $assignedProperty;

    private Property $unassignedProperty;

    private UtilityAccount $assignedAccount;

    private UtilityAccount $unassignedAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, PermissionSeeder::class]);

        $this->landlord = User::factory()->create();
        $this->landlord->syncRoles(['landlord']);

        $this->assignedProperty = $this->makeProperty('Assigned Property');
        $this->unassignedProperty = $this->makeProperty('Unassigned Property');

        $this->assignedAccount = $this->makeAccount($this->assignedProperty);
        $this->unassignedAccount = $this->makeAccount($this->unassignedProperty);
    }

    private function makeProperty(string $name): Property
    {
        $property = Property::create([
            'landlord_id' => $this->landlord->id,
            'name' => $name,
            'type' => 'apartment',
            'address' => '1 Test Road',
            'status' => 'active',
        ]);

        $block = Block::create(['property_id' => $property->id, 'name' => 'Block A']);

        House::create([
            'block_id' => $block->id,
            'house_number' => 'A1',
            'type' => 'one_bedroom',
            'monthly_rent' => 10000,
            'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter',
            'water_arrangement' => 'separate_meter',
            'status' => 'vacant',
        ]);

        return $property;
    }

    private function makeAccount(Property $property): UtilityAccount
    {
        return UtilityAccount::create([
            'property_id' => $property->id,
            'block_id' => $property->blocks->first()->id ?? Block::where('property_id', $property->id)->first()->id,
            'utility_type' => 'water',
            'arrangement' => 'shared',
            'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
    }

    /** A manager scoped to exactly one property, with the given permissions granted directly. */
    private function makeManager(array $permissions = [], bool $allProperties = false): User
    {
        $managerUser = User::factory()->create();
        $managerUser->syncRoles(['manager']);

        if ($permissions) {
            $managerUser->syncPermissions($permissions);
        }

        $manager = Manager::create([
            'landlord_id' => $this->landlord->id,
            'user_id' => $managerUser->id,
            'name' => $managerUser->name,
            'phone' => '0700000001',
            'email' => $managerUser->email,
            'all_properties' => $allProperties,
            'permissions' => $permissions,
            'status' => 'active',
            'token' => Manager::generateToken(),
            'expires_at' => now()->addDays(7),
            'invited_at' => now(),
            'activated_at' => now(),
        ]);

        if (! $allProperties) {
            $manager->properties()->attach($this->assignedProperty->id);
        }

        return $managerUser;
    }

    public function test_landlord_can_do_everything_regardless_of_permissions(): void
    {
        $this->assertTrue($this->landlord->can('view', $this->assignedAccount));
        $this->assertTrue($this->landlord->can('create', UtilityAccount::class));
        $this->assertTrue($this->landlord->can('update', $this->assignedAccount));
        $this->assertTrue($this->landlord->can('supersede', $this->assignedAccount));
        $this->assertTrue($this->landlord->can('manageSpaces', $this->assignedAccount));
    }

    public function test_manager_without_manage_accounts_permission_cannot_create_or_update_accounts(): void
    {
        $manager = $this->makeManager([], allProperties: true);

        $this->assertFalse($manager->can('create', UtilityAccount::class));
        $this->assertFalse($manager->can('update', $this->assignedAccount));
    }

    public function test_manager_with_manage_accounts_permission_can_create_and_update_accounts(): void
    {
        $manager = $this->makeManager(['utilities.manage_accounts'], allProperties: true);

        $this->assertTrue($manager->can('create', UtilityAccount::class));
        $this->assertTrue($manager->can('update', $this->assignedAccount));
    }

    public function test_manager_access_is_restricted_to_assigned_properties(): void
    {
        $manager = $this->makeManager(['utilities.manage_accounts', 'utilities.view'], allProperties: false);

        $this->assertTrue($manager->can('view', $this->assignedAccount));
        $this->assertFalse($manager->can('view', $this->unassignedAccount));
        $this->assertTrue($manager->can('update', $this->assignedAccount));
        $this->assertFalse($manager->can('update', $this->unassignedAccount));
    }

    public function test_manager_can_never_supersede_an_account_even_with_manage_accounts_permission(): void
    {
        $manager = $this->makeManager(['utilities.manage_accounts'], allProperties: true);

        $this->assertFalse($manager->can('supersede', $this->assignedAccount));
    }

    public function test_manager_can_never_change_shared_account_space_membership_even_with_manage_accounts_permission(): void
    {
        $manager = $this->makeManager(['utilities.manage_accounts'], allProperties: true);

        $this->assertFalse($manager->can('manageSpaces', $this->assignedAccount));
    }

    public function test_manager_without_review_submissions_permission_cannot_review_a_balance_submission(): void
    {
        $submission = \App\Models\UtilityBalanceSubmission::create([
            'utility_account_id' => $this->assignedAccount->id,
            'reported_balance' => 500,
            'checked_at' => now()->toDateString(),
        ]);

        $managerWithout = $this->makeManager([], allProperties: true);
        $managerWith = $this->makeManager(['utilities.review_submissions'], allProperties: true);

        $this->assertFalse($managerWithout->can('review', $submission));
        $this->assertTrue($managerWith->can('review', $submission));
    }

    public function test_viewing_an_allocation_does_not_require_record_settlements_permission(): void
    {
        $bill = \App\Models\UtilityMasterBill::create([
            'utility_account_id' => $this->assignedAccount->id,
            'billing_period_start' => now()->subMonth()->toDateString(),
            'billing_period_end' => now()->toDateString(),
            'total_amount' => 1000,
            'allocation_method' => 'equal_split',
        ]);

        $house = House::where('block_id', $this->assignedAccount->block_id)->first();
        $tenant = \App\Models\Tenant::create(['name' => 'Perm Test Tenant', 'phone' => '0700000111', 'payment_due_day' => 1]);
        $tenancy = app(\App\Services\TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id,
            'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000,
            'deposit_required' => 10000,
            'rent_due_day' => 1,
        ]);

        $allocation = \App\Models\UtilityTenantAllocation::create([
            'utility_master_bill_id' => $bill->id,
            'tenancy_id' => $tenancy->id,
            'house_id' => $house->id,
            'allocated_amount' => 500,
            'calculation_basis' => 'equal split test',
            'period_start' => $bill->billing_period_start,
            'period_end' => $bill->billing_period_end,
        ]);

        // utilities.view alone (no record_settlements) is enough to view the allocation/outstanding balance.
        $manager = $this->makeManager(['utilities.view'], allProperties: true);

        $this->assertTrue($manager->can('view', $allocation));
    }
}
