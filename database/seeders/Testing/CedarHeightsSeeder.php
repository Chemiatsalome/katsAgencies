<?php

namespace Database\Seeders\Testing;

/**
 * Entirely fictional property, tenant and payment history — a synthetic
 * fixture used only under APP_ENV=testing. Does not correspond to any
 * actual Kats Agencies property, landlord or tenant.
 */
class CedarHeightsSeeder extends PortfolioSeeder
{
    protected function seed(): void
    {
        $property = $this->property('Cedar Heights', 'Acacia Street, Mombasa');
        $block = $this->block($property, 'Top');

        // House 1 — Timothy Mutua
        $house = $this->house($block, '1', 'other', 15000, 15000);
        $t = $this->moveIn($house, ['name' => 'Timothy Mutua', 'phone' => '0700000611'], '2024-01-01', 15000, 15000);

        $schedule = array_fill_keys(range(1, 6), ['paid' => 15000]);
        $schedule[7] = ['note' => 'Synthetic test fixture: a non-rent charge was recorded this month — rent left outstanding rather than marked paid.'];
        $schedule[8] = ['note' => 'Synthetic test fixture: a non-rent charge was recorded this month — rent left outstanding rather than marked paid.'];
        $this->applySchedule($t, $schedule);
    }
}
