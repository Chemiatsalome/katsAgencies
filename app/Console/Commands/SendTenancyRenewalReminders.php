<?php

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Models\Tenancy;
use App\Services\CommunicationTemplateService;
use App\Services\NotificationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('notifications:renewal-reminders')]
#[Description('Notify landlords and tenants when a tenancy\'s renewal review window has opened — fixed-term or open-ended.')]
class SendTenancyRenewalReminders extends Command
{
    public function handle(NotificationService $notifications, CommunicationTemplateService $templates): int
    {
        $sent = 0;

        Tenancy::whereIn('status', Tenancy::OCCUPYING_STATUSES)
            ->with('tenant', 'house.block.property.landlord')
            ->get()
            ->filter(fn (Tenancy $tenancy) => $tenancy->renewalRelevant())
            ->each(function (Tenancy $tenancy) use ($notifications, $templates, &$sent) {
                $dueDate = $tenancy->renewalReviewDueDate();

                if (! $dueDate) {
                    return;
                }

                // One reminder per review-cycle instance, not once per day
                // for the whole window it's relevant — the due date's own
                // month identifies which cycle this is, and it naturally
                // advances to a new value next time around (a later
                // lease_end_date, or the next anniversary once a renewal
                // has actually been approved), so this fires again then
                // without any extra bookkeeping.
                $eventType = 'tenancy_renewal_reminder_'.$dueDate->format('Ym');

                $alreadySent = AppNotification::where('related_type', $tenancy->getMorphClass())
                    ->where('related_id', $tenancy->id)
                    ->where('event_type', $eventType)
                    ->exists();

                if ($alreadySent) {
                    return;
                }

                $property = $tenancy->house->block->property;

                $landlordRendered = $templates->resolve('tenancy_renewal_due_landlord', 'all', [
                    'tenant_name' => $tenancy->tenant->name, 'property_name' => $property->name,
                    'unit' => $tenancy->house->house_number,
                ]);

                $notifications->notifyPropertyStakeholders(
                    $property,
                    $eventType,
                    $landlordRendered['subject'],
                    $landlordRendered['content'],
                    ['in_app'],
                    $tenancy,
                    'tenancies.view',
                );

                $tenantRendered = $templates->resolve('tenancy_renewal_due_tenant', 'all', [], $property->landlord_id);

                $notifications->notify(
                    $tenancy->tenant,
                    $eventType,
                    $tenantRendered['subject'],
                    $tenantRendered['content'],
                    ['in_app', 'email'],
                    $tenancy,
                );

                $sent++;
            });

        $this->info("Sent {$sent} tenancy-renewal reminder(s).");

        return self::SUCCESS;
    }
}
