<?php

namespace App\Livewire\Landlord\Announcements;

use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Services\AnnouncementService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.admin')]
class Index extends Component
{
    use WithPagination;

    public function mount(): void
    {
        abort_unless(Auth::user()->hasRole('landlord'), 403);
    }

    public function acknowledge(int $announcementId): void
    {
        app(AnnouncementService::class)->acknowledge(Announcement::findOrFail($announcementId), Auth::user());
    }

    public function render()
    {
        $landlordId = Auth::id();

        $announcements = Announcement::query()
            ->whereIn('id', AnnouncementRecipient::where('user_id', $landlordId)->pluck('announcement_id'))
            ->whereIn('status', ['published', 'archived'])
            ->latest('published_at')
            ->paginate(10);

        $acknowledgedIds = AnnouncementRecipient::where('user_id', $landlordId)
            ->whereNotNull('acknowledged_at')
            ->pluck('acknowledged_at', 'announcement_id');

        return view('livewire.landlord.announcements.index', [
            'announcements' => $announcements,
            'acknowledgedIds' => $acknowledgedIds,
        ]);
    }
}
