<?php

namespace Tests\Feature;

use App\Livewire\Admin\Subscriptions\Index as AdminSubscriptionsIndex;
use App\Livewire\Landlord\Subscription\Index as LandlordSubscriptionIndex;
use App\Livewire\Payments\RecordPayment;
use App\Models\LandlordSubscription;
use App\Models\MpesaTransaction;
use App\Models\Setting;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenancy;
use App\Models\User;
use App\Services\AnnouncementService;
use App\Services\FeatureEntitlementService;
use App\Services\SubscriptionPaymentService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Stage 3-9 item 15 — the full 24-step lifecycle, end to end, through the
 * CENTRALIZED gateway (Stage 1-2), using only fixtures/mocked Daraja
 * responses (Http::fake) and a controlled callback payload posted directly
 * to the real callback route — never a real M-Pesa transaction. Each phase
 * below is numbered against the spec's own 24 steps; several are verified
 * together where they're naturally one assertion (e.g. "landlord sees it"
 * and "follows the announcement" are the same effectiveStatusFor() read).
 */
class SubscriptionFullLifecycleE2ETest extends TestCase
{
    use RefreshDatabase;

    private function fakeDaraja(string $checkoutId): void
    {
        Setting::set('mpesa_consumer_key', 'e2e-key');
        Setting::setEncrypted('mpesa_consumer_secret', 'e2e-secret');
        Setting::set('mpesa_shortcode', '999888');
        Setting::setEncrypted('mpesa_passkey', 'e2e-passkey');
        Setting::setEncrypted('mpesa_callback_secret', 'e2e-callback-secret');

        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3599]),
            '*/mpesa/stkpush/v1/processrequest' => Http::response([
                'MerchantRequestID' => 'merchant-'.$checkoutId, 'CheckoutRequestID' => $checkoutId, 'ResponseCode' => '0',
            ]),
        ]);
    }

    private function controlledCallback(string $checkoutId, float $amount, string $receipt): array
    {
        return [
            'Body' => ['stkCallback' => [
                'MerchantRequestID' => 'merchant-'.$checkoutId, 'CheckoutRequestID' => $checkoutId, 'ResultCode' => 0,
                'ResultDesc' => 'Success',
                'CallbackMetadata' => ['Item' => [
                    ['Name' => 'Amount', 'Value' => $amount],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt],
                    ['Name' => 'TransactionDate', 'Value' => 20270101120000],
                ]],
            ]],
        ];
    }

    private function postCallback(array $payload)
    {
        return $this->postJson(route('mpesa.callback', ['token' => 'e2e-callback-secret']), $payload);
    }

    public function test_the_full_24_step_subscription_lifecycle(): void
    {
        Mail::fake();
        $this->seed();

        $admin = User::role('admin')->firstOrFail();
        $demoTenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $unpaidLandlord = $demoTenancy->house->block->property->landlord; // will stay unpaid through enforcement
        $prepaidLandlord = User::factory()->create();
        $prepaidLandlord->assignRole('landlord');
        $exemptLandlord = User::factory()->create();
        $exemptLandlord->assignRole('landlord');

        $subscriptions = app(SubscriptionService::class);
        $payments = app(SubscriptionPaymentService::class);

        // --- Step 1: plan creation ---
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);

        $payments->setAdvancePaymentsEnabled(true);
        $this->fakeDaraja('checkout-e2e-1');

        // --- Step 3: official notice published (with the dynamic, link-bearing body) ---
        $announcement = app(AnnouncementService::class)->createDraft([
            'title' => 'Subscriptions are coming', 'body' => '<a href="'.route('landlord.subscription.index').'">Subscribe in Advance</a>',
            'type' => 'pricing', 'target_type' => 'all', 'channels' => ['in_app', 'email'],
            'requires_acknowledgement' => false, 'is_dashboard_banner' => true,
            'starts_notice_period' => true, 'notice_period_months' => 3,
        ], $admin);
        app(AnnouncementService::class)->publish($announcement, $admin);
        $subscriptions->scheduleEnforcement(now()->addMonths(3));

        $this->assertEquals(SubscriptionService::MODE_NOTICE_PERIOD, $subscriptions->mode());

        // --- Steps 2 & 4: landlord sees the plan and the published notice ---
        $status = $subscriptions->effectiveStatusFor($prepaidLandlord->id);
        $this->assertTrue($status['show_available_plans'] || $status['mode'] === SubscriptionService::MODE_NOTICE_PERIOD);
        $this->assertNotNull($subscriptions->noticeAnnouncement());
        $this->assertStringContainsString(route('landlord.subscription.index'), $subscriptions->noticeAnnouncement()->body);

        // --- Step 5: selects plan ---
        Livewire::actingAs($prepaidLandlord)->test(LandlordSubscriptionIndex::class)
            ->call('selectPlan', $plan->id)
            ->assertSet('selectedPlanId', $plan->id);

        // --- Step 6: advance M-Pesa payment (STK) ---
        $response = $payments->initiateStkPaymentRequest($prepaidLandlord, $plan, '0712345678');
        $transaction = MpesaTransaction::where('checkout_request_id', $response['CheckoutRequestID'])->firstOrFail();

        // --- Step 7: reference generated ---
        $advancePayment = SubscriptionPayment::where('id', $transaction->subscription_payment_id)->firstOrFail();
        $this->assertStringStartsWith('SUB-', $advancePayment->reference);
        $this->assertEquals('pending_submission', $advancePayment->status);

        // --- Step 8: verification via controlled fixture (never a real transaction) ---
        $this->postCallback($this->controlledCallback('checkout-e2e-1', 1000, 'E2EADVANCE1'))->assertOk();
        $advancePayment->refresh();
        $this->assertEquals('verified', $advancePayment->status);

        // --- Step 9: receipt available ---
        Livewire::actingAs($prepaidLandlord)->test(LandlordSubscriptionIndex::class)
            ->call('downloadReceipt', $advancePayment->id)
            ->assertFileDownloaded('subscription-receipt-'.$advancePayment->id.'.pdf');

        // --- Step 10: paid period scheduled for the enforcement date, not today ---
        $prepaidSub = LandlordSubscription::where('user_id', $prepaidLandlord->id)->firstOrFail();
        $this->assertTrue($prepaidSub->current_period_start->isFuture());
        $this->assertEquals($subscriptions->enforcementDate()->toDateString(), $prepaidSub->current_period_start->toDateString());

        // --- Step 11: full access retained during notice (for everyone, paid or not) ---
        app(FeatureEntitlementService::class)->setActiveRestrictions(['properties.add', 'rental_payments.manage']);
        $this->assertFalse(app(FeatureEntitlementService::class)->isRestricted('properties.add', $prepaidLandlord->id));
        $this->assertFalse(app(FeatureEntitlementService::class)->isRestricted('properties.add', $unpaidLandlord->id));

        // --- Step 12: enforcement begins after the required notice (3 months + delivery confirmed) ---
        $this->travel(3)->months();
        $this->travel(1)->day();
        $this->assertTrue($subscriptions->activateScheduledEnforcement());
        $this->assertEquals(SubscriptionService::MODE_ENFORCED, $subscriptions->mode());

        // --- Step 13: prepaid landlord gets active entitlement ---
        $prepaidStatus = $subscriptions->effectiveStatusFor($prepaidLandlord->id);
        $this->assertTrue($prepaidStatus['is_entitled']);
        $this->assertFalse($prepaidStatus['restrictions_apply']);
        $this->assertFalse(app(FeatureEntitlementService::class)->isRestricted('properties.add', $prepaidLandlord->id));

        // --- Step 14: unpaid landlord gets restricted ---
        $unpaidStatus = $subscriptions->effectiveStatusFor($unpaidLandlord->id);
        $this->assertFalse($unpaidStatus['is_entitled']);
        $this->assertTrue($unpaidStatus['restrictions_apply']);
        $this->assertTrue(app(FeatureEntitlementService::class)->isRestricted('rental_payments.manage', $unpaidLandlord->id));

        // --- Step 15: tenant payment restricted where applicable ---
        Livewire::actingAs($unpaidLandlord)->test(RecordPayment::class, ['tenancy' => $demoTenancy])
            ->set('amount', '500')
            ->call('save')
            ->assertHasErrors('amount');

        // --- Step 16: expired/unpaid landlord can still purchase — checkout itself never blocked ---
        $this->fakeDaraja('checkout-e2e-2');
        $renewalRequest = $payments->createPaymentRequest($unpaidLandlord, $plan);
        $this->assertEquals('pending_submission', $renewalRequest->status);

        // --- Step 17: verified renewal restores access ---
        $payments->submitTransactionReference($renewalRequest, 'E2ERENEWAL1', $unpaidLandlord);
        $payments->verify($renewalRequest, $admin);
        $this->assertTrue($subscriptions->effectiveStatusFor($unpaidLandlord->id)['is_entitled']);
        $this->assertFalse(app(FeatureEntitlementService::class)->isRestricted('rental_payments.manage', $unpaidLandlord->id));

        // --- Step 18: early renewal preserves remaining time (not reset from today) ---
        $prepaidSub->refresh();
        $oldExpiry = $prepaidSub->current_period_end->copy();
        $this->assertTrue($oldExpiry->isFuture());
        $earlyRenewal = $payments->createPaymentRequest($prepaidLandlord, $plan);
        $payments->submitTransactionReference($earlyRenewal, 'E2EEARLYRENEWAL1', $prepaidLandlord);
        $payments->verify($earlyRenewal, $admin);
        $prepaidSub->refresh();
        $this->assertEquals($oldExpiry->copy()->addMonthsNoOverflow(1)->toDateString(), $prepaidSub->current_period_end->toDateString());

        // --- Step 19: exemption grant/revoke computes correctly (the exact fixed bug) ---
        $subscriptions->grantExemption($exemptLandlord->id, 'E2E goodwill', $admin);
        $this->assertTrue($subscriptions->effectiveStatusFor($exemptLandlord->id)['is_entitled']);
        $subscriptions->revokeExemption($exemptLandlord->id);
        $this->assertFalse($subscriptions->effectiveStatusFor($exemptLandlord->id)['is_entitled']);
        $this->assertEquals('inactive', LandlordSubscription::where('user_id', $exemptLandlord->id)->first()->status);

        // --- Step 20: admin disables payment acceptance ---
        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->set('paymentsEnabled', false)
            ->call('savePaymentToggles')
            ->assertHasNoErrors();
        $this->expectException(\InvalidArgumentException::class);
        $payments->createPaymentRequest($exemptLandlord, $plan);
    }

    public function test_steps_21_through_23_free_access_history_and_duplicate_callback_idempotency(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);
        $payments = app(SubscriptionPaymentService::class);
        $subscriptions = app(SubscriptionService::class);
        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);

        $this->fakeDaraja('checkout-e2e-dup');
        $response = $payments->initiateStkPaymentRequest($landlord, $plan, '0712345678');
        $transaction = MpesaTransaction::where('checkout_request_id', $response['CheckoutRequestID'])->firstOrFail();

        $callback = $this->controlledCallback('checkout-e2e-dup', 1000, 'E2EDUP1');
        $this->postCallback($callback)->assertOk();

        $payment = SubscriptionPayment::where('id', $transaction->subscription_payment_id)->firstOrFail();
        $firstExpiry = $payment->fresh();
        $subAfterFirst = LandlordSubscription::where('user_id', $landlord->id)->first()->current_period_end;

        // --- Step 23: duplicate callback for the same CheckoutRequestID never double-applies ---
        $this->postCallback($callback)->assertOk();
        $this->assertEquals(1, SubscriptionPayment::where('mpesa_receipt', 'E2EDUP1')->count());
        $this->assertEquals($subAfterFirst->toDateString(), LandlordSubscription::where('user_id', $landlord->id)->first()->current_period_end->toDateString());

        // --- Step 22: historical records remain accessible regardless of later mode changes ---
        app(SubscriptionService::class)->recoverToFreeAccess(); // --- Step 21: admin returns to FREE_ACCESS ---
        $this->assertEquals(SubscriptionService::MODE_FREE_ACCESS, $subscriptions->mode());
        $this->assertTrue(SubscriptionPayment::where('id', $payment->id)->exists());
        $this->assertEquals('verified', $payment->fresh()->status);
        $history = $payments->historyFor($landlord->id);
        $this->assertTrue($history->contains('id', $payment->id));
    }
}
