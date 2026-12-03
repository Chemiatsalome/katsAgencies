<?php

namespace Tests\Feature;

use App\Livewire\Settings\Index as SettingsIndex;
use App\Models\House;
use App\Models\LandlordSetting;
use App\Models\MaintenanceSchedule;
use App\Models\MaintenanceTask;
use App\Models\RentCharge;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LandlordSettingsAndAutomationTest extends TestCase
{
    use RefreshDatabase;

    public function test_landlord_can_save_rent_reminder_schedule(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();

        Livewire::actingAs($landlord)
            ->test(SettingsIndex::class)
            ->set('tab', 'reminders')
            ->set('reminder_days_before', '5,2')
            ->set('reminder_days_after', '2,10')
            ->set('reminder_channels', ['in_app', 'email'])
            ->call('saveReminders')
            ->assertHasNoErrors();

        $this->assertEquals('5,2', LandlordSetting::get($landlord->id, 'reminder_days_before'));
        $this->assertEquals('in_app,email', LandlordSetting::get($landlord->id, 'reminder_channels'));
    }

    public function test_rent_reminder_command_notifies_once_and_is_idempotent(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->with('house.block.property')->firstOrFail();

        $charge = RentCharge::create([
            'tenancy_id' => $tenancy->id,
            'period_year' => now()->year,
            'period_month' => now()->month,
            'due_date' => now()->toDateString(),
            'amount_expected' => $tenancy->monthly_rent,
            'amount_paid' => 0,
            'status' => 'unpaid',
        ]);

        $this->artisan('notifications:rent-reminders')->assertSuccessful();

        $this->assertDatabaseHas('app_notifications', [
            'related_type' => $charge->getMorphClass(),
            'related_id' => $charge->id,
            'event_type' => 'rent_due_today',
        ]);
        $this->assertEquals(1, \App\Models\AppNotification::where('related_id', $charge->id)->where('event_type', 'rent_due_today')->count());

        // Running it again on the same day must not create a duplicate.
        $this->artisan('notifications:rent-reminders')->assertSuccessful();
        $this->assertEquals(1, \App\Models\AppNotification::where('related_id', $charge->id)->where('event_type', 'rent_due_today')->count());
    }

    /**
     * Communication corrections fix: the approved verbatim "upcoming rent
     * reminder" template (A) never pre-emptively threatens a late fee —
     * that claim only ever belongs to template F, which requires a fee
     * GENUINELY already assessed on the charge (RentCharge.late_fee_charged_at),
     * never merely "the landlord has the feature enabled." A fee can't
     * have been assessed yet for a charge that isn't even due.
     */
    public function test_due_soon_reminder_never_pre_emptively_threatens_an_unassessed_late_fee(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->with('house.block.property')->firstOrFail();
        $landlordId = $tenancy->house->block->property->landlord_id;

        LandlordSetting::set($landlordId, 'reminder_days_before', '3');
        LandlordSetting::set($landlordId, 'reminder_channels', 'in_app,sms');
        LandlordSetting::set($landlordId, 'late_fee_enabled', '1');
        LandlordSetting::set($landlordId, 'late_fee_percentage', '10');

        $charge = RentCharge::create([
            'tenancy_id' => $tenancy->id,
            'period_year' => now()->addDays(3)->year,
            'period_month' => now()->addDays(3)->month,
            'due_date' => now()->addDays(3)->toDateString(),
            'amount_expected' => $tenancy->monthly_rent,
            'amount_paid' => 0,
            'status' => 'unpaid',
        ]);

        $this->artisan('notifications:rent-reminders')->assertSuccessful();

        $notification = \App\Models\AppNotification::where('related_id', $charge->id)
            ->where('event_type', 'rent_due_soon_3')
            ->first();

        $this->assertNotNull($notification);
        $this->assertStringNotContainsString('late fee', $notification->body);
    }

    public function test_overdue_charge_gets_a_weekly_reminder_until_paid(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->with('house.block.property')->firstOrFail();
        $landlordId = $tenancy->house->block->property->landlord_id;

        // Well clear of any day-offset in the default reminder_days_after
        // list, so only the weekly toggle below can explain a reminder.
        LandlordSetting::set($landlordId, 'reminder_days_after', '999');
        LandlordSetting::set($landlordId, 'reminder_weekly_enabled', '1');
        LandlordSetting::set($landlordId, 'reminder_weekly_day', 'monday');

        $dueDate = now()->subDays(10)->startOfDay();
        $charge = RentCharge::create([
            'tenancy_id' => $tenancy->id,
            'period_year' => $dueDate->year,
            'period_month' => $dueDate->month,
            'due_date' => $dueDate->toDateString(),
            'amount_expected' => $tenancy->monthly_rent,
            'amount_paid' => 0,
            'status' => 'overdue',
        ]);

        $nextMonday = now()->next(\Illuminate\Support\Carbon::MONDAY);
        $this->travelTo($nextMonday);

        $this->artisan('notifications:rent-reminders')->assertSuccessful();

        $eventType = 'rent_overdue_weekly_'.$nextMonday->format('oW');
        $this->assertDatabaseHas('app_notifications', [
            'related_id' => $charge->id,
            'event_type' => $eventType,
        ]);

        // Running again the same Monday must not duplicate.
        $this->artisan('notifications:rent-reminders')->assertSuccessful();
        $this->assertEquals(1, \App\Models\AppNotification::where('related_id', $charge->id)->where('event_type', $eventType)->count());

        // A non-Monday must not trigger it at all.
        \App\Models\AppNotification::where('related_id', $charge->id)->delete();
        $this->travelTo($nextMonday->copy()->addDay());
        $this->artisan('notifications:rent-reminders')->assertSuccessful();
        $this->assertEquals(0, \App\Models\AppNotification::where('related_id', $charge->id)->count());
    }

    public function test_contract_expiry_command_notifies_the_landlord_at_a_milestone(): void
    {
        $this->seed();

        $tenancy = Tenancy::active()->with('house.block.property.landlord')->firstOrFail();
        $tenancy->update(['lease_end_date' => now()->addDays(30)->toDateString()]);

        $landlord = $tenancy->house->block->property->landlord;

        $this->artisan('notifications:contract-expiry')->assertSuccessful();

        $this->assertDatabaseHas('app_notifications', [
            'notifiable_type' => $landlord->getMorphClass(),
            'notifiable_id' => $landlord->id,
            'event_type' => 'contract_expiry_30',
        ]);

        // The tenant is notified too (in their own phrasing), alongside the landlord.
        $this->assertDatabaseHas('app_notifications', [
            'notifiable_type' => $tenancy->tenant->getMorphClass(),
            'notifiable_id' => $tenancy->tenant->id,
            'event_type' => 'contract_expiry_30',
        ]);
        $this->assertEquals(2, \App\Models\AppNotification::where('related_id', $tenancy->id)->where('event_type', 'contract_expiry_30')->count());

        $this->artisan('notifications:contract-expiry')->assertSuccessful();
        $this->assertEquals(2, \App\Models\AppNotification::where('related_id', $tenancy->id)->where('event_type', 'contract_expiry_30')->count());
    }

    public function test_recurring_maintenance_command_generates_a_task_and_is_idempotent(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        $property = $landlord->properties()->firstOrFail();

        $schedule = MaintenanceSchedule::create([
            'property_id' => $property->id,
            'title' => 'Fire Extinguisher Check',
            'category' => 'safety',
            'frequency_months' => 6,
            'next_due_date' => now()->subDay()->toDateString(),
            'is_active' => true,
        ]);

        $this->artisan('maintenance:generate-recurring-tasks')->assertSuccessful();

        $this->assertDatabaseHas('maintenance_tasks', [
            'maintenance_schedule_id' => $schedule->id,
            'title' => 'Fire Extinguisher Check',
            'status' => 'submitted',
        ]);
        $this->assertEquals(1, MaintenanceTask::where('maintenance_schedule_id', $schedule->id)->count());

        $schedule->refresh();
        $this->assertTrue($schedule->next_due_date->isFuture());

        // Second run: schedule is no longer due, so nothing new should be created.
        $this->artisan('maintenance:generate-recurring-tasks')->assertSuccessful();
        $this->assertEquals(1, MaintenanceTask::where('maintenance_schedule_id', $schedule->id)->count());
    }
}
