<?php

namespace Tests\Feature;

use App\Livewire\Landlord\Dashboard;
use App\Livewire\Settings\Index as SettingsIndex;
use App\Livewire\Tenant\PayRent;
use App\Models\LandlordSetting;
use App\Models\Manager;
use App\Models\MpesaTransaction;
use App\Models\Tenancy;
use App\Models\User;
use App\Services\PaymentGatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class PaymentMethodOnboardingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * DatabaseSeeder grandfathers its demo landlord past onboarding (they
     * come out of the portfolio seeders with real properties/tenants/
     * payments already — the same real-world signal the production backfill
     * migration uses), the same way an actual established landlord would
     * be. Onboarding itself still needs something to test against, so
     * these tests explicitly put the seeded landlord back into "hasn't
     * decided yet" — simulating a brand new signup rather than relying on
     * $this->seed()'s default, which deliberately represents the opposite.
     */
    private function resetToUnconfirmed(int $landlordId): void
    {
        LandlordSetting::forget($landlordId, 'collection_method_confirmed_at');
        LandlordSetting::forget($landlordId, 'collection_method');
        LandlordSetting::forget($landlordId, 'direct_collection_status');

        // DatabaseSeeder now grandfathers every demo landlord onto 'direct'
        // with a fake shortcode/passkey already on file (see its own
        // comment) so the wider M-Pesa test suite keeps a working payment
        // path without each test configuring one itself — a genuinely new
        // signup has none of that, so it's cleared here too, not just the
        // three keys above.
        LandlordSetting::forget($landlordId, 'payout_shortcode_type');
        LandlordSetting::forget($landlordId, 'payout_shortcode');
        LandlordSetting::forget($landlordId, 'mpesa_passkey');
    }

    public function test_a_freshly_seeded_landlord_is_not_confirmed_and_defaults_to_manual(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $this->resetToUnconfirmed($landlord->id);
        $gateway = app(PaymentGatewayService::class);

        $this->assertFalse($gateway->isCollectionMethodConfirmed($landlord->id));
        $this->assertEquals('manual', $gateway->collectionMethod($landlord->id));
        $this->assertNull($gateway->collectionModeFor($landlord->id));
    }

    public function test_dashboard_shows_the_onboarding_banner_until_confirmed(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $this->resetToUnconfirmed($landlord->id);

        Livewire::actingAs($landlord)
            ->test(Dashboard::class)
            ->assertSee('Set up how you collect rent');

        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');

        Livewire::actingAs($landlord)
            ->test(Dashboard::class)
            ->assertDontSee('Set up how you collect rent');
    }

    public function test_direct_url_access_to_a_payment_dependent_page_redirects_to_settings_when_unconfirmed(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $this->resetToUnconfirmed($landlord->id);

        $this->actingAs($landlord)
            ->get(route('manage.rent-charges.index'))
            ->assertRedirect(route('manage.settings.index', ['tab' => 'payout']));

        $this->actingAs($landlord)
            ->get(route('manage.arrears.index'))
            ->assertRedirect(route('manage.settings.index', ['tab' => 'payout']));

        $this->actingAs($landlord)
            ->get(route('landlord.payouts.index'))
            ->assertRedirect(route('manage.settings.index', ['tab' => 'payout']));

        // Property and team management are gated too — the onboarding
        // banner's own copy ("Before you start managing your properties…")
        // only holds if trying to add/manage a property is actually
        // stopped by it, not just rent-specific pages.
        $this->actingAs($landlord)
            ->get(route('manage.properties.index'))
            ->assertRedirect(route('manage.settings.index', ['tab' => 'payout']));
        $this->actingAs($landlord)
            ->get(route('manage.properties.create'))
            ->assertRedirect(route('manage.settings.index', ['tab' => 'payout']));
        $this->actingAs($landlord)
            ->get(route('manage.managers.index'))
            ->assertRedirect(route('manage.settings.index', ['tab' => 'payout']));

        // Tenancy, maintenance, documents etc. stay reachable — onboarding
        // only gates rent collection and what it takes to start running a
        // property (properties/units and who manages them).
        $this->actingAs($landlord)->get(route('manage.tenants.index'))->assertOk();
        $this->actingAs($landlord)->get(route('manage.expenses.index'))->assertOk();
    }

    public function test_confirming_a_collection_method_through_settings_unblocks_the_gated_pages(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)
            ->test(SettingsIndex::class)
            ->set('collection_method', 'manual')
            ->call('saveCollectionMethod')
            ->assertHasNoErrors();

        $this->assertTrue(app(PaymentGatewayService::class)->isCollectionMethodConfirmed($landlord->id));
        $this->assertEquals('manual', LandlordSetting::get($landlord->id, 'collection_method'));

        $this->actingAs($landlord)->get(route('manage.rent-charges.index'))->assertOk();
    }

    public function test_direct_cannot_be_confirmed_without_shortcode_and_passkey_on_file(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $this->resetToUnconfirmed($landlord->id);

        Livewire::actingAs($landlord)
            ->test(SettingsIndex::class)
            ->set('collection_method', 'direct')
            ->call('saveCollectionMethod')
            ->assertHasErrors(['collection_method']);

        $gateway = app(PaymentGatewayService::class);
        $this->assertFalse($gateway->isCollectionMethodConfirmed($landlord->id));
        $this->assertNull($gateway->collectionModeFor($landlord->id));

        // Once credentials are actually on file, the same choice is
        // allowed through.
        Livewire::actingAs($landlord)
            ->test(SettingsIndex::class)
            ->set('payout_shortcode_type', 'paybill')
            ->set('payout_shortcode', '123456')
            ->set('mpesa_passkey', 'a-real-passkey')
            ->call('savePayout')
            ->set('collection_method', 'direct')
            ->call('saveCollectionMethod')
            ->assertHasNoErrors();

        $this->assertTrue($gateway->isCollectionMethodConfirmed($landlord->id));
        $this->assertEquals('direct', LandlordSetting::get($landlord->id, 'collection_method'));
        $this->assertEquals('direct', $gateway->collectionModeFor($landlord->id));
    }

    public function test_a_landlord_who_already_confirmed_is_never_reprompted(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');

        // Simulates a brand new, unrelated request/session — the
        // confirmation must persist independently of anything cached on a
        // particular component instance.
        $this->actingAs($landlord)->get(route('landlord.dashboard'))->assertOk();
        Livewire::actingAs($landlord)->test(Dashboard::class)->assertDontSee('Set up how you collect rent');
        $this->actingAs($landlord)->get(route('manage.rent-charges.index'))->assertOk();
    }

    public function test_a_manager_is_sent_to_their_dashboard_when_their_landlords_method_is_unconfirmed(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $this->resetToUnconfirmed($landlord->id);

        $manager = User::factory()->create();
        $manager->assignRole('manager');
        Manager::create([
            'landlord_id' => $landlord->id,
            'user_id' => $manager->id,
            'name' => $manager->name,
            'phone' => '0700000888',
            'email' => $manager->email,
            'all_properties' => true,
            'status' => 'active',
            'token' => Manager::generateToken(),
            'expires_at' => now()->addDays(7),
            'activated_at' => now(),
        ]);

        $this->actingAs($manager)
            ->get(route('manage.rent-charges.index'))
            ->assertRedirect(route('manager.dashboard'));

        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');

        // The onboarding gate is what this test is actually about — once
        // past it, RentCharges\Index has its own separate delegable
        // permission check, which the manager fixture needs too for a 200
        // here to mean what it's supposed to mean.
        $manager->givePermissionTo('finance.view_rent_status');

        $this->actingAs($manager)->get(route('manage.rent-charges.index'))->assertOk();
    }

    public function test_pay_rent_refuses_when_landlord_is_on_manual_tracking_and_creates_no_transaction(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');

        $tenantUser = User::factory()->create();
        $tenantUser->syncRoles(['tenant']);
        $tenancy->tenant->update(['user_id' => $tenantUser->id]);

        Livewire::actingAs($tenantUser)
            ->test(PayRent::class)
            ->set('phone', '0712345678')
            ->set('amount', '5000')
            ->call('pay')
            ->assertHasErrors('phone');

        $this->assertDatabaseCount('mpesa_transactions', 0);
    }

    public function test_direct_collection_status_becomes_active_the_first_time_a_direct_payment_settles(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        $gateway = app(PaymentGatewayService::class);

        $gateway->confirmCollectionMethod($landlord->id, 'direct');
        LandlordSetting::set($landlord->id, 'payout_shortcode_type', 'paybill');
        LandlordSetting::set($landlord->id, 'payout_shortcode', '999888');
        LandlordSetting::setEncrypted($landlord->id, 'mpesa_passkey', 'a-real-passkey');
        $gateway->markDirectCollectionPendingValidation($landlord->id);

        $this->assertEquals('direct', $gateway->collectionModeFor($landlord->id));
        $this->assertEquals('pending_validation', $gateway->directCollectionStatus($landlord->id));

        config(['services.mpesa.callback_secret' => 'test-secret']);

        $transaction = MpesaTransaction::create([
            'tenancy_id' => $tenancy->id,
            'initiated_by' => User::factory()->create()->id,
            'phone' => '254712345678',
            'amount' => 5000,
            'collection_mode' => 'direct',
            'checkout_request_id' => 'checkout-direct-active-1',
            'status' => 'pending',
        ]);

        $this->postJson(route('mpesa.callback', ['token' => 'test-secret']), [
            'Body' => [
                'stkCallback' => [
                    'CheckoutRequestID' => 'checkout-direct-active-1',
                    'ResultCode' => 0,
                    'ResultDesc' => 'Success',
                    'CallbackMetadata' => [
                        'Item' => [
                            ['Name' => 'Amount', 'Value' => 5000],
                            ['Name' => 'MpesaReceiptNumber', 'Value' => 'DIRECT001'],
                            ['Name' => 'TransactionDate', 'Value' => 20260810143000],
                        ],
                    ],
                ],
            ],
        ])->assertOk();

        $transaction->refresh();
        $this->assertEquals('success', $transaction->status);
        $this->assertEquals('active', $gateway->directCollectionStatus($landlord->id));
    }

    public function test_direct_collection_status_becomes_error_when_safaricom_rejects_the_push_request(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        $gateway = app(PaymentGatewayService::class);

        $gateway->confirmCollectionMethod($landlord->id, 'direct');
        LandlordSetting::set($landlord->id, 'payout_shortcode_type', 'paybill');
        LandlordSetting::set($landlord->id, 'payout_shortcode', '999888');
        LandlordSetting::setEncrypted($landlord->id, 'mpesa_passkey', 'a-bad-passkey');
        $gateway->markDirectCollectionPendingValidation($landlord->id);

        config([
            'services.mpesa.consumer_key' => 'test-key',
            'services.mpesa.consumer_secret' => 'test-secret',
            'services.mpesa.callback_url' => 'https://example.test/mpesa/callback',
            'services.mpesa.callback_secret' => 'test-callback-secret',
        ]);

        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3599]),
            '*/mpesa/stkpush/v1/processrequest' => Http::response(['errorMessage' => 'Bad shortcode or passkey'], 500),
        ]);

        $tenantUser = User::factory()->create();
        $tenantUser->syncRoles(['tenant']);
        $tenancy->tenant->update(['user_id' => $tenantUser->id]);

        Livewire::actingAs($tenantUser)
            ->test(PayRent::class)
            ->set('phone', '0712345678')
            ->set('amount', '5000')
            ->call('pay')
            ->assertHasErrors('phone');

        $this->assertEquals('error', $gateway->directCollectionStatus($landlord->id));

        // And the next tenant to try is correctly told nothing is
        // available, rather than hitting the same broken shortcode again.
        $this->assertNull($gateway->collectionModeFor($landlord->id));
    }

    public function test_disabling_direct_collection_reverts_the_method_to_manual(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $gateway = app(PaymentGatewayService::class);

        $gateway->confirmCollectionMethod($landlord->id, 'direct');
        LandlordSetting::set($landlord->id, 'payout_shortcode', '999888');
        LandlordSetting::setEncrypted($landlord->id, 'mpesa_passkey', 'a-passkey');
        $gateway->markDirectCollectionActive($landlord->id);

        Livewire::actingAs($landlord)
            ->test(SettingsIndex::class)
            ->set('collection_method', 'direct')
            ->call('disableDirectCollection');

        $this->assertEquals('manual', $gateway->collectionMethod($landlord->id));
        $this->assertNull($gateway->collectionModeFor($landlord->id));
        $this->assertFalse($gateway->isDirectlyConfigured($landlord->id));
    }

    /**
     * Business-model change: Kats no longer collects, holds or disburses
     * rent on a landlord's behalf. 'platform' must be impossible to select
     * going forward, including through a manipulated request that bypasses
     * the Settings UI (which no longer renders it as an option at all).
     */
    public function test_platform_cannot_be_selected_through_a_manipulated_request(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $this->resetToUnconfirmed($landlord->id);

        Livewire::actingAs($landlord)
            ->test(SettingsIndex::class)
            ->set('collection_method', 'platform')
            ->call('saveCollectionMethod')
            ->assertHasErrors(['collection_method']);

        $gateway = app(PaymentGatewayService::class);
        $this->assertFalse($gateway->isCollectionMethodConfirmed($landlord->id));
        $this->assertNotEquals('platform', $gateway->collectionMethod($landlord->id));
    }

    /** The Settings page only ever offers the two supported methods now. */
    public function test_settings_page_no_longer_offers_kats_collects_for_you(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)
            ->test(SettingsIndex::class)
            ->assertDontSee('Kats Collects For You')
            ->assertDontSee('Kats Collection')
            ->assertSee('Manual Tracking')
            ->assertSee('Direct to My Own M-Pesa');
    }

    /**
     * A landlord stuck on the discontinued 'platform' value from before
     * this change keeps their existing confirmed status and dashboard
     * access (no new lockout is introduced), but is shown a clear notice
     * telling them to choose a supported method, and no longer has a
     * working M-Pesa destination for new rent — exactly as if they were on
     * manual tracking.
     */
    public function test_a_landlord_still_on_the_legacy_platform_method_is_prompted_to_choose_again(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'platform');

        $gateway = app(PaymentGatewayService::class);
        $this->assertTrue($gateway->isCollectionMethodConfirmed($landlord->id));
        $this->assertNull($gateway->collectionModeFor($landlord->id));

        Livewire::actingAs($landlord)
            ->test(SettingsIndex::class)
            ->assertSee('no longer collects or holds rental payments');

        $this->actingAs($landlord)->get(route('manage.rent-charges.index'))->assertOk();
    }

    /** No tenant rent payment can be routed to Kats' own account anymore, even for a landlord still on the legacy value. */
    public function test_pay_rent_refuses_for_a_landlord_still_on_the_legacy_platform_method(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'platform');

        $tenantUser = User::factory()->create();
        $tenantUser->syncRoles(['tenant']);
        $tenancy->tenant->update(['user_id' => $tenantUser->id]);

        Livewire::actingAs($tenantUser)
            ->test(PayRent::class)
            ->set('phone', '0712345678')
            ->set('amount', '5000')
            ->call('pay')
            ->assertHasErrors('phone');

        $this->assertDatabaseCount('mpesa_transactions', 0);
    }

    /** Mirrors the rent test above for the deposit STK-push path — a separate code path (PayDeposit), same discontinued-method guard. */
    public function test_pay_deposit_refuses_for_a_landlord_still_on_the_legacy_platform_method(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'platform');

        $tenantUser = User::factory()->create();
        $tenantUser->syncRoles(['tenant']);
        $tenancy->tenant->update(['user_id' => $tenantUser->id]);

        Livewire::actingAs($tenantUser)
            ->test(\App\Livewire\Tenant\PayDeposit::class)
            ->set('phone', '0712345678')
            ->set('amount', '5000')
            ->call('pay')
            ->assertHasErrors('phone');

        $this->assertDatabaseCount('mpesa_transactions', 0);
    }

    /**
     * The "Pay via M-Pesa" option itself must disappear from both tenant
     * payment pages for a landlord still on the legacy value — not just
     * fail server-side if somehow submitted. Both components expose this
     * as 'mpesaAvailable', driven by the same collectionModeFor() check.
     */
    public function test_mpesa_payment_option_is_hidden_from_tenant_views_for_a_landlord_still_on_the_legacy_platform_method(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'platform');

        $tenantUser = User::factory()->create();
        $tenantUser->syncRoles(['tenant']);
        $tenancy->tenant->update(['user_id' => $tenantUser->id]);

        Livewire::actingAs($tenantUser)->test(PayRent::class)->assertSet('mpesaAvailable', false);
        Livewire::actingAs($tenantUser)->test(\App\Livewire\Tenant\PayDeposit::class)->assertSet('mpesaAvailable', false);
    }
}
