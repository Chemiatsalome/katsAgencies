<?php

namespace Tests\Feature;

use App\Exceptions\CapacityExceededException;
use App\Models\LandlordSubscription;
use App\Models\PlanTier;
use App\Models\Property;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\PropertyProvisioningService;
use App\Services\SubscriptionService;
use Database\Seeders\PlanTierSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/**
 * Final subscription lifecycle verification, Section 3: "concurrent
 * property or unit creation at the capacity boundary." Same rationale as
 * RentCreditAllocationConcurrencyTest — the default SQLite test
 * connection has no real row-level locking, so lockForUpdate() there is
 * effectively a no-op. This runs against a disposable MySQL database to
 * prove two things: (1) PropertyProvisioningService::provision() really
 * locks the landlord's own User row before checking capacity, so a
 * genuinely concurrent second connection would have to wait rather than
 * read stale usage; (2) once that lock is respected, two provisioning
 * attempts at a landlord's exact capacity boundary can never both
 * succeed — the second correctly sees the first's committed usage and is
 * rejected, never allowed to also claim the last slot.
 *
 * As with the reference concurrency suite, true simultaneous multi-process
 * racing isn't reproduced inside one synchronous PHPUnit process — what's
 * proven is the locking mechanism the real race protection depends on,
 * plus correct sequential composition under that same discipline.
 */
class PropertyCapacityConcurrencyTest extends TestCase
{
    private const DB_NAME = 'kats_agencies_capacity_concurrency_test';

    private static bool $skip = false;

    private static ?string $skipReason = null;

    private static bool $prepared = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (self::$skip) {
            $this->markTestSkipped(self::$skipReason ?? 'Concurrency test environment unavailable.');
        }

        config(['database.connections.concurrency_test' => array_merge(
            config('database.connections.mysql'),
            ['database' => self::DB_NAME],
        )]);

        if (self::$prepared) {
            return;
        }

        self::$prepared = true;

        try {
            $bootstrap = new PDO(
                'mysql:host='.env('DB_HOST', '127.0.0.1').';port='.env('DB_PORT', '3306'),
                env('DB_USERNAME', 'root'),
                env('DB_PASSWORD', ''),
            );
            $bootstrap->exec('DROP DATABASE IF EXISTS `'.self::DB_NAME.'`');
            $bootstrap->exec('CREATE DATABASE `'.self::DB_NAME.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

            Artisan::call('migrate', ['--database' => 'concurrency_test', '--force' => true]);

            config(['database.default' => 'concurrency_test']);
            (new PlanTierSeeder)->run();
            config(['database.default' => 'sqlite']);
        } catch (\Throwable $e) {
            self::$skip = true;
            self::$skipReason = 'Concurrency test setup failed: '.$e->getMessage();
            $this->markTestSkipped(self::$skipReason);
        }
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();

        if (self::$skip || ! self::$prepared) {
            return;
        }

        try {
            DB::purge('concurrency_test');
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

    /** A fresh PDO connection to the throwaway database — genuinely independent of Laravel's own pooled connection. */
    private function rawConnection(): PDO
    {
        $pdo = new PDO(
            'mysql:host='.env('DB_HOST', '127.0.0.1').';port='.env('DB_PORT', '3306').';dbname='.self::DB_NAME,
            env('DB_USERNAME', 'root'),
            env('DB_PASSWORD', ''),
        );
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    /** A landlord on Free (1 property / 3 units / 0 team seats), ENFORCED mode, zero portfolio so far — exactly one property slot available. Caller must already have switched database.default to 'concurrency_test'. */
    private function landlordAtExactCapacity(): User
    {
        $landlord = User::factory()->create();

        $tier = PlanTier::where('key', 'free')->firstOrFail();
        $plan = SubscriptionPlan::where('plan_tier_id', $tier->id)->where('billing_period', 'monthly')->firstOrFail();

        LandlordSubscription::create([
            'user_id' => $landlord->id, 'status' => 'active', 'subscription_plan_id' => $plan->id,
            'current_period_start' => now()->subDays(5), 'current_period_end' => now()->addDays(25),
        ]);

        Setting::set('subscription_mode', SubscriptionService::MODE_ENFORCED);

        return $landlord;
    }

    private function minimalPropertyPayload(User $landlord, string $name): array
    {
        return ['landlord_id' => $landlord->id, 'name' => $name, 'type' => 'apartment'];
    }

    public function test_lock_for_update_on_the_landlords_own_user_row_genuinely_blocks_a_second_independent_connection(): void
    {
        $a = $this->rawConnection();
        $a->exec("INSERT INTO users (name, email, password, status, created_at, updated_at) VALUES ('CT Landlord', 'ct-cap-".uniqid()."@test.local', 'x', 'active', NOW(), NOW())");
        $landlordId = (int) $a->lastInsertId();

        $a->beginTransaction();
        $a->query("SELECT id FROM users WHERE id = {$landlordId} FOR UPDATE");

        $b = $this->rawConnection();
        $b->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $b->beginTransaction();

        $blocked = false;
        try {
            $b->query("SELECT id FROM users WHERE id = {$landlordId} FOR UPDATE");
        } catch (\PDOException $e) {
            $blocked = str_contains($e->getMessage(), 'Lock wait timeout') || str_contains($e->getMessage(), '1205');
        }
        $b->rollBack();

        $this->assertTrue($blocked, 'A second connection must genuinely wait on the landlord row A is still holding while provisioning — a no-op lock could never produce this.');

        $a->commit();
    }

    public function test_provision_issues_a_lock_for_update_on_the_landlords_own_user_row(): void
    {
        config(['database.default' => 'concurrency_test']);

        $landlord = $this->landlordAtExactCapacity();

        $queries = [];
        DB::connection('concurrency_test')->listen(function ($query) use (&$queries) {
            if (str_contains(strtolower($query->sql), 'for update')) {
                $queries[] = $query->sql;
            }
        });

        app(PropertyProvisioningService::class)->provision(
            $this->minimalPropertyPayload($landlord, 'CT Property 1'),
            'single',
            1,
            [],
        );

        $this->assertNotEmpty($queries, 'provision() must lock the landlord row for update before checking capacity.');
        $this->assertStringContainsString('from `users` where `id`', strtolower($queries[0]));

        config(['database.default' => 'sqlite']);
    }

    public function test_two_sequential_provisioning_attempts_at_the_exact_capacity_boundary_only_one_succeeds(): void
    {
        config(['database.default' => 'concurrency_test']);

        $landlord = $this->landlordAtExactCapacity();

        app(PropertyProvisioningService::class)->provision(
            $this->minimalPropertyPayload($landlord, 'CT Property 1'),
            'single',
            1,
            [],
        );

        $this->assertEquals(
            1,
            Property::on('concurrency_test')->where('landlord_id', $landlord->id)->where('status', 'active')->count(),
        );

        try {
            app(PropertyProvisioningService::class)->provision(
                $this->minimalPropertyPayload($landlord, 'CT Property 2'),
                'single',
                1,
                [],
            );
            $this->fail('A second property at a landlord already at their exact Free-tier capacity must be rejected.');
        } catch (CapacityExceededException $e) {
            $this->assertSame('properties', $e->limitType);
        } finally {
            $this->assertEquals(
                1,
                Property::on('concurrency_test')->where('landlord_id', $landlord->id)->count(),
                'The rejected second attempt must not have created a partial row — the landlord must never end up over capacity.',
            );
            config(['database.default' => 'sqlite']);
        }
    }
}
