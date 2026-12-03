<?php

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Models\LandlordSetting;
use App\Models\RentCharge;
use App\Services\NotificationService;
use App\Services\RentCommunicationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('notifications:rent-reminders')]
#[Description('Send configured due-soon and overdue rent reminders to tenants, per each landlord\'s reminder schedule.')]
class SendRentReminders extends Command
{
    public function handle(NotificationService $notifications, RentCommunicationService $communication): int
    {
        $today = now()->startOfDay();
        $sent = 0;

        // Deliberately not RentCharge::outstanding() — that scope excludes
        // anything not yet due, which would make every "days before due
        // date" reminder below unreachable. A generous forward window
        // still keeps this cheap without hard-coding a landlord's
        // configurable reminder_days_before into the query itself.
        RentCharge::whereIn('status', ['unpaid', 'partial', 'overdue'])
            ->where('due_date', '<=', now()->addDays(30))
            ->with('tenancy.tenant', 'tenancy.house.block.property')
            ->chunk(200, function ($charges) use ($notifications, $communication, $today, &$sent) {
                foreach ($charges as $charge) {
                    $property = $charge->tenancy->house->block->property;
                    $landlordId = $property->landlord_id;

                    $daysBefore = $this->parseDays(LandlordSetting::get($landlordId, 'reminder_days_before', '7,3,1'));
                    $daysAfter = $this->parseDays(LandlordSetting::get($landlordId, 'reminder_days_after', '1,3,7,14,30'));
                    $channels = array_filter(explode(',', (string) LandlordSetting::get($landlordId, 'reminder_channels', 'in_app'))) ?: ['in_app'];

                    // Phase 2, item 6: automated SMS rent reminders are one
                    // of the centrally-restrictable features — falls back
                    // to whatever other channels this landlord configured
                    // (in_app/email), exactly like the existing low-balance
                    // fallback already does, rather than sending nothing.
                    // Deliberately only here, never in the shared builder
                    // or in RentReminderService::sendManualReminder() — a
                    // manual reminder is the landlord's own existing-access
                    // action and must never be blocked by the restriction
                    // on the AUTOMATED premium feature (Communication
                    // corrections task, section 2).
                    if (in_array('sms', $channels, true) && app(\App\Services\FeatureEntitlementService::class)->isRestricted('sms.automated_reminders', $landlordId)) {
                        $channels = array_values(array_diff($channels, ['sms'])) ?: ['in_app'];
                    }
                    $weeklyEnabled = LandlordSetting::get($landlordId, 'reminder_weekly_enabled', '') === '1';
                    $weeklyDay = (string) LandlordSetting::get($landlordId, 'reminder_weekly_day', 'monday');

                    $diffDays = (int) $today->diffInDays($charge->due_date, false);
                    $isOverdue = $diffDays < 0;

                    // Scheduling eligibility only — WHETHER today is one of
                    // this landlord's configured reminder days. The actual
                    // message content comes from RentCommunicationService
                    // below, which is the single shared builder also used
                    // by the manual "Send Reminder" button — see that
                    // class's own docblock for why this centralization
                    // exists (the Arrears bug).
                    $eventTypes = array_filter([
                        match (true) {
                            $diffDays > 0 && in_array($diffDays, $daysBefore, true) => "rent_due_soon_{$diffDays}",
                            $diffDays === 0 => 'rent_due_today',
                            $isOverdue && in_array(abs($diffDays), $daysAfter, true) => 'rent_overdue_'.abs($diffDays),
                            default => null,
                        },
                        // Independent of the day-offset list above — keeps
                        // nagging a tenant on the same weekday, every week,
                        // for as long as a charge stays unpaid, rather than
                        // only on specific days-since-due that land on a
                        // different weekday every month.
                        ($isOverdue && $weeklyEnabled && strtolower($today->format('l')) === $weeklyDay)
                            ? 'rent_overdue_weekly_'.$today->format('oW')
                            : null,
                    ]);

                    if (empty($eventTypes)) {
                        continue;
                    }

                    // Never remind for a charge the real ledger already
                    // considers settled elsewhere (e.g. paid since this
                    // query ran) — reminderFor() re-checks the tenancy's
                    // actual outstanding charges, not just this row.
                    $built = $communication->reminderFor($charge);

                    if (! $built) {
                        continue;
                    }

                    foreach ($eventTypes as $eventType) {
                        $alreadySent = AppNotification::where('related_type', $charge->getMorphClass())
                            ->where('related_id', $charge->id)
                            ->where('event_type', $eventType)
                            ->exists();

                        if ($alreadySent) {
                            continue;
                        }

                        $notifications->notify(
                            $charge->tenancy->tenant,
                            $eventType,
                            $built['subject'],
                            $built['body'],
                            $channels,
                            $charge
                        );

                        $sent++;
                    }
                }
            });

        $this->info("Sent {$sent} rent reminder notification(s).");

        return self::SUCCESS;
    }

    /** @return int[] */
    private function parseDays(mixed $raw): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) $raw))));
    }
}
