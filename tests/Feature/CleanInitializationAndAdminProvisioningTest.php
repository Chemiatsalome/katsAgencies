<?php

namespace Tests\Feature;

use App\Models\LandlordSetting;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PaymentGatewayService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlanTierSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\Testing\BaobabCourtSeeder;
use Database\Seeders\Testing\TenantPortalDemoSeeder;
use Database\Seeders\Testing\TestingDataSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CleanInitializationAndAdminProvisioningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Only the 'admin'/'landlord' roles — never any demo user, so the
        // "no demo accounts" assertions below stay meaningful.
        $this->seed(RoleSeeder::class);
    }

    /**
     * phpunit.xml forces APP_ENV=testing for the whole process, so every
     * seeder's `app()->environment('testing')` guard would otherwise never
     * see anything else. Overriding the 'env' container binding is the
     * only way to actually exercise the non-testing code path these
     * guards protect — restored in a finally block so it never leaks into
     * another test.
     */
    private function asNonTestingEnvironment(callable $callback): void
    {
        $original = app()['env'];
        app()->instance('env', 'production');

        try {
            $callback();
        } finally {
            app()->instance('env', $original);
        }
    }

    public function test_normal_initialization_outside_testing_creates_no_demo_or_admin_accounts(): void
    {
        $this->asNonTestingEnvironment(function () {
            (new DatabaseSeeder)->run();

            $this->assertSame(0, User::count());
            $this->assertSame(0, Property::count());
        });
    }

    public function test_normal_initialization_outside_testing_still_creates_essential_reference_data(): void
    {
        $this->asNonTestingEnvironment(function () {
            (new DatabaseSeeder)->run();

            $this->assertTrue(Role::where('name', 'admin')->exists());
            $this->assertTrue(Role::where('name', 'landlord')->exists());
            $this->assertGreaterThan(0, \App\Models\ExpenseCategory::count());
            $this->assertGreaterThan(0, \App\Models\LegalDocument::count());
            $this->assertGreaterThan(0, \App\Models\PlanTier::count());
        });
    }

    public function test_repeated_initialization_outside_testing_is_idempotent(): void
    {
        $this->asNonTestingEnvironment(function () {
            (new DatabaseSeeder)->run();
            $firstPlanTierCount = \App\Models\PlanTier::count();
            $firstPermissionCount = \Spatie\Permission\Models\Permission::count();

            (new DatabaseSeeder)->run();

            $this->assertSame(0, User::count());
            $this->assertSame($firstPlanTierCount, \App\Models\PlanTier::count());
            $this->assertSame($firstPermissionCount, \Spatie\Permission\Models\Permission::count());
        });
    }

    public function test_repeated_permission_seeding_preserves_an_administrator_customized_landlord_role(): void
    {
        $this->asNonTestingEnvironment(function () {
            (new RoleSeeder)->run();
            (new PermissionSeeder)->run();

            $landlord = Role::where('name', 'landlord')->firstOrFail();
            $this->assertTrue($landlord->hasPermissionTo('deposits.manage'));

            // Simulate an administrator customization via /admin/permissions.
            $landlord->revokePermissionTo('deposits.manage');
            $this->assertFalse($landlord->fresh()->hasPermissionTo('deposits.manage'));

            // A reseed must never silently undo that customization.
            (new PermissionSeeder)->run();

            $this->assertFalse($landlord->fresh()->hasPermissionTo('deposits.manage'));
        });
    }

    public function test_repeated_permission_seeding_preserves_an_intentionally_emptied_landlord_role(): void
    {
        $this->asNonTestingEnvironment(function () {
            (new RoleSeeder)->run();
            (new PermissionSeeder)->run();

            $landlord = Role::where('name', 'landlord')->firstOrFail();
            $this->assertNotEmpty($landlord->permissions);

            // An administrator deliberately revokes every permission — a
            // genuinely empty set is a valid, intentional configuration,
            // not an uninitialized one.
            $landlord->syncPermissions([]);
            $this->assertCount(0, $landlord->fresh()->permissions);

            // A reseed must not mistake "deliberately empty" for "never
            // initialized" and silently reapply the defaults.
            (new PermissionSeeder)->run();

            $this->assertCount(0, $landlord->fresh()->permissions);
        });
    }

    public function test_a_newly_introduced_landlord_default_permission_is_not_retroactively_granted_to_an_already_initialized_role(): void
    {
        $this->asNonTestingEnvironment(function () {
            (new RoleSeeder)->run();

            // Simulate a role that was already initialized under an older
            // version of this seeder — the marker is set, but (as if
            // landlordDefaults() has since grown to include a permission
            // this role never actually received) it currently has none of
            // the current defaults at all.
            \App\Models\Setting::set('permissions.landlord_role_initialized', true);
            $landlord = Role::where('name', 'landlord')->firstOrFail();
            $this->assertCount(0, $landlord->permissions);

            (new PermissionSeeder)->run();

            // A permission introduced after initialization must never be
            // retroactively, silently granted — only a conscious
            // administrator action via /admin/permissions does that.
            $this->assertFalse($landlord->fresh()->hasPermissionTo('deposits.manage'));
        });
    }

    public function test_the_admin_role_stays_fully_synced_with_the_permission_catalogue_on_every_reseed(): void
    {
        $this->asNonTestingEnvironment(function () {
            (new RoleSeeder)->run();
            (new PermissionSeeder)->run();

            $admin = Role::where('name', 'admin')->firstOrFail();
            $this->assertTrue($admin->hasPermissionTo('settings.manage'));

            // The admin role is never user-editable (Permissions\Index
            // blocks it outright), so there is no customization to
            // protect here — unlike 'landlord', it is safe (and correct)
            // for a reseed to always restore full catalogue coverage,
            // which is also how a newly introduced system permission
            // actually reaches the admin role without a manual step.
            $admin->revokePermissionTo('settings.manage');
            $this->assertFalse($admin->fresh()->hasPermissionTo('settings.manage'));

            (new PermissionSeeder)->run();

            $this->assertTrue($admin->fresh()->hasPermissionTo('settings.manage'));
        });
    }

    public function test_repeated_initialization_never_touches_an_existing_landlords_payment_configuration(): void
    {
        $this->asNonTestingEnvironment(function () {
            (new RoleSeeder)->run();
            (new PermissionSeeder)->run();

            $landlord = User::create([
                'name' => 'Real Landlord', 'email' => 'reallandlord@example.test', 'password' => Hash::make('password'),
            ]);
            $landlord->syncRoles(['landlord']);

            $gateway = app(PaymentGatewayService::class);
            $gateway->confirmCollectionMethod($landlord->id, 'manual');
            $this->assertTrue($gateway->isCollectionMethodConfirmed($landlord->id));
            $this->assertFalse($gateway->isDirectlyConfigured($landlord->id));

            (new DatabaseSeeder)->run();

            // Still 'manual', never silently switched to 'direct' with a demo paybill/passkey.
            $this->assertFalse($gateway->isDirectlyConfigured($landlord->id));
            $this->assertNull(LandlordSetting::get($landlord->id, 'payout_shortcode'));
        });
    }

    public function test_admin_create_creates_a_new_administrator_with_an_interactively_entered_password(): void
    {
        Mail::fake();

        $this->artisan('admin:create', ['--name' => 'New Admin', '--email' => 'newadmin@example.test'])
            ->expectsQuestion('Password (min 10 characters, letters and numbers)', 'Str0ngPassw0rd!')
            ->expectsQuestion('Confirm password', 'Str0ngPassw0rd!')
            ->assertExitCode(0);

        $admin = User::where('email', 'newadmin@example.test')->firstOrFail();
        $this->assertTrue($admin->hasRole('admin'));
        $this->assertFalse($admin->must_change_password);
        $this->assertTrue(Hash::check('Str0ngPassw0rd!', $admin->password));
        Mail::assertNothingSent();

        $activity = \Spatie\Activitylog\Models\Activity::where('event', 'admin_account_created')->latest('id')->firstOrFail();
        $this->assertSame('newadmin@example.test', $activity->properties['email']);
        $this->assertStringNotContainsString('Str0ngPassw0rd!', json_encode($activity->properties));
    }

    public function test_admin_create_refuses_to_act_on_an_existing_email(): void
    {
        $existing = User::create([
            'name' => 'Existing User', 'email' => 'existing@example.test', 'password' => Hash::make('OriginalPassw0rd!'),
        ]);

        $this->artisan('admin:create', ['--name' => 'Attempted Admin', '--email' => 'existing@example.test'])
            ->assertExitCode(1);

        $existing->refresh();
        $this->assertFalse($existing->hasRole('admin'));
        $this->assertTrue(Hash::check('OriginalPassw0rd!', $existing->password));
    }

    public function test_admin_create_rejects_a_weak_password(): void
    {
        $this->artisan('admin:create', ['--name' => 'New Admin', '--email' => 'weakpass@example.test'])
            ->expectsQuestion('Password (min 10 characters, letters and numbers)', 'short')
            ->expectsQuestion('Confirm password', 'short')
            ->assertExitCode(1);

        $this->assertFalse(User::where('email', 'weakpass@example.test')->exists());
    }

    public function test_admin_create_output_never_contains_the_plaintext_password(): void
    {
        $result = $this->artisan('admin:create', ['--name' => 'New Admin', '--email' => 'checkoutput@example.test'])
            ->expectsQuestion('Password (min 10 characters, letters and numbers)', 'Str0ngPassw0rd!')
            ->expectsQuestion('Confirm password', 'Str0ngPassw0rd!');

        $result->assertExitCode(0);
        $result->doesntExpectOutputToContain('Str0ngPassw0rd!');
    }

    public function test_admin_reset_password_is_a_no_op_when_the_current_password_is_not_the_default(): void
    {
        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin-safe@example.test', 'password' => Hash::make('AlreadySecureP4ss!'),
        ]);
        $admin->syncRoles(['admin']);

        $this->artisan('admin:reset-password', ['--email' => 'admin-safe@example.test'])
            ->assertExitCode(0);

        $this->assertTrue(Hash::check('AlreadySecureP4ss!', $admin->fresh()->password));
    }

    public function test_admin_reset_password_resets_only_after_explicit_confirmation_when_the_default_is_detected(): void
    {
        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin-default@example.test', 'password' => Hash::make('password'),
            'remember_token' => 'original-remember-token',
        ]);
        $admin->syncRoles(['admin']);

        \Illuminate\Support\Facades\DB::table('sessions')->insert([
            'id' => 'fake-session-id', 'user_id' => $admin->id, 'payload' => 'x', 'last_activity' => time(),
        ]);

        $this->artisan('admin:reset-password', ['--email' => 'admin-default@example.test'])
            ->expectsConfirmation('Reset it now?', 'yes')
            ->expectsQuestion('New password (min 10 characters, letters and numbers)', 'BrandNewP4ssword!')
            ->expectsQuestion('Confirm new password', 'BrandNewP4ssword!')
            ->assertExitCode(0);

        $admin->refresh();
        $this->assertTrue(Hash::check('BrandNewP4ssword!', $admin->password));
        $this->assertNotSame('original-remember-token', $admin->remember_token);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $admin->id)->count());

        $activity = \Spatie\Activitylog\Models\Activity::where('event', 'admin_password_reset')->latest('id')->firstOrFail();
        $this->assertStringNotContainsString('BrandNewP4ssword!', json_encode($activity->properties));
    }

    public function test_admin_reset_password_declines_without_confirmation(): void
    {
        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin-declined@example.test', 'password' => Hash::make('password'),
        ]);
        $admin->syncRoles(['admin']);

        $this->artisan('admin:reset-password', ['--email' => 'admin-declined@example.test'])
            ->expectsConfirmation('Reset it now?', 'no')
            ->assertExitCode(0);

        $this->assertTrue(Hash::check('password', $admin->fresh()->password));
    }

    public function test_admin_create_refuses_non_interactive_execution(): void
    {
        $this->artisan('admin:create', ['--name' => 'X', '--email' => 'noninteractive@example.test', '--no-interaction' => true])
            ->assertExitCode(1);

        $this->assertFalse(User::where('email', 'noninteractive@example.test')->exists());
    }

    public function test_admin_reset_password_refuses_non_interactive_execution(): void
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'noninteractive-reset@example.test', 'password' => Hash::make('password')]);
        $admin->syncRoles(['admin']);

        $this->artisan('admin:reset-password', ['--email' => 'noninteractive-reset@example.test', '--no-interaction' => true])
            ->assertExitCode(1);

        $this->assertTrue(Hash::check('password', $admin->fresh()->password));
    }

    public function test_admin_create_preserves_the_account_when_the_welcome_notification_fails_to_send(): void
    {
        config(['app.send_admin_welcome_email' => true]);

        Mail::shouldReceive('to')->once()->andReturnSelf();
        Mail::shouldReceive('send')->once()->andThrow(new \Exception('Simulated SMTP failure'));

        $this->artisan('admin:create', ['--name' => 'New Admin', '--email' => 'mailfails@example.test'])
            ->expectsQuestion('Password (min 10 characters, letters and numbers)', 'Str0ngPassw0rd!')
            ->expectsQuestion('Confirm password', 'Str0ngPassw0rd!')
            ->assertExitCode(0);

        $admin = User::where('email', 'mailfails@example.test')->firstOrFail();
        $this->assertTrue($admin->hasRole('admin'));

        $activity = \Spatie\Activitylog\Models\Activity::where('event', 'admin_welcome_notification_failed')->latest('id')->firstOrFail();
        $this->assertSame('mailfails@example.test', $activity->properties['email']);
    }

    public function test_admin_create_sends_exactly_one_welcome_notification_using_the_correct_login_url(): void
    {
        config(['app.send_admin_welcome_email' => true]);
        Mail::fake();

        $this->artisan('admin:create', ['--name' => 'New Admin', '--email' => 'welcomed@example.test'])
            ->expectsQuestion('Password (min 10 characters, letters and numbers)', 'Str0ngPassw0rd!')
            ->expectsQuestion('Confirm password', 'Str0ngPassw0rd!')
            ->assertExitCode(0);

        Mail::assertSentCount(1);
        Mail::assertSent(\App\Mail\AdminWelcomeMail::class, function ($mail) {
            $rendered = $mail->render();

            return str_contains($rendered, route('login'))
                && str_contains($rendered, 'welcomed@example.test')
                && ! str_contains($rendered, 'Str0ngPassw0rd!');
        });
    }

    public function test_admin_create_does_not_send_a_welcome_notification_when_disabled(): void
    {
        config(['app.send_admin_welcome_email' => false]);
        Mail::fake();

        $this->artisan('admin:create', ['--name' => 'New Admin', '--email' => 'nowelcome@example.test'])
            ->expectsQuestion('Password (min 10 characters, letters and numbers)', 'Str0ngPassw0rd!')
            ->expectsQuestion('Confirm password', 'Str0ngPassw0rd!')
            ->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_testing_seeders_are_a_no_op_when_invoked_directly_outside_testing_not_only_via_database_seeder(): void
    {
        $this->asNonTestingEnvironment(function () {
            (new RoleSeeder)->run();

            // Each invoked directly — not through DatabaseSeeder or
            // TestingDataSeeder — to prove the guard is structural
            // (final run() in PortfolioSeeder, explicit checks elsewhere),
            // not merely a property of how DatabaseSeeder happens to call them.
            (new TestingDataSeeder)->run();
            (new BaobabCourtSeeder)->run();
            (new TenantPortalDemoSeeder)->run();

            $this->assertSame(0, User::count());
            $this->assertSame(0, Property::count());
            $this->assertSame(0, Tenant::count());
        });
    }
}
