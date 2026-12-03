<?php

namespace Tests\Feature;

use App\Livewire\Maintenance\Index as MaintenanceIndex;
use App\Models\Complaint;
use App\Models\Manager;
use App\Models\MaintenanceTask;
use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Part 3 (navigation/usability corrections on top of the already-existing
 * Complaint -> MaintenanceTask lifecycle — see Maintenance\Index::
 * convertToTask()'s own docblock, which predates this task entirely).
 */
class MaintenanceRequestFirstWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_maintenance_defaults_to_the_requests_tab_for_a_brand_new_landlord(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)
            ->test(MaintenanceIndex::class)
            ->assertSet('tab', 'requests')
            ->assertSee('No maintenance requests yet. When a maintenance issue is reported, it will appear here for review.');
    }

    public function test_a_landlord_can_log_a_new_request_directly_and_it_appears_under_requests_not_work_orders(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $property = $landlord->properties()->firstOrFail();

        $component = Livewire::actingAs($landlord)
            ->test(MaintenanceIndex::class)
            ->call('openComplaintForm')
            ->set('complaint_property_id', $property->id)
            ->set('complaint_subject', 'Blocked drain in the courtyard')
            ->set('complaint_category', 'plumbing')
            ->set('complaint_priority', 'medium')
            ->call('createComplaint')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('complaints', [
            'property_id' => $property->id,
            'subject' => 'Blocked drain in the courtyard',
            'status' => 'submitted',
        ]);

        // Stage 1 only — reporting an issue must never itself create a work
        // order (that's convertToTask()'s own, separate, explicit step).
        $this->assertDatabaseCount('maintenance_tasks', 0);

        $component->assertSee('Blocked drain in the courtyard');

        $component->set('tab', 'scheduled');
        $component->assertSee('No work orders yet. Approved maintenance requests can be converted into work orders for scheduling and execution.');
    }

    public function test_requests_and_work_order_counts_stay_separate_and_accurate(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $property = $landlord->properties()->firstOrFail();

        Complaint::create([
            'property_id' => $property->id, 'category' => 'electrical', 'subject' => 'Flickering light',
            'description' => 'Light flickers intermittently.', 'priority' => 'low', 'status' => 'submitted', 'submitted_by' => $landlord->id,
        ]);

        $component = Livewire::actingAs($landlord)->test(MaintenanceIndex::class, ['tab' => 'dashboard']);

        // unconvertedCount/openTasksCount are render()-local view data, not
        // component properties, so they're checked via the rendered stat
        // tiles rather than assertSet().
        $html = $component->html();
        $this->assertMatchesRegularExpression('/Open Requests[\s\S]{0,200}>\s*1\s*</', $html, 'Expected exactly 1 under "Open Requests".');
        $this->assertMatchesRegularExpression('/Open Work Orders[\s\S]{0,200}>\s*0\s*</', $html, 'Expected exactly 0 under "Open Work Orders".');
    }

    public function test_converting_a_landlord_logged_request_into_a_work_order_preserves_the_link_and_moves_it_out_of_requests(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $property = $landlord->properties()->firstOrFail();

        $complaint = Complaint::create([
            'property_id' => $property->id, 'category' => 'plumbing', 'subject' => 'Leaking tap',
            'description' => 'Tap has been dripping for a week.', 'priority' => 'medium', 'status' => 'submitted', 'submitted_by' => $landlord->id,
        ]);

        Livewire::actingAs($landlord)
            ->test(MaintenanceIndex::class)
            ->call('convertToTask', $complaint->id)
            ->assertHasNoErrors();

        $this->assertDatabaseHas('maintenance_tasks', [
            'complaint_id' => $complaint->id,
            'title' => 'Leaking tap',
        ]);
        $this->assertSame('assigned', $complaint->fresh()->status);
    }

    public function test_a_manager_without_complaint_creation_rights_does_not_see_the_new_request_button_and_cannot_submit_one(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();

        $manager = Manager::create([
            'landlord_id' => $landlord->id, 'name' => 'M', 'phone' => '0700000701', 'email' => 'maint-req-manager@example.test',
            'all_properties' => true, 'status' => 'active', 'token' => Manager::generateToken(),
            'expires_at' => now()->addDays(7), 'invited_at' => now(), 'activated_at' => now(),
        ]);
        $managerUser = User::create(['name' => $manager->name, 'email' => $manager->email, 'password' => bcrypt('password'), 'status' => 'active']);
        $managerUser->assignRole('manager');
        $managerUser->syncPermissions(['maintenance.view', 'complaints.view']);
        $manager->update(['user_id' => $managerUser->id]);

        $component = Livewire::actingAs($managerUser)->test(MaintenanceIndex::class);
        $component->assertDontSee('+ New Request');

        $this->assertFalse($managerUser->can('create', Complaint::class));
    }

    public function test_the_existing_direct_work_order_creation_path_is_unchanged(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $property = $landlord->properties()->firstOrFail();

        // The pre-existing, intentional "log ops/preventive work with no
        // tenant involved" path — must still create a MaintenanceTask
        // directly, with no complaint behind it, exactly as before.
        Livewire::actingAs($landlord)
            ->test(MaintenanceIndex::class, ['tab' => 'scheduled'])
            ->call('openTaskForm')
            ->set('task_property_id', $property->id)
            ->set('task_title', 'Quarterly gutter cleaning')
            ->set('task_category', 'preventive')
            ->set('task_priority', 'low')
            ->call('createTask')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('maintenance_tasks', [
            'property_id' => $property->id,
            'title' => 'Quarterly gutter cleaning',
            'complaint_id' => null,
        ]);
    }
}
