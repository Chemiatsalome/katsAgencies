<?php

namespace Database\Seeders;

use Database\Seeders\Portfolios\ArchivedPortfolioSeederOne;
use Database\Seeders\Portfolios\ArchivedPortfolioSeederTwo;
use Database\Seeders\Portfolios\ArchivedPortfolioSeederThree;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            PermissionSeeder::class,
            UserSeeder::class,
            FinanceCategorySeeder::class,
            ArchivedPortfolioSeederOne::class,
            ArchivedPortfolioSeederTwo::class,
            ArchivedPortfolioSeederThree::class,
            TenantPortalDemoSeeder::class,
        ]);
    }
}
