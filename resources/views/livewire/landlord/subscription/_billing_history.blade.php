{{-- Billing History tab: payment reference, plan, billing period, amount,
     payment date, coverage dates, status, payment method, and receipt
     download — moved out of the Overview tab so it doesn't dominate it.
     Cancelled/failed attempts remain visible (transparency), filterable
     by status. --}}

<div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden">
    <div class="px-5 py-3 border-b border-brand-border flex items-center justify-between flex-wrap gap-2">
        <h3 class="text-sm font-semibold text-charcoal">Payment History &amp; Receipts</h3>
        <select wire:model.live="billingStatusFilter" class="text-xs border border-brand-border rounded-md py-1 px-2">
            <option value="all">All statuses</option>
            <option value="pending_submission">Pending submission</option>
            <option value="submitted">Submitted</option>
            <option value="verified">Verified</option>
            <option value="rejected">Rejected</option>
            <option value="cancelled">Cancelled</option>
        </select>
    </div>

    @if ($billingHistory->isNotEmpty())
        <table class="min-w-full text-sm">
            <thead class="bg-gray-50 text-brand-slate">
                <tr>
                    <th class="text-left px-5 py-2 font-medium">Reference</th>
                    <th class="text-left px-5 py-2 font-medium">Plan</th>
                    <th class="text-left px-5 py-2 font-medium">Billing Period</th>
                    <th class="text-left px-5 py-2 font-medium">Amount</th>
                    <th class="text-left px-5 py-2 font-medium">Coverage</th>
                    <th class="text-left px-5 py-2 font-medium">Status</th>
                    <th class="text-left px-5 py-2 font-medium">M-Pesa Code</th>
                    <th class="text-right px-5 py-2 font-medium">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-brand-border">
                @foreach ($billingHistory as $payment)
                    <tr>
                        <td class="px-5 py-3 font-mono">{{ $payment->reference }}</td>
                        <td class="px-5 py-3">{{ $payment->plan->name }}{{ $payment->is_upgrade ? ' (Upgrade)' : '' }}</td>
                        <td class="px-5 py-3 capitalize">{{ $payment->plan->billing_period }}</td>
                        <td class="px-5 py-3">KSh {{ number_format($payment->amount, 2) }}</td>
                        <td class="px-5 py-3">
                            @if ($payment->period_start)
                                {{ $payment->period_start->format('d M Y') }} &ndash; {{ $payment->period_end?->format('d M Y') ?? 'open' }}
                            @else
                                &mdash;
                            @endif
                        </td>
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
        <div class="px-5 py-3">{{ $billingHistory->links() }}</div>
    @else
        <p class="text-xs text-brand-slate text-center py-6">No subscription payments{{ $billingStatusFilter !== 'all' ? ' with this status' : ' yet' }}.</p>
    @endif
</div>
