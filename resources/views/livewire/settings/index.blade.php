    <div>
        <x-slot name="header">
            <h2 class="font-semibold text-xl text-charcoal leading-tight">My Settings</h2>
        </x-slot>

        <div class="p-6 space-y-6">
            @if (session('status'))
                {{-- This banner lives at the top of the page, but every save
                     button that sets it (Update Collection Method, Save
                     Details, etc.) sits well below the fold — scroll it
                     into view on appearance so confirmation isn't missed. --}}
                <div
                    x-data
                    x-init="$el.scrollIntoView({ behavior: 'smooth', block: 'center' })"
                    class="rounded-md bg-teal/10 border border-teal/30 text-teal px-4 py-2 text-sm"
                >{{ session('status') }}</div>
            @endif

            <div class="flex gap-2 flex-wrap border-b border-brand-border">
                @foreach (['payout' => 'Payout Destination', 'reminders' => 'Rent Reminders', 'late_fees' => 'Late Fees', 'financial' => 'Financial Start Date', 'contract_letterhead' => 'Contract Letterhead', 'renewals' => 'Tenancy Renewals', 'communications' => 'Communication Templates', 'account' => 'Account'] as $value => $label)
                    <button wire:click="$set('tab', '{{ $value }}')" class="px-3 py-2 text-sm border-b-2 {{ $tab === $value ? 'border-navy text-navy font-medium' : 'border-transparent text-brand-slate hover:text-charcoal' }}">
                        {{ $label }}
                    </button>
                @endforeach
            </div>

            @if ($tab === 'payout')
                <x-floating-tip storage-key="payment-methods">
                    Read the instructions below carefully before saving a payment method — the wrong shortcode or
                    passkey can stop rent collection from working.
                </x-floating-tip>

                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 max-w-xl space-y-4">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-semibold text-charcoal">How You Collect Rent</h3>
                        @if ($collectionMethodConfirmed)
                            <span class="inline-flex items-center gap-1 text-xs font-medium text-success">
                                <x-nav-icon name="check-circle" class="h-4 w-4" /> Confirmed
                            </span>
                        @else
                            <span class="inline-flex items-center gap-1 text-xs font-medium text-warning">
                                <x-nav-icon name="warning" class="h-4 w-4" /> Not yet confirmed
                            </span>
                        @endif
                    </div>
                    <p class="text-xs text-brand-slate">There are two ways to get paid. Money is sensitive, so here's exactly how each one works — pick one and confirm it below.</p>

                    @if ($collection_method === 'platform')
                        <div class="rounded-md bg-warning/10 border border-warning/30 text-charcoal text-xs px-3 py-2.5">
                            Kats Agencies no longer collects or holds rental payments on behalf of landlords. Please choose Manual Tracking
                            or Direct to My Own M-Pesa below to continue. If you have a balance from before this change that hasn't been
                            paid out to you, contact Kats support to arrange it.
                        </div>
                    @endif

                    <form wire:submit="saveCollectionMethod" class="space-y-3">
                        <label class="flex items-start gap-3 rounded-md border p-3 cursor-pointer {{ $collection_method === 'manual' ? 'border-navy ring-1 ring-navy' : 'border-brand-border' }}">
                            <input type="radio" wire:model.live="collection_method" value="manual" class="mt-0.5 border-brand-border">
                            <span>
                                <span class="block text-xs font-semibold text-charcoal">1. Manual Tracking (recommended to start)</span>
                                <span class="block text-xs text-brand-slate mt-1">
                                    You collect rent however you already do — cash, bank, your own till — and record each payment in Kats yourself.
                                    Tenants can also report a payment for you to confirm. No M-Pesa setup of any kind is needed.
                                </span>
                            </span>
                        </label>

                        <label class="flex items-start gap-3 rounded-md border p-3 cursor-pointer {{ $collection_method === 'direct' ? 'border-navy ring-1 ring-navy' : 'border-brand-border' }}">
                            <input type="radio" wire:model.live="collection_method" value="direct" class="mt-0.5 border-brand-border">
                            <span>
                                <span class="block text-xs font-semibold text-charcoal">2. Direct to My Own M-Pesa</span>
                                <span class="block text-xs text-brand-slate mt-1">
                                    Tenant M-Pesa payments go straight into your own paybill or till, automatically. Kats never holds the money.
                                    This needs Safaricom's "Lipa Na M-Pesa Online" approval first — see the setup guide below.
                                </span>
                            </span>
                        </label>

                        <x-input-error :messages="$errors->get('collection_method')" class="mt-1" />

                        @if ($collection_method === 'manual')
                            <div class="border-t border-brand-border pt-4 space-y-4">
                                <div>
                                    <x-input-label value="Payment Instructions for Tenants" />
                                    <p class="text-xs text-brand-slate mt-1">
                                        Tell tenants exactly how to pay you directly — this needs no M-Pesa developer setup of any kind.
                                        Add as many methods as you like.
                                    </p>
                                </div>

                                @if (empty($piMethods) && ! $hasAnyPaymentInstructionsConfigured)
                                    <div class="rounded-md bg-warning/10 border border-warning/30 text-charcoal text-xs px-3 py-2">
                                        No payment methods added yet — tenants currently just see a generic message to contact you directly.
                                        Add at least one below so they know exactly how to pay you.
                                    </div>
                                @endif

                                @foreach ($piMethods as $method)
                                    @php
                                    $definition = $paymentInstructionMethods[$method];
                                @endphp
                                    <div class="rounded-md border border-brand-border overflow-hidden" wire:key="pi-row-{{ $method }}">
                                        <div class="flex items-center justify-between gap-3 p-3 bg-offwhite">
                                            <button type="button" wire:click="togglePaymentMethodEdit('{{ $method }}')" class="text-sm font-semibold text-charcoal text-left flex-1">
                                                {{ $definition['label'] }}
                                                @if ($piEditing !== $method && filled($pi[$method]['details'][array_key_first($definition['fields'])] ?? ''))
                                                    <span class="text-xs font-normal text-brand-slate">— {{ $pi[$method]['details'][array_key_first($definition['fields'])] }}</span>
                                                @endif
                                            </button>
                                            <button type="button" wire:click="togglePaymentMethodEdit('{{ $method }}')" class="text-xs text-navy hover:underline shrink-0">
                                                {{ $piEditing === $method ? 'Collapse' : 'Edit' }}
                                            </button>
                                            <button type="button" wire:click="removePaymentMethod('{{ $method }}')" class="text-xs text-danger hover:underline shrink-0">Remove</button>
                                        </div>

                                        @if ($piEditing === $method)
                                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 p-3">
                                                @foreach ($definition['fields'] as $fieldKey => $field)
                                                    <div>
                                                        <x-input-label :for="'pi-'.$method.'-'.$fieldKey" :value="$field['label']" />
                                                        <x-text-input :id="'pi-'.$method.'-'.$fieldKey" type="text" wire:model="pi.{{ $method }}.details.{{ $fieldKey }}" class="mt-1 block w-full text-sm" />
                                                    </div>
                                                @endforeach
                                                <div class="sm:col-span-2">
                                                    <x-input-label :for="'pi-'.$method.'-extra'" value="Additional Instructions (optional)" />
                                                    <textarea :id="'pi-'.$method.'-extra'" wire:model="pi.{{ $method }}.additional_instructions" rows="2" class="mt-1 block w-full rounded-md border-brand-border text-sm"></textarea>
                                                </div>
                                                <x-input-error :messages="$errors->get('pi.'.$method)" class="sm:col-span-2" />
                                            </div>
                                        @endif
                                    </div>
                                @endforeach

                                @if (! empty($piAvailableMethods))
                                    <div>
                                        <x-input-label value="Add a Payment Method" />
                                        <select wire:model="piAddMethod" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                                            <option value="">Select a method to add…</option>
                                            @foreach ($piAvailableMethods as $value => $label)
                                                <option value="{{ $value }}">{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                @endif

                                @if (! empty($paymentInstructionsPreview))
                                    <div class="rounded-md bg-navy-light/40 border border-navy/10 p-3">
                                        <p class="text-xs font-semibold text-charcoal mb-2">Preview — what tenants will see:</p>
                                        @include('partials.payment-instructions-list', ['methods' => $paymentInstructionsPreview])
                                    </div>
                                @endif
                            </div>
                        @endif

                        <x-primary-button type="submit">
                            {{ $collectionMethodConfirmed ? 'Update Collection Method' : 'Confirm Collection Method' }}
                        </x-primary-button>
                    </form>

                    @if ($collection_method === 'manual' && $paymentInstructionProperties->count() > 1)
                        <div class="border-t border-brand-border pt-4 space-y-3">
                            <details>
                                <summary class="cursor-pointer text-xs font-semibold text-charcoal">Advanced: different instructions for a specific property</summary>
                                <div class="mt-3 space-y-3">
                                    <p class="text-xs text-brand-slate">
                                        Only use this if one property needs different payment details than the default above. A property with its
                                        own override here shows ONLY these instructions to its tenants — never blended with the default.
                                    </p>
                                    <div>
                                        <x-input-label value="Property" />
                                        <select wire:model.live="piOverridePropertyId" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                                            <option value="">Select a property…</option>
                                            @foreach ($paymentInstructionProperties as $property)
                                                <option value="{{ $property->id }}">{{ $property->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>

                                    @if ($piOverridePropertyId !== '')
                                        @foreach ($piOverrideMethods as $method)
                                            @php
                                    $definition = $paymentInstructionMethods[$method];
                                @endphp
                                            <div class="rounded-md border border-brand-border overflow-hidden" wire:key="pi-override-row-{{ $method }}">
                                                <div class="flex items-center justify-between gap-3 p-3 bg-offwhite">
                                                    <button type="button" wire:click="togglePiOverrideEdit('{{ $method }}')" class="text-sm font-semibold text-charcoal text-left flex-1">{{ $definition['label'] }}</button>
                                                    <button type="button" wire:click="togglePiOverrideEdit('{{ $method }}')" class="text-xs text-navy hover:underline shrink-0">{{ $piOverrideEditing === $method ? 'Collapse' : 'Edit' }}</button>
                                                    <button type="button" wire:click="removePiOverrideMethod('{{ $method }}')" class="text-xs text-danger hover:underline shrink-0">Remove</button>
                                                </div>
                                                @if ($piOverrideEditing === $method)
                                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 p-3">
                                                        @foreach ($definition['fields'] as $fieldKey => $field)
                                                            <div>
                                                                <x-input-label :for="'pi-override-'.$method.'-'.$fieldKey" :value="$field['label']" />
                                                                <x-text-input :id="'pi-override-'.$method.'-'.$fieldKey" type="text" wire:model="piOverride.{{ $method }}.details.{{ $fieldKey }}" class="mt-1 block w-full text-sm" />
                                                            </div>
                                                        @endforeach
                                                        <div class="sm:col-span-2">
                                                            <x-input-label :for="'pi-override-'.$method.'-extra'" value="Additional Instructions (optional)" />
                                                            <textarea :id="'pi-override-'.$method.'-extra'" wire:model="piOverride.{{ $method }}.additional_instructions" rows="2" class="mt-1 block w-full rounded-md border-brand-border text-sm"></textarea>
                                                        </div>
                                                        <x-input-error :messages="$errors->get('piOverride.'.$method)" class="sm:col-span-2" />
                                                    </div>
                                                @endif
                                            </div>
                                        @endforeach

                                        @if (! empty($piOverrideAvailableMethods))
                                            <select wire:model="piOverrideAddMethod" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                                                <option value="">Add a method for this property…</option>
                                                @foreach ($piOverrideAvailableMethods as $value => $label)
                                                    <option value="{{ $value }}">{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        @endif

                                        @if (! empty($piOverridePreview))
                                            <div class="rounded-md bg-navy-light/40 border border-navy/10 p-3">
                                                <p class="text-xs font-semibold text-charcoal mb-2">Preview for this property's tenants:</p>
                                                @include('partials.payment-instructions-list', ['methods' => $piOverridePreview])
                                            </div>
                                        @endif

                                        <x-primary-button type="button" wire:click="savePiOverride">Save Property Override</x-primary-button>
                                    @endif
                                </div>
                            </details>
                        </div>
                    @endif

                    @if ($collection_method === 'direct')
                        <div class="border-t border-brand-border pt-4 space-y-4">
                            <div class="flex items-center justify-between">
                                <div>
                                    <p class="text-sm font-semibold text-charcoal">Direct M-Pesa Collection</p>
                                    <p class="text-xs text-brand-slate mt-0.5">Receive rent directly through your own M-Pesa Paybill or Till.</p>
                                </div>
                                @php
                                    // Written out rather than x-status-badge so the label can say
                                    // "Verified" — matching the Step 3 copy below exactly, since
                                    // that component's auto-generated labels ("Active"/"Pending")
                                    // don't carry the same meaning this screen is being careful to
                                    // convey.
                                    [$badgeLabel, $badgeClass] = match (true) {
                                        ! $directCollectionConfigured => ['Setup Required', 'bg-navy-light text-navy'],
                                        $directCollectionStatus === 'active' => ['Verified', 'bg-success/10 text-success'],
                                        $directCollectionStatus === 'error' => ['Not Verified', 'bg-danger/10 text-danger'],
                                        default => ['Not Yet Verified', 'bg-warning/10 text-warning'],
                                    };
                                @endphp
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium {{ $badgeClass }}">{{ $badgeLabel }}</span>
                            </div>

                            {{-- Always visible, never behind a link — a landlord deciding whether to
                                 even start this needs to understand what it is before being asked
                                 for credentials, not after. --}}
                            <div class="rounded-md bg-navy-light/40 border border-navy/10 p-3">
                                <p class="text-xs font-semibold text-charcoal">What you're setting up</p>
                                <p class="text-xs text-brand-slate leading-relaxed mt-1">
                                    Safaricom Daraja is Safaricom's developer platform that allows applications like KATS to connect to M-Pesa.
                                </p>
                                <p class="text-xs text-brand-slate leading-relaxed mt-1.5">
                                    By connecting your own Paybill or Till through Daraja, KATS can facilitate rent payments directly to your
                                    M-Pesa business account, with no money ever passing through Kats.
                                </p>
                            </div>

                            @if ($directCollectionStatus === 'error')
                                <p class="text-xs text-danger bg-danger/5 border border-danger/20 rounded-md p-2.5">
                                    Safaricom rejected a payment request using these credentials — double-check your shortcode and passkey below and
                                    save again. Tenant M-Pesa payments are paused for this property until this is fixed.
                                </p>
                            @endif

                            {{-- Step 1 --}}
                            <div class="flex gap-3">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-navy-light text-navy text-xs font-bold">1</span>
                                <div class="min-w-0">
                                    <p class="text-sm font-medium text-charcoal">Get your Safaricom details</p>
                                    <p class="text-xs text-brand-slate mt-0.5">
                                        Register or sign in to Daraja and obtain the credentials for your business integration. Usually needs
                                        Safaricom's approval.
                                    </p>
                                    <a href="https://developer.safaricom.co.ke/" target="_blank" rel="noopener" class="inline-flex items-center gap-1 text-xs font-semibold text-teal hover:underline mt-1">
                                        Visit Safaricom Daraja <x-nav-icon name="applications" class="h-3.5 w-3.5" />
                                    </a>
                                </div>
                            </div>

                            {{-- Step 2 --}}
                            <div class="flex gap-3">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-navy-light text-navy text-xs font-bold">2</span>
                                <div class="min-w-0 flex-1">
                                    <p class="text-sm font-medium text-charcoal">Enter your details in Kats</p>
                                    <p class="text-xs text-brand-slate mt-0.5">Enter your business shortcode and passkey below.</p>

                                    <form wire:submit="savePayout" class="mt-3 space-y-3">
                                        <div>
                                            <x-input-label for="payout_shortcode" value="Shortcode" class="text-xs" />
                                            <div class="mt-1 flex gap-2">
                                                <select id="payout_shortcode_type" wire:model="payout_shortcode_type" aria-label="Paybill or Till" class="block w-32 shrink-0 rounded-md border-brand-border text-sm">
                                                    <option value="paybill">Paybill</option>
                                                    <option value="till">Till</option>
                                                </select>
                                                <x-text-input id="payout_shortcode" type="text" wire:model="payout_shortcode" class="block w-full text-sm" placeholder="e.g. 123456" />
                                            </div>
                                            <p class="text-[11px] text-brand-slate mt-0.5">Your Paybill or Till number.</p>
                                            <x-input-error :messages="$errors->get('payout_shortcode')" class="mt-1" />
                                        </div>

                                        <div>
                                            <x-input-label for="mpesa_passkey" value="Daraja Passkey" class="text-xs" />
                                            <x-text-input id="mpesa_passkey" type="password" wire:model="mpesa_passkey" class="mt-1 block w-full text-sm" placeholder="{{ $directCollectionConfigured ? 'Leave blank to keep existing value' : 'From your Lipa Na M-Pesa Online registration' }}" />
                                            <p class="text-[11px] text-brand-slate mt-0.5">A security code from Safaricom — not your personal M-Pesa PIN.</p>
                                            <x-input-error :messages="$errors->get('mpesa_passkey')" class="mt-1" />
                                            @if ($directCollectionConfigured)
                                                <button type="button" wire:click="disableDirectCollection" wire:confirm="Switch to Manual Tracking instead? You'll need to re-enter your passkey to turn direct collection back on later." class="mt-1.5 text-[11px] text-danger hover:underline">
                                                    Turn off direct collection
                                                </button>
                                            @endif
                                        </div>

                                        <x-primary-button type="submit">Save Details</x-primary-button>
                                    </form>
                                </div>
                            </div>

                            {{-- Step 3 --}}
                            <div class="flex gap-3">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-navy-light text-navy text-xs font-bold">3</span>
                                <div class="min-w-0">
                                    <p class="text-sm font-medium text-charcoal">Verify your connection</p>
                                    <p class="text-xs text-brand-slate mt-0.5">
                                        @if (! $directCollectionConfigured)
                                            Saving your details does not verify them by itself. Kats confirms the connection automatically
                                            the first time a tenant's rent payment settles successfully through it — no payment is ever
                                            delayed or treated as a test to make that happen; it's simply whichever real payment comes first.
                                        @elseif ($directCollectionStatus === 'active')
                                            <span class="text-success font-medium">Verified</span> — a tenant's rent payment has already
                                            settled successfully through this shortcode, which is the only reliable evidence Safaricom gives
                                            that it's genuinely working.
                                        @elseif ($directCollectionStatus === 'error')
                                            <span class="text-danger font-medium">Not verified</span> — Safaricom rejected the last payment
                                            attempt outright. Fix your details above and save again.
                                        @else
                                            <span class="text-warning font-medium">Not yet verified</span> — saved, but not confirmed working.
                                            Status moves to Verified automatically the first time a tenant's payment actually settles; nothing
                                            is delayed or held back to make that happen sooner.
                                        @endif
                                    </p>
                                </div>
                            </div>

                            <div class="rounded-md bg-slate-50 border border-brand-border p-3 flex items-center justify-between gap-3 flex-wrap">
                                <p class="text-xs text-brand-slate">
                                    Don't have your details yet? You can use Manual Tracking above while you arrange your Safaricom setup.
                                </p>
                                <a href="{{ route('manage.settings.daraja-guide') }}" wire:navigate class="shrink-0 text-xs font-semibold text-teal hover:underline">
                                    How do I get these details? →
                                </a>
                            </div>
                        </div>
                    @elseif ($collection_method === 'platform' && $directCollectionConfigured)
                        <div class="border-t border-brand-border pt-4">
                            <p class="text-xs text-brand-slate">
                                Direct collection credentials are still saved from before but won't be used until you choose Direct above.
                                <button type="button" wire:click="disableDirectCollection" class="text-danger hover:underline">Clear them</button> instead if you no longer want to use them.
                            </p>
                        </div>
                    @endif

                </div>
            @endif

            @if ($tab === 'reminders')
                <form wire:submit="saveReminders" class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-5 max-w-xl">
                    <h3 class="text-sm font-semibold text-charcoal">Rent Reminder Schedule</h3>
                    <p class="text-xs text-brand-slate">Comma-separated day counts. These control when automated rent reminders go out to tenants.</p>

                    <div>
                        <x-input-label for="reminder_days_before" value="Days Before Due Date" />
                        <x-text-input id="reminder_days_before" type="text" wire:model="reminder_days_before" class="mt-1 block w-full" placeholder="e.g. 7,3,1" />
                        <x-input-error :messages="$errors->get('reminder_days_before')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="reminder_days_after" value="Days After Due Date (overdue reminders)" />
                        <x-text-input id="reminder_days_after" type="text" wire:model="reminder_days_after" class="mt-1 block w-full" placeholder="e.g. 1,3,7,14,30" />
                        <x-input-error :messages="$errors->get('reminder_days_after')" class="mt-1" />
                    </div>

                    <div class="rounded-md border border-brand-border p-3">
                        <label class="flex items-start gap-2">
                            <input type="checkbox" wire:model.live="reminder_weekly_enabled" class="mt-0.5 rounded border-brand-border text-navy">
                            <span>
                                <span class="block text-sm font-medium text-charcoal">Also remind every week until paid</span>
                                <span class="block text-xs text-brand-slate mt-0.5">On top of the day counts above, keep sending a reminder on the same weekday, every week, for as long as a charge stays unpaid.</span>
                            </span>
                        </label>

                        @if ($reminder_weekly_enabled)
                            <div class="mt-3 ml-6">
                                <x-input-label for="reminder_weekly_day" value="Weekly reminder day" class="text-xs" />
                                <select id="reminder_weekly_day" wire:model="reminder_weekly_day" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                                    <option value="monday">Monday</option>
                                    <option value="tuesday">Tuesday</option>
                                    <option value="wednesday">Wednesday</option>
                                    <option value="thursday">Thursday</option>
                                    <option value="friday">Friday</option>
                                    <option value="saturday">Saturday</option>
                                    <option value="sunday">Sunday</option>
                                </select>
                                <x-input-error :messages="$errors->get('reminder_weekly_day')" class="mt-1" />
                            </div>
                        @endif
                    </div>

                    <div>
                        <x-input-label value="Channels" />
                        <div class="mt-1 flex gap-4 text-sm">
                            <label class="flex items-center gap-1.5"><input type="checkbox" wire:model="reminder_channels" value="in_app" class="rounded border-brand-border text-navy"> In-App</label>
                            <label class="flex items-center gap-1.5"><input type="checkbox" wire:model="reminder_channels" value="email" class="rounded border-brand-border text-navy"> Email</label>
                            <label class="flex items-center gap-1.5"><input type="checkbox" wire:model="reminder_channels" value="sms" class="rounded border-brand-border text-navy"> SMS</label>
                        </div>
                        <p class="text-[11px] text-brand-slate mt-1">SMS is sent to each tenant's phone number on file.</p>
                        <x-input-error :messages="$errors->get('reminder_channels')" class="mt-1" />

                        <div class="mt-2 rounded-md bg-offwhite border border-brand-border px-3 py-2 text-xs {{ $smsWalletBalance < $smsWalletRate ? 'text-warning' : 'text-brand-slate' }}">
                            SMS wallet: <span class="font-semibold">KSh {{ number_format($smsWalletBalance, 2) }}</span>
                            (KSh {{ number_format($smsWalletRate, 2) }} per message).
                            @if ($smsWalletBalance < $smsWalletRate)
                                Balance too low — SMS reminders will fall back to in-app/email until topped up.
                            @endif
                            <a href="{{ route('landlord.sms-wallet.index') }}" wire:navigate class="text-teal hover:underline font-medium">Top up →</a>
                        </div>
                    </div>

                    <x-primary-button type="submit">Save Reminder Settings</x-primary-button>
                </form>
            @endif

            @if ($tab === 'late_fees')
                <form wire:submit="saveLateFees" class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-5 max-w-xl">
                    <h3 class="text-sm font-semibold text-charcoal">Late Fees</h3>
                    <p class="text-xs text-brand-slate">
                        When enabled, a one-time late fee is added automatically to a tenant's rent charge once it's overdue past the grace period below.
                        A tenant on a custom due date they specifically requested gets no grace period — the fee applies the day after that date if unpaid.
                        Everyone else (the standard case) gets the grace period.
                    </p>

                    <label class="flex items-center gap-2 text-sm text-charcoal">
                        <input type="checkbox" wire:model="late_fee_enabled" class="rounded border-brand-border" />
                        <span>Enable automatic late fees</span>
                    </label>

                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label for="late_fee_percentage" value="Late Fee (%)" />
                            <x-text-input id="late_fee_percentage" type="number" step="0.1" min="0" max="100" wire:model="late_fee_percentage" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('late_fee_percentage')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label for="late_fee_grace_days" value="Grace Period (days)" />
                            <x-text-input id="late_fee_grace_days" type="number" step="1" min="0" max="60" wire:model="late_fee_grace_days" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('late_fee_grace_days')" class="mt-1" />
                            <p class="text-xs text-brand-slate mt-1">Only applies to tenants on the standard due date — not those who requested their own.</p>
                        </div>
                    </div>

                    <div>
                        <x-input-label for="default_rent_due_day" value="Default Rent Due Day" />
                        <x-text-input id="default_rent_due_day" type="number" step="1" min="1" max="31" wire:model="default_rent_due_day" class="mt-1 block w-full max-w-[8rem]" />
                        <x-input-error :messages="$errors->get('default_rent_due_day')" class="mt-1" />
                        <p class="text-xs text-brand-slate mt-1">Pre-filled whenever you set up a new tenancy, unless you change it for that specific tenant. If you never set this, the system defaults to the 5th.</p>
                    </div>

                    <x-primary-button type="submit">Save Late Fee Settings</x-primary-button>
                </form>
            @endif

            @if ($tab === 'financial')
                <form wire:submit="saveFinancial" class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-5 max-w-xl">
                    <h3 class="text-sm font-semibold text-charcoal">Financial Start Date</h3>
                    <p class="text-xs text-brand-slate">
                        Rent before this date is treated as historical. If a historical month has no payment record, it's assumed settled rather than counted as arrears — you can review and correct individual months later from Historical Rent Review. From this date onward, missing rent is tracked as real outstanding balance.
                    </p>

                    <div>
                        <x-input-label for="financial_start_date" value="Financial Start Date" />
                        <x-text-input id="financial_start_date" type="date" wire:model="financial_start_date" class="mt-1 block w-full" />
                        <x-input-error :messages="$errors->get('financial_start_date')" class="mt-1" />
                    </div>

                    <x-primary-button type="submit">Save Financial Start Date</x-primary-button>
                </form>
            @endif

            @if ($tab === 'contract_letterhead')
                <form wire:submit="saveContractLetterhead" class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-5 max-w-xl">
                    <h3 class="text-sm font-semibold text-charcoal">Contract Letterhead</h3>
                    <p class="text-xs text-brand-slate">
                        Used to fill in the system contract template's complaints/managing-agency details. Your own name, phone, email and postal address as the lessor are pulled from your account automatically — these fields are only for the agency/supervisor contact shown to tenants.
                    </p>

                    <div>
                        <x-input-label for="contract_agency_name" value="Managing Agency / Company Name" />
                        <x-text-input id="contract_agency_name" type="text" wire:model="contract_agency_name" class="mt-1 block w-full" placeholder="e.g. Kat's Housing Agency" />
                        <x-input-error :messages="$errors->get('contract_agency_name')" class="mt-1" />
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label for="contract_supervisor_name" value="Complaints Supervisor Name" />
                            <x-text-input id="contract_supervisor_name" type="text" wire:model="contract_supervisor_name" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('contract_supervisor_name')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label for="contract_supervisor_phone" value="Supervisor Phone" />
                            <x-text-input id="contract_supervisor_phone" type="text" wire:model="contract_supervisor_phone" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('contract_supervisor_phone')" class="mt-1" />
                        </div>
                    </div>

                    <div>
                        <x-input-label for="contract_drawn_by_name" value="Agreement Drawn By (optional)" />
                        <x-text-input id="contract_drawn_by_name" type="text" wire:model="contract_drawn_by_name" class="mt-1 block w-full" />
                        <x-input-error :messages="$errors->get('contract_drawn_by_name')" class="mt-1" />
                    </div>

                    <p class="text-xs text-brand-slate">
                        Need to update your own name, phone, email or address as the lessor? Edit those from <a href="{{ route('profile') }}" wire:navigate class="text-teal hover:underline">your profile</a>.
                    </p>

                    <x-primary-button type="submit">Save Contract Letterhead</x-primary-button>
                </form>
            @endif

            @if ($tab === 'renewals')
                <form wire:submit="saveRenewalPolicy" class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-5 max-w-xl">
                    <h3 class="text-sm font-semibold text-charcoal">Tenancy Renewal Review Cycle</h3>
                    <p class="text-xs text-brand-slate">
                        For a fixed-term tenancy, renewal becomes relevant about a month before the agreement's own end date. For an open-ended tenancy with no end date, this setting decides how often a periodic renewal review becomes due, counted from the tenancy's start date (or its last approved renewal).
                    </p>

                    <div>
                        <x-input-label for="renewal_review_cycle_years" value="Review Cycle for Open-Ended Tenancies" />
                        <select id="renewal_review_cycle_years" wire:model="renewal_review_cycle_years" class="mt-1 block w-full max-w-xs rounded-md border-brand-border text-sm">
                            <option value="1">Every 1 year</option>
                            <option value="2">Every 2 years (default)</option>
                        </select>
                        <x-input-error :messages="$errors->get('renewal_review_cycle_years')" class="mt-1" />
                    </div>

                    <p class="text-xs text-brand-slate">
                        This only schedules a reminder and makes the renewal request option available — it never changes an existing agreement's terms by itself.
                    </p>

                    <x-primary-button type="submit">Save Renewal Policy</x-primary-button>
                </form>
            @endif

            @if ($tab === 'communications')
                <livewire:communication-templates.manager mode="landlord" />
            @endif

            @if ($tab === 'account')
                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-3 max-w-xl">
                    <h3 class="text-sm font-semibold text-charcoal">Close My Account</h3>
                    <p class="text-xs text-brand-slate">
                        This closes your Kats Agencies login only — distinct from an administrator suspending your
                        account. It never deletes a property, tenancy, contract or financial record, and is blocked
                        while any of that is still active or unresolved.
                    </p>

                    @if ($closureBlockers)
                        <ul class="text-xs text-danger list-disc pl-4 space-y-1">
                            @foreach ($closureBlockers as $blocker)
                                <li>{{ $blocker }}</li>
                            @endforeach
                        </ul>
                    @endif

                    <button
                        wire:click="closeAccount"
                        wire:loading.attr="disabled"
                        wire:target="closeAccount"
                        wire:confirm="Close your account? You will be logged out of Kats Agencies."
                        class="text-danger hover:underline text-xs font-medium disabled:opacity-50"
                    >Close My Account</button>
                </div>
            @endif
        </div>
    </div>
