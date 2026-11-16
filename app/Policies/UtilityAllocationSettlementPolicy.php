<?php

namespace App\Policies;

use App\Models\User;
use App\Models\UtilityAllocationSettlement;

class UtilityAllocationSettlementPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('landlord') || $user->hasRole('manager');
    }

    public function view(User $user, UtilityAllocationSettlement $settlement): bool
    {
        $allocationTenancyId = $settlement->allocation?->tenancy_id;

        if ($allocationTenancyId !== null && $user->tenant?->tenancies()->whereKey($allocationTenancyId)->exists()) {
            return true;
        }

        return UtilityAllocationSettlement::accessibleBy($user)->whereKey($settlement->id)->exists();
    }

    public function record(User $user, ?UtilityAllocationSettlement $settlement = null): bool
    {
        if ($settlement && ! UtilityAllocationSettlement::accessibleBy($user)->whereKey($settlement->id)->exists()) {
            return false;
        }

        return $user->hasRole('landlord') || $user->hasManagerPermission('utilities.record_settlements');
    }
}
