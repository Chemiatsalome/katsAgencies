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
 * A tenant's self-reported water payment against one
 * UtilityTenantAllocation — the water equivalent of
 * UtilityBalanceSubmission. `status` tracks landlord review only; it never
 * feeds UtilityTenantAllocation::outstandingBalance(), which is computed
 * solely from UtilityAllocationSettlement — see this model's own migration.
 */
#[Fillable([
    'utility_tenant_allocation_id', 'tenancy_id', 'submitted_by', 'reported_amount',
    'payment_date', 'reference_text', 'status', 'reviewed_by', 'reviewed_at',
])]
class UtilityWaterPaymentReport extends Model
{
    use LogsActivity;

    public const STATUSES = ['tenant_reported', 'landlord_acknowledged', 'disputed'];

    protected function casts(): array
    {
        return [
            'reported_amount' => 'decimal:2',
            'payment_date' => 'date',
            'reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn (UtilityWaterPaymentReport $report) => $report->documents->each->delete());
    }

    /** Mirrors UtilityBalanceSubmission::displayStatusKey() — every water report is inherently a payment claim, so there's no "just checking" variant to distinguish. */
    public function displayStatusKey(): string
    {
        return match ($this->status) {
            'disputed' => 'disputed',
            'landlord_acknowledged' => 'landlord_acknowledged',
            default => 'tenant_reports_paid',
        };
    }

    public function allocation(): BelongsTo
    {
        return $this->belongsTo(UtilityTenantAllocation::class, 'utility_tenant_allocation_id');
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
        return $query->whereHas('allocation.masterBill.utilityAccount', fn (Builder $q) => $q->accessibleBy($user));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['reported_amount', 'payment_date', 'status'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
