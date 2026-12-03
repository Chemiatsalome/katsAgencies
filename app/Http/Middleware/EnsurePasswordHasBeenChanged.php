<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Forces anyone still on a known, shared default password (the seeded
 * admin — see UserSeeder) to set their own before reaching anything else.
 * Cleared the moment they actually change it, via either the normal
 * "Update Password" form or the "Forgot Password" email-reset flow.
 */
class EnsurePasswordHasBeenChanged
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (! $user || ! $user->must_change_password) {
            return $next($request);
        }

        // The generic account page (where the "Update Password" form
        // actually lives) must stay reachable, along with any Livewire
        // AJAX call made from it — otherwise there's no way to ever clear
        // this state. There's no dedicated logout route (it's a Livewire
        // action — see App\Livewire\Layout\LogoutButton), but since it's
        // rendered on this same page, its own request's Referer already
        // matches here too.
        if ($request->routeIs('profile') || $this->isLivewireRequestFrom($request, 'profile')) {
            return $next($request);
        }

        // No flash message needed here — the password form's own banner
        // (driven by must_change_password directly) explains this on
        // every visit, not just the first redirect.
        return redirect()->route('profile');
    }

    /** Same technique as EnsureAccountIsActive::isLivewireRequestFrom() — see there for why. */
    protected function isLivewireRequestFrom(Request $request, string $routeName): bool
    {
        if (! $request->routeIs('default.livewire.update')) {
            return false;
        }

        $referer = (string) $request->headers->get('referer');

        return str_contains($referer, route($routeName, absolute: false));
    }
}
