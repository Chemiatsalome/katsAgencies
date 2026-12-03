<?php

namespace Tests\Feature;

use App\Livewire\Messages\Index as LandlordMessages;
use App\Livewire\Tenant\Announcements\Index as TenantAnnouncements;
use App\Livewire\Tenant\Profile;
use App\Models\AppNotification;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TenantCommunicationAndProfileTest extends TestCase
{
    use RefreshDatabase;

    private function makeTenantUser(): User
    {
        $tenancy = Tenancy::active()->firstOrFail();
        $tenant = $tenancy->tenant;

        $user = User::factory()->create();
        $user->syncRoles(['tenant']);
        $tenant->update(['user_id' => $user->id]);

        return $user;
    }

    public function test_seeding_creates_a_working_demo_tenant_login(): void
    {
        $this->seed();

        $user = User::where('email', 'tenant@katsagencies.test')->first();
        $this->assertNotNull($user, 'Seeding should create a demo tenant login.');
        $this->assertTrue($user->hasRole('tenant'));
        $this->assertNotNull($user->tenant, 'The demo user should be linked to a real seeded Tenant record.');

        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('password', $user->password));

        $response = $this->actingAs($user)->get(route('tenant.dashboard'));
        $response->assertOk();
    }

    public function test_landlord_message_appears_in_tenant_announcements_but_not_notifications_double_counted_elsewhere(): void
    {
        $this->seed();

        $user = $this->makeTenantUser();
        $tenant = $user->tenant;
        $landlord = $tenant->tenancies()->active()->with('house.block.property')->first()->house->block->property->landlord;

        Livewire::actingAs($landlord)
            ->test(LandlordMessages::class)
            ->set('scope', 'tenant')
            ->set('tenant_id', $tenant->id)
            ->set('subject', 'Water Maintenance')
            ->set('body', 'Water maintenance will take place on Saturday from 9am to 1pm.')
            ->set('channels', ['in_app'])
            ->call('send')
            ->assertHasNoErrors();

        Livewire::actingAs($user)
            ->test(TenantAnnouncements::class)
            ->assertSee('Water Maintenance')
            ->assertSee('Saturday');
    }

    public function test_viewing_announcements_marks_them_read(): void
    {
        $this->seed();

        $user = $this->makeTenantUser();
        $tenant = $user->tenant;
        $landlord = $tenant->tenancies()->active()->with('house.block.property')->first()->house->block->property->landlord;

        Livewire::actingAs($landlord)
            ->test(LandlordMessages::class)
            ->set('scope', 'tenant')
            ->set('tenant_id', $tenant->id)
            ->set('subject', 'Read Tracking Test')
            ->set('body', 'Body text')
            ->set('channels', ['in_app'])
            ->call('send');

        $notification = AppNotification::where('event_type', 'landlord_message')
            ->where('notifiable_id', $tenant->id)
            ->firstOrFail();
        $this->assertNull($notification->read_at);

        Livewire::actingAs($user)->test(TenantAnnouncements::class);

        $this->assertNotNull($notification->fresh()->read_at, 'Simply viewing the announcements page should mark it read — there is no per-item control here.');
    }

    public function test_tenant_can_update_their_own_contact_details_and_landlord_is_notified(): void
    {
        $this->seed();

        $user = $this->makeTenantUser();
        $tenant = $user->tenant;
        $landlord = $tenant->tenancies()->active()->with('house.block.property')->first()->house->block->property->landlord;

        Livewire::actingAs($user)
            ->test(Profile::class)
            ->set('phone', '0799887766')
            ->set('emergency_contact_name', 'Jane Doe')
            ->set('emergency_contact_phone', '0700112233')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals('0799887766', $tenant->fresh()->phone);

        $this->assertTrue(
            AppNotification::where('notifiable_type', $landlord->getMorphClass())
                ->where('notifiable_id', $landlord->id)
                ->where('event_type', 'tenant_profile_updated')
                ->exists()
        );
    }

    public function test_tenant_cannot_edit_landlord_controlled_tenancy_fields_through_profile(): void
    {
        $this->seed();

        $user = $this->makeTenantUser();
        $tenancy = $user->tenant->tenancies()->active()->firstOrFail();
        $originalRent = (string) $tenancy->monthly_rent;

        // Profile only exposes contact fields — there is no way to submit a rent change through it.
        Livewire::actingAs($user)
            ->test(Profile::class)
            ->set('phone', '0711223344')
            ->call('save');

        $this->assertEquals($originalRent, (string) $tenancy->fresh()->monthly_rent);
    }

    // --- Phase 9: phone validation, notification dedup, activity log --------------------

    public function test_an_invalid_phone_number_is_rejected_on_the_tenant_profile_page(): void
    {
        $this->seed();
        $user = $this->makeTenantUser();
        $originalPhone = $user->tenant->phone;

        Livewire::actingAs($user)
            ->test(Profile::class)
            ->set('phone', 'not-a-phone-number')
            ->call('save')
            ->assertHasErrors('phone');

        $this->assertEquals($originalPhone, $user->tenant->fresh()->phone, 'An invalid phone must never be persisted.');
    }

    /** A genuinely valid Kenyan mobile number, in the common 07xx local format, must still be accepted. */
    public function test_a_valid_kenyan_phone_number_is_accepted_on_the_tenant_profile_page(): void
    {
        $this->seed();
        $user = $this->makeTenantUser();

        Livewire::actingAs($user)
            ->test(Profile::class)
            ->set('phone', '0712345678')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals('0712345678', $user->tenant->fresh()->phone);
    }

    public function test_saving_unchanged_contact_details_does_not_notify_the_landlord_again(): void
    {
        $this->seed();
        $user = $this->makeTenantUser();
        $tenant = $user->tenant;
        $landlord = $tenant->tenancies()->active()->with('house.block.property')->first()->house->block->property->landlord;

        // First save genuinely changes something — one notification.
        Livewire::actingAs($user)
            ->test(Profile::class)
            ->set('phone', '0799887766')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals(1, AppNotification::where('notifiable_type', $landlord->getMorphClass())
            ->where('notifiable_id', $landlord->id)->where('event_type', 'tenant_profile_updated')->count());

        // Resubmitting the exact same values must not notify a second time.
        Livewire::actingAs($user)
            ->test(Profile::class)
            ->set('phone', '0799887766')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals(1, AppNotification::where('notifiable_type', $landlord->getMorphClass())
            ->where('notifiable_id', $landlord->id)->where('event_type', 'tenant_profile_updated')->count(),
            'Saving unchanged contact details must not trigger a second landlord notification.');
    }

    public function test_emergency_contact_changes_are_recorded_in_the_activity_log(): void
    {
        $this->seed();
        $user = $this->makeTenantUser();
        $tenant = $user->tenant;

        Livewire::actingAs($user)
            ->test(Profile::class)
            ->set('phone', $tenant->phone)
            ->set('emergency_contact_name', 'Jane Doe')
            ->set('emergency_contact_phone', '0700112233')
            ->call('save')
            ->assertHasNoErrors();

        $activity = \Spatie\Activitylog\Models\Activity::where('subject_type', \App\Models\Tenant::class)
            ->where('subject_id', $tenant->id)->orderByDesc('id')->first();

        $this->assertNotNull($activity);
        $this->assertEquals('Jane Doe', $activity->changes['attributes']['emergency_contact_name'] ?? null);
        $this->assertEquals('0700112233', $activity->changes['attributes']['emergency_contact_phone'] ?? null);
    }

    /** The two profile surfaces must each explain which identity they govern — login vs landlord-facing contact. */
    public function test_tenant_profile_page_distinguishes_contact_details_from_login_identity(): void
    {
        $this->seed();
        $user = $this->makeTenantUser();

        Livewire::actingAs($user)
            ->test(Profile::class)
            ->assertSee('Change your login email or password')
            ->assertSee('separate from');

        $this->get('/profile')
            ->assertOk()
            ->assertSee('This is your login email and phone');
    }

    /**
     * F1: the generic account-deletion form this warning used to accompany
     * has been removed from the shared /profile page for every role,
     * closing a destructive, business-rule-free self-delete path — so
     * there is no deletion action left for this warning to precede.
     */
    public function test_tenant_no_longer_sees_an_account_deletion_warning_or_form_on_the_shared_profile_page(): void
    {
        $this->seed();
        $user = $this->makeTenantUser();

        $this->actingAs($user)->get('/profile')
            ->assertOk()
            ->assertDontSee('only removes your portal login')
            ->assertDontSeeVolt('profile.delete-user-form');
    }

    /** Phase 10: the one email field on this form sets both login (users.email) and contact (tenants.email) identity — that must be explained, not left implicit. */
    public function test_tenant_portal_invite_acceptance_explains_the_shared_email_field(): void
    {
        $tenant = \App\Models\Tenant::create([
            'name' => 'Invited Tenant', 'phone' => '0700444555', 'payment_due_day' => 1,
            'portal_invite_token' => 'test-invite-token',
        ]);

        $this->get(route('tenant-portal-invite.accept', $tenant->portal_invite_token))
            ->assertOk()
            ->assertSee('Used to sign in and, for now, as your landlord');
    }
}
