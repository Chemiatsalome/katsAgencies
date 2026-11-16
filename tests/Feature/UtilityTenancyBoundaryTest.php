<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\House;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityBalanceSubmission;
use App\Models\UtilityMeterReading;
use App\Services\TenancyProvisioningService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Never transfer an outgoing tenant's utility liability to an incoming
 * tenant" — the core invariant the whole schema is built around.
 */
class UtilityTenancyBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_b_does_not_inherit_tenant_as_balance_submissions_or_readings_on_the_same_house(): void
    {
        $this->seed(RoleSeeder::class);

        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);

        $property = Property::create([
            'landlord_id' => $landlord->id,
            'name' => 'Boundary Test Property',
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
            'water_arrangement' => 'separate_meter',
            'status' => 'occupied',
        ]);

        $account = UtilityAccount::create([
            'property_id' => $property->id,
            'block_id' => $block->id,
            'house_id' => $house->id,
            'utility_type' => 'electricity',
            'arrangement' => 'individual',
            'status' => 'active',
            'effective_from' => now()->subYear()->toDateString(),
        ]);

        $tenantA = Tenant::create(['name' => 'Tenant A', 'phone' => '0700000001', 'payment_due_day' => 1]);
        $tenancyA = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenantA, [
            'house_id' => $house->id,
            'move_in_date' => now()->subYear()->toDateString(),
            'monthly_rent' => 10000,
            'deposit_required' => 10000,
            'rent_due_day' => 1,
        ]);

        UtilityBalanceSubmission::create([
            'utility_account_id' => $account->id,
            'tenancy_id' => $tenancyA->id,
            'reported_balance' => 1200,
            'checked_at' => now()->subMonths(2)->toDateString(),
        ]);
        UtilityMeterReading::create([
            'utility_account_id' => $account->id,
            'tenancy_id' => $tenancyA->id,
            'reading_value' => 345.5,
            'reading_date' => now()->subMonths(2)->toDateString(),
            'submission_source' => 'tenant_submitted',
        ]);

        // Tenant A moves out, Tenant B moves into the same house, same account.
        $tenancyA->update(['status' => 'completed', 'move_out_date' => now()->subMonth()->toDateString()]);
        $tenantB = Tenant::create(['name' => 'Tenant B', 'phone' => '0700000002', 'payment_due_day' => 1]);
        $tenancyB = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenantB, [
            'house_id' => $house->id,
            'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000,
            'deposit_required' => 10000,
            'rent_due_day' => 1,
        ]);

        // Tenant B's own view of this account's history must show nothing of Tenant A's.
        $tenantBSubmissions = UtilityBalanceSubmission::where('utility_account_id', $account->id)
            ->where('tenancy_id', $tenancyB->id)
            ->get();
        $tenantBReadings = UtilityMeterReading::where('utility_account_id', $account->id)
            ->where('tenancy_id', $tenancyB->id)
            ->get();

        $this->assertCount(0, $tenantBSubmissions);
        $this->assertCount(0, $tenantBReadings);

        // Tenant A's own history is untouched and still correctly attributed.
        $this->assertSame(1, UtilityBalanceSubmission::where('tenancy_id', $tenancyA->id)->count());
        $this->assertSame(1, UtilityMeterReading::where('tenancy_id', $tenancyA->id)->count());
        $this->assertSame($tenancyA->id, UtilityBalanceSubmission::first()->tenancy_id);
    }

    public function test_shared_master_submissions_and_readings_are_not_attributed_to_any_single_tenant(): void
    {
        $this->seed(RoleSeeder::class);

        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);

        $property = Property::create([
            'landlord_id' => $landlord->id,
            'name' => 'Shared Boundary Property',
            'type' => 'apartment',
            'address' => '1 Test Road',
            'status' => 'active',
        ]);
        $block = Block::create(['property_id' => $property->id, 'name' => 'Block A']);

        $sharedAccount = UtilityAccount::create([
            'property_id' => $property->id,
            'block_id' => $block->id,
            'utility_type' => 'electricity',
            'arrangement' => 'shared',
            'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);

        $submission = UtilityBalanceSubmission::create([
            'utility_account_id' => $sharedAccount->id,
            'reported_balance' => 5000,
            'checked_at' => now()->toDateString(),
        ]);
        $reading = UtilityMeterReading::create([
            'utility_account_id' => $sharedAccount->id,
            'reading_value' => 1000,
            'reading_date' => now()->toDateString(),
            'submission_source' => 'landlord_recorded',
        ]);

        $this->assertNull($submission->tenancy_id);
        $this->assertNull($reading->tenancy_id);
    }
}
