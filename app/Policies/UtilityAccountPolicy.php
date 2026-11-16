<?php

namespace App\Policies;

use App\Models\User;
use App\Models\UtilityAccount;

class UtilityAccountPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('landlord') || $user->hasRole('manager');
    }

    public function view(User $user, UtilityAccount $account): bool
    {
        return UtilityAccount::accessibleBy($user)->whereKey($account->id)->exists();
    }

    public function create(User $user): bool
    {
        return $user->hasRole('landlord') || $user->hasManagerPermission('utilities.manage_accounts');
    }

    /** Routine edits only — status transitions, filling in a still-pending account number for the first time. Never identity/scope; see UtilityAccount's own saving guard for that. */
    public function update(User $user, UtilityAccount $account): bool
    {
        if (! UtilityAccount::accessibleBy($user)->whereKey($account->id)->exists()) {
            return false;
        }

        return $user->hasRole('landlord') || $user->hasManagerPermission('utilities.manage_accounts');
    }

    /**
     * Replacing an account's identity (new KPLC account number, meter
     * replacement, individual<->shared reconfiguration) — landlord-only,
     * full stop. No manager permission ever grants this: reshaping which
     * account serves which tenants is never delegated, regardless of what
     * a landlord has otherwise granted.
     */
    public function supersede(User $user, UtilityAccount $account): bool
    {
        if (! UtilityAccount::accessibleBy($user)->whereKey($account->id)->exists()) {
            return false;
        }

        return $user->hasRole('landlord');
    }

    /** Changing which houses a shared account covers — same landlord-only treatment as supersede(), for the same reason. */
    public function manageSpaces(User $user, UtilityAccount $account): bool
    {
        if (! UtilityAccount::accessibleBy($user)->whereKey($account->id)->exists()) {
            return false;
        }

        return $user->hasRole('landlord');
    }

    /**
     * A tenant proposing their own account number — never for a shared
     * master account (the architecture assessment's own rule: shared
     * accounts stay under landlord management, no tenant ever registers
     * one), and never once the account already has an established,
     * verified/historical number — at that point a change is a correction
     * that has to go through supersede(), which only a landlord can do.
     * The model's own saving guard enforces the second rule either way;
     * this is the first line of defense with a clearer failure mode than a
     * thrown LogicException.
     */
    public function submitAsTenant(User $user, UtilityAccount $account): bool
    {
        if ($account->arrangement !== 'individual' || $account->house_id === null) {
            return false;
        }

        if ($account->account_or_meter_number !== null
            && ($account->account_number_verified_at !== null || $account->hasHistoricalRecords())) {
            return false;
        }

        $tenancy = $user->tenant?->currentTenancy();

        return $tenancy !== null && $tenancy->house_id === $account->house_id;
    }

    /** Approving or rejecting a tenant-submitted account number — reviewing what a tenant told us, same authority as reviewing a balance/reading submission. */
    public function reviewSubmission(User $user, UtilityAccount $account): bool
    {
        if (! UtilityAccount::accessibleBy($user)->whereKey($account->id)->exists()) {
            return false;
        }

        return $user->hasRole('landlord') || $user->hasManagerPermission('utilities.review_submissions');
    }
}
