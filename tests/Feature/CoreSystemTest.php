<?php

namespace Tests\Feature;

use App\Livewire\Payments\RecordPayment;
use App\Livewire\Tenancies\Show;
use App\Models\Property;
use App\Models\RentCharge;
use App\Models\Tenancy;
use App\Models\User;
use App\Services\PaymentGatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class CoreSystemTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboards_load_for_each_role(): void
    {
        $this->seed();

        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        // Rent-dependent pages below are gated behind the mandatory
        // collection-method onboarding step (see
        // EnsureCollectionMethodConfirmed) — this test is about role
        // routing, not onboarding, so the seeded landlord is treated as
        // already set up, same as any established landlord would be.
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');

        $tenantModel = \App\Models\Tenant::where('name', 'Lillian Chebet')->firstOrFail();
        $tenantUser = User::create([
            'name' => $tenantModel->name,
            'email' => 'anne@example.test',
            'password' => Hash::make('password'),
        ]);
        $tenantUser->syncRoles(['tenant']);
        $tenantModel->update(['user_id' => $tenantUser->id]);

        // Pre-deployment hardening (SA-10) added AuthenticateSession
        // globally — see ProfileTest's identical fix for why switching
        // actingAs() to a *different* user via a real get() within one
        // shared test session needs a flush first; no real browser session
        // ever authenticates as more than one user at a time.
        $this->actingAs($admin)->get('/admin/dashboard')->assertOk()->assertSee('Platform Dashboard');
        session()->flush();
        $this->actingAs($landlord)->get('/landlord/dashboard')->assertOk()->assertSee('how your properties are performing');
        session()->flush();
        $this->actingAs($tenantUser)->get('/tenant/dashboard')->assertOk()->assertSee('Welcome');
        $this->actingAs($tenantUser)->get('/tenant/rent')->assertOk();

        session()->flush();
        $this->actingAs($landlord)->get('/manage/properties')->assertOk();
        $this->actingAs($landlord)->get('/manage/tenants')->assertOk();
        $this->actingAs($landlord)->get('/manage/tenancies')->assertOk();
        $this->actingAs($landlord)->get('/manage/arrears')->assertOk()->assertSee('Peter Kamau');
        $this->actingAs($landlord)->get('/manage/rent-charges')->assertOk();
    }

    public function test_admin_and_landlord_route_scopes_do_not_overlap(): void
    {
        $this->seed();

        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');

        // Kats Agencies admin oversees the platform and landlords, not day-to-day property/tenant/rent operations.
        $adminOnlyRoutes = [
            '/admin/landlords',
            '/admin/landlords/applications',
            '/admin/landlords/properties',
            '/admin/landlords/activity',
            '/admin/platform/overview',
            '/admin/platform/occupancy',
            '/admin/notifications',
            '/admin/reports/platform',
            '/admin/reports/landlord',
            '/admin/users',
            '/admin/permissions',
            '/admin/settings',
            '/admin/audit-logs',
        ];

        foreach ($adminOnlyRoutes as $route) {
            // Pre-deployment hardening (SA-10) added AuthenticateSession
            // globally — see ProfileTest's identical fix for why switching
            // actingAs() to a *different* user via a real get() within one
            // shared test session needs a flush first.
            $this->actingAs($admin)->get($route)->assertOk();
            session()->flush();
            $this->actingAs($landlord)->get($route)->assertForbidden();
            session()->flush();
        }

        // Property/tenant/rent management is exclusively the landlord's domain.
        $landlordOnlyRoutes = [
            '/manage/properties',
            '/manage/units',
            '/manage/tenants',
            '/manage/tenancies',
            '/manage/rent-charges',
            '/manage/arrears',
        ];

        foreach ($landlordOnlyRoutes as $route) {
            $this->actingAs($landlord)->get($route)->assertOk();
            session()->flush();
            $this->actingAs($admin)->get($route)->assertForbidden();
            session()->flush();
        }
    }

    public function test_landlord_scoping_is_enforced_across_two_landlords(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $this->seed(\Database\Seeders\UserSeeder::class);

        $landlordA = User::role('landlord')->firstOrFail();

        $landlordB = User::create([
            'name' => 'Landlord B', 'email' => 'landlordb@katsagencies.test', 'password' => Hash::make('password'),
        ]);
        $landlordB->syncRoles(['landlord']);

        // Property management is gated behind collection-method onboarding
        // (see EnsureCollectionMethodConfirmed) — this test is about
        // cross-landlord data scoping, not onboarding, so both are treated
        // as already set up.
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlordA->id, 'manual');
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlordB->id, 'manual');

        $propertyA = Property::create(['landlord_id' => $landlordA->id, 'name' => 'Property A', 'status' => 'active']);
        $propertyB = Property::create(['landlord_id' => $landlordB->id, 'name' => 'Property B', 'status' => 'active']);

        $indexAsA = $this->actingAs($landlordA)->get('/manage/properties');
        $indexAsA->assertOk()->assertSee('Property A')->assertDontSee('Property B');

        $this->actingAs($landlordA)->get('/manage/properties/'.$propertyB->id.'/edit')->assertForbidden();

        // Pre-deployment hardening (SA-10) added AuthenticateSession
        // globally — see ProfileTest's identical fix for why switching
        // actingAs() to a *different* user via a real get() within one
        // shared test session needs a flush first.
        session()->flush();
        $this->actingAs($landlordB)->get('/manage/properties/'.$propertyA->id.'/edit')->assertForbidden();
    }

    public function test_partial_payments_accumulate_to_fully_paid(): void
    {
        $this->seed();

        $tenancy = Tenancy::whereHas('tenant', fn ($q) => $q->where('name', 'Peter Kamau'))->firstOrFail();
        $charge = RentCharge::where('tenancy_id', $tenancy->id)->where('status', '!=', 'paid')->firstOrFail();
        $balance = (float) $charge->amount_expected - (float) $charge->amount_paid;
        $this->assertGreaterThan(0, $balance);

        // RecordPayment now allocates oldest-outstanding-first rather than a
        // picked rent_charge_id — keep this the only outstanding charge on
        // the tenancy so the amounts below land on it unambiguously.
        RentCharge::where('tenancy_id', $tenancy->id)->where('id', '!=', $charge->id)->where('status', '!=', 'paid')->delete();

        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)
            ->test(RecordPayment::class, ['tenancy' => $tenancy])
            ->set('amount', 5000)
            ->set('payment_date', now()->format('Y-m-d'))
            ->set('method', 'mpesa')
            ->call('save')
            ->assertHasNoErrors();

        $charge->refresh();
        $this->assertEquals('partial', $charge->status);
        $this->assertEquals(5000, (float) $charge->amount_paid);

        $remaining = (float) $charge->amount_expected - (float) $charge->amount_paid;

        Livewire::actingAs($landlord)
            ->test(RecordPayment::class, ['tenancy' => $tenancy])
            ->set('amount', $remaining)
            ->set('payment_date', now()->format('Y-m-d'))
            ->set('method', 'mpesa')
            ->call('save')
            ->assertHasNoErrors();

        $charge->refresh();
        $this->assertEquals('paid', $charge->status);
        $this->assertEquals((float) $charge->amount_expected, (float) $charge->amount_paid);
    }

    public function test_rent_charge_generation_is_idempotent(): void
    {
        $this->seed();

        Artisan::call('rent:generate-charges', ['--year' => 2030, '--month' => 1]);
        $firstRun = RentCharge::where('period_year', 2030)->where('period_month', 1)->count();
        $this->assertGreaterThan(0, $firstRun);

        Artisan::call('rent:generate-charges', ['--year' => 2030, '--month' => 1]);
        $secondRun = RentCharge::where('period_year', 2030)->where('period_month', 1)->count();

        $this->assertEquals($firstRun, $secondRun);
    }

    public function test_move_out_vacates_the_house(): void
    {
        $this->seed();

        $tenancy = Tenancy::whereHas('tenant', fn ($q) => $q->where('name', 'Grace Achieng'))->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();

        $this->assertEquals('occupied', $tenancy->house->status);

        Livewire::actingAs($landlord)
            ->test(Show::class, ['tenancy' => $tenancy])
            // The current period's rent charge now exists as soon as this
            // page is viewed (see Tenancies\Show::mount()), so this seeded
            // tenancy genuinely owes the current month's rent.
            ->set('acknowledgeUnpaidBalance', true)
            ->call('reviewTermination')
            ->call('confirmTermination');

        $tenancy->refresh();
        $this->assertEquals('completed', $tenancy->status);
        $this->assertEquals('vacant', $tenancy->house->fresh()->status);
    }
}
