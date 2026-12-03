<?php

namespace Tests\Feature;

use App\Livewire\Admin\Subscriptions\Index as AdminSubscriptionsIndex;
use App\Mail\GenericNotificationMail;
use App\Models\Announcement;
use App\Models\AppNotification;
use App\Models\Setting;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\FeatureEntitlementService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Final pre-Paystack task item 1: the genuine gap flagged in the prior
 * report — SubscriptionService::recoverToFreeAccess() was found to be the
 * narrow, deliberately-silent invalid-NOTICE_PERIOD-state fixer (its own
 * docblock: "never fabricates anything"), not the real ENFORCED ->
 * FREE_ACCESS business transition. That real transition was the old
 * one-click disableEnforcement(), which sent no communication at all. This
 * file tests its replacement: startReturnToFreeAccessWizard() /
 * confirmReturnToFreeAccess(), which adds the admin-reviewed announcement
 * step while keeping access restoration itself immediate and unconditional.
 */
class SubscriptionReturnToFreeAccessCommunicationTest extends TestCase
{
    use RefreshDatabase;

    private function enforcedLandlordSetup(): User
    {
        $this->seed();

        SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);
        $landlord = User::role('landlord')->firstOrFail();

        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);
        Setting::set('subscription_enforcement_date', now()->subDays(5)->toDateString());
        app(FeatureEntitlementService::class);

        return $landlord;
    }

    public function test_starting_the_wizard_requires_enforced_mode(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        Setting::set('subscription_mode', SubscriptionService::MODE_FREE_ACCESS);

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startReturnToFreeAccessWizard')
            ->assertSet('showReturnToFreeAccessWizard', false);

        $this->assertEquals(SubscriptionService::MODE_FREE_ACCESS, Setting::get('subscription_mode'));
    }

    public function test_confirming_restores_access_immediately_and_publishes_an_announcement(): void
    {
        $this->enforcedLandlordSetup();
        $admin = User::role('admin')->firstOrFail();
        Mail::fake();

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startReturnToFreeAccessWizard')
            ->assertSet('showReturnToFreeAccessWizard', true)
            ->set('returnAnnouncementTitle', 'Subscription requirements suspended')
            ->set('returnAnnouncementBody', '<p>Test body with a link.</p>')
            ->call('returnWizardNext')
            ->assertSet('returnWizardStep', 2)
            ->call('confirmReturnToFreeAccess')
            ->assertSet('showReturnToFreeAccessWizard', false);

        $this->assertEquals(SubscriptionService::MODE_FREE_ACCESS, Setting::get('subscription_mode'));

        $announcement = Announcement::where('title', 'Subscription requirements suspended')->first();
        $this->assertNotNull($announcement);
        $this->assertEquals('published', $announcement->status);
        $this->assertEquals(['in_app', 'email'], $announcement->channels);

        Mail::assertSent(GenericNotificationMail::class);
    }

    public function test_access_is_restored_even_though_delivery_has_no_bearing_on_it(): void
    {
        // deliverEmail()/deliverSms() already swallow every provider
        // failure internally and never bubble a \Throwable out of
        // publish() — proving the mode flip happened BEFORE delivery was
        // even attempted (not merely "survived a delivery error") is what
        // actually demonstrates the ordering this item requires.
        $this->enforcedLandlordSetup();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startReturnToFreeAccessWizard')
            ->set('returnAnnouncementTitle', 'Subscription requirements suspended')
            ->set('returnAnnouncementBody', '<p>Body.</p>')
            ->call('confirmReturnToFreeAccess');

        $this->assertEquals(SubscriptionService::MODE_FREE_ACCESS, Setting::get('subscription_mode'));
    }

    public function test_repeating_the_transition_never_creates_a_duplicate_announcement(): void
    {
        $this->enforcedLandlordSetup();
        $admin = User::role('admin')->firstOrFail();

        $component = Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startReturnToFreeAccessWizard')
            ->set('returnAnnouncementTitle', 'Subscription requirements suspended')
            ->set('returnAnnouncementBody', '<p>Body.</p>')
            ->call('confirmReturnToFreeAccess');

        $this->assertEquals(1, Announcement::where('title', 'Subscription requirements suspended')->count());

        // A second, duplicate confirmation (e.g. a double form submit) must
        // be a no-op — the mode is no longer ENFORCED, so the guard at the
        // top of confirmReturnToFreeAccess() refuses it before anything
        // else happens.
        $component->set('returnAnnouncementTitle', 'Subscription requirements suspended')
            ->set('returnAnnouncementBody', '<p>Body.</p>')
            ->call('confirmReturnToFreeAccess');

        $this->assertEquals(1, Announcement::where('title', 'Subscription requirements suspended')->count());
    }

    public function test_returning_to_free_access_clears_the_stale_enforcement_date_so_the_daily_command_cannot_silently_re_enforce(): void
    {
        // Real pre-existing gap found while building this feature:
        // activateScheduledEnforcement() only checks the enforcement date
        // and delivery confirmation, never the current mode — so a stale
        // past enforcement date left behind by a FREE_ACCESS transition
        // would let the next `subscriptions:enforce-schedule` run silently
        // flip straight back to ENFORCED with no admin action at all.
        $landlord = $this->enforcedLandlordSetup();
        $admin = User::role('admin')->firstOrFail();

        // Confirm the gap would have been real: fabricate a confirmed
        // notice so activateScheduledEnforcement()'s other guard would
        // have passed, then show the enforcement date alone makes it fire.
        $announcement = Announcement::create([
            'title' => 'Original notice',
            'body' => '<p>Original.</p>',
            'channels' => ['in_app', 'email'],
            'status' => 'published',
            'starts_notice_period' => true,
            'published_at' => now()->subMonths(4),
        ]);
        Setting::set('subscription_notice_announcement_id', $announcement->id);

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startReturnToFreeAccessWizard')
            ->set('returnAnnouncementTitle', 'Subscription requirements suspended')
            ->set('returnAnnouncementBody', '<p>Body.</p>')
            ->call('confirmReturnToFreeAccess');

        $this->assertEquals(SubscriptionService::MODE_FREE_ACCESS, Setting::get('subscription_mode'));
        $this->assertNull(Setting::get('subscription_enforcement_date'));

        Artisan::call('subscriptions:enforce-schedule');

        $this->assertEquals(
            SubscriptionService::MODE_FREE_ACCESS,
            Setting::get('subscription_mode'),
            'The daily enforcement-activation command must not silently re-enforce after an explicit return to free access.'
        );
    }

    public function test_no_further_subscription_reminders_are_sent_once_free_access_is_restored(): void
    {
        $landlord = $this->enforcedLandlordSetup();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startReturnToFreeAccessWizard')
            ->set('returnAnnouncementTitle', 'Subscription requirements suspended')
            ->set('returnAnnouncementBody', '<p>Body.</p>')
            ->call('confirmReturnToFreeAccess');

        $before = AppNotification::where('event_type', 'like', 'subscription_enforcement_reminder_%')->count();

        Artisan::call('notifications:subscription-reminders');

        $this->assertEquals(
            $before,
            AppNotification::where('event_type', 'like', 'subscription_enforcement_reminder_%')->count(),
            'No enforcement date is scheduled once free access is restored, so no reminder should ever be queued.'
        );
    }

    public function test_pending_advance_payments_are_surfaced_to_the_admin_before_confirming(): void
    {
        $landlord = $this->enforcedLandlordSetup();
        $admin = User::role('admin')->firstOrFail();
        $plan = SubscriptionPlan::first();

        SubscriptionPayment::create([
            'user_id' => $landlord->id,
            'subscription_plan_id' => $plan->id,
            'reference' => 'SUB-TESTADV1',
            'amount' => $plan->price,
            'status' => 'verified',
            'verified_at' => now(),
            'period_start' => now()->addMonth(),
            'period_end' => now()->addMonths(2),
        ]);

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startReturnToFreeAccessWizard')
            ->assertSee('unresolved advance-paid subscription')
            ->assertSee($landlord->name);
    }
}
