<div class="bg-white shadow-sm rounded-lg border border-brand-border p-5">
    <h3 class="text-sm font-semibold text-brand-slate mb-4">Record Rent Payment</h3>

    @if ($restricted)
        <div class="rounded-md bg-warning/10 border border-warning/30 text-charcoal text-sm px-4 py-3">
            Your subscription has expired. You can continue accessing your existing records, but recording and confirming new rental payments is temporarily unavailable.
            Renew your subscription to restore access.
            <a href="{{ route('landlord.subscription.index') }}" wire:navigate class="font-semibold text-teal hover:underline">Renew your subscription →</a>
        </div>
    @else
    <form wire:submit="save" class="space-y-4">
        <p class="text-xs text-brand-slate">
            Applied automatically to whatever's outstanding, oldest month first. Anything left over — or the whole amount, if nothing's currently due — is recorded as advance credit.
        </p>

        <div class="grid grid-cols-2 gap-3">
            <div>
                <x-input-label for="amount" value="Amount (KSh)" />
                <x-text-input id="amount" type="number" step="0.01" wire:model="amount" class="mt-1 block w-full" />
                <x-input-error :messages="$errors->get('amount')" class="mt-1" />
            </div>
            <div>
                <x-input-label for="payment_date" value="Date" />
                <x-text-input id="payment_date" type="date" wire:model="payment_date" class="mt-1 block w-full" />
            </div>
        </div>

        <div class="grid grid-cols-2 gap-3">
            <div>
                <x-input-label for="method" value="Method" />
                <select id="method" wire:model="method" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                    <option value="mpesa">M-Pesa</option>
                    <option value="bank">Bank</option>
                    <option value="cash">Cash</option>
                    <option value="other">Other</option>
                </select>
            </div>
            <div>
                <x-input-label for="reference_number" value="Reference No. (optional)" />
                <x-text-input id="reference_number" type="text" wire:model="reference_number" class="mt-1 block w-full" />
            </div>
        </div>

        <div>
            <x-input-label for="notes" value="Notes (optional)" />
            <x-text-input id="notes" type="text" wire:model="notes" class="mt-1 block w-full" />
        </div>

        <x-primary-button type="submit">Record Payment</x-primary-button>
    </form>
    @endif
</div>
