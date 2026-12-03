<?php

namespace Tests\Feature;

use App\Models\MpesaTransaction;
use App\Models\Setting;
use App\Models\User;
use App\Services\PaymentGatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Promoted from a pre-Paystack audit temp file — PaymentGatewayService::readinessState() must never report "operational" from OAuth auth success alone; only a real completed platform payment earns that label. */
class PaymentGatewayReadinessStateTest extends TestCase
{
    use RefreshDatabase;

    private function configureFullCredentials(): void
    {
        Setting::set('mpesa_consumer_key', 'audit-key');
        Setting::setEncrypted('mpesa_consumer_secret', 'audit-secret');
        Setting::set('mpesa_shortcode', '999111');
        Setting::setEncrypted('mpesa_passkey', 'audit-passkey');
        Setting::setEncrypted('mpesa_callback_secret', 'audit-callback-secret-1234567890');
        Setting::set('mpesa_callback_domain', 'https://audit.ngrok-free.app');
    }

    public function test_not_configured_when_nothing_is_set(): void
    {
        $this->assertEquals('not_configured', app(PaymentGatewayService::class)->readinessState()['state']);
    }

    public function test_disabled_overrides_everything_else(): void
    {
        $this->configureFullCredentials();
        app(PaymentGatewayService::class)->setPlatformEnabled(false);
        $this->assertEquals('disabled', app(PaymentGatewayService::class)->readinessState()['state']);
    }

    public function test_a_successful_oauth_test_alone_never_claims_operational(): void
    {
        $this->configureFullCredentials();
        Http::fake(['*/oauth/v1/generate*' => Http::response(['access_token' => 'fake', 'expires_in' => 3599])]);

        app(PaymentGatewayService::class)->testPlatformConnection();

        $state = app(PaymentGatewayService::class)->readinessState()['state'];
        $this->assertNotEquals('operational', $state, 'A successful OAuth test alone must never be reported as "operational" — that requires evidence of a real completed payment.');
        $this->assertEquals('ready_sandbox', $state);
    }

    public function test_operational_requires_a_real_completed_platform_payment(): void
    {
        $this->configureFullCredentials();
        $landlord = User::factory()->create();
        MpesaTransaction::create([
            'tenancy_id' => null, 'landlord_id' => $landlord->id, 'initiated_by' => $landlord->id, 'phone' => '254712345678',
            'amount' => 50, 'purpose' => 'sms_topup', 'status' => 'success', 'checkout_request_id' => 'audit-cr-1',
        ]);

        $this->assertEquals('operational', app(PaymentGatewayService::class)->readinessState()['state']);
    }
}
