    <div>
        <x-slot name="header">
            <h2 class="font-semibold text-xl text-charcoal leading-tight">System Settings</h2>
        </x-slot>

        <div class="p-6">
            @if (session('status'))
                <div class="mb-4 bg-success/10 border border-success/30 text-charcoal text-sm rounded-md px-4 py-2">{{ session('status') }}</div>
            @endif

            <div class="flex gap-2 mb-6 flex-wrap">
                @foreach (['general' => 'General', 'finance' => 'Finance', 'property' => 'Property', 'payments' => 'Payments', 'legal' => 'Legal & Compliance', 'communications' => 'Communication Templates'] as $value => $label)
                    <button wire:click="$set('tab', '{{ $value }}')" class="px-3 py-1.5 text-sm rounded-md {{ $tab === $value ? 'bg-navy text-white' : 'bg-white text-brand-slate border border-brand-border' }}">
                        {{ $label }}
                    </button>
                @endforeach
            </div>

            @if ($tab === 'general')
                <form wire:submit="saveGeneral" class="bg-white shadow-sm rounded-lg border border-brand-border p-6 max-w-xl space-y-5">
                    <div>
                        <x-input-label for="org_name" value="Organisation Name" />
                        <x-text-input id="org_name" type="text" wire:model="org_name" class="mt-1 block w-full" />
                        <x-input-error :messages="$errors->get('org_name')" class="mt-1" />
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label for="org_contact_email" value="Contact Email" />
                            <x-text-input id="org_contact_email" type="email" wire:model="org_contact_email" class="mt-1 block w-full" />
                        </div>
                        <div>
                            <x-input-label for="org_contact_phone" value="Contact Phone" />
                            <x-text-input id="org_contact_phone" type="text" wire:model="org_contact_phone" class="mt-1 block w-full" />
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label for="currency" value="Currency" />
                            <x-text-input id="currency" type="text" wire:model="currency" class="mt-1 block w-full" />
                        </div>
                        <div>
                            <x-input-label for="date_format" value="Date Format (PHP format)" />
                            <x-text-input id="date_format" type="text" wire:model="date_format" class="mt-1 block w-full" />
                        </div>
                    </div>
                    <x-primary-button type="submit">Save General Settings</x-primary-button>
                </form>
            @elseif ($tab === 'finance')
                <div class="grid grid-cols-2 gap-6 max-w-3xl">
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6">
                        <h3 class="text-sm font-semibold text-charcoal mb-3">Expense Categories</h3>
                        <form wire:submit="addExpenseCategory" class="flex gap-2 mb-4">
                            <x-text-input type="text" wire:model="new_expense_category" placeholder="New category…" class="flex-1" />
                            <x-secondary-button type="submit">Add</x-secondary-button>
                        </form>
                        <x-input-error :messages="$errors->get('new_expense_category')" class="mb-2" />
                        <ul class="divide-y divide-gray-100">
                            @foreach ($expenseCategories as $category)
                                <li class="py-2 flex items-center justify-between text-sm">
                                    <span class="{{ $category->is_active ? 'text-charcoal' : 'text-brand-slate line-through' }}">{{ $category->name }}</span>
                                    <button wire:click="toggleExpenseCategory({{ $category->id }})" class="text-xs text-teal hover:underline">
                                        {{ $category->is_active ? 'Disable' : 'Enable' }}
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6">
                        <h3 class="text-sm font-semibold text-charcoal mb-3">Income Categories</h3>
                        <form wire:submit="addIncomeCategory" class="flex gap-2 mb-4">
                            <x-text-input type="text" wire:model="new_income_category" placeholder="New category…" class="flex-1" />
                            <x-secondary-button type="submit">Add</x-secondary-button>
                        </form>
                        <x-input-error :messages="$errors->get('new_income_category')" class="mb-2" />
                        <ul class="divide-y divide-gray-100">
                            @foreach ($incomeCategories as $category)
                                <li class="py-2 flex items-center justify-between text-sm">
                                    <span class="{{ $category->is_active ? 'text-charcoal' : 'text-brand-slate line-through' }}">{{ $category->name }}</span>
                                    <button wire:click="toggleIncomeCategory({{ $category->id }})" class="text-xs text-teal hover:underline">
                                        {{ $category->is_active ? 'Disable' : 'Enable' }}
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 col-span-2">
                        <h3 class="text-sm font-semibold text-charcoal mb-1">Kenya Rental Income Tax (MRI)</h3>
                        <p class="text-xs text-brand-slate mb-3">
                            The Monthly Rental Income rate used in the Tax &amp; Rental Income section's estimate for every landlord.
                            KRA's own published guidance is currently inconsistent between 7.5% and 10%, and a 2026 Finance Bill proposal to raise it is of unconfirmed enactment status —
                            update this the moment KRA's current position is confirmed, rather than waiting on a deployment.
                        </p>
                        <form wire:submit="saveTaxSettings" class="flex items-end gap-3 max-w-sm">
                            <div class="flex-1">
                                <x-input-label value="MRI Rate (%)" />
                                <x-text-input type="number" step="0.1" min="0" max="100" wire:model="kra_mri_rate_percent" class="mt-1 block w-full" />
                                <x-input-error :messages="$errors->get('kra_mri_rate_percent')" class="mt-1" />
                            </div>
                            <x-primary-button type="submit">Save</x-primary-button>
                        </form>
                    </div>
                </div>
            @elseif ($tab === 'property')
                <div class="grid grid-cols-3 gap-6 max-w-4xl">
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6">
                        <h3 class="text-sm font-semibold text-charcoal mb-3">Property Types</h3>
                        <ul class="text-sm text-brand-slate space-y-1">
                            @foreach (['Apartment', 'Residential Compound', 'Individual House', 'Maisonette', 'Commercial Building', 'Mixed Use', 'Other'] as $type)
                                <li>{{ $type }}</li>
                            @endforeach
                        </ul>
                    </div>
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6">
                        <h3 class="text-sm font-semibold text-charcoal mb-3">Unit Types</h3>
                        <ul class="text-sm text-brand-slate space-y-1">
                            @foreach (['Bedsitter', 'Studio', 'SQ', 'One Bedroom', 'Two Bedroom', 'Three Bedroom', 'Four Bedroom', 'House', 'Maisonette', 'Shop', 'Office', 'Other'] as $type)
                                <li>{{ $type }}</li>
                            @endforeach
                        </ul>
                    </div>
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6">
                        <h3 class="text-sm font-semibold text-charcoal mb-3">Unit Statuses</h3>
                        <ul class="text-sm text-brand-slate space-y-1">
                            @foreach (['Vacant', 'Occupied', 'Reserved', 'Pending Approval', 'Under Maintenance', 'Unavailable'] as $status)
                                <li>{{ $status }}</li>
                            @endforeach
                        </ul>
                    </div>
                </div>
                <p class="text-xs text-brand-slate mt-4 max-w-2xl">
                    These lists are defined at the code level in this version of the system rather than editable here — changing them requires a small code change since they're used throughout filtering and reporting. Everything else on this page is fully editable.
                </p>
            @elseif ($tab === 'payments')
                <form wire:submit="savePayments" class="bg-white shadow-sm rounded-lg border border-brand-border p-6 max-w-xl space-y-5">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-sm font-semibold text-charcoal">Kats Paybill (M-Pesa)</h3>
                            <p class="text-xs text-brand-slate mt-1">
                                Kats Agencies' platform payment gateway is used to receive payments for subscriptions, SMS wallet
                                top-ups and other paid platform services. Tenant rental payments are not collected through this
                                gateway.
                            </p>
                        </div>
                        <x-status-badge :status="match($gatewayReadiness['state']) { 'operational', 'ready_sandbox' => 'active', 'disabled' => 'inactive', 'not_configured', 'callback_invalid', 'auth_failed' => 'overdue', default => 'pending' }" />
                    </div>
                    <p class="text-sm font-medium text-charcoal">{{ $gatewayReadiness['label'] }}</p>
                    @if ($lastConnectionTest)
                        <p class="text-xs text-brand-slate">Last connection test: {{ $lastConnectionTest['status'] === 'success' ? 'succeeded' : 'failed' }} at {{ $lastConnectionTest['at'] }}.</p>
                    @endif

                    <div class="flex items-center gap-2">
                        <input type="checkbox" id="mpesa_gateway_enabled" wire:model="mpesa_gateway_enabled" class="rounded border-brand-border">
                        <x-input-label for="mpesa_gateway_enabled" value="Gateway enabled — disabling blocks new M-Pesa payment initiation for every product (SMS, subscriptions), but never blocks reconciling an already-initiated legitimate callback." class="!mb-0" />
                    </div>

                    <div>
                        <x-input-label for="mpesa_env" value="Environment" />
                        <select id="mpesa_env" wire:model="mpesa_env" class="mt-1 block w-full rounded-md border-brand-border">
                            <option value="sandbox">Sandbox (testing — never moves real money)</option>
                            <option value="production">Production (live)</option>
                        </select>
                        @if ($mpesa_env === 'production')
                            <p class="text-xs font-semibold text-danger mt-1">PRODUCTION — real money moves. Double-check every credential below against your live Daraja app before saving.</p>
                        @else
                            <p class="text-xs font-semibold text-warning mt-1">SANDBOX — test only, no real money moves.</p>
                        @endif
                        <x-input-error :messages="$errors->get('mpesa_env')" class="mt-1" />
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label for="mpesa_consumer_key" value="Consumer Key" />
                            <x-text-input id="mpesa_consumer_key" type="text" wire:model="mpesa_consumer_key" class="mt-1 block w-full" />
                            <p class="text-[11px] text-brand-slate mt-0.5">From your Daraja app's dashboard, under "Keys".</p>
                            <x-input-error :messages="$errors->get('mpesa_consumer_key')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label for="mpesa_consumer_secret" value="Consumer Secret" />
                            <x-text-input id="mpesa_consumer_secret" type="password" wire:model="mpesa_consumer_secret" class="mt-1 block w-full" placeholder="Leave blank to keep existing value" />
                            <p class="text-[11px] text-brand-slate mt-0.5">Same Daraja app page, shown once — stored encrypted here.</p>
                            <x-input-error :messages="$errors->get('mpesa_consumer_secret')" class="mt-1" />
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label for="mpesa_shortcode" value="Business Shortcode" />
                            <x-text-input id="mpesa_shortcode" type="text" wire:model="mpesa_shortcode" class="mt-1 block w-full" />
                            <p class="text-[11px] text-brand-slate mt-0.5">The Paybill/Till number Safaricom issued for this app — not 174379 unless this is genuinely a sandbox test.</p>
                            <x-input-error :messages="$errors->get('mpesa_shortcode')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label for="mpesa_shortcode_type" value="Shortcode Type" />
                            <select id="mpesa_shortcode_type" wire:model="mpesa_shortcode_type" class="mt-1 block w-full rounded-md border-brand-border">
                                <option value="paybill">Paybill</option>
                                <option value="till">Till</option>
                            </select>
                        </div>
                    </div>

                    <div>
                        <x-input-label for="mpesa_passkey" value="Daraja Passkey" />
                        <x-text-input id="mpesa_passkey" type="password" wire:model="mpesa_passkey" class="mt-1 block w-full" placeholder="Leave blank to keep existing value" />
                        <p class="text-[11px] text-brand-slate mt-0.5">From Daraja's "Lipa na M-Pesa Online" product page for this shortcode — required only to let landlords pay in-app via STK push.</p>
                        <x-input-error :messages="$errors->get('mpesa_passkey')" class="mt-1" />
                    </div>

                    <div class="flex items-center gap-3">
                        <x-primary-button type="submit">Save Payment Settings</x-primary-button>
                        <x-secondary-button type="button" wire:click="testConnection">Save & Verify Configuration</x-secondary-button>
                    </div>
                    <p class="text-xs text-brand-slate">Save first, then Save &amp; Verify to confirm Safaricom accepts these credentials and the callback configuration is valid. This never initiates a real payment or simulates a fake callback.</p>

                    <details class="border-t border-brand-border pt-4">
                        <summary class="text-sm font-semibold text-charcoal cursor-pointer">Advanced Settings</summary>
                        <div class="mt-3 space-y-4">
                            <div>
                                <x-input-label for="mpesa_callback_domain" value="Callback Domain Override (local/sandbox testing only)" />
                                <p class="text-xs text-brand-slate mb-1">
                                    Domain only — e.g. an ngrok host like <span class="font-mono">https://abcd1234.ngrok-free.app</span>. Never a full
                                    URL with a path, and never the secret — the callback path and secret are always generated automatically, never
                                    typed in here (this is exactly the field that caused a real incident: a doubled secret broke every callback
                                    silently). Leave blank in production — Kats' own app URL (<span class="font-mono">{{ $appUrl }}</span>) is used automatically.
                                </p>
                                <x-text-input id="mpesa_callback_domain" type="text" wire:model="mpesa_callback_domain" class="mt-1 block w-full" placeholder="https://your-ngrok-domain.ngrok-free.app" />
                                <x-input-error :messages="$errors->get('mpesa_callback_domain')" class="mt-1" />
                            </div>

                            <div>
                                <x-input-label value="Callback Secret" />
                                <p class="text-xs text-brand-slate mb-1">
                                    Daraja callbacks carry no signature of their own — this is what stops a forged "payment succeeded" request.
                                    Masked by default; only reveal, copy or rotate it if you actually need to.
                                </p>
                                <div class="flex gap-2 items-center">
                                    @if ($revealCallbackSecret)
                                        <x-text-input type="text" wire:model="mpesa_callback_secret" class="block w-full font-mono text-xs" readonly />
                                        <x-secondary-button type="button" wire:click="hideSecret">Hide</x-secondary-button>
                                    @else
                                        <x-text-input type="text" value="••••••••••••••••••••••••" class="block w-full font-mono text-xs" readonly />
                                        <x-secondary-button type="button" wire:click="revealSecret">Reveal</x-secondary-button>
                                    @endif
                                    <x-secondary-button type="button" wire:click="rotateCallbackSecret" wire:confirm="Rotating invalidates any callback currently in flight for a payment request initiated before this change. Continue?">Rotate</x-secondary-button>
                                </div>
                                <x-input-error :messages="$errors->get('mpesa_callback_secret')" class="mt-1" />
                            </div>

                            <div>
                                <x-input-label value="Full Callback URL (what Safaricom is actually sent)" />
                                <p class="text-xs text-brand-slate break-all font-mono mt-1">{{ $callbackUrlPreview }}</p>
                                <p class="text-[11px] text-brand-slate mt-1">Generated automatically from the domain above, the registered callback route, and the secret — there is nothing to copy-paste here; it is never built by hand.</p>
                            </div>
                        </div>
                    </details>
                </form>
            @elseif ($tab === 'legal')
                <livewire:admin.settings.legal-documents />
            @elseif ($tab === 'communications')
                <livewire:communication-templates.manager mode="admin" />
            @endif
        </div>
    </div>
