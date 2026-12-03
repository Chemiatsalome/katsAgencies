<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\PlanTier;
use App\Models\Property;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\SubscriptionPaymentService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Correction 4 (subscription rewrite, Revision 2 §5) + its implementation-
 * time refinement: a quotation is captured once, at request time, and
 * never recomputed from the live plan/tier at activation. A genuinely
 * confirmed payment whose quotation has since expired, or whose quoted
 * capacity the landlord's portfolio no longer fits, has its ACTIVATION
 * held — the payment itself is never rejected or discarded.
 */
class SubscriptionQuotationActivationTest extends TestCase
{
    use RefreshDatabase;

    private function starterPlan(): SubscriptionPlan
    {
        $tier = PlanTier::where('key', 'starter')->firstOrFail();

        return SubscriptionPlan::where('plan_tier_id', $tier->id)->where('billing_period', 'monthly')->firstOrFail();
    }

    public function test_the_payment_request_captures_an_immutable_quotation_snapshot(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = $this->starterPlan();

        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);

        $this->assertEquals($plan->plan_tier_id, $request->quoted_plan_tier_id);
        $this->assertEquals(number_format((float) $plan->price, 2), $request->quoted_price);
        $this->assertEquals(['properties_limit' => 3, 'units_limit' => 10, 'team_seats_limit' => 1, 'tenancies_limit' => null], $request->quoted_tier_limits);
        $this->assertNotEmpty($request->quoted_features);
        $this->assertNotNull($request->quotation_expires_at);
        $this->assertTrue($request->quotation_expires_at->isFuture());
    }

    public function test_editing_the_tier_after_a_request_does_not_change_its_already_quoted_terms(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = $this->starterPlan();

        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);

        $tier = PlanTier::where('key', 'starter')->firstOrFail();
        $tier->update(['properties_limit' => 999]);

        $this->assertEquals(3, $request->fresh()->quoted_tier_limits['properties_limit']);
    }

    public function test_activation_is_held_not_rejected_when_the_quotation_has_expired(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = $this->starterPlan();

        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        $request->update(['quotation_expires_at' => now()->subHour()]);

        app(SubscriptionPaymentService::class)->submitTransactionReference($request, 'QUOTEXP001', $landlord);
        $verified = app(SubscriptionPaymentService::class)->verify($request, $admin);

        $this->assertEquals('verified', $verified->status);
        $this->assertNull($verified->activated_at);
        $this->assertEquals('quotation_expired', $verified->activation_hold_reason);
        $this->assertTrue($verified->isVerifiedButActivationHeld());
    }

    public function test_activation_is_held_when_the_portfolio_no_longer_fits_the_quoted_capacity(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = $this->starterPlan(); // properties_limit = 3

        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);

        // Push this landlord's active property count past the quoted limit (3).
        for ($i = 0; $i < 5; $i++) {
            Property::create(['landlord_id' => $landlord->id, 'name' => "Extra Property {$i}", 'type' => 'other', 'status' => 'active']);
        }

        app(SubscriptionPaymentService::class)->submitTransactionReference($request, 'CAPEXC001', $landlord);
        $verified = app(SubscriptionPaymentService::class)->verify($request, $admin);

        $this->assertEquals('verified', $verified->status);
        $this->assertNull($verified->activated_at);
        $this->assertEquals('capacity_exceeded', $verified->activation_hold_reason);
    }

    public function test_a_held_payment_can_be_retried_once_the_blocking_condition_clears(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        // A fresh landlord with no baseline portfolio — the seeded demo
        // landlord already has more properties than Starter's limit of 3,
        // which would make "clear the mismatch by deleting extras" never
        // actually clear it.
        $landlord = User::create(['name' => 'Fresh Landlord', 'email' => 'fresh-landlord-retry@test.test', 'password' => bcrypt('password'), 'email_verified_at' => now()]);
        $landlord->assignRole('landlord');
        $plan = $this->starterPlan();

        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);

        $extra = [];
        for ($i = 0; $i < 5; $i++) {
            $extra[] = Property::create(['landlord_id' => $landlord->id, 'name' => "Extra Property {$i}", 'type' => 'other', 'status' => 'active']);
        }

        app(SubscriptionPaymentService::class)->submitTransactionReference($request, 'RETRY001', $landlord);
        $verified = app(SubscriptionPaymentService::class)->verify($request, $admin);
        $this->assertEquals('capacity_exceeded', $verified->activation_hold_reason);

        // Landlord (or admin) resolves the mismatch — portfolio shrinks back within the quoted limit.
        foreach ($extra as $property) {
            $property->delete();
        }

        app(SubscriptionPaymentService::class)->retryHeldActivation($verified, $admin);
        $verified->refresh();

        $this->assertNotNull($verified->activated_at);
        $this->assertNull($verified->activation_hold_reason);
        $this->assertEquals('active', app(SubscriptionService::class)->statusFor($landlord->id)->status);
    }

    public function test_successful_activation_creates_a_coverage_period_snapshot_matching_the_quotation(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        // Fresh landlord, same reasoning as the retry test above — Starter's
        // 3-property limit is lower than the seeded demo landlord's own
        // baseline portfolio.
        $landlord = User::create(['name' => 'Fresh Landlord', 'email' => 'fresh-landlord-cov@test.test', 'password' => bcrypt('password'), 'email_verified_at' => now()]);
        $landlord->assignRole('landlord');
        $plan = $this->starterPlan();

        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($request, 'COVPER001', $landlord);
        $verified = app(SubscriptionPaymentService::class)->verify($request, $admin);

        $this->assertNotNull($verified->activated_at);

        $subscription = app(SubscriptionService::class)->statusFor($landlord->id);
        $period = $subscription->currentCoveragePeriod();

        $this->assertNotNull($period);
        $this->assertEquals('purchase', $period->source);
        $this->assertEquals($plan->plan_tier_id, $period->plan_tier_id);
        $this->assertEquals(3, $period->tier_limits_snapshot['properties_limit']);
        $this->assertNotEmpty($period->tier_limits_snapshot['features']);
    }
}
