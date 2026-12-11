<?php

namespace Tests\Feature;

use App\Mail\AdminWelcomeMail;
use App\Models\House;
use App\Models\LandlordSetting;
use App\Models\LegalDocument;
use App\Models\PlanTier;
use App\Models\Property;
use App\Models\RentCharge;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use App\Models\Tenancy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PaymentGatewayService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PDO;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Clean-initialization safety verified against a disposable MySQL 8.4
 * database — matching the deployed staging server's MySQL version — not
 * SQLite. SQLite's in-memory test connection has no real row-level
 * locking and no real strict-mode/collation behaviour, so the same
 * confidence PropertyCapacityConcurrencyTest established for capacity
 * locking applies here to initialization safety: this proves the
 * behaviour on the actual database engine being deployed to, not just
 * the DBMS-agnostic parts of the logic.
 *
 * No existing/business/deployed database is touched — this creates and
 * drops its own disposable database on the same local MySQL server the
 * rest of this app's test suite already uses for concurrency testing.
 */
class MySqlCleanInitializationTest extends TestCase
{
    private const DB_NAME = 'kats_agencies_clean_init_test';

    private static bool $skip = false;

    private static ?string $skipReason = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (self::$skip) {
            $this->markTestSkipped(self::$skipReason ?? 'MySQL clean-initialization test environment unavailable.');
        }

        config(['database.connections.clean_init_test' => array_merge(
            config('database.connections.mysql'),
            ['database' => self::DB_NAME],
        )]);

        try {
            $bootstrap = new PDO(
                'mysql:host='.env('DB_HOST', '127.0.0.1').';port='.env('DB_PORT', '3306'),
                env('DB_USERNAME', 'root'),
                env('DB_PASSWORD', ''),
            );
            $bootstrap->exec('DROP DATABASE IF EXISTS `'.self::DB_NAME.'`');
            $bootstrap->exec('CREATE DATABASE `'.self::DB_NAME.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

            Artisan::call('migrate', ['--database' => 'clean_init_test', '--force' => true]);
        } catch (\Throwable $e) {
            self::$skip = true;
            self::$skipReason = 'MySQL clean-initialization test setup failed: '.$e->getMessage();
            $this->markTestSkipped(self::$skipReason);
        }
    }

    protected function tearDown(): void
    {
        if (! self::$skip) {
            DB::purge('clean_init_test');

            try {
                $bootstrap = new PDO(
                    'mysql:host='.env('DB_HOST', '127.0.0.1').';port='.env('DB_PORT', '3306'),
                    env('DB_USERNAME', 'root'),
                    env('DB_PASSWORD', ''),
                );
                $bootstrap->exec('DROP DATABASE IF EXISTS `'.self::DB_NAME.'`');
            } catch (\Throwable $e) {
                // Best-effort cleanup — never let teardown failure mask a real test result.
            }
        }

        parent::tearDown();
    }

    /** Runs $callback with database.default = clean_init_test AND the app's detected environment overridden to 'production', restoring both afterward. */
    private function againstMysqlAsNonTestingEnvironment(callable $callback): void
    {
        $originalConnection = config('database.default');
        $originalEnv = app()['env'];

        config(['database.default' => 'clean_init_test']);
        app()->instance('env', 'production');

        try {
            $callback();
        } finally {
            app()->instance('env', $originalEnv);
            config(['database.default' => $originalConnection]);
        }
    }

    public function test_fresh_staging_like_mysql_initialization_creates_only_essential_data(): void
    {
        $this->againstMysqlAsNonTestingEnvironment(function () {
            (new DatabaseSeeder)->run();

            $this->assertSame(0, User::on('clean_init_test')->count());
            $this->assertSame(0, Property::on('clean_init_test')->count());
            $this->assertTrue(Role::on('clean_init_test')->where('name', 'admin')->exists());
            $this->assertGreaterThan(0, PlanTier::on('clean_init_test')->count());
            $this->assertGreaterThan(0, LegalDocument::on('clean_init_test')->count());
        });
    }

    public function test_fresh_production_like_mysql_initialization_creates_only_essential_data(): void
    {
        // Same code path as staging — DatabaseSeeder has no staging/production
        // distinction, only testing vs. not — verified independently here
        // against its own disposable database rather than assumed identical.
        $this->againstMysqlAsNonTestingEnvironment(function () {
            (new DatabaseSeeder)->run();

            $this->assertSame(0, User::on('clean_init_test')->count());
            $this->assertSame(0, Tenant::on('clean_init_test')->count());
        });
    }

    public function test_admin_create_works_against_a_real_mysql_database(): void
    {
        Mail::fake();

        $this->againstMysqlAsNonTestingEnvironment(function () {
            (new RoleSeeder)->run();

            $this->artisan('admin:create', ['--name' => 'MySQL Admin', '--email' => 'mysqladmin@example.test'])
                ->expectsQuestion('Password (min 10 characters, letters and numbers)', 'Str0ngPassw0rd!')
                ->expectsQuestion('Confirm password', 'Str0ngPassw0rd!')
                ->assertExitCode(0);

            $admin = User::on('clean_init_test')->where('email', 'mysqladmin@example.test')->firstOrFail();
            $this->assertTrue($admin->hasRole('admin'));
            $this->assertTrue(Hash::check('Str0ngPassw0rd!', $admin->password));
        });

        Mail::assertNothingSent();
    }

    public function test_repeated_mysql_initialization_preserves_every_customization_and_existing_record(): void
    {
        $this->againstMysqlAsNonTestingEnvironment(function () {
            (new DatabaseSeeder)->run();

            // 1. Real administrator: own credentials, own privileges.
            $admin = User::on('clean_init_test')->create([
                'name' => 'Real Admin', 'email' => 'realadmin@example.test', 'password' => Hash::make('RealAdminP4ss!'),
            ]);
            $admin->syncRoles(['admin']);

            // 2. Intentionally emptied landlord role permissions.
            $landlordRole = Role::on('clean_init_test')->where('name', 'landlord')->firstOrFail();
            $landlordRole->syncPermissions([]);

            // 3. Customized subscription pricing.
            $starterMonthly = SubscriptionPlan::on('clean_init_test')
                ->whereHas('tier', fn ($q) => $q->where('key', 'starter'))
                ->where('billing_period', 'monthly')->firstOrFail();
            $starterMonthly->update(['price' => 777]);

            // 4. Existing legal document revision.
            $terms = LegalDocument::on('clean_init_test')->where('type', LegalDocument::TYPE_TERMS)->latest('id')->firstOrFail();
            $originalTermsContent = $terms->content;

            // 5. Subscription enforcement setting.
            Setting::on('clean_init_test')->create(['key' => 'subscription_mode', 'value' => 'notice_period']);

            // 6. Real landlord with collection preferences, payment credentials, and a financial record.
            $landlord = User::on('clean_init_test')->create([
                'name' => 'Real Landlord', 'email' => 'reallandlord@example.test', 'password' => Hash::make('password'),
            ]);
            $landlord->syncRoles(['landlord']);

            $gateway = app(PaymentGatewayService::class);
            $gateway->confirmCollectionMethod($landlord->id, 'manual');

            $property = Property::on('clean_init_test')->create(['landlord_id' => $landlord->id, 'name' => 'Real Property', 'status' => 'active']);
            $block = \App\Models\Block::on('clean_init_test')->create(['property_id' => $property->id, 'name' => 'A']);
            $house = House::on('clean_init_test')->create([
                'block_id' => $block->id, 'house_number' => '1', 'type' => 'other',
                'monthly_rent' => 10000, 'deposit_amount' => 10000, 'status' => 'vacant',
                'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'shared',
            ]);
            $tenant = Tenant::on('clean_init_test')->create(['name' => 'Real Tenant', 'phone' => '0700009999', 'payment_due_day' => 1]);
            $tenancy = Tenancy::on('clean_init_test')->create([
                'tenant_id' => $tenant->id, 'house_id' => $house->id, 'move_in_date' => '2026-01-01',
                'monthly_rent' => 10000, 'deposit_required' => 10000, 'status' => 'active',
            ]);
            $charge = RentCharge::on('clean_init_test')->create([
                'tenancy_id' => $tenancy->id, 'period_year' => 2026, 'period_month' => 1,
                'due_date' => '2026-01-01', 'amount_expected' => 10000, 'status' => 'unpaid',
            ]);

            // Reseed — simulating a redeploy running `migrate --seed` again.
            (new DatabaseSeeder)->run();

            $this->assertTrue(Hash::check('RealAdminP4ss!', $admin->fresh()->password));
            $this->assertTrue($admin->fresh()->hasRole('admin'));

            $this->assertCount(0, $landlordRole->fresh()->permissions);

            $this->assertEquals(777, (float) $starterMonthly->fresh()->price);

            $this->assertSame($originalTermsContent, $terms->fresh()->content);

            $this->assertSame('notice_period', Setting::on('clean_init_test')->where('key', 'subscription_mode')->value('value'));

            $this->assertTrue($gateway->isCollectionMethodConfirmed($landlord->id));
            $this->assertFalse($gateway->isDirectlyConfigured($landlord->id));
            $this->assertNull(LandlordSetting::on('clean_init_test')->where('user_id', $landlord->id)->where('key', 'payout_shortcode')->value('value'));

            $this->assertDatabaseHas('rent_charges', ['id' => $charge->id, 'amount_expected' => 10000, 'status' => 'unpaid'], 'clean_init_test');
        });
    }
}
