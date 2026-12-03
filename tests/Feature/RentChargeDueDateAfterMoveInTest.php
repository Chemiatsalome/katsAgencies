<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\House;
use App\Models\Property;
use App\Models\RentCharge;
use App\Models\Tenant;
use App\Models\Tenancy;
use App\Models\User;
use App\Services\RentScheduleService;
use App\Services\TenancyProvisioningService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Communication corrections, section 3 — a real test tenancy (Property
 * Monthes, Unit 2) showed rent "overdue" from 5 Nov 2026 with a move-in
 * date of 18 Nov 2026, i.e. overdue before the tenancy existed. Root
 * cause: RentScheduleService::ensureChargesForPeriod() computed the due
 * date purely from the landlord's configured due-day-of-month, with no
 * check against the tenancy's own move_in_date. Fixed: the due date for a
 * tenancy's first billing period is never set earlier than its move-in
 * date (every later period's computed due date is already on/after
 * move-in by construction, so this is a no-op for them).
 */
class RentChargeDueDateAfterMoveInTest extends TestCase
{
    use RefreshDatabase;

    private function makeTenancy(Carbon $moveInDate, int $dueDay = 5): Tenancy
    {
        $this->seed(RoleSeeder::class);
        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);

        $property = Property::create(['landlord_id' => $landlord->id, 'name' => 'Monthes', 'type' => 'apartment', 'address' => 'A', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'B1']);
        $house = House::create([
            'block_id' => $block->id, 'house_number' => '2', 'type' => 'two_bedroom',
            'monthly_rent' => 300000, 'deposit_amount' => 300000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'included', 'status' => 'occupied',
        ]);
        $tenant = Tenant::create(['name' => 'Test Tenant', 'phone' => '0700000602', 'payment_due_day' => $dueDay]);

        $tenancy = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id, 'move_in_date' => $moveInDate->toDateString(),
            'monthly_rent' => 300000, 'deposit_required' => 300000, 'rent_due_day' => $dueDay,
        ]);

        return $tenancy->fresh();
    }

    public function test_the_exact_reported_scenario_never_backdates_the_due_date_before_move_in(): void
    {
        $tenancy = $this->makeTenancy(Carbon::create(2026, 11, 18), dueDay: 5);

        app(RentScheduleService::class)->ensureChargesForPeriod(null, null, 2026, 11);

        $charge = RentCharge::where('tenancy_id', $tenancy->id)->where('period_month', 11)->where('period_year', 2026)->firstOrFail();

        $this->assertTrue($charge->due_date->gte(Carbon::create(2026, 11, 18)));
        $this->assertNotEquals('overdue', $charge->status);
    }

    public function test_a_move_in_before_the_due_day_keeps_the_normal_due_date(): void
    {
        $tenancy = $this->makeTenancy(Carbon::create(2026, 11, 1), dueDay: 5);

        app(RentScheduleService::class)->ensureChargesForPeriod(null, null, 2026, 11);

        $charge = RentCharge::where('tenancy_id', $tenancy->id)->where('period_month', 11)->where('period_year', 2026)->firstOrFail();

        $this->assertEquals('2026-11-05', $charge->due_date->toDateString());
    }

    public function test_subsequent_periods_after_the_first_are_unaffected(): void
    {
        $tenancy = $this->makeTenancy(Carbon::create(2026, 11, 18), dueDay: 5);

        app(RentScheduleService::class)->ensureChargesForPeriod(null, null, 2026, 11);
        app(RentScheduleService::class)->ensureChargesForPeriod(null, null, 2026, 12);

        $decCharge = RentCharge::where('tenancy_id', $tenancy->id)->where('period_month', 12)->where('period_year', 2026)->firstOrFail();

        $this->assertEquals('2026-12-05', $decCharge->due_date->toDateString());
    }
}
