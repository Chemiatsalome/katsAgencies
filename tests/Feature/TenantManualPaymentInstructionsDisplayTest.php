<?php

namespace Tests\Feature;

use App\Livewire\Tenant\PayRent;
use App\Models\House;
use App\Models\LandlordSetting;
use App\Models\Property;
use App\Models\Tenancy;
use App\Models\Tenant;
use App\Services\PaymentGatewayService;
use App\Services\PaymentInstructionService;
use App\Services\TenancyProvisioningService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Narrowed manual-payment-instructions task: the tenant's existing Pay Rent
 * page (disabled M-Pesa fields/button included) is NEVER touched — only
 * the explanatory panel shown when the landlord is on Manual Payment
 * Tracking changes, to show the landlord's own configured destinations
 * instead of (or alongside) a generic "contact your landlord" message.
 */
class TenantManualPaymentInstructionsDisplayTest extends TestCase
{
    use RefreshDatabase;

    private function tenancyFor(User $landlord, ?Property $property = null): Tenancy
    {
        $property ??= $landlord->properties()->firstOrFail();
        $house = House::whereHas('block', fn ($q) => $q->where('property_id', $property->id))->vacant()->first()
            ?? House::whereHas('block', fn ($q) => $q->where('property_id', $property->id))->firstOrFail();

        $tenant = Tenant::create([
            'name' => 'Manual Instructions Tenant '.uniqid(),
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

    private function actingTenant(Tenancy $tenancy): User
    {
        return app(TenancyProvisioningService::class)->createPortalAccount(
            $tenancy->tenant, $tenancy->tenant->name, 'tenant-'.uniqid().'@example.test', 'password'
        );
    }

    public function test_a_manual_tracking_landlord_with_no_instructions_shows_the_exact_fallback_wording(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');
        $tenancy = $this->tenancyFor($landlord);

        Livewire::actingAs($this->actingTenant($tenancy))->test(PayRent::class)
            ->assertSee('Your landlord has not yet provided payment instructions through Kats Agencies.')
            ->assertDontSee('How to pay your rent')
            // The disabled online-payment form itself must still render —
            // this task never touches it.
            ->assertSee('M-Pesa Phone Number')
            ->assertSee('Pay Now');
    }

    public function test_a_manual_tracking_landlord_with_configured_instructions_shows_them_with_the_exact_intro_wording(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');
        $tenancy = $this->tenancyFor($landlord);

        app(PaymentInstructionService::class)->save($landlord, $landlord->id, null, 'mpesa_paybill', [
            'paybill_number' => '555666', 'recipient_name' => 'Jane Landlord', 'account_instructions' => 'Use your house number',
        ], 'Pay before the 5th of each month.', true);

        Livewire::actingAs($this->actingTenant($tenancy))->test(PayRent::class)
            ->assertSee('How to pay your rent')
            ->assertSee('Your landlord accepts payments directly')
            ->assertSee('Kats Agencies does not receive or hold your rental payments')
            ->assertSee('M-Pesa Paybill')
            ->assertSee('555666')
            ->assertSee('Jane Landlord')
            ->assertSee('Pay before the 5th of each month.')
            ->assertDontSee('Your landlord has not yet provided payment instructions')
            // Disabled online-payment form still renders, untouched.
            ->assertSee('M-Pesa Phone Number');
    }

    public function test_a_property_override_is_what_that_propertys_tenant_actually_sees(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');
        $properties = $landlord->properties()->take(2)->get();
        [$propertyA, $propertyB] = $properties;
        $tenancyA = $this->tenancyFor($landlord, $propertyA);
        $tenancyB = $this->tenancyFor($landlord, $propertyB);

        app(PaymentInstructionService::class)->save($landlord, $landlord->id, null, 'cash', [
            'payment_location' => 'HQ Office', 'authorized_recipient' => 'Front Desk',
        ], null, true);

        app(PaymentInstructionService::class)->save($landlord, $landlord->id, $propertyA->id, 'cash', [
            'payment_location' => 'Property A Office', 'authorized_recipient' => 'Caretaker A',
        ], null, true);

        Livewire::actingAs($this->actingTenant($tenancyA))->test(PayRent::class)
            ->assertSee('Property A Office')
            ->assertDontSee('HQ Office');

        Livewire::actingAs($this->actingTenant($tenancyB))->test(PayRent::class)
            ->assertSee('HQ Office')
            ->assertDontSee('Property A Office');
    }

    public function test_a_direct_landlord_with_broken_credentials_never_shows_manual_instructions_or_falls_back_to_kats_paybill(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        LandlordSetting::forget($landlord->id, 'payout_shortcode');
        LandlordSetting::forget($landlord->id, 'mpesa_passkey');
        LandlordSetting::set($landlord->id, 'collection_method', 'direct');
        $tenancy = $this->tenancyFor($landlord);

        app(PaymentInstructionService::class)->save($landlord, $landlord->id, null, 'cash', [
            'payment_location' => 'Should never show here', 'authorized_recipient' => 'Nobody',
        ], null, true);

        Livewire::actingAs($this->actingTenant($tenancy))->test(PayRent::class)
            ->assertDontSee('Should never show here')
            ->assertDontSee('How to pay your rent')
            ->assertSee('set up online M-Pesa payment for this property');
    }
}
