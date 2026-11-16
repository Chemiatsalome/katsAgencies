<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\House;
use App\Models\Property;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityMasterBill;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Utilities Phase 2, §7 — confirms the additive coveredSpaces() snapshot
 * exists and survives exactly the scenario it was added for: membership
 * changing after a bill was recorded must never alter what an older bill
 * says it covered. No allocation functionality is exercised here (that
 * remains out of scope for this phase) — only that the schema correctly
 * preserves the information a future phase's allocation feature will need.
 */
class UtilityMasterBillSpaceSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_bills_covered_spaces_survive_later_shared_account_membership_changes(): void
    {
        $this->seed(RoleSeeder::class);

        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);

        $property = Property::create([
            'landlord_id' => $landlord->id, 'name' => 'Snapshot Test Property',
            'type' => 'apartment', 'address' => '1 Test Road', 'status' => 'active',
        ]);
        $block = Block::create(['property_id' => $property->id, 'name' => 'Block A']);

        $houses = collect(range(1, 4))->map(fn ($n) => House::create([
            'block_id' => $block->id, 'house_number' => "Shop {$n}", 'type' => 'shop',
            'monthly_rent' => 15000, 'deposit_amount' => 15000,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'shared', 'status' => 'vacant',
        ]));

        $account = UtilityAccount::create([
            'property_id' => $property->id, 'block_id' => $block->id,
            'utility_type' => 'water', 'arrangement' => 'shared', 'status' => 'active',
            'effective_from' => now()->subMonth()->toDateString(),
        ]);
        // Only 3 of the 4 physically-connected shops were occupied/billed at the time.
        foreach ($houses->take(3) as $house) {
            $account->addSpace($house);
        }

        $bill = UtilityMasterBill::create([
            'utility_account_id' => $account->id,
            'billing_period_start' => now()->subMonth()->toDateString(),
            'billing_period_end' => now()->toDateString(),
            'total_amount' => 3000,
            'allocation_method' => 'equal_split',
        ]);
        // A future bill-recording feature would populate this at creation
        // time — simulated directly here since that feature isn't built yet.
        $bill->coveredSpaces()->attach($houses->take(3)->pluck('id'));

        // Membership changes after the bill was recorded: the 4th shop
        // becomes occupied and joins the shared account.
        $account->addSpace($houses->last());

        $this->assertSame(4, $account->spaces()->count());
        // The bill's own historical record is untouched by that change.
        $this->assertSame(3, $bill->fresh()->coveredSpaces()->count());
        $this->assertFalse($bill->fresh()->coveredSpaces()->whereKey($houses->last()->id)->exists());
    }
}
