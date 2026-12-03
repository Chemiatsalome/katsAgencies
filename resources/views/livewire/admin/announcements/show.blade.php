    <div>
        <x-slot name="header">
            <h2 class="font-semibold text-xl text-charcoal leading-tight">{{ $announcement->title }}</h2>
        </x-slot>

        <div class="p-6 space-y-6">
            @if (session('status'))
                <div class="bg-green-50 border border-green-200 text-green-800 text-sm rounded-md px-4 py-2">{{ session('status') }}</div>
            @endif

            <p><a href="{{ route('admin.announcements.index') }}" wire:navigate class="text-sm text-teal hover:underline">&larr; Back to Communication Centre</a></p>

            <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-3">
                <div class="flex items-center gap-2">
                    <x-status-badge :status="$announcement->status" />
                    <span class="text-xs text-brand-slate capitalize">{{ $announcement->type }} · {{ $announcement->target_type }}</span>
                </div>
                <div class="text-sm text-charcoal">{!! $announcement->body !!}</div>
            </div>

            <div class="grid grid-cols-3 gap-4">
                <x-stat-tile label="Total Recipients" value="{{ $totalRecipients }}" tone="neutral" />
                <x-stat-tile label="Acknowledged" value="{{ $acknowledgedCount }}" tone="good" />
                <x-stat-tile label="Failed Email Deliveries" value="{{ $failedEmailCount }}" :tone="$failedEmailCount > 0 ? 'critical' : 'neutral'" />
            </div>

            @if ($failedEmailCount > 0)
                <button wire:click="retryFailed" class="text-sm font-semibold text-warning hover:underline">Retry {{ $failedEmailCount }} failed email delivery/deliveries</button>
            @endif

            <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-brand-slate">
                        <tr>
                            <th class="text-left px-5 py-2 font-medium">Landlord</th>
                            <th class="text-left px-5 py-2 font-medium">In-App</th>
                            <th class="text-left px-5 py-2 font-medium">Email</th>
                            <th class="text-left px-5 py-2 font-medium">Acknowledged</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-brand-border">
                        @foreach ($recipients as $recipient)
                            <tr>
                                <td class="px-5 py-3">{{ $recipient->user->name }}</td>
                                <td class="px-5 py-3">
                                    @if ($recipient->inAppNotification)
                                        <x-status-badge :status="$recipient->inAppNotification->status" />
                                    @else
                                        <span class="text-brand-slate">—</span>
                                    @endif
                                </td>
                                <td class="px-5 py-3">
                                    @if ($recipient->emailNotification)
                                        <x-status-badge :status="$recipient->emailNotification->delivery_status ?? $recipient->emailNotification->status" />
                                    @else
                                        <span class="text-brand-slate">—</span>
                                    @endif
                                </td>
                                <td class="px-5 py-3">
                                    {{ $recipient->acknowledged_at?->format('d M Y H:i') ?? '—' }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $recipients->links() }}
        </div>
    </div>
