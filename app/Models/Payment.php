<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

#[Fillable([
    'tenancy_id', 'rent_charge_id', 'amount', 'payment_date',
    'method', 'collection_mode', 'reference_number', 'recorded_by', 'notes', 'source',
    'status', 'confirmed_at', 'confirmed_by', 'disputed_at', 'dispute_reason', 'disputed_by',
])]
class Payment extends Model
{
    use LogsActivity;

    /** Sources that represent an unverified historical guess, not a real transaction — safe to revert. */
    public const REVERTIBLE_SOURCES = ['opening_balance', 'seeded_data', 'historical_import'];

    /** Sources that represent a genuine transaction — must never be touched by the historical revert flow. */
    public const PROTECTED_SOURCES = ['system_payment', 'manual_entry'];

    /**
     * Sources a landlord is allowed to correct through Edit Payment —
     * distinct from PROTECTED_SOURCES above, which governs the *historical
     * revert* tool, not this. Both 'manual_entry' and (once confirmed)
     * 'tenant_submitted_offline' are someone typing a figure in with no
     * cryptographic verification behind it, so a genuine mistake there is
     * correctable the same way. 'system_payment' is deliberately excluded
     * even though it is also "genuine" in the revert sense above — it is
     * Safaricom's own verified callback and must never be overwritten (see
     * Payment::isCorrectable() and MpesaCallbackController's own
     * amount-mismatch/duplicate-receipt guards for why that boundary
     * already exists one layer up).
     */
    public const CORRECTABLE_SOURCES = ['manual_entry', 'tenant_submitted_offline'];

    public const STATUSES = ['awaiting_landlord_confirmation', 'confirmed', 'disputed'];

    /**
     * Pre-deployment follow-up (manual payment corrections) — set right
     * before save() so tapActivity() below can fold the mandatory
     * correction reason into the same activity_log row the amount/date/etc.
     * change is already auto-logging via getActivitylogOptions(), mirroring
     * User::pendingStatusChangeReason/tapActivity() exactly. Never
     * persisted on the model itself, so it can never leak onto an
     * unrelated save.
     */
    public ?string $pendingCorrectionReason = null;

    /** Mirrors the DB column default so a freshly-created instance reflects 'confirmed' in memory too, without a reload. */
    protected $attributes = [
        'status' => 'confirmed',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'amount' => 'decimal:2',
            'confirmed_at' => 'datetime',
            'disputed_at' => 'datetime',
        ];
    }

    public function isRevertibleSource(): bool
    {
        return in_array($this->source, self::REVERTIBLE_SOURCES, true);
    }

    /**
     * Whether a landlord may correct this payment's amount/date/method/
     * reference/notes through Edit Payment. Excludes 'system_payment' (a
     * verified Safaricom callback) even when source alone would otherwise
     * qualify, and excludes anything already linked to a real M-Pesa
     * transaction row regardless of source, as a second, independent check
     * against ever overwriting a verified transaction.
     */
    public function isCorrectable(): bool
    {
        return in_array($this->source, self::CORRECTABLE_SOURCES, true)
            && $this->mpesa_transaction_id === null;
    }

    /** Not a real transaction — the system's own "opening balance" backfill guess, not something a tenant ever paid. */
    public function isOpeningBalance(): bool
    {
        return $this->source === 'opening_balance';
    }

    /** A tenant's own unverified claim of having paid offline — the only source that ever starts outside 'confirmed'. */
    public function isTenantSubmittedOffline(): bool
    {
        return $this->source === 'tenant_submitted_offline';
    }

    public function needsLandlordConfirmation(): bool
    {
        return $this->status === 'awaiting_landlord_confirmation';
    }

    public function isDisputed(): bool
    {
        return $this->status === 'disputed';
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function disputedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disputed_by');
    }

    public function scopeConfirmed(Builder $query): Builder
    {
        return $query->where('status', 'confirmed');
    }

    public function scopeAwaitingConfirmation(Builder $query): Builder
    {
        return $query->where('status', 'awaiting_landlord_confirmation');
    }

    public function scopeDisputed(Builder $query): Builder
    {
        return $query->where('status', 'disputed');
    }

    /**
     * Payments backed by an actual, confirmed transaction (recorded
     * historically or through the platform) — excludes `opening_balance`
     * (the system's own "we don't know, assume settled" guess, not real
     * cash) AND anything not yet (or no longer) 'confirmed', so a tenant's
     * unverified claim can never inflate a "collected rent" total or
     * month-over-month trend before a landlord actually confirms it.
     *
     * Deliberately does NOT exclude a sandbox-era M-Pesa payment — this is
     * the scope every balance/arrears/allocation calculation runs through,
     * and the app is *currently* genuinely configured for sandbox (real
     * pre-launch testing), so excluding it here would make rent balances
     * wrong right now, not just "safe later". Sandbox exclusion from
     * *reported company financial totals* is applied narrowly instead, at
     * PropertyFinanceService's report-aggregation methods and
     * SubscriptionPaymentService::verifiedRevenue() — see their own
     * docblocks — and only once the gateway is actually in production.
     */
    public function scopeGenuine(Builder $query): Builder
    {
        return $query->where('source', '!=', 'opening_balance')->where('status', 'confirmed');
    }

    public function rentCharge(): BelongsTo
    {
        return $this->belongsTo(RentCharge::class);
    }

    public function mpesaTransaction(): BelongsTo
    {
        return $this->belongsTo(MpesaTransaction::class);
    }

    public function tenancy(): BelongsTo
    {
        return $this->belongsTo(Tenancy::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['tenancy_id', 'rent_charge_id', 'amount', 'payment_date', 'method', 'reference_number'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /** See pendingCorrectionReason's own docblock — mirrors User::tapActivity() exactly. */
    public function tapActivity(\Spatie\Activitylog\Models\Activity $activity, string $eventName): void
    {
        if ($this->pendingCorrectionReason !== null) {
            $activity->properties = $activity->properties->merge(['correction_reason' => $this->pendingCorrectionReason]);
        }
    }
}
