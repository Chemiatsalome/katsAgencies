<?php

namespace Tests\Feature;

use App\Models\PlanTier;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\CreditLedgerService;
use App\Services\SubscriptionPaymentService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Correction 6 / Safeguard 7 (subscription rewrite, Revision 2 §7-8):
 * upgradeNow() funds an immediate tier switch from existing + newly-
 * generated credit, collecting any shortfall via a normal payment. A
 * payment's supersession of the landlord's existing coverage into credit
 * is deferred until that payment is GENUINELY confirmed — never
 * speculatively at request time — so a cancelled or rejected upgrade
 * payment must leave the original coverage completely untouched.
 */
class SubscriptionUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private function freshLandlord(string $email): User
    {
        $landlord = User::create(['name' => 'Upgrade Landlord', 'email' => $email, 'password' => bcrypt('password'), 'email_verified_at' => now()]);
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

    public function test_an_upgrade_fully_covered_by_existing_credit_activates_immediately_with_no_payment(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('upgrade-credit-covers@test.test');
        $basic = $this->planFor('basic');
        $admin = $this->admin();

        app(CreditLedgerService::class)->credit($landlord->id, (string) $basic->price, 'manual_adjustment', 'seed-full-credit');

        $result = app(SubscriptionPaymentService::class)->upgradeNow($landlord, $basic, $admin);

        $this->assertFalse($result['requires_payment']);
        $this->assertNull($result['payment']);
        $this->assertEquals('1000.00', $result['credit_applied']);

        $subscription = app(SubscriptionService::class)->statusFor($landlord->id);
        $this->assertEquals('active', $subscription->status);
        $this->assertEquals($basic->id, $subscription->subscription_plan_id);

        $period = $subscription->currentCoveragePeriod();
        $this->assertNotNull($period);
        $this->assertEquals('upgrade', $period->source);
        $this->assertEquals('1000.00', $period->amount_paid);

        $this->assertEquals('0.00', app(CreditLedgerService::class)->balance($landlord->id));
    }

    public function test_an_upgrade_with_insufficient_credit_creates_a_pending_upgrade_payment_for_the_shortfall(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('upgrade-partial-credit@test.test');
        $basic = $this->planFor('basic'); // price 1000
        $admin = $this->admin();

        app(CreditLedgerService::class)->credit($landlord->id, '300.00', 'manual_adjustment', 'seed-partial-credit');

        $result = app(SubscriptionPaymentService::class)->upgradeNow($landlord, $basic, $admin);

        $this->assertTrue($result['requires_payment']);
        $this->assertNotNull($result['payment']);
        $this->assertTrue($result['payment']->is_upgrade);
        $this->assertEquals('300.00', $result['credit_applied']);
        $this->assertEquals('700.00', $result['payment']->amount);
        $this->assertEquals('700.00', $result['payment']->final_amount_payable);

        // Not yet consumed — only realized once the payment is confirmed.
        $this->assertEquals('300.00', app(CreditLedgerService::class)->balance($landlord->id));

        // Nothing about the subscription itself has changed yet.
        $subscription = app(SubscriptionService::class)->statusFor($landlord->id);
        $this->assertNotEquals($basic->id, $subscription->subscription_plan_id);
    }

    public function test_confirming_a_pending_upgrade_payment_supersedes_old_coverage_and_activates_the_new_tier(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('upgrade-confirm@test.test');
        $admin = $this->admin();
        $starter = $this->planFor('starter'); // price 500
        $basic = $this->planFor('basic'); // price 1000

        $payments = app(SubscriptionPaymentService::class);
        $starterRequest = $payments->createPaymentRequest($landlord, $starter);
        $payments->submitTransactionReference($starterRequest, 'STARTER001', $landlord);
        $payments->verify($starterRequest, $admin);

        $subscription = app(SubscriptionService::class)->statusFor($landlord->id);
        $originalPeriod = $subscription->currentCoveragePeriod();
        $this->assertNotNull($originalPeriod);
        $this->assertNull($originalPeriod->superseded_at);

        // No persisted credit at all — the whole cost must be collected via payment.
        $result = $payments->upgradeNow($landlord, $basic, $admin);
        $this->assertTrue($result['requires_payment']);
        $this->assertEquals('0.00', $result['credit_applied']);
        $this->assertEquals('1000.00', $result['payment']->amount);

        $payments->submitTransactionReference($result['payment'], 'BASICUP001', $landlord);
        $verified = $payments->verify($result['payment'], $admin);

        $this->assertNotNull($verified->activated_at);

        $subscription->refresh();
        $this->assertEquals($basic->id, $subscription->subscription_plan_id);

        $originalPeriod->refresh();
        $this->assertNotNull($originalPeriod->superseded_at);

        $newPeriod = $subscription->currentCoveragePeriod();
        $this->assertNotEquals($originalPeriod->id, $newPeriod->id);
        $this->assertEquals('upgrade', $newPeriod->source);

        // The Starter period's full (same-day, unused) value became credit.
        $this->assertEquals('500.00', app(CreditLedgerService::class)->balance($landlord->id));
    }

    public function test_a_cancelled_upgrade_payment_leaves_the_original_coverage_completely_untouched(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('upgrade-cancelled@test.test');
        $admin = $this->admin();
        $starter = $this->planFor('starter');
        $basic = $this->planFor('basic');

        $payments = app(SubscriptionPaymentService::class);
        $starterRequest = $payments->createPaymentRequest($landlord, $starter);
        $payments->submitTransactionReference($starterRequest, 'STARTER002', $landlord);
        $payments->verify($starterRequest, $admin);

        $subscription = app(SubscriptionService::class)->statusFor($landlord->id);
        $originalPeriod = $subscription->currentCoveragePeriod();

        $result = $payments->upgradeNow($landlord, $basic, $admin);
        $this->assertTrue($result['requires_payment']);

        $payments->cancelPaymentRequest($result['payment'], $landlord);

        $this->assertEquals('cancelled', $result['payment']->fresh()->status);

        $originalPeriod->refresh();
        $this->assertNull($originalPeriod->superseded_at);

        $subscription->refresh();
        $this->assertEquals($starter->id, $subscription->subscription_plan_id);
        $this->assertEquals('0.00', app(CreditLedgerService::class)->balance($landlord->id));
    }

    public function test_a_rejected_upgrade_payment_leaves_the_original_coverage_completely_untouched(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('upgrade-rejected@test.test');
        $admin = $this->admin();
        $starter = $this->planFor('starter');
        $basic = $this->planFor('basic');

        $payments = app(SubscriptionPaymentService::class);
        $starterRequest = $payments->createPaymentRequest($landlord, $starter);
        $payments->submitTransactionReference($starterRequest, 'STARTER003', $landlord);
        $payments->verify($starterRequest, $admin);

        $subscription = app(SubscriptionService::class)->statusFor($landlord->id);
        $originalPeriod = $subscription->currentCoveragePeriod();

        $result = $payments->upgradeNow($landlord, $basic, $admin);
        $payments->submitTransactionReference($result['payment'], 'BASICUP003', $landlord);
        $payments->reject($result['payment'], 'Receipt could not be confirmed.', $admin);

        $this->assertEquals('rejected', $result['payment']->fresh()->status);
        $this->assertNull($result['payment']->fresh()->activated_at);

        $originalPeriod->refresh();
        $this->assertNull($originalPeriod->superseded_at);

        $subscription->refresh();
        $this->assertEquals($starter->id, $subscription->subscription_plan_id);
        $this->assertEquals('0.00', app(CreditLedgerService::class)->balance($landlord->id));
    }

    public function test_upgrading_while_a_plan_change_is_already_scheduled_is_rejected(): void
    {
        $this->seed();
        $landlord = $this->freshLandlord('upgrade-pending-change@test.test');
        $admin = $this->admin();
        $basic = $this->planFor('basic');

        $subscription = app(SubscriptionService::class)->statusFor($landlord->id);
        $subscription->update([
            'pending_plan_id' => $basic->id,
            'pending_change_type' => 'downgrade',
            'pending_change_effective_at' => now()->addDays(10),
            'pending_change_requested_at' => now(),
            'pending_change_requested_by' => $admin->id,
        ]);

        $this->expectException(\InvalidArgumentException::class);
        app(SubscriptionPaymentService::class)->upgradeNow($landlord, $basic, $admin);
    }
}
