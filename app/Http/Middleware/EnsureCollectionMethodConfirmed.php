<?php

namespace App\Http\Middleware;

use App\Services\PaymentGatewayService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Backend enforcement for the mandatory payment-method onboarding step —
 * the dashboard banner (see Landlord\Dashboard) and the sidebar's locked
 * nav items (see layouts.partials.sidebar) are the visible half of this;
 * this is what actually stops a direct URL visit from reaching a
 * payment-dependent page before a landlord has confirmed how they collect
 * rent. Applied per-route (rent charges, arrears, deposits, finance
 * overview, reports) rather than to the whole 'manage' group —
 * property/tenant/maintenance/document management stays reachable either
 * way, since none of it depends on how rent gets collected.
 *
 * Uses User::landlordId() so a manager acting inside a landlord's account
 * is gated by that landlord's own confirmation, not any setting of their
 * own (a manager has no collection method to confirm).
 */
class EnsureCollectionMethodConfirmed
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        $landlordId = $user?->landlordId();

        if (! $landlordId || app(PaymentGatewayService::class)->isCollectionMethodConfirmed($landlordId)) {
            return $next($request);
        }

        // A landlord lands on their own Settings page to fix this. A
        // manager has no access to Settings at all (landlord-only, see
        // routes/web.php) — sending them there would just trade this
        // explanation for a 403, so they go back to their dashboard with
        // the same explanation instead.
        if ($user->hasRole('landlord')) {
            return redirect()
                ->route('manage.settings.index', ['tab' => 'payout'])
                ->with('status', 'Please confirm how you want to collect rent before accessing this page.');
        }

        return redirect()
            ->route('manager.dashboard')
            ->with('status', 'This landlord hasn\'t confirmed a rent collection method yet — ask them to complete it under Settings before this page is available.');
    }
}
