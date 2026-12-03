<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title>{{ config('app.name', 'Kats Agencies') }}</title>

        <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
        <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
        <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700,800&display=swap" rel="stylesheet" />

        <!-- Styles -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="antialiased font-sans">
        @include('layouts.partials.global-loading-indicator')

        <div class="min-h-screen bg-offwhite flex flex-col">

            {{-- Hero — full-bleed, dark, photographic. Nav sits on top of the
                 image rather than above it, so the page opens with one
                 confident statement instead of a header band plus a
                 separate hero block. --}}
            <div class="relative isolate overflow-hidden bg-navy-dark min-h-[560px] sm:min-h-[640px] lg:min-h-[760px] flex flex-col">
                <img
                    src="{{ asset('images/properties/dashboard-hero.jpg') }}"
                    alt="A dark, modern managed property at dusk"
                    class="absolute inset-0 h-full w-full object-cover"
                >
                <div class="absolute inset-0 bg-gradient-to-r from-navy-dark via-navy-dark/70 to-navy-dark/20"></div>
                <div class="absolute inset-0 bg-gradient-to-t from-navy-dark via-navy-dark/10 to-transparent"></div>

                <header class="relative z-10 max-w-7xl w-full mx-auto px-6 py-8 flex items-center justify-between">
                    <div class="flex items-center gap-2">
                        <div class="h-9 w-9 rounded-md bg-gold text-navy-dark flex items-center justify-center font-bold">K</div>
                        <span class="font-semibold text-white text-lg tracking-tight">Kats Agencies</span>
                    </div>

                    @if (Route::has('login'))
                        <nav class="flex items-center gap-5">
                            @auth
                                <a href="{{ route('dashboard') }}" class="text-sm font-medium text-white/80 hover:text-white">Dashboard</a>
                            @else
                                <a href="{{ route('login') }}" class="hidden sm:inline text-sm font-medium text-white/80 hover:text-white">Log in</a>
                                <a href="{{ route('register') }}" class="inline-flex items-center px-4 py-2 sm:px-5 sm:py-2.5 bg-gold text-navy-dark text-xs sm:text-sm font-bold rounded-full hover:bg-white transition">
                                    List Your Properties
                                </a>
                            @endauth
                        </nav>
                    @endif
                </header>

                <div class="relative z-10 flex-1 flex items-center">
                    <div class="max-w-7xl w-full mx-auto px-6">
                        <div class="max-w-3xl">
                            <p class="flex items-center gap-2 text-xs font-semibold text-gold uppercase tracking-[0.2em] mb-5">
                                <span class="h-1.5 w-1.5 rounded-full bg-gold"></span>
                                Property &amp; Tenancy Management Platform
                            </p>
                            <h1 class="text-4xl sm:text-6xl lg:text-7xl font-extrabold uppercase tracking-tight text-white leading-[1.05]">
                                Run your rental<br>business with precision.
                            </h1>
                            <p class="mt-6 text-base sm:text-lg text-white/70 leading-relaxed max-w-2xl">
                                One integrated platform to manage your entire property portfolio — from properties,
                                units, tenants and leases to rent collection, finances, maintenance and complaints.
                                Everything in one place, replacing scattered spreadsheets and disconnected workflows.
                            </p>

                            <div class="mt-9 flex flex-wrap items-center gap-4">
                                @auth
                                    <a href="{{ route('dashboard') }}" class="inline-flex items-center px-6 py-3.5 bg-gold text-navy-dark text-sm font-bold rounded-full shadow-lg shadow-black/20 hover:bg-white transition">
                                        Go to Dashboard
                                    </a>
                                @else
                                    <a href="{{ route('register') }}" class="inline-flex items-center px-6 py-3.5 bg-gold text-navy-dark text-sm font-bold rounded-full shadow-lg shadow-black/20 hover:bg-white transition">
                                        Register as a Landlord
                                    </a>
                                    <a href="{{ route('login') }}" class="inline-flex items-center px-6 py-3.5 border border-white/30 text-white text-sm font-semibold rounded-full hover:bg-white/10 transition">
                                        Log in
                                    </a>
                                @endauth
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Spec-sheet style callout, bottom-left, over the photo —
                     a confident, data-forward beat rather than a caption.
                     mt-10+ guarantees breathing room from the CTA buttons
                     above regardless of how the flex-centered block above
                     settles at a given viewport height. --}}
                <div class="relative z-10 max-w-7xl w-full mx-auto px-6 mt-10 sm:mt-16 pb-8 sm:pb-10">
                    <div class="inline-flex flex-col gap-3 rounded-2xl border border-white/15 bg-navy-dark/60 backdrop-blur-md px-6 py-5 shadow-xl">
                        <p class="flex items-center gap-2 text-xs font-semibold text-gold uppercase tracking-[0.2em]">
                            <x-nav-icon name="properties" class="h-4 w-4" />
                            Platform Overview
                        </p>
                        <p class="text-2xl sm:text-3xl font-bold text-white leading-tight">
                            Properties, tenants &amp; rent — unified.
                        </p>
                        <p class="text-sm text-white/60 max-w-md">
                            Real-time occupancy, balances and maintenance, tracked across your entire portfolio.
                        </p>
                    </div>
                </div>
            </div>

            <main class="flex-1">
                {{-- Feature grid --}}
                <div class="max-w-7xl w-full mx-auto px-6 py-16 sm:py-20">
                    <div class="max-w-xl mb-10 scroll-reveal">
                        <p class="text-xs font-semibold text-gold-dark uppercase tracking-[0.2em] mb-2">What's included</p>
                        <h2 class="text-2xl sm:text-3xl font-bold text-charcoal tracking-tight">
                            Everything a rental portfolio needs, built in.
                        </h2>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-px bg-brand-border rounded-2xl overflow-hidden border border-brand-border">
                        <div class="group bg-white p-7 hover:bg-navy transition-colors scroll-reveal" style="transition-delay: 0ms">
                            <span class="inline-flex h-11 w-11 items-center justify-center rounded-full border-2 border-navy text-navy group-hover:border-gold group-hover:bg-gold group-hover:text-navy-dark transition-colors">
                                <x-nav-icon name="properties" class="h-5 w-5" />
                            </span>
                            <p class="mt-5 text-xs font-semibold text-brand-slate group-hover:text-white/60 uppercase tracking-wide transition-colors">Properties &amp; Units</p>
                            <p class="mt-1 text-lg font-bold text-charcoal group-hover:text-white transition-colors">Full Hierarchy</p>
                            <p class="mt-1 text-sm text-brand-slate group-hover:text-white/70 transition-colors">Property → block → unit, with real occupancy status.</p>
                        </div>
                        <div class="group bg-white p-7 hover:bg-navy transition-colors scroll-reveal" style="transition-delay: 90ms">
                            <span class="inline-flex h-11 w-11 items-center justify-center rounded-full border-2 border-navy text-navy group-hover:border-gold group-hover:bg-gold group-hover:text-navy-dark transition-colors">
                                <x-nav-icon name="tenants" class="h-5 w-5" />
                            </span>
                            <p class="mt-5 text-xs font-semibold text-brand-slate group-hover:text-white/60 uppercase tracking-wide transition-colors">Tenants &amp; Tenancies</p>
                            <p class="mt-1 text-lg font-bold text-charcoal group-hover:text-white transition-colors">Full History</p>
                            <p class="mt-1 text-sm text-brand-slate group-hover:text-white/70 transition-colors">Move-ins, move-outs and lease history, preserved.</p>
                        </div>
                        <div class="group bg-white p-7 hover:bg-navy transition-colors scroll-reveal" style="transition-delay: 180ms">
                            <span class="inline-flex h-11 w-11 items-center justify-center rounded-full border-2 border-navy text-navy group-hover:border-gold group-hover:bg-gold group-hover:text-navy-dark transition-colors">
                                <x-nav-icon name="finance" class="h-5 w-5" />
                            </span>
                            <p class="mt-5 text-xs font-semibold text-brand-slate group-hover:text-white/60 uppercase tracking-wide transition-colors">Rent &amp; Finance</p>
                            <p class="mt-1 text-lg font-bold text-charcoal group-hover:text-white transition-colors">Always Current</p>
                            <p class="mt-1 text-sm text-brand-slate group-hover:text-white/70 transition-colors">Balances, arrears and deposits calculated automatically.</p>
                        </div>
                        <div class="group bg-white p-7 hover:bg-navy transition-colors scroll-reveal" style="transition-delay: 0ms">
                            <span class="inline-flex h-11 w-11 items-center justify-center rounded-full border-2 border-navy text-navy group-hover:border-gold group-hover:bg-gold group-hover:text-navy-dark transition-colors">
                                <x-nav-icon name="maintenance" class="h-5 w-5" />
                            </span>
                            <p class="mt-5 text-xs font-semibold text-brand-slate group-hover:text-white/60 uppercase tracking-wide transition-colors">Maintenance</p>
                            <p class="mt-1 text-lg font-bold text-charcoal group-hover:text-white transition-colors">Tracked to Close</p>
                            <p class="mt-1 text-sm text-brand-slate group-hover:text-white/70 transition-colors">Complaints logged, assigned and resolved.</p>
                        </div>
                        <div class="group bg-white p-7 hover:bg-navy transition-colors scroll-reveal" style="transition-delay: 90ms">
                            <span class="inline-flex h-11 w-11 items-center justify-center rounded-full border-2 border-navy text-navy group-hover:border-gold group-hover:bg-gold group-hover:text-navy-dark transition-colors">
                                <x-nav-icon name="reports" class="h-5 w-5" />
                            </span>
                            <p class="mt-5 text-xs font-semibold text-brand-slate group-hover:text-white/60 uppercase tracking-wide transition-colors">Reporting</p>
                            <p class="mt-1 text-lg font-bold text-charcoal group-hover:text-white transition-colors">Real Numbers</p>
                            <p class="mt-1 text-sm text-brand-slate group-hover:text-white/70 transition-colors">Occupancy, collection and performance reports.</p>
                        </div>
                        <div class="group bg-white p-7 hover:bg-navy transition-colors scroll-reveal" style="transition-delay: 180ms">
                            <span class="inline-flex h-11 w-11 items-center justify-center rounded-full border-2 border-navy text-navy group-hover:border-gold group-hover:bg-gold group-hover:text-navy-dark transition-colors">
                                <x-nav-icon name="profile" class="h-5 w-5" />
                            </span>
                            <p class="mt-5 text-xs font-semibold text-brand-slate group-hover:text-white/60 uppercase tracking-wide transition-colors">Tenant Portal</p>
                            <p class="mt-1 text-lg font-bold text-charcoal group-hover:text-white transition-colors">Self-Service</p>
                            <p class="mt-1 text-sm text-brand-slate group-hover:text-white/70 transition-colors">Rent history, balances and receipts, anytime.</p>
                        </div>
                    </div>
                </div>

                {{-- Built for everyone --}}
                <div class="border-t border-brand-border bg-white">
                    <div class="max-w-7xl w-full mx-auto px-6 py-16 sm:py-20 grid lg:grid-cols-2 gap-10 items-center">
                        <div class="rounded-2xl overflow-hidden shadow-lg order-last lg:order-first scroll-reveal">
                            <img src="{{ asset('images/properties/modern-house-02.jpg') }}" alt="A well-kept managed property" class="w-full h-full object-cover aspect-[4/3]">
                        </div>
                        <div class="border-l-4 border-gold pl-6 scroll-reveal" style="transition-delay: 120ms">
                            <h2 class="text-xs font-semibold text-gold-dark uppercase tracking-[0.2em] mb-3">Built for everyone on the platform</h2>
                            <p class="text-charcoal text-2xl sm:text-3xl font-bold leading-snug mb-4">
                                A property and tenancy management platform, not just a rent-collection tool.
                            </p>
                            <p class="text-brand-slate leading-relaxed">
                                Three roles, one connected system — administrators oversee the platform, landlords run
                                their portfolios end to end, and tenants manage their own tenancy from a self-service portal.
                            </p>
                        </div>
                    </div>
                </div>

                {{-- Role cards --}}
                <div class="border-t border-brand-border bg-offwhite">
                    <div class="max-w-7xl w-full mx-auto px-6 py-16 sm:py-20">
                        <div class="grid md:grid-cols-3 gap-6">
                            <div class="rounded-2xl border border-brand-border p-7 bg-white shadow-sm hover:shadow-lg hover:-translate-y-1 transition scroll-reveal" style="transition-delay: 0ms">
                                <p class="text-xs font-semibold text-teal uppercase tracking-[0.2em]">System Administration</p>
                                <p class="mt-3 text-lg font-bold text-charcoal">Platform-level oversight</p>
                                <p class="mt-2 text-sm text-brand-slate leading-relaxed">
                                    Manage landlord accounts and see aggregate performance across every landlord and property
                                    on the platform — occupancy, rent expected vs. collected, and arrears, by year and month.
                                </p>
                                <a href="{{ route('login') }}" wire:navigate class="mt-5 inline-flex items-center gap-1.5 text-sm font-semibold text-teal hover:gap-2.5 transition-all">Admin login <span>→</span></a>
                            </div>
                            <div class="rounded-2xl border border-navy bg-navy p-7 shadow-xl hover:-translate-y-1 transition scroll-reveal" style="transition-delay: 100ms">
                                <p class="text-xs font-semibold text-gold uppercase tracking-[0.2em]">Landlords</p>
                                <p class="mt-3 text-lg font-bold text-white">Run your own portfolio</p>
                                <ul class="mt-2 text-sm text-white/70 leading-relaxed space-y-1.5 list-disc list-inside">
                                    <li>Multiple properties, blocks and units</li>
                                    <li>Tenants and tenancy contracts</li>
                                    <li>Rent, payments and arrears</li>
                                    <li>Maintenance and property expenses</li>
                                    <li>Tenant communication and notifications</li>
                                    <li>Income, expenses and returns per property</li>
                                </ul>
                                <a href="{{ route('login') }}" wire:navigate class="mt-5 inline-flex items-center gap-1.5 text-sm font-semibold text-gold hover:gap-2.5 transition-all">Landlord login <span>→</span></a>
                            </div>
                            <div class="rounded-2xl border border-brand-border p-7 bg-white shadow-sm hover:shadow-lg hover:-translate-y-1 transition scroll-reveal" style="transition-delay: 200ms">
                                <p class="text-xs font-semibold text-gold-dark uppercase tracking-[0.2em]">Tenants</p>
                                <p class="mt-3 text-lg font-bold text-charcoal">Manage your tenancy</p>
                                <p class="mt-2 text-sm text-brand-slate leading-relaxed">
                                    View your tenancy, rent and payment history, receive notifications about upcoming or
                                    overdue rent, and submit maintenance requests or complaints — all in one place.
                                </p>
                                <a href="{{ route('login') }}" wire:navigate class="mt-5 inline-flex items-center gap-1.5 text-sm font-semibold text-gold-dark hover:gap-2.5 transition-all">Tenant login <span>→</span></a>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- How it works — dark band for rhythm against the light sections above and below --}}
                <div class="bg-navy-dark">
                    <div class="max-w-7xl w-full mx-auto px-6 py-16 sm:py-20">
                        <h2 class="text-xs font-semibold text-gold uppercase tracking-[0.2em] text-center mb-10 scroll-reveal">How Kats Agencies works</h2>
                        <div class="grid md:grid-cols-3 gap-10">
                            <div class="text-center scroll-reveal" style="transition-delay: 0ms">
                                <div class="mx-auto h-12 w-12 rounded-full bg-gold text-navy-dark flex items-center justify-center font-extrabold text-lg">1</div>
                                <p class="mt-4 font-semibold text-white">Register your portfolio</p>
                                <p class="mt-1 text-sm text-white/60">Sign up as a landlord and get approved to list your properties.</p>
                            </div>
                            <div class="text-center scroll-reveal" style="transition-delay: 120ms">
                                <div class="mx-auto h-12 w-12 rounded-full bg-gold text-navy-dark flex items-center justify-center font-extrabold text-lg">2</div>
                                <p class="mt-4 font-semibold text-white">Manage everything in one place</p>
                                <p class="mt-1 text-sm text-white/60">Properties, units, tenants, rent, expenses and maintenance from your own portal.</p>
                            </div>
                            <div class="text-center scroll-reveal" style="transition-delay: 240ms">
                                <div class="mx-auto h-12 w-12 rounded-full bg-gold text-navy-dark flex items-center justify-center font-extrabold text-lg">3</div>
                                <p class="mt-4 font-semibold text-white">Tenants stay informed</p>
                                <p class="mt-1 text-sm text-white/60">Tenants get their own portal for rent history, balances and complaints.</p>
                            </div>
                        </div>
                    </div>
                </div>
            </main>

            <footer class="bg-navy-dark border-t border-white/10">
                <div class="max-w-7xl w-full mx-auto px-6 py-8 text-center text-xs text-white/50 space-y-2">
                    <p>Kats Agencies — Property &amp; Tenancy Management Platform</p>
                    <p>Kats Agencies is a property-management platform operated by {{ config('legal.business_name') }}. Business Registration No. {{ config('legal.registration_number') }}.</p>
                    <p>
                        <a href="{{ route('terms.property-listing') }}" wire:navigate class="hover:text-white hover:underline">Terms and Conditions</a>
                        <span class="mx-2">&middot;</span>
                        <a href="{{ route('privacy-policy') }}" wire:navigate class="hover:text-white hover:underline">Privacy Policy</a>
                    </p>
                    <p>&copy; {{ now()->year }} Kats Agencies. All rights reserved.</p>
                </div>
            </footer>
        </div>

        <script>
            // Reveal-on-scroll for this page only. Plain IntersectionObserver
            // rather than an Alpine plugin — the only dependency Alpine ships
            // with here is core, not @alpinejs/intersect, and this is a
            // two-line need that doesn't justify adding one.
            document.addEventListener('DOMContentLoaded', () => {
                const targets = document.querySelectorAll('.scroll-reveal');

                if (! ('IntersectionObserver' in window) || targets.length === 0) {
                    targets.forEach((el) => el.classList.add('is-visible'));
                    return;
                }

                const observer = new IntersectionObserver((entries) => {
                    entries.forEach((entry) => {
                        if (entry.isIntersecting) {
                            entry.target.classList.add('is-visible');
                            observer.unobserve(entry.target);
                        }
                    });
                }, { threshold: 0.15, rootMargin: '0px 0px -60px 0px' });

                targets.forEach((el) => observer.observe(el));
            });
        </script>
    </body>
</html>
