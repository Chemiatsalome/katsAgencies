<?php

namespace App\Policies;

use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityMeterReading;

class UtilityMeterReadingPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('landlord') || $user->hasRole('manager');
    }

    public function view(User $user, UtilityMeterReading $reading): bool
    {
        if ($reading->tenancy_id !== null && $user->tenant?->currentTenancy()?->id === $reading->tenancy_id) {
            return true;
        }

        return UtilityMeterReading::accessibleBy($user)->whereKey($reading->id)->exists();
    }

    /** A tenant submitting their own individual meter's reading — never for a shared master meter. */
    public function submit(User $user, UtilityAccount $account): bool
    {
        if ($account->arrangement !== 'individual' || $account->utility_type !== 'water') {
            return false;
        }

        $tenancy = $user->tenant?->currentTenancy();

        return $tenancy !== null && $tenancy->house_id === $account->house_id;
    }

    /** A landlord/manager directly recording a reading themselves — a different information source than a tenant submission. */
    public function record(User $user, ?UtilityMeterReading $reading = null): bool
    {
        if ($reading && ! UtilityMeterReading::accessibleBy($user)->whereKey($reading->id)->exists()) {
            return false;
        }

        return $user->hasRole('landlord') || $user->hasManagerPermission('utilities.record_bills');
    }

    /** Reviewing (verifying/disputing) a tenant-submitted reading — grouped with balance-submission review under the same permission. */
    public function review(User $user, UtilityMeterReading $reading): bool
    {
        if (! UtilityMeterReading::accessibleBy($user)->whereKey($reading->id)->exists()) {
            return false;
        }

        return $user->hasRole('landlord') || $user->hasManagerPermission('utilities.review_submissions');
    }
}
