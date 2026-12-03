<?php

namespace Tests\Feature;

use App\Livewire\ManagerInvitations\Accept as ManagerInvitationAccept;
use App\Livewire\TenantInvitations\Accept as TenantInvitationAccept;
use App\Livewire\TenantPortalInvites\Accept as TenantPortalInviteAccept;
use App\Models\Block;
use App\Models\Document;
use App\Models\House;
use App\Models\Manager;
use App\Models\Property;
use App\Models\Tenancy;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityBalanceSubmission;
use App\Services\TenancyProvisioningService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Regression tests for the comprehensive security audit's confirmed,
 * remediated findings. See the audit's final report for the full
 * vulnerability register (reference, severity, scenario, root cause) this
 * file proves closed. Grouped by finding, not by module, so each test
 * reads as "the exploit from finding SA-N no longer works."
 */
class SecurityAuditRegressionTest extends TestCase
{
    use RefreshDatabase;

    // ===================== SA-1: DocumentPolicy missing Utilities cases =====================

    public function test_sa1_tenant_can_view_their_own_utility_balance_submission_evidence(): void
    {
        $this->seed(RoleSeeder::class);

        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);
        $property = Property::create(['landlord_id' => $landlord->id, 'name' => 'P1', 'type' => 'apartment', 'address' => 'A', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'B1']);
        $house = House::create([
            'block_id' => $block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'included', 'status' => 'occupied',
        ]);
        $account = UtilityAccount::create([
            'property_id' => $property->id, 'block_id' => $block->id, 'house_id' => $house->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'active',
            'account_or_meter_number' => '00112233445', 'effective_from' => now()->toDateString(),
        ]);
        $tenant = Tenant::create(['name' => 'T', 'phone' => '0700000001', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $tenantUser = User::factory()->create();
        $tenantUser->syncRoles(['tenant']);
        $tenant->update(['user_id' => $tenantUser->id]);

        $submission = UtilityBalanceSubmission::create([
            'utility_account_id' => $account->id, 'tenancy_id' => $tenant->currentTenancy()->id,
            'submitted_by' => $tenantUser->id, 'reported_balance' => 500, 'checked_at' => now()->toDateString(),
        ]);
        $document = Document::create([
            'documentable_type' => $submission->getMorphClass(), 'documentable_id' => $submission->id,
            'category' => 'utility_balance_evidence', 'original_filename' => 'proof.pdf', 'path' => 'documents/proof.pdf',
            'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => $tenantUser->id,
        ]);

        // Before the fix this was unreachable by anyone but admin (default => false).
        $this->assertTrue($tenantUser->can('view', $document));
        $this->assertTrue($landlord->can('view', $document));

        $otherTenantUser = User::factory()->create();
        $otherTenantUser->syncRoles(['tenant']);
        $this->assertFalse($otherTenantUser->can('view', $document));

        $otherLandlord = User::factory()->create();
        $otherLandlord->syncRoles(['landlord']);
        $this->assertFalse($otherLandlord->can('view', $document));
    }

    // ===================== SA-2: Password reset enumeration + no rate limit =====================

    public function test_sa2_password_reset_response_does_not_reveal_whether_the_email_is_registered(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();

        $registered = Volt::test('pages.auth.forgot-password')->set('email', $user->email)->call('sendPasswordResetLink');
        $unregistered = Volt::test('pages.auth.forgot-password')->set('email', 'definitely-not-registered@example.test')->call('sendPasswordResetLink');

        // Before the fix, the unregistered branch set a field error reading
        // "We can't find a user with that email address." — a classic
        // enumeration oracle. Both branches must now behave identically:
        // no error, generic flash status.
        $registered->assertHasNoErrors();
        $unregistered->assertHasNoErrors();
    }

    public function test_sa2_password_reset_requests_are_rate_limited_per_ip(): void
    {
        RateLimiter::clear('password-reset:127.0.0.1');

        for ($i = 0; $i < 5; $i++) {
            Volt::test('pages.auth.forgot-password')
                ->set('email', "attempt{$i}@example.test")
                ->call('sendPasswordResetLink')
                ->assertHasNoErrors();
        }

        Volt::test('pages.auth.forgot-password')
            ->set('email', 'one-more@example.test')
            ->call('sendPasswordResetLink')
            ->assertHasErrors(['email']);
    }

    // ===================== SA-3: Registration spam — no rate limit =====================

    public function test_sa3_registration_is_rate_limited_per_ip(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(\Database\Seeders\LegalDocumentSeeder::class);
        RateLimiter::clear('register:127.0.0.1');

        $base = [
            'phone' => '0700000', 'country_code' => 'KE', 'national_id' => '12345678',
            'property_location' => 'Nairobi', 'intended_unit_count' => '1',
            'password' => 'password1234', 'password_confirmation' => 'password1234',
            'termsAccepted' => true,
        ];

        for ($i = 0; $i < 5; $i++) {
            Volt::test('pages.auth.register')
                ->set('name', "Spammer {$i}")
                ->set('email', "spam{$i}@example.test")
                ->set($base)
                ->set('phone', '070000000'.$i)
                ->call('register');
        }

        $this->assertSame(5, User::where('email', 'like', 'spam%@example.test')->count());

        Volt::test('pages.auth.register')
            ->set('name', 'One More')
            ->set('email', 'onemore@example.test')
            ->set($base)
            ->set('phone', '0700000099')
            ->call('register')
            ->assertHasErrors(['email']);

        $this->assertSame(0, User::where('email', 'onemore@example.test')->count());
    }

    // ===================== SA-4/5/6: Invitation/portal-acceptance race conditions =====================

    public function test_sa4_double_submitting_a_tenant_invitation_creates_only_one_tenancy(): void
    {
        $this->seed(RoleSeeder::class);

        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);
        $property = Property::create(['landlord_id' => $landlord->id, 'name' => 'P', 'type' => 'apartment', 'address' => 'A', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'B']);
        $house = House::create([
            'block_id' => $block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'included', 'status' => 'vacant',
        ]);

        $invitation = TenantInvitation::create([
            'house_id' => $house->id, 'invited_by' => $landlord->id,
            'token' => TenantInvitation::generateToken(), 'tenant_phone' => '0700000001',
            'move_in_date' => now()->toDateString(), 'monthly_rent' => 10000, 'deposit_required' => 10000,
            'rent_due_day' => 1, 'status' => 'pending', 'expires_at' => now()->addDays(7),
        ]);

        $formFields = [
            'name' => 'New Tenant', 'phone' => '0700000002', 'email' => 'newtenant@example.test',
            'password' => 'password1234', 'password_confirmation' => 'password1234',
        ];

        // First submission succeeds and completes the invitation.
        $first = Volt::test(TenantInvitationAccept::class, ['token' => $invitation->token])->set($formFields)->call('register');
        $first->assertHasNoErrors();
        $this->assertSame(1, Tenancy::where('house_id', $house->id)->count());

        // A second submission of the SAME invitation (e.g. a double-click,
        // or a race) must not create a second tenancy — the invitation is
        // already 'completed' by the time this one runs.
        $second = Volt::test(TenantInvitationAccept::class, ['token' => $invitation->token])
            ->set(['name' => 'New Tenant', 'phone' => '0700000003', 'email' => 'second@example.test', 'password' => 'password1234', 'password_confirmation' => 'password1234'])
            ->call('register');

        $this->assertSame(1, Tenancy::where('house_id', $house->id)->count());
        $second->assertHasErrors(['name']);
    }

    public function test_sa5_double_submitting_a_manager_invitation_creates_only_one_user(): void
    {
        $this->seed([RoleSeeder::class, \Database\Seeders\PermissionSeeder::class]);

        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);

        $manager = Manager::create([
            'landlord_id' => $landlord->id, 'name' => 'Manager One', 'phone' => '0700000001',
            'email' => 'manager@example.test', 'all_properties' => true, 'permissions' => ['utilities.view'],
            'status' => 'invited', 'token' => Manager::generateToken(), 'expires_at' => now()->addDays(7),
            'invited_at' => now(),
        ]);

        Volt::test(ManagerInvitationAccept::class, ['token' => $manager->token])
            ->set('password', 'password1234')->set('password_confirmation', 'password1234')
            ->call('register')
            ->assertHasNoErrors();

        $this->assertSame(1, User::where('email', 'manager@example.test')->count());

        $second = Volt::test(ManagerInvitationAccept::class, ['token' => $manager->token])
            ->set('password', 'password1234')->set('password_confirmation', 'password1234')
            ->call('register');

        $this->assertSame(1, User::where('email', 'manager@example.test')->count());
        $second->assertHasErrors(['password']);
    }

    public function test_sa6_double_submitting_a_tenant_portal_invite_creates_only_one_linked_account(): void
    {
        $this->seed(RoleSeeder::class);

        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);
        $property = Property::create(['landlord_id' => $landlord->id, 'name' => 'P', 'type' => 'apartment', 'address' => 'A', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'B']);
        $house = House::create([
            'block_id' => $block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'included', 'status' => 'occupied',
        ]);
        $tenant = Tenant::create([
            'name' => 'Imported Tenant', 'phone' => '0700000001',
            'portal_invite_token' => 'tok_'.\Illuminate\Support\Str::random(32), 'payment_due_day' => 1,
        ]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);

        $token = $tenant->portal_invite_token;

        // Both components mount (and so both resolve the Tenant by token)
        // before either submits — this is what two genuinely concurrent
        // requests would look like, since the token is only cleared on a
        // successful register(), not at mount time. A purely sequential
        // "register, then mount again" wouldn't reach register() a second
        // time at all (mount() itself would 404 once the token is gone),
        // so it wouldn't actually exercise the race this fix closes.
        $componentA = Volt::test(TenantPortalInviteAccept::class, ['token' => $token]);
        $componentB = Volt::test(TenantPortalInviteAccept::class, ['token' => $token]);

        $componentA->set('email', 'portal@example.test')->set('password', 'password1234')->set('password_confirmation', 'password1234')
            ->call('register')
            ->assertHasNoErrors();

        $firstUserId = $tenant->fresh()->user_id;
        $this->assertNotNull($firstUserId);

        $second = $componentB->set('email', 'portal2@example.test')->set('password', 'password1234')->set('password_confirmation', 'password1234')
            ->call('register');

        $second->assertHasErrors(['password']);
        // The first linked account must not have been orphaned by a second write.
        $this->assertSame($firstUserId, $tenant->fresh()->user_id);
        $this->assertSame(0, User::where('email', 'portal2@example.test')->count());
    }

    // ===================== SA-10: no way to invalidate a compromised session =====================

    public function test_sa10_logout_other_browser_sessions_requires_the_correct_current_password(): void
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create(['password' => Hash::make('password1234')]);
        $user->assignRole('landlord');

        $this->actingAs($user)->get('/profile')->assertOk();

        Volt::test('profile.update-password-form')
            ->set('sessions_password', 'the-wrong-password')
            ->call('logoutOtherBrowserSessions')
            ->assertHasErrors(['sessions_password']);

        // A failed attempt must not rehash (and so must not invalidate) anything.
        $this->assertTrue(Hash::check('password1234', $user->fresh()->password));
        $this->actingAs($user)->get('/profile')->assertOk();
    }

    public function test_sa10_logout_other_browser_sessions_invalidates_a_session_that_has_not_refreshed_its_stored_hash(): void
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create(['password' => Hash::make('password1234')]);
        $user->assignRole('landlord');

        $this->actingAs($user);

        // Primes this session's password_hash_web via AuthenticateSession —
        // standing in for an already-open second browser tab/device that
        // isn't about to make the request which triggers the rehash below.
        $this->get('/profile')->assertOk();

        Volt::test('profile.update-password-form')
            ->set('sessions_password', 'password1234')
            ->call('logoutOtherBrowserSessions')
            ->assertHasNoErrors()
            ->assertDispatched('other-browser-sessions-logged-out');

        // Same password, but logoutOtherDevices() forced a new hash value —
        // any session whose stored hash wasn't refreshed by that same
        // request (every other open session) must be logged out on its
        // very next request.
        $this->get('/profile')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    // ===================== SA-11: no security-response-headers set anywhere =====================

    public function test_sa11_security_headers_are_present_on_every_response(): void
    {
        $this->get('/login')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }
}
