    <div>
        <x-slot name="header">
            <h2 class="font-semibold text-xl text-charcoal leading-tight">Utilities</h2>
        </x-slot>

        <div class="py-8">
            <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">

                @if (session('status'))
                    <div data-flash-status class="bg-green-50 border border-green-200 text-green-800 text-sm rounded-md px-4 py-2">{{ session('status') }}</div>
                @endif

                @if (! $tenancy)
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 text-sm text-brand-slate">
                        Utilities become available once you have an active tenancy.
                    </div>
                @else

                    {{-- ===================== ELECTRICITY ===================== --}}
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-4">
                        <h3 class="text-sm font-semibold text-charcoal">Electricity</h3>

                        @if (! $electricityAccount)
                            <p class="text-sm text-brand-slate">
                                @if ($electricityArrangementLabel === 'included')
                                    Electricity is included in your rent — nothing to report here.
                                @else
                                    Your landlord hasn't configured an electricity account for your space yet.
                                @endif
                            </p>
                        @elseif ($electricityAccount->arrangement !== 'individual')
                            <p class="text-sm text-brand-slate">
                                Your electricity is on a shared account managed by your landlord. You don't need to register or report a balance for it yourself.
                            </p>
                        @else
                            <div class="grid grid-cols-2 gap-4 text-sm">
                                <div>
                                    <p class="text-brand-slate">KPLC Account Number</p>
                                    <p class="font-medium text-charcoal">{{ $electricityAccount->account_or_meter_number ?: 'Not yet provided' }}</p>
                                </div>
                                <div>
                                    <p class="text-brand-slate">Status</p>
                                    @if ($electricityAccount->account_number_verified_at)
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-success/10 text-success">Verified</span>
                                    @elseif ($electricityAccount->account_or_meter_number)
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-warning/10 text-warning">Submitted — awaiting landlord review</span>
                                    @else
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-gray-100 text-brand-slate">Not yet provided</span>
                                    @endif
                                </div>
                            </div>

                            @if (! $electricityAccount->account_or_meter_number && ! $showAccountNumberForm)
                                <button wire:click="openAccountNumberForm" wire:loading.attr="disabled" wire:target="openAccountNumberForm" class="text-teal hover:underline text-sm font-medium disabled:opacity-50">
                                    Submit your KPLC account number
                                </button>
                            @endif

                            @if ($showAccountNumberForm)
                                <div class="border-t border-brand-border pt-4 space-y-3">
                                    <div>
                                        <x-input-label value="KPLC account number" />
                                        <x-text-input type="text" wire:model="account_number_input" class="mt-1 block w-full" />
                                        <x-input-error :messages="$errors->get('account_number_input')" class="mt-1" />
                                    </div>
                                    <div>
                                        <x-input-label value="Supporting screenshot (optional)" />
                                        <input type="file" wire:model="account_number_evidence" accept=".pdf,.jpg,.jpeg,.png" class="mt-1 block w-full text-sm">
                                        <div wire:loading wire:target="account_number_evidence" class="text-xs text-brand-slate mt-1">Uploading…</div>
                                        <x-input-error :messages="$errors->get('account_number_evidence')" class="mt-1" />
                                    </div>
                                    <div class="flex items-center gap-3">
                                        <x-primary-button type="button" wire:click="submitAccountNumber" wire:loading.attr="disabled" wire:target="submitAccountNumber">Submit</x-primary-button>
                                        <x-secondary-button type="button" wire:click="cancelAccountNumberForm">Cancel</x-secondary-button>
                                    </div>
                                </div>
                            @endif

                            <div class="border-t border-brand-border pt-4 space-y-3">
                                <p class="text-sm font-semibold text-charcoal">Pay KPLC Directly</p>
                                <p class="text-xs text-brand-slate">
                                    Electricity is paid directly to KPLC — Kats Agencies never collects this payment. Pay via M-Pesa Paybill <span class="font-semibold text-charcoal">888888</span> (KPLC Postpaid), using your KPLC account number above as the account reference. Do not use Paybill 888880 — that's for prepaid tokens only, not your postpaid account.
                                </p>
                                <p class="text-xs text-brand-slate">
                                    To check your outstanding balance: text your meter/account number to <span class="font-semibold text-charcoal">97771</span>, use the KPLC self-service bill-enquiry page, or the official MyPower app.
                                </p>

                                <div>
                                    <p class="text-brand-slate text-xs">Current reported balance</p>
                                    <p class="font-medium text-charcoal">
                                        @if ($latestBalanceSubmission)
                                            KSh {{ number_format($latestBalanceSubmission->reported_balance, 2) }}
                                            <span class="ml-1"><x-status-badge :status="$latestBalanceSubmission->displayStatusKey()" /></span>
                                        @else
                                            <span class="text-brand-slate font-normal text-sm">Not yet reported</span>
                                        @endif
                                    </p>
                                </div>

                                <div class="flex items-center gap-4">
                                    @if (! $showBalanceForm)
                                        <button wire:click="openBalanceForm" wire:loading.attr="disabled" wire:target="openBalanceForm" class="text-teal hover:underline text-sm font-medium disabled:opacity-50">
                                            Report your current balance
                                        </button>
                                    @endif

                                    @if (! $latestBalanceSubmission || (float) $latestBalanceSubmission->reported_balance > 0)
                                        @if (! $showMarkAsPaidForm)
                                            <button wire:click="openMarkAsPaidForm" wire:loading.attr="disabled" wire:target="openMarkAsPaidForm" class="text-sm font-medium text-white bg-teal rounded-md px-4 py-2 disabled:opacity-50">
                                                Mark as Paid
                                            </button>
                                        @endif
                                    @endif
                                </div>

                                @if ($showMarkAsPaidForm)
                                    <div class="border border-brand-border rounded-md p-4 space-y-3 bg-offwhite">
                                        <p class="text-sm font-medium text-charcoal">Confirm your KPLC payment</p>
                                        <div>
                                            <p class="text-brand-slate text-xs">KPLC Account Number</p>
                                            <p class="font-medium text-charcoal">{{ $electricityAccount->account_or_meter_number }}</p>
                                        </div>
                                        <label class="flex items-start gap-2 text-sm text-charcoal">
                                            <input type="checkbox" wire:model="markPaid_confirmed" class="mt-0.5 rounded border-gray-300">
                                            I confirm that I have paid Kenya Power.
                                        </label>
                                        <x-input-error :messages="$errors->get('markPaid_confirmed')" class="mt-1" />
                                        <div>
                                            <x-input-label value="Latest outstanding balance shown by KPLC (KSh)" />
                                            <x-text-input type="number" step="0.01" wire:model="markPaid_balance_amount" class="mt-1 block w-full" />
                                            <x-input-error :messages="$errors->get('markPaid_balance_amount')" class="mt-1" />
                                            <p class="text-xs text-brand-slate mt-1">Defaults to KSh 0.00 — change this if KPLC still shows a remaining balance.</p>
                                        </div>
                                        <div>
                                            <x-input-label value="M-Pesa transaction reference (optional)" />
                                            <x-text-input type="text" wire:model="markPaid_reference" class="mt-1 block w-full" />
                                        </div>
                                        <div>
                                            <x-input-label value="Payment confirmation screenshot (optional)" />
                                            <input type="file" wire:model="markPaid_evidence" accept=".pdf,.jpg,.jpeg,.png" class="mt-1 block w-full text-sm">
                                            <div wire:loading wire:target="markPaid_evidence" class="text-xs text-brand-slate mt-1">Uploading…</div>
                                        </div>
                                        <p class="text-xs text-brand-slate">This records what you reported — your landlord reviews it, Kats does not independently verify it with KPLC.</p>
                                        <div class="flex items-center gap-3">
                                            <x-primary-button type="button" wire:click="submitMarkAsPaid" wire:loading.attr="disabled" wire:target="submitMarkAsPaid">Submit</x-primary-button>
                                            <x-secondary-button type="button" wire:click="cancelMarkAsPaidForm">Cancel</x-secondary-button>
                                        </div>
                                    </div>
                                @endif

                                @if ($showBalanceForm)
                                    <div class="space-y-3">
                                        <div class="grid grid-cols-2 gap-4">
                                            <div>
                                                <x-input-label value="Reported balance (KSh)" />
                                                <x-text-input type="number" step="0.01" wire:model="balance_amount" class="mt-1 block w-full" />
                                                <x-input-error :messages="$errors->get('balance_amount')" class="mt-1" />
                                            </div>
                                            <div>
                                                <x-input-label value="Date checked" />
                                                <x-text-input type="date" wire:model="balance_checked_at" class="mt-1 block w-full" />
                                                <x-input-error :messages="$errors->get('balance_checked_at')" class="mt-1" />
                                            </div>
                                        </div>
                                        <div>
                                            <x-input-label value="Reference (optional)" />
                                            <x-text-input type="text" wire:model="balance_reference" class="mt-1 block w-full" />
                                        </div>
                                        <div>
                                            <x-input-label value="Screenshot (optional)" />
                                            <input type="file" wire:model="balance_evidence" accept=".pdf,.jpg,.jpeg,.png" class="mt-1 block w-full text-sm">
                                            <div wire:loading wire:target="balance_evidence" class="text-xs text-brand-slate mt-1">Uploading…</div>
                                        </div>
                                        <p class="text-xs text-brand-slate">This is recorded as what you reported — your landlord reviews it, Kats does not independently verify it against KPLC.</p>
                                        <div class="flex items-center gap-3">
                                            <x-primary-button type="button" wire:click="submitBalance" wire:loading.attr="disabled" wire:target="submitBalance">Submit</x-primary-button>
                                            <x-secondary-button type="button" wire:click="cancelBalanceForm">Cancel</x-secondary-button>
                                        </div>
                                    </div>
                                @endif

                                @if ($balanceHistory->isNotEmpty())
                                    <div class="mt-3">
                                        <p class="text-xs font-semibold text-brand-slate uppercase tracking-wide mb-2">Your Reports</p>
                                        <table class="min-w-full text-xs">
                                            <tbody class="divide-y divide-gray-100">
                                                @foreach ($balanceHistory as $report)
                                                    <tr>
                                                        <td class="py-1.5 pr-3 text-brand-slate">{{ $report->checked_at->format('d M Y') }}</td>
                                                        <td class="py-1.5 pr-3 text-charcoal font-medium">KSh {{ number_format($report->reported_balance, 2) }}</td>
                                                        <td class="py-1.5 pr-3 text-brand-slate">{{ $latestBalanceSubmission && $report->id === $latestBalanceSubmission->id ? 'Latest report' : 'Previous report' }}</td>
                                                        <td class="py-1.5"><x-status-badge :status="$report->displayStatusKey()" /></td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif
                            </div>
                        @endif
                    </div>

                    {{-- ===================== WATER ===================== --}}
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-4">
                        <h3 class="text-sm font-semibold text-charcoal">Water</h3>

                        @if (! $waterAccount)
                            <p class="text-sm text-brand-slate">
                                @if ($waterArrangementLabel === 'included')
                                    Water is included in your rent — nothing to report here.
                                @else
                                    Your landlord hasn't configured a water account for your space yet.
                                @endif
                            </p>
                        @elseif ($waterAccount->arrangement === 'individual')
                            <p class="text-xs text-brand-slate">You have your own water meter. Submit periodic readings below.</p>

                            @if ($nextWaterReadingDue)
                                <p class="text-xs text-brand-slate">
                                    Next reading due: <span class="font-medium text-charcoal">{{ $nextWaterReadingDue->format('d M Y') }}</span>
                                    @if ($nextWaterReadingDue->isPast())
                                        <span class="text-warning font-medium">(overdue)</span>
                                    @endif
                                </p>
                            @endif

                            @if (! $showReadingForm)
                                <button wire:click="openReadingForm" wire:loading.attr="disabled" wire:target="openReadingForm" class="text-teal hover:underline text-sm font-medium disabled:opacity-50">
                                    Submit a meter reading
                                </button>
                            @endif

                            @if ($showReadingForm)
                                <div class="space-y-3">
                                    <div class="grid grid-cols-2 gap-4">
                                        <div>
                                            <x-input-label value="Reading" />
                                            <x-text-input type="number" step="0.001" wire:model="reading_value" class="mt-1 block w-full" />
                                            <x-input-error :messages="$errors->get('reading_value')" class="mt-1" />
                                        </div>
                                        <div>
                                            <x-input-label value="Date" />
                                            <x-text-input type="date" wire:model="reading_date" class="mt-1 block w-full" />
                                            <x-input-error :messages="$errors->get('reading_date')" class="mt-1" />
                                        </div>
                                    </div>
                                    <div>
                                        <x-input-label value="Photo (optional)" />
                                        <input type="file" wire:model="reading_evidence" accept=".pdf,.jpg,.jpeg,.png" class="mt-1 block w-full text-sm">
                                        <div wire:loading wire:target="reading_evidence" class="text-xs text-brand-slate mt-1">Uploading…</div>
                                    </div>
                                    <div class="flex items-center gap-3">
                                        <x-primary-button type="button" wire:click="submitReading" wire:loading.attr="disabled" wire:target="submitReading">Submit</x-primary-button>
                                        <x-secondary-button type="button" wire:click="cancelReadingForm">Cancel</x-secondary-button>
                                    </div>
                                </div>
                            @endif

                            @if ($readingHistory->isNotEmpty())
                                <div class="mt-3">
                                    <p class="text-xs font-semibold text-brand-slate uppercase tracking-wide mb-2">Your Readings</p>
                                    <table class="min-w-full text-xs">
                                        <tbody class="divide-y divide-gray-100">
                                            @foreach ($readingHistory as $reading)
                                                <tr>
                                                    <td class="py-1.5 pr-3 text-brand-slate">{{ $reading->reading_date->format('d M Y') }}</td>
                                                    <td class="py-1.5 pr-3 text-charcoal font-medium">{{ $reading->reading_value }}</td>
                                                    <td class="py-1.5"><x-status-badge :status="$reading->verification_status" /></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        @else
                            <p class="text-sm text-brand-slate">
                                Your water is on a {{ $waterAccount->arrangement === 'shared' ? 'shared' : 'landlord-managed' }} account. Your landlord records bills and readings for it directly — your allocated charge and a Mark as Paid action appear below once a bill is recorded.
                            </p>
                        @endif

                        @if ($waterAllocations->isNotEmpty())
                            <div class="border-t border-brand-border pt-4">
                                <p class="text-xs font-semibold text-brand-slate uppercase tracking-wide mb-2">Your Water Charges</p>
                                <div class="space-y-2">
                                    @foreach ($waterAllocations as $allocation)
                                        @php
                                            $paid = $allocation->settlements->sum('amount_paid');
                                            $outstanding = $allocation->outstandingBalance();
                                            $latestPaymentReport = $allocation->paymentReports->first();
                                        @endphp
                                        <div class="bg-offwhite rounded-md p-3 text-sm">
                                            <div class="flex items-center justify-between">
                                                <span class="text-charcoal font-medium">KSh {{ number_format($allocation->allocated_amount, 2) }}</span>
                                                <span class="text-xs text-brand-slate">{{ $allocation->period_start->format('d M') }} – {{ $allocation->period_end->format('d M Y') }}</span>
                                            </div>
                                            <p class="text-xs text-brand-slate mt-1">{{ $allocation->calculation_basis }}</p>
                                            <p class="text-xs mt-1 {{ $paid >= $allocation->allocated_amount ? 'text-success' : 'text-warning' }}">
                                                {{ $paid >= $allocation->allocated_amount ? 'Fully settled' : 'KSh '.number_format($outstanding, 2).' outstanding' }}
                                            </p>

                                            @if ($outstanding > 0)
                                                @if ($waterMarkPaidAllocationId !== $allocation->id)
                                                    <button wire:click="openWaterMarkAsPaidForm({{ $allocation->id }})" wire:loading.attr="disabled" wire:target="openWaterMarkAsPaidForm({{ $allocation->id }})" class="mt-2 text-xs font-medium text-white bg-teal rounded-md px-3 py-1.5 disabled:opacity-50">
                                                        Mark as Paid
                                                    </button>
                                                @endif
                                            @endif

                                            @if ($waterMarkPaidAllocationId === $allocation->id)
                                                <div class="mt-3 pt-3 border-t border-brand-border space-y-3">
                                                    <div>
                                                        <x-input-label value="Amount paid (KSh)" />
                                                        <x-text-input type="number" step="0.01" wire:model="waterMarkPaid_amount" class="mt-1 block w-full" />
                                                        <x-input-error :messages="$errors->get('waterMarkPaid_amount')" class="mt-1" />
                                                    </div>
                                                    <div>
                                                        <x-input-label value="Payment date" />
                                                        <x-text-input type="date" wire:model="waterMarkPaid_date" class="mt-1 block w-full" />
                                                        <x-input-error :messages="$errors->get('waterMarkPaid_date')" class="mt-1" />
                                                    </div>
                                                    <div>
                                                        <x-input-label value="M-Pesa reference (optional)" />
                                                        <x-text-input type="text" wire:model="waterMarkPaid_reference" class="mt-1 block w-full" />
                                                    </div>
                                                    <div>
                                                        <x-input-label value="Evidence (optional)" />
                                                        <input type="file" wire:model="waterMarkPaid_evidence" accept=".pdf,.jpg,.jpeg,.png" class="mt-1 block w-full text-sm">
                                                        <div wire:loading wire:target="waterMarkPaid_evidence" class="text-xs text-brand-slate mt-1">Uploading…</div>
                                                    </div>
                                                    <p class="text-xs text-brand-slate">This records what you reported — your landlord reviews it, and it never changes this charge's outstanding balance by itself.</p>
                                                    <div class="flex items-center gap-3">
                                                        <x-primary-button type="button" wire:click="submitWaterMarkAsPaid" wire:loading.attr="disabled" wire:target="submitWaterMarkAsPaid">Submit</x-primary-button>
                                                        <x-secondary-button type="button" wire:click="cancelWaterMarkAsPaidForm">Cancel</x-secondary-button>
                                                    </div>
                                                </div>
                                            @endif

                                            @if ($allocation->paymentReports->isNotEmpty())
                                                <div class="mt-2 pt-2 border-t border-brand-border">
                                                    <p class="text-xs font-semibold text-brand-slate uppercase tracking-wide mb-1">Your Payment Reports</p>
                                                    <table class="min-w-full text-xs">
                                                        <tbody class="divide-y divide-gray-100">
                                                            @foreach ($allocation->paymentReports as $report)
                                                                <tr>
                                                                    <td class="py-1 pr-3 text-brand-slate">{{ $report->payment_date->format('d M Y') }}</td>
                                                                    <td class="py-1 pr-3 text-charcoal font-medium">KSh {{ number_format($report->reported_amount, 2) }}</td>
                                                                    <td class="py-1 pr-3 text-brand-slate">{{ $latestPaymentReport && $report->id === $latestPaymentReport->id ? 'Latest' : 'Previous' }}</td>
                                                                    <td class="py-1"><x-status-badge :status="$report->displayStatusKey()" /></td>
                                                                </tr>
                                                            @endforeach
                                                        </tbody>
                                                    </table>
                                                </div>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        </div>
    </div>
