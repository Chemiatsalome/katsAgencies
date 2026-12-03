<?php

namespace App\Livewire\Landlord\Subscription;

use App\Models\MpesaTransaction;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Services\SubscriptionPaymentService;
use App\Services\SubscriptionService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use RuntimeException;

#[Layout('layouts.admin')]
class Index extends Component
{
    /** Which plan the landlord has picked but not yet committed a payment method for — the "checkout summary, choose payment method" step (Stage 3-9 item 3), never itself creates a payment request. */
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

    public function mount(): void
    {
        abort_unless(Auth::user()->hasRole('landlord'), 403);
        $this->stkPhone = (string) (Auth::user()->phone ?? '');
    }

    /** Checkout summary step — shows the plan's real, server-held price/interval before any payment method is chosen. Picking a different plan or cancelling writes nothing. */
    public function selectPlan(int $planId): void
    {
        $this->selectedPlanId = SubscriptionPlan::active()->findOrFail($planId)->id;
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

        return view('livewire.landlord.subscription.index', [
            'status' => $status,
            'plans' => SubscriptionPlan::active()->orderBy('price')->get(),
            'selectedPlan' => $this->selectedPlanId ? SubscriptionPlan::active()->find($this->selectedPlanId) : null,
            'history' => $payments->historyFor($landlordId),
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
                fn ($key) => \App\Services\FeatureEntitlementService::restrictableFeatures()[$key] ?? $key,
                app(\App\Services\FeatureEntitlementService::class)->activeRestrictions(),
            ),
            'stkPushConfigured' => $payments->stkPushConfigured(),
            'manualPaymentAvailable' => $payments->paybillConfigured(),
            'advancePaymentsEnabled' => $payments->advancePaymentsEnabled(),
            'paymentsEnabled' => $payments->paymentsEnabled(),
            'gatewayReadiness' => app(\App\Services\PaymentGatewayService::class)->readinessState(),
            'pendingTransaction' => $this->ownPendingTransaction(),
        ]);
    }
}
