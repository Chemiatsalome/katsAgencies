<?php

use App\Models\LandlordSetting;
use App\Models\User;
use App\Rules\ValidPhoneNumber;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Livewire\Volt\Component;

new class extends Component
{
    public string $name = '';
    public string $email = '';
    public string $phone = '';
    public string $address = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $user = Auth::user();

        $this->name = $user->name;
        $this->email = $user->email;
        $this->phone = (string) $user->phone;

        if ($user->hasRole('landlord')) {
            $this->address = (string) LandlordSetting::get($user->id, 'contract_landlord_address', '');
        }
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:20', new ValidPhoneNumber($user->country_code ?? 'KE')],
        ];

        if ($user->hasRole('landlord')) {
            $rules['address'] = ['nullable', 'string', 'max:500'];
        }

        $validated = $this->validate($rules);

        $user->fill(['name' => $validated['name'], 'email' => $validated['email'], 'phone' => $validated['phone']]);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        if ($user->hasRole('landlord')) {
            LandlordSetting::set($user->id, 'contract_landlord_address', $validated['address'] ?? '');
        }

        $this->dispatch('profile-updated', name: $user->name);
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function sendVerification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }
}; ?>

<section>
    <header>
        <h2 class="text-lg font-medium text-charcoal">
            {{ __('Profile Information') }}
        </h2>

        <p class="mt-1 text-sm text-brand-slate">
            {{ __("Update your account's profile information and email address.") }}
        </p>
    </header>

    @if (auth()->user()->hasRole('landlord'))
        <div class="mt-4 rounded-md bg-warning/10 border border-warning/30 text-charcoal text-sm px-4 py-3">
            Your name, phone, email and address here are pulled directly into every tenancy agreement generated from the system template — as the landlord/lessor details tenants see and sign against. Please double-check them for accuracy before sending any contract.
        </div>
    @endif

    @if (auth()->user()->hasRole('tenant'))
        <div class="mt-4 rounded-md bg-warning/10 border border-warning/30 text-charcoal text-sm px-4 py-3">
            This is your login email and phone — used only to sign in. It does not change the contact details your
            landlord sees or where rent reminders are sent. Update those on your
            <a href="{{ route('tenant.profile') }}" wire:navigate class="text-teal hover:underline">My Profile</a> page instead.
        </div>
    @endif

    <form wire:submit="updateProfileInformation" class="mt-6 space-y-6">
        <div>
            <x-input-label for="name" :value="__('Name')" />
            <x-text-input wire:model="name" id="name" name="name" type="text" class="mt-1 block w-full" required autofocus autocomplete="name" />
            <x-input-error class="mt-2" :messages="$errors->get('name')" />
        </div>

        <div>
            <x-input-label for="phone" :value="__('Phone')" />
            <x-text-input wire:model="phone" id="phone" name="phone" type="text" class="mt-1 block w-full" autocomplete="tel" />
            <x-input-error class="mt-2" :messages="$errors->get('phone')" />
        </div>

        @if (auth()->user()->hasRole('landlord'))
            <div>
                <x-input-label for="address" :value="__('Address')" />
                <textarea wire:model="address" id="address" name="address" rows="2" class="mt-1 block w-full rounded-md border-brand-border"></textarea>
                <x-input-error class="mt-2" :messages="$errors->get('address')" />
                <p class="mt-1 text-xs text-brand-slate">Shown as your address on system-generated tenancy agreements.</p>
            </div>
        @endif

        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input wire:model="email" id="email" name="email" type="email" class="mt-1 block w-full" required autocomplete="username" />
            <x-input-error class="mt-2" :messages="$errors->get('email')" />

            @if (auth()->user() instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! auth()->user()->hasVerifiedEmail())
                <div>
                    <p class="text-sm mt-2 text-charcoal">
                        {{ __('Your email address is unverified.') }}

                        <button wire:click.prevent="sendVerification" class="underline text-sm text-brand-slate hover:text-charcoal rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-teal">
                            {{ __('Click here to re-send the verification email.') }}
                        </button>
                    </p>

                    @if (session('status') === 'verification-link-sent')
                        <p class="mt-2 font-medium text-sm text-green-600">
                            {{ __('A new verification link has been sent to your email address.') }}
                        </p>
                    @endif
                </div>
            @endif
        </div>

        <div class="flex items-center gap-4">
            <x-primary-button>{{ __('Save') }}</x-primary-button>

            <x-action-message class="me-3" on="profile-updated">
                {{ __('Saved.') }}
            </x-action-message>
        </div>
    </form>
</section>
