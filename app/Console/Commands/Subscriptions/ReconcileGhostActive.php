<?php

namespace App\Console\Commands\Subscriptions;

use App\Services\SubscriptionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * One-time local correction for the revokeExemption() logic-order bug
 * (Stage 3-9 item 1, fixed in SubscriptionService::revokeExemption() —
 * see that method's own docblock) — reports, then optionally corrects,
 * every LandlordSubscription row matching the exact buggy signature
 * (status='active', is_exempt=false, no plan, no period dates). Defaults to
 * a dry run; pass --apply to actually write the correction. Never touches
 * a record that doesn't match that exact signature — a genuinely active,
 * exempt, or legitimately expired/inactive subscription is left alone.
 *
 * Deliberately a manual, explicitly-run command rather than scheduled —
 * this corrects historical damage from a fixed bug, not an ongoing
 * condition; it should only ever need running once per affected
 * environment, by an admin who has read the dry-run report first.
 */
#[Signature('subscriptions:reconcile-ghost-active {--apply : Actually write the correction. Without this, only reports what would change.}')]
#[Description('Report (and optionally correct) LandlordSubscription rows left in a false "active" state by the revokeExemption() logic-order bug.')]
class ReconcileGhostActive extends Command
{
    public function handle(SubscriptionService $subscriptions): int
    {
        $apply = (bool) $this->option('apply');
        $result = $subscriptions->reconcileGhostActiveSubscriptions(dryRun: ! $apply);

        if ($result['found'] === 0) {
            $this->info('No ghost "active" subscriptions found — nothing to correct.');

            return self::SUCCESS;
        }

        $this->warn(($apply ? 'Corrected' : 'Would correct').' '.$result['found'].' record(s) for landlord user_id(s): '.implode(', ', $result['landlord_ids']).'.');

        if (! $apply) {
            $this->line('This was a dry run — nothing was written. Re-run with --apply to correct these records.');
        }

        return self::SUCCESS;
    }
}
