<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable purchased-coverage history row — the actual entitlement
 * enforcement source for an active/grace paid subscription (see
 * FeatureEntitlementService::entitlementSnapshotFor()). Append-only: no
 * UPDATED_AT. Commercial terms (tier_limits_snapshot, price_snapshot,
 * plan_name_snapshot) are never updated once created. Two narrow
 * exceptions touch only scheduling, never commercial value: setting
 * superseded_at when an upgrade converts a future, not-yet-started,
 * already-paid period into credit, and shifting period_start/period_end
 * in SubscriptionService::postponeEnforcement() when the platform's
 * enforcement date itself moves.
 */
class SubscriptionCoveragePeriod extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id', 'landlord_subscription_id', 'subscription_payment_id', 'plan_id', 'plan_tier_id',
        'plan_tier_revision_id', 'source', 'period_start', 'period_end', 'amount_paid', 'currency',
        'plan_name_snapshot', 'price_snapshot', 'tier_limits_snapshot', 'superseded_at', 'created_by',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'amount_paid' => 'decimal:2',
        'price_snapshot' => 'decimal:2',
        'tier_limits_snapshot' => 'array',
        'superseded_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function landlordSubscription(): BelongsTo
    {
        return $this->belongsTo(LandlordSubscription::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }

    public function planTier(): BelongsTo
    {
        return $this->belongsTo(PlanTier::class, 'plan_tier_id');
    }

    public function planTierRevision(): BelongsTo
    {
        return $this->belongsTo(PlanTierRevision::class, 'plan_tier_revision_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Not yet superseded and not yet started — a future, already-paid period an upgrade may convert to credit. */
    public function scopeFutureUnsuperseded(Builder $query): Builder
    {
        return $query->whereNull('superseded_at')->whereDate('period_start', '>', now()->toDateString());
    }

    /** Brackets "today" and hasn't been superseded — the one row that is the current entitlement basis. */
    public function scopeCurrent(Builder $query): Builder
    {
        $today = now()->toDateString();

        return $query->whereNull('superseded_at')
            ->whereDate('period_start', '<=', $today)
            ->where(function (Builder $q) use ($today) {
                $q->whereNull('period_end')->orWhereDate('period_end', '>=', $today);
            });
    }
}
