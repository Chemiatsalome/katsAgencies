<?php

namespace Database\Seeders\Testing;

use App\Models\Property;

/**
 * Entirely fictional property, tenants and payment history — a synthetic
 * fixture used only under APP_ENV=testing. Does not correspond to any
 * actual Kats Agencies property, landlord or tenant.
 */
class BaobabCourtSeeder extends PortfolioSeeder
{
    protected function seed(): void
    {
        $property = $this->property('Baobab Court', 'Tamarind Lane, Mombasa');

        $this->blockA($property);
        $this->blockB($property);
    }

    private function blockA(Property $property): void
    {
        $block = $this->block($property, 'Block A');

        // House 1 — Lillian Chebet
        $house = $this->house($block, '1', 'other', 12000, 12000);
        $t = $this->moveIn($house, ['name' => 'Lillian Chebet', 'phone' => '0700000601'], '2024-01-01', 12000, 12000);
        $this->applySchedule($t, array_fill_keys(range(1, 9), ['paid' => 12000]));

        // House 2 — Brian Otieno
        $house = $this->house($block, '2', 'other', 13000, 13000);
        $t = $this->moveIn($house, ['name' => 'Brian Otieno', 'phone' => '0700000602'], '2024-01-01', 13000, 13000);
        $this->applySchedule($t, array_fill_keys(range(1, 10), ['paid' => 13000]));

        // House 3 — Peter Kamau (one month left genuinely unpaid, for arrears/partial-payment coverage)
        $house = $this->house($block, '3', 'other', 12000, 12000);
        $t = $this->moveIn($house, ['name' => 'Peter Kamau', 'phone' => '0700000603'], '2024-01-01', 12000, 12000);
        $schedule = array_fill_keys(range(1, 8), ['paid' => 12000]);
        $schedule[9] = ['note' => 'Synthetic test fixture: deliberately left unpaid to exercise arrears handling.'];
        $this->applySchedule($t, $schedule);

        // House 4 — Grace Achieng (ordinary active tenancy)
        $house = $this->house($block, '4', 'other', 11000, 11000);
        $t = $this->moveIn($house, ['name' => 'Grace Achieng', 'phone' => '0700000604'], '2024-01-01', 11000, 11000);
        $this->applySchedule($t, array_fill_keys(range(1, 9), ['paid' => 11000]));

        // House 5 — vacant, no tenant on file.
        $this->house($block, '5', 'other', 0, 0, 'shared', 'shared', 'Vacant — rent not yet configured.');
    }

    private function blockB(Property $property): void
    {
        $block = $this->block($property, 'Block B');

        // House 1 (SQ) — Caretaker unit, reduced rent
        $house = $this->house($block, '1', 'sq', 4000, 4000);
        $t = $this->moveIn($house, ['name' => 'Caretaker Juma', 'phone' => '0700000605', 'notes' => 'On-site caretaker unit — reduced rent.'], '2024-01-01', 4000, 4000);
        $this->applySchedule($t, array_fill_keys(range(1, 2), ['paid' => 4000]));

        // House 2 — vacant
        $this->house($block, '2', 'other', 0, 0, 'shared', 'shared', 'Vacant — rent not yet configured.');

        // House 3 — Samuel Mwangi
        $house = $this->house($block, '3', 'other', 13500, 13500);
        $t = $this->moveIn($house, ['name' => 'Samuel Mwangi', 'phone' => '0700000606'], '2024-01-01', 13500, 13500);
        $this->applySchedule($t, array_fill_keys(range(1, 7), ['paid' => 13500]));

        // Houses 4-5 — vacant
        foreach (['4', '5'] as $number) {
            $this->house($block, $number, 'other', 0, 0, 'shared', 'shared', 'Vacant — rent not yet configured.');
        }
    }
}
