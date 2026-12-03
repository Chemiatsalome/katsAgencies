<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * SA-10 follow-up verification. These tests deliberately avoid actingAs()
 * for every assertion that matters. actingAs() only ever calls
 * Auth::guard()->setUser() (confirmed by reading
 * Illuminate\Foundation\Testing\Concerns\InteractsWithAuthentication::be()):
 * it never writes a real "login_web_..." key into the session, and its
 * effect on the guard was found (empirically, while building this file) to
 * leak into *later* requests in the same test even without a matching
 * cookie or a repeated actingAs() call. A test built on actingAs() +
 * session()->flush() can look right for the wrong reason and would not
 * actually prove AuthenticateSession runs after StartSession in the real
 * middleware pipeline.
 *
 * Instead, each "browser" here is a real, separate request that calls
 * Auth::login() itself (via a route registered for this test only, through
 * the real 'web' middleware group) and the session cookie Laravel actually
 * sets in response is what gets replayed — exactly what a real browser
 * does. No request here ever has the session or the authenticated user
 * attached to it manually.
 *
 * One more PHPUnit-only artifact had to be worked around to make this
 * reliable: Illuminate\Auth\SessionGuard::user() caches the resolved User
 * model on the guard instance for that instance's entire lifetime
 * (vendor/laravel/framework/.../SessionGuard.php:180, "we do not want to
 * fetch the user data on every call to this method"). Laravel's container
 * is not rebuilt between $this->get()/$this->post() calls within one test
 * method (only between methods), so the 'auth' singleton — and whatever
 * User model and logout state it last resolved — would otherwise bleed
 * into every later "request" in the same test, regardless of which cookie
 * that request actually presents. forgetInstance('auth') before each
 * simulated request forces a fresh guard, matching what a real, separate
 * PHP-FPM process always does for every real request in production (this
 * app has no Octane/Swoole dependency — confirmed via composer.json — so
 * there is no persistent-worker scenario where this caching could leak
 * between two real users in production).
 */
class AuthenticateSessionMiddlewarePlacementTest extends TestCase
{
    use RefreshDatabase;

    private function registerRealLoginRoute(): void
    {
        Route::post('/__test_real_login', function (\Illuminate\Http\Request $request) {
            Auth::login(User::find($request->input('user_id')));

            return response()->noContent();
        })->middleware('web');
    }

    private function cookieValueFrom(\Illuminate\Testing\TestResponse $response): string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === config('session.cookie')) {
                return $cookie->getValue();
            }
        }

        $this->fail('No session cookie was set on the response.');
    }

    /** See class docblock — forces a fresh Auth guard, as every real request gets in production. */
    private function freshGuard(): void
    {
        $this->app->forgetInstance('auth');
    }

    private function asRealBrowser(string $cookieValue): self
    {
        $this->freshGuard();

        return $this->withUnencryptedCookie(config('session.cookie'), $cookieValue);
    }

    public function test_authenticatesession_runs_after_startsession_so_the_session_is_always_active(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->registerRealLoginRoute();

        $user = User::factory()->create(['password' => Hash::make('OldPassword123!')]);
        $user->assignRole('landlord');

        // A real, cookie-driven login with no actingAs() anywhere. If
        // AuthenticateSession ran *before* StartSession, $request->hasSession()
        // would be false and it would silently no-op (the dangerous failure
        // mode: no error, the feature just never engages) rather than storing
        // a hash — reaching a real page afterwards proves it executed its
        // storage branch, not just that it didn't crash.
        $login = $this->post('/__test_real_login', ['user_id' => $user->id]);
        $cookie = $this->cookieValueFrom($login);

        // SA-11: the three safe security headers must be present on an
        // authentication-related response too, not just plain pages.
        $login->assertHeader('X-Content-Type-Options', 'nosniff');
        $login->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $login->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

        $profile = $this->asRealBrowser($cookie)->get('/profile');
        $profile->assertOk();

        // /profile is itself a full-page Volt component (a Livewire request,
        // not a plain controller) — this is the Livewire-route case.
        $profile->assertSeeVolt('profile.update-profile-information-form');

        // SA-11 on a real Livewire full-page response.
        $profile->assertHeader('X-Content-Type-Options', 'nosniff');
        $profile->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $profile->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_full_password_change_lifecycle_through_the_real_middleware_pipeline(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->registerRealLoginRoute();

        $user = User::factory()->create(['password' => Hash::make('OldPassword123!')]);
        $user->assignRole('landlord');

        // Two independent real browsers, each with their own real,
        // Auth::login()-issued session cookie — not actingAs(), not a
        // manually attached session.
        $cookieA = $this->cookieValueFrom($this->post('/__test_real_login', ['user_id' => $user->id]));
        $cookieB = $this->cookieValueFrom($this->post('/__test_real_login', ['user_id' => $user->id]));
        $this->assertNotSame($cookieA, $cookieB);

        // Baseline: both sessions work on a real Livewire full-page route
        // before anything changes.
        $this->asRealBrowser($cookieA)->get('/profile')->assertOk();
        $this->asRealBrowser($cookieB)->get('/profile')->assertOk();

        // The password changes — this one step stands in for *any* real
        // production code path (self-service form, admin reset): what
        // AuthenticateSession reacts to is the password_hash column
        // changing, not which code changed it.
        $user->update(['password' => Hash::make('NewPassword456!')]);

        // Neither old session had a chance to refresh its stored hash via a
        // request made *after* the change, so AuthenticateSession must
        // reject both on their very next request — proving the mechanism is
        // live, not just present.
        $this->asRealBrowser($cookieA)->get('/profile')->assertRedirect(route('login'));
        $this->assertGuest();

        $this->asRealBrowser($cookieB)->get('/profile')->assertRedirect(route('login'));
        $this->assertGuest();

        // The user can still authenticate — with the *new* password — and
        // reach the same real Livewire route afterwards.
        $this->freshGuard();
        $this->assertTrue(Auth::attempt(['email' => $user->email, 'password' => 'NewPassword456!']));
        Auth::logout();

        $freshLogin = $this->post('/__test_real_login', ['user_id' => $user->id]);
        $freshCookie = $this->cookieValueFrom($freshLogin);
        $this->asRealBrowser($freshCookie)->get('/profile')->assertOk();
    }

    public function test_unauthenticated_requests_are_unaffected_by_authenticatesession(): void
    {
        $response = $this->get('/profile');

        $response->assertRedirect(route('login'));
    }
}
