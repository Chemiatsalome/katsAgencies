<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Subscription payment ledger — see the migration's own docblock for why
 * this is deliberately separate from Payment/MpesaTransaction.
 */
class SubscriptionPayment extends Model
{
    protected $fillable = [
        'user_id', 'subscription_plan_id', 'reference', 'mpesa_receipt', 'amount', 'currency',
        'status', 'period_start', 'period_end', 'submitted_at', 'submitted_by',
        'verified_at', 'verified_by', 'rejection_reason',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'period_start' => 'date',
        'period_end' => 'date',
        'submitted_at' => 'datetime',
        'verified_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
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
