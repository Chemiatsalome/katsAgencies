<?php

namespace App\Livewire\Tax;

use App\Services\RentalTaxService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Tax & Rental Income — an estimate to help a landlord understand their
 * position and prepare for filing, never a filed return and never a
 * substitute for KRA's own guidance or a licensed tax professional. See
 * RentalTaxService's own docblock for exactly what is and isn't settled
 * about the MRI rate itself.
 */
#[Layout('layouts.admin')]
class Index extends Component
{
    #[Url]
    public string $year = '';

    public bool $showHowCalculated = false;

    public string $tax_paid_input = '';

    public function mount(): void
    {
        // Landlord-only like every other Finance-group page (see
        // PermissionSeeder) — no manager permission unlocks this,
        // regardless of what else a manager has been granted. Belt and
        // suspenders alongside the route's own role:landlord middleware.
        abort_unless(Auth::user()->hasRole('landlord'), 403);

        if ($this->year === '') {
            $this->year = (string) now()->year;
        }

        $this->tax_paid_input = (string) app(RentalTaxService::class)->taxAlreadyPaid(Auth::id(), (int) $this->year);
    }

    public function updatedYear(): void
    {
        $this->tax_paid_input = (string) app(RentalTaxService::class)->taxAlreadyPaid(Auth::id(), (int) $this->year);
    }

    public function setResidencyStatus(string $status): void
    {
        if (! in_array($status, ['resident', 'non_resident'], true)) {
            return;
        }

        app(RentalTaxService::class)->setResidencyStatus(Auth::id(), $status);
    }

    public function setLegalStructure(string $structure): void
    {
        if (! in_array($structure, ['individual', 'company'], true)) {
            return;
        }

        app(RentalTaxService::class)->setLegalStructure(Auth::id(), $structure);
    }

    public function saveTaxPaid(): void
    {
        $this->validate(['tax_paid_input' => ['required', 'numeric', 'min:0']]);

        app(RentalTaxService::class)->setTaxAlreadyPaid(Auth::id(), (int) $this->year, (float) $this->tax_paid_input);
    }

    public function render()
    {
        $summary = app(RentalTaxService::class)->annualSummary(Auth::id(), (int) $this->year);

        return view('livewire.tax.index', [
            'summary' => $summary,
            'availableYears' => collect(range((int) now()->year, (int) now()->year - 4))->all(),
        ]);
    }
}
