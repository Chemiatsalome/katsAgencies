<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\House;
use App\Models\LandlordPaymentInstruction;
use App\Models\LandlordPaymentInstructionAudit;
use App\Models\Property;
use App\Models\Tenancy;
use App\Models\Tenant;
use App\Services\PaymentInstructionService;
use App\Services\TenancyProvisioningService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Manual payment instructions (narrowed scope): a Manual Payment Tracking
 * landlord configures where/how tenants pay them directly, outside the
 * app — reusing nothing from PaymentGatewayService (no Daraja dependency),
 * never falling back to the Kats platform Paybill. Called directly against
 * the service, not through the Livewire UI, to isolate the actual data/
 * resolution/notification logic from form wiring.
 */
class PaymentInstructionServiceTest extends TestCase
{
    use RefreshDatabase;

    private function tenancyFor(User $landlord, ?Property $property = null): Tenancy
    {
        $property ??= $landlord->properties()->firstOrFail();
        $house = House::whereHas('block', fn ($q) => $q->where('property_id', $property->id))->vacant()->first()
            ?? House::whereHas('block', fn ($q) => $q->where('property_id', $property->id))->firstOrFail();

        $tenant = Tenant::create([
            'name' => 'Payment Instruction Tenant '.uniqid(),
            'phone' => '0700'.random_int(100000, 999999),
            'payment_due_day' => 1,
        ]);

        return app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id,
            'move_in_date' => now()->subMonth()->format('Y-m-d'),
            'monthly_rent' => 20000,
            'deposit_required' => $house->deposit_amount,
            'rent_due_day' => 1,
        ]);
    }

    public function test_saving_a_method_requires_its_fields(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $this->expectException(InvalidArgumentException::class);

        app(PaymentInstructionService::class)->save($landlord, $landlord->id, null, 'mpesa_paybill', [], null, true);
    }

    public function test_a_fully_configured_method_saves_and_resolves(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        app(PaymentInstructionService::class)->save($landlord, $landlord->id, null, 'mpesa_paybill', [
            'paybill_number' => '123456',
            'recipient_name' => 'Jane Landlord',
            'account_instructions' => 'Use your house number',
        ], 'Pay before the 5th.', true);

        $resolved = app(PaymentInstructionService::class)->resolvedFor($landlord->id, null);

        $this->assertCount(1, $resolved);
        $this->assertEquals('mpesa_paybill', $resolved->first()->method);
        $this->assertEquals('123456', $resolved->first()->details['paybill_number']);
    }

    public function test_disabling_a_method_removes_it_from_the_resolved_set(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $service = app(PaymentInstructionService::class);

        $service->save($landlord, $landlord->id, null, 'cash', [
            'payment_location' => 'Office', 'authorized_recipient' => 'Caretaker',
        ], null, true);

        $this->assertTrue($service->hasAnyConfigured($landlord->id, null));

        $service->save($landlord, $landlord->id, null, 'cash', [
            'payment_location' => 'Office', 'authorized_recipient' => 'Caretaker',
        ], null, false);

        $this->assertFalse($service->hasAnyConfigured($landlord->id, null));
    }

    public function test_a_property_specific_override_replaces_the_default_for_that_property_only(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $properties = $landlord->properties()->take(2)->get();
        $this->assertGreaterThanOrEqual(2, $properties->count(), 'Seeded fixture must give this landlord at least 2 properties.');
        [$propertyA, $propertyB] = $properties;
        $service = app(PaymentInstructionService::class);

        $service->save($landlord, $landlord->id, null, 'mpesa_till', [
            'till_number' => '111111', 'recipient_name' => 'Default Name',
        ], null, true);

        $service->save($landlord, $landlord->id, $propertyA->id, 'mpesa_till', [
            'till_number' => '222222', 'recipient_name' => 'Property A Name',
        ], null, true);

        $resolvedA = $service->resolvedFor($landlord->id, $propertyA->id);
        $resolvedB = $service->resolvedFor($landlord->id, $propertyB->id);

        $this->assertEquals('222222', $resolvedA->firstWhere('method', 'mpesa_till')->details['till_number']);
        $this->assertEquals('111111', $resolvedB->firstWhere('method', 'mpesa_till')->details['till_number']);
    }

    public function test_tenants_only_ever_see_their_own_property_applicable_instructions(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $properties = $landlord->properties()->take(2)->get();
        [$propertyA, $propertyB] = $properties;
        $service = app(PaymentInstructionService::class);

        $service->save($landlord, $landlord->id, $propertyA->id, 'cash', [
            'payment_location' => 'Property A Office', 'authorized_recipient' => 'Caretaker A',
        ], null, true);

        $resolvedB = $service->resolvedFor($landlord->id, $propertyB->id);

        $this->assertTrue($resolvedB->where('method', 'cash')->isEmpty(), "Property B's tenants must never see Property A's cash instructions.");
    }

    public function test_every_save_is_recorded_in_the_audit_trail(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        app(PaymentInstructionService::class)->save($landlord, $landlord->id, null, 'bank_transfer', [
            'bank_name' => 'Equity', 'account_holder_name' => 'Jane', 'account_number' => '0011', 'reference_instructions' => 'House number',
        ], null, true);

        $this->assertDatabaseHas('landlord_payment_instruction_audits', [
            'user_id' => $landlord->id,
            'method' => 'bank_transfer',
            'action' => 'created',
            'changed_by' => $landlord->id,
        ]);
    }

    public function test_changing_an_existing_default_notifies_only_tenants_without_a_property_override(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $properties = $landlord->properties()->take(2)->get();
        [$propertyA, $propertyB] = $properties;
        $service = app(PaymentInstructionService::class);

        $tenancyA = $this->tenancyFor($landlord, $propertyA);
        $tenancyB = $this->tenancyFor($landlord, $propertyB);

        $service->save($landlord, $landlord->id, null, 'cash', [
            'payment_location' => 'HQ Office', 'authorized_recipient' => 'Front Desk',
        ], null, true);

        // Property A gets its own override — its tenant must NOT be
        // notified again when the landlord-wide default later changes,
        // since their own effective destination never moved.
        $service->save($landlord, $landlord->id, $propertyA->id, 'cash', [
            'payment_location' => 'Property A Office', 'authorized_recipient' => 'Caretaker A',
        ], null, true);

        AppNotification::query()->delete();

        $service->save($landlord, $landlord->id, null, 'cash', [
            'payment_location' => 'New HQ Office', 'authorized_recipient' => 'Front Desk',
        ], null, true);

        $this->assertTrue(
            AppNotification::where('notifiable_type', $tenancyB->tenant->getMorphClass())->where('notifiable_id', $tenancyB->tenant->id)->exists(),
            'Property B (no override) must be notified when the landlord-wide default changes.'
        );
        $this->assertFalse(
            AppNotification::where('notifiable_type', $tenancyA->tenant->getMorphClass())->where('notifiable_id', $tenancyA->tenant->id)->exists(),
            'Property A (has its own override) must NOT be notified by a default-only change that never reaches it.'
        );
    }

    public function test_saving_identical_content_again_is_a_no_op_and_sends_no_duplicate_notification(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $service = app(PaymentInstructionService::class);

        $details = ['payment_location' => 'Office', 'authorized_recipient' => 'Caretaker'];
        $service->save($landlord, $landlord->id, null, 'cash', $details, null, true);

        AppNotification::query()->delete();

        $service->save($landlord, $landlord->id, null, 'cash', $details, null, true);

        $this->assertEquals(0, AppNotification::where('event_type', 'payment_instructions_changed')->count());
    }
}
