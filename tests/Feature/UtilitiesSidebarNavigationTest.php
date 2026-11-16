<?php

namespace Tests\Feature;

use App\Models\Manager;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression test for the missing landlord-facing Utilities nav entry.
 * Root cause: resources/views/layouts/partials/sidebar.blade.php branches
 * into three entirely separate markup blocks (@if $isAdmin / @elseif
 * $isManager / @else landlord) — the original Utilities Phase 2 change
 * only added the link inside the manager branch, so it rendered correctly
 * for managers but never existed at all for a landlord, regardless of any
 * permission. These tests assert the actual rendered HTML, not just that
 * the route exists or that a Policy allows it — a link that exists in the
 * Blade source but never renders for the role in question is exactly the
 * bug that was missed before.
 */
class UtilitiesSidebarNavigationTest extends TestCase
{
    use RefreshDatabase;

    private function makeManager(array $permissions = []): User
    {
        $landlord = User::role('landlord')->firstOrFail();

        $manager = Manager::create([
            'landlord_id' => $landlord->id,
            'name' => 'Sidebar Test Manager',
            'phone' => '0700000778',
            'email' => 'sidebar-test-manager@test.test',
            'all_properties' => true,
            'permissions' => $permissions,
            'status' => 'active',
            'token' => Manager::generateToken(),
            'expires_at' => now()->addDays(7),
            'invited_at' => now(),
            'activated_at' => now(),
        ]);

        $managerUser = User::create([
            'name' => $manager->name,
            'email' => $manager->email,
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
        $managerUser->assignRole('manager');
        if ($permissions) {
            $managerUser->syncPermissions($permissions);
        }
        $manager->update(['user_id' => $managerUser->id]);

        return $managerUser;
    }

    public function test_a_landlord_sees_the_utilities_link_between_rent_and_finance_and_maintenance(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $html = $this->actingAs($landlord)->get(route('landlord.dashboard'))
            ->assertOk()
            ->assertSee('Rent &amp; Finance', false)
            ->assertSee('Utilities Overview')
            ->assertSee('Maintenance')
            ->getContent();

        $rentPos = strpos($html, 'Rent &amp; Finance');
        $utilitiesPos = strpos($html, 'Utilities Overview');
        $maintenancePos = strpos($html, '>Maintenance<');

        $this->assertNotFalse($rentPos);
        $this->assertNotFalse($utilitiesPos);
        $this->assertNotFalse($maintenancePos);
        $this->assertTrue($rentPos < $utilitiesPos, 'Utilities must come after Rent & Finance');
        $this->assertTrue($utilitiesPos < $maintenancePos, 'Utilities must come before Maintenance');
    }

    public function test_a_landlord_never_needs_a_manager_permission_to_see_utilities(): void
    {
        $this->seed();

        // No Spatie permission grant of any kind on the landlord — the
        // link must appear regardless, since hasManagerPermission() is a
        // manager-only restriction and the landlord branch doesn't gate on
        // it at all.
        $landlord = User::role('landlord')->firstOrFail();
        $this->assertFalse($landlord->hasRole('manager'));

        $this->actingAs($landlord)->get(route('landlord.dashboard'))
            ->assertOk()
            ->assertSee('Utilities Overview');
    }

    public function test_a_manager_with_utilities_view_sees_the_link(): void
    {
        $this->seed();
        $manager = $this->makeManager(['utilities.view']);

        $this->actingAs($manager)->get(route('manager.dashboard'))
            ->assertOk()
            ->assertSee('Utilities');
    }

    public function test_a_manager_without_utilities_view_does_not_see_the_link(): void
    {
        $this->seed();
        $manager = $this->makeManager(['tenants.view']);

        $this->actingAs($manager)->get(route('manager.dashboard'))
            ->assertOk()
            ->assertDontSee('Utilities');
    }

    public function test_an_unauthorised_manager_is_denied_direct_access_to_the_utilities_route(): void
    {
        $this->seed();
        $manager = $this->makeManager(['tenants.view']);

        $this->actingAs($manager)->get(route('manage.utilities.index'))->assertForbidden();
    }

    public function test_clicking_the_landlord_link_opens_the_correct_page(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $this->actingAs($landlord)->get(route('manage.utilities.index'))
            ->assertOk()
            ->assertSee('Utilities');
    }
}
