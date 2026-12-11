<?php

namespace App\Livewire\Landlord\Subscription;

use App\Models\MpesaTransaction;
use App\Models\PlanTier;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Services\CreditLedgerService;
use App\Services\FeatureEntitlementService;
use App\Services\LandlordCapacityService;
use App\Services\SubscriptionPaymentService;
use App\Services\SubscriptionService;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use RuntimeException;

/**
 * UX/presentation redesign (targeted — the subscription architecture
 * itself, built earlier this engagement, is untouched): groups the
 * catalogue's (tier x billing period) SKUs into one card per PlanTier with
 * a shared billing-frequency selector, rather than one card per SKU, and
 * organizes the page into Overview / Plans & Pricing / Billing History
 * tabs. Every displayed price/limit/feature/recommendation/action is
 * computed here from the real subscription services on each render —
 * nothing commercial is hardcoded into Blade.
 */
#[Layout('layouts.admin')]
class Index extends Component
{
    use WithPagination;

    public string $activeTab = 'overview';

    public string $billingPeriod = 'monthly';

    public bool $showFeatureComparison = false;

    public string $billingStatusFilter = 'all';

    /** Which plan the landlord has picked but not yet committed a payment method for — the checkout review step, never itself creates a payment request. */
    public ?int $selectedPlanId = null;

    public ?int $submittingPaymentId = null;

    public string $mpesaReceipt = '';

    public string $stkPhone = '';

    // Only ever set server-side by payViaStkPush() below, against the
    // transaction it creates there and nowhere else — #[Locked] refuses
    // any client-sent update outright, mirroring PayRent/PayDeposit's own
    // Phase 4 Finding 1 fix. checkStatus() additionally re-scopes to this
    // landlord's own transactions rather than trusting the id alone.
    #[Locked]
    public ?int $pendingTransactionId = null;

    private const BILLING_PERIODS = ['monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'semi_annual' => 'Every 6 months', 'annual' => 'Annual'];

    public function mount(): void
    {
        abort_unless(Auth::user()->hasRole('landlord'), 403);
        $this->stkPhone = (string) (Auth::user()->phone ?? '');
    }

    public function setBillingPeriod(string $period): void
    {
        if (array_key_exists($period, self::BILLING_PERIODS)) {
            $this->billingPeriod = $period;
        }
    }

    public function toggleFeatureComparison(): void
    {
        $this->showFeatureComparison = ! $this->showFeatureComparison;
    }

    public function updatedBillingStatusFilter(): void
    {
        $this->resetPage();
    }

    // --- Existing checkout flow (unchanged behavior — Stage 3-9 item 3) ---

    public function selectPlan(int $planId): void
    {
        $this->selectedPlanId = SubscriptionPlan::active()->findOrFail($planId)->id;
        $this->activeTab = 'plans';
    }

    public function cancelPlanSelection(): void
    {
        $this->selectedPlanId = null;
    }

    public function requestPlan(int $planId): void
    {
        $plan = SubscriptionPlan::findOrFail($planId);

        try {
            app(SubscriptionPaymentService::class)->createPaymentRequest(Auth::user(), $plan);
            session()->flash('status', 'Payment request created — follow the instructions below to pay, then submit your M-Pesa code.');
            $this->selectedPlanId = null;
        } catch (InvalidArgumentException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    /** Cancelling a still-unpaid request (Stage 3-9 item 12) — never possible once a reference has been submitted, since that's awaiting a real admin decision. */
    public function cancelPaymentRequest(int $paymentId): void
    {
        $payment = SubscriptionPayment::where('user_id', Auth::id())->findOrFail($paymentId);

        try {
            app(SubscriptionPaymentService::class)->cancelPaymentRequest($payment, Auth::user());
            session()->flash('status', 'Payment request cancelled.');
        } catch (RuntimeException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function startSubmitReference(int $paymentId): void
    {
        $this->submittingPaymentId = $paymentId;
        $this->mpesaReceipt = '';
    }

    public function submitReference(): void
    {
        $this->validate(['mpesaReceipt' => ['required', 'string', 'max:40']]);

        $payment = SubscriptionPayment::where('user_id', Auth::id())->findOrFail($this->submittingPaymentId);

        try {
            app(SubscriptionPaymentService::class)->submitTransactionReference($payment, $this->mpesaReceipt, Auth::user());
            session()->flash('status', 'Thank you — your payment reference has been submitted and is awaiting verification by an administrator.');
            $this->reset(['submittingPaymentId', 'mpesaReceipt']);
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->addError('mpesaReceipt', $e->getMessage());
        }
    }

    /**
     * Same initiate/poll shape as SmsWallet::topUp()/checkStatus() — a
     * fixed single destination (the subscription Paybill), no landlord-
     * direct-vs-platform branching the way tenant rent payments have.
     * requestPlan() above (manual entry) and this are two independent,
     * parallel ways to pay for the same plan — picking one doesn't
     * preclude the other.
     */
    public function payViaStkPush(int $planId): void
    {
        $this->activeTab = 'plans';
        $plan = SubscriptionPlan::findOrFail($planId);

        $data = $this->validate(['stkPhone' => ['required', 'string', 'regex:/^(?:0|\+?254)?7\d{8}$|^(?:0|\+?254)?1\d{8}$/']]);

        try {
            $response = app(SubscriptionPaymentService::class)->initiateStkPaymentRequest(Auth::user(), $plan, $data['stkPhone']);
        } catch (RuntimeException|InvalidArgumentException $e) {
            $this->addError('stkPhone', $e->getMessage());

            return;
        }

        $transaction = MpesaTransaction::where('checkout_request_id', $response['CheckoutRequestID'] ?? null)->latest()->first();
        $this->pendingTransactionId = $transaction?->id;
        $this->selectedPlanId = null;
    }

    /** Re-scoped to this landlord's own transactions — never trusts $pendingTransactionId alone, same reasoning as PayRent::ownPendingTransaction(). */
    private function ownPendingTransaction(): ?MpesaTransaction
    {
        if (! $this->pendingTransactionId) {
            return null;
        }

        return MpesaTransaction::where('landlord_id', Auth::id())
            ->where('purpose', 'subscription_payment')
            ->find($this->pendingTransactionId);
    }

    public function checkStatus(): void
    {
        $transaction = $this->ownPendingTransaction();

        if (! $transaction) {
            $this->pendingTransactionId = null;

            return;
        }

        // Same 3-minute client-side give-up as PayRent/PayDeposit/SmsWallet
        // — never writes a terminal status Safaricom itself hasn't reported.
        if ($transaction->status === 'pending' && $transaction->created_at->lt(now()->subMinutes(3))) {
            $transaction->update(['status' => 'timeout']);
        }
    }

    public function tryAgainStk(): void
    {
        $this->pendingTransactionId = null;
        $this->resetErrorBag();
    }

    /** A receipt is proof of a VERIFIED payment — never generated for pending/submitted/rejected rows (Stage 3-9 item 9). */
    public function downloadReceipt(int $paymentId)
    {
        $payment = SubscriptionPayment::where('user_id', Auth::id())
            ->where('status', 'verified')
            ->with(['user', 'plan'])
            ->findOrFail($paymentId);

        $pdf = Pdf::loadView('subscription.receipt', ['payment' => $payment]);

        return response()->streamDownload(
            fn () => print ($pdf->output()),
            'subscription-receipt-'.$payment->id.'.pdf'
        );
    }

    // --- New: Free / upgrade / downgrade / period-change actions ----------

    public function chooseFree(): void
    {
        try {
            app(SubscriptionService::class)->activateFreeTier(Auth::user(), Auth::user());
            session()->flash('status', 'You are now on the Free plan.');
        } catch (InvalidArgumentException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function upgradeToPlan(int $planId): void
    {
        $plan = SubscriptionPlan::active()->findOrFail($planId);

        try {
            $result = app(SubscriptionPaymentService::class)->upgradeNow(Auth::user(), $plan, Auth::user());

            session()->flash('status', $result['requires_payment']
                ? 'Upgrade started — pay the remaining balance below to activate '.$plan->name.'.'
                : 'Upgraded to '.$plan->name.' — your new plan is active now.');
        } catch (InvalidArgumentException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function scheduleDowngradeToPlan(int $planId): void
    {
        $plan = SubscriptionPlan::active()->findOrFail($planId);

        try {
            app(SubscriptionService::class)->scheduleDowngrade(Auth::id(), $plan, Auth::user());
            session()->flash('status', 'Downgrade to '.$plan->name.' scheduled — it will take effect once your current paid period ends.');
        } catch (InvalidArgumentException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function schedulePeriodChangeToPlan(int $planId): void
    {
        $plan = SubscriptionPlan::active()->findOrFail($planId);

        try {
            app(SubscriptionService::class)->schedulePeriodChange(Auth::id(), $plan, Auth::user());
            session()->flash('status', 'Billing frequency change to '.$plan->name.' scheduled for your next renewal.');
        } catch (InvalidArgumentException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function cancelScheduledChange(): void
    {
        app(SubscriptionService::class)->cancelScheduledPlanChange(Auth::id());
        session()->flash('status', 'Scheduled plan change cancelled.');
    }

    // --- View-model builders ------------------------------------------------

    /**
     * One row per visible PlanTier (public tiers + this landlord's own
     * private custom tier, if any) in tier order — never one row per
     * (tier x period) SKU. $plan is this tier's SKU for the currently
     * selected billing period (null if the tier has no active SKU for it
     * — Free never varies by period at all).
     */
    private function tierCards(int $landlordId, array $status, array $usage, bool $advancePaymentsEnabled): array
    {
        $tiers = PlanTier::active()->visibleTo($landlordId)->orderBy('sort_order')->get();
        $labels = FeatureEntitlementService::tierGateableLabels();
        $subscription = $status['subscription'];

        // "Current" means genuinely entitled right now — a subscription
        // row with a future current_period_start (an advance purchase) is
        // never the landlord's current tier, only their upcoming one.
        $currentTierId = $status['is_entitled'] ? $subscription?->plan?->plan_tier_id : null;

        // One pending-change concept, two sources: an advance purchase
        // (the subscription row itself is the future plan, not yet
        // started) or a scheduled downgrade/period change on an otherwise
        // active subscription (pending_plan_id). Both are mutually
        // exclusive with each other and with $currentTierId pointing to
        // the SAME tier, by construction.
        $upcomingTierId = null;
        $upcomingReason = null;

        if ($status['is_advance_scheduled']) {
            $upcomingTierId = $subscription?->plan?->plan_tier_id;
            $upcomingReason = 'Scheduled to begin '.$subscription->current_period_start->format('d M Y').'.';
        } elseif ($subscription?->hasPendingPlanChange()) {
            $upcomingTierId = $subscription->pendingPlan?->plan_tier_id;
            $upcomingReason = ($subscription->pending_change_type === 'downgrade' ? 'Scheduled downgrade effective ' : 'Scheduled billing change effective ').$subscription->pending_change_effective_at->format('d M Y').'.';
        }

        $previousFeatures = [];
        $previousTierName = null;
        $cards = [];

        foreach ($tiers as $tier) {
            $revision = $tier->currentRevision;
            $limits = $revision?->limits() ?? $tier->limits();
            $features = $revision?->features_snapshot ?? $tier->features ?? [];

            $plansByPeriod = SubscriptionPlan::where('plan_tier_id', $tier->id)->where('is_active', true)->get()->keyBy('billing_period');
            $isFree = $tier->key === 'free';
            $period = $isFree ? 'monthly' : $this->billingPeriod;
            $plan = $plansByPeriod->get($period);

            $monthlyPlan = $plansByPeriod->get('monthly');
            $effectiveMonthly = null;
            $savings = null;

            if ($plan && $monthlyPlan && $plan->billing_period !== 'monthly') {
                $months = $plan->periodMonths();
                $effectiveMonthly = Money::round(Money::div((string) $plan->price, (string) $months));
                $fullPriceAtMonthlyRate = Money::round(Money::mul((string) $monthlyPlan->price, (string) $months));
                $savings = Money::round(Money::sub($fullPriceAtMonthlyRate, (string) $plan->price));

                if (Money::compare($savings, '0') <= 0) {
                    $savings = null;
                }
            }

            $newFeatureKeys = $previousTierName !== null && empty(array_diff($previousFeatures, $features))
                ? array_diff($features, $previousFeatures)
                : $features;
            $inheritsFrom = ($previousTierName !== null && empty(array_diff($previousFeatures, $features))) ? $previousTierName : null;

            $benefitLabels = array_values(array_filter(array_map(fn ($key) => $labels[$key] ?? null, $newFeatureKeys)));

            if ($inheritsFrom && empty($benefitLabels)) {
                // Same feature set as the previous tier — differentiated by capacity alone (e.g. Growth vs Basic).
                $benefitLabels[] = 'Larger property and unit capacity';
            }

            $cards[] = [
                'tier' => $tier,
                'plan' => $plan,
                'is_free' => $isFree,
                'is_custom' => $tier->is_custom,
                'is_enterprise_no_sku' => $plansByPeriod->isEmpty() && ! $isFree,
                'limits' => $limits,
                // The generic 'enterprise' placeholder ships with null
                // (undetermined) limits by design, since its real capacity
                // is negotiated per landlord — never show that as a literal
                // "Unlimited" promise. A genuine custom tier with explicit
                // numeric limits (createCustomTierFor()) still shows real
                // numbers via $limits above, untouched by this.
                'capacity_note' => ($tier->key === 'enterprise' && $limits['properties_limit'] === null && $limits['units_limit'] === null && $limits['team_seats_limit'] === null)
                    ? 'Custom capacity — contact us for details.'
                    : null,
                'properties_phrase' => $this->countPhrase($limits['properties_limit'], 'property', 'properties'),
                'units_phrase' => $this->countPhrase($limits['units_limit'], 'unit', 'units'),
                'team_seats_phrase' => $limits['team_seats_limit'] === null
                    ? 'Unlimited team seats'
                    : $limits['team_seats_limit'].' additional team seat'.($limits['team_seats_limit'] === 1 ? '' : 's'),
                'inherits_from' => $inheritsFrom,
                'benefits' => $benefitLabels,
                'effective_monthly' => $effectiveMonthly,
                'savings' => $savings,
                'fits_usage' => $this->tierFitsUsage($limits, $usage),
                'is_current' => $currentTierId === $tier->id,
                'is_upcoming' => $upcomingTierId === $tier->id,
                'action' => $this->actionFor($tier, $plan, $status, $usage, $limits, $currentTierId, $advancePaymentsEnabled, $upcomingTierId, $upcomingReason),
            ];

            $previousFeatures = $features;
            $previousTierName = $tier->name;
        }

        return $cards;
    }

    /** @return array{type: string, label: string, disabled: bool, reason: ?string} */
    private function actionFor(PlanTier $tier, ?SubscriptionPlan $plan, array $status, array $usage, array $limits, ?int $currentTierId, bool $advancePaymentsEnabled, ?int $upcomingTierId, ?string $upcomingReason): array
    {
        $fits = $this->tierFitsUsage($limits, $usage);
        $subscription = $status['subscription'];

        if ($tier->is_custom || ($tier->key === 'enterprise' && ! $plan)) {
            return ['type' => 'contact', 'label' => 'Contact Us', 'disabled' => false, 'reason' => null];
        }

        // An advance purchase or a scheduled downgrade/period change
        // already exists — surface it as a distinct "Upcoming Plan"
        // rather than conflating it with "Current Plan", and block any
        // further change until it's cancelled (the backend itself
        // refuses a second one — see hasPendingPlanChange() and the
        // is_advance_scheduled guard in SubscriptionPaymentService).
        if ($upcomingTierId === $tier->id) {
            return ['type' => 'upcoming', 'label' => 'Upcoming Plan', 'disabled' => true, 'reason' => $upcomingReason];
        }

        $blockedByOtherPendingChange = $upcomingTierId !== null && ! ($currentTierId === $tier->id && $status['is_entitled']);

        if ($tier->key === 'free') {
            if ($status['is_entitled'] && $currentTierId === $tier->id) {
                return ['type' => 'current', 'label' => 'Current Plan', 'disabled' => true, 'reason' => null];
            }

            if ($blockedByOtherPendingChange) {
                return ['type' => 'locked', 'label' => 'Choose Free', 'disabled' => true, 'reason' => 'Cancel your scheduled plan change on the Overview tab first.'];
            }

            // Switching an already-paid, still-covered landlord straight
            // to Free has no scheduling/credit mechanism behind it (Free
            // never enters the payment/credit pipeline at all) — offering
            // it here would silently discard their remaining paid value.
            if ($status['is_entitled'] && $currentTierId !== null) {
                return ['type' => 'locked', 'label' => 'Choose Free', 'disabled' => true, 'reason' => 'You have an active paid plan with remaining coverage. Contact support if you need to switch to Free early.'];
            }

            return $fits
                ? ['type' => 'free', 'label' => 'Choose Free', 'disabled' => false, 'reason' => null]
                : ['type' => 'free', 'label' => 'Choose Free', 'disabled' => true, 'reason' => "Your current usage exceeds Free's capacity."];
        }

        if (! $plan) {
            return ['type' => 'unavailable', 'label' => 'Not Available', 'disabled' => true, 'reason' => 'Not available for this billing frequency.'];
        }

        if ($blockedByOtherPendingChange) {
            return ['type' => 'locked', 'label' => 'Not Available', 'disabled' => true, 'reason' => 'Cancel your scheduled plan change on the Overview tab first.'];
        }

        if (! $fits) {
            return ['type' => 'unfit', 'label' => 'Upgrade Required', 'disabled' => true, 'reason' => 'Your current usage exceeds this plan\'s capacity.'];
        }

        if ($status['mode'] === SubscriptionService::MODE_FREE_ACCESS) {
            return ['type' => 'not_required', 'label' => 'Not Required Right Now', 'disabled' => true, 'reason' => 'Subscription is not required while the platform is free to use.'];
        }

        if ($status['is_entitled'] && $currentTierId === $tier->id) {
            return $subscription?->plan_id === $plan->id
                ? ['type' => 'current', 'label' => 'Current Plan', 'disabled' => true, 'reason' => null]
                : ['type' => 'change_period', 'label' => 'Change Billing Frequency', 'disabled' => false, 'reason' => null];
        }

        if ($status['is_entitled'] && $currentTierId !== null) {
            $currentSortOrder = PlanTier::find($currentTierId)?->sort_order ?? 0;

            return $tier->sort_order > $currentSortOrder
                ? ['type' => 'upgrade', 'label' => 'Upgrade Plan', 'disabled' => false, 'reason' => null]
                : ['type' => 'downgrade', 'label' => 'Schedule Downgrade', 'disabled' => false, 'reason' => null];
        }

        if ($status['mode'] === SubscriptionService::MODE_NOTICE_PERIOD && ! $status['is_advance_scheduled']) {
            if (! $advancePaymentsEnabled) {
                return ['type' => 'advance_unavailable', 'label' => 'Subscribe in Advance', 'disabled' => true, 'reason' => 'Advance payment is not yet available during the notice period — check back soon.'];
            }

            return ['type' => 'advance', 'label' => 'Subscribe in Advance', 'disabled' => false, 'reason' => null];
        }

        $isRenewal = $subscription?->plan?->plan_tier_id === $tier->id;

        return $isRenewal
            ? ['type' => 'renew', 'label' => 'Renew Plan', 'disabled' => false, 'reason' => null]
            : ['type' => 'subscribe', 'label' => 'Choose Plan', 'disabled' => false, 'reason' => null];
    }

    private function countPhrase(?int $limit, string $singular, string $plural): string
    {
        if ($limit === null) {
            return 'Unlimited '.$plural;
        }

        return 'Up to '.$limit.' '.($limit === 1 ? $singular : $plural);
    }

    /** @param array{properties_limit: ?int, units_limit: ?int, team_seats_limit: ?int, tenancies_limit: ?int} $limits */
    private function tierFitsUsage(array $limits, array $usage): bool
    {
        $map = ['properties_limit' => 'properties', 'units_limit' => 'units', 'team_seats_limit' => 'team_seats', 'tenancies_limit' => 'tenancies'];

        foreach ($map as $limitKey => $usageKey) {
            $limit = $limits[$limitKey] ?? null;

            if ($limit !== null && ($usage[$usageKey] ?? 0) > $limit) {
                return false;
            }
        }

        return true;
    }

    /** The lowest-priced (monthly) public tier that fits the landlord's actual current usage — never hardcoded. */
    private function recommendedTier(array $usage): ?PlanTier
    {
        return PlanTier::active()->where('is_custom', false)->orderBy('sort_order')->get()
            ->first(fn (PlanTier $tier) => $this->tierFitsUsage($tier->currentRevision?->limits() ?? $tier->limits(), $usage));
    }

    /** @return array<int, array{category: string, label: string, values: array<int, bool>}> */
    private function featureComparisonRows(Collection $tiers): array
    {
        $categories = [
            'contracts.templates' => 'Contract management',
            'sms.automated_reminders' => 'Automation',
            'utilities.manage' => 'Utilities',
            'tax_reporting.access' => 'Reporting & analytics',
            'maintenance.work_orders' => 'Maintenance',
            'vendor_management' => 'Maintenance',
            'maintenance.preventive_schedules' => 'Maintenance',
            'reports.advanced' => 'Reporting & analytics',
            'analytics.advanced' => 'Reporting & analytics',
            'support.priority' => 'Support',
        ];

        $labels = FeatureEntitlementService::tierGateableLabels();
        $rows = [];

        foreach ($labels as $key => $label) {
            $rows[] = [
                'category' => $categories[$key] ?? 'Other',
                'label' => $label,
                'values' => $tiers->map(function (PlanTier $tier) use ($key) {
                    $features = $tier->currentRevision?->features_snapshot ?? $tier->features ?? [];

                    return in_array($key, $features, true);
                })->all(),
            ];
        }

        return $rows;
    }

    /**
     * Reads the landlord's state entirely through
     * SubscriptionService::effectiveStatusFor() — the single reusable
     * entitlement computation also used by the dashboard banner and the
     * admin landlord-overview table (item 7: never duplicate this logic
     * in Blade/Livewire). This view only ever branches on what that
     * method already decided, never re-derives it.
     */
    public function render()
    {
        $landlordId = Auth::id();
        $subscriptions = app(SubscriptionService::class);
        $payments = app(SubscriptionPaymentService::class);
        $status = $subscriptions->effectiveStatusFor($landlordId);
        $pendingPayment = $status['pending_payment'];

        $usage = app(LandlordCapacityService::class)->usage($landlordId);
        $limits = app(LandlordCapacityService::class)->limits($landlordId);
        $tiers = PlanTier::active()->visibleTo($landlordId)->orderBy('sort_order')->get();

        return view('livewire.landlord.subscription.index', [
            'status' => $status,
            'plans' => SubscriptionPlan::active()->orderBy('price')->get(),
            'selectedPlan' => $this->selectedPlanId ? SubscriptionPlan::active()->find($this->selectedPlanId) : null,
            'billingHistory' => SubscriptionPayment::where('user_id', $landlordId)
                ->when($this->billingStatusFilter !== 'all', fn ($q) => $q->where('status', $this->billingStatusFilter))
                ->with('plan')
                ->latest()
                ->paginate(10),
            // Composed live from THIS specific payment request's own
            // reference/amount — never shown without a real request behind
            // it (Stage 3-9 item 3).
            'paymentInstructions' => $pendingPayment ? $payments->paymentInstructionsFor($pendingPayment) : null,
            'enforcementDate' => $subscriptions->enforcementDate(),
            'remainingNoticeDays' => $subscriptions->enforcementDate()
                ? max(0, (int) now()->startOfDay()->diffInDays($subscriptions->enforcementDate()->copy()->startOfDay(), false))
                : null,
            'noticeAnnouncement' => $subscriptions->noticeAnnouncement(),
            'activeRestrictionLabels' => array_map(
                fn ($key) => FeatureEntitlementService::restrictableFeatures()[$key] ?? $key,
                app(FeatureEntitlementService::class)->activeRestrictions(),
            ),
            'stkPushConfigured' => $payments->stkPushConfigured(),
            'manualPaymentAvailable' => $payments->paybillConfigured(),
            'advancePaymentsEnabled' => $payments->advancePaymentsEnabled(),
            'paymentsEnabled' => $payments->paymentsEnabled(),
            'gatewayReadiness' => app(\App\Services\PaymentGatewayService::class)->readinessState(),
            'pendingTransaction' => $this->ownPendingTransaction(),

            // --- New view-model data for the redesigned page ---
            'billingPeriods' => self::BILLING_PERIODS,
            'usage' => $usage,
            'limits' => $limits,
            'tierCards' => $this->tierCards($landlordId, $status, $usage, $payments->advancePaymentsEnabled()),
            'recommendedTier' => $this->recommendedTier($usage),
            'featureComparisonRows' => collect($this->featureComparisonRows($tiers)),
            'creditBalance' => app(CreditLedgerService::class)->balance($landlordId),
            'canActivateFree' => $subscriptions->canActivateFreeTier($landlordId),
        ]);
    }
}
