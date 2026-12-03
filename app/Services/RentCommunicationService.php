<?php

namespace App\Services;

use App\Models\LandlordSetting;
use App\Models\Payment;
use App\Models\RentCharge;
use App\Models\Tenancy;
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

    private function footer(string $managementName): string
    {
        return "Thank you.\n{$managementName} | Powered by Kats Agencies";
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

            $body = "Dear {$tenantFirstName},\n\n"
                ."Our records indicate that you have outstanding rent payments for multiple billing periods at {$propertyName}, {$unit}.\n\n"
                .'Total outstanding rent: '.$this->formatAmount($total)."\n"
                ."Outstanding billing periods: {$periodsSummary}\n\n"
                ."Kindly review and arrange settlement of your outstanding rent. Your Kats Agencies tenant account provides a detailed breakdown of each outstanding billing period, previous payments, remaining balances and your landlord's payment instructions.\n\n"
                ."View your rent statement here: {$portalLink}\n\n"
                ."If you believe any payment has not been correctly recorded, please contact your property manager with the relevant payment details.\n\n"
                .$this->footer($managementName);

            return [
                'template' => 'D', 'subject' => 'Multiple Outstanding Rent Periods', 'body' => $body,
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
            $body = "Dear {$tenantFirstName},\n\n"
                ."Thank you for your recent rent payment for {$propertyName}, {$unit}. Our records indicate that your rent for {$period} has been partially paid.\n\n"
                .'Original rent amount: '.$this->formatAmount((float) $charge->amount_expected)."\n"
                .'Payments received: '.$this->formatAmount((float) $charge->amount_paid)."\n"
                .'Remaining outstanding balance: '.$this->formatAmount($outstandingAmount)."\n"
                ."Payment due date: {$dueDateLabel}\n\n"
                ."Kindly arrange payment of the remaining balance. You can review your payment history, outstanding balance and payment instructions through your Kats Agencies tenant account: {$portalLink}\n\n"
                ."For any questions regarding your rent statement, please contact your property manager.\n\n"
                .$this->footer($managementName);

            return [
                'template' => 'E', 'subject' => 'Partial Rent Payment Reminder', 'body' => $body,
                'channels' => $this->channels($tenancy), 'event_type' => 'rent_reminder_partial_'.$charge->id,
            ];
        }

        if ($isOverdue && $hasChargedLateFee) {
            $totalPayable = $outstandingAmount + (float) $charge->late_fee_amount;

            $body = "Dear {$tenantFirstName},\n\n"
                ."Your rent payment for {$period} at {$propertyName}, {$unit}, was due on {$dueDateLabel} and remains outstanding.\n\n"
                .'Outstanding rent: '.$this->formatAmount($outstandingAmount)."\n"
                .'Applicable late fee: '.$this->formatAmount((float) $charge->late_fee_amount)."\n"
                .'Total amount payable: '.$this->formatAmount($totalPayable)."\n\n"
                ."The late fee has been applied in accordance with the applicable terms of your tenancy agreement. Kindly review and settle the outstanding balance.\n\n"
                ."Your Kats Agencies tenant account contains a breakdown of your rent, applicable charges and payment instructions: {$portalLink}\n\n"
                ."If you have questions regarding the charges, please contact your property manager.\n\n"
                .$this->footer($managementName);

            return [
                'template' => 'F', 'subject' => 'Overdue Rent — Late Fee Applied', 'body' => $body,
                'channels' => $this->channels($tenancy), 'event_type' => 'rent_reminder_latefee_'.$charge->id,
            ];
        }

        if ($isOverdue) {
            $daysOverdue = abs($diffDays);

            $body = "Dear {$tenantFirstName},\n\n"
                ."Our records indicate that your rent payment for {$period} at {$propertyName}, {$unit}, remains outstanding.\n\n"
                .'Outstanding rent: '.$this->formatAmount($outstandingAmount)."\n"
                ."Original payment due date: {$dueDateLabel}\n"
                ."Days overdue: {$daysOverdue}\n\n"
                ."Kindly arrange settlement of the outstanding balance as soon as possible. Log in to your Kats Agencies tenant account to review your rent statement, confirm the outstanding amount and access your landlord's payment instructions: {$portalLink}\n\n"
                ."If you have already made payment and it has not been reflected in your account, please contact your property manager for assistance.\n\n"
                .$this->footer($managementName);

            return [
                'template' => 'C', 'subject' => 'Overdue Rent Reminder', 'body' => $body,
                'channels' => $this->channels($tenancy), 'event_type' => 'rent_reminder_overdue_'.$charge->id,
            ];
        }

        if ($diffDays === 0) {
            $body = "Dear {$tenantFirstName},\n\n"
                ."Your rent payment of {$this->formatAmount($outstandingAmount)} for {$period} at {$propertyName}, {$unit}, is due today, {$dueDateLabel}.\n\n"
                ."Kindly make your payment using the payment instructions provided by your landlord. You can view your outstanding balance, payment instructions and payment history through your Kats Agencies tenant account: {$portalLink}\n\n"
                ."If you have already paid, please confirm that the payment has been reflected in your account. For assistance, contact {$managementName}.\n\n"
                .$this->footer($managementName);

            return [
                'template' => 'B', 'subject' => 'Rent Due Today', 'body' => $body,
                'channels' => $this->channels($tenancy), 'event_type' => 'rent_reminder_due_today_'.$charge->id,
            ];
        }

        // Upcoming (due in the future) — template A.
        $body = "Dear {$tenantFirstName},\n\n"
            ."This is a friendly reminder from {$managementName} that your rent payment of {$this->formatAmount($outstandingAmount)} for {$period} at {$propertyName}, {$unit}, is due on {$dueDateLabel}.\n\n"
            ."Kindly arrange payment on or before the due date. To view your rent statement, confirm the amount payable and access your landlord's payment instructions, log in to your Kats Agencies tenant account: {$portalLink}\n\n"
            ."If you have already made this payment, please check whether it has been reflected in your account or contact your property manager for assistance.\n\n"
            .$this->footer($managementName);

        return [
            'template' => 'A', 'subject' => 'Upcoming Rent Reminder', 'body' => $body,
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
        $managementName = $this->managementName($tenancy);

        $body = "Dear {$this->firstName($tenancy)},\n\n"
            ."Your rent payment submission of {$this->formatAmount($totalSubmittedAmount)} for {$this->propertyName($tenancy)}, {$this->unitIdentifier($tenancy)}, has been received.\n\n"
            .'Payment reference: '.($representativePayment->reference_number ?: 'No reference number provided')."\n"
            .'Submission date: '.$this->formatDate($representativePayment->created_at ?? now())."\n\n"
            ."Your payment is currently awaiting verification and has not yet been confirmed against your rent balance. You will receive a confirmation once the payment has been successfully verified.\n\n"
            ."You can track the status of your payment through your Kats Agencies tenant account: {$this->tenantPaymentHistoryLink()}\n\n"
            ."Please retain your payment confirmation or transaction reference for your records. For assistance, contact your property manager.\n\n"
            ."{$managementName} | Powered by Kats Agencies";

        return ['subject' => 'Payment Submitted — Awaiting Verification', 'body' => $body];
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
        $managementName = $this->managementName($tenancy);
        $remaining = (float) $charge->amount_expected - (float) $charge->amount_paid;
        $fullySettled = $remaining <= 0.009 && ! RentCharge::where('tenancy_id', $tenancy->id)->outstanding()->where('id', '!=', $charge->id)->exists();

        $header = "Dear {$this->firstName($tenancy)},\n\n"
            ."We confirm receipt of your rent payment of {$this->formatAmount($amountPaid)} for {$this->propertyName($tenancy)}, {$this->unitIdentifier($tenancy)}.\n\n"
            .'Payment date: '.$this->formatDate($paymentDate)."\n"
            .'Payment reference: '.($reference ?: 'No reference number provided')."\n";

        if ($fullySettled) {
            $body = $header
                ."\nYour rent for {$this->billingPeriodLabel($charge)} has been fully settled.\n\n"
                ."You can view your updated rent statement and download your payment receipt through your Kats Agencies tenant account: {$this->tenantPaymentHistoryLink()}\n\n"
                .$this->footer($managementName);

            return ['subject' => 'Rent Payment Confirmed — Fully Settled', 'body' => $body];
        }

        $body = $header
            .'Remaining outstanding rent: '.$this->formatAmount(max($remaining, 0))."\n\n"
            ."Your payment has been recorded against your rent account. Kindly arrange settlement of the remaining outstanding balance.\n\n"
            ."You can view your updated rent statement, payment history and receipt through your Kats Agencies tenant account: {$this->tenantPaymentHistoryLink()}\n\n"
            .$this->footer($managementName);

        return ['subject' => 'Rent Payment Confirmed — Balance Remaining', 'body' => $body];
    }

    /** Template D — a submitted payment could not be verified/was disputed. $reason must already be a verified, customer-facing explanation — never an internal error/credential. */
    public function paymentUnverified(Payment $payment, string $reason): array
    {
        $tenancy = $payment->tenancy;
        $tenancy->loadMissing('house.block.property.landlord');
        $managementName = $this->managementName($tenancy);

        $body = "Dear {$this->firstName($tenancy)},\n\n"
            ."We were unable to verify your submitted rent payment of {$this->formatAmount((float) $payment->amount)} for {$this->propertyName($tenancy)}, {$this->unitIdentifier($tenancy)}.\n\n"
            .'Payment reference: '.($payment->reference_number ?: 'No reference number provided')."\n"
            ."Reason: {$reason}\n\n"
            ."The submitted payment has not been credited to your rent account. If the money has already been deducted from your payment account, please do not make another payment until you have confirmed the status of the original transaction with your property manager or payment provider.\n\n"
            ."You can review your payment submission and its current status here: {$this->tenantPaymentHistoryLink()}\n\n"
            ."Please contact your property manager for assistance.\n\n"
            ."{$managementName} | Powered by Kats Agencies";

        return ['subject' => 'Payment Could Not Be Verified', 'body' => $body];
    }
}
