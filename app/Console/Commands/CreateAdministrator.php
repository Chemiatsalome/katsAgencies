<?php

namespace App\Console\Commands;

use App\Mail\AdminWelcomeMail;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Throwable;

/**
 * The only way a real administrator account is ever created. No seeder
 * creates one, hardcodes a password, or prints one to the console — the
 * password is entered interactively (hidden input, never a CLI argument,
 * never logged) and hashed immediately. Intended to be run over an
 * authorized SSH session; Laravel Forge's non-interactive "Commands" panel
 * cannot supply hidden input and must not be used for this command.
 *
 * Deliberately refuses to touch an existing email at all — this command
 * only ever creates a brand-new row. It never promotes, re-roles or
 * modifies an existing user, so it cannot be used (accidentally or
 * otherwise) for silent privilege escalation. Use `admin:reset-password`
 * for the one narrow, explicitly-confirmed exception: remediating an
 * existing administrator account still carrying the historical default
 * password.
 */
#[Signature('admin:create {--name=} {--email=}')]
#[Description('Create a new administrator account with an interactively-entered password. Run over SSH, never via a non-interactive command runner.')]
class CreateAdministrator extends Command
{
    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('This command requires an interactive terminal to accept the password securely. Run it over an authorized SSH session — never through Laravel Forge\'s non-interactive Commands panel or any other non-interactive runner.');

            return self::FAILURE;
        }

        $name = trim((string) ($this->option('name') ?: $this->ask('Administrator name')));
        $email = trim((string) ($this->option('email') ?: $this->ask('Administrator email')));

        $validator = Validator::make(
            ['name' => $name, 'email' => $email],
            ['name' => ['required', 'string', 'max:255'], 'email' => ['required', 'string', 'email', 'max:255']],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        if (User::where('email', $email)->exists()) {
            $this->error("An account with the email {$email} already exists. This command only creates new administrator accounts — it will never modify, promote or reset an existing user. Use admin:reset-password for an existing administrator's credentials.");

            return self::FAILURE;
        }

        $password = $this->secret('Password (min 10 characters, letters and numbers)');
        $confirmation = $this->secret('Confirm password');

        if ($password !== $confirmation) {
            $this->error('Passwords did not match. No account was created.');

            return self::FAILURE;
        }

        $passwordValidator = Validator::make(
            ['password' => $password],
            ['password' => ['required', 'string', Password::defaults()]],
        );

        if ($passwordValidator->fails()) {
            foreach ($passwordValidator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $admin = User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'email_verified_at' => now(),
            'must_change_password' => false,
        ]);
        $admin->syncRoles(['admin']);

        // Security audit trail — never includes the password. Logged
        // separately from the User model's own activity log (which only
        // tracks its 'status' column) because account creation via this
        // command is a distinct security-relevant event worth its own record.
        activity()->performedOn($admin)->event('admin_account_created')
            ->withProperties(['email' => $admin->email, 'name' => $admin->name, 'created_via' => 'admin:create'])
            ->log('Administrator account created via admin:create');

        // The account is already fully created and usable at this point —
        // a notification failure below must never be allowed to look like
        // the account itself failed to create, and must never be retried
        // (which could otherwise produce a duplicate notification).
        if (config('app.send_admin_welcome_email')) {
            try {
                Mail::to($admin->email)->send(new AdminWelcomeMail($admin->email));
                activity()->performedOn($admin)->event('admin_welcome_notification_sent')
                    ->withProperties(['email' => $admin->email])
                    ->log('Administrator welcome notification sent');
            } catch (Throwable $e) {
                Log::warning('Administrator welcome notification failed to send.', ['email' => $admin->email, 'error' => $e->getMessage()]);
                activity()->performedOn($admin)->event('admin_welcome_notification_failed')
                    ->withProperties(['email' => $admin->email, 'error' => $e->getMessage()])
                    ->log('Administrator welcome notification failed to send');
                $this->warn("The account was created, but the welcome notification could not be sent: {$e->getMessage()}");
            }
        }

        $this->info("Administrator account created for {$email}.");

        return self::SUCCESS;
    }
}
