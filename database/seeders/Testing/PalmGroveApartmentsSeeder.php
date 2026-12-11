<?php

namespace Database\Seeders\Testing;

use App\Models\Property;

/**
 * Entirely fictional property, tenants and payment history — a synthetic
 * fixture used only under APP_ENV=testing. Does not correspond to any
 * actual Kats Agencies property, landlord or tenant.
 */
class PalmGroveApartmentsSeeder extends PortfolioSeeder
{
    protected function seed(): void
    {
        $property = $this->property('Palm Grove Apartments', 'Flamingo Road, Mombasa');

        $this->blockTop($property);
        $this->blockBottom($property);
    }

    private function blockTop(Property $property): void
    {
        $block = $this->block($property, 'Top');

        // House 1 — Daniel Kiptoo (One Bedroom)
        $house = $this->house($block, '1', 'one_bedroom', 20000, 20000);
        $t = $this->moveIn($house, ['name' => 'Daniel Kiptoo', 'phone' => '0700000607'], '2024-01-01', 20000, 20000);
        $this->applySchedule($t, array_fill_keys(range(1, 7), ['paid' => 20000]));

        // House 2 — Esther Nduta (One Bedroom)
        $house = $this->house($block, '2', 'one_bedroom', 20000, 20000);
        $t = $this->moveIn($house, ['name' => 'Esther Nduta', 'phone' => '0700000608'], '2024-01-01', 20000, 20000);
        $this->applySchedule($t, array_fill_keys(range(1, 7), ['paid' => 20000]));
    }

    private function blockBottom(Property $property): void
    {
        $block = $this->block($property, 'Bottom');

        // House 3 — Moses Omurwa (Main House)
        $house = $this->house($block, '3', 'house', 32000, 32000);
        $t = $this->moveIn($house, ['name' => 'Moses Omurwa', 'phone' => '0700000609'], '2024-01-01', 32000, 32000);
        $this->applySchedule($t, array_fill_keys(range(1, 8), ['paid' => 32000]));

        // House 4 — Faith Chepkoech (Bedsitter, deposit recorded before the first rent charge)
        $house = $this->house($block, '4', 'bedsitter', 11000, 11000);
        $t = $this->moveIn($house, ['name' => 'Faith Chepkoech', 'phone' => '0700000610'], '2024-01-01', 11000, 11000);
        $schedule = [1 => ['deposit' => 11000, 'no_charge' => true]] + array_fill_keys(range(2, 7), ['paid' => 11000]);
        $this->applySchedule($t, $schedule);
    }
}
