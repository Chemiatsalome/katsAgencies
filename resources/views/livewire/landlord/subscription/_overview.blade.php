{{-- Overview tab: a concise summary — current access, current/upcoming
     purchased coverage, pending payment or scheduled change, available
     credit, and portfolio usage with a recommendation. No pricing
     catalogue here (that lives on Plans & Pricing) — see the redesign's
     own reasoning: the notice period must not repeat the full catalogue. --}}

{{-- A pending or rejected payment is shown up front regardless of mode —
     never represented as active/verified, and never hidden just because
     the platform happens to be in FREE_ACCESS/NOTICE_PERIOD right now. --}}
@if ($status['pending_payment'])
    <div class="bg-white shadow-sm rounded-lg border border-warning/40 p-5 space-y-3">
        <h3 class="text-sm font-semibold text-charcoal">Pending Payment</h3>
        <div class="text-sm text-brand-slate space-y-1">
            <p>Plan: <strong class="text-charcoal">{{ $status['pending_payment']->plan->name }}</strong></p>
            <p>Amount: <strong class="text-charcoal">KSh {{ number_format($status['pending_payment']->amount, 2) }}</strong></p>
        </div>
        @if ($status['pending_payment']->status === 'submitted')
            <p class="text-sm text-charcoal">
                Your payment reference <span class="font-mono">{{ $status['pending_payment']->mpesa_receipt }}</span> has been submitted and is awaiting verification by an administrator. This is not yet an active subscription.
            </p>
        @else
            <p class="text-sm text-charcoal">You have a payment request awaiting your M-Pesa code — reference <span class="font-mono">{{ $status['pending_payment']->reference }}</span>.</p>
            @if ($paymentInstructions)
                <div class="rounded-md bg-navy-light/40 border border-navy/10 p-3 text-sm text-charcoal">{{ $paymentInstructions }}</div>
            @endif
            <div class="flex gap-3 items-center pt-1">
                <x-primary-button wire:click="startSubmitReference({{ $status['pending_payment']->id }})">Submit M-Pesa Code</x-primary-button>
                <button wire:click="cancelPaymentRequest({{ $status['pending_payment']->id }})" wire:confirm="Cancel this payment request?" class="text-sm text-danger hover:underline">Cancel Request</button>
            </div>
        @endif
        <button wire:click="$set('activeTab', 'plans')" class="text-xs text-teal hover:underline">Go to Plans &amp; Pricing</button>
    </div>
@endif
@if ($status['latest_rejected_payment'] && (! $status['pending_payment']))
    <div class="rounded-md bg-danger/10 border border-danger/30 text-charcoal text-sm px-4 py-3">
        Your last payment submission (reference {{ $status['latest_rejected_payment']->reference }}) was rejected: {{ $status['latest_rejected_payment']->rejection_reason }}.
        <button wire:click="$set('activeTab', 'plans')" class="text-teal hover:underline">Choose a plan to try again</button>
    </div>
@endif

{{-- ===================== Current platform access ===================== --}}
<div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-2">
    <p class="text-xs font-semibold uppercase tracking-wide text-brand-slate">Current platform access</p>
    <div class="flex items-center gap-3">
        <p class="text-lg font-semibold text-charcoal">{{ $status['effective_label'] }}</p>
        @if ($status['mode'] !== 'FREE_ACCESS')
            <x-status-badge :status="$status['record_status']" />
        @endif
    </div>

    @if ($status['mode'] === 'FREE_ACCESS')
        <p class="text-sm text-brand-slate">
            Kats Agencies is free to use right now — no subscription is required, and every platform feature remains accessible.
        </p>

    @elseif ($status['mode'] === 'NOTICE_PERIOD')
        <p class="text-sm text-brand-slate">
            You have full access until <strong>{{ $enforcementDate?->format('d F Y') ?? 'the enforcement date is set' }}</strong>
            @if ($remainingNoticeDays !== null)
                ({{ $remainingNoticeDays }} day{{ $remainingNoticeDays === 1 ? '' : 's' }} remaining).
            @else
                .
            @endif
            No subscription payment is required today.
        </p>
        @if ($status['is_advance_scheduled'])
            <p class="text-sm text-success">
                You've paid in advance — {{ $status['subscription']->plan->name }}, scheduled to start {{ $status['subscription']->current_period_start->format('d M Y') }} and run through {{ $status['subscription']->current_period_end->format('d M Y') }}. Advance payments begin their coverage on the enforcement date without consuming your notice period.
            </p>
        @endif

        <details class="mt-2 text-sm">
            <summary class="cursor-pointer text-teal hover:underline">Learn more about the subscription changes</summary>
            <p class="mt-2 text-brand-slate">
                Nothing is restricted today. Choose a plan in advance on the Plans &amp; Pricing tab and your paid period will begin on the enforcement date above — paying now does not use up any of your remaining free-access time.
            </p>
            @if (count($activeRestrictionLabels) > 0)
                <p class="mt-2 text-xs font-semibold text-charcoal">Upcoming restrictions once enforced</p>
                <ul class="text-xs text-brand-slate list-disc pl-4 mt-1">
                    @foreach ($activeRestrictionLabels as $label)
                        <li>{{ $label }}</li>
                    @endforeach
                </ul>
            @endif
        </details>

        @if ($noticeAnnouncement)
            <div class="rounded-md bg-navy-light/40 border border-navy/10 p-3 mt-2">
                <p class="text-sm font-semibold text-charcoal">{{ $noticeAnnouncement->title }}</p>
                <div class="text-sm text-charcoal mt-1">{!! $noticeAnnouncement->body !!}</div>
            </div>
        @endif

    @else
        @if ($status['is_entitled'])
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
        @else
            <p class="text-sm text-brand-slate">
                Access to some features is limited until you {{ $status['entitlement_reason'] === 'expired_over_free_capacity' ? 'choose a plan' : 'subscribe' }}. Your account, existing properties and tenants,
                historical financial records, receipts, announcements and support all remain fully available.
            </p>
            @if ($status['entitlement_reason'] === 'expired_over_free_capacity')
                <p class="text-sm text-warning">Your current portfolio is larger than the Free plan allows, so Free isn't offered automatically — choose a paid plan, or reduce your portfolio first.</p>
            @elseif ($canActivateFree)
                <p class="text-sm text-brand-slate">You're eligible for the Free plan — see Plans &amp; Pricing.</p>
            @endif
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
        @endif
        <button wire:click="$set('activeTab', 'plans')" class="text-xs text-teal hover:underline">View Plans &amp; Pricing</button>
    @endif
</div>

{{-- ===================== Scheduled plan change ===================== --}}
@if ($status['subscription']?->hasPendingPlanChange())
    <div class="bg-white shadow-sm rounded-lg border border-navy/20 p-5 space-y-2">
        <p class="text-xs font-semibold uppercase tracking-wide text-brand-slate">Scheduled Plan Change</p>
        <p class="text-sm text-charcoal">
            {{ $status['subscription']->pending_change_type === 'downgrade' ? 'Downgrading' : 'Changing billing frequency' }} to
            <strong>{{ $status['subscription']->pendingPlan?->name }}</strong>
            on {{ $status['subscription']->pending_change_effective_at->format('d M Y') }}.
        </p>
        <button wire:click="cancelScheduledChange" wire:confirm="Cancel this scheduled plan change?" class="text-sm text-danger hover:underline">Cancel Scheduled Change</button>
    </div>
@endif

{{-- ===================== Available credit ===================== --}}
@if ((float) $creditBalance > 0)
    <div class="bg-white shadow-sm rounded-lg border border-success/30 p-5 space-y-1">
        <p class="text-xs font-semibold uppercase tracking-wide text-brand-slate">Available Subscription Credit</p>
        <p class="text-lg font-semibold text-success">KSh {{ number_format($creditBalance, 2) }}</p>
        <p class="text-xs text-brand-slate">Automatically applied toward your next upgrade or renewal.</p>
    </div>
@endif

{{-- ===================== Portfolio usage ===================== --}}
<div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-3">
    <p class="text-xs font-semibold uppercase tracking-wide text-brand-slate">Your Portfolio</p>
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        @foreach ([['properties', 'Properties'], ['units', 'Units'], ['team_seats', 'Team seats']] as [$key, $label])
            <div>
                <p class="text-xs text-brand-slate">{{ $label }}</p>
                <p class="text-lg font-semibold text-charcoal">
                    {{ $usage[$key] }}{{ $limits[$key] !== null ? ' / '.$limits[$key] : '' }}
                </p>
                @if ($limits[$key] !== null)
                    <div class="h-1.5 w-full bg-gray-100 rounded-full mt-1 overflow-hidden">
                        <div class="h-full {{ $usage[$key] >= $limits[$key] ? 'bg-danger' : 'bg-teal' }}" style="width: {{ $limits[$key] > 0 ? min(100, round($usage[$key] / $limits[$key] * 100)) : 100 }}%"></div>
                    </div>
                @else
                    <p class="text-xs text-brand-slate mt-1">Unlimited</p>
                @endif
            </div>
        @endforeach
    </div>
    @if ($recommendedTier && $recommendedTier->id !== $status['subscription']?->plan?->plan_tier_id)
        <p class="text-sm text-brand-slate pt-2 border-t border-brand-border">
            Recommended plan: <strong class="text-charcoal">{{ $recommendedTier->name }}</strong> — based on your current portfolio size.
            <button wire:click="$set('activeTab', 'plans')" class="text-teal hover:underline">View on Plans &amp; Pricing</button>
        </p>
    @endif
</div>
