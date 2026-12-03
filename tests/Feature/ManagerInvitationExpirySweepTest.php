<?php

namespace Tests\Feature;

use App\Models\Manager;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stage 5 (capacity enforcement, subscription rewrite Revision 2 §5/§10): an
 * invited Manager row reserves a team seat for as long as it exists — see
 * LandlordCapacityService::usage()'s whereIn(['invited','active']) bucket.
 * Without a sweep that releases an expired invitation, a landlord who
 * invites managers who never accept permanently loses those seats.
 */
class ManagerInvitationExpirySweepTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_invitations_are_deleted_and_release_their_seat(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();

        $expired = Manager::create([
            'landlord_id' => $landlord->id,
            'name' => 'Expired Invite',
            'phone' => '0700000777',
            'email' => 'expired-invite@test.test',
            'all_properties' => true,
            'status' => 'invited',
            'token' => Manager::generateToken(),
            'expires_at' => now()->subDay(),
            'invited_at' => now()->subDays(8),
        ]);

        $notYetExpired = Manager::create([
            'landlord_id' => $landlord->id,
            'name' => 'Still Pending Invite',
            'phone' => '0700000778',
            'email' => 'still-pending-invite@test.test',
            'all_properties' => true,
            'status' => 'invited',
            'token' => Manager::generateToken(),
            'expires_at' => now()->addDays(3),
            'invited_at' => now()->subDays(4),
        ]);

        $this->artisan('managers:expire-invitations')->assertSuccessful();

        $this->assertDatabaseMissing('managers', ['id' => $expired->id]);
        $this->assertDatabaseHas('managers', ['id' => $notYetExpired->id, 'status' => 'invited']);
    }

    public function test_an_already_accepted_invitation_past_its_original_expiry_is_left_alone(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $user = User::create([
            'name' => 'Accepted Manager',
            'email' => 'accepted-manager@test.test',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $accepted = Manager::create([
            'landlord_id' => $landlord->id,
            'user_id' => $user->id,
            'name' => 'Accepted Manager',
            'phone' => '0700000779',
            'email' => 'accepted-manager@test.test',
            'all_properties' => true,
            'status' => 'active',
            'token' => Manager::generateToken(),
            'expires_at' => now()->subDay(),
            'invited_at' => now()->subDays(10),
            'activated_at' => now()->subDays(9),
        ]);

        $this->artisan('managers:expire-invitations')->assertSuccessful();

        $this->assertDatabaseHas('managers', ['id' => $accepted->id, 'status' => 'active']);
    }
}
