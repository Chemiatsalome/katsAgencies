<?php

namespace Tests\Feature;

use App\Livewire\Properties\Wizard;
use App\Models\House;
use App\Models\Property;
use App\Models\User;
use App\Models\UtilityAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Utilities Phase 2 — the Add Property wizard now creates the UtilityAccount
 * rows implied by each rentable-space group's electricity/water choice.
 * Mirrors PropertyWizardTest's own setup conventions.
 */
class PropertyWizardUtilityIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_separate_meter_group_creates_one_individual_account_per_house(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)->test(Wizard::class)
            ->set('type', 'individual_house')->set('name', 'Separate Meter Property')->set('address', 'Nyali')
            ->call('goToStep2')
            ->set('groups.0.unit_type', 'house')
            ->set('groups.0.count', 3)
            ->set('groups.0.monthly_rent', '20000')
            ->set('groups.0.electricity_arrangement', 'separate_meter')
            ->set('groups.0.water_arrangement', 'included')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Separate Meter Property')->firstOrFail();
        $houses = House::whereHas('block', fn ($q) => $q->where('property_id', $property->id))->get();

        $this->assertCount(3, $houses);
        foreach ($houses as $house) {
            $this->assertSame('separate_meter', $house->electricity_arrangement);

            $account = UtilityAccount::where('house_id', $house->id)->where('utility_type', 'electricity')->first();
            $this->assertNotNull($account);
            $this->assertSame('individual', $account->arrangement);
            $this->assertSame('pending_setup', $account->status);
            $this->assertNull($account->account_or_meter_number);

            // 'included' water must never create an account at all.
            $this->assertSame(0, UtilityAccount::where('house_id', $house->id)->where('utility_type', 'water')->count());
        }
    }

    public function test_a_shared_group_creates_one_account_covering_only_that_groups_houses(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class)
            ->set('type', 'shopping_mall')->set('name', 'Shared Meter Mall')->set('address', 'CBD')
            ->call('goToStep2')
            ->set('groups.0.unit_type', 'shop')
            ->set('groups.0.count', 4)
            ->set('groups.0.starting_number', '1')
            ->set('groups.0.monthly_rent', '30000')
            ->set('groups.0.electricity_arrangement', 'included')
            ->set('groups.0.water_arrangement', 'shared');

        $component->call('addGroup')
            ->set('groups.1.unit_type', 'shop')
            ->set('groups.1.count', 4)
            ->set('groups.1.starting_number', '5')
            ->set('groups.1.monthly_rent', '30000')
            ->set('groups.1.electricity_arrangement', 'included')
            ->set('groups.1.water_arrangement', 'separate_meter');

        $component->call('goToStep3')
            ->set('groups.0.deposit_mode', 'none')
            ->set('groups.1.deposit_mode', 'none')
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Shared Meter Mall')->firstOrFail();
        $sharedGroupHouses = House::whereIn('house_number', ['1', '2', '3', '4'])
            ->whereHas('block', fn ($q) => $q->where('property_id', $property->id))->get();
        $individualGroupHouses = House::whereIn('house_number', ['5', '6', '7', '8'])
            ->whereHas('block', fn ($q) => $q->where('property_id', $property->id))->get();

        $this->assertCount(4, $sharedGroupHouses);
        $this->assertCount(4, $individualGroupHouses);

        // Exactly one shared water account, covering only the first group's 4 shops.
        $sharedAccounts = UtilityAccount::where('property_id', $property->id)
            ->where('utility_type', 'water')->where('arrangement', 'shared')->get();
        $this->assertCount(1, $sharedAccounts);
        $sharedAccount = $sharedAccounts->first();
        $this->assertSame(4, $sharedAccount->spaces()->count());
        foreach ($sharedGroupHouses as $house) {
            $this->assertTrue($sharedAccount->spaces()->whereKey($house->id)->exists());
        }
        foreach ($individualGroupHouses as $house) {
            $this->assertFalse($sharedAccount->spaces()->whereKey($house->id)->exists());
        }

        // Second group: individual water accounts, one per house, not merged with the shared one.
        foreach ($individualGroupHouses as $house) {
            $this->assertSame(
                1,
                UtilityAccount::where('house_id', $house->id)->where('utility_type', 'water')->where('arrangement', 'individual')->count()
            );
        }

        // Electricity was 'included' for both groups — no electricity accounts at all.
        $this->assertSame(0, UtilityAccount::where('property_id', $property->id)->where('utility_type', 'electricity')->count());
    }

    public function test_two_separate_shared_groups_produce_two_separate_accounts_not_one_merged_account(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class)
            ->set('type', 'shopping_mall')->set('name', 'Two Shared Meters Mall')->set('address', 'CBD')
            ->call('goToStep2')
            ->set('groups.0.unit_type', 'shop')
            ->set('groups.0.count', 2)
            ->set('groups.0.starting_number', '1')
            ->set('groups.0.monthly_rent', '20000')
            ->set('groups.0.electricity_arrangement', 'shared')
            ->set('groups.0.water_arrangement', 'included');

        $component->call('addGroup')
            ->set('groups.1.unit_type', 'shop')
            ->set('groups.1.count', 2)
            ->set('groups.1.starting_number', '3')
            ->set('groups.1.monthly_rent', '20000')
            ->set('groups.1.electricity_arrangement', 'shared')
            ->set('groups.1.water_arrangement', 'included');

        $component->call('goToStep3')
            ->set('groups.0.deposit_mode', 'none')
            ->set('groups.1.deposit_mode', 'none')
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Two Shared Meters Mall')->firstOrFail();

        $electricityAccounts = UtilityAccount::where('property_id', $property->id)
            ->where('utility_type', 'electricity')->where('arrangement', 'shared')->get();

        $this->assertCount(2, $electricityAccounts);
        $this->assertSame(2, $electricityAccounts[0]->spaces()->count());
        $this->assertSame(2, $electricityAccounts[1]->spaces()->count());

        // The two accounts' covered houses must not overlap.
        $firstAccountHouseIds = $electricityAccounts[0]->spaces()->pluck('houses.id');
        $secondAccountHouseIds = $electricityAccounts[1]->spaces()->pluck('houses.id');
        $this->assertEmpty($firstAccountHouseIds->intersect($secondAccountHouseIds));
    }

    public function test_landlord_managed_group_creates_an_account_but_no_house_charge_and_maps_to_included_on_the_house(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)->test(Wizard::class)
            ->set('type', 'apartment')->set('name', 'Landlord Managed Property')->set('address', 'Westlands')
            ->call('goToStep2')
            ->set('groups.0.unit_type', 'two_bedroom')
            ->set('groups.0.count', 2)
            ->set('groups.0.monthly_rent', '35000')
            ->set('groups.0.electricity_arrangement', 'landlord_managed')
            ->set('groups.0.water_arrangement', 'included')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Landlord Managed Property')->firstOrFail();
        $houses = House::whereHas('block', fn ($q) => $q->where('property_id', $property->id))->get();

        // House's own column has no 4th value — must have been mapped to 'included'.
        foreach ($houses as $house) {
            $this->assertSame('included', $house->electricity_arrangement);
        }

        $account = UtilityAccount::where('property_id', $property->id)->where('utility_type', 'electricity')->firstOrFail();
        $this->assertSame('landlord_managed', $account->arrangement);
        // No tenant charge/space attribution in this phase.
        $this->assertSame(0, $account->spaces()->count());
    }

    public function test_included_arrangement_creates_no_utility_account_at_all(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)->test(Wizard::class)
            ->set('type', 'individual_house')->set('name', 'Included Property')->set('address', 'Karen')
            ->call('goToStep2')
            ->set('groups.0.unit_type', 'house')
            ->set('groups.0.monthly_rent', '40000')
            ->set('groups.0.electricity_arrangement', 'included')
            ->set('groups.0.water_arrangement', 'included')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Included Property')->firstOrFail();

        $this->assertSame(0, UtilityAccount::where('property_id', $property->id)->count());
    }

    public function test_editing_the_review_steps_arrangement_before_saving_is_reflected_without_creating_duplicate_accounts(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class)
            ->set('type', 'individual_house')->set('name', 'Review Edit Property')->set('address', 'Lavington')
            ->call('goToStep2')
            ->set('groups.0.unit_type', 'house')
            ->set('groups.0.monthly_rent', '20000')
            ->set('groups.0.electricity_arrangement', 'shared')
            ->set('groups.0.water_arrangement', 'included')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4');

        // Landlord changes their mind directly on the review row.
        $component->set('reviewUnits.0.electricity_arrangement', 'separate_meter')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Review Edit Property')->firstOrFail();
        $house = House::whereHas('block', fn ($q) => $q->where('property_id', $property->id))->firstOrFail();

        $this->assertSame('separate_meter', $house->electricity_arrangement);
        $this->assertSame(
            1,
            UtilityAccount::where('house_id', $house->id)->where('utility_type', 'electricity')->where('arrangement', 'individual')->count()
        );
        $this->assertSame(0, UtilityAccount::where('house_id', $house->id)->where('utility_type', 'electricity')->where('arrangement', 'shared')->count());
    }
}
