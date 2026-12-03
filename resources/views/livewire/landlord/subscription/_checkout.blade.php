{{-- Shared checkout flow (Stage 3-9 item 3): plan grid -> checkout summary
     (real, server-held price/interval) -> choose payment method -> generate
     a real payment request -> pay -> instructions tied to that one request's
     own reference -> processing/verification status. Included from both the
     NOTICE_PERIOD (advance payment) and ENFORCED (restore access) branches
     of index.blade.php, which differ only in the surrounding copy. --}}

@if ($status['pending_payment'])
    {{-- A request already exists — show its own instructions/status, never a generic payment-method picker. --}}
    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-3">
        <h3 class="text-sm font-semibold text-charcoal">Your Payment Request</h3>
        <div class="text-sm text-brand-slate space-y-1">
            <p>Plan: <strong class="text-charcoal">{{ $status['pending_payment']->plan->name }}</strong> ({{ $status['pending_payment']->plan->billing_period }})</p>
            <p>Amount: <strong class="text-charcoal">KSh {{ number_format($status['pending_payment']->amount, 2) }}</strong></p>
            <p>Reference: <span class="font-mono font-semibold text-charcoal">{{ $status['pending_payment']->reference }}</span></p>
        </div>

        @if ($status['pending_payment']->status === 'pending_submission')
            @if ($paymentInstructions)
                <div class="rounded-md bg-navy-light/40 border border-navy/10 p-3 text-sm text-charcoal">{{ $paymentInstructions }}</div>
            @endif

            <div class="flex gap-3 items-center pt-1">
                <x-primary-button wire:click="startSubmitReference({{ $status['pending_payment']->id }})">Submit M-Pesa Code</x-primary-button>
                <button wire:click="cancelPaymentRequest({{ $status['pending_payment']->id }})" wire:confirm="Cancel this payment request?" class="text-sm text-danger hover:underline">Cancel Request</button>
            </div>
        @else
            <p class="text-sm text-charcoal">
                Your payment reference <span class="font-mono">{{ $status['pending_payment']->mpesa_receipt }}</span> has been submitted and is awaiting verification by an administrator.
            </p>
        @endif
    </div>

@elseif ($pendingTransaction)
    {{-- An STK push is in flight for a request that's about to exist/be confirmed. --}}
    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5">
        @if ($pendingTransaction->status === 'pending')
            <div wire:poll.3s="checkStatus" class="text-center space-y-3 py-4">
                <p class="text-sm font-semibold text-charcoal">Check your phone</p>
                <p class="text-sm text-brand-slate">Enter your M-Pesa PIN to complete your KSh {{ number_format($pendingTransaction->amount, 2) }} subscription payment.</p>
            </div>
        @elseif ($pendingTransaction->status === 'success')
            <div class="text-center space-y-2 py-4">
                <p class="text-sm font-semibold text-success">Payment confirmed — your subscription is now active.</p>
                <p class="text-sm text-brand-slate">KSh {{ number_format($pendingTransaction->amount, 2) }} · Receipt {{ $pendingTransaction->mpesa_receipt_number }}</p>
            </div>
        @else
            <div class="text-center space-y-2 py-4">
                <p class="text-sm font-semibold text-danger">
                    @if ($pendingTransaction->status === 'cancelled') Payment cancelled — nothing was charged.
                    @elseif ($pendingTransaction->status === 'timeout') We didn't hear back in time — nothing was charged.
                    @else Payment did not go through — nothing was charged.
                    @endif
                </p>
                @if ($pendingTransaction->result_desc)
                    <p class="text-xs text-brand-slate">{{ $pendingTransaction->result_desc }}</p>
                @endif
                <button wire:click="tryAgainStk" class="text-sm text-teal hover:underline">Try Again</button>
            </div>
        @endif
    </div>

@elseif ($selectedPlan)
    {{-- Checkout summary + choose payment method — the amount shown is exactly what createPaymentRequest() will charge; it is never client-editable. --}}
    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-3">
        <h3 class="text-sm font-semibold text-charcoal">Checkout Summary</h3>
        <div class="text-sm text-brand-slate space-y-1">
            <p>Plan: <strong class="text-charcoal">{{ $selectedPlan->name }}</strong></p>
            <p>Billing interval: <strong class="text-charcoal capitalize">{{ $selectedPlan->billing_period }}</strong></p>
            <p>Amount: <strong class="text-charcoal">KSh {{ number_format($selectedPlan->price, 2) }}</strong></p>
            @if ($selectedPlan->description)
                <p>{{ $selectedPlan->description }}</p>
            @endif
        </div>

        <div class="pt-2 border-t border-brand-border space-y-2">
            @if (! $stkPushConfigured && ! $manualPaymentAvailable)
                {{-- Gateway unavailable/misconfigured (item 8) — never a dead-end button; an honest message plus, for an admin viewing this, something actionable (the readiness state Admin > Settings > Payments already shows). --}}
                <p class="text-sm text-danger">
                    Online payment isn't available right now ({{ $gatewayReadiness['label'] }}). Please check back shortly, or contact an administrator.
                </p>
            @else
                <p class="text-xs font-semibold text-charcoal">Choose how to pay</p>
                @if ($stkPushConfigured)
                    <div class="flex gap-2 items-end flex-wrap">
                        <div>
                            <x-input-label for="stkPhone" value="M-Pesa Phone Number" class="text-xs" />
                            <x-text-input id="stkPhone" type="text" wire:model="stkPhone" placeholder="07XXXXXXXX" class="mt-1 block w-full max-w-xs text-sm" />
                            <x-input-error :messages="$errors->get('stkPhone')" class="mt-1" />
                        </div>
                        <button wire:click="payViaStkPush({{ $selectedPlan->id }})" class="text-sm font-semibold text-white bg-navy rounded-md px-3 py-2 hover:bg-navy-dark">Pay Now (STK Push)</button>
                    </div>
                @endif
                @if ($manualPaymentAvailable)
                    <button wire:click="requestPlan({{ $selectedPlan->id }})" class="text-sm font-semibold {{ $stkPushConfigured ? 'text-navy border border-navy' : 'text-white bg-navy' }} rounded-md px-3 py-2 hover:bg-navy-light">Pay Manually — Get Instructions</button>
                @endif
            @endif
            <button wire:click="cancelPlanSelection" class="text-sm text-brand-slate hover:underline ml-2">Back</button>
        </div>
    </div>

@else
    {{-- Plan picker — review pricing/interval/features, then select. --}}
    @if (! $stkPushConfigured && ! $manualPaymentAvailable)
        <div class="rounded-md bg-navy-light/40 border border-navy/10 p-4 text-sm text-charcoal">
            Online payment isn't available right now ({{ $gatewayReadiness['label'] }}). Please check back shortly, or contact an administrator.
        </div>
    @endif
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        @foreach ($plans as $plan)
            <div class="border border-brand-border rounded-md p-3">
                <p class="text-sm font-semibold text-charcoal">{{ $plan->name }}</p>
                <p class="text-xs text-brand-slate capitalize">{{ $plan->billing_period }}</p>
                <p class="text-lg font-bold text-charcoal mt-1">KSh {{ number_format($plan->price, 2) }}</p>
                @if ($plan->description)
                    <p class="text-xs text-brand-slate mt-1">{{ $plan->description }}</p>
                @endif
                <button wire:click="selectPlan({{ $plan->id }})" class="mt-2 w-full text-xs font-semibold text-white bg-navy rounded-md py-1.5 hover:bg-navy-dark">Subscribe Now</button>
            </div>
        @endforeach
    </div>
@endif
