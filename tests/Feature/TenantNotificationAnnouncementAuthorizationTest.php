<?php

namespace Tests\Feature;

use App\Livewire\Tenant\Announcements\Index as AnnouncementsIndex;
use App\Livewire\Tenant\Notifications\Index as TenantNotificationsIndex;
use App\Models\AppNotification;
use App\Models\House;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\TenancyProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Phase 8A — the read-only Phase 8 audit found no regression coverage at all
 * for Tenant\Notifications\Index's own scoping (it was never exercised by
 * any existing test), so these prove, rather than merely assume, that one
 * tenant can never read or act on another tenant's notifications or
 * announcements. Mirrors the second tenant + portal-account pattern already
 * established in TwoWayMessagingTest rather than inventing a new one.
 */
class TenantNotificationAnnouncementAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function createTenancyFor(User $landlord, string $tenantName, string $phone): \App\Models\Tenancy
    {
        $property = $landlord->properties()->firstOrFail();
        $house = House::whereHas('block', fn ($q) => $q->where('property_id', $property->id))->vacant()->firstOrFail();

        $tenant = Tenant::create([
            'name' => $tenantName,
            'phone' => $phone,
            'payment_due_day' => 1,
        ]);

        return app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id,
            'move_in_date' => now()->subMonth()->format('Y-m-d'),
            'monthly_rent' => $house->monthly_rent,
            'deposit_required' => $house->deposit_amount,
            'rent_due_day' => 1,
        ]);
    }

    // --- 1. Cross-tenant notification access --------------------------------------------

    public function test_a_tenant_cannot_mark_another_tenants_notification_as_read(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $tenancyA = $this->createTenancyFor($landlord, 'Notification Tenant A', '0700111222');
        $tenancyB = $this->createTenancyFor($landlord, 'Notification Tenant B', '0700111333');
        $userA = app(TenancyProvisioningService::class)->createPortalAccount($tenancyA->tenant, $tenancyA->tenant->name, 'notif-tenant-a@example.test', 'password');

        app(NotificationService::class)->notify($tenancyA->tenant, 'deposit_requested', 'For A', 'Belongs to A.', ['in_app']);
        app(NotificationService::class)->notify($tenancyB->tenant, 'deposit_requested', 'For B', 'Belongs to B.', ['in_app']);

        $notificationB = AppNotification::where('notifiable_type', $tenancyB->tenant->getMorphClass())
            ->where('notifiable_id', $tenancyB->tenant->id)
            ->firstOrFail();

        // Tenant\Notifications\Index::markRead() scopes its own lookup to
        // the acting tenant via a bare findOrFail() — a cross-tenant id
        // throws Eloquent's raw ModelNotFoundException directly (the
        // established convention in this suite, e.g. TwoWayMessagingTest's
        // and TenantRentAndTenancyModuleTest's own cross-tenant tests),
        // not an HTTP-rendered 404 Livewire's test harness could catch via
        // assertStatus() — caught manually here so the "unchanged" assertion
        // below still runs afterward.
        try {
            Livewire::actingAs($userA)
                ->test(TenantNotificationsIndex::class)
                ->call('markRead', $notificationB->id);
            $this->fail('Expected a ModelNotFoundException for a cross-tenant notification id.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            // Expected — the 404-equivalent rejection.
        }

        $this->assertNull($notificationB->fresh()->read_at, "Tenant B's notification must remain unchanged.");
    }

    // --- 2. Cross-tenant mark-all-read isolation -----------------------------------------

    public function test_mark_all_read_only_affects_the_acting_tenants_own_notifications(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $tenancyA = $this->createTenancyFor($landlord, 'Mark All Tenant A', '0700222333');
        $tenancyB = $this->createTenancyFor($landlord, 'Mark All Tenant B', '0700222444');
        $userA = app(TenancyProvisioningService::class)->createPortalAccount($tenancyA->tenant, $tenancyA->tenant->name, 'markall-tenant-a@example.test', 'password');

        app(NotificationService::class)->notify($tenancyA->tenant, 'deposit_requested', 'A1', 'First for A.', ['in_app']);
        app(NotificationService::class)->notify($tenancyA->tenant, 'deposit_requested', 'A2', 'Second for A.', ['in_app']);
        app(NotificationService::class)->notify($tenancyB->tenant, 'deposit_requested', 'B1', 'Belongs to B.', ['in_app']);

        Livewire::actingAs($userA)
            ->test(TenantNotificationsIndex::class)
            ->call('markAllRead');

        $this->assertEquals(
            0,
            AppNotification::where('notifiable_type', $tenancyA->tenant->getMorphClass())
                ->where('notifiable_id', $tenancyA->tenant->id)
                ->whereNull('read_at')
                ->count(),
            "All of tenant A's own notifications must now be read."
        );

        $this->assertEquals(
            1,
            AppNotification::where('notifiable_type', $tenancyB->tenant->getMorphClass())
                ->where('notifiable_id', $tenancyB->tenant->id)
                ->whereNull('read_at')
                ->count(),
            "Tenant B's notification must remain unread."
        );
    }

    // --- 3. Cross-tenant announcement reply ----------------------------------------------

    /**
     * Strengthens the existing TwoWayMessagingTest::
     * test_a_tenant_cannot_reply_to_another_tenants_message (which only
     * expects the exception and asserts nothing afterward) by explicitly
     * confirming the side effects that matter: no reply row is created, and
     * the other tenant's message/notification are completely untouched.
     * Not a duplicate of that test's intent — it fills the assertion gap
     * the brief specifically calls for ("confirm no reply was created").
     *
     * Reply\'s outer lookup is scoped to the acting tenant's own
     * notifiable_id (see Tenant\Announcements\Index::reply()), so a
     * cross-tenant announcement id simply isn't found — a 404, not a 403.
     * The 403 guard inside reply() (`abort_unless($message->tenant_id ===
     * $tenant->id, 403)`) only exists for a notifiable/message mismatch on
     * the acting tenant's *own* notification — see the next test, which is
     * the only scenario that actually reaches it.
     */
    public function test_a_tenant_cannot_reply_to_another_tenants_announcement(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $tenancyA = $this->createTenancyFor($landlord, 'Announcement Tenant A', '0700333444');
        $tenancyB = $this->createTenancyFor($landlord, 'Announcement Tenant B', '0700333555');
        $userA = app(TenancyProvisioningService::class)->createPortalAccount($tenancyA->tenant, $tenancyA->tenant->name, 'announce-tenant-a@example.test', 'password');

        $messageToB = Message::create([
            'sender_id' => $landlord->id,
            'tenant_id' => $tenancyB->tenant->id,
            'scope' => 'tenant',
            'subject' => 'For B only',
            'body' => 'Addressed to tenant B.',
        ]);

        app(NotificationService::class)->notify(
            $tenancyB->tenant, 'landlord_message', 'For B only', 'Addressed to tenant B.', ['in_app'], $messageToB,
        );

        $announcementForB = AppNotification::where('related_type', Message::class)
            ->where('related_id', $messageToB->id)
            ->firstOrFail();

        // Same raw-ModelNotFoundException convention as markRead() above —
        // reply()'s outer lookup is scoped to the acting tenant's own
        // notifiable_id via a bare findOrFail(), matching the existing
        // TwoWayMessagingTest::test_a_tenant_cannot_reply_to_another_tenants_message.
        try {
            Livewire::actingAs($userA)
                ->test(AnnouncementsIndex::class)
                ->set('replyBody', 'Snooping on another tenant.')
                ->call('reply', $announcementForB->id);
            $this->fail('Expected a ModelNotFoundException for a cross-tenant announcement id.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            // Expected — the 404-equivalent rejection.
        }

        $this->assertEquals(0, $messageToB->replies()->count(), 'No reply must be created against another tenant\'s message.');
        $this->assertNull($announcementForB->fresh()->read_at, "Tenant B's announcement must remain unread/unchanged.");
    }

    /**
     * The one path that actually reaches reply()'s inner 403 guard: the
     * acting tenant genuinely owns the notification (so the outer scoped
     * lookup succeeds), but the message it points to belongs to a
     * different tenant — a data-integrity mismatch the outer lookup alone
     * can't catch. Previously untested; this gives that defence-in-depth
     * check real coverage instead of leaving it to assumption.
     */
    public function test_reply_is_rejected_with_403_when_the_notifications_message_belongs_to_a_different_tenant(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $tenancyA = $this->createTenancyFor($landlord, 'Mismatch Tenant A', '0700444555');
        $tenancyB = $this->createTenancyFor($landlord, 'Mismatch Tenant B', '0700444666');
        $userA = app(TenancyProvisioningService::class)->createPortalAccount($tenancyA->tenant, $tenancyA->tenant->name, 'mismatch-tenant-a@example.test', 'password');

        $messageToB = Message::create([
            'sender_id' => $landlord->id,
            'tenant_id' => $tenancyB->tenant->id,
            'scope' => 'tenant',
            'subject' => 'For B only',
            'body' => 'Addressed to tenant B.',
        ]);

        // A notification that tenant A genuinely owns (notifiable_id = A),
        // but whose related Message belongs to tenant B — the scenario the
        // inner abort_unless() guard exists for.
        $mismatchedAnnouncement = AppNotification::create([
            'notifiable_type' => $tenancyA->tenant->getMorphClass(),
            'notifiable_id' => $tenancyA->tenant->id,
            'channel' => 'in_app',
            'event_type' => 'landlord_message',
            'title' => 'Mismatched',
            'body' => 'Mismatched.',
            'related_type' => Message::class,
            'related_id' => $messageToB->id,
        ]);

        Livewire::actingAs($userA)
            ->test(AnnouncementsIndex::class)
            ->set('replyBody', 'Should never be saved.')
            ->call('reply', $mismatchedAnnouncement->id)
            ->assertStatus(403);

        $this->assertEquals(0, $messageToB->replies()->count(), 'No reply must be created when the message does not belong to the acting tenant.');
    }
}
