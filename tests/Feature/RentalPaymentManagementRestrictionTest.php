<?php

namespace Tests\Feature;

use App\Livewire\Payments\RecordPayment;
use App\Livewire\Tenancies\Show as TenanciesShow;
use App\Livewire\Tenant\PayDeposit;
use App\Livewire\Tenant\PayRent;
use App\Models\LandlordSubscription;
use App\Models\Payment;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenancy;
use App\Models\User;
use App\Services\FeatureEntitlementService;
use App\Services\PaymentGatewayService;
use App\Services\SubscriptionPaymentService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class RentalPaymentManagementRestrictionTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'rental_payments.manage';

    /**
     * SubscriptionService::setMode() now requires a genuinely published
     * notice (and, for ENFORCED, the three-month floor) before accepting
     * NOTICE_PERIOD/ENFORCED — see SubscriptionNoticeWorkflowTest for that
     * guard itself. This test file is about the rental-payment
     * restriction, not the notice workflow, so it sets the mode directly
     * at the Setting layer as scaffolding, exactly like directly creating
     * a LandlordSubscription row elsewhere in this file.
     */
    private function restrictAndEnforce(): void
    {
        app(FeatureEntitlementService::class)->setActiveRestrictions([self::KEY]);
        \App\Models\Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);
    }

    private function setUpDirectLandlord(User $landlord): void
    {
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'direct');
        \App\Models\LandlordSetting::set($landlord->id, 'payout_shortcode', '174379');
        \App\Models\LandlordSetting::setEncrypted($landlord->id, 'mpesa_passkey', 'test-passkey');
    }

    private function fakeStkPush(): void
    {
        config([
            'services.mpesa.consumer_key' => 'test-key', 'services.mpesa.consumer_secret' => 'test-secret',
            'services.mpesa.callback_url' => 'https://example.test/mpesa/callback',
            'services.mpesa.callback_secret' => 'test-callback-secret',
        ]);
        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3599]),
            '*/mpesa/stkpush/v1/processrequest' => Http::response(['MerchantRequestID' => 'm-1', 'CheckoutRequestID' => 'c-1', 'ResponseCode' => '0']),
        ]);
    }

    private function makeTenantUser(Tenancy $tenancy): User
    {
        $user = User::factory()->create();
        $user->syncRoles(['tenant']);
        $tenancy->tenant->update(['user_id' => $user->id]);

        return $user;
    }

    // --- Available in FREE_ACCESS / NOTICE_PERIOD / with entitlement ----------

    public function test_rental_payment_management_remains_available_in_free_access(): void
    {
        $this->seed();
        app(FeatureEntitlementService::class)->setActiveRestrictions([self::KEY]);
        // Mode stays FREE_ACCESS (default).

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        $this->assertFalse(app(FeatureEntitlementService::class)->isRestricted(self::KEY, $landlord->id));

        Livewire::actingAs($landlord)->test(RecordPayment::class, ['tenancy' => $tenancy])
            ->set('amount', '1000')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('payments', ['tenancy_id' => $tenancy->id, 'source' => 'manual_entry']);
    }

    public function test_rental_payment_management_remains_available_during_notice_period(): void
    {
        $this->seed();
        app(FeatureEntitlementService::class)->setActiveRestrictions([self::KEY]);
        \App\Models\Setting::set('subscription_mode', SubscriptionService::MODE_NOTICE_PERIOD);

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;

        Livewire::actingAs($landlord)->test(RecordPayment::class, ['tenancy' => $tenancy])
            ->set('amount', '1000')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('payments', ['tenancy_id' => $tenancy->id, 'source' => 'manual_entry']);
    }

    public function test_an_active_subscriber_retains_full_payment_management(): void
    {
        $this->seed();
        $this->restrictAndEnforce();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;

        LandlordSubscription::create([
            'user_id' => $landlord->id, 'status' => 'active',
            'current_period_start' => now()->subDays(5), 'current_period_end' => now()->addDays(25),
        ]);

        Livewire::actingAs($landlord)->test(RecordPayment::class, ['tenancy' => $tenancy])
            ->set('amount', '1000')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('payments', ['tenancy_id' => $tenancy->id, 'source' => 'manual_entry']);
    }

    public function test_a_landlord_within_grace_period_retains_access(): void
    {
        $this->seed();
        $this->restrictAndEnforce();
        app(SubscriptionService::class)->setGraceDays(7);

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;

        LandlordSubscription::create([
            'user_id' => $landlord->id, 'status' => 'active',
            'current_period_start' => now()->subDays(35), 'current_period_end' => now()->subDays(1),
            'grace_period_ends_at' => now()->addDays(6),
        ]);

        Livewire::actingAs($landlord)->test(RecordPayment::class, ['tenancy' => $tenancy])
            ->set('amount', '1000')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('payments', ['tenancy_id' => $tenancy->id, 'source' => 'manual_entry']);
    }

    public function test_an_exempt_landlord_retains_access(): void
    {
        $this->seed();
        $this->restrictAndEnforce();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        $admin = User::role('admin')->firstOrFail();

        app(SubscriptionService::class)->grantExemption($landlord->id, 'Complimentary', $admin);

        Livewire::actingAs($landlord)->test(RecordPayment::class, ['tenancy' => $tenancy])
            ->set('amount', '1000')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('payments', ['tenancy_id' => $tenancy->id, 'source' => 'manual_entry']);
    }

    // --- Blocked when restricted + enforced + no entitlement -------------------

    public function test_an_expired_landlord_cannot_manually_record_a_new_payment(): void
    {
        $this->seed();
        $this->restrictAndEnforce();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        Livewire::actingAs($landlord)->test(RecordPayment::class, ['tenancy' => $tenancy])
            ->set('amount', '1000')
            ->call('save')
            ->assertHasErrors('amount');

        $this->assertDatabaseMissing('payments', ['tenancy_id' => $tenancy->id, 'source' => 'manual_entry']);
    }

    public function test_an_expired_landlord_cannot_confirm_a_tenant_reported_payment(): void
    {
        $this->seed();
        $this->restrictAndEnforce();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);
        $tenantUser = $this->makeTenantUser($tenancy);

        $payment = Payment::create([
            'tenancy_id' => $tenancy->id, 'amount' => 5000, 'payment_date' => now()->toDateString(),
            'method' => 'bank', 'recorded_by' => $tenantUser->id, 'source' => 'tenant_submitted_offline',
            'status' => 'awaiting_landlord_confirmation',
        ]);

        Livewire::actingAs($landlord)
            ->test(TenanciesShow::class, ['tenancy' => $tenancy])
            ->call('confirmPayment', $payment->id);

        $this->assertEquals('awaiting_landlord_confirmation', $payment->fresh()->status);
    }

    public function test_a_tenant_cannot_initiate_a_new_mpesa_payment_when_the_landlords_entitlement_is_restricted(): void
    {
        $this->seed();
        $this->restrictAndEnforce();
        $this->fakeStkPush();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        $this->setUpDirectLandlord($landlord);
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        $tenantUser = $this->makeTenantUser($tenancy);

        Livewire::actingAs($tenantUser)
            ->test(PayRent::class)
            ->set('phone', '0712345678')
            ->set('amount', '5000')
            ->call('pay')
            ->assertHasErrors('phone');

        $this->assertDatabaseCount('mpesa_transactions', 0);
    }

    public function test_a_tenant_cannot_submit_a_new_payment_report_when_the_landlords_entitlement_is_restricted(): void
    {
        $this->seed();
        $this->restrictAndEnforce();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        $tenantUser = $this->makeTenantUser($tenancy);

        Livewire::actingAs($tenantUser)
            ->test(PayRent::class)
            ->set('showOfflineForm', true)
            ->set('offline_method', 'cash')
            ->set('offline_amount', '4000')
            ->set('offline_payment_date', now()->format('Y-m-d'))
            ->call('submitOfflinePayment')
            ->assertHasErrors('offline_amount');

        $this->assertDatabaseMissing('payments', ['tenancy_id' => $tenancy->id, 'source' => 'tenant_submitted_offline']);
    }

    public function test_a_tenant_cannot_initiate_a_new_deposit_payment_when_restricted(): void
    {
        $this->seed();
        $this->restrictAndEnforce();
        $this->fakeStkPush();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        $this->setUpDirectLandlord($landlord);
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        $tenantUser = $this->makeTenantUser($tenancy);

        Livewire::actingAs($tenantUser)
            ->test(PayDeposit::class)
            ->set('phone', '0712345678')
            ->set('amount', '5000')
            ->call('pay')
            ->assertHasErrors('phone');

        $this->assertDatabaseCount('mpesa_transactions', 0);
    }

    /** Direct method calls bypassing any button/UI are exactly what Livewire::test()->call() exercises — there is no separate client-side-only gate to bypass. */
    public function test_direct_requests_cannot_bypass_the_restriction(): void
    {
        $this->seed();
        $this->restrictAndEnforce();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        // No UI interaction at all beyond mounting the component directly and calling the action.
        Livewire::actingAs($landlord)
            ->test(RecordPayment::class, ['tenancy' => $tenancy])
            ->set('amount', '2000')
            ->set('method', 'cash')
            ->call('save');

        $this->assertEquals(0, Payment::where('tenancy_id', $tenancy->id)->where('source', 'manual_entry')->count());
    }

    // --- Historical access preserved -------------------------------------------

    public function test_historical_records_and_receipts_remain_accessible_while_restricted(): void
    {
        $this->seed();
        $this->restrictAndEnforce();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        $this->actingAs($landlord)->get(route('manage.tenancies.show', $tenancy))->assertOk();
        $this->actingAs($landlord)->get(route('manage.tenancies.index'))->assertOk();
    }

    // --- Financial integrity: already-initiated / already-received transactions ---

    public function test_valid_mpesa_callbacks_continue_to_be_processed_while_restricted(): void
    {
        $this->seed();
        $this->restrictAndEnforce();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        config(['services.mpesa.callback_secret' => 'test-callback-secret']);
        $tenantUser = $this->makeTenantUser($tenancy);

        $transaction = \App\Models\MpesaTransaction::create([
            'tenancy_id' => $tenancy->id, 'initiated_by' => $tenantUser->id,
            'phone' => '254712345678', 'amount' => 5000,
            'checkout_request_id' => 'checkout-preserved-1', 'status' => 'pending',
        ]);

        $response = $this->postJson(route('mpesa.callback', ['token' => 'test-callback-secret']), [
            'Body' => ['stkCallback' => [
                'MerchantRequestID' => 'm-1', 'CheckoutRequestID' => 'checkout-preserved-1', 'ResultCode' => 0,
                'ResultDesc' => 'Success',
                'CallbackMetadata' => ['Item' => [
                    ['Name' => 'Amount', 'Value' => 5000],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => 'RESTRICT01'],
                    ['Name' => 'TransactionDate', 'Value' => 20260810143000],
                ]],
            ]],
        ]);

        $response->assertOk();
        $this->assertEquals('success', $transaction->fresh()->status);
        $this->assertDatabaseHas('payments', ['tenancy_id' => $tenancy->id, 'reference_number' => 'RESTRICT01']);
    }

    public function test_a_payment_initiated_before_expiry_is_still_reconciled_after_the_landlord_becomes_restricted(): void
    {
        $this->seed();
        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;

        // Initiated while fully entitled (no restriction active yet).
        config(['services.mpesa.callback_secret' => 'test-callback-secret']);
        $tenantUser = $this->makeTenantUser($tenancy);
        $transaction = \App\Models\MpesaTransaction::create([
            'tenancy_id' => $tenancy->id, 'initiated_by' => $tenantUser->id,
            'phone' => '254712345678', 'amount' => 3000,
            'checkout_request_id' => 'checkout-already-initiated-1', 'status' => 'pending',
        ]);

        // Landlord becomes restricted before the callback arrives.
        $this->restrictAndEnforce();
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        $response = $this->postJson(route('mpesa.callback', ['token' => 'test-callback-secret']), [
            'Body' => ['stkCallback' => [
                'MerchantRequestID' => 'm-1', 'CheckoutRequestID' => 'checkout-already-initiated-1', 'ResultCode' => 0,
                'ResultDesc' => 'Success',
                'CallbackMetadata' => ['Item' => [
                    ['Name' => 'Amount', 'Value' => 3000],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => 'ALREADYINIT1'],
                    ['Name' => 'TransactionDate', 'Value' => 20260810143000],
                ]],
            ]],
        ]);

        $response->assertOk();
        $this->assertEquals('success', $transaction->fresh()->status);
        $this->assertDatabaseHas('payments', ['reference_number' => 'ALREADYINIT1']);
    }

    public function test_incoming_payment_to_a_landlord_owned_mpesa_account_is_not_discarded_while_restricted(): void
    {
        $this->seed();
        $this->restrictAndEnforce();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        $this->setUpDirectLandlord($landlord);
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        config(['services.mpesa.callback_secret' => 'test-callback-secret']);
        $tenantUser = $this->makeTenantUser($tenancy);
        $transaction = \App\Models\MpesaTransaction::create([
            'tenancy_id' => $tenancy->id, 'initiated_by' => $tenantUser->id,
            'phone' => '254712345678', 'amount' => 7000, 'collection_mode' => 'direct',
            'checkout_request_id' => 'checkout-direct-restricted-1', 'status' => 'pending',
        ]);

        $response = $this->postJson(route('mpesa.callback', ['token' => 'test-callback-secret']), [
            'Body' => ['stkCallback' => [
                'MerchantRequestID' => 'm-1', 'CheckoutRequestID' => 'checkout-direct-restricted-1', 'ResultCode' => 0,
                'ResultDesc' => 'Success',
                'CallbackMetadata' => ['Item' => [
                    ['Name' => 'Amount', 'Value' => 7000],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => 'DIRECTRESTR1'],
                    ['Name' => 'TransactionDate', 'Value' => 20260810143000],
                ]],
            ]],
        ]);

        $response->assertOk();
        $this->assertEquals('success', $transaction->fresh()->status);
        $this->assertDatabaseHas('payments', ['reference_number' => 'DIRECTRESTR1']);
    }

    public function test_pending_tenant_reported_payments_are_preserved_and_become_confirmable_again_once_restored(): void
    {
        $this->seed();
        $this->restrictAndEnforce();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);
        $tenantUser = $this->makeTenantUser($tenancy);

        $payment = Payment::create([
            'tenancy_id' => $tenancy->id, 'amount' => 5000, 'payment_date' => now()->toDateString(),
            'method' => 'bank', 'recorded_by' => $tenantUser->id, 'source' => 'tenant_submitted_offline',
            'status' => 'awaiting_landlord_confirmation',
        ]);

        // Blocked while restricted — record is untouched either way.
        Livewire::actingAs($landlord)->test(TenanciesShow::class, ['tenancy' => $tenancy])->call('confirmPayment', $payment->id);
        $this->assertEquals('awaiting_landlord_confirmation', $payment->fresh()->status);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'awaiting_landlord_confirmation']);

        // Restore entitlement — the exact same pending record becomes confirmable again.
        LandlordSubscription::where('user_id', $landlord->id)->update([
            'status' => 'active', 'current_period_start' => now(), 'current_period_end' => now()->addMonth(),
        ]);

        Livewire::actingAs($landlord)->test(TenanciesShow::class, ['tenancy' => $tenancy])->call('confirmPayment', $payment->id);
        $this->assertEquals('confirmed', $payment->fresh()->status);
    }

    // --- Restoration paths ------------------------------------------------------

    public function test_subscription_renewal_restores_payment_management(): void
    {
        $this->seed();
        $this->restrictAndEnforce();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        $admin = User::role('admin')->firstOrFail();
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        Livewire::actingAs($landlord)->test(RecordPayment::class, ['tenancy' => $tenancy])->set('amount', '1000')->call('save')->assertHasErrors('amount');

        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($request, 'RENEWALCODE1', $landlord);
        app(SubscriptionPaymentService::class)->verify($request, $admin);

        Livewire::actingAs($landlord)->test(RecordPayment::class, ['tenancy' => $tenancy])->set('amount', '1000')->call('save')->assertHasNoErrors();
    }

    public function test_disabling_the_restriction_restores_payment_management(): void
    {
        $this->seed();
        $this->restrictAndEnforce();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        Livewire::actingAs($landlord)->test(RecordPayment::class, ['tenancy' => $tenancy])->set('amount', '1000')->call('save')->assertHasErrors('amount');

        app(FeatureEntitlementService::class)->setActiveRestrictions([]);

        Livewire::actingAs($landlord)->test(RecordPayment::class, ['tenancy' => $tenancy])->set('amount', '1000')->call('save')->assertHasNoErrors();
    }

    public function test_returning_to_free_access_restores_payment_management(): void
    {
        $this->seed();
        $this->restrictAndEnforce();

        $tenancy = Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        Livewire::actingAs($landlord)->test(RecordPayment::class, ['tenancy' => $tenancy])->set('amount', '1000')->call('save')->assertHasErrors('amount');

        app(SubscriptionService::class)->setMode(SubscriptionService::MODE_FREE_ACCESS);

        Livewire::actingAs($landlord)->test(RecordPayment::class, ['tenancy' => $tenancy])->set('amount', '1000')->call('save')->assertHasNoErrors();
    }

    // --- Subscription payments themselves are never affected -------------------

    public function test_kats_subscription_payments_are_unaffected_by_the_rental_payment_restriction(): void
    {
        $this->seed();
        $this->restrictAndEnforce();

        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($request, 'UNAFFECTEDCODE', $landlord);
        app(SubscriptionPaymentService::class)->verify($request, $admin);

        $this->assertTrue(SubscriptionPayment::where('id', $request->id)->verified()->exists());
    }
}
