<?php

namespace Tests\Feature;

use App\Livewire\Tenant\Utilities\Index as TenantIndex;
use App\Livewire\Utilities\Index as LandlordIndex;
use App\Models\AppNotification;
use App\Models\Block;
use App\Models\House;
use App\Models\Manager;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityAllocationSettlement;
use App\Models\UtilityTenantAllocation;
use App\Models\UtilityWaterPaymentReport;
use App\Services\TenancyProvisioningService;
use App\Services\UtilityWaterService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Utilities Phase 8 — water "Mark as Paid", for individual (via
 * individual_direct), shared and landlord-managed accounts alike, since all
 * three now produce a UtilityTenantAllocation through the same recordBill()
 * pipeline. Builds on UtilityWaterAllocationTest's fixtures/shape rather
 * than re-deriving allocation behaviour already covered there.
 */
class UtilityWaterPaymentReportTest extends TestCase
{
    use RefreshDatabase;

    private User $landlord;

    private Property $property;

    private Block $block;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, PermissionSeeder::class]);

        $this->landlord = User::factory()->create();
        $this->landlord->syncRoles(['landlord']);
        $this->property = Property::create(['landlord_id' => $this->landlord->id, 'name' => 'Water Payment Property', 'type' => 'apartment', 'address' => '1 Road', 'status' => 'active']);
        $this->block = Block::create(['property_id' => $this->property->id, 'name' => 'Block A']);
    }

    private function makeTenancy(House $house, string $name): array
    {
        $tenant = Tenant::create(['name' => $name, 'phone' => '07'.random_int(10000000, 99999999), 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $user = User::factory()->create();
        $user->syncRoles(['tenant']);
        $tenant->update(['user_id' => $user->id]);

        return [$tenant, $user];
    }

    public function test_tenant_reports_payment_of_an_individual_water_charge(): void
    {
        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'separate_meter', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $house->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        [$tenant, $tenantUser] = $this->makeTenancy($house, 'Individual Water Tenant');

        $bill = app(UtilityWaterService::class)->recordBill(
            $account, now()->subMonth()->toDateString(), now()->toDateString(), 1500.0,
            null, null, 'individual_direct', $this->landlord->id,
        );
        $allocation = $bill->allocations()->first();
        $this->assertNotNull($allocation);
        $this->assertSame($tenant->currentTenancy()->id, $allocation->tenancy_id);

        Livewire::actingAs($tenantUser)->test(TenantIndex::class)
            ->call('openWaterMarkAsPaidForm', $allocation->id)
            ->assertSet('waterMarkPaid_amount', '1500.00')
            ->set('waterMarkPaid_reference', 'MPX123')
            ->call('submitWaterMarkAsPaid')
            ->assertHasNoErrors();

        $report = UtilityWaterPaymentReport::first();
        $this->assertNotNull($report);
        $this->assertSame($allocation->id, $report->utility_tenant_allocation_id);
        $this->assertSame($tenant->currentTenancy()->id, $report->tenancy_id);
        $this->assertEqualsWithDelta(1500.0, (float) $report->reported_amount, 0.01);
        $this->assertSame('MPX123', $report->reference_text);
        $this->assertSame('tenant_reported', $report->status);

        // The report must never itself move the outstanding balance.
        $this->assertEqualsWithDelta(1500.0, $allocation->fresh()->outstandingBalance(), 0.01);
    }

    public function test_tenant_reports_payment_of_a_shared_water_allocation(): void
    {
        $houseA = House::create([
            'block_id' => $this->block->id, 'house_number' => 'B1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'shared', 'status' => 'occupied',
        ]);
        $houseB = House::create([
            'block_id' => $this->block->id, 'house_number' => 'B2', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'shared', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id,
            'utility_type' => 'water', 'arrangement' => 'shared', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        $account->addSpace($houseA);
        $account->addSpace($houseB);
        [$tenantA, $tenantAUser] = $this->makeTenancy($houseA, 'Shared Water Tenant A');
        [, $tenantBUser] = $this->makeTenancy($houseB, 'Shared Water Tenant B');

        $bill = app(UtilityWaterService::class)->recordBill(
            $account, now()->subMonth()->toDateString(), now()->toDateString(), 2000.0,
            null, null, 'equal_split', $this->landlord->id,
        );
        $allocationA = $bill->allocations()->where('tenancy_id', $tenantA->currentTenancy()->id)->first();

        Livewire::actingAs($tenantAUser)->test(TenantIndex::class)
            ->call('openWaterMarkAsPaidForm', $allocationA->id)
            ->set('waterMarkPaid_amount', '1000')
            ->call('submitWaterMarkAsPaid')
            ->assertHasNoErrors();

        $this->assertSame(1, UtilityWaterPaymentReport::count());

        // Tenant B cannot report against tenant A's allocation — scoped out
        // entirely by the tenancy_id filter, so this is a 404, not a 403.
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        Livewire::actingAs($tenantBUser)->test(TenantIndex::class)
            ->call('openWaterMarkAsPaidForm', $allocationA->id);
    }

    public function test_landlord_acknowledges_and_disputes_water_payment_reports(): void
    {
        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'C1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'separate_meter', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $house->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        [$tenant, $tenantUser] = $this->makeTenancy($house, 'Review Tenant');

        $bill = app(UtilityWaterService::class)->recordBill(
            $account, now()->subMonth()->toDateString(), now()->toDateString(), 800.0,
            null, null, 'individual_direct', $this->landlord->id,
        );
        $allocation = $bill->allocations()->first();

        Livewire::actingAs($tenantUser)->test(TenantIndex::class)
            ->call('openWaterMarkAsPaidForm', $allocation->id)
            ->set('waterMarkPaid_amount', '800')
            ->call('submitWaterMarkAsPaid');

        $this->assertTrue(AppNotification::where('event_type', 'utility_water_payment_reported')->exists());

        $report = UtilityWaterPaymentReport::first();

        Livewire::actingAs($this->landlord)->test(LandlordIndex::class)
            ->set('tab', 'water')
            ->call('acknowledgeWaterPaymentReport', $report->id)
            ->assertHasNoErrors();

        $report->refresh();
        $this->assertSame('landlord_acknowledged', $report->status);
        $this->assertTrue(AppNotification::where('notifiable_type', $tenant->getMorphClass())
            ->where('notifiable_id', $tenant->id)
            ->where('event_type', 'utility_water_payment_acknowledged')->exists());
        // Acknowledging is explicitly not the same as an actual settlement.
        $this->assertSame(0, UtilityAllocationSettlement::count());
        $this->assertEqualsWithDelta(800.0, $allocation->fresh()->outstandingBalance(), 0.01);

        // A second, later report — same amount still owed, reported again
        // on a different day — disputed this time. A different date keeps
        // this a genuinely distinct report rather than the exact-repeat
        // UtilityWaterService::reportPayment() itself now dedupes against.
        Livewire::actingAs($tenantUser)->test(TenantIndex::class)
            ->call('openWaterMarkAsPaidForm', $allocation->id)
            ->set('waterMarkPaid_amount', '800')
            ->set('waterMarkPaid_date', now()->subDay()->toDateString())
            ->call('submitWaterMarkAsPaid');

        $secondReport = UtilityWaterPaymentReport::where('id', '!=', $report->id)->first();

        Livewire::actingAs($this->landlord)->test(LandlordIndex::class)
            ->set('tab', 'water')
            ->call('startDisputeWaterPaymentReport', $secondReport->id)
            ->set('water_payment_dispute_reason', 'No matching M-Pesa transaction found')
            ->call('disputeWaterPaymentReport')
            ->assertHasNoErrors();

        $secondReport->refresh();
        $this->assertSame('disputed', $secondReport->status);
        $this->assertTrue(AppNotification::where('notifiable_type', $tenant->getMorphClass())
            ->where('event_type', 'utility_water_payment_disputed')->exists());
    }

    public function test_landlord_can_still_record_an_actual_settlement_separately(): void
    {
        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'D1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'separate_meter', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $house->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        $this->makeTenancy($house, 'Settle Tenant');

        $bill = app(UtilityWaterService::class)->recordBill(
            $account, now()->subMonth()->toDateString(), now()->toDateString(), 600.0,
            null, null, 'individual_direct', $this->landlord->id,
        );
        $allocation = $bill->allocations()->first();

        Livewire::actingAs($this->landlord)->test(LandlordIndex::class)
            ->set('tab', 'water')
            ->call('startSettle', $allocation->id)
            ->set('settlement_amount', '600')
            ->set('settlement_date', now()->toDateString())
            ->call('recordSettlement')
            ->assertHasNoErrors();

        $this->assertEqualsWithDelta(0.0, $allocation->fresh()->outstandingBalance(), 0.01);
    }

    public function test_manager_without_review_permission_cannot_acknowledge_a_water_payment_report(): void
    {
        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'E1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'separate_meter', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $house->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        [, $tenantUser] = $this->makeTenancy($house, 'Permission Tenant');

        $bill = app(UtilityWaterService::class)->recordBill(
            $account, now()->subMonth()->toDateString(), now()->toDateString(), 450.0,
            null, null, 'individual_direct', $this->landlord->id,
        );
        $allocation = $bill->allocations()->first();

        Livewire::actingAs($tenantUser)->test(TenantIndex::class)
            ->call('openWaterMarkAsPaidForm', $allocation->id)
            ->set('waterMarkPaid_amount', '450')
            ->call('submitWaterMarkAsPaid');

        $report = UtilityWaterPaymentReport::first();

        $managerUser = User::factory()->create();
        $managerUser->syncRoles(['manager']);
        $managerUser->syncPermissions(['utilities.view']);
        Manager::create([
            'landlord_id' => $this->landlord->id, 'user_id' => $managerUser->id, 'name' => $managerUser->name,
            'phone' => '0700000099', 'email' => $managerUser->email, 'all_properties' => true, 'permissions' => ['utilities.view'],
            'status' => 'active', 'token' => Manager::generateToken(), 'expires_at' => now()->addDays(7),
            'invited_at' => now(), 'activated_at' => now(),
        ]);

        Livewire::actingAs($managerUser)->test(LandlordIndex::class)
            ->set('tab', 'water')
            ->call('acknowledgeWaterPaymentReport', $report->id)
            ->assertForbidden();
    }

    public function test_an_unassigned_manager_cannot_reach_another_landlords_water_reports(): void
    {
        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'F1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'separate_meter', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $house->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        $this->makeTenancy($house, 'Unassigned Tenant');

        $bill = app(UtilityWaterService::class)->recordBill(
            $account, now()->subMonth()->toDateString(), now()->toDateString(), 300.0,
            null, null, 'individual_direct', $this->landlord->id,
        );
        $allocation = $bill->allocations()->first();

        $report = app(UtilityWaterService::class)->reportPayment(
            $allocation, $allocation->tenancy, 300.0, now()->toDateString(), $allocation->tenancy->tenant->user_id,
        );

        $manager = User::factory()->create();
        $manager->syncRoles(['manager']);
        $manager->syncPermissions(['utilities.view', 'utilities.review_submissions']);
        Manager::create([
            'landlord_id' => $this->landlord->id, 'user_id' => $manager->id, 'name' => $manager->name,
            'phone' => '0700000098', 'email' => $manager->email, 'all_properties' => false,
            'permissions' => ['utilities.view', 'utilities.review_submissions'],
            'status' => 'active', 'token' => Manager::generateToken(), 'expires_at' => now()->addDays(7),
            'invited_at' => now(), 'activated_at' => now(),
        ]);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        Livewire::actingAs($manager)->test(LandlordIndex::class)
            ->set('tab', 'water')
            ->call('acknowledgeWaterPaymentReport', $report->id);
    }

    public function test_former_tenants_water_payment_reports_are_not_visible_to_the_new_occupant(): void
    {
        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'G1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'separate_meter', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $house->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        [$formerTenant, $formerTenantUser] = $this->makeTenancy($house, 'Former Water Tenant');

        $bill = app(UtilityWaterService::class)->recordBill(
            $account, now()->subMonth()->toDateString(), now()->toDateString(), 777.25,
            null, null, 'individual_direct', $this->landlord->id,
        );
        $allocation = $bill->allocations()->first();

        Livewire::actingAs($formerTenantUser)->test(TenantIndex::class)
            ->call('openWaterMarkAsPaidForm', $allocation->id)
            ->set('waterMarkPaid_amount', '777.25')
            ->call('submitWaterMarkAsPaid');

        $formerTenant->currentTenancy()->update(['status' => 'completed', 'move_out_date' => now()->toDateString()]);

        $newTenant = Tenant::create(['name' => 'New Water Tenant', 'phone' => '0700000077', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($newTenant, [
            'house_id' => $house->id, 'move_in_date' => now()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $newTenantUser = User::factory()->create();
        $newTenantUser->syncRoles(['tenant']);
        $newTenant->update(['user_id' => $newTenantUser->id]);

        $html = $this->actingAs($newTenantUser)->get(route('tenant.utilities'))->getContent();
        $this->assertStringNotContainsString('777.25', $html);
    }
}
