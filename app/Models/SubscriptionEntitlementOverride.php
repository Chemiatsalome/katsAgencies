<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Independently-configurable arrangement record — sits alongside (not
 * instead of) LandlordSubscription::is_exempt/exemption_*, which remains
 * the primary payment-exemption switch. See type-specific payload shapes
 * in the migration's docblock. Revocation is soft (revoked_at set), never
 * a delete.
 */
class SubscriptionEntitlementOverride extends Model
{
    public const UPDATED_AT = null;

    public const TYPE_EXEMPTION_BASIS = 'exemption_basis';

    public const TYPE_CAPACITY = 'capacity';

    public const TYPE_FEATURE = 'feature';

    protected $fillable = [
        'user_id', 'type', 'payload', 'starts_at', 'ends_at', 'reason', 'reason_category',
        'created_by', 'revoked_at', 'revoked_by',
    ];

    protected $casts = [
        'payload' => 'array',
        'starts_at' => 'date',
        'ends_at' => 'date',
        'revoked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /** Not revoked, and today falls within [starts_at, ends_at] (either bound may be open). */
    public function isEffectiveNow(): bool
    {
        if ($this->isRevoked()) {
            return false;
        }

        $today = Carbon::today()->toDateString();

        if ($this->starts_at && $this->starts_at->toDateString() > $today) {
            return false;
        }

        if ($this->ends_at && $this->ends_at->toDateString() < $today) {
            return false;
        }

        return true;
    }

    public function isScheduled(): bool
    {
        return ! $this->isRevoked() && $this->starts_at && $this->starts_at->toDateString() > Carbon::today()->toDateString();
    }

    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }

    public function scopeNotRevoked(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }
}
