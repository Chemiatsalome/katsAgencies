<?php

namespace App\Livewire\Reports;

use App\Services\FeatureEntitlementService;
use App\Services\ReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Layout;

#[Layout('layouts.admin')]
class Index extends Component
{
    use WithPagination;

    #[Url]
    public string $type = 'rent_collection';

    #[Url]
    public string $year = '';

    #[Url]
    public string $month = '';

    #[Url]
    public int $perPage = 25;

    // Report types whose underlying query actually filters by year/month.
    // The rest (arrears/cash_flow/property_performance/occupancy/vacancy/
    // contract_expiry/deposits) always show current-state or trailing-12-
    // month data regardless of these controls — showing the Year/Month
    // selectors for them would silently do nothing and mislead the landlord
    // into thinking they changed what they're looking at.
    public const DATE_FILTERABLE_TYPES = ['rent_collection', 'income', 'expenses', 'maintenance_cost', 'payment_history'];

    /**
     * The subset of ReportService::available() gated behind
     * 'reports.advanced' (Basic+, see FeatureEntitlementService) — the
     * cross-period/analytical reports, as opposed to the straightforward
     * transaction listings every tier gets. This page itself (unlike
     * Analytics\Performance.php) is never fully gated — only these report
     * types are, both in the type selector offered and in what build()
     * will actually generate.
     */
    public const ADVANCED_TYPES = ['cash_flow', 'property_performance', 'occupancy', 'vacancy', 'maintenance_cost'];

    public function mount(): void
    {
        // No manager permission unlocks this page — financial reports stay
        // landlord-only regardless of what else a manager has been granted.
        abort_unless(Auth::user()->hasRole('landlord'), 403);

        if ($this->year === '') {
            $this->year = (string) now()->year;
        }
    }

    private function advancedReportsRestricted(): bool
    {
        return app(FeatureEntitlementService::class)->isRestricted('reports.advanced', Auth::id());
    }

    /**
     * Backend enforcement, not just hiding the option in available() below
     * — $type is a public Livewire property, settable by a direct request
     * regardless of what the dropdown offered. Falls back to the universal
     * default rather than erroring, since this can legitimately happen
     * right after a downgrade takes effect under a type the URL still names.
     */
    public function updatedType(): void
    {
        if (in_array($this->type, self::ADVANCED_TYPES, true) && $this->advancedReportsRestricted()) {
            $this->type = 'rent_collection';
        }
    }

    private function build(): array
    {
        $this->updatedType();

        return app(ReportService::class)->generate($this->type, Auth::id(), [
            'year' => (int) $this->year,
            'month' => $this->month !== '' ? (int) $this->month : null,
        ]);
    }

    public function exportCsv()
    {
        $report = $this->build();
        $filename = $this->type.'-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $report['columns']);
            foreach ($report['rows'] as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename);
    }

    public function exportPdf()
    {
        $report = $this->build();
        $title = $this->available()[$this->type] ?? 'Report';

        $pdf = Pdf::loadView('reports.pdf', ['report' => $report, 'title' => $title]);

        return response()->streamDownload(
            fn () => print ($pdf->output()),
            $this->type.'-'.now()->format('Y-m-d').'.pdf'
        );
    }

    private function available(): array
    {
        $types = app(ReportService::class)->available();

        if ($this->advancedReportsRestricted()) {
            $types = array_diff_key($types, array_flip(self::ADVANCED_TYPES));
        }

        return $types;
    }

    public function render()
    {
        $report = $this->build();

        $page = $this->getPage();
        $rows = collect($report['rows']);
        $paginatedRows = new LengthAwarePaginator(
            $rows->forPage($page, $this->perPage)->values(),
            $rows->count(),
            $this->perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()]
        );

        return view('livewire.reports.index', [
            'types' => $this->available(),
            'report' => $report,
            'rows' => $paginatedRows,
            'isDateFilterable' => in_array($this->type, self::DATE_FILTERABLE_TYPES, true),
        ]);
    }
}
