<?php

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Models\LandlordSetting;
use App\Models\UtilityAccount;
use App\Models\UtilityBillRetrieval;
use App\Services\NotificationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Reminds a tenant with an individual, active KPLC postpaid account that
 * they haven't reported their balance within the landlord's configured
 * reporting period — mirrors SendRentReminders's own shape, including its
 * dedup pattern (one AppNotification per event-type per period, checked by
 * existence before sending) and its once-per-ISO-week event naming for an
 * ongoing overdue state.
 *
 * Only ever reaches an individual account with a current occupying
 * tenancy — a shared master account is never in scope (the landlord stays
 * responsible for it), and a former tenant's now-ended tenancy is never
 * reachable here at all, since the query itself only ever looks at each
 * account's *current* tenancy.
 */
#[Signature('notifications:utility-balance-reminders')]
#[Description('Remind tenants with an individual KPLC postpaid account who haven\'t reported their balance within the configured reporting period.')]
class SendUtilityBalanceReminders extends Command
{
    public function handle(NotificationService $notifications): int
    {
        $today = now()->startOfDay();
        $sent = 0;

        UtilityAccount::query()
            ->where('utility_type', 'electricity')
            ->where('arrangement', 'individual')
            ->where('status', 'active')
            ->whereNotNull('account_or_meter_number')
            ->whereNotNull('house_id')
            ->with('house.currentTenancy.tenant', 'house.block.property')
            ->chunkById(200, function ($accounts) use ($notifications, $today, &$sent) {
                foreach ($accounts as $account) {
                    $tenancy = $account->house?->currentTenancy;

                    if (! $tenancy || ! $tenancy->tenant) {
                        continue;
                    }

                    $landlordId = $account->house->block->property->landlord_id;
                    $periodDays = (int) LandlordSetting::get($landlordId, 'kplc_reporting_period_days', '30');

                    // "Latest" by submission order (id), not the
                    // tenant-entered checked_at date — see
                    // UtilityBalanceReportingService::submit()'s own note.
                    $lastSubmission = $account->balanceSubmissions()
                        ->where('tenancy_id', $tenancy->id)
                        ->latest('id')
                        ->first();

                    // A tenant who reported a cleared (zero) balance isn't
                    // "overdue" just because time has passed — there's
                    // nothing new to chase until either they report a new
                    // figure themselves (which replaces $lastSubmission
                    // entirely) or an automated retrieval records a fresh
                    // outstanding amount (see the Phase 6 feasibility
                    // report — that path is currently always unavailable
                    // in production, so this is effectively permanent
                    // today, not a bug).
                    if ($lastSubmission && (float) $lastSubmission->reported_balance === 0.0) {
                        $newerOutstandingBill = UtilityBillRetrieval::where('utility_account_id', $account->id)
                            ->where('status', 'success')
                            ->where('outstanding_amount', '>', 0)
                            ->where('created_at', '>', $lastSubmission->created_at)
                            ->exists();

                        if (! $newerOutstandingBill) {
                            continue;
                        }
                    }

                    $daysSinceLastReport = $lastSubmission
                        ? $today->diffInDays($lastSubmission->checked_at, false) * -1
                        : null;

                    $isOverdue = $daysSinceLastReport === null || $daysSinceLastReport >= $periodDays;

                    if (! $isOverdue) {
                        continue;
                    }

                    // Once per ISO week while still overdue — same pattern
                    // SendRentReminders uses for its own weekly nag, so this
                    // never fires more than once a week for the same
                    // account regardless of how often the schedule runs.
                    $eventType = 'utility_balance_overdue_'.$today->format('oW');

                    $alreadySent = AppNotification::where('related_type', $account->getMorphClass())
                        ->where('related_id', $account->id)
                        ->where('event_type', $eventType)
                        ->exists();

                    if ($alreadySent) {
                        continue;
                    }

                    $body = $lastSubmission
                        ? 'You last reported your KPLC balance on '.$lastSubmission->checked_at->format('d M Y').'. Please check and report your current balance.'
                        : 'You haven\'t reported your KPLC postpaid balance yet. Please check and report it so your landlord can keep track.';

                    $notifications->notify($tenancy->tenant, $eventType, 'KPLC Balance Report Due', $body, ['in_app'], $account);

                    $sent++;
                }
            });

        $this->info("Sent {$sent} utility balance reminder(s).");

        return self::SUCCESS;
    }
}
