<?php

namespace Tests\Feature;

use App\Livewire\ManagerInvitations\Accept;
use App\Livewire\Managers\Form;
use App\Livewire\Managers\Index as ManagersIndex;
use App\Models\LandlordSubscription;
use App\Models\Manager;
use App\Models\PlanTier;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ManagerInvitationLifecycleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * UX correction shared with Properties\Wizard (see its own test's
     * docblock for the full reasoning): a wire:key on the step content that
     * changes with $step is what makes the global scroll-to-top-of-step
     * observer (resources/js/app.js) fire on every Next/Back.
     */
    public function test_each_step_renders_a_distinct_scroll_marker_key_so_the_global_observer_fires_on_every_transition(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Form::class)
            ->set('name', 'Scroll Marker Manager')
            ->set('phone', '0700000002')
            ->set('email', 'scroll-marker-manager@test.test');

        $component->assertSeeHtml('wire:key="manager-wizard-step-1"');

        $component->call('goToStep2');
        $component->assertSeeHtml('wire:key="manager-wizard-step-2"');
        $component->assertDontSeeHtml('wire:key="manager-wizard-step-1"');

        $component->call('backToStep1');
        $component->assertSeeHtml('wire:key="manager-wizard-step-1"');
        $component->assertDontSeeHtml('wire:key="manager-wizard-step-2"');
    }

    public function test_full_manager_invitation_lifecycle(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)
            ->test(Form::class)
            ->set('name', 'Jane Manager')
            ->set('phone', '0700000001')
            ->set('email', 'jane-manager@test.test')
            ->call('goToStep2')
            ->assertSet('step', 2)
            ->set('all_properties', true)
            ->set('permissions', ['tenants.view', 'maintenance.view', 'maintenance.resolve'])
            ->call('save')
            ->assertSet('step', 3);

        $manager = Manager::where('email', 'jane-manager@test.test')->firstOrFail();
        $this->assertSame('invited', $manager->status);
        $this->assertTrue($manager->all_properties);
        $this->assertEqualsCanonicalizing(['tenants.view', 'maintenance.view', 'maintenance.resolve'], $manager->permissions);

        Livewire::test(Accept::class, ['token' => $manager->token])
            ->set('password', 'password123')
            ->set('password_confirmation', 'password123')
            ->call('register')
            ->assertRedirect(route('manager.dashboard'));

        $manager->refresh();
        $this->assertSame('active', $manager->status);
        $this->assertNotNull($manager->user_id);

        $managerUser = User::findOrFail($manager->user_id);
        $this->assertTrue($managerUser->hasRole('manager'));
        $this->assertTrue($managerUser->can('tenants.view'));
        $this->assertTrue($managerUser->can('maintenance.resolve'));
        $this->assertFalse($managerUser->can('finance.overview'));

        $this->actingAs($managerUser)
            ->get(route('manager.dashboard'))
            ->assertOk();
    }

    public function test_editing_an_active_managers_permissions_takes_effect_immediately(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $property = $landlord->properties()->firstOrFail();

        $manager = Manager::create([
            'landlord_id' => $landlord->id,
            'name' => 'Active Manager',
            'phone' => '0700000002',
            'email' => 'active-manager@test.test',
            'all_properties' => false,
            'permissions' => ['tenants.view'],
            'status' => 'active',
            'token' => Manager::generateToken(),
            'expires_at' => now()->addDays(7),
            'invited_at' => now(),
            'activated_at' => now(),
        ]);
        $manager->properties()->attach($property->id);

        $managerUser = User::create([
            'name' => $manager->name,
            'email' => $manager->email,
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
        $managerUser->assignRole('manager');
        $managerUser->syncPermissions($manager->permissions);
        $manager->update(['user_id' => $managerUser->id]);

        $this->assertTrue($managerUser->fresh()->can('tenants.view'));
        $this->assertFalse($managerUser->fresh()->can('tenants.create'));

        Livewire::actingAs($landlord)
            ->test(Form::class, ['manager' => $manager])
            ->call('goToStep2')
            ->set('permissions', ['tenants.view', 'tenants.create'])
            ->call('save');

        $this->assertTrue($managerUser->fresh()->can('tenants.create'));
    }

    /**
     * Final subscription lifecycle verification, Section 3: a pending
     * invitation reserves a team seat (invited+active share one counting
     * bucket in LandlordCapacityService::usage()) — cancelling it must
     * genuinely release that seat, not leave the landlord permanently
     * stuck at capacity because of an invitation nobody ever accepted.
     */
    public function test_cancelling_a_pending_invitation_releases_its_reserved_seat(): void
    {
        $this->seed();

        $landlord = User::factory()->create();
        $landlord->assignRole('landlord');

        $tier = PlanTier::where('key', 'starter')->firstOrFail(); // 1 team seat.
        $plan = SubscriptionPlan::where('plan_tier_id', $tier->id)->where('billing_period', 'monthly')->firstOrFail();
        LandlordSubscription::create([
            'user_id' => $landlord->id, 'status' => 'active', 'subscription_plan_id' => $plan->id,
            'current_period_start' => now()->subDays(5), 'current_period_end' => now()->addDays(25),
        ]);
        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);

        Livewire::actingAs($landlord)
            ->test(Form::class)
            ->set('name', 'First Manager')->set('phone', '0700000010')->set('email', 'first-manager@test.test')
            ->call('goToStep2')->set('all_properties', true)->call('save')
            ->assertSet('step', 3);

        $firstInvite = Manager::where('email', 'first-manager@test.test')->firstOrFail();
        $this->assertSame('invited', $firstInvite->status);

        // At the 1-seat limit: a second invitation is correctly rejected.
        Livewire::actingAs($landlord)
            ->test(Form::class)
            ->set('name', 'Second Manager')->set('phone', '0700000011')->set('email', 'second-manager@test.test')
            ->call('goToStep2')->set('all_properties', true)->call('save')
            ->assertHasErrors('property_ids');
        $this->assertDatabaseMissing('managers', ['email' => 'second-manager@test.test']);

        // Cancelling the first, never-accepted invitation releases its seat.
        Livewire::actingAs($landlord)
            ->test(ManagersIndex::class)
            ->call('cancelInvitation', $firstInvite);

        $this->assertDatabaseMissing('managers', ['id' => $firstInvite->id]);

        // The freed seat is now usable by a genuinely new invitation.
        Livewire::actingAs($landlord)
            ->test(Form::class)
            ->set('name', 'Third Manager')->set('phone', '0700000012')->set('email', 'third-manager@test.test')
            ->call('goToStep2')->set('all_properties', true)->call('save')
            ->assertSet('step', 3);

        $this->assertDatabaseHas('managers', ['email' => 'third-manager@test.test', 'status' => 'invited']);
    }
}
