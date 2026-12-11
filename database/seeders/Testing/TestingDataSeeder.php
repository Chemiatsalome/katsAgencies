<?php

namespace Database\Seeders\Testing;

use App\Models\LandlordSetting;
use App\Models\User;
use App\Services\PaymentGatewayService;
use Illuminate\Database\Seeder;

/**
 * Synthetic portfolio, tenant-portal and payment-configuration fixtures.
 * Called only from DatabaseSeeder's APP_ENV=testing branch — never reaches
 * a real staging or production database. See UserSeeder for the synthetic
 * demo landlord this portfolio data is attached to.
 */
class TestingDataSeeder extends Seeder
{
    public function run(): void
    {
        // Self-guarded, not just unreachable through the normal caller
        // chain — a direct `db:seed --class=...` against this class must
        // also be a no-op outside testing. The sub-seeders called below
        // are independently self-guarded too (see PortfolioSeeder::run()
        // and TenantPortalDemoSeeder::run()), so this is defense in depth,
        // not the only protection.
        if (! app()->environment('testing')) {
            return;
        }

        $this->call([
            BaobabCourtSeeder::class,
            PalmGroveApartmentsSeeder::class,
            CedarHeightsSeeder::class,
            TenantPortalDemoSeeder::class,
        ]);

        // This demo landlord comes out of the seeders above already running
        // a full portfolio with synthetic tenants, charges and payments —
        // the same real-world signal the collection-method-onboarding
        // backfill migration (2026_10_30_210757) uses to grandfather an
        // actual existing landlord past the mandatory onboarding step. A
        // freshly seeded demo account represents that same "already
        // operating" landlord, not a brand new signup, so it's confirmed
        // here the same way rather than surfacing the onboarding banner on
        // every fresh test run built on top of this fixture.
        //
        // Defaults to 'direct' with a fake shortcode/passkey on file, never
        // the discontinued 'platform' value — Kats never collects rent on
        // any landlord's behalf. This fixture is only ever reachable under
        // APP_ENV=testing (see DatabaseSeeder) — a real landlord's payment
        // configuration is never touched by any seeder.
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
