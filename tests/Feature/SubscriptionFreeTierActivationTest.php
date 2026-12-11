<?php

namespace Tests\Feature;

use App\Models\PlanTier;
use App\Models\Property;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\FeatureEntitlementService;
use App\Services\SubscriptionPaymentService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Correction 5 (subscription rewrite, Revision 2 §6): Free only ever
 * activates through this one explicit, eligible, auditable path — never
 * through the payment pipeline, and never auto-assigned by the daily
 * expiry sweep.
 */
class SubscriptionFreeTierActivationTest extends TestCase
{
    use RefreshDatabase;

    private function freshLandlord(string $email): User
    {
        $landlord = User::create(['name' => 'Free Tier Landlord', 'email' => $email, 'password' => bcrypt('password'), 'email_verified_at' => now()]);
        $landlord->assignRole('landlord');

        return $landlord;
    }

    private function admin(): User
    {
        return User::role('admin')->firstOrFail();
    }

    public function test_an_eligible_landlord_can_self_activate_free(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('free-eligible@test.test');
        $admin = $this->admin();

        $this->assertTrue(app(SubscriptionService::class)->canActivateFreeTier($landlord->id));

        $subscription = app(SubscriptionService::class)->activateFreeTier($landlord, $admin);

        $this->assertEquals('active', $subscription->status);
        $this->assertNull($subscription->current_period_end);

        $freeTier = PlanTier::where('key', 'free')->firstOrFail();
        $this->assertEquals($freeTier->id, $subscription->plan->plan_tier_id);

        $period = $subscription->currentCoveragePeriod();
        $this->assertNotNull($period);
        $this->assertEquals('0.00', $period->amount_paid);
        $this->assertNull($period->period_end);
    }

    public function test_a_landlord_over_free_capacity_cannot_self_activate_free(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('free-overcapacity@test.test');
        $admin = $this->admin();

        for ($i = 0; $i < 2; $i++) {
            Property::create(['landlord_id' => $landlord->id, 'name' => "Extra Property {$i}", 'type' => 'other', 'status' => 'active']);
        }

        $this->assertFalse(app(SubscriptionService::class)->canActivateFreeTier($landlord->id));

        $this->expectException(\InvalidArgumentException::class);
        app(SubscriptionService::class)->activateFreeTier($landlord, $admin);
    }

    public function test_the_free_sku_cannot_be_requested_through_the_payment_pipeline(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('free-via-payment@test.test');
        $freeTier = PlanTier::where('key', 'free')->firstOrFail();
        $freePlan = SubscriptionPlan::where('plan_tier_id', $freeTier->id)->where('billing_period', 'monthly')->firstOrFail();

        $this->expectException(\InvalidArgumentException::class);
        app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $freePlan);
    }

    public function test_an_expired_landlord_over_free_capacity_is_never_auto_assigned_free_and_the_reason_is_explained(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('free-expired-overcap@test.test');
        $admin = $this->admin();
        $starterTier = PlanTier::where('key', 'starter')->firstOrFail();
        $starter = SubscriptionPlan::where('plan_tier_id', $starterTier->id)->where('billing_period', 'monthly')->firstOrFail();

        $payments = app(SubscriptionPaymentService::class);
        $request = $payments->createPaymentRequest($landlord, $starter);
        $payments->submitTransactionReference($request, 'FREEEXP001', $landlord);
        $payments->verify($request, $admin);

        // Over Free's 1-property / 3-unit limit.
        for ($i = 0; $i < 2; $i++) {
            Property::create(['landlord_id' => $landlord->id, 'name' => "Extra Property {$i}", 'type' => 'other', 'status' => 'active']);
        }

        $subscription = app(SubscriptionService::class)->statusFor($landlord->id);
        $this->travelTo($subscription->current_period_end->copy()->addDays(app(SubscriptionService::class)->graceDays() + 1));

        app(SubscriptionService::class)->applyExpiryAndGrace();

        $subscription->refresh();
        $this->assertEquals('expired', $subscription->status);

        $status = app(SubscriptionService::class)->effectiveStatusFor($landlord->id);
        $this->assertEquals('expired_over_free_capacity', $status['entitlement_reason']);
    }

    /**
     * Regression: activateFreeTier() deliberately leaves current_period_end
     * null (Free never lapses by time). hasCurrentEntitlement() used to
     * treat a null end as "nothing to check" rather than "indefinite," so
     * once the platform moved into ENFORCED mode a Free-tier landlord was
     * incorrectly reported as unrestricted everywhere EXCEPT by the one
     * check that actually gates write actions — isRestricted() calls
     * hasCurrentEntitlement() directly, so Free landlords were silently
     * blocked from the very essential functionality Free is supposed to
     * preserve. Found via the controlled lifecycle simulation
     * (SubscriptionControlledLifecycleSimulationTest), fixed in
     * LandlordSubscription::hasCurrentEntitlement().
     */
    public function test_free_tier_landlord_is_never_restricted_once_the_platform_moves_into_enforced_mode(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('free-enforced@test.test');
        $admin = $this->admin();

        app(SubscriptionService::class)->activateFreeTier($landlord, $admin);
        $subscription = \App\Models\LandlordSubscription::where('user_id', $landlord->id)->firstOrFail();

        app(FeatureEntitlementService::class)->setActiveRestrictions(['properties.add']);
        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);

        $this->assertTrue($subscription->hasCurrentEntitlement());
        $this->assertFalse(app(FeatureEntitlementService::class)->isRestricted('properties.add', $landlord->id));
    }
}
