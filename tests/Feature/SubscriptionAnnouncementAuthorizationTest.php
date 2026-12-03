<?php

namespace Tests\Feature;

use App\Livewire\Admin\Announcements\Index as AdminAnnouncementsIndex;
use App\Livewire\Admin\Settings\Index as AdminSettingsIndex;
use App\Livewire\Admin\Subscriptions\Index as AdminSubscriptionsIndex;
use App\Models\LandlordSubscription;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Stage 3-9 item 8 — `announcements.manage`/`subscriptions.manage` were
 * declared (PermissionSeeder) but checked nowhere; route middleware only
 * ever required role:admin. Every real admin today has both via the
 * blanket role grant (by this app's own deliberate design — see
 * Admin\Permissions\Index's own "the Admin role always has full access and
 * can't be edited here"), so these tests prove the checks are REAL and
 * data-driven (revoking the permission from the role, which the admin UI
 * itself never offers to do, genuinely blocks the action) — not that any
 * real admin account is expected to lack it day to day.
 */
class SubscriptionAnnouncementAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function revoke(string $permission): void
    {
        Role::findByName('admin')->revokePermissionTo($permission);
    }

    public function test_an_admin_without_subscriptions_manage_cannot_grant_an_exemption(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $this->revoke('subscriptions.manage');

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startExemptionWizard', $landlord->id, 'grant')
            ->assertStatus(403);

        $this->assertFalse((bool) LandlordSubscription::where('user_id', $landlord->id)->first()?->is_exempt);
    }

    public function test_an_admin_with_subscriptions_manage_can_grant_an_exemption(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startExemptionWizard', $landlord->id, 'grant')
            ->set('exemptionReasonCategory', 'goodwill')
            ->set('exemptionReason', 'Goodwill gesture')
            ->set('exemptionType', 'indefinite')
            ->call('confirmExemption')
            ->assertHasNoErrors();

        $this->assertTrue(LandlordSubscription::where('user_id', $landlord->id)->first()->is_exempt);
    }

    public function test_an_admin_without_subscriptions_manage_cannot_change_enforcement_mode(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        Setting::set('subscription_mode', 'ENFORCED');
        $this->revoke('subscriptions.manage');

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startReturnToFreeAccessWizard')
            ->assertStatus(403);

        $this->assertEquals('ENFORCED', Setting::get('subscription_mode'));
    }

    public function test_an_admin_without_subscriptions_manage_cannot_save_a_plan(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $this->revoke('subscriptions.manage');

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->set('planName', 'Blocked Plan')
            ->set('planPrice', '500')
            ->call('savePlan')
            ->assertStatus(403);

        $this->assertDatabaseMissing('subscription_plans', ['name' => 'Blocked Plan']);
    }

    public function test_an_admin_without_subscriptions_manage_cannot_change_gateway_settings(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $this->revoke('subscriptions.manage');

        Livewire::actingAs($admin)->test(AdminSettingsIndex::class)
            ->set('tab', 'payments')
            ->set('mpesa_consumer_key', 'blocked-key')
            ->set('mpesa_shortcode', '174379')
            ->set('mpesa_callback_secret', str_repeat('a', 40))
            ->call('savePayments')
            ->assertStatus(403);

        $this->assertNotEquals('blocked-key', Setting::get('mpesa_consumer_key'));
    }

    public function test_an_admin_with_subscriptions_manage_can_change_gateway_settings(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(AdminSettingsIndex::class)
            ->set('tab', 'payments')
            ->set('mpesa_consumer_key', 'allowed-key')
            ->set('mpesa_shortcode', '174379')
            ->set('mpesa_callback_secret', str_repeat('a', 40))
            ->call('savePayments')
            ->assertHasNoErrors();

        $this->assertEquals('allowed-key', Setting::get('mpesa_consumer_key'));
    }

    public function test_an_admin_without_announcements_manage_cannot_publish(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $this->revoke('announcements.manage');

        Livewire::actingAs($admin)->test(AdminAnnouncementsIndex::class)
            ->set('title', 'Blocked Announcement')
            ->set('body', 'This should never save.')
            ->call('saveDraft')
            ->assertStatus(403);

        $this->assertDatabaseMissing('announcements', ['title' => 'Blocked Announcement']);
    }

    public function test_an_admin_with_announcements_manage_can_publish(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(AdminAnnouncementsIndex::class)
            ->set('title', 'Allowed Announcement')
            ->set('body', 'This should save.')
            ->call('saveDraft')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('announcements', ['title' => 'Allowed Announcement']);
    }

    public function test_a_non_admin_cannot_reach_subscription_management_actions_at_all(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $this->assertFalse($landlord->hasPermissionTo('subscriptions.manage'));
    }
}
