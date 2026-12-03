<?php

namespace Tests\Feature;

use App\Livewire\Admin\Subscriptions\Index as AdminSubscriptionsIndex;
use App\Livewire\Landlord\Subscription\Index as LandlordSubscriptionIndex;
use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Models\LandlordSubscription;
use App\Models\PlanTier;
use App\Models\Setting;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\AnnouncementService;
use App\Services\FeatureEntitlementService;
use App\Services\SubscriptionPaymentService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Covers two combined fixes:
 *  1. The invalid-state bug: NOTICE_PERIOD could previously be set with no
 *     published official notice backing it (a bare mode selector called
 *     SubscriptionService::setMode() directly). Fixed at the service layer
 *     (the single source of truth), not just the admin UI.
 *  2. The landlord-facing Subscription page showing raw, misleading DB
 *     state (e.g. "Inactive") instead of effective entitlement, now driven
 *     entirely by SubscriptionService::effectiveStatusFor().
 *
 * Time-travel for the three-calendar-month wait uses this codebase's own
 * existing convention — Laravel's built-in $this->travel()/travelTo()
 * (already used elsewhere in this suite, e.g.
 * SubscriptionManagementTest::test_revising_a_published_notice_resets_the_three_month_floor)
 * — not a new mechanism. See this file's own final test for the exact
 * manual local-testing tinker commands this mirrors.
 */
class SubscriptionNoticeWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /** Configures the centralized platform gateway (Stage 1-2 item 1) — subscriptions no longer have their own Paybill config, see SubscriptionPaymentService's docblock. */
    private function configurePlatformGateway(): void
    {
        Setting::set('mpesa_consumer_key', 'test-consumer-key');
        Setting::setEncrypted('mpesa_consumer_secret', 'test-consumer-secret');
        Setting::set('mpesa_shortcode', '123456');
        Setting::set('mpesa_shortcode_type', 'paybill');
        Setting::setEncrypted('mpesa_passkey', 'test-passkey');
    }

    private function configurePlanAndPaybill(): SubscriptionPlan
    {
        $this->configurePlatformGateway();

        // A real seeded, tiered SKU (Basic — Monthly, KSh 1,000 — same
        // price this file's assertions have always expected) rather than
        // an ad-hoc untiered plan: the redesigned landlord page groups
        // plans by PlanTier, so an untiered plan would never appear in it
        // at all. $this->seed() (called by every test using this helper)
        // already seeds the full default catalogue via PlanTierSeeder.
        $tier = PlanTier::where('key', 'basic')->firstOrFail();

        return SubscriptionPlan::where('plan_tier_id', $tier->id)->where('billing_period', 'monthly')->firstOrFail();
    }

    // --- Root cause: the invalid state can never be created again --------------

    public function test_notice_period_cannot_be_set_directly_without_a_published_notice(): void
    {
        $this->seed();

        $this->expectException(InvalidArgumentException::class);
        app(SubscriptionService::class)->setMode(SubscriptionService::MODE_NOTICE_PERIOD);
    }

    public function test_enforced_cannot_be_set_directly_bypassing_the_notice_requirement(): void
    {
        $this->seed();

        $this->expectException(InvalidArgumentException::class);
        app(SubscriptionService::class)->setMode(SubscriptionService::MODE_ENFORCED);
    }

    public function test_enforced_cannot_activate_before_the_three_month_floor_even_with_a_real_notice(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $this->configurePlanAndPaybill();

        $announcement = app(AnnouncementService::class)->createDraft([
            'title' => 'Notice', 'body' => 'Body', 'type' => 'pricing', 'target_type' => 'all',
            'channels' => ['in_app', 'email'], 'starts_notice_period' => true, 'notice_period_months' => 3,
        ], $admin);
        app(AnnouncementService::class)->publish($announcement, $admin);

        // Only 1 day after publish — far short of three calendar months.
        $this->travel(1)->day();

        $this->expectException(InvalidArgumentException::class);
        app(SubscriptionService::class)->setMode(SubscriptionService::MODE_ENFORCED);
    }

    public function test_the_live_invalid_state_is_detected_and_recoverable_without_fabricating_anything(): void
    {
        $this->seed();
        // Simulate the exact bug: mode forced to NOTICE_PERIOD at the
        // Setting layer directly, bypassing setMode() entirely — this is
        // deliberately how the OLD code's bare mode selector behaved, and
        // is the only way to reproduce the now-closed bug for this test.
        Setting::set('subscription_mode', SubscriptionService::MODE_NOTICE_PERIOD);

        $subscriptions = app(SubscriptionService::class);
        $this->assertTrue($subscriptions->isInInvalidNoticeState());

        $subscriptions->recoverToFreeAccess();

        $this->assertFalse($subscriptions->isInInvalidNoticeState());
        $this->assertEquals('FREE_ACCESS', $subscriptions->mode());
        $this->assertNull($subscriptions->noticeAnnouncementId());
        $this->assertNull($subscriptions->noticePublishedAt());
    }

    // --- The transition wizard --------------------------------------------------

    public function test_the_wizard_cannot_open_without_the_required_configuration(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startNoticeWizard')
            ->assertSet('showNoticeWizard', false);

        $this->assertEquals('FREE_ACCESS', app(SubscriptionService::class)->mode());
    }

    public function test_cancelling_the_wizard_leaves_the_platform_in_free_access(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $this->configurePlanAndPaybill();

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startNoticeWizard')
            ->assertSet('showNoticeWizard', true)
            ->call('cancelNoticeWizard')
            ->assertSet('showNoticeWizard', false);

        $this->assertEquals('FREE_ACCESS', app(SubscriptionService::class)->mode());
        $this->assertEquals(0, Announcement::count());
    }

    public function test_completing_the_wizard_publishes_the_official_notice_and_enters_notice_period(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $this->configurePlanAndPaybill();
        $landlordCount = User::role('landlord')->count();

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startNoticeWizard')
            ->set('wizardTitle', 'Subscriptions are coming')
            ->set('wizardBody', 'Full details here.')
            ->call('wizardNext')
            ->set('wizardEnforcementDate', now()->addMonths(3)->toDateString())
            ->call('wizardNext')
            ->call('confirmPublishNotice')
            ->assertSet('showNoticeWizard', false);

        $subscriptions = app(SubscriptionService::class);
        $this->assertEquals('NOTICE_PERIOD', $subscriptions->mode());
        $this->assertTrue($subscriptions->hasPublishedOfficialNotice());

        $announcement = $subscriptions->noticeAnnouncement();
        $this->assertEquals('published', $announcement->status);
        $this->assertEquals(['in_app', 'email'], $announcement->channels);
        $this->assertEquals($landlordCount, AnnouncementRecipient::where('announcement_id', $announcement->id)->count());
        // Still visible in the Communication Centre's own history.
        $this->assertDatabaseHas('announcements', ['id' => $announcement->id, 'status' => 'published']);
    }

    public function test_repeated_wizard_submission_never_creates_a_duplicate_announcement(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $this->configurePlanAndPaybill();

        $component = Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->set('wizardTitle', 'Subscriptions are coming')
            ->set('wizardBody', 'Full details here.')
            ->set('wizardEnforcementDate', now()->addMonths(3)->toDateString())
            ->call('confirmPublishNotice');

        // A second attempt against the same (now-closed) component state —
        // mode is no longer FREE_ACCESS, so the guard inside
        // confirmPublishNotice() refuses rather than publishing again.
        $component->call('confirmPublishNotice');

        $this->assertEquals(1, Announcement::where('starts_notice_period', true)->count());
    }

    public function test_the_wizard_reuses_communication_centre_infrastructure_not_a_parallel_system(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $this->configurePlanAndPaybill();

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->set('wizardTitle', 'Subscriptions are coming')
            ->set('wizardBody', 'Full details here.')
            ->set('wizardEnforcementDate', now()->addMonths(3)->toDateString())
            ->call('confirmPublishNotice');

        $announcement = app(SubscriptionService::class)->noticeAnnouncement();

        // Reachable and fully visible through the ordinary Communication Centre screens.
        Livewire::actingAs($admin)->test(\App\Livewire\Admin\Announcements\Index::class)
            ->set('tab', 'published')
            ->assertSee($announcement->title);

        Livewire::actingAs($admin)->test(\App\Livewire\Admin\Announcements\Show::class, ['announcement' => $announcement])
            ->assertOk();
    }

    // --- Full lifecycle with time travel ----------------------------------------

    public function test_full_lifecycle_free_access_to_enforced_with_three_month_time_travel(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $this->configurePlanAndPaybill();
        // Not Basic — the seeded landlord's portfolio (28 units) exceeds
        // Basic's 25-unit cap, which would now correctly hold the renewal's
        // activation (capacity_exceeded) instead of activating it. Growth's
        // capacity comfortably covers the seeded fixture.
        $growthTier = PlanTier::where('key', 'growth')->firstOrFail();
        $plan = SubscriptionPlan::where('plan_tier_id', $growthTier->id)->where('billing_period', 'monthly')->firstOrFail();
        app(FeatureEntitlementService::class)->setActiveRestrictions(['properties.add']);

        $subscriptions = app(SubscriptionService::class);
        $this->assertEquals('FREE_ACCESS', $subscriptions->mode());

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->set('wizardTitle', 'Subscriptions are coming')
            ->set('wizardBody', 'Full details here.')
            ->set('wizardEnforcementDate', now()->addMonths(3)->toDateString())
            ->call('confirmPublishNotice');

        $this->assertEquals('NOTICE_PERIOD', $subscriptions->mode());

        // Premature — not even close to three months yet.
        $this->assertFalse($subscriptions->activateScheduledEnforcement());
        $this->assertEquals('NOTICE_PERIOD', $subscriptions->mode());

        $this->travel(3)->months();

        $this->assertTrue($subscriptions->activateScheduledEnforcement());
        $this->assertEquals('ENFORCED', $subscriptions->mode());
        $this->assertTrue(app(FeatureEntitlementService::class)->isRestricted('properties.add', $landlord->id));

        // Renewal restores access — the same plan this test configured
        // above, not SubscriptionPlan::first() (ambiguous now that $this->
        // seed() also seeds the full default tier/plan catalogue; it
        // happened to coincide with the Free SKU, whose capacity the
        // landlord's existing seeded portfolio doesn't fit).
        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($request, 'QFT1LIFECYCLE', $landlord);
        app(SubscriptionPaymentService::class)->verify($request, $admin);
        $this->assertFalse(app(FeatureEntitlementService::class)->isRestricted('properties.add', $landlord->id));

        // Back to FREE_ACCESS lifts everything immediately.
        app(SubscriptionService::class)->setMode(SubscriptionService::MODE_FREE_ACCESS);
        $this->assertFalse(app(FeatureEntitlementService::class)->isRestricted('properties.add', $landlord->id));
    }

    public function test_cancel_notice_transition_reverts_to_free_access_but_keeps_the_announcement_published(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $this->configurePlanAndPaybill();

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->set('wizardTitle', 'Subscriptions are coming')
            ->set('wizardBody', 'Full details here.')
            ->set('wizardEnforcementDate', now()->addMonths(3)->toDateString())
            ->call('confirmPublishNotice');

        $announcementId = app(SubscriptionService::class)->noticeAnnouncementId();

        app(SubscriptionService::class)->cancelNoticePeriodTransition();

        $this->assertEquals('FREE_ACCESS', app(SubscriptionService::class)->mode());
        $this->assertDatabaseHas('announcements', ['id' => $announcementId, 'status' => 'published']);
    }

    public function test_disabling_enforcement_is_always_immediate(): void
    {
        $this->seed();
        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);

        app(SubscriptionService::class)->setMode(SubscriptionService::MODE_FREE_ACCESS);

        $this->assertEquals('FREE_ACCESS', app(SubscriptionService::class)->mode());
    }

    // --- Landlord page: effective status, not raw record status ----------------

    public function test_free_access_shows_no_misleading_inactive_warning(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->assertSee('Free access')
            ->assertDontSee('Inactive')
            ->assertDontSee('Subscription expired')
            ->assertDontSee('Subscription required');
    }

    public function test_notice_period_shows_the_real_published_notice_and_enforcement_date(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $this->configurePlanAndPaybill();

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->set('wizardTitle', 'Subscriptions are coming soon')
            ->set('wizardBody', 'Full details here.')
            ->set('wizardEnforcementDate', now()->addMonths(3)->toDateString())
            ->call('confirmPublishNotice');

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->assertSee('notice period')
            ->assertSee('Subscriptions are coming soon')
            ->set('activeTab', 'plans')
            ->assertSee('Monthly');
    }

    public function test_notice_period_never_shows_a_notice_when_none_was_published(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->assertDontSee('notice period');
    }

    public function test_enforced_mode_distinguishes_required_from_expired(): void
    {
        $this->seed();
        $landlordNeverSubscribed = User::role('landlord')->firstOrFail();
        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);
        app(FeatureEntitlementService::class)->setActiveRestrictions(['properties.add']);

        Livewire::actingAs($landlordNeverSubscribed)->test(LandlordSubscriptionIndex::class)
            ->assertSee('Subscription required');

        LandlordSubscription::create(['user_id' => $landlordNeverSubscribed->id, 'status' => 'expired']);

        Livewire::actingAs($landlordNeverSubscribed)->test(LandlordSubscriptionIndex::class)
            ->assertSee('Subscription expired');
    }

    public function test_an_active_subscription_shows_correct_billing_details(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = $this->configurePlanAndPaybill();
        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);

        LandlordSubscription::create([
            'user_id' => $landlord->id, 'status' => 'active', 'subscription_plan_id' => $plan->id,
            'current_period_start' => now()->subDays(10), 'current_period_end' => now()->addDays(20),
        ]);

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->assertSee('Active')
            ->assertSee('Monthly')
            ->assertSee('KSh 1,000.00')
            ->assertDontSee('Subscription expired');
    }

    public function test_an_exempt_landlord_is_never_prompted_to_pay(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);
        app(SubscriptionService::class)->grantExemption($landlord->id, 'VIP', $admin);

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->assertSee('Complimentary')
            ->assertDontSee('Subscription expired')
            ->assertDontSee('Subscription required');
    }

    public function test_a_pending_payment_is_never_shown_as_verified_or_active(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = $this->configurePlanAndPaybill();
        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);

        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($request, 'QFT1PENDING', $landlord);

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->assertSee('awaiting verification')
            ->assertDontSee('Active');

        $this->assertEquals('inactive', LandlordSubscription::where('user_id', $landlord->id)->first()?->status ?? 'inactive');
    }

    public function test_historical_subscription_records_remain_accessible_in_free_access(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        $plan = $this->configurePlanAndPaybill();

        // A historical payment from when enforcement used to apply, before returning to FREE_ACCESS.
        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);
        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($request, 'QFT1HISTORY', $landlord);
        app(SubscriptionPaymentService::class)->verify($request, $admin);

        app(SubscriptionService::class)->setMode(SubscriptionService::MODE_FREE_ACCESS);

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->assertSee('Free access')
            ->set('activeTab', 'billing')
            ->assertSee('QFT1HISTORY');
        $this->assertDatabaseHas('subscription_payments', ['id' => $request->id, 'status' => 'verified']);
    }

    public function test_no_plans_or_prices_are_fabricated_when_none_are_configured(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);
        app(FeatureEntitlementService::class)->setActiveRestrictions(['properties.add']);

        // The subscription rewrite seeds real default tiers/plans by
        // design (spec: "all standard plans must be seeded as editable
        // database records") — $this->seed() no longer leaves
        // SubscriptionPlan empty by itself. Force the "none configured"
        // edge case explicitly, rather than relying on it as a baseline,
        // to keep exercising the defensive empty-state code path this
        // test is actually about.
        SubscriptionPlan::query()->delete();

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)->assertOk();
        $this->assertEquals(0, SubscriptionPlan::count());
    }

    // --- Admin overview: record vs effective status -----------------------------

    public function test_admin_overview_distinguishes_record_status_from_effective_access(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        // Raw record says 'expired' (left over from a prior ENFORCED period)...
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);
        // ...but the platform is back in FREE_ACCESS, so effective access must read as open, not restricted.
        $this->assertEquals('FREE_ACCESS', app(SubscriptionService::class)->mode());

        $status = app(SubscriptionService::class)->effectiveStatusFor($landlord->id);

        $this->assertEquals('expired', $status['record_status']);
        $this->assertEquals('Free access', $status['effective_label']);
        $this->assertFalse($status['restrictions_apply']);

        Livewire::actingAs(User::role('admin')->firstOrFail())->test(AdminSubscriptionsIndex::class)
            ->assertSee('Expired')
            ->assertSee('Free access');
    }
}
