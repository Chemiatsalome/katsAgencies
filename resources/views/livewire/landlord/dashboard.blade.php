
<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-charcoal leading-tight">
            My Portfolio
        </h2>
    </x-slot>

    <div class="mx-auto max-w-7xl space-y-6 p-4 sm:p-6">

        {{-- Welcome banner --}}
        <x-page-banner
            image="dashboard-hero.jpg"
            eyebrow="Landlord Dashboard"
            :title="(now()->hour < 12 ? 'Good morning' : (now()->hour < 17 ? 'Good afternoon' : 'Good evening')) . ', ' . explode(' ', auth()->user()->name)[0]"
            subtitle="Here's how your properties are performing."
        >
            <x-slot name="action">
                <a href="{{ route('manage.properties.create') }}"
                   wire:navigate
                   class="inline-flex items-center gap-2 rounded-xl bg-white px-5 py-3 text-sm font-semibold text-charcoal shadow-sm transition hover:bg-navy-light">
                    <span class="text-lg leading-none">+</span>
                    Add Property
                </a>
            </x-slot>
        </x-page-banner>

        {{-- Profile completion notice --}}
        @if ($profileIncomplete)
            <div class="flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50 p-4">
                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-700">
                    <x-nav-icon name="profile" class="h-5 w-5" />
                </div>

                <div class="min-w-0 flex-1">
                    <h3 class="font-semibold text-charcoal">
                        Complete your landlord profile
                    </h3>
                    <p class="mt-1 text-sm leading-6 text-brand-slate">
                        Missing: {{ implode(' and ', $missingProfileFields) }}.
                    </p>
                    <a href="{{ route('profile') }}"
                       wire:navigate
                       class="mt-2 inline-flex text-sm font-semibold text-amber-800 hover:underline">
                        Complete profile →
                    </a>
                </div>
            </div>
        @endif

        {{-- Payment-method onboarding notice — mandatory, not dismissible,
             deliberately the loudest thing on this page short of the hero
             banner. Stays until the landlord explicitly confirms a
             collection method (see Settings → How You Collect Rent);
             enforced again at the route level by
             EnsureCollectionMethodConfirmed — which now also gates
             property and team management, not just rent pages — so this
             banner is never the only thing standing in the way. --}}
        @unless ($collectionMethodConfirmed)
            <div class="flex items-start gap-4 rounded-2xl border-2 border-red-300 bg-red-50 p-5 shadow-sm">
                <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-red-600 text-white">
                    <x-nav-icon name="warning" class="h-6 w-6" />
                </div>

                <div class="min-w-0 flex-1">
                    <h3 class="text-lg font-bold text-red-900">
                        Set up your rent collection preferences
                    </h3>
                    <div class="mt-1 text-sm leading-6 text-red-800 space-y-2">
                        <p>Choose how you would like to receive and manage rent payments from your tenants.</p>
                        <ul class="list-disc pl-5 space-y-1">
                            <li><span class="font-semibold">Direct M-Pesa Payments:</span> Connect your own M-Pesa account to receive rent payments directly from your tenants and track transactions through Kats Agencies.</li>
                            <li><span class="font-semibold">Manual Payment Tracking:</span> Continue receiving rent through your preferred payment methods and record payments manually in Kats Agencies.</li>
                        </ul>
                        <p>Your rental income remains under your control. Kats Agencies does not collect or hold rent payments on your behalf.</p>
                    </div>
                    <a href="{{ route('manage.settings.index', ['tab' => 'payout']) }}"
                       wire:navigate
                       class="mt-3 inline-flex items-center gap-2 rounded-xl bg-red-600 px-4 py-2.5 text-sm font-bold text-white shadow-sm transition hover:bg-red-700">
                        Configure Rent Collection →
                    </a>
                </div>
            </div>
        @endunless

        {{-- Phase 2: dashboard-banner announcements — never shown unless an
             admin has explicitly flagged one is_dashboard_banner and
             published it; nothing here appears out of the box. --}}
        @foreach ($bannerAnnouncements as $announcement)
            <div class="flex items-start gap-3 rounded-2xl border border-navy/20 bg-navy-light/40 p-4">
                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-navy-light text-navy">
                    <x-nav-icon name="notifications" class="h-5 w-5" />
                </div>
                <div class="min-w-0 flex-1">
                    <h3 class="font-semibold text-charcoal">{{ $announcement->title }}</h3>
                    <div class="mt-1 text-sm leading-6 text-brand-slate">{!! $announcement->body !!}</div>
                    <div class="mt-2 flex items-center gap-3">
                        <a href="{{ route('landlord.announcements.index') }}" wire:navigate class="text-sm font-semibold text-teal hover:underline">View all announcements →</a>
                        <button wire:click="dismissBannerAnnouncement({{ $announcement->id }})" class="text-sm font-semibold text-brand-slate hover:underline">
                            {{ $announcement->requires_acknowledgement ? 'Acknowledge' : 'Dismiss' }}
                        </button>
                    </div>
                </div>
            </div>
        @endforeach

        {{-- Phase 2: upcoming subscription enforcement notice — only ever
             appears once the platform is actually in NOTICE_PERIOD mode
             with a real enforcement date scheduled; never a payment demand
             or alarming warning (see item 7). --}}
        @if ($subscriptionMode === 'NOTICE_PERIOD' && $subscriptionEnforcementDate)
            <div class="flex items-start gap-3 rounded-2xl border border-navy/20 bg-white p-4 shadow-sm">
                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-navy-light text-navy">
                    <x-nav-icon name="finance" class="h-5 w-5" />
                </div>
                <div class="min-w-0 flex-1">
                    <h3 class="font-semibold text-charcoal">Subscriptions are coming to Kats Agencies</h3>
                    <p class="mt-1 text-sm leading-6 text-brand-slate">
                        Starting {{ $subscriptionEnforcementDate->format('d F Y') }}, continuing to use some features will require an active subscription.
                        You have full access until then.
                    </p>
                    <a href="{{ route('landlord.subscription.index') }}" wire:navigate class="mt-2 inline-flex text-sm font-semibold text-teal hover:underline">
                        View plans and pricing →
                    </a>
                </div>
            </div>
        @endif

        {{-- Financial overview --}}
        <section class="overflow-hidden rounded-2xl border border-brand-border bg-white shadow-sm">

            <div class="flex flex-col gap-4 border-b border-brand-border p-5 sm:p-6 lg:flex-row lg:items-end lg:justify-between">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-widest text-navy">
                        Financial overview
                    </p>
                    <h2 class="mt-1 text-xl font-bold tracking-tight text-charcoal">
                        Rent at a glance
                    </h2>
                    <p class="mt-1 text-sm text-brand-slate">
                        {{ match ($period) {
                            'this_month' => 'This month',
                            'last_month' => 'Last month',
                            'last_3_months' => 'Last 3 months',
                            'this_year' => 'This year',
                            'custom' => 'Custom date range',
                            default => 'Selected period',
                        } }}
                    </p>
                </div>

                <div class="flex flex-col gap-3 sm:flex-row">
                    <select aria-label="Filter by property"
                            wire:model.live="propertyId"
                            class="w-full rounded-xl border-brand-border bg-offwhite text-sm text-charcoal focus:border-navy focus:ring-navy sm:min-w-44">
                        <option value="all">All properties</option>
                        @foreach ($properties as $property)
                            <option value="{{ $property->id }}">{{ $property->name }}</option>
                        @endforeach
                    </select>

                    <select aria-label="Reporting period"
                            wire:model.live="period"
                            class="w-full rounded-xl border-brand-border bg-offwhite text-sm text-charcoal focus:border-navy focus:ring-navy sm:min-w-40">
                        <option value="this_month">This month</option>
                        <option value="last_month">Last month</option>
                        <option value="last_3_months">Last 3 months</option>
                        <option value="this_year">This year</option>
                        <option value="custom">Custom range</option>
                    </select>
                </div>
            </div>

            @if ($period === 'custom')
                <div class="flex flex-wrap items-center gap-3 border-b border-brand-border bg-offwhite p-4">
                    <div class="flex items-center gap-2">
                        <label for="custom-from" class="text-sm text-brand-slate">From</label>
                        <input id="custom-from"
                               type="date"
                               wire:model.live="customFrom"
                               class="rounded-xl border-brand-border bg-white text-sm focus:border-navy focus:ring-navy" />
                    </div>

                    <div class="flex items-center gap-2">
                        <label for="custom-to" class="text-sm text-brand-slate">To</label>
                        <input id="custom-to"
                               type="date"
                               wire:model.live="customTo"
                               class="rounded-xl border-brand-border bg-white text-sm focus:border-navy focus:ring-navy" />
                    </div>
                </div>
            @endif

            <div class="p-5 sm:p-6">

                {{-- Primary financial figures --}}
                <div class="grid grid-cols-1 gap-4 md:grid-cols-3">

                    {{-- Rent collected --}}
                    <a href="{{ route('manage.finance.overview') }}"
                    wire:navigate
                    class="group block rounded-2xl border border-navy/15 bg-navy-light p-5 text-charcoal transition hover:border-navy/30 hover:bg-navy-light/70">
                        <div class="flex items-center justify-between gap-3">
                            <div class="flex items-center gap-2 text-sm font-medium text-navy">
                                <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-white text-navy">
                                    <x-nav-icon name="rent" class="h-4 w-4" />
                                </span>
                                Rent collected
                            </div>

                            <span class="text-navy transition group-hover:translate-x-1">→</span>
                        </div>

                        <p class="mt-5 text-2xl font-bold tracking-tight text-charcoal sm:text-3xl">
                            KSh {{ number_format((float) ($collected ?? 0)) }}
                        </p>

                        <p class="mt-2 text-xs text-brand-slate">
                            Payments received in the selected period
                        </p>

                        <p class="mt-3 text-xs font-semibold text-navy">
                            View financial overview →
                        </p>
                    </a>
                    {{-- Expected rent --}}
                    <a href="{{ route('manage.rent-charges.index') }}"
                       wire:navigate
                       class="group rounded-2xl border border-brand-border bg-offwhite p-5 transition hover:border-navy/20 hover:bg-white">
                        <div class="flex items-center justify-between gap-3">
                            <div class="flex items-center gap-2 text-sm font-medium text-charcoal">
                                <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-white text-brand-slate">
                                    <x-nav-icon name="calendar" class="h-4 w-4" />
                                </span>
                                Expected rent
                            </div>
                            <span class="text-brand-slate transition group-hover:translate-x-1">→</span>
                        </div>
                        <p class="mt-5 text-2xl font-bold tracking-tight text-charcoal sm:text-3xl">
                            KSh {{ number_format($expected) }}
                        </p>
                        <p class="mt-2 text-xs text-brand-slate">
                            Rent expected in this period
                        </p>
                        <p class="mt-3 text-xs font-semibold text-brand-slate">
                            View rent charges →
                        </p>
                    </a>

                    {{-- Outstanding rent --}}
                    <a href="{{ route('manage.arrears.index') }}"
                       wire:navigate
                       class="group rounded-2xl border border-amber-200 bg-amber-50/70 p-5 transition hover:border-amber-300 hover:bg-amber-50">
                        <div class="flex items-center justify-between gap-3">
                            <div class="flex items-center gap-2 text-sm font-medium text-amber-800">
                                <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-white text-amber-700">
                                    <x-nav-icon name="arrears" class="h-4 w-4" />
                                </span>
                                Outstanding rent
                            </div>
                            <span class="text-amber-700 transition group-hover:translate-x-1">→</span>
                        </div>
                        <p class="mt-5 text-2xl font-bold tracking-tight {{ $outstanding > 0 ? 'text-red-700' : 'text-charcoal' }} sm:text-3xl">
                            KSh {{ number_format($outstanding) }}
                        </p>
                        <p class="mt-2 text-xs text-brand-slate">
                            Rent still to be collected
                        </p>
                        <p class="mt-3 text-xs font-semibold text-amber-800">
                            View arrears →
                        </p>
                    </a>

                </div>

                {{-- Secondary financial figures --}}
                <div class="mt-5 grid grid-cols-1 divide-y divide-brand-border rounded-2xl border border-brand-border sm:grid-cols-3 sm:divide-x sm:divide-y-0">

                    <div class="flex items-center justify-between gap-3 p-4">
                        <div>
                            <p class="text-sm text-brand-slate">Expenses</p>
                            <p class="mt-1 text-lg font-bold text-charcoal">
                                KSh {{ number_format($expenses) }}
                            </p>
                        </div>
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-offwhite text-brand-slate">
                            <x-nav-icon name="expenses" class="h-4 w-4" />
                        </span>
                    </div>

                    <div class="flex items-center justify-between gap-3 p-4">
                        <div>
                            <p class="text-sm text-brand-slate">Net income</p>
                            <p class="mt-1 text-lg font-bold {{ $netIncome >= 0 ? 'text-emerald-700' : 'text-red-700' }}">
                                KSh {{ number_format($netIncome) }}
                            </p>
                        </div>
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl {{ $netIncome >= 0 ? 'bg-emerald-50 text-emerald-700' : 'bg-red-50 text-red-700' }}">
                            <x-nav-icon name="reports" class="h-4 w-4" />
                        </span>
                    </div>

                    @if ($lateFeesEnabled)
                        <div class="flex items-center justify-between gap-3 p-4">
                            <div>
                                <p class="text-sm text-brand-slate">Late fees</p>
                                <p class="mt-1 text-lg font-bold text-charcoal">
                                    KSh {{ number_format($lateFeesThisMonth) }}
                                </p>
                            </div>
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-700">
                                <x-nav-icon name="warning" class="h-4 w-4" />
                            </span>
                        </div>
                    @endif

                </div>

                <div class="mt-4 flex justify-end">
                    <a href="{{ route('manage.finance.overview') }}"
                       wire:navigate
                       class="inline-flex items-center gap-2 text-sm font-semibold text-navy transition hover:text-navy-dark">
                        Financial details →
                    </a>
                </div>
            </div>
        </section>

        {{-- Action centre --}}
        <section class="overflow-hidden rounded-2xl border border-brand-border bg-white shadow-sm">
            <div class="flex items-center justify-between gap-4 border-b border-brand-border p-5 sm:p-6">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-widest text-amber-700">
                        Action centre
                    </p>
                    <h2 class="mt-1 text-xl font-bold tracking-tight text-charcoal">
                        Needs your attention
                    </h2>
                    <p class="mt-1 text-sm text-brand-slate">
                        Priority items across your portfolio.
                    </p>
                </div>

                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-700">
                    <x-nav-icon name="warning" class="h-5 w-5" />
                </span>
            </div>

            <div class="divide-y divide-brand-border">

                @if ($emergencyMaintenance > 0)
                    <a href="{{ route('manage.maintenance.index', ['tab' => 'scheduled']) }}"
                       wire:navigate
                       class="flex items-center justify-between gap-3 border-l-4 border-red-500 bg-red-50/60 px-4 py-4 transition hover:bg-red-50 sm:px-5">
                        <div class="flex items-start gap-3">
                            <span class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-red-100 text-red-700">
                                <x-nav-icon name="maintenance" class="h-4 w-4" />
                            </span>
                            <div>
                                <p class="font-semibold text-red-900">Emergency maintenance</p>
                                <p class="mt-1 text-sm text-red-800">
                                    {{ $emergencyMaintenance }} emergency maintenance {{ $emergencyMaintenance === 1 ? 'request needs' : 'requests need' }} attention.
                                </p>
                            </div>
                        </div>
                        <span class="shrink-0 text-sm font-semibold text-red-800">Review →</span>
                    </a>
                @endif

                @if ($overdueCount > 0)
                    <a href="{{ route('manage.arrears.index') }}"
                       wire:navigate
                       class="flex items-center justify-between gap-3 px-4 py-4 transition hover:bg-red-50/50 sm:px-5">
                        <div class="flex items-start gap-3">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-red-50 text-red-700">
                                <x-nav-icon name="arrears" class="h-4 w-4" />
                            </span>
                            <div>
                                <p class="font-semibold text-charcoal">Overdue rent</p>
                                <p class="mt-1 text-sm text-brand-slate">
                                    {{ $overdueCount }} {{ $overdueCount === 1 ? 'tenant has' : 'tenants have' }} overdue rent — KSh {{ number_format($overdueAmount) }}.
                                </p>
                            </div>
                        </div>
                        <span class="shrink-0 text-sm font-semibold text-navy">Review →</span>
                    </a>
                @endif

                @if ($depositOutstandingCount > 0)
                    <a href="{{ route('manage.deposits.index', ['status' => 'outstanding']) }}"
                       wire:navigate
                       class="flex items-center justify-between gap-3 px-4 py-4 transition hover:bg-amber-50/50 sm:px-5">
                        <div class="flex items-start gap-3">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-700">
                                <x-nav-icon name="deposits" class="h-4 w-4" />
                            </span>
                            <div>
                                <p class="font-semibold text-charcoal">Outstanding deposits</p>
                                <p class="mt-1 text-sm text-brand-slate">
                                    {{ $depositOutstandingCount }} incomplete security {{ $depositOutstandingCount === 1 ? 'deposit' : 'deposits' }} — KSh {{ number_format($depositOutstandingTotal, 2) }}.
                                </p>
                            </div>
                        </div>
                        <span class="shrink-0 text-sm font-semibold text-navy">Review →</span>
                    </a>
                @endif

                @if ($dueSoonCount > 0)
                    <a href="{{ route('manage.rent-charges.index') }}"
                       wire:navigate
                       class="flex items-center justify-between gap-3 px-4 py-4 transition hover:bg-amber-50/50 sm:px-5">
                        <div class="flex items-start gap-3">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-700">
                                <x-nav-icon name="calendar" class="h-4 w-4" />
                            </span>
                            <div>
                                <p class="font-semibold text-charcoal">Rent due soon</p>
                                <p class="mt-1 text-sm text-brand-slate">
                                    Rent is due within 3 days for {{ $dueSoonCount }} {{ $dueSoonCount === 1 ? 'tenant' : 'tenants' }}.
                                </p>
                            </div>
                        </div>
                        <span class="shrink-0 text-sm font-semibold text-navy">Review →</span>
                    </a>
                @endif

                @if ($expiringContracts > 0)
                    <a href="{{ route('manage.tenancies.index', ['status' => 'expiring_soon']) }}"
                       wire:navigate
                       class="flex items-center justify-between gap-3 px-4 py-4 transition hover:bg-amber-50/50 sm:px-5">
                        <div class="flex items-start gap-3">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-700">
                                <x-nav-icon name="documents" class="h-4 w-4" />
                            </span>
                            <div>
                                <p class="font-semibold text-charcoal">Agreements expiring soon</p>
                                <p class="mt-1 text-sm text-brand-slate">
                                    {{ $expiringContracts }} tenancy {{ $expiringContracts === 1 ? 'agreement expires' : 'agreements expire' }} within 30 days.
                                </p>
                            </div>
                        </div>
                        <span class="shrink-0 text-sm font-semibold text-navy">Review →</span>
                    </a>
                @endif

                @if ($openMaintenance > 0)
                    <a href="{{ route('manage.maintenance.index', ['tab' => 'requests']) }}"
                       wire:navigate
                       class="flex items-center justify-between gap-3 px-4 py-4 transition hover:bg-amber-50/50 sm:px-5">
                        <div class="flex items-start gap-3">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-700">
                                <x-nav-icon name="maintenance" class="h-4 w-4" />
                            </span>
                            <div>
                                <p class="font-semibold text-charcoal">Open maintenance requests</p>
                                <p class="mt-1 text-sm text-brand-slate">
                                    {{ $openMaintenance }} maintenance {{ $openMaintenance === 1 ? 'request awaiting' : 'requests awaiting' }} action.
                                </p>
                            </div>
                        </div>
                        <span class="shrink-0 text-sm font-semibold text-navy">Review →</span>
                    </a>
                @endif

                @if ($vacantUnits > 0)
                    <a href="{{ route('manage.vacancies.index') }}"
                       wire:navigate
                       class="flex items-center justify-between gap-3 px-4 py-4 transition hover:bg-amber-50/50 sm:px-5">
                        <div class="flex items-start gap-3">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-700">
                                <x-nav-icon name="units" class="h-4 w-4" />
                            </span>
                            <div>
                                <p class="font-semibold text-charcoal">Vacant units</p>
                                <p class="mt-1 text-sm text-brand-slate">
                                    {{ $vacantUnits }} vacant {{ $vacantUnits === 1 ? 'unit' : 'units' }} across your portfolio.
                                </p>
                            </div>
                        </div>
                        <span class="shrink-0 text-sm font-semibold text-navy">View vacancies →</span>
                    </a>
                @endif

                @if (!is_null($expenseTrend) && $expenseTrend >= 10)
                    <a href="{{ route('manage.expenses.index') }}"
                       wire:navigate
                       class="flex items-center justify-between gap-3 px-4 py-4 transition hover:bg-amber-50/50 sm:px-5">
                        <div class="flex items-start gap-3">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-700">
                                <x-nav-icon name="expenses" class="h-4 w-4" />
                            </span>
                            <div>
                                <p class="font-semibold text-charcoal">Expenses have increased</p>
                                <p class="mt-1 text-sm text-brand-slate">
                                    Expenses increased by {{ $expenseTrend }}% this month.
                                </p>
                            </div>
                        </div>
                        <span class="shrink-0 text-sm font-semibold text-navy">Review →</span>
                    </a>
                @endif

                @if ($overdueCount === 0 && $depositOutstandingCount === 0 && $dueSoonCount === 0 && $expiringContracts === 0 && $emergencyMaintenance === 0 && $openMaintenance === 0 && $vacantUnits === 0 && (is_null($expenseTrend) || $expenseTrend < 10))
                    <div class="px-5 py-9 text-center">
                        <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-emerald-50 text-emerald-700">
                            <span class="text-xl">✓</span>
                        </span>
                        <h3 class="mt-3 font-semibold text-charcoal">
                            You're all caught up
                        </h3>
                        <p class="mt-1 text-sm text-brand-slate">
                            Nothing currently needs your attention.
                        </p>
                    </div>
                @endif

            </div>
        </section>

        {{-- Portfolio summary --}}
        <section class="space-y-4">
            <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-widest text-navy">
                        Portfolio overview
                    </p>
                    <h2 class="mt-1 text-xl font-bold tracking-tight text-charcoal">
                        Your portfolio
                    </h2>
                    <p class="mt-1 text-sm text-brand-slate">
                        A quick view of your properties and occupancy.
                    </p>
                </div>

                <a href="{{ route('manage.properties.index') }}"
                   wire:navigate
                   class="text-sm font-semibold text-navy transition hover:text-navy-dark">
                    Manage properties →
                </a>
            </div>

            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">

                {{-- Properties --}}
                <a href="{{ route('manage.properties.index') }}"
                   wire:navigate
                   class="rounded-2xl border border-brand-border bg-white p-4 shadow-sm transition hover:-translate-y-0.5 hover:border-navy/20 hover:shadow-md sm:p-5">
                    <div class="flex items-center justify-between gap-2">
                        <p class="text-sm font-medium text-brand-slate">Properties</p>
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-navy-light text-navy">
                            <x-nav-icon name="properties" class="h-4 w-4" />
                        </span>
                    </div>
                    <p class="mt-4 text-3xl font-bold tracking-tight text-charcoal">
                        {{ number_format($totalProperties) }}
                    </p>
                    <p class="mt-1 text-xs text-brand-slate">In your portfolio</p>
                </a>

                {{-- Total units --}}
                <a href="{{ route('manage.units.index') }}"
                   wire:navigate
                   class="rounded-2xl border border-brand-border bg-white p-4 shadow-sm transition hover:-translate-y-0.5 hover:border-navy/20 hover:shadow-md sm:p-5">
                    <div class="flex items-center justify-between gap-2">
                        <p class="text-sm font-medium text-brand-slate">Total units</p>
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-navy-light text-navy">
                            <x-nav-icon name="units" class="h-4 w-4" />
                        </span>
                    </div>
                    <p class="mt-4 text-3xl font-bold tracking-tight text-charcoal">
                        {{ number_format($totalUnits) }}
                    </p>
                    <p class="mt-1 text-xs text-brand-slate">Across your properties</p>
                </a>

                {{-- Occupancy rate --}}
                <a href="{{ route('manage.occupancy.index') }}"
                   wire:navigate
                   class="rounded-2xl border border-brand-border bg-white p-4 shadow-sm transition hover:-translate-y-0.5 hover:border-emerald-200 hover:shadow-md sm:p-5">
                    <div class="flex items-center justify-between gap-2">
                        <p class="text-sm font-medium text-brand-slate">Occupancy rate</p>
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-emerald-50 text-emerald-700">
                            <x-nav-icon name="reports" class="h-4 w-4" />
                        </span>
                    </div>
                    <p class="mt-4 text-3xl font-bold tracking-tight text-charcoal">
                        {{ $occupancyRate }}%
                    </p>
                    <div class="mt-3 h-2 overflow-hidden rounded-full bg-offwhite">
                        <div class="h-full rounded-full bg-emerald-500"
                             style="width: {{ min(100, max(0, $occupancyRate)) }}%">
                        </div>
                    </div>
                </a>

                {{-- Vacant units --}}
                <a href="{{ route('manage.vacancies.index') }}"
                   wire:navigate
                   class="rounded-2xl border border-brand-border bg-white p-4 shadow-sm transition hover:-translate-y-0.5 hover:border-amber-200 hover:shadow-md sm:p-5">
                    <div class="flex items-center justify-between gap-2">
                        <p class="text-sm font-medium text-brand-slate">Vacant units</p>
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl {{ $vacantUnits > 0 ? 'bg-amber-50 text-amber-700' : 'bg-emerald-50 text-emerald-700' }}">
                            <x-nav-icon name="{{ $vacantUnits > 0 ? 'x-circle' : 'check-circle' }}" class="h-4 w-4" />
                        </span>
                    </div>
                    <p class="mt-4 text-3xl font-bold tracking-tight text-charcoal">
                        {{ number_format($vacantUnits) }}
                    </p>
                    <p class="mt-1 text-xs text-brand-slate">
                        {{ $vacantUnits > 0 ? 'Units available for occupancy' : 'No vacant units' }}
                    </p>
                </a>

            </div>

            {{-- Late fee settings --}}
            @unless ($lateFeesEnabled)
                <div class="flex flex-col gap-3 rounded-2xl border border-brand-border bg-offwhite p-4 sm:flex-row sm:items-center sm:justify-between sm:p-5">
                    <div class="flex items-start gap-3">
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white text-brand-slate shadow-sm">
                            <x-nav-icon name="settings" class="h-4 w-4" />
                        </span>
                        <div>
                            <p class="text-sm font-semibold text-charcoal">
                                Late fee settings
                            </p>
                            <p class="mt-1 text-sm leading-6 text-brand-slate">
                                Review your settings if you want to enable late fees and rent reminders.
                            </p>
                        </div>
                    </div>

                    <a href="{{ route('manage.settings.index') }}"
                       wire:navigate
                       class="inline-flex shrink-0 items-center justify-center rounded-xl border border-brand-border bg-white px-4 py-2.5 text-sm font-semibold text-charcoal transition hover:bg-offwhite">
                        Explore settings →
                    </a>
                </div>
            @endunless
        </section>

    </div>
</div>
