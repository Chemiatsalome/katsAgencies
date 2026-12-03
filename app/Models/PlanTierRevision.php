<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Genuinely immutable published snapshot of a PlanTier — never updated
 * after creation (no UPDATED_AT, application code never calls update() on
 * this model, only create()). A purchase/quotation referencing a revision
 * is protected from any later edit to the live PlanTier.
 */
class PlanTierRevision extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'plan_tier_id', 'version', 'name_snapshot', 'properties_limit', 'units_limit',
        'team_seats_limit', 'tenancies_limit', 'features_snapshot', 'prices_snapshot',
        'published_by', 'published_at',
    ];

    protected $casts = [
        'features_snapshot' => 'array',
        'prices_snapshot' => 'array',
        'published_at' => 'datetime',
    ];

    public function planTier(): BelongsTo
    {
        return $this->belongsTo(PlanTier::class);
    }

    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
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
