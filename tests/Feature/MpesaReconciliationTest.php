<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\MpesaTransaction;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Covers two audit findings: (A5) a failed/cancelled M-Pesa callback never
 * notified anyone — the tenant only found out if their own tab was still
 * open polling. (A6) a transaction whose callback never arrived at all sat
 * 'pending' forever; the client-side 3-minute timeout only gives up
 * locally, it never actually asks Safaricom what happened. Fixed with a
 * scheduled command (mpesa:reconcile-pending) that queries Safaricom's STK
 * status endpoint directly for anything stuck, and a shared
 * MpesaCallbackController::processResult() so a result discovered that way
 * is applied through the exact same idempotency/locking path a real
 * callback would use.
 */
class MpesaReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function configureMpesa(): void
    {
        config([
            'services.mpesa.consumer_key' => 'test-key',
            'services.mpesa.consumer_secret' => 'test-secret',
            'services.mpesa.shortcode' => '174379',
            'services.mpesa.passkey' => 'test-passkey',
            'services.mpesa.callback_url' => 'https://example.test/mpesa/callback',
            'services.mpesa.callback_secret' => 'test-callback-secret',
        ]);

        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3599]),
        ]);
    }

    public function test_a_cancelled_callback_notifies_the_tenant(): void
    {
        $this->seed();
        $tenancy = Tenancy::active()->with('tenant')->firstOrFail();
        $user = User::factory()->create();
        $user->syncRoles(['tenant']);
        $tenancy->tenant->update(['user_id' => $user->id]);

        $transaction = MpesaTransaction::create([
            'tenancy_id' => $tenancy->id,
            'initiated_by' => $user->id,
            'phone' => '254712345678',
            'amount' => 5000,
            'checkout_request_id' => 'checkout-cancel-notify-1',
            'status' => 'pending',
        ]);

        config(['services.mpesa.callback_secret' => 'test-callback-secret']);

        $this->postJson(route('mpesa.callback', ['token' => 'test-callback-secret']), [
            'Body' => [
                'stkCallback' => [
                    'MerchantRequestID' => 'merchant-x',
                    'CheckoutRequestID' => 'checkout-cancel-notify-1',
                    'ResultCode' => 1032,
                    'ResultDesc' => 'Request cancelled by user',
                ],
            ],
        ])->assertOk();

        $this->assertTrue(
            AppNotification::where('notifiable_type', $tenancy->tenant->getMorphClass())
                ->where('notifiable_id', $tenancy->tenant->id)
                ->where('event_type', 'rent_payment_failed')
                ->exists()
        );

        $transaction->refresh();
        $this->assertEquals('cancelled', $transaction->status);
    }

    public function test_reconciliation_resolves_a_stuck_transaction_the_query_reports_as_failed(): void
    {
        $this->configureMpesa();
        $this->seed();
        $tenancy = Tenancy::active()->with('tenant')->firstOrFail();

        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3599]),
            '*/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'CheckoutRequestID' => 'checkout-reconcile-failed-1',
                'ResultCode' => 1,
                'ResultDesc' => 'The balance on the customer\'s account is insufficient.',
            ]),
        ]);

        $transaction = MpesaTransaction::create([
            'tenancy_id' => $tenancy->id,
            'initiated_by' => User::factory()->create()->id,
            'phone' => '254712345678',
            'amount' => 5000,
            'checkout_request_id' => 'checkout-reconcile-failed-1',
            'status' => 'pending',
                    ]);
        $transaction->forceFill(['created_at' => now()->subMinutes(5)])->save();

        $this->artisan('mpesa:reconcile-pending')->assertExitCode(0);

        $transaction->refresh();
        $this->assertEquals('failed', $transaction->status);
        $this->assertTrue(
            AppNotification::where('notifiable_type', $tenancy->tenant->getMorphClass())
                ->where('notifiable_id', $tenancy->tenant->id)
                ->where('event_type', 'rent_payment_failed')
                ->exists()
        );
    }

    public function test_reconciliation_flags_a_missed_successful_callback_for_manual_verification_instead_of_crediting(): void
    {
        $this->configureMpesa();
        $this->seed();
        $tenancy = Tenancy::active()->with('tenant', 'house.block.property')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;

        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3599]),
            '*/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'CheckoutRequestID' => 'checkout-reconcile-missed-1',
                'ResultCode' => 0,
                'ResultDesc' => 'The service request is processed successfully.',
            ]),
        ]);

        $paymentCountBefore = \App\Models\Payment::where('tenancy_id', $tenancy->id)->count();

        $transaction = MpesaTransaction::create([
            'tenancy_id' => $tenancy->id,
            'initiated_by' => User::factory()->create()->id,
            'phone' => '254712345678',
            'amount' => 5000,
            'checkout_request_id' => 'checkout-reconcile-missed-1',
            'status' => 'pending',
        ]);
        $transaction->forceFill(['created_at' => now()->subMinutes(5)])->save();

        $this->artisan('mpesa:reconcile-pending')->assertExitCode(0);

        $transaction->refresh();
        // Never silently credited — no receipt number exists to record.
        $this->assertNull($transaction->payment_id);
        $this->assertEquals($paymentCountBefore, \App\Models\Payment::where('tenancy_id', $tenancy->id)->count());

        $this->assertTrue(
            AppNotification::where('notifiable_type', $landlord->getMorphClass())
                ->where('notifiable_id', $landlord->id)
                ->where('event_type', 'mpesa_callback_missed')
                ->exists()
        );

        // Previously silent on the tenant's side entirely — if they'd
        // already closed the app, they had no way to know their money may
        // have gone through and that paying again could double-charge them.
        $this->assertTrue(
            AppNotification::where('notifiable_type', $tenancy->tenant->getMorphClass())
                ->where('notifiable_id', $tenancy->tenant->id)
                ->where('event_type', 'mpesa_payment_needs_verification')
                ->exists()
        );
    }

    /**
     * Phase 4 audit, Finding 4: a transaction Safaricom has no answer for at
     * all, even after 10+ minutes, is no longer written off as 'timeout' —
     * that used to make MpesaCallbackController::processResult() treat it
     * as already-finished and silently discard a genuinely late callback.
     * It now stays 'pending' (still eligible for that late callback, or a
     * later query) and is escalated for manual verification instead —
     * tracked entirely through investigation_outcome, not status.
     */
    public function test_reconciliation_escalates_a_transaction_safaricom_has_no_answer_for_after_ten_minutes(): void
    {
        $this->configureMpesa();
        $this->seed();
        $tenancy = Tenancy::active()->with('tenant', 'house.block.property')->firstOrFail();

        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3599]),
            '*/mpesa/stkpushquery/v1/query' => Http::response([], 500),
        ]);

        $transaction = MpesaTransaction::create([
            'tenancy_id' => $tenancy->id,
            'initiated_by' => User::factory()->create()->id,
            'phone' => '254712345678',
            'amount' => 5000,
            'checkout_request_id' => 'checkout-reconcile-timeout-1',
            'status' => 'pending',
                    ]);
        $transaction->forceFill(['created_at' => now()->subMinutes(11)])->save();

        $this->artisan('mpesa:reconcile-pending')->assertExitCode(0);

        $transaction->refresh();
        $this->assertEquals('pending', $transaction->status, 'Must stay unresolved, not a terminal status.');
        $this->assertEquals(\App\Models\MpesaTransaction::OUTCOME_ESCALATED, $transaction->investigation_outcome);
        $this->assertNotNull($transaction->investigated_at);
        $this->assertNull($transaction->investigated_by, 'Automated reconciliation escalates with no admin attached.');

        $this->assertTrue(
            AppNotification::where('notifiable_type', $tenancy->tenant->getMorphClass())
                ->where('notifiable_id', $tenancy->tenant->id)
                ->where('event_type', 'mpesa_payment_needs_verification')
                ->exists()
        );
    }

    public function test_reconciliation_leaves_a_recently_stuck_transaction_alone_when_safaricom_has_no_answer_yet(): void
    {
        $this->configureMpesa();
        $this->seed();
        $tenancy = Tenancy::active()->firstOrFail();

        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3599]),
            '*/mpesa/stkpushquery/v1/query' => Http::response([], 500),
        ]);

        $transaction = MpesaTransaction::create([
            'tenancy_id' => $tenancy->id,
            'initiated_by' => User::factory()->create()->id,
            'phone' => '254712345678',
            'amount' => 5000,
            'checkout_request_id' => 'checkout-reconcile-too-soon-1',
            'status' => 'pending',
                    ]);
        $transaction->forceFill(['created_at' => now()->subMinutes(3)])->save();

        $this->artisan('mpesa:reconcile-pending')->assertExitCode(0);

        $this->assertEquals('pending', $transaction->fresh()->status);
    }

    /**
     * Stage 3-9 item 10 — the exact gap this task found and fixed:
     * PaymentGatewayService::queryStkStatus() used to fall into the
     * tenancy-lookup branch for every purpose except 'sms_topup', which
     * always returns null for a subscription_payment row (it has no
     * tenancy) — so mpesa:reconcile-pending could never actually ask
     * Safaricom about a stuck subscription STK push at all; it just sat
     * 'pending' until the generic 10-minute no-answer escalation. Now
     * routed through the same platform-shortcode branch as sms_topup, so a
     * real provider answer (cancelled here) is actually applied.
     */
    public function test_reconciliation_now_actually_queries_safaricom_for_a_stuck_subscription_payment(): void
    {
        $this->configureMpesa();
        $this->seed();
        $landlord = \App\Models\User::role('landlord')->firstOrFail();
        $plan = \App\Models\SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);
        $payment = app(\App\Services\SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);

        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3599]),
            '*/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'CheckoutRequestID' => 'checkout-reconcile-sub-1',
                'ResultCode' => 1032,
                'ResultDesc' => 'Request cancelled by user.',
            ]),
        ]);

        $transaction = MpesaTransaction::create([
            'tenancy_id' => null,
            'landlord_id' => $landlord->id,
            'initiated_by' => $landlord->id,
            'phone' => '254712345678',
            'amount' => 1000,
            'purpose' => 'subscription_payment',
            'subscription_payment_id' => $payment->id,
            'checkout_request_id' => 'checkout-reconcile-sub-1',
            'status' => 'pending',
        ]);
        $transaction->forceFill(['created_at' => now()->subMinutes(5)])->save();

        $this->artisan('mpesa:reconcile-pending')->assertExitCode(0);

        $this->assertEquals('cancelled', $transaction->fresh()->status);
        $this->assertEquals('pending_submission', $payment->fresh()->status);
    }
}
