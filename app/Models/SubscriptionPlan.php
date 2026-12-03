<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPlan extends Model
{
    /**
     * plan_tier_id is deliberately nullable at the DB level forever — the
     * two pre-tier legacy Basic/Standard rows (see
     * subscriptions:migrate-legacy-plans) keep existing with no tier
     * assigned rather than being forced into a fake one. Every row
     * created going forward is required to have a tier only at the
     * application layer (SubscriptionService::createPlan() validation).
     */
    protected $fillable = [
        'plan_tier_id', 'name', 'billing_period', 'price', 'discount_percent', 'currency', 'is_active', 'description',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'discount_percent' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    public function tier(): BelongsTo
    {
        return $this->belongsTo(PlanTier::class, 'plan_tier_id');
    }

    public function periodMonths(): int
    {
        return match ($this->billing_period) {
            'quarterly' => 3,
            'semi_annual' => 6,
            'annual' => 12,
            default => 1,
        };
    }
}
