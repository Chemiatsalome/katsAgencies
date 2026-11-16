<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A tenant's self-reported KPLC postpaid balance check. `status` tracks
 * whether a landlord has reviewed it — never whether Kats has independently
 * verified the number itself, which it has no way to do. See the Utilities
 * architecture assessment for why this deliberately doesn't reuse
 * Payment's awaiting_landlord_confirmation/confirmed vocabulary.
 */
#[Fillable([
    'utility_account_id', 'tenancy_id', 'submitted_by', 'reported_balance',
    'checked_at', 'reference_text', 'payment_confirmed', 'status', 'reviewed_by', 'reviewed_at',
])]
class UtilityBalanceSubmission extends Model
{
    use LogsActivity;

    public const STATUSES = ['tenant_reported', 'landlord_acknowledged', 'disputed'];

    protected function casts(): array
    {
        return [
            'reported_balance' => 'decimal:2',
            'checked_at' => 'date',
            'payment_confirmed' => 'boolean',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * Display-only label distinguishing a plain balance check from a Mark
     * as Paid submission — never a claim Kats verified anything. `status`
     * itself stays exactly STATUSES; this just picks which of the spec's
     * four display terms applies on top of it (see the Phase 7 report:
     * "Outstanding", "Tenant reports paid", "Landlord acknowledged",
     * "Disputed" — "Outstanding" is derived separately from the amount,
     * not from this).
     */
    public function displayStatusKey(): string
    {
        return match (true) {
            $this->status === 'disputed' => 'disputed',
            $this->status === 'landlord_acknowledged' => 'landlord_acknowledged',
            $this->payment_confirmed => 'tenant_reports_paid',
            default => 'tenant_reported',
        };
    }

    protected static function booted(): void
    {
        static::deleting(fn (UtilityBalanceSubmission $submission) => $submission->documents->each->delete());
    }

    public function utilityAccount(): BelongsTo
    {
        return $this->belongsTo(UtilityAccount::class);
    }

    public function tenancy(): BelongsTo
    {
        return $this->belongsTo(Tenancy::class);
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function scopeAccessibleBy(Builder $query, User $user): Builder
    {
        return $query->whereHas('utilityAccount', fn (Builder $q) => $q->accessibleBy($user));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['reported_balance', 'checked_at', 'status'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
