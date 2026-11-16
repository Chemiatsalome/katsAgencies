<?php

namespace Tests\Feature;

use App\Livewire\Tenant\Utilities\Index as TenantIndex;
use App\Livewire\Utilities\Index as LandlordIndex;
use App\Models\AppNotification;
use App\Models\Block;
use App\Models\House;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityMeterReading;
use App\Services\TenancyProvisioningService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Utilities Phase 4, Workstream C (individual meters) — tenant/landlord
 * meter reading submission, landlord recording, and review.
 */
class UtilityWaterReadingWorkflowTest extends TestCase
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
        $property = Property::create(['landlord_id' => $this->landlord->id, 'name' => 'Reading Property', 'type' => 'apartment', 'address' => '1 Road', 'status' => 'active']);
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

        $this->tenant = Tenant::create(['name' => 'Reading Tenant', 'phone' => '0700000001', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($this->tenant, [
            'house_id' => $this->house->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $this->tenantUser = User::factory()->create();
        $this->tenantUser->syncRoles(['tenant']);
        $this->tenant->update(['user_id' => $this->tenantUser->id]);
    }

    public function test_tenant_submits_a_reading_and_landlord_verifies_it(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openReadingForm')
            ->set('reading_value', '123.456')
            ->set('reading_date', now()->toDateString())
            ->call('submitReading')
            ->assertHasNoErrors();

        $reading = UtilityMeterReading::first();
        $this->assertSame('tenant_submitted', $reading->submission_source);
        $this->assertSame('tenant_reported', $reading->verification_status);
        $this->assertSame($this->tenant->currentTenancy()->id, $reading->tenancy_id);

        Livewire::actingAs($this->landlord)->test(LandlordIndex::class)
            ->set('tab', 'water')
            ->call('verifyReading', $reading->id)
            ->assertHasNoErrors();

        $reading->refresh();
        $this->assertSame('landlord_verified', $reading->verification_status);
        $this->assertTrue(AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('notifiable_id', $this->tenant->id)
            ->where('event_type', 'utility_reading_reviewed')->exists());
    }

    public function test_landlord_can_dispute_a_reading(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openReadingForm')->set('reading_value', '100')->set('reading_date', now()->toDateString())
            ->call('submitReading');

        $reading = UtilityMeterReading::first();

        Livewire::actingAs($this->landlord)->test(LandlordIndex::class)
            ->set('tab', 'water')
            ->call('startReviewReading', $reading->id)
            ->set('reading_dispute_reason', 'Looks too low compared to last month')
            ->call('disputeReading')
            ->assertHasNoErrors();

        $this->assertSame('disputed', $reading->fresh()->verification_status);
    }

    public function test_landlord_can_record_a_reading_directly_and_it_is_immediately_verified(): void
    {
        Livewire::actingAs($this->landlord)->test(LandlordIndex::class)
            ->set('tab', 'water')
            ->call('startRecordReading', $this->account->id)
            ->set('reading_value_input', '200.5')
            ->set('reading_date_input', now()->toDateString())
            ->call('recordReading')
            ->assertHasNoErrors();

        $reading = UtilityMeterReading::first();
        $this->assertSame('landlord_recorded', $reading->submission_source);
        $this->assertSame('landlord_verified', $reading->verification_status);
        $this->assertSame($this->tenant->currentTenancy()->id, $reading->tenancy_id);
    }

    public function test_reading_history_is_preserved_across_multiple_submissions(): void
    {
        foreach ([100, 150, 200] as $i => $value) {
            Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
                ->call('openReadingForm')
                ->set('reading_value', (string) $value)
                ->set('reading_date', now()->subDays(2 - $i)->toDateString())
                ->call('submitReading');
        }

        $this->assertSame(3, UtilityMeterReading::where('utility_account_id', $this->account->id)->count());
    }

    public function test_a_tenant_cannot_submit_a_reading_for_a_shared_meter(): void
    {
        $sharedAccount = UtilityAccount::create([
            'property_id' => $this->account->property_id, 'block_id' => $this->account->block_id,
            'utility_type' => 'water', 'arrangement' => 'shared', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);
        $sharedAccount->addSpace($this->house);

        $this->assertFalse($this->tenantUser->can('submit', [UtilityMeterReading::class, $sharedAccount]));
    }

    public function test_former_tenants_reading_history_is_not_visible_to_the_new_occupant(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openReadingForm')->set('reading_value', '777.25')->set('reading_date', now()->toDateString())
            ->call('submitReading');

        $this->tenant->currentTenancy()->update(['status' => 'completed', 'move_out_date' => now()->toDateString()]);

        $newTenant = Tenant::create(['name' => 'New Tenant', 'phone' => '0700000099', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($newTenant, [
            'house_id' => $this->house->id, 'move_in_date' => now()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $newTenantUser = User::factory()->create();
        $newTenantUser->syncRoles(['tenant']);
        $newTenant->update(['user_id' => $newTenantUser->id]);

        $html = $this->actingAs($newTenantUser)->get(route('tenant.utilities'))->getContent();
        $this->assertStringNotContainsString('777.25', $html);
    }
}
