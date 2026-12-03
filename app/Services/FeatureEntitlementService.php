<?php

namespace App\Services;

use App\Models\LandlordSubscription;
use App\Models\Setting;
use App\Models\User;

/**
 * Centralized entitlement gate (Phase 2, item 6) — the single place that
 * decides whether a landlord-restrictable feature is currently blocked.
 * Every restriction funnels through isRestricted() below; nothing essential
 * (account access, viewing existing data, recording/confirming rent
 * payments, a landlord's own direct M-Pesa processing, historical records,
 * receipts, exports, announcements, subscription renewal, support) is ever
 * wired to this service at all — those stay permanently unrestricted by
 * never calling it, which is simpler and safer than trying to enumerate an
 * "always allow" exception list here.
 */
class FeatureEntitlementService
{
    /** Exact wording from the subscription-restriction policy — every landlord-side gated call site reuses this string verbatim. */
    public const LANDLORD_RESTRICTION_MESSAGE = 'Your subscription has expired. You can continue accessing your existing records, but recording and confirming new rental payments is temporarily unavailable. Renew your subscription to restore access.';

    /** Exact wording from the subscription-restriction policy — every tenant-side gated call site reuses this string verbatim. Never names an amount, balance or landlord billing detail. */
    public const TENANT_RESTRICTION_MESSAGE = 'Online payments are temporarily unavailable while your landlord resolves their platform subscription. Please contact your landlord directly for alternative payment arrangements. Your existing payment history and receipts remain accessible.';

    /**
     * The full catalogue of restrictable feature keys and their admin-facing
     * labels. Keys not listed here are simply never restrictable — adding a
     * new one is a one-line addition, not a schema change (restriction
     * state itself lives in Setting, keyed by these strings).
     *
     * @return array<string, string>
     */
    public static function restrictableFeatures(): array
    {
        return [
            'properties.add' => 'Adding new properties or units',
            'tenants.onboard' => 'Onboarding new tenants (add, import, create tenancy, send invitations)',
            // Revised policy: rental payment management is a core commercial
            // feature, not permanently-essential — see this method's own
            // default-active entry below. Covers every NEW payment-creation
            // action (manual recording, landlord confirming a tenant-
            // reported payment, tenant M-Pesa initiation, tenant-reported
            // submission) — never the processing of a transaction that
            // already happened (see this class's isRestricted() docblock
            // and every gated call site's own comment for why callbacks,
            // reconciliation and receipt generation are never touched).
            'rental_payments.manage' => 'Rental payment management (recording/confirming payments, tenant payment initiation and reporting)',
            'reports.advanced' => 'Advanced financial reports',
            'analytics.advanced' => 'Advanced analytics',
            'sms.automated_reminders' => 'Automated SMS rent reminders',
            'automation.premium' => 'Premium automation features',
        ];
    }

    /**
     * Which of the catalogue above an admin has actually turned on as
     * currently restricted. 'rental_payments.manage' ships pre-checked in
     * the default (never-yet-configured) set — still inert everywhere
     * until an admin separately switches the platform to ENFORCED mode
     * (see isRestricted()'s mode check), so this default never causes a
     * deployment-time restriction by itself. An admin can uncheck it like
     * any other key.
     */
    public function activeRestrictions(): array
    {
        return (array) json_decode((string) Setting::get('feature_restrictions', '["rental_payments.manage"]'), true);
    }

    public function setActiveRestrictions(array $featureKeys): void
    {
        $valid = array_keys(self::restrictableFeatures());
        $filtered = array_values(array_intersect($featureKeys, $valid));

        Setting::set('feature_restrictions', json_encode($filtered));
    }

    /**
     * Whether $featureKey is blocked for this landlord right now.
     *
     * Restrictions only ever apply in ENFORCED mode — FREE_ACCESS and
     * NOTICE_PERIOD both grant full access by design (item 4: "all
     * landlords retain full access during the notice period"). Within
     * ENFORCED mode, a landlord who is exempt, within a paid period, or
     * still inside their grace window is never restricted either.
     */
    public function isRestricted(string $featureKey, int $landlordId): bool
    {
        if (! in_array($featureKey, array_keys(self::restrictableFeatures()), true)) {
            return false;
        }

        if (app(SubscriptionService::class)->mode() !== SubscriptionService::MODE_ENFORCED) {
            return false;
        }

        if (! in_array($featureKey, $this->activeRestrictions(), true)) {
            return false;
        }

        $subscription = LandlordSubscription::where('user_id', $landlordId)->first();

        return ! ($subscription && $subscription->hasCurrentEntitlement());
    }

    public function isRestrictedFor(string $featureKey, User $user): bool
    {
        $landlordId = $user->landlordId();

        return $landlordId !== null && $this->isRestricted($featureKey, $landlordId);
    }
}
