<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\House;
use App\Models\Property;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Services\UtilityAccountBackfillService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UtilityAccountBackfillTest extends TestCase
{
    use RefreshDatabase;

    private function makeHouse(string $electricity, string $water): House
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);

        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);

        $property = Property::create([
            'landlord_id' => $landlord->id,
            'name' => 'Backfill Test Property '.uniqid(),
            'type' => 'apartment',
            'address' => '123 Test Street',
            'status' => 'active',
        ]);

        $block = Block::create(['property_id' => $property->id, 'name' => 'Block A']);

        return House::create([
            'block_id' => $block->id,
            'house_number' => 'Unit '.uniqid(),
            'type' => 'one_bedroom',
            'monthly_rent' => 10000,
            'deposit_amount' => 10000,
            'electricity_arrangement' => $electricity,
            'water_arrangement' => $water,
            'status' => 'vacant',
        ]);
    }

    public function test_included_arrangement_creates_no_utility_account(): void
    {
        $house = $this->makeHouse('included', 'included');

        app(UtilityAccountBackfillService::class)->run();

        $this->assertSame(0, UtilityAccount::where('house_id', $house->id)->count());
    }

    public function test_separate_meter_arrangement_creates_exactly_one_pending_individual_account_with_no_number(): void
    {
        $house = $this->makeHouse('separate_meter', 'included');

        app(UtilityAccountBackfillService::class)->run();

        $accounts = UtilityAccount::where('house_id', $house->id)->get();

        $this->assertCount(1, $accounts);
        $account = $accounts->first();
        $this->assertSame('electricity', $account->utility_type);
        $this->assertSame('individual', $account->arrangement);
        $this->assertSame('pending_setup', $account->status);
        $this->assertNull($account->account_or_meter_number);
        $this->assertNull($account->account_number_source);
        $this->assertSame($house->block->property_id, $account->property_id);
        $this->assertSame($house->block_id, $account->block_id);
    }

    public function test_shared_arrangement_creates_no_utility_account(): void
    {
        $house = $this->makeHouse('shared', 'shared');

        app(UtilityAccountBackfillService::class)->run();

        $this->assertSame(0, UtilityAccount::where('house_id', $house->id)->count());
    }

    public function test_electricity_and_water_are_backfilled_independently(): void
    {
        $house = $this->makeHouse('separate_meter', 'shared');

        app(UtilityAccountBackfillService::class)->run();

        $accounts = UtilityAccount::where('house_id', $house->id)->get();

        $this->assertCount(1, $accounts);
        $this->assertSame('electricity', $accounts->first()->utility_type);

        $houseBothSeparate = $this->makeHouse('separate_meter', 'separate_meter');
        app(UtilityAccountBackfillService::class)->run();

        $bothAccounts = UtilityAccount::where('house_id', $houseBothSeparate->id)->get();
        $this->assertCount(2, $bothAccounts);
        $this->assertEqualsCanonicalizing(['electricity', 'water'], $bothAccounts->pluck('utility_type')->all());
    }

    public function test_running_the_backfill_twice_does_not_create_duplicate_accounts(): void
    {
        $house = $this->makeHouse('separate_meter', 'separate_meter');

        app(UtilityAccountBackfillService::class)->run();
        $firstRunCount = UtilityAccount::where('house_id', $house->id)->count();

        app(UtilityAccountBackfillService::class)->run();
        $secondRunCount = UtilityAccount::where('house_id', $house->id)->count();

        $this->assertSame(2, $firstRunCount);
        $this->assertSame($firstRunCount, $secondRunCount);
    }

    public function test_revert_removes_only_untouched_backfilled_placeholders(): void
    {
        $house = $this->makeHouse('separate_meter', 'included');
        app(UtilityAccountBackfillService::class)->run();

        $touchedHouse = $this->makeHouse('separate_meter', 'included');
        app(UtilityAccountBackfillService::class)->run();
        // A landlord has since started completing this one.
        UtilityAccount::where('house_id', $touchedHouse->id)->first()->update(['account_or_meter_number' => '123456789']);

        $removed = app(UtilityAccountBackfillService::class)->revert();

        $this->assertSame(1, $removed);
        $this->assertSame(0, UtilityAccount::where('house_id', $house->id)->count());
        $this->assertSame(1, UtilityAccount::where('house_id', $touchedHouse->id)->count());
    }
}
