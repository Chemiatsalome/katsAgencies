<?php

namespace Tests\Feature;

use App\Livewire\Maintenance\Index as MaintenanceIndex;
use App\Livewire\Utilities\Index as UtilitiesIndex;
use App\Models\Block;
use App\Models\Complaint;
use App\Models\House;
use App\Models\Property;
use App\Models\Setting;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Final subscription lifecycle verification, Section 4: premium
 * restrictions must never prevent access to essential maintenance
 * requests or historical utility records. Regression for a genuine gap
 * found while auditing these routes: the GET /maintenance and
 * GET /utilities pages were entirely blocked by a route-level
 * feature.allowed middleware keyed on maintenance.work_orders /
 * utilities.manage (both Starter+) — which meant a landlord with no paid
 * tier (so resolved onto Free's feature list) under ENFORCED mode could
 * not even view their own existing maintenance requests or utility
 * history. Fixed by removing the route-level gate and checking the
 * restriction inline, only on the actual premium write actions (creating
 * a work order / managing a utility account) — the same pattern
 * vendor_management already used.
 */
class EssentialAccessUnderRestrictionTest extends TestCase
{
    use RefreshDatabase;

    /** A landlord with no subscription record at all — resolves onto Free's feature list, which never includes the Starter+ keys below. */
    private function unentitledLandlordWithProperty(): array
    {
        $landlord = User::factory()->create();
        $landlord->assignRole('landlord');

        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);

        $property = Property::create(['landlord_id' => $landlord->id, 'name' => 'Restricted Test Property', 'type' => 'apartment', 'status' => 'active']);
        $block = $property->blocks()->create(['name' => 'Main']);
        $house = $block->houses()->create([
            'house_number' => 'A1', 'type' => 'bedsitter', 'monthly_rent' => 8000,
            'deposit_amount' => 8000, 'status' => 'vacant',
        ]);

        return [$landlord, $property, $block, $house];
    }

    public function test_an_unentitled_landlord_can_still_view_the_maintenance_page_and_their_existing_requests(): void
    {
        $this->seed();
        [$landlord, $property] = $this->unentitledLandlordWithProperty();

        Complaint::create([
            'property_id' => $property->id,
            'subject' => 'Leaking tap',
            'description' => 'Kitchen tap leaking continuously.',
            'category' => 'plumbing',
            'priority' => 'medium',
            'status' => 'submitted',
        ]);

        $response = $this->actingAs($landlord)->get(route('manage.maintenance.index'));

        $response->assertOk();
        $response->assertSee('Leaking tap');
    }

    public function test_an_unentitled_landlord_is_blocked_from_creating_a_maintenance_work_order_with_a_clear_message(): void
    {
        $this->seed();
        [$landlord, $property] = $this->unentitledLandlordWithProperty();

        $component = Livewire::actingAs($landlord)
            ->test(MaintenanceIndex::class, ['tab' => 'scheduled'])
            ->call('openTaskForm')
            ->set('task_property_id', $property->id)
            ->set('task_title', 'Fix leaking roof')
            ->set('task_category', 'roofing')
            ->set('task_priority', 'high')
            ->call('createTask');

        $this->assertDatabaseMissing('maintenance_tasks', ['title' => 'Fix leaking roof']);
        $component->assertSee('Starter plan or higher');
    }

    public function test_an_unentitled_landlord_can_still_view_the_utilities_page_and_their_existing_accounts(): void
    {
        $this->seed();
        [$landlord, $property, $block, $house] = $this->unentitledLandlordWithProperty();

        UtilityAccount::create([
            'property_id' => $property->id, 'house_id' => $house->id,
            'utility_type' => 'water', 'arrangement' => 'individual',
            'account_or_meter_number' => 'WTR-RESTRICTED-1', 'status' => 'active',
            'effective_from' => now()->subMonth(),
        ]);

        $response = $this->actingAs($landlord)->get(route('manage.utilities.index'));

        $response->assertOk();
        $response->assertSee('WTR-RESTRICTED-1');
    }

    public function test_an_unentitled_landlord_is_blocked_from_creating_a_utility_account_with_a_clear_message(): void
    {
        $this->seed();
        [$landlord, $property, $block, $house] = $this->unentitledLandlordWithProperty();

        $component = Livewire::actingAs($landlord)
            ->test(UtilitiesIndex::class)
            ->call('startCreate')
            ->set('new_property_id', $property->id)
            ->set('new_block_id', $block->id)
            ->set('new_arrangement', 'individual')
            ->set('new_house_id', $house->id)
            ->set('new_utility_type', 'electricity')
            ->call('createAccount');

        $this->assertDatabaseMissing('utility_accounts', ['house_id' => $house->id, 'utility_type' => 'electricity']);
        $component->assertSee('Starter plan or higher');
    }
}
