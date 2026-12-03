<?php

namespace Tests\Feature;

use App\Livewire\Admin\Subscriptions\Index as AdminSubscriptionsIndex;
use App\Models\AppNotification;
use App\Models\LandlordSubscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Subscription dashboard task: the worked example in the spec — enforcement
 * begins 2 March 2027, admin grants "first month free," the exemption must
 * cover exactly 2 March to 2 April 2027 and read as "Exemption scheduled"
 * (not yet entitled) until that start date actually arrives, never
 * silently consumed by an existing free-access/notice period.
 */
class SubscriptionExemptionSchedulingTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_exemption_scheduled_for_a_future_date_is_not_yet_entitlement(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        Carbon::setTestNow('2026-12-01');

        app(SubscriptionService::class)->grantExemption(
            $landlord->id, 'First month free', $admin, 'promotional',
            Carbon::parse('2027-03-02'), Carbon::parse('2027-04-02')
        );

        $subscription = LandlordSubscription::where('user_id', $landlord->id)->first();
        $this->assertTrue($subscription->is_exempt);
        $this->assertFalse($subscription->hasCurrentEntitlement(), 'Not effective yet — the exemption has not started.');
        $this->assertTrue($subscription->isExemptionScheduled());

        $status = app(SubscriptionService::class)->effectiveStatusFor($landlord->id);
        $this->assertEquals('exemption_scheduled', $status['entitlement_reason']);
        $this->assertEquals('Exemption scheduled', $status['administrative_status']);

        Carbon::setTestNow('2027-03-02');
        $subscription->refresh();
        $this->assertTrue($subscription->hasCurrentEntitlement(), 'Now effective — the start date has arrived.');
        $this->assertEquals('exempt', app(SubscriptionService::class)->effectiveStatusFor($landlord->id)['entitlement_reason']);

        Carbon::setTestNow('2027-04-03');
        $subscription->refresh();
        $this->assertFalse($subscription->hasCurrentEntitlement(), 'Ended — past the exemption end date.');

        Carbon::setTestNow();
    }

    public function test_granting_over_an_existing_verified_paid_period_surfaces_an_overlap_warning(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = SubscriptionPlan::first() ?? SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);

        LandlordSubscription::updateOrCreate(['user_id' => $landlord->id], [
            'subscription_plan_id' => $plan->id,
            'status' => 'active',
            'current_period_start' => now(),
            'current_period_end' => now()->addMonth(),
        ]);

        $warnings = app(SubscriptionService::class)->exemptionOverlapWarnings($landlord->id, now(), now()->addMonth());

        $this->assertNotEmpty($warnings);
        $this->assertStringContainsString('verified paid subscription period', $warnings[0]);
    }

    public function test_revoking_an_exemption_notifies_the_landlord(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();

        app(SubscriptionService::class)->grantExemption($landlord->id, 'Test', $admin);
        AppNotification::query()->delete();

        app(SubscriptionService::class)->revokeExemption($landlord->id);

        $this->assertTrue(AppNotification::where('event_type', 'subscription_exemption_revoked')
            ->where('notifiable_id', $landlord->id)->exists());
    }

    public function test_granting_an_exemption_is_recorded_in_the_activity_log_with_the_reason(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();

        $subscription = app(SubscriptionService::class)->grantExemption($landlord->id, 'Service outage goodwill', $admin, 'service_issue');

        $activity = Activity::where('subject_type', LandlordSubscription::class)
            ->where('subject_id', $subscription->id)
            ->where('description', 'updated')
            ->latest('id')->first();

        $this->assertNotNull($activity);
        $this->assertEquals('Service outage goodwill', $activity->properties['attributes']['exemption_reason'] ?? null);
    }

    public function test_the_extend_wizard_requires_a_plan_a_future_date_and_a_reason_and_attaches_the_plan(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        $plan = SubscriptionPlan::first() ?? SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startExtendWizard', $landlord->id)
            ->call('confirmExtend')
            ->assertHasErrors(['extendPlanId', 'extendReason']);

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('startExtendWizard', $landlord->id)
            ->set('extendPlanId', $plan->id)
            ->set('extendEndDate', now()->addDays(30)->toDateString())
            ->set('extendReason', 'Goodwill extension')
            ->call('confirmExtend')
            ->assertHasNoErrors();

        $subscription = LandlordSubscription::where('user_id', $landlord->id)->first();
        $this->assertEquals($plan->id, $subscription->subscription_plan_id);
        $this->assertEquals('active', $subscription->status);
    }

    public function test_the_revoke_exemption_ordering_fix_still_holds_under_the_new_scheduling_fields(): void
    {
        // Re-verifies Stage 3-9 item 1's fix isn't reopened by the new
        // exemption_starts_at/ends_at columns — revoking must still
        // recompute status from the POST-revoke is_exempt=false state, not
        // a stale in-memory read from before the update.
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();

        app(SubscriptionService::class)->grantExemption($landlord->id, 'Test', $admin);
        $subscription = app(SubscriptionService::class)->revokeExemption($landlord->id);

        $this->assertFalse($subscription->is_exempt);
        $this->assertNull($subscription->exemption_starts_at);
        $this->assertNull($subscription->exemption_ends_at);
        $this->assertEquals('inactive', $subscription->status);
    }
}
