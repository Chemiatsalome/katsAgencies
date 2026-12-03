<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\LandlordSubscription;
use App\Models\PlanTier;
use App\Models\Setting;
use App\Models\SubscriptionCoveragePeriod;
use App\Models\SubscriptionEntitlementOverride;
use App\Models\SubscriptionExemptionHistory;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Platform-wide subscription mode, plan configuration, exemptions, and the
 * three-month notice workflow (Phase 2, items 3 and 4). Deliberately
 * separate from SubscriptionPaymentService (payment submission/
 * verification) and FeatureEntitlementService (which features are actually
 * blocked) — this class owns *when* enforcement is allowed to exist at all,
 * not what it blocks or how a landlord pays.
 */
class SubscriptionService
{
    public const MODE_FREE_ACCESS = 'FREE_ACCESS';

    public const MODE_NOTICE_PERIOD = 'NOTICE_PERIOD';

    public const MODE_ENFORCED = 'ENFORCED';

    /** Mandatory deployment default (item 11) — never anything else until an admin explicitly changes it. */
    public function mode(): string
    {
        return (string) Setting::get('subscription_mode', self::MODE_FREE_ACCESS);
    }

    /**
     * Root-cause fix: this used to accept any of the three modes
     * unconditionally, which let an admin flip straight to NOTICE_PERIOD
     * (or even ENFORCED) from a bare mode selector with nothing behind it
     * — exactly the invalid state found in manual testing (NOTICE_PERIOD
     * with no published official notice). This is the single source of
     * truth for the mode now: every caller, UI or direct service call
     * alike, funnels through here, and these two guards are what actually
     * prevent the invalid state from ever being created again — not just
     * the admin UI choosing not to offer the button.
     *
     * - NOTICE_PERIOD requires a genuinely published official notice to
     *   already exist (see hasPublishedOfficialNotice()). The only normal
     *   way to satisfy this before calling setMode() is
     *   recordNoticePublished(), called by AnnouncementService::publish()
     *   for the notice announcement itself — which always records the
     *   notice BEFORE calling setMode(), so that internal call is never
     *   blocked by its own guard.
     * - ENFORCED requires the exact same three conditions
     *   activateScheduledEnforcement() already checks (published notice,
     *   three-calendar-month floor elapsed, delivery confirmed) — applied
     *   here too so a direct/manual setMode(ENFORCED) call can never
     *   bypass the notice requirement the way the old bare mode selector
     *   did. activateScheduledEnforcement() itself still works exactly as
     *   before; it now simply also satisfies this same guard.
     *
     * FREE_ACCESS is never guarded — turning enforcement off, or
     * cancelling a notice-period transition before it enforces anything,
     * must always be immediate (see cancelNoticePeriodTransition()).
     */
    public function setMode(string $mode): void
    {
        if (! in_array($mode, [self::MODE_FREE_ACCESS, self::MODE_NOTICE_PERIOD, self::MODE_ENFORCED], true)) {
            throw new InvalidArgumentException('Unknown subscription mode.');
        }

        if ($mode === self::MODE_NOTICE_PERIOD && ! $this->hasPublishedOfficialNotice()) {
            throw new InvalidArgumentException('NOTICE_PERIOD requires a published official subscription-introduction notice. Use the subscription transition wizard (or publish one from the Communication Centre) first.');
        }

        if ($mode === self::MODE_ENFORCED && $this->mode() !== self::MODE_ENFORCED) {
            $this->guardEnforcementActivation();
        }

        Setting::set('subscription_mode', $mode);
    }

    /** True once the notice this platform's NOTICE_PERIOD/ENFORCED state is measured from genuinely exists and was published — never inferred from the Setting alone. */
    public function hasPublishedOfficialNotice(): bool
    {
        $announcement = $this->noticeAnnouncement();

        return (bool) ($announcement && $announcement->status === 'published');
    }

    /**
     * True when the mode Setting says NOTICE_PERIOD but no published
     * notice actually backs it — the exact invalid state this fix closes
     * off going forward. Only reachable now as a leftover from before this
     * guard existed; surfaced in the admin UI as a one-time recovery
     * prompt (see recoverToFreeAccess()) rather than something a user can
     * recreate.
     */
    public function isInInvalidNoticeState(): bool
    {
        return $this->mode() === self::MODE_NOTICE_PERIOD && ! $this->hasPublishedOfficialNotice();
    }

    /**
     * Same three checks activateScheduledEnforcement() already runs before
     * flipping the mode itself — duplicated deliberately as a setMode()
     * guard (not merged into one) so a direct call can never bypass them,
     * not just the scheduled command's own call path.
     */
    private function guardEnforcementActivation(): void
    {
        if (! $this->hasPublishedOfficialNotice()) {
            throw new InvalidArgumentException('ENFORCED requires a published official subscription-introduction notice — it can never be set directly without one.');
        }

        $floor = $this->earliestPossibleEnforcementDate();

        if (! $floor || now()->lt($floor)) {
            throw new InvalidArgumentException('ENFORCED cannot activate before the three-calendar-month notice period has elapsed ('.($floor?->toDateString() ?? 'unknown').' or later).');
        }

        if (! $this->noticeDeliveryConfirmed()) {
            throw new InvalidArgumentException("ENFORCED cannot activate until the official notice's delivery is confirmed.");
        }
    }

    /**
     * The sanctioned recovery action for isInInvalidNoticeState() (item 3):
     * returns the platform to FREE_ACCESS without touching the notice
     * Setting values or any announcement — never fabricates a publication
     * date or sends anything. The other sanctioned recovery path is simply
     * completing the real notice workflow (the wizard), which satisfies
     * setMode(NOTICE_PERIOD)'s own guard honestly instead of forcing it.
     */
    public function recoverToFreeAccess(): void
    {
        Setting::set('subscription_mode', self::MODE_FREE_ACCESS);
    }

    /**
     * "Cancel Transition" (item 4) — the admin published a notice but
     * decides not to proceed with enforcement after all, before it ever
     * activated. Reverts to FREE_ACCESS and drops the scheduled
     * enforcement date; the published announcement itself is never
     * unpublished or deleted — it stays in Communication Centre history
     * exactly like any other published announcement, and
     * subscription_notice_announcement_id/published_at are left alone so
     * they're simply overwritten if a genuine new notice is published
     * later.
     */
    public function cancelNoticePeriodTransition(): void
    {
        if ($this->mode() !== self::MODE_NOTICE_PERIOD) {
            throw new RuntimeException('The platform is not currently in a notice-period transition.');
        }

        $this->cancelScheduledEnforcement();
        Setting::set('subscription_mode', self::MODE_FREE_ACCESS);
    }

    // --- Plans -----------------------------------------------------------

    public function plans(bool $activeOnly = false): \Illuminate\Support\Collection
    {
        return $activeOnly ? SubscriptionPlan::active()->get() : SubscriptionPlan::all();
    }

    public function createPlan(array $data): SubscriptionPlan
    {
        return SubscriptionPlan::create($data);
    }

    public function updatePlan(SubscriptionPlan $plan, array $data): SubscriptionPlan
    {
        $plan->update($data);

        return $plan->refresh();
    }

    // --- Per-landlord subscription state ----------------------------------

    public function statusFor(int $landlordId): LandlordSubscription
    {
        return LandlordSubscription::firstOrCreate(['user_id' => $landlordId]);
    }

    // --- Free tier activation (Correction 5) -------------------------------

    /**
     * Whether $landlordId's CURRENT portfolio usage fits within Free's
     * capacity (1 property / 3 units / 0 team seats) — the only gate on
     * self-service Free activation. Shared by activateFreeTier() (to
     * enforce it) and effectiveStatusFor() (to explain, for an expired
     * landlord over Free's capacity, why Free isn't being offered as a
     * fallback — applyExpiryAndGrace() never auto-assigns Free, so an
     * over-capacity expired landlord just stays 'expired' until they
     * either shrink their portfolio or buy a paid plan).
     */
    public function canActivateFreeTier(int $landlordId): bool
    {
        $free = PlanTier::where('key', 'free')->first();

        if (! $free) {
            return false;
        }

        $usage = app(LandlordCapacityService::class)->usage($landlordId);
        $limits = $free->currentRevision?->limits() ?? $free->limits();

        foreach (['properties_limit' => 'properties', 'units_limit' => 'units', 'team_seats_limit' => 'team_seats'] as $limitKey => $usageKey) {
            $limit = $limits[$limitKey] ?? null;

            if ($limit !== null && ($usage[$usageKey] ?? 0) > $limit) {
                return false;
            }
        }

        return true;
    }

    /**
     * The ONLY path that ever puts a landlord on Free (Correction 5) — no
     * SubscriptionPayment row at all (Free has no payment lifecycle, and
     * SubscriptionPaymentService::createPaymentRequest() explicitly
     * refuses to create one for the Free SKU). Indefinite: current_period_end
     * stays null, so Free never lapses by time the way a paid plan does.
     * One SubscriptionCoveragePeriod row is still created (amount_paid=0)
     * purely for audit/history consistency with every other activation.
     */
    public function activateFreeTier(User $landlord, User $actor): LandlordSubscription
    {
        if (! $this->canActivateFreeTier($landlord->id)) {
            throw new InvalidArgumentException("Your current portfolio usage exceeds Free's capacity. Choose a paid plan, or reduce your portfolio first.");
        }

        $free = PlanTier::where('key', 'free')->firstOrFail();
        $freePlan = SubscriptionPlan::where('plan_tier_id', $free->id)->where('billing_period', 'monthly')->firstOrFail();
        $revision = $free->currentRevision;

        return DB::transaction(function () use ($landlord, $actor, $free, $freePlan, $revision) {
            User::where('id', $landlord->id)->lockForUpdate()->first();

            $subscription = $this->statusFor($landlord->id);

            $subscription->update([
                'subscription_plan_id' => $freePlan->id,
                'status' => 'active',
                'current_period_start' => Carbon::today(),
                'current_period_end' => null,
                'grace_period_ends_at' => null,
            ]);

            SubscriptionCoveragePeriod::create([
                'user_id' => $landlord->id,
                'landlord_subscription_id' => $subscription->id,
                'subscription_payment_id' => null,
                'plan_id' => $freePlan->id,
                'plan_tier_id' => $free->id,
                'plan_tier_revision_id' => $revision?->id,
                'source' => 'purchase',
                'period_start' => Carbon::today(),
                'period_end' => null,
                'amount_paid' => '0.00',
                'currency' => $freePlan->currency,
                'plan_name_snapshot' => $freePlan->name,
                'price_snapshot' => '0.00',
                'tier_limits_snapshot' => [...($revision?->limits() ?? $free->limits()), 'features' => $revision?->features_snapshot ?? $free->features ?? []],
                'created_by' => $actor->id,
            ]);

            return $subscription->refresh();
        });
    }

    /**
     * Admin grants a complimentary/exempt subscription. $startsAt/$endsAt
     * are both optional and independent: no start = effective immediately;
     * no end = indefinite (the original, still-supported behavior for a
     * bare boolean exemption). A dated exemption that hasn't started yet
     * is NOT entitlement today — see LandlordSubscription::
     * isExemptionEffectiveNow()/isExemptionScheduled() — it is granted and
     * recorded now, but "Exemption scheduled" until its own start date
     * actually arrives. Notifies the landlord through the existing
     * notification infrastructure unless suppressed (tests, or a caller
     * that will notify separately).
     *
     * Correction 9/10: $entitlementBasis optionally records WHICH tier's
     * capacity/features apply while exempt, as an exemption_basis
     * SubscriptionEntitlementOverride row (FeatureEntitlementService::
     * resolveBase() reads it) — not a column on landlord_subscriptions
     * directly, so it's historyable/revocable like every other override.
     * Omitting it leaves the exemption on Free's limits (the safe
     * default resolveBase() already falls back to).
     */
    public function grantExemption(
        int $landlordId,
        string $reason,
        User $admin,
        ?string $reasonCategory = null,
        ?Carbon $startsAt = null,
        ?Carbon $endsAt = null,
        bool $notify = true,
        ?PlanTier $entitlementBasis = null,
    ): LandlordSubscription {
        $subscription = DB::transaction(function () use ($landlordId, $reason, $admin, $reasonCategory, $startsAt, $endsAt, $entitlementBasis) {
            $subscription = $this->statusFor($landlordId);

            $subscription->update([
                'is_exempt' => true,
                'status' => 'exempt',
                'exemption_starts_at' => $startsAt,
                'exemption_ends_at' => $endsAt,
                'exemption_reason' => $reason,
                'exemption_reason_category' => $reasonCategory,
                'exempted_by' => $admin->id,
                'exempted_at' => now(),
            ]);

            $override = null;

            if ($entitlementBasis) {
                $override = SubscriptionEntitlementOverride::create([
                    'user_id' => $landlordId,
                    'type' => SubscriptionEntitlementOverride::TYPE_EXEMPTION_BASIS,
                    'payload' => ['plan_tier_id' => $entitlementBasis->id],
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'reason' => $reason,
                    'reason_category' => $reasonCategory,
                    'created_by' => $admin->id,
                ]);
            }

            $this->recordExemptionHistory($landlordId, 'granted', $admin, $reason, $reasonCategory, $startsAt, $endsAt, $entitlementBasis?->id, $override?->id);

            return $subscription->refresh();
        });

        if ($notify) {
            $this->notifyExemptionChange($subscription, 'granted');
        }

        return $subscription;
    }

    /**
     * Change an existing exemption's dates/reason without re-granting from
     * scratch (same accountability trail — logged as a dirty update on the
     * same row, not a second grant). Revocation is modifyExemption's
     * logical opposite but kept as its own method below since it also has
     * to recompute 'status' from hasCurrentEntitlement() the exact way the
     * item-1 ordering fix already guards.
     */
    public function modifyExemption(int $landlordId, string $reason, User $admin, ?string $reasonCategory, ?Carbon $startsAt, ?Carbon $endsAt): LandlordSubscription
    {
        $subscription = DB::transaction(function () use ($landlordId, $reason, $reasonCategory, $startsAt, $endsAt, $admin) {
            $subscription = $this->statusFor($landlordId);

            abort_unless($subscription->is_exempt, 404, 'This landlord has no active exemption to modify.');

            $subscription->update([
                'exemption_starts_at' => $startsAt,
                'exemption_ends_at' => $endsAt,
                'exemption_reason' => $reason,
                'exemption_reason_category' => $reasonCategory,
                'exempted_by' => $admin->id,
                'exempted_at' => now(),
            ]);

            $this->recordExemptionHistory($landlordId, 'modified', $admin, $reason, $reasonCategory, $startsAt, $endsAt);

            return $subscription->refresh();
        });

        $this->notifyExemptionChange($subscription, 'modified');

        return $subscription;
    }

    /** Append-only audit row for every grant/modify/revoke of the payment exemption, and (via $overrideId) every override create/revoke. */
    private function recordExemptionHistory(int $landlordId, string $action, ?User $admin, ?string $reason = null, ?string $reasonCategory = null, ?Carbon $startsAt = null, ?Carbon $endsAt = null, ?int $planTierId = null, ?int $overrideId = null): void
    {
        SubscriptionExemptionHistory::create([
            'user_id' => $landlordId,
            'action' => $action,
            'override_id' => $overrideId,
            'plan_tier_id' => $planTierId,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'reason' => $reason,
            'reason_category' => $reasonCategory,
            'performed_by' => $admin?->id,
            'performed_at' => now(),
        ]);
    }

    /**
     * Human-readable warnings only — never a hard block. "Never silently
     * shorten/overwrite/consume a verified paid period" means the admin
     * must SEE the conflict and decide, not that granting is refused
     * outright; a legitimate business reason to stack an exemption on top
     * of a paid period can exist (e.g. goodwill for a service outage).
     *
     * @return string[]
     */
    public function exemptionOverlapWarnings(int $landlordId, ?Carbon $startsAt, ?Carbon $endsAt): array
    {
        $warnings = [];
        $subscription = LandlordSubscription::where('user_id', $landlordId)->first();
        $rangeStart = $startsAt ?? Carbon::today();
        $rangeEnd = $endsAt; // null = open-ended, always "overlaps" anything from rangeStart onward

        $overlaps = function (?Carbon $otherStart, ?Carbon $otherEnd) use ($rangeStart, $rangeEnd): bool {
            if (! $otherStart && ! $otherEnd) {
                return false;
            }
            $otherStart ??= Carbon::minValue();
            $otherEnd ??= Carbon::maxValue();
            $effectiveRangeEnd = $rangeEnd ?? Carbon::maxValue();

            return $rangeStart->lte($otherEnd) && $effectiveRangeEnd->gte($otherStart);
        };

        if ($subscription && ! $subscription->is_exempt && $subscription->current_period_start && $subscription->current_period_end
            && $overlaps($subscription->current_period_start, $subscription->current_period_end)) {
            $period = $subscription->current_period_start->toFormattedDateString().' to '.$subscription->current_period_end->toFormattedDateString();
            $warnings[] = "This landlord has a verified paid subscription period ({$period}) that overlaps the exemption dates — it will not be shortened or overwritten, but review whether stacking both is intended.";
        }

        if ($subscription && $subscription->is_exempt && $overlaps($subscription->exemption_starts_at, $subscription->exemption_ends_at)) {
            $warnings[] = 'This landlord already has an existing exemption whose dates overlap this one — review before replacing it.';
        }

        $pendingPayment = \App\Models\SubscriptionPayment::where('user_id', $landlordId)
            ->whereIn('status', ['pending_submission', 'submitted'])->latest()->first();

        if ($pendingPayment) {
            $warnings[] = 'This landlord has a payment awaiting verification — granting an exemption now does not cancel it; resolve or reject it separately if it should not proceed.';
        }

        return $warnings;
    }

    /**
     * Per-landlord, not a Communication Centre broadcast (AnnouncementService
     * is for all-landlords notices like the subscription-introduction one) —
     * this reuses the same underlying NotificationService every other
     * targeted, one-recipient notice in this app already goes through.
     */
    private function notifyExemptionChange(LandlordSubscription $subscription, string $action): void
    {
        $landlord = $subscription->user ?? User::find($subscription->user_id);

        if (! $landlord) {
            return;
        }

        $subscriptionUrl = route('landlord.subscription.index');

        $when = match (true) {
            $subscription->exemption_starts_at && $subscription->exemption_ends_at =>
                'covering '.$subscription->exemption_starts_at->toFormattedDateString().' to '.$subscription->exemption_ends_at->toFormattedDateString(),
            (bool) $subscription->exemption_starts_at => 'starting '.$subscription->exemption_starts_at->toFormattedDateString().', with no end date set',
            (bool) $subscription->exemption_ends_at => 'effective immediately, ending '.$subscription->exemption_ends_at->toFormattedDateString(),
            default => 'effective immediately, with no end date set',
        };

        $title = match ($action) {
            'granted' => 'Complimentary Access Granted',
            'modified' => 'Complimentary Access Updated',
            default => 'Complimentary Access Ended',
        };

        $body = match ($action) {
            'revoked' => "Your complimentary access has ended. See your Subscription page for your current status and, if applicable, when a subscription payment is next required.",
            default => "Your account has been granted complimentary access ({$when}). No subscription payment is required while this is in effect. See your Subscription page for details.",
        };

        app(NotificationService::class)->notify($landlord, 'subscription_exemption_'.$action, $title, $body.' '.$subscriptionUrl, ['in_app']);
    }

    /**
     * Root-cause fix (Stage 3-9 item 1): the old version built the update()
     * array in one call — `['is_exempt' => false, 'status' =>
     * $subscription->hasCurrentEntitlement() ? ... ]` — and PHP evaluates
     * that array's values, including the hasCurrentEntitlement() call,
     * BEFORE update() ever runs, so it read the in-memory object's STALE
     * is_exempt (still true) rather than the value about to be saved. That
     * let hasCurrentEntitlement()'s `if ($this->is_exempt) return true;`
     * short-circuit, leaving status='active' with no plan or period dates
     * once the real correction below is applied, re-deriving against the
     * already-false value — see reconcileGhostActiveSubscriptions() for the
     * one-time correction of records this already produced. Wrapped in a
     * transaction (two writes to the same row) for atomicity.
     */
    public function revokeExemption(int $landlordId, ?User $admin = null): LandlordSubscription
    {
        $subscription = DB::transaction(function () use ($landlordId, $admin) {
            $subscription = $this->statusFor($landlordId);
            $subscription->update(['is_exempt' => false, 'exemption_starts_at' => null, 'exemption_ends_at' => null]);
            $subscription->refresh();
            $subscription->update(['status' => $subscription->hasCurrentEntitlement() ? 'active' : 'inactive']);

            // The exemption_basis override (if any) is specific to THIS
            // exemption — revoking the exemption revokes its basis too,
            // rather than leaving an orphaned override that would silently
            // apply again if the landlord were ever re-exempted without a
            // fresh basis being chosen.
            SubscriptionEntitlementOverride::where('user_id', $landlordId)
                ->ofType(SubscriptionEntitlementOverride::TYPE_EXEMPTION_BASIS)
                ->notRevoked()
                ->get()
                ->each(fn (SubscriptionEntitlementOverride $o) => $o->update(['revoked_at' => now(), 'revoked_by' => $admin?->id]));

            $this->recordExemptionHistory($landlordId, 'revoked', $admin);

            return $subscription->refresh();
        });

        $this->notifyExemptionChange($subscription, 'revoked');

        return $subscription;
    }

    // --- Standalone overrides (Correction 9/10) ---------------------------
    // Capacity/feature overrides are independent of whether a payment
    // exemption exists at all — e.g. "+1 extra property for this Basic
    // landlord" granted on its own, with no exemption involved.

    /** @param array<string, int> $deltas e.g. ['properties' => 1] — additive; a null (unlimited) limit stays unlimited regardless. */
    public function grantCapacityOverride(int $landlordId, array $deltas, string $reason, User $admin, ?string $reasonCategory = null, ?Carbon $startsAt = null, ?Carbon $endsAt = null): SubscriptionEntitlementOverride
    {
        return $this->grantOverride($landlordId, SubscriptionEntitlementOverride::TYPE_CAPACITY, $deltas, $reason, $admin, $reasonCategory, $startsAt, $endsAt);
    }

    public function grantFeatureOverride(int $landlordId, string $featureKey, string $reason, User $admin, ?string $reasonCategory = null, ?Carbon $startsAt = null, ?Carbon $endsAt = null): SubscriptionEntitlementOverride
    {
        return $this->grantOverride($landlordId, SubscriptionEntitlementOverride::TYPE_FEATURE, ['key' => $featureKey], $reason, $admin, $reasonCategory, $startsAt, $endsAt);
    }

    private function grantOverride(int $landlordId, string $type, array $payload, string $reason, User $admin, ?string $reasonCategory, ?Carbon $startsAt, ?Carbon $endsAt): SubscriptionEntitlementOverride
    {
        return DB::transaction(function () use ($landlordId, $type, $payload, $reason, $admin, $reasonCategory, $startsAt, $endsAt) {
            $override = SubscriptionEntitlementOverride::create([
                'user_id' => $landlordId,
                'type' => $type,
                'payload' => $payload,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'reason' => $reason,
                'reason_category' => $reasonCategory,
                'created_by' => $admin->id,
            ]);

            $this->recordExemptionHistory($landlordId, 'granted', $admin, $reason, $reasonCategory, $startsAt, $endsAt, null, $override->id);

            return $override;
        });
    }

    /** Soft revoke (never deleted) — same accountability trail as revokeExemption(). */
    public function revokeOverride(int $overrideId, User $admin): SubscriptionEntitlementOverride
    {
        return DB::transaction(function () use ($overrideId, $admin) {
            $override = SubscriptionEntitlementOverride::findOrFail($overrideId);

            abort_if($override->isRevoked(), 404, 'This override has already been revoked.');

            $override->update(['revoked_at' => now(), 'revoked_by' => $admin->id]);

            $this->recordExemptionHistory($override->user_id, 'revoked', $admin, $override->reason, $override->reason_category, $override->starts_at, $override->ends_at, null, $override->id);

            return $override->refresh();
        });
    }

    /**
     * The exact buggy signature revokeExemption() used to be able to
     * produce: 'active' with is_exempt already false but no plan or period
     * dates at all — i.e. nothing actually backs the 'active' status. Never
     * matches a genuinely paid, exempt, or legitimately-inactive/expired
     * record (those all have a plan, period dates, or is_exempt=true) —
     * deliberately narrow so this can never "correct" a record that was
     * never actually broken.
     */
    public function findGhostActiveSubscriptions(): \Illuminate\Support\Collection
    {
        return LandlordSubscription::where('status', 'active')
            ->where('is_exempt', false)
            ->whereNull('subscription_plan_id')
            ->whereNull('current_period_start')
            ->whereNull('current_period_end')
            ->get();
    }

    /**
     * Idempotent: correcting an already-corrected record (status already
     * 'inactive') simply won't match findGhostActiveSubscriptions() again,
     * so running this more than once is always safe. $dryRun (the default)
     * reports what WOULD be corrected without writing anything — see
     * subscriptions:reconcile-ghost-active, the console command this backs.
     *
     * @return array{found: int, corrected: int, landlord_ids: array<int, int>}
     */
    public function reconcileGhostActiveSubscriptions(bool $dryRun = true): array
    {
        $affected = $this->findGhostActiveSubscriptions();

        if (! $dryRun) {
            DB::transaction(function () use ($affected) {
                foreach ($affected as $subscription) {
                    // The honest status hasCurrentEntitlement() would derive
                    // for a record with no plan/dates/exemption — exactly
                    // what the fixed revokeExemption() would have set.
                    $subscription->update(['status' => 'inactive']);
                }
            });
        }

        return [
            'found' => $affected->count(),
            'corrected' => $dryRun ? 0 : $affected->count(),
            'landlord_ids' => $affected->pluck('user_id')->all(),
        ];
    }

    /** Admin manually extends a landlord's current period by N days — e.g. goodwill, dispute resolution. */
    public function extend(int $landlordId, int $days): LandlordSubscription
    {
        $subscription = $this->statusFor($landlordId);
        $base = $subscription->current_period_end && $subscription->current_period_end->isFuture()
            ? $subscription->current_period_end
            : Carbon::today();

        $subscription->update(['current_period_end' => $base->copy()->addDays($days), 'status' => 'active']);

        return $subscription->refresh();
    }

    public function graceDays(): int
    {
        return (int) Setting::get('subscription_grace_period_days', 7);
    }

    public function setGraceDays(int $days): void
    {
        Setting::set('subscription_grace_period_days', (string) max(0, $days));
    }

    /**
     * Run by the daily scheduled command. A subscription whose paid period
     * just lapsed enters its grace window (never restricted during grace —
     * see LandlordSubscription::hasCurrentEntitlement()); a subscription
     * whose grace window has also lapsed is marked 'expired'. Exempt
     * landlords are never touched — is_exempt alone already grants
     * permanent entitlement regardless of status.
     *
     * @return array{entered_grace: int, expired: int}
     */
    public function applyExpiryAndGrace(): array
    {
        $today = Carbon::today();
        $enteredGrace = 0;
        $expired = 0;

        LandlordSubscription::where('is_exempt', false)
            ->where('status', 'active')
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '<', $today->toDateString())
            ->whereNull('grace_period_ends_at')
            ->get()
            ->each(function (LandlordSubscription $subscription) use (&$enteredGrace) {
                $subscription->update(['grace_period_ends_at' => $subscription->current_period_end->copy()->addDays($this->graceDays())]);
                $enteredGrace++;
            });

        LandlordSubscription::where('is_exempt', false)
            ->whereIn('status', ['active'])
            ->whereNotNull('grace_period_ends_at')
            ->where('grace_period_ends_at', '<', $today->toDateString())
            ->get()
            ->each(function (LandlordSubscription $subscription) use (&$expired) {
                $subscription->update(['status' => 'expired']);
                $expired++;
            });

        return ['entered_grace' => $enteredGrace, 'expired' => $expired];
    }

    // --- Scheduled downgrades / billing-period changes (Correction 8) ----

    /**
     * Schedules a downgrade to $newPlan — never immediate (unlike
     * upgradeNow(), which is funded by credit/payment right now; a
     * downgrade never forfeits coverage the landlord already paid for).
     * Takes effect only once the CURRENTLY paid period actually runs out,
     * and is a pointer change only: no payment is collected and no
     * SubscriptionCoveragePeriod is created here, since nothing new has
     * been purchased — this only decides what plan the landlord resumes
     * on next time they actually pay. (During grace, or for a landlord
     * with no coverage at all, "effective" is simply today — there's no
     * remaining paid value to protect.)
     */
    public function scheduleDowngrade(int $landlordId, SubscriptionPlan $newPlan, User $actor): LandlordSubscription
    {
        return $this->schedulePlanChange($landlordId, $newPlan, 'downgrade', $actor);
    }

    /** Same mechanics as scheduleDowngrade(), for a same-tier billing-period change (e.g. monthly -> annual) that a landlord wants to take effect at their next renewal rather than paying for a second, overlapping period right now. */
    public function schedulePeriodChange(int $landlordId, SubscriptionPlan $newPlan, User $actor): LandlordSubscription
    {
        return $this->schedulePlanChange($landlordId, $newPlan, 'billing_period_change', $actor);
    }

    private function schedulePlanChange(int $landlordId, SubscriptionPlan $newPlan, string $changeType, User $actor): LandlordSubscription
    {
        $subscription = $this->statusFor($landlordId);

        if ($subscription->hasPendingPlanChange()) {
            throw new InvalidArgumentException('A plan change is already scheduled for this subscription — cancel it before scheduling another.');
        }

        // Correction 8: re-validated against CURRENT usage now, at
        // schedule time. Usage can still grow before the effective date
        // arrives — applyScheduledPlanChanges() re-checks again then.
        $this->assertUsageFitsPlan($landlordId, $newPlan);

        $effectiveAt = $subscription->current_period_end && $subscription->current_period_end->isFuture()
            ? $subscription->current_period_end->copy()
            : Carbon::today();

        $subscription->update([
            'pending_plan_id' => $newPlan->id,
            'pending_change_type' => $changeType,
            'pending_change_effective_at' => $effectiveAt,
            'pending_change_requested_at' => now(),
            'pending_change_requested_by' => $actor->id,
        ]);

        return $subscription->refresh();
    }

    public function cancelScheduledPlanChange(int $landlordId): LandlordSubscription
    {
        $subscription = $this->statusFor($landlordId);

        $subscription->update([
            'pending_plan_id' => null,
            'pending_change_type' => null,
            'pending_change_effective_at' => null,
            'pending_change_requested_at' => null,
            'pending_change_requested_by' => null,
        ]);

        return $subscription->refresh();
    }

    /**
     * Throws if $landlordId's CURRENT usage (properties/units/team seats —
     * invited+active, per Correction 8 — /tenancies) would already exceed
     * $plan's tier limits. A custom/enterprise plan with no tier has no
     * capacity ceiling to check at all.
     */
    private function assertUsageFitsPlan(int $landlordId, SubscriptionPlan $plan): void
    {
        $tier = $plan->tier;
        $limits = $tier?->currentRevision?->limits() ?? $tier?->limits();

        if (! $limits) {
            return;
        }

        $usage = app(LandlordCapacityService::class)->usage($landlordId);

        $map = [
            'properties_limit' => 'properties',
            'units_limit' => 'units',
            'team_seats_limit' => 'team_seats',
            'tenancies_limit' => 'tenancies',
        ];

        foreach ($map as $limitKey => $usageKey) {
            $limit = $limits[$limitKey] ?? null;

            if ($limit !== null && ($usage[$usageKey] ?? 0) > $limit) {
                throw new InvalidArgumentException("Current {$usageKey} usage ({$usage[$usageKey]}) exceeds {$plan->name}'s limit ({$limit}). Reduce usage before scheduling this change.");
            }
        }
    }

    /**
     * Run by the daily scheduled command, alongside applyExpiryAndGrace().
     * A scheduled downgrade/billing-period change only ever applies once
     * its effective date has arrived, and only if CURRENT usage (which may
     * have grown since it was scheduled — Correction 8) still fits the
     * target plan. One that no longer fits is left pending — never
     * force-applied over capacity, never silently cancelled — so it stays
     * visible via blockedScheduledPlanChanges() until the mismatch is
     * resolved or the change is cancelled.
     *
     * @return array{applied: int, blocked: int}
     */
    public function applyScheduledPlanChanges(): array
    {
        $today = Carbon::today();
        $applied = 0;
        $blocked = 0;

        LandlordSubscription::whereNotNull('pending_plan_id')
            ->whereNotNull('pending_change_effective_at')
            ->where('pending_change_effective_at', '<=', $today->toDateString())
            ->get()
            ->each(function (LandlordSubscription $subscription) use (&$applied, &$blocked) {
                DB::transaction(function () use ($subscription, &$applied, &$blocked) {
                    User::where('id', $subscription->user_id)->lockForUpdate()->first();
                    $locked = LandlordSubscription::where('id', $subscription->id)->lockForUpdate()->first();

                    if (! $locked || $locked->pending_plan_id === null) {
                        return;
                    }

                    $newPlan = SubscriptionPlan::find($locked->pending_plan_id);

                    if (! $newPlan) {
                        $locked->update([
                            'pending_plan_id' => null, 'pending_change_type' => null,
                            'pending_change_effective_at' => null, 'pending_change_requested_at' => null,
                            'pending_change_requested_by' => null,
                        ]);

                        return;
                    }

                    try {
                        $this->assertUsageFitsPlan($locked->user_id, $newPlan);
                    } catch (InvalidArgumentException) {
                        $blocked++;

                        return;
                    }

                    $locked->update([
                        'subscription_plan_id' => $newPlan->id,
                        'pending_plan_id' => null,
                        'pending_change_type' => null,
                        'pending_change_effective_at' => null,
                        'pending_change_requested_at' => null,
                        'pending_change_requested_by' => null,
                    ]);

                    $applied++;
                });
            });

        return ['applied' => $applied, 'blocked' => $blocked];
    }

    /** Scheduled changes whose effective date has arrived but can't yet apply — current usage no longer fits the target plan. Admin/landlord-reviewable, same spirit as SubscriptionPaymentService::activationHeldPayments(). */
    public function blockedScheduledPlanChanges(): \Illuminate\Support\Collection
    {
        return LandlordSubscription::whereNotNull('pending_plan_id')
            ->whereNotNull('pending_change_effective_at')
            ->where('pending_change_effective_at', '<=', Carbon::today()->toDateString())
            ->with(['user', 'pendingPlan'])
            ->get()
            ->filter(function (LandlordSubscription $subscription) {
                try {
                    $this->assertUsageFitsPlan($subscription->user_id, $subscription->pendingPlan);

                    return false;
                } catch (InvalidArgumentException) {
                    return true;
                }
            })
            ->values();
    }

    // --- Three-month notice workflow (item 4) -----------------------------

    public function noticeAnnouncementId(): ?int
    {
        $id = Setting::get('subscription_notice_announcement_id');

        return $id ? (int) $id : null;
    }

    public function noticeAnnouncement(): ?Announcement
    {
        $id = $this->noticeAnnouncementId();

        return $id ? Announcement::find($id) : null;
    }

    public function noticePublishedAt(): ?Carbon
    {
        $value = Setting::get('subscription_notice_published_at');

        return $value ? Carbon::parse($value) : null;
    }

    public function enforcementDate(): ?Carbon
    {
        $value = Setting::get('subscription_enforcement_date');

        return $value ? Carbon::parse($value) : null;
    }

    /**
     * Called by AnnouncementService::publish() exactly once, only for the
     * announcement actually flagged starts_notice_period — never called
     * directly. Moves the platform from FREE_ACCESS into NOTICE_PERIOD and
     * records the official publication date this notice period is measured
     * from. A later REVISED notice (see reviseNoticeAnnouncement()) calls
     * this again with the new announcement, which is what resets the clock.
     */
    public function recordNoticePublished(Announcement $announcement): void
    {
        Setting::set('subscription_notice_announcement_id', (string) $announcement->id);
        Setting::set('subscription_notice_published_at', now()->toDateTimeString());
        Setting::forget('subscription_enforcement_date');
        Setting::forget('subscription_notice_delivery_confirmed');

        if ($this->mode() === self::MODE_FREE_ACCESS) {
            $this->setMode(self::MODE_NOTICE_PERIOD);
        }
    }

    /** The earliest date enforcement could legally start — at least 3 calendar months after the official publication. */
    public function earliestPossibleEnforcementDate(): ?Carbon
    {
        $published = $this->noticePublishedAt();

        return $published ? $published->copy()->addMonths(3)->startOfDay() : null;
    }

    /**
     * Admin schedules the enforcement date — must be on/after the
     * 3-calendar-month floor. Does not itself flip the mode to ENFORCED;
     * that only happens via activateScheduledEnforcement() once the date
     * arrives AND notice delivery is confirmed (see that method).
     */
    public function scheduleEnforcement(Carbon $date): void
    {
        $floor = $this->earliestPossibleEnforcementDate();

        if (! $floor) {
            throw new RuntimeException('No subscription-introduction notice has been published yet — publish one before scheduling enforcement.');
        }

        if ($date->lt($floor)) {
            throw new InvalidArgumentException('Enforcement must start at least 3 calendar months after the notice was published ('.$floor->toDateString().' or later).');
        }

        Setting::set('subscription_enforcement_date', $date->toDateString());
    }

    /**
     * Stage 3-9 item 5: an advance payment schedules a landlord's paid
     * period to begin on the enforcement date, not the payment date — so
     * moving that date after such payments were already collected must
     * move their scheduled period with it, never leave them pointing at a
     * date that no longer means anything. Only subscriptions still
     * scheduled in the future (not yet started) are touched; anything
     * already active or expired is untouched. Affected landlords are
     * notified individually (reused NotificationService, matching the
     * announcement-content requirement elsewhere in this phase) rather than
     * only via the general announcement, since this is a change to their
     * own paid period specifically.
     */
    public function postponeEnforcement(Carbon $date): void
    {
        $oldDate = $this->enforcementDate();

        $this->scheduleEnforcement($date);

        if (! $oldDate || $oldDate->isSameDay($date)) {
            return;
        }

        $deltaDays = $oldDate->diffInDays($date, false);

        // Only a subscription whose scheduled start was tied to exactly the
        // old enforcement date — an early renewal stacked on top of one
        // (computeSchedule()'s "extend from there" case) would have a later
        // current_period_end but the same current_period_start, so this
        // still finds and shifts it correctly; a subscription that started
        // for an unrelated reason (coincidentally future-dated) is untouched.
        LandlordSubscription::whereDate('current_period_start', $oldDate->toDateString())
            ->get()
            ->each(function (LandlordSubscription $subscription) use ($deltaDays, $date) {
                $newEnd = $subscription->current_period_end
                    ? $subscription->current_period_end->copy()->addDays($deltaDays)
                    : null;

                $subscription->update([
                    'current_period_start' => $date->copy()->startOfDay(),
                    'current_period_end' => $newEnd,
                ]);

                // The quotation captured at request time (see
                // SubscriptionPaymentService::createPaymentRequest()) is
                // what activateSubscriptionFor() actually applies — a
                // scheduling-only shift like this one must move the quoted
                // dates along with the subscription they produced, or the
                // two would silently disagree. Deliberately not a
                // commercial-value change: price/discount/entitlements in
                // the quotation are left untouched.
                SubscriptionPayment::where('user_id', $subscription->user_id)
                    ->where('status', 'verified')
                    ->whereDate('period_start', $oldDate->toDateString())
                    ->get()
                    ->each(function (SubscriptionPayment $payment) use ($deltaDays, $date) {
                        $payment->update([
                            'period_start' => $date->copy()->startOfDay(),
                            'period_end' => $payment->period_end?->copy()->addDays($deltaDays),
                            'quoted_period_start' => $payment->quoted_period_start ? $date->copy()->startOfDay() : null,
                            'quoted_period_end' => $payment->quoted_period_end?->copy()->addDays($deltaDays),
                        ]);
                    });

                // An advance payment this far ahead of its own start date is
                // typically already activated (verified before enforcement
                // arrives is the whole point of "advance") — its
                // SubscriptionCoveragePeriod snapshot needs the same
                // scheduling-only shift, or FeatureEntitlementService's
                // date-range lookups would use stale dates that now
                // disagree with the subscription row above. Still not a
                // commercial-value change — only period_start/period_end
                // move; the frozen tier_limits_snapshot/price_snapshot
                // never do.
                SubscriptionCoveragePeriod::where('landlord_subscription_id', $subscription->id)
                    ->whereNull('superseded_at')
                    ->whereDate('period_start', $oldDate->toDateString())
                    ->get()
                    ->each(function (SubscriptionCoveragePeriod $period) use ($deltaDays, $date) {
                        $period->update([
                            'period_start' => $date->copy()->startOfDay(),
                            'period_end' => $period->period_end?->copy()->addDays($deltaDays),
                        ]);
                    });

                app(NotificationService::class)->notify(
                    User::find($subscription->user_id),
                    'subscription_advance_period_rescheduled',
                    'Your Subscription Start Date Has Moved',
                    'The subscription enforcement date changed, so the paid period you already secured now begins on '.$date->toFormattedDateString().' instead of the previous date. Your access and the length of your paid period are unaffected.',
                    ['in_app', 'email'],
                );
            });
    }

    public function cancelScheduledEnforcement(): void
    {
        Setting::forget('subscription_enforcement_date');
    }

    /**
     * An admin's explicit attestation that the notice reached landlords —
     * mirrors NotificationService::reconcileManually()'s "evidence, not a
     * guess" pattern. Required before enforcement can ever activate (see
     * activateScheduledEnforcement()) whenever any recipient's delivery is
     * a confirmed failure; a clean delivery (no failed recipients at all)
     * does not need this — see noticeDeliveryConfirmed().
     */
    public function confirmNoticeDeliveryManually(User $admin): void
    {
        if (! $admin->hasRole('admin')) {
            throw new RuntimeException('Only an administrator can confirm notice delivery.');
        }

        Setting::set('subscription_notice_delivery_confirmed', '1');
    }

    /**
     * Enforcement must never activate on elapsed time alone — this is the
     * gate. True when the notice announcement exists, is published, has no
     * recipient with a confirmed-failed delivery, or an admin has manually
     * attested delivery despite a failure (e.g. after resolving it another
     * way). False blocks activateScheduledEnforcement() outright.
     */
    public function noticeDeliveryConfirmed(): bool
    {
        $announcement = $this->noticeAnnouncement();

        if (! $announcement || $announcement->status !== 'published') {
            return false;
        }

        if (! $announcement->hasFailedDeliveries()) {
            return true;
        }

        return Setting::get('subscription_notice_delivery_confirmed', '') === '1';
    }

    /**
     * Run by the daily scheduled command (subscriptions:enforce-schedule).
     * Flips mode to ENFORCED only when every one of: a date was scheduled,
     * that date has arrived, and noticeDeliveryConfirmed() is true. Any one
     * missing leaves the platform exactly as it was and is never retried
     * automatically beyond the next scheduled run — a failed notice must be
     * resolved by an admin (see Communication Centre), not silently bypassed
     * by elapsed time.
     */
    public function activateScheduledEnforcement(): bool
    {
        $date = $this->enforcementDate();

        if (! $date || $date->isFuture()) {
            return false;
        }

        if (! $this->noticeDeliveryConfirmed()) {
            return false;
        }

        $this->setMode(self::MODE_ENFORCED);

        return true;
    }

    public function isInNoticePeriod(): bool
    {
        return $this->mode() === self::MODE_NOTICE_PERIOD;
    }

    public function reminderDaysBeforeEnforcement(): array
    {
        $raw = (string) Setting::get('subscription_reminder_days_before', '30,14,7,1');

        return array_filter(array_map('intval', explode(',', $raw)));
    }

    /**
     * The single reusable "what should this landlord actually see" answer
     * — the landlord Subscription page, the dashboard banner, and the
     * admin landlord-overview table all call this instead of each
     * re-deriving their own reading of mode + LandlordSubscription status
     * (item 7: never duplicate entitlement calculations in Blade/
     * Livewire). Distinguishes the *record* status (the raw
     * LandlordSubscription row, preserved exactly as-is for history) from
     * the *effective* status a landlord should be told right now — an
     * 'inactive'/'expired' record means nothing while the platform is in
     * FREE_ACCESS or NOTICE_PERIOD.
     *
     * Stage 3-9 item 2: effective_label is the short landlord-facing word
     * for what's happening to them right now; admin_reason is the longer,
     * WHY-focused line an admin needs (which paid period, whose exemption,
     * which scheduled advance payment) — the admin overview shows both so
     * an admin never has to infer why a landlord has access from a bare
     * status word.
     *
     * @return array{
     *   mode: string,
     *   record_status: string,
     *   effective_label: string,
     *   admin_reason: string,
     *   is_entitled: bool,
     *   restrictions_apply: bool,
     *   entitlement_reason: string,
     *   is_advance_scheduled: bool,
     *   subscription: ?LandlordSubscription,
     *   show_available_plans: bool,
     *   show_payment_instructions: bool,
     *   show_renewal_action: bool,
     *   pending_payment: mixed,
     *   latest_rejected_payment: mixed,
     * }
     */
    public function effectiveStatusFor(int $landlordId): array
    {
        $mode = $this->mode();
        $subscription = LandlordSubscription::where('user_id', $landlordId)->first();
        $recordStatus = $subscription?->status ?? 'none';
        $entitled = (bool) ($subscription && $subscription->hasCurrentEntitlement());

        // Paid (verified) but not yet started — an advance payment,
        // scheduled to begin on the enforcement date (computeSchedule()).
        // Not "entitled" yet (today is before current_period_start), but
        // meaningfully different from "nothing paid at all".
        $advanceScheduled = (bool) ($subscription
            && ! $entitled
            && $subscription->current_period_start
            && $subscription->current_period_start->isFuture());

        $pendingPayment = \App\Models\SubscriptionPayment::where('user_id', $landlordId)
            ->whereIn('status', ['pending_submission', 'submitted'])->latest()->first();
        $latestRejected = \App\Models\SubscriptionPayment::where('user_id', $landlordId)
            ->where('status', 'rejected')->latest()->first();

        // Checked via isExemptionEffectiveNow(), never a bare is_exempt —
        // a scheduled-but-not-yet-started exemption must never report
        // 'exempt' here (that's what $entitled, computed from the same
        // check inside hasCurrentEntitlement(), already correctly says).
        $exemptionScheduled = (bool) ($subscription?->isExemptionScheduled());

        $entitlementReason = match (true) {
            (bool) ($subscription?->is_exempt && $subscription->isExemptionEffectiveNow()) => 'exempt',
            $exemptionScheduled => 'exemption_scheduled',
            $entitled && $subscription?->grace_period_ends_at && $subscription->grace_period_ends_at->isFuture() => 'grace',
            $entitled => 'active',
            $advanceScheduled => 'advance_scheduled',
            // Correction 5: applyExpiryAndGrace() never auto-assigns Free,
            // so an expired landlord whose portfolio exceeds Free's
            // capacity just stays 'expired' — this explains WHY Free
            // isn't being offered as a fallback, rather than leaving the
            // landlord to guess.
            $recordStatus === 'expired' && ! $this->canActivateFreeTier($landlordId) => 'expired_over_free_capacity',
            default => 'none',
        };

        $expiringSoon = $entitlementReason === 'active'
            && $subscription?->current_period_end
            && $subscription->current_period_end->toDateString() <= now()->addDays(7)->toDateString();

        [$label, $restrictionsApply] = match (true) {
            $mode === self::MODE_FREE_ACCESS => ['Free access', false],
            $mode === self::MODE_NOTICE_PERIOD && $advanceScheduled => ['Advance subscription paid', false],
            $mode === self::MODE_NOTICE_PERIOD => ['Free access — notice period', false],
            $entitlementReason === 'exempt' => ['Complimentary access', false],
            $entitlementReason === 'grace' => ['Grace period', false],
            $entitled => ['Active paid subscription', false],
            $advanceScheduled => ['Advance subscription paid', false],
            $recordStatus === 'none' || $recordStatus === 'inactive' => ['Subscription required', true],
            default => ['Subscription expired', true],
        };

        $adminReason = match (true) {
            $entitlementReason === 'exempt' => 'Exempt — granted by '.(User::find($subscription->exempted_by)?->name ?? 'an admin').' on '.($subscription->exempted_at?->toFormattedDateString() ?? 'an unknown date').($subscription->exemption_reason ? ": \"{$subscription->exemption_reason}\"" : '').'.',
            $entitlementReason === 'exemption_scheduled' => 'Exemption granted by '.(User::find($subscription->exempted_by)?->name ?? 'an admin').', scheduled to start '.$subscription->exemption_starts_at->toFormattedDateString().($subscription->exemption_ends_at ? ' through '.$subscription->exemption_ends_at->toFormattedDateString() : ', indefinitely').' — not yet in effect.',
            $entitlementReason === 'grace' => 'Paid period ended '.($subscription->current_period_end?->toFormattedDateString() ?? 'recently').'; grace window runs until '.$subscription->grace_period_ends_at->toFormattedDateString().'.',
            $entitled => 'Paid subscription ('.($subscription->plan?->name ?? 'plan').') active '.$subscription->current_period_start?->toFormattedDateString().' through '.$subscription->current_period_end?->toFormattedDateString().'.',
            $advanceScheduled => 'Paid in advance ('.($subscription->plan?->name ?? 'plan').') — scheduled to begin '.$subscription->current_period_start->toFormattedDateString().' and run through '.$subscription->current_period_end?->toFormattedDateString().'.',
            $recordStatus === 'none' => 'No subscription payment on record.',
            default => 'No current paid entitlement (record status: '.$recordStatus.').',
        };

        // The 12-value administrative vocabulary (Stage: subscription
        // dashboard task) — a landlord's own subscription situation,
        // independent of effective_label's mode-combined "can they use the
        // platform right now" answer. Both are shown as separate columns
        // so an admin never has to infer one from the other.
        $administrativeStatus = match (true) {
            $entitlementReason === 'exempt' => 'Complimentary access',
            $entitlementReason === 'exemption_scheduled' => 'Exemption scheduled',
            $entitlementReason === 'grace' => 'Grace period',
            $expiringSoon => 'Expiring soon',
            $entitlementReason === 'active' => 'Active subscription',
            $entitlementReason === 'advance_scheduled' => 'Advance payment received',
            $pendingPayment !== null => 'Payment pending',
            $recordStatus === 'none' => 'Not yet subscribed',
            $recordStatus === 'expired' => 'Expired',
            $mode === self::MODE_ENFORCED => 'Subscription required',
            default => 'Not required',
        };

        return [
            'mode' => $mode,
            'record_status' => $recordStatus,
            'administrative_status' => $administrativeStatus,
            'effective_label' => $label,
            'admin_reason' => $adminReason,
            'is_entitled' => $entitled,
            'restrictions_apply' => $restrictionsApply,
            'entitlement_reason' => $entitlementReason,
            'is_advance_scheduled' => $advanceScheduled,
            'is_exemption_scheduled' => $exemptionScheduled,
            'is_expiring_soon' => $expiringSoon,
            'subscription' => $subscription,
            // "Available plans to choose from" — never shown in FREE_ACCESS
            // (nothing to choose yet) or to an already-entitled landlord
            // (their current plan is shown instead, not a picker).
            'show_available_plans' => $mode !== self::MODE_FREE_ACCESS && ! $entitled && ! $advanceScheduled,
            // Shown whenever a landlord actually needs (ENFORCED, not
            // entitled) or can choose (NOTICE_PERIOD, advance payments on)
            // to pay — gated on the product-level toggle now, not merely on
            // whether the gateway happens to be configured (Stage 1-2 item
            // 8: these are independent).
            'show_payment_instructions' => ($mode === self::MODE_ENFORCED && ! $entitled && app(SubscriptionPaymentService::class)->paymentsEnabled())
                || ($mode === self::MODE_NOTICE_PERIOD && ! $advanceScheduled && app(SubscriptionPaymentService::class)->advancePaymentsEnabled()),
            'show_renewal_action' => ! $entitled && ! $advanceScheduled && $mode !== self::MODE_FREE_ACCESS,
            'pending_payment' => $pendingPayment,
            'latest_rejected_payment' => $latestRejected,
        ];
    }

    /**
     * Admin dashboard overview counts — built by running effectiveStatusFor()
     * (the single source of truth already used for the per-row table) over
     * every landlord, never a separate re-derivation of the same logic
     * against raw columns.
     *
     * @return array{total: int, advance: int, active: int, unsubscribed: int, pending_payments: int, exemptions: int, upcoming_renewals: int}
     */
    public function overviewCounts(): array
    {
        $landlordIds = User::role('landlord')->pluck('id');
        $counts = ['total' => $landlordIds->count(), 'advance' => 0, 'active' => 0, 'unsubscribed' => 0, 'pending_payments' => 0, 'exemptions' => 0, 'upcoming_renewals' => 0];

        foreach ($landlordIds as $id) {
            $status = $this->effectiveStatusFor($id);

            match ($status['entitlement_reason']) {
                'advance_scheduled' => $counts['advance']++,
                'active', 'grace' => $counts['active']++,
                'exempt', 'exemption_scheduled' => $counts['exemptions']++,
                default => $counts['unsubscribed']++,
            };

            if ($status['pending_payment']) {
                $counts['pending_payments']++;
            }

            if ($status['is_expiring_soon']) {
                $counts['upcoming_renewals']++;
            }
        }

        return $counts;
    }
}
