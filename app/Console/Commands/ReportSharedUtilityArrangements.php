<?php

namespace App\Console\Commands;

use App\Models\House;
use App\Models\UtilityAccount;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Read-only advisory for houses marked 'shared' electricity/water that have
 * no UtilityAccount covering them yet — see the backfill migration's own
 * docblock for why this is a re-runnable report rather than a one-time
 * migration side effect: which houses still need a shared account
 * configured is a living question (new houses can be added after the
 * migration ran once), not a fact fixed at one point in time.
 *
 * Never creates a database record and never guesses a grouping — it only
 * tells the landlord/admin which houses are waiting on manual setup.
 */
#[Signature('utilities:shared-arrangement-report')]
#[Description('List houses marked as sharing electricity/water that have no utility account configured to cover them yet.')]
class ReportSharedUtilityArrangements extends Command
{
    public function handle(): int
    {
        $this->reportFor('electricity', 'electricity_arrangement');
        $this->reportFor('water', 'water_arrangement');

        return self::SUCCESS;
    }

    private function reportFor(string $utilityType, string $arrangementColumn): void
    {
        $coveredHouseIds = UtilityAccount::query()
            ->where('utility_type', $utilityType)
            ->where('arrangement', 'shared')
            ->with('activeSpaces:houses.id')
            ->get()
            ->pluck('activeSpaces')
            ->flatten()
            ->pluck('id')
            ->unique();

        $unconfigured = House::query()
            ->where($arrangementColumn, 'shared')
            ->whereNotIn('id', $coveredHouseIds)
            ->with('block.property')
            ->get();

        if ($unconfigured->isEmpty()) {
            $this->info(ucfirst($utilityType).': no unconfigured shared arrangements found.');

            return;
        }

        $this->warn(ucfirst($utilityType).": {$unconfigured->count()} house(s) marked 'shared' with no utility account covering them yet:");

        /** @var Collection $grouped */
        $grouped = $unconfigured->groupBy(fn (House $house) => $house->block->property->name.' / '.$house->block->name);

        foreach ($grouped as $propertyBlockLabel => $houses) {
            $this->line("  {$propertyBlockLabel}: ".$houses->pluck('house_number')->implode(', '));
        }
    }
}
