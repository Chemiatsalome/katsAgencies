    <div>
        <x-slot name="header">
            <h2 class="font-semibold text-xl text-charcoal leading-tight">Tax &amp; Rental Income</h2>
        </x-slot>

        <div class="p-6 space-y-6 max-w-4xl">
            <div class="bg-warning/10 border border-warning/30 rounded-lg p-4 text-sm text-charcoal">
                <strong>This is an estimate, not an official KRA assessment or a filed return.</strong> It is meant
                to help you understand your rental income and prepare for filing — it is not a substitute for KRA's
                own guidance or a licensed tax professional, and it must not be relied on as a final figure.
            </div>

            <div class="flex items-end gap-4">
                <div>
                    <label class="block text-xs font-medium text-brand-slate mb-1">Year</label>
                    <select wire:model.live="year" class="rounded-md border-brand-border text-sm">
                        @foreach ($availableYears as $y)
                            <option value="{{ $y }}">{{ $y }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            {{-- Headline figures, in the order the spec asks for: total received, then split. --}}
            <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6">
                <h3 class="text-sm font-semibold text-charcoal mb-1">Total Rent Received ({{ $summary['year'] }})</h3>
                <p class="text-2xl font-bold text-charcoal">KSh {{ number_format($summary['residential_gross_received'] + $summary['non_residential_gross_received'], 2) }}</p>
                <p class="text-xs text-brand-slate mt-1">Rent actually received this year — not what was invoiced, still outstanding, or paid as a refundable deposit.</p>

                <div class="grid grid-cols-2 gap-4 mt-4 pt-4 border-t border-brand-border">
                    <div>
                        <p class="text-xs text-brand-slate">Residential</p>
                        <p class="text-lg font-semibold text-charcoal">KSh {{ number_format($summary['residential_gross_received'], 2) }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-brand-slate">Commercial (shops, offices, any other non-residential unit)</p>
                        <p class="text-lg font-semibold text-charcoal">KSh {{ number_format($summary['non_residential_gross_received'], 2) }}</p>
                    </div>
                </div>
                <p class="text-xs text-brand-slate mt-3">
                    Split by what each rentable unit actually is, not by your property's overall category — a mixed-use
                    property's shops and offices are counted here as commercial even though the property itself is
                    "mixed-use", and a villa, apartment, maisonette or house is always counted as residential.
                </p>
            </div>

            <div class="grid grid-cols-2 gap-4">
                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6">
                    <h3 class="text-sm font-semibold text-charcoal mb-3">Tax Residency</h3>
                    <p class="text-xs text-brand-slate mb-3">Non-resident landlords are taxed differently.</p>
                    <div class="flex gap-3">
                        <button wire:click="setResidencyStatus('resident')" class="px-3 py-1.5 rounded-md text-sm font-medium {{ $summary['residency_status'] === 'resident' ? 'bg-teal text-white' : 'bg-gray-100 text-brand-slate' }}">Resident</button>
                        <button wire:click="setResidencyStatus('non_resident')" class="px-3 py-1.5 rounded-md text-sm font-medium {{ $summary['residency_status'] === 'non_resident' ? 'bg-teal text-white' : 'bg-gray-100 text-brand-slate' }}">Non-Resident</button>
                    </div>
                </div>
                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6">
                    <h3 class="text-sm font-semibold text-charcoal mb-3">Legal Structure</h3>
                    <p class="text-xs text-brand-slate mb-3">MRI is for individuals — a company is taxed differently.</p>
                    <div class="flex gap-3">
                        <button wire:click="setLegalStructure('individual')" class="px-3 py-1.5 rounded-md text-sm font-medium {{ $summary['legal_structure'] === 'individual' ? 'bg-teal text-white' : 'bg-gray-100 text-brand-slate' }}">Individual</button>
                        <button wire:click="setLegalStructure('company')" class="px-3 py-1.5 rounded-md text-sm font-medium {{ $summary['legal_structure'] === 'company' ? 'bg-teal text-white' : 'bg-gray-100 text-brand-slate' }}">Company</button>
                    </div>
                </div>
            </div>

            @if ($summary['mri_eligible'])
                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6">
                    <h3 class="text-sm font-semibold text-charcoal mb-1">Estimated Monthly Rental Income (MRI) Tax</h3>
                    <p class="text-2xl font-bold text-charcoal">KSh {{ number_format($summary['estimated_mri_tax'], 2) }}</p>
                    <p class="text-xs text-brand-slate mt-1">
                        {{ $summary['mri_rate_percent'] }}% of residential rent received — no expenses are deductible under MRI.
                    </p>

                    <div class="grid grid-cols-2 gap-4 mt-4 pt-4 border-t border-brand-border">
                        <div>
                            <label class="block text-xs font-medium text-brand-slate mb-1">Already paid / credited this year</label>
                            <div class="flex gap-2">
                                <x-text-input type="number" step="0.01" min="0" wire:model="tax_paid_input" class="w-full" />
                                <x-secondary-button type="button" wire:click="saveTaxPaid">Save</x-secondary-button>
                            </div>
                            <x-input-error :messages="$errors->get('tax_paid_input')" class="mt-1" />
                            <p class="text-xs text-brand-slate mt-1">Not independently verified — this application doesn't track your KRA payments, only what you tell it.</p>
                        </div>
                        <div>
                            <p class="text-xs text-brand-slate">Remaining estimated tax payable</p>
                            <p class="text-lg font-semibold {{ $summary['estimated_tax_remaining'] < 0 ? 'text-success' : 'text-charcoal' }}">
                                KSh {{ number_format(abs($summary['estimated_tax_remaining']), 2) }}
                                {{ $summary['estimated_tax_remaining'] < 0 ? ' credit' : '' }}
                            </p>
                        </div>
                    </div>

                    <div class="mt-4 bg-gray-50 border border-brand-border rounded-md p-3 text-xs text-brand-slate">
                        <strong>Verify this rate before filing.</strong> KRA's own published guidance is currently
                        inconsistent — it states 7.5% in one section and 10% in another — and a 2026 Finance Bill
                        proposal to raise it is of unconfirmed enactment status. Confirm the current rate with KRA
                        or a licensed tax professional; your administrator can update the rate used here at any time.
                    </div>
                    <p class="text-xs text-brand-slate mt-3">Monthly Rental Income returns are filed and paid on or before the 20th of the following month, including a NIL return for any month with no rent received.</p>

                    <button wire:click="$toggle('showHowCalculated')" class="text-sm text-teal hover:underline font-medium mt-4">
                        {{ $showHowCalculated ? 'Hide' : 'How was my tax estimated?' }}
                    </button>
                </div>
            @else
                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6">
                    <h3 class="text-sm font-semibold text-charcoal mb-2">A Full Tax Calculation Cannot Be Performed Automatically</h3>
                    <p class="text-sm text-brand-slate mb-3">
                        Based on what's recorded, the Monthly Rental Income regime (a flat rate on residential rent,
                        with no expense deductions) does not apply to your situation this year — this is not the
                        same as owing nothing, it means a different set of rules applies:
                    </p>
                    <ul class="list-disc list-inside text-sm text-brand-slate space-y-1 mb-3">
                        @foreach ($summary['ineligibility_reasons'] as $reason)
                            <li>{{ $reason }}</li>
                        @endforeach
                    </ul>
                    <p class="text-sm text-brand-slate">
                        Your normal income tax position needs information about expenses, other income, and the
                        exact timing of your earnings that this application does not hold reliably enough to
                        calculate for you. The income figures above are provided to help you prepare — please
                        consult KRA's own guidance or a licensed Kenyan tax professional for an actual calculation.
                    </p>

                    <button wire:click="$toggle('showHowCalculated')" class="text-sm text-teal hover:underline font-medium mt-4">
                        {{ $showHowCalculated ? 'Hide' : 'How was my tax estimated?' }}
                    </button>
                </div>
            @endif

            @if ($showHowCalculated)
                <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden">
                    <div class="px-5 py-3 border-b border-brand-border">
                        <h4 class="text-sm font-semibold text-brand-slate">How Was My Tax Estimated?</h4>
                    </div>
                    <ul class="divide-y divide-gray-100">
                        @foreach ($summary['calculation_steps'] as $step)
                            <li class="px-5 py-3">
                                <div class="flex items-baseline justify-between gap-4">
                                    <span class="text-sm font-medium text-charcoal">{{ $step['label'] }}</span>
                                    <span class="text-sm font-semibold text-charcoal text-right">{{ $step['value'] }}</span>
                                </div>
                                <p class="text-xs text-brand-slate mt-0.5">{{ $step['note'] }}</p>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden">
                <div class="px-5 py-3 border-b border-brand-border">
                    <h4 class="text-sm font-semibold text-brand-slate">Property-by-Property Breakdown</h4>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-brand-slate">
                            <tr>
                                <th class="text-left px-5 py-2 font-medium">Property</th>
                                <th class="text-right px-5 py-2 font-medium">Residential Rent Received</th>
                                <th class="text-right px-5 py-2 font-medium">Commercial Rent Received</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @forelse ($summary['property_breakdown'] as $row)
                                <tr>
                                    <td class="px-5 py-2 text-charcoal">{{ $row['name'] }}</td>
                                    <td class="px-5 py-2 text-right text-charcoal">KSh {{ number_format($row['residential'], 2) }}</td>
                                    <td class="px-5 py-2 text-right text-brand-slate">KSh {{ number_format($row['non_residential'], 2) }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="3" class="px-5 py-6 text-center text-gray-400">No rent received this year.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden">
                <div class="px-5 py-3 border-b border-brand-border">
                    <h4 class="text-sm font-semibold text-brand-slate">Monthly Breakdown</h4>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-brand-slate">
                            <tr>
                                <th class="text-left px-5 py-2 font-medium">Month</th>
                                <th class="text-right px-5 py-2 font-medium">Residential Rent Received</th>
                                <th class="text-right px-5 py-2 font-medium">Commercial Rent Received</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($summary['monthly_breakdown'] as $row)
                                <tr>
                                    <td class="px-5 py-2 text-charcoal">{{ \Illuminate\Support\Carbon::create()->month($row['month'])->format('F') }}</td>
                                    <td class="px-5 py-2 text-right text-charcoal">KSh {{ number_format($row['residential'], 2) }}</td>
                                    <td class="px-5 py-2 text-right text-brand-slate">KSh {{ number_format($row['non_residential'], 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
