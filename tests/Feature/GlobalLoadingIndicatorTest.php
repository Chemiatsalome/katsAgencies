<?php

namespace Tests\Feature;

use App\Models\Manager;
use App\Models\Tenancy;
use App\Models\User;
use App\Services\PaymentGatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Covers what's practical to verify server-side for the application-wide
 * loading indicator (resources/js/global-loading.js): that its markup is
 * present on every role's page shell, and that the consequential actions
 * this task added submission-guard attributes to actually render them.
 *
 * What this cannot verify (needs a real browser, not a request/response
 * cycle): the show-delay timing, the indeterminate sweep animation, the
 * concurrency counter across overlapping requests, and the watchdog
 * timeout. Those were verified by reading resources/js/global-loading.js
 * itself and the Livewire v3 source it hooks into (vendor/livewire/livewire
 * /dist/livewire.js) — see the Task 2 report for details.
 */
class GlobalLoadingIndicatorTest extends TestCase
{
    use RefreshDatabase;

    private function makeManagerUser(User $landlord): User
    {
        $manager = Manager::create([
            'landlord_id' => $landlord->id,
            'name' => 'Loading Indicator Manager',
            'phone' => '0700000099',
            'email' => 'loading-indicator-manager@test.test',
            'all_properties' => true,
            'permissions' => ['tenants.view'],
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
        $managerUser->syncRoles(['manager']);
        $manager->update(['user_id' => $managerUser->id]);

        return $managerUser;
    }

    private function makeTenantUser(): User
    {
        $tenancy = Tenancy::active()->firstOrFail();
        $tenant = $tenancy->tenant;

        $user = User::factory()->create();
        $user->syncRoles(['tenant']);
        $tenant->update(['user_id' => $user->id]);

        return $user;
    }

    private function assertHasIndicatorMarkup(string $html): void
    {
        $this->assertStringContainsString('id="global-loading-bar"', $html);
        $this->assertStringContainsString('id="global-loading-status"', $html);
        $this->assertStringContainsString('aria-live="polite"', $html);
        // Must never be able to block a click — it has no hit area at all.
        $this->assertMatchesRegularExpression(
            '/id="global-loading-indicator"[^>]*pointer-events-none|pointer-events-none[^>]*id="global-loading-indicator"/',
            $html
        );
    }

    public function test_the_indicator_markup_is_present_on_every_roles_page_shell(): void
    {
        $this->seed();

        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $manager = $this->makeManagerUser($landlord);
        $tenant = $this->makeTenantUser();

        // Pre-deployment hardening (SA-10) added AuthenticateSession
        // globally — see ProfileTest's identical fix for why switching
        // actingAs() to a *different* user via a real get() within one
        // shared test session needs a flush first.
        $this->assertHasIndicatorMarkup($this->get('/')->assertOk()->getContent());
        $this->assertHasIndicatorMarkup($this->get(route('login'))->assertOk()->getContent());
        $this->assertHasIndicatorMarkup($this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->getContent());
        session()->flush();
        $this->assertHasIndicatorMarkup($this->actingAs($landlord)->get(route('landlord.dashboard'))->assertOk()->getContent());
        session()->flush();
        $this->assertHasIndicatorMarkup($this->actingAs($manager)->get(route('manager.dashboard'))->assertOk()->getContent());
        session()->flush();
        $this->assertHasIndicatorMarkup($this->actingAs($tenant)->get(route('tenant.dashboard'))->assertOk()->getContent());
    }

    public function test_payments_already_had_submission_guards_and_still_do(): void
    {
        $this->seed();

        $tenant = $this->makeTenantUser();

        $html = $this->actingAs($tenant)->get(route('tenant.pay'))->assertOk()->getContent();
        $this->assertStringContainsString('wire:target="pay"', $html);

        // The offline-payment form only appears after "Already paid another
        // way" is clicked — Livewire::test() drives that interaction
        // directly rather than needing a second real HTTP round trip.
        $offlineFormHtml = Livewire::actingAs($tenant)
            ->test(\App\Livewire\Tenant\PayRent::class)
            ->call('openOfflineForm')
            ->html();
        $this->assertStringContainsString('wire:target="submitOfflinePayment"', $offlineFormHtml);
    }

    public function test_new_consequential_actions_carry_submission_guard_attributes(): void
    {
        $this->seed();

        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $tenant = $this->makeTenantUser();

        // Pre-deployment hardening (SA-10) added AuthenticateSession
        // globally — see ProfileTest's identical fix for why switching
        // actingAs() to a *different* user via a real get() within one
        // shared test session needs a flush first.

        // Tenant: closing the portal account, and filing a maintenance request.
        $tenantProfileHtml = $this->actingAs($tenant)->get(route('tenant.profile'))->assertOk()->getContent();
        $this->assertStringContainsString('wire:click="closeAccount"', $tenantProfileHtml);
        $this->assertStringContainsString('wire:loading.attr="disabled"', $tenantProfileHtml);
        $this->assertStringContainsString('wire:target="closeAccount"', $tenantProfileHtml);

        $maintenanceCreateHtml = $this->actingAs($tenant)->get(route('tenant.maintenance.create'))->assertOk()->getContent();
        $this->assertStringContainsString('wire:target="submit"', $maintenanceCreateHtml);

        session()->flush();

        // Landlord: closing the landlord account, and confirming/disputing an offline payout.
        $settingsHtml = $this->actingAs($landlord)->get(route('manage.settings.index', ['tab' => 'account']))->assertOk()->getContent();
        $this->assertStringContainsString('wire:click="closeAccount"', $settingsHtml);
        $this->assertStringContainsString('wire:target="closeAccount"', $settingsHtml);

        // Admin: approving a pending landlord application, resetting a user's password.
        $applicant = User::create([
            'name' => 'Pending Applicant',
            'email' => 'pending-applicant@test.test',
            'password' => bcrypt('password'),
            'status' => 'inactive',
            'email_verified_at' => now(),
        ]);
        $applicant->syncRoles(['landlord']);

        session()->flush();

        $applicationsHtml = $this->actingAs($admin)->get(route('admin.landlords.applications'))->assertOk()->getContent();
        $this->assertStringContainsString("wire:click=\"approve({$applicant->id})\"", $applicationsHtml);
        $this->assertStringContainsString("wire:target=\"approve({$applicant->id})\"", $applicationsHtml);

        $usersHtml = $this->actingAs($admin)->get(route('admin.users.index'))->assertOk()->getContent();
        $this->assertStringContainsString("wire:target=\"resetPassword({$landlord->id})\"", $usersHtml);
    }
}
