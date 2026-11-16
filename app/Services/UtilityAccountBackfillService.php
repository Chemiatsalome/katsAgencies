<?php

namespace App\Services;

use App\Models\House;
use App\Models\UtilityAccount;
use Illuminate\Support\Facades\DB;

/**
 * The actual backfill logic behind the
 * 2026_11_16_100700_backfill_utility_accounts_from_house_arrangements
 * migration — pulled into its own class so it's callable (and testable)
 * independently of migration timing. A fresh test database runs every
 * migration before any test-created House exists, so the migration itself
 * can never be exercised against meaningful data inside a test; this
 * service is what both the migration and the test suite actually call.
 *
 * See that migration's own docblock for the per-arrangement rules this
 * implements.
 */
class UtilityAccountBackfillService
{
    /** @return array{electricity: int, water: int} Number of pending accounts created per utility type. */
    public function run(): array
    {
        $created = ['electricity' => 0, 'water' => 0];

        DB::transaction(function () use (&$created) {
            House::query()
                ->with('block')
                ->chunkById(200, function ($houses) use (&$created) {
                    foreach ($houses as $house) {
                        if ($this->backfillFor($house, 'electricity', $house->electricity_arrangement)) {
                            $created['electricity']++;
                        }

                        if ($this->backfillFor($house, 'water', $house->water_arrangement)) {
                            $created['water']++;
                        }
                    }
                });
        });

        return $created;
    }

    private function backfillFor(House $house, string $utilityType, string $arrangementLabel): bool
    {
        if ($arrangementLabel !== 'separate_meter') {
            return false;
        }

        $exists = UtilityAccount::query()
            ->where('house_id', $house->id)
            ->where('utility_type', $utilityType)
            ->where('arrangement', 'individual')
            ->exists();

        if ($exists) {
            return false;
        }

        UtilityAccount::create([
            'property_id' => $house->block->property_id,
            'block_id' => $house->block_id,
            'house_id' => $house->id,
            'utility_type' => $utilityType,
            'arrangement' => 'individual',
            'status' => 'pending_setup',
            'effective_from' => now()->toDateString(),
        ]);

        return true;
    }

    /** @return int Number of still-untouched backfilled placeholders removed. */
    public function revert(): int
    {
        return UtilityAccount::query()
            ->where('arrangement', 'individual')
            ->where('status', 'pending_setup')
            ->whereNull('account_or_meter_number')
            ->whereNull('account_number_source')
            ->whereNull('created_by')
            ->delete();
    }
}
