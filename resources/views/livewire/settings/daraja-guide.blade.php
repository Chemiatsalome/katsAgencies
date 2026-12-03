    <div>
        <x-slot name="header">
            <div class="flex items-center gap-3">
                <a href="{{ route('manage.settings.index', ['tab' => 'payout']) }}" wire:navigate class="text-brand-slate hover:text-charcoal">
                    <x-nav-icon name="chevron-left" class="h-5 w-5" />
                </a>
                <h2 class="font-semibold text-xl text-charcoal leading-tight">Getting Your M-Pesa Details</h2>
            </div>
        </x-slot>

        <div class="p-6 max-w-xl space-y-5">
            <p class="text-sm text-brand-slate leading-relaxed">
                You need an existing M-Pesa Paybill or Till registered for business payments.
            </p>

            <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-3">
                <h3 class="text-sm font-semibold text-charcoal">1. Visit Safaricom Daraja</h3>
                <p class="text-sm text-brand-slate leading-relaxed">
                    Go to <a href="https://developer.safaricom.co.ke/" target="_blank" rel="noopener" class="text-teal hover:underline font-medium">developer.safaricom.co.ke</a>
                    and create an account, or sign in if you already have one.
                </p>
            </div>

            <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-3">
                <h3 class="text-sm font-semibold text-charcoal">2. Create your Daraja application</h3>
                <p class="text-sm text-brand-slate leading-relaxed">Once logged in:</p>
                <ul class="text-sm text-brand-slate leading-relaxed list-disc list-inside space-y-1">
                    <li>Create a new application (also called an "app").</li>
                    <li>Look for the <strong>Lipa Na M-Pesa Online</strong> integration.</li>
                    <li>Request production access for your Paybill or Till.</li>
                    <li>Follow Safaricom's instructions and submit any information they require.</li>
                </ul>
                <p class="text-sm text-brand-slate leading-relaxed">
                    Safaricom will review your request — this step is entirely theirs, and Kats can't speed it up. You may need to
                    confirm you're authorised to use that business Paybill or Till.
                </p>
            </div>

            <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-3">
                <h3 class="text-sm font-semibold text-charcoal">3. Obtain your integration details</h3>
                <p class="text-sm text-brand-slate leading-relaxed">
                    Once production access is approved, Safaricom gives you several credentials. Kats only needs two of them:
                </p>
                <ul class="text-sm text-brand-slate leading-relaxed list-disc list-inside space-y-1">
                    <li><strong>Shortcode</strong> — your business Paybill or Till number.</li>
                    <li><strong>Passkey</strong> — a separate security code for Lipa Na M-Pesa Online. Not your personal M-Pesa PIN.</li>
                </ul>
                <p class="text-xs text-brand-slate leading-relaxed">
                    Safaricom's app will also show you a Consumer Key and Consumer Secret — you can ignore those for Kats; only the
                    Shortcode and Passkey go into the form below.
                </p>
            </div>

            <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 space-y-3">
                <h3 class="text-sm font-semibold text-charcoal">4. Return to Kats</h3>
                <p class="text-sm text-brand-slate leading-relaxed">
                    Go to <a href="{{ route('manage.settings.index', ['tab' => 'payout']) }}" wire:navigate class="text-teal hover:underline font-medium">Settings → How You Collect Rent</a>,
                    select "Direct to My Own M-Pesa", and enter your Shortcode and Passkey. Save, then follow the status Kats shows
                    you — saving isn't the same as active; that confirms automatically once a real payment goes through.
                </p>
            </div>

            <div class="rounded-md bg-navy-light/40 border border-navy/10 p-4 space-y-1.5">
                <p class="text-sm text-brand-slate leading-relaxed">
                    Need help? Contact <a href="{{ route('manage.support.index') }}" wire:navigate class="text-teal hover:underline font-medium">Kats Support</a>
                    if you need assistance entering your details.
                </p>
                <p class="text-sm text-brand-slate leading-relaxed">
                    Safaricom controls its own registration and approval process. You can continue using Manual Tracking or Kats
                    Collection while you arrange your direct M-Pesa setup.
                </p>
            </div>
        </div>
    </div>
