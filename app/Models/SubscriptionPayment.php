<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Subscription payment ledger — see the migration's own docblock for why
 * this is deliberately separate from Payment/MpesaTransaction.
 *
 * Fillable previously omitted payment_method/gateway/provider_reference —
 * those columns existed from 2026_11_30_300000_centralize_platform_payment_
 * gateway.php but were silently dropped by every mass-assignment write in
 * SubscriptionPaymentService. Fixed here; see
 * tests/Feature/SubscriptionPaymentFillableRegressionTest.php.
 *
 * The quoted_ columns, plus credit_applied, final_amount_payable, and
 * quotation_expires_at, are the authoritative purchase quotation, captured once by
 * SubscriptionPaymentService::createPaymentRequest() — only that
 * service-layer call ever mass-assigns them; they must never be
 * client-assignable from a request's raw input.
 */
class SubscriptionPayment extends Model
{
    protected $fillable = [
        'user_id', 'subscription_plan_id', 'reference', 'mpesa_receipt', 'amount', 'currency',
        'status', 'payment_method', 'gateway', 'provider_reference',
        'period_start', 'period_end', 'submitted_at', 'submitted_by',
        'verified_at', 'verified_by', 'rejection_reason',
        'quoted_plan_tier_id', 'quoted_plan_tier_revision_id', 'quoted_plan_name', 'quoted_price',
        'quoted_discount_percent', 'quoted_tier_limits', 'quoted_features', 'quoted_period_start',
        'quoted_period_end', 'credit_applied', 'final_amount_payable', 'quotation_expires_at',
        'activation_hold_reason', 'activated_at', 'is_upgrade',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'period_start' => 'date',
        'period_end' => 'date',
        'submitted_at' => 'datetime',
        'verified_at' => 'datetime',
        'quoted_price' => 'decimal:2',
        'quoted_discount_percent' => 'decimal:2',
        'quoted_tier_limits' => 'array',
        'quoted_features' => 'array',
        'quoted_period_start' => 'date',
        'quoted_period_end' => 'date',
        'credit_applied' => 'decimal:2',
        'final_amount_payable' => 'decimal:2',
        'quotation_expires_at' => 'datetime',
        'activated_at' => 'datetime',
        'is_upgrade' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    public function quotedTier(): BelongsTo
    {
        return $this->belongsTo(PlanTier::class, 'quoted_plan_tier_id');
    }

    public function quotedRevision(): BelongsTo
    {
        return $this->belongsTo(PlanTierRevision::class, 'quoted_plan_tier_revision_id');
    }

    /** Genuinely confirmed (status=verified) but not yet applied to the subscription — see activation_hold_reason. */
    public function isVerifiedButActivationHeld(): bool
    {
        return $this->status === 'verified' && $this->activated_at === null && $this->activation_hold_reason !== null;
    }

    public function isQuotationExpired(): bool
    {
        return (bool) ($this->quotation_expires_at && $this->quotation_expires_at->isPast());
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function scopeVerified(Builder $query): Builder
    {
        return $query->where('status', 'verified');
    }

    /** The reverse of MpesaTransaction::subscription_payment_id — that column is the only link between the two. */
    public function mpesaTransaction(): HasOne
    {
        return $this->hasOne(MpesaTransaction::class, 'subscription_payment_id');
    }

    public function scopeAwaitingVerification(Builder $query): Builder
    {
        return $query->where('status', 'submitted');
    }

    /** True for the STK-push path (SubscriptionPaymentService::confirmStkPayment()) — a genuine Safaricom callback confirmed it, no admin ever reviewed it. verified_by stays null specifically to mark this. */
    public function verifiedAutomatically(): bool
    {
        return $this->status === 'verified' && $this->verified_by === null;
    }
}
