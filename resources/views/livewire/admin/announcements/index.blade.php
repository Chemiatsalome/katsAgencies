    <div>
        <x-slot name="header">
            <h2 class="font-semibold text-xl text-charcoal leading-tight">Communication Centre</h2>
        </x-slot>

        <div class="p-6 space-y-6">
            @if (session('status'))
                <div class="bg-green-50 border border-green-200 text-green-800 text-sm rounded-md px-4 py-2">{{ session('status') }}</div>
            @endif
            @if (session('error'))
                <div class="bg-red-50 border border-red-200 text-red-800 text-sm rounded-md px-4 py-2">{{ session('error') }}</div>
            @endif

            <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-4">
                <h3 class="text-sm font-semibold text-charcoal">{{ $editingId ? 'Edit Draft' : 'New Announcement' }}</h3>

                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <x-input-label for="title" value="Title" />
                        <x-text-input id="title" type="text" wire:model="title" class="mt-1 block w-full" />
                        <x-input-error :messages="$errors->get('title')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="type" value="Type" />
                        <select id="type" wire:model="type" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                            <option value="general">General</option>
                            <option value="feature">Feature Update</option>
                            <option value="maintenance">Maintenance</option>
                            <option value="policy">Policy</option>
                            <option value="pricing">Pricing</option>
                        </select>
                    </div>
                </div>

                <div>
                    <x-input-label for="body" value="Message" />
                    <textarea id="body" wire:model="body" rows="5" class="mt-1 block w-full rounded-md border-brand-border text-sm"></textarea>
                    <x-input-error :messages="$errors->get('body')" class="mt-1" />
                </div>

                <div class="grid grid-cols-3 gap-4">
                    <div>
                        <x-input-label value="Target" />
                        <select wire:model.live="targetType" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                            <option value="all">All landlords</option>
                            <option value="selected">Selected landlords</option>
                            <option value="segment">Segment</option>
                        </select>
                    </div>
                    <div>
                        <x-input-label value="Channels" />
                        <div class="mt-1 flex gap-4 text-sm">
                            <label class="flex items-center gap-1.5"><input type="checkbox" wire:model="channels" value="in_app" class="rounded border-brand-border"> In-App</label>
                            <label class="flex items-center gap-1.5"><input type="checkbox" wire:model="channels" value="email" class="rounded border-brand-border"> Email</label>
                        </div>
                        <x-input-error :messages="$errors->get('channels')" class="mt-1" />
                    </div>
                    <div class="flex flex-col gap-1 pt-5">
                        <label class="flex items-center gap-1.5 text-xs"><input type="checkbox" wire:model="requiresAcknowledgement" class="rounded border-brand-border"> Requires acknowledgement</label>
                        <label class="flex items-center gap-1.5 text-xs"><input type="checkbox" wire:model="isDashboardBanner" class="rounded border-brand-border"> Show as dashboard banner</label>
                        <label class="flex items-center gap-1.5 text-xs"><input type="checkbox" wire:model="startsNoticePeriod" class="rounded border-brand-border"> This is the official subscription-introduction notice</label>
                    </div>
                </div>

                @if ($targetType === 'selected')
                    <div>
                        <x-input-label value="Choose landlords" />
                        <select wire:model="targetLandlordIds" multiple class="mt-1 block w-full rounded-md border-brand-border text-sm" size="5">
                            @foreach ($landlords as $landlord)
                                <option value="{{ $landlord->id }}">{{ $landlord->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @elseif ($targetType === 'segment')
                    <div>
                        <x-input-label value="Segment" />
                        <select wire:model="targetSegment" class="mt-1 block w-full max-w-xs rounded-md border-brand-border text-sm">
                            <option value="notice_period_affected">Landlords affected by subscription introduction (not exempt)</option>
                        </select>
                    </div>
                @endif

                <div class="flex items-center gap-3 pt-2">
                    <x-primary-button wire:click="saveDraft">Save Draft</x-primary-button>
                    <div class="flex items-center gap-2">
                        <input type="datetime-local" wire:model="scheduledAt" class="rounded-md border-brand-border text-sm">
                        <button wire:click="scheduleIt" type="button" class="text-sm font-semibold text-teal hover:underline">Schedule</button>
                    </div>
                    @if ($editingId)
                        <button wire:click="publishNow({{ $editingId }})" wire:confirm="Publish this announcement now? It will deliver immediately to its targeted landlords." type="button" class="text-sm font-semibold text-success hover:underline">Publish Now</button>
                        <button wire:click="startCreate" type="button" class="text-sm text-brand-slate hover:underline">Cancel</button>
                    @endif
                </div>
            </div>

            <div class="flex gap-2 border-b border-brand-border">
                @foreach (['draft' => 'Drafts', 'scheduled' => 'Scheduled', 'published' => 'Published', 'archived' => 'Archived'] as $value => $label)
                    <button wire:click="$set('tab', '{{ $value }}')" class="px-3 py-2 text-sm border-b-2 {{ $tab === $value ? 'border-navy text-navy font-medium' : 'border-transparent text-brand-slate hover:text-charcoal' }}">
                        {{ $label }}
                    </button>
                @endforeach
            </div>

            <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-brand-slate">
                        <tr>
                            <th class="text-left px-5 py-2 font-medium">Title</th>
                            <th class="text-left px-5 py-2 font-medium">Type</th>
                            <th class="text-left px-5 py-2 font-medium">Target</th>
                            <th class="text-left px-5 py-2 font-medium">Recipients</th>
                            <th class="text-left px-5 py-2 font-medium">When</th>
                            <th class="text-right px-5 py-2 font-medium">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-brand-border">
                        @forelse ($announcements as $announcement)
                            <tr>
                                <td class="px-5 py-3">
                                    <a href="{{ route('admin.announcements.show', $announcement) }}" wire:navigate class="font-medium text-charcoal hover:text-teal">{{ $announcement->title }}</a>
                                    @if ($announcement->starts_notice_period)
                                        <span class="ml-1 text-[10px] font-semibold text-navy bg-navy-light px-1.5 py-0.5 rounded">NOTICE</span>
                                    @endif
                                </td>
                                <td class="px-5 py-3 capitalize">{{ $announcement->type }}</td>
                                <td class="px-5 py-3 capitalize">{{ $announcement->target_type }}</td>
                                <td class="px-5 py-3">{{ $announcement->recipients_count }}</td>
                                <td class="px-5 py-3 text-xs text-brand-slate">
                                    {{ $announcement->published_at?->format('d M Y H:i') ?? $announcement->scheduled_at?->format('d M Y H:i') ?? '—' }}
                                </td>
                                <td class="px-5 py-3 text-right space-x-2">
                                    @if (in_array($announcement->status, ['draft', 'scheduled']))
                                        <button wire:click="edit({{ $announcement->id }})" class="text-teal hover:underline">Edit</button>
                                        <button wire:click="publishNow({{ $announcement->id }})" wire:confirm="Publish now?" class="text-success hover:underline">Publish</button>
                                    @endif
                                    @if ($announcement->status === 'published')
                                        <button wire:click="retryFailed({{ $announcement->id }})" class="text-warning hover:underline">Retry Failed</button>
                                        <button wire:click="archive({{ $announcement->id }})" wire:confirm="Archive this announcement?" class="text-danger hover:underline">Archive</button>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-5 py-6 text-center text-brand-slate">No announcements here yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $announcements->links() }}
        </div>
    </div>
