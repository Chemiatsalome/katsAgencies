<?php

namespace Tests\Feature;

use App\Livewire\Tenant\Utilities\Index;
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
use Livewire\Livewire;
use Tests\TestCase;

class TenantUtilitiesPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_can_submit_account_number_balance_and_reading(): void
    {
        $this->seed(RoleSeeder::class);

        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);
        $property = Property::create(['landlord_id' => $landlord->id, 'name' => 'Smoke Property', 'type' => 'apartment', 'address' => '1 Road', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'Block A']);
        $house = House::create([
            'block_id' => $block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'separate_meter', 'status' => 'occupied',
        ]);

        $electricityAccount = UtilityAccount::create([
            'property_id' => $property->id, 'block_id' => $block->id, 'house_id' => $house->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'pending_setup',
            'effective_from' => now()->toDateString(),
        ]);
        $waterAccount = UtilityAccount::create([
            'property_id' => $property->id, 'block_id' => $block->id, 'house_id' => $house->id,
            'utility_type' => 'water', 'arrangement' => 'individual', 'status' => 'pending_setup',
            'effective_from' => now()->toDateString(),
        ]);

        $tenant = Tenant::create(['name' => 'Smoke Tenant', 'phone' => '0700000001', 'payment_due_day' => 1]);
        $tenancy = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $tenantUser = User::factory()->create();
        $tenantUser->syncRoles(['tenant']);
        $tenant->update(['user_id' => $tenantUser->id]);

        Livewire::actingAs($tenantUser)->test(Index::class)
            ->call('openAccountNumberForm')
            ->set('account_number_input', '00112233445')
            ->call('submitAccountNumber')
            ->assertHasNoErrors();

        $electricityAccount->refresh();
        $this->assertSame('00112233445', $electricityAccount->account_or_meter_number);
        $this->assertSame('tenant_submitted', $electricityAccount->account_number_source);

        Livewire::actingAs($tenantUser)->test(Index::class)
            ->call('openBalanceForm')
            ->set('balance_amount', '850.50')
            ->set('balance_checked_at', now()->toDateString())
            ->call('submitBalance')
            ->assertHasNoErrors();

        $this->assertSame(1, UtilityBalanceSubmission::where('utility_account_id', $electricityAccount->id)->count());
        $submission = UtilityBalanceSubmission::first();
        $this->assertSame('tenant_reported', $submission->status);
        $this->assertSame($tenancy->id, $submission->tenancy_id);

        Livewire::actingAs($tenantUser)->test(Index::class)
            ->call('openReadingForm')
            ->set('reading_value', '123.456')
            ->set('reading_date', now()->toDateString())
            ->call('submitReading')
            ->assertHasNoErrors();

        $this->assertSame(1, UtilityMeterReading::where('utility_account_id', $waterAccount->id)->count());
        $reading = UtilityMeterReading::first();
        $this->assertSame('tenant_submitted', $reading->submission_source);
        $this->assertSame($tenancy->id, $reading->tenancy_id);
    }
}
