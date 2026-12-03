<?php

use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $email = '';

    /**
     * Send a password reset link to the provided email address.
     *
     * Security audit finding: this used to surface Laravel's own
     * Password::RESET_LINK_SENT vs. "We can't find a user with that email
     * address." as a per-attempt field error — a classic user-enumeration
     * oracle (section 5: "password reset enumeration"), and had no rate
     * limit beyond the password broker's own per-email resend cooldown, so
     * an attacker could still rapid-fire many *different* addresses to map
     * out which ones are registered. Now: always the same response
     * regardless of whether the address exists, plus an IP-keyed limit.
     */
    public function sendPasswordResetLink(): void
    {
        $this->validate([
            'email' => ['required', 'string', 'email'],
        ]);

        $throttleKey = 'password-reset:'.request()->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            $this->addError('email', trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]));

            return;
        }

        RateLimiter::hit($throttleKey, 60);

        Password::sendResetLink($this->only('email'));

        $this->reset('email');

        session()->flash('status', __('passwords.sent'));
    }
}; ?>

<div>
    <div class="mb-4 text-sm text-brand-slate">
        {{ __('Forgot your password? No problem. Just let us know your email address and we will email you a password reset link that will allow you to choose a new one.') }}
    </div>

    <!-- Session Status -->
    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form wire:submit="sendPasswordResetLink">
        <!-- Email Address -->
        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input wire:model="email" id="email" class="block mt-1 w-full" type="email" name="email" required autofocus />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <div class="flex items-center justify-end mt-4">
            <x-loading-button target="sendPasswordResetLink" loading-text="Sending…">
                {{ __('Email Password Reset Link') }}
            </x-loading-button>
        </div>
    </form>
</div>
