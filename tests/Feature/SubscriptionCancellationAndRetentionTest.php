<?php

namespace Tests\Feature;

use App\Livewire\Landlord\Subscription\Index as LandlordSubscriptionIndex;
use App\Models\LandlordSubscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\SubscriptionPaymentService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/** Stage 3-9 item 12 — cancelling a still-unpaid request, and confirming a landlord who stops renewing simply keeps already-paid access until its natural expiry (no implied auto-renewal, nothing to "cancel" beyond the request itself). */
class SubscriptionCancellationAndRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_landlord_can_cancel_their_own_unpaid_payment_request(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);

        $payment = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->call('cancelPaymentRequest', $payment->id)
            ->assertHasNoErrors();

        $this->assertEquals('cancelled', $payment->fresh()->status);
    }

    public function test_cancelling_frees_the_landlord_to_start_a_new_request(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);
        $payments = app(SubscriptionPaymentService::class);

        $first = $payments->createPaymentRequest($landlord, $plan);
        $payments->cancelPaymentRequest($first, $landlord);

        $second = $payments->createPaymentRequest($landlord, $plan);

        $this->assertNotEquals($first->id, $second->id);
        $this->assertEquals('pending_submission', $second->status);
    }

    public function test_a_submitted_reference_can_no_longer_be_cancelled(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);
        $payments = app(SubscriptionPaymentService::class);

        $payment = $payments->createPaymentRequest($landlord, $plan);
        $payments->submitTransactionReference($payment, 'QFTCANCELTEST', $landlord);

        $this->expectException(\RuntimeException::class);
        $payments->cancelPaymentRequest($payment, $landlord);
    }

    public function test_a_landlord_who_stops_renewing_keeps_access_until_natural_expiry_with_no_auto_renewal_implied(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);

        LandlordSubscription::where('user_id', $landlord->id)->delete();
        $subscription = LandlordSubscription::create([
            'user_id' => $landlord->id,
            'subscription_plan_id' => $plan->id,
            'status' => 'active',
            'current_period_start' => Carbon::today()->subDays(10),
            'current_period_end' => Carbon::today()->addDays(5),
        ]);

        // No renewal payment made at all — simply taking no action.
        $originalPeriodEnd = $subscription->current_period_end->copy();
        $this->assertTrue($subscription->hasCurrentEntitlement());

        // Still within the paid period — access continues exactly as paid
        // for, nothing cancelled early.
        $this->travel(5)->days();
        app(SubscriptionService::class)->applyExpiryAndGrace();
        $this->assertTrue($subscription->fresh()->hasCurrentEntitlement());

        // Past the paid period, with no renewal — enters grace, then
        // (once grace also lapses) 'expired'. current_period_end never
        // moves on its own: nothing auto-renewed it.
        $this->travel(1 + app(SubscriptionService::class)->graceDays() + 1)->days();
        app(SubscriptionService::class)->applyExpiryAndGrace();

        $subscription->refresh();
        $this->assertEquals('expired', $subscription->status);
        $this->assertFalse($subscription->hasCurrentEntitlement());
        $this->assertTrue($subscription->current_period_end->equalTo($originalPeriodEnd));
    }
}
