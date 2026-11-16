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
 * A landlord's record that a water allocation was paid outside Kats.
 * Deliberately has no relationship to Payment, RentCharge, deposits or
 * Disbursement — see the Utilities architecture assessment's financial-
 * isolation requirement. No gateway, no M-Pesa; this is a manual record
 * only.
 */
#[Fillable([
    'utility_tenant_allocation_id', 'amount_paid', 'payment_date', 'recorded_by', 'notes',
])]
class UtilityAllocationSettlement extends Model
{
    use LogsActivity;

    protected function casts(): array
    {
        return [
            'amount_paid' => 'decimal:2',
            'payment_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn (UtilityAllocationSettlement $settlement) => $settlement->documents->each->delete());
    }

    public function allocation(): BelongsTo
    {
        return $this->belongsTo(UtilityTenantAllocation::class, 'utility_tenant_allocation_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function scopeAccessibleBy(Builder $query, User $user): Builder
    {
        return $query->whereHas('allocation.masterBill.utilityAccount', fn (Builder $q) => $q->accessibleBy($user));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['amount_paid', 'payment_date'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
