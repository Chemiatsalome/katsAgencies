<?php

namespace App\Policies;

use App\Models\User;
use App\Models\UtilityMasterBill;

class UtilityMasterBillPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('landlord') || $user->hasRole('manager');
    }

    public function view(User $user, UtilityMasterBill $bill): bool
    {
        return UtilityMasterBill::accessibleBy($user)->whereKey($bill->id)->exists();
    }

    public function record(User $user, ?UtilityMasterBill $bill = null): bool
    {
        if ($bill && ! UtilityMasterBill::accessibleBy($user)->whereKey($bill->id)->exists()) {
            return false;
        }

        return $user->hasRole('landlord') || $user->hasManagerPermission('utilities.record_bills');
    }

    /**
     * Setting/changing how a bill is split across tenants, or triggering
     * the allocation itself — affects what every covered tenant is
     * charged. Nullable $bill (unlike record()'s own optional second
     * param, this one really is checked both ways): recording a brand new
     * bill decides its allocation method in the same action, so
     * UtilityWaterService::recordBill() checks this with no $bill yet to
     * scope by — the property-level scoping there already happened via
     * the account recordBill() was given. Reviewing or changing an
     * existing bill's method passes the real instance, which still gets
     * the full accessibleBy check.
     */
    public function manageAllocations(User $user, ?UtilityMasterBill $bill = null): bool
    {
        if ($bill && ! UtilityMasterBill::accessibleBy($user)->whereKey($bill->id)->exists()) {
            return false;
        }

        return $user->hasRole('landlord') || $user->hasManagerPermission('utilities.manage_allocations');
    }
}
