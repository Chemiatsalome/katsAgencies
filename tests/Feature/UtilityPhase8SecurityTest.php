<?php

namespace Tests\Feature;

use App\Livewire\Tenant\Utilities\Index as TenantIndex;
use App\Livewire\Utilities\Index as LandlordIndex;
use App\Models\Block;
use App\Models\House;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityAllocationSettlement;
use App\Models\UtilityBalanceSubmission;
use App\Models\UtilityWaterPaymentReport;
use App\Services\TenancyProvisioningService;
use App\Services\UtilityBalanceReportingService;
use App\Services\UtilityWaterService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Utilities Phase 8 final verification — the specific checks named in the
 * "Final Phase 8 Verification and Commit" task: duplicate-submission
 * safety, cross-tenant/former-tenant isolation, tenant inability to
 * self-acknowledge/dispute, and partial-report/settlement separation.
 * Builds on UtilityWaterPaymentReportTest/UtilityKplcMarkAsPaidTest's own
 * fixtures rather than re-deriving the base allocation/submission setup.
 */
class UtilityPhase8SecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $landlord;

    private Property $property;

    private Block $block;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->landlord = User::factory()->create();
        $this->landlord->syncRoles(['landlord']);
        $this->property = Property::create(['landlord_id' => $this->landlord->id, 'name' => 'Security Property', 'type' => 'apartment', 'address' => '1 Road', 'status' => 'active']);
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

    public function test_a_rapid_duplicate_electricity_balance_submission_does_not_create_two_rows(): void
    {
        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'included', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $house->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'active',
            'account_or_meter_number' => '00112233445', 'account_number_source' => 'landlord_entered',
            'effective_from' => now()->toDateString(),
        ]);
        [, $tenantUser] = $this->makeTenancy($house, 'Dup Electricity Tenant');
        $tenancy = $tenantUser->tenant->currentTenancy();

        app(UtilityBalanceReportingService::class)->submit($account, $tenancy, 500.0, now()->toDateString(), $tenantUser->id);
        // Simulates a double-click/network retry — identical values, immediately after.
        app(UtilityBalanceReportingService::class)->submit($account, $tenancy, 500.0, now()->toDateString(), $tenantUser->id);

        $this->assertSame(1, UtilityBalanceSubmission::count());
    }

    public function test_a_rapid_duplicate_water_payment_report_does_not_create_two_rows(): void
    {
        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'A2', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'separate_meter', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $house->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        [, $tenantUser] = $this->makeTenancy($house, 'Dup Water Tenant');
        $tenancy = $tenantUser->tenant->currentTenancy();

        $bill = app(UtilityWaterService::class)->recordBill(
            $account, now()->subMonth()->toDateString(), now()->toDateString(), 900.0,
            null, null, 'individual_direct', $this->landlord->id,
        );
        $allocation = $bill->allocations()->first();

        app(UtilityWaterService::class)->reportPayment($allocation, $tenancy, 900.0, now()->toDateString(), $tenantUser->id);
        app(UtilityWaterService::class)->reportPayment($allocation, $tenancy, 900.0, now()->toDateString(), $tenantUser->id);

        $this->assertSame(1, UtilityWaterPaymentReport::count());
    }

    public function test_a_different_amount_submitted_immediately_after_is_never_treated_as_a_duplicate(): void
    {
        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'A3', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'included', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $house->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'active',
            'account_or_meter_number' => '00998877665', 'account_number_source' => 'landlord_entered',
            'effective_from' => now()->toDateString(),
        ]);
        [, $tenantUser] = $this->makeTenancy($house, 'Distinct Report Tenant');
        $tenancy = $tenantUser->tenant->currentTenancy();

        app(UtilityBalanceReportingService::class)->submit($account, $tenancy, 500.0, now()->toDateString(), $tenantUser->id);
        app(UtilityBalanceReportingService::class)->submit($account, $tenancy, 250.0, now()->toDateString(), $tenantUser->id);

        $this->assertSame(2, UtilityBalanceSubmission::count());
    }

    public function test_tampering_with_the_allocation_id_at_submit_time_is_still_rejected(): void
    {
        $houseA = House::create([
            'block_id' => $this->block->id, 'house_number' => 'B1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'separate_meter', 'status' => 'occupied',
        ]);
        $houseB = House::create([
            'block_id' => $this->block->id, 'house_number' => 'B2', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'separate_meter', 'status' => 'occupied',
        ]);
        $accountA = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $houseA->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        $accountB = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $houseB->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        [, $tenantAUser] = $this->makeTenancy($houseA, 'Tamper Tenant A');
        [, $tenantBUser] = $this->makeTenancy($houseB, 'Tamper Tenant B');

        $billA = app(UtilityWaterService::class)->recordBill($accountA, now()->subMonth()->toDateString(), now()->toDateString(), 400.0, null, null, 'individual_direct', $this->landlord->id);
        $billB = app(UtilityWaterService::class)->recordBill($accountB, now()->subMonth()->toDateString(), now()->toDateString(), 600.0, null, null, 'individual_direct', $this->landlord->id);
        $allocationA = $billA->allocations()->first();
        $allocationB = $billB->allocations()->first();

        // Tenant A legitimately opens the form for their own allocation,
        // then the request is crafted to submit against B's allocation id
        // instead — submitWaterMarkAsPaid() must re-check ownership itself,
        // not trust that opening the form already proved it.
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        Livewire::actingAs($tenantAUser)->test(TenantIndex::class)
            ->call('openWaterMarkAsPaidForm', $allocationA->id)
            ->set('waterMarkPaidAllocationId', $allocationB->id)
            ->set('waterMarkPaid_amount', '600')
            ->call('submitWaterMarkAsPaid');
    }

    public function test_tenant_cannot_acknowledge_their_own_electricity_balance_report(): void
    {
        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'C1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'included', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $house->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'active',
            'account_or_meter_number' => '00112200334', 'account_number_source' => 'landlord_entered',
            'effective_from' => now()->toDateString(),
        ]);
        [, $tenantUser] = $this->makeTenancy($house, 'Self-Ack Tenant');
        $tenancy = $tenantUser->tenant->currentTenancy();

        $submission = app(UtilityBalanceReportingService::class)->submit($account, $tenancy, 500.0, now()->toDateString(), $tenantUser->id);

        // The tenant component has no acknowledge/dispute action at all.
        // A tenant has zero accessibleBy() properties, so the landlord
        // component's own lookup never even finds the row — a 404, same
        // as every other "this user can't see this exists" case in this
        // suite (e.g. the unassigned-manager/cross-landlord tests), not a
        // 403: there's nothing for an authorization check to run against.
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        Livewire::actingAs($tenantUser)->test(LandlordIndex::class)
            ->set('tab', 'electricity')
            ->call('acknowledgeSubmission', $submission->id);
    }

    public function test_tenant_cannot_acknowledge_their_own_water_payment_report(): void
    {
        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'C2', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'separate_meter', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $house->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        [, $tenantUser] = $this->makeTenancy($house, 'Self-Ack Water Tenant');
        $tenancy = $tenantUser->tenant->currentTenancy();

        $bill = app(UtilityWaterService::class)->recordBill($account, now()->subMonth()->toDateString(), now()->toDateString(), 350.0, null, null, 'individual_direct', $this->landlord->id);
        $allocation = $bill->allocations()->first();
        $report = app(UtilityWaterService::class)->reportPayment($allocation, $tenancy, 350.0, now()->toDateString(), $tenantUser->id);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        Livewire::actingAs($tenantUser)->test(LandlordIndex::class)
            ->set('tab', 'water')
            ->call('acknowledgeWaterPaymentReport', $report->id);
    }

    public function test_tenant_cannot_dispute_their_own_water_payment_report(): void
    {
        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'C3', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'separate_meter', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $house->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        [, $tenantUser] = $this->makeTenancy($house, 'Self-Dispute Water Tenant');
        $tenancy = $tenantUser->tenant->currentTenancy();

        $bill = app(UtilityWaterService::class)->recordBill($account, now()->subMonth()->toDateString(), now()->toDateString(), 250.0, null, null, 'individual_direct', $this->landlord->id);
        $allocation = $bill->allocations()->first();
        $report = app(UtilityWaterService::class)->reportPayment($allocation, $tenancy, 250.0, now()->toDateString(), $tenantUser->id);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        Livewire::actingAs($tenantUser)->test(LandlordIndex::class)
            ->set('tab', 'water')
            ->call('startDisputeWaterPaymentReport', $report->id);
    }

    public function test_former_tenant_cannot_report_against_the_new_occupants_allocation(): void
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
        [$formerTenant, $formerTenantUser] = $this->makeTenancy($house, 'Former Occupant');

        $formerTenant->currentTenancy()->update(['status' => 'completed', 'move_out_date' => now()->toDateString()]);

        [$newTenant] = $this->makeTenancy($house, 'New Occupant');

        $bill = app(UtilityWaterService::class)->recordBill($account, now()->toDateString(), now()->addMonth()->toDateString(), 500.0, null, null, 'individual_direct', $this->landlord->id);
        $allocation = $bill->allocations()->first();
        $this->assertSame($newTenant->currentTenancy()->id, $allocation->tenancy_id);

        // The former tenant's own currentTenancy() is now null (their
        // tenancy is 'completed'), so submit() rejects them outright —
        // this is never reachable by id guessing either, since the
        // allocation belongs to a different tenancy_id than any of theirs.
        $this->assertFalse($formerTenantUser->can('submit', [UtilityWaterPaymentReport::class, $allocation]));

        // currentTenancy()'s own abort_if(!$tenancy, 404) fires first here
        // (the former tenant has no current tenancy at all) — Livewire's
        // test harness surfaces that as a 404 response, not a raised
        // exception (matches this codebase's established pattern, e.g.
        // TenantRentAndTenancyModuleTest's own download-receipt tests).
        Livewire::actingAs($formerTenantUser)->test(TenantIndex::class)
            ->call('openWaterMarkAsPaidForm', $allocation->id)
            ->assertStatus(404);
    }

    public function test_a_partial_water_payment_report_never_reduces_the_outstanding_balance_by_itself(): void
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
        [, $tenantUser] = $this->makeTenancy($house, 'Partial Payment Tenant');
        $tenancy = $tenantUser->tenant->currentTenancy();

        $bill = app(UtilityWaterService::class)->recordBill($account, now()->subMonth()->toDateString(), now()->toDateString(), 1000.0, null, null, 'individual_direct', $this->landlord->id);
        $allocation = $bill->allocations()->first();

        $report = app(UtilityWaterService::class)->reportPayment($allocation, $tenancy, 300.0, now()->toDateString(), $tenantUser->id);
        $this->assertEqualsWithDelta(1000.0, $allocation->fresh()->outstandingBalance(), 0.01);

        app(UtilityWaterService::class)->acknowledgePaymentReport($report, $this->landlord->id);
        $this->assertEqualsWithDelta(1000.0, $allocation->fresh()->outstandingBalance(), 0.01);
        $this->assertSame(0, UtilityAllocationSettlement::count());

        // Only an explicit, separate settlement — for the partial amount
        // actually confirmed — ever moves the outstanding balance.
        app(UtilityWaterService::class)->recordSettlement($allocation, 300.0, now()->toDateString(), $this->landlord->id);
        $this->assertEqualsWithDelta(700.0, $allocation->fresh()->outstandingBalance(), 0.01);
    }

    public function test_manager_with_review_permission_but_unassigned_to_the_property_cannot_acknowledge(): void
    {
        $house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'F1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'included', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $house->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'active',
            'account_or_meter_number' => '00112200001', 'account_number_source' => 'landlord_entered',
            'effective_from' => now()->toDateString(),
        ]);
        [, $tenantUser] = $this->makeTenancy($house, 'Unassigned Mgr Tenant');
        $tenancy = $tenantUser->tenant->currentTenancy();

        $submission = app(UtilityBalanceReportingService::class)->submit($account, $tenancy, 500.0, now()->toDateString(), $tenantUser->id);

        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $manager = User::factory()->create();
        $manager->syncRoles(['manager']);
        $manager->syncPermissions(['utilities.view', 'utilities.review_submissions']);
        \App\Models\Manager::create([
            'landlord_id' => $this->landlord->id, 'user_id' => $manager->id, 'name' => $manager->name,
            'phone' => '0700000097', 'email' => $manager->email, 'all_properties' => false,
            'permissions' => ['utilities.view', 'utilities.review_submissions'],
            'status' => 'active', 'token' => \App\Models\Manager::generateToken(), 'expires_at' => now()->addDays(7),
            'invited_at' => now(), 'activated_at' => now(),
        ]);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        Livewire::actingAs($manager)->test(LandlordIndex::class)
            ->set('tab', 'electricity')
            ->call('acknowledgeSubmission', $submission->id);
    }
}
