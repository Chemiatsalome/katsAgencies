<?php

namespace Database\Seeders;

use App\Mail\AdminWelcomeMail;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $temporaryPassword = 'password';

        $admin = User::firstOrCreate(
            ['email' => 'admin@katsagencies.test'],
            [
                'name' => 'Kats Agencies Admin',
                'password' => Hash::make($temporaryPassword),
                'email_verified_at' => now(),
                // A known, shared default — forced to change before this
                // account can reach anything else (see
                // EnsurePasswordHasBeenChanged) outside the test
                // environment. Every test that acts as the seeded admin
                // via a real HTTP request assumes it's immediately usable,
                // not mid-forced-change, so this stays false under
                // phpunit's APP_ENV=testing.
                'must_change_password' => ! app()->environment('testing'),
            ]
        );
        $admin->syncRoles(['admin']);

        // Only on the one run that actually creates this row — a seed
        // re-run against an existing admin (firstOrCreate found it, didn't
        // insert) must never re-send this, since the plaintext password it
        // quotes is only ever correct at creation time.
        //
        // Deliberately NOT gated on `!app()->environment('testing')` alone
        // — that only protects phpunit runs. A disposable verification seed
        // (e.g. `APP_ENV=production php artisan db:seed` against a
        // throwaway database to check migrations/seeders behave correctly
        // in a production-like environment) is not "testing" either, so
        // that guard alone previously still sent a real email to a real
        // inbox with a real password during what was meant to be a safe,
        // disposable check. Sending real mail now requires a second,
        // explicit opt-in that a genuine production bootstrap sets on
        // purpose — no environment name alone can trigger it. The
        // password is always written to the console instead, which is
        // all a real first-deploy operator needs.
        if ($admin->wasRecentlyCreated) {
            if ($this->command) {
                $this->command->getOutput()->writeln(
                    "<comment>Admin account created — temporary password: {$temporaryPassword}</comment>"
                );
            }

            if (! app()->environment('testing') && config('app.send_admin_welcome_email')) {
                Mail::to($admin->email)->send(new AdminWelcomeMail($admin->email, $temporaryPassword));
            }
        }

        // Demo landlord only — phpunit.xml forces APP_ENV=testing for every
        // test run, and the Portfolio/TenantPortalDemo seeders (see
        // DatabaseSeeder) look this exact account up by email and fail
        // outright if it doesn't exist, so it has to stay available
        // whenever those run. A real local/production `db:seed` now seeds
        // only the admin.
        if (app()->environment('testing')) {
            $landlord = User::firstOrCreate(
                ['email' => 'landlord@katsagencies.test'],
                [
                    'name' => 'Kats Agencies Landlord',
                    'password' => Hash::make('password'),
                    'email_verified_at' => now(),
                ]
            );
            $landlord->syncRoles(['landlord']);
        }
    }
}
