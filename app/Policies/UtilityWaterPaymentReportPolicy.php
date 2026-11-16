<?php

namespace App\Policies;

use App\Models\User;
use App\Models\UtilityTenantAllocation;
use App\Models\UtilityWaterPaymentReport;

class UtilityWaterPaymentReportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('landlord') || $user->hasRole('manager');
    }

    public function view(User $user, UtilityWaterPaymentReport $report): bool
    {
        if ($user->tenant?->tenancies()->whereKey($report->tenancy_id)->exists()) {
            return true;
        }

        return UtilityWaterPaymentReport::accessibleBy($user)->whereKey($report->id)->exists();
    }

    /** A tenant reporting payment against their own current tenancy's allocation — mirrors UtilityBalanceSubmissionPolicy::submit(). */
    public function submit(User $user, UtilityTenantAllocation $allocation): bool
    {
        $tenancy = $user->tenant?->currentTenancy();

        return $tenancy !== null && $tenancy->id === $allocation->tenancy_id;
    }

    /** Acknowledging or disputing — reviewing what a tenant told us, never Kats or the landlord independently verifying it against an actual settlement. */
    public function review(User $user, UtilityWaterPaymentReport $report): bool
    {
        if (! UtilityWaterPaymentReport::accessibleBy($user)->whereKey($report->id)->exists()) {
            return false;
        }

        return $user->hasRole('landlord') || $user->hasManagerPermission('utilities.review_submissions');
    }
}
