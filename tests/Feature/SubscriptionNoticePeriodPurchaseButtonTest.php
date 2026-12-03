<?php

namespace Tests\Feature;

use App\Livewire\Admin\Announcements\Index as AdminAnnouncementsIndex;
use App\Livewire\Landlord\Subscription\Index as LandlordSubscriptionIndex;
use App\Models\PlanTier;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\AnnouncementService;
use App\Services\SubscriptionPaymentService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Live manual-testing follow-up: during NOTICE_PERIOD the landlord page
 * correctly showed the plan/pricing/enforcement date but had no purchase
 * button at all, with no explanation. Root cause confirmed by inspection
 * against the real local dev DB: subscription_advance_payments_enabled is
 * OFF by default (a correct, deliberate default — see the centralization
 * migration), and the page silently omitted the button instead of saying
 * so. Fixed: honest copy when advance payments are off; the button now
 * genuinely appears once an admin turns them on. Also fixed a related
 * implementation defect found while verifying this: paybillConfigured()
 * (manual-payment availability) had started requiring the full Daraja API
 * credential set (a side effect of centralization) when it should only
 * ever need the shortcode — see PaymentGatewayService::manualPaymentAvailable().
 */
class SubscriptionNoticePeriodPurchaseButtonTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The redesigned page groups cards by PlanTier — an untiered ad-hoc
     * plan never renders at all. Growth (not Basic): the seeded landlord's
     * portfolio (28 units) exceeds Basic's 25-unit cap, which would show
     * "Upgrade Required" instead of the advance-payment action these tests
     * are actually about.
     */
    private function tieredPlan(): SubscriptionPlan
    {
        $tier = PlanTier::where('key', 'growth')->firstOrFail();

        return SubscriptionPlan::where('plan_tier_id', $tier->id)->where('billing_period', 'monthly')->firstOrFail();
    }

    private function publishNotice(User $admin): void
    {
        $announcement = app(AnnouncementService::class)->createDraft([
            'title' => 'Subscriptions are coming', 'body' => 'Notice body.',
            'type' => 'pricing', 'target_type' => 'all', 'channels' => ['in_app', 'email'],
            'requires_acknowledgement' => false, 'is_dashboard_banner' => true,
            'starts_notice_period' => true, 'notice_period_months' => 3,
        ], $admin);
        app(AnnouncementService::class)->publish($announcement, $admin);
        app(SubscriptionService::class)->scheduleEnforcement(now()->addMonths(3));
    }

    public function test_notice_period_shows_an_honest_explanation_when_advance_payments_are_disabled(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $this->tieredPlan();
        $this->publishNotice($admin);

        $this->assertFalse(app(SubscriptionPaymentService::class)->advancePaymentsEnabled());

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->assertSee('Free access — notice period')
            ->set('activeTab', 'plans')
            ->assertSee('Growth')
            ->assertSee('Advance payment is not yet available');
    }

    public function test_notice_period_shows_a_working_subscribe_button_once_advance_payments_are_enabled(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = $this->tieredPlan();
        $this->publishNotice($admin);

        app(SubscriptionPaymentService::class)->setAdvancePaymentsEnabled(true);
        Setting::set('mpesa_shortcode', '174379');
        Setting::set('mpesa_shortcode_type', 'paybill');

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->set('activeTab', 'plans')
            ->assertSee('Subscribe in Advance')
            ->assertDontSee('Advance payment is not yet available')
            ->call('selectPlan', $plan->id)
            ->assertSee('Checkout Summary')
            ->assertSee('Pay Manually — Get Instructions');
    }

    /** Point 3 — the toggle itself is reachable, labeled, and actually writes the Setting an authorized admin expects. */
    public function test_admin_can_find_and_toggle_advance_payments_from_the_configuration_tab(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(\App\Livewire\Admin\Subscriptions\Index::class)
            ->set('tab', 'configuration')
            ->assertSee('Accept advance payments during the notice period')
            ->set('advancePaymentsEnabled', true)
            ->call('savePaymentToggles')
            ->assertHasNoErrors();

        $this->assertTrue(app(SubscriptionPaymentService::class)->advancePaymentsEnabled());
    }

    public function test_notice_period_shows_a_gateway_unavailable_message_when_the_gateway_itself_is_disabled(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = SubscriptionPlan::create(['name' => 'Basic', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);
        $this->publishNotice($admin);
        app(SubscriptionPaymentService::class)->setAdvancePaymentsEnabled(true);

        app(\App\Services\PaymentGatewayService::class)->setPlatformEnabled(false);

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->call('selectPlan', $plan->id)
            ->assertSee('available right now')
            ->assertDontSee('Pay Manually — Get Instructions');
    }

    /** Fixes a related regression this follow-up found: manual payment must only need the shortcode, not the full Daraja API credential set. */
    public function test_manual_payment_is_available_with_only_a_shortcode_configured_no_api_credentials_needed(): void
    {
        Setting::set('mpesa_shortcode', '174379');
        Setting::set('mpesa_shortcode_type', 'paybill');
        // Deliberately no consumer key/secret/passkey.

        $this->assertTrue(app(SubscriptionPaymentService::class)->paybillConfigured());
        $this->assertFalse(app(SubscriptionPaymentService::class)->stkPushConfigured());
    }
}
