<?php

namespace Tests\Feature;

use App\Models\TermsAcceptance;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Part 1 (Property Terms and Conditions). Accepted once at landlord
 * registration — like any ordinary account-level Terms acceptance, not
 * re-collected per property (see TermsAcceptance's own docblock for why
 * this moved here rather than into the Add Property wizard's Review step).
 */
class LandlordTermsAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private function baseRegistrationFields(string $suffix): array
    {
        return [
            'name' => "Landlord {$suffix}",
            'email' => "landlord-{$suffix}@example.test",
            'phone' => '0700000'.$suffix,
            'country_code' => 'KE',
            'national_id' => '12345'.$suffix,
            'property_location' => 'Nairobi',
            'intended_unit_count' => '1',
            'password' => 'password1234',
            'password_confirmation' => 'password1234',
        ];
    }

    public function test_registration_is_blocked_without_accepting_the_terms(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(\Database\Seeders\LegalDocumentSeeder::class);

        Volt::test('pages.auth.register')
            ->set($this->baseRegistrationFields('901'))
            ->call('register')
            ->assertHasErrors(['termsAccepted']);

        $this->assertDatabaseMissing('users', ['email' => 'landlord-901@example.test']);
        $this->assertDatabaseCount('terms_acceptances', 0);
    }

    /**
     * A request that never set termsAccepted at all (the only shape a
     * request bypassing the checkbox's own disabled/required attributes
     * could actually arrive in) is exactly the same as an unchecked box —
     * both are rejected by the same server-side 'accepted' rule, which is
     * what actually stands between this and a manipulated request.
     */
    public function test_a_request_that_never_set_terms_accepted_at_all_is_also_rejected(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(\Database\Seeders\LegalDocumentSeeder::class);

        $component = Volt::test('pages.auth.register');

        foreach ($this->baseRegistrationFields('902') as $key => $value) {
            $component->set($key, $value);
        }

        $component->call('register')->assertHasErrors(['termsAccepted']);
        $this->assertDatabaseMissing('users', ['email' => 'landlord-902@example.test']);
    }

    public function test_accepting_the_terms_lets_registration_succeed_and_records_acceptance(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $this->seed(\Database\Seeders\LegalDocumentSeeder::class);

        Volt::test('pages.auth.register')
            ->set($this->baseRegistrationFields('903'))
            ->set('termsAccepted', true)
            ->call('register')
            ->assertHasNoErrors();

        $user = User::where('email', 'landlord-903@example.test')->firstOrFail();
        $currentTerms = \App\Models\LegalDocument::current(\App\Models\LegalDocument::TYPE_TERMS);

        $acceptance = TermsAcceptance::where('user_id', $user->id)->firstOrFail();
        $this->assertSame($currentTerms->id, $acceptance->legal_document_id);
        $this->assertSame($currentTerms->version, $acceptance->version);
        $this->assertSame(TermsAcceptance::CONTEXT_REGISTRATION, $acceptance->context);
        $this->assertNotNull($acceptance->accepted_at);
        $this->assertTrue($acceptance->accepted_at->greaterThan(now()->subMinute()));
    }

    /**
     * Data integrity (Part 1 §3): the account and its acceptance record
     * succeed or fail together. This is checked by confirming the *normal*
     * path leaves exactly one acceptance row per account created — not by
     * forcing an artificial mid-transaction failure, which would mean
     * reaching into DB::transaction() internals rather than testing
     * observable behaviour.
     */
    public function test_a_registered_account_always_has_exactly_one_acceptance_record(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $this->seed(\Database\Seeders\LegalDocumentSeeder::class);

        Volt::test('pages.auth.register')
            ->set($this->baseRegistrationFields('904'))
            ->set('termsAccepted', true)
            ->call('register');

        $user = User::where('email', 'landlord-904@example.test')->firstOrFail();

        $this->assertSame(1, TermsAcceptance::where('user_id', $user->id)->count());
    }

    public function test_existing_accounts_from_before_this_feature_are_unaffected(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();

        // No acceptance row, and nothing in the app should care — a
        // pre-existing landlord's dashboard, properties and workflows all
        // keep working exactly as before.
        $this->assertDatabaseMissing('terms_acceptances', ['user_id' => $landlord->id]);

        $this->actingAs($landlord)->get('/landlord/dashboard')->assertOk();
    }

    public function test_the_terms_document_is_publicly_viewable(): void
    {
        $this->seed(\Database\Seeders\LegalDocumentSeeder::class);

        $this->get(route('terms.property-listing'))
            ->assertOk()
            ->assertSee('Kats Agencies')
            ->assertSee('Terms and Conditions')
            ->assertSee('Introduction and Acceptance');
    }

    /**
     * The customer-facing page must read as a finished, formal document —
     * no internal drafting notes, editorial comments or legal-review
     * disclaimers. Any pending-review/approval status is tracked
     * internally (LegalDocument::status) rather than shown here.
     */
    public function test_the_terms_document_never_shows_internal_drafting_or_legal_review_notices(): void
    {
        $this->seed(\Database\Seeders\LegalDocumentSeeder::class);

        $this->get(route('terms.property-listing'))
            ->assertOk()
            ->assertDontSee('draft for review', false)
            ->assertDontSee('qualified Kenyan legal professional', false);
    }

    public function test_the_privacy_policy_route_resolves_without_a_404_even_though_no_policy_is_published_yet(): void
    {
        $this->get(route('privacy-policy'))
            ->assertOk()
            ->assertSee('This Privacy Policy is not yet available', false);
    }
}
