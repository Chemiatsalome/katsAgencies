@if ($pendingReadingReviews->isNotEmpty())
    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-4">
        <p class="text-sm font-semibold text-charcoal mb-3">Pending Meter Readings</p>
        <div class="space-y-3">
            @foreach ($pendingReadingReviews as $reading)
                <div class="border border-brand-border rounded-md p-3" wire:key="pending-reading-{{ $reading->id }}">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm text-charcoal font-medium">{{ $reading->utilityAccount->house->house_number ?? '—' }} — {{ $reading->reading_value }}</p>
                            <p class="text-xs text-brand-slate">{{ $reading->reading_date->format('d M Y') }} · {{ $reading->tenancy->tenant->name ?? '—' }}</p>
                        </div>
                        @can('review', $reading)
                            <div class="space-x-2">
                                <button wire:click="verifyReading({{ $reading->id }})" wire:loading.attr="disabled" wire:target="verifyReading({{ $reading->id }})" class="text-success hover:underline text-xs font-medium disabled:opacity-50">Verify</button>
                                <button wire:click="startReviewReading({{ $reading->id }})" wire:loading.attr="disabled" wire:target="startReviewReading({{ $reading->id }})" class="text-danger hover:underline text-xs font-medium disabled:opacity-50">Dispute</button>
                            </div>
                        @endcan
                    </div>
                    @if ($reviewingReadingId === $reading->id)
                        <div class="mt-3 pt-3 border-t border-brand-border flex items-end gap-3">
                            <div class="flex-1">
                                <x-input-label value="Reason" />
                                <x-text-input type="text" wire:model="reading_dispute_reason" class="mt-1 block w-full" />
                                <x-input-error :messages="$errors->get('reading_dispute_reason')" class="mt-1" />
                            </div>
                            <x-primary-button type="button" wire:click="disputeReading" wire:loading.attr="disabled" wire:target="disputeReading">Confirm Dispute</x-primary-button>
                            <x-secondary-button type="button" wire:click="cancelReviewReading">Cancel</x-secondary-button>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
@endif

{{-- ===================== Individual water accounts ===================== --}}
<div class="bg-white shadow-sm rounded-lg border border-brand-border p-4">
    <p class="text-sm font-semibold text-charcoal mb-3">Individual Meters</p>
    <div class="space-y-3">
        @forelse ($individualWaterAccounts as $account)
            <div class="border border-brand-border rounded-md p-3" wire:key="individual-water-{{ $account->id }}">
                <div class="flex items-center justify-between">
                    <p class="text-sm text-charcoal font-medium">{{ $account->house->house_number ?? '—' }}</p>
                    <div class="space-x-3">
                        @can('record', \App\Models\UtilityMeterReading::class)
                            <button wire:click="startRecordReading({{ $account->id }})" wire:loading.attr="disabled" wire:target="startRecordReading({{ $account->id }})" class="text-teal hover:underline text-xs font-medium disabled:opacity-50">Record reading</button>
                        @endcan
                        @can('record', \App\Models\UtilityMasterBill::class)
                            <button wire:click="startRecordBill({{ $account->id }})" wire:loading.attr="disabled" wire:target="startRecordBill({{ $account->id }})" class="text-teal hover:underline text-xs font-medium disabled:opacity-50">Record bill</button>
                        @endcan
                    </div>
                </div>

                @if ($showRecordReadingForm && $reading_account_id === $account->id)
                    <div class="mt-3 pt-3 border-t border-brand-border flex flex-wrap items-end gap-3">
                        <div>
                            <x-input-label value="Reading" />
                            <x-text-input type="number" step="0.001" wire:model="reading_value_input" class="mt-1 w-32" />
                            <x-input-error :messages="$errors->get('reading_value_input')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label value="Date" />
                            <x-text-input type="date" wire:model="reading_date_input" class="mt-1" />
                            <x-input-error :messages="$errors->get('reading_date_input')" class="mt-1" />
                        </div>
                        <x-primary-button type="button" wire:click="recordReading" wire:loading.attr="disabled" wire:target="recordReading">Save</x-primary-button>
                        <x-secondary-button type="button" wire:click="cancelRecordReading">Cancel</x-secondary-button>
                    </div>
                @endif

                @if ($showRecordBillForm && $bill_account_id === $account->id)
                    @include('livewire.utilities.partials.record-bill-form')
                @endif

                @if ($account->meterReadings->isNotEmpty())
                    <table class="min-w-full text-xs mt-2">
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($account->meterReadings->take(5) as $reading)
                                <tr>
                                    <td class="py-1 pr-3 text-brand-slate">{{ $reading->reading_date->format('d M Y') }}</td>
                                    <td class="py-1 pr-3 text-charcoal">{{ $reading->reading_value }}</td>
                                    <td class="py-1"><x-status-badge :status="$reading->verification_status" /></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif

                @include('livewire.utilities.partials.water-bills-list')
            </div>
        @empty
            <p class="text-sm text-brand-slate">No individually-metered water accounts yet.</p>
        @endforelse
    </div>
</div>

{{-- ===================== Shared / landlord-managed water accounts ===================== --}}
<div class="bg-white shadow-sm rounded-lg border border-brand-border p-4">
    <p class="text-sm font-semibold text-charcoal mb-3">Shared &amp; Landlord-Managed Accounts</p>
    <div class="space-y-4">
        @forelse ($sharedWaterAccounts as $account)
            <div class="border border-brand-border rounded-md p-3" wire:key="shared-water-{{ $account->id }}">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm text-charcoal font-medium">{{ $account->property->name }} — {{ \Illuminate\Support\Str::headline($account->arrangement) }}</p>
                        <p class="text-xs text-brand-slate">{{ $account->activeSpaces->count() }} space(s) covered</p>
                    </div>
                    @can('record', \App\Models\UtilityMasterBill::class)
                        <button wire:click="startRecordBill({{ $account->id }})" wire:loading.attr="disabled" wire:target="startRecordBill({{ $account->id }})" class="text-teal hover:underline text-xs font-medium disabled:opacity-50">Record bill</button>
                    @endcan
                </div>

                @if ($showRecordBillForm && $bill_account_id === $account->id)
                    @include('livewire.utilities.partials.record-bill-form')
                @endif

                @include('livewire.utilities.partials.water-bills-list')
            </div>
        @empty
            <p class="text-sm text-brand-slate">No shared or landlord-managed water accounts yet.</p>
        @endforelse
    </div>
</div>

{{-- ===================== Water payment reports ===================== --}}
<div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden">
    <div class="px-4 py-3 border-b border-brand-border">
        <p class="text-sm font-semibold text-charcoal">Water Payment Reports</p>
        <p class="text-xs text-brand-slate mt-0.5">Tenant-reported — acknowledging means it was reviewed, not that it was independently verified or applied as a settlement. Use "Record settlement" above to actually apply a confirmed payment.</p>
    </div>
    <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
            <thead class="bg-gray-50 text-brand-slate">
                <tr>
                    <th class="text-left px-4 py-2 font-medium">Space</th>
                    <th class="text-left px-4 py-2 font-medium">Tenant</th>
                    <th class="text-right px-4 py-2 font-medium">Reported</th>
                    <th class="text-left px-4 py-2 font-medium">Payment Date</th>
                    <th class="text-left px-4 py-2 font-medium">Report</th>
                    <th class="text-left px-4 py-2 font-medium">Status</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse ($waterPaymentReports as $report)
                    <tr wire:key="water-payment-report-{{ $report->id }}">
                        <td class="px-4 py-2.5 text-charcoal">{{ $report->allocation->house->house_number ?? '—' }}</td>
                        <td class="px-4 py-2.5 text-brand-slate">{{ $report->allocation->tenancy->tenant->name ?? '—' }}</td>
                        <td class="px-4 py-2.5 text-right text-charcoal font-medium">KSh {{ number_format($report->reported_amount, 2) }}</td>
                        <td class="px-4 py-2.5 text-brand-slate">{{ $report->payment_date->format('d M Y') }}</td>
                        <td class="px-4 py-2.5 text-brand-slate">{{ $report->is_latest_report ? 'Latest' : 'Previous' }}</td>
                        <td class="px-4 py-2.5"><x-status-badge :status="$report->displayStatusKey()" /></td>
                        <td class="px-4 py-2.5 text-right whitespace-nowrap space-x-2">
                            @can('review', $report)
                                @if ($report->status === 'tenant_reported')
                                    <button wire:click="acknowledgeWaterPaymentReport({{ $report->id }})" wire:loading.attr="disabled" wire:target="acknowledgeWaterPaymentReport({{ $report->id }})" class="text-success hover:underline text-xs font-medium disabled:opacity-50">Acknowledge</button>
                                    <button wire:click="startDisputeWaterPaymentReport({{ $report->id }})" wire:loading.attr="disabled" wire:target="startDisputeWaterPaymentReport({{ $report->id }})" class="text-danger hover:underline text-xs font-medium disabled:opacity-50">Dispute</button>
                                @endif
                            @endcan
                        </td>
                    </tr>
                    @if ($reviewingWaterPaymentReportId === $report->id)
                        <tr wire:key="water-payment-report-dispute-{{ $report->id }}">
                            <td colspan="7" class="px-4 py-3 bg-offwhite">
                                <div class="flex items-end gap-3">
                                    <div class="flex-1">
                                        <x-input-label value="Reason" />
                                        <x-text-input type="text" wire:model="water_payment_dispute_reason" class="mt-1 block w-full" />
                                        <x-input-error :messages="$errors->get('water_payment_dispute_reason')" class="mt-1" />
                                    </div>
                                    <x-primary-button type="button" wire:click="disputeWaterPaymentReport" wire:loading.attr="disabled" wire:target="disputeWaterPaymentReport">Confirm Dispute</x-primary-button>
                                    <x-secondary-button type="button" wire:click="cancelDisputeWaterPaymentReport">Cancel</x-secondary-button>
                                </div>
                            </td>
                        </tr>
                    @endif
                @empty
                    <tr><td colspan="7" class="px-4 py-6 text-center text-brand-slate">No water payment reports yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
