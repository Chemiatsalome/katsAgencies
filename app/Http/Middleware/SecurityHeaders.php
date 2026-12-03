<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pre-deployment hardening (SA-11) — no security-response-headers were set
 * anywhere in the app before this. This adds only the headers that carry no
 * compatibility risk for Livewire, Vite's dev/build assets, or the M-Pesa
 * integration, because none of them restrict *what* can load or run, only
 * how browsers handle already-trusted responses:
 *
 *   - X-Content-Type-Options: stops a browser from MIME-sniffing a response
 *     into a type it wasn't served as (e.g. treating an uploaded file as
 *     HTML/JS). Pairs with DocumentDownloadController already forcing
 *     downloads rather than inline rendering.
 *   - X-Frame-Options: this app is never legitimately embedded in another
 *     site's frame (confirmed no <iframe> usage anywhere in resources/views
 *     — that's always something embedding *into* this app via a link/
 *     webhook, not the reverse), so basic clickjacking protection is safe.
 *   - Referrer-Policy: reduces how much of this app's own URLs (which can
 *     contain IDs) leak to third-party destinations via the Referer header.
 *
 * Deliberately NOT included here:
 *   - Content-Security-Policy: the task's own instruction is explicit —
 *     "Do not introduce a restrictive CSP without checking compatibility
 *     with Livewire, Vite, payment integrations." Livewire's inline
 *     wire:* attribute handlers, Vite's dev-server HMR websocket, and
 *     Alpine's inline expressions all need careful, tested CSP directives
 *     (script-src, connect-src, style-src) that can't be verified safe from
 *     a code read alone — this needs to be built and tested against a
 *     running instance of the app, not guessed at here. Recommended as a
 *     follow-up with a report-only rollout first.
 *   - Strict-Transport-Security (HSTS): correct only once HTTPS is already
 *     fully and permanently enforced in production (mixed-content or an
 *     HTTP fallback during cutover would lock browsers out of the site for
 *     the max-age duration with no way back). That's a production-server/
 *     load-balancer concern to confirm first, not something to force on
 *     from application middleware before deployment.
 */
class SecurityHeaders
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        return $response;
    }
}
