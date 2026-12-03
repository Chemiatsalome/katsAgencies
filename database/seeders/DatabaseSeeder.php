<?php

namespace Database\Seeders;

use App\Models\LandlordSetting;
use App\Models\User;
use App\Services\PaymentGatewayService;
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
            LegalDocumentSeeder::class,
            PlanTierSeeder::class,
        ]);

        // Demo portfolio/tenant data only — phpunit.xml forces APP_ENV=testing
        // for every test run, so this keeps the full suite's reliance on
        // $this->seed() producing a real demo landlord/tenancies completely
        // unchanged. A real `php artisan db:seed` on a local or production
        // environment (APP_ENV=local/production) now seeds only the admin
        // (and the landlord UserSeeder itself still creates — see its own
        // comment for why that one stays).
        if (app()->environment('testing')) {
            $this->call([
                ArchivedPortfolioSeederOne::class,
                ArchivedPortfolioSeederTwo::class,
                ArchivedPortfolioSeederThree::class,
                TenantPortalDemoSeeder::class,
            ]);
        }

        // This demo landlord comes out of the seeders above already running
        // a full portfolio with real tenants, charges and payments — the
        // same real-world signal the collection-method-onboarding backfill
        // migration (2026_10_30_210757) uses to grandfather an actual
        // existing landlord past the mandatory onboarding step. A freshly
        // seeded demo account represents that same "already operating"
        // landlord, not a brand new signup, so it's confirmed here the
        // same way rather than surfacing the onboarding banner on every
        // fresh `db:seed` run (and in every test built on top of it).
        //
        // Defaults to 'direct' with a fake shortcode/passkey on file, never
        // the discontinued 'platform' value (see PaymentGatewayService's
        // class docblock) — Kats no longer collects rent on any landlord's
        // behalf, including freshly seeded demo ones. 'direct' (rather than
        // 'manual') keeps every demo/test landlord's M-Pesa collection path
        // genuinely working out of the box, matching what 'platform' used
        // to provide unconditionally before this change — a large number
        // of feature tests build real tenant M-Pesa payments on top of
        // $this->seed()'s landlord without configuring a collection method
        // themselves.
        $gateway = app(PaymentGatewayService::class);
        foreach (User::role('landlord')->get() as $landlord) {
            if (! $gateway->isCollectionMethodConfirmed($landlord->id)) {
                $gateway->confirmCollectionMethod($landlord->id, 'direct');
            }

            if (! $gateway->isDirectlyConfigured($landlord->id)) {
                LandlordSetting::set($landlord->id, 'payout_shortcode_type', 'paybill');
                LandlordSetting::set($landlord->id, 'payout_shortcode', '174379');
                LandlordSetting::setEncrypted($landlord->id, 'mpesa_passkey', 'demo-passkey');
            }
        }
    }
}
