<?php

namespace Tests\Feature;

use App\Livewire\Tenant\Utilities\Index as TenantIndex;
use App\Livewire\Utilities\Index as LandlordIndex;
use App\Models\AppNotification;
use App\Models\Block;
use App\Models\House;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityBalanceSubmission;
use App\Models\UtilityBillRetrieval;
use App\Services\TenancyProvisioningService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Utilities Phase 7 — finalising the tenant-reported KPLC balance workflow
 * with a "Mark as Paid" fast path. This is a thin, intent-flagged variant
 * of the Phase 3 submit() flow (see UtilityBalanceReportingService::submit
 * ()'s own $paymentConfirmed parameter) — it never represents an actual
 * payment Kats processed. Builds directly on
 * UtilityBalanceReportingWorkflowTest's fixtures/shape rather than
 * duplicating that setup differently.
 */
class UtilityKplcMarkAsPaidTest extends TestCase
{
    use RefreshDatabase;

    private User $landlord;

    private House $house;

    private UtilityAccount $account;

    private Tenant $tenant;

    private User $tenantUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, PermissionSeeder::class]);

        $this->landlord = User::factory()->create();
        $this->landlord->syncRoles(['landlord']);
        $property = Property::create(['landlord_id' => $this->landlord->id, 'name' => 'Mark Paid Property', 'type' => 'apartment', 'address' => '1 Road', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'Block A']);
        $this->house = House::create([
            'block_id' => $block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'included', 'status' => 'occupied',
        ]);
        $this->account = UtilityAccount::create([
            'property_id' => $property->id, 'block_id' => $block->id, 'house_id' => $this->house->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'active',
            'account_or_meter_number' => '00112233445', 'account_number_source' => 'landlord_entered',
            'effective_from' => now()->toDateString(),
        ]);

        $this->tenant = Tenant::create(['name' => 'Mark Paid Tenant', 'phone' => '0700000001', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($this->tenant, [
            'house_id' => $this->house->id, 'move_in_date' => now()->subMonths(2)->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $this->tenantUser = User::factory()->create();
        $this->tenantUser->syncRoles(['tenant']);
        $this->tenant->update(['user_id' => $this->tenantUser->id]);
    }

    public function test_the_mark_as_paid_form_defaults_the_balance_to_zero(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openMarkAsPaidForm')
            ->assertSet('markPaid_balance_amount', '0.00')
            ->assertSet('markPaid_confirmed', false);
    }

    public function test_tenant_can_submit_a_mark_as_paid_report_with_reference_and_evidence(): void
    {
        $evidence = \Illuminate\Http\UploadedFile::fake()->create('receipt.pdf', 50, 'application/pdf');

        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openMarkAsPaidForm')
            ->set('markPaid_confirmed', true)
            ->set('markPaid_balance_amount', '0')
            ->set('markPaid_reference', 'QWE123XYZ')
            ->set('markPaid_evidence', $evidence)
            ->call('submitMarkAsPaid')
            ->assertHasNoErrors();

        $submission = UtilityBalanceSubmission::first();
        $this->assertNotNull($submission);
        $this->assertTrue($submission->payment_confirmed);
        $this->assertEqualsWithDelta(0.0, (float) $submission->reported_balance, 0.01);
        $this->assertSame('QWE123XYZ', $submission->reference_text);
        $this->assertSame($this->tenant->currentTenancy()->id, $submission->tenancy_id);
        $this->assertSame('tenant_reported', $submission->status);
        $this->assertTrue($submission->documents()->exists());
        $this->assertSame('tenant_reports_paid', $submission->displayStatusKey());
    }

    public function test_confirmation_checkbox_is_required(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openMarkAsPaidForm')
            ->set('markPaid_confirmed', false)
            ->set('markPaid_balance_amount', '0')
            ->call('submitMarkAsPaid')
            ->assertHasErrors(['markPaid_confirmed']);

        $this->assertSame(0, UtilityBalanceSubmission::count());
    }

    public function test_tenant_can_mark_as_paid_with_a_non_zero_remaining_balance(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openMarkAsPaidForm')
            ->set('markPaid_confirmed', true)
            ->set('markPaid_balance_amount', '300.75')
            ->call('submitMarkAsPaid')
            ->assertHasNoErrors();

        $submission = UtilityBalanceSubmission::first();
        $this->assertTrue($submission->payment_confirmed);
        $this->assertEqualsWithDelta(300.75, (float) $submission->reported_balance, 0.01);
    }

    public function test_a_new_report_becomes_the_latest_and_previous_reports_remain_in_history(): void
    {
        $first = UtilityBalanceSubmission::create([
            'utility_account_id' => $this->account->id, 'tenancy_id' => $this->tenant->currentTenancy()->id,
            'submitted_by' => $this->tenantUser->id, 'reported_balance' => 1250, 'checked_at' => now()->subDays(7)->toDateString(),
        ]);

        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openMarkAsPaidForm')
            ->set('markPaid_confirmed', true)
            ->set('markPaid_balance_amount', '0')
            ->call('submitMarkAsPaid')
            ->assertHasNoErrors();

        $this->assertSame(2, UtilityBalanceSubmission::count());

        $html = $this->actingAs($this->tenantUser)->get(route('tenant.utilities'))->getContent();
        $this->assertStringContainsString('Current reported balance', $html);
        $this->assertStringContainsString('KSh 0.00', $html);
        // The older report's amount must still be visible in history.
        $this->assertStringContainsString('1,250.00', $html);

        $first->refresh();
        $this->assertSame('tenant_reported', $first->status);
    }

    public function test_landlord_receives_a_notification_and_can_acknowledge(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openMarkAsPaidForm')
            ->set('markPaid_confirmed', true)
            ->set('markPaid_balance_amount', '0')
            ->call('submitMarkAsPaid');

        $this->assertTrue(AppNotification::where('event_type', 'utility_balance_submitted')->exists());

        $submission = UtilityBalanceSubmission::first();

        Livewire::actingAs($this->landlord)->test(LandlordIndex::class)
            ->set('tab', 'electricity')
            ->call('acknowledgeSubmission', $submission->id)
            ->assertHasNoErrors();

        $submission->refresh();
        $this->assertSame('landlord_acknowledged', $submission->status);
        $this->assertSame('landlord_acknowledged', $submission->displayStatusKey());

        // Phase 7 adds the tenant-facing acknowledgement notification.
        $this->assertTrue(AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('notifiable_id', $this->tenant->id)
            ->where('event_type', 'utility_balance_acknowledged')->exists());
    }

    public function test_acknowledging_twice_does_not_send_a_duplicate_notification(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openMarkAsPaidForm')->set('markPaid_confirmed', true)->set('markPaid_balance_amount', '0')
            ->call('submitMarkAsPaid');

        $submission = UtilityBalanceSubmission::first();

        app(\App\Services\UtilityBalanceReportingService::class)->acknowledge($submission, $this->landlord->id);
        app(\App\Services\UtilityBalanceReportingService::class)->acknowledge($submission, $this->landlord->id);

        $this->assertSame(1, AppNotification::where('event_type', 'utility_balance_acknowledged')->count());
    }

    public function test_landlord_can_dispute_a_mark_as_paid_report_with_a_reason(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openMarkAsPaidForm')->set('markPaid_confirmed', true)->set('markPaid_balance_amount', '0')
            ->call('submitMarkAsPaid');

        $submission = UtilityBalanceSubmission::first();

        Livewire::actingAs($this->landlord)->test(LandlordIndex::class)
            ->set('tab', 'electricity')
            ->call('startDisputeSubmission', $submission->id)
            ->set('submission_dispute_reason', 'No matching KPLC payment found')
            ->call('disputeSubmission')
            ->assertHasNoErrors();

        $submission->refresh();
        $this->assertSame('disputed', $submission->status);
        $this->assertSame('disputed', $submission->displayStatusKey());
        $this->assertTrue(AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('notifiable_id', $this->tenant->id)
            ->where('event_type', 'utility_balance_disputed')->exists());
    }

    public function test_a_new_report_can_be_submitted_while_an_earlier_one_awaits_acknowledgement(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openBalanceForm')->set('balance_amount', '500')->set('balance_checked_at', now()->toDateString())
            ->call('submitBalance');

        $this->assertSame(1, UtilityBalanceSubmission::where('status', 'tenant_reported')->count());

        // A second report — Mark as Paid — must not be blocked by the
        // first one still sitting unacknowledged.
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openMarkAsPaidForm')
            ->set('markPaid_confirmed', true)
            ->set('markPaid_balance_amount', '0')
            ->call('submitMarkAsPaid')
            ->assertHasNoErrors();

        $this->assertSame(2, UtilityBalanceSubmission::count());
    }

    public function test_tenant_cannot_mark_as_paid_for_another_tenants_account(): void
    {
        $house2 = House::create([
            'block_id' => $this->house->block_id, 'house_number' => 'A2', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'included', 'status' => 'occupied',
        ]);
        $otherAccount = UtilityAccount::create([
            'property_id' => $this->account->property_id, 'block_id' => $this->account->block_id, 'house_id' => $house2->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'active',
            'account_or_meter_number' => '00999888777', 'account_number_source' => 'landlord_entered',
            'effective_from' => now()->toDateString(),
        ]);

        $this->assertFalse($this->tenantUser->can('submit', [UtilityBalanceSubmission::class, $otherAccount]));
    }

    public function test_manager_without_review_permission_cannot_acknowledge_a_mark_as_paid_report(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openMarkAsPaidForm')->set('markPaid_confirmed', true)->set('markPaid_balance_amount', '0')
            ->call('submitMarkAsPaid');

        $submission = UtilityBalanceSubmission::first();

        $managerUser = User::factory()->create();
        $managerUser->syncRoles(['manager']);
        $managerUser->syncPermissions(['utilities.view']);
        \App\Models\Manager::create([
            'landlord_id' => $this->landlord->id, 'user_id' => $managerUser->id, 'name' => $managerUser->name,
            'phone' => '0700000099', 'email' => $managerUser->email, 'all_properties' => true, 'permissions' => ['utilities.view'],
            'status' => 'active', 'token' => \App\Models\Manager::generateToken(), 'expires_at' => now()->addDays(7),
            'invited_at' => now(), 'activated_at' => now(),
        ]);

        Livewire::actingAs($managerUser)->test(LandlordIndex::class)
            ->set('tab', 'electricity')
            ->call('acknowledgeSubmission', $submission->id)
            ->assertForbidden();
    }

    public function test_a_zero_balance_report_suppresses_further_reminders_until_a_new_outstanding_bill_appears(): void
    {
        UtilityBalanceSubmission::create([
            'utility_account_id' => $this->account->id, 'tenancy_id' => $this->tenant->currentTenancy()->id,
            'submitted_by' => $this->tenantUser->id, 'reported_balance' => 0, 'payment_confirmed' => true,
            'checked_at' => now()->subDays(60)->toDateString(),
        ]);

        $this->artisan('notifications:utility-balance-reminders')->assertSuccessful();

        $this->assertSame(0, AppNotification::where('event_type', 'like', 'utility_balance_overdue_%')->count());
    }

    public function test_reminders_resume_once_a_newer_outstanding_bill_is_recorded_after_a_zero_report(): void
    {
        $zeroReport = UtilityBalanceSubmission::create([
            'utility_account_id' => $this->account->id, 'tenancy_id' => $this->tenant->currentTenancy()->id,
            'submitted_by' => $this->tenantUser->id, 'reported_balance' => 0, 'payment_confirmed' => true,
            'checked_at' => now()->subDays(60)->toDateString(),
        ]);
        $zeroReport->forceFill(['created_at' => now()->subDays(60)])->save();

        UtilityBillRetrieval::create([
            'utility_account_id' => $this->account->id, 'status' => 'success',
            'outstanding_amount' => 450.00, 'bill_reference' => 'REF-NEW',
        ]);

        $this->artisan('notifications:utility-balance-reminders')->assertSuccessful();

        $this->assertSame(1, AppNotification::where('event_type', 'like', 'utility_balance_overdue_%')->count());
    }
}
