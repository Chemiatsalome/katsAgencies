<?php

namespace App\Livewire\ManagerInvitations;

use App\Models\Manager;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.guest')]
class Accept extends Component
{
    public Manager $manager;

    public string $password = '';

    public string $password_confirmation = '';

    public function mount(string $token): void
    {
        $this->manager = Manager::with('landlord', 'properties')
            ->where('token', $token)
            ->firstOrFail();
    }

    /**
     * Security audit finding: isUsable() was checked before the
     * transaction, which itself never locked the Manager row or re-checked
     * usability — two concurrent submits of the same invite link could
     * both pass that check before either wrote status='active', each
     * racing to create its own User for the same email (the DB's unique
     * constraint would catch the second one, but as a raw exception, not
     * the friendly message below). Locking the row for the whole operation
     * closes the window, same pattern as TenantInvitations\Accept.
     */
    public function register(): void
    {
        $this->validate([
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        $user = DB::transaction(function () {
            $locked = Manager::where('id', $this->manager->id)->lockForUpdate()->first();

            if (! $locked || ! $locked->isUsable()) {
                return null;
            }

            // A defensive re-check, not just a UX nicety: the invited email
            // could have been claimed by a different account between
            // mount() and this submit — without it, User::create() below
            // throws a raw unique-constraint exception instead of a message
            // the manager can actually do something with.
            if (User::where('email', $locked->email)->exists()) {
                return null;
            }

            $user = User::create([
                'name' => $locked->name,
                'email' => $locked->email,
                'password' => Hash::make($this->password),
                'email_verified_at' => now(),
                'status' => 'active',
            ]);
            $user->assignRole('manager');
            $user->syncPermissions($locked->permissions ?? []);

            $locked->update([
                'user_id' => $user->id,
                'status' => 'active',
                'activated_at' => now(),
            ]);

            return $user;
        });

        $this->manager->refresh();

        if (! $user) {
            $this->addError('password', $this->manager->isUsable()
                ? 'An account already exists for this email address. Contact the landlord who invited you.'
                : 'This invitation is no longer available.');

            return;
        }

        // Mirrors tenant_registered on the tenant-invitation side — the
        // landlord who sent this invite previously had no way to know it
        // had actually been accepted short of checking the Managers list.
        app(NotificationService::class)->notify(
            $this->manager->landlord,
            'manager_registered',
            'New Manager Joined Your Team',
            "{$this->manager->name} accepted their invitation and can now access your account.",
            ['in_app'],
            $this->manager,
        );

        Auth::login($user);

        $this->redirectRoute('manager.dashboard', navigate: true);
    }

    public function render()
    {
        return view('livewire.manager-invitations.accept');
    }
}
