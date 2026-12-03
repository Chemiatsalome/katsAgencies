<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\MpesaTransaction;
use App\Models\Tenancy;
use App\Models\User;
use App\Services\TenancyProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression coverage for a bug where AppNotification::actionUrl() decided
 * the destination route from who the notification was originally addressed
 * to ($this->notifiable), not from who's actually looking at it right now.
 * Those two routinely differ: a landlord/manager's bell deliberately also
 * shows notifications addressed to their own tenants (see
 * AppNotification::scopeForLandlordContext()), and the admin's bell/history
 * is a completely unscoped, platform-wide activity feed (see
 * Admin\NotificationBell / Admin\Notifications\Index). A tenant-only
 * notification like 'payment_confirmed' therefore surfaced in both the
 * landlord's and the admin's own feed, and clicking its "View" link sent
 * them to a /tenant/* route neither role can reach — a 403. Reproduced live
 * by the user: paying rent as a tenant, then clicking the resulting
 * notification from both the landlord and the admin account.
 *
 * Follow-up (privacy revision): the same live report also flagged that the
 * tenant's personal, second-person-addressed payment confirmation ("Dear
 * {name}... your payment...", with their own /tenant/payments link) showing
 * up verbatim in the landlord's AND admin's feed at all was the deeper
 * problem — not just the broken link. 'payment_confirmed' and its
 * siblings are now excluded from the tenant sweep entirely (see
 * AppNotification::TENANT_SWEEP_EXCLUDED_EVENT_TYPES); this test now also
 * covers an event type that's still legitimately meant to surface there
 * (a rent reminder), so the viewer-scoped actionUrl() protection stays
 * covered for the cases that remain.
 */
class NotificationActionUrlViewerScopingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_tenant_addressed_payment_notification_has_no_link_for_a_landlord_viewing_it_in_their_own_bell(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $tenancy = Tenancy::active()
            ->whereHas('house.block.property', fn ($q) => $q->where('landlord_id', $landlord->id))
            ->firstOrFail();

        $tenantUser = app(TenancyProvisioningService::class)->createPortalAccount(
            $tenancy->tenant, $tenancy->tenant->name, 'payment-scope-tenant@example.test', 'password'
        );

        $notification = AppNotification::create([
            'notifiable_type' => $tenancy->tenant->getMorphClass(),
            'notifiable_id' => $tenancy->tenant->id,
            'channel' => 'in_app',
            'event_type' => 'payment_confirmed',
            'title' => 'Payment Received',
            'body' => 'Your M-Pesa payment of KSh 10.00 (UJQQ2AM0G2) has been received.',
            'status' => 'sent',
        ]);

        // Privacy revision: a tenant's personal payment confirmation must
        // not surface in the landlord's own feed at all any more — not even
        // with a degraded/no link. See TENANT_SWEEP_EXCLUDED_EVENT_TYPES.
        $this->assertFalse(
            AppNotification::forLandlordContext($landlord)->whereKey($notification->id)->exists(),
            'A tenant\'s personal payment confirmation must never surface in their landlord\'s notification feed.'
        );

        // The tenant it actually belongs to must still get a working link.
        $this->assertSame(route('tenant.payments'), $notification->actionUrl($tenantUser));

        // Defence in depth: even if this row were ever reached some other
        // way (a direct link, a future scope change), actionUrl() must
        // still never hand the wrong viewer a /tenant/* route.
        $this->assertNull($notification->actionUrl($landlord));

        $admin = User::role('admin')->firstOrFail();
        $this->assertNull($notification->actionUrl($admin));
    }

    /**
     * Unlike 'payment_confirmed', a rent reminder is still deliberately
     * meant to surface in the landlord's own feed (see
     * scopeForLandlordContext()'s docblock) — this keeps the original
     * viewer-scoped actionUrl() regression covered for the event types that
     * remain in the tenant sweep, now that 'payment_confirmed' itself no
     * longer exercises it.
     */
    public function test_a_tenant_addressed_rent_reminder_still_surfaces_for_the_landlord_but_with_no_link(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $tenancy = Tenancy::active()
            ->whereHas('house.block.property', fn ($q) => $q->where('landlord_id', $landlord->id))
            ->firstOrFail();

        $tenantUser = app(TenancyProvisioningService::class)->createPortalAccount(
            $tenancy->tenant, $tenancy->tenant->name, 'reminder-scope-tenant@example.test', 'password'
        );

        $notification = AppNotification::create([
            'notifiable_type' => $tenancy->tenant->getMorphClass(),
            'notifiable_id' => $tenancy->tenant->id,
            'channel' => 'in_app',
            'event_type' => 'rent_reminder',
            'title' => 'Rent Due Soon',
            'body' => 'Your rent is due soon.',
            'status' => 'sent',
        ]);

        $this->assertTrue(
            AppNotification::forLandlordContext($landlord)->whereKey($notification->id)->exists(),
            'A rent reminder addressed to the landlord\'s own tenant should still surface in their notification feed.'
        );

        $this->assertSame(route('tenant.rent'), $notification->actionUrl($tenantUser));
        $this->assertNull($notification->actionUrl($landlord));

        $admin = User::role('admin')->firstOrFail();
        $this->assertNull($notification->actionUrl($admin));
    }

    /**
     * Regression for a live bug report: a tenant's "ask us to look into
     * this" cancellation request notified the landlord, but
     * 'mpesa_cancellation_requested' had no case in actionUrl() at all —
     * the notification rendered with no link for anyone. related is the
     * MpesaTransaction itself (not a Tenancy, unlike mpesa_callback_discrepancy),
     * so this needs its own case deriving the tenancy via $this->related.
     *
     * Follow-up (landlord investigation workflow): a second live report
     * showed the landlord's "View" link landing on the general tenancy
     * overview with no indication of what to do — this now points at the
     * dedicated per-transaction investigation page instead.
     */
    public function test_a_cancellation_requested_notification_links_the_landlord_to_the_investigation_page_and_the_admin_to_the_payments_page(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $tenancy = Tenancy::active()
            ->whereHas('house.block.property', fn ($q) => $q->where('landlord_id', $landlord->id))
            ->firstOrFail();

        $transaction = MpesaTransaction::create([
            'tenancy_id' => $tenancy->id,
            'initiated_by' => User::factory()->create()->id,
            'phone' => '254712345678',
            'amount' => 5000,
            'purpose' => 'deposit',
            'checkout_request_id' => 'checkout-notif-link-1',
            'status' => 'pending',
            'cancellation_requested_at' => now(),
        ]);

        $notification = AppNotification::create([
            'notifiable_type' => $landlord->getMorphClass(),
            'notifiable_id' => $landlord->id,
            'channel' => 'in_app',
            'event_type' => 'mpesa_cancellation_requested',
            'title' => 'A Tenant Requested Help With a Stuck M-Pesa Payment',
            'body' => 'A tenant asked us to look into an M-Pesa payment that never completed.',
            'status' => 'sent',
            'related_type' => $transaction->getMorphClass(),
            'related_id' => $transaction->id,
        ]);

        $this->assertSame(route('manage.mpesa-investigations.show', $transaction->id), $notification->actionUrl($landlord));

        $admin = User::role('admin')->firstOrFail();
        $this->assertSame(route('admin.payments.index'), $notification->actionUrl($admin));

        $tenantUser = app(TenancyProvisioningService::class)->createPortalAccount(
            $tenancy->tenant, $tenancy->tenant->name, 'cancel-link-tenant@example.test', 'password'
        );
        $this->assertNull($notification->actionUrl($tenantUser));
    }
}
