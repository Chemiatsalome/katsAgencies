<?php

namespace Tests\Feature;

use App\Models\LandlordSubscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\AnnouncementService;
use App\Services\FeatureEntitlementService;
use App\Services\SubscriptionPaymentService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Final subscription lifecycle verification, Section 2: a single
 * controlled, isolated-test-DB walk through the entire subscription
 * lifecycle using Laravel time-travel, so the real 3-month NOTICE_PERIOD
 * never has to be waited out on the real calendar. Never touches the
 * real published notice, enforcement date, system clock, or any real
 * landlord subscription record — everything here lives inside this
 * test's own RefreshDatabase transaction.
 *
 * Every individual stage below already has dedicated edge-case coverage
 * elsewhere in tests/Feature/SubscriptionManagementTest.php (mode
 * transitions, the 3-month floor, failed/confirmed delivery, grace/expiry
 * independently, exemptions, restriction gating, billing-history
 * preservation). What was genuinely missing — and what this test adds —
 * is a single sequential journey proving the stages compose correctly
 * against each other over time, in particular the one boundary no
 * existing test exercised back-to-back: the exact day before enforcement
 * (must stay NOTICE_PERIOD) immediately followed by the exact enforcement
 * date itself (must flip to ENFORCED on that same scheduled date, not a
 * day late or a day early).
 */
class SubscriptionControlledLifecycleSimulationTest extends TestCase
{
    use RefreshDatabase;

    private function publishNoticeAnnouncement(User $admin): \App\Models\Announcement
    {
        $announcement = app(AnnouncementService::class)->createDraft([
            'title' => 'Subscriptions are coming',
            'body' => 'From a future date, a subscription will be required.',
            'type' => 'pricing',
            'target_type' => 'all',
            'channels' => ['in_app', 'email'],
            'requires_acknowledgement' => false,
            'is_dashboard_banner' => true,
            'starts_notice_period' => true,
            'notice_period_months' => 3,
        ], $admin);

        return app(AnnouncementService::class)->publish($announcement, $admin);
    }

    public function test_the_full_subscription_lifecycle_walks_through_every_stage_in_correct_sequence(): void
    {
        $this->seed();
        $subscriptions = app(SubscriptionService::class);
        $entitlements = app(FeatureEntitlementService::class);
        $payments = app(SubscriptionPaymentService::class);
        $admin = User::role('admin')->firstOrFail();
        $entitlements->setActiveRestrictions(['properties.add']);

        // Stage 1: FREE_ACCESS — the platform's actual deployment default, untouched.
        $this->assertEquals(SubscriptionService::MODE_FREE_ACCESS, $subscriptions->mode());

        // Stage 2: NOTICE_PERIOD — publishing the official notice starts the clock.
        $this->publishNoticeAnnouncement($admin);
        $this->assertEquals(SubscriptionService::MODE_NOTICE_PERIOD, $subscriptions->mode());

        $floor = $subscriptions->earliestPossibleEnforcementDate();
        $subscriptions->scheduleEnforcement($floor);

        // Stage 3: the day before enforcement — must NOT activate yet.
        $this->travelTo($floor->copy()->subDay()->setTime(12, 0));
        $this->assertFalse($subscriptions->activateScheduledEnforcement());
        $this->assertEquals(SubscriptionService::MODE_NOTICE_PERIOD, $subscriptions->mode());

        // Stage 4: the exact enforcement boundary — must activate on this very date, not a day late.
        $this->travelTo($floor->copy()->setTime(0, 1));
        $this->assertTrue($subscriptions->activateScheduledEnforcement());
        $this->assertEquals(SubscriptionService::MODE_ENFORCED, $subscriptions->mode());

        // Stage 5: eligible Free-plan activation — a small-portfolio landlord self-activates Free.
        $freeLandlord = User::factory()->create();
        $freeLandlord->assignRole('landlord');
        $this->assertTrue($subscriptions->canActivateFreeTier($freeLandlord->id));
        $subscriptions->activateFreeTier($freeLandlord, $admin);
        $this->assertTrue(LandlordSubscription::where('user_id', $freeLandlord->id)->first()->hasCurrentEntitlement());
        $this->assertFalse($entitlements->isRestricted('properties.add', $freeLandlord->id));

        // Stage 6: active paid coverage — a second, independent landlord purchases a real plan.
        $paidLandlord = User::factory()->create();
        $paidLandlord->assignRole('landlord');
        $plan = SubscriptionPlan::create(['name' => 'Standard Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);

        $request = $payments->createPaymentRequest($paidLandlord, $plan);
        $payments->submitTransactionReference($request, 'QFT1LIFECYCLE1', $paidLandlord);
        $payments->verify($request, $admin);

        $paidSubscription = LandlordSubscription::where('user_id', $paidLandlord->id)->first();
        $this->assertTrue($paidSubscription->hasCurrentEntitlement());
        $this->assertFalse($entitlements->isRestricted('properties.add', $paidLandlord->id));

        // The Free landlord's independent state is untouched by the paid landlord's purchase.
        $this->assertTrue(LandlordSubscription::where('user_id', $freeLandlord->id)->first()->hasCurrentEntitlement());

        // Stage 7: subscription expiry — travel past the purchased period's end.
        $subscriptions->setGraceDays(5);
        $this->travelTo($paidSubscription->current_period_end->copy()->addDay());
        $result = $subscriptions->applyExpiryAndGrace();
        $this->assertEquals(1, $result['entered_grace']);

        // Stage 8: grace period — access is still granted.
        $this->assertTrue($paidSubscription->fresh()->hasCurrentEntitlement());
        $this->assertFalse($entitlements->isRestricted('properties.add', $paidLandlord->id));

        // Stage 9: expired grace period — once grace days elapse, access is withdrawn.
        $this->travel(10)->days();
        $result = $subscriptions->applyExpiryAndGrace();
        $this->assertEquals(1, $result['expired']);
        $this->assertFalse($paidSubscription->fresh()->hasCurrentEntitlement());
        $this->assertTrue($entitlements->isRestricted('properties.add', $paidLandlord->id));

        // Billing history from the original purchase survives the expiry untouched.
        $this->assertTrue(\App\Models\SubscriptionPayment::where('user_id', $paidLandlord->id)->verified()->exists());

        // Stage 10: renewal and restored access.
        $renewalRequest = $payments->createPaymentRequest($paidLandlord, $plan);
        $payments->submitTransactionReference($renewalRequest, 'QFT1LIFECYCLE2', $paidLandlord);
        $payments->verify($renewalRequest, $admin);

        $this->assertTrue($paidSubscription->fresh()->hasCurrentEntitlement());
        $this->assertFalse($entitlements->isRestricted('properties.add', $paidLandlord->id));

        // The Free landlord's state remained independent throughout the paid landlord's entire expiry/renewal cycle.
        $this->assertTrue(LandlordSubscription::where('user_id', $freeLandlord->id)->first()->hasCurrentEntitlement());
    }
}
