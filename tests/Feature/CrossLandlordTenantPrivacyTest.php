<?php

namespace Tests\Feature;

use App\Livewire\Tenancies\Form as TenancyForm;
use App\Livewire\TenantInvitations\Create as InvitationCreate;
use App\Models\Block;
use App\Models\House;
use App\Models\Property;
use App\Models\Tenancy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenancyProvisioningService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Security audit follow-up, SA-7 — Tenant has no landlord_id by design
 * (shared identity across landlords is intentional, confirmed by the
 * pre-existing "returning tenant" acknowledgement flow itself), but that
 * never meant another landlord's property name/address/dates/status
 * belonged on screen. Tests that the warning still fires (legitimate reuse
 * preserved) while the specific commercially-sensitive detail is withheld
 * for any tenancy that isn't the viewing landlord's own.
 */
class CrossLandlordTenantPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private function makeLandlord(string $name): User
    {
        $landlord = User::factory()->create(['name' => $name]);
        $landlord->syncRoles(['landlord']);

        return $landlord;
    }

    private function makeHouse(User $landlord, string $propertyName, string $houseNumber): House
    {
        $property = Property::create(['landlord_id' => $landlord->id, 'name' => $propertyName, 'type' => 'apartment', 'address' => 'Addr', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'Block A']);

        return House::create([
            'block_id' => $block->id, 'house_number' => $houseNumber, 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'included', 'status' => 'vacant',
        ]);
    }

    public function test_landlord_can_still_legitimately_select_a_returning_tenant(): void
    {
        $this->seed(RoleSeeder::class);

        $landlordA = $this->makeLandlord('Landlord A');
        $oldHouse = $this->makeHouse($landlordA, 'Secret Towers', 'A1');
        $newHouse = $this->makeHouse($landlordA, 'Secret Towers', 'A2');

        $tenant = Tenant::create(['name' => 'Returning Tenant', 'phone' => '0700000001', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $oldHouse->id, 'move_in_date' => now()->subYear()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
            'status' => 'completed', 'move_out_date' => now()->subMonths(6)->toDateString(),
        ]);

        $component = Livewire::actingAs($landlordA)->test(TenancyForm::class)
            ->set('newTenant', false)
            ->set('tenant_id', $tenant->id)
            ->set('property_id', $newHouse->block->property_id)
            ->set('block_id', $newHouse->block_id)
            ->set('house_id', $newHouse->id)
            ->set('move_in_date', now()->toDateString())
            ->set('monthly_rent', '10000')
            ->set('deposit_required', '10000')
            ->set('rent_due_day', '1')
            ->set('acknowledgeReturningTenant', true)
            ->call('save');

        $component->assertHasNoErrors();
        $this->assertSame(2, Tenancy::where('house_id', '!=', null)->where('house_id', $newHouse->id)->orWhere('house_id', $oldHouse->id)->count());
        $this->assertTrue(Tenancy::where('house_id', $newHouse->id)->exists());
    }

    public function test_landlord_sees_full_detail_for_their_own_history_but_not_another_landlords(): void
    {
        $this->seed(RoleSeeder::class);

        $landlordA = $this->makeLandlord('Landlord A');
        $landlordB = $this->makeLandlord('Landlord B');

        $houseA = $this->makeHouse($landlordA, 'Alpha Apartments', 'A1');
        $houseB = $this->makeHouse($landlordB, 'Bravo Confidential Towers', 'B9');
        $newHouseA = $this->makeHouse($landlordA, 'Alpha Apartments', 'A2');

        $tenant = Tenant::create(['name' => 'Shared Tenant', 'phone' => '0700000002', 'payment_due_day' => 1]);

        // History with landlord A's own property — this one's fine to show in full.
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $houseA->id, 'move_in_date' => now()->subYears(2)->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
            'status' => 'completed', 'move_out_date' => now()->subYear()->toDateString(),
        ]);

        // History with landlord B — landlord A must never see B's property name/address/dates.
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $houseB->id, 'move_in_date' => now()->subMonths(8)->toDateString(),
            'monthly_rent' => 25000, 'deposit_required' => 25000, 'rent_due_day' => 1,
            'status' => 'completed', 'move_out_date' => now()->subMonths(3)->toDateString(),
        ]);

        $html = Livewire::actingAs($landlordA)->test(TenancyForm::class)
            ->set('newTenant', false)
            ->set('tenant_id', $tenant->id)
            ->set('house_id', $newHouseA->id)
            ->html();

        // The landlord's own property is fine to show in full.
        $this->assertStringContainsString('Alpha Apartments', $html);
        // Landlord B's property name, address and the exact dates/rent of
        // that tenancy must never appear to landlord A.
        $this->assertStringNotContainsString('Bravo Confidential Towers', $html);
        $this->assertStringNotContainsString('B9', $html);
        $this->assertStringContainsString('another landlord', $html);

        // The warning still fires either way — reuse is still gated behind
        // the acknowledgement checkbox, not silently skipped.
        $this->assertStringContainsString('2 tenancy records', $html);
    }

    public function test_existing_tenant_and_tenancy_relationships_remain_intact(): void
    {
        $this->seed(RoleSeeder::class);

        $landlordA = $this->makeLandlord('Landlord A');
        $landlordB = $this->makeLandlord('Landlord B');
        $houseA = $this->makeHouse($landlordA, 'Alpha', 'A1');
        $houseB = $this->makeHouse($landlordB, 'Bravo', 'B1');

        $tenant = Tenant::create(['name' => 'Cross Tenant', 'phone' => '0700000003', 'payment_due_day' => 1]);
        $tenancyA = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $houseA->id, 'move_in_date' => now()->subYear()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $tenancyB = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $houseB->id, 'move_in_date' => now()->toDateString(),
            'monthly_rent' => 15000, 'deposit_required' => 15000, 'rent_due_day' => 1,
        ]);

        // The underlying data model is completely untouched by the display
        // fix — both tenancies still exist, still fully correct, still
        // belong to the one shared Tenant identity.
        $this->assertSame(2, $tenant->tenancies()->count());
        $this->assertSame($houseA->id, $tenancyA->fresh()->house_id);
        $this->assertSame($houseB->id, $tenancyB->fresh()->house_id);
        $this->assertEqualsWithDelta(10000.0, (float) $tenancyA->fresh()->monthly_rent, 0.01);
        $this->assertEqualsWithDelta(15000.0, (float) $tenancyB->fresh()->monthly_rent, 0.01);
    }

    public function test_tenant_can_still_see_their_own_full_tenancy_history(): void
    {
        $this->seed(RoleSeeder::class);

        $landlordA = $this->makeLandlord('Landlord A');
        $landlordB = $this->makeLandlord('Landlord B');
        $houseA = $this->makeHouse($landlordA, 'Alpha', 'A1');
        $houseB = $this->makeHouse($landlordB, 'Bravo', 'B1');

        $tenant = Tenant::create(['name' => 'Self Access Tenant', 'phone' => '0700000004', 'payment_due_day' => 1]);
        $tenantUser = User::factory()->create();
        $tenantUser->syncRoles(['tenant']);
        $tenant->update(['user_id' => $tenantUser->id]);

        $tenancyA = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $houseA->id, 'move_in_date' => now()->subYear()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
            'status' => 'completed', 'move_out_date' => now()->subMonths(6)->toDateString(),
        ]);
        $tenancyB = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $houseB->id, 'move_in_date' => now()->toDateString(),
            'monthly_rent' => 15000, 'deposit_required' => 15000, 'rent_due_day' => 1,
        ]);

        // This privacy fix only ever touches the OTHER-landlord's-picking-
        // screen display — it must never restrict the tenant's own access
        // to their own full history (unaffected policy, unaffected route).
        $this->assertTrue($tenantUser->can('view', $tenancyA));
        $this->assertTrue($tenantUser->can('view', $tenancyB));
    }

    // ===================== SA-8: tenant directory search, not an unconditional listing =====================

    public function test_existing_tenants_belonging_to_the_landlord_remain_selectable_without_searching(): void
    {
        $this->seed(RoleSeeder::class);

        $landlordA = $this->makeLandlord('Landlord A');
        $house = $this->makeHouse($landlordA, 'Alpha', 'A1');

        $ownTenant = Tenant::create(['name' => 'Already Mine', 'phone' => '0711111111', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($ownTenant, [
            'house_id' => $house->id, 'move_in_date' => now()->subYear()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
            'status' => 'completed', 'move_out_date' => now()->subMonths(3)->toDateString(),
        ]);

        $html = Livewire::actingAs($landlordA)->test(TenancyForm::class)->html();

        // Shown by default — no search needed — because this tenant already
        // has a relationship with this landlord's own property.
        $this->assertStringContainsString('Already Mine', $html);
    }

    public function test_a_legitimate_returning_tenant_can_be_found_via_the_search_mechanism(): void
    {
        $this->seed(RoleSeeder::class);

        $landlordA = $this->makeLandlord('Landlord A');
        $landlordB = $this->makeLandlord('Landlord B');
        $newHouseA = $this->makeHouse($landlordA, 'Alpha', 'A2');
        $houseB = $this->makeHouse($landlordB, 'Bravo', 'B1');

        $tenant = Tenant::create(['name' => 'Returning Via Search', 'phone' => '0722222222', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $houseB->id, 'move_in_date' => now()->subYear()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
            'status' => 'completed', 'move_out_date' => now()->subMonths(3)->toDateString(),
        ]);

        // Not visible by default — landlord A has no relationship with this tenant yet.
        $defaultHtml = Livewire::actingAs($landlordA)->test(TenancyForm::class)->html();
        $this->assertStringNotContainsString('Returning Via Search', $defaultHtml);

        // The full, exact phone number finds them.
        $component = Livewire::actingAs($landlordA)->test(TenancyForm::class)
            ->set('tenantSearch', '0722222222')
            ->assertSeeHtml('Returning Via Search');

        $component->call('selectSearchedTenant', $tenant->id)
            ->assertSet('tenant_id', $tenant->id);
    }

    public function test_a_short_or_partial_search_term_never_returns_results(): void
    {
        $this->seed(RoleSeeder::class);

        $landlordA = $this->makeLandlord('Landlord A');
        $landlordB = $this->makeLandlord('Landlord B');
        $houseB = $this->makeHouse($landlordB, 'Bravo', 'B1');

        $tenant = Tenant::create(['name' => 'Short Search Target', 'phone' => '0733333333', 'payment_due_day' => 1, 'email' => 'target@example.test']);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $houseB->id, 'move_in_date' => now()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);

        // A short/partial fragment — the old unconditional-directory
        // behaviour would have matched this; the fix must not.
        Livewire::actingAs($landlordA)->test(TenancyForm::class)
            ->set('tenantSearch', '0733')
            ->assertDontSeeHtml('Short Search Target');

        Livewire::actingAs($landlordA)->test(TenancyForm::class)
            ->set('tenantSearch', 'target')
            ->assertDontSeeHtml('Short Search Target');
    }

    public function test_search_results_never_reveal_the_other_landlords_tenancy_or_financial_details(): void
    {
        $this->seed(RoleSeeder::class);

        $landlordA = $this->makeLandlord('Landlord A');
        $landlordB = $this->makeLandlord('Landlord B');
        $houseB = $this->makeHouse($landlordB, 'Confidential Bravo Towers', 'B7');

        $tenant = Tenant::create(['name' => 'Financially Private Tenant', 'phone' => '0744444444', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $houseB->id, 'move_in_date' => now()->toDateString(),
            'monthly_rent' => 99999, 'deposit_required' => 99999, 'rent_due_day' => 1,
        ]);

        $html = Livewire::actingAs($landlordA)->test(TenancyForm::class)
            ->set('tenantSearch', '0744444444')
            ->html();

        $this->assertStringContainsString('Financially Private Tenant', $html);
        // The search result itself must carry nothing but name + phone —
        // never landlord B's property name, unit, or the rent/deposit figures.
        $this->assertStringNotContainsString('Confidential Bravo Towers', $html);
        $this->assertStringNotContainsString('99999', $html);
        $this->assertStringNotContainsString('99,999', $html);
    }

    public function test_tenant_invitations_create_applies_the_same_search_restriction(): void
    {
        $this->seed(RoleSeeder::class);

        $landlordA = $this->makeLandlord('Landlord A');
        $landlordB = $this->makeLandlord('Landlord B');
        $houseB = $this->makeHouse($landlordB, 'Bravo', 'B1');

        $tenant = Tenant::create(['name' => 'Invite Search Target', 'phone' => '0755555555', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $houseB->id, 'move_in_date' => now()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);

        // Not exposed by default.
        Livewire::actingAs($landlordA)->test(InvitationCreate::class)
            ->set('forExistingTenant', true)
            ->assertDontSeeHtml('Invite Search Target');

        // A short fragment still finds nothing.
        Livewire::actingAs($landlordA)->test(InvitationCreate::class)
            ->set('forExistingTenant', true)
            ->set('tenantSearch', '0755')
            ->assertDontSeeHtml('Invite Search Target');

        // The full phone number finds them, and selecting it works.
        Livewire::actingAs($landlordA)->test(InvitationCreate::class)
            ->set('forExistingTenant', true)
            ->set('tenantSearch', '0755555555')
            ->assertSeeHtml('Invite Search Target')
            ->call('selectSearchedTenant', $tenant->id)
            ->assertSet('existing_tenant_id', $tenant->id);
    }

    public function test_existing_tenant_identity_and_relationships_are_unaffected_by_the_search_restriction(): void
    {
        $this->seed(RoleSeeder::class);

        $landlordA = $this->makeLandlord('Landlord A');
        $house = $this->makeHouse($landlordA, 'Alpha', 'A1');

        $tenant = Tenant::create(['name' => 'Unaffected Identity', 'phone' => '0766666666', 'payment_due_day' => 1]);
        $tenancy = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id, 'move_in_date' => now()->toDateString(),
            'monthly_rent' => 12000, 'deposit_required' => 12000, 'rent_due_day' => 1,
        ]);

        // The underlying Tenant/Tenancy rows are completely untouched by
        // restricting how they're *discovered* in these two forms.
        $this->assertSame(1, $tenant->tenancies()->count());
        $this->assertSame($house->id, $tenancy->fresh()->house_id);
        $this->assertEqualsWithDelta(12000.0, (float) $tenancy->fresh()->monthly_rent, 0.01);
    }
}
