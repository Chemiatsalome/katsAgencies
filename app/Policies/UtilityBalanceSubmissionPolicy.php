<?php

namespace App\Policies;

use App\Models\UtilityAccount;
use App\Models\User;
use App\Models\UtilityBalanceSubmission;

class UtilityBalanceSubmissionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('landlord') || $user->hasRole('manager');
    }

    public function view(User $user, UtilityBalanceSubmission $submission): bool
    {
        if ($submission->tenancy && $user->tenant?->currentTenancy()?->id === $submission->tenancy_id) {
            return true;
        }

        return UtilityBalanceSubmission::accessibleBy($user)->whereKey($submission->id)->exists();
    }

    /** A tenant reporting their own account's balance — never for a shared master account (see submitAsTenant()'s own reasoning on UtilityAccountPolicy). */
    public function submit(User $user, UtilityAccount $account): bool
    {
        if ($account->arrangement !== 'individual' || $account->utility_type !== 'electricity') {
            return false;
        }

        $tenancy = $user->tenant?->currentTenancy();

        return $tenancy !== null && $tenancy->house_id === $account->house_id;
    }

    /** Acknowledging or disputing a tenant's reported balance — reviewing what a tenant told us, never Kats independently verifying it. */
    public function review(User $user, UtilityBalanceSubmission $submission): bool
    {
        if (! UtilityBalanceSubmission::accessibleBy($user)->whereKey($submission->id)->exists()) {
            return false;
        }

        return $user->hasRole('landlord') || $user->hasManagerPermission('utilities.review_submissions');
    }
}
