<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

// Publicly accessible (no auth) — a landlord must be able to open these
// from the registration page's and the Add Property wizard's own
// acceptance checkboxes before they've necessarily done anything else on
// the platform that session.
Route::get('terms/property-listing', function () {
    return view('legal.document', [
        'title' => 'Terms and Conditions',
        'document' => \App\Models\LegalDocument::current(\App\Models\LegalDocument::TYPE_TERMS),
    ]);
})->name('terms.property-listing');

// No Privacy Policy content exists yet (see the final report) — this
// route exists so every link to it resolves to a real, honest "not yet
// published" page instead of a 404, not to stand in as the policy itself.
Route::get('privacy-policy', function () {
    return view('legal.document', [
        'title' => 'Privacy Policy',
        'document' => \App\Models\LegalDocument::current(\App\Models\LegalDocument::TYPE_PRIVACY_POLICY),
    ]);
})->name('privacy-policy');

Route::get('dashboard', function () {
    $user = Auth::user();

    return match (true) {
        $user->hasRole('admin') => redirect()->route('admin.dashboard'),
        $user->hasRole('landlord') => redirect()->route('landlord.dashboard'),
        $user->hasRole('manager') => redirect()->route('manager.dashboard'),
        $user->hasRole('tenant') => redirect()->route('tenant.dashboard'),
        default => abort(403),
    };
})->middleware(['auth', 'verified'])->name('dashboard');

Route::get('profile', \App\Livewire\Profile\Index::class)
    ->middleware(['auth'])
    ->name('profile');

// Every Document (ID scans, signed leases, payout evidence, ...) is served
// only through here — DocumentDownloadController re-checks DocumentPolicy on
// every request, instead of the old direct public-disk URL that stayed
// valid forever for anyone who ever obtained it.
Route::get('documents/{document}', [\App\Http\Controllers\DocumentDownloadController::class, 'show'])
    ->middleware(['auth'])
    ->name('documents.show');

Route::view('pending-approval', 'pending-approval')
    ->middleware(['auth'])
    ->name('pending-approval');

// Public tenant self-registration entry point — no auth required to view the
// invitation, the component itself handles both new-account and
// already-logged-in-tenant acceptance paths.
Route::get('invite/{token}', \App\Livewire\TenantInvitations\Accept::class)->name('invitations.accept');

// Public manager self-registration entry point, mirroring the tenant
// invitation flow above — the landlord already knows who this person is, so
// this only ever sets a password, nothing else is editable here.
Route::get('invite/manager/{token}', \App\Livewire\ManagerInvitations\Accept::class)->name('manager-invitations.accept');

// Public portal-access entry point for a tenant who already has an active
// tenancy (e.g. imported from a spreadsheet) — distinct from invite/{token}
// above, which always creates a brand-new tenancy and requires a vacant
// unit. This only ever attaches a login to the existing Tenant record.
Route::get('tenant-portal-invite/{token}', \App\Livewire\TenantPortalInvites\Accept::class)->name('tenant-portal-invite.accept');

// Public webhook Safaricom calls with the result of an STK push — no session,
// no auth, and must stay outside CSRF protection (see bootstrap/app.php). The
// {token} segment is the shared secret from MPESA_CALLBACK_SECRET, checked
// inside the controller — this URL is only ever handed to Safaricom once, as
// a whole, so it doubles as the endpoint's only real access control.
Route::post('mpesa/callback/{token}', [\App\Http\Controllers\MpesaCallbackController::class, 'handle'])->name('mpesa.callback');

// Kats Agencies platform administration: manages landlords and the platform itself,
// not individual properties/tenants/rent (that is the Landlord module's job).
Route::middleware(['auth', 'role:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('dashboard', \App\Livewire\Admin\Dashboard::class)->name('dashboard');

    Route::get('landlords', \App\Livewire\Admin\Landlords\Index::class)->name('landlords.index');
    Route::get('landlords/applications', \App\Livewire\Admin\Landlords\Applications::class)->name('landlords.applications');
    Route::get('landlords/properties', \App\Livewire\Admin\Landlords\Properties::class)->name('landlords.properties');
    Route::get('landlords/activity', \App\Livewire\Admin\Landlords\Activity::class)->name('landlords.activity');
    Route::get('landlords/{landlord}', \App\Livewire\Admin\Landlords\Show::class)->name('landlords.show');

    Route::get('platform/overview', \App\Livewire\Admin\Platform\Overview::class)->name('platform.overview');
    Route::get('platform/occupancy', \App\Livewire\Admin\Platform\Occupancy::class)->name('platform.occupancy');

    Route::get('notifications', \App\Livewire\Admin\Notifications\Index::class)->name('notifications.index');

    Route::get('reports/platform', \App\Livewire\Admin\Reports\Platform::class)->name('reports.platform');
    Route::get('reports/landlord', \App\Livewire\Admin\Reports\LandlordReport::class)->name('reports.landlord');

    Route::get('payments', \App\Livewire\Admin\Payments\Index::class)->name('payments.index');

    Route::get('sms-wallets', \App\Livewire\Admin\SmsWallets\Index::class)->name('sms-wallets.index');
    Route::get('support-tickets', \App\Livewire\Admin\SupportTickets\Index::class)->name('support-tickets.index');

    Route::get('users', \App\Livewire\Admin\Users\Index::class)->name('users.index');
    Route::get('permissions', \App\Livewire\Admin\Permissions\Index::class)->name('permissions.index');
    Route::get('settings', \App\Livewire\Admin\Settings\Index::class)->name('settings.index');
    Route::get('audit-logs', \App\Livewire\Admin\AuditLogs\Index::class)->name('audit-logs.index');

    // Phase 2 — Communication Centre and Subscription Management.
    Route::get('announcements', \App\Livewire\Admin\Announcements\Index::class)->name('announcements.index');
    Route::get('announcements/{announcement}', \App\Livewire\Admin\Announcements\Show::class)->name('announcements.show');
    Route::get('subscriptions', \App\Livewire\Admin\Subscriptions\Index::class)->name('subscriptions.index');
});

Route::middleware(['auth', 'role:landlord'])->prefix('landlord')->name('landlord.')->group(function () {
    Route::get('dashboard', \App\Livewire\Landlord\Dashboard::class)->name('dashboard');
    Route::get('sms-wallet', \App\Livewire\Landlord\SmsWallet::class)->name('sms-wallet.index')->middleware('collection.confirmed');

    // Phase 2 — never gated behind feature.allowed or collection.confirmed:
    // a landlord must always be able to reach their own subscription page,
    // even while fully restricted (see FeatureEntitlementService's "never
    // restricted" essentials: subscription renewal is one of them).
    Route::get('subscription', \App\Livewire\Landlord\Subscription\Index::class)->name('subscription.index');
    Route::get('announcements', \App\Livewire\Landlord\Announcements\Index::class)->name('announcements.index');
});

Route::middleware(['auth', 'role:manager'])->prefix('manager')->name('manager.')->group(function () {
    Route::get('dashboard', \App\Livewire\Manager\Dashboard::class)->name('dashboard');
});

// Property/tenant/rent management is the Landlord's day-to-day domain — a
// Manager/Agent the landlord has delegated to operates in this exact same
// route tree (per-page property/permission scoping happens inside each
// component, not at this gate) rather than a duplicate set of routes.
Route::middleware(['auth', 'role:landlord|manager'])->prefix('manage')->name('manage.')->group(function () {
    // My Properties — gated the same as Rent & Finance below. The
    // onboarding banner's own copy ("Before you start managing your
    // properties...") only means something if property management
    // actually waits for it.
    Route::middleware('collection.confirmed')->group(function () {
        Route::get('properties', \App\Livewire\Properties\Index::class)->name('properties.index');
        Route::get('properties/create', \App\Livewire\Properties\Wizard::class)->name('properties.create')->middleware('feature.allowed:properties.add');
        Route::get('properties/import', \App\Livewire\Properties\Import::class)->name('properties.import')->middleware('feature.allowed:properties.add');
        Route::get('properties/{property}', \App\Livewire\Properties\Show::class)->name('properties.show');
        Route::get('properties/{property}/edit', \App\Livewire\Properties\Form::class)->name('properties.edit');

        Route::get('properties/{property}/blocks', \App\Livewire\Blocks\Index::class)->name('blocks.index');
        Route::get('properties/{property}/blocks/create', \App\Livewire\Blocks\Form::class)->name('blocks.create');
        Route::get('blocks/{block}/edit', \App\Livewire\Blocks\Form::class)->name('blocks.edit');

        Route::get('units', \App\Livewire\Units\Index::class)->name('units.index');
        Route::get('blocks/{block}/houses', \App\Livewire\Houses\Index::class)->name('houses.index');
        Route::get('blocks/{block}/houses/create', \App\Livewire\Houses\Form::class)->name('houses.create');
        Route::get('houses/{house}', \App\Livewire\Houses\Show::class)->name('houses.show');
        Route::get('houses/{house}/edit', \App\Livewire\Houses\Form::class)->name('houses.edit');

        Route::get('occupancy', \App\Livewire\Occupancy\Index::class)->name('occupancy.index');
        Route::get('vacancies', \App\Livewire\Vacancies\Index::class)->name('vacancies.index');
    });

    // Utilities (Phase 2) — not gated by collection.confirmed: electricity/
    // water tracking never depends on how rent itself gets collected (see
    // that middleware's own docblock). Also not gated by feature.allowed:
    // viewing existing accounts/history must stay available to every tier
    // (historical utility records are essential, not premium).
    // utilities.manage (Starter+) is enforced inline, only on the actual
    // management actions — see Utilities\Index::assertUtilitiesManagementAllowed().
    Route::get('utilities', \App\Livewire\Utilities\Index::class)->name('utilities.index');

    // Tenancy
    Route::get('tenants', \App\Livewire\Tenants\Index::class)->name('tenants.index');
    Route::get('tenants/import', \App\Livewire\Tenants\Import::class)->name('tenants.import')->middleware('feature.allowed:tenants.onboard');
    Route::get('tenants/create', \App\Livewire\Tenants\Form::class)->name('tenants.create')->middleware('feature.allowed:tenants.onboard');
    Route::get('tenants/{tenant}', \App\Livewire\Tenants\Show::class)->name('tenants.show');
    Route::get('tenants/{tenant}/edit', \App\Livewire\Tenants\Form::class)->name('tenants.edit');

    Route::get('tenancies', \App\Livewire\Tenancies\Index::class)->name('tenancies.index');
    Route::get('tenancies/create', \App\Livewire\Tenancies\Form::class)->name('tenancies.create')->middleware('feature.allowed:tenants.onboard');
    Route::get('tenancies/{tenancy}', \App\Livewire\Tenancies\Show::class)->name('tenancies.show');

    // The landlord-facing counterpart to Admin\Payments\Index, scoped to one
    // stuck M-Pesa transaction — only ever reached via the notification
    // link raised for it (see AppNotification::actionUrl()), never a page a
    // landlord browses to directly.
    Route::get('mpesa-investigations/{transaction}', \App\Livewire\Tenancies\MpesaInvestigation::class)->name('mpesa-investigations.show');

    // Portfolio-wide contract tracking — who's signed, who hasn't, and the
    // full version/signing history behind each tenancy's current contract.
    // Distinct from Tenancies\Show's own Contract panel (one tenancy at a
    // time) and from Documents\Index (every document type) — this is the
    // single place that answers "where do things stand across everyone".
    Route::get('contracts', \App\Livewire\Contracts\Index::class)->name('contracts.index');

    Route::get('contract-templates', \App\Livewire\ContractTemplates\Index::class)->name('contract-templates.index')->middleware('feature.allowed:contracts.templates');
    Route::get('contract-templates/create', \App\Livewire\ContractTemplates\Form::class)->name('contract-templates.create')->middleware('feature.allowed:contracts.templates');
    Route::get('contract-templates/{template}/edit', \App\Livewire\ContractTemplates\Form::class)->name('contract-templates.edit')->middleware('feature.allowed:contracts.templates');

    Route::get('tenant-invitations', \App\Livewire\TenantInvitations\Index::class)->name('tenant-invitations.index');
    Route::get('tenant-invitations/create', \App\Livewire\TenantInvitations\Create::class)->name('tenant-invitations.create')->middleware('feature.allowed:tenants.onboard');

    Route::get('applications', \App\Livewire\Applications\Index::class)->name('applications.index');
    Route::get('applications/create', \App\Livewire\Applications\Form::class)->name('applications.create');
    Route::get('applications/{application}', \App\Livewire\Applications\Show::class)->name('applications.show');

    // Rent & Finance — collection-method-dependent pages only (see
    // EnsureCollectionMethodConfirmed's own docblock for why
    // expenses/income, the landlord's own cost tracking, stay out of this
    // group).
    Route::middleware('collection.confirmed')->group(function () {
        Route::get('rent-charges', \App\Livewire\RentCharges\Index::class)->name('rent-charges.index');
        Route::get('rent-charges/historical-review', \App\Livewire\RentCharges\HistoricalReview::class)->name('rent-charges.historical-review');
        Route::get('arrears', \App\Livewire\Arrears\Index::class)->name('arrears.index');
        Route::get('deposits', \App\Livewire\Deposits\Index::class)->name('deposits.index');
        Route::get('finance/overview', \App\Livewire\Finance\Overview::class)->name('finance.overview');
        Route::get('payments', \App\Livewire\Landlord\Payments\Index::class)->name('payments.index');
        // Not gated by feature.allowed:reports.advanced — this page's
        // basic report types stay universal; only the advanced ones are
        // gated internally (see Reports\Index::ADVANCED_TYPES).
        Route::get('reports', \App\Livewire\Reports\Index::class)->name('reports.index');
    });

    Route::get('expenses', \App\Livewire\Expenses\Index::class)->name('expenses.index');
    Route::get('expenses/create', \App\Livewire\Expenses\Form::class)->name('expenses.create');
    Route::get('expenses/{expense}/edit', \App\Livewire\Expenses\Form::class)->name('expenses.edit');
    Route::get('income', \App\Livewire\Income\Index::class)->name('income.index');
    Route::get('income/create', \App\Livewire\Income\Form::class)->name('income.create');
    Route::get('income/{income}/edit', \App\Livewire\Income\Form::class)->name('income.edit');

    // Maintenance
    // Not gated by feature.allowed: this page's default Requests tab is
    // essential (tenant-submitted maintenance complaints), never a
    // premium capability. maintenance.work_orders (Starter+) is enforced
    // inline, only on the actual work-order-creating actions — see
    // Maintenance\Index::createTask()/convertToTask().
    Route::get('maintenance', \App\Livewire\Maintenance\Index::class)->name('maintenance.index');
    Route::get('maintenance/schedules', \App\Livewire\Maintenance\Schedules\Index::class)->name('maintenance.schedules.index')->middleware('feature.allowed:maintenance.preventive_schedules');
    Route::get('maintenance/schedules/create', \App\Livewire\Maintenance\Schedules\Form::class)->name('maintenance.schedules.create')->middleware('feature.allowed:maintenance.preventive_schedules');
    Route::get('maintenance/schedules/{schedule}/edit', \App\Livewire\Maintenance\Schedules\Form::class)->name('maintenance.schedules.edit')->middleware('feature.allowed:maintenance.preventive_schedules');

    // Communication
    Route::get('notifications', \App\Livewire\Notifications\Index::class)->name('notifications.index');
    Route::get('messages', \App\Livewire\Messages\Index::class)->name('messages.index');

    // Documents
    Route::get('documents', \App\Livewire\Documents\Index::class)->name('documents.index');

    // Analytics
    Route::get('analytics/performance', \App\Livewire\Analytics\Performance::class)->name('analytics.performance')->middleware('feature.allowed:analytics.advanced');

    // Address autocomplete (Add/Edit Property) — proxied server-side so the
    // LocationIQ key never reaches the browser. Throttled independently of
    // the default rate limit: a 5,000/day free-tier key is easy to burn
    // through from a single careless typeahead session otherwise.
    Route::get('geocoding/autocomplete', [\App\Http\Controllers\GeocodingController::class, 'autocomplete'])
        ->middleware('throttle:30,1')
        ->name('geocoding.autocomplete');
});

// Manager delegation and account-wide Settings are landlord-only capabilities
// — kept in their own route group (same "manage" prefix/name, stricter
// middleware) rather than inside the group above, so a manager can never
// manage other managers or reach the landlord's own payout/finance/renewal
// configuration. There's no permission toggle for Settings at all (unlike
// the delegable groups in PermissionSeeder) — a landlord can't grant it even
// by mistake.
Route::middleware(['auth', 'role:landlord'])->prefix('manage')->name('manage.')->group(function () {
    // Settings
    Route::get('settings', \App\Livewire\Settings\Index::class)->name('settings.index');
    Route::get('settings/daraja-guide', \App\Livewire\Settings\DarajaGuide::class)->name('settings.daraja-guide');
    Route::get('support', \App\Livewire\Support\Index::class)->name('support.index');

    // Landlord-only, like every other Finance-group page (see PermissionSeeder) — never delegable to a manager.
    Route::get('tax', \App\Livewire\Tax\Index::class)->name('tax.index')->middleware('feature.allowed:tax_reporting.access');

    Route::middleware('collection.confirmed')->group(function () {
        Route::get('managers', \App\Livewire\Managers\Index::class)->name('managers.index');
        Route::get('managers/create', \App\Livewire\Managers\Form::class)->name('managers.create');
        Route::get('managers/{manager}/edit', \App\Livewire\Managers\Form::class)->name('managers.edit');
        Route::get('managers/{manager}/activity', \App\Livewire\Managers\Activity::class)->name('managers.activity');
    });
});

Route::middleware(['auth', 'role:tenant'])->prefix('tenant')->name('tenant.')->group(function () {
    Route::get('dashboard', \App\Livewire\Tenant\Dashboard::class)->name('dashboard');
    Route::get('rent', \App\Livewire\Tenant\Rent::class)->name('rent');
    Route::get('pay', \App\Livewire\Tenant\PayRent::class)->name('pay');
    Route::get('payments', \App\Livewire\Tenant\Payments::class)->name('payments');
    Route::get('statements', \App\Livewire\Tenant\Statements::class)->name('statements');
    Route::get('tenancy', \App\Livewire\Tenant\MyTenancy::class)->name('tenancy');
    Route::get('deposit', \App\Livewire\Tenant\Deposit::class)->name('deposit');
    Route::get('deposit/pay', \App\Livewire\Tenant\PayDeposit::class)->name('deposit.pay');
    Route::get('contract', \App\Livewire\Tenant\Contract::class)->name('contract');

    Route::get('maintenance', \App\Livewire\Tenant\Maintenance\Index::class)->name('maintenance.index');
    Route::get('maintenance/create', \App\Livewire\Tenant\Maintenance\Create::class)->name('maintenance.create');
    Route::get('maintenance/{complaint}', \App\Livewire\Tenant\Maintenance\Show::class)->name('maintenance.show');

    Route::get('notifications', \App\Livewire\Tenant\Notifications\Index::class)->name('notifications.index');
    Route::get('announcements', \App\Livewire\Tenant\Announcements\Index::class)->name('announcements.index');

    Route::get('utilities', \App\Livewire\Tenant\Utilities\Index::class)->name('utilities');

    Route::get('profile', \App\Livewire\Tenant\Profile::class)->name('profile');

    // Reachable even while EnsureTenantLandlordIsActive is otherwise
    // redirecting every other tenant page — see that middleware's
    // docblock. Deliberately not inside the same auth/role check as a
    // special case: it's the identical ['auth', 'role:tenant'] this whole
    // group already uses.
    Route::get('account-restricted', \App\Livewire\Tenant\AccountRestricted::class)->name('account-restricted');
});

require __DIR__.'/auth.php';
