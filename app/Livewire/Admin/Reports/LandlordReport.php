<?php

namespace App\Livewire\Admin\Reports;

use App\Models\User;
use App\Services\PropertyFinanceService;
use Livewire\Component;
use Livewire\Attributes\Layout;

#[Layout('layouts.admin')]
class LandlordReport extends Component
{
    public ?int $landlordId = null;

    public function export()
    {
        $landlord = User::approvedLandlords()->with('properties.blocks.houses.currentTenancy.tenant')->findOrFail($this->landlordId);

        return response()->streamDownload(function () use ($landlord) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Property', 'Block', 'Unit', 'Type', 'Monthly Rent', 'Status', 'Current Tenant']);

            foreach ($landlord->properties as $property) {
                foreach ($property->blocks as $block) {
                    foreach ($block->houses as $house) {
                        fputcsv($out, [
                            $property->name,
                            $block->name,
                            $house->house_number,
                            $house->type,
                            $house->monthly_rent,
                            $house->status,
                            $house->currentTenancy?->tenant->name ?? '',
                        ]);
                    }
                }
            }

            fclose($out);
        }, str($landlord->name)->slug().'-report-'.now()->format('Y-m-d').'.csv');
    }

    public function render()
    {
        $landlord = $this->landlordId
            ? User::approvedLandlords()->with('properties.blocks.houses')->find($this->landlordId)
            : null;

        $summary = null;

        if ($landlord) {
            $finance = app(PropertyFinanceService::class);
            $propertyIds = $landlord->properties->pluck('id');
            $houseIds = $landlord->properties->flatMap(fn ($p) => $p->blocks->flatMap(fn ($b) => $b->houses))->pluck('id');
            $tenancyIds = $finance->tenancyIdsFor($propertyIds);

            $summary = [
                'properties' => $propertyIds->count(),
                'units' => $houseIds->count(),
                'occupancyRate' => $finance->occupancyRate($houseIds),
                'expectedRent' => $finance->expectedRent($tenancyIds, now()->year, now()->month),
                'collectedRent' => $finance->collectedRent($tenancyIds, now()->year, now()->month),
                'outstanding' => $finance->outstanding($tenancyIds),
            ];
        }

        return view('livewire.admin.reports.landlord', [
            'landlords' => User::approvedLandlords()->orderBy('name')->get(),
            'selectedLandlord' => $landlord,
            'summary' => $summary,
        ]);
    }
}
