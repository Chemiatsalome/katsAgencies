    <div>
        <x-slot name="header">
            <h2 class="font-semibold text-xl text-charcoal leading-tight">Subscription</h2>
        </x-slot>

        <div class="p-6 space-y-6 max-w-5xl">
            @if (session('status'))
                <div class="rounded-md bg-teal/10 border border-teal/30 text-teal px-4 py-2 text-sm">{{ session('status') }}</div>
            @endif
            @if (session('error'))
                <div class="rounded-md bg-danger/10 border border-danger/30 text-danger px-4 py-2 text-sm">{{ session('error') }}</div>
            @endif

            <div class="flex gap-2 border-b border-brand-border flex-wrap">
                @foreach (['overview' => 'Overview', 'plans' => 'Plans & Pricing', 'billing' => 'Billing History'] as $value => $label)
                    <button wire:click="$set('activeTab', '{{ $value }}')" class="px-3 py-2 text-sm border-b-2 {{ $activeTab === $value ? 'border-navy text-navy font-medium' : 'border-transparent text-brand-slate hover:text-charcoal' }}">
                        {{ $label }}
                    </button>
                @endforeach
            </div>

            @if ($activeTab === 'overview')
                @include('livewire.landlord.subscription._overview')
            @elseif ($activeTab === 'plans')
                @include('livewire.landlord.subscription._plans')
            @else
                @include('livewire.landlord.subscription._billing_history')
            @endif

            @if ($submittingPaymentId)
                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-4 max-w-md space-y-2">
                    <x-input-label for="mpesaReceipt" value="M-Pesa Transaction Code" />
                    <x-text-input id="mpesaReceipt" type="text" wire:model="mpesaReceipt" class="mt-1 block w-full" placeholder="e.g. QFT1ABCD23" />
                    <x-input-error :messages="$errors->get('mpesaReceipt')" class="mt-1" />
                    <div class="flex gap-2">
                        <x-primary-button wire:click="submitReference">Submit</x-primary-button>
                        <button wire:click="$set('submittingPaymentId', null)" class="text-sm text-brand-slate hover:underline">Cancel</button>
                    </div>
                </div>
            @endif
        </div>
    </div>
