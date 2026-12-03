<?php

namespace App\Http\Middleware;

use App\Services\FeatureEntitlementService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Backend enforcement for a centrally-restrictable feature (Phase 2, item
 * 6) — route-level, so a direct URL visit is blocked exactly like
 * EnsureCollectionMethodConfirmed blocks an unconfirmed collection method,
 * never relying on the UI simply hiding a button. A feature key with no
 * active restriction, or a platform not in ENFORCED mode, or an entitled
 * landlord (exempt/active/in grace) all pass straight through — see
 * FeatureEntitlementService::isRestricted() for the full decision.
 *
 * Uses User::landlordId() exactly like EnsureCollectionMethodConfirmed, so
 * a manager acting for a landlord is gated by that landlord's own
 * subscription state, never anything of their own (a manager has no
 * subscription to restrict).
 */
class EnsureFeatureNotRestricted
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $featureKey): Response
    {
        $user = Auth::user();
        $landlordId = $user?->landlordId();

        if (! $landlordId || ! app(FeatureEntitlementService::class)->isRestricted($featureKey, $landlordId)) {
            return $next($request);
        }

        $label = FeatureEntitlementService::restrictableFeatures()[$featureKey] ?? 'This feature';

        if ($user->hasRole('landlord')) {
            return redirect()
                ->route('landlord.subscription.index')
                ->with('status', "{$label} requires an active Kats Agencies subscription. Choose a plan below to restore access.");
        }

        return redirect()
            ->route('manager.dashboard')
            ->with('status', "{$label} is unavailable right now because this landlord's Kats Agencies subscription is not active. Ask them to renew under Subscription.");
    }
}
