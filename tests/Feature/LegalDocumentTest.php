<?php

namespace Tests\Feature;

use App\Models\LegalDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Part of the Kats Agencies legal-infrastructure task (Sections 3, 4 and 7):
 * version control, content integrity, the frozen contracting-entity
 * snapshot, and the dynamic business/copyright details shown on the public
 * homepage footer.
 */
class LegalDocumentTest extends TestCase
{
    use RefreshDatabase;

    public function test_published_document_content_hash_verifies_and_detects_tampering(): void
    {
        $document = LegalDocument::publish(
            LegalDocument::TYPE_TERMS,
            '1.0',
            '<p>Original content</p>',
            '2026-01-01',
        );

        $this->assertTrue($document->verifyIntegrity());

        $document->content = '<p>Tampered content</p>';
        $this->assertFalse($document->verifyIntegrity());
    }

    /**
     * Section 4/8: once published, a document's contracting_entity snapshot
     * must never change just because config('legal.*') changes later — e.g.
     * the eventual transition away from MONTHE KAT'S INVESTMENT. Only a
     * brand-new publish() call may capture a new snapshot.
     */
    public function test_contracting_entity_snapshot_is_frozen_and_unaffected_by_later_config_changes(): void
    {
        config(['legal.business_name' => 'MONTHE KAT\'S INVESTMENT']);

        $document = LegalDocument::publish(
            LegalDocument::TYPE_TERMS,
            '1.0',
            '<p>{{business_name}}</p>',
            '2026-01-01',
        );

        $this->assertSame('MONTHE KAT\'S INVESTMENT', $document->contracting_entity['business_name']);

        // Simulate the future transition to an independently registered company.
        config(['legal.business_name' => 'Kats Agencies Limited']);

        $fresh = LegalDocument::find($document->id);
        $this->assertSame('MONTHE KAT\'S INVESTMENT', $fresh->contracting_entity['business_name']);
        $this->assertStringContainsString('MONTHE KAT\'S INVESTMENT', $fresh->renderedContent());
    }

    /** Section 3(a): the effective date is a fixed, stored value — never re-derived from "now" on each view. */
    public function test_effective_date_does_not_change_between_repeated_views(): void
    {
        $document = LegalDocument::publish(
            LegalDocument::TYPE_TERMS,
            '1.0',
            '<p>Content</p>',
            '2026-01-15',
        );

        $firstView = LegalDocument::find($document->id)->effective_date->toDateString();
        $this->travel(5)->days();
        $secondView = LegalDocument::find($document->id)->effective_date->toDateString();

        $this->assertSame('2026-01-15', $firstView);
        $this->assertSame($firstView, $secondView);
    }

    public function test_current_returns_only_the_latest_published_version_of_the_requested_type(): void
    {
        LegalDocument::publish(LegalDocument::TYPE_TERMS, '1.0', '<p>v1</p>', '2026-01-01');
        $v2 = LegalDocument::publish(LegalDocument::TYPE_TERMS, '2.0', '<p>v2</p>', '2026-02-01');
        LegalDocument::publish(LegalDocument::TYPE_PRIVACY_POLICY, '1.0', '<p>privacy</p>', '2026-01-01');

        $current = LegalDocument::current(LegalDocument::TYPE_TERMS);

        $this->assertSame($v2->id, $current->id);
        $this->assertSame('2.0', $current->version);
    }

    public function test_a_draft_document_is_never_returned_as_the_current_published_version(): void
    {
        LegalDocument::create([
            'type' => LegalDocument::TYPE_TERMS,
            'version' => '3.0-draft',
            'effective_date' => '2026-03-01',
            'content' => '<p>Not yet approved</p>',
            'contracting_entity' => [],
            'status' => LegalDocument::STATUS_DRAFT,
        ]);

        $this->assertNull(LegalDocument::current(LegalDocument::TYPE_TERMS));
    }

    public function test_the_homepage_footer_shows_the_centralized_business_details_and_the_current_year(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee(config('legal.business_name'));
        $response->assertSee(config('legal.registration_number'));
        $response->assertSee((string) now()->year);
        $response->assertSee(route('terms.property-listing'), false);
        $response->assertSee(route('privacy-policy'), false);
    }
}
