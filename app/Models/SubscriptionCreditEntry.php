<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only subscription-credit ledger entry — see CreditLedgerService
 * for the balance-derivation and locking idiom (modeled on SmsWalletEntry,
 * never mixed with it). idempotency_key is mandatory and unique: every
 * write must go through CreditLedgerService::credit()/debit(), which
 * generates a deterministic key per logical operation so a retried call
 * is a safe no-op.
 */
class SubscriptionCreditEntry extends Model
{
    protected $fillable = [
        'user_id', 'type', 'amount', 'source', 'idempotency_key',
        'subscription_payment_id', 'coverage_period_id', 'description', 'created_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id');
    }

    public function coveragePeriod(): BelongsTo
    {
        return $this->belongsTo(SubscriptionCoveragePeriod::class, 'coverage_period_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeCredits(Builder $query): Builder
    {
        return $query->where('type', 'credit');
    }

    public function scopeDebits(Builder $query): Builder
    {
        return $query->where('type', 'debit');
    }
}
