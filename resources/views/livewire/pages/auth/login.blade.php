<?php

use App\Livewire\Forms\LoginForm;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public LoginForm $form;

    /**
     * Handle an incoming authentication request.
     */
    public function login(): void
    {
        $this->validate();

        $this->form->authenticate();

        Session::regenerate();

        // Always land on the role-appropriate dashboard — never a stale
        // intended URL left over from a previous (possibly different-role)
        // session, since that can point at a route the new user can't access.
        $this->redirect(route('dashboard', absolute: false), navigate: true);
    }
}; ?>

<div>
    <p class="flex items-center gap-2 text-xs font-semibold text-gold-dark uppercase tracking-[0.2em] mb-2">
        <span class="h-1.5 w-1.5 rounded-full bg-gold-dark"></span>
        Welcome back
    </p>
    <h1 class="text-2xl font-bold text-charcoal tracking-tight mb-6">Log in to your account</h1>

    <!-- Session Status -->
    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form wire:submit="login">
        <!-- Email Address -->
        <div>
            <label for="email" class="block text-xs font-semibold text-brand-slate uppercase tracking-wide">{{ __('Email') }}</label>
            <input wire:model="form.email" id="email" type="email" name="email" required autofocus autocomplete="username"
                   class="block mt-2 w-full rounded-lg border-brand-border focus:border-gold focus:ring-gold shadow-sm transition-colors">
            <x-input-error :messages="$errors->get('form.email')" class="mt-2" />
        </div>

        <!-- Password -->
        <div class="mt-5">
            <label for="password" class="block text-xs font-semibold text-brand-slate uppercase tracking-wide">{{ __('Password') }}</label>
            <input wire:model="form.password" id="password" type="password" name="password" required autocomplete="current-password"
                   class="block mt-2 w-full rounded-lg border-brand-border focus:border-gold focus:ring-gold shadow-sm transition-colors">
            <x-input-error :messages="$errors->get('form.password')" class="mt-2" />
        </div>

        <!-- Remember Me -->
        <div class="flex items-center justify-between mt-5">
            <label for="remember" class="inline-flex items-center">
                <input wire:model="form.remember" id="remember" type="checkbox" class="rounded border-brand-border text-gold-dark shadow-sm focus:ring-gold" name="remember">
                <span class="ms-2 text-sm text-brand-slate">{{ __('Remember me') }}</span>
            </label>

            @if (Route::has('password.request'))
                <a class="text-sm font-medium text-gold-dark hover:underline" href="{{ route('password.request') }}" wire:navigate>
                    {{ __('Forgot your password?') }}
                </a>
            @endif
        </div>

        <x-loading-button variant="guest" target="login" loading-text="Logging in…" class="mt-7 w-full">
            {{ __('Log in') }}
        </x-loading-button>
    </form>

    <p class="text-center text-sm text-brand-slate mt-6">
        {{ __("Don't have an account?") }}
        <a href="{{ route('register') }}" wire:navigate class="text-gold-dark hover:underline font-semibold">{{ __('Sign up') }}</a>
    </p>

    <p class="text-center text-sm mt-2">
        <a href="{{ url('/') }}" wire:navigate class="text-brand-slate hover:text-charcoal">← {{ __('Back to home') }}</a>
    </p>
</div>
