<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('landlord');

        $response = $this->actingAs($user)->get('/profile');

        $response
            ->assertOk()
            ->assertSeeVolt('profile.update-profile-information-form')
            ->assertSeeVolt('profile.update-password-form')
            ->assertDontSeeVolt('profile.delete-user-form');
    }

    public function test_profile_page_renders_on_the_tenant_sidebar_layout_for_a_tenant(): void
    {
        $this->seed();
        $tenant = User::role('tenant')->first();

        if (! $tenant) {
            $this->markTestSkipped('No seeded tenant with a portal login.');
        }

        $this->actingAs($tenant)->get('/profile')
            ->assertOk()
            ->assertSeeVolt('profile.update-profile-information-form');
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $component = Volt::test('profile.update-profile-information-form')
            ->set('name', 'Test User')
            ->set('email', 'test@example.com')
            ->call('updateProfileInformation');

        $component
            ->assertHasNoErrors()
            ->assertNoRedirect();

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $component = Volt::test('profile.update-profile-information-form')
            ->set('name', 'Test User')
            ->set('email', $user->email)
            ->call('updateProfileInformation');

        $component
            ->assertHasNoErrors()
            ->assertNoRedirect();

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    // --- F1: generic Breeze account self-deletion, closed ------------------------------
    //
    // The destructive path used to be reachable by every role through the
    // shared /profile page (App\Livewire\Profile\Index) with no business-
    // relationship checks at all — a landlord with properties, or any other
    // role, could permanently delete their own User with nothing but their
    // own password, cascading through everything FK-chained beneath it. The
    // Volt component that held both the UI and the deleteUser() method
    // (resources/views/livewire/profile/delete-user-form.blade.php) has been
    // removed entirely, not just unlinked from the page.

    public function test_the_generic_account_deletion_form_is_not_shown_to_any_role_on_the_shared_profile_page(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();

        // A bare role-assigned factory user stands in fine for tenant/admin,
        // but the sidebar this page shares with every other authenticated
        // view resolves a manager's landlordId() via their real Manager
        // relationship (see sidebar.blade.php) — a manager with no such row
        // is not a state the app ever actually puts someone in, so this
        // builds a real one rather than tripping an unrelated null-safety
        // gap that has nothing to do with F1.
        $manager = \App\Models\Manager::create([
            'landlord_id' => $landlord->id,
            'name' => 'Profile Test Manager',
            'phone' => '0712000111',
            'email' => 'profile-test-manager@example.test',
            'all_properties' => true,
            'status' => 'active',
            'token' => \App\Models\Manager::generateToken(),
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
        $manager->update(['user_id' => $managerUser->id]);

        $tenant = User::factory()->create();
        $tenant->assignRole('tenant');

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        foreach ([$landlord, $managerUser->fresh(), $tenant, $admin] as $user) {
            // Pre-deployment hardening (SA-10) added AuthenticateSession
            // globally — it stores the previous request's user's password
            // hash in the session, so switching actingAs() to a *different*
            // user via a real get() within the same test session (as this
            // loop deliberately does, purely for this test's own
            // convenience) would otherwise trip its mismatch-logout. No
            // real browser session ever authenticates as more than one
            // user at a time, so this is a test-construction artifact, not
            // a production concern — flushing between iterations restores
            // the original per-user isolation this test actually means to
            // check.
            session()->flush();

            $this->actingAs($user)->get('/profile')
                ->assertOk()
                ->assertDontSeeVolt('profile.delete-user-form')
                ->assertDontSee('Delete Account');

            $this->assertDatabaseHas('users', ['id' => $user->id]);
        }
    }

    public function test_the_generic_account_deletion_backend_action_no_longer_exists(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        // Not merely hidden from the page — the component (and the
        // deleteUser() method that lived inside it) is gone, so there is
        // nothing left to mount or call it on.
        $this->expectException(\Throwable::class);

        Volt::test('profile.delete-user-form');
    }

    // --- Forced password change (EnsurePasswordHasBeenChanged) --------------------------

    public function test_a_user_who_must_change_their_password_is_redirected_away_from_other_pages(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);

        $user = User::factory()->create(['must_change_password' => true]);
        $user->assignRole('landlord');

        $this->actingAs($user)->get(route('landlord.dashboard'))
            ->assertRedirect(route('profile'));
    }

    public function test_a_user_who_must_change_their_password_can_still_reach_the_profile_page(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);

        $user = User::factory()->create(['must_change_password' => true]);
        $user->assignRole('landlord');

        $this->actingAs($user)->get('/profile')
            ->assertOk()
            ->assertSee('temporary, shared password');
    }

    public function test_a_user_who_does_not_need_to_change_their_password_sees_no_warning_and_is_never_redirected(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);

        $user = User::factory()->create(['must_change_password' => false]);
        $user->assignRole('landlord');

        $this->actingAs($user)->get(route('landlord.dashboard'))->assertOk();

        $this->actingAs($user)->get('/profile')
            ->assertOk()
            ->assertDontSee('temporary, shared password');
    }

    public function test_updating_the_password_clears_the_forced_change_flag_and_unblocks_other_pages(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);

        $user = User::factory()->create(['must_change_password' => true]);
        $user->assignRole('landlord');

        $this->actingAs($user);

        Volt::test('profile.update-password-form')
            ->set('current_password', 'password')
            ->set('password', 'a-real-new-password1')
            ->set('password_confirmation', 'a-real-new-password1')
            ->call('updatePassword')
            ->assertHasNoErrors();

        $this->assertFalse($user->refresh()->must_change_password);

        $this->actingAs($user)->get(route('landlord.dashboard'))->assertOk();
    }
}
