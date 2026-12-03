<?php

namespace App\Livewire\Admin\SupportTickets;

use App\Models\SupportTicket;
use App\Services\SupportTicketService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.admin')]
class Index extends Component
{
    #[Url]
    public string $status = 'open';

    #[Url]
    public bool $priorityOnly = false;

    public ?int $expandedTicketId = null;

    public string $replyBody = '';

    public string $resolveNote = '';

    public function mount(): void
    {
        $this->authorize('viewAny', SupportTicket::class);
    }

    public function toggleExpand(int $ticketId): void
    {
        // A chat conversation list selects, it doesn't accordion-toggle —
        // clicking the already-open conversation again should not close it.
        $this->expandedTicketId = $ticketId;
        $this->replyBody = '';
        $this->resolveNote = '';
    }

    public function reply(int $ticketId): void
    {
        $ticket = SupportTicket::findOrFail($ticketId);
        $this->authorize('update', $ticket);

        $this->validate(['replyBody' => ['required', 'string', 'max:5000']]);

        app(SupportTicketService::class)->reply($ticket, Auth::user(), $this->replyBody);

        $this->replyBody = '';
        session()->flash('status', 'Reply sent.');
    }

    public function resolve(int $ticketId): void
    {
        $ticket = SupportTicket::findOrFail($ticketId);
        $this->authorize('update', $ticket);

        app(SupportTicketService::class)->resolve($ticket, Auth::user(), $this->resolveNote ?: null);

        $this->resolveNote = '';
        session()->flash('status', 'Ticket marked resolved.');
    }

    public function render()
    {
        $query = SupportTicket::with('landlord', 'replies.user')
            ->when($this->status !== 'all', fn ($q) => $q->where('status', $this->status))
            ->when($this->priorityOnly, fn ($q) => $q->priority())
            // Priority-eligible tickets surface first within whichever
            // status filter is active — staff can identify and prioritize
            // them without needing the separate priorityOnly filter too.
            ->orderByDesc('is_priority')
            ->latest();

        $tickets = $query->get();

        return view('livewire.admin.support-tickets.index', [
            'tickets' => $tickets,
            'selectedTicket' => $tickets->firstWhere('id', $this->expandedTicketId),
        ]);
    }
}
