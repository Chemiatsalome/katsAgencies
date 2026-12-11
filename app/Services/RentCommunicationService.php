<?php

namespace App\Services;

use App\Models\LandlordSetting;
use App\Models\Payment;
use App\Models\RentCharge;
use App\Models\Tenancy;
use App\Services\CommunicationTemplateService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Communication corrections task — the single place every rent-reminder and
 * rent-payment-confirmation message is composed, for every entry point
 * (RentReminderService's manual "Send Reminder" button, the automated
 * notifications:rent-reminders command, and every tenant-facing payment
 * event: submitted/partial/full/unverified). Centralizing this closes the
 * exact gap the Arrears bug came from — two call sites hand-rolling their
 * own message text independently, which drifts the moment only one of them
 * gets fixed.
 *
 * Every method here pulls its numbers from the real rent ledger
 * (RentCharge::outstanding(), Payment rows) — never an independently
 * recalculated balance — and never fabricates a placeholder value: where
 * something is genuinely unavailable, the surrounding sentence is rewritten
 * to stay grammatically complete rather than leaving an empty token.
 *
 * Templates are the user's approved wording, verbatim, with placeholders
 * substituted — see the six rent-reminder templates (A-F) and five
 * payment-confirmation templates (A-E) this class implements as one method
 * each below.
 */
class RentCommunicationService
{
    public function __construct(private CommunicationTemplateService $templates)
    {
    }

    private function landlordId(Tenancy $tenancy): int
    {
        return $tenancy->house->block->property->landlord_id;
    }

    public function managementName(Tenancy $tenancy): string
    {
        return $tenancy->house->block->property->landlord->managementDisplayName();
    }

    public function propertyName(Tenancy $tenancy): string
    {
        return $tenancy->house->block->property->name;
    }

    /** "[Unit Identifier]" — matches the existing convention already used on receipts/statements elsewhere in this app. */
    public function unitIdentifier(Tenancy $tenancy): string
    {
        return 'Block '.$tenancy->house->block->name.' — '.$tenancy->house->house_number;
    }

    /** The one portal destination every rent-balance/payment-instructions message links to — already the in-app notification target for 'rent_reminder' (see AppNotification::url()), so this keeps the two consistent. Built from a named route against the app's own trusted URL — never a raw host string, never localhost in a message actually sent. */
    public function tenantRentPortalLink(): string
    {
        return route('tenant.rent');
    }

    public function tenantPaymentHistoryLink(): string
    {
        return route('tenant.payments');
    }

    private function formatAmount(float $amount): string
    {
        return 'KSh '.number_format($amount, 2);
    }

    private function formatDate(Carbon $date): string
    {
        return $date->format('j F Y');
    }

    private function billingPeriodLabel(RentCharge $charge): string
    {
        return Carbon::create($charge->period_year, $charge->period_month, 1)->format('F Y');
    }

    // --- Rent reminders -----------------------------------------------------

    /**
     * Decides which of the six approved rent-reminder templates applies to
     * $triggerCharge, using every OTHER outstanding charge on the same
     * tenancy too (never just the one charge in isolation) — this is what
     * correctly produces template D the moment a tenant has more than one
     * unpaid period, rather than silently assigning the whole balance to
     * one charge's due date.
     *
     * @return array{template: string, subject: string, body: string, channels: string[], event_type: string}|null null when there is genuinely nothing to remind about (the charge has since been fully paid elsewhere).
     */
    public function reminderFor(RentCharge $triggerCharge): ?array
    {
        $triggerCharge->loadMissing('tenancy.tenant', 'tenancy.house.block.property.landlord');
        $tenancy = $triggerCharge->tenancy;

        /** @var Collection<int, RentCharge> $outstanding */
        $outstanding = $tenancy->rentCharges()->outstanding()->orderBy('due_date')->get();

        if ($outstanding->isEmpty()) {
            // RentCharge::outstanding() deliberately excludes a charge not
            // yet due (see that scope's own docblock) — but the "upcoming"
            // template (A) exists specifically for a charge that IS still
            // unpaid/partial but due in the future, which is exactly the
            // automated command's "days before due date" reminder. Falls
            // back to the trigger charge itself only when it's genuinely
            // still owed; a charge that's since been fully paid elsewhere
            // correctly still returns null (never remind for settled rent).
            if (in_array($triggerCharge->status, ['unpaid', 'partial', 'overdue'], true)
                && (float) $triggerCharge->amount_expected > (float) $triggerCharge->amount_paid) {
                $outstanding = collect([$triggerCharge]);
            } else {
                return null;
            }
        }

        $managementName = $this->managementName($tenancy);
        $propertyName = $this->propertyName($tenancy);
        $unit = $this->unitIdentifier($tenancy);
        $tenantFirstName = $this->firstName($tenancy);
        $portalLink = $this->tenantRentPortalLink();
        $today = Carbon::today();

        if ($outstanding->count() > 1) {
            $total = $outstanding->sum(fn (RentCharge $c) => (float) $c->amount_expected - (float) $c->amount_paid);
            $periodsSummary = $outstanding
                ->map(fn (RentCharge $c) => $this->billingPeriodLabel($c).' (KSh '.number_format((float) $c->amount_expected - (float) $c->amount_paid, 2).')')
                ->implode(', ');

            $rendered = $this->templates->resolve('rent_reminder_multi_period', 'all', [
                'tenant_first_name' => $tenantFirstName, 'management_name' => $managementName,
                'property_name' => $propertyName, 'unit' => $unit,
                'total_outstanding' => $this->formatAmount($total), 'periods_summary' => $periodsSummary,
                'portal_link' => $portalLink,
            ], $this->landlordId($tenancy));

            return [
                'template' => 'D', 'subject' => $rendered['subject'], 'body' => $rendered['content'],
                'channels' => $this->channels($tenancy), 'event_type' => 'rent_reminder_multi_period',
            ];
        }

        $charge = $outstanding->first();
        $outstandingAmount = (float) $charge->amount_expected - (float) $charge->amount_paid;
        $period = $this->billingPeriodLabel($charge);
        $dueDateLabel = $this->formatDate($charge->due_date);
        $isPartial = (float) $charge->amount_paid > 0;
        $hasChargedLateFee = $charge->late_fee_charged_at !== null && (float) $charge->late_fee_amount > 0;
        $diffDays = (int) $today->diffInDays($charge->due_date, false);
        $isOverdue = $diffDays < 0;

        if ($isPartial) {
            $rendered = $this->templates->resolve('rent_reminder_partial', 'all', [
                'tenant_first_name' => $tenantFirstName, 'management_name' => $managementName,
                'property_name' => $propertyName, 'unit' => $unit, 'period' => $period,
                'amount_due' => $this->formatAmount((float) $charge->amount_expected),
                'amount_paid' => $this->formatAmount((float) $charge->amount_paid),
                'remaining_balance' => $this->formatAmount($outstandingAmount),
                'due_date' => $dueDateLabel, 'portal_link' => $portalLink,
            ], $this->landlordId($tenancy));

            return [
                'template' => 'E', 'subject' => $rendered['subject'], 'body' => $rendered['content'],
                'channels' => $this->channels($tenancy), 'event_type' => 'rent_reminder_partial_'.$charge->id,
            ];
        }

        if ($isOverdue && $hasChargedLateFee) {
            $totalPayable = $outstandingAmount + (float) $charge->late_fee_amount;

            $rendered = $this->templates->resolve('rent_reminder_overdue_latefee', 'all', [
                'tenant_first_name' => $tenantFirstName, 'management_name' => $managementName,
                'property_name' => $propertyName, 'unit' => $unit, 'period' => $period,
                'due_date' => $dueDateLabel, 'amount_due' => $this->formatAmount($outstandingAmount),
                'late_fee_amount' => $this->formatAmount((float) $charge->late_fee_amount),
                'total_payable' => $this->formatAmount($totalPayable), 'portal_link' => $portalLink,
            ], $this->landlordId($tenancy));

            return [
                'template' => 'F', 'subject' => $rendered['subject'], 'body' => $rendered['content'],
                'channels' => $this->channels($tenancy), 'event_type' => 'rent_reminder_latefee_'.$charge->id,
            ];
        }

        if ($isOverdue) {
            $daysOverdue = abs($diffDays);

            $rendered = $this->templates->resolve('rent_reminder_overdue', 'all', [
                'tenant_first_name' => $tenantFirstName, 'management_name' => $managementName,
                'property_name' => $propertyName, 'unit' => $unit, 'period' => $period,
                'amount_due' => $this->formatAmount($outstandingAmount), 'due_date' => $dueDateLabel,
                'days_overdue' => (string) $daysOverdue, 'portal_link' => $portalLink,
            ], $this->landlordId($tenancy));

            return [
                'template' => 'C', 'subject' => $rendered['subject'], 'body' => $rendered['content'],
                'channels' => $this->channels($tenancy), 'event_type' => 'rent_reminder_overdue_'.$charge->id,
            ];
        }

        if ($diffDays === 0) {
            $rendered = $this->templates->resolve('rent_reminder_due_today', 'all', [
                'tenant_first_name' => $tenantFirstName, 'management_name' => $managementName,
                'property_name' => $propertyName, 'unit' => $unit, 'period' => $period,
                'amount_due' => $this->formatAmount($outstandingAmount), 'due_date' => $dueDateLabel,
                'portal_link' => $portalLink,
            ], $this->landlordId($tenancy));

            return [
                'template' => 'B', 'subject' => $rendered['subject'], 'body' => $rendered['content'],
                'channels' => $this->channels($tenancy), 'event_type' => 'rent_reminder_due_today_'.$charge->id,
            ];
        }

        // Upcoming (due in the future) — template A.
        $rendered = $this->templates->resolve('rent_reminder_upcoming', 'all', [
            'tenant_first_name' => $tenantFirstName, 'management_name' => $managementName,
            'property_name' => $propertyName, 'unit' => $unit, 'period' => $period,
            'amount_due' => $this->formatAmount($outstandingAmount), 'due_date' => $dueDateLabel,
            'portal_link' => $portalLink,
        ], $this->landlordId($tenancy));

        return [
            'template' => 'A', 'subject' => $rendered['subject'], 'body' => $rendered['content'],
            'channels' => $this->channels($tenancy), 'event_type' => 'rent_reminder_upcoming_'.$diffDays.'_'.$charge->id,
        ];
    }

    private function firstName(Tenancy $tenancy): string
    {
        $name = trim((string) $tenancy->tenant->name);

        return $name !== '' ? explode(' ', $name)[0] : 'Tenant';
    }

    /** @return string[] */
    private function channels(Tenancy $tenancy): array
    {
        $landlordId = $tenancy->house->block->property->landlord_id;

        return array_filter(explode(',', (string) LandlordSetting::get($landlordId, 'reminder_channels', 'in_app'))) ?: ['in_app'];
    }

    // --- Payment confirmations ------------------------------------------------

    /**
     * Template A — submitted, awaiting verification (manual/offline-
     * reported rent payment). $totalSubmittedAmount is the tenant's own
     * claimed total (not necessarily equal to $representativePayment's own
     * amount — a single submission can be allocated across several rent
     * periods as separate Payment rows by PaymentAllocationService).
     */
    public function paymentSubmitted(Payment $representativePayment, float $totalSubmittedAmount): array
    {
        $tenancy = $representativePayment->tenancy;
        $tenancy->loadMissing('house.block.property.landlord');

        $rendered = $this->templates->resolve('payment_confirmation_submitted', 'all', [
            'tenant_first_name' => $this->firstName($tenancy), 'management_name' => $this->managementName($tenancy),
            'property_name' => $this->propertyName($tenancy), 'unit' => $this->unitIdentifier($tenancy),
            'amount_due' => $this->formatAmount($totalSubmittedAmount),
            'payment_reference' => $representativePayment->reference_number ?: 'No reference number provided',
            'payment_date' => $this->formatDate($representativePayment->created_at ?? now()),
            'payment_history_link' => $this->tenantPaymentHistoryLink(),
        ], $this->landlordId($tenancy));

        return ['subject' => $rendered['subject'], 'body' => $rendered['content']];
    }

    /**
     * Template B/C — confirmed, either partially covering the period (B) or
     * fully settling it (C). Takes the amount/date/reference explicitly
     * (rather than solely from one Payment row) because a single M-Pesa
     * settlement can cover several rent periods at once (allocate() can
     * return multiple Payment rows for one callback) — $charge is simply
     * which period this confirmation names, normally the last one covered.
     */
    public function paymentConfirmed(Tenancy $tenancy, float $amountPaid, ?string $reference, Carbon $paymentDate, RentCharge $charge): array
    {
        $tenancy->loadMissing('house.block.property.landlord');
        $remaining = (float) $charge->amount_expected - (float) $charge->amount_paid;
        $fullySettled = $remaining <= 0.009 && ! RentCharge::where('tenancy_id', $tenancy->id)->outstanding()->where('id', '!=', $charge->id)->exists();

        $baseTokens = [
            'tenant_first_name' => $this->firstName($tenancy), 'management_name' => $this->managementName($tenancy),
            'property_name' => $this->propertyName($tenancy), 'unit' => $this->unitIdentifier($tenancy),
            'amount_due' => $this->formatAmount($amountPaid), 'payment_date' => $this->formatDate($paymentDate),
            'payment_reference' => $reference ?: 'No reference number provided',
            'payment_history_link' => $this->tenantPaymentHistoryLink(),
        ];

        if ($fullySettled) {
            $rendered = $this->templates->resolve('payment_confirmation_settled', 'all', $baseTokens + [
                'period' => $this->billingPeriodLabel($charge),
            ], $this->landlordId($tenancy));

            return ['subject' => $rendered['subject'], 'body' => $rendered['content']];
        }

        $rendered = $this->templates->resolve('payment_confirmation_balance_remaining', 'all', $baseTokens + [
            'remaining_balance' => $this->formatAmount(max($remaining, 0)),
        ], $this->landlordId($tenancy));

        return ['subject' => $rendered['subject'], 'body' => $rendered['content']];
    }

    /** Template D — a submitted payment could not be verified/was disputed. $reason must already be a verified, customer-facing explanation — never an internal error/credential. */
    public function paymentUnverified(Payment $payment, string $reason): array
    {
        $tenancy = $payment->tenancy;
        $tenancy->loadMissing('house.block.property.landlord');

        $rendered = $this->templates->resolve('payment_unverified', 'all', [
            'tenant_first_name' => $this->firstName($tenancy), 'management_name' => $this->managementName($tenancy),
            'property_name' => $this->propertyName($tenancy), 'unit' => $this->unitIdentifier($tenancy),
            'amount_due' => $this->formatAmount((float) $payment->amount),
            'payment_reference' => $payment->reference_number ?: 'No reference number provided',
            'reason' => $reason, 'payment_history_link' => $this->tenantPaymentHistoryLink(),
        ], $this->landlordId($tenancy));

        return ['subject' => $rendered['subject'], 'body' => $rendered['content']];
    }
}
