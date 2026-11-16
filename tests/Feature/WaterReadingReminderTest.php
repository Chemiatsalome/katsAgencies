<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Block;
use App\Models\House;
use App\Models\LandlordSetting;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityMeterReading;
use App\Services\TenancyProvisioningService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Utilities Phase 8 — monthly individual-water-meter reading reminders,
 * mirroring SendUtilityBalanceReminders's own shape and tests exactly
 * (weekly-while-overdue dedup, current-tenancy-only, configurable period).
 */
class WaterReadingReminderTest extends TestCase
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
        $property = Property::create(['landlord_id' => $this->landlord->id, 'name' => 'Reminder Property', 'type' => 'apartment', 'address' => '1 Road', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'Block A']);
        $this->house = House::create([
            'block_id' => $block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'separate_meter', 'status' => 'occupied',
        ]);
        $this->account = UtilityAccount::create([
            'property_id' => $property->id, 'block_id' => $block->id, 'house_id' => $this->house->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);

        $this->tenant = Tenant::create(['name' => 'Reminder Tenant', 'phone' => '0700000001', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($this->tenant, [
            'house_id' => $this->house->id, 'move_in_date' => now()->subMonths(2)->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $this->tenantUser = User::factory()->create();
        $this->tenantUser->syncRoles(['tenant']);
        $this->tenant->update(['user_id' => $this->tenantUser->id]);
    }

    public function test_reminder_is_sent_when_no_reading_exists_and_not_sent_twice_in_the_same_week(): void
    {
        $this->artisan('notifications:water-reading-reminders')->assertSuccessful();

        $count = AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('event_type', 'like', 'utility_water_reading_due_%')->count();
        $this->assertSame(1, $count);

        $this->artisan('notifications:water-reading-reminders')->assertSuccessful();
        $this->assertSame(1, AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('event_type', 'like', 'utility_water_reading_due_%')->count());
    }

    public function test_no_reminder_when_a_recent_reading_exists(): void
    {
        UtilityMeterReading::create([
            'utility_account_id' => $this->account->id,
            'tenancy_id' => $this->tenant->currentTenancy()->id,
            'reading_value' => 120.5,
            'reading_date' => now()->subDays(5)->toDateString(),
            'submission_source' => 'tenant_submitted',
        ]);

        $this->artisan('notifications:water-reading-reminders')->assertSuccessful();

        $this->assertSame(0, AppNotification::where('event_type', 'like', 'utility_water_reading_due_%')->count());
    }

    public function test_a_landlord_recorded_reading_also_counts_as_submitted(): void
    {
        UtilityMeterReading::create([
            'utility_account_id' => $this->account->id,
            'tenancy_id' => $this->tenant->currentTenancy()->id,
            'reading_value' => 200,
            'reading_date' => now()->subDays(3)->toDateString(),
            'submission_source' => 'landlord_recorded',
            'verification_status' => 'landlord_verified',
        ]);

        $this->artisan('notifications:water-reading-reminders')->assertSuccessful();

        $this->assertSame(0, AppNotification::where('event_type', 'like', 'utility_water_reading_due_%')->count());
    }

    public function test_reminder_is_sent_once_the_configured_period_has_elapsed(): void
    {
        LandlordSetting::set($this->landlord->id, 'water_reading_reminder_period_days', '14');

        UtilityMeterReading::create([
            'utility_account_id' => $this->account->id,
            'tenancy_id' => $this->tenant->currentTenancy()->id,
            'reading_value' => 100,
            'reading_date' => now()->subDays(20)->toDateString(),
            'submission_source' => 'tenant_submitted',
        ]);

        $this->artisan('notifications:water-reading-reminders')->assertSuccessful();

        $this->assertSame(1, AppNotification::where('event_type', 'like', 'utility_water_reading_due_%')->count());
    }

    public function test_former_tenant_never_receives_a_reading_reminder(): void
    {
        $this->tenant->currentTenancy()->update(['status' => 'completed', 'move_out_date' => now()->subDay()->toDateString()]);

        $newTenant = Tenant::create(['name' => 'New Reminder Tenant', 'phone' => '0700000099', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($newTenant, [
            'house_id' => $this->house->id, 'move_in_date' => now()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $newTenantUser = User::factory()->create();
        $newTenantUser->syncRoles(['tenant']);
        $newTenant->update(['user_id' => $newTenantUser->id]);

        $this->artisan('notifications:water-reading-reminders')->assertSuccessful();

        $this->assertSame(0, AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('notifiable_id', $this->tenant->id)
            ->where('event_type', 'like', 'utility_water_reading_due_%')->count());
        $this->assertSame(1, AppNotification::where('notifiable_type', $newTenant->getMorphClass())
            ->where('notifiable_id', $newTenant->id)
            ->where('event_type', 'like', 'utility_water_reading_due_%')->count());
    }

    public function test_shared_meter_tenants_never_receive_an_individual_reading_reminder(): void
    {
        $sharedHouse = House::create([
            'block_id' => $this->house->block_id, 'house_number' => 'A2', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'shared', 'status' => 'occupied',
        ]);
        $sharedAccount = UtilityAccount::create([
            'property_id' => $this->account->property_id, 'block_id' => $this->account->block_id,
            'utility_type' => 'water', 'arrangement' => 'shared', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        $sharedAccount->addSpace($sharedHouse);

        $sharedTenant = Tenant::create(['name' => 'Shared Meter Tenant', 'phone' => '0700000055', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($sharedTenant, [
            'house_id' => $sharedHouse->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $sharedTenantUser = User::factory()->create();
        $sharedTenantUser->syncRoles(['tenant']);
        $sharedTenant->update(['user_id' => $sharedTenantUser->id]);

        $this->artisan('notifications:water-reading-reminders')->assertSuccessful();

        // Only the one legitimate individual-account reminder exists — nothing for the shared-meter tenant.
        $this->assertSame(0, AppNotification::where('notifiable_type', $sharedTenant->getMorphClass())
            ->where('notifiable_id', $sharedTenant->id)->count());
        $this->assertSame(1, AppNotification::where('event_type', 'like', 'utility_water_reading_due_%')->count());
    }

    public function test_tenant_sees_the_next_reading_due_date(): void
    {
        UtilityMeterReading::create([
            'utility_account_id' => $this->account->id,
            'tenancy_id' => $this->tenant->currentTenancy()->id,
            'reading_value' => 100,
            'reading_date' => now()->subDays(10)->toDateString(),
            'submission_source' => 'tenant_submitted',
        ]);

        $html = $this->actingAs($this->tenantUser)->get(route('tenant.utilities'))->getContent();

        $this->assertStringContainsString('Next reading due', $html);
        $this->assertStringContainsString(now()->subDays(10)->addDays(30)->format('d M Y'), $html);
    }
}
