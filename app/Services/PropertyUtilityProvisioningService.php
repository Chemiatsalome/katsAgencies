<?php

namespace App\Services;

use App\Models\Block;
use App\Models\House;
use App\Models\Property;
use App\Models\UtilityAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Creates the UtilityAccount rows implied by what a landlord chose per
 * rentable-space group in Properties\Wizard — called once, right after
 * PropertyProvisioningService::provision() has committed the actual
 * Property/Block/House rows (that service is intentionally left untouched;
 * it never learns a 4th "landlord_managed" arrangement exists — see
 * Wizard::mapToHouseArrangement()).
 *
 * One UtilityAccount per arrangement, independently for electricity and
 * water:
 *   - 'separate_meter'   -> one individual account per house (never batched).
 *   - 'shared'           -> one shared account per originating wizard group,
 *                           covering every house still marked 'shared' in
 *                           that group at save time (via utility_account_
 *                           spaces) — this is what lets "shops 1-4 share one
 *                           meter, shops 5-8 have individual meters" become
 *                           two different groups with two different
 *                           outcomes, and what lets two separate 'shared'
 *                           groups become two separate accounts rather than
 *                           one merged one.
 *   - 'landlord_managed' -> one account per originating group, scoped to
 *                           that group's block; no spaces attached (no
 *                           tenant charge exists yet — that's a later
 *                           phase's decision, not this one's).
 *   - 'included'         -> nothing, matching UtilityAccountBackfillService's
 *                           own rule for the same label.
 *
 * Deliberately never touches House.electricity_arrangement/water_arrangement
 * — those are already written by PropertyProvisioningService from the
 * mapped 3-value set.
 */
class PropertyUtilityProvisioningService
{
    public function provisionFromReviewUnits(Property $property, array $reviewUnits, ?int $createdByUserId): void
    {
        DB::transaction(function () use ($property, $reviewUnits, $createdByUserId) {
            $rows = collect($reviewUnits);

            $this->provisionForUtilityType($property, $rows, 'electricity', $createdByUserId);
            $this->provisionForUtilityType($property, $rows, 'water', $createdByUserId);
        });
    }

    private function provisionForUtilityType(Property $property, Collection $rows, string $utilityType, ?int $createdByUserId): void
    {
        $arrangementKey = $utilityType === 'electricity' ? 'electricity_arrangement' : 'water_arrangement';

        foreach ($rows as $row) {
            if (($row[$arrangementKey] ?? 'included') !== 'separate_meter') {
                continue;
            }

            $house = $this->resolveHouse($property, $row);
            if (! $house) {
                continue;
            }

            UtilityAccount::create([
                'property_id' => $property->id,
                'block_id' => $house->block_id,
                'house_id' => $house->id,
                'utility_type' => $utilityType,
                'arrangement' => 'individual',
                'status' => 'pending_setup',
                'effective_from' => now()->toDateString(),
                'created_by' => $createdByUserId,
            ]);
        }

        // 'shared' and 'landlord_managed' are batched per originating group
        // — grouping by group_index (not just by matching arrangement
        // value) is what keeps two independently-configured 'shared' groups
        // from being merged into one account.
        foreach (['shared', 'landlord_managed'] as $arrangement) {
            $grouped = $rows
                ->filter(fn (array $row) => ($row[$arrangementKey] ?? null) === $arrangement)
                ->groupBy('group_index');

            foreach ($grouped as $groupRows) {
                $this->provisionGroupAccount($property, $groupRows, $utilityType, $arrangement, $createdByUserId);
            }
        }
    }

    private function provisionGroupAccount(Property $property, Collection $groupRows, string $utilityType, string $arrangement, ?int $createdByUserId): void
    {
        $houses = $groupRows
            ->map(fn (array $row) => $this->resolveHouse($property, $row))
            ->filter();

        if ($houses->isEmpty()) {
            return;
        }

        /** @var House $firstHouse */
        $firstHouse = $houses->first();

        $account = UtilityAccount::create([
            'property_id' => $property->id,
            'block_id' => $firstHouse->block_id,
            'utility_type' => $utilityType,
            // UtilityAccount's own ARRANGEMENTS use 'landlord_managed'
            // verbatim — only House's narrower column needed the mapping.
            'arrangement' => $arrangement,
            'status' => 'pending_setup',
            'effective_from' => now()->toDateString(),
            'created_by' => $createdByUserId,
        ]);

        if ($arrangement === 'shared') {
            foreach ($houses as $house) {
                $account->addSpace($house);
            }
        }

        // 'landlord_managed' deliberately gets no spaces here — no tenant
        // charge exists yet (see this class's own docblock).
    }

    private function resolveHouse(Property $property, array $row): ?House
    {
        $block = $this->resolveBlock($property, (int) ($row['block_index'] ?? 0));

        if (! $block) {
            return null;
        }

        return House::where('block_id', $block->id)
            ->where('house_number', $row['house_number'])
            ->first();
    }

    /** block_index is 0-based in the same creation order PropertyProvisioningService uses — see its own docblock. */
    private function resolveBlock(Property $property, int $blockIndex): ?Block
    {
        return $property->blocks->values()->get($blockIndex);
    }
}
