<?php

namespace Tests\Feature;

use App\Livewire\Tenancies\Show as TenancyShow;
use App\Livewire\Tenant\PayRent;
use App\Models\AppNotification;
use App\Models\Payment;
use App\Models\RentCharge;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Communication corrections, section 6 — the approved payment-confirmation templates, wired into their real trigger points, not just defined. */
class RentPaymentCommunicationTemplatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_gets_a_proper_submission_confirmation_not_just_a_flash_message(): void
    {
        $this->seed();
        $tenancy = Tenancy::active()->with('tenant', 'house.block.property')->firstOrFail();
        $tenant = $tenancy->tenant;
        $tenantUser = User::factory()->create();
        $tenantUser->syncRoles(['tenant']);
        $tenant->update(['user_id' => $tenantUser->id]);

        RentCharge::where('tenancy_id', $tenancy->id)->delete();
        RentCharge::create([
            'tenancy_id' => $tenancy->id, 'period_year' => now()->year, 'period_month' => now()->month,
            'due_date' => now()->subDays(2), 'amount_expected' => 20000, 'amount_paid' => 0, 'status' => 'overdue',
        ]);

        Livewire::actingAs($tenantUser)->test(PayRent::class)
            ->call('openOfflineForm')
            ->set('offline_method', 'bank')
            ->set('offline_amount', '20000')
            ->set('offline_payment_date', now()->toDateString())
            ->set('offline_reference', 'BANKREF123')
            ->call('submitOfflinePayment')
            ->assertHasNoErrors();

        $notification = AppNotification::where('notifiable_type', $tenant->getMorphClass())
            ->where('notifiable_id', $tenant->id)
            ->where('event_type', 'rent_payment_submitted')
            ->first();

        $this->assertNotNull($notification, 'Tenant must receive a real, trackable submission confirmation — not only a transient flash message.');
        $this->assertStringContainsString('awaiting verification', $notification->body);
        $this->assertStringContainsString('BANKREF123', $notification->body);
        $this->assertStringContainsString('KSh 20,000.00', $notification->body);
    }

    public function test_tenant_sees_fully_settled_wording_only_when_truly_nothing_else_is_outstanding(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $tenancy = Tenancy::active()->whereHas('house.block.property', fn ($q) => $q->where('landlord_id', $landlord->id))->firstOrFail();

        RentCharge::where('tenancy_id', $tenancy->id)->delete();
        $charge = RentCharge::create([
            'tenancy_id' => $tenancy->id, 'period_year' => now()->year, 'period_month' => now()->month,
            'due_date' => now()->subDays(2), 'amount_expected' => 15000, 'amount_paid' => 0, 'status' => 'overdue',
        ]);

        $payment = Payment::create([
            'tenancy_id' => $tenancy->id, 'rent_charge_id' => $charge->id, 'amount' => 15000,
            'payment_date' => now(), 'method' => 'bank', 'status' => 'awaiting_landlord_confirmation',
            'source' => 'tenant_submitted_offline',
        ]);
        $charge->update(['amount_paid' => 15000, 'status' => 'paid']);

        Livewire::actingAs($landlord)->test(TenancyShow::class, ['tenancy' => $tenancy])
            ->call('confirmPayment', $payment->id)
            ->assertHasNoErrors();

        $notification = AppNotification::where('related_type', $payment->getMorphClass())
            ->where('related_id', $payment->id)
            ->where('event_type', 'payment_confirmed_by_landlord')
            ->first();

        $this->assertNotNull($notification);
        $this->assertStringContainsString('fully settled', $notification->body);
    }

    public function test_a_dispute_uses_the_could_not_be_verified_template_with_the_landlords_own_reason(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $tenancy = Tenancy::active()->whereHas('house.block.property', fn ($q) => $q->where('landlord_id', $landlord->id))->firstOrFail();

        RentCharge::where('tenancy_id', $tenancy->id)->delete();
        $charge = RentCharge::create([
            'tenancy_id' => $tenancy->id, 'period_year' => now()->year, 'period_month' => now()->month,
            'due_date' => now()->subDays(2), 'amount_expected' => 15000, 'amount_paid' => 0, 'status' => 'overdue',
        ]);
        $payment = Payment::create([
            'tenancy_id' => $tenancy->id, 'rent_charge_id' => $charge->id, 'amount' => 15000,
            'payment_date' => now(), 'method' => 'bank', 'status' => 'awaiting_landlord_confirmation',
            'source' => 'tenant_submitted_offline',
        ]);

        Livewire::actingAs($landlord)->test(TenancyShow::class, ['tenancy' => $tenancy])
            ->call('disputePayment', $payment->id, 'No matching transaction found on our bank statement.')
            ->assertHasNoErrors();

        $notification = AppNotification::where('related_type', $payment->getMorphClass())
            ->where('related_id', $payment->id)
            ->where('event_type', 'payment_disputed')
            ->first();

        $this->assertNotNull($notification);
        $this->assertStringContainsString('unable to verify', $notification->body);
        $this->assertStringContainsString('No matching transaction found on our bank statement.', $notification->body);
        $this->assertStringContainsString('do not make another payment', $notification->body);
    }
}
