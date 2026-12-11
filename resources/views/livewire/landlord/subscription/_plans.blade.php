{{-- Plans & Pricing tab: one card per tier, grouped by PlanTier — never
     one card per (tier x billing period) SKU. Changing the billing
     frequency updates the existing cards' prices; it never creates
     additional cards. All prices/limits/features/savings/actions below
     are computed in the component from the live subscription services. --}}

<div class="bg-white shadow-sm rounded-lg border border-brand-border p-4">
    <p class="text-xs font-semibold text-charcoal mb-2">Billing frequency</p>
    <div class="flex gap-2 flex-wrap">
        @foreach ($billingPeriods as $value => $label)
            <button wire:click="setBillingPeriod('{{ $value }}')" class="px-3 py-1.5 text-sm rounded-md border {{ $billingPeriod === $value ? 'bg-navy text-white border-navy' : 'border-brand-border text-brand-slate hover:text-charcoal' }}">
                {{ $label }}
            </button>
        @endforeach
    </div>
    <p class="text-xs text-brand-slate mt-2">Plan benefits remain the same — only the billing frequency and total price change.</p>
</div>

<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
    @foreach ($tierCards as $card)
        @php($tier = $card['tier'])
        <div class="relative border rounded-lg p-4 flex flex-col {{ $card['is_current'] || $card['is_upcoming'] ? 'border-navy ring-1 ring-navy' : 'border-brand-border' }}">
            @if ($card['is_current'])
                <span class="absolute -top-2 right-3 bg-navy text-white text-[10px] font-semibold px-2 py-0.5 rounded-full">Current Plan</span>
            @elseif ($card['is_upcoming'])
                <span class="absolute -top-2 right-3 bg-teal text-white text-[10px] font-semibold px-2 py-0.5 rounded-full">Upcoming Plan</span>
            @elseif ($recommendedTier?->id === $tier->id)
                <span class="absolute -top-2 right-3 bg-success text-white text-[10px] font-semibold px-2 py-0.5 rounded-full">Recommended for your portfolio</span>
            @endif

            <p class="text-base font-semibold text-charcoal">{{ $tier->name }}</p>
            @if ($tier->description)
                <p class="text-xs text-brand-slate">{{ $tier->description }}</p>
            @endif

            <div class="mt-3">
                @if ($card['is_free'])
                    <p class="text-2xl font-bold text-charcoal">KSh 0</p>
                    <p class="text-xs text-brand-slate">Free plan</p>
                @elseif ($card['is_enterprise_no_sku'])
                    <p class="text-sm text-charcoal">Tailored pricing, capacity and features for larger organizations.</p>
                @elseif (! $card['plan'])
                    <p class="text-sm text-brand-slate italic">{{ $card['action']['reason'] }}</p>
                @else
                    @if ($card['effective_monthly'])
                        <p class="text-2xl font-bold text-charcoal">KSh {{ number_format($card['effective_monthly'], 2) }}<span class="text-sm font-normal text-brand-slate">/month</span></p>
                        <p class="text-xs text-brand-slate">KSh {{ number_format($card['plan']->price, 2) }} billed {{ strtolower($billingPeriods[$card['plan']->billing_period]) }}</p>
                        @if ($card['savings'])
                            <p class="text-xs text-success font-medium">Save KSh {{ number_format($card['savings'], 2) }}</p>
                        @endif
                    @else
                        <p class="text-2xl font-bold text-charcoal">KSh {{ number_format($card['plan']->price, 2) }}</p>
                        <p class="text-xs text-brand-slate">per month</p>
                    @endif
                @endif
            </div>

            <ul class="text-xs text-brand-slate mt-3 space-y-1">
                @if ($card['capacity_note'])
                    <li>{{ $card['capacity_note'] }}</li>
                @else
                    <li>{{ $card['properties_phrase'] }}</li>
                    <li>{{ $card['units_phrase'] }}</li>
                    <li>{{ $card['team_seats_phrase'] }}</li>
                @endif
            </ul>

            <div class="mt-3 pt-3 border-t border-brand-border flex-1">
                <p class="text-xs font-semibold text-charcoal">What's included</p>
                <ul class="text-xs text-brand-slate mt-1 space-y-1">
                    @if ($card['inherits_from'])
                        <li>Everything in {{ $card['inherits_from'] }}</li>
                    @endif
                    @forelse ($card['benefits'] as $benefit)
                        <li>{{ $benefit }}</li>
                    @empty
                        @if (! $card['inherits_from'])
                            <li>Core property management</li>
                            <li>Tenant portal</li>
                            <li>Rent and expense tracking</li>
                            <li>Basic reports</li>
                        @endif
                    @endforelse
                </ul>
            </div>

            <div class="mt-3">
                @if ($card['action']['disabled'])
                    <button disabled class="w-full text-xs font-semibold text-brand-slate bg-gray-100 rounded-md py-2 cursor-not-allowed">{{ $card['action']['label'] }}</button>
                    @if ($card['action']['reason'] && ! $card['is_enterprise_no_sku'])
                        <p class="text-xs mt-1 {{ $card['action']['type'] === 'upcoming' ? 'text-success' : 'text-danger' }}">{{ $card['action']['reason'] }}</p>
                    @endif
                @elseif ($card['action']['type'] === 'contact')
                    <a href="{{ route('manage.support.index') }}" class="block text-center w-full text-xs font-semibold text-white bg-navy rounded-md py-2 hover:bg-navy-dark">Contact Us</a>
                @elseif ($card['action']['type'] === 'free')
                    <button wire:click="chooseFree" wire:confirm="Switch to the Free plan?" class="w-full text-xs font-semibold text-white bg-navy rounded-md py-2 hover:bg-navy-dark">{{ $card['action']['label'] }}</button>
                @elseif ($card['action']['type'] === 'upgrade')
                    <button wire:click="upgradeToPlan({{ $card['plan']->id }})" wire:confirm="Upgrade to {{ $tier->name }} now?" class="w-full text-xs font-semibold text-white bg-navy rounded-md py-2 hover:bg-navy-dark">{{ $card['action']['label'] }}</button>
                @elseif ($card['action']['type'] === 'downgrade')
                    <button wire:click="scheduleDowngradeToPlan({{ $card['plan']->id }})" wire:confirm="Schedule a downgrade to {{ $tier->name }}? It will take effect once your current paid period ends." class="w-full text-xs font-semibold text-navy border border-navy rounded-md py-2 hover:bg-navy-light">{{ $card['action']['label'] }}</button>
                @elseif ($card['action']['type'] === 'change_period')
                    <button wire:click="schedulePeriodChangeToPlan({{ $card['plan']->id }})" wire:confirm="Change your billing frequency to {{ $billingPeriods[$card['plan']->billing_period] }} starting next renewal?" class="w-full text-xs font-semibold text-navy border border-navy rounded-md py-2 hover:bg-navy-light">{{ $card['action']['label'] }}</button>
                @else
                    <button wire:click="selectPlan({{ $card['plan']->id }})" class="w-full text-xs font-semibold text-white bg-navy rounded-md py-2 hover:bg-navy-dark">{{ $card['action']['label'] }}</button>
                @endif
            </div>
        </div>
    @endforeach
</div>

<p class="text-xs text-brand-slate">SMS usage is charged separately. Paying annually or at a longer interval changes the price, not the plan benefits.</p>

<div>
    <button wire:click="toggleFeatureComparison" class="text-sm text-teal hover:underline">
        {{ $showFeatureComparison ? 'Hide' : 'Compare all plan features' }}
    </button>

    @if ($showFeatureComparison)
        <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-x-auto mt-2">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 text-brand-slate">
                    <tr>
                        <th class="text-left px-4 py-2 font-medium">Feature</th>
                        @foreach ($tierCards as $card)
                            <th class="text-center px-4 py-2 font-medium whitespace-nowrap">{{ $card['tier']->name }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-brand-border">
                    <tr class="bg-gray-50/50">
                        <td colspan="{{ count($tierCards) + 1 }}" class="px-4 py-1.5 text-xs font-semibold text-charcoal">Portfolio limits</td>
                    </tr>
                    @foreach ([['properties_limit', 'Properties'], ['units_limit', 'Units'], ['team_seats_limit', 'Additional team seats']] as [$limitKey, $limitLabel])
                        <tr>
                            <td class="px-4 py-2 text-brand-slate">{{ $limitLabel }}</td>
                            @foreach ($tierCards as $card)
                                <td class="text-center px-4 py-2 text-charcoal">{{ $card['limits'][$limitKey] === null ? ($card['capacity_note'] ? 'Custom' : 'Unlimited') : $card['limits'][$limitKey] }}</td>
                            @endforeach
                        </tr>
                    @endforeach

                    @foreach ($featureComparisonRows->groupBy('category') as $category => $rows)
                        <tr class="bg-gray-50/50">
                            <td colspan="{{ count($tierCards) + 1 }}" class="px-4 py-1.5 text-xs font-semibold text-charcoal">{{ $category }}</td>
                        </tr>
                        @foreach ($rows as $row)
                            <tr>
                                <td class="px-4 py-2 text-brand-slate">{{ $row['label'] }}</td>
                                @foreach ($row['values'] as $included)
                                    <td class="text-center px-4 py-2">
                                        @if ($included)
                                            <span class="text-success">&#10003;</span>
                                        @else
                                            <span class="text-brand-slate">&mdash;</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

@include('livewire.landlord.subscription._checkout')
