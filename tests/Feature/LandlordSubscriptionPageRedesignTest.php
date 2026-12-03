<?php

namespace Tests\Feature;

use App\Livewire\Landlord\Subscription\Index as LandlordSubscriptionIndex;
use App\Models\LandlordSubscription;
use App\Models\PlanTier;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\FeatureEntitlementService;
use App\Services\SubscriptionService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Targeted verification of the landlord subscription page redesign's
 * presentation requirements that the pre-existing workflow tests don't
 * already exercise: one card per tier (never per SKU), billing-frequency
 * switching never changing the card count, savings arithmetic, the Free
 * card, customer-facing feature labels (never internal keys), and
 * per-landlord isolation of what's rendered.
 */
class LandlordSubscriptionPageRedesignTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_card_per_visible_tier_never_per_billing_period_sku(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        Setting::set('subscription_mode', SubscriptionService::MODE_FREE_ACCESS);

        $visibleTierCount = PlanTier::active()->visibleTo($landlord->id)->count();
        $this->assertGreaterThan(1, $visibleTierCount);

        $component = Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->set('activeTab', 'plans');

        $this->assertCount($visibleTierCount, $component->viewData('tierCards'));
    }

    public function test_switching_billing_frequency_never_changes_the_card_count_and_updates_prices(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        Setting::set('subscription_mode', SubscriptionService::MODE_FREE_ACCESS);

        $component = Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->set('activeTab', 'plans');

        $monthlyCardCount = count($component->viewData('tierCards'));
        $monthlyHtml = $component->html();
        $this->assertStringContainsString('KSh 1,000.00', $monthlyHtml);

        $component->call('setBillingPeriod', 'annual');

        $this->assertCount($monthlyCardCount, $component->viewData('tierCards'));
        $this->assertStringContainsString('KSh 9,600.00', $component->html());
        // Free never varies by the shared selector.
        $this->assertStringContainsString('KSh 0', $component->html());
        // Internal SKU identifiers must never leak into user-visible copy
        // (wire:click="setBillingPeriod('semi_annual')" is a Livewire wire
        // attribute, not visible text, so it's excluded from this check).
        $visibleText = preg_replace('/wire:click="[^"]*"/', '', $component->html());
        $this->assertStringNotContainsString('semi_annual', $visibleText);
        $component->assertSee('Every 6 months');
    }

    public function test_annual_billing_shows_correct_effective_monthly_price_and_savings(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        Setting::set('subscription_mode', SubscriptionService::MODE_FREE_ACCESS);

        $tier = PlanTier::where('key', 'basic')->firstOrFail();
        $monthly = SubscriptionPlan::where('plan_tier_id', $tier->id)->where('billing_period', 'monthly')->firstOrFail();
        $annual = SubscriptionPlan::where('plan_tier_id', $tier->id)->where('billing_period', 'annual')->firstOrFail();

        $expectedEffectiveMonthly = Money::round(Money::div((string) $annual->price, '12'));
        $expectedSavings = Money::round(Money::sub(Money::mul((string) $monthly->price, '12'), (string) $annual->price));

        $component = Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->set('activeTab', 'plans')
            ->call('setBillingPeriod', 'annual');

        $card = collect($component->viewData('tierCards'))->first(fn ($c) => $c['tier']->id === $tier->id);

        $this->assertSame($expectedEffectiveMonthly, $card['effective_monthly']);
        $this->assertSame($expectedSavings, $card['savings']);
        $this->assertGreaterThan(0, (float) $expectedSavings);
    }

    public function test_free_tier_card_is_free_forever_and_independent_of_billing_frequency(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        Setting::set('subscription_mode', SubscriptionService::MODE_FREE_ACCESS);

        $component = Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->set('activeTab', 'plans')
            ->call('setBillingPeriod', 'quarterly');

        $freeCard = collect($component->viewData('tierCards'))->first(fn ($c) => $c['is_free']);

        $this->assertNotNull($freeCard);
        $this->assertSame('free', $freeCard['action']['type'] ?? null);
        $this->assertNull($freeCard['effective_monthly']);
    }

    public function test_feature_comparison_table_uses_customer_facing_labels_never_internal_keys(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        Setting::set('subscription_mode', SubscriptionService::MODE_FREE_ACCESS);

        $component = Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->set('activeTab', 'plans')
            ->call('toggleFeatureComparison');

        foreach (FeatureEntitlementService::tierGateableLabels() as $key => $label) {
            $component->assertSee($label);
            $component->assertDontSee($key);
        }
    }

    public function test_two_landlords_see_independent_subscription_states_on_the_same_page(): void
    {
        $this->seed();
        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);
        app(FeatureEntitlementService::class)->setActiveRestrictions(['properties.add']);

        $activeLandlord = User::factory()->create(['name' => 'Active Landlord']);
        $activeLandlord->assignRole('landlord');
        $tier = PlanTier::where('key', 'basic')->firstOrFail();
        $plan = SubscriptionPlan::where('plan_tier_id', $tier->id)->where('billing_period', 'monthly')->firstOrFail();
        LandlordSubscription::create([
            'user_id' => $activeLandlord->id, 'status' => 'active', 'subscription_plan_id' => $plan->id,
            'current_period_start' => now()->subDays(5), 'current_period_end' => now()->addDays(25),
        ]);

        $expiredLandlord = User::factory()->create(['name' => 'Expired Landlord']);
        $expiredLandlord->assignRole('landlord');
        LandlordSubscription::create(['user_id' => $expiredLandlord->id, 'status' => 'expired']);

        Livewire::actingAs($activeLandlord)->test(LandlordSubscriptionIndex::class)
            ->assertSee('Active')
            ->assertDontSee('Subscription expired');

        Livewire::actingAs($expiredLandlord)->test(LandlordSubscriptionIndex::class)
            ->assertSee('Subscription expired')
            ->assertDontSee('KSh 1,000.00');
    }

    public function test_a_private_custom_tier_is_only_visible_to_its_own_landlord_and_shows_contact_us(): void
    {
        $this->seed();
        $landlordA = User::factory()->create();
        $landlordA->assignRole('landlord');
        $landlordB = User::role('landlord')->firstOrFail();
        Setting::set('subscription_mode', SubscriptionService::MODE_FREE_ACCESS);

        $customTier = PlanTier::create([
            'key' => 'custom-'.$landlordA->id, 'name' => 'Custom Enterprise Deal', 'sort_order' => 999,
            'properties_limit' => null, 'units_limit' => null, 'team_seats_limit' => null, 'tenancies_limit' => null,
            'features' => [], 'is_active' => true, 'is_custom' => true, 'restricted_to_landlord_id' => $landlordA->id,
        ]);

        Livewire::actingAs($landlordA)->test(LandlordSubscriptionIndex::class)
            ->set('activeTab', 'plans')
            ->assertSee('Custom Enterprise Deal')
            ->assertSee('Contact Us');

        Livewire::actingAs($landlordB)->test(LandlordSubscriptionIndex::class)
            ->set('activeTab', 'plans')
            ->assertDontSee('Custom Enterprise Deal');

        $customTier->delete();
    }
}
