<?php

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Models\LandlordSetting;
use App\Models\UtilityAccount;
use App\Services\NotificationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Reminds a tenant with an individual, active water meter that they haven't
 * submitted a reading within the landlord's configured period — same shape
 * as SendUtilityBalanceReminders (weekly-while-overdue dedup, current-
 * tenancy-only). Any reading counts toward "submitted", whether the tenant
 * or the landlord recorded it — if the landlord already logged one for this
 * period there's nothing for the tenant to be nagged about.
 *
 * Shared/landlord-managed accounts are never in scope here at all (the
 * query itself only ever looks at arrangement='individual'), so a
 * shared-meter tenant can never receive an individual-reading reminder.
 */
#[Signature('notifications:water-reading-reminders')]
#[Description('Remind tenants with an individual water meter who haven\'t submitted a reading within the configured period.')]
class SendWaterReadingReminders extends Command
{
    public function handle(NotificationService $notifications): int
    {
        $today = now()->startOfDay();
        $sent = 0;

        UtilityAccount::query()
            ->where('utility_type', 'water')
            ->where('arrangement', 'individual')
            ->where('status', 'active')
            ->whereNotNull('house_id')
            ->with('house.currentTenancy.tenant', 'house.block.property')
            ->chunkById(200, function ($accounts) use ($notifications, $today, &$sent) {
                foreach ($accounts as $account) {
                    $tenancy = $account->house?->currentTenancy;

                    if (! $tenancy || ! $tenancy->tenant) {
                        continue;
                    }

                    $landlordId = $account->house->block->property->landlord_id;
                    $periodDays = (int) LandlordSetting::get($landlordId, 'water_reading_reminder_period_days', '30');

                    $lastReading = $account->meterReadings()
                        ->where('tenancy_id', $tenancy->id)
                        ->latest('id')
                        ->first();

                    $daysSinceLastReading = $lastReading
                        ? $today->diffInDays($lastReading->reading_date, false) * -1
                        : null;

                    $isOverdue = $daysSinceLastReading === null || $daysSinceLastReading >= $periodDays;

                    if (! $isOverdue) {
                        continue;
                    }

                    $eventType = 'utility_water_reading_due_'.$today->format('oW');

                    $alreadySent = AppNotification::where('related_type', $account->getMorphClass())
                        ->where('related_id', $account->id)
                        ->where('event_type', $eventType)
                        ->exists();

                    if ($alreadySent) {
                        continue;
                    }

                    $body = $lastReading
                        ? 'You last submitted a water meter reading on '.$lastReading->reading_date->format('d M Y').'. Please submit your current reading.'
                        : 'You haven\'t submitted a water meter reading yet. Please submit one so your landlord can keep track.';

                    $notifications->notify($tenancy->tenant, $eventType, 'Water Meter Reading Due', $body, ['in_app'], $account);

                    $sent++;
                }
            });

        $this->info("Sent {$sent} water reading reminder(s).");

        return self::SUCCESS;
    }
}
