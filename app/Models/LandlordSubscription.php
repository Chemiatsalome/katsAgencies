<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class LandlordSubscription extends Model
{
    use LogsActivity;
    protected $fillable = [
        'user_id', 'subscription_plan_id', 'status', 'current_period_start', 'current_period_end',
        'grace_period_ends_at', 'is_exempt', 'exemption_starts_at', 'exemption_ends_at',
        'exemption_reason', 'exemption_reason_category', 'exempted_by', 'exempted_at',
        'activated_at', 'cancelled_at',
    ];

    protected $casts = [
        'current_period_start' => 'date',
        'current_period_end' => 'date',
        'grace_period_ends_at' => 'date',
        'is_exempt' => 'boolean',
        'exemption_starts_at' => 'date',
        'exemption_ends_at' => 'date',
        'exempted_at' => 'datetime',
        'activated_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    /**
     * True while the landlord has unrestricted entitlement right now —
     * exempt (and that exemption has actually started, and hasn't ended),
     * within a paid period, or still inside a grace window after that
     * period lapsed. Never considers the platform-wide subscription mode
     * (see FeatureEntitlementService::isRestricted(), which combines this
     * with the mode) — this method only answers "does THIS landlord's own
     * record currently cover them."
     */
    public function hasCurrentEntitlement(): bool
    {
        if ($this->is_exempt && $this->isExemptionEffectiveNow()) {
            return true;
        }

        $today = Carbon::today()->toDateString();

        if ($this->current_period_end && $this->current_period_end->toDateString() >= $today) {
            return true;
        }

        return (bool) ($this->grace_period_ends_at && $this->grace_period_ends_at->toDateString() >= $today);
    }

    /**
     * is_exempt alone used to mean "exempt, full stop" — a grant made
     * during NOTICE_PERIOD for a future enforcement date had no way to say
     * "covers 2 March to 2 April 2027" rather than "effective the instant
     * I click Grant." Null start/end preserve the original always-on
     * behavior for every exemption that was never given dates.
     */
    public function isExemptionEffectiveNow(): bool
    {
        if (! $this->is_exempt) {
            return false;
        }

        $today = Carbon::today()->toDateString();

        if ($this->exemption_starts_at && $this->exemption_starts_at->toDateString() > $today) {
            return false;
        }

        if ($this->exemption_ends_at && $this->exemption_ends_at->toDateString() < $today) {
            return false;
        }

        return true;
    }

    public function isExemptionScheduled(): bool
    {
        return $this->is_exempt
            && $this->exemption_starts_at
            && $this->exemption_starts_at->toDateString() > Carbon::today()->toDateString();
    }

    /**
     * Reuses the same activitylog infrastructure already used throughout
     * this app (Tenant, Payment, Property, etc.) rather than a new,
     * subscription-specific audit table — this is the "administrative
     * activity history" item 6 asks for. logOnlyDirty() means a no-op
     * update() (nothing actually changed) never produces an empty entry.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'status', 'subscription_plan_id', 'current_period_start', 'current_period_end',
                'grace_period_ends_at', 'is_exempt', 'exemption_starts_at', 'exemption_ends_at',
                'exemption_reason', 'exemption_reason_category', 'exempted_by',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
