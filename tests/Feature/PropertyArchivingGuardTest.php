<?php

namespace Tests\Feature;

use App\Livewire\Houses\Form as HouseForm;
use App\Livewire\Properties\Form as PropertyForm;
use App\Livewire\Tenancies\Form as TenancyForm;
use App\Models\House;
use App\Models\LandlordSubscription;
use App\Models\PlanTier;
use App\Models\Property;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Correction 9 (subscription rewrite, Revision 2 §10): a deactivated
 * Property is excluded from LandlordCapacityService::usage()'s active-only
 * count — these tests prove deactivation itself is blocked while the
 * property still has anything live tied to it, and that a deactivated
 * property can't continue active rental operations (new units, new
 * tenancies) once it is deactivated.
 */
class PropertyArchivingGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_property_with_an_occupying_tenancy_cannot_be_deactivated(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $house = House::whereHas('block.property', fn ($q) => $q->where('landlord_id', $landlord->id))->occupied()->firstOrFail();
        $property = $house->block->property;

        Livewire::actingAs($landlord)
            ->test(PropertyForm::class, ['property' => $property])
            ->set('status', 'inactive')
            ->call('save')
            ->assertHasErrors('status');

        $this->assertEquals('active', $property->fresh()->status);
    }

    public function test_a_property_with_a_reserved_unit_cannot_be_deactivated(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $house = House::whereHas('block.property', fn ($q) => $q->where('landlord_id', $landlord->id))->vacant()->firstOrFail();
        $house->update(['status' => 'reserved']);
        $property = $house->block->property;

        Livewire::actingAs($landlord)
            ->test(PropertyForm::class, ['property' => $property])
            ->set('status', 'inactive')
            ->call('save')
            ->assertHasErrors('status');

        $this->assertEquals('active', $property->fresh()->status);
    }

    public function test_a_property_with_no_occupying_tenancy_or_reserved_unit_can_be_deactivated(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();

        // A fresh, empty property for this landlord — nothing live tied to it at all.
        $property = Property::create([
            'landlord_id' => $landlord->id,
            'name' => 'Deactivation Candidate',
            'type' => 'other',
            'status' => 'active',
        ]);

        Livewire::actingAs($landlord)
            ->test(PropertyForm::class, ['property' => $property])
            ->set('status', 'inactive')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals('inactive', $property->fresh()->status);
    }

    public function test_a_deactivated_property_cannot_have_a_new_unit_added(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $house = House::whereHas('block.property', fn ($q) => $q->where('landlord_id', $landlord->id))->vacant()->firstOrFail();
        $block = $house->block;
        $block->property->update(['status' => 'inactive']);

        Livewire::actingAs($landlord)
            ->test(HouseForm::class, ['block' => $block])
            ->set('house_number', 'NEW-UNIT-1')
            ->set('type', 'bedsitter')
            ->set('monthly_rent', '5000')
            ->set('deposit_amount', '5000')
            ->call('save')
            ->assertHasErrors('house_number');

        $this->assertDatabaseMissing('houses', ['house_number' => 'NEW-UNIT-1']);
    }

    public function test_a_deactivated_property_cannot_accept_a_new_tenancy(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $house = House::whereHas('block.property', fn ($q) => $q->where('landlord_id', $landlord->id))->vacant()->firstOrFail();
        $house->block->property->update(['status' => 'inactive']);
        $tenant = Tenant::create(['name' => 'Blocked Tenant', 'phone' => '0700000555']);

        Livewire::actingAs($landlord)
            ->test(TenancyForm::class)
            ->set('property_id', $house->block->property_id)
            ->set('block_id', $house->block_id)
            ->set('house_id', $house->id)
            ->set('tenant_id', $tenant->id)
            ->set('move_in_date', now()->format('Y-m-d'))
            ->set('monthly_rent', '15000')
            ->set('deposit_required', '15000')
            ->set('rent_due_day', 1)
            ->call('save')
            ->assertHasErrors('house_id');

        $this->assertDatabaseMissing('tenancies', ['house_id' => $house->id, 'tenant_id' => $tenant->id]);
    }

    private function landlordOnTier(string $tierKey): User
    {
        $landlord = User::factory()->create();
        $landlord->assignRole('landlord');

        $tier = PlanTier::where('key', $tierKey)->firstOrFail();
        $plan = SubscriptionPlan::where('plan_tier_id', $tier->id)->where('billing_period', 'monthly')->firstOrFail();

        LandlordSubscription::create([
            'user_id' => $landlord->id, 'status' => 'active', 'subscription_plan_id' => $plan->id,
            'current_period_start' => now()->subDays(5), 'current_period_end' => now()->addDays(25),
        ]);

        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);

        return $landlord;
    }

    private function activeProperty(User $landlord, string $name): Property
    {
        return Property::create(['landlord_id' => $landlord->id, 'name' => $name, 'type' => 'other', 'status' => 'active']);
    }

    private function inactivePropertyWithOneUnit(User $landlord, string $name): Property
    {
        $property = Property::create(['landlord_id' => $landlord->id, 'name' => $name, 'type' => 'other', 'status' => 'inactive']);
        $block = $property->blocks()->create(['name' => 'Main']);
        $block->houses()->create([
            'house_number' => 'U1', 'type' => 'bedsitter', 'monthly_rent' => 5000,
            'deposit_amount' => 5000, 'status' => 'vacant',
        ]);

        return $property;
    }

    /**
     * Correction 9's own guard only ever gated the transition INTO
     * inactive — reactivating a previously-deactivated property brings it
     * AND every one of its units straight back into
     * LandlordCapacityService::usage()'s active-only count, so without a
     * matching check on the way back IN, deactivate-then-reactivate would
     * have been a standing way to dodge the portfolio cap entirely.
     */
    public function test_reactivating_a_property_is_blocked_when_it_would_exceed_portfolio_capacity(): void
    {
        $this->seed();

        // Starter: 3 properties / 10 units / 1 team seat.
        $landlord = $this->landlordOnTier('starter');

        $this->activeProperty($landlord, 'Active Property 1');
        $this->activeProperty($landlord, 'Active Property 2');
        $this->activeProperty($landlord, 'Active Property 3');
        $inactiveProperty = $this->inactivePropertyWithOneUnit($landlord, 'Deactivated Property');

        Livewire::actingAs($landlord)
            ->test(PropertyForm::class, ['property' => $inactiveProperty])
            ->set('status', 'active')
            ->call('save')
            ->assertHasErrors('status');

        $this->assertEquals('inactive', $inactiveProperty->fresh()->status);
    }

    public function test_reactivating_a_property_succeeds_when_it_still_fits_portfolio_capacity(): void
    {
        $this->seed();

        // Starter: 3 properties / 10 units / 1 team seat — only 1 active so far.
        $landlord = $this->landlordOnTier('starter');

        $this->activeProperty($landlord, 'Active Property 1');
        $inactiveProperty = $this->inactivePropertyWithOneUnit($landlord, 'Deactivated Property');

        Livewire::actingAs($landlord)
            ->test(PropertyForm::class, ['property' => $inactiveProperty])
            ->set('status', 'active')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals('active', $inactiveProperty->fresh()->status);
    }
}
