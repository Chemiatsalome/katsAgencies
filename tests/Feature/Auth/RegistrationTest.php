<?php

namespace Tests\Feature\Auth;

use App\Models\LandlordSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response
            ->assertOk()
            ->assertSeeVolt('pages.auth.register');
    }

    public function test_new_users_can_register(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->seed(\Database\Seeders\LegalDocumentSeeder::class);

        $component = Volt::test('pages.auth.register')
            ->set('name', 'Test User')
            ->set('email', 'test@example.com')
            ->set('phone', '0712345678')
            ->set('national_id', '12345678')
            ->set('property_location', 'Nyali, Mombasa')
            ->set('intended_unit_count', '5')
            ->set('password', 'password1234')
            ->set('password_confirmation', 'password1234')
            ->set('termsAccepted', true);

        $component->call('register');

        // Self-registration always creates a landlord account pending admin
        // approval — tenants and managers only arrive via invitation.
        $component->assertRedirect(route('pending-approval', absolute: false));

        $this->assertAuthenticated();

        $user = User::where('email', 'test@example.com')->first();
        $this->assertSame('KE', $user->country_code);
        $this->assertSame('Nyali, Mombasa', LandlordSetting::get($user->id, 'contract_landlord_address'));
    }

    public function test_registration_accepts_a_valid_phone_number_for_a_non_kenyan_country(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->seed(\Database\Seeders\LegalDocumentSeeder::class);

        $component = Volt::test('pages.auth.register')
            ->set('name', 'Test User')
            ->set('email', 'uganda@example.com')
            ->set('phone', '+256712345678')
            ->set('country_code', 'UG')
            ->set('national_id', '12345678')
            ->set('property_location', 'Kampala, Uganda')
            ->set('intended_unit_count', '5')
            ->set('password', 'password1234')
            ->set('password_confirmation', 'password1234')
            ->set('termsAccepted', true);

        $component->call('register');

        $component->assertHasNoErrors();
        $this->assertAuthenticated();

        $user = User::where('email', 'uganda@example.com')->first();
        $this->assertSame('UG', $user->country_code);
    }

    public function test_registration_rejects_a_phone_number_that_does_not_match_the_selected_country(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);

        $component = Volt::test('pages.auth.register')
            ->set('name', 'Test User')
            ->set('email', 'bad-phone@example.com')
            ->set('phone', '123')
            ->set('country_code', 'KE')
            ->set('national_id', '12345678')
            ->set('property_location', 'Nyali, Mombasa')
            ->set('intended_unit_count', '5')
            ->set('password', 'password1234')
            ->set('password_confirmation', 'password1234');

        $component->call('register');

        $component->assertHasErrors('phone');
        $this->assertGuest();
    }
}
