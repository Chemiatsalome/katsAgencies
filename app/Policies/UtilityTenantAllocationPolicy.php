<?php

namespace App\Policies;

use App\Models\User;
use App\Models\UtilityTenantAllocation;

class UtilityTenantAllocationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('landlord') || $user->hasRole('manager');
    }

    /**
     * Covered by plain utilities.view for a landlord/manager — viewing
     * outstanding balances never requires the narrower settlement-
     * recording permission. A tenant can always see their own allocation,
     * regardless of any Utilities permission (that system restricts
     * managers, not a tenant looking at their own charge) — but never
     * another tenant's, including one for a past tenancy that has since
     * been superseded by a new occupant on the same space.
     */
    public function view(User $user, UtilityTenantAllocation $allocation): bool
    {
        if ($user->tenant?->tenancies()->whereKey($allocation->tenancy_id)->exists()) {
            return true;
        }

        return UtilityTenantAllocation::accessibleBy($user)->whereKey($allocation->id)->exists();
    }
}
