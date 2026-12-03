<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        // Rent obligations are derived from active tenancies — keep the
        // current period's charges generated ahead of when they're due,
        // rather than relying on a landlord viewing a page to trigger it.
        $schedule->command('rent:generate-charges')->dailyAt('00:05');
        $schedule->command('rent:apply-late-fees')->dailyAt('00:30');

        // Catches an M-Pesa transaction whose callback never arrived at all
        // — the only real reconciliation gap in the whole payment flow.
        // Every five minutes rather than daily: a tenant waiting to find
        // out whether their rent payment went through shouldn't wait a day.
        $schedule->command('mpesa:reconcile-pending')->everyFiveMinutes();

        // G-1A: no provider-side delivery confirmation beyond the
        // synchronous response, so stale claims and resumable billing need
        // a periodic sweep rather than relying on anything to retry itself.
        $schedule->command('notifications:reconcile-sms')->everyFifteenMinutes();

        // G-1B: same stale-claim risk as SMS, minus the billing-resume step
        // — email has no cost dimension to recover.
        $schedule->command('notifications:reconcile-email')->everyFifteenMinutes();

        $schedule->command('notifications:rent-reminders')->dailyAt('07:00');
        $schedule->command('notifications:contract-expiry')->dailyAt('07:15');
        $schedule->command('notifications:renewal-reminders')->dailyAt('07:30');
        $schedule->command('notifications:utility-balance-reminders')->dailyAt('07:45');
        $schedule->command('notifications:water-reading-reminders')->dailyAt('07:50');
        // The spec's chosen initial retrieval date — explicitly
        // Africa/Nairobi regardless of the app's own UTC default, since
        // KPLC's billing cycle is a Kenyan-calendar concept. With no
        // authorised bill-enquiry provider configured (see
        // config('services.kplc')), every run today simply records every
        // account as unavailable — that is correct, not a no-op bug.
        $schedule->command('utilities:retrieve-kplc-bills')->monthlyOn(5, '07:00')->timezone('Africa/Nairobi');
        $schedule->command('tenant-invitations:expire')->hourly();
        $schedule->command('managers:expire-invitations')->hourly();
        $schedule->command('maintenance:generate-recurring-tasks')->dailyAt('06:00');

        // Phase 2 — Communication Centre / Subscription Management. None of
        // these have any effect while the platform sits at its deployment
        // defaults (FREE_ACCESS, no announcement published, no enforcement
        // scheduled) — see SubscriptionService/AnnouncementService for the
        // guards each one relies on.
        $schedule->command('announcements:publish-scheduled')->everyFiveMinutes();
        $schedule->command('subscriptions:expire-overdue')->dailyAt('01:00');
        $schedule->command('subscriptions:enforce-schedule')->dailyAt('01:15');
        $schedule->command('notifications:subscription-reminders')->dailyAt('08:00');
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // Pre-deployment hardening (SA-11): applies to every response,
        // including the M-Pesa callback route — see SecurityHeaders' own
        // docblock for exactly what this does and does not add, and why.
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            'collection.confirmed' => \App\Http\Middleware\EnsureCollectionMethodConfirmed::class,
            'feature.allowed' => \App\Http\Middleware\EnsureFeatureNotRestricted::class,
        ]);

        $middleware->web(append: [
            // Pre-deployment hardening (SA-10): Laravel's own built-in
            // session guard — without it, changing your password (e.g.
            // because you suspect your session was compromised) never
            // invalidated any *other* already-authenticated session for
            // the same user; that session just kept working indefinitely.
            // First, since it only ever acts on a genuine password
            // mismatch (a rare, deliberate event), never on normal
            // requests.
            \Illuminate\Session\Middleware\AuthenticateSession::class,
            \App\Http\Middleware\EnsureAccountIsActive::class,
            \App\Http\Middleware\EnsurePasswordHasBeenChanged::class,
            \App\Http\Middleware\EnsureTenantLandlordIsActive::class,
        ]);

        // Safaricom posts here with no CSRF token or session of ours.
        $middleware->validateCsrfTokens(except: [
            'mpesa/callback/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
