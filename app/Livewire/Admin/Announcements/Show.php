<?php

namespace App\Livewire\Admin\Announcements;

use App\Models\Announcement;
use App\Services\AnnouncementService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.admin')]
class Show extends Component
{
    public Announcement $announcement;

    public function mount(Announcement $announcement): void
    {
        $this->announcement = $announcement;
    }

    public function retryFailed(): void
    {
        $retried = app(AnnouncementService::class)->retryFailedDeliveries($this->announcement);
        session()->flash('status', "Retried {$retried} failed delivery/deliveries.");
    }

    public function render()
    {
        $recipients = $this->announcement->recipients()
            ->with(['user', 'inAppNotification', 'emailNotification'])
            ->paginate(25);

        return view('livewire.admin.announcements.show', [
            'recipients' => $recipients,
            'totalRecipients' => $this->announcement->recipients()->count(),
            'acknowledgedCount' => $this->announcement->recipients()->whereNotNull('acknowledged_at')->count(),
            'failedEmailCount' => $this->announcement->recipients()->whereHas('emailNotification', fn ($q) => $q->where('delivery_status', 'failed'))->count(),
        ]);
    }
}
