<?php

namespace Tests\Feature;

use App\Livewire\RentCharges\Index as RentChargesIndex;
use App\Models\AppNotification;
use App\Models\LandlordSetting;
use App\Models\RentCharge;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A landlord-triggered "Send Reminder" on the Rent & Payments page —
 * independent of the scheduled notifications:rent-reminders command, for
 * nudging one specific overdue tenant right now instead of waiting for the
 * next scheduled day-offset/weekly run.
 */
class RentChargeManualReminderTest extends TestCase
{
    use RefreshDatabase;

    public function test_landlord_can_manually_send_a_reminder_for_an_overdue_charge(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->firstOrFail();
        $landlord = User::find($tenancy->house->block->property->landlord_id);

        $charge = RentCharge::create([
            'tenancy_id' => $tenancy->id,
            'period_year' => now()->year,
            'period_month' => now()->month,
            'due_date' => now()->subDays(3),
            'amount_expected' => 10000,
            'amount_paid' => 0,
            'status' => 'overdue',
        ]);

        Livewire::actingAs($landlord)
            ->test(RentChargesIndex::class)
            ->call('sendReminder', $charge->id)
            ->assertHasNoErrors();

        // Event type is now template-specific (e.g. rent_reminder_overdue_{id}_{date})
        // rather than one fixed string — see RentCommunicationService::reminderFor().
        $this->assertTrue(
            AppNotification::where('related_type', $charge->getMorphClass())
                ->where('related_id', $charge->id)
                ->where('event_type', 'like', 'rent_reminder_%_'.now()->format('Ymd'))
                ->exists()
        );
    }

    public function test_clicking_send_reminder_twice_the_same_day_only_sends_once(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->firstOrFail();
        $landlord = User::find($tenancy->house->block->property->landlord_id);

        $charge = RentCharge::create([
            'tenancy_id' => $tenancy->id,
            'period_year' => now()->year,
            'period_month' => now()->month,
            'due_date' => now()->subDays(3),
            'amount_expected' => 10000,
            'amount_paid' => 0,
            'status' => 'overdue',
        ]);

        $component = Livewire::actingAs($landlord)->test(RentChargesIndex::class);
        $component->call('sendReminder', $charge->id);
        $component->call('sendReminder', $charge->id);

        $this->assertEquals(
            1,
            AppNotification::where('related_type', $charge->getMorphClass())
                ->where('related_id', $charge->id)
                ->where('event_type', 'like', 'rent_reminder_%_'.now()->format('Ymd'))
                ->count()
        );
    }

    /**
     * Communication corrections fix: a reminder must only claim a late fee
     * once one has GENUINELY been assessed on this specific charge
     * (RentCharge.late_fee_charged_at/late_fee_amount) — never merely
     * because the landlord has the feature switched on. See template F's
     * own rule ("never threaten unconfigured/unassessed charges").
     */
    public function test_manual_reminder_mentions_the_late_fee_once_one_has_genuinely_been_assessed(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->firstOrFail();
        $landlordId = $tenancy->house->block->property->landlord_id;
        $landlord = User::find($landlordId);

        LandlordSetting::set($landlordId, 'late_fee_enabled', '1');
        LandlordSetting::set($landlordId, 'late_fee_percentage', '5');
        LandlordSetting::set($landlordId, 'late_fee_grace_days', '0');

        $charge = RentCharge::create([
            'tenancy_id' => $tenancy->id,
            'period_year' => now()->year,
            'period_month' => now()->month,
            'due_date' => now()->subDays(3),
            'amount_expected' => 10000,
            'amount_paid' => 0,
            'status' => 'overdue',
        ]);

        app(\App\Services\RentScheduleService::class)->applyLateFees($landlordId);

        Livewire::actingAs($landlord)
            ->test(RentChargesIndex::class)
            ->call('sendReminder', $charge->id);

        $notification = AppNotification::where('related_type', $charge->getMorphClass())
            ->where('related_id', $charge->id)
            ->first();

        $this->assertStringContainsString('late fee', $notification->body);
    }

    /** The mirror of the above — enabled but genuinely not yet assessed on this charge must never claim one. */
    public function test_manual_reminder_never_claims_an_unassessed_late_fee(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->firstOrFail();
        $landlordId = $tenancy->house->block->property->landlord_id;
        $landlord = User::find($landlordId);

        LandlordSetting::set($landlordId, 'late_fee_enabled', '1');
        LandlordSetting::set($landlordId, 'late_fee_percentage', '5');

        $charge = RentCharge::create([
            'tenancy_id' => $tenancy->id,
            'period_year' => now()->year,
            'period_month' => now()->month,
            'due_date' => now()->subDays(3),
            'amount_expected' => 10000,
            'amount_paid' => 0,
            'status' => 'overdue',
        ]);

        Livewire::actingAs($landlord)
            ->test(RentChargesIndex::class)
            ->call('sendReminder', $charge->id);

        $notification = AppNotification::where('related_type', $charge->getMorphClass())
            ->where('related_id', $charge->id)
            ->first();

        $this->assertStringNotContainsString('late fee', $notification->body);
    }

    public function test_a_manager_without_tenancy_access_cannot_send_a_reminder_for_another_landlords_charge(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->firstOrFail();
        $outsider = User::factory()->create();
        $outsider->assignRole('landlord');

        $charge = RentCharge::create([
            'tenancy_id' => $tenancy->id,
            'period_year' => now()->year,
            'period_month' => now()->month,
            'due_date' => now()->subDays(3),
            'amount_expected' => 10000,
            'amount_paid' => 0,
            'status' => 'overdue',
        ]);

        Livewire::actingAs($outsider)
            ->test(RentChargesIndex::class)
            ->call('sendReminder', $charge->id)
            ->assertForbidden();
    }
}
