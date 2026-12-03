<?php

namespace Tests\Feature;

use App\Livewire\Houses\Form as HouseForm;
use App\Livewire\Properties\Form as PropertyForm;
use App\Livewire\Tenancies\Form as TenancyForm;
use App\Models\House;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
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
}
