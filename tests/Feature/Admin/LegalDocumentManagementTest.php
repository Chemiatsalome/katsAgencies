<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Settings\LegalDocuments;
use App\Models\LegalDocument;
use App\Models\User;
use App\Services\LegalDocumentService;
use App\Support\LegalDocumentTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Admin → System Settings → Legal & Compliance (App\Livewire\Admin\Settings\LegalDocuments)
 * and its underlying LegalDocumentService / LegalDocument draft-publish
 * lifecycle. Covers: permission gating, draft create/edit, publish-time
 * immutability, version uniqueness, future-effective-date scheduling, and
 * that the admin page surfaces an audit trail.
 */
class LegalDocumentManagementTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Mirrors SubscriptionAnnouncementAuthorizationTest's own pattern: every
     * real admin has legal.manage via the blanket role grant, so this
     * proves the check is real and data-driven (revoking it from the role,
     * which the admin UI itself never offers to do, genuinely blocks the
     * action) rather than assuming any admin account actually lacks it.
     */
    public function test_an_admin_without_legal_manage_cannot_create_a_draft(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        Role::findByName('admin')->revokePermissionTo('legal.manage');

        Livewire::actingAs($admin)->test(LegalDocuments::class)
            ->set('version', '2.0')
            ->set('effective_date', now()->toDateString())
            ->set('content', '<p>New terms</p>')
            ->call('saveDraft')
            ->assertStatus(403);

        $this->assertDatabaseMissing('legal_documents', ['version' => '2.0']);
    }

    public function test_a_non_admin_cannot_even_reach_the_settings_page(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $this->actingAs($landlord)->get(route('admin.settings.index', ['tab' => 'legal']))->assertForbidden();
    }

    public function test_an_admin_can_save_a_draft_that_is_not_yet_published_or_public(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(LegalDocuments::class)
            ->set('activeType', LegalDocument::TYPE_PRIVACY_POLICY)
            ->call('pickStart', 'blank')
            ->set('version', '1.0-draft')
            ->set('effective_date', now()->toDateString())
            ->set('content', '<p>Draft privacy content</p>')
            ->call('saveDraft')
            ->assertHasNoErrors();

        $document = LegalDocument::ofType(LegalDocument::TYPE_PRIVACY_POLICY)->where('version', '1.0-draft')->firstOrFail();
        $this->assertTrue($document->isDraft());
        $this->assertNull($document->published_at);
        $this->assertNull(LegalDocument::current(LegalDocument::TYPE_PRIVACY_POLICY));

        $this->get(route('privacy-policy'))->assertOk()->assertDontSee('Draft privacy content');
    }

    public function test_an_admin_can_edit_a_draft_before_publishing_it(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $document = app(LegalDocumentService::class)->createDraft(
            LegalDocument::TYPE_PRIVACY_POLICY, '1.0-draft', '<p>Original</p>', now()->toDateString(), $admin
        );

        Livewire::actingAs($admin)->test(LegalDocuments::class)
            ->set('activeType', LegalDocument::TYPE_PRIVACY_POLICY)
            ->call('editDraft', $document->id)
            ->assertSet('content', '<p>Original</p>')
            ->set('content', '<p>Edited</p>')
            ->call('saveDraft')
            ->assertHasNoErrors();

        $this->assertSame('<p>Edited</p>', $document->refresh()->content);
    }

    public function test_publishing_a_draft_makes_it_the_current_effective_version_and_freezes_it(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $document = app(LegalDocumentService::class)->createDraft(
            LegalDocument::TYPE_PRIVACY_POLICY, '1.0', '<p>{{business_name}} privacy</p>', now()->toDateString(), $admin
        );

        Livewire::actingAs($admin)->test(LegalDocuments::class)
            ->set('activeType', LegalDocument::TYPE_PRIVACY_POLICY)
            ->call('publish', $document->id)
            ->assertHasNoErrors();

        $document->refresh();
        $this->assertTrue($document->isPublished());
        $this->assertSame($admin->id, $document->published_by);
        $this->assertNotEmpty($document->contracting_entity);
        $this->assertSame($document->id, LegalDocument::current(LegalDocument::TYPE_PRIVACY_POLICY)->id);

        // Once published, it can never be edited again directly on the model.
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $document->updateDraftContent('1.1', '<p>Tampered</p>', now()->toDateString());
    }

    public function test_a_draft_cannot_be_published_twice(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $document = app(LegalDocumentService::class)->createDraft(
            LegalDocument::TYPE_PRIVACY_POLICY, '1.0', '<p>Content</p>', now()->toDateString(), $admin
        );
        app(LegalDocumentService::class)->publish($document, $admin);

        $this->expectException(\RuntimeException::class);
        app(LegalDocumentService::class)->publish($document->refresh(), $admin);
    }

    public function test_a_future_dated_published_version_does_not_take_effect_until_its_date_arrives(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $existingTerms = LegalDocument::current(LegalDocument::TYPE_TERMS);

        $future = app(LegalDocumentService::class)->createDraft(
            LegalDocument::TYPE_TERMS, '99.0-future', '<p>Future terms</p>', now()->addMonth()->toDateString(), $admin
        );
        app(LegalDocumentService::class)->publish($future, $admin);

        $current = LegalDocument::current(LegalDocument::TYPE_TERMS);
        $this->assertNotNull($current);
        $this->assertSame($existingTerms->id, $current->id, 'A published-but-not-yet-effective version must not pre-empt the currently effective one.');

        $this->travelTo(now()->addMonth()->addDay());
        $this->assertSame($future->id, LegalDocument::current(LegalDocument::TYPE_TERMS)->id);
    }

    public function test_a_duplicate_version_identifier_for_the_same_type_is_rejected(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $this->expectException(\InvalidArgumentException::class);
        app(LegalDocumentService::class)->createDraft(LegalDocument::TYPE_TERMS, '1.2', '<p>x</p>', now()->toDateString(), $admin);
    }

    public function test_discarding_a_draft_removes_it_without_affecting_the_current_published_version(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $currentTerms = LegalDocument::current(LegalDocument::TYPE_TERMS);

        $draft = app(LegalDocumentService::class)->createDraft(
            LegalDocument::TYPE_TERMS, '2.0-draft', '<p>x</p>', now()->toDateString(), $admin
        );

        Livewire::actingAs($admin)->test(LegalDocuments::class)
            ->call('discardDraft', $draft->id);

        $this->assertDatabaseMissing('legal_documents', ['id' => $draft->id]);
        $this->assertSame($currentTerms->id, LegalDocument::current(LegalDocument::TYPE_TERMS)->id);
    }

    public function test_publishing_and_drafting_are_recorded_in_the_audit_trail(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $document = app(LegalDocumentService::class)->createDraft(
            LegalDocument::TYPE_PRIVACY_POLICY, '1.0', '<p>Content</p>', now()->toDateString(), $admin
        );
        app(LegalDocumentService::class)->publish($document, $admin);

        $this->assertTrue(Activity::where('subject_type', LegalDocument::class)->where('subject_id', $document->id)->where('event', 'drafted')->exists());
        $this->assertTrue(Activity::where('subject_type', LegalDocument::class)->where('subject_id', $document->id)->where('event', 'published')->exists());
    }

    public function test_the_admin_acceptance_records_view_lists_terms_acceptances(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $currentTerms = LegalDocument::current(LegalDocument::TYPE_TERMS);

        \App\Models\TermsAcceptance::create([
            'user_id' => $landlord->id,
            'legal_document_id' => $currentTerms->id,
            'context' => \App\Models\TermsAcceptance::CONTEXT_REGISTRATION,
            'version' => $currentTerms->version,
            'accepted_at' => now(),
        ]);

        Livewire::actingAs($admin)->test(LegalDocuments::class)
            ->call('setView', 'acceptances')
            ->assertSee($landlord->name)
            ->assertSee($currentTerms->version);
    }

    public function test_suggested_next_version_bumps_the_minor_component_of_the_latest_published_version(): void
    {
        $this->seed();

        // Terms v1.2 is seeded (LegalDocumentSeeder) → bump to 1.3.
        $this->assertSame('1.3', LegalDocument::suggestNextVersion(LegalDocument::TYPE_TERMS));

        // Privacy Policy has only a draft (0.1-draft), never published → no "current" to bump from.
        $this->assertSame('1.0', LegalDocument::suggestNextVersion(LegalDocument::TYPE_PRIVACY_POLICY));
    }

    public function test_suggested_next_version_appends_a_point_release_when_the_latest_version_is_not_a_plain_major_minor_number(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $oneOff = app(LegalDocumentService::class)->createDraft(
            LegalDocument::TYPE_PRIVACY_POLICY, '2.0-rc', '<p>x</p>', now()->toDateString(), $admin
        );
        app(LegalDocumentService::class)->publish($oneOff, $admin);

        $this->assertSame('2.0-rc.1', LegalDocument::suggestNextVersion(LegalDocument::TYPE_PRIVACY_POLICY));
    }

    public function test_starting_a_draft_from_the_current_version_copies_its_content_and_suggests_the_next_version_without_touching_the_original(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $currentTerms = LegalDocument::current(LegalDocument::TYPE_TERMS);

        Livewire::actingAs($admin)->test(LegalDocuments::class)
            ->set('activeType', LegalDocument::TYPE_TERMS)
            ->call('pickStart', 'current')
            ->assertSet('content', $currentTerms->content)
            ->assertSet('version', '1.3')
            ->assertSet('showDraftForm', true)
            ->call('saveDraft')
            ->assertHasNoErrors();

        $newDraft = LegalDocument::ofType(LegalDocument::TYPE_TERMS)->where('version', '1.3')->firstOrFail();
        $this->assertTrue($newDraft->isDraft());
        // Saving always re-sanitises content (LegalDocumentSanitizer normalises things like
        // self-closing tags), so compare against that same normalisation rather than the
        // original row's raw bytes — the meaningful assertion is that the wording was copied,
        // not re-typed or regenerated.
        $this->assertSame(
            \App\Support\LegalDocumentSanitizer::clean($currentTerms->content),
            $newDraft->content
        );

        // The original published row is untouched: same id still current, still immutable.
        $currentTerms->refresh();
        $this->assertTrue($currentTerms->isPublished());
        $this->assertSame($currentTerms->id, LegalDocument::current(LegalDocument::TYPE_TERMS)->id);
    }

    public function test_starting_a_draft_from_a_template_prepopulates_the_predefined_starter_content(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(LegalDocuments::class)
            ->set('activeType', LegalDocument::TYPE_PRIVACY_POLICY)
            ->call('pickStart', 'template')
            ->assertSet('content', LegalDocumentTemplates::contentFor(LegalDocument::TYPE_PRIVACY_POLICY))
            ->assertSet('showDraftForm', true);
    }

    public function test_starting_a_blank_draft_leaves_the_content_empty(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(LegalDocuments::class)
            ->set('activeType', LegalDocument::TYPE_TERMS)
            ->call('pickStart', 'blank')
            ->assertSet('content', '')
            ->assertSet('showDraftForm', true);
    }

    public function test_unsafe_markup_is_stripped_from_draft_content_on_save(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $document = app(LegalDocumentService::class)->createDraft(
            LegalDocument::TYPE_PRIVACY_POLICY,
            '1.0-draft',
            '<p onclick="alert(1)">Hello <script>alert(1)</script><a href="javascript:alert(1)">link</a></p>',
            now()->toDateString(),
            $admin
        );

        $this->assertStringNotContainsString('<script', $document->content);
        $this->assertStringNotContainsString('onclick', $document->content);
        $this->assertStringNotContainsString('javascript:', $document->content);
        $this->assertStringContainsString('Hello', $document->content);
    }

    public function test_unsafe_markup_is_also_stripped_when_an_existing_draft_is_updated(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $document = app(LegalDocumentService::class)->createDraft(
            LegalDocument::TYPE_PRIVACY_POLICY, '1.0-draft', '<p>Safe</p>', now()->toDateString(), $admin
        );

        app(LegalDocumentService::class)->updateDraft(
            $document, $document->version, '<p>Edited<img src="x" onerror="alert(1)"></p>', now()->toDateString(), $admin
        );

        $this->assertStringNotContainsString('onerror', $document->refresh()->content);
    }

    public function test_publishing_is_blocked_while_an_unresolved_confirm_marker_remains_in_the_content(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $document = app(LegalDocumentService::class)->createDraft(
            LegalDocument::TYPE_PRIVACY_POLICY,
            '1.0-draft',
            '<p>Some policy text. [CONFIRM: retention schedule not yet confirmed.]</p>',
            now()->toDateString(),
            $admin
        );

        $this->assertNotEmpty(app(LegalDocumentService::class)->readinessIssues($document));

        $this->expectException(InvalidArgumentException::class);
        app(LegalDocumentService::class)->publish($document, $admin);
    }

    public function test_publishing_is_blocked_while_an_unrecognised_template_variable_remains_in_the_content(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $document = app(LegalDocumentService::class)->createDraft(
            LegalDocument::TYPE_PRIVACY_POLICY,
            '1.0-draft',
            '<p>Operated by {{business_name}}, contact {{not_a_real_token}}.</p>',
            now()->toDateString(),
            $admin
        );

        $issues = app(LegalDocumentService::class)->readinessIssues($document);
        $this->assertNotEmpty($issues);
        $this->assertStringContainsString('not_a_real_token', $issues[0] ?? implode(' ', $issues));

        $this->expectException(InvalidArgumentException::class);
        app(LegalDocumentService::class)->publish($document, $admin);
    }

    public function test_a_document_with_only_recognised_tokens_and_no_confirm_markers_has_no_readiness_issues_and_can_be_published(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $document = app(LegalDocumentService::class)->createDraft(
            LegalDocument::TYPE_PRIVACY_POLICY,
            '1.0-draft',
            '<p>Operated by {{business_name}}, version {{version}}, effective {{effective_date}}.</p>',
            now()->toDateString(),
            $admin
        );

        $this->assertSame([], app(LegalDocumentService::class)->readinessIssues($document));

        app(LegalDocumentService::class)->publish($document, $admin);
        $this->assertTrue($document->refresh()->isPublished());
    }

    public function test_the_admin_publish_review_screen_shows_outstanding_issues_and_cannot_be_confirmed_until_they_are_resolved(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        $document = app(LegalDocumentService::class)->createDraft(
            LegalDocument::TYPE_PRIVACY_POLICY,
            '1.0-draft',
            '<p>[CONFIRM: something still open.]</p>',
            now()->toDateString(),
            $admin
        );

        Livewire::actingAs($admin)->test(LegalDocuments::class)
            ->set('activeType', LegalDocument::TYPE_PRIVACY_POLICY)
            ->call('reviewPublish', $document->id)
            ->assertSet('reviewPublishId', $document->id)
            ->assertSee('unresolved')
            ->call('publish', $document->id);

        $this->assertTrue($document->refresh()->isDraft(), 'The service-layer readiness check must still block publish even if the UI action is invoked directly.');
    }

    public function test_switching_the_editor_from_html_source_back_to_visual_mode_resynchronises_the_rich_text_editor_with_the_latest_content(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();

        Livewire::actingAs($admin)->test(LegalDocuments::class)
            ->set('activeType', LegalDocument::TYPE_TERMS)
            ->call('pickStart', 'blank')
            ->call('setEditorMode', 'html')
            ->set('content', '<p>Typed directly into HTML source</p>')
            ->call('setEditorMode', 'visual')
            ->assertDispatched('legal-editor-resync', html: '<p>Typed directly into HTML source</p>')
            ->assertSet('content', '<p>Typed directly into HTML source</p>');
    }
}
