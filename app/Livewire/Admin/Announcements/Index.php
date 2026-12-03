<?php

namespace App\Livewire\Admin\Announcements;

use App\Models\Announcement;
use App\Models\User;
use App\Services\AnnouncementService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use RuntimeException;

#[Layout('layouts.admin')]
class Index extends Component
{
    use WithPagination;

    #[Url]
    public string $tab = 'draft';

    public ?int $editingId = null;

    public string $title = '';

    public string $body = '';

    public string $type = 'general';

    public string $targetType = 'all';

    /** @var string[] */
    public array $targetLandlordIds = [];

    public string $targetSegment = 'notice_period_affected';

    /** @var string[] */
    public array $channels = ['in_app'];

    public bool $requiresAcknowledgement = false;

    public bool $isDashboardBanner = false;

    public bool $startsNoticePeriod = false;

    public string $scheduledAt = '';

    /**
     * Stage 3-9 item 8: `announcements.manage` was declared (PermissionSeeder)
     * but checked nowhere — route middleware only ever required role:admin,
     * so EVERY admin could create/publish/schedule/archive/retry regardless
     * of this permission. Checked at the actual mutating action, not just
     * by hiding a nav link/button.
     */
    /** `hasPermissionTo()`, not `can()` — see Admin\Subscriptions\Index::authorizeManage()'s docblock for why: this app's Gate::before() makes role:admin pass every ability check by design, so only Spatie's own direct permission check can ever withhold this specific one. */
    private function authorizeManage(): void
    {
        abort_unless(Auth::user()->hasPermissionTo('announcements.manage'), 403, 'You do not have permission to manage announcements.');
    }

    public function startCreate(): void
    {
        $this->resetErrorBag();
        $this->reset([
            'editingId', 'title', 'body', 'type', 'targetType', 'targetLandlordIds', 'targetSegment',
            'channels', 'requiresAcknowledgement', 'isDashboardBanner', 'startsNoticePeriod', 'scheduledAt',
        ]);
        $this->channels = ['in_app'];
        $this->targetType = 'all';
        $this->type = 'general';
    }

    public function edit(int $id): void
    {
        $announcement = Announcement::findOrFail($id);

        if (! in_array($announcement->status, ['draft', 'scheduled'], true)) {
            $this->addError('title', 'Only a draft or scheduled announcement can be edited directly — publish a revision instead.');

            return;
        }

        $this->editingId = $announcement->id;
        $this->title = $announcement->title;
        $this->body = $announcement->body;
        $this->type = $announcement->type;
        $this->targetType = $announcement->target_type;
        $this->targetLandlordIds = $announcement->target_landlord_ids ?? [];
        $this->targetSegment = $announcement->target_segment ?? 'notice_period_affected';
        $this->channels = $announcement->channels;
        $this->requiresAcknowledgement = $announcement->requires_acknowledgement;
        $this->isDashboardBanner = $announcement->is_dashboard_banner;
        $this->startsNoticePeriod = $announcement->starts_notice_period;
        $this->scheduledAt = $announcement->scheduled_at?->format('Y-m-d\TH:i') ?? '';
    }

    private function formData(): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'type' => $this->type,
            'target_type' => $this->targetType,
            'target_landlord_ids' => $this->targetType === 'selected' ? $this->targetLandlordIds : null,
            'target_segment' => $this->targetType === 'segment' ? $this->targetSegment : null,
            'channels' => $this->channels,
            'requires_acknowledgement' => $this->requiresAcknowledgement,
            'is_dashboard_banner' => $this->isDashboardBanner,
            'starts_notice_period' => $this->startsNoticePeriod,
            'notice_period_months' => $this->startsNoticePeriod ? 3 : null,
        ];
    }

    private function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'type' => ['required', 'in:feature,maintenance,policy,pricing,general'],
            'targetType' => ['required', 'in:all,selected,segment'],
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => ['in:in_app,email'],
        ];
    }

    public function saveDraft(): void
    {
        $this->authorizeManage();
        $this->validate($this->rules());

        $announcement = $this->editingId ? Announcement::findOrFail($this->editingId) : null;

        if ($announcement) {
            app(AnnouncementService::class)->updateDraft($announcement, $this->formData(), Auth::user());
            session()->flash('status', 'Draft updated.');
        } else {
            app(AnnouncementService::class)->createDraft($this->formData(), Auth::user());
            session()->flash('status', 'Draft saved. It will not notify anyone until you publish or schedule it.');
        }

        $this->startCreate();
    }

    public function publishNow(int $id): void
    {
        $this->authorizeManage();

        try {
            app(AnnouncementService::class)->publish(Announcement::findOrFail($id), Auth::user());
            session()->flash('status', 'Announcement published and delivery has started.');
        } catch (RuntimeException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function scheduleIt(): void
    {
        $this->authorizeManage();
        $this->validate([...$this->rules(), 'scheduledAt' => ['required', 'date', 'after:now']]);

        $announcement = $this->editingId ? Announcement::findOrFail($this->editingId) : app(AnnouncementService::class)->createDraft($this->formData(), Auth::user());

        if ($this->editingId) {
            app(AnnouncementService::class)->updateDraft($announcement, $this->formData(), Auth::user());
        }

        app(AnnouncementService::class)->schedule($announcement, \Illuminate\Support\Carbon::parse($this->scheduledAt), Auth::user());

        session()->flash('status', 'Announcement scheduled.');
        $this->startCreate();
    }

    public function archive(int $id): void
    {
        $this->authorizeManage();

        app(AnnouncementService::class)->archive(Announcement::findOrFail($id), Auth::user());
        session()->flash('status', 'Announcement archived.');
    }

    public function retryFailed(int $id): void
    {
        $this->authorizeManage();

        $retried = app(AnnouncementService::class)->retryFailedDeliveries(Announcement::findOrFail($id));
        session()->flash('status', "Retried {$retried} failed delivery/deliveries.");
    }

    public function render()
    {
        $announcements = Announcement::where('status', $this->tab)
            ->withCount('recipients')
            ->latest()
            ->paginate(15);

        return view('livewire.admin.announcements.index', [
            'announcements' => $announcements,
            'landlords' => User::role('landlord')->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
