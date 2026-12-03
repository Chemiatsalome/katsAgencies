<?php

namespace Tests\Feature;

use App\Livewire\Tenancies\Show;
use App\Livewire\Tenant\Payments as TenantPayments;
use App\Models\Block;
use App\Models\House;
use App\Models\Manager;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\Property;
use App\Models\RentCharge;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PaymentAllocationService;
use App\Services\RentScheduleService;
use App\Services\TenancyProvisioningService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Manual rent payment correction feature — the KSh 108,000 vs 1,080,000
 * scenario from the spec, plus the authorization boundaries PaymentPolicy
 * exists to enforce.
 */
class PaymentCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private function makeTenancyWithOneChargeDue(float $monthlyRent = 108000): array
    {
        $this->seed(RoleSeeder::class);

        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);

        $property = Property::create(['landlord_id' => $landlord->id, 'name' => 'P', 'type' => 'apartment', 'address' => 'A', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'B1']);
        $house = House::create([
            'block_id' => $block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => $monthlyRent, 'deposit_amount' => $monthlyRent,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'included', 'status' => 'occupied',
        ]);
        $tenant = Tenant::create(['name' => 'Jane Tenant', 'phone' => '0700000111', 'payment_due_day' => 1]);
        $tenancy = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => $monthlyRent, 'deposit_required' => $monthlyRent, 'rent_due_day' => 1,
        ]);

        app(RentScheduleService::class)->ensureChargesForPeriod(null, $property->id, (int) now()->year, (int) now()->month);

        return [$landlord, $tenancy->fresh()];
    }

    public function test_landlord_can_correct_a_manually_recorded_payment_amount(): void
    {
        [$landlord, $tenancy] = $this->makeTenancyWithOneChargeDue(10000);

        $payments = app(PaymentAllocationService::class)->allocate($tenancy, 1080000, now(), [
            'method' => 'cash', 'recorded_by' => $landlord->id, 'source' => 'manual_entry',
        ]);

        // One mistaken entry commonly spans more than one row — the due
        // charge plus an advance — exactly what the spec's own example
        // amount does against a single 10,000 charge.
        $this->assertGreaterThanOrEqual(1, $payments->count());
        $dueRow = $payments->first();
        $this->assertSame(10000.0, (float) $dueRow->amount);

        $this->actingAs($landlord);
        $component = Volt::test(Show::class, ['tenancy' => $tenancy]);
        $component->call('startEditingPayment', $dueRow->id)
            ->set('edit_amount', '1000')
            ->set('correction_reason', 'Entered 10,000x too much by mistake')
            ->call('updatePayment')
            ->assertHasNoErrors();

        $dueRow->refresh();
        $this->assertSame(1000.0, (float) $dueRow->amount);

        // RentCharge balance must reflect the corrected figure, not the
        // original mistaken one — proving the existing recalculation path
        // (PaymentObserver -> RentCharge::recalculateStatus()) ran. Both
        // rows share this one charge (allocate()'s advance-remainder lands
        // on the same charge when it's the only one outstanding), so the
        // charge's own amount_paid is the corrected row plus the untouched
        // advance row, not the corrected row alone.
        $charge = RentCharge::find($dueRow->rent_charge_id);
        $this->assertSame(1071000.0, (float) $charge->amount_paid);

        // The correction reason and old/new amount are both traceable via
        // the existing activity log — no new audit table.
        // latest('id'), not latest('created_at') — this row's own creation
        // and this correction can land in the same second (activity_log's
        // created_at has no sub-second precision), and id is the only
        // unambiguous tiebreaker for which one actually happened last.
        $activity = $dueRow->activities()->latest('id')->first();
        $this->assertNotNull($activity);
        $this->assertSame('Entered 10,000x too much by mistake', $activity->getExtraProperty('correction_reason'));
        $this->assertSame((float) 10000, (float) $activity->changes()['old']['amount']);
        $this->assertSame((float) 1000, (float) $activity->changes()['attributes']['amount']);
    }

    public function test_correction_requires_a_reason(): void
    {
        [$landlord, $tenancy] = $this->makeTenancyWithOneChargeDue(10000);

        $payment = Payment::create([
            'tenancy_id' => $tenancy->id, 'rent_charge_id' => $tenancy->rentCharges()->first()->id,
            'amount' => 10000, 'payment_date' => now()->toDateString(), 'method' => 'cash',
            'recorded_by' => $landlord->id, 'source' => 'manual_entry',
        ]);

        $this->actingAs($landlord);
        Volt::test(Show::class, ['tenancy' => $tenancy])
            ->call('startEditingPayment', $payment->id)
            ->set('edit_amount', '5000')
            ->set('correction_reason', '')
            ->call('updatePayment')
            ->assertHasErrors(['correction_reason']);

        $this->assertSame(10000.0, (float) $payment->refresh()->amount);
    }

    public function test_landlord_cannot_correct_another_landlords_payment(): void
    {
        [$landlord, $tenancy] = $this->makeTenancyWithOneChargeDue(10000);

        $otherLandlord = User::factory()->create();
        $otherLandlord->syncRoles(['landlord']);

        $payment = Payment::create([
            'tenancy_id' => $tenancy->id, 'rent_charge_id' => $tenancy->rentCharges()->first()->id,
            'amount' => 10000, 'payment_date' => now()->toDateString(), 'method' => 'cash',
            'recorded_by' => $landlord->id, 'source' => 'manual_entry',
        ]);

        // Checked directly against the policy rather than through a full
        // Livewire mount cycle: an unrelated landlord already fails
        // TenancyPolicy::view() before ever reaching PaymentPolicy, which
        // would make a Livewire-level assertion here redundant with the
        // existing cross-landlord isolation tests rather than a test of
        // PaymentPolicy's own boundary.
        $this->assertTrue($landlord->can('correct', $payment));
        $this->assertFalse($otherLandlord->can('correct', $payment));
    }

    public function test_a_manager_with_only_tenancies_terminate_cannot_correct_a_payment(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);

        [$landlord, $tenancy] = $this->makeTenancyWithOneChargeDue(10000);

        $manager = Manager::create([
            'landlord_id' => $landlord->id, 'name' => 'M', 'phone' => '0700000222', 'email' => 'm@example.test',
            'all_properties' => true, 'permissions' => ['tenancies.terminate'], 'status' => 'active',
            'token' => Manager::generateToken(), 'expires_at' => now()->addDays(7), 'invited_at' => now(), 'activated_at' => now(),
        ]);
        $managerUser = User::create(['name' => $manager->name, 'email' => $manager->email, 'password' => bcrypt('password'), 'status' => 'active']);
        $managerUser->assignRole('manager');
        $managerUser->givePermissionTo('tenancies.terminate');
        $manager->update(['user_id' => $managerUser->id]);

        $payment = Payment::create([
            'tenancy_id' => $tenancy->id, 'rent_charge_id' => $tenancy->rentCharges()->first()->id,
            'amount' => 10000, 'payment_date' => now()->toDateString(), 'method' => 'cash',
            'recorded_by' => $landlord->id, 'source' => 'manual_entry',
        ]);

        // This manager already can confirm/dispute/record payments via
        // TenancyPolicy::update() — proving the *new*, stricter PaymentPolicy
        // still refuses them is the whole point of this test.
        $this->assertTrue($managerUser->can('update', $tenancy));
        $this->assertFalse($managerUser->can('correct', $payment));

        // Livewire's test harness turns an AuthorizationException thrown by
        // an action into a forbidden response rather than letting it
        // surface as a raw exception (the same convention
        // LandlordDocumentsModuleTest's Manager-component test already
        // relies on), so this is asserted as a response, not a thrown
        // exception.
        $this->actingAs($managerUser);
        Volt::test(Show::class, ['tenancy' => $tenancy])
            ->call('startEditingPayment', $payment->id)
            ->assertForbidden();
    }

    public function test_an_automatically_received_mpesa_transaction_cannot_be_corrected(): void
    {
        [$landlord, $tenancy] = $this->makeTenancyWithOneChargeDue(10000);

        $transaction = MpesaTransaction::create([
            'tenancy_id' => $tenancy->id, 'purpose' => 'rent', 'collection_mode' => 'platform',
            'checkout_request_id' => 'ws_CO_test123', 'amount' => 10000, 'status' => 'success',
            'initiated_by' => $landlord->id, 'phone' => '254700000111',
        ]);

        $payment = Payment::create([
            'tenancy_id' => $tenancy->id, 'rent_charge_id' => $tenancy->rentCharges()->first()->id,
            'amount' => 10000, 'payment_date' => now()->toDateString(), 'method' => 'mpesa',
            'recorded_by' => $landlord->id, 'source' => 'system_payment',
            'mpesa_transaction_id' => $transaction->id,
        ]);

        $this->assertFalse($payment->isCorrectable());
        $this->assertFalse($landlord->can('correct', $payment));

        $this->actingAs($landlord);
        Volt::test(Show::class, ['tenancy' => $tenancy])
            ->call('startEditingPayment', $payment->id)
            ->assertForbidden();
    }

    public function test_correcting_a_confirmed_payment_notifies_the_tenant(): void
    {
        [$landlord, $tenancy] = $this->makeTenancyWithOneChargeDue(10000);

        $payment = Payment::create([
            'tenancy_id' => $tenancy->id, 'rent_charge_id' => $tenancy->rentCharges()->first()->id,
            'amount' => 10000, 'payment_date' => now()->toDateString(), 'method' => 'cash',
            'recorded_by' => $landlord->id, 'source' => 'manual_entry', 'status' => 'confirmed',
        ]);

        $this->actingAs($landlord);
        Volt::test(Show::class, ['tenancy' => $tenancy])
            ->call('startEditingPayment', $payment->id)
            ->set('edit_amount', '8000')
            ->set('correction_reason', 'Overstated by 2,000')
            ->call('updatePayment')
            ->assertHasNoErrors();

        // Notifications route to the Tenant model directly, same as the
        // existing confirmPayment()/disputePayment() notifications above.
        $this->assertDatabaseHas('app_notifications', [
            'notifiable_type' => $tenancy->tenant->getMorphClass(),
            'notifiable_id' => $tenancy->tenant->id,
            'event_type' => 'payment_corrected',
        ]);
    }

    public function test_tenant_can_request_correction_of_their_own_pending_offline_claim_without_touching_the_ledger(): void
    {
        [$landlord, $tenancy] = $this->makeTenancyWithOneChargeDue(10000);

        $tenantUser = app(TenancyProvisioningService::class)->createPortalAccount(
            $tenancy->tenant, $tenancy->tenant->name, 'request-correction-tenant@example.test', 'password'
        );

        $payment = Payment::create([
            'tenancy_id' => $tenancy->id, 'rent_charge_id' => $tenancy->rentCharges()->first()->id,
            'amount' => 500, 'payment_date' => now()->toDateString(), 'method' => 'cash',
            'recorded_by' => $tenantUser->id, 'source' => 'tenant_submitted_offline',
            'status' => 'awaiting_landlord_confirmation',
        ]);

        $this->actingAs($tenantUser);
        Volt::test(TenantPayments::class)
            ->call('startRequestingCorrection', $payment->id)
            ->set('correction_note', 'I actually paid KSh 5,000, not 500')
            ->call('requestCorrection', $payment->id)
            ->assertHasNoErrors();

        // Still exactly what the tenant originally claimed — a tenant
        // request never changes the amount or the ledger themselves.
        $this->assertSame(500.0, (float) $payment->refresh()->amount);
        $this->assertSame('awaiting_landlord_confirmation', $payment->status);

        $this->assertDatabaseHas('app_notifications', [
            'notifiable_type' => $landlord->getMorphClass(),
            'notifiable_id' => $landlord->id,
            'event_type' => 'tenant_requested_payment_correction',
        ]);
    }

    public function test_tenant_cannot_request_correction_without_a_note(): void
    {
        [, $tenancy] = $this->makeTenancyWithOneChargeDue(10000);

        $tenantUser = app(TenancyProvisioningService::class)->createPortalAccount(
            $tenancy->tenant, $tenancy->tenant->name, 'no-note-tenant@example.test', 'password'
        );

        $payment = Payment::create([
            'tenancy_id' => $tenancy->id, 'rent_charge_id' => $tenancy->rentCharges()->first()->id,
            'amount' => 500, 'payment_date' => now()->toDateString(), 'method' => 'cash',
            'recorded_by' => $tenantUser->id, 'source' => 'tenant_submitted_offline',
            'status' => 'awaiting_landlord_confirmation',
        ]);

        $this->actingAs($tenantUser);
        Volt::test(TenantPayments::class)
            ->call('startRequestingCorrection', $payment->id)
            ->set('correction_note', '')
            ->call('requestCorrection', $payment->id)
            ->assertHasErrors(['correction_note']);

        $this->assertDatabaseMissing('app_notifications', ['event_type' => 'tenant_requested_payment_correction']);
    }

    public function test_tenant_cannot_request_correction_of_another_tenants_payment(): void
    {
        [, $tenancy] = $this->makeTenancyWithOneChargeDue(10000);

        $otherTenant = Tenant::create(['name' => 'Someone Else', 'phone' => '0700000333', 'payment_due_day' => 1]);
        $otherTenantUser = app(TenancyProvisioningService::class)->createPortalAccount(
            $otherTenant, $otherTenant->name, 'other-request-tenant@example.test', 'password'
        );

        $payment = Payment::create([
            'tenancy_id' => $tenancy->id, 'rent_charge_id' => $tenancy->rentCharges()->first()->id,
            'amount' => 500, 'payment_date' => now()->toDateString(), 'method' => 'cash',
            'recorded_by' => 1, 'source' => 'tenant_submitted_offline',
            'status' => 'awaiting_landlord_confirmation',
        ]);

        $this->actingAs($otherTenantUser);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        Volt::test(TenantPayments::class)
            ->call('requestCorrection', $payment->id);
    }
}
