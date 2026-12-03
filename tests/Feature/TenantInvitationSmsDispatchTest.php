<?php

namespace Tests\Feature;

use App\Livewire\TenantInvitations\Create as InvitationCreate;
use App\Livewire\TenantInvitations\Index as InvitationIndex;
use App\Livewire\Tenancies\Show as TenancyShow;
use App\Models\AppNotification;
use App\Models\Block;
use App\Models\House;
use App\Models\Property;
use App\Models\SmsWalletEntry;
use App\Models\Tenancy;
use App\Models\TenantInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Communication corrections, section 7 — SMS as the primary tenant
 * invitation channel, actually dispatched (not just an sms: deep link
 * opening the landlord's own phone) and actually charged against the SMS
 * wallet via the existing infra.
 */
class TenantInvitationSmsDispatchTest extends TestCase
{
    use RefreshDatabase;

    private function makeHouse(User $landlord): House
    {
        $property = Property::create(['landlord_id' => $landlord->id, 'name' => 'Monthes', 'type' => 'apartment', 'address' => 'A', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'A']);

        return House::create([
            'block_id' => $block->id, 'house_number' => '3', 'type' => 'studio',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'included', 'status' => 'vacant',
        ]);
    }

    public function test_a_first_time_invitation_can_be_sent_via_sms_when_the_wallet_has_balance(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $house = $this->makeHouse($landlord);

        SmsWalletEntry::create(['landlord_id' => $landlord->id, 'type' => 'credit', 'amount' => 100]);

        $component = Livewire::actingAs($landlord)->test(InvitationCreate::class)
            ->set('property_id', $house->block->property_id)
            ->set('block_id', $house->block_id)
            ->set('house_id', $house->id)
            ->set('monthly_rent', '10000')
            ->set('deposit_required', '10000')
            ->set('tenant_phone', '0712345678')
            ->set('move_in_date', now()->toDateString())
            ->call('generate')
            ->assertHasNoErrors();

        $invitation = TenantInvitation::where('house_id', $house->id)->firstOrFail();

        $component->call('sendViaSms')->assertHasNoErrors()->assertSet('dispatchResult', 'sent');

        $this->assertTrue(
            AppNotification::where('notifiable_type', $invitation->getMorphClass())
                ->where('notifiable_id', $invitation->id)
                ->where('channel', 'sms')
                ->exists()
        );
    }

    public function test_an_invitation_cannot_be_sent_via_sms_with_an_empty_wallet_and_shows_a_top_up_path(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $house = $this->makeHouse($landlord);

        $component = Livewire::actingAs($landlord)->test(InvitationCreate::class)
            ->set('property_id', $house->block->property_id)
            ->set('block_id', $house->block_id)
            ->set('house_id', $house->id)
            ->set('monthly_rent', '10000')
            ->set('deposit_required', '10000')
            ->set('tenant_phone', '0712345678')
            ->set('move_in_date', now()->toDateString())
            ->call('generate')
            ->assertHasNoErrors();

        $component->call('sendViaSms');

        $this->assertStringContainsString('Insufficient', $component->get('dispatchResult'));
    }

    public function test_resending_a_regenerated_invitation_via_sms_uses_the_expired_replacement_template_when_appropriate(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $house = $this->makeHouse($landlord);
        SmsWalletEntry::create(['landlord_id' => $landlord->id, 'type' => 'credit', 'amount' => 100]);

        $invitation = TenantInvitation::create([
            'house_id' => $house->id, 'invited_by' => $landlord->id, 'token' => TenantInvitation::generateToken(),
            'tenant_phone' => '0712345678', 'monthly_rent' => 10000, 'deposit_required' => 10000,
            'rent_due_day' => 5, 'move_in_date' => now(), 'status' => 'expired', 'expires_at' => now()->subDay(),
        ]);

        Livewire::actingAs($landlord)->test(InvitationIndex::class)
            ->call('regenerate', $invitation->id)
            ->call('sendViaSms', $invitation->id)
            ->assertHasNoErrors()
            ->assertSet('dispatchResult', 'sent');

        $notification = AppNotification::where('notifiable_type', $invitation->getMorphClass())
            ->where('notifiable_id', $invitation->id)
            ->first();

        $this->assertEquals('tenant_invitation_replacement_sms', $notification->event_type);
        $this->assertStringContainsString('has expired', $notification->body);
    }

    public function test_an_existing_tenants_portal_invite_can_be_sent_via_sms_without_claiming_a_fake_expiry(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $tenancy = Tenancy::active()->whereHas('house.block.property', fn ($q) => $q->where('landlord_id', $landlord->id))->firstOrFail();
        $tenancy->tenant->update(['phone' => '0712345678', 'user_id' => null, 'portal_invite_token' => null]);
        SmsWalletEntry::create(['landlord_id' => $landlord->id, 'type' => 'credit', 'amount' => 100]);

        Livewire::actingAs($landlord)->test(TenancyShow::class, ['tenancy' => $tenancy])
            ->call('sendPortalInvite')
            ->call('sendPortalInviteViaSms')
            ->assertHasNoErrors()
            ->assertSet('dispatchResult', 'sent');

        $notification = AppNotification::where('notifiable_type', $tenancy->tenant->getMorphClass())
            ->where('notifiable_id', $tenancy->tenant->id)
            ->where('event_type', 'tenant_portal_invite_sms')
            ->first();

        $this->assertNotNull($notification);
        $this->assertStringNotContainsString('expires on', $notification->body);
    }
}
