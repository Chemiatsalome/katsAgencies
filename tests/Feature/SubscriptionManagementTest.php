<?php

namespace Tests\Feature;

use App\Models\LandlordSubscription;
use App\Models\Setting;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\AnnouncementService;
use App\Services\FeatureEntitlementService;
use App\Services\SubscriptionPaymentService;
use App\Services\SubscriptionService;
use App\Services\PaymentGatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class SubscriptionManagementTest extends TestCase
{
    use RefreshDatabase;

    private function makePlan(float $price = 1000): SubscriptionPlan
    {
        return SubscriptionPlan::create(['name' => 'Standard Monthly', 'billing_period' => 'monthly', 'price' => $price, 'currency' => 'KES', 'is_active' => true]);
    }

    private function publishNoticeAnnouncement(User $admin, array $overrides = []): \App\Models\Announcement
    {
        $announcement = app(AnnouncementService::class)->createDraft([
            'title' => 'Subscriptions are coming',
            'body' => 'From a future date, a subscription will be required.',
            'type' => 'pricing',
            'target_type' => 'all',
            'channels' => ['in_app', 'email'],
            'requires_acknowledgement' => false,
            'is_dashboard_banner' => true,
            'starts_notice_period' => true,
            'notice_period_months' => 3,
            ...$overrides,
        ], $admin);

        return app(AnnouncementService::class)->publish($announcement, $admin);
    }

    // --- Item 11: deployment defaults ---------------------------------------

    public function test_deployment_defaults_leave_the_platform_fully_open(): void
    {
        $this->seed();

        $subscriptions = app(SubscriptionService::class);
        $payments = app(SubscriptionPaymentService::class);
        $restrictions = app(FeatureEntitlementService::class);

        $this->assertEquals(SubscriptionService::MODE_FREE_ACCESS, $subscriptions->mode());
        $this->assertFalse($payments->paybillConfigured());
        // Revised policy: 'rental_payments.manage' ships pre-checked in the
        // default restricted-feature set, but that alone must never
        // restrict anything while the platform sits at its FREE_ACCESS
        // deployment default — see the assertions below.
        $this->assertEquals(['rental_payments.manage'], $restrictions->activeRestrictions());
        $this->assertNull($subscriptions->noticeAnnouncementId());
        $this->assertNull($subscriptions->enforcementDate());

        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');

        $this->assertFalse($restrictions->isRestricted('properties.add', $landlord->id));
        $this->assertFalse($restrictions->isRestricted('rental_payments.manage', $landlord->id));
        $this->actingAs($landlord)->get(route('manage.properties.create'))->assertOk();
    }

    // --- Mode transitions ----------------------------------------------------

    /**
     * The legitimate NOTICE_PERIOD->ENFORCED leg of this transition (via a
     * real published notice and the three-calendar-month floor) is
     * covered in full by SubscriptionNoticeWorkflowTest — setMode() no
     * longer accepts either value without that backing, by design (see
     * that file's root-cause fix). This test now only exercises the two
     * legs that are always unguarded: FREE_ACCESS is the universal
     * starting point, and ENFORCED->FREE_ACCESS (disabling enforcement)
     * is always immediate.
     */
    public function test_subscription_mode_transitions_through_all_three_states(): void
    {
        $subscriptions = app(SubscriptionService::class);

        $this->assertEquals('FREE_ACCESS', $subscriptions->mode());

        \App\Models\Setting::set('subscription_mode', SubscriptionService::MODE_NOTICE_PERIOD);
        $this->assertEquals('NOTICE_PERIOD', $subscriptions->mode());

        \App\Models\Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);
        $this->assertEquals('ENFORCED', $subscriptions->mode());

        $subscriptions->setMode(SubscriptionService::MODE_FREE_ACCESS);
        $this->assertEquals('FREE_ACCESS', $subscriptions->mode());
    }

    public function test_setting_an_unknown_mode_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(SubscriptionService::class)->setMode('SOMETHING_ELSE');
    }

    // --- Three-calendar-month notice floor -----------------------------------

    public function test_three_calendar_month_notice_floor_is_enforced(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $this->publishNoticeAnnouncement($admin);

        $subscriptions = app(SubscriptionService::class);
        $this->assertEquals('NOTICE_PERIOD', $subscriptions->mode());

        $floor = $subscriptions->earliestPossibleEnforcementDate();
        $this->assertEqualsWithDelta(now()->addMonths(3)->startOfDay()->timestamp, $floor->timestamp, 5);

        $this->expectException(InvalidArgumentException::class);
        $subscriptions->scheduleEnforcement($floor->copy()->subDay());
    }

    public function test_enforcement_can_be_scheduled_on_or_after_the_floor(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $this->publishNoticeAnnouncement($admin);

        $subscriptions = app(SubscriptionService::class);
        $subscriptions->scheduleEnforcement($subscriptions->earliestPossibleEnforcementDate());

        $this->assertNotNull($subscriptions->enforcementDate());
    }

    public function test_scheduling_enforcement_without_a_published_notice_is_rejected(): void
    {
        $this->expectException(\RuntimeException::class);
        app(SubscriptionService::class)->scheduleEnforcement(now()->addMonths(4));
    }

    // --- Notice-delivery safeguard --------------------------------------------

    public function test_failed_notice_delivery_blocks_automatic_enforcement(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $announcement = $this->publishNoticeAnnouncement($admin);

        // Simulate a confirmed email delivery failure for one recipient.
        $recipient = $announcement->recipients()->with('emailNotification')->first();
        $recipient->emailNotification->update(['delivery_status' => 'failed']);

        $subscriptions = app(SubscriptionService::class);
        $this->assertFalse($subscriptions->noticeDeliveryConfirmed());

        // Date already arrived.
        Setting::set('subscription_enforcement_date', now()->subDay()->toDateString());

        $this->assertFalse($subscriptions->activateScheduledEnforcement());
        $this->assertEquals('NOTICE_PERIOD', $subscriptions->mode());
    }

    public function test_manually_confirming_notice_delivery_unblocks_enforcement(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $announcement = $this->publishNoticeAnnouncement($admin);

        $recipient = $announcement->recipients()->with('emailNotification')->first();
        $recipient->emailNotification->update(['delivery_status' => 'failed']);

        // Genuinely past the three-calendar-month floor, not just a
        // backdated Setting — activateScheduledEnforcement() now re-checks
        // the real floor (via setMode()'s own guard) before activating, so
        // the date and the floor must actually agree.
        $this->travel(3)->months();
        Setting::set('subscription_enforcement_date', now()->subDay()->toDateString());

        $subscriptions = app(SubscriptionService::class);
        $this->assertFalse($subscriptions->activateScheduledEnforcement());

        $subscriptions->confirmNoticeDeliveryManually($admin);

        $this->assertTrue($subscriptions->activateScheduledEnforcement());
        $this->assertEquals('ENFORCED', $subscriptions->mode());
    }

    public function test_enforcement_activates_automatically_once_due_with_clean_delivery(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $this->publishNoticeAnnouncement($admin);

        $this->travel(3)->months();
        Setting::set('subscription_enforcement_date', now()->subDay()->toDateString());

        $this->assertTrue(app(SubscriptionService::class)->activateScheduledEnforcement());
        $this->assertEquals('ENFORCED', app(SubscriptionService::class)->mode());
    }

    public function test_enforcement_does_not_activate_before_its_scheduled_date(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $this->publishNoticeAnnouncement($admin);

        Setting::set('subscription_enforcement_date', now()->addMonths(3)->toDateString());

        $this->assertFalse(app(SubscriptionService::class)->activateScheduledEnforcement());
        $this->assertEquals('NOTICE_PERIOD', app(SubscriptionService::class)->mode());
    }

    public function test_revising_a_published_notice_resets_the_three_month_floor(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $original = $this->publishNoticeAnnouncement($admin);

        $subscriptions = app(SubscriptionService::class);
        $originalFloor = $subscriptions->earliestPossibleEnforcementDate();

        $this->travel(10)->days();

        $revision = app(AnnouncementService::class)->reviseAndRepublish($original, [
            'title' => 'Subscriptions are coming (updated pricing)',
            'body' => 'Updated pricing details.',
        ], $admin);

        $newFloor = $subscriptions->earliestPossibleEnforcementDate();

        $this->assertTrue($newFloor->gt($originalFloor));
        $this->assertEquals($revision->id, $subscriptions->noticeAnnouncementId());
        $this->assertEquals($original->id, $revision->revision_of_id);
        // The original published row is untouched.
        $this->assertEquals('published', $original->fresh()->status);
    }

    // --- Feature restriction enforcement --------------------------------------

    public function test_restriction_never_applies_outside_enforced_mode(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        app(FeatureEntitlementService::class)->setActiveRestrictions(['properties.add']);
        \App\Models\Setting::set('subscription_mode', SubscriptionService::MODE_NOTICE_PERIOD);

        $this->assertFalse(app(FeatureEntitlementService::class)->isRestricted('properties.add', $landlord->id));
    }

    public function test_restriction_applies_in_enforced_mode_for_a_non_entitled_landlord(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');
        app(FeatureEntitlementService::class)->setActiveRestrictions(['properties.add']);
        \App\Models\Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);

        $this->assertTrue(app(FeatureEntitlementService::class)->isRestricted('properties.add', $landlord->id));

        $this->actingAs($landlord)
            ->get(route('manage.properties.create'))
            ->assertRedirect(route('landlord.subscription.index'));
    }

    public function test_exempt_landlord_is_never_restricted(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');
        app(FeatureEntitlementService::class)->setActiveRestrictions(['properties.add']);
        \App\Models\Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);
        app(SubscriptionService::class)->grantExemption($landlord->id, 'Founding landlord', $admin);

        $this->assertFalse(app(FeatureEntitlementService::class)->isRestricted('properties.add', $landlord->id));
        $this->actingAs($landlord)->get(route('manage.properties.create'))->assertOk();
    }

    public function test_active_subscriber_is_never_restricted(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');
        app(FeatureEntitlementService::class)->setActiveRestrictions(['properties.add']);
        \App\Models\Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);

        LandlordSubscription::create([
            'user_id' => $landlord->id, 'status' => 'active',
            'current_period_start' => now()->subDays(5), 'current_period_end' => now()->addDays(25),
        ]);

        $this->assertFalse(app(FeatureEntitlementService::class)->isRestricted('properties.add', $landlord->id));
    }

    public function test_admin_can_extend_a_landlords_subscription(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        LandlordSubscription::create([
            'user_id' => $landlord->id, 'status' => 'active',
            'current_period_start' => now()->subDays(5), 'current_period_end' => now()->addDays(5),
        ]);

        app(SubscriptionService::class)->extend($landlord->id, 30);

        $subscription = LandlordSubscription::where('user_id', $landlord->id)->first();
        $this->assertEqualsWithDelta(now()->addDays(35)->timestamp, $subscription->current_period_end->timestamp, 86400);
    }

    public function test_grace_period_still_grants_access_after_expiry_then_expires(): void
    {
        $this->seed();
        app(SubscriptionService::class)->setGraceDays(5);
        $landlord = User::role('landlord')->firstOrFail();

        LandlordSubscription::create([
            'user_id' => $landlord->id, 'status' => 'active',
            'current_period_start' => now()->subDays(35), 'current_period_end' => now()->subDays(5),
        ]);

        $result = app(SubscriptionService::class)->applyExpiryAndGrace();
        $this->assertEquals(1, $result['entered_grace']);

        $subscription = LandlordSubscription::where('user_id', $landlord->id)->first();
        $this->assertTrue($subscription->hasCurrentEntitlement());

        $this->travel(10)->days();

        $result = app(SubscriptionService::class)->applyExpiryAndGrace();
        $this->assertEquals(1, $result['expired']);
        $this->assertFalse($subscription->fresh()->hasCurrentEntitlement());
    }

    public function test_returning_to_free_access_lifts_restrictions_without_deleting_billing_history(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        $plan = $this->makePlan();

        app(FeatureEntitlementService::class)->setActiveRestrictions(['properties.add']);
        \App\Models\Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);

        $paymentService = app(SubscriptionPaymentService::class);
        $request = $paymentService->createPaymentRequest($landlord, $plan);
        $paymentService->submitTransactionReference($request, 'QFT1TESTCODE', $landlord);
        $paymentService->verify($request, $admin);

        $this->assertTrue(SubscriptionPayment::where('user_id', $landlord->id)->verified()->exists());

        app(SubscriptionService::class)->setMode(SubscriptionService::MODE_FREE_ACCESS);

        $this->assertFalse(app(FeatureEntitlementService::class)->isRestricted('properties.add', $landlord->id));
        // Billing history is untouched by the mode switch.
        $this->assertTrue(SubscriptionPayment::where('user_id', $landlord->id)->verified()->exists());
        $this->assertNotNull(LandlordSubscription::where('user_id', $landlord->id)->first()->current_period_end);
    }

    public function test_essential_functionality_stays_available_even_when_restricted_and_expired(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');
        app(FeatureEntitlementService::class)->setActiveRestrictions(array_keys(FeatureEntitlementService::restrictableFeatures()));
        \App\Models\Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);

        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        // Essential pages: never gated at all.
        $this->actingAs($landlord)->get(route('manage.tenancies.index'))->assertOk();
        $this->actingAs($landlord)->get(route('manage.properties.index'))->assertOk();
        session()->flush();
        $this->actingAs($landlord)->get(route('landlord.subscription.index'))->assertOk();
        session()->flush();
        $this->actingAs($landlord)->get(route('manage.support.index'))->assertOk();
    }

    // --- Payment verification / duplicate prevention --------------------------

    public function test_a_submitted_reference_never_auto_activates_a_subscription(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = $this->makePlan();

        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($request, 'QFT1ABCDEF', $landlord);

        $this->assertEquals('submitted', $request->fresh()->status);
        $this->assertEquals('inactive', LandlordSubscription::where('user_id', $landlord->id)->first()?->status ?? 'inactive');
    }

    public function test_admin_verification_activates_the_subscription(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        $plan = $this->makePlan();

        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($request, 'QFT1GHIJKL', $landlord);
        app(SubscriptionPaymentService::class)->verify($request, $admin);

        $subscription = LandlordSubscription::where('user_id', $landlord->id)->first();
        $this->assertEquals('active', $subscription->status);
        $this->assertTrue($subscription->hasCurrentEntitlement());
    }

    public function test_the_same_mpesa_code_cannot_be_submitted_twice(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = $this->makePlan();

        $first = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($first, 'QFT1DUPLICATE', $landlord);

        $second = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);

        $this->expectException(InvalidArgumentException::class);
        app(SubscriptionPaymentService::class)->submitTransactionReference($second, 'QFT1DUPLICATE', $landlord);
    }

    public function test_a_rejected_payment_does_not_activate_a_subscription(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        $plan = $this->makePlan();

        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($request, 'QFT1REJECTME', $landlord);
        app(SubscriptionPaymentService::class)->reject($request, 'Amount does not match', $admin);

        $this->assertEquals('rejected', $request->fresh()->status);
        $this->assertNull(LandlordSubscription::where('user_id', $landlord->id)->first()?->current_period_end);
    }

    // --- Ledger separation -----------------------------------------------------

    public function test_subscription_revenue_is_separate_from_rental_income(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        $plan = $this->makePlan(2500);

        // A genuine, direct-collection rent payment.
        $tenancy = \App\Models\Tenancy::active()->whereHas('house.block.property', fn ($q) => $q->where('landlord_id', $landlord->id))->first();
        $rentBefore = (float) \App\Models\Payment::genuine()->where('tenancy_id', $tenancy->id)->sum('amount');
        \App\Models\Payment::create([
            'tenancy_id' => $tenancy->id, 'amount' => 20000, 'payment_date' => now()->toDateString(),
            'method' => 'mpesa', 'collection_mode' => 'direct', 'recorded_by' => $landlord->id, 'source' => 'system_payment',
            'status' => 'confirmed',
        ]);

        $request = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($request, 'QFT1SEPARATE', $landlord);
        app(SubscriptionPaymentService::class)->verify($request, $admin);

        $this->assertEquals(2500.0, app(SubscriptionPaymentService::class)->verifiedRevenue());
        // The rent payment is untouched and still counted only as the landlord's own rental income.
        $rentAfter = (float) \App\Models\Payment::genuine()->where('tenancy_id', $tenancy->id)->sum('amount');
        $this->assertEquals(20000.0, round($rentAfter - $rentBefore, 2));
    }

    /**
     * Revised policy (see RentalPaymentManagementRestrictionTest): rental
     * payment management ('rental_payments.manage') is no longer
     * permanently essential and is deliberately excluded from this test's
     * restriction set — it is now a legitimately restrictable feature,
     * covered on its own terms by RentalPaymentManagementRestrictionTest.
     * This test still proves every *other* restrictable feature has no
     * bearing on a tenant's ability to pay rent.
     */
    public function test_tenant_rental_payments_are_uninterrupted_by_unrelated_subscription_restrictions(): void
    {
        $this->seed();
        $tenancy = \App\Models\Tenancy::active()->with('house.block.property', 'tenant')->firstOrFail();
        $landlord = $tenancy->house->block->property->landlord;

        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'direct');
        \App\Models\LandlordSetting::set($landlord->id, 'payout_shortcode', '174379');
        \App\Models\LandlordSetting::setEncrypted($landlord->id, 'mpesa_passkey', 'test-passkey');

        $unrelatedRestrictions = array_diff(array_keys(FeatureEntitlementService::restrictableFeatures()), ['rental_payments.manage']);
        app(FeatureEntitlementService::class)->setActiveRestrictions($unrelatedRestrictions);
        \App\Models\Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);
        LandlordSubscription::create(['user_id' => $landlord->id, 'status' => 'expired']);

        config([
            'services.mpesa.consumer_key' => 'test-key', 'services.mpesa.consumer_secret' => 'test-secret',
            'services.mpesa.callback_url' => 'https://example.test/mpesa/callback',
            'services.mpesa.callback_secret' => 'test-callback-secret',
        ]);
        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3599]),
            '*/mpesa/stkpush/v1/processrequest' => Http::response(['MerchantRequestID' => 'm-1', 'CheckoutRequestID' => 'c-1', 'ResponseCode' => '0']),
        ]);

        $tenantUser = User::factory()->create();
        $tenantUser->syncRoles(['tenant']);
        $tenancy->tenant->update(['user_id' => $tenantUser->id]);

        \Livewire\Livewire::actingAs($tenantUser)
            ->test(\App\Livewire\Tenant\PayRent::class)
            ->set('phone', '0712345678')
            ->set('amount', '5000')
            ->call('pay')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('mpesa_transactions', 1);
    }

    // --- Onboarding ------------------------------------------------------------

    public function test_registration_page_does_not_mention_subscriptions_during_free_access(): void
    {
        $this->seed();

        $this->get(route('register'))->assertDontSee('introducing a subscription');
    }

    public function test_registration_page_informs_new_landlords_during_the_notice_period(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $this->publishNoticeAnnouncement($admin);
        app(SubscriptionService::class)->scheduleEnforcement(app(SubscriptionService::class)->earliestPossibleEnforcementDate());

        $this->get(route('register'))->assertSee('introducing a subscription');
    }

    // --- Plan template picker (UX convenience, not a new data concept) ---------

    public function test_selecting_a_plan_template_prefills_name_and_billing_period_but_never_a_price(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        \Livewire\Livewire::actingAs($admin)
            ->test(\App\Livewire\Admin\Subscriptions\Index::class)
            ->set('tab', 'plans')
            ->call('selectPlanTemplate', 'premium_annual')
            ->assertSet('planName', 'Premium')
            ->assertSet('planBillingPeriod', 'annual')
            ->assertSet('planPrice', '');
    }

    public function test_choosing_other_clears_back_to_a_blank_custom_form(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        \Livewire\Livewire::actingAs($admin)
            ->test(\App\Livewire\Admin\Subscriptions\Index::class)
            ->set('tab', 'plans')
            ->call('selectPlanTemplate', 'other')
            ->assertSet('planName', '')
            ->assertSet('planDescription', '')
            ->assertSet('planPrice', '');
    }

    /** The admin still has to type a real price themselves — a template never saves one on its own. */
    public function test_saving_a_plan_from_a_template_still_requires_the_admin_to_set_a_price(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        \Livewire\Livewire::actingAs($admin)
            ->test(\App\Livewire\Admin\Subscriptions\Index::class)
            ->set('tab', 'plans')
            ->call('selectPlanTemplate', 'basic_monthly')
            ->set('planPrice', '500')
            ->call('savePlan')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('subscription_plans', ['name' => 'Basic', 'billing_period' => 'monthly', 'price' => 500]);
    }
}
