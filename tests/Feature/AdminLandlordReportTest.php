<?php

namespace Tests\Feature;

use App\Livewire\Admin\Reports\LandlordReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Regression coverage for a real reported bug: the landlord <select> used
 * plain wire:model, which only syncs on the *next* server round-trip — but
 * nothing else on the page triggers one, so picking a landlord visibly did
 * nothing at all (the Export button, gated on $landlordId being set, could
 * never appear). Fixed to wire:model.live, and the page now also shows an
 * on-screen summary once a landlord is selected, matching the completeness
 * of the sibling Platform Reports page instead of being just a blind CSV
 * export button.
 */
class AdminLandlordReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_selecting_a_landlord_immediately_shows_a_summary_and_export_button(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $landlord->forceFill(['approved_at' => now()])->save();

        $component = Livewire::actingAs($admin)->test(LandlordReport::class);

        // Before selecting anything, there's nothing to export yet.
        $component->assertDontSee('Export CSV');

        // wire:model.live means setting the property alone (as the select
        // would on change) must already trigger the summary to render —
        // no separate action call needed.
        $component->set('landlordId', $landlord->id)
            ->assertSee('Export CSV')
            ->assertSee('Properties')
            ->assertSee('Occupancy Rate')
            ->assertSee($landlord->name);
    }

    public function test_export_streams_a_csv_for_the_selected_landlord(): void
    {
        $this->seed();
        $admin = User::role('admin')->firstOrFail();
        $landlord = User::role('landlord')->firstOrFail();
        $landlord->forceFill(['approved_at' => now()])->save();

        Livewire::actingAs($admin)
            ->test(LandlordReport::class)
            ->set('landlordId', $landlord->id)
            ->call('export')
            ->assertFileDownloaded();
    }
}
