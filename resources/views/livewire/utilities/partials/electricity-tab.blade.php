@if ($missingBalanceSubmissions->isNotEmpty())
    <div class="bg-warning/10 border border-warning/30 rounded-md p-4">
        <p class="text-sm font-semibold text-charcoal">Missing balance reports</p>
        <p class="text-xs text-brand-slate mt-1">These individual accounts have no report within the configured reporting period.</p>
        <ul class="mt-2 text-xs text-charcoal list-disc pl-4 space-y-0.5">
            @foreach ($missingBalanceSubmissions as $account)
                <li>{{ $account->house->house_number ?? '—' }} ({{ $account->house->block->property->name ?? '' }}) — account {{ $account->account_or_meter_number }}</li>
            @endforeach
        </ul>
    </div>
@endif

@if ($pendingAccountSubmissions->isNotEmpty())
    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-4">
        <p class="text-sm font-semibold text-charcoal mb-3">Pending Account Number Submissions</p>
        <div class="space-y-3">
            @foreach ($pendingAccountSubmissions as $account)
                <div class="border border-brand-border rounded-md p-3" wire:key="pending-account-{{ $account->id }}">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm text-charcoal font-medium">{{ $account->house->house_number ?? '—' }}</p>
                            <p class="text-xs text-brand-slate">Submitted number: <span class="font-medium text-charcoal">{{ $account->account_or_meter_number }}</span></p>
                            @if ($account->house?->currentTenancy?->tenant)
                                <p class="text-xs text-brand-slate">Tenant: {{ $account->house->currentTenancy->tenant->name }}</p>
                            @endif
                        </div>
                        @can('reviewSubmission', $account)
                            <div class="space-x-2">
                                <button wire:click="verifyAccountNumber({{ $account->id }})" wire:loading.attr="disabled" wire:target="verifyAccountNumber({{ $account->id }})" class="text-success hover:underline text-xs font-medium disabled:opacity-50">Verify</button>
                                <button wire:click="startReviewAccountNumber({{ $account->id }})" wire:loading.attr="disabled" wire:target="startReviewAccountNumber({{ $account->id }})" class="text-danger hover:underline text-xs font-medium disabled:opacity-50">Reject</button>
                            </div>
                        @endcan
                    </div>

                    @if ($reviewingAccountNumberId === $account->id)
                        <div class="mt-3 pt-3 border-t border-brand-border flex items-end gap-3">
                            <div class="flex-1">
                                <x-input-label value="Reason" />
                                <x-text-input type="text" wire:model="account_reject_reason" class="mt-1 block w-full" placeholder="e.g. Number doesn't match KPLC's format" />
                                <x-input-error :messages="$errors->get('account_reject_reason')" class="mt-1" />
                            </div>
                            <x-primary-button type="button" wire:click="rejectAccountNumber" wire:loading.attr="disabled" wire:target="rejectAccountNumber">Confirm Reject</x-primary-button>
                            <x-secondary-button type="button" wire:click="cancelReviewAccountNumber">Cancel</x-secondary-button>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
@endif

<div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden">
    <div class="px-4 py-3 border-b border-brand-border">
        <p class="text-sm font-semibold text-charcoal">KPLC Balance Reports</p>
        <p class="text-xs text-brand-slate mt-0.5">Tenant-reported — acknowledging means a landlord reviewed it, not that Kats verified it against KPLC.</p>
    </div>
    <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
            <thead class="bg-gray-50 text-brand-slate">
                <tr>
                    <th class="text-left px-4 py-2 font-medium">Space</th>
                    <th class="text-left px-4 py-2 font-medium">Tenant</th>
                    <th class="text-right px-4 py-2 font-medium">Reported</th>
                    <th class="text-left px-4 py-2 font-medium">Checked</th>
                    <th class="text-left px-4 py-2 font-medium">Report</th>
                    <th class="text-left px-4 py-2 font-medium">Status</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse ($balanceSubmissions as $submission)
                    <tr wire:key="submission-{{ $submission->id }}">
                        <td class="px-4 py-2.5 text-charcoal">{{ $submission->utilityAccount->house->house_number ?? '—' }}</td>
                        <td class="px-4 py-2.5 text-brand-slate">{{ $submission->tenancy->tenant->name ?? '—' }}</td>
                        <td class="px-4 py-2.5 text-right text-charcoal font-medium">KSh {{ number_format($submission->reported_balance, 2) }}</td>
                        <td class="px-4 py-2.5 text-brand-slate">{{ $submission->checked_at->format('d M Y') }}</td>
                        <td class="px-4 py-2.5 text-brand-slate">{{ $submission->is_latest_report ? 'Latest' : 'Previous' }}</td>
                        <td class="px-4 py-2.5"><x-status-badge :status="$submission->displayStatusKey()" /></td>
                        <td class="px-4 py-2.5 text-right whitespace-nowrap space-x-2">
                            @can('review', $submission)
                                @if ($submission->status === 'tenant_reported')
                                    <button wire:click="acknowledgeSubmission({{ $submission->id }})" wire:loading.attr="disabled" wire:target="acknowledgeSubmission({{ $submission->id }})" class="text-success hover:underline text-xs font-medium disabled:opacity-50">Acknowledge</button>
                                    <button wire:click="startDisputeSubmission({{ $submission->id }})" wire:loading.attr="disabled" wire:target="startDisputeSubmission({{ $submission->id }})" class="text-danger hover:underline text-xs font-medium disabled:opacity-50">Dispute</button>
                                @endif
                            @endcan
                        </td>
                    </tr>
                    @if ($reviewingSubmissionId === $submission->id)
                        <tr wire:key="submission-dispute-{{ $submission->id }}">
                            <td colspan="7" class="px-4 py-3 bg-offwhite">
                                <div class="flex items-end gap-3">
                                    <div class="flex-1">
                                        <x-input-label value="Reason" />
                                        <x-text-input type="text" wire:model="submission_dispute_reason" class="mt-1 block w-full" />
                                        <x-input-error :messages="$errors->get('submission_dispute_reason')" class="mt-1" />
                                    </div>
                                    <x-primary-button type="button" wire:click="disputeSubmission" wire:loading.attr="disabled" wire:target="disputeSubmission">Confirm Dispute</x-primary-button>
                                    <x-secondary-button type="button" wire:click="cancelDisputeSubmission">Cancel</x-secondary-button>
                                </div>
                            </td>
                        </tr>
                    @endif
                @empty
                    <tr><td colspan="7" class="px-4 py-6 text-center text-brand-slate">No balance reports yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
