    <div>
        <x-slot name="header">
            <h2 class="font-semibold text-xl text-charcoal leading-tight">Landlord Reports</h2>
        </x-slot>

        <div class="p-6 space-y-6">
            <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 max-w-xl space-y-4">
                <div>
                    <x-input-label for="landlordId" value="Select Landlord" />
                    <select id="landlordId" wire:model.live="landlordId" class="mt-1 block w-full rounded-md border-brand-border">
                        <option value="">Choose a landlord…</option>
                        @foreach ($landlords as $landlord)
                            <option value="{{ $landlord->id }}">{{ $landlord->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            @if ($summary)
                <div class="space-y-4">
                    <div class="grid grid-cols-2 md:grid-cols-3 gap-4 max-w-3xl">
                        <x-stat-tile label="Properties" :value="$summary['properties']" />
                        <x-stat-tile label="Units" :value="$summary['units']" />
                        <x-stat-tile label="Occupancy Rate" :value="$summary['occupancyRate'].'%'" />
                        <x-stat-tile label="Expected Rent (This Month)" :value="'KSh '.number_format($summary['expectedRent'], 2)" />
                        <x-stat-tile label="Collected (This Month)" :value="'KSh '.number_format($summary['collectedRent'], 2)" tone="good" />
                        <x-stat-tile label="Outstanding" :value="'KSh '.number_format($summary['outstanding'], 2)" :tone="$summary['outstanding'] > 0 ? 'warning' : 'neutral'" />
                    </div>

                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 flex items-center justify-between max-w-2xl">
                        <div>
                            <p class="text-sm font-medium text-charcoal">Property/Unit Report — {{ $selectedLandlord->name }}</p>
                            <p class="text-xs text-brand-slate">Every property, block and unit for this landlord, with current tenant.</p>
                        </div>
                        <button wire:click="export" class="inline-flex items-center px-3 py-1.5 sm:px-4 sm:py-2 bg-navy text-white text-xs sm:text-sm font-medium rounded-md hover:bg-navy-dark">
                            Export CSV
                        </button>
                    </div>
                </div>
            @endif
        </div>
    </div>
