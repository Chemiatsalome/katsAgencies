<?php

namespace Tests\Feature;

use App\Models\LandlordSetting;
use App\Models\Setting;
use App\Models\User;
use App\Services\PaymentGatewayService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Pre-Paystack audit, Finding H-5.3-1 — fixed. These tests call
 * PaymentGatewayService::initiateStkPush() DIRECTLY (never through
 * PayRent/PayDeposit), proving the routing guard is real at the service
 * layer and doesn't merely rely on a caller checking first.
 */
class PaymentRoutingServiceLevelGuardTest extends TestCase
{
    use RefreshDatabase;

    private function configurePlatform(): void
    {
        Setting::set('mpesa_consumer_key', 'test-key');
        Setting::setEncrypted('mpesa_consumer_secret', 'test-secret');
        Setting::set('mpesa_shortcode', '174379');
        Setting::setEncrypted('mpesa_passkey', 'platform-passkey');
        Setting::setEncrypted('mpesa_callback_secret', 'test-callback-secret-1234567890');
        Setting::set('mpesa_callback_domain', 'https://example.ngrok-free.app');
    }

    private function makeLandlord(): User
    {
        $this->seed(RoleSeeder::class);
        $landlord = User::factory()->create();
        $landlord->assignRole('landlord');

        return $landlord;
    }

    public function test_a_manual_collection_landlord_is_rejected_never_routed_to_the_platform_shortcode(): void
    {
        $landlord = $this->makeLandlord();
        LandlordSetting::set($landlord->id, 'collection_method', 'manual');
        $this->configurePlatform(); // Platform fully configured and enabled — must still never be used for rent.

        Http::fake(); // Nothing should ever be sent.

        $this->expectException(RuntimeException::class);

        try {
            app(PaymentGatewayService::class)->initiateStkPush($landlord->id, '0712345678', 1000, 'REF1', 'Rent');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_a_landlord_still_on_the_legacy_discontinued_platform_value_is_rejected_never_routed_to_the_platform_shortcode(): void
    {
        $landlord = $this->makeLandlord();
        LandlordSetting::set($landlord->id, 'collection_method', 'platform'); // Legacy value — no longer selectable, but may still exist from before.
        $this->configurePlatform();

        Http::fake();

        $this->expectException(RuntimeException::class);

        try {
            app(PaymentGatewayService::class)->initiateStkPush($landlord->id, '0712345678', 1000, 'REF2', 'Rent');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_a_direct_landlord_with_missing_credentials_is_rejected_never_falls_back_to_platform(): void
    {
        $landlord = $this->makeLandlord();
        LandlordSetting::set($landlord->id, 'collection_method', 'direct');
        // Deliberately no payout_shortcode/passkey set.
        $this->configurePlatform();

        Http::fake();

        $this->expectException(RuntimeException::class);

        try {
            app(PaymentGatewayService::class)->initiateStkPush($landlord->id, '0712345678', 1000, 'REF3', 'Rent');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_a_direct_landlord_previously_marked_broken_is_rejected_never_falls_back_to_platform(): void
    {
        $landlord = $this->makeLandlord();
        LandlordSetting::set($landlord->id, 'collection_method', 'direct');
        LandlordSetting::set($landlord->id, 'payout_shortcode', '555222');
        LandlordSetting::setEncrypted($landlord->id, 'mpesa_passkey', 'landlord-passkey');
        app(PaymentGatewayService::class)->markDirectCollectionError($landlord->id);
        $this->configurePlatform();

        Http::fake();

        $this->expectException(RuntimeException::class);

        try {
            app(PaymentGatewayService::class)->initiateStkPush($landlord->id, '0712345678', 1000, 'REF4', 'Rent');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_a_genuinely_direct_authorized_landlord_still_routes_through_their_own_shortcode(): void
    {
        $landlord = $this->makeLandlord();
        LandlordSetting::set($landlord->id, 'collection_method', 'direct');
        LandlordSetting::set($landlord->id, 'payout_shortcode', '555222');
        LandlordSetting::setEncrypted($landlord->id, 'mpesa_passkey', 'landlord-passkey');
        $this->configurePlatform(); // Even with platform configured, direct must route to the landlord's OWN shortcode.

        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake', 'expires_in' => 3599]),
            '*/mpesa/stkpush/v1/processrequest' => Http::response(['MerchantRequestID' => 'm', 'CheckoutRequestID' => 'c', 'ResponseCode' => '0']),
        ]);

        app(PaymentGatewayService::class)->initiateStkPush($landlord->id, '0712345678', 1000, 'REF5', 'Rent');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'stkpush') && $request['BusinessShortCode'] === '555222');
    }

    public function test_disabling_the_platform_gateway_never_affects_a_direct_landlords_own_rent_collection(): void
    {
        $landlord = $this->makeLandlord();
        LandlordSetting::set($landlord->id, 'collection_method', 'direct');
        LandlordSetting::set($landlord->id, 'payout_shortcode', '555222');
        LandlordSetting::setEncrypted($landlord->id, 'mpesa_passkey', 'landlord-passkey');
        $this->configurePlatform();

        $gateway = app(PaymentGatewayService::class);
        $gateway->setPlatformEnabled(false);

        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake', 'expires_in' => 3599]),
            '*/mpesa/stkpush/v1/processrequest' => Http::response(['MerchantRequestID' => 'm', 'CheckoutRequestID' => 'c', 'ResponseCode' => '0']),
        ]);

        $gateway->initiateStkPush($landlord->id, '0712345678', 1000, 'REF6', 'Rent');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'stkpush') && $request['BusinessShortCode'] === '555222');
    }

    /** SMS wallet top-ups must be entirely unaffected by this change — a different method, deliberately never routed through the rent-specific guard above. */
    public function test_sms_wallet_top_ups_are_unaffected_and_still_use_the_platform_shortcode(): void
    {
        $this->configurePlatform();

        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake', 'expires_in' => 3599]),
            '*/mpesa/stkpush/v1/processrequest' => Http::response(['MerchantRequestID' => 'm', 'CheckoutRequestID' => 'c', 'ResponseCode' => '0']),
        ]);

        app(PaymentGatewayService::class)->initiatePlatformStkPush('0712345678', 100, 'SMSWALLET', 'SMS Credit');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'stkpush') && $request['BusinessShortCode'] === '174379');
    }

    /** Subscription purchases must be entirely unaffected by this change. */
    public function test_subscription_payments_are_unaffected_and_still_use_the_platform_shortcode(): void
    {
        $this->configurePlatform();

        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake', 'expires_in' => 3599]),
            '*/mpesa/stkpush/v1/processrequest' => Http::response(['MerchantRequestID' => 'm', 'CheckoutRequestID' => 'c', 'ResponseCode' => '0']),
        ]);

        app(PaymentGatewayService::class)->initiateSubscriptionStkPush('0712345678', 1000, 'SUB-TEST', 'Kats Subscription');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'stkpush') && $request['BusinessShortCode'] === '174379');
    }
}
