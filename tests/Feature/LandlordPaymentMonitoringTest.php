<?php

namespace Tests\Feature;

use App\Livewire\Landlord\Payments\Index as LandlordPayments;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\RentCharge;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The landlord-owned counterpart to Admin\Payments\Index — direct-collection
 * rent/deposit money never touches Kats' account, so the landlord who
 * actually received (or didn't receive) it is this page's resolving
 * authority (see MpesaInvestigationService::assertCanResolve()), not admin.
 */
class LandlordPaymentMonitoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_non_landlord_cannot_reach_the_page(): void
    {
        $this->seed();
        $tenant = User::factory()->create();
        $tenant->syncRoles(['tenant']);

        $this->actingAs($tenant)->get(route('manage.payments.index'))->assertForbidden();
    }

    public function test_landlord_only_sees_their_own_portfolios_transactions(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $tenancy = Tenancy::active()
            ->whereHas('house.block.property', fn ($q) => $q->where('landlord_id', $landlord->id))
            ->firstOrFail();

        $otherLandlord = User::factory()->create();
        $otherLandlord->syncRoles(['landlord']);
        $otherProperty = \App\Models\Property::create([
            'landlord_id' => $otherLandlord->id, 'name' => 'Other Landlord Property',
            'type' => 'apartment', 'status' => 'active',
        ]);

        $ownTransaction = MpesaTransaction::create([
            'tenancy_id' => $tenancy->id, 'initiated_by' => User::factory()->create()->id,
            'phone' => '254712345678', 'amount' => 4000,
            'checkout_request_id' => 'checkout-own-1', 'status' => 'pending',
        ]);

        $html = Livewire::actingAs($landlord)->test(LandlordPayments::class)->html();

        $this->assertStringContainsString('checkout-own-1', $html);
        $this->assertStringNotContainsString($otherProperty->name, $html);
    }

    public function test_sms_topup_and_subscription_rows_never_appear_on_this_page(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        MpesaTransaction::create([
            'landlord_id' => $landlord->id, 'initiated_by' => $landlord->id,
            'phone' => '254712345678', 'amount' => 500, 'purpose' => 'sms_topup',
            'checkout_request_id' => 'checkout-sms-own-1', 'status' => 'pending',
        ]);

        $html = Livewire::actingAs($landlord)->test(LandlordPayments::class)->html();

        $this->assertStringNotContainsString('checkout-sms-own-1', $html);
    }

    public function test_landlord_can_resolve_their_own_transaction_as_successful_from_this_page(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $tenancy = Tenancy::active()
            ->whereHas('house.block.property', fn ($q) => $q->where('landlord_id', $landlord->id))
            ->firstOrFail();

        $charge = RentCharge::create([
            'tenancy_id' => $tenancy->id,
            'period_year' => now()->year, 'period_month' => now()->month,
            'due_date' => now(), 'amount_expected' => 4000, 'amount_paid' => 0, 'status' => 'unpaid',
        ]);
        Payment::create([
            'tenancy_id' => $tenancy->id, 'rent_charge_id' => $charge->id,
            'amount' => 4000, 'payment_date' => now()->format('Y-m-d'), 'method' => 'cash',
            'reference_number' => 'LANDLORD-PAGE-REF-1', 'recorded_by' => $landlord->id, 'status' => 'confirmed',
        ]);

        $transaction = MpesaTransaction::create([
            'tenancy_id' => $tenancy->id, 'initiated_by' => User::factory()->create()->id,
            'phone' => '254712345678', 'amount' => 4000,
            'checkout_request_id' => 'checkout-page-success-1', 'status' => 'pending',
        ]);

        Livewire::actingAs($landlord)->test(LandlordPayments::class)
            ->call('startResolve', $transaction->id, 'successful')
            ->set('resolveReason', 'Found on my statement.')
            ->set('resolveReference', 'LANDLORD-PAGE-REF-1')
            ->call('confirmResolve')
            ->assertHasNoErrors();

        $this->assertEquals('success', $transaction->fresh()->status);
    }

    public function test_landlord_cannot_resolve_another_landlords_transaction_via_this_page(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $otherLandlord = User::factory()->create();
        $otherLandlord->syncRoles(['landlord']);
        $otherProperty = \App\Models\Property::create([
            'landlord_id' => $otherLandlord->id, 'name' => 'Isolation Property',
            'type' => 'apartment', 'status' => 'active',
        ]);
        $block = \App\Models\Block::create(['property_id' => $otherProperty->id, 'name' => 'Block A']);
        $house = \App\Models\House::create([
            'block_id' => $block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 5000, 'deposit_amount' => 5000,
            'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'shared', 'status' => 'occupied',
        ]);
        $otherTenant = \App\Models\Tenant::create(['name' => 'Isolation Tenant', 'phone' => '0700111222', 'payment_due_day' => 1]);
        $otherTenancy = app(\App\Services\TenancyProvisioningService::class)->createTenancyForExistingTenant($otherTenant, [
            'house_id' => $house->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 5000, 'deposit_required' => 5000, 'rent_due_day' => 1,
        ]);

        $transaction = MpesaTransaction::create([
            'tenancy_id' => $otherTenancy->id, 'initiated_by' => User::factory()->create()->id,
            'phone' => '254712345678', 'amount' => 5000,
            'checkout_request_id' => 'checkout-isolation-1', 'status' => 'pending',
        ]);

        // Not visible, and not reachable via a crafted call to confirmResolve either.
        $html = Livewire::actingAs($landlord)->test(LandlordPayments::class)->html();
        $this->assertStringNotContainsString('checkout-isolation-1', $html);

        Livewire::actingAs($landlord)->test(LandlordPayments::class)
            ->call('startResolve', $transaction->id, 'failed')
            ->set('resolveReason', 'Attempting to resolve someone else\'s transaction.')
            ->call('confirmResolve');

        $this->assertEquals('pending', $transaction->fresh()->status, 'A landlord must never resolve another landlord\'s transaction.');
    }
}
