<?php

namespace Tests\Feature;

use App\Livewire\Admin\Announcements\Index as AdminAnnouncementsIndex;
use App\Mail\GenericNotificationMail;
use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Models\AppNotification;
use App\Models\User;
use App\Services\AnnouncementService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class AnnouncementCommunicationCentreTest extends TestCase
{
    use RefreshDatabase;

    private function draftData(array $overrides = []): array
    {
        return [
            'title' => 'New feature: bulk receipts',
            'body' => 'You can now export receipts in bulk.',
            'type' => 'feature',
            'target_type' => 'all',
            'channels' => ['in_app', 'email'],
            'requires_acknowledgement' => false,
            'is_dashboard_banner' => false,
            'starts_notice_period' => false,
            ...$overrides,
        ];
    }

    public function test_only_an_admin_can_reach_the_communication_centre(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $this->actingAs($landlord)->get(route('admin.announcements.index'))->assertForbidden();
    }

    public function test_a_draft_notifies_nobody_and_does_not_start_the_notice_period(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        app(AnnouncementService::class)->createDraft($this->draftData(['starts_notice_period' => true]), $admin);

        $this->assertEquals(0, AnnouncementRecipient::count());
        Mail::assertNothingSent();
        $this->assertEquals('FREE_ACCESS', app(SubscriptionService::class)->mode());
    }

    public function test_publishing_delivers_in_app_and_email_to_every_landlord_exactly_once(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlordCount = User::role('landlord')->count();

        $announcement = app(AnnouncementService::class)->createDraft($this->draftData(), $admin);
        app(AnnouncementService::class)->publish($announcement, $admin);

        $this->assertEquals($landlordCount, AnnouncementRecipient::where('announcement_id', $announcement->id)->count());
        Mail::assertSent(GenericNotificationMail::class, $landlordCount);
        $this->assertEquals(
            $landlordCount,
            AppNotification::where('related_type', $announcement->getMorphClass())
                ->where('related_id', $announcement->id)
                ->where('channel', 'in_app')
                ->count()
        );
    }

    public function test_publishing_a_notice_period_announcement_starts_the_notice_period(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $announcement = app(AnnouncementService::class)->createDraft($this->draftData([
            'starts_notice_period' => true, 'notice_period_months' => 3,
        ]), $admin);

        $this->assertEquals('FREE_ACCESS', app(SubscriptionService::class)->mode());

        app(AnnouncementService::class)->publish($announcement, $admin);

        $this->assertEquals('NOTICE_PERIOD', app(SubscriptionService::class)->mode());
        $this->assertEquals($announcement->id, app(SubscriptionService::class)->noticeAnnouncementId());
    }

    public function test_scheduled_announcement_only_publishes_once_its_time_arrives(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $announcement = app(AnnouncementService::class)->createDraft($this->draftData(), $admin);
        app(AnnouncementService::class)->schedule($announcement, now()->addHour(), $admin);

        $this->artisan('announcements:publish-scheduled');
        $this->assertEquals('scheduled', $announcement->fresh()->status);
        Mail::assertNothingSent();

        $this->travel(2)->hours();
        $this->artisan('announcements:publish-scheduled');

        $this->assertEquals('published', $announcement->fresh()->status);
        Mail::assertSent(GenericNotificationMail::class);
    }

    public function test_retrying_failed_deliveries_never_duplicates_an_already_sent_channel(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $announcement = app(AnnouncementService::class)->createDraft($this->draftData(), $admin);
        app(AnnouncementService::class)->publish($announcement, $admin);

        $recipient = $announcement->recipients()->with(['inAppNotification', 'emailNotification'])->first();
        $originalInAppId = $recipient->in_app_notification_id;
        $recipient->emailNotification->update(['delivery_status' => 'failed', 'status' => 'failed']);

        app(AnnouncementService::class)->retryFailedDeliveries($announcement);

        $recipient->refresh();
        // in_app was never touched — still the exact same row, not a new one.
        $this->assertEquals($originalInAppId, $recipient->in_app_notification_id);
        $this->assertEquals(1, AnnouncementRecipient::where('announcement_id', $announcement->id)->where('user_id', $recipient->user_id)->count());
    }

    public function test_targeting_selected_landlords_only_notifies_those_chosen(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $otherLandlord = User::factory()->create();
        $otherLandlord->assignRole('landlord');

        $announcement = app(AnnouncementService::class)->createDraft($this->draftData([
            'target_type' => 'selected', 'target_landlord_ids' => [$landlord->id],
        ]), $admin);
        app(AnnouncementService::class)->publish($announcement, $admin);

        $this->assertTrue(AnnouncementRecipient::where('announcement_id', $announcement->id)->where('user_id', $landlord->id)->exists());
        $this->assertFalse(AnnouncementRecipient::where('announcement_id', $announcement->id)->where('user_id', $otherLandlord->id)->exists());
    }

    public function test_segment_targeting_excludes_exempt_landlords(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();

        app(SubscriptionService::class)->grantExemption($landlord->id, 'VIP', $admin);

        $announcement = app(AnnouncementService::class)->createDraft($this->draftData([
            'target_type' => 'segment', 'target_segment' => 'notice_period_affected',
        ]), $admin);
        app(AnnouncementService::class)->publish($announcement, $admin);

        $this->assertFalse(AnnouncementRecipient::where('announcement_id', $announcement->id)->where('user_id', $landlord->id)->exists());
    }

    public function test_a_landlord_can_acknowledge_an_announcement_that_requires_it(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();

        $announcement = app(AnnouncementService::class)->createDraft($this->draftData(['requires_acknowledgement' => true]), $admin);
        app(AnnouncementService::class)->publish($announcement, $admin);

        app(AnnouncementService::class)->acknowledge($announcement, $landlord);

        $this->assertNotNull(AnnouncementRecipient::where('announcement_id', $announcement->id)->where('user_id', $landlord->id)->first()->acknowledged_at);
    }

    public function test_a_landlord_sees_current_and_historical_announcements(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();

        $first = app(AnnouncementService::class)->createDraft($this->draftData(['title' => 'First']), $admin);
        app(AnnouncementService::class)->publish($first, $admin);

        $second = app(AnnouncementService::class)->createDraft($this->draftData(['title' => 'Second']), $admin);
        app(AnnouncementService::class)->publish($second, $admin);
        app(AnnouncementService::class)->archive($second, $admin);

        Livewire::actingAs($landlord)
            ->test(\App\Livewire\Landlord\Announcements\Index::class)
            ->assertSee('First')
            ->assertSee('Second');
    }

    public function test_admin_can_create_and_publish_an_announcement_through_the_livewire_component(): void
    {
        Mail::fake();
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $component = Livewire::actingAs($admin)
            ->test(AdminAnnouncementsIndex::class)
            ->set('title', 'Scheduled maintenance tonight')
            ->set('body', 'The platform will be briefly unavailable.')
            ->set('type', 'maintenance')
            ->set('targetType', 'all')
            ->set('channels', ['in_app'])
            ->call('saveDraft');

        $announcement = Announcement::where('title', 'Scheduled maintenance tonight')->firstOrFail();
        $this->assertEquals('draft', $announcement->status);

        Livewire::actingAs($admin)
            ->test(AdminAnnouncementsIndex::class)
            ->call('publishNow', $announcement->id);

        $this->assertEquals('published', $announcement->fresh()->status);
    }
}
