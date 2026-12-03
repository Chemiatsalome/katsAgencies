<?php

namespace App\Listeners;

use Illuminate\Auth\Events\Verified;

/**
 * Closes the loop for the onboarding order where admin approval happens
 * before the landlord confirms their email: Applications::approve()
 * deliberately leaves `status` at 'inactive' in that case (see its own
 * docblock) specifically so this moment — verification — is what finally
 * grants dashboard access, rather than the approval email having already
 * told them to log in before login would actually work.
 *
 * A no-op for every other verifying user (non-landlords, or a landlord not
 * yet approved — isPendingApproval() still governs them as usual).
 */
class ActivateApprovedLandlordOnVerification
{
    public function handle(Verified $event): void
    {
        $user = $event->user;

        if ($user->hasRole('landlord') && $user->approved_at !== null && $user->status !== 'active') {
            $user->forceFill(['status' => 'active'])->save();
        }
    }
}
