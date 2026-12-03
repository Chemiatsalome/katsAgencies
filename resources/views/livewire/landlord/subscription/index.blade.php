    <div>
        <x-slot name="header">
            <h2 class="font-semibold text-xl text-charcoal leading-tight">Subscription</h2>
        </x-slot>

        <div class="p-6 space-y-6 max-w-3xl">
            @if (session('status'))
                <div class="rounded-md bg-teal/10 border border-teal/30 text-teal px-4 py-2 text-sm">{{ session('status') }}</div>
            @endif
            @if (session('error'))
                <div class="rounded-md bg-danger/10 border border-danger/30 text-danger px-4 py-2 text-sm">{{ session('error') }}</div>
            @endif

            {{-- A pending or rejected payment is shown up front regardless of
                 mode — never represented as active/verified, and never
                 hidden just because the platform happens to be in
                 FREE_ACCESS/NOTICE_PERIOD right now. --}}
            @if ($status['pending_payment'])
                <div class="rounded-md bg-warning/10 border border-warning/30 text-charcoal text-sm px-4 py-3">
                    @if ($status['pending_payment']->status === 'submitted')
                        Your payment reference <span class="font-mono">{{ $status['pending_payment']->mpesa_receipt }}</span> has been submitted and is awaiting verification by an administrator. This is not yet an active subscription.
                    @else
                        You have a payment request awaiting your M-Pesa code — reference <span class="font-mono">{{ $status['pending_payment']->reference }}</span>.
                    @endif
                </div>
            @endif
            @if ($status['latest_rejected_payment'] && (! $status['pending_payment']))
                <div class="rounded-md bg-danger/10 border border-danger/30 text-charcoal text-sm px-4 py-3">
                    Your last payment submission (reference {{ $status['latest_rejected_payment']->reference }}) was rejected: {{ $status['latest_rejected_payment']->rejection_reason }}. You can submit a new payment request below.
                </div>
            @endif

            {{-- ===================== FREE_ACCESS ===================== --}}
            @if ($status['mode'] === 'FREE_ACCESS')
                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-2">
                    <p class="text-xs font-semibold uppercase tracking-wide text-brand-slate">Status</p>
                    <p class="text-lg font-semibold text-charcoal">{{ $status['effective_label'] }}</p>
                    <p class="text-sm text-brand-slate">
                        Kats Agencies is free to use right now — no subscription is required, and every platform feature remains
                        accessible. If that ever changes, you'll receive at least three calendar months' advance notice before
                        anything is required of you.
                    </p>
                </div>

            {{-- ===================== NOTICE_PERIOD ===================== --}}
            @elseif ($status['mode'] === 'NOTICE_PERIOD')
                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-2">
                    <p class="text-xs font-semibold uppercase tracking-wide text-brand-slate">Status</p>
                    <p class="text-lg font-semibold text-charcoal">{{ $status['effective_label'] }}</p>
                    @if ($status['is_advance_scheduled'])
                        <p class="text-sm text-success">
                            You've paid in advance — {{ $status['subscription']->plan->name }}, scheduled to start {{ $status['subscription']->current_period_start->format('d M Y') }} and run through {{ $status['subscription']->current_period_end->format('d M Y') }}. Your free-access period is untouched until then.
                        </p>
                    @endif
                    <p class="text-sm text-brand-slate">
                        You have full access until <strong>{{ $enforcementDate?->format('d F Y') ?? 'the enforcement date is set' }}</strong>
                        @if ($remainingNoticeDays !== null)
                            ({{ $remainingNoticeDays }} day{{ $remainingNoticeDays === 1 ? '' : 's' }} remaining).
                        @else
                            .
                        @endif
                        Nothing is restricted today.
                    </p>
                    @if ($noticeAnnouncement)
                        <div class="rounded-md bg-navy-light/40 border border-navy/10 p-3 mt-2">
                            <p class="text-sm font-semibold text-charcoal">{{ $noticeAnnouncement->title }}</p>
                            <div class="text-sm text-charcoal mt-1">{!! $noticeAnnouncement->body !!}</div>
                        </div>
                    @endif
                </div>

                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-3">
                    <h3 class="text-sm font-semibold text-charcoal">Available Plans &amp; Pricing</h3>
                    {{-- Shown here read-only only when advance payments are off
                         (nothing to act on yet) — when they're on, the
                         actionable checkout block below already shows every
                         plan with the same pricing, so this isn't repeated. --}}
                    @unless ($advancePaymentsEnabled)
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            @foreach ($plans as $plan)
                                <div class="border border-brand-border rounded-md p-3">
                                    <p class="text-sm font-semibold text-charcoal">{{ $plan->name }}</p>
                                    <p class="text-xs text-brand-slate capitalize">{{ $plan->billing_period }}</p>
                                    <p class="text-lg font-bold text-charcoal mt-1">KSh {{ number_format($plan->price, 2) }}</p>
                                </div>
                            @endforeach
                        </div>
                    @endunless
                    @if (count($activeRestrictionLabels) > 0)
                        <div class="pt-2 border-t border-brand-border">
                            <p class="text-xs font-semibold text-charcoal">Upcoming restrictions once enforced</p>
                            <ul class="text-xs text-brand-slate list-disc pl-4 mt-1">
                                @foreach ($activeRestrictionLabels as $label)
                                    <li>{{ $label }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>

                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-3">
                    <h3 class="text-sm font-semibold text-charcoal">Pay In Advance (Optional)</h3>
                    @if ($advancePaymentsEnabled)
                        <p class="text-xs text-brand-slate">
                            Paying now does not use up your free-access period — your paid period is scheduled to begin on the enforcement date above, and will run for the full length of whatever plan you choose from that date.
                        </p>
                        @include('livewire.landlord.subscription._checkout')
                    @else
                        {{-- Honest, non-alarming explanation rather than silently omitting the button (Stage 3-9 follow-up fix) — advance payments are an admin-controlled opt-in (Stage 1-2 item 8), off by default. --}}
                        <p class="text-sm text-brand-slate">
                            Advance payment is not yet available — you'll be able to subscribe once enforcement begins{{ $enforcementDate ? ' on '.$enforcementDate->format('d F Y') : '' }}. Nothing is required of you today.
                        </p>
                    @endif
                </div>

            {{-- ===================== ENFORCED ===================== --}}
            @else
                @if ($status['is_entitled'])
                    {{-- Active / exempt / grace --}}
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-2">
                        <div class="flex items-center gap-3">
                            <p class="text-lg font-semibold text-charcoal">{{ $status['effective_label'] }}</p>
                            <x-status-badge :status="$status['record_status']" />
                        </div>
                        @if ($status['subscription']?->plan)
                            <p class="text-sm text-brand-slate">
                                Plan: <strong>{{ $status['subscription']->plan->name }}</strong> ({{ $status['subscription']->plan->billing_period }}, KSh {{ number_format($status['subscription']->plan->price, 2) }})
                            </p>
                        @endif
                        @if ($status['subscription']?->current_period_start)
                            <p class="text-sm text-brand-slate">
                                Started {{ $status['subscription']->current_period_start->format('d M Y') }},
                                @if ($status['subscription']->current_period_end)
                                    expires {{ $status['subscription']->current_period_end->format('d M Y') }}
                                    ({{ max(0, now()->diffInDays($status['subscription']->current_period_end, false)) }} day(s) remaining).
                                @endif
                            </p>
                        @endif
                        @if ($status['entitlement_reason'] === 'exempt')
                            <p class="text-sm text-brand-slate">You have a complimentary subscription granted by Kats Agencies — no payment is needed.</p>
                        @elseif ($status['entitlement_reason'] === 'grace')
                            <p class="text-sm text-warning">Your paid period has lapsed, but you're within the grace window — renew soon to avoid interruption.</p>
                        @endif
                    </div>
                @else
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-2">
                        <p class="text-xs font-semibold uppercase tracking-wide text-brand-slate">Status</p>
                        <p class="text-lg font-semibold text-danger">{{ $status['effective_label'] }}</p>
                        <p class="text-sm text-brand-slate">
                            Access to some features is limited until you renew. Your account, existing properties and tenants,
                            historical financial records, receipts, announcements and support all remain fully available.
                        </p>
                        @if (count($activeRestrictionLabels) > 0)
                            <div class="pt-2 border-t border-brand-border">
                                <p class="text-xs font-semibold text-charcoal">Currently restricted</p>
                                <ul class="text-xs text-brand-slate list-disc pl-4 mt-1">
                                    @foreach ($activeRestrictionLabels as $label)
                                        <li>{{ $label }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </div>

                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-3">
                        <h3 class="text-sm font-semibold text-charcoal">Choose a Plan to Restore Access</h3>
                        @if ($paymentsEnabled)
                            @include('livewire.landlord.subscription._checkout')
                        @else
                            <p class="text-sm text-brand-slate">
                                Subscription payments are temporarily paused by an administrator — please contact support. Your account, existing properties and tenants, historical records, receipts and support remain fully available in the meantime.
                            </p>
                        @endif
                    </div>
                @endif
            @endif

            {{-- ===================== Payment history (any mode, only if there's something to show) ===================== --}}
            @if ($history->isNotEmpty())
                <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden">
                    <div class="px-5 py-3 border-b border-brand-border">
                        <h3 class="text-sm font-semibold text-charcoal">Payment History &amp; Receipts</h3>
                    </div>
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-brand-slate">
                            <tr>
                                <th class="text-left px-5 py-2 font-medium">Reference</th>
                                <th class="text-left px-5 py-2 font-medium">Plan</th>
                                <th class="text-left px-5 py-2 font-medium">Amount</th>
                                <th class="text-left px-5 py-2 font-medium">Status</th>
                                <th class="text-left px-5 py-2 font-medium">M-Pesa Code</th>
                                <th class="text-right px-5 py-2 font-medium">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-brand-border">
                            @foreach ($history as $payment)
                                <tr>
                                    <td class="px-5 py-3 font-mono">{{ $payment->reference }}</td>
                                    <td class="px-5 py-3">{{ $payment->plan->name }}</td>
                                    <td class="px-5 py-3">KSh {{ number_format($payment->amount, 2) }}</td>
                                    <td class="px-5 py-3"><x-status-badge :status="$payment->status" /></td>
                                    <td class="px-5 py-3 font-mono">{{ $payment->mpesa_receipt ?? '—' }}</td>
                                    <td class="px-5 py-3 text-right">
                                        @if ($payment->status === 'pending_submission')
                                            <button wire:click="startSubmitReference({{ $payment->id }})" class="text-teal hover:underline">Submit M-Pesa Code</button>
                                        @elseif ($payment->status === 'verified')
                                            <button wire:click="downloadReceipt({{ $payment->id }})" class="text-teal hover:underline">Download Receipt</button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @elseif ($status['mode'] !== 'FREE_ACCESS')
                <p class="text-xs text-brand-slate text-center">No subscription payments yet.</p>
            @endif

            @if ($submittingPaymentId)
                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-4 max-w-md space-y-2">
                    <x-input-label for="mpesaReceipt" value="M-Pesa Transaction Code" />
                    <x-text-input id="mpesaReceipt" type="text" wire:model="mpesaReceipt" class="mt-1 block w-full" placeholder="e.g. QFT1ABCD23" />
                    <x-input-error :messages="$errors->get('mpesaReceipt')" class="mt-1" />
                    <div class="flex gap-2">
                        <x-primary-button wire:click="submitReference">Submit</x-primary-button>
                        <button wire:click="$set('submittingPaymentId', null)" class="text-sm text-brand-slate hover:underline">Cancel</button>
                    </div>
                </div>
            @endif
        </div>
    </div>
