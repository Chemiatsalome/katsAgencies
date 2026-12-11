<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * The safe, explicit remediation path for an existing administrator
 * account that may still be using the historical shared default password.
 * Never runs automatically — an operator must invoke it, confirm the
 * detected risk, and enter the replacement password interactively (hidden
 * input, never a CLI argument, never logged, never emailed).
 *
 * Deliberately a no-op (exits successfully, changes nothing) when the
 * target account's current password does not match the known default —
 * this command only ever remediates the one specific, confirmed risk; it
 * is not a general-purpose password-reset tool.
 */
#[Signature('admin:reset-password {--email=}')]
#[Description('Check whether an administrator account still uses the historical default password and, only after explicit confirmation, replace it with an interactively-entered one.')]
class ResetAdministratorPassword extends Command
{
    private const KNOWN_DEFAULT_PASSWORD = 'password';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('This command requires an interactive terminal to accept the new password securely. Run it over an authorized SSH session.');

            return self::FAILURE;
        }

        $email = trim((string) ($this->option('email') ?: $this->ask('Administrator email to check')));

        $admin = User::where('email', $email)->first();

        if (! $admin || ! $admin->hasRole('admin')) {
            $this->error("No administrator account found for {$email}.");

            return self::FAILURE;
        }

        if (! Hash::check(self::KNOWN_DEFAULT_PASSWORD, $admin->password)) {
            $this->info("This account's password does not match the known default. No changes made.");

            return self::SUCCESS;
        }

        $this->warn("The account for {$email} is still using the historical default password.");

        if (! $this->confirm('Reset it now?', false)) {
            $this->info('No changes made.');

            return self::SUCCESS;
        }

        $password = $this->secret('New password (min 10 characters, letters and numbers)');
        $confirmation = $this->secret('Confirm new password');

        if ($password !== $confirmation) {
            $this->error('Passwords did not match. No changes made.');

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

        $admin->forceFill([
            'password' => Hash::make($password),
            'must_change_password' => false,
            // Regenerating invalidates any existing "remember me" cookie —
            // the old token value can no longer match.
            'remember_token' => Str::random(60),
        ])->save();

        // AuthenticateSession (registered globally in bootstrap/app.php)
        // would catch this on the account's next request anyway, since it
        // compares the session's stored password hash to the current one —
        // but deleting the session rows outright invalidates every existing
        // session immediately, not just on that account's next request.
        DB::table('sessions')->where('user_id', $admin->id)->delete();

        activity()->performedOn($admin)->event('admin_password_reset')
            ->withProperties(['email' => $admin->email])
            ->log('Administrator password reset via admin:reset-password (known-default remediation)');

        $this->info("Password updated for {$email}. Existing sessions and remember-me credentials have been invalidated.");

        return self::SUCCESS;
    }
}
