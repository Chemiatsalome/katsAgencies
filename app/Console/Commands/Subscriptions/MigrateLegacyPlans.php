<?php

namespace App\Console\Commands\Subscriptions;

use App\Models\LandlordSubscription;
use App\Models\PlanTier;
use App\Models\SubscriptionCoveragePeriod;
use App\Models\SubscriptionPlan;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-time development-data transition (spec Section 25) — the pre-tier
 * "Basic" (KES 1000/mo) and "Standard" (KES 1500/mo) SubscriptionPlan
 * rows predate this rewrite entirely. There are no genuine production
 * subscribers; this re-points the one real landlord currently on the old
 * Basic plan to the new Basic-Monthly SKU (preserving their existing
 * period dates exactly), and retires both old plans (is_active=false,
 * plan_tier_id left permanently null — never deleted, never backfilled
 * with a fake tier). The one existing verified SubscriptionPayment row is
 * deliberately left untouched, still pointing at the now-inactive old
 * plan, so its receipt keeps showing what was actually purchased.
 *
 * Dry run by default, mirrors subscriptions:reconcile-ghost-active's
 * --apply convention. Not a migration — must never auto-run against a
 * fresh install, where these legacy rows simply don't exist.
 */
#[Signature('subscriptions:migrate-legacy-plans {--apply : Actually write the changes. Without this, only reports what would change.}')]
#[Description('One-time: re-point the legacy Basic/Standard test plans onto the new tier architecture, retiring the old plan rows without deleting them.')]
class MigrateLegacyPlans extends Command
{
    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $legacyPlans = SubscriptionPlan::whereNull('plan_tier_id')->get();

        if ($legacyPlans->isEmpty()) {
            $this->info('No legacy (pre-tier) plan rows found — nothing to migrate.');

            return self::SUCCESS;
        }

        $basicTier = PlanTier::where('key', 'basic')->first();
        $newBasicMonthly = $basicTier?->prices()->where('billing_period', 'monthly')->first();

        if (! $basicTier || ! $newBasicMonthly) {
            $this->error('The basic tier / basic-monthly SKU is not seeded yet — run the PlanTierSeeder first.');

            return self::FAILURE;
        }

        $legacyBasic = $legacyPlans->firstWhere('name', 'Basic');
        $affectedSubscriptions = $legacyBasic
            ? LandlordSubscription::where('subscription_plan_id', $legacyBasic->id)->get()
            : collect();

        $this->line('Legacy plan rows found: '.$legacyPlans->pluck('name')->implode(', ').'.');
        $this->line('Landlord subscriptions on the legacy Basic plan: '.$affectedSubscriptions->pluck('user_id')->implode(', ').'.');

        if (! $apply) {
            $this->warn('Dry run — nothing was written. Re-run with --apply to perform the migration.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($legacyPlans, $affectedSubscriptions, $newBasicMonthly, $basicTier) {
            foreach ($affectedSubscriptions as $subscription) {
                $subscription->update(['subscription_plan_id' => $newBasicMonthly->id]);

                SubscriptionCoveragePeriod::create([
                    'user_id' => $subscription->user_id,
                    'landlord_subscription_id' => $subscription->id,
                    'subscription_payment_id' => null,
                    'plan_id' => $newBasicMonthly->id,
                    'plan_tier_id' => $basicTier->id,
                    'plan_tier_revision_id' => $basicTier->current_revision_id,
                    'source' => 'purchase',
                    'period_start' => $subscription->current_period_start ?? now(),
                    'period_end' => $subscription->current_period_end,
                    'amount_paid' => $newBasicMonthly->price,
                    'currency' => $newBasicMonthly->currency,
                    'plan_name_snapshot' => $newBasicMonthly->name,
                    'price_snapshot' => $newBasicMonthly->price,
                    'tier_limits_snapshot' => array_merge($basicTier->limits(), ['features' => $basicTier->features]),
                    'created_by' => null,
                ]);
            }

            foreach ($legacyPlans as $plan) {
                $plan->update(['is_active' => false]);
            }
        });

        $this->info('Migrated '.$affectedSubscriptions->count().' landlord subscription(s) to the new Basic-Monthly SKU and retired '.$legacyPlans->count().' legacy plan row(s) (is_active=false, never deleted). Existing SubscriptionPayment rows were left pointing at the original (now-inactive) plan.');

        return self::SUCCESS;
    }
}
