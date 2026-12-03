<?php

namespace Tests\Feature;

use App\Livewire\TenantInvitations\Accept as InvitationAccept;
use App\Livewire\TenantPortalInvites\Accept as PortalInviteAccept;
use App\Models\AppNotification;
use App\Models\Block;
use App\Models\House;
use App\Models\Property;
use App\Models\Tenancy;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Communication corrections, section 8 — template E ("Account Activated") was never actually sent before this task; the tenant only ever found out they were in via the landlord's own separate notification. */
class TenantAccountActivatedNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_brand_new_tenant_gets_a_welcome_activation_notification(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $property = Property::create(['landlord_id' => $landlord->id, 'name' => 'Monthes', 'type' => 'apartment', 'address' => 'A', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'A']);
        $house = House::create([
            'block_id' => $block->id, 'house_number' => '5', 'type' => 'studio',
            'monthly_rent' => 8000, 'deposit_amount' => 8000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'included', 'status' => 'vacant',
        ]);
        $invitation = TenantInvitation::create([
            'house_id' => $house->id, 'invited_by' => $landlord->id, 'token' => TenantInvitation::generateToken(),
            'tenant_phone' => '0712345699', 'monthly_rent' => 8000, 'deposit_required' => 8000,
            'rent_due_day' => 5, 'move_in_date' => now(), 'status' => 'pending', 'expires_at' => now()->addDays(7),
        ]);

        Livewire::test(InvitationAccept::class, ['token' => $invitation->token])
            ->set('name', 'New Tenant')
            ->set('phone', '0712345699')
            ->set('email', 'newtenant@example.test')
            ->set('password', 'Password123!')
            ->set('password_confirmation', 'Password123!')
            ->call('register')
            ->assertHasNoErrors();

        $tenant = Tenant::where('email', 'newtenant@example.test')->firstOrFail();

        $this->assertTrue(
            AppNotification::where('notifiable_type', $tenant->getMorphClass())
                ->where('notifiable_id', $tenant->id)
                ->where('event_type', 'tenant_account_activated')
                ->exists()
        );
    }

    public function test_an_existing_tenant_activating_their_portal_account_gets_a_welcome_notification(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $tenancy = Tenancy::active()->whereHas('house.block.property', fn ($q) => $q->where('landlord_id', $landlord->id))->firstOrFail();
        $tenant = $tenancy->tenant;
        $tenant->update(['user_id' => null, 'portal_invite_token' => \Illuminate\Support\Str::random(48), 'email' => 'portaltenant@example.test']);

        Livewire::test(PortalInviteAccept::class, ['token' => $tenant->portal_invite_token])
            ->set('email', 'portaltenant@example.test')
            ->set('password', 'Password123!')
            ->set('password_confirmation', 'Password123!')
            ->call('register')
            ->assertHasNoErrors();

        $this->assertTrue(
            AppNotification::where('notifiable_type', $tenant->getMorphClass())
                ->where('notifiable_id', $tenant->id)
                ->where('event_type', 'tenant_account_activated')
                ->exists()
        );
    }
}
