<?php

namespace Tests\Feature;

use App\Livewire\Admin\Subscriptions\Index as AdminSubscriptionsIndex;
use App\Livewire\Landlord\Subscription\Index as LandlordSubscriptionIndex;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\SubscriptionPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Stage 3-9 item 9 — reuses the existing dompdf/streamDownload pattern (Tenant\Statements), never generates a receipt for an unverified payment. */
class SubscriptionReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_landlord_can_download_a_receipt_for_a_verified_payment(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);

        $payment = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($payment, 'QFTRECEIPT1', $landlord);
        app(SubscriptionPaymentService::class)->verify($payment, $admin);

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->call('downloadReceipt', $payment->id)
            ->assertFileDownloaded('subscription-receipt-'.$payment->id.'.pdf');
    }

    public function test_landlord_cannot_download_a_receipt_for_an_unverified_payment(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);

        $payment = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        Livewire::actingAs($landlord)->test(LandlordSubscriptionIndex::class)
            ->call('downloadReceipt', $payment->id);
    }

    public function test_a_landlord_cannot_download_another_landlords_receipt(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $other = User::factory()->create();
        $other->assignRole('landlord');
        $admin = User::role('admin')->firstOrFail();
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);

        $payment = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($payment, 'QFTRECEIPT2', $landlord);
        app(SubscriptionPaymentService::class)->verify($payment, $admin);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        Livewire::actingAs($other)->test(LandlordSubscriptionIndex::class)
            ->call('downloadReceipt', $payment->id);
    }

    public function test_admin_can_download_any_verified_receipt(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        $admin = User::role('admin')->firstOrFail();
        $plan = SubscriptionPlan::create(['name' => 'Monthly', 'billing_period' => 'monthly', 'price' => 1000, 'currency' => 'KES', 'is_active' => true]);

        $payment = app(SubscriptionPaymentService::class)->createPaymentRequest($landlord, $plan);
        app(SubscriptionPaymentService::class)->submitTransactionReference($payment, 'QFTRECEIPT3', $landlord);
        app(SubscriptionPaymentService::class)->verify($payment, $admin);

        Livewire::actingAs($admin)->test(AdminSubscriptionsIndex::class)
            ->call('downloadReceipt', $payment->id)
            ->assertFileDownloaded('subscription-receipt-'.$payment->id.'.pdf');
    }
}
