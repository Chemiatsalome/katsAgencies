<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A recorded water supplier bill, for any of the three arrangements —
 * individual, shared, or landlord-managed — distinguished only by
 * allocation_method, not by a separate table per arrangement (see the
 * Utilities architecture assessment's "avoid duplicating bill-management
 * structures" note).
 *
 * coveredSpaces() (Phase 2, §7) is a fixed historical snapshot of which
 * spaces the account covered at the time this bill was recorded — see that
 * relation's own docblock for why it exists separately from allocations().
 */
#[Fillable([
    'utility_account_id', 'billing_period_start', 'billing_period_end', 'total_amount',
    'meter_reading_start', 'meter_reading_end', 'allocation_method', 'recorded_by',
])]
class UtilityMasterBill extends Model
{
    use LogsActivity;

    public const ALLOCATION_METHODS = [
        'individual_direct', 'equal_split', 'per_unit_fixed',
        'consumption_proportional', 'manual', 'not_allocated',
    ];

    protected function casts(): array
    {
        return [
            'billing_period_start' => 'date',
            'billing_period_end' => 'date',
            'total_amount' => 'decimal:2',
            'meter_reading_start' => 'decimal:3',
            'meter_reading_end' => 'decimal:3',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn (UtilityMasterBill $bill) => $bill->documents->each->delete());
    }

    public function utilityAccount(): BelongsTo
    {
        return $this->belongsTo(UtilityAccount::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(UtilityTenantAllocation::class, 'utility_master_bill_id');
    }

    /**
     * A point-in-time snapshot of every space this bill's account covered
     * when it was recorded — not the same thing as who got an allocation
     * (a vacant space is covered but never allocated a charge), and never
     * read from today's UtilityAccount::spaces() membership, which can
     * drift after a bill is recorded. See this table's own migration for
     * the full reasoning (Utilities Phase 2, §7). Nothing in this phase
     * writes to it — a future bill-recording feature is what populates it,
     * at the same time it creates this bill and its allocations.
     */
    public function coveredSpaces(): BelongsToMany
    {
        return $this->belongsToMany(House::class, 'utility_master_bill_spaces')->withTimestamps();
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
            ->logOnly(['billing_period_start', 'billing_period_end', 'total_amount', 'allocation_method'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
