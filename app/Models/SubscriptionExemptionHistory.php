<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Consolidated, append-only audit trail covering every arrangement type —
 * the existing payment-exemption grant/modify/revoke flow AND every
 * SubscriptionEntitlementOverride create/revoke (via override_id). No
 * UPDATED_AT, no update() calls in application code.
 */
class SubscriptionExemptionHistory extends Model
{
    // Eloquent's default pluralization would guess
    // "subscription_exemption_histories" — the migration (deliberately
    // following the spec's own naming) created "subscription_exemption_history" instead.
    protected $table = 'subscription_exemption_history';

    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id', 'action', 'override_id', 'plan_tier_id', 'starts_at', 'ends_at',
        'reason', 'reason_category', 'performed_by', 'performed_at',
    ];

    protected $casts = [
        'starts_at' => 'date',
        'ends_at' => 'date',
        'performed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function override(): BelongsTo
    {
        return $this->belongsTo(SubscriptionEntitlementOverride::class, 'override_id');
    }

    public function planTier(): BelongsTo
    {
        return $this->belongsTo(PlanTier::class);
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
