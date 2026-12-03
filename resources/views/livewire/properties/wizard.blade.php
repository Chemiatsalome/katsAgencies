    <div x-data x-on:property-created.window="window.location.replace($event.detail.url)">
        <x-slot name="header">
            <div class="flex items-center justify-between">
                <h2 class="font-semibold text-xl text-charcoal leading-tight">Add Property</h2>
                <a href="{{ route('manage.properties.index') }}" wire:navigate class="text-sm text-brand-slate hover:text-charcoal">Cancel</a>
            </div>
        </x-slot>

        <div class="py-8">
            <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">

                @if ($category === '')
                    {{-- ========================= CATEGORY PICKER ========================= --}}
                    <x-page-banner
                        image="modern-villa-01.jpg"
                        eyebrow="Add Property"
                        title="What type of property do you manage?"
                        subtitle="Choose the category that best describes the property you want to add — this just narrows the options on the next few steps, it never limits what you can add later."
                    />

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        @php
                            $categoryCards = [
                                'residential' => [
                                    'label' => 'Residential',
                                    'description' => 'Apartments, flats, houses, maisonettes, villas, residential estates.',
                                    'image' => 'category-residential.png',
                                ],
                                'commercial' => [
                                    'label' => 'Commercial',
                                    'description' => 'Shopping malls, shopping centres, retail buildings, shops and retail spaces.',
                                    'image' => 'category-commercial.png',
                                ],
                                'office' => [
                                    'label' => 'Office Properties',
                                    'description' => 'Office buildings, office complexes, individual offices.',
                                    'image' => 'category-office.png',
                                ],
                                'mixed_use' => [
                                    'label' => 'Mixed-use',
                                    'description' => 'A development combining residential and commercial spaces.',
                                    'image' => 'category-mixed-use.png',
                                ],
                            ];
                        @endphp

                        @foreach ($categoryCards as $key => $card)
                            <button
                                type="button"
                                wire:click="chooseCategory('{{ $key }}')"
                                class="relative text-left rounded-xl overflow-hidden shadow-sm border border-brand-border hover:border-teal transition group h-40"
                            >
                                <img src="{{ asset('images/properties/' . $card['image']) }}" alt="" class="absolute inset-0 w-full h-full object-cover">
                                <div class="absolute inset-0 bg-gradient-to-t from-navy-dark/90 via-navy-dark/40 to-navy-dark/10 group-hover:from-navy-dark/95"></div>
                                <div class="relative h-full flex flex-col justify-end p-4">
                                    <p class="text-base font-semibold text-white">{{ $card['label'] }}</p>
                                    <p class="text-xs text-white/80 mt-0.5">{{ $card['description'] }}</p>
                                </div>
                            </button>
                        @endforeach
                    </div>

                    <p class="text-xs text-brand-slate">
                        Not sure, or it doesn't fit neatly into one of these?
                        <button type="button" wire:click="chooseCategory('residential')" class="text-teal hover:underline">Start anyway</button>
                        — every option, including "Other", is still available on the next step.
                    </p>
                @else
                    <div class="flex items-center justify-between">
                        @if ($step === 1)
                            <x-page-banner
                                :image="$copy['step1_image']"
                                eyebrow="Add Property"
                                :title="$copy['step1_heading']"
                                :subtitle="$copy['step1_subtitle']"
                                class="flex-1"
                            />
                        @endif
                    </div>

                    @if ($step === 1)
                        <button type="button" wire:click="changeCategory" class="text-xs text-brand-slate hover:text-charcoal">← Change property category</button>
                    @endif

                    {{-- wire:key changes with every step, so Livewire always removes and
                         re-inserts this whole block rather than patching it in place — that
                         "freshly added node" is what the global scroll-to-top-of-step observer
                         (resources/js/app.js) detects, on both Next and Back. --}}
                    <div wire:key="wizard-step-{{ $step }}" data-wizard-step-top class="scroll-mt-20">
                    <div class="flex items-center gap-2 text-xs font-medium flex-wrap">
                        <span class="px-2 py-1 rounded-full {{ $step >= 1 ? 'bg-navy text-white' : 'bg-gray-100 text-brand-slate' }}">1. Property</span>
                        <span class="text-brand-slate">—</span>
                        <span class="px-2 py-1 rounded-full {{ $step >= 2 ? 'bg-navy text-white' : 'bg-gray-100 text-brand-slate' }}">2. {{ $copy['step2_label'] }}</span>
                        <span class="text-brand-slate">—</span>
                        <span class="px-2 py-1 rounded-full {{ $step >= 3 ? 'bg-navy text-white' : 'bg-gray-100 text-brand-slate' }}">3. Rent &amp; Deposit</span>
                        <span class="text-brand-slate">—</span>
                        <span class="px-2 py-1 rounded-full {{ $step >= 4 ? 'bg-navy text-white' : 'bg-gray-100 text-brand-slate' }}">4. Review</span>
                    </div>

                {{-- ============================= STEP 1 ============================= --}}
                @if ($step === 1)
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-5">
                        <p class="text-sm text-brand-slate">{{ $copy['step1_intro'] }}</p>

                        @if ($landlords->isNotEmpty())
                            <div>
                                <x-input-label for="landlord_id" value="Landlord" />
                                <select id="landlord_id" wire:model="landlord_id" class="mt-1 block w-full rounded-md border-brand-border">
                                    <option value="">Select landlord…</option>
                                    @foreach ($landlords as $landlord)
                                        <option value="{{ $landlord->id }}">{{ $landlord->name }}</option>
                                    @endforeach
                                </select>
                                <x-input-error :messages="$errors->get('landlord_id')" class="mt-1" />
                            </div>
                        @endif

                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <x-input-label for="type" value="What kind of property is this?" />
                                <select id="type" wire:model.live="type" class="mt-1 block w-full rounded-md border-brand-border">
                                    @foreach ($propertyTypes as $value)
                                        <option value="{{ $value }}">{{ \App\Models\Property::typeLabel($value) }}</option>
                                    @endforeach
                                </select>
                                <x-input-error :messages="$errors->get('type')" class="mt-1" />
                            </div>

                            <div>
                                <x-input-label for="name" value="Property Name" />
                                <x-text-input id="name" type="text" wire:model="name" class="mt-1 block w-full" :placeholder="$copy['name_placeholder']" />
                                <x-input-error :messages="$errors->get('name')" class="mt-1" />
                            </div>
                        </div>

                        <div>
                            <x-location-autocomplete
                                id="address"
                                label="Address / Location (optional)"
                                address-property="address"
                                lat-property="latitude"
                                lon-property="longitude"
                                :initial-address="$address"
                            />
                            <p class="text-xs text-brand-slate mt-1">Pick a suggestion as you type, or just type the address manually — either way is saved.</p>
                            <x-input-error :messages="$errors->get('address')" class="mt-1" />
                        </div>

                        <div>
                            <x-input-label for="photo" value="Photo (optional)" />
                            <input type="file" id="photo" wire:model="photo" accept="image/*" class="mt-1 block w-full text-sm" />
                            <div wire:loading wire:target="photo" class="text-xs text-brand-slate mt-1">Uploading…</div>
                            @if ($photo)
                                <img src="{{ $photo->temporaryUrl() }}" class="mt-2 h-24 w-24 object-cover rounded-md border border-brand-border" alt="Preview">
                            @endif
                            <p class="text-xs text-brand-slate mt-1">You can always add or change this later — it's not required to list the property.</p>
                            <x-input-error :messages="$errors->get('photo')" class="mt-1" />
                        </div>

                        <p class="text-xs text-brand-slate">Purchase price, valuation and other investment details can be added later from the property's detailed edit screen — they're not needed to list it.</p>

                        <div class="flex items-center gap-3">
                            <x-primary-button type="button" wire:click="goToStep2">Next: {{ $copy['step2_label'] }}</x-primary-button>
                        </div>
                    </div>
                @endif

                {{-- ============================= STEP 2 ============================= --}}
                @if ($step === 2)
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-5">
                        <div>
                            <x-input-label :value="$copy['layout_heading']" />
                            <div class="mt-2 grid grid-cols-1 sm:grid-cols-3 gap-3">
                                <label class="flex items-start gap-2 border rounded-md p-3 cursor-pointer {{ $layout === 'standalone' ? 'border-teal bg-teal/5' : 'border-brand-border' }}">
                                    <input type="radio" wire:model.live="layout" value="standalone" class="mt-1">
                                    <span>
                                        <span class="block text-sm font-medium text-charcoal">{{ $copy['layout_options']['standalone']['label'] }}</span>
                                        <span class="block text-xs text-brand-slate">{{ $copy['layout_options']['standalone']['description'] }}</span>
                                    </span>
                                </label>
                                <label class="flex items-start gap-2 border rounded-md p-3 cursor-pointer {{ $layout === 'multiple_similar' ? 'border-teal bg-teal/5' : 'border-brand-border' }}">
                                    <input type="radio" wire:model.live="layout" value="multiple_similar" class="mt-1">
                                    <span>
                                        <span class="block text-sm font-medium text-charcoal">{{ $copy['layout_options']['multiple_similar']['label'] }}</span>
                                        <span class="block text-xs text-brand-slate">{{ $copy['layout_options']['multiple_similar']['description'] }}</span>
                                    </span>
                                </label>
                                <label class="flex items-start gap-2 border rounded-md p-3 cursor-pointer {{ $layout === 'blocks' ? 'border-teal bg-teal/5' : 'border-brand-border' }}">
                                    <input type="radio" wire:model.live="layout" value="blocks" class="mt-1">
                                    <span>
                                        <span class="block text-sm font-medium text-charcoal">{{ $copy['layout_options']['blocks']['label'] }}</span>
                                        <span class="block text-xs text-brand-slate">{{ $copy['layout_options']['blocks']['description'] }}</span>
                                    </span>
                                </label>
                            </div>
                            <x-input-error :messages="$errors->get('layout')" class="mt-1" />
                        </div>

                        @if ($layout === 'blocks')
                            <div>
                                <x-input-label for="block_count" :value="$copy['block_count_label']" />
                                <input type="number" id="block_count" wire:model.live="block_count" min="1" max="50" class="mt-1 block w-32 rounded-md border-brand-border">
                                <x-input-error :messages="$errors->get('block_count')" class="mt-1" />
                            </div>

                            <div>
                                <x-input-label :value="'Name each '.$copy['block_noun_lower'].' (optional)'" />
                                <p class="text-xs text-brand-slate mt-1">Named automatically ({{ implode(', ', array_slice($blockLabels, 0, 3)) }}{{ count($blockLabels) > 3 ? ', …' : '' }}) unless you give one your own name below — e.g. "Ground Floor" or "East Wing".</p>
                                <div class="mt-2 grid grid-cols-1 sm:grid-cols-3 gap-2">
                                    @foreach ($blockLabels as $index => $label)
                                        <x-text-input type="text" wire:model="block_names.{{ $index }}" class="block w-full text-sm" :placeholder="$label" />
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        <div class="space-y-4">
                            @foreach ($groups as $i => $group)
                                @php
                                    // Keyed by this group's own unit_type, not the overall
                                    // category — Commercial offers both Shop and Stall,
                                    // and Mixed-use offers every type, so one property-wide
                                    // noun can't describe every group correctly.
                                    $groupNoun = \App\Models\House::groupNoun($group['unit_type']);
                                    $groupNounLower = \Illuminate\Support\Str::lower($groupNoun);
                                    $groupNounPluralLower = \Illuminate\Support\Str::lower(\Illuminate\Support\Str::plural($groupNoun));
                                    $groupIsResidential = \App\Models\House::isResidentialType($group['unit_type']);
                                @endphp
                                <div class="border border-brand-border rounded-md p-4 space-y-3" wire:key="group-{{ $i }}">
                                    <div class="flex items-center justify-between">
                                        <p class="text-sm font-medium text-charcoal">
                                            {{ $groupNoun }} group {{ $i + 1 }}
                                            @if ($layout === 'blocks')
                                                — {{ $blockLabels[$group['block_index']] ?? 'Block' }}
                                            @endif
                                        </p>
                                        @if (count($groups) > 1)
                                            <button type="button" wire:click="removeGroup({{ $i }})" class="text-xs text-danger hover:underline">Remove</button>
                                        @endif
                                    </div>

                                    @if ($layout === 'blocks')
                                        <div>
                                            <x-input-label :value="'Which '.$copy['block_noun_lower'].'?'" />
                                            <select wire:model="groups.{{ $i }}.block_index" class="mt-1 block w-full rounded-md border-brand-border">
                                                @foreach ($blockLabels as $index => $label)
                                                    <option value="{{ $index }}">{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                    @endif

                                    @php $groupImpliedBedrooms = \App\Models\House::bedroomsImpliedByType($group['unit_type']); @endphp
                                    <div class="grid grid-cols-2 gap-4">
                                        <div>
                                            <x-input-label :value="$groupNoun.' Type'" />
                                            <select wire:model.live="groups.{{ $i }}.unit_type" class="mt-1 block w-full rounded-md border-brand-border">
                                                @foreach ($houseTypes as $value)
                                                    <option value="{{ $value }}">{{ \App\Models\House::typeLabel($value) }}</option>
                                                @endforeach
                                            </select>
                                            <x-input-error :messages="$errors->get('groups.'.$i.'.unit_type')" class="mt-1" />
                                        </div>
                                        @if ($groupIsResidential)
                                            <div>
                                                <x-input-label value="Bedrooms (optional)" />
                                                <input type="number" wire:model="groups.{{ $i }}.bedrooms" min="0" max="20" class="mt-1 block w-full rounded-md border-brand-border" @disabled($groupImpliedBedrooms !== null)>
                                                @if ($groupImpliedBedrooms !== null)
                                                    <p class="text-xs text-brand-slate mt-1">Set automatically from the {{ $groupNounLower }} type.</p>
                                                @endif
                                            </div>
                                        @endif
                                    </div>

                                    <div class="grid grid-cols-2 gap-4">
                                        <div>
                                            <x-input-label :value="'Number of '.$groupNounPluralLower" />
                                            <input type="number" wire:model.live="groups.{{ $i }}.count" min="1" max="50" class="mt-1 block w-full rounded-md border-brand-border" @disabled($layout === 'standalone')>
                                            <x-input-error :messages="$errors->get('groups.'.$i.'.count')" class="mt-1" />
                                        </div>
                                        <div>
                                            <x-input-label :value="'Starting '.$groupNounLower.' number'" />
                                            <x-text-input type="text" wire:model="groups.{{ $i }}.starting_number" class="mt-1 block w-full" />
                                            <p class="text-xs text-brand-slate mt-1">Editable in the review step too.</p>
                                        </div>
                                    </div>

                                    <div>
                                        <x-input-label :value="'Monthly rent per '.$groupNounLower.' (KSh)'" />
                                        <input type="number" wire:model="groups.{{ $i }}.monthly_rent" min="0" step="0.01" class="mt-1 block w-full rounded-md border-brand-border">
                                        <x-input-error :messages="$errors->get('groups.'.$i.'.monthly_rent')" class="mt-1" />
                                    </div>

                                    <div class="grid grid-cols-2 gap-4">
                                        <div>
                                            <x-input-label value="Electricity" />
                                            <select wire:model="groups.{{ $i }}.electricity_arrangement" class="mt-1 block w-full rounded-md border-brand-border">
                                                <option value="separate_meter">Separate meter</option>
                                                <option value="shared">Shared</option>
                                                <option value="landlord_managed">Landlord-managed</option>
                                                <option value="included">Included in rent</option>
                                            </select>
                                            <p class="text-xs text-brand-slate mt-1">
                                                "Shared" and "Landlord-managed" create an account you can finish setting up afterwards, under Utilities — covering just this group's {{ $groupNounLower }}s, not the whole {{ $copy['block_noun_lower'] }}.
                                            </p>
                                        </div>
                                        <div>
                                            <x-input-label value="Water" />
                                            <select wire:model="groups.{{ $i }}.water_arrangement" class="mt-1 block w-full rounded-md border-brand-border">
                                                <option value="shared">Shared</option>
                                                <option value="separate_meter">Separate meter</option>
                                                <option value="landlord_managed">Landlord-managed</option>
                                                <option value="included">Included in rent</option>
                                            </select>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        @if ($layout !== 'standalone')
                            <button type="button" wire:click="addGroup" class="text-sm text-teal hover:underline font-medium">+ Add another {{ $copy['noun_lower'] }} type or rent category</button>
                        @endif

                        <div class="flex items-center gap-3 pt-2">
                            <x-secondary-button type="button" wire:click="backToStep(1)">Back</x-secondary-button>
                            <x-primary-button type="button" wire:click="goToStep3">Next: Rent &amp; Deposit</x-primary-button>
                        </div>
                    </div>
                @endif

                {{-- ============================= STEP 3 ============================= --}}
                @if ($step === 3)
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-5">
                        <p class="text-sm text-brand-slate">Set the deposit arrangement for each {{ $copy['noun_lower'] }} group. This only records what's <strong>required</strong> — nothing is marked as received until an actual payment is recorded later, when a tenant moves in.</p>

                        <div class="space-y-4">
                            @foreach ($groups as $i => $group)
                                @php
                                    $groupNoun = \App\Models\House::groupNoun($group['unit_type']);
                                    $groupNounLower = \Illuminate\Support\Str::lower($groupNoun);
                                @endphp
                                <div class="border border-brand-border rounded-md p-4 space-y-3" wire:key="deposit-group-{{ $i }}">
                                    <p class="text-sm font-medium text-charcoal">
                                        {{ $groupNoun }} group {{ $i + 1 }} — {{ \App\Models\House::typeLabel($group['unit_type']) }}, KSh {{ number_format((float) ($group['monthly_rent'] ?: 0), 2) }}/month
                                    </p>

                                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                        @foreach (['none' => 'No deposit', 'months' => "Months' rent", 'custom' => 'Custom amount'] as $mode => $label)
                                            <label class="flex items-center gap-2 border rounded-md p-2 text-xs cursor-pointer {{ $group['deposit_mode'] === $mode ? 'border-teal bg-teal/5' : 'border-brand-border' }}">
                                                <input type="radio" wire:model.live="groups.{{ $i }}.deposit_mode" value="{{ $mode }}">
                                                {{ $label }}
                                            </label>
                                        @endforeach
                                    </div>
                                    <x-input-error :messages="$errors->get('groups.'.$i.'.deposit_mode')" class="mt-1" />

                                    @if ($group['deposit_mode'] === 'months')
                                        <div>
                                            <x-input-label value="Deposit, in months of rent" />
                                            <select wire:model.live="groups.{{ $i }}.deposit_months" class="mt-1 block w-full max-w-xs rounded-md border-brand-border">
                                                @for ($m = 1; $m <= 12; $m++)
                                                    <option value="{{ $m }}">{{ $m }} {{ Str::plural('month', $m) }}{{ $m === 1 ? " (one month's rent)" : '' }}</option>
                                                @endfor
                                            </select>
                                            <p class="text-xs text-brand-slate mt-1">
                                                Deposit will be set to KSh {{ number_format((float) ($group['monthly_rent'] ?: 0) * (int) $group['deposit_months']) }} per {{ $groupNounLower }}
                                                ({{ $group['deposit_months'] }} &times; KSh {{ number_format((float) ($group['monthly_rent'] ?: 0)) }} monthly rent).
                                            </p>
                                            <x-input-error :messages="$errors->get('groups.'.$i.'.deposit_months')" class="mt-1" />
                                        </div>
                                    @elseif ($group['deposit_mode'] === 'custom')
                                        <div class="grid grid-cols-2 gap-4">
                                            <div>
                                                <x-input-label value="Deposit amount (KSh)" />
                                                <input type="number" wire:model="groups.{{ $i }}.deposit_custom_amount" min="0" step="0.01" class="mt-1 block w-full rounded-md border-brand-border">
                                                <x-input-error :messages="$errors->get('groups.'.$i.'.deposit_custom_amount')" class="mt-1" />
                                            </div>
                                            <div>
                                                <x-input-label value="Note (optional)" />
                                                <x-text-input type="text" wire:model="groups.{{ $i }}.deposit_note" class="mt-1 block w-full" placeholder="e.g. balance due within 30 days" />
                                            </div>
                                        </div>
                                    @else
                                        <p class="text-xs text-brand-slate">No deposit will be required for this group.</p>
                                    @endif
                                </div>
                            @endforeach
                        </div>

                        <div class="flex items-center gap-3 pt-2">
                            <x-secondary-button type="button" wire:click="backToStep(2)">Back</x-secondary-button>
                            <x-primary-button type="button" wire:click="goToStep4">Next: Review</x-primary-button>
                        </div>
                    </div>
                @endif

                {{-- ============================= STEP 4 ============================= --}}
                @if ($step === 4)
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-5">
                        <div>
                            <h3 class="text-sm font-semibold text-charcoal">Review before saving</h3>
                            <p class="text-xs text-brand-slate mt-1">
                                {{ $name }} — {{ \App\Models\Property::typeLabel($type) }} — {{ count($reviewUnits) }} rentable {{ Str::plural('space', count($reviewUnits)) }}, all vacant by default.
                            </p>
                        </div>

                        <x-input-error :messages="$errors->get('reviewUnits')" class="mt-1" />

                        <div class="overflow-x-auto">
                            <table class="min-w-full text-sm">
                                <thead class="bg-gray-50 text-brand-slate">
                                    <tr>
                                        @if ($layout === 'blocks')
                                            <th class="text-left px-3 py-2 font-medium">Block</th>
                                        @endif
                                        <th class="text-left px-3 py-2 font-medium">{{ $copy['noun'] }} #</th>
                                        <th class="text-left px-3 py-2 font-medium">Type</th>
                                        <th class="text-right px-3 py-2 font-medium">Rent (KSh)</th>
                                        <th class="text-right px-3 py-2 font-medium">Deposit (KSh)</th>
                                        <th class="text-left px-3 py-2 font-medium">Electricity</th>
                                        <th class="text-left px-3 py-2 font-medium">Water</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    @foreach ($reviewUnits as $i => $unit)
                                        <tr wire:key="review-{{ $i }}">
                                            @if ($layout === 'blocks')
                                                <td class="px-3 py-2 text-brand-slate">{{ $unit['block_label'] }}</td>
                                            @endif
                                            <td class="px-3 py-1"><x-text-input type="text" wire:model="reviewUnits.{{ $i }}.house_number" class="w-24" /></td>
                                            <td class="px-3 py-1">
                                                <select wire:model="reviewUnits.{{ $i }}.type" class="rounded-md border-brand-border text-sm">
                                                    @foreach ($houseTypes as $value)
                                                        <option value="{{ $value }}">{{ \App\Models\House::typeLabel($value) }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                            <td class="px-3 py-1"><input type="number" step="0.01" wire:model="reviewUnits.{{ $i }}.monthly_rent" class="w-28 rounded-md border-brand-border text-sm text-right"></td>
                                            <td class="px-3 py-1"><input type="number" step="0.01" wire:model="reviewUnits.{{ $i }}.deposit_amount" class="w-28 rounded-md border-brand-border text-sm text-right"></td>
                                            <td class="px-3 py-1">
                                                <select wire:model="reviewUnits.{{ $i }}.electricity_arrangement" class="rounded-md border-brand-border text-sm">
                                                    @foreach (\App\Livewire\Properties\Wizard::UTILITY_ARRANGEMENT_LABELS as $value => $label)
                                                        <option value="{{ $value }}">{{ $label }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                            <td class="px-3 py-1">
                                                <select wire:model="reviewUnits.{{ $i }}.water_arrangement" class="rounded-md border-brand-border text-sm">
                                                    @foreach (\App\Livewire\Properties\Wizard::UTILITY_ARRANGEMENT_LABELS as $value => $label)
                                                        <option value="{{ $value }}">{{ $label }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <p class="text-xs text-brand-slate">Listing started {{ $this->listingInitiatedAtForDisplay() }} (Africa/Nairobi).</p>

                        <div class="pt-2">
                            <label class="flex items-start gap-2 text-sm text-charcoal">
                                <input wire:model="termsAccepted" type="checkbox" class="mt-0.5 rounded border-brand-border text-gold-dark focus:ring-gold">
                                <span>
                                    I confirm that I am the lawful owner of this property or have the necessary authority to list and manage it.
                                    I have read and agree to the Kats Agencies
                                    <a href="{{ route('terms.property-listing') }}" target="_blank" rel="noopener" class="text-gold-dark hover:underline">Terms and Conditions</a>
                                    and acknowledge the
                                    <a href="{{ route('privacy-policy') }}" target="_blank" rel="noopener" class="text-gold-dark hover:underline">Privacy Policy</a>.
                                </span>
                            </label>
                            <x-input-error :messages="$errors->get('termsAccepted')" class="mt-2" />
                        </div>

                        <div class="flex items-center gap-3 pt-2">
                            <x-secondary-button type="button" wire:click="backToStep(3)">Back to edit</x-secondary-button>
                            <x-primary-button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save">
                                <span wire:loading.remove wire:target="save">Save Property</span>
                                <span wire:loading wire:target="save">Saving…</span>
                            </x-primary-button>
                        </div>
                    </div>
                    @endif
                    </div>
                @endif

            </div>
        </div>
    </div>
