    <div>
        <x-slot name="header">
            <h2 class="font-semibold text-xl text-charcoal leading-tight">Announcements</h2>
        </x-slot>

        <div class="p-6 space-y-4 max-w-3xl">
            @forelse ($announcements as $announcement)
                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-semibold text-charcoal">{{ $announcement->title }}</h3>
                        <span class="text-xs text-brand-slate">{{ $announcement->published_at?->format('d M Y') }}</span>
                    </div>
                    <div class="mt-2 text-sm text-charcoal">{!! $announcement->body !!}</div>

                    @if ($announcement->requires_acknowledgement)
                        <div class="mt-3">
                            @if ($acknowledgedIds->has($announcement->id))
                                <span class="text-xs text-success font-medium">Acknowledged {{ $acknowledgedIds[$announcement->id]->format('d M Y') }}</span>
                            @else
                                <button wire:click="acknowledge({{ $announcement->id }})" class="text-xs font-semibold text-white bg-navy rounded-md px-3 py-1.5 hover:bg-navy-dark">Acknowledge</button>
                            @endif
                        </div>
                    @endif
                </div>
            @empty
                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 text-center text-brand-slate text-sm">
                    No announcements yet.
                </div>
            @endforelse

            {{ $announcements->links() }}
        </div>
    </div>
