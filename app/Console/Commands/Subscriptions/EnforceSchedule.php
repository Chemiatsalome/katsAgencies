<?php

namespace App\Console\Commands\Subscriptions;

use App\Models\User;
use App\Services\NotificationService;
use App\Services\SubscriptionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * The one place elapsed time is allowed to move the platform into ENFORCED
 * mode — and only when SubscriptionService::activateScheduledEnforcement()
 * confirms the notice was genuinely delivered. See that method's own
 * docblock for the full safeguard: a scheduled date arriving with
 * unresolved delivery failures leaves the platform exactly as it was and
 * notifies admins instead, every day, until an admin resolves it.
 */
#[Signature('subscriptions:enforce-schedule')]
#[Description('Activate scheduled subscription enforcement once its date arrives, but only if notice delivery is confirmed.')]
class EnforceSchedule extends Command
{
    public function handle(SubscriptionService $subscriptions, NotificationService $notifications): int
    {
        $date = $subscriptions->enforcementDate();

        if (! $date || $date->isFuture()) {
            $this->info('No enforcement date is due yet.');

            return self::SUCCESS;
        }

        if ($subscriptions->activateScheduledEnforcement()) {
            $this->info('Subscription enforcement activated.');

            return self::SUCCESS;
        }

        $this->warn('Enforcement date has arrived but notice delivery is not yet confirmed — enforcement was NOT activated.');

        // Debounced to once a day — this would otherwise re-fire every run
        // of this command (every day) for as long as the blocker stays
        // unresolved.
        if (Cache::has('subscription_enforcement_blocked_alert_sent')) {
            return self::SUCCESS;
        }

        Cache::put('subscription_enforcement_blocked_alert_sent', true, now()->addDay());

        foreach (User::role('admin')->get() as $admin) {
            $notifications->notify(
                $admin,
                'subscription_enforcement_blocked_on_notice_failure',
                'Subscription Enforcement Blocked',
                'The scheduled subscription enforcement date has arrived, but the subscription-introduction notice has unresolved delivery failures. Enforcement has NOT been activated. Review and resolve delivery in the Communication Centre, or manually confirm notice delivery, before enforcement can proceed.',
                ['in_app', 'email'],
            );
        }

        return self::SUCCESS;
    }
}
