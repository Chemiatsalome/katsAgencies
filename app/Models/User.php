<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

#[Fillable([
    'name', 'email', 'password', 'phone', 'country_code', 'status', 'approved_at',
    'national_id', 'business_name', 'property_location', 'intended_unit_count',
    'email_verified_at', 'must_change_password',
])]
#[Hidden(['password', 'remember_token', 'national_id'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasRoles, LogsActivity;

    public function properties(): HasMany
    {
        return $this->hasMany(Property::class, 'landlord_id');
    }

    public function tenant(): HasOne
    {
        return $this->hasOne(Tenant::class);
    }

    public function landlordSubscription(): HasOne
    {
        return $this->hasOne(LandlordSubscription::class);
    }

    public function assignedComplaints(): HasMany
    {
        return $this->hasMany(Complaint::class, 'assigned_to');
    }

    /** The manager relationship this user account was created from, if this user is a manager. */
    public function manager(): HasOne
    {
        return $this->hasOne(Manager::class, 'user_id');
    }

    /** Managers this user (as a landlord) has delegated properties to. */
    public function managers(): HasMany
    {
        return $this->hasMany(Manager::class, 'landlord_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    /**
     * Landlords that have actually been through approval at some point —
     * active or suspended, both still real accounts with real history.
     * Excludes only applicants still sitting in the Applications queue,
     * who inevitably show up with zero properties/zero everything in any
     * "by landlord" breakdown or report-generation picker, which reads as
     * noise (or looks like a duplicate row) rather than useful data.
     */
    public function scopeApprovedLandlords(Builder $query): Builder
    {
        return $query->role('landlord')->whereNotNull('approved_at');
    }

    /**
     * A fresh signup still awaiting its first admin review — as opposed to
     * an account that was active at some point and has since been
     * deactivated/suspended, which looks identical via `status` alone.
     */
    public function isPendingApproval(): bool
    {
        return $this->status === 'inactive' && $this->approved_at === null;
    }

    /**
     * An admin has already approved this landlord, but activation was
     * deliberately withheld at approval time because they hadn't confirmed
     * their email yet (see Applications::approve()) — distinct from
     * isPendingApproval() (no admin decision at all yet). Whoever verifies
     * the email next (ActivateApprovedLandlordOnVerification) is what
     * finally flips `status` to active.
     */
    public function isAwaitingEmailVerification(): bool
    {
        return $this->status !== 'active'
            && $this->approved_at !== null
            && $this->hasRole('landlord')
            && ! $this->hasVerifiedEmail();
    }

    /**
     * A signed, non-expiring-too-soon verification link generated on demand
     * — mirrors Illuminate\Auth\Notifications\VerifyEmail's own URL exactly
     * (same route, same id/hash signature) so a link embedded in a custom
     * email (e.g. the approved-but-unverified notice) verifies identically
     * to the one Laravel's built-in notification would send, without
     * invalidating any link already in the landlord's inbox.
     */
    public function verificationUrl(): string
    {
        return URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(config('auth.verification.expire', 60)),
            ['id' => $this->getKey(), 'hash' => sha1($this->getEmailForVerification())]
        );
    }

    /**
     * The landlord whose data this user should see — themselves if they are a
     * landlord, the landlord they've been delegated to if they're a manager,
     * or null (unscoped, e.g. admin) otherwise. Preserves the existing
     * "null = unscoped" convention already used by RentScheduleService.
     */
    public function landlordId(): ?int
    {
        if ($this->hasRole('landlord')) {
            return $this->id;
        }

        if ($this->hasRole('manager')) {
            return $this->manager?->landlord_id;
        }

        return null;
    }

    /**
     * The name a tenant-facing message should use for "who manages this
     * tenancy" — never Kats itself (Kats only provides the platform; see
     * the Rent/Payment/Invitation templates, which always say "[Management
     * Name] | Powered by Kats Agencies"). Prefers the landlord's actual
     * registered business name (the `business_name` column, captured at
     * landlord onboarding) over their own personal account name — falls
     * back to the account name only when no business name was ever given,
     * rather than inventing one or leaving a blank placeholder.
     */
    public function managementDisplayName(): string
    {
        return $this->business_name ?: $this->name;
    }

    public function isManager(): bool
    {
        return $this->hasRole('manager');
    }

    /**
     * The property IDs this user is restricted to, or null when unrestricted
     * (a landlord/admin, or a manager granted "all properties"). Callers
     * should treat null as "no additional filter needed", not "no access".
     */
    public function accessiblePropertyIds(): ?Collection
    {
        if (! $this->hasRole('manager')) {
            return null;
        }

        $manager = $this->manager;

        if (! $manager || $manager->all_properties) {
            return null;
        }

        return $manager->properties()->pluck('properties.id');
    }

    /**
     * Whether this user is allowed to perform a manager-gated action. A
     * landlord/admin is never permission-restricted here (they're only ever
     * restricted to their own data) — this only meaningfully restricts a
     * manager, via whatever Spatie permissions the landlord granted them.
     */
    public function hasManagerPermission(string $permission): bool
    {
        if (! $this->hasRole('manager')) {
            return true;
        }

        return $this->can($permission);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'approved_at' => 'datetime',
            'password' => 'hashed',
            'intended_unit_count' => 'integer',
            'must_change_password' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /**
     * Phase 3 (account lifecycle audit): a transient, never-persisted
     * property an admin-driven status change sets just before save() —
     * tapActivity() below folds it into the same activity_log row the
     * status change is already auto-logging via getActivitylogOptions(),
     * so the reason, actor, target and timestamp live together in one
     * place rather than a second audit mechanism. Left null for every
     * other save, so it can never leak onto an unrelated change.
     */
    public ?string $pendingStatusChangeReason = null;

    public function tapActivity(\Spatie\Activitylog\Models\Activity $activity, string $eventName): void
    {
        if ($this->pendingStatusChangeReason !== null) {
            $activity->properties = $activity->properties->merge(['reason' => $this->pendingStatusChangeReason]);
        }
    }
}
