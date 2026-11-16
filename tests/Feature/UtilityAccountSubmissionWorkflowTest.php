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
use App\Services\TenancyProvisioningService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Utilities Phase 3, Workstream A — tenant-assisted account registration
 * and landlord verification/rejection.
 */
class UtilityAccountSubmissionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $landlord;

    private Property $property;

    private Block $block;

    private House $house;

    private UtilityAccount $account;

    private Tenant $tenant;

    private User $tenantUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, PermissionSeeder::class]);

        $this->landlord = User::factory()->create();
        $this->landlord->syncRoles(['landlord']);
        $this->property = Property::create(['landlord_id' => $this->landlord->id, 'name' => 'Submission Property', 'type' => 'apartment', 'address' => '1 Road', 'status' => 'active']);
        $this->block = Block::create(['property_id' => $this->property->id, 'name' => 'Block A']);
        $this->house = House::create([
            'block_id' => $this->block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'shared', 'status' => 'occupied',
        ]);
        $this->account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $this->house->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'pending_setup',
            'effective_from' => now()->toDateString(),
        ]);

        $this->tenant = Tenant::create(['name' => 'Submission Tenant', 'phone' => '0700000001', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($this->tenant, [
            'house_id' => $this->house->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $this->tenantUser = User::factory()->create();
        $this->tenantUser->syncRoles(['tenant']);
        $this->tenant->update(['user_id' => $this->tenantUser->id]);
    }

    public function test_tenant_submits_and_landlord_verifies(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openAccountNumberForm')
            ->set('account_number_input', '00112233445')
            ->call('submitAccountNumber')
            ->assertHasNoErrors();

        $this->account->refresh();
        $this->assertSame('00112233445', $this->account->account_or_meter_number);
        $this->assertSame('tenant_submitted', $this->account->account_number_source);
        $this->assertNull($this->account->account_number_verified_at);

        // Landlord was notified of the submission.
        $this->assertTrue(AppNotification::where('notifiable_type', $this->landlord->getMorphClass())
            ->where('notifiable_id', $this->landlord->id)
            ->where('event_type', 'utility_account_number_submitted')->exists());

        Livewire::actingAs($this->landlord)->test(LandlordIndex::class)
            ->set('tab', 'electricity')
            ->call('verifyAccountNumber', $this->account->id)
            ->assertHasNoErrors();

        $this->account->refresh();
        $this->assertNotNull($this->account->account_number_verified_at);

        // Tenant was notified of the verification.
        $this->assertTrue(AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('notifiable_id', $this->tenant->id)
            ->where('event_type', 'utility_account_verified')->exists());
    }

    public function test_landlord_rejects_an_incorrect_submission_and_tenant_can_resubmit(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openAccountNumberForm')
            ->set('account_number_input', '99988877766')
            ->call('submitAccountNumber');

        Livewire::actingAs($this->landlord)->test(LandlordIndex::class)
            ->set('tab', 'electricity')
            ->call('startReviewAccountNumber', $this->account->id)
            ->set('account_reject_reason', "Doesn't match KPLC format")
            ->call('rejectAccountNumber')
            ->assertHasNoErrors();

        $this->account->refresh();
        $this->assertNull($this->account->account_or_meter_number);
        $this->assertNull($this->account->account_number_source);
        $this->assertSame('pending_setup', $this->account->status);

        $this->assertTrue(AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('event_type', 'utility_account_rejected')->exists());

        // Tenant can now resubmit a corrected number.
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openAccountNumberForm')
            ->set('account_number_input', '00112233445')
            ->call('submitAccountNumber')
            ->assertHasNoErrors();

        $this->assertSame('00112233445', $this->account->fresh()->account_or_meter_number);
    }

    public function test_a_tenant_cannot_submit_or_modify_another_tenants_account(): void
    {
        $otherHouse = House::create([
            'block_id' => $this->block->id, 'house_number' => 'A2', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'shared', 'status' => 'occupied',
        ]);
        $otherAccount = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $otherHouse->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'pending_setup',
            'effective_from' => now()->toDateString(),
        ]);
        $otherTenant = Tenant::create(['name' => 'Other Tenant', 'phone' => '0700000002', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($otherTenant, [
            'house_id' => $otherHouse->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);

        // This tenant tries to directly authorize against the OTHER tenant's account.
        $this->assertFalse($this->tenantUser->can('submitAsTenant', $otherAccount));
    }

    public function test_shared_master_accounts_are_never_exposed_for_tenant_submission(): void
    {
        $sharedAccount = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id,
            'utility_type' => 'water', 'arrangement' => 'shared', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        $sharedAccount->addSpace($this->house);

        $this->assertFalse($this->tenantUser->can('submitAsTenant', $sharedAccount));

        $html = $this->actingAs($this->tenantUser)->get(route('tenant.utilities'))->getContent();
        $this->assertStringContainsString('shared account', $html);
        $this->assertStringContainsString('landlord records bills and readings for it directly', $html);
    }

    public function test_a_correction_to_an_already_verified_account_requires_supersession_not_direct_submission(): void
    {
        $this->account->update([
            'account_or_meter_number' => '00112233445',
            'account_number_source' => 'landlord_entered',
            'account_number_verified_at' => now(),
            'verified_by' => $this->landlord->id,
        ]);

        $this->assertFalse($this->tenantUser->can('submitAsTenant', $this->account->fresh()));
    }

    public function test_manager_without_review_submissions_permission_cannot_verify_or_reject(): void
    {
        $managerUser = $this->makeManager([]);

        $this->account->update(['account_or_meter_number' => '00112233445', 'account_number_source' => 'tenant_submitted']);

        $this->assertFalse($managerUser->can('reviewSubmission', $this->account->fresh()));
    }

    public function test_manager_with_review_submissions_permission_can_verify(): void
    {
        $managerUser = $this->makeManager(['utilities.view', 'utilities.review_submissions']);

        $this->account->update(['account_or_meter_number' => '00112233445', 'account_number_source' => 'tenant_submitted']);

        Livewire::actingAs($managerUser)->test(LandlordIndex::class)
            ->set('tab', 'electricity')
            ->call('verifyAccountNumber', $this->account->id)
            ->assertHasNoErrors();

        $this->assertNotNull($this->account->fresh()->account_number_verified_at);
    }

    private function makeManager(array $permissions): User
    {
        $managerUser = User::factory()->create();
        $managerUser->syncRoles(['manager']);
        if ($permissions) {
            $managerUser->syncPermissions($permissions);
        }

        $manager = Manager::create([
            'landlord_id' => $this->landlord->id, 'user_id' => $managerUser->id, 'name' => $managerUser->name,
            'phone' => '0700000099', 'email' => $managerUser->email, 'all_properties' => true, 'permissions' => $permissions,
            'status' => 'active', 'token' => Manager::generateToken(), 'expires_at' => now()->addDays(7),
            'invited_at' => now(), 'activated_at' => now(),
        ]);

        return $managerUser;
    }
}
