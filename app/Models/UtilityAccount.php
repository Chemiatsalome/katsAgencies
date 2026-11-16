<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * An electricity or water account/meter, independent of whoever currently
 * occupies the space it serves — see the Utilities architecture assessment.
 * Scoped by exactly one of arrangement-appropriate columns: `individual`
 * uses house_id, `shared` uses block_id/property_id plus the
 * utility_account_spaces pivot (never inferred from block_id/property_id
 * alone — see spaces()), `landlord_managed` uses block_id/property_id with
 * no house_id at all.
 *
 * Identity/scope columns are frozen once meaningfully established — see
 * booted()'s saving guard — specifically so nothing can silently rewrite
 * which real-world account a row of history was ever actually against. The
 * only sanctioned way to change them is supersede(), which creates a new
 * row rather than mutating this one.
 */
#[Fillable([
    'property_id', 'block_id', 'house_id', 'utility_type', 'arrangement', 'provider',
    'account_or_meter_number', 'account_number_source', 'account_number_verified_at', 'verified_by',
    'status', 'effective_from', 'effective_to', 'superseded_by_id', 'supersession_reason', 'created_by',
])]
class UtilityAccount extends Model
{
    use LogsActivity;

    public const UTILITY_TYPES = ['electricity', 'water'];

    public const ARRANGEMENTS = ['individual', 'shared', 'landlord_managed'];

    public const STATUSES = ['pending_setup', 'active', 'inactive'];

    /** Columns that can never be changed via an ordinary save — only create() or supersede(). */
    public const ALWAYS_FROZEN_FIELDS = ['utility_type', 'arrangement', 'property_id', 'block_id', 'house_id'];

    protected function casts(): array
    {
        return [
            'account_number_verified_at' => 'datetime',
            'effective_from' => 'date',
            'effective_to' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (UtilityAccount $account) {
            if (! $account->exists) {
                return;
            }

            $frozen = self::ALWAYS_FROZEN_FIELDS;

            // The account/meter number is only frozen once it already had a
            // value AND is either verified or has real history against it —
            // filling in a still-null number for the first time is always
            // normal setup completion, regardless of what else has happened
            // on this account (e.g. a tenant's balance submission doesn't
            // depend on the number being right, so it must never block
            // completing setup). Only *changing* an already-established
            // number is what supersede() exists to gate.
            if ($account->getOriginal('account_or_meter_number') !== null
                && ($account->getOriginal('account_number_verified_at') !== null || $account->hasHistoricalRecords())) {
                $frozen[] = 'account_or_meter_number';
            }

            foreach ($frozen as $field) {
                if ($account->isDirty($field)) {
                    throw new LogicException(
                        "UtilityAccount::{$field} cannot be changed on an existing account (#{$account->id}) — use supersede() instead."
                    );
                }
            }
        });

        // documents() is polymorphic — mirrors House/Payment's own cleanup
        // hook, since there's no DB-level cascade for a polymorphic relation.
        static::deleting(fn (UtilityAccount $account) => $account->documents->each->delete());
    }

    public function hasHistoricalRecords(): bool
    {
        return $this->balanceSubmissions()->exists()
            || $this->meterReadings()->exists()
            || $this->masterBills()->exists();
    }

    /**
     * Replaces this account with a new one — the only sanctioned way to
     * change identity/scope. Does not check authorization itself; callers
     * (Phase 2) are expected to check UtilityAccountPolicy::supersede()
     * first, same as every other write path in this app checks its own
     * policy before calling a model/service method.
     */
    public function supersede(array $newAttributes, string $reason, ?int $byUserId = null): self
    {
        if ($this->superseded_by_id !== null) {
            throw new LogicException("UtilityAccount #{$this->id} has already been superseded.");
        }

        return DB::transaction(function () use ($newAttributes, $reason, $byUserId) {
            $replacement = self::create(array_merge([
                'property_id' => $this->property_id,
                'block_id' => $this->block_id,
                'house_id' => $this->house_id,
                'utility_type' => $this->utility_type,
                'arrangement' => $this->arrangement,
                'provider' => $this->provider,
                'status' => 'pending_setup',
                'effective_from' => now()->toDateString(),
                'created_by' => $byUserId,
            ], $newAttributes));

            $this->forceFill([
                'status' => 'inactive',
                'effective_to' => now()->toDateString(),
                'superseded_by_id' => $replacement->id,
                'supersession_reason' => $reason,
            ])->save();

            return $replacement;
        });
    }

    /**
     * Adds a house to a shared account's coverage. Guards against two
     * overlapping active memberships for the same pair — the one piece of
     * the "no overlapping periods" rule not already enforced by the
     * table's own unique index (see that migration's own note on why a
     * portable DB-level constraint isn't practical here).
     */
    public function addSpace(House $house, ?Carbon $effectiveFrom = null): void
    {
        // Phase 3/4/5: a landlord-managed account can optionally pass its
        // cost on to specific occupants (see UtilityMasterBillPolicy's own
        // allocation methods) — when it does, it needs the exact same
        // "which spaces does this cover" membership a shared account uses,
        // rather than a second parallel mechanism. Still never automatic:
        // nothing attaches a space here except this same explicit,
        // landlord-only action Phase 2 already gated.
        if (! in_array($this->arrangement, ['shared', 'landlord_managed'], true)) {
            throw new LogicException('Only a shared or landlord-managed UtilityAccount can have space membership.');
        }

        $alreadyActive = $this->spaces()
            ->wherePivot('house_id', $house->id)
            ->wherePivotNull('effective_to')
            ->exists();

        if ($alreadyActive) {
            throw new LogicException("House #{$house->id} already has an active membership on UtilityAccount #{$this->id}.");
        }

        $this->spaces()->attach($house->id, [
            'effective_from' => ($effectiveFrom ?? now())->toDateString(),
        ]);
    }

    public function removeSpace(House $house, ?Carbon $effectiveTo = null): void
    {
        $this->spaces()
            ->wherePivot('house_id', $house->id)
            ->wherePivotNull('effective_to')
            ->updateExistingPivot($house->id, [
                'effective_to' => ($effectiveTo ?? now())->toDateString(),
            ]);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function block(): BelongsTo
    {
        return $this->belongsTo(Block::class);
    }

    public function house(): BelongsTo
    {
        return $this->belongsTo(House::class);
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }

    public function supersedes(): HasMany
    {
        return $this->hasMany(self::class, 'superseded_by_id');
    }

    /**
     * The *full* membership history for a shared/landlord-managed account
     * — includes houses already removed (effective_to set). Useful for
     * audit, but almost never what a caller actually wants; see
     * activeSpaces() for "who does this account cover right now", which
     * is what addSpace()/removeSpace() themselves use and what every
     * other caller (billing, the manage-spaces UI, the covered-count
     * display) should use too.
     */
    public function spaces(): BelongsToMany
    {
        return $this->belongsToMany(House::class, 'utility_account_spaces')
            ->withPivot(['effective_from', 'effective_to'])
            ->withTimestamps();
    }

    /** Current membership only — a house removed via removeSpace() is excluded, not just the ones never added. */
    public function activeSpaces(): BelongsToMany
    {
        return $this->spaces()->wherePivotNull('effective_to');
    }

    public function balanceSubmissions(): HasMany
    {
        return $this->hasMany(UtilityBalanceSubmission::class);
    }

    public function meterReadings(): HasMany
    {
        return $this->hasMany(UtilityMeterReading::class);
    }

    public function masterBills(): HasMany
    {
        return $this->hasMany(UtilityMasterBill::class);
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    /** Mirrors House/Block's own scopeAccessibleBy — one hop, since property_id is always populated regardless of arrangement. */
    public function scopeAccessibleBy(Builder $query, User $user): Builder
    {
        return $query->whereHas('property', fn (Builder $q) => $q->accessibleBy($user));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['utility_type', 'arrangement', 'status', 'account_or_meter_number', 'superseded_by_id'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
