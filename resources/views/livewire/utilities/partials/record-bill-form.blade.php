<div class="mt-3 pt-3 border-t border-brand-border space-y-3">
    <div class="grid grid-cols-2 gap-4">
        <div>
            <x-input-label value="Period start" />
            <x-text-input type="date" wire:model="bill_period_start" class="mt-1 block w-full" />
            <x-input-error :messages="$errors->get('bill_period_start')" class="mt-1" />
        </div>
        <div>
            <x-input-label value="Period end" />
            <x-text-input type="date" wire:model="bill_period_end" class="mt-1 block w-full" />
            <x-input-error :messages="$errors->get('bill_period_end')" class="mt-1" />
        </div>
    </div>

    <div class="grid grid-cols-3 gap-4">
        <div>
            <x-input-label value="Total amount (KSh)" />
            <x-text-input type="number" step="0.01" wire:model="bill_total_amount" class="mt-1 block w-full" />
            <x-input-error :messages="$errors->get('bill_total_amount')" class="mt-1" />
        </div>
        <div>
            <x-input-label value="Meter reading start (optional)" />
            <x-text-input type="number" step="0.001" wire:model="bill_meter_start" class="mt-1 block w-full" />
        </div>
        <div>
            <x-input-label value="Meter reading end (optional)" />
            <x-text-input type="number" step="0.001" wire:model="bill_meter_end" class="mt-1 block w-full" />
        </div>
    </div>

    @if ($account->arrangement === 'individual')
        <p class="text-xs text-brand-slate">This is a direct bill for one occupying tenant — the full amount is allocated to them, no split needed.</p>
    @else
        <div>
            <x-input-label value="Allocation method" />
            <select wire:model.live="bill_allocation_method" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                <option value="equal_split">Equal split (occupied spaces only)</option>
                <option value="per_unit_fixed">Fixed amount per space (including vacant)</option>
                <option value="consumption_proportional">Proportional to a reported weight/reading per space</option>
                <option value="manual">Manual — enter each space's amount</option>
                <option value="not_allocated">Not allocated — I'm absorbing this cost</option>
            </select>
            <x-input-error :messages="$errors->get('bill_allocation_method')" class="mt-1" />
        </div>
    @endif

    @if ($account->arrangement !== 'individual' && in_array($bill_allocation_method, ['manual', 'consumption_proportional']))
        <div class="bg-offwhite rounded-md p-3">
            <p class="text-xs text-brand-slate mb-2">
                @if ($bill_allocation_method === 'manual')
                    Enter the exact amount each occupied space should be charged — it's fine to leave a space blank or at 0 if it shouldn't be charged this time.
                @else
                    Enter a reading/weight for each occupied space (e.g. a sub-meter you read by hand) — the bill is split proportionally to these, not literally measured by this app.
                @endif
            </p>
            @foreach ($coveredHousesForBillForm as $house)
                <div class="flex items-center gap-3 mb-2">
                    <span class="text-xs text-charcoal w-24 shrink-0">{{ $house->house_number }}</span>
                    @if ($bill_allocation_method === 'manual')
                        <x-text-input type="number" step="0.01" wire:model="bill_manual_amounts.{{ $house->id }}" class="w-32 text-sm" placeholder="Amount" />
                    @else
                        <x-text-input type="number" step="0.001" wire:model="bill_consumption_weights.{{ $house->id }}" class="w-32 text-sm" placeholder="Weight/reading" />
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    <div class="flex items-center gap-3">
        <x-primary-button type="button" wire:click="recordBill" wire:loading.attr="disabled" wire:target="recordBill">Record Bill</x-primary-button>
        <x-secondary-button type="button" wire:click="cancelRecordBill">Cancel</x-secondary-button>
    </div>
</div>
