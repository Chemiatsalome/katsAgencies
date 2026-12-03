<?php

namespace App\Services;

use App\Models\LandlordSubscription;
use App\Models\MpesaTransaction;
use App\Models\Setting;
use App\Models\SubscriptionCoveragePeriod;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Subscription payments via Kats' one shared M-Pesa gateway (Phase 2, item
 * 5; extended with an STK-push path; then centralized — Stage 1-2 item 1).
 * This class no longer owns any Paybill/passkey/callback-secret config of
 * its own: it always settles into PaymentGatewayService's platform
 * shortcode (the exact same one SMS top-ups use), via
 * PaymentGatewayService::initiateSubscriptionStkPush(). What stays entirely
 * this class's own: payment REQUESTS, their verification, and what
 * verifying one actually does to a LandlordSubscription — the gateway
 * mechanics are shared, the fulfillment is not. Every table this class
 * touches (subscription_payments, subscription_plans, landlord_subscriptions)
 * stays separate from Payment/MpesaTransaction — nothing here ever reads or
 * writes a landlord's rent balance.
 *
 * Two independent verification paths remain deliberately separate:
 *  - Manual entry (submitTransactionReference() + verify()): a landlord
 *    paid into the shared Paybill *outside the app* and types in the code
 *    afterward — this app never independently confirms it with Safaricom,
 *    so by design it always waits for an admin's explicit review
 *    (verify()/reject()).
 *  - STK push (initiateStkPaymentRequest() + the auto-activation path
 *    called from MpesaCallbackController): the push is this app's own
 *    request to Safaricom, and a successful callback IS Safaricom's own
 *    confirmation of that exact request — the same trust model that
 *    already lets rent/deposit and SMS top-up STK callbacks auto-record
 *    with no human in the loop.
 */
class SubscriptionPaymentService
{
    /**
     * How long a request's quoted price/discount/entitlements stay honoured
     * once requested (Correction 4) — a manual Paybill payment realistically
     * needs more than a few hours' leeway between requesting and actually
     * paying/submitting the code. Chosen, not derived from the spec, which
     * does not name an exact figure.
     */
    private const QUOTATION_VALIDITY_HOURS = 72;


    // --- Independent product-level toggles (Stage 1-2 item 8) --------------
    // Separate from, and checked in addition to, PaymentGatewayService's own
    // shared gateway-level toggle. Neither implies the other.

    public function paymentsEnabled(): bool
    {
        return Setting::get('subscription_payments_enabled', '1') === '1';
    }

    public function setPaymentsEnabled(bool $enabled): void
    {
        Setting::set('subscription_payments_enabled', $enabled ? '1' : '0');
    }

    /**
     * Governs whether a landlord can pay BEFORE enforcement begins (during
     * NOTICE_PERIOD) — see createPaymentRequest()'s scheduling logic (Stage
     * 3-9 item 5). Off by default (see the centralization migration): an
     * admin opts in deliberately, since accepting money ahead of the
     * enforcement date carries the "don't consume the promised free period"
     * obligation this class's scheduling logic exists to honour.
     */
    public function advancePaymentsEnabled(): bool
    {
        return Setting::get('subscription_advance_payments_enabled', '0') === '1';
    }

    public function setAdvancePaymentsEnabled(bool $enabled): void
    {
        Setting::set('subscription_advance_payments_enabled', $enabled ? '1' : '0');
    }

    // --- Gateway config — delegated, never owned here (Stage 1-2 item 1) ---

    /** Whether a manual payment instruction can be shown — see PaymentGatewayService::manualPaymentAvailable()'s own docblock for why this is a lighter bar than STK (stkPushConfigured() below). */
    public function paybillConfigured(): bool
    {
        return app(PaymentGatewayService::class)->manualPaymentAvailable();
    }

    public function paybillNumber(): ?string
    {
        return app(PaymentGatewayService::class)->platformShortcode();
    }

    public function paybillType(): string
    {
        return app(PaymentGatewayService::class)->shortcodeType();
    }

    /** The full Daraja API credentials (not just the shortcode — see manualPaymentAvailable()) actually needed to initiate a push, AND the gateway itself enabled — never shows a button that would only fail once clicked. */
    public function stkPushConfigured(): bool
    {
        $gateway = app(PaymentGatewayService::class);

        return $gateway->platformEnabled() && $gateway->isPlatformConfigured();
    }

    /**
     * Manual-payment instructions, composed live from the centralized
     * gateway config plus THIS payment request's own real reference and
     * amount — never a static admin-authored paragraph shown with no
     * payment request behind it (that was the exact root cause the audit
     * flagged: "Paybill instructions with no visible reference"). A
     * landlord is always looking at instructions for one specific, real
     * request, never a generic page.
     */
    public function paymentInstructionsFor(SubscriptionPayment $payment): string
    {
        $gateway = app(PaymentGatewayService::class);
        $shortcode = $gateway->platformShortcode();
        $type = $gateway->shortcodeType();

        if (! $shortcode) {
            return 'Online payment is not yet configured — please contact an administrator.';
        }

        $menuStep = $type === 'till'
            ? "Go to M-Pesa > Lipa na M-Pesa > Buy Goods and Services, enter till number {$shortcode}"
            : "Go to M-Pesa > Lipa na M-Pesa > Pay Bill, enter business number {$shortcode}, account number {$payment->reference}";

        return "{$menuStep}, amount KSh ".number_format((float) $payment->amount, 2).', then enter your M-Pesa PIN. After paying, enter the M-Pesa confirmation code below.';
    }

    // --- Renewal/advance-aware schedule computation (Stage 3-9 items 5/6) --

    /**
     * Calendar-correct month addition — Carbon's default addMonths()
     * overflows past short months (31 Jan + 1 month -> 3 Mar), which the
     * spec explicitly calls out as wrong for billing periods (31 Jan should
     * land on 28/29 Feb).
     */
    private function addCalendarMonths(Carbon $date, int $months): Carbon
    {
        return $date->copy()->addMonthsNoOverflow($months);
    }

    /**
     * The one place that decides what period a payment for $plan actually
     * covers, given $landlord's CURRENT subscription state and the
     * platform's CURRENT mode/enforcement date — called both to preview a
     * request at creation time (createPaymentRequest(), display-only) and,
     * authoritatively, at verification time (activateSubscriptionFor()),
     * which re-runs this fresh rather than trusting whatever was computed
     * earlier. That's what makes early renewal safe even if time passed, or
     * the platform's mode changed, between request and verification.
     *
     * Three cases, matching the spec exactly:
     *  - The landlord has coverage that hasn't lapsed yet (current_period_end
     *    today-or-future) — whether already active OR still scheduled to
     *    start in the future (an earlier advance payment) — this is a
     *    RENEWAL: extend from that existing end date, current_period_start
     *    (when coverage begins) is left untouched.
     *  - No current/future coverage, and advance payments are enabled and
     *    the platform is in NOTICE_PERIOD with a scheduled enforcement date
     *    — this is an ADVANCE payment: coverage is scheduled to begin on
     *    the enforcement date, never on today (the promised free-access
     *    period is never consumed by prepaying).
     *  - Otherwise (ENFORCED, FREE_ACCESS, or NOTICE_PERIOD with advance
     *    payments disabled/no scheduled date) — fresh activation starting
     *    today, exactly like renewing after expiry ("calculate fresh from
     *    verified activation date").
     *
     * @return array{period_start: Carbon, period_end: Carbon, coverage_starts_at: Carbon, is_renewal: bool, is_advance: bool}
     */
    public function computeSchedule(User $landlord, SubscriptionPlan $plan): array
    {
        $subscriptions = app(SubscriptionService::class);
        $sub = $subscriptions->statusFor($landlord->id);
        $today = Carbon::today();
        $months = $plan->periodMonths();

        $hasOpenCoverage = $sub->current_period_end && Carbon::parse($sub->current_period_end)->gte($today);

        if ($hasOpenCoverage) {
            $periodStart = Carbon::parse($sub->current_period_end);
            $periodEnd = $this->addCalendarMonths($periodStart, $months);
            $coverageStartsAt = $sub->current_period_start ? Carbon::parse($sub->current_period_start) : $periodStart;

            return [
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'coverage_starts_at' => $coverageStartsAt,
                'is_renewal' => true,
                'is_advance' => $coverageStartsAt->isFuture(),
            ];
        }

        $mode = $subscriptions->mode();
        $enforcementDate = $subscriptions->enforcementDate();

        if ($mode === SubscriptionService::MODE_NOTICE_PERIOD && $this->advancePaymentsEnabled() && $enforcementDate && $enforcementDate->isFuture()) {
            $periodStart = $enforcementDate->copy()->startOfDay();
            $periodEnd = $this->addCalendarMonths($periodStart, $months);

            return [
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'coverage_starts_at' => $periodStart,
                'is_renewal' => false,
                'is_advance' => true,
            ];
        }

        $periodStart = $today->copy();
        $periodEnd = $this->addCalendarMonths($periodStart, $months);

        return [
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'coverage_starts_at' => $periodStart,
            'is_renewal' => false,
            'is_advance' => false,
        ];
    }

    // --- Payment requests / invoices ---------------------------------------

    /**
     * A unique, per-landlord reference the invoice/instructions page shows
     * as the account reference to quote when paying — distinct from the
     * M-Pesa receipt the landlord submits afterward. Format is
     * deliberately short and human-copyable.
     */
    private function generateReference(): string
    {
        do {
            $reference = 'SUB-'.strtoupper(\Illuminate\Support\Str::random(8));
        } while (SubscriptionPayment::where('reference', $reference)->exists());

        return $reference;
    }

    /**
     * @throws InvalidArgumentException when the plan is inactive, payment acceptance is off for this scenario, or a request is already pending.
     */
    public function createPaymentRequest(User $landlord, SubscriptionPlan $plan): SubscriptionPayment
    {
        if (! $plan->is_active) {
            throw new InvalidArgumentException('This plan is no longer available.');
        }

        // Correction 5: Free has no payment lifecycle at all —
        // SubscriptionService::activateFreeTier() is the only path onto
        // it. Rejecting here prevents the zero-value-STK-push failure
        // mode outright, rather than letting a $0 request limp through
        // the payment pipeline.
        if ($plan->tier?->key === 'free') {
            throw new InvalidArgumentException('The Free plan activates directly — it does not go through a payment request.');
        }

        // Only blocks a second request while one is still unpaid and
        // actionable ('pending_submission') — once a reference has been
        // submitted for admin review, that request is no longer something
        // the landlord can act on further, so starting an independent new
        // one (e.g. a different payment attempt) is not blocked by it.
        if (SubscriptionPayment::where('user_id', $landlord->id)->where('status', 'pending_submission')->exists()) {
            throw new InvalidArgumentException('You already have a payment request awaiting payment — pay or cancel it before starting a new one.');
        }

        $schedule = $this->computeSchedule($landlord, $plan);

        if ($schedule['is_advance'] && ! $this->advancePaymentsEnabled()) {
            throw new InvalidArgumentException('Advance payments are not currently being accepted.');
        }

        if (! $schedule['is_advance'] && ! $this->paymentsEnabled()) {
            throw new InvalidArgumentException('Subscription payments are not currently being accepted — please contact an administrator.');
        }

        // The immutable purchase quotation (Correction 4) — resolved and
        // persisted here, once, at request time. activateSubscriptionFor()
        // reads these columns verbatim; it must never recompute entitlements
        // from the live plan/tier at verification time, since either could
        // have been edited in the meantime. Prefers the tier's immutable
        // published revision over its own live columns, so a later revision
        // publish can't retroactively change this already-quoted request.
        $tier = $plan->tier;
        $revision = $tier?->currentRevision;
        $quotedLimits = $revision?->limits() ?? $tier?->limits();
        $quotedFeatures = $revision?->features_snapshot ?? $tier?->features ?? [];

        // No credit-ledger integration yet (Stage 8) — a fresh request
        // always owes its full quoted price. upgradeNow() will be the first
        // caller to pass a non-zero credit_applied.
        $finalAmountPayable = Money::round((string) $plan->price);

        return SubscriptionPayment::create([
            'user_id' => $landlord->id,
            'subscription_plan_id' => $plan->id,
            'reference' => $this->generateReference(),
            // Server-computed from the plan — never trusts a client-supplied
            // amount (Stage 3-9 item 3).
            'amount' => $plan->price,
            'currency' => $plan->currency,
            'status' => 'pending_submission',
            'payment_method' => 'mpesa_manual',
            'gateway' => 'mpesa',
            'period_start' => $schedule['period_start'],
            'period_end' => $schedule['period_end'],
            'quoted_plan_tier_id' => $tier?->id,
            'quoted_plan_tier_revision_id' => $revision?->id,
            'quoted_plan_name' => $plan->name,
            'quoted_price' => $plan->price,
            'quoted_discount_percent' => $plan->discount_percent,
            'quoted_tier_limits' => $quotedLimits,
            'quoted_features' => $quotedFeatures,
            'quoted_period_start' => $schedule['period_start'],
            'quoted_period_end' => $schedule['period_end'],
            'credit_applied' => '0.00',
            'final_amount_payable' => $finalAmountPayable,
            'quotation_expires_at' => now()->addHours(self::QUOTATION_VALIDITY_HOURS),
        ]);
    }

    /** The landlord's own pending/unpaid request, cancellable at any time before a reference is submitted (Stage 3-9 item 12) — never after, since a submitted reference is awaiting a real admin decision. */
    public function cancelPaymentRequest(SubscriptionPayment $payment, User $landlord): void
    {
        if ($payment->user_id !== $landlord->id) {
            throw new RuntimeException('This payment request does not belong to this landlord.');
        }

        if ($payment->status !== 'pending_submission') {
            throw new RuntimeException('Only a request still awaiting payment can be cancelled.');
        }

        $payment->update(['status' => 'cancelled']);
    }

    /**
     * The landlord's own claim that they paid — never auto-activates
     * anything (status becomes 'submitted', awaiting admin verification).
     * The unique constraint on subscription_payments.mpesa_receipt is the
     * database-level backstop against the same M-Pesa code being
     * submitted against two different payment requests; this check gives
     * the landlord/admin a clear message instead of a raw constraint
     * violation.
     */
    public function submitTransactionReference(SubscriptionPayment $payment, string $mpesaReceipt, User $landlord): SubscriptionPayment
    {
        if ($payment->user_id !== $landlord->id) {
            throw new RuntimeException('This payment request does not belong to this landlord.');
        }

        if ($payment->status !== 'pending_submission') {
            throw new RuntimeException('This payment request has already had a reference submitted or has been resolved.');
        }

        $mpesaReceipt = trim($mpesaReceipt);

        if ($mpesaReceipt === '') {
            throw new InvalidArgumentException('Enter the M-Pesa transaction code.');
        }

        if (SubscriptionPayment::where('mpesa_receipt', $mpesaReceipt)->exists()) {
            throw new InvalidArgumentException('This M-Pesa transaction code has already been submitted against another subscription payment.');
        }

        $payment->update([
            'mpesa_receipt' => $mpesaReceipt,
            'status' => 'submitted',
            'submitted_at' => now(),
            'submitted_by' => $landlord->id,
        ]);

        // Mirrors SupportTicketService::create()'s own admin-notify
        // convention — without this, the only way an admin learns a manual
        // subscription payment is awaiting verification is by happening to
        // open Payments & Verification themselves.
        foreach (User::role('admin')->get() as $admin) {
            app(NotificationService::class)->notify(
                $admin,
                'subscription_payment_submitted',
                'Subscription Payment Awaiting Verification',
                "{$landlord->name} submitted M-Pesa code {$mpesaReceipt} for the {$payment->plan->name} plan (KSh ".number_format($payment->amount, 2).'). Review it under Subscriptions > Payments & Verification.',
                ['in_app', 'email'],
                $payment,
            );
        }

        return $payment->refresh();
    }

    /**
     * Admin-only, manual verification — the one and only path a
     * subscription_payments row ever becomes 'verified' via human review,
     * and (along with confirmStkPayment() below) the only path that
     * activates/renews the landlord's subscription. Locks the row so two
     * admins can't both verify (and both renew) the same submission.
     */
    public function verify(SubscriptionPayment $payment, User $admin): SubscriptionPayment
    {
        if (! $admin->hasRole('admin')) {
            throw new RuntimeException('Only an administrator can verify a subscription payment.');
        }

        $verified = DB::transaction(function () use ($payment, $admin) {
            $locked = SubscriptionPayment::where('id', $payment->id)->lockForUpdate()->first();

            if (! $locked || $locked->status !== 'submitted') {
                throw new RuntimeException('This payment is not awaiting verification — refresh and check its current state.');
            }

            $locked->update(['status' => 'verified', 'verified_at' => now(), 'verified_by' => $admin->id]);

            return $locked;
        });

        $this->activateSubscriptionFor($verified);

        return $verified->refresh();
    }

    /**
     * Shared by both verification paths (admin manual verify() above, and
     * the STK auto-activation path below), and by retryHeldActivation()
     * below — the one place a verified subscription_payments row actually
     * extends/activates the landlord's LandlordSubscription row. Never
     * called directly from outside this class; every caller has already
     * confirmed the row is genuinely 'verified' before reaching here.
     *
     * Correction 4 + refinement: reads the quotation captured at REQUEST
     * time (createPaymentRequest()) rather than recomputing from the live
     * plan/tier — a plan/tier edit after the request must never change
     * what this specific payment activates. Genuine confirmation of the
     * payment itself (status='verified', set by the caller before this
     * runs) is a separate concern from activation eligibility: if the
     * quotation has since expired, or the landlord's portfolio no longer
     * fits the quoted capacity, activation is HELD (activation_hold_reason
     * set, activated_at left null) rather than the payment being rejected
     * or its value lost — the verified payment record stands regardless,
     * for an admin to resolve via retryHeldActivation() once the mismatch
     * is cleared.
     *
     * Locks and re-checks activated_at itself so this is safe to call again
     * for a previously-held payment (retryHeldActivation()) without risking
     * a double activation.
     */
    private function activateSubscriptionFor(SubscriptionPayment $verified): void
    {
        DB::transaction(function () use ($verified) {
            $locked = SubscriptionPayment::where('id', $verified->id)->lockForUpdate()->first();

            if (! $locked || $locked->activated_at !== null) {
                return;
            }

            if ($locked->isQuotationExpired()) {
                $locked->update(['activation_hold_reason' => 'quotation_expired']);
                $this->notifyActivationHeld($locked, 'its price quotation expired before the payment could be applied');

                return;
            }

            if (! $this->quotedCapacityFits($locked)) {
                $locked->update(['activation_hold_reason' => 'capacity_exceeded']);
                $this->notifyActivationHeld($locked, "your current portfolio no longer fits within the plan you purchased");

                return;
            }

            $periodStart = $locked->quoted_period_start ?? $locked->period_start;
            $periodEnd = $locked->quoted_period_end ?? $locked->period_end;

            $subscription = app(SubscriptionService::class)->statusFor($locked->user_id);

            // Correction 6 / Safeguard 7: an upgrade's supersession of the
            // landlord's current/future already-paid coverage into credit
            // is deferred until THIS point — a genuinely confirmed payment
            // — never performed speculatively at upgradeNow() request time.
            // A failed/cancelled upgrade payment therefore never touches
            // the original coverage at all, since this code never runs for
            // it. Computed fresh here (live state at confirmation time),
            // not from a stale request-time preview.
            if ($locked->is_upgrade) {
                $this->supersedeAndCreditExistingCoverage($subscription, $locked);
            }

            if (Money::compare((string) $locked->credit_applied, '0') > 0) {
                app(CreditLedgerService::class)->debit(
                    $locked->user_id,
                    (string) $locked->credit_applied,
                    'upgrade',
                    "upgrade_apply_credit:{$locked->id}",
                    paymentId: $locked->id,
                    description: "Applied to upgrade to {$locked->quoted_plan_name}",
                    createdBy: $locked->verified_by,
                );
            }

            $subscription->update([
                'subscription_plan_id' => $locked->subscription_plan_id,
                'status' => 'active',
                'current_period_start' => $periodStart,
                'current_period_end' => $periodEnd,
                'grace_period_ends_at' => null,
                'activated_at' => now(),
            ]);

            SubscriptionCoveragePeriod::create([
                'user_id' => $locked->user_id,
                'landlord_subscription_id' => $subscription->id,
                'subscription_payment_id' => $locked->id,
                'plan_id' => $locked->subscription_plan_id,
                'plan_tier_id' => $locked->quoted_plan_tier_id,
                'plan_tier_revision_id' => $locked->quoted_plan_tier_revision_id,
                'source' => $locked->is_upgrade ? 'upgrade' : 'purchase',
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                // Full value of this period, not just the cash collected —
                // an upgrade payment's credit_applied portion still counts
                // toward what a LATER upgrade would prorate out of this
                // period; recording only $locked->amount would silently
                // lose that already-paid value.
                'amount_paid' => Money::add((string) $locked->amount, (string) $locked->credit_applied),
                'currency' => $locked->currency,
                'plan_name_snapshot' => $locked->quoted_plan_name ?? $locked->plan?->name,
                'price_snapshot' => $locked->quoted_price ?? $locked->amount,
                'tier_limits_snapshot' => $locked->quoted_tier_limits !== null
                    ? [...$locked->quoted_tier_limits, 'features' => $locked->quoted_features ?? []]
                    : null,
                'created_by' => $locked->verified_by,
            ]);

            $locked->update([
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'activated_at' => now(),
                'activation_hold_reason' => null,
            ]);
        });
    }

    /**
     * Whether this landlord's CURRENT portfolio usage still fits within
     * THIS payment's quoted capacity — deliberately checked against the
     * quote frozen on the payment, never the landlord's live/current
     * entitlement (LandlordCapacityService::limits() would resolve the
     * latter, which is the wrong question here). No quoted snapshot at all
     * (a legacy row, or a custom enterprise plan with no tier) has nothing
     * to check against, so it always fits.
     */
    private function quotedCapacityFits(SubscriptionPayment $payment): bool
    {
        $limits = $payment->quoted_tier_limits;

        if (! $limits) {
            return true;
        }

        $usage = app(LandlordCapacityService::class)->usage($payment->user_id);

        $map = [
            'properties_limit' => 'properties',
            'units_limit' => 'units',
            'team_seats_limit' => 'team_seats',
            'tenancies_limit' => 'tenancies',
        ];

        foreach ($map as $limitKey => $usageKey) {
            $limit = $limits[$limitKey] ?? null;

            if ($limit !== null && $usage[$usageKey] > $limit) {
                return false;
            }
        }

        return true;
    }

    private function notifyActivationHeld(SubscriptionPayment $payment, string $reasonPhrase): void
    {
        $payment->loadMissing('user');

        if ($payment->user) {
            app(NotificationService::class)->notify(
                $payment->user,
                'subscription_activation_held',
                'Your Payment Was Received — Activation Pending Review',
                "Your subscription payment was confirmed, but {$reasonPhrase}. An administrator will review and resolve this shortly; you have not lost this payment.",
                ['in_app', 'email'],
                $payment,
            );
        }

        foreach (User::role('admin')->get() as $admin) {
            app(NotificationService::class)->notify(
                $admin,
                'subscription_activation_held',
                'Subscription Activation On Hold',
                "{$payment->user?->name}'s confirmed payment ({$payment->reference}) could not be activated because {$reasonPhrase}. Review it under Subscriptions > Payments & Verification.",
                ['in_app', 'email'],
                $payment,
            );
        }
    }

    /**
     * Admin-facing recovery path for a verified-but-held payment (Correction
     * 4's "route it to the same recovery mechanism as advance-purchase
     * review") — re-attempts activation once whatever caused the hold may
     * have been resolved (e.g. the landlord reduced their portfolio back
     * within the quoted capacity). A no-op, not an error, if the same
     * condition still blocks it; activateSubscriptionFor() reports the
     * outcome via the payment's own refreshed state, not a return value.
     */
    public function retryHeldActivation(SubscriptionPayment $payment, User $admin): void
    {
        if (! $admin->hasRole('admin')) {
            throw new RuntimeException('Only an administrator can retry a held subscription activation.');
        }

        if ($payment->status !== 'verified' || $payment->activated_at !== null) {
            throw new RuntimeException('This payment is not currently held awaiting activation.');
        }

        $this->activateSubscriptionFor($payment);
    }

    /** Verified payments genuinely confirmed but not yet activated — the admin-reviewable population Correction 4 requires. */
    public function activationHeldPayments()
    {
        return SubscriptionPayment::verified()
            ->whereNull('activated_at')
            ->whereNotNull('activation_hold_reason')
            ->with(['user', 'plan'])
            ->latest('verified_at')
            ->get();
    }

    public function reject(SubscriptionPayment $payment, string $reason, User $admin): SubscriptionPayment
    {
        if (! $admin->hasRole('admin')) {
            throw new RuntimeException('Only an administrator can reject a subscription payment.');
        }

        if ($payment->status !== 'submitted') {
            throw new RuntimeException('This payment is not awaiting verification.');
        }

        $payment->update(['status' => 'rejected', 'rejection_reason' => $reason]);

        return $payment->refresh();
    }

    // --- STK push path — the gateway mechanics are PaymentGatewayService's ---
    // (shared with SmsWalletService's own STK push); only the destination
    // product (and this method's own product-level toggle checks) differ.

    /**
     * @return array{MerchantRequestID:string,CheckoutRequestID:string,ResponseCode:string,ResponseDescription:string,CustomerMessage:string}
     */
    public function initiateStkPaymentRequest(User $landlord, SubscriptionPlan $plan, string $phone): array
    {
        if (! $this->stkPushConfigured()) {
            throw new RuntimeException('STK push is not available yet — the platform payment gateway has not been configured (Admin > Settings > Payments).');
        }

        $payment = $this->createPaymentRequest($landlord, $plan);
        $payment->update(['payment_method' => 'mpesa_stk']);

        $gateway = app(PaymentGatewayService::class);
        $response = $gateway->initiateSubscriptionStkPush(
            $phone, (float) $payment->amount, $payment->reference, 'Kats Subscription'
        );

        MpesaTransaction::create([
            'tenancy_id' => null,
            'landlord_id' => $landlord->id,
            'initiated_by' => $landlord->id,
            'phone' => $phone,
            'amount' => $payment->amount,
            'purpose' => 'subscription_payment',
            'subscription_payment_id' => $payment->id,
            'merchant_request_id' => $response['MerchantRequestID'] ?? null,
            'checkout_request_id' => $response['CheckoutRequestID'] ?? null,
            'status' => 'pending',
            'environment' => $gateway->currentEnvironment(),
        ]);

        return $response;
    }

    /**
     * Called from MpesaCallbackController once a 'subscription_payment'
     * transaction's STK push actually confirms — a genuine Safaricom
     * callback for this app's own STK request IS the verification (see
     * this class's own docblock), so this activates immediately, with no
     * admin review step. verified_by stays null specifically to mark this
     * as system/automatic rather than an admin's own decision — the
     * admin Payments & Verification tab reads that null as "Verified
     * automatically via M-Pesa".
     */
    public function confirmStkPayment(MpesaTransaction $transaction, float $amount, ?string $receiptNumber, Carbon $transactionDate): void
    {
        $verified = DB::transaction(function () use ($transaction, $receiptNumber) {
            $locked = SubscriptionPayment::where('id', $transaction->subscription_payment_id)->lockForUpdate()->first();

            // Already resolved (e.g. a retried/duplicate callback racing
            // this one) — never re-activate or re-credit.
            if (! $locked || $locked->status !== 'pending_submission') {
                return null;
            }

            $locked->update([
                'mpesa_receipt' => $receiptNumber,
                'status' => 'verified',
                'verified_at' => now(),
                'verified_by' => null,
            ]);

            return $locked;
        });

        if (! $verified) {
            return;
        }

        $this->activateSubscriptionFor($verified);

        app(NotificationService::class)->notify(
            $transaction->landlord,
            'subscription_payment_confirmed',
            'Subscription Payment Received',
            'Your subscription payment of KSh '.number_format($amount, 2).($receiptNumber ? " ({$receiptNumber})" : '').' was confirmed and your subscription is now active.',
            ['in_app'],
        );
    }

    /** Called from MpesaCallbackController when a 'subscription_payment' STK push fails or is cancelled — the payment request itself is left exactly as it was (still 'pending_submission'), so the landlord can retry via STK or fall back to manual entry using the same reference. */
    public function notifyStkPaymentFailure(MpesaTransaction $transaction, bool $cancelled, ?string $resultDesc): void
    {
        app(NotificationService::class)->notify(
            $transaction->landlord,
            'subscription_payment_failed',
            $cancelled ? 'Subscription Payment Cancelled' : 'Subscription Payment Did Not Go Through',
            $cancelled
                ? 'Your subscription payment was cancelled — nothing was charged. You can try again any time.'
                : 'Your subscription payment attempt did not go through ('.($resultDesc ?: 'unknown reason').'). Nothing was charged — you can try again.',
            ['in_app'],
        );
    }

    /**
     * Verified subscription revenue — entirely separate from any
     * rental-income figure (see this class's own docblock). Excludes a
     * sandbox-era STK payment, but only once the gateway is genuinely live
     * (see PropertyFinanceService::excludingPreProductionSandboxData()'s
     * identical reasoning) — this app is currently, legitimately, still in
     * sandbox for real pre-launch testing.
     */
    public function verifiedRevenue(?Carbon $from = null, ?Carbon $to = null): float
    {
        $query = SubscriptionPayment::verified()
            ->when($from, fn ($q) => $q->where('verified_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('verified_at', '<=', $to));

        if (app(PaymentGatewayService::class)->isProduction()) {
            $query->whereDoesntHave('mpesaTransaction', fn ($q) => $q->where('environment', 'sandbox'));
        }

        return (float) $query->sum('amount');
    }

    public function historyFor(int $landlordId)
    {
        return SubscriptionPayment::where('user_id', $landlordId)->latest()->get();
    }

    /**
     * Verified advance payments whose covered period hasn't started yet —
     * the population Stage 3-9 item 5/11 needs an admin to be able to see
     * and resolve, e.g. if enforcement is later cancelled entirely (no
     * auto-refund exists; these need a human decision). Computed on read
     * rather than a stored flag — nothing here is ever silently mutated.
     */
    public function pendingAdvancePayments()
    {
        return SubscriptionPayment::verified()
            ->whereDate('period_start', '>', Carbon::today())
            ->with(['user', 'plan'])
            ->latest('verified_at')
            ->get();
    }

    // --- Upgrades (Stage 8, Correction 6) ----------------------------------

    /**
     * Preview of the credit an upgrade would generate RIGHT NOW, if
     * actioned — the current open coverage period's unused value, prorated
     * by days remaining, plus the FULL value of any future, not-yet-
     * started, already-paid period. Purely a read: never writes anything,
     * never supersedes anything. upgradeNow() recomputes this fresh at
     * commit time rather than trusting a value computed earlier for
     * display.
     */
    public function proratedCreditFor(User $landlord): string
    {
        $subscription = app(SubscriptionService::class)->statusFor($landlord->id);

        return $this->previewSupersessionCredit($subscription);
    }

    private function previewSupersessionCredit($subscription): string
    {
        $credit = '0';
        $current = $subscription->currentCoveragePeriod();

        if ($current && $current->amount_paid !== null && $current->period_end) {
            $totalDays = max(1, (int) $current->period_start->diffInDays($current->period_end));
            $remainingDays = max(0, min($totalDays, (int) Carbon::today()->diffInDays($current->period_end)));

            if ($remainingDays > 0) {
                $fraction = Money::div((string) $remainingDays, (string) $totalDays);
                $credit = Money::add($credit, Money::mul($fraction, (string) $current->amount_paid));
            }
        }

        foreach ($subscription->coveragePeriods()->futureUnsuperseded()->get() as $period) {
            if ($period->amount_paid !== null) {
                $credit = Money::add($credit, (string) $period->amount_paid);
            }
        }

        return Money::round($credit);
    }

    /**
     * Converts the landlord's current (prorated) and future (full-value)
     * already-paid coverage into ledger credit, marking each superseded —
     * never deleted, always auditable. Called only from
     * activateSubscriptionFor() for a payment flagged is_upgrade, i.e.
     * only once that payment is genuinely confirmed (Correction 6 /
     * Safeguard 7) — recomputes fresh from live state rather than reusing
     * upgradeNow()'s own earlier preview, since real time may have passed
     * between request and confirmation.
     */
    private function supersedeAndCreditExistingCoverage(LandlordSubscription $subscription, SubscriptionPayment $upgradePayment): void
    {
        $idempotencyKey = "upgrade_proration:{$upgradePayment->id}";

        // Already applied (e.g. a retried activation) — never supersede twice.
        if (\App\Models\SubscriptionCreditEntry::where('idempotency_key', $idempotencyKey)->exists()) {
            return;
        }

        $credit = $this->previewSupersessionCredit($subscription);

        $current = $subscription->currentCoveragePeriod();
        if ($current) {
            $current->update(['superseded_at' => now()]);
        }

        $subscription->coveragePeriods()->futureUnsuperseded()->get()->each(
            fn (SubscriptionCoveragePeriod $period) => $period->update(['superseded_at' => now()])
        );

        if (Money::compare($credit, '0') > 0) {
            app(CreditLedgerService::class)->credit(
                $subscription->user_id,
                $credit,
                'upgrade_proration',
                $idempotencyKey,
                paymentId: $upgradePayment->id,
                description: "Unused value from previous plan converted to credit for upgrade to {$upgradePayment->quoted_plan_name}",
                createdBy: $upgradePayment->verified_by,
            );
        }
    }

    /**
     * The landlord/admin-triggered "upgrade now" action — immediate tier
     * switch, funded first by existing + newly-generated credit, with any
     * shortfall collected via a normal payment request. If credit alone
     * covers the full cost, everything (supersession, crediting, debiting,
     * activation) happens here, now, in one transaction — nothing is
     * deferred because nothing is still pending. If a payment is required
     * for the remainder, supersession/crediting is deliberately NOT done
     * here; it happens inside activateSubscriptionFor() once that payment
     * is confirmed (see is_upgrade), so a failed/cancelled payment leaves
     * the landlord's existing coverage completely untouched.
     *
     * @return array{payment: ?SubscriptionPayment, credit_applied: string, requires_payment: bool}
     */
    public function upgradeNow(User $landlord, SubscriptionPlan $newPlan, User $actor): array
    {
        return DB::transaction(function () use ($landlord, $newPlan, $actor) {
            // Lock ordering per the capacity/financial-write convention
            // used throughout — User row first, before any other write for
            // this landlord — so a concurrent upgrade/downgrade for the
            // same landlord can't interleave with this one.
            User::where('id', $landlord->id)->lockForUpdate()->first();

            $subscriptions = app(SubscriptionService::class);
            $subscription = $subscriptions->statusFor($landlord->id);

            if ($subscription->hasPendingPlanChange()) {
                throw new InvalidArgumentException('A plan change is already scheduled for this subscription — cancel it before starting a new upgrade.');
            }

            $ledger = app(CreditLedgerService::class);
            $existingBalance = $ledger->balance($landlord->id);
            $previewProration = $this->previewSupersessionCredit($subscription);

            $tier = $newPlan->tier;
            $revision = $tier?->currentRevision;
            $quotedLimits = $revision?->limits() ?? $tier?->limits();
            $quotedFeatures = $revision?->features_snapshot ?? $tier?->features ?? [];

            $cost = Money::round((string) $newPlan->price);
            $availableNow = Money::add($existingBalance, $previewProration);

            // Deliberately NOT computeSchedule() — that method stacks a new
            // period after an existing open one (the renewal/advance-
            // purchase idiom). An upgrade replaces the current period
            // outright, effective today, which is exactly what
            // supersedeAndCreditExistingCoverage[ForUpgradeNow]() assumes
            // when it marks the old period(s) superseded.
            if (Money::compare($availableNow, $cost) >= 0) {
                // Fully covered — nothing need wait for a payment, so do
                // the whole thing now: realize the proration as real
                // credit, debit the cost, activate immediately.
                $this->supersedeAndCreditExistingCoverageForUpgradeNow($subscription, $landlord, $newPlan);

                $creditEntryKey = 'upgrade_apply_credit:now:'.Str::uuid();
                $ledger->debit($landlord->id, $cost, 'upgrade', $creditEntryKey, description: "Applied to upgrade to {$newPlan->name}", createdBy: $actor->id);

                $periodStart = Carbon::today();
                $periodEnd = $this->addCalendarMonths($periodStart, $newPlan->periodMonths());

                $subscription->update([
                    'subscription_plan_id' => $newPlan->id,
                    'status' => 'active',
                    'current_period_start' => $periodStart,
                    'current_period_end' => $periodEnd,
                    'grace_period_ends_at' => null,
                    'activated_at' => now(),
                ]);

                SubscriptionCoveragePeriod::create([
                    'user_id' => $landlord->id,
                    'landlord_subscription_id' => $subscription->id,
                    'subscription_payment_id' => null,
                    'plan_id' => $newPlan->id,
                    'plan_tier_id' => $tier?->id,
                    'plan_tier_revision_id' => $revision?->id,
                    'source' => 'upgrade',
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd,
                    'amount_paid' => $cost,
                    'currency' => $newPlan->currency,
                    'plan_name_snapshot' => $newPlan->name,
                    'price_snapshot' => $newPlan->price,
                    'tier_limits_snapshot' => $quotedLimits !== null ? [...$quotedLimits, 'features' => $quotedFeatures] : null,
                    'created_by' => $actor->id,
                ]);

                return ['payment' => null, 'credit_applied' => $cost, 'requires_payment' => false];
            }

            // Credit alone isn't enough — only the EXISTING, already-
            // realized balance is applied to the quote; the not-yet-
            // realized proration is left untouched until this payment is
            // actually confirmed (is_upgrade below).
            $creditApplied = Money::floorAtZero($existingBalance);
            $creditApplied = Money::compare($creditApplied, $cost) > 0 ? $cost : $creditApplied;
            $remainingDue = Money::floorAtZero(Money::sub($cost, $creditApplied));

            $periodStart = Carbon::today();
            $periodEnd = $this->addCalendarMonths($periodStart, $newPlan->periodMonths());

            $payment = SubscriptionPayment::create([
                'user_id' => $landlord->id,
                'subscription_plan_id' => $newPlan->id,
                'reference' => $this->generateReference(),
                'amount' => $remainingDue,
                'currency' => $newPlan->currency,
                'status' => 'pending_submission',
                'payment_method' => 'mpesa_manual',
                'gateway' => 'mpesa',
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'quoted_plan_tier_id' => $tier?->id,
                'quoted_plan_tier_revision_id' => $revision?->id,
                'quoted_plan_name' => $newPlan->name,
                'quoted_price' => $newPlan->price,
                'quoted_discount_percent' => $newPlan->discount_percent,
                'quoted_tier_limits' => $quotedLimits,
                'quoted_features' => $quotedFeatures,
                'quoted_period_start' => $periodStart,
                'quoted_period_end' => $periodEnd,
                'credit_applied' => $creditApplied,
                'final_amount_payable' => $remainingDue,
                'quotation_expires_at' => now()->addHours(self::QUOTATION_VALIDITY_HOURS),
                'is_upgrade' => true,
            ]);

            return ['payment' => $payment, 'credit_applied' => $creditApplied, 'requires_payment' => true];
        });
    }

    /**
     * Same supersession as supersedeAndCreditExistingCoverage(), for the
     * "fully covered by credit, activate immediately" branch of
     * upgradeNow() — no SubscriptionPayment row exists yet to key the
     * idempotency off, so a UUID-based key is used instead (this branch
     * runs exactly once, synchronously, inside upgradeNow()'s own
     * transaction — there is no retried-callback scenario to guard against
     * here the way there is for the payment-confirmation path).
     */
    private function supersedeAndCreditExistingCoverageForUpgradeNow($subscription, User $landlord, SubscriptionPlan $newPlan): void
    {
        $credit = $this->previewSupersessionCredit($subscription);

        $current = $subscription->currentCoveragePeriod();
        if ($current) {
            $current->update(['superseded_at' => now()]);
        }

        $subscription->coveragePeriods()->futureUnsuperseded()->get()->each(
            fn (SubscriptionCoveragePeriod $period) => $period->update(['superseded_at' => now()])
        );

        if (Money::compare($credit, '0') > 0) {
            app(CreditLedgerService::class)->credit(
                $landlord->id,
                $credit,
                'upgrade_proration',
                'upgrade_proration:now:'.Str::uuid(),
                description: "Unused value from previous plan converted to credit for upgrade to {$newPlan->name}",
                createdBy: $landlord->id,
            );
        }
    }
}
