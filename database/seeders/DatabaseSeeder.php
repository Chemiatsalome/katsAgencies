<?php

namespace Database\Seeders;

use Database\Seeders\Testing\TestingDataSeeder;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * Only genuinely essential reference data is created outside the
     * testing environment: roles, permissions, finance categories, legal
     * documents and subscription tiers. No administrator account, demo
     * landlord/tenant, demo portfolio, artificial financial record or
     * payment credential is ever created here outside APP_ENV=testing.
     * Real administrator provisioning is a separate, explicit step — see
     * `php artisan admin:create`.
     */
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            PermissionSeeder::class,
            FinanceCategorySeeder::class,
            LegalDocumentSeeder::class,
            PrivacyPolicyDraftSeeder::class,
            PlanTierSeeder::class,
        ]);

        if (app()->environment('testing')) {
            $this->call([
                UserSeeder::class,
                TestingDataSeeder::class,
            ]);
        }
    }
}
