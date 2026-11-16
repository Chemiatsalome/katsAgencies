<?php

namespace Tests\Feature;

use App\Livewire\Tenant\Utilities\Index as TenantIndex;
use App\Livewire\Utilities\Index as LandlordIndex;
use App\Models\AppNotification;
use App\Models\Block;
use App\Models\House;
use App\Models\LandlordSetting;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityBalanceSubmission;
use App\Services\TenancyProvisioningService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Utilities Phase 3, Workstream B — KPLC postpaid balance reporting and
 * reminders.
 */
class UtilityBalanceReportingWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $landlord;

    private House $house;

    private UtilityAccount $account;

    private Tenant $tenant;

    private User $tenantUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->landlord = User::factory()->create();
        $this->landlord->syncRoles(['landlord']);
        $property = Property::create(['landlord_id' => $this->landlord->id, 'name' => 'Balance Property', 'type' => 'apartment', 'address' => '1 Road', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'Block A']);
        $this->house = House::create([
            'block_id' => $block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'included', 'status' => 'occupied',
        ]);
        $this->account = UtilityAccount::create([
            'property_id' => $property->id, 'block_id' => $block->id, 'house_id' => $this->house->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'active',
            'account_or_meter_number' => '00112233445', 'account_number_source' => 'landlord_entered',
            'effective_from' => now()->toDateString(),
        ]);

        $this->tenant = Tenant::create(['name' => 'Balance Tenant', 'phone' => '0700000001', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($this->tenant, [
            'house_id' => $this->house->id, 'move_in_date' => now()->subMonths(2)->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $this->tenantUser = User::factory()->create();
        $this->tenantUser->syncRoles(['tenant']);
        $this->tenant->update(['user_id' => $this->tenantUser->id]);
    }

    public function test_tenant_submits_and_landlord_acknowledges(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openBalanceForm')
            ->set('balance_amount', '850.50')
            ->set('balance_checked_at', now()->toDateString())
            ->call('submitBalance')
            ->assertHasNoErrors();

        $submission = UtilityBalanceSubmission::first();
        $this->assertSame('tenant_reported', $submission->status);
        $this->assertEqualsWithDelta(850.50, (float) $submission->reported_balance, 0.01);
        $this->assertSame($this->tenant->currentTenancy()->id, $submission->tenancy_id);

        Livewire::actingAs($this->landlord)->test(LandlordIndex::class)
            ->set('tab', 'electricity')
            ->call('acknowledgeSubmission', $submission->id)
            ->assertHasNoErrors();

        $submission->refresh();
        $this->assertSame('landlord_acknowledged', $submission->status);
        // Still explicitly not "verified" — acknowledging is not Kats independently confirming it.
        $this->assertNotSame('verified', $submission->status);
    }

    public function test_landlord_can_dispute_a_submission_and_tenant_is_notified(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openBalanceForm')
            ->set('balance_amount', '850.50')
            ->set('balance_checked_at', now()->toDateString())
            ->call('submitBalance');

        $submission = UtilityBalanceSubmission::first();

        Livewire::actingAs($this->landlord)->test(LandlordIndex::class)
            ->set('tab', 'electricity')
            ->call('startDisputeSubmission', $submission->id)
            ->set('submission_dispute_reason', 'Does not match the bill I have')
            ->call('disputeSubmission')
            ->assertHasNoErrors();

        $this->assertSame('disputed', $submission->fresh()->status);
        $this->assertTrue(AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('event_type', 'utility_balance_disputed')->exists());
    }

    public function test_reminder_is_sent_when_no_submission_exists_and_not_sent_twice_in_the_same_week(): void
    {
        $this->artisan('notifications:utility-balance-reminders')->assertSuccessful();

        $count = AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('event_type', 'like', 'utility_balance_overdue_%')->count();
        $this->assertSame(1, $count);

        // Running it again the same day/week must not duplicate.
        $this->artisan('notifications:utility-balance-reminders')->assertSuccessful();
        $this->assertSame(1, AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('event_type', 'like', 'utility_balance_overdue_%')->count());
    }

    public function test_no_reminder_when_a_recent_submission_exists(): void
    {
        UtilityBalanceSubmission::create([
            'utility_account_id' => $this->account->id,
            'tenancy_id' => $this->tenant->currentTenancy()->id,
            'reported_balance' => 500,
            'checked_at' => now()->subDays(5)->toDateString(),
        ]);

        $this->artisan('notifications:utility-balance-reminders')->assertSuccessful();

        $this->assertSame(0, AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('event_type', 'like', 'utility_balance_overdue_%')->count());
    }

    public function test_reminder_is_sent_once_the_configured_period_has_elapsed(): void
    {
        LandlordSetting::set($this->landlord->id, 'kplc_reporting_period_days', '14');

        UtilityBalanceSubmission::create([
            'utility_account_id' => $this->account->id,
            'tenancy_id' => $this->tenant->currentTenancy()->id,
            'reported_balance' => 500,
            'checked_at' => now()->subDays(20)->toDateString(),
        ]);

        $this->artisan('notifications:utility-balance-reminders')->assertSuccessful();

        $this->assertSame(1, AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('event_type', 'like', 'utility_balance_overdue_%')->count());
    }

    public function test_former_tenant_never_receives_a_reminder(): void
    {
        $this->tenant->currentTenancy()->update(['status' => 'completed', 'move_out_date' => now()->subDay()->toDateString()]);

        $newTenant = Tenant::create(['name' => 'New Tenant', 'phone' => '0700000099', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($newTenant, [
            'house_id' => $this->house->id, 'move_in_date' => now()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $newTenantUser = User::factory()->create();
        $newTenantUser->syncRoles(['tenant']);
        $newTenant->update(['user_id' => $newTenantUser->id]);

        $this->artisan('notifications:utility-balance-reminders')->assertSuccessful();

        // The former tenant gets nothing...
        $this->assertSame(0, AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('notifiable_id', $this->tenant->id)
            ->where('event_type', 'like', 'utility_balance_overdue_%')->count());
        // ...the reminder goes to whoever currently occupies the house instead.
        $this->assertSame(1, AppNotification::where('notifiable_type', $newTenant->getMorphClass())
            ->where('notifiable_id', $newTenant->id)
            ->where('event_type', 'like', 'utility_balance_overdue_%')->count());
    }

    public function test_shared_master_account_is_never_sent_a_reminder(): void
    {
        $sharedAccount = UtilityAccount::create([
            'property_id' => $this->account->property_id, 'block_id' => $this->account->block_id,
            'utility_type' => 'electricity', 'arrangement' => 'shared', 'status' => 'active',
            'account_or_meter_number' => '00999888777',
            'effective_from' => now()->toDateString(),
        ]);
        $sharedAccount->addSpace($this->house);

        $this->artisan('notifications:utility-balance-reminders')->assertSuccessful();

        // Only the one legitimate individual-account reminder exists — nothing extra from the shared account.
        $this->assertSame(1, AppNotification::where('event_type', 'like', 'utility_balance_overdue_%')->count());
    }
}
