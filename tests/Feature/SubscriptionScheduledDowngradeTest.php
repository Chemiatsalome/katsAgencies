<?php

namespace Tests\Feature;

use App\Models\Manager;
use App\Models\PlanTier;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\SubscriptionPaymentService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Correction 8 (subscription rewrite, Revision 2 §10): a scheduled
 * downgrade/billing-period change never forfeits already-paid coverage —
 * it only takes effect once the current paid period runs out, and is a
 * plan POINTER change, never a fabricated payment or coverage period.
 * Re-validated against current usage both when scheduled and when
 * actually applied, since usage (especially team seats — invited+active)
 * can grow in between.
 */
class SubscriptionScheduledDowngradeTest extends TestCase
{
    use RefreshDatabase;

    private function freshLandlord(string $email): User
    {
        $landlord = User::create(['name' => 'Downgrade Landlord', 'email' => $email, 'password' => bcrypt('password'), 'email_verified_at' => now()]);
        $landlord->assignRole('landlord');

        return $landlord;
    }

    private function planFor(string $tierKey, string $period = 'monthly'): SubscriptionPlan
    {
        $tier = PlanTier::where('key', $tierKey)->firstOrFail();

        return SubscriptionPlan::where('plan_tier_id', $tier->id)->where('billing_period', $period)->firstOrFail();
    }

    private function admin(): User
    {
        return User::role('admin')->firstOrFail();
    }

    private function activeOn(User $landlord, SubscriptionPlan $plan, User $admin): void
    {
        $payments = app(SubscriptionPaymentService::class);
        $request = $payments->createPaymentRequest($landlord, $plan);
        $payments->submitTransactionReference($request, 'SEED'.$request->id, $landlord);
        $payments->verify($request, $admin);
    }

    public function test_scheduling_a_downgrade_defers_it_to_the_end_of_the_current_paid_period(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('downgrade-schedule@test.test');
        $admin = $this->admin();
        $growth = $this->planFor('growth');
        $starter = $this->planFor('starter');

        $this->activeOn($landlord, $growth, $admin);
        $subscriptionBefore = app(SubscriptionService::class)->statusFor($landlord->id);

        $updated = app(SubscriptionService::class)->scheduleDowngrade($landlord->id, $starter, $admin);

        $this->assertEquals($starter->id, $updated->pending_plan_id);
        $this->assertEquals('downgrade', $updated->pending_change_type);
        $this->assertEquals($subscriptionBefore->current_period_end->toDateString(), $updated->pending_change_effective_at->toDateString());
        $this->assertTrue($updated->hasPendingPlanChange());

        // Nothing has actually changed yet — still on Growth.
        $this->assertEquals($growth->id, $updated->subscription_plan_id);
    }

    public function test_scheduling_a_downgrade_that_doesnt_fit_current_usage_is_rejected(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('downgrade-overcapacity@test.test');
        $admin = $this->admin();
        $growth = $this->planFor('growth'); // team_seats_limit 5
        $starter = $this->planFor('starter'); // team_seats_limit 1

        $this->activeOn($landlord, $growth, $admin);

        for ($i = 0; $i < 3; $i++) {
            Manager::create([
                'landlord_id' => $landlord->id, 'name' => "Manager {$i}", 'email' => "mgr{$i}-overcap@test.test",
                'phone' => '0700000'.$i, 'all_properties' => true, 'status' => 'active',
                'token' => Manager::generateToken(), 'expires_at' => now()->addDays(7),
                'invited_at' => now(), 'activated_at' => now(),
            ]);
        }

        $this->expectException(\InvalidArgumentException::class);
        app(SubscriptionService::class)->scheduleDowngrade($landlord->id, $starter, $admin);
    }

    public function test_cancelling_a_scheduled_downgrade_clears_it(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('downgrade-cancel@test.test');
        $admin = $this->admin();
        $growth = $this->planFor('growth');
        $starter = $this->planFor('starter');

        $this->activeOn($landlord, $growth, $admin);
        app(SubscriptionService::class)->scheduleDowngrade($landlord->id, $starter, $admin);

        $cleared = app(SubscriptionService::class)->cancelScheduledPlanChange($landlord->id);

        $this->assertNull($cleared->pending_plan_id);
        $this->assertFalse($cleared->hasPendingPlanChange());
    }

    public function test_applying_scheduled_plan_changes_switches_the_plan_once_the_effective_date_arrives(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('downgrade-apply@test.test');
        $admin = $this->admin();
        $growth = $this->planFor('growth');
        $starter = $this->planFor('starter');

        $this->activeOn($landlord, $growth, $admin);
        app(SubscriptionService::class)->scheduleDowngrade($landlord->id, $starter, $admin);

        $result = app(SubscriptionService::class)->applyScheduledPlanChanges();
        $this->assertEquals(['applied' => 0, 'blocked' => 0], $result);

        // Jump past the current period's end.
        $subscription = app(SubscriptionService::class)->statusFor($landlord->id);
        $this->travelTo($subscription->current_period_end->copy()->addDay());

        $result = app(SubscriptionService::class)->applyScheduledPlanChanges();
        $this->assertEquals(1, $result['applied']);
        $this->assertEquals(0, $result['blocked']);

        $subscription->refresh();
        $this->assertEquals($starter->id, $subscription->subscription_plan_id);
        $this->assertFalse($subscription->hasPendingPlanChange());
    }

    public function test_a_scheduled_change_that_no_longer_fits_at_apply_time_is_left_pending_not_forced(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('downgrade-blocked@test.test');
        $admin = $this->admin();
        $growth = $this->planFor('growth');
        $starter = $this->planFor('starter');

        $this->activeOn($landlord, $growth, $admin);
        app(SubscriptionService::class)->scheduleDowngrade($landlord->id, $starter, $admin);

        // Usage grows AFTER scheduling, before the effective date.
        for ($i = 0; $i < 3; $i++) {
            Manager::create([
                'landlord_id' => $landlord->id, 'name' => "Manager {$i}", 'email' => "mgr{$i}-blocked@test.test",
                'phone' => '0700000'.$i, 'all_properties' => true, 'status' => 'active',
                'token' => Manager::generateToken(), 'expires_at' => now()->addDays(7),
                'invited_at' => now(), 'activated_at' => now(),
            ]);
        }

        $subscription = app(SubscriptionService::class)->statusFor($landlord->id);
        $this->travelTo($subscription->current_period_end->copy()->addDay());

        $result = app(SubscriptionService::class)->applyScheduledPlanChanges();
        $this->assertEquals(0, $result['applied']);
        $this->assertEquals(1, $result['blocked']);

        $subscription->refresh();
        $this->assertEquals($growth->id, $subscription->subscription_plan_id);
        $this->assertTrue($subscription->hasPendingPlanChange());

        $blocked = app(SubscriptionService::class)->blockedScheduledPlanChanges();
        $this->assertCount(1, $blocked);
        $this->assertEquals($landlord->id, $blocked->first()->user_id);
    }
}
