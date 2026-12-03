<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlanTier extends Model
{
    public const DEFAULT_TIER_KEYS = ['free', 'starter', 'basic', 'growth', 'professional', 'business', 'enterprise'];

    protected $fillable = [
        'key', 'name', 'sort_order', 'properties_limit', 'units_limit', 'team_seats_limit',
        'tenancies_limit', 'features', 'is_active', 'is_custom', 'restricted_to_landlord_id',
        'current_revision_id', 'description',
    ];

    protected $casts = [
        'features' => 'array',
        'is_active' => 'boolean',
        'is_custom' => 'boolean',
    ];

    public function prices(): HasMany
    {
        return $this->hasMany(SubscriptionPlan::class, 'plan_tier_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(PlanTierRevision::class);
    }

    public function currentRevision(): BelongsTo
    {
        return $this->belongsTo(PlanTierRevision::class, 'current_revision_id');
    }

    public function restrictedToLandlord(): BelongsTo
    {
        return $this->belongsTo(User::class, 'restricted_to_landlord_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Public tiers, plus this landlord's own private custom tier (if any). */
    public function scopeVisibleTo(Builder $query, ?int $landlordId): Builder
    {
        return $query->where(function (Builder $q) use ($landlordId) {
            $q->where('is_custom', false)->orWhere('restricted_to_landlord_id', $landlordId);
        });
    }

    /** @return array{properties_limit: ?int, units_limit: ?int, team_seats_limit: ?int, tenancies_limit: ?int} */
    public function limits(): array
    {
        return [
            'properties_limit' => $this->properties_limit,
            'units_limit' => $this->units_limit,
            'team_seats_limit' => $this->team_seats_limit,
            'tenancies_limit' => $this->tenancies_limit,
        ];
    }
}
