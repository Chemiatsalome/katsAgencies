<?php

use App\Mail\LandlordApplicationReceivedMail;
use App\Models\LandlordSetting;
use App\Models\LegalDocument;
use App\Models\PrivacyNoticeAcknowledgement;
use App\Models\TermsAcceptance;
use App\Models\User;
use App\Rules\ValidPhoneNumber;
use App\Services\NotificationService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $name = '';
    public string $email = '';
    public string $phone = '';
    public string $country_code = 'KE';
    public string $national_id = '';
    public string $business_name = '';
    public string $property_location = '';
    public ?float $latitude = null;
    public ?float $longitude = null;
    public string $intended_unit_count = '';
    public string $password = '';
    public string $password_confirmation = '';

    /**
     * Accepted once at registration, like any ordinary account-level Terms
     * acceptance — unchecked by default, re-validated server-side below
     * with the 'accepted' rule on every submission regardless of what this
     * property holds when the request arrives.
     */
    public bool $termsAccepted = false;

    /**
     * Which published LegalDocument version this page showed the user —
     * captured on mount, re-checked in register() against whatever is
     * *currently* published. If an admin publishes a new version while
     * this form sits open in someone's browser, the version they actually
     * saw and ticked the box for is no longer the current one, so
     * register() must make them review and accept again rather than
     * silently recording acceptance of a version they never read.
     */
    public ?int $termsDocumentId = null;

    public function mount(): void
    {
        $this->termsDocumentId = LegalDocument::current(LegalDocument::TYPE_TERMS)?->id;
    }

    /**
     * Handle an incoming registration request.
     *
     * This form only ever creates landlord accounts — tenants and managers
     * always arrive through an invitation link, never self-registration.
     * The extra details below (beyond name/email/password) exist purely as
     * a basis for the admin's approve/reject decision on the Applications
     * review page — they're not used anywhere else in the app, except the
     * location, which doubles as the landlord's own contract/contact
     * address (see below) so it's not collected a second time in Profile.
     *
     * Security audit finding: this had no rate limit at all, despite each
     * submission emailing the applicant AND notifying every admin — an
     * unauthenticated attacker could spam-register (a different throwaway
     * email each time, since the address must be unique) to flood both.
     * Generous enough that no legitimate landlord ever hits it.
     */
    public function register(): void
    {
        $throttleKey = 'register:'.request()->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            $this->addError('email', trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]));

            return;
        }

        RateLimiter::hit($throttleKey, 3600);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'phone' => ['required', 'string', 'max:20', new ValidPhoneNumber($this->country_code)],
            'country_code' => ['required', 'string', 'size:2'],
            'national_id' => ['required', 'string', 'max:50'],
            'business_name' => ['nullable', 'string', 'max:255'],
            'property_location' => ['required', 'string', 'max:255'],
            'intended_unit_count' => ['required', 'integer', 'min:1'],
            'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
            // Enforced here regardless of what the checkbox's own
            // disabled/required HTML attributes did or didn't stop
            // client-side — see $termsAccepted's own docblock.
            'termsAccepted' => ['accepted'],
        ], [], [
            'termsAccepted' => 'Terms and Conditions',
        ]);

        $currentTerms = LegalDocument::current(LegalDocument::TYPE_TERMS);

        if (! $currentTerms) {
            $this->addError('termsAccepted', 'The Terms and Conditions are not currently available. Please try again shortly.');

            return;
        }

        if ($currentTerms->id !== $this->termsDocumentId) {
            // The published version changed while this form was open —
            // never record acceptance of a version the user didn't
            // actually review. Refresh the tracked version and ask again.
            $this->termsDocumentId = $currentTerms->id;
            $this->termsAccepted = false;
            $this->addError('termsAccepted', 'The Terms and Conditions have been updated since you opened this page. Please review and accept the current version before continuing.');

            return;
        }

        $validated['country_code'] = strtoupper($validated['country_code']);

        $validated['password'] = Hash::make($validated['password']);
        $validated['status'] = 'inactive';

        unset($validated['termsAccepted']);

        // One transaction around the account, its role, its starting
        // settings, and recording Terms acceptance — must not create an
        // account with no acceptance record, and must not record
        // acceptance against an account that failed to be created.
        $user = DB::transaction(function () use ($validated, $currentTerms) {
            $user = User::create($validated);

            $user->assignRole('landlord');

            // Same settings Contract Letterhead / {{landlord_address}}
            // already read — captured here instead of left for the
            // landlord to fill in later from Profile, closing the "blank
            // address on a generated contract" gap at the source for
            // every new signup.
            LandlordSetting::set($user->id, 'contract_landlord_address', $this->property_location);
            if ($this->latitude !== null) {
                LandlordSetting::set($user->id, 'contract_landlord_lat', (string) $this->latitude);
            }
            if ($this->longitude !== null) {
                LandlordSetting::set($user->id, 'contract_landlord_lon', (string) $this->longitude);
            }

            TermsAcceptance::create([
                'user_id' => $user->id,
                'legal_document_id' => $currentTerms->id,
                'context' => TermsAcceptance::CONTEXT_REGISTRATION,
                'version' => $currentTerms->version,
                // Server-generated — never the client's own clock, which
                // this never reads at all.
                'accepted_at' => now(),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            // The same checkbox also says "...and acknowledge the Privacy
            // Policy" — recorded as a separate, distinctly-typed row (see
            // PrivacyNoticeAcknowledgement's own docblock for why this is
            // never a TermsAcceptance and never treated as consent to any
            // specific data processing). No Privacy Policy is published
            // yet (see the final report), so $currentPrivacyPolicy is null
            // and nothing is recorded here today — this starts recording
            // automatically the moment one is.
            $currentPrivacyPolicy = LegalDocument::current(LegalDocument::TYPE_PRIVACY_POLICY);
            if ($currentPrivacyPolicy) {
                PrivacyNoticeAcknowledgement::create([
                    'user_id' => $user->id,
                    'legal_document_id' => $currentPrivacyPolicy->id,
                    'context' => PrivacyNoticeAcknowledgement::CONTEXT_REGISTRATION,
                    'version' => $currentPrivacyPolicy->version,
                    'acknowledged_at' => now(),
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]);
            }

            return $user;
        });

        // Deliberately outside the transaction — a registration that
        // committed must not be undone just because an email failed to
        // send, and nothing here needs to run atomically with the writes
        // above.
        event(new Registered($user));

        $notifications = app(NotificationService::class);

        foreach (User::role('admin')->get() as $admin) {
            $notifications->notify(
                $admin,
                'landlord_application_submitted',
                'New Landlord Application',
                "{$user->name} applied to list {$user->intended_unit_count} unit(s) in {$user->property_location}.",
                ['in_app'],
                $user,
            );
        }

        Mail::to($user->email)->send(new LandlordApplicationReceivedMail($user->name));

        Auth::login($user);

        $this->redirect(route('pending-approval', absolute: false), navigate: true);
    }
}; ?>

<div>
    <p class="flex items-center gap-2 text-xs font-semibold text-gold-dark uppercase tracking-[0.2em] mb-2">
        <span class="h-1.5 w-1.5 rounded-full bg-gold-dark"></span>
        Get started
    </p>
    <h1 class="text-2xl font-bold text-charcoal tracking-tight mb-6">Register as a landlord</h1>

    <form wire:submit="register">
        <!-- Name -->
        <div>
            <label for="name" class="block text-xs font-semibold text-brand-slate uppercase tracking-wide">{{ __('Name') }}</label>
            <input wire:model="name" id="name" type="text" name="name" required autofocus autocomplete="name"
                   class="block mt-2 w-full rounded-lg border-brand-border focus:border-gold focus:ring-gold shadow-sm transition-colors">
            <x-input-error :messages="$errors->get('name')" class="mt-2" />
        </div>

        <!-- Email Address -->
        <div class="mt-5">
            <label for="email" class="block text-xs font-semibold text-brand-slate uppercase tracking-wide">{{ __('Email') }}</label>
            <input wire:model="email" id="email" type="email" name="email" required autocomplete="username"
                   class="block mt-2 w-full rounded-lg border-brand-border focus:border-gold focus:ring-gold shadow-sm transition-colors">
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <!-- Phone -->
        <div class="mt-5" x-data="phoneCountryInput({ phoneProperty: 'phone', countryProperty: 'country_code', initialCountry: @js(strtolower($country_code)) })">
            <label for="phone" class="block text-xs font-semibold text-brand-slate uppercase tracking-wide">{{ __('Phone number') }}</label>
            <!-- wire:ignore — intl-tel-input wraps this input in its own markup
                 (flag, dial code, dropdown) entirely client-side. Picking a
                 location suggestion below fires a live (non-deferred) Livewire
                 update, which re-renders this component; without wire:ignore,
                 Livewire's morph reverts this div to the bare server-rendered
                 <input>, silently destroying the flag picker. -->
            <div wire:ignore>
                <input x-ref="phone" id="phone" type="tel" name="phone" required autocomplete="tel"
                       class="block mt-2 w-full rounded-lg border-brand-border focus:border-gold focus:ring-gold shadow-sm transition-colors">
            </div>
            <p class="text-xs text-brand-slate mt-1">Pick your country from the flag dropdown — this also sets the location search below.</p>
            <x-input-error :messages="$errors->get('phone')" class="mt-2" />
            <x-input-error :messages="$errors->get('country_code')" class="mt-1" />
        </div>

        <!-- National ID -->
        <div class="mt-5">
            <label for="national_id" class="block text-xs font-semibold text-brand-slate uppercase tracking-wide">{{ __('National ID / Passport number') }}</label>
            <input wire:model="national_id" id="national_id" type="text" name="national_id" required
                   class="block mt-2 w-full rounded-lg border-brand-border focus:border-gold focus:ring-gold shadow-sm transition-colors">
            <x-input-error :messages="$errors->get('national_id')" class="mt-2" />
        </div>

        <!-- Business name -->
        <div class="mt-5">
            <label for="business_name" class="block text-xs font-semibold text-brand-slate uppercase tracking-wide">{{ __('Business / agency name (optional)') }}</label>
            <input wire:model="business_name" id="business_name" type="text" name="business_name"
                   class="block mt-2 w-full rounded-lg border-brand-border focus:border-gold focus:ring-gold shadow-sm transition-colors">
            <x-input-error :messages="$errors->get('business_name')" class="mt-2" />
        </div>

        <!-- Property location -->
        <div class="mt-5">
            <x-location-autocomplete
                id="property_location"
                address-property="property_location"
                lat-property="latitude"
                lon-property="longitude"
                country-property="country_code"
                endpoint-name="register.geocoding.autocomplete"
                :initial-address="$property_location"
                label="Where are the properties you plan to list?"
                placeholder="e.g. Nyali, Mombasa"
                required
            />
            <p class="text-xs text-brand-slate mt-1">This also doubles as your own contact address on tenancy agreements — you won't be asked again.</p>
            <x-input-error :messages="$errors->get('property_location')" class="mt-2" />
        </div>

        <!-- Intended unit count -->
        <div class="mt-5">
            <label for="intended_unit_count" class="block text-xs font-semibold text-brand-slate uppercase tracking-wide">{{ __('How many units do you intend to list?') }}</label>
            <input wire:model="intended_unit_count" id="intended_unit_count" type="number" min="1" name="intended_unit_count" required
                   class="block mt-2 w-full rounded-lg border-brand-border focus:border-gold focus:ring-gold shadow-sm transition-colors">
            <x-input-error :messages="$errors->get('intended_unit_count')" class="mt-2" />
        </div>

        <!-- Password -->
        <div class="mt-5">
            <label for="password" class="block text-xs font-semibold text-brand-slate uppercase tracking-wide">{{ __('Password') }}</label>
            <input wire:model="password" id="password" type="password" name="password" required autocomplete="new-password"
                   class="block mt-2 w-full rounded-lg border-brand-border focus:border-gold focus:ring-gold shadow-sm transition-colors">
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <!-- Confirm Password -->
        <div class="mt-5">
            <label for="password_confirmation" class="block text-xs font-semibold text-brand-slate uppercase tracking-wide">{{ __('Confirm Password') }}</label>
            <input wire:model="password_confirmation" id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password"
                   class="block mt-2 w-full rounded-lg border-brand-border focus:border-gold focus:ring-gold shadow-sm transition-colors">
            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
        </div>

        <p class="mt-5 text-xs text-brand-slate leading-relaxed">
            This creates a landlord account for listing your properties on Kats Agencies. New accounts are reviewed by an administrator before activation.
            Tenants and managers are set up by invitation instead.
        </p>

        @php
            // Phase 2, item 4: a landlord registering while the official
            // subscription-introduction notice is running must be told
            // about it during onboarding, not left to discover it later.
            $subscriptionNoticeActive = app(\App\Services\SubscriptionService::class)->isInNoticePeriod();
            $subscriptionEnforcementDate = $subscriptionNoticeActive ? app(\App\Services\SubscriptionService::class)->enforcementDate() : null;
        @endphp
        @if ($subscriptionNoticeActive)
            <div class="mt-4 rounded-md bg-navy-light/40 border border-navy/10 text-charcoal text-xs px-3 py-2.5">
                Kats Agencies is introducing a subscription for continued use of some features.
                @if ($subscriptionEnforcementDate)
                    This takes effect from {{ $subscriptionEnforcementDate->format('d F Y') }} — you'll have full access until then.
                @else
                    You'll have full access, and plenty of advance notice, before anything changes.
                @endif
            </div>
        @endif

        <div class="mt-5">
            <label class="flex items-start gap-2 text-sm text-charcoal">
                <input wire:model="termsAccepted" type="checkbox" class="mt-0.5 rounded border-brand-border text-gold-dark focus:ring-gold">
                <span>
                    I have read and agree to the Kats Agencies
                    <a href="{{ route('terms.property-listing') }}" target="_blank" rel="noopener" class="text-gold-dark hover:underline">Terms and Conditions</a>
                    and acknowledge the
                    <a href="{{ route('privacy-policy') }}" target="_blank" rel="noopener" class="text-gold-dark hover:underline">Privacy Policy</a>.
                </span>
            </label>
            <x-input-error :messages="$errors->get('termsAccepted')" class="mt-2" />
        </div>

        <x-loading-button variant="guest" target="register" loading-text="Creating your account, please wait…" class="mt-5 w-full">
            {{ __('Register') }}
        </x-loading-button>

        <p class="text-center mt-4">
            <a class="text-sm font-medium text-gold-dark hover:underline" href="{{ route('login') }}" wire:navigate>
                {{ __('Already registered?') }}
            </a>
        </p>
    </form>

    <p class="text-center text-sm mt-4">
        <a href="{{ url('/') }}" wire:navigate class="text-brand-slate hover:text-charcoal">← {{ __('Back to home') }}</a>
    </p>
</div>
