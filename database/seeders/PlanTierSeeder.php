<?php

namespace Database\Seeders;

use App\Models\PlanTier;
use App\Models\PlanTierRevision;
use App\Models\SubscriptionPlan;
use Illuminate\Database\Seeder;

/**
 * Seeds the 7 default tiers and their (tier x billing period) SKUs, per
 * the approved commercial specification — figures below are not
 * placeholders. Uses firstOrCreate() (never updateOrCreate()) throughout:
 * re-running this seeder, or deploying a build with a corrected figure,
 * must never overwrite a price/limit an admin already edited via the
 * Admin UI. The initial PlanTierRevision (version 1) is likewise only
 * ever created once per tier — gated on current_revision_id still being
 * null — so reseeding never appends a spurious revision.
 */
class PlanTierSeeder extends Seeder
{
    private const DISCOUNTS = ['monthly' => 0, 'quarterly' => 5, 'semi_annual' => 10, 'annual' => 20];

    /** Starter+ feature set, reused by every tier at or above Starter. */
    private const STARTER_FEATURES = [
        'contracts.templates', 'sms.automated_reminders', 'utilities.manage',
        'tax_reporting.access', 'maintenance.work_orders',
    ];

    /** Basic+ feature set — Starter's features plus the Basic-and-above additions. */
    private const BASIC_FEATURES = [
        ...self::STARTER_FEATURES,
        'vendor_management', 'maintenance.preventive_schedules', 'reports.advanced', 'analytics.advanced',
    ];

    /** Professional+ feature set — Basic's features plus priority support classification. */
    private const PROFESSIONAL_FEATURES = [...self::BASIC_FEATURES, 'support.priority'];

    private const DEFAULT_TIERS = [
        'free' => [
            'name' => 'Free', 'properties_limit' => 1, 'units_limit' => 3, 'team_seats_limit' => 0,
            'features' => [], 'prices' => ['monthly' => 0],
        ],
        'starter' => [
            'name' => 'Starter', 'properties_limit' => 3, 'units_limit' => 10, 'team_seats_limit' => 1,
            'features' => self::STARTER_FEATURES,
            'prices' => ['monthly' => 500, 'quarterly' => 1425, 'semi_annual' => 2700, 'annual' => 4800],
        ],
        'basic' => [
            'name' => 'Basic', 'properties_limit' => 5, 'units_limit' => 25, 'team_seats_limit' => 2,
            'features' => self::BASIC_FEATURES,
            'prices' => ['monthly' => 1000, 'quarterly' => 2850, 'semi_annual' => 5400, 'annual' => 9600],
        ],
        'growth' => [
            'name' => 'Growth', 'properties_limit' => 15, 'units_limit' => 75, 'team_seats_limit' => 5,
            'features' => self::BASIC_FEATURES,
            'prices' => ['monthly' => 2500, 'quarterly' => 7125, 'semi_annual' => 13500, 'annual' => 24000],
        ],
        'professional' => [
            'name' => 'Professional', 'properties_limit' => 50, 'units_limit' => 200, 'team_seats_limit' => 15,
            'features' => self::PROFESSIONAL_FEATURES,
            'prices' => ['monthly' => 5000, 'quarterly' => 14250, 'semi_annual' => 27000, 'annual' => 48000],
        ],
        'business' => [
            'name' => 'Business', 'properties_limit' => 100, 'units_limit' => 500, 'team_seats_limit' => 30,
            'features' => self::PROFESSIONAL_FEATURES,
            'prices' => ['monthly' => 10000, 'quarterly' => 28500, 'semi_annual' => 54000, 'annual' => 96000],
        ],
        'enterprise' => [
            'name' => 'Enterprise', 'properties_limit' => null, 'units_limit' => null, 'team_seats_limit' => null,
            'features' => self::PROFESSIONAL_FEATURES,
            'prices' => [], // No public SKU — custom arrangements only, see SubscriptionService::createCustomTierFor().
        ],
    ];

    public function run(): void
    {
        $sortOrder = 0;

        foreach (self::DEFAULT_TIERS as $key => $tier) {
            $planTier = PlanTier::firstOrCreate(
                ['key' => $key],
                [
                    'name' => $tier['name'],
                    'sort_order' => $sortOrder,
                    'properties_limit' => $tier['properties_limit'],
                    'units_limit' => $tier['units_limit'],
                    'team_seats_limit' => $tier['team_seats_limit'],
                    'tenancies_limit' => null,
                    'features' => $tier['features'],
                    'is_active' => true,
                    'is_custom' => false,
                ]
            );

            if ($planTier->current_revision_id === null) {
                $revision = PlanTierRevision::create([
                    'plan_tier_id' => $planTier->id,
                    'version' => 1,
                    'name_snapshot' => $planTier->name,
                    'properties_limit' => $planTier->properties_limit,
                    'units_limit' => $planTier->units_limit,
                    'team_seats_limit' => $planTier->team_seats_limit,
                    'tenancies_limit' => $planTier->tenancies_limit,
                    'features_snapshot' => $planTier->features,
                    'prices_snapshot' => $tier['prices'],
                    'published_by' => null,
                    'published_at' => now(),
                ]);

                $planTier->update(['current_revision_id' => $revision->id]);
            }

            foreach ($tier['prices'] as $period => $price) {
                SubscriptionPlan::firstOrCreate(
                    ['plan_tier_id' => $planTier->id, 'billing_period' => $period],
                    [
                        'name' => $tier['name'].' — '.ucfirst(str_replace('_', '-', $period)),
                        'price' => $price,
                        'discount_percent' => self::DISCOUNTS[$period],
                        'currency' => 'KES',
                        'is_active' => true,
                    ]
                );
            }

            $sortOrder++;
        }
    }
}
