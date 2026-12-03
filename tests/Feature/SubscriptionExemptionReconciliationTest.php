<?php

namespace Tests\Feature;

use App\Models\LandlordSubscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Stage 3-9 item 1 — the revokeExemption() logic-order bug (fixed in
 * SubscriptionService::revokeExemption(), see that method's own docblock)
 * and the one-time local reconciliation it needs for records it already
 * produced (ReconcileGhostActive console command).
 */
class SubscriptionExemptionReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_revoking_exemption_with_no_paid_plan_leaves_an_honest_inactive_status(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        $subscriptions = app(SubscriptionService::class);

        $subscriptions->grantExemption($landlord->id, 'Goodwill', $admin);
        $this->assertEquals('exempt', LandlordSubscription::where('user_id', $landlord->id)->first()->status);

        $subscriptions->revokeExemption($landlord->id);

        $subscription = LandlordSubscription::where('user_id', $landlord->id)->first();
        // The exact bug: this used to stay 'active' with no plan and no
        // period dates at all — nothing actually backing that status.
        $this->assertEquals('inactive', $subscription->status);
        $this->assertFalse($subscription->is_exempt);
        $this->assertFalse($subscription->hasCurrentEntitlement());
    }

    public function test_revoking_exemption_with_a_genuinely_active_paid_plan_stays_active(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);
        $subscriptions = app(SubscriptionService::class);

        LandlordSubscription::where('user_id', $landlord->id)->delete();
        LandlordSubscription::create([
            'user_id' => $landlord->id,
            'subscription_plan_id' => $plan->id,
            'status' => 'active',
            'current_period_start' => Carbon::today()->subDays(5),
            'current_period_end' => Carbon::today()->addDays(25),
            'is_exempt' => true,
        ]);

        $subscriptions->revokeExemption($landlord->id);

        $subscription = LandlordSubscription::where('user_id', $landlord->id)->first();
        $this->assertEquals('active', $subscription->status);
        $this->assertTrue($subscription->hasCurrentEntitlement());
    }

    public function test_revoking_exemption_with_an_expired_plan_leaves_an_honest_inactive_status(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);
        $subscriptions = app(SubscriptionService::class);

        LandlordSubscription::where('user_id', $landlord->id)->delete();
        LandlordSubscription::create([
            'user_id' => $landlord->id,
            'subscription_plan_id' => $plan->id,
            'status' => 'active',
            'current_period_start' => Carbon::today()->subMonths(2),
            'current_period_end' => Carbon::today()->subDays(10),
            'is_exempt' => true,
        ]);

        $subscriptions->revokeExemption($landlord->id);

        $this->assertFalse(LandlordSubscription::where('user_id', $landlord->id)->first()->hasCurrentEntitlement());
    }

    public function test_finds_and_dry_run_reports_ghost_active_records_without_changing_them(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        // Manually seed the exact buggy signature, bypassing the (now
        // fixed) service method — simulates a record this bug already
        // produced before the fix landed.
        LandlordSubscription::where('user_id', $landlord->id)->delete();
        $ghost = LandlordSubscription::create([
            'user_id' => $landlord->id,
            'status' => 'active',
            'is_exempt' => false,
        ]);

        $subscriptions = app(SubscriptionService::class);
        $this->assertCount(1, $subscriptions->findGhostActiveSubscriptions());

        $result = $subscriptions->reconcileGhostActiveSubscriptions(dryRun: true);

        $this->assertEquals(1, $result['found']);
        $this->assertEquals(0, $result['corrected']);
        $this->assertEquals('active', $ghost->fresh()->status);
    }

    public function test_apply_corrects_ghost_active_records_and_is_idempotent(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        LandlordSubscription::where('user_id', $landlord->id)->delete();
        $ghost = LandlordSubscription::create([
            'user_id' => $landlord->id,
            'status' => 'active',
            'is_exempt' => false,
        ]);

        $subscriptions = app(SubscriptionService::class);
        $result = $subscriptions->reconcileGhostActiveSubscriptions(dryRun: false);

        $this->assertEquals(1, $result['corrected']);
        $this->assertEquals('inactive', $ghost->fresh()->status);

        // Idempotent — running it again finds nothing left to correct.
        $second = $subscriptions->reconcileGhostActiveSubscriptions(dryRun: false);
        $this->assertEquals(0, $second['found']);
    }

    public function test_reconciliation_never_touches_a_genuinely_active_or_exempt_record(): void
    {
        $this->seed();
        $first = User::role('landlord')->firstOrFail();
        $second = User::factory()->create();
        $second->assignRole('landlord');
        $landlords = collect([$first, $second]);
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);

        LandlordSubscription::where('user_id', $landlords[0]->id)->delete();
        LandlordSubscription::create([
            'user_id' => $landlords[0]->id,
            'subscription_plan_id' => $plan->id,
            'status' => 'active',
            'current_period_start' => Carbon::today(),
            'current_period_end' => Carbon::today()->addMonth(),
        ]);

        LandlordSubscription::where('user_id', $landlords[1]->id)->delete();
        LandlordSubscription::create([
            'user_id' => $landlords[1]->id,
            'status' => 'active',
            'is_exempt' => true,
        ]);

        $result = app(SubscriptionService::class)->reconcileGhostActiveSubscriptions(dryRun: false);

        $this->assertEquals(0, $result['found']);
        $this->assertEquals('active', LandlordSubscription::where('user_id', $landlords[0]->id)->first()->status);
        $this->assertEquals('active', LandlordSubscription::where('user_id', $landlords[1]->id)->first()->status);
    }

    public function test_the_console_command_defaults_to_a_dry_run(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        LandlordSubscription::where('user_id', $landlord->id)->delete();
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'active', 'is_exempt' => false]);

        $this->artisan('subscriptions:reconcile-ghost-active')
            ->expectsOutputToContain('Would correct 1 record')
            ->assertExitCode(0);

        $this->assertEquals('active', LandlordSubscription::where('user_id', $landlord->id)->first()->status);

        $this->artisan('subscriptions:reconcile-ghost-active', ['--apply' => true])
            ->expectsOutputToContain('Corrected 1 record')
            ->assertExitCode(0);

        $this->assertEquals('inactive', LandlordSubscription::where('user_id', $landlord->id)->first()->status);
    }
}
