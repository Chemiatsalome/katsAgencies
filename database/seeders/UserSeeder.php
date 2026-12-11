<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Synthetic admin + demo landlord accounts for the automated test suite
 * only. Real administrator provisioning is handled exclusively by the
 * `admin:create` console command (App\Console\Commands\CreateAdministrator)
 * — never by a database seeder, so no run of this seeder can ever create,
 * reset or promote a real account outside APP_ENV=testing.
 */
class UserSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing')) {
            return;
        }

        $admin = User::firstOrCreate(
            ['email' => 'admin@katsagencies.test'],
            [
                'name' => 'Kats Agencies Admin',
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
                'must_change_password' => false,
            ]
        );
        $admin->syncRoles(['admin']);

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
