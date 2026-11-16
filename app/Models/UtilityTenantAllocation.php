<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * One tenant's share of a UtilityMasterBill — always tied to exactly one
 * tenancy (restrictOnDelete on tenancy_id: this is the one row type where
 * "never transfer liability to another tenant" matters most, so it's never
 * even reachable for a silent reassignment). calculation_basis is a
 * human-readable record of how this amount was derived, so a tenant always
 * sees the "why", not just the number — and so this row never needs to
 * re-derive "who was covered when" from UtilityAccount::spaces()'s current
 * (non-historical) membership.
 */
#[Fillable([
    'utility_master_bill_id', 'tenancy_id', 'house_id',
    'allocated_amount', 'calculation_basis', 'period_start', 'period_end',
])]
class UtilityTenantAllocation extends Model
{
    use LogsActivity;

    protected function casts(): array
    {
        return [
            'allocated_amount' => 'decimal:2',
            'period_start' => 'date',
            'period_end' => 'date',
        ];
    }

    public function masterBill(): BelongsTo
    {
        return $this->belongsTo(UtilityMasterBill::class, 'utility_master_bill_id');
    }

    public function tenancy(): BelongsTo
    {
        return $this->belongsTo(Tenancy::class);
    }

    public function house(): BelongsTo
    {
        return $this->belongsTo(House::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(UtilityAllocationSettlement::class, 'utility_tenant_allocation_id');
    }

    /** Tenant-reported payment claims — never summed into outstandingBalance(); see UtilityWaterPaymentReport's own docblock. */
    public function paymentReports(): HasMany
    {
        return $this->hasMany(UtilityWaterPaymentReport::class, 'utility_tenant_allocation_id');
    }

    /** allocated_amount less every recorded settlement — never stored, so nothing here can drift out of sync with its own history. */
    public function outstandingBalance(): float
    {
        return round((float) $this->allocated_amount - (float) $this->settlements()->sum('amount_paid'), 2);
    }

    public function scopeAccessibleBy(Builder $query, User $user): Builder
    {
        return $query->whereHas('masterBill.utilityAccount', fn (Builder $q) => $q->accessibleBy($user));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['allocated_amount', 'period_start', 'period_end'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
