<?php

namespace Tests\Feature;

use App\Livewire\Tenancies\Show;
use App\Models\Block;
use App\Models\House;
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
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Part 4 (collapsible panel state) and Part 5 (advance credit / outstanding
 * rent presentation) of the Property Terms / Tenant Invitations / Maintenance
 * / Manage Tenancy improvements.
 */
class TenancyManagePanelAndBalanceTest extends TestCase
{
    use RefreshDatabase;

    private function makeTenancy(float $monthlyRent = 50000): array
    {
        $this->seed(RoleSeeder::class);
        $landlord = User::factory()->create();
        $landlord->syncRoles(['landlord']);

        $property = Property::create(['landlord_id' => $landlord->id, 'name' => 'P', 'type' => 'apartment', 'address' => 'A', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'B1']);
        $house = House::create([
            'block_id' => $block->id, 'house_number' => 'A1', 'type' => 'two_bedroom',
            'monthly_rent' => $monthlyRent, 'deposit_amount' => $monthlyRent,
            'electricity_arrangement' => 'included', 'water_arrangement' => 'included', 'status' => 'occupied',
        ]);
        $tenant = Tenant::create(['name' => 'Jane Tenant', 'phone' => '0700000601', 'payment_due_day' => 1]);
        $tenancy = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => $monthlyRent, 'deposit_required' => $monthlyRent, 'rent_due_day' => 1,
        ]);
        app(RentScheduleService::class)->ensureChargesForPeriod(null, $property->id, (int) now()->year, (int) now()->month);

        return [$landlord, $tenancy->fresh()];
    }

    // ===================== Part 4: collapsible panel state =====================

    public function test_a_section_reported_open_via_the_native_toggle_event_stays_open_across_a_later_action(): void
    {
        [$landlord, $tenancy] = $this->makeTenancy(10000);

        $payment = Payment::create([
            'tenancy_id' => $tenancy->id, 'rent_charge_id' => $tenancy->rentCharges()->first()->id,
            'amount' => 10000, 'payment_date' => now()->toDateString(), 'method' => 'cash',
            'recorded_by' => $landlord->id, 'source' => 'manual_entry', 'status' => 'confirmed',
        ]);

        $component = Livewire::actingAs($landlord)->test(Show::class, ['tenancy' => $tenancy]);

        $component->assertSet('openSections.rent', false);

        // Simulates the browser's native 'toggle' event firing after the
        // landlord clicks <summary> — not a manually attached session or
        // component state, the same event the real markup listens for via
        // wire:toggle="setSectionOpen('rent', $event.target.open)".
        $component->call('setSectionOpen', 'rent', true);
        $component->assertSet('openSections.rent', true);

        // An unrelated inner action (editing a payment) must not reset it —
        // this is exactly the bug: previously nothing on the rent-section's
        // own <details> tag ever reflected server state, so any Livewire
        // re-render dropped the `open` attribute entirely.
        $component->call('startEditingPayment', $payment->id)
            ->set('edit_amount', '9000')
            ->set('correction_reason', 'test correction')
            ->call('updatePayment');

        $component->assertSet('openSections.rent', true);
    }

    public function test_sections_default_closed_and_are_independent_of_each_other(): void
    {
        [$landlord, $tenancy] = $this->makeTenancy();

        $component = Livewire::actingAs($landlord)->test(Show::class, ['tenancy' => $tenancy]);

        $component->assertSet('openSections.rent', false)
            ->assertSet('openSections.deposit', false)
            ->assertSet('openSections.contract', false)
            ->assertSet('openSections.notices', false);

        $component->call('setSectionOpen', 'deposit', true);

        $component->assertSet('openSections.rent', false)
            ->assertSet('openSections.deposit', true)
            ->assertSet('openSections.contract', false)
            ->assertSet('openSections.notices', false);
    }

    public function test_an_unknown_section_key_is_ignored(): void
    {
        [$landlord, $tenancy] = $this->makeTenancy();

        Livewire::actingAs($landlord)->test(Show::class, ['tenancy' => $tenancy])
            ->call('setSectionOpen', 'not_a_real_section', true)
            ->assertSet('openSections', ['rent' => false, 'deposit' => false, 'contract' => false, 'notices' => false]);
    }

    // ===================== Part 5: advance credit / outstanding rent presentation =====================

    public function test_an_overpaid_tenancy_is_shown_as_advance_credit_not_a_negative_balance(): void
    {
        [$landlord, $tenancy] = $this->makeTenancy(10000);

        app(PaymentAllocationService::class)->allocate($tenancy, 190000, now(), [
            'method' => 'bank', 'recorded_by' => $landlord->id, 'source' => 'manual_entry',
        ]);

        // This is the exact root cause behind the reported bug: balance()
        // filters by status != 'paid', which does not exclude 'advance' —
        // so an overpaid charge genuinely contributes a negative figure
        // here. That's correct, existing ledger behavior (see Tenancy::
        // balance()'s own docblock) and must not change; only the display
        // below must stop presenting this specific negative number as if
        // it were the headline "Rent Balance".
        $this->assertSame(-180000.0, $tenancy->fresh()->balance());
        $this->assertSame(180000.0, $tenancy->fresh()->advanceCreditAvailable());

        Livewire::actingAs($landlord)->test(Show::class, ['tenancy' => $tenancy])
            ->assertSee('Advance Credit')
            ->assertSee('180,000')
            ->assertDontSee('-180,000');
    }

    public function test_a_tenancy_owing_rent_is_shown_as_outstanding_rent(): void
    {
        [$landlord, $tenancy] = $this->makeTenancy(10000);

        $charge = $tenancy->rentCharges()->first();
        $charge->update(['due_date' => now()->subDay()->toDateString()]);
        $charge->recalculateStatus();

        Livewire::actingAs($landlord)->test(Show::class, ['tenancy' => $tenancy])
            ->assertSee('Outstanding Rent')
            ->assertSee('10,000')
            ->assertDontSee('Advance Credit');
    }

    public function test_a_fully_settled_tenancy_shows_a_zero_rent_balance(): void
    {
        [$landlord, $tenancy] = $this->makeTenancy(10000);

        $charge = $tenancy->rentCharges()->first();
        Payment::create([
            'tenancy_id' => $tenancy->id, 'rent_charge_id' => $charge->id,
            'amount' => 10000, 'payment_date' => now()->toDateString(), 'method' => 'cash',
            'recorded_by' => $landlord->id, 'source' => 'manual_entry', 'status' => 'confirmed',
        ]);

        Livewire::actingAs($landlord)->test(Show::class, ['tenancy' => $tenancy])
            ->assertSee('Rent Balance')
            ->assertSee('KSh 0')
            ->assertDontSee('Advance Credit')
            ->assertDontSee('Outstanding Rent');
    }

    public function test_deposits_never_affect_the_rent_balance_display(): void
    {
        [$landlord, $tenancy] = $this->makeTenancy(10000);

        app(\App\Services\DepositService::class)->recordPayment(
            $tenancy, 50000, now()->toDateString(), 'cash', null, 'Security deposit', $landlord->id,
        );

        // A deposit, however large, must never be read as rent credit —
        // deposit_payments is a separate table/ledger entirely.
        $this->assertSame(0.0, $tenancy->fresh()->advanceCreditAvailable());

        Livewire::actingAs($landlord)->test(Show::class, ['tenancy' => $tenancy])
            ->assertDontSee('Advance Credit');
    }
}
