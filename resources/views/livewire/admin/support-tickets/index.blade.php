<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-charcoal leading-tight">Support Tickets</h2>
    </x-slot>

    <div class="p-6">
        @if (session('status'))
            <div x-data x-init="$el.scrollIntoView({behavior: 'smooth', block: 'center'})" class="mb-4 rounded-md bg-teal/10 border border-teal/30 text-teal px-4 py-2 text-sm">{{ session('status') }}</div>
        @endif

        <div class="bg-white shadow-sm rounded-lg border border-brand-border flex h-[75vh] max-h-[820px] min-h-[480px] overflow-hidden">
            {{-- Conversation list — every landlord's tickets, not just one --}}
            <div class="w-full sm:w-80 shrink-0 border-r border-brand-border flex flex-col {{ $selectedTicket ? 'hidden sm:flex' : 'flex' }}">
                <div class="p-3 border-b border-brand-border space-y-2">
                    <select wire:model.live="status" class="w-full rounded-md border-gray-300 text-xs">
                        <option value="all">All landlords · All statuses</option>
                        <option value="open">Open</option>
                        <option value="in_progress">In progress</option>
                        <option value="resolved">Resolved</option>
                    </select>
                    <label class="flex items-center gap-1.5 text-xs text-brand-slate">
                        <input type="checkbox" wire:model.live="priorityOnly" class="rounded border-gray-300">
                        Priority-eligible only
                    </label>
                </div>

                <div class="flex-1 overflow-y-auto divide-y divide-gray-100">
                    @forelse ($tickets as $ticket)
                        @php
                            $lastEntry = $ticket->replies->last();
                            $preview = $lastEntry ? $lastEntry->body : $ticket->message;
                            $previewWhen = $lastEntry ? $lastEntry->created_at : $ticket->created_at;
                        @endphp
                        <button
                            wire:click="toggleExpand({{ $ticket->id }})"
                            wire:key="conv-{{ $ticket->id }}"
                            class="w-full text-left px-4 py-3 hover:bg-gray-50 transition-colors {{ $selectedTicket?->id === $ticket->id ? 'bg-navy-light/40' : '' }}"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-sm font-medium text-charcoal truncate flex items-center gap-1.5">
                                    @if ($ticket->is_priority)
                                        <span class="shrink-0 rounded-full bg-amber-100 text-amber-700 text-[10px] font-semibold px-1.5 py-0.5">Priority</span>
                                    @endif
                                    {{ $ticket->landlord?->name ?? 'Unknown landlord' }}
                                </span>
                                <x-status-badge :status="$ticket->status" />
                            </div>
                            <p class="text-xs text-charcoal/80 truncate mt-0.5">{{ $ticket->subject }}</p>
                            <p class="text-xs text-brand-slate truncate">{{ $preview }}</p>
                            <p class="text-[11px] text-gray-400 mt-0.5">{{ ucfirst($ticket->category) }} · {{ $previewWhen->diffForHumans() }}</p>
                        </button>
                    @empty
                        <div class="px-4 py-6 text-center text-gray-400 text-sm">No support tickets.</div>
                    @endforelse
                </div>
            </div>

            {{-- Thread --}}
            <div class="flex-1 min-w-0 flex flex-col {{ ! $selectedTicket ? 'hidden sm:flex' : 'flex' }}">
                @if ($selectedTicket)
                    <div x-data="{ resolving: false }" class="shrink-0">
                        <div class="h-14 border-b border-brand-border flex items-center gap-2 px-4">
                            <button wire:click="$set('expandedTicketId', null)" class="sm:hidden p-1 -ml-1 text-brand-slate hover:text-charcoal">
                                <x-nav-icon name="chevron-left" class="h-5 w-5" />
                            </button>
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-semibold text-charcoal truncate">{{ $selectedTicket->landlord?->name ?? 'Unknown landlord' }} — {{ $selectedTicket->subject }}</p>
                                <p class="text-[11px] text-brand-slate">{{ ucfirst($selectedTicket->category) }}</p>
                            </div>
                            <x-status-badge :status="$selectedTicket->status" />
                            @if ($selectedTicket->status !== 'resolved')
                                <button type="button" @click="resolving = ! resolving" class="shrink-0 text-xs font-medium text-success hover:underline">Resolve</button>
                            @endif
                        </div>

                        @if ($selectedTicket->status !== 'resolved')
                            <div x-show="resolving" x-cloak class="border-b border-brand-border bg-success/5 p-3">
                                <form wire:submit="resolve({{ $selectedTicket->id }})" class="flex items-end gap-2">
                                    <textarea wire:model="resolveNote" rows="1" class="flex-1 rounded-md border-gray-300 text-sm resize-none" placeholder="Resolution note (optional)..."></textarea>
                                    <button type="submit" class="shrink-0 bg-success text-white text-xs font-medium px-3 py-2 rounded-md hover:bg-success/90">Confirm Resolved</button>
                                </form>
                            </div>
                        @endif
                    </div>

                    <div class="flex-1 overflow-y-auto p-4 space-y-3 bg-gray-50">
                        {{-- Opening message is always the landlord's, never admin's --}}
                        <div class="flex flex-col items-start">
                            <div class="max-w-[75%] rounded-2xl rounded-tl-sm bg-white border border-gray-200 text-charcoal px-3.5 py-2 text-sm whitespace-pre-line">{{ $selectedTicket->message }}</div>
                            <span class="text-[11px] text-gray-400 mt-1">{{ $selectedTicket->landlord?->name }} · {{ $selectedTicket->created_at->format('d M, H:i') }}</span>
                        </div>

                        @foreach ($selectedTicket->replies as $reply)
                            @php $isAdmin = $reply->user?->hasRole('admin'); @endphp
                            <div class="flex flex-col {{ $isAdmin ? 'items-end' : 'items-start' }}">
                                <div class="max-w-[75%] rounded-2xl {{ $isAdmin ? 'rounded-tr-sm bg-navy text-white' : 'rounded-tl-sm bg-white border border-gray-200 text-charcoal' }} px-3.5 py-2 text-sm whitespace-pre-line">{{ $reply->body }}</div>
                                <span class="text-[11px] text-gray-400 mt-1">
                                    {{ $isAdmin ? 'Admin' : $selectedTicket->landlord?->name }} · {{ $reply->created_at->format('d M, H:i') }}
                                </span>
                            </div>
                        @endforeach

                        @if ($selectedTicket->status === 'resolved')
                            <p class="text-center text-xs text-success pt-2">Resolved {{ $selectedTicket->resolved_at?->format('d M Y') }} by {{ $selectedTicket->resolvedBy?->name }}.</p>
                        @endif

                        <div wire:key="scroll-anchor-{{ $selectedTicket->id }}-{{ $selectedTicket->replies->count() }}" x-data x-init="$el.scrollIntoView()"></div>
                    </div>

                    @if ($selectedTicket->status !== 'resolved')
                        <form wire:submit="reply({{ $selectedTicket->id }})" class="shrink-0 border-t border-brand-border p-3 flex items-end gap-2">
                            <div class="flex-1">
                                <textarea wire:model="replyBody" rows="1" class="w-full rounded-md border-gray-300 text-sm resize-none" placeholder="Type a message..."></textarea>
                                <x-input-error :messages="$errors->get('replyBody')" class="mt-1" />
                            </div>
                            <button type="submit" class="shrink-0 h-10 w-10 flex items-center justify-center rounded-full bg-teal text-white hover:bg-teal/90" title="Send">
                                <x-nav-icon name="send" class="h-5 w-5" />
                            </button>
                        </form>
                    @endif
                @else
                    <div class="flex-1 flex items-center justify-center text-center p-6">
                        <p class="text-sm text-brand-slate">Select a conversation from the left.</p>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
