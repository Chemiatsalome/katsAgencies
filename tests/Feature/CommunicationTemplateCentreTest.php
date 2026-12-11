<?php

namespace Tests\Feature;

use App\Livewire\CommunicationTemplates\Manager;
use App\Models\CommunicationTemplateOverride;
use App\Models\User;
use App\Services\CommunicationTemplateService;
use App\Support\CommunicationTemplateCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Communication Template Centre — Admin & Landlord (App\Livewire\CommunicationTemplates\Manager,
 * App\Services\CommunicationTemplateService, App\Support\CommunicationTemplateCatalog).
 * Covers the task's own safety requirements: resolution precedence,
 * cross-landlord isolation, permission enforcement, protected-content
 * immutability, required/unsupported variable handling, sanitisation,
 * default restoration, and the safe-rendering fallback.
 */
class CommunicationTemplateCentreTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_landlord_without_the_landlord_role_cannot_reach_the_component_as_a_manager(): void
    {
        $this->seed();
        $tenant = User::role('tenant')->first() ?? User::factory()->create();

        $component = Livewire::actingAs($tenant)->test(Manager::class, ['mode' => 'landlord']);
        $component->assertSet('canManage', false);
    }

    public function test_an_admin_without_communications_manage_cannot_save_a_platform_override(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        Role::findByName('admin')->revokePermissionTo('communications.manage');

        Livewire::actingAs($admin)->test(Manager::class, ['mode' => 'admin'])
            ->call('openEditor', 'rent_reminder_due_today')
            ->set('content', 'Changed content {{tenant_first_name}} {{management_name}} {{property_name}} {{unit}} {{due_date}} {{amount_due}} {{period}} {{portal_link}}')
            ->call('save')
            ->assertStatus(403);
    }

    public function test_a_landlord_override_takes_precedence_over_a_platform_override_which_takes_precedence_over_the_code_default(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $service = app(CommunicationTemplateService::class);

        $default = CommunicationTemplateCatalog::find('tenancy_renewal_due_tenant');
        $resolved = $service->resolve('tenancy_renewal_due_tenant', 'all', [], $landlord->id);
        $this->assertSame($default['default_content'], $resolved['content']);

        $service->saveOverride('tenancy_renewal_due_tenant', 'all', CommunicationTemplateOverride::SCOPE_PLATFORM, null, $default['default_subject'], 'Platform-wide wording for renewal review.', $admin);
        $resolved = $service->resolve('tenancy_renewal_due_tenant', 'all', [], $landlord->id);
        $this->assertSame('Platform-wide wording for renewal review.', $resolved['content']);

        $service->saveOverride('tenancy_renewal_due_tenant', 'all', CommunicationTemplateOverride::SCOPE_LANDLORD, $landlord->id, $default['default_subject'], 'This landlord\'s own wording for renewal review.', $landlord);
        $resolved = $service->resolve('tenancy_renewal_due_tenant', 'all', [], $landlord->id);
        $this->assertSame('This landlord\'s own wording for renewal review.', $resolved['content']);

        // The platform default is unaffected by the landlord's own override, and still applies to every OTHER landlord.
        $otherLandlord = User::factory()->create();
        $otherLandlord->assignRole('landlord');
        $resolved = $service->resolve('tenancy_renewal_due_tenant', 'all', [], $otherLandlord->id);
        $this->assertSame('Platform-wide wording for renewal review.', $resolved['content']);
    }

    public function test_one_landlords_customisation_never_affects_another_landlords_tenants(): void
    {
        $this->seed();
        $landlordA = User::role('landlord')->firstOrFail();
        $landlordB = User::factory()->create();
        $landlordB->assignRole('landlord');
        $service = app(CommunicationTemplateService::class);

        $service->saveOverride('maintenance_resolved', 'all', CommunicationTemplateOverride::SCOPE_LANDLORD, $landlordA->id, 'Maintenance Request Update', 'Landlord A: all fixed!', $landlordA);

        $this->assertSame('Landlord A: all fixed!', $service->resolve('maintenance_resolved', 'all', [], $landlordA->id)['content']);
        $this->assertSame('Your maintenance request has been resolved.', $service->resolve('maintenance_resolved', 'all', [], $landlordB->id)['content']);

        $this->assertDatabaseCount('communication_template_overrides', 1);
        $this->assertDatabaseHas('communication_template_overrides', ['template_key' => 'maintenance_resolved', 'landlord_id' => $landlordA->id]);
    }

    public function test_a_landlord_cannot_customise_a_platform_only_template(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)->test(Manager::class, ['mode' => 'landlord'])
            ->call('openEditor', 'landlord_account_suspended')
            ->assertStatus(404);
    }

    public function test_a_protected_template_can_never_be_opened_for_editing_by_anyone(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(Manager::class, ['mode' => 'admin'])
            ->call('openEditor', 'tenant_invitation_first_time')
            ->assertStatus(404);

        $this->expectException(InvalidArgumentException::class);
        app(CommunicationTemplateService::class)->resolve('tenant_invitation_first_time', 'sms', []);
    }

    public function test_saving_an_override_that_omits_a_required_variable_is_rejected(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $this->expectException(InvalidArgumentException::class);
        app(CommunicationTemplateService::class)->saveOverride(
            'rent_reminder_due_today', 'all', CommunicationTemplateOverride::SCOPE_PLATFORM, null,
            'Rent Due Today', 'Your rent is due. Please pay now.', $admin
        );
    }

    public function test_saving_an_override_with_an_unsupported_variable_is_rejected(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $this->expectException(InvalidArgumentException::class);
        app(CommunicationTemplateService::class)->saveOverride(
            'maintenance_resolved', 'all', CommunicationTemplateOverride::SCOPE_PLATFORM, null,
            'Maintenance Request Update', 'Resolved! Your bank balance is {{bank_balance}}.', $admin
        );
    }

    public function test_an_override_with_all_required_variables_present_saves_successfully_and_resolves(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $service = app(CommunicationTemplateService::class);

        $service->saveOverride(
            'rent_reminder_due_today', 'all', CommunicationTemplateOverride::SCOPE_PLATFORM, null,
            'Rent Due Today',
            'Hi {{tenant_first_name}}, {{amount_due}} is due today for {{period}} at {{property_name}} {{unit}} (due {{due_date}}). Pay via {{portal_link}}. — {{management_name}}',
            $admin
        );

        $resolved = $service->resolve('rent_reminder_due_today', 'all', [
            'tenant_first_name' => 'Jane', 'amount_due' => 'KSh 1,000', 'period' => 'March 2026',
            'property_name' => 'Acacia', 'unit' => 'A3', 'due_date' => '5 March', 'portal_link' => 'https://x',
            'management_name' => 'Acacia Ltd',
        ]);

        $this->assertStringContainsString('Jane', $resolved['content']);
        $this->assertStringContainsString('KSh 1,000', $resolved['content']);
    }

    public function test_html_is_stripped_from_a_plain_editor_type_override(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $service = app(CommunicationTemplateService::class);

        $service->saveOverride(
            'maintenance_resolved', 'all', CommunicationTemplateOverride::SCOPE_PLATFORM, null,
            'Maintenance Request Update', '<p onclick="alert(1)">Resolved <script>alert(1)</script>!</p>', $admin
        );

        $override = CommunicationTemplateOverride::platform()->forTemplate('maintenance_resolved', 'all')->first();
        $this->assertStringNotContainsString('<script', $override->content);
        $this->assertStringNotContainsString('<p', $override->content);
        $this->assertStringContainsString('Resolved', $override->content);
    }

    public function test_unsafe_markup_is_stripped_from_an_html_editor_type_override(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $service = app(CommunicationTemplateService::class);

        $service->saveOverride(
            'landlord_application_approved', 'email', CommunicationTemplateOverride::SCOPE_PLATFORM, null,
            'Approved!', '<p>Welcome {{applicant_name}}<script>alert(1)</script></p><p><a href="{{login_url}}">Log in</a></p>', $admin
        );

        $override = CommunicationTemplateOverride::platform()->forTemplate('landlord_application_approved', 'email')->first();
        $this->assertStringNotContainsString('<script', $override->content);
        $this->assertStringContainsString('Welcome', $override->content);
    }

    public function test_restoring_a_default_deletes_the_override_row_and_resolution_falls_back_to_the_catalogue_default(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $service = app(CommunicationTemplateService::class);

        $service->saveOverride('maintenance_resolved', 'all', CommunicationTemplateOverride::SCOPE_PLATFORM, null, 'Maintenance Request Update', 'Custom wording.', $admin);
        $this->assertDatabaseCount('communication_template_overrides', 1);

        $service->restoreDefault('maintenance_resolved', 'all', CommunicationTemplateOverride::SCOPE_PLATFORM, null, $admin);

        $this->assertDatabaseCount('communication_template_overrides', 0);
        $this->assertSame('Your maintenance request has been resolved.', $service->resolve('maintenance_resolved', 'all', [])['content']);
        $this->assertTrue(Activity::where('event', 'restored_default')->exists());
    }

    public function test_a_broken_override_referencing_an_unresolvable_token_falls_back_to_the_default_rather_than_sending_a_half_rendered_message(): void
    {
        $this->seed();
        $service = app(CommunicationTemplateService::class);

        // Bypass saveOverride's own validation to simulate a pre-existing override that
        // references a variable this call site genuinely cannot supply at resolve-time —
        // resolve() itself, not save-time validation, is the final safety net.
        CommunicationTemplateOverride::create([
            'template_key' => 'maintenance_resolved', 'scope' => CommunicationTemplateOverride::SCOPE_PLATFORM,
            'landlord_id' => null, 'channel' => 'all', 'subject' => 'Maintenance Request Update',
            'content' => 'Resolved — see {{unsupplied_token}}.', 'content_hash' => hash('sha256', 'Resolved — see {{unsupplied_token}}.'),
        ]);

        $resolved = $service->resolve('maintenance_resolved', 'all', []);
        $this->assertSame('Your maintenance request has been resolved.', $resolved['content']);
    }

    public function test_customising_a_template_only_affects_future_resolution_and_never_sends_anything_itself(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(Manager::class, ['mode' => 'admin'])
            ->call('openEditor', 'maintenance_resolved')
            ->set('content', 'All fixed now, thank you!')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('communication_template_overrides', ['template_key' => 'maintenance_resolved']);
        // No notification/mail/SMS dispatch of any kind happened as a side effect of saving.
        $this->assertDatabaseCount('app_notifications', 0);
    }

    public function test_switching_an_html_editor_from_source_back_to_visual_resynchronises_the_editor(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(Manager::class, ['mode' => 'admin'])
            ->call('openEditor', 'landlord_application_approved')
            ->call('setEditorMode', 'html')
            ->set('content', '<p>Typed directly</p>')
            ->call('setEditorMode', 'visual')
            ->assertDispatched('legal-editor-resync', html: '<p>Typed directly</p>')
            ->assertSet('content', '<p>Typed directly</p>');
    }

    public function test_opening_the_editor_dispatches_the_scroll_to_editor_event_and_renders_an_editing_heading(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(Manager::class, ['mode' => 'admin'])
            ->call('openEditor', 'landlord_account_deactivated')
            ->assertDispatched('communication-template-editor-opened', key: 'landlord_account_deactivated')
            ->assertSeeHtml('data-editor-panel-top')
            ->assertSee('Editing: Landlord Account Deactivated');
    }

    public function test_the_catalogue_highlights_the_template_currently_open_for_editing(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(Manager::class, ['mode' => 'admin'])
            ->call('openEditor', 'landlord_account_deactivated')
            ->assertSeeHtml('id="comm-template-card-landlord_account_deactivated"')
            ->assertSeeHtmlInOrder(['id="comm-template-card-landlord_account_deactivated"', 'ring-navy']);
    }

    public function test_editing_a_field_marks_the_editor_dirty_and_saving_clears_it(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $component = Livewire::actingAs($admin)->test(Manager::class, ['mode' => 'admin'])
            ->call('openEditor', 'maintenance_resolved');
        $this->assertFalse($component->instance()->isDirty());

        $component->set('content', 'Changed wording.');
        $this->assertTrue($component->instance()->isDirty());

        $component->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('communication-template-editor-closed', key: 'maintenance_resolved', saved: true);

        $this->assertFalse($component->instance()->isDirty());
    }

    public function test_closing_the_editor_without_saving_dispatches_the_return_to_card_event_without_the_saved_flag(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(Manager::class, ['mode' => 'admin'])
            ->call('openEditor', 'maintenance_resolved')
            ->call('closeEditor')
            ->assertDispatched('communication-template-editor-closed', key: 'maintenance_resolved', saved: false);
    }

    public function test_restoring_a_default_directly_from_the_catalogue_also_returns_to_that_cards_position(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        app(CommunicationTemplateService::class)->saveOverride('maintenance_resolved', 'all', CommunicationTemplateOverride::SCOPE_PLATFORM, null, 'Maintenance Request Update', 'Custom wording.', $admin);

        Livewire::actingAs($admin)->test(Manager::class, ['mode' => 'admin'])
            ->call('restoreDefault', 'maintenance_resolved')
            ->assertDispatched('communication-template-editor-closed', key: 'maintenance_resolved', saved: true);
    }

    public function test_the_communications_tab_renders_on_the_real_admin_settings_page(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $this->actingAs($admin)->get(route('admin.settings.index', ['tab' => 'communications']))
            ->assertOk()
            ->assertSeeLivewire('communication-templates.manager');
    }

    public function test_the_communications_tab_renders_on_the_real_landlord_settings_page(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $this->actingAs($landlord)->get(route('manage.settings.index', ['tab' => 'communications']))
            ->assertOk();
    }
}
