<?php

namespace App\Livewire\Admin\Subscriptions;

use App\Models\Announcement;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\AnnouncementService;
use App\Services\FeatureEntitlementService;
use App\Services\SubscriptionPaymentService;
use App\Services\SubscriptionService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use RuntimeException;

#[Layout('layouts.admin')]
class Index extends Component
{
    use WithPagination;

    #[Url]
    public string $tab = 'overview';

    // --- Plans ---

    /**
     * Admin UX convenience only — these are plain scaffolding for the
     * existing $planName/$planBillingPeriod/$planDescription fields above,
     * not a new data concept. No price is ever included: the spec has
     * repeatedly said never to hardcode a subscription price, so price
     * always starts blank and is only ever saved when the admin types one
     * in and hits Save Plan. Picking "other" just clears back to the
     * plain blank form exactly like startPlan() already does.
     *
     * @var array<string, array{name: string, billing_period: string, description: string}>
     */
    private const PLAN_TEMPLATES = [
        'basic_monthly' => ['name' => 'Basic', 'billing_period' => 'monthly', 'description' => 'Core features for a landlord getting started, billed monthly.'],
        'standard_monthly' => ['name' => 'Standard', 'billing_period' => 'monthly', 'description' => 'Full feature access for an active portfolio, billed monthly.'],
        'standard_quarterly' => ['name' => 'Standard', 'billing_period' => 'quarterly', 'description' => 'Full feature access for an active portfolio, billed every three months.'],
        'premium_annual' => ['name' => 'Premium', 'billing_period' => 'annual', 'description' => 'Full feature access with priority support, billed annually.'],
    ];

    public string $planTemplate = '';

    public ?int $editingPlanId = null;

    public string $planName = '';

    public string $planBillingPeriod = 'monthly';

    public string $planPrice = '';

    public bool $planIsActive = true;

    public string $planDescription = '';

    // --- Payment verification ---
    public ?int $rejectingPaymentId = null;

    public string $rejectionReason = '';

    // --- Configuration --- Paybill shortcode/passkey/callback secret live
    // ONLY under Admin > Settings > Payments now (Stage 1-2 item 1/7) — this
    // tab shows a read-only summary of that centralized config plus a link,
    // and owns only subscription-specific controls (toggles, grace period,
    // reminders).
    public bool $paymentsEnabled = true;

    public bool $advancePaymentsEnabled = false;

    public string $graceDays = '7';

    public string $reminderDaysBefore = '30,14,7,1';

    /** @var string[] */
    public array $activeRestrictions = [];

    // --- Enforcement scheduling ---
    public string $enforcementDate = '';

    // --- Subscription-introduction transition wizard ---
    public bool $showNoticeWizard = false;

    public int $wizardStep = 1;

    public string $wizardTitle = '';

    public string $wizardBody = '';

    public string $wizardEnforcementDate = '';

    public bool $wizardRequiresAcknowledgement = false;

    // --- Return-to-free-access (suspend subscription requirements) wizard
    // — reuses the exact same AnnouncementService draft/preview/publish
    // mechanics as the notice wizard above, just for the opposite
    // transition (ENFORCED -> FREE_ACCESS) and with no enforcement-date
    // step, since nothing is being scheduled.
    public bool $showReturnToFreeAccessWizard = false;

    public int $returnWizardStep = 1;

    public string $returnAnnouncementTitle = '';

    public string $returnAnnouncementBody = '';

    /**
     * Stage 3-9 item 8: `subscriptions.manage` was declared (PermissionSeeder)
     * but checked nowhere — route middleware only ever required role:admin,
     * so EVERY admin could change mode, pricing, payment config, verify
     * payments, or grant/revoke exemptions regardless of this permission.
     * Checked at every actual mutating action below, not just by hiding nav.
     *
     * Deliberately `hasPermissionTo()`, not `can()`/`Gate::allows()`: this
     * app's Gate::before() (AppServiceProvider) makes every role:admin user
     * pass every ability check unconditionally by design — a real,
     * deliberate "admin is always a super-admin" rule that this task does
     * not touch. `hasPermissionTo()` is Spatie's own direct, DB-backed
     * check (bypasses the Gate entirely), which is the only way this
     * specific permission can ever be meaningfully withheld.
     */
    private function authorizeManage(): void
    {
        abort_unless(Auth::user()->hasPermissionTo('subscriptions.manage'), 403, 'You do not have permission to manage subscriptions.');
    }

    public function mount(): void
    {
        $subscriptions = app(SubscriptionService::class);
        $payments = app(SubscriptionPaymentService::class);

        $this->paymentsEnabled = $payments->paymentsEnabled();
        $this->advancePaymentsEnabled = $payments->advancePaymentsEnabled();
        $this->graceDays = (string) $subscriptions->graceDays();
        $this->reminderDaysBefore = implode(',', $subscriptions->reminderDaysBeforeEnforcement());
        $this->activeRestrictions = app(FeatureEntitlementService::class)->activeRestrictions();
        $this->enforcementDate = $subscriptions->enforcementDate()?->toDateString() ?? '';
    }

    // --- Mode: context-aware actions only (item 4) — direct, unconditional
    // mode-setting is gone from this component on purpose; it was the root
    // cause of the invalid NOTICE_PERIOD-with-no-notice state found in
    // manual testing. Every path below either goes through the wizard
    // (which uses AnnouncementService + SubscriptionService's own guards)
    // or a narrowly-scoped action that SubscriptionService itself still
    // guards (disableEnforcement, activateEnforcementNow). ---

    /**
     * FREE_ACCESS -> "Start Subscription Notice Period". Validates the
     * required configuration exists (item 1's "Validate that the required
     * configuration exists") before even opening the wizard — a plan and a
     * configured Paybill are both things the notice itself is about to
     * announce, so neither can be missing.
     */
    public function startNoticeWizard(): void
    {
        $this->authorizeManage();

        if (app(SubscriptionService::class)->mode() !== SubscriptionService::MODE_FREE_ACCESS) {
            session()->flash('error', 'The platform is not in FREE_ACCESS — nothing to start.');

            return;
        }

        if (! SubscriptionPlan::active()->exists()) {
            session()->flash('error', 'Create at least one active subscription plan (Plans tab) before starting the notice period.');

            return;
        }

        if (! app(SubscriptionPaymentService::class)->paybillConfigured()) {
            session()->flash('error', 'Configure the subscription Paybill (Configuration tab) before starting the notice period.');

            return;
        }

        $this->showNoticeWizard = true;
        $this->wizardStep = 1;
        $this->wizardTitle = 'Kats Agencies is introducing a subscription';
        $this->wizardEnforcementDate = now()->addMonths(3)->toDateString();
        $this->wizardBody = $this->defaultNoticeBody(Carbon::parse($this->wizardEnforcementDate));
        $this->wizardRequiresAcknowledgement = false;
    }

    /**
     * Stage 3-9 item 7: the official notice must actually name the
     * enforcement date, the real plans/pricing/intervals, the relevant
     * restrictions, a plain explanation access continues during notice,
     * and a direct link to the landlord subscription page — the audit's
     * own finding was that no such link existed anywhere in the notice.
     * Still fully editable by the admin before publishing (wizard step 1);
     * this is the starting draft, not a locked template.
     */
    private function defaultNoticeBody(Carbon $enforcementDate): string
    {
        $plans = SubscriptionPlan::active()->orderBy('price')->get();
        $planLines = $plans->map(fn (SubscriptionPlan $plan) => '<li>'.e($plan->name).' — KSh '.number_format($plan->price, 2).' / '.e($plan->billing_period).'</li>')->implode('');

        $restrictions = app(FeatureEntitlementService::class)->activeRestrictions();
        $restrictionLabels = array_map(fn ($key) => FeatureEntitlementService::restrictableFeatures()[$key] ?? $key, $restrictions);
        $restrictionLines = $restrictionLabels ? '<p>Once enforcement begins, these features require an active subscription: '.e(implode(', ', $restrictionLabels)).'.</p>' : '';

        $subscriptionUrl = route('landlord.subscription.index');
        $cta = app(SubscriptionPaymentService::class)->advancePaymentsEnabled()
            ? '<p><a href="'.$subscriptionUrl.'">Subscribe in Advance</a></p>'
            : '<p><a href="'.$subscriptionUrl.'">View Subscription Plans</a></p>';

        return '<p>Kats Agencies will begin charging a subscription for continued access to some platform features, starting <strong>'.$enforcementDate->format('d F Y').'</strong>.</p>'
            .'<p>You have full, unrestricted access during this notice period — nothing changes for you today.</p>'
            .'<p>Available plans:</p><ul>'.$planLines.'</ul>'
            .$restrictionLines
            .$cta;
    }

    public function wizardNext(): void
    {
        if ($this->wizardStep === 1) {
            $this->validate([
                'wizardTitle' => ['required', 'string', 'max:255'],
                'wizardBody' => ['required', 'string'],
            ]);
        }

        $this->wizardStep = min(3, $this->wizardStep + 1);
    }

    public function wizardBack(): void
    {
        $this->wizardStep = max(1, $this->wizardStep - 1);
    }

    /** Cancelling the wizard at any point writes nothing at all — the platform stays in FREE_ACCESS exactly as it was (item 1). */
    public function cancelNoticeWizard(): void
    {
        $this->reset(['showNoticeWizard', 'wizardStep', 'wizardTitle', 'wizardBody', 'wizardEnforcementDate', 'wizardRequiresAcknowledgement']);
    }

    /**
     * The one and only write path: creates the official announcement
     * through the existing Communication Centre infrastructure
     * (AnnouncementService — no parallel announcement system), publishes
     * it, which is what actually fans out in-app + email and — via
     * AnnouncementService::publish() -> SubscriptionService::
     * recordNoticePublished() — moves the platform into NOTICE_PERIOD,
     * then schedules the admin-chosen enforcement date against the floor
     * that publish just established. Guarded against a duplicate
     * double-submission by simply checking the mode is still FREE_ACCESS
     * first — once published, it never is again, so a second click can
     * never create a second notice.
     */
    public function confirmPublishNotice(): void
    {
        $this->authorizeManage();

        $data = $this->validate([
            'wizardTitle' => ['required', 'string', 'max:255'],
            'wizardBody' => ['required', 'string'],
            'wizardEnforcementDate' => ['required', 'date', 'after:today'],
            'wizardRequiresAcknowledgement' => ['boolean'],
        ]);

        $subscriptions = app(SubscriptionService::class);

        if ($subscriptions->mode() !== SubscriptionService::MODE_FREE_ACCESS) {
            $this->cancelNoticeWizard();
            session()->flash('error', 'This has already been started — refresh and check the current state.');

            return;
        }

        $announcement = app(AnnouncementService::class)->createDraft([
            'title' => $data['wizardTitle'],
            'body' => $data['wizardBody'],
            'type' => 'pricing',
            'target_type' => 'all',
            // Required delivery for the official notice (item 1): both
            // channels, never optional, never SMS.
            'channels' => ['in_app', 'email'],
            'requires_acknowledgement' => $data['wizardRequiresAcknowledgement'],
            'is_dashboard_banner' => true,
            'starts_notice_period' => true,
            'notice_period_months' => 3,
        ], Auth::user());

        app(AnnouncementService::class)->publish($announcement, Auth::user());

        try {
            $subscriptions->scheduleEnforcement(Carbon::parse($data['wizardEnforcementDate']));
        } catch (InvalidArgumentException $e) {
            // The notice is already published (correctly) even if the
            // chosen date turns out invalid against the floor it just
            // established — never roll that back; just ask for a valid
            // date from the now-published Overview tab instead of losing
            // the notice.
            $this->cancelNoticeWizard();
            session()->flash('error', 'Notice published, but that enforcement date was invalid: '.$e->getMessage().' Set it from the Overview tab.');

            return;
        }

        $this->cancelNoticeWizard();
        session()->flash('status', 'Official subscription-introduction notice published. The platform is now in NOTICE_PERIOD.');
    }

    /** NOTICE_PERIOD -> "Postpone Enforcement", reading the same bound $enforcementDate field the Overview tab already shows. */
    public function postponeEnforcement(): void
    {
        $this->authorizeManage();
        $this->validate(['enforcementDate' => ['required', 'date']]);

        try {
            app(SubscriptionService::class)->postponeEnforcement(Carbon::parse($this->enforcementDate));
            session()->flash('status', 'Enforcement date updated.');
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->addError('enforcementDate', $e->getMessage());
        }
    }

    /** NOTICE_PERIOD -> "Cancel Transition". The published notice stays in Communication Centre history; only the mode/enforcement date revert. */
    public function cancelNoticeTransition(): void
    {
        $this->authorizeManage();

        try {
            app(SubscriptionService::class)->cancelNoticePeriodTransition();
            session()->flash('status', 'Notice-period transition cancelled — back to FREE_ACCESS. The notice stays in Communication Centre history.');
        } catch (RuntimeException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    /**
     * ENFORCED -> "Return to Free Access". Opens the confirmation +
     * editable-announcement-preview wizard rather than changing the mode
     * directly — the actual mode change (still always immediate; turning
     * restrictions off never needs the three-month notice the way turning
     * them on does) happens in confirmReturnToFreeAccess() below, once the
     * admin has reviewed the consequences and the announcement.
     */
    public function startReturnToFreeAccessWizard(): void
    {
        $this->authorizeManage();

        if (app(SubscriptionService::class)->mode() !== SubscriptionService::MODE_ENFORCED) {
            session()->flash('error', 'Subscription enforcement is not currently active — nothing to return from.');

            return;
        }

        $this->returnAnnouncementTitle = 'Subscription requirements suspended';
        $this->returnAnnouncementBody = $this->defaultReturnToFreeAccessBody();
        $this->returnWizardStep = 1;
        $this->showReturnToFreeAccessWizard = true;
    }

    /**
     * Deliberately a single shared body for every landlord (this service's
     * one-body-per-announcement architecture is not re-architected here) —
     * "each landlord's actual subscription/payment status" is satisfied by
     * directing them to their own live Subscription page (same established
     * pattern as defaultNoticeBody()'s CTA link) rather than inventing
     * per-recipient templating. No refund/credit/compensation policy is
     * stated anywhere here — unresolved prepaid arrangements are instead
     * surfaced to the admin in the wizard itself (step 1 blade, via the
     * existing pendingAdvancePayments() data already passed to this view)
     * for manual review, never auto-decided.
     */
    private function defaultReturnToFreeAccessBody(): string
    {
        $subscriptionUrl = route('landlord.subscription.index');

        return '<p>Effective <strong>'.now()->format('d F Y').'</strong>, Kats Agencies is suspending subscription requirements for continued platform access.</p>'
            .'<p>All subscription-related feature restrictions are removed immediately — no new subscription payment or renewal is currently required.</p>'
            .'<p>Your existing payment records and receipts remain fully accessible, unchanged.</p>'
            .'<p>Your SMS wallet balance remains available, and standard SMS usage charges continue to apply as before — this change only affects subscription requirements, not SMS billing.</p>'
            .'<p>If you have an existing paid or advance-paid subscription, that record is preserved exactly as it is. Your own current subscription and payment status is always visible on your <a href="'.$subscriptionUrl.'">Subscription page</a>.</p>'
            .'<p>Any future change to subscription requirements will be communicated to you in advance.</p>';
    }

    public function cancelReturnToFreeAccessWizard(): void
    {
        $this->reset(['showReturnToFreeAccessWizard', 'returnWizardStep', 'returnAnnouncementTitle', 'returnAnnouncementBody']);
    }

    public function returnWizardNext(): void
    {
        $this->validate([
            'returnAnnouncementTitle' => ['required', 'string', 'max:255'],
            'returnAnnouncementBody' => ['required', 'string'],
        ]);

        $this->returnWizardStep = 2;
    }

    public function returnWizardBack(): void
    {
        $this->returnWizardStep = 1;
    }

    /**
     * The real "stop charging subscriptions" business transition, distinct
     * from recoverToFreeAccess() below (which exists only to fix the
     * data-integrity leftover of an invalid NOTICE_PERIOD-with-no-notice
     * state and deliberately never sends anything — that stays untouched).
     *
     * Access restoration is unconditional and happens first, before the
     * announcement is even attempted — NotificationService already
     * swallows every provider-level failure internally (deliverEmail/
     * deliverSms never let a \Throwable escape), so the try/catch below
     * exists only for the unlikely case the announcement itself fails to
     * even create/publish (e.g. a DB error) — and even then, access has
     * already been restored and stays restored; the admin is simply told
     * to publish the announcement manually from Communication Centre.
     *
     * Also clears the stale scheduled-enforcement date (a pre-existing gap
     * found while building this: activateScheduledEnforcement() checks
     * only the date and delivery confirmation, never the current mode — so
     * leaving a past enforcement date in place would let the next run of
     * `subscriptions:enforce-schedule` silently re-activate ENFORCED the
     * very next day, undoing this transition with no admin action at all).
     *
     * Duplicate-prevention: the MODE_ENFORCED guard runs first and is pure
     * in-memory/Setting-table state, so a repeat or double-submitted
     * confirmation (the first of which already left ENFORCED) is a no-op
     * — never a second announcement — without adding any delay to the
     * first, legitimate call.
     */
    public function confirmReturnToFreeAccess(): void
    {
        $this->authorizeManage();

        $data = $this->validate([
            'returnAnnouncementTitle' => ['required', 'string', 'max:255'],
            'returnAnnouncementBody' => ['required', 'string'],
        ]);

        $subscriptions = app(SubscriptionService::class);

        if ($subscriptions->mode() !== SubscriptionService::MODE_ENFORCED) {
            $this->cancelReturnToFreeAccessWizard();
            session()->flash('error', 'Subscription enforcement is no longer active — nothing to return from. Refresh to see the current state.');

            return;
        }

        $subscriptions->setMode(SubscriptionService::MODE_FREE_ACCESS);
        $subscriptions->cancelScheduledEnforcement();

        try {
            $announcementService = app(AnnouncementService::class);

            $announcement = $announcementService->createDraft([
                'title' => $data['returnAnnouncementTitle'],
                'body' => $data['returnAnnouncementBody'],
                'type' => 'policy',
                'target_type' => 'all',
                'channels' => ['in_app', 'email'],
                'requires_acknowledgement' => false,
                'is_dashboard_banner' => true,
            ], Auth::user());

            $announcementService->publish($announcement, Auth::user());

            session()->flash('status', 'Platform returned to FREE_ACCESS — every restriction lifted immediately. The announcement has been published; check Communication Centre for delivery status.');
        } catch (\Throwable $e) {
            report($e);
            session()->flash('error', 'Platform returned to FREE_ACCESS — every restriction lifted immediately. However, the announcement could not be published automatically ('.$e->getMessage().'). Please publish it manually from Communication Centre.');
        }

        $this->cancelReturnToFreeAccessWizard();
    }

    /**
     * NOTICE_PERIOD -> an explicit "activate enforcement now" action,
     * offered only once the scheduled date has actually arrived (see the
     * blade). Calls the exact same guarded path the daily scheduled
     * command uses — never a shortcut around the three-month/delivery
     * checks (item 4: "must not bypass the three-month notice
     * requirement").
     */
    public function activateEnforcementNow(): void
    {
        $this->authorizeManage();

        if (app(SubscriptionService::class)->activateScheduledEnforcement()) {
            session()->flash('status', 'Subscription enforcement activated.');
        } else {
            session()->flash('error', 'Enforcement cannot activate yet — either the three-calendar-month notice period hasn\'t elapsed, or notice delivery isn\'t confirmed.');
        }
    }

    /** Item 3's recovery mechanism — returns to FREE_ACCESS without fabricating anything. */
    public function recoverToFreeAccess(): void
    {
        $this->authorizeManage();

        app(SubscriptionService::class)->recoverToFreeAccess();
        session()->flash('status', 'Returned to FREE_ACCESS.');
    }

    // --- Plans ---

    public function startPlan(): void
    {
        $this->resetErrorBag();
        $this->reset(['planTemplate', 'editingPlanId', 'planName', 'planBillingPeriod', 'planPrice', 'planIsActive', 'planDescription']);
        $this->planIsActive = true;
        $this->planBillingPeriod = 'monthly';
    }

    /**
     * @return array<string, array{name: string, billing_period: string, description: string}>
     */
    public static function planTemplates(): array
    {
        return self::PLAN_TEMPLATES;
    }

    /** Prefills name/billing period/description from a template — price is never prefilled, per the "never hardcode a price" constraint. "other" clears back to the plain blank form. */
    public function selectPlanTemplate(string $template): void
    {
        $this->planTemplate = $template;

        if ($template === 'other' || ! isset(self::PLAN_TEMPLATES[$template])) {
            $this->planName = '';
            $this->planBillingPeriod = 'monthly';
            $this->planDescription = '';

            return;
        }

        $definition = self::PLAN_TEMPLATES[$template];
        $this->planName = $definition['name'];
        $this->planBillingPeriod = $definition['billing_period'];
        $this->planDescription = $definition['description'];
    }

    public function editPlan(int $id): void
    {
        $plan = SubscriptionPlan::findOrFail($id);
        $this->editingPlanId = $plan->id;
        $this->planName = $plan->name;
        $this->planBillingPeriod = $plan->billing_period;
        $this->planPrice = (string) $plan->price;
        $this->planIsActive = $plan->is_active;
        $this->planDescription = (string) $plan->description;
    }

    public function savePlan(): void
    {
        $this->authorizeManage();

        $data = $this->validate([
            'planName' => ['required', 'string', 'max:255'],
            'planBillingPeriod' => ['required', 'in:monthly,quarterly,annual'],
            'planPrice' => ['required', 'numeric', 'min:0'],
            'planIsActive' => ['boolean'],
            'planDescription' => ['nullable', 'string', 'max:1000'],
        ]);

        $payload = [
            'name' => $data['planName'],
            'billing_period' => $data['planBillingPeriod'],
            'price' => $data['planPrice'],
            'is_active' => $data['planIsActive'],
            'description' => $data['planDescription'] ?: null,
        ];

        $subscriptions = app(SubscriptionService::class);

        if ($this->editingPlanId) {
            $subscriptions->updatePlan(SubscriptionPlan::findOrFail($this->editingPlanId), $payload);
            session()->flash('status', 'Plan updated.');
        } else {
            $subscriptions->createPlan($payload);
            session()->flash('status', 'Plan created.');
        }

        $this->startPlan();
    }

    // --- Payment verification ---

    public function verifyPayment(int $id): void
    {
        $this->authorizeManage();

        try {
            $verified = app(SubscriptionPaymentService::class)->verify(SubscriptionPayment::findOrFail($id), Auth::user());

            // Correction 4: a genuinely confirmed payment whose quotation
            // has since expired, or whose quoted capacity no longer fits,
            // is held rather than activated — the admin needs to see that
            // distinction immediately, not a message claiming it renewed
            // when it didn't.
            session()->flash('status', $verified->activated_at
                ? 'Payment verified — subscription activated/renewed.'
                : 'Payment verified, but activation is on hold — see Activation Held Payments below.');
        } catch (RuntimeException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function retryActivation(int $id): void
    {
        $this->authorizeManage();

        $payment = SubscriptionPayment::findOrFail($id);

        try {
            app(SubscriptionPaymentService::class)->retryHeldActivation($payment, Auth::user());

            session()->flash('status', $payment->refresh()->activated_at
                ? 'Activation applied — subscription activated/renewed.'
                : 'Still on hold — the condition that blocked activation has not cleared yet.');
        } catch (RuntimeException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function startReject(int $id): void
    {
        $this->rejectingPaymentId = $id;
        $this->rejectionReason = '';
    }

    public function confirmReject(): void
    {
        $this->authorizeManage();
        $this->validate(['rejectionReason' => ['required', 'string', 'max:255']]);

        app(SubscriptionPaymentService::class)->reject(
            SubscriptionPayment::findOrFail($this->rejectingPaymentId),
            $this->rejectionReason,
            Auth::user(),
        );

        session()->flash('status', 'Payment rejected.');
        $this->reset(['rejectingPaymentId', 'rejectionReason']);
    }

    // --- Exemptions ---

    public const EXEMPTION_REASON_CATEGORIES = [
        'goodwill' => 'Goodwill / customer retention',
        'service_issue' => 'Platform service issue',
        'promotional' => 'Promotional offer',
        'other' => 'Other (explain below)',
    ];

    public ?int $exemptionLandlordId = null;

    public bool $showExemptionWizard = false;

    public string $exemptionMode = 'grant'; // 'grant' | 'modify'

    public string $exemptionType = 'fixed'; // 'fixed' | 'indefinite'

    public string $exemptionReasonCategory = 'goodwill';

    public string $exemptionReason = '';

    public string $exemptionStartsAt = '';

    public string $exemptionEndsAt = '';

    /** @var string[] */
    public array $exemptionOverlapWarnings = [];

    public ?int $extendLandlordId = null;

    public bool $showExtendWizard = false;

    public string $extendReason = '';

    public string $extendEndDate = '';

    public ?int $extendPlanId = null;

    /**
     * Opens the shared grant/modify exemption wizard — $mode distinguishes
     * a fresh grant (item 3's full form, defaults blank) from editing an
     * existing exemption's dates/reason (modifyExemption(), prefilled from
     * the current record) — both write through the same confirmation step
     * and the same overlap-warning check, never two separate flows.
     */
    public function startExemptionWizard(int $landlordId, string $mode = 'grant'): void
    {
        $this->authorizeManage();

        $subscription = app(SubscriptionService::class)->statusFor($landlordId);

        $this->exemptionLandlordId = $landlordId;
        $this->exemptionMode = $mode;

        if ($mode === 'modify' && $subscription->is_exempt) {
            $this->exemptionType = $subscription->exemption_ends_at ? 'fixed' : 'indefinite';
            $this->exemptionReasonCategory = $subscription->exemption_reason_category ?? 'goodwill';
            $this->exemptionReason = (string) $subscription->exemption_reason;
            $this->exemptionStartsAt = $subscription->exemption_starts_at?->toDateString() ?? '';
            $this->exemptionEndsAt = $subscription->exemption_ends_at?->toDateString() ?? '';
        } else {
            $this->exemptionType = 'fixed';
            $this->exemptionReasonCategory = 'goodwill';
            $this->exemptionReason = '';
            $this->exemptionStartsAt = now()->toDateString();
            // Defaults the end date to one of the landlord's OWN billing
            // periods (never an assumed monthly default) when they have a
            // plan on record; otherwise leaves it for the admin to set.
            $plan = $subscription->plan;
            $this->exemptionEndsAt = $plan ? $this->addBillingPeriod(now(), $plan->billing_period)->toDateString() : '';
        }

        $this->refreshExemptionOverlapWarnings();
        $this->showExemptionWizard = true;
    }

    private function addBillingPeriod(Carbon $date, string $billingPeriod): Carbon
    {
        return match ($billingPeriod) {
            'quarterly' => $date->copy()->addMonths(3),
            'annual' => $date->copy()->addYear(),
            default => $date->copy()->addMonth(),
        };
    }

    public function updatedExemptionType(): void
    {
        if ($this->exemptionType === 'indefinite') {
            $this->exemptionEndsAt = '';
        }
    }

    public function updatedExemptionStartsAt(): void
    {
        $this->refreshExemptionOverlapWarnings();
    }

    public function updatedExemptionEndsAt(): void
    {
        $this->refreshExemptionOverlapWarnings();
    }

    private function refreshExemptionOverlapWarnings(): void
    {
        if (! $this->exemptionLandlordId) {
            $this->exemptionOverlapWarnings = [];

            return;
        }

        $this->exemptionOverlapWarnings = app(SubscriptionService::class)->exemptionOverlapWarnings(
            $this->exemptionLandlordId,
            $this->exemptionStartsAt ? Carbon::parse($this->exemptionStartsAt) : null,
            $this->exemptionEndsAt ? Carbon::parse($this->exemptionEndsAt) : null,
        );
    }

    public function cancelExemptionWizard(): void
    {
        $this->reset(['showExemptionWizard', 'exemptionLandlordId', 'exemptionType', 'exemptionReasonCategory', 'exemptionReason', 'exemptionStartsAt', 'exemptionEndsAt', 'exemptionOverlapWarnings']);
    }

    public function confirmExemption(): void
    {
        $this->authorizeManage();

        $data = $this->validate([
            'exemptionReasonCategory' => ['required', 'in:'.implode(',', array_keys(self::EXEMPTION_REASON_CATEGORIES))],
            'exemptionReason' => ['required', 'string', 'max:500'],
            'exemptionStartsAt' => ['nullable', 'date'],
            'exemptionEndsAt' => ['nullable', 'date', 'after_or_equal:exemptionStartsAt'],
        ]);

        if ($this->exemptionType === 'fixed' && blank($data['exemptionEndsAt'])) {
            $this->addError('exemptionEndsAt', 'An end date is required for a fixed-period exemption — choose Indefinite instead if there truly is none.');

            return;
        }

        $startsAt = $data['exemptionStartsAt'] ? Carbon::parse($data['exemptionStartsAt']) : null;
        $endsAt = $this->exemptionType === 'indefinite' ? null : Carbon::parse($data['exemptionEndsAt']);

        $service = app(SubscriptionService::class);

        if ($this->exemptionMode === 'modify') {
            $service->modifyExemption($this->exemptionLandlordId, $data['exemptionReason'], Auth::user(), $data['exemptionReasonCategory'], $startsAt, $endsAt);
            session()->flash('status', 'Exemption updated and the landlord notified.');
        } else {
            $service->grantExemption($this->exemptionLandlordId, $data['exemptionReason'], Auth::user(), $data['exemptionReasonCategory'], $startsAt, $endsAt);
            session()->flash('status', 'Exemption granted and the landlord notified.');
        }

        $this->cancelExemptionWizard();
    }

    public function revokeExemption(int $landlordId): void
    {
        $this->authorizeManage();

        app(SubscriptionService::class)->revokeExemption($landlordId, Auth::user());
        session()->flash('status', 'Exemption revoked — the landlord has been notified.');
    }

    // --- Manual extension (replaces the old bare "+30 days") ---

    public function startExtendWizard(int $landlordId): void
    {
        $this->authorizeManage();

        $subscription = app(SubscriptionService::class)->statusFor($landlordId);

        $this->extendLandlordId = $landlordId;
        $this->extendPlanId = $subscription->subscription_plan_id;
        $this->extendReason = '';
        $base = $subscription->current_period_end && $subscription->current_period_end->isFuture() ? $subscription->current_period_end : Carbon::today();
        $this->extendEndDate = $base->copy()->addDays(30)->toDateString();
        $this->showExtendWizard = true;
    }

    public function cancelExtendWizard(): void
    {
        $this->reset(['showExtendWizard', 'extendLandlordId', 'extendReason', 'extendEndDate', 'extendPlanId']);
    }

    /**
     * Root-cause fix for the "+30 days lacks context, duration, reasons,
     * accountability" finding: extend() itself (SubscriptionService) is
     * unchanged, but this is no longer callable from a bare one-click
     * button with a hardcoded day-count — a plan, an explicit end date,
     * and a mandatory reason are now required, and the plan is actually
     * attached to the record (extend() never did this before).
     */
    public function confirmExtend(): void
    {
        $this->authorizeManage();

        $data = $this->validate([
            'extendPlanId' => ['required', 'exists:subscription_plans,id'],
            'extendEndDate' => ['required', 'date', 'after:today'],
            'extendReason' => ['required', 'string', 'max:500'],
        ]);

        $subscription = app(SubscriptionService::class)->statusFor($this->extendLandlordId);
        $subscription->update([
            'subscription_plan_id' => $data['extendPlanId'],
            'current_period_start' => $subscription->current_period_start ?? Carbon::today(),
            'current_period_end' => Carbon::parse($data['extendEndDate']),
            'status' => 'active',
        ]);

        app(\App\Services\NotificationService::class)->notify(
            $subscription->user ?? User::find($this->extendLandlordId),
            'subscription_manually_extended',
            'Subscription Extended',
            "Your subscription has been manually extended through {$data['extendEndDate']} by an administrator. See your Subscription page for details.",
            ['in_app'],
        );

        session()->flash('status', 'Subscription extended and the landlord notified.');
        $this->cancelExtendWizard();
    }

    // --- Configuration ---

    public function saveConfiguration(): void
    {
        $this->authorizeManage();

        $data = $this->validate([
            'graceDays' => ['required', 'integer', 'min:0', 'max:90'],
            'reminderDaysBefore' => ['required', 'string'],
        ]);

        app(SubscriptionService::class)->setGraceDays((int) $data['graceDays']);
        \App\Models\Setting::set('subscription_reminder_days_before', $data['reminderDaysBefore']);

        session()->flash('status', 'Subscription configuration saved.');
    }

    /** Independent product-level toggles (Stage 1-2 item 8 / Stage 3-9 item 11) — separate from each other and from the shared gateway's own enabled flag (Admin > Settings > Payments). */
    public function savePaymentToggles(): void
    {
        $this->authorizeManage();

        app(SubscriptionPaymentService::class)->setPaymentsEnabled($this->paymentsEnabled);
        app(SubscriptionPaymentService::class)->setAdvancePaymentsEnabled($this->advancePaymentsEnabled);

        session()->flash('status', 'Payment acceptance settings saved.');
    }

    public function saveRestrictions(): void
    {
        $this->authorizeManage();

        app(FeatureEntitlementService::class)->setActiveRestrictions($this->activeRestrictions);
        session()->flash('status', 'Feature restrictions saved.');
    }

    /** Admin-side access to the same receipt a landlord sees (Stage 3-9 item 9) — never for an unverified row. */
    public function downloadReceipt(int $paymentId)
    {
        $payment = SubscriptionPayment::where('status', 'verified')->with(['user', 'plan'])->findOrFail($paymentId);

        $pdf = Pdf::loadView('subscription.receipt', ['payment' => $payment]);

        return response()->streamDownload(
            fn () => print ($pdf->output()),
            'subscription-receipt-'.$payment->id.'.pdf'
        );
    }

    public function confirmNoticeDelivery(): void
    {
        $this->authorizeManage();

        app(SubscriptionService::class)->confirmNoticeDeliveryManually(Auth::user());
        session()->flash('status', 'Notice delivery confirmed manually.');
    }

    public function render()
    {
        $subscriptions = app(SubscriptionService::class);
        $payments = app(SubscriptionPaymentService::class);
        $scheduledDate = $subscriptions->enforcementDate();

        return view('livewire.admin.subscriptions.index', [
            'mode' => $subscriptions->mode(),
            'plans' => SubscriptionPlan::orderBy('billing_period')->get(),
            'pendingPayments' => SubscriptionPayment::awaitingVerification()->with(['user', 'plan'])->latest('submitted_at')->paginate(15, pageName: 'paymentsPage'),
            'recentlyVerifiedPayments' => SubscriptionPayment::verified()->with(['user', 'plan', 'verifiedBy'])->latest('verified_at')->limit(20)->get(),
            'verifiedRevenue' => $payments->verifiedRevenue(),
            'landlords' => User::role('landlord')->with('landlordSubscription')->orderBy('name')->get()
                ->map(fn (User $landlord) => ['user' => $landlord, 'status' => $subscriptions->effectiveStatusFor($landlord->id)]),
            'restrictableFeatures' => FeatureEntitlementService::restrictableFeatures(),
            'noticeAnnouncement' => $subscriptions->noticeAnnouncement(),
            'noticePublishedAt' => $subscriptions->noticePublishedAt(),
            'earliestEnforcementDate' => $subscriptions->earliestPossibleEnforcementDate(),
            'scheduledEnforcementDate' => $scheduledDate,
            'remainingNoticeDays' => $scheduledDate ? max(0, (int) now()->startOfDay()->diffInDays($scheduledDate->copy()->startOfDay(), false)) : null,
            'noticeDeliveryConfirmed' => $subscriptions->noticeDeliveryConfirmed(),
            'isInvalidNoticeState' => $subscriptions->isInInvalidNoticeState(),
            'canActivateEnforcementNow' => $scheduledDate && $scheduledDate->lte(now()) && $subscriptions->noticeDeliveryConfirmed(),
            'wizardRecipientCount' => User::role('landlord')->count(),
            'paybillConfigured' => $payments->paybillConfigured(),
            'stkPushConfigured' => $payments->stkPushConfigured(),
            // Read-only summary of the centralized gateway (Stage 1-2 item
            // 1/7) — this tab never edits it; Save Configuration above only
            // ever touches subscription-specific Settings.
            'gatewayShortcode' => app(\App\Services\PaymentGatewayService::class)->platformShortcode(),
            'gatewayShortcodeType' => $payments->paybillType(),
            'gatewayEnabled' => app(\App\Services\PaymentGatewayService::class)->platformEnabled(),
            'gatewayReadiness' => app(\App\Services\PaymentGatewayService::class)->readinessState(),
            'pendingAdvancePayments' => $payments->pendingAdvancePayments(),
            'activationHeldPayments' => $payments->activationHeldPayments(),
            'overviewCounts' => $subscriptions->overviewCounts(),
            'exemptionReasonCategories' => self::EXEMPTION_REASON_CATEGORIES,
        ]);
    }
}
