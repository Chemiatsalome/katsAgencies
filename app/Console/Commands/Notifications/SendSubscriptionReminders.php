<?php

namespace App\Console\Commands\Notifications;

use App\Models\AppNotification;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\SubscriptionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Configurable reminders before enforcement (item 4) — only ever runs
 * while a real enforcement date is actually scheduled. One reminder per
 * landlord per configured day-count, deduplicated via AppNotification's
 * event_type (so a command re-run the same day never double-sends).
 */
#[Signature('notifications:subscription-reminders')]
#[Description('Send configured reminders to landlords ahead of the scheduled subscription-enforcement date.')]
class SendSubscriptionReminders extends Command
{
    public function handle(SubscriptionService $subscriptions, NotificationService $notifications): int
    {
        $enforcementDate = $subscriptions->enforcementDate();

        if (! $enforcementDate) {
            $this->info('No enforcement date is scheduled — nothing to remind.');

            return self::SUCCESS;
        }

        $daysRemaining = (int) now()->startOfDay()->diffInDays($enforcementDate->copy()->startOfDay(), false);

        if (! in_array($daysRemaining, $subscriptions->reminderDaysBeforeEnforcement(), true)) {
            $this->info("Today is not a configured reminder day ({$daysRemaining} days remaining).");

            return self::SUCCESS;
        }

        $eventType = 'subscription_enforcement_reminder_'.$enforcementDate->toDateString().'_'.$daysRemaining;
        $sent = 0;

        foreach (User::role('landlord')->get() as $landlord) {
            if ($landlord->landlordSubscription?->is_exempt) {
                continue;
            }

            $alreadySent = AppNotification::where('notifiable_type', $landlord->getMorphClass())
                ->where('notifiable_id', $landlord->id)
                ->where('event_type', $eventType)
                ->exists();

            if ($alreadySent) {
                continue;
            }

            $notifications->notify(
                $landlord,
                $eventType,
                'Subscription Enforcement Coming Up',
                "Starting {$enforcementDate->format('d F Y')} ({$daysRemaining} day(s) from now), continuing to use some platform features will require an active Kats Agencies subscription. See your Subscription page for plans and payment instructions.",
                ['in_app', 'email'],
            );

            $sent++;
        }

        $this->info("Sent {$sent} reminder(s) for {$daysRemaining} day(s) before enforcement.");

        return self::SUCCESS;
    }
}
