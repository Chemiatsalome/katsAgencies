{{-- Expects $account in scope — included from both the Individual Meters and Shared/Landlord-Managed sections, since both now go through the same recordBill()/allocation pipeline (individual via 'individual_direct'). --}}
@if ($account->masterBills->isNotEmpty())
    <div class="mt-3 pt-3 border-t border-brand-border space-y-3">
        @foreach ($account->masterBills as $bill)
            <div class="bg-offwhite rounded-md p-3">
                <div class="flex items-center justify-between text-sm">
                    <span class="text-charcoal font-medium">KSh {{ number_format($bill->total_amount, 2) }} — {{ \Illuminate\Support\Str::headline($bill->allocation_method) }}</span>
                    <span class="text-xs text-brand-slate">{{ $bill->billing_period_start->format('d M') }} – {{ $bill->billing_period_end->format('d M Y') }}</span>
                </div>
                @if ($bill->allocations->isNotEmpty())
                    <table class="min-w-full text-xs mt-2">
                        <tbody class="divide-y divide-gray-200">
                            @foreach ($bill->allocations as $allocation)
                                @php
                                    $outstanding = $allocation->outstandingBalance();
                                    $pendingReports = $allocation->paymentReports->where('status', 'tenant_reported');
                                @endphp
                                <tr>
                                    <td class="py-1 pr-3 text-brand-slate">{{ $allocation->tenancy->tenant->name ?? '—' }} ({{ $allocation->house->house_number ?? '—' }})</td>
                                    <td class="py-1 pr-3 text-charcoal font-medium">KSh {{ number_format($allocation->allocated_amount, 2) }}</td>
                                    <td class="py-1 pr-3 {{ $outstanding > 0 ? 'text-warning' : 'text-success' }}">{{ $outstanding > 0 ? 'KSh '.number_format($outstanding, 2).' due' : 'Settled' }}</td>
                                    <td class="py-1 pr-3">
                                        @if ($pendingReports->isNotEmpty())
                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-warning/10 text-warning">{{ $pendingReports->count() }} payment report(s) awaiting review</span>
                                        @endif
                                    </td>
                                    <td class="py-1 text-right">
                                        @can('record', \App\Models\UtilityAllocationSettlement::class)
                                            @if ($outstanding > 0)
                                                <button wire:click="startSettle({{ $allocation->id }})" wire:loading.attr="disabled" wire:target="startSettle({{ $allocation->id }})" class="text-teal hover:underline font-medium disabled:opacity-50">Record settlement</button>
                                            @endif
                                        @endcan
                                    </td>
                                </tr>
                                @if ($settlingAllocationId === $allocation->id)
                                    <tr>
                                        <td colspan="5" class="py-2">
                                            <div class="flex flex-wrap items-end gap-3">
                                                <div>
                                                    <x-input-label value="Amount paid" />
                                                    <x-text-input type="number" step="0.01" wire:model="settlement_amount" class="mt-1 w-32" />
                                                    <x-input-error :messages="$errors->get('settlement_amount')" class="mt-1" />
                                                </div>
                                                <div>
                                                    <x-input-label value="Date" />
                                                    <x-text-input type="date" wire:model="settlement_date" class="mt-1" />
                                                </div>
                                                <div class="flex-1 min-w-[10rem]">
                                                    <x-input-label value="Notes (optional)" />
                                                    <x-text-input type="text" wire:model="settlement_notes" class="mt-1 block w-full" />
                                                </div>
                                                <x-primary-button type="button" wire:click="recordSettlement" wire:loading.attr="disabled" wire:target="recordSettlement">Save</x-primary-button>
                                                <x-secondary-button type="button" wire:click="cancelSettle">Cancel</x-secondary-button>
                                            </div>
                                        </td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                @else
                    <p class="text-xs text-brand-slate mt-1">Not allocated to any tenant.</p>
                @endif
            </div>
        @endforeach
    </div>
@endif
