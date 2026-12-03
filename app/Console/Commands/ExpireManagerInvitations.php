<?php

namespace App\Console\Commands;

use App\Models\Manager;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('managers:expire-invitations')]
#[Description('Delete manager invitations past their expiry so the team seat each one reserved is released.')]
class ExpireManagerInvitations extends Command
{
    public function handle(): int
    {
        $expired = 0;

        Manager::where('status', 'invited')
            ->where('expires_at', '<=', now())
            ->chunkById(200, function ($invitations) use (&$expired) {
                foreach ($invitations as $invitation) {
                    DB::transaction(function () use ($invitation, &$expired) {
                        // Same lock order as every other capacity-affecting
                        // Manager write (User row first, then Manager) —
                        // avoids deadlocking against a concurrent invitation
                        // or acceptance for the same landlord. Re-checking
                        // isExpired() under the lock, rather than trusting
                        // the un-locked query above, closes the race against
                        // ManagerInvitations\Accept, which holds the same
                        // Manager row lock while accepting.
                        User::where('id', $invitation->landlord_id)->lockForUpdate()->first();
                        $locked = Manager::where('id', $invitation->id)->lockForUpdate()->first();

                        if (! $locked || ! $locked->isExpired()) {
                            return;
                        }

                        // Mirrors Managers\Index::cancelInvitation() — an
                        // invitation that never produced a user account
                        // (no user_id yet) isn't a historical record to
                        // preserve, just an abandoned link whose reserved
                        // seat needs to be released.
                        $locked->delete();
                        $expired++;
                    });
                }
            });

        $this->info("Expired {$expired} manager invitation(s).");

        return self::SUCCESS;
    }
}
