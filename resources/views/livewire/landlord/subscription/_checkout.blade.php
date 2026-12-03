{{-- Shared checkout flow (Stage 3-9 item 3): checkout review (real,
     server-held price/interval/benefits/coverage dates) -> choose payment
     method -> generate a real payment request -> pay -> instructions tied
     to that one request's own reference -> processing/verification
     status. Included only from the Plans & Pricing tab — selectPlan()/
     payViaStkPush() switch the active tab here automatically. The tier
     grid above this partial is the only plan picker; this partial never
     renders a second one. --}}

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
    {{-- Checkout review — the amount shown is exactly what createPaymentRequest() will charge; it is never client-editable. --}}
    @php($schedule = app(\App\Services\SubscriptionPaymentService::class)->computeSchedule(auth()->user(), $selectedPlan))
    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-3">
        <h3 class="text-sm font-semibold text-charcoal">Checkout Summary</h3>
        <div class="text-sm text-brand-slate space-y-1">
            <p>Plan: <strong class="text-charcoal">{{ $selectedPlan->name }}</strong></p>
            <p>Billing interval: <strong class="text-charcoal capitalize">{{ $billingPeriods[$selectedPlan->billing_period] ?? $selectedPlan->billing_period }}</strong></p>
            <p>Coverage: <strong class="text-charcoal">{{ $schedule['period_start']->format('d M Y') }} &mdash; {{ $schedule['period_end']->format('d M Y') }}</strong>{{ $schedule['is_advance'] ? ' (starts once enforcement begins)' : '' }}</p>
            <p>Total price: <strong class="text-charcoal">KSh {{ number_format($selectedPlan->price, 2) }}</strong></p>
            @if ($selectedPlan->description)
                <p>{{ $selectedPlan->description }}</p>
            @endif
        </div>

        @if (($card = collect($tierCards)->first(fn ($c) => $c['plan']?->id === $selectedPlan->id)) && ! empty($card['benefits']))
            <div class="pt-2 border-t border-brand-border">
                <p class="text-xs font-semibold text-charcoal">What's included</p>
                <ul class="text-xs text-brand-slate mt-1 list-disc pl-4">
                    @if ($card['inherits_from'])
                        <li>Everything in {{ $card['inherits_from'] }}</li>
                    @endif
                    @foreach ($card['benefits'] as $benefit)
                        <li>{{ $benefit }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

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
@endif
