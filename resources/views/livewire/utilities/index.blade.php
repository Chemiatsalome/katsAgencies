    <div>
        <x-slot name="header">
            <h2 class="font-semibold text-xl text-charcoal leading-tight">Utilities</h2>
        </x-slot>

        <div class="p-6 space-y-4">
            <div class="border-b border-brand-border flex gap-6">
                <button type="button" wire:click="$set('tab', 'accounts')" class="pb-2 text-sm font-medium {{ $tab === 'accounts' ? 'text-navy border-b-2 border-navy' : 'text-brand-slate hover:text-charcoal' }}">Accounts</button>
                <button type="button" wire:click="$set('tab', 'electricity')" class="pb-2 text-sm font-medium {{ $tab === 'electricity' ? 'text-navy border-b-2 border-navy' : 'text-brand-slate hover:text-charcoal' }}">Electricity</button>
                <button type="button" wire:click="$set('tab', 'water')" class="pb-2 text-sm font-medium {{ $tab === 'water' ? 'text-navy border-b-2 border-navy' : 'text-brand-slate hover:text-charcoal' }}">Water</button>
            </div>

            @if (session('status'))
                <div data-flash-status class="rounded-md bg-teal/10 border border-teal/30 text-teal px-4 py-2 text-sm">{{ session('status') }}</div>
            @endif
            @error('verify')
                <div class="rounded-md bg-red-50 border border-red-200 text-danger px-4 py-2 text-sm">{{ $message }}</div>
            @enderror

            @if ($tab === 'accounts')
            <div class="flex items-center justify-end">
                @if ($canManageAccounts)
                    {{-- Deliberately not in the header x-slot above: that
                         slot is rendered by layouts.admin outside this
                         component's own wire:id-tagged root element, so a
                         wire:click action placed there has no ancestor
                         Livewire can resolve back to a component instance
                         — the click is silently dropped (no request, no
                         error). Every other page in this app only ever
                         puts wire:navigate *links* in its header slot for
                         exactly this reason; a real action button has to
                         live in the component's own body. --}}
                    <x-primary-button type="button" wire:click="startCreate" wire:loading.attr="disabled" wire:target="startCreate">Create Account</x-primary-button>
                @endif
            </div>

            @if ($unconfiguredSharedHouses->isNotEmpty())
                <div class="bg-warning/10 border border-warning/30 rounded-md p-4">
                    <p class="text-sm font-semibold text-charcoal">Shared arrangements still need a utility account</p>
                    <p class="text-xs text-brand-slate mt-1">
                        These spaces are marked as sharing electricity or water, but no account has been configured to cover them yet. Nothing was guessed on your behalf — create a shared account above and select which of these actually share it.
                    </p>
                    <ul class="mt-2 text-xs text-charcoal list-disc pl-4 space-y-0.5">
                        @foreach ($unconfiguredSharedHouses->groupBy(fn ($h) => $h->block->property->name.' / '.$h->block->name) as $label => $houses)
                            <li><span class="font-medium">{{ $label }}:</span> {{ $houses->pluck('house_number')->implode(', ') }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($showCreateForm)
                <div class="bg-white shadow-sm border border-brand-border rounded-md p-4 space-y-3 max-w-2xl">
                    <p class="text-sm font-semibold text-charcoal">New Utility Account</p>
                    <p class="text-xs text-brand-slate -mt-2">
                        Start with the property — its blocks and houses become available below once it's chosen.
                    </p>

                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label value="Property *" />
                            <select wire:model.live="new_property_id" class="mt-1 block w-full rounded-md text-sm {{ $errors->has('new_property_id') ? 'border-danger ring-1 ring-danger' : 'border-brand-border' }}">
                                <option value="">Choose a property…</option>
                                @foreach ($properties as $property)
                                    <option value="{{ $property->id }}">{{ $property->name }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('new_property_id')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label value="Block (optional)" />
                            <select wire:model.live="new_block_id" {{ $new_property_id ? '' : 'disabled' }} class="mt-1 block w-full rounded-md border-brand-border text-sm disabled:bg-gray-100 disabled:text-brand-slate">
                                <option value="">Whole property</option>
                                @foreach ($blocksForNewProperty as $block)
                                    <option value="{{ $block->id }}">{{ $block->name }}</option>
                                @endforeach
                            </select>
                            @if (! $new_property_id)
                                <p class="text-xs text-brand-slate mt-1">Choose a property first.</p>
                            @endif
                            <x-input-error :messages="$errors->get('new_block_id')" class="mt-1" />
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label value="Utility" />
                            <select wire:model="new_utility_type" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                                <option value="electricity">Electricity</option>
                                <option value="water">Water</option>
                            </select>
                        </div>
                        <div>
                            <x-input-label value="Arrangement" />
                            <select wire:model.live="new_arrangement" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                                <option value="individual">Individual (one space)</option>
                                <option value="shared">Shared (selected spaces)</option>
                                <option value="landlord_managed">Landlord-managed</option>
                            </select>
                        </div>
                    </div>

                    @if ($new_arrangement === 'individual')
                        <div>
                            <x-input-label value="House / space *" />
                            <select wire:model="new_house_id" {{ $new_block_id ? '' : 'disabled' }} class="mt-1 block w-full rounded-md border-brand-border text-sm disabled:bg-gray-100 disabled:text-brand-slate">
                                <option value="">Choose a house…</option>
                                @foreach ($housesForNewBlock as $house)
                                    <option value="{{ $house->id }}">{{ $house->house_number }}</option>
                                @endforeach
                            </select>
                            @if (! $new_property_id)
                                <p class="text-xs text-brand-slate mt-1">Choose a property, then a block above, to list its houses.</p>
                            @elseif (! $new_block_id)
                                <p class="text-xs text-brand-slate mt-1">Pick a block above to list its houses.</p>
                            @endif
                            <x-input-error :messages="$errors->get('new_house_id')" class="mt-1" />
                        </div>
                    @endif

                    <div>
                        <x-input-label value="Provider (optional)" />
                        <x-text-input type="text" wire:model="new_provider" class="mt-1 block w-full" placeholder="e.g. KPLC" />
                    </div>

                    <p class="text-xs text-brand-slate">
                        No account or meter number is needed yet — this is created as "Pending setup" and you can complete it below, or later.
                    </p>

                    <div class="flex items-center gap-3">
                        <x-primary-button type="button" wire:click="createAccount" wire:loading.attr="disabled" wire:target="createAccount">Create</x-primary-button>
                        <x-secondary-button type="button" wire:click="cancelCreate">Cancel</x-secondary-button>
                    </div>
                </div>
            @endif

            <div class="flex flex-wrap items-center gap-3">
                <select wire:model.live="propertyFilter" class="rounded-md border-brand-border text-sm">
                    <option value="all">All properties</option>
                    @foreach ($properties as $property)
                        <option value="{{ $property->id }}">{{ $property->name }}</option>
                    @endforeach
                </select>
                <select wire:model.live="utilityTypeFilter" class="rounded-md border-brand-border text-sm">
                    <option value="all">Electricity &amp; Water</option>
                    <option value="electricity">Electricity</option>
                    <option value="water">Water</option>
                </select>
                <label class="flex items-center gap-2 text-sm text-brand-slate">
                    <input type="checkbox" wire:model.live="showInactive" class="rounded border-brand-border">
                    Show inactive / superseded
                </label>
            </div>

            <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-brand-slate">
                            <tr>
                                <th class="text-left px-4 py-2 font-medium">Scope</th>
                                <th class="text-left px-4 py-2 font-medium">Utility</th>
                                <th class="text-left px-4 py-2 font-medium">Arrangement</th>
                                <th class="text-left px-4 py-2 font-medium">Account / Meter #</th>
                                <th class="text-left px-4 py-2 font-medium">Status</th>
                                <th class="text-left px-4 py-2 font-medium">Verification</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @forelse ($accounts as $account)
                                <tr wire:key="account-{{ $account->id }}">
                                    <td class="px-4 py-3 text-charcoal">
                                        <p class="font-medium">{{ $account->property->name }}</p>
                                        <p class="text-xs text-brand-slate">
                                            @if ($account->house)
                                                {{ $account->house->house_number }}
                                            @elseif ($account->block)
                                                {{ $account->block->name }}
                                            @else
                                                Whole property
                                            @endif
                                        </p>
                                    </td>
                                    <td class="px-4 py-3 text-brand-slate capitalize">{{ $account->utility_type }}</td>
                                    <td class="px-4 py-3 text-brand-slate">
                                        {{ \Illuminate\Support\Str::headline($account->arrangement) }}
                                        @if ($account->arrangement === 'shared')
                                            <span class="block text-xs">{{ $account->activeSpaces()->count() }} space(s) covered</span>
                                        @endif
                                        @if ($account->superseded_by_id)
                                            <span class="block text-xs text-brand-slate">Superseded{{ $account->supersession_reason ? ' — '.$account->supersession_reason : '' }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-charcoal">{{ $account->account_or_meter_number ?: '—' }}</td>
                                    <td class="px-4 py-3"><x-status-badge :status="$account->status" /></td>
                                    <td class="px-4 py-3">
                                        @if ($account->account_number_verified_at)
                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-success/10 text-success">Verified</span>
                                        @elseif ($account->account_or_meter_number)
                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-warning/10 text-warning">Entered — unverified</span>
                                        @else
                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-gray-100 text-brand-slate">Setup pending</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap space-x-2">
                                        @can('update', $account)
                                            <button wire:click="startEdit({{ $account->id }})" wire:loading.attr="disabled" wire:target="startEdit({{ $account->id }})" class="text-teal hover:underline text-xs font-medium disabled:opacity-50">
                                                {{ $account->account_or_meter_number ? 'Edit' : 'Complete setup' }}
                                            </button>
                                            @if ($account->account_or_meter_number && ! $account->account_number_verified_at)
                                                <button wire:click="verifyAccount({{ $account->id }})" wire:loading.attr="disabled" wire:target="verifyAccount({{ $account->id }})" class="text-success hover:underline text-xs font-medium disabled:opacity-50">Verify</button>
                                            @endif
                                        @endcan
                                        @can('manageSpaces', $account)
                                            @if ($account->arrangement === 'shared')
                                                <button wire:click="startManageSpaces({{ $account->id }})" wire:loading.attr="disabled" wire:target="startManageSpaces({{ $account->id }})" class="text-navy hover:underline text-xs font-medium disabled:opacity-50">Manage spaces</button>
                                            @endif
                                        @endcan
                                        @can('supersede', $account)
                                            @if (! $account->superseded_by_id)
                                                <button wire:click="startSupersede({{ $account->id }})" wire:loading.attr="disabled" wire:target="startSupersede({{ $account->id }})" class="text-danger hover:underline text-xs font-medium disabled:opacity-50">Supersede</button>
                                            @endif
                                        @endcan
                                    </td>
                                </tr>

                                @if ($editingAccountId === $account->id)
                                    <tr wire:key="account-edit-{{ $account->id }}">
                                        <td colspan="7" class="px-4 py-3 bg-offwhite">
                                            <div class="flex flex-wrap items-end gap-3">
                                                <div>
                                                    <x-input-label value="Account / meter number" />
                                                    <x-text-input type="text" wire:model="edit_account_or_meter_number" class="mt-1 w-48" />
                                                </div>
                                                <div>
                                                    <x-input-label value="Provider" />
                                                    <x-text-input type="text" wire:model="edit_provider" class="mt-1 w-40" />
                                                </div>
                                                <x-primary-button type="button" wire:click="saveEdit" wire:loading.attr="disabled" wire:target="saveEdit">Save</x-primary-button>
                                                <x-secondary-button type="button" wire:click="cancelEdit">Cancel</x-secondary-button>
                                            </div>
                                        </td>
                                    </tr>
                                @endif

                                @if ($managingSpacesAccountId === $account->id)
                                    <tr wire:key="account-spaces-{{ $account->id }}">
                                        <td colspan="7" class="px-4 py-3 bg-offwhite">
                                            <p class="text-xs text-brand-slate mb-2">Select exactly which spaces this account covers — never assumed to be the whole block or property.</p>
                                            <div class="flex flex-wrap gap-3">
                                                @foreach ($this->candidateSpacesFor($account) as $house)
                                                    <label class="flex items-center gap-2 text-sm bg-white border border-brand-border rounded-md px-3 py-1.5">
                                                        <input type="checkbox" value="{{ $house->id }}" wire:model="spaces_selected_house_ids" class="rounded border-brand-border">
                                                        {{ $house->house_number }}
                                                    </label>
                                                @endforeach
                                            </div>
                                            <div class="flex items-center gap-3 mt-3">
                                                <x-primary-button type="button" wire:click="saveSpaces" wire:loading.attr="disabled" wire:target="saveSpaces">Update Coverage</x-primary-button>
                                                <x-secondary-button type="button" wire:click="cancelManageSpaces">Cancel</x-secondary-button>
                                            </div>
                                        </td>
                                    </tr>
                                @endif

                                @if ($supersedingAccountId === $account->id)
                                    <tr wire:key="account-supersede-{{ $account->id }}">
                                        <td colspan="7" class="px-4 py-3 bg-offwhite">
                                            <p class="text-xs text-brand-slate mb-2">This replaces the account — its history (readings, submissions, bills) stays exactly where it is, attributed to the old account.</p>
                                            <div class="flex flex-wrap items-end gap-3">
                                                <div>
                                                    <x-input-label value="New account / meter number (optional)" />
                                                    <x-text-input type="text" wire:model="supersede_account_or_meter_number" class="mt-1 w-48" />
                                                </div>
                                                <div class="flex-1 min-w-[16rem]">
                                                    <x-input-label value="Reason" />
                                                    <x-text-input type="text" wire:model="supersede_reason" class="mt-1 block w-full" placeholder="e.g. KPLC account number changed" />
                                                    <x-input-error :messages="$errors->get('supersede_reason')" class="mt-1" />
                                                </div>
                                                <x-primary-button type="button" wire:click="supersedeAccount" wire:loading.attr="disabled" wire:target="supersedeAccount">Confirm Supersession</x-primary-button>
                                                <x-secondary-button type="button" wire:click="cancelSupersede">Cancel</x-secondary-button>
                                            </div>
                                        </td>
                                    </tr>
                                @endif
                            @empty
                                <tr>
                                    <td colspan="7" class="px-4 py-6 text-center text-brand-slate">No utility accounts match these filters.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            @endif

            @if ($tab === 'electricity')
                @include('livewire.utilities.partials.electricity-tab')
            @endif

            @if ($tab === 'water')
                @include('livewire.utilities.partials.water-tab')
            @endif
        </div>
    </div>
