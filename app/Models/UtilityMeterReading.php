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
 * A water meter reading — tenancy_id is set for an individually-occupied
 * space's own meter, and left null for a shared master-meter reading,
 * which belongs to the UtilityAccount itself rather than to any one tenant.
 */
#[Fillable([
    'utility_account_id', 'tenancy_id', 'reading_value', 'reading_date',
    'submitted_by', 'submission_source', 'verification_status', 'verified_by', 'verified_at',
])]
class UtilityMeterReading extends Model
{
    use LogsActivity;

    public const SUBMISSION_SOURCES = ['tenant_submitted', 'landlord_recorded'];

    public const VERIFICATION_STATUSES = ['tenant_reported', 'landlord_verified', 'disputed'];

    protected function casts(): array
    {
        return [
            'reading_value' => 'decimal:3',
            'reading_date' => 'date',
            'verified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn (UtilityMeterReading $reading) => $reading->documents->each->delete());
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

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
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
            ->logOnly(['reading_value', 'reading_date', 'verification_status'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
