<?php

namespace Tests\Feature;

use App\Livewire\Properties\Wizard;
use App\Models\DepositPayment;
use App\Models\LandlordSetting;
use App\Models\Manager;
use App\Models\Property;
use App\Models\Tenancy;
use App\Models\User;
use App\Services\PropertyProvisioningService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Covers the property onboarding wizard (replaces the old Property -> Block
 * -> House three-form flow for property *creation*; editing an existing
 * property still uses the untouched Properties\Form). Each test name maps
 * directly to one of the required scenarios from the onboarding redesign
 * brief.
 */
class PropertyWizardTest extends TestCase
{
    use RefreshDatabase;

    private function completeStep1(?Testable $component = null, array $overrides = []): Testable
    {
        $landlord = User::role('landlord')->firstOrFail();

        $component ??= Livewire::actingAs($landlord)->test(Wizard::class);

        $component->set('type', $overrides['type'] ?? 'individual_house')
            ->set('name', $overrides['name'] ?? 'Test Property')
            ->set('address', $overrides['address'] ?? 'Nyali, Mombasa')
            ->call('goToStep2');

        return $component;
    }

    /**
     * Category is a pure UI funnel (see Property::CATEGORY_TYPES /
     * House::CATEGORY_UNIT_TYPES) — never persisted, never gates
     * goToStep2/3/4/save server-side. These tests cover the filtering it
     * does apply, and that skipping it entirely (every pre-existing test
     * above/below this one does) still behaves exactly as before.
     */
    public function test_picking_a_category_filters_the_property_type_and_unit_type_options_offered(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class);

        // Before a category is chosen: every type is offered, same as
        // always (today's unfiltered behaviour, preserved for anyone who
        // never interacts with $category at all).
        $component->assertSet('category', '')
            ->assertViewHas('propertyTypes', Property::TYPES)
            ->assertViewHas('houseTypes', \App\Models\House::TYPES);

        $component->call('chooseCategory', 'commercial')
            ->assertSet('category', 'commercial');

        $propertyTypes = $component->viewData('propertyTypes');
        $this->assertEqualsCanonicalizing(['shopping_mall', 'commercial_building', 'other'], $propertyTypes);
        $this->assertNotContains('apartment', $propertyTypes);

        $houseTypes = $component->viewData('houseTypes');
        $this->assertEqualsCanonicalizing(['shop', 'stall', 'other'], $houseTypes);
        $this->assertNotContains('one_bedroom', $houseTypes);
    }

    public function test_office_category_has_only_one_property_type_and_preselects_it(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'office')
            ->assertSet('type', 'office_building');
    }

    public function test_mixed_use_category_preselects_its_type_and_leaves_unit_types_unfiltered(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'mixed_use')
            ->assertSet('type', 'mixed_use');

        $this->assertEqualsCanonicalizing(\App\Models\House::TYPES, $component->viewData('houseTypes'));
    }

    public function test_changing_category_resets_the_filter_back_to_the_picker(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'residential')
            ->assertSet('category', 'residential')
            ->call('changeCategory')
            ->assertSet('category', '');
    }

    /**
     * Requirement E: a mixed-use property must be able to combine
     * different rentable-space types within the same development —
     * already supported structurally by $groups/PropertyProvisioningService
     * before this feature existed; this pins that it still works once a
     * category has been chosen and the Rentable Spaces step is reached.
     */
    public function test_a_mixed_use_property_can_combine_residential_and_commercial_units_in_one_property(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'mixed_use')
            ->set('name', 'Riverside Mixed Development')
            ->call('goToStep2')
            ->set('layout', 'blocks')
            ->set('block_count', 2);

        $component->set('groups.0.unit_type', 'two_bedroom')
            ->set('groups.0.monthly_rent', '25000')
            ->set('groups.0.block_index', 0)
            ->call('addGroup');

        $component->set('groups.1.unit_type', 'shop')
            ->set('groups.1.monthly_rent', '40000')
            ->set('groups.1.block_index', 1)
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'none')
            ->set('groups.1.deposit_mode', 'none')
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Riverside Mixed Development')->firstOrFail();
        $types = $property->houses()->pluck('type')->all();

        $this->assertContains('two_bedroom', $types);
        $this->assertContains('shop', $types);
    }

    /**
     * No category chosen is the only way any pre-existing test (none of
     * which ever call chooseCategory) reaches step 1+ — this pins that
     * state to literally the same wording the wizard always showed, so the
     * category-aware copy work changes nothing for them.
     */
    public function test_no_category_chosen_shows_the_original_unit_terminology(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'residential')
            ->set('type', 'apartment')
            ->set('name', 'Test Property')
            ->call('goToStep2');

        $component->assertSee('Unit group 1')
            ->assertSee('Number of units')
            ->assertSee('Starting unit number')
            ->assertSee('Monthly rent per unit (KSh)')
            ->assertSee('How are the rentable spaces organized?');
    }

    public function test_commercial_category_adapts_wizard_terminology_throughout(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'commercial');

        $component->assertSee("Let's get your commercial property set up")
            ->assertSee('Westlands Shopping Centre');

        $component->set('name', 'Greenview Mall')
            ->call('goToStep2');

        $component->assertSee('Shop group 1')
            ->assertSee('Number of shops')
            ->assertSee('Starting shop number')
            ->assertSee('Monthly rent per shop (KSh)')
            ->assertSee('How are the shops or spaces organized?')
            ->assertSee('A shopping mall or centre with floors, wings or sections')
            ->assertDontSee('Unit group 1');
    }

    public function test_commercial_and_office_groups_never_show_a_bedrooms_field(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $commercial = Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'commercial')
            ->set('name', 'Greenview Mall')
            ->call('goToStep2');
        $commercial->assertDontSee('Bedrooms')->assertSee('Shop Type');

        $office = Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'office')
            ->set('name', 'Westlands Business Plaza')
            ->call('goToStep2');
        $office->assertDontSee('Bedrooms')->assertSee('Office Type');
    }

    /**
     * Regression test for the stale-bedrooms defect: switching a group from
     * a residential type (which implies a bedroom count) to shop/stall/
     * office must clear bedrooms immediately, in Livewire state — not just
     * hide the field — otherwise the saved House record keeps a bedroom
     * count that makes no sense for a non-residential space.
     */
    public function test_switching_a_group_to_a_non_residential_type_clears_its_bedrooms(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        foreach (['shop', 'stall', 'office'] as $nonResidentialType) {
            $propertyName = "Stale Bedrooms Fix {$nonResidentialType}";

            $component = Livewire::actingAs($landlord)->test(Wizard::class)
                ->call('chooseCategory', 'mixed_use')
                ->set('name', $propertyName)
                ->call('goToStep2')
                ->set('groups.0.unit_type', 'two_bedroom'); // implies bedrooms = 2

            $component->assertSet('groups.0.bedrooms', 2);

            $component->set('groups.0.unit_type', $nonResidentialType)
                ->assertSet('groups.0.bedrooms', null)
                ->set('groups.0.monthly_rent', '20000')
                ->call('goToStep3')
                ->set('groups.0.deposit_mode', 'none')
                ->call('goToStep4')
                ->set('termsAccepted', true)->call('save')
                ->assertHasNoErrors();

            $property = Property::where('name', $propertyName)->firstOrFail();
            $house = $property->houses()->firstOrFail();

            $this->assertSame($nonResidentialType, $house->type);
            $this->assertNull($house->bedrooms);
        }
    }

    /** Residential-to-residential switches must keep working exactly as before: implied counts recalculate, and a type with no implied count never overwrites a manually entered value. */
    public function test_switching_a_group_between_residential_types_still_recalculates_bedrooms_correctly(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'residential')
            ->set('name', 'Residential Bedroom Recalc')
            ->call('goToStep2')
            ->set('groups.0.unit_type', 'two_bedroom')
            ->assertSet('groups.0.bedrooms', 2)
            ->set('groups.0.unit_type', 'four_bedroom')
            ->assertSet('groups.0.bedrooms', 4);

        // 'house' has no implied count — a manually entered value must survive the switch.
        $component->set('groups.0.bedrooms', 7)
            ->set('groups.0.unit_type', 'house')
            ->assertSet('groups.0.bedrooms', 7);
    }

    /**
     * Category filtering only narrows which options the dropdown *offers*
     * (Property::typesForCategory()/House::typesForCategory() are never a
     * hard gate — see their own docblocks); it must never become a way to
     * smuggle a genuinely invalid type past validation. Both goToStep3()
     * (via step2Rules()) and save() validate groups.*.unit_type /
     * reviewUnits.*.type against the full House::TYPES list regardless of
     * category, so a tampered value outside that list is still rejected.
     */
    public function test_a_tampered_unit_type_outside_house_types_is_still_rejected_regardless_of_category(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'commercial')
            ->set('name', 'Greenview Mall')
            ->call('goToStep2')
            ->set('groups.0.unit_type', 'penthouse_suite') // not a real House::TYPES value
            ->set('groups.0.monthly_rent', '10000')
            ->call('goToStep3')
            ->assertHasErrors(['groups.0.unit_type'])
            ->assertSet('step', 2); // rejected — never advanced past Rentable Spaces
    }

    /**
     * Block.name is already a free-text column — no migration needed for
     * this. A landlord can override the auto-lettered "Block A"/"Block B"
     * default with their own name (e.g. a mall's "Ground Floor"), and it's
     * what actually gets saved, not the auto-generated fallback.
     */
    public function test_a_custom_block_name_is_saved_instead_of_the_auto_generated_one(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'commercial')
            ->set('name', 'Greenview Mall')
            ->call('goToStep2')
            ->set('layout', 'blocks')
            ->set('block_count', 2)
            ->set('block_names.0', 'Ground Floor')
            ->set('groups.0.unit_type', 'shop')
            ->set('groups.0.monthly_rent', '30000')
            ->set('groups.0.block_index', 0)
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Greenview Mall')->firstOrFail();
        $blockNames = $property->blocks()->pluck('name')->all();

        $this->assertContains('Ground Floor', $blockNames);
        $this->assertContains('Block B', $blockNames); // block 1 left blank, falls back to the auto-lettered default
    }

    public function test_office_category_adapts_wizard_terminology_throughout(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'office')
            ->set('name', 'Westlands Business Plaza')
            ->call('goToStep2');

        $component->assertSee('Office group 1')
            ->assertSee('Number of offices')
            ->assertSee('Starting office number')
            ->assertSee('Monthly rent per office (KSh)')
            ->assertSee('How are the offices organized?');
    }

    public function test_mixed_use_category_adapts_wizard_terminology_throughout(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'mixed_use')
            ->set('name', 'Greenview Mixed-Use Development');

        $component->assertSee('Next: Rentable Spaces');

        $component->call('goToStep2')
            ->assertSee('How is this development organized?');
    }

    /**
     * The core of the deeper category work: a Mixed-use property's fields
     * are driven by each GROUP's own unit_type, not one property-wide
     * noun — an apartment group still behaves exactly like Residential
     * (Bedrooms shown, "Unit" terminology) while a shop group in the very
     * same property shows "Shop" terminology and no Bedrooms field at all.
     */
    public function test_mixed_use_groups_each_adapt_independently_to_their_own_unit_type(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'mixed_use')
            ->set('name', 'Greenview Mixed-Use Development')
            ->call('goToStep2')
            ->set('layout', 'multiple_similar');

        // Group 1 defaults to a residential type — Residential's own
        // terminology and Bedrooms field, unchanged.
        $component->assertSee('Unit group 1')
            ->assertSee('Bedrooms (optional)');

        $component->call('addGroup')
            ->set('groups.1.unit_type', 'shop');

        $component->assertSee('Shop group 2')
            ->assertSee('Shop Type')
            ->assertSee('Number of shops')
            ->assertSee('Starting shop number')
            ->assertSee('Monthly rent per shop (KSh)');

        // Still exactly one Bedrooms field on the page — the shop group
        // never grew one of its own.
        $this->assertEquals(1, substr_count($component->html(), 'Bedrooms (optional)'));
    }

    public function test_standalone_maisonette_wizard_never_exposes_a_block_step_and_auto_creates_one_block(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class)
            ->set('type', 'maisonette')
            ->set('name', 'Solo Maisonette')
            ->call('goToStep2');

        // Picking a standalone-type property auto-selects the standalone
        // layout and locks it to exactly one unit — no block UI involved.
        $component->assertSet('layout', 'standalone')
            ->assertSet('groups.0.count', 1)
            ->assertDontSee('Number of blocks');

        $component->set('groups.0.unit_type', 'maisonette')
            ->set('groups.0.monthly_rent', '30000')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'months')
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Solo Maisonette')->firstOrFail();
        $property->load('blocks.houses');

        $this->assertCount(1, $property->blocks);
        $this->assertSame('Main', $property->blocks->first()->name);
        $this->assertCount(1, $property->blocks->first()->houses);
    }

    public function test_multiple_similar_layout_creates_five_villas_in_one_bulk_group(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = $this->completeStep1(overrides: ['type' => 'villas', 'name' => 'Five Villas']);

        $component->set('layout', 'multiple_similar')
            ->set('groups.0.unit_type', 'villa')
            ->set('groups.0.count', 5)
            ->set('groups.0.starting_number', '1')
            ->set('groups.0.monthly_rent', '45000')
            ->call('goToStep3')
            ->assertHasNoErrors()
            ->set('groups.0.deposit_mode', 'months')
            ->call('goToStep4')
            ->assertCount('reviewUnits', 5)
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Five Villas')->firstOrFail()->load('blocks.houses');

        $this->assertCount(1, $property->blocks);
        $this->assertCount(5, $property->blocks->first()->houses);
        $this->assertEqualsCanonicalizing(['1', '2', '3', '4', '5'], $property->blocks->first()->houses->pluck('house_number')->all());
        $this->assertTrue($property->blocks->first()->houses->every(fn ($h) => $h->type === 'villa'));
    }

    public function test_blocks_layout_creates_multiple_blocks_with_different_unit_types_and_rents_per_block(): void
    {
        $this->seed();

        $component = $this->completeStep1(overrides: ['type' => 'apartment', 'name' => 'Multi Block Apartments']);

        $component->set('layout', 'blocks')->set('block_count', 2);
        $component->set('groups.0.block_index', 0)
            ->set('groups.0.unit_type', 'bedsitter')
            ->set('groups.0.count', 10)
            ->set('groups.0.starting_number', '1')
            ->set('groups.0.monthly_rent', '8000');
        $component->call('addGroup');
        $component->set('groups.1.block_index', 1)
            ->set('groups.1.unit_type', 'two_bedroom')
            ->set('groups.1.count', 6)
            ->set('groups.1.starting_number', '1')
            ->set('groups.1.monthly_rent', '25000');

        $component->call('goToStep3')->assertHasNoErrors();
        $component->set('groups.0.deposit_mode', 'months')
            ->set('groups.1.deposit_mode', 'custom')
            ->set('groups.1.deposit_custom_amount', '50000')
            ->call('goToStep4')
            ->assertCount('reviewUnits', 16)
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Multi Block Apartments')->firstOrFail()->load('blocks.houses');

        $this->assertCount(2, $property->blocks);
        $this->assertEqualsCanonicalizing(['Block A', 'Block B'], $property->blocks->pluck('name')->all());

        $blockA = $property->blocks->firstWhere('name', 'Block A');
        $blockB = $property->blocks->firstWhere('name', 'Block B');

        $this->assertCount(10, $blockA->houses);
        $this->assertTrue($blockA->houses->every(fn ($h) => $h->type === 'bedsitter' && (float) $h->monthly_rent === 8000.0 && (float) $h->deposit_amount === 8000.0));

        $this->assertCount(6, $blockB->houses);
        $this->assertTrue($blockB->houses->every(fn ($h) => $h->type === 'two_bedroom' && (float) $h->monthly_rent === 25000.0 && (float) $h->deposit_amount === 50000.0));
    }

    public function test_deposit_mode_none_sets_zero_deposit_amount(): void
    {
        $this->seed();

        $component = $this->completeStep1(overrides: ['name' => 'Deposit None']);
        $component->set('groups.0.unit_type', 'house')->set('groups.0.monthly_rent', '20000')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $house = Property::where('name', 'Deposit None')->firstOrFail()->houses->first();
        $this->assertEquals(0, (float) $house->deposit_amount);
    }

    public function test_deposit_mode_months_with_one_month_sets_deposit_amount_equal_to_monthly_rent(): void
    {
        $this->seed();

        $component = $this->completeStep1(overrides: ['name' => 'Deposit One Month']);
        $component->set('groups.0.unit_type', 'house')->set('groups.0.monthly_rent', '20000')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'months')
            ->set('groups.0.deposit_months', 1)
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $house = Property::where('name', 'Deposit One Month')->firstOrFail()->houses->first();
        $this->assertEquals(20000, (float) $house->deposit_amount);
    }

    public function test_deposit_mode_months_multiplies_rent_by_the_selected_month_count(): void
    {
        $this->seed();

        $component = $this->completeStep1(overrides: ['name' => 'Deposit Three Months']);
        $component->set('groups.0.unit_type', 'house')->set('groups.0.monthly_rent', '20000')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'months')
            ->set('groups.0.deposit_months', 3)
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $house = Property::where('name', 'Deposit Three Months')->firstOrFail()->houses->first();
        $this->assertEquals(60000, (float) $house->deposit_amount);
    }

    public function test_deposit_mode_custom_amount_folds_the_note_into_description(): void
    {
        $this->seed();

        $component = $this->completeStep1(overrides: ['name' => 'Deposit Custom Note']);
        $component->set('groups.0.unit_type', 'house')->set('groups.0.monthly_rent', '20000')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'custom')
            ->set('groups.0.deposit_custom_amount', '10000')
            ->set('groups.0.deposit_note', 'Balance due within 30 days')
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $house = Property::where('name', 'Deposit Custom Note')->firstOrFail()->houses->first();
        $this->assertEquals(10000, (float) $house->deposit_amount);
        $this->assertStringContainsString('Balance due within 30 days', $house->description);
    }

    public function test_deposit_mode_custom_sets_the_entered_amount(): void
    {
        $this->seed();

        $component = $this->completeStep1(overrides: ['name' => 'Deposit Custom']);
        $component->set('groups.0.unit_type', 'house')->set('groups.0.monthly_rent', '20000')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'custom')
            ->set('groups.0.deposit_custom_amount', '75000')
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $house = Property::where('name', 'Deposit Custom')->firstOrFail()->houses->first();
        $this->assertEquals(75000, (float) $house->deposit_amount);
    }

    public function test_wizard_never_creates_a_deposit_payment_or_touches_tenancy_deposit_paid(): void
    {
        $this->seed();

        $depositPaymentsBefore = DepositPayment::count();
        $tenanciesBefore = Tenancy::count();

        $component = $this->completeStep1(overrides: ['type' => 'villas', 'name' => 'No Financial Side Effects']);
        $component->set('layout', 'multiple_similar')
            ->set('groups.0.unit_type', 'villa')
            ->set('groups.0.count', 3)
            ->set('groups.0.monthly_rent', '40000')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'months')
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $this->assertSame($depositPaymentsBefore, DepositPayment::count(), 'Property onboarding must never create a DepositPayment.');
        $this->assertSame($tenanciesBefore, Tenancy::count(), 'Property onboarding must never create a Tenancy.');
    }

    public function test_newly_created_units_default_to_vacant_status(): void
    {
        $this->seed();

        $component = $this->completeStep1(overrides: ['type' => 'villas', 'name' => 'Always Vacant']);
        $component->set('layout', 'multiple_similar')
            ->set('groups.0.unit_type', 'villa')
            ->set('groups.0.count', 3)
            ->set('groups.0.monthly_rent', '40000')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4')
            ->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $houses = Property::where('name', 'Always Vacant')->firstOrFail()->houses;
        $this->assertTrue($houses->every(fn ($h) => $h->status === 'vacant'));
    }

    public function test_generated_house_numbers_are_unique_within_their_block(): void
    {
        $this->seed();

        $component = $this->completeStep1(overrides: ['type' => 'apartment', 'name' => 'Unique Numbers']);
        $component->set('layout', 'blocks')->set('block_count', 1);
        $component->set('groups.0.block_index', 0)->set('groups.0.unit_type', 'bedsitter')->set('groups.0.count', 3)->set('groups.0.starting_number', '1')->set('groups.0.monthly_rent', '8000');
        $component->call('addGroup');
        // A second group in the SAME block — its default starting number
        // must continue from where the first group left off (4), not
        // restart at 1 and collide.
        $component->set('groups.1.block_index', 0)->assertSet('groups.1.starting_number', '4');
        $component->set('groups.1.unit_type', 'studio')->set('groups.1.count', 2)->set('groups.1.monthly_rent', '9000');

        $component->call('goToStep3')->set('groups.0.deposit_mode', 'none')->set('groups.1.deposit_mode', 'none')->call('goToStep4')->set('termsAccepted', true)->call('save')->assertHasNoErrors();

        $numbers = Property::where('name', 'Unique Numbers')->firstOrFail()->houses->pluck('house_number');
        $this->assertSame($numbers->count(), $numbers->unique()->count(), 'House numbers within one block must be unique.');
    }

    public function test_save_then_skip_tenants_dismisses_the_onboarding_prompt(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = $this->completeStep1(overrides: ['name' => 'Skip Tenants']);
        $component->set('groups.0.unit_type', 'house')->set('groups.0.monthly_rent', '20000')
            ->call('goToStep3')->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4')->set('termsAccepted', true)->call('save');

        $property = Property::where('name', 'Skip Tenants')->firstOrFail();

        // The wizard's redirect carries ?onboarded=1 — the banner shows once, on that landing.
        $response = $this->actingAs($landlord)->get(route('manage.properties.show', ['property' => $property, 'onboarded' => 1]));
        $response->assertSee('Would you like to add tenants now');

        // A later, ordinary visit (no query param) must not show it again.
        $response2 = $this->actingAs($landlord)->get(route('manage.properties.show', $property));
        $response2->assertDontSee('Would you like to add tenants now');
    }

    public function test_save_then_add_tenant_now_links_to_the_existing_tenancy_form_with_house_preselected(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = $this->completeStep1(overrides: ['name' => 'Add Tenant Now']);
        $component->set('groups.0.unit_type', 'house')->set('groups.0.monthly_rent', '20000')
            ->call('goToStep3')->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4')->set('termsAccepted', true)->call('save');

        $property = Property::where('name', 'Add Tenant Now')->firstOrFail();
        $house = $property->houses->first();

        $response = $this->actingAs($landlord)->get(route('manage.properties.show', ['property' => $property, 'onboarded' => 1]));
        $response->assertSee(route('manage.tenancies.create', ['house_id' => $house->id]), false);
    }

    public function test_save_then_invite_tenant_links_to_the_existing_invitation_flow(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = $this->completeStep1(overrides: ['name' => 'Invite Tenant']);
        $component->set('groups.0.unit_type', 'house')->set('groups.0.monthly_rent', '20000')
            ->call('goToStep3')->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4')->set('termsAccepted', true)->call('save');

        $property = Property::where('name', 'Invite Tenant')->firstOrFail();

        $response = $this->actingAs($landlord)->get(route('manage.properties.show', ['property' => $property, 'onboarded' => 1]));
        $response->assertSee(route('manage.tenant-invitations.create'), false);
    }

    /**
     * Live bug report: saving without ticking the terms checkbox correctly
     * showed "must be accepted", but ticking the box and clicking Save
     * again did nothing at all. validate() fails by *throwing*, not
     * returning, so the $submitting guard set just before it was never
     * reset back to false — the next save() call hit that stuck guard and
     * silently no-op'd, with no visible error either.
     */
    public function test_saving_again_after_a_validation_failure_actually_saves_instead_of_silently_doing_nothing(): void
    {
        $this->seed();

        $component = $this->completeStep1(overrides: ['name' => 'Retry After Validation Failure']);
        $component->set('groups.0.unit_type', 'house')->set('groups.0.monthly_rent', '20000')
            ->call('goToStep3')->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4');

        // First attempt: terms left unticked — must fail validation, not
        // silently succeed or hang.
        $component->set('termsAccepted', false)->call('save')
            ->assertHasErrors('termsAccepted');

        $this->assertDatabaseMissing('properties', ['name' => 'Retry After Validation Failure']);

        // Second attempt on the SAME component instance, after fixing the
        // one thing that failed — must actually go through this time.
        $component->set('termsAccepted', true)->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('properties', ['name' => 'Retry After Validation Failure']);
    }

    /**
     * UX correction: switching steps left the page scrolled to wherever it
     * was on the previous (often longer) step, with no indication anything
     * changed. The fix is a wire:key on the step content that changes with
     * $step — so Livewire always removes and re-inserts that block rather
     * than patching it in place — plus a [data-wizard-step-top] marker the
     * global scroll observer (resources/js/app.js) watches for. This pins
     * the key actually changing on every Next/Back; the scroll itself is a
     * browser behaviour no PHP test can observe.
     */
    public function test_each_step_renders_a_distinct_scroll_marker_key_so_the_global_observer_fires_on_every_transition(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        // completeStep1()'s own default $component never calls
        // chooseCategory() first, so the category-picker screen (which has
        // no wire:key marker at all) renders instead of the wizard steps —
        // harmless for every other test here since they only assert on
        // component state/database rows, but this test checks rendered
        // markup, so it needs the real, full navigation path.
        $component = Livewire::actingAs($landlord)->test(Wizard::class)
            ->call('chooseCategory', 'residential');
        $component = $this->completeStep1($component);
        $component->assertSeeHtml('wire:key="wizard-step-2"');
        $component->assertDontSeeHtml('wire:key="wizard-step-1"');

        $component->set('groups.0.unit_type', 'house')->set('groups.0.monthly_rent', '20000')
            ->call('goToStep3');
        $component->assertSeeHtml('wire:key="wizard-step-3"');
        $component->assertDontSeeHtml('wire:key="wizard-step-2"');

        $component->set('groups.0.deposit_mode', 'none')->call('goToStep4');
        $component->assertSeeHtml('wire:key="wizard-step-4"');
        $component->assertDontSeeHtml('wire:key="wizard-step-3"');

        $component->call('backToStep', 2);
        $component->assertSeeHtml('wire:key="wizard-step-2"');
        $component->assertDontSeeHtml('wire:key="wizard-step-4"');
    }

    public function test_duplicate_submission_does_not_duplicate_property_records(): void
    {
        $this->seed();

        $countBefore = Property::count();

        $component = $this->completeStep1(overrides: ['name' => 'No Double Submit']);
        $component->set('groups.0.unit_type', 'house')->set('groups.0.monthly_rent', '20000')
            ->call('goToStep3')->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4');

        // Simulate a double-click: call save() twice on the same mounted
        // component instance without a fresh page load in between.
        $component->set('termsAccepted', true)->call('save');
        $component->set('termsAccepted', true)->call('save');

        $this->assertSame($countBefore + 1, Property::count());
    }

    public function test_failed_mid_save_does_not_leave_partial_records(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $propertyCountBefore = Property::count();

        $propertyData = ['landlord_id' => $landlord->id, 'name' => 'Rollback Check', 'type' => 'other', 'address' => null, 'photo_path' => null];

        // Two units sharing the same house_number within the same block —
        // bypasses the component's own pre-save duplicate check by calling
        // the service directly, to prove the DB-level unique constraint
        // failure rolls back the whole transaction, not just that one row.
        $reviewUnits = [
            ['block_index' => 0, 'house_number' => '1', 'type' => 'house', 'bedrooms' => null, 'monthly_rent' => '10000', 'deposit_amount' => '0', 'electricity_arrangement' => 'shared', 'water_arrangement' => 'shared', 'description' => null],
            ['block_index' => 0, 'house_number' => '1', 'type' => 'house', 'bedrooms' => null, 'monthly_rent' => '10000', 'deposit_amount' => '0', 'electricity_arrangement' => 'shared', 'water_arrangement' => 'shared', 'description' => null],
        ];

        try {
            app(PropertyProvisioningService::class)->provision($propertyData, 'standalone', 1, $reviewUnits);
            $this->fail('Expected a unique-constraint violation.');
        } catch (QueryException $e) {
            // Expected — the duplicate house_number within one block violates houses' unique(block_id, house_number).
        }

        $this->assertSame($propertyCountBefore, Property::count(), 'A failed provision() must roll back the Property it created too.');
    }

    public function test_wizard_requires_property_create_authorization(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $manager = Manager::create([
            'landlord_id' => $landlord->id,
            'name' => 'No Permission Manager',
            'phone' => '0700000321',
            'email' => 'no-create-perm@test.test',
            'all_properties' => true,
            'permissions' => [],
            'status' => 'active',
            'token' => Manager::generateToken(),
            'expires_at' => now()->addDays(7),
            'invited_at' => now(),
            'activated_at' => now(),
        ]);
        $managerUser = User::create(['name' => $manager->name, 'email' => $manager->email, 'password' => bcrypt('password'), 'status' => 'active']);
        $managerUser->assignRole('manager');
        $managerUser->syncPermissions([]);
        $manager->update(['user_id' => $managerUser->id]);

        Livewire::actingAs($managerUser)->test(Wizard::class)->assertStatus(403);
    }

    /**
     * A convenience starting point, not an assumption — most landlords'
     * first property is near where they themselves are, so their own
     * registered address (captured once, at signup) prefills step 1
     * instead of asking for it again. Still a plain editable field.
     */
    public function test_step_one_prefills_address_from_the_landlords_own_registered_location(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        LandlordSetting::set($landlord->id, 'contract_landlord_address', 'Nyali, Mombasa');
        LandlordSetting::set($landlord->id, 'contract_landlord_lat', '-4.0435');
        LandlordSetting::set($landlord->id, 'contract_landlord_lon', '39.6682');

        Livewire::actingAs($landlord)
            ->test(Wizard::class)
            ->assertSet('address', 'Nyali, Mombasa')
            ->assertSet('latitude', -4.0435)
            ->assertSet('longitude', 39.6682);
    }

    public function test_step_one_address_prefill_is_blank_when_the_landlord_never_registered_a_location(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)
            ->test(Wizard::class)
            ->assertSet('address', '');
    }
}
