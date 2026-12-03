<?php

namespace Tests\Feature;

use App\Models\MpesaTransaction;
use App\Models\Setting;
use App\Models\SmsWalletEntry;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\SmsWalletService;
use App\Services\SubscriptionPaymentService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Promoted from a pre-Paystack audit temp file — the controlled financial-
 * integrity scenario: an isolated test landlord buys SMS credit (KSh 500)
 * and a subscription (KSh 1,000), both verified via mocked payment, then a
 * duplicate callback is replayed for each. Guards against double-counting
 * and cross-product contamination between the two shared-gateway products.
 */
class ControlledSmsSubscriptionReconciliationScenarioTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_controlled_1500_ksh_scenario(): void
    {
        $this->seed(RoleSeeder::class);
        $landlord = User::factory()->create();
        $landlord->assignRole('landlord');

        Setting::set('mpesa_consumer_key', 'audit-key');
        Setting::setEncrypted('mpesa_consumer_secret', 'audit-secret');
        Setting::set('mpesa_shortcode', '174379');
        Setting::setEncrypted('mpesa_passkey', 'audit-passkey');
        Setting::setEncrypted('mpesa_callback_secret', 'audit-cb-secret-1234567890');
        Setting::set('mpesa_callback_domain', 'https://audit.ngrok-free.app');

        $plan = SubscriptionPlan::create(['name' => 'Audit Plan', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);

        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake', 'expires_in' => 3599]),
            '*/mpesa/stkpush/v1/processrequest' => Http::sequence()
                ->push(['MerchantRequestID' => 'm-sms', 'CheckoutRequestID' => 'audit-sms-cr', 'ResponseCode' => '0'])
                ->push(['MerchantRequestID' => 'm-sub', 'CheckoutRequestID' => 'audit-sub-cr', 'ResponseCode' => '0']),
        ]);

        // --- SMS top-up: KSh 500, verified via mocked callback ---
        app(SmsWalletService::class)->initiateTopUp($landlord->id, $landlord->id, '0712345678', 500);
        $this->postJson(route('mpesa.callback', ['token' => 'audit-cb-secret-1234567890']), $this->callbackPayload('audit-sms-cr', 500, 'AUDITSMS001'))->assertOk();

        // --- Subscription purchase: KSh 1,000, verified via mocked callback ---
        app(SubscriptionPaymentService::class)->initiateStkPaymentRequest($landlord, $plan, '0712345678');
        $this->postJson(route('mpesa.callback', ['token' => 'audit-cb-secret-1234567890']), $this->callbackPayload('audit-sub-cr', 1000, 'AUDITSUB001'))->assertOk();

        // --- Duplicate callback replay for BOTH — must change nothing ---
        $this->postJson(route('mpesa.callback', ['token' => 'audit-cb-secret-1234567890']), $this->callbackPayload('audit-sms-cr', 500, 'AUDITSMS001'))->assertOk();
        $this->postJson(route('mpesa.callback', ['token' => 'audit-cb-secret-1234567890']), $this->callbackPayload('audit-sub-cr', 1000, 'AUDITSUB001'))->assertOk();

        // --- Evidence: actual DB state ---
        $smsCollections = (float) MpesaTransaction::where('purpose', 'sms_topup')->where('status', 'success')->sum('amount');
        $subscriptionCollections = app(SubscriptionPaymentService::class)->verifiedRevenue();
        $walletBalance = app(SmsWalletService::class)->balance($landlord->id);
        $subscriptionPaymentRows = SubscriptionPayment::where('user_id', $landlord->id)->where('status', 'verified')->count();
        $smsCreditRows = SmsWalletEntry::where('landlord_id', $landlord->id)->where('type', 'credit')->count();

        fwrite(STDERR, "\n--- AUDIT CONTROLLED SCENARIO EVIDENCE ---\n");
        fwrite(STDERR, "SMS collections (sum of successful sms_topup MpesaTransactions): KSh {$smsCollections}\n");
        fwrite(STDERR, "Subscription collections (verifiedRevenue()): KSh {$subscriptionCollections}\n");
        fwrite(STDERR, "SMS wallet balance for landlord: KSh {$walletBalance}\n");
        fwrite(STDERR, "Verified SubscriptionPayment rows: {$subscriptionPaymentRows} (must be 1, not 2, despite the duplicate callback)\n");
        fwrite(STDERR, "SmsWalletEntry credit rows: {$smsCreditRows} (must be 1, not 2, despite the duplicate callback)\n");
        fwrite(STDERR, "Total verified collections: KSh ".($smsCollections + $subscriptionCollections)."\n");
        fwrite(STDERR, "--- END EVIDENCE ---\n");

        $this->assertEquals(500.0, $smsCollections);
        $this->assertEquals(1000.0, $subscriptionCollections);
        $this->assertEquals(500.0, $walletBalance);
        $this->assertEquals(1500.0, $smsCollections + $subscriptionCollections);
        $this->assertEquals(1, $subscriptionPaymentRows, 'Duplicate callback must not create a second verified subscription payment.');
        $this->assertEquals(1, $smsCreditRows, 'Duplicate callback must not double-credit the SMS wallet.');

        // Tenant rent must never appear in either total.
        $this->assertEquals(0, MpesaTransaction::whereNotIn('purpose', ['sms_topup', 'subscription_payment'])->where('landlord_id', $landlord->id)->count());
    }

    private function callbackPayload(string $checkoutId, float $amount, string $receipt): array
    {
        return [
            'Body' => ['stkCallback' => [
                'MerchantRequestID' => 'merchant-'.$checkoutId, 'CheckoutRequestID' => $checkoutId, 'ResultCode' => 0,
                'ResultDesc' => 'Success',
                'CallbackMetadata' => ['Item' => [
                    ['Name' => 'Amount', 'Value' => $amount],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt],
                    ['Name' => 'TransactionDate', 'Value' => 20261201120000],
                ]],
            ]],
        ];
    }
}
