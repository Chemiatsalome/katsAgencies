<?php

namespace App\Services;

use App\Models\LandlordSubscription;
use App\Models\PlanTier;
use App\Models\Setting;
use App\Models\SubscriptionEntitlementOverride;
use App\Models\User;

/**
 * Centralized entitlement gate — the single place that decides whether a
 * landlord-restrictable feature is currently blocked, and the authoritative
 * resolver of a landlord's effective capacity/feature entitlement. Every
 * restriction funnels through isRestricted() below; nothing essential
 * (account access, viewing existing data, recording/confirming rent
 * payments while valid, a landlord's own direct M-Pesa processing,
 * historical records, receipts, exports, announcements, subscription
 * renewal, support) is ever wired to this service at all — those stay
 * permanently unrestricted by never calling it.
 *
 * Two independent restriction axes compose under one shared mode gate:
 *   - globalRuleFeatures(): the platform-wide unpaid/expired rule
 *     (properties.add, tenants.onboard, rental_payments.manage) — admin
 *     Setting-toggled, applies regardless of purchased tier.
 *   - tierGateableFeatures(): whether the landlord's PURCHASED tier
 *     includes a given capability — resolved from entitlementSnapshotFor(),
 *     never the live PlanTier for a paid subscription (see that method).
 * These are different commercial concepts (spec: "separate global
 * unpaid/expired restrictions from individual paid-tier feature
 * entitlements") and are never presented or configured as one
 * interchangeable list.
 */
class FeatureEntitlementService
{
    /** Exact wording from the subscription-restriction policy — every landlord-side gated call site reuses this string verbatim. */
    public const LANDLORD_RESTRICTION_MESSAGE = 'Your subscription has expired. You can continue accessing your existing records, but recording and confirming new rental payments is temporarily unavailable. Renew your subscription to restore access.';

    /** Exact wording from the subscription-restriction policy — every tenant-side gated call site reuses this string verbatim. Never names an amount, balance or landlord billing detail. */
    public const TENANT_RESTRICTION_MESSAGE = 'Online payments are temporarily unavailable while your landlord resolves their platform subscription. Please contact your landlord directly for alternative payment arrangements. Your existing payment history and receipts remain accessible.';

    /**
     * The full catalogue of restrictable/gateable feature keys and their
     * admin-facing labels, across both axes. `automation.premium` was
     * removed (assessment found no distinct functionality behind it).
     *
     * @return array<string, string>
     */
    public static function restrictableFeatures(): array
    {
        return array_merge(self::globalRuleLabels(), self::tierGateableLabels());
    }

    /** @return array<string, string> */
    private static function globalRuleLabels(): array
    {
        return [
            'properties.add' => 'Adding new properties or units',
            'tenants.onboard' => 'Onboarding new tenants (add, import, create tenancy, send invitations)',
            'rental_payments.manage' => 'Rental payment management (recording/confirming payments, tenant payment initiation and reporting)',
        ];
    }

    /** @return array<string, string> */
    public static function tierGateableLabels(): array
    {
        return [
            'contracts.templates' => 'Contract template creation and management',
            'sms.automated_reminders' => 'Automated SMS rent reminders',
            'utilities.manage' => 'Utility management',
            'tax_reporting.access' => 'Rental tax and income reporting',
            'maintenance.work_orders' => 'Maintenance work orders',
            'vendor_management' => 'Vendor management',
            'maintenance.preventive_schedules' => 'Preventive maintenance schedules',
            'reports.advanced' => 'Advanced financial reports',
            'analytics.advanced' => 'Property Performance & ROI analytics',
            'support.priority' => 'Priority support classification',
        ];
    }

    /** The platform-wide unpaid/expired rule's keys — admin-toggled, independent of purchased tier. */
    public static function globalRuleFeatures(): array
    {
        return array_keys(self::globalRuleLabels());
    }

    /** Keys whose availability depends on the landlord's purchased tier, not platform mode alone. */
    public static function tierGateableFeatures(): array
    {
        return array_keys(self::tierGateableLabels());
    }

    /**
     * Which globalRuleFeatures() keys an admin has actually turned on as
     * currently restricted. Scoped to the global-rule axis only — tier
     * gateable keys are never configured through this Setting; their
     * availability comes entirely from each PlanTier's `features` array.
     * 'rental_payments.manage' ships pre-checked in the default
     * (never-yet-configured) set — still inert everywhere until an admin
     * separately switches the platform to ENFORCED mode.
     */
    public function activeRestrictions(): array
    {
        $stored = (array) json_decode((string) Setting::get('feature_restrictions', '["rental_payments.manage"]'), true);

        return array_values(array_intersect($stored, self::globalRuleFeatures()));
    }

    public function setActiveRestrictions(array $featureKeys): void
    {
        $filtered = array_values(array_intersect($featureKeys, self::globalRuleFeatures()));

        Setting::set('feature_restrictions', json_encode($filtered));
    }

    /**
     * Whether $featureKey is blocked for this landlord right now. Mode is
     * evaluated before either restriction axis — FREE_ACCESS and
     * NOTICE_PERIOD both grant full access by design, for both axes
     * identically, so they can never drift apart.
     */
    public function isRestricted(string $featureKey, int $landlordId): bool
    {
        if (! array_key_exists($featureKey, self::restrictableFeatures())) {
            return false;
        }

        if (app(SubscriptionService::class)->mode() !== SubscriptionService::MODE_ENFORCED) {
            return false;
        }

        if (in_array($featureKey, self::globalRuleFeatures(), true)) {
            return $this->isRestrictedByGlobalRule($featureKey, $landlordId);
        }

        if (in_array($featureKey, self::tierGateableFeatures(), true)) {
            return $this->isRestrictedByTier($featureKey, $landlordId);
        }

        return false;
    }

    /** The original (pre-rewrite) rule, unchanged: blocked unless the landlord's own record currently entitles them. */
    private function isRestrictedByGlobalRule(string $featureKey, int $landlordId): bool
    {
        if (! in_array($featureKey, $this->activeRestrictions(), true)) {
            return false;
        }

        $subscription = LandlordSubscription::where('user_id', $landlordId)->first();

        return ! ($subscription && $subscription->hasCurrentEntitlement());
    }

    /** True unless the landlord's resolved entitlement snapshot includes this feature key. */
    private function isRestrictedByTier(string $featureKey, int $landlordId): bool
    {
        return ! $this->hasFeature($featureKey, $landlordId);
    }

    public function isRestrictedFor(string $featureKey, User $user): bool
    {
        $landlordId = $user->landlordId();

        return $landlordId !== null && $this->isRestricted($featureKey, $landlordId);
    }

    public function hasFeature(string $featureKey, int $landlordId): bool
    {
        return in_array($featureKey, $this->entitlementSnapshotFor($landlordId)['features'], true);
    }

    /** @return array{properties_limit: ?int, units_limit: ?int, team_seats_limit: ?int, tenancies_limit: ?int} */
    public function capacityLimitsFor(int $landlordId): array
    {
        return $this->entitlementSnapshotFor($landlordId)['limits'];
    }

    /**
     * The authoritative entitlement resolution for a landlord — capacity
     * limits AND feature list, from whichever basis actually applies, with
     * administrative overrides layered additively on top. This is what
     * every capacity/feature decision in the app must ultimately read.
     *
     * Resolution order:
     *   1. Effective payment exemption -> its exemption_basis override's
     *      PlanTier, resolved LIVE (an admin exemption is an ongoing
     *      arrangement the admin can change at any time by design, not a
     *      locked-in purchase -- the one legitimate case for reading the
     *      live tier). No exemption_basis override recorded -> default to
     *      Free's limits/features (never "unlimited" by omission).
     *   2. An active/grace subscription with a current, unsuperseded
     *      SubscriptionCoveragePeriod -> that row's frozen
     *      tier_limits_snapshot (covers both paid tiers and the Free tier,
     *      since activateFreeTier() also writes a coverage period). Falls
     *      back to the live tier only for legacy rows with a null
     *      snapshot.
     *   3. Nothing resolves (no subscription, or expired with no grace) ->
     *      Free's live limits/features as the most restrictive sensible
     *      default; the global unpaid/expired rule (not this method) is
     *      what actually blocks such a landlord's write actions.
     *
     * @return array{limits: array{properties_limit: ?int, units_limit: ?int, team_seats_limit: ?int, tenancies_limit: ?int}, features: array<int, string>, source: string}
     */
    public function entitlementSnapshotFor(int $landlordId): array
    {
        $subscription = LandlordSubscription::where('user_id', $landlordId)->first();

        [$limits, $features, $source] = $this->resolveBase($subscription, $landlordId);

        [$limits, $features] = $this->applyOverrides($landlordId, $limits, $features);

        return ['limits' => $limits, 'features' => $features, 'source' => $source];
    }

    private function resolveBase(?LandlordSubscription $subscription, int $landlordId): array
    {
        if ($subscription && $subscription->is_exempt && $subscription->isExemptionEffectiveNow()) {
            $basis = SubscriptionEntitlementOverride::where('user_id', $landlordId)
                ->ofType(SubscriptionEntitlementOverride::TYPE_EXEMPTION_BASIS)
                ->notRevoked()
                ->latest('id')
                ->first();

            $tier = $basis ? PlanTier::find($basis->payload['plan_tier_id'] ?? null) : null;
            $tier ??= $this->freeTier();

            return [$tier?->limits() ?? $this->emptyLimits(), $tier?->features ?? [], 'exemption'];
        }

        if ($subscription && $subscription->hasCurrentEntitlement()) {
            $period = $subscription->currentCoveragePeriod();

            if ($period && $period->tier_limits_snapshot) {
                $snapshot = $period->tier_limits_snapshot;

                return [
                    [
                        'properties_limit' => $snapshot['properties_limit'] ?? null,
                        'units_limit' => $snapshot['units_limit'] ?? null,
                        'team_seats_limit' => $snapshot['team_seats_limit'] ?? null,
                        'tenancies_limit' => $snapshot['tenancies_limit'] ?? null,
                    ],
                    $snapshot['features'] ?? [],
                    'purchased_coverage',
                ];
            }

            // Legacy row predating this rewrite (null snapshot) — fall back to the live tier.
            $tier = $subscription->plan?->tier ?? $this->freeTier();

            return [$tier?->limits() ?? $this->emptyLimits(), $tier?->features ?? [], 'legacy_live_tier'];
        }

        $tier = $this->freeTier();

        return [$tier?->limits() ?? $this->emptyLimits(), $tier?->features ?? [], 'none'];
    }

    private function applyOverrides(int $landlordId, array $limits, array $features): array
    {
        $overrides = SubscriptionEntitlementOverride::where('user_id', $landlordId)
            ->whereIn('type', [SubscriptionEntitlementOverride::TYPE_CAPACITY, SubscriptionEntitlementOverride::TYPE_FEATURE])
            ->notRevoked()
            ->get()
            ->filter(fn (SubscriptionEntitlementOverride $o) => $o->isEffectiveNow());

        foreach ($overrides as $override) {
            if ($override->type === SubscriptionEntitlementOverride::TYPE_CAPACITY) {
                foreach ($override->payload as $key => $delta) {
                    $limitKey = str_ends_with($key, '_limit') ? $key : "{$key}_limit";

                    if (array_key_exists($limitKey, $limits) && $limits[$limitKey] !== null) {
                        $limits[$limitKey] += (int) $delta;
                    }
                    // A null (unlimited) limit stays unlimited — additive overrides never need to apply to it.
                }
            } else {
                $key = $override->payload['key'] ?? null;

                if ($key && ! in_array($key, $features, true)) {
                    $features[] = $key;
                }
            }
        }

        return [$limits, $features];
    }

    private function freeTier(): ?PlanTier
    {
        return PlanTier::where('key', 'free')->first();
    }

    private function emptyLimits(): array
    {
        return ['properties_limit' => 0, 'units_limit' => 0, 'team_seats_limit' => 0, 'tenancies_limit' => 0];
    }
}
