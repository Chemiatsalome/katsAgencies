<?php

namespace Tests\Feature;

use App\Livewire\Arrears\Index as ArrearsIndex;
use App\Models\AppNotification;
use App\Models\RentCharge;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Communication corrections, section 12 — the landlord sees the exact message and its real cost before anything is sent or charged, rather than a single-click immediate send. */
class ArrearsReminderPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_previewing_a_reminder_shows_the_message_without_sending_anything(): void
    {
        $this->seed();
        $tenancy = Tenancy::active()->firstOrFail();
        $landlord = User::find($tenancy->house->block->property->landlord_id);

        RentCharge::create([
            'tenancy_id' => $tenancy->id, 'period_year' => now()->year, 'period_month' => now()->month,
            'due_date' => now()->subDays(3), 'amount_expected' => 10000, 'amount_paid' => 0, 'status' => 'overdue',
        ]);

        $component = Livewire::actingAs($landlord)->test(ArrearsIndex::class)
            ->call('previewReminder', $tenancy->id)
            ->assertHasNoErrors();

        $this->assertNotNull($component->get('previewingTenancyId'));
        $this->assertEquals(0, AppNotification::where('notifiable_type', $tenancy->tenant->getMorphClass())
            ->where('notifiable_id', $tenancy->tenant->id)->count());
    }

    public function test_confirming_from_the_preview_actually_sends_it(): void
    {
        $this->seed();
        $tenancy = Tenancy::active()->firstOrFail();
        $landlord = User::find($tenancy->house->block->property->landlord_id);

        RentCharge::create([
            'tenancy_id' => $tenancy->id, 'period_year' => now()->year, 'period_month' => now()->month,
            'due_date' => now()->subDays(3), 'amount_expected' => 10000, 'amount_paid' => 0, 'status' => 'overdue',
        ]);

        Livewire::actingAs($landlord)->test(ArrearsIndex::class)
            ->call('previewReminder', $tenancy->id)
            ->call('sendReminder', $tenancy->id)
            ->assertHasNoErrors()
            ->assertSet('previewingTenancyId', null);

        $this->assertTrue(AppNotification::where('notifiable_type', $tenancy->tenant->getMorphClass())
            ->where('notifiable_id', $tenancy->tenant->id)->exists());
    }

    public function test_cancelling_the_preview_sends_nothing(): void
    {
        $this->seed();
        $tenancy = Tenancy::active()->firstOrFail();
        $landlord = User::find($tenancy->house->block->property->landlord_id);

        RentCharge::create([
            'tenancy_id' => $tenancy->id, 'period_year' => now()->year, 'period_month' => now()->month,
            'due_date' => now()->subDays(3), 'amount_expected' => 10000, 'amount_paid' => 0, 'status' => 'overdue',
        ]);

        Livewire::actingAs($landlord)->test(ArrearsIndex::class)
            ->call('previewReminder', $tenancy->id)
            ->call('cancelPreview')
            ->assertSet('previewingTenancyId', null);

        $this->assertEquals(0, AppNotification::where('notifiable_type', $tenancy->tenant->getMorphClass())
            ->where('notifiable_id', $tenancy->tenant->id)->count());
    }
}
