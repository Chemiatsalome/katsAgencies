<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-charcoal leading-tight">Support</h2>
    </x-slot>

    <div class="p-6">
        @if (session('status'))
            <div x-data x-init="$el.scrollIntoView({behavior: 'smooth', block: 'center'})" class="mb-4 rounded-md bg-teal/10 border border-teal/30 text-teal px-4 py-2 text-sm">{{ session('status') }}</div>
        @endif

        <div class="bg-white shadow-sm rounded-lg border border-brand-border flex h-[75vh] max-h-[820px] min-h-[480px] overflow-hidden">
            {{-- Conversation list --}}
            <div class="w-full sm:w-72 shrink-0 border-r border-brand-border flex flex-col {{ ($selectedTicket || $showNewForm) ? 'hidden sm:flex' : 'flex' }}">
                <div class="p-3 border-b border-brand-border flex items-center justify-between gap-2">
                    <select wire:model.live="status" class="rounded-md border-gray-300 text-xs flex-1 min-w-0">
                        <option value="all">All</option>
                        <option value="open">Open</option>
                        <option value="in_progress">In progress</option>
                        <option value="resolved">Resolved</option>
                    </select>
                    <button wire:click="openNewForm" class="shrink-0 bg-navy text-white text-xs font-medium px-3 py-1.5 rounded-md hover:bg-navy/90">+ New</button>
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
                                <span class="text-sm font-medium text-charcoal truncate">{{ $ticket->subject }}</span>
                                <x-status-badge :status="$ticket->status" />
                            </div>
                            <p class="text-xs text-brand-slate mt-0.5 truncate">{{ $preview }}</p>
                            <p class="text-[11px] text-gray-400 mt-0.5">{{ ucfirst($ticket->category) }} · {{ $previewWhen->diffForHumans() }}</p>
                        </button>
                    @empty
                        <div class="px-4 py-6 text-center text-gray-400 text-sm">No support tickets yet.</div>
                    @endforelse
                </div>
            </div>

            {{-- Thread / compose --}}
            <div class="flex-1 min-w-0 flex flex-col {{ (! $selectedTicket && ! $showNewForm) ? 'hidden sm:flex' : 'flex' }}">
                @if ($showNewForm)
                    <div class="h-14 shrink-0 border-b border-brand-border flex items-center gap-2 px-4">
                        <button wire:click="cancelNewForm" class="sm:hidden p-1 -ml-1 text-brand-slate hover:text-charcoal">
                            <x-nav-icon name="chevron-left" class="h-5 w-5" />
                        </button>
                        <h3 class="text-sm font-semibold text-charcoal">New Conversation</h3>
                    </div>

                    <div class="flex-1 overflow-y-auto p-4">
                        <form wire:submit="submit" class="space-y-4 max-w-md">
                            <div>
                                <label class="block text-sm font-medium text-charcoal mb-1">Category</label>
                                <select wire:model="category" class="w-full rounded-md border-gray-300 text-sm">
                                    <option value="payment">Payment / Payout</option>
                                    <option value="billing">Billing</option>
                                    <option value="technical">Technical issue</option>
                                    <option value="account">Account</option>
                                    <option value="other">Other</option>
                                </select>
                                <x-input-error :messages="$errors->get('category')" class="mt-1" />
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-charcoal mb-1">Subject</label>
                                <input type="text" wire:model="subject" class="w-full rounded-md border-gray-300 text-sm" maxlength="255">
                                <x-input-error :messages="$errors->get('subject')" class="mt-1" />
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-charcoal mb-1">Message</label>
                                <textarea wire:model="message" rows="4" class="w-full rounded-md border-gray-300 text-sm" placeholder="Describe what's going on..."></textarea>
                                <x-input-error :messages="$errors->get('message')" class="mt-1" />
                            </div>
                            <div class="flex items-center gap-3">
                                <button type="submit" class="bg-teal text-white text-sm font-medium px-4 py-2 rounded-md hover:bg-teal/90">Start Conversation</button>
                                <button type="button" wire:click="cancelNewForm" class="text-sm text-brand-slate hover:underline">Cancel</button>
                            </div>
                        </form>
                    </div>
                @elseif ($selectedTicket)
                    <div class="h-14 shrink-0 border-b border-brand-border flex items-center gap-2 px-4">
                        <button wire:click="$set('expandedTicketId', null)" class="sm:hidden p-1 -ml-1 text-brand-slate hover:text-charcoal">
                            <x-nav-icon name="chevron-left" class="h-5 w-5" />
                        </button>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-semibold text-charcoal truncate">{{ $selectedTicket->subject }}</p>
                            <p class="text-[11px] text-brand-slate">{{ ucfirst($selectedTicket->category) }}</p>
                        </div>
                        <x-status-badge :status="$selectedTicket->status" />
                    </div>

                    <div class="flex-1 overflow-y-auto p-4 space-y-3 bg-gray-50">
                        {{-- Opening message — always the landlord's own, so always "self" here --}}
                        <div class="flex flex-col items-end">
                            <div class="max-w-[75%] rounded-2xl rounded-tr-sm bg-navy text-white px-3.5 py-2 text-sm whitespace-pre-line">{{ $selectedTicket->message }}</div>
                            <span class="text-[11px] text-gray-400 mt-1">You · {{ $selectedTicket->created_at->format('d M, H:i') }}</span>
                        </div>

                        @foreach ($selectedTicket->replies as $reply)
                            @php $isSelf = $reply->user_id === auth()->id(); @endphp
                            <div class="flex flex-col {{ $isSelf ? 'items-end' : 'items-start' }}">
                                <div class="max-w-[75%] rounded-2xl {{ $isSelf ? 'rounded-tr-sm bg-navy text-white' : 'rounded-tl-sm bg-white border border-gray-200 text-charcoal' }} px-3.5 py-2 text-sm whitespace-pre-line">{{ $reply->body }}</div>
                                <span class="text-[11px] text-gray-400 mt-1">
                                    {{ $isSelf ? 'You' : 'Kats Agencies Admin' }} · {{ $reply->created_at->format('d M, H:i') }}
                                </span>
                            </div>
                        @endforeach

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
                    @else
                        <div class="shrink-0 border-t border-brand-border p-3 text-center text-xs text-success">
                            Resolved {{ $selectedTicket->resolved_at?->format('d M Y') }}.
                        </div>
                    @endif
                @else
                    <div class="flex-1 flex items-center justify-center text-center p-6">
                        <div>
                            <p class="text-sm text-brand-slate">Select a conversation, or</p>
                            <button wire:click="openNewForm" class="mt-1 text-teal font-medium text-sm hover:underline">start a new one</button>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
