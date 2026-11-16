<?php

namespace Tests\Feature;

use App\Livewire\Utilities\Index;
use App\Models\Block;
use App\Models\House;
use App\Models\Manager;
use App\Models\Property;
use App\Models\User;
use App\Models\UtilityAccount;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UtilityConfigurationUiTest extends TestCase
{
    use RefreshDatabase;

    private User $landlord;

    private Property $property;

    private Block $block;

    private House $house;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, PermissionSeeder::class]);

        $this->landlord = User::factory()->create();
        $this->landlord->syncRoles(['landlord']);

        $this->property = Property::create([
            'landlord_id' => $this->landlord->id,
            'name' => 'UI Test Property',
            'type' => 'apartment',
            'address' => '1 Test Road',
            'status' => 'active',
        ]);
        $this->block = Block::create(['property_id' => $this->property->id, 'name' => 'Block A']);
        $this->house = House::create([
            'block_id' => $this->block->id,
            'house_number' => 'A1',
            'type' => 'one_bedroom',
            'monthly_rent' => 10000,
            'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter',
            'water_arrangement' => 'shared',
            'status' => 'vacant',
        ]);
    }

    private function makeManager(array $permissions = [], bool $allProperties = true): User
    {
        $managerUser = User::factory()->create();
        $managerUser->syncRoles(['manager']);
        if ($permissions) {
            $managerUser->syncPermissions($permissions);
        }

        $manager = Manager::create([
            'landlord_id' => $this->landlord->id,
            'user_id' => $managerUser->id,
            'name' => $managerUser->name,
            'phone' => '0700000001',
            'email' => $managerUser->email,
            'all_properties' => $allProperties,
            'permissions' => $permissions,
            'status' => 'active',
            'token' => Manager::generateToken(),
            'expires_at' => now()->addDays(7),
            'invited_at' => now(),
            'activated_at' => now(),
        ]);

        if (! $allProperties) {
            // Deliberately leave unassigned to any property.
        }

        return $managerUser;
    }

    public function test_manager_without_utilities_view_cannot_access_the_page(): void
    {
        $manager = $this->makeManager([]);

        $this->actingAs($manager)->get(route('manage.utilities.index'))->assertForbidden();
    }

    /**
     * Regression test for a real bug (not the UX one below): "Create
     * Account" originally lived inside <x-slot name="header">, which
     * layouts.admin renders before <main> — entirely outside this
     * component's own wire:id/wire:snapshot-tagged root element. Livewire
     * resolves a wire:click to a component instance by walking up to the
     * nearest ancestor carrying wire:id; with none to find, the click was
     * silently dropped — no request, no console error, nothing in any
     * log. Confirmed by direct inspection of the rendered HTML, and
     * reproducible by any wire:click placed in that slot (every other
     * page in this app only ever puts wire:navigate *links* there, which
     * don't need component scoping). This test pins the button's position
     * to strictly after <main> and the component's own wire:snapshot tag.
     */
    public function test_the_create_account_button_is_inside_the_components_own_root_element(): void
    {
        $html = $this->actingAs($this->landlord)->get(route('manage.utilities.index'))->getContent();

        $buttonPos = strpos($html, 'wire:click="startCreate"');
        $mainPos = strpos($html, '<main');
        $snapshotAfterMain = strpos($html, 'wire:snapshot=', $mainPos);

        $this->assertNotFalse($buttonPos);
        $this->assertNotFalse($mainPos);
        $this->assertNotFalse($snapshotAfterMain);
        $this->assertTrue($mainPos < $snapshotAfterMain);
        $this->assertTrue($snapshotAfterMain < $buttonPos, 'startCreate button must be nested inside the component\'s own wire:id root, not forwarded into the header slot outside it.');
    }

    /**
     * Regression test for a reported UX gap: clicking Create without
     * choosing a property first appeared to "do nothing". The server-side
     * validation and error rendering were already correct — this confirms
     * it directly against the rendered HTML, not just the error bag, and
     * that the form stays open (rather than silently closing) so the
     * now-highlighted Property field is where the landlord's attention
     * actually lands.
     */
    public function test_creating_without_a_property_keeps_the_form_open_and_shows_a_visible_error(): void
    {
        $component = Livewire::actingAs($this->landlord)->test(Index::class)
            ->call('startCreate')
            ->assertSet('showCreateForm', true)
            ->call('createAccount');

        $component->assertHasErrors(['new_property_id' => 'required']);
        $component->assertSet('showCreateForm', true);
        $this->assertStringContainsString('required', $component->html());
    }

    public function test_landlord_can_create_an_individual_account(): void
    {
        Livewire::actingAs($this->landlord)->test(Index::class)
            ->call('startCreate')
            ->set('new_property_id', $this->property->id)
            ->set('new_block_id', $this->block->id)
            ->set('new_arrangement', 'individual')
            ->set('new_house_id', $this->house->id)
            ->set('new_utility_type', 'water')
            ->call('createAccount')
            ->assertHasNoErrors();

        $account = UtilityAccount::where('house_id', $this->house->id)->where('utility_type', 'water')->first();
        $this->assertNotNull($account);
        $this->assertSame('individual', $account->arrangement);
        $this->assertSame('pending_setup', $account->status);
    }

    public function test_landlord_can_create_a_shared_account_and_assign_selected_spaces_only(): void
    {
        $houseB = House::create([
            'block_id' => $this->block->id, 'house_number' => 'A2', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'shared', 'water_arrangement' => 'shared', 'status' => 'vacant',
        ]);
        $houseC = House::create([
            'block_id' => $this->block->id, 'house_number' => 'A3', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'shared', 'water_arrangement' => 'shared', 'status' => 'vacant',
        ]);

        $component = Livewire::actingAs($this->landlord)->test(Index::class)
            ->call('startCreate')
            ->set('new_property_id', $this->property->id)
            ->set('new_block_id', $this->block->id)
            ->set('new_arrangement', 'shared')
            ->set('new_utility_type', 'water')
            ->call('createAccount')
            ->assertHasNoErrors();

        $account = UtilityAccount::where('property_id', $this->property->id)->where('arrangement', 'shared')->firstOrFail();
        $component->assertSet('managingSpacesAccountId', $account->id);

        $component->set('spaces_selected_house_ids', [$houseB->id, $houseC->id])
            ->call('saveSpaces')
            ->assertHasNoErrors();

        $this->assertSame(2, $account->spaces()->count());
        $this->assertTrue($account->spaces()->whereKey($houseB->id)->exists());
        $this->assertTrue($account->spaces()->whereKey($houseC->id)->exists());
        // The original house (not selected) must not be covered.
        $this->assertFalse($account->spaces()->whereKey($this->house->id)->exists());
    }

    public function test_pending_account_setup_can_be_completed_without_creating_a_duplicate(): void
    {
        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $this->house->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'pending_setup',
            'effective_from' => now()->toDateString(),
        ]);

        Livewire::actingAs($this->landlord)->test(Index::class)
            ->call('startEdit', $account->id)
            ->set('edit_account_or_meter_number', '00112233445')
            ->set('edit_provider', 'KPLC')
            ->call('saveEdit')
            ->assertHasNoErrors();

        $account->refresh();
        $this->assertSame('00112233445', $account->account_or_meter_number);
        $this->assertSame('active', $account->status);
        $this->assertSame(1, UtilityAccount::where('house_id', $this->house->id)->count());
    }

    public function test_manager_with_manage_accounts_can_create_but_not_supersede_or_manage_spaces(): void
    {
        $manager = $this->makeManager(['utilities.view', 'utilities.manage_accounts']);

        $component = Livewire::actingAs($manager)->test(Index::class)
            ->call('startCreate')
            ->set('new_property_id', $this->property->id)
            ->set('new_arrangement', 'landlord_managed')
            ->set('new_utility_type', 'electricity')
            ->call('createAccount')
            ->assertHasNoErrors();

        $account = UtilityAccount::where('property_id', $this->property->id)->where('arrangement', 'landlord_managed')->firstOrFail();

        $component->call('startSupersede', $account->id)->assertForbidden();
    }

    public function test_manager_cannot_change_shared_account_space_membership_even_with_manage_accounts(): void
    {
        $sharedAccount = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id,
            'utility_type' => 'water', 'arrangement' => 'shared', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);

        $manager = $this->makeManager(['utilities.view', 'utilities.manage_accounts']);

        Livewire::actingAs($manager)->test(Index::class)
            ->call('startManageSpaces', $sharedAccount->id)
            ->assertForbidden();
    }

    public function test_cross_landlord_access_is_denied(): void
    {
        $otherLandlord = User::factory()->create();
        $otherLandlord->syncRoles(['landlord']);
        $otherProperty = Property::create([
            'landlord_id' => $otherLandlord->id, 'name' => 'Other Landlord Property',
            'type' => 'apartment', 'address' => '2 Other Road', 'status' => 'active',
        ]);
        $otherBlock = Block::create(['property_id' => $otherProperty->id, 'name' => 'Block A']);
        $otherAccount = UtilityAccount::create([
            'property_id' => $otherProperty->id, 'block_id' => $otherBlock->id,
            'utility_type' => 'water', 'arrangement' => 'shared', 'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);

        // This landlord trying to reach the OTHER landlord's account by id.
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        Livewire::actingAs($this->landlord)->test(Index::class)
            ->call('startEdit', $otherAccount->id);
    }

    public function test_manager_without_an_assigned_property_sees_no_accounts_and_cannot_act_on_them(): void
    {
        $manager = $this->makeManager(['utilities.view', 'utilities.manage_accounts'], allProperties: false);

        $account = UtilityAccount::create([
            'property_id' => $this->property->id, 'block_id' => $this->block->id, 'house_id' => $this->house->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'pending_setup',
            'effective_from' => now()->toDateString(),
        ]);

        $component = Livewire::actingAs($manager)->test(Index::class);
        $this->assertCount(0, $component->viewData('accounts'));

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        Livewire::actingAs($manager)->test(Index::class)
            ->call('startEdit', $account->id);
    }
}
