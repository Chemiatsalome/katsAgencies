<?php

namespace Tests\Feature;

use App\Livewire\Properties\Wizard;
use App\Models\LegalDocument;
use App\Models\PrivacyNoticeAcknowledgement;
use App\Models\Property;
use App\Models\User;
use App\Services\LegalDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Section 4 of the Legal & Compliance task: a Privacy Policy
 * acknowledgement must be recorded as a distinct, non-contractual notice
 * record — never a TermsAcceptance, and never treated as consent to any
 * specific personal-data processing activity (see
 * PrivacyNoticeAcknowledgement's own docblock). No Privacy Policy exists
 * in production yet (see the final report), so these tests publish one
 * explicitly rather than relying on the seeded draft.
 */
class PrivacyNoticeAcknowledgementTest extends TestCase
{
    use RefreshDatabase;

    private function publishPrivacyPolicy(): LegalDocument
    {
        $admin = User::role('admin')->first();

        return LegalDocument::publish(
            LegalDocument::TYPE_PRIVACY_POLICY,
            '1.0',
            '<p>Privacy content</p>',
            now()->toDateString(),
            $admin?->id,
        );
    }

    public function test_no_acknowledgement_is_recorded_at_registration_when_no_privacy_policy_is_published(): void
    {
        $this->seed();

        Volt::test('pages.auth.register')
            ->set([
                'name' => 'Landlord Privacy 1',
                'email' => 'landlord-privacy-1@example.test',
                'phone' => '0700000111',
                'country_code' => 'KE',
                'national_id' => '1234567111',
                'property_location' => 'Nairobi',
                'intended_unit_count' => '1',
                'password' => 'password1234',
                'password_confirmation' => 'password1234',
                'termsAccepted' => true,
            ])
            ->call('register');

        $this->assertSame(0, PrivacyNoticeAcknowledgement::count());
    }

    public function test_registering_after_a_privacy_policy_is_published_records_an_acknowledgement_against_that_exact_version(): void
    {
        $this->seed();
        $policy = $this->publishPrivacyPolicy();

        Volt::test('pages.auth.register')
            ->set([
                'name' => 'Landlord Privacy 2',
                'email' => 'landlord-privacy-2@example.test',
                'phone' => '0700000112',
                'country_code' => 'KE',
                'national_id' => '1234567112',
                'property_location' => 'Nairobi',
                'intended_unit_count' => '1',
                'password' => 'password1234',
                'password_confirmation' => 'password1234',
                'termsAccepted' => true,
            ])
            ->call('register')
            ->assertHasNoErrors();

        $user = User::where('email', 'landlord-privacy-2@example.test')->firstOrFail();
        $ack = PrivacyNoticeAcknowledgement::where('user_id', $user->id)->firstOrFail();

        $this->assertSame($policy->id, $ack->legal_document_id);
        $this->assertSame($policy->version, $ack->version);
        $this->assertSame(PrivacyNoticeAcknowledgement::CONTEXT_REGISTRATION, $ack->context);
        $this->assertNotNull($ack->acknowledged_at);

        // Never a TermsAcceptance row — a distinct notice, not a contractual acceptance.
        $this->assertSame(0, \App\Models\TermsAcceptance::where('user_id', $user->id)
            ->where('legal_document_id', $policy->id)->count());
    }

    public function test_property_listing_also_records_a_property_scoped_privacy_acknowledgement(): void
    {
        $this->seed();
        $policy = $this->publishPrivacyPolicy();
        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)->test(Wizard::class)
            ->set('type', 'individual_house')
            ->set('name', 'Privacy Ack Property')
            ->call('goToStep2')
            ->set('groups.0.unit_type', 'house')
            ->set('groups.0.monthly_rent', '20000')
            ->call('goToStep3')
            ->set('groups.0.deposit_mode', 'none')
            ->call('goToStep4')
            ->set('termsAccepted', true)
            ->call('save')
            ->assertHasNoErrors();

        $property = Property::where('name', 'Privacy Ack Property')->firstOrFail();
        $ack = PrivacyNoticeAcknowledgement::where('property_id', $property->id)->firstOrFail();

        $this->assertSame($policy->id, $ack->legal_document_id);
        $this->assertSame(PrivacyNoticeAcknowledgement::CONTEXT_PROPERTY_LISTING, $ack->context);
    }

    public function test_a_draft_privacy_policy_is_never_acknowledged_and_never_shown_publicly(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        app(LegalDocumentService::class)->createDraft(LegalDocument::TYPE_PRIVACY_POLICY, '2.0-draft', '<p>Not yet public</p>', now()->toDateString(), $admin);

        $this->get(route('privacy-policy'))
            ->assertOk()
            ->assertDontSee('Not yet public')
            ->assertSee('This Privacy Policy is not yet available', false);

        Volt::test('pages.auth.register')
            ->set([
                'name' => 'Landlord Privacy 3',
                'email' => 'landlord-privacy-3@example.test',
                'phone' => '0700000113',
                'country_code' => 'KE',
                'national_id' => '1234567113',
                'property_location' => 'Nairobi',
                'intended_unit_count' => '1',
                'password' => 'password1234',
                'password_confirmation' => 'password1234',
                'termsAccepted' => true,
            ])
            ->call('register');

        $this->assertSame(0, PrivacyNoticeAcknowledgement::count());
    }
}
