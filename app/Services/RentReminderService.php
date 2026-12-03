<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\RentCharge;

/**
 * A landlord-triggered nudge for one specific charge, independent of
 * notifications:rent-reminders (which only fires on the configured
 * day-offsets/weekly schedule) — for "I want to remind this one tenant
 * right now" instead of waiting for the next scheduled run. Shared by every
 * place a manual "Send Reminder" button appears (Arrears\Index,
 * RentCharges\Index, Tenancies\Show) so the message wording and the
 * once-per-day guard can't drift between them — see the Arrears bug this
 * centralization was built to prevent from recurring.
 *
 * The actual message content (which of the six approved templates, with
 * which real numbers) is RentCommunicationService::reminderFor() — the
 * SAME builder notifications:rent-reminders (the automated command) now
 * also calls, so a manual and an automated reminder for the same charge
 * read identically. Deliberately NO entitlement/restriction check here —
 * manual reminders are a landlord's own existing-access action, never
 * gated by the sms.automated_reminders restriction (that only applies to
 * the automated command — see SendRentReminders).
 */
class RentReminderService
{
    /** @return bool true if a reminder was actually sent, false if one was already sent today for this exact message (not an error — just a no-op), or if the charge turned out to already be settled. */
    public function sendManualReminder(RentCharge $charge): bool
    {
        $built = app(RentCommunicationService::class)->reminderFor($charge);

        if (! $built) {
            return false;
        }

        $eventType = $built['event_type'].'_'.now()->format('Ymd');

        $alreadySentToday = AppNotification::where('related_type', $charge->getMorphClass())
            ->where('related_id', $charge->id)
            ->where('event_type', $eventType)
            ->exists();

        if ($alreadySentToday) {
            return false;
        }

        app(NotificationService::class)->notify(
            $charge->tenancy->tenant,
            $eventType,
            $built['subject'],
            $built['body'],
            $built['channels'],
            $charge
        );

        return true;
    }
}
