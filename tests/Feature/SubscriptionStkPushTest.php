<?php

namespace Tests\Feature;

use App\Livewire\Landlord\Subscription\Index as LandlordSubscriptionIndex;
use App\Models\LandlordSubscription;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\PaymentGatewayService;
use App\Services\SubscriptionPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * STK-push subscription payments — additive to the existing manual-entry
 * path, modelled directly on SmsWalletService's own top-up flow (fixed
 * single destination, same initiate/confirm/fail shape), not on the
 * tenant rent-payment flow's landlord-direct-vs-platform branching.
 */
class SubscriptionStkPushTest extends TestCase
{
    use RefreshDatabase;

    /** Configures the centralized platform gateway (Stage 1-2 item 1) — subscriptions settle into the same shortcode SMS top-ups use, see PaymentGatewayService/SubscriptionPaymentService's docblocks. */
    private function configureStkPaybill(): SubscriptionPlan
    {
        Setting::set('mpesa_consumer_key', 'test-consumer-key');
        Setting::setEncrypted('mpesa_consumer_secret', 'test-consumer-secret');
        Setting::set('mpesa_shortcode', '999111');
        Setting::set('mpesa_shortcode_type', 'paybill');
        Setting::setEncrypted('mpesa_passkey', 'test-subscription-passkey');

        return SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1500, 'currency' => 'KES', 'is_active' => true]);
    }

    private function fakeDaraja(string $checkoutId = 'checkout-sub-1'): void
    {
        config([
            'services.mpesa.consumer_key' => 'test-key', 'services.mpesa.consumer_secret' => 'test-secret',
            'services.mpesa.callback_url' => 'https://example.test/mpesa/callback',
            'services.mpesa.callback_secret' => 'test-callback-secret',
        ]);
        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3599]),
            '*/mpesa/stkpush/v1/processrequest' => Http::response([
                'MerchantRequestID' => 'merchant-'.$checkoutId, 'CheckoutRequestID' => $checkoutId, 'ResponseCode' => '0',
            ]),
        ]);
    }

    private function successCallback(string $checkoutId, float $amount, string $receipt): array
    {
        return [
            'Body' => ['stkCallback' => [
                'MerchantRequestID' => 'merchant-'.$checkoutId, 'CheckoutRequestID' => $checkoutId, 'ResultCode' => 0,
                'ResultDesc' => 'Success',
                'CallbackMetadata' => ['Item' => [
                    ['Name' => 'Amount', 'Value' => $amount],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt],
                    ['Name' => 'TransactionDate', 'Value' => 20260810143000],
                ]],
            ]],
        ];
    }

    public function test_stk_push_cannot_be_offered_without_the_subscription_passkey_configured(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        Setting::set('mpesa_shortcode', '999111');
        Setting::set('mpesa_shortcode_type', 'paybill');
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1500, 'currency' => 'KES', 'is_active' => true]);

        $this->assertFalse(app(SubscriptionPaymentService::class)->stkPushConfigured());

        $this->expectException(\RuntimeException::class);
        app(SubscriptionPaymentService::class)->initiateStkPaymentRequest($landlord, $plan, '0712345678');
    }

    public function test_initiating_stk_push_uses_the_subscription_paybill_shortcode_and_passkey_not_any_other(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = $this->configureStkPaybill();
        $this->fakeDaraja();

        app(SubscriptionPaymentService::class)->initiateStkPaymentRequest($landlord, $plan, '0712345678');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'stkpush') && $request['BusinessShortCode'] === '999111';
        });

        $transaction = MpesaTransaction::where('purpose', 'subscription_payment')->first();
        $this->assertNotNull($transaction);
        $this->assertEquals($landlord->id, $transaction->landlord_id);
        $this->assertNull($transaction->tenancy_id);
        $this->assertNotNull($transaction->subscription_payment_id);
    }

    public function test_a_successful_stk_callback_auto_activates_the_subscription(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = $this->configureStkPaybill();
        $this->fakeDaraja('checkout-sub-success');

        app(SubscriptionPaymentService::class)->initiateStkPaymentRequest($landlord, $plan, '0712345678');
        $transaction = MpesaTransaction::where('purpose', 'subscription_payment')->firstOrFail();
        $payment = SubscriptionPayment::findOrFail($transaction->subscription_payment_id);

        $this->postJson(route('mpesa.callback', ['token' => 'test-callback-secret']), $this->successCallback('checkout-sub-success', 1500, 'SUBOK0001'))
            ->assertOk();

        $payment->refresh();
        $this->assertEquals('verified', $payment->status);
        $this->assertEquals('SUBOK0001', $payment->mpesa_receipt);
        // Auto-verified: never attributed to an admin.
        $this->assertNull($payment->verified_by);
        $this->assertTrue($payment->verifiedAutomatically());

        $subscription = LandlordSubscription::where('user_id', $landlord->id)->first();
        $this->assertEquals('active', $subscription->status);
        $this->assertTrue($subscription->hasCurrentEntitlement());
    }

    public function test_a_cancelled_stk_push_leaves_the_subscription_untouched_and_visible_as_failed(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = $this->configureStkPaybill();
        $this->fakeDaraja('checkout-sub-cancel');

        app(SubscriptionPaymentService::class)->initiateStkPaymentRequest($landlord, $plan, '0712345678');
        $transaction = MpesaTransaction::where('purpose', 'subscription_payment')->firstOrFail();
        $payment = SubscriptionPayment::findOrFail($transaction->subscription_payment_id);

        $this->postJson(route('mpesa.callback', ['token' => 'test-callback-secret']), [
            'Body' => ['stkCallback' => [
                'MerchantRequestID' => 'm-1', 'CheckoutRequestID' => 'checkout-sub-cancel',
                'ResultCode' => 1032, 'ResultDesc' => 'Request cancelled by user',
            ]],
        ])->assertOk();

        $transaction->refresh();
        $payment->refresh();

        $this->assertEquals('cancelled', $transaction->status);
        $this->assertEquals('pending_submission', $payment->status);
        $this->assertNull(LandlordSubscription::where('user_id', $landlord->id)->first()?->current_period_end);
    }

    public function test_a_duplicate_callback_for_the_same_checkout_request_id_does_not_double_activate(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = $this->configureStkPaybill();
        $this->fakeDaraja('checkout-sub-dup');

        app(SubscriptionPaymentService::class)->initiateStkPaymentRequest($landlord, $plan, '0712345678');
        $transaction = MpesaTransaction::where('purpose', 'subscription_payment')->firstOrFail();
        $payment = SubscriptionPayment::findOrFail($transaction->subscription_payment_id);

        $callback = $this->successCallback('checkout-sub-dup', 1500, 'SUBDUP0001');

        $this->postJson(route('mpesa.callback', ['token' => 'test-callback-secret']), $callback)->assertOk();
        $firstActivatedAt = $payment->refresh()->verified_at;

        // Safaricom (or a network retry) redelivers the exact same callback.
        $this->postJson(route('mpesa.callback', ['token' => 'test-callback-secret']), $callback)->assertOk();

        $payment->refresh();
        $this->assertEquals($firstActivatedAt->toDateTimeString(), $payment->verified_at->toDateTimeString());
        $this->assertEquals(1, SubscriptionPayment::where('mpesa_receipt', 'SUBDUP0001')->count());

        $subscription = LandlordSubscription::where('user_id', $landlord->id)->first();
        // current_period_end must not have been pushed out twice.
        $this->assertEqualsWithDelta($plan->price > 0 ? now()->addMonth()->timestamp : 0, $subscription->current_period_end->timestamp, 86400);
    }

    public function test_the_manual_code_entry_path_still_requires_admin_verification_and_is_unaffected(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        $plan = $this->configureStkPaybill();

        // Manual path: no STK push at all, no MpesaTransaction involved.
        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($request, 'MANUAL0001', $landlord);

        $this->assertEquals('submitted', $request->fresh()->status);
        $this->assertNull(LandlordSubscription::where('user_id', $landlord->id)->first()?->current_period_end);

        app(SubscriptionPaymentService::class)->verify($request, $admin);

        $request->refresh();
        $this->assertEquals('verified', $request->status);
        $this->assertEquals($admin->id, $request->verified_by);
        $this->assertFalse($request->verifiedAutomatically());
        $this->assertTrue(LandlordSubscription::where('user_id', $landlord->id)->first()->hasCurrentEntitlement());
    }

    public function test_subscription_stk_payments_never_touch_the_rent_payment_table(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = $this->configureStkPaybill();
        $this->fakeDaraja('checkout-sub-separate');

        // The seeded demo portfolio already has its own historical rent
        // Payment rows — this checks the subscription STK flow adds none
        // of its own, not that the table starts empty.
        $paymentsBefore = Payment::count();

        app(SubscriptionPaymentService::class)->initiateStkPaymentRequest($landlord, $plan, '0712345678');
        $this->postJson(route('mpesa.callback', ['token' => 'test-callback-secret']), $this->successCallback('checkout-sub-separate', 1500, 'SUBSEP0001'))
            ->assertOk();

        $this->assertEquals($paymentsBefore, Payment::count());
        $this->assertDatabaseMissing('payments', ['reference_number' => 'SUBSEP0001']);
    }

    public function test_the_landlord_subscription_page_offers_stk_push_only_once_configured(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        app(\App\Services\FeatureEntitlementService::class)->setActiveRestrictions(['properties.add']);
        \App\Models\Setting::set('subscription_mode', \App\Services\SubscriptionService::MODE_ENFORCED);
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1500, 'currency' => 'KES', 'is_active' => true]);

        // Checkout summary (and its payment-method choices) only appears
        // once a plan is selected (Stage 3-9 item 3's checkout flow).
        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->call('selectPlan', $plan->id)
            ->assertDontSee('Pay Now (STK Push)');

        $this->configureStkPaybill();

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->call('selectPlan', $plan->id)
            ->assertSee('Pay Now (STK Push)');
    }

    public function test_initiating_stk_push_from_the_landlord_page_creates_a_pending_transaction(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        app(\App\Services\FeatureEntitlementService::class)->setActiveRestrictions(['properties.add']);
        \App\Models\Setting::set('subscription_mode', \App\Services\SubscriptionService::MODE_ENFORCED);
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);
        $plan = $this->configureStkPaybill();
        $this->fakeDaraja('checkout-sub-livewire');

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->set('stkPhone', '0712345678')
            ->call('payViaStkPush', $plan->id)
            ->assertHasNoErrors();

        $this->assertDatabaseHas('mpesa_transactions', ['purpose' => 'subscription_payment', 'landlord_id' => $landlord->id, 'status' => 'pending']);
    }
}
