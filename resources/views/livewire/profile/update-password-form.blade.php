<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

new class extends Component
{
    public string $current_password = '';
    public string $password = '';
    public string $password_confirmation = '';

    // Pre-deployment hardening (SA-10) — see logoutOtherBrowserSessions()'s
    // own docblock.
    public string $sessions_password = '';

    public bool $confirmingLogoutOtherBrowserSessions = false;

    /**
     * Update the password for the currently authenticated user.
     */
    public function updatePassword(): void
    {
        try {
            $validated = $this->validate([
                'current_password' => ['required', 'string', 'current_password'],
                'password' => ['required', 'string', Password::defaults(), 'confirmed'],
            ]);
        } catch (ValidationException $e) {
            $this->reset('current_password', 'password', 'password_confirmation');

            throw $e;
        }

        Auth::user()->update([
            'password' => Hash::make($validated['password']),
            // Clears the forced-change gate (EnsurePasswordHasBeenChanged)
            // the moment a real, self-chosen password is actually set —
            // a no-op update for anyone who wasn't on a default anyway.
            'must_change_password' => false,
        ]);

        $this->reset('current_password', 'password', 'password_confirmation');

        $this->dispatch('password-updated');
    }

    public function confirmLogoutOtherBrowserSessions(): void
    {
        $this->sessions_password = '';
        $this->confirmingLogoutOtherBrowserSessions = true;
    }

    public function cancelLogoutOtherBrowserSessions(): void
    {
        $this->confirmingLogoutOtherBrowserSessions = false;
    }

    /**
     * Pre-deployment hardening (SA-10) — previously there was no way for a
     * user (including an administrator) who suspected their session had
     * been compromised on another device to end that session without also
     * being forced to pick a brand-new password. Laravel's own
     * logoutOtherDevices() re-hashes the current password (same password,
     * new hash) — AuthenticateSession (now registered globally, see
     * bootstrap/app.php) detects that mismatch on every *other* session's
     * next request and logs it out there. This device's own session is
     * never affected.
     */
    public function logoutOtherBrowserSessions(): void
    {
        $this->validate(['sessions_password' => ['required', 'string', 'current_password']]);

        Auth::guard('web')->logoutOtherDevices($this->sessions_password);

        $this->sessions_password = '';
        $this->confirmingLogoutOtherBrowserSessions = false;

        $this->dispatch('other-browser-sessions-logged-out');
    }
}; ?>

<div>
<section>
    <header>
        <h2 class="text-lg font-medium text-charcoal">
            {{ __('Update Password') }}
        </h2>

        <p class="mt-1 text-sm text-brand-slate">
            {{ __('Ensure your account is using a long, random password to stay secure.') }}
        </p>
    </header>

    @if (auth()->user()->must_change_password)
        <div class="mt-4 rounded-md bg-warning/10 border border-warning/30 text-charcoal text-sm px-4 py-3">
            You're signed in with a temporary, shared password — please set your own below before continuing. Nothing
            else is reachable until you do.
        </div>
    @endif

    <form wire:submit="updatePassword" class="mt-6 space-y-6">
        <div>
            <x-input-label for="update_password_current_password" :value="__('Current Password')" />
            <x-text-input wire:model="current_password" id="update_password_current_password" name="current_password" type="password" class="mt-1 block w-full" autocomplete="current-password" />
            <x-input-error :messages="$errors->get('current_password')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="update_password_password" :value="__('New Password')" />
            <x-text-input wire:model="password" id="update_password_password" name="password" type="password" class="mt-1 block w-full" autocomplete="new-password" />
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="update_password_password_confirmation" :value="__('Confirm Password')" />
            <x-text-input wire:model="password_confirmation" id="update_password_password_confirmation" name="password_confirmation" type="password" class="mt-1 block w-full" autocomplete="new-password" />
            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
        </div>

        <div class="flex items-center gap-4">
            <x-primary-button>{{ __('Save') }}</x-primary-button>

            <x-action-message class="me-3" on="password-updated">
                {{ __('Saved.') }}
            </x-action-message>
        </div>
    </form>
</section>

<section class="mt-10 pt-10 border-t border-brand-border">
    <header>
        <h2 class="text-lg font-medium text-charcoal">{{ __('Log Out Other Browser Sessions') }}</h2>

        <p class="mt-1 text-sm text-brand-slate">
            {{ __('If you suspect another device or browser has access to your account, confirm your password below to log out everywhere else. This device stays signed in.') }}
        </p>
    </header>

    <div class="mt-4">
        @if (! $confirmingLogoutOtherBrowserSessions)
            <button type="button" wire:click="confirmLogoutOtherBrowserSessions" wire:loading.attr="disabled" wire:target="confirmLogoutOtherBrowserSessions" class="text-sm text-danger hover:underline font-medium disabled:opacity-50">
                {{ __('Log Out Other Browser Sessions') }}
            </button>
        @else
            <div class="space-y-3 max-w-md">
                <div>
                    <x-input-label for="sessions_password" :value="__('Confirm your current password')" />
                    <x-text-input wire:model="sessions_password" id="sessions_password" type="password" class="mt-1 block w-full" autocomplete="current-password" />
                    <x-input-error :messages="$errors->get('sessions_password')" class="mt-2" />
                </div>
                <div class="flex items-center gap-3">
                    <x-primary-button type="button" wire:click="logoutOtherBrowserSessions" wire:loading.attr="disabled" wire:target="logoutOtherBrowserSessions">
                        {{ __('Log Out Other Browser Sessions') }}
                    </x-primary-button>
                    <x-secondary-button type="button" wire:click="cancelLogoutOtherBrowserSessions">{{ __('Cancel') }}</x-secondary-button>
                    <x-action-message on="other-browser-sessions-logged-out">
                        {{ __('Done.') }}
                    </x-action-message>
                </div>
            </div>
        @endif
    </div>
</section>
</div>
