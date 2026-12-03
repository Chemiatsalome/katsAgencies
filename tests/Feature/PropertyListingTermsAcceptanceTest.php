<?php

namespace Tests\Feature;

use App\Livewire\Properties\Wizard;
use App\Models\LegalDocument;
use App\Models\Property;
use App\Models\TermsAcceptance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The property-listing-specific Terms acceptance (Section 5/6 of the Kats
 * Agencies legal-infrastructure task) — a lawful-ownership/authority claim
 * made once per property, at the Add Property wizard's Review step, kept
 * deliberately separate from the once-per-account acceptance recorded at
 * registration (see TermsAcceptance.context and LandlordTermsAcceptanceTest).
 */
class PropertyListingTermsAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private function completeWizardToReview(): \Livewire\Features\SupportTesting\Testable
    {
        $landlord = User::role('landlord')->firstOrFail();

        return Livewire::actingAs($landlord)->test(Wizard::class)
            ->set('type', 'individual_house')
            ->set('name', 'Listing Acceptance Test Property')
            ->call('goToStep2')
            ->set('groups.0.unit_type', 'house')
            ->set('groups.0.monthly_rent', '20000')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4');
    }

    public function test_saving_a_property_is_blocked_without_accepting_the_listing_terms(): void
    {
        $this->seed();

        $this->completeWizardToReview()
            ->call('save')
            ->assertHasErrors(['termsAccepted']);

        $this->assertDatabaseMissing('properties', ['name' => 'Listing Acceptance Test Property']);
    }

    public function test_accepting_the_listing_terms_saves_the_property_and_records_a_property_scoped_acceptance(): void
    {
        $this->seed();

        $this->completeWizardToReview()
            ->set('termsAccepted', true)
            ->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Listing Acceptance Test Property')->firstOrFail();
        $currentTerms = LegalDocument::current(LegalDocument::TYPE_TERMS);

        $acceptance = TermsAcceptance::where('property_id', $property->id)->firstOrFail();
        $this->assertSame(TermsAcceptance::CONTEXT_PROPERTY_LISTING, $acceptance->context);
        $this->assertSame($currentTerms->id, $acceptance->legal_document_id);
        $this->assertSame($currentTerms->version, $acceptance->version);
        $this->assertNotNull($acceptance->listing_initiated_at);
        $this->assertNotNull($acceptance->accepted_at);
    }

    /** Section 3(b): the listing initiation date is captured once, when the wizard opens, and must survive unchanged through every later step. */
    public function test_the_listing_initiation_date_is_captured_on_mount_and_preserved_through_the_wizard(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $component = Livewire::actingAs($landlord)->test(Wizard::class);
        $initiatedAt = $component->get('listingInitiatedAt');

        $this->assertNotEmpty($initiatedAt);

        $component->set('type', 'individual_house')
            ->set('name', 'Initiation Date Preserved')
            ->call('goToStep2')
            ->set('groups.0.unit_type', 'house')
            ->set('groups.0.monthly_rent', '20000')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4')
            ->assertSet('listingInitiatedAt', $initiatedAt)
            ->set('termsAccepted', true)
            ->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Initiation Date Preserved')->firstOrFail();
        $acceptance = TermsAcceptance::where('property_id', $property->id)->firstOrFail();

        $this->assertSame($initiatedAt, $acceptance->listing_initiated_at->toIso8601String());
    }

    /** Section 5: a document republished mid-workflow must force a fresh review, never silently record acceptance of a version the landlord never saw. */
    public function test_a_republished_terms_version_mid_wizard_forces_re_acceptance(): void
    {
        $this->seed();

        $component = $this->completeWizardToReview()->set('termsAccepted', true);

        // The Terms are republished after the wizard was opened but before saving.
        LegalDocument::publish(LegalDocument::TYPE_TERMS, '2.0', '<p>Updated terms</p>', now()->toDateString());

        $component->call('save')->assertHasErrors(['termsAccepted']);

        $this->assertDatabaseMissing('properties', ['name' => 'Listing Acceptance Test Property']);
        $component->assertSet('termsAccepted', false);
    }

    public function test_registration_acceptance_and_property_listing_acceptance_are_recorded_independently(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        // A landlord who registered before this feature existed (no registration-context row) can still list a property.
        $this->assertDatabaseMissing('terms_acceptances', ['user_id' => $landlord->id, 'context' => TermsAcceptance::CONTEXT_REGISTRATION]);

        $this->completeWizardToReview()
            ->set('termsAccepted', true)
            ->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Listing Acceptance Test Property')->firstOrFail();

        $this->assertSame(1, TermsAcceptance::where('user_id', $landlord->id)->where('context', TermsAcceptance::CONTEXT_PROPERTY_LISTING)->where('property_id', $property->id)->count());
        $this->assertSame(0, TermsAcceptance::where('user_id', $landlord->id)->where('context', TermsAcceptance::CONTEXT_REGISTRATION)->count());
    }
}
