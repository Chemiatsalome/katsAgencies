<?php

namespace Tests\Feature;

use App\Livewire\Admin\Payments\Index;
use App\Models\MpesaTransaction;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Phase 4 audit, Finding 4: the admin-facing side of Admin\Payments\Index —
 * previously fully read-only, now also able to re-query Safaricom and
 * record an evidence-based resolution through MpesaInvestigationService.
 * The service's own authorisation/locking/audit-trail guarantees are
 * covered directly in MpesaInvestigationServiceTest; this file covers the
 * Livewire wiring (route access, the resolve-dialog flow, validation).
 *
 * Privacy/authority revision: Kats is only the actual recipient for
 * subscription_payment/sms_topup, so admin's resolve actions (Mark
 * successful/failed/cancelled) here are scoped to those purposes only —
 * rent/deposit (always direct-collection) resolve through the landlord's
 * own MpesaInvestigation page instead, covered in
 * LandlordMpesaInvestigationResponseTest. `requery()` stays available to
 * admin for every purpose (a read-only Safaricom status check reveals no
 * tenant identity on its own).
 */
class AdminMpesaInvestigationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->syncRoles(['admin']);

        return $admin;
    }

    public function test_a_non_admin_cannot_reach_the_payments_page_at_all(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();

        $this->actingAs($landlord)->get(route('admin.payments.index'))->assertForbidden();
    }

    public function test_admin_can_mark_a_stuck_subscription_payment_failed_with_a_reason(): void
    {
        $this->seed();
        $admin = $this->admin();
        $landlord = User::role('landlord')->firstOrFail();

        $transaction = MpesaTransaction::create([
            'landlord_id' => $landlord->id,
            'initiated_by' => $landlord->id,
            'phone' => '254712345678',
            'amount' => 4000,
            'purpose' => 'subscription_payment',
            'checkout_request_id' => 'checkout-admin-ui-fail-1',
            'status' => 'pending',
        ]);

        Livewire::actingAs($admin)->test(Index::class)
            ->call('startResolve', $transaction->id, 'failed')
            ->set('resolveReason', 'Landlord confirmed by phone they declined the PIN prompt.')
            ->call('confirmResolve')
            ->assertHasNoErrors();

        $this->assertEquals('failed', $transaction->fresh()->status);
        $this->assertEquals($admin->id, $transaction->fresh()->investigated_by);
    }

    public function test_confirmResolve_requires_a_reason(): void
    {
        $this->seed();
        $admin = $this->admin();
        $landlord = User::role('landlord')->firstOrFail();

        $transaction = MpesaTransaction::create([
            'landlord_id' => $landlord->id,
            'initiated_by' => $landlord->id,
            'phone' => '254712345678',
            'amount' => 4000,
            'purpose' => 'subscription_payment',
            'checkout_request_id' => 'checkout-admin-ui-noreason-1',
            'status' => 'pending',
        ]);

        Livewire::actingAs($admin)->test(Index::class)
            ->call('startResolve', $transaction->id, 'failed')
            ->set('resolveReason', '')
            ->call('confirmResolve')
            ->assertHasErrors('resolveReason');

        $this->assertEquals('pending', $transaction->fresh()->status);
    }

    /**
     * Kats never resolves a direct-collection rent/deposit transaction —
     * even with the dialog open and a reason typed, the service rejects an
     * admin actor outright. Covers both the authorization-exception path
     * (surfaced as a form error, not a 500) and that nothing changes.
     */
    public function test_admin_cannot_resolve_a_rent_transaction_even_via_the_dialog(): void
    {
        $this->seed();
        $admin = $this->admin();
        $tenancy = Tenancy::active()->firstOrFail();

        $transaction = MpesaTransaction::create([
            'tenancy_id' => $tenancy->id,
            'initiated_by' => User::factory()->create()->id,
            'phone' => '254712345678',
            'amount' => 4000,
            'checkout_request_id' => 'checkout-admin-ui-locked-out-1',
            'status' => 'pending',
        ]);

        Livewire::actingAs($admin)->test(Index::class)
            ->call('startResolve', $transaction->id, 'failed')
            ->set('resolveReason', 'Admin should not be able to do this.')
            ->call('confirmResolve')
            ->assertHasErrors('resolveReason');

        $this->assertEquals('pending', $transaction->fresh()->status);
    }

    public function test_admin_requery_records_history_and_shows_a_status_message(): void
    {
        config([
            'services.mpesa.consumer_key' => 'test-key',
            'services.mpesa.consumer_secret' => 'test-secret',
            'services.mpesa.shortcode' => '174379',
            'services.mpesa.passkey' => 'test-passkey',
        ]);
        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3599]),
            '*/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'CheckoutRequestID' => 'checkout-admin-ui-requery-1',
                'ResultCode' => 1032,
                'ResultDesc' => 'Request cancelled by user',
            ]),
        ]);

        $this->seed();
        $admin = $this->admin();
        $tenancy = Tenancy::active()->firstOrFail();

        $transaction = MpesaTransaction::create([
            'tenancy_id' => $tenancy->id,
            'initiated_by' => User::factory()->create()->id,
            'phone' => '254712345678',
            'amount' => 4000,
            'checkout_request_id' => 'checkout-admin-ui-requery-1',
            'status' => 'pending',
        ]);

        Livewire::actingAs($admin)->test(Index::class)
            ->call('requery', $transaction->id);

        $this->assertEquals('cancelled', $transaction->fresh()->status);
        $this->assertEquals(1, \App\Models\MpesaStatusQuery::where('mpesa_transaction_id', $transaction->id)->where('source', 'admin_requery')->count());
    }

    /** The action methods must never be reachable for an sms_topup row, which has no tenancy-side resolution flow. */
    public function test_resolution_actions_are_not_offered_for_sms_topup_rows(): void
    {
        $this->seed();
        $admin = $this->admin();
        $landlord = User::role('landlord')->firstOrFail();

        MpesaTransaction::create([
            'landlord_id' => $landlord->id,
            'initiated_by' => $landlord->id,
            'phone' => '254712345678',
            'amount' => 500,
            'purpose' => 'sms_topup',
            'checkout_request_id' => 'checkout-admin-ui-sms-1',
            'status' => 'pending',
        ]);

        $html = Livewire::actingAs($admin)->test(Index::class)->html();

        $this->assertStringNotContainsString('Mark successful', $html);
    }

    /** Same as the sms_topup case above, but for rent/deposit — and the tenant's identity must not be printed into the page at all. */
    public function test_resolution_actions_and_tenant_identity_are_not_offered_for_rent_deposit_rows(): void
    {
        $this->seed();
        $admin = $this->admin();
        $tenancy = Tenancy::active()->with('tenant')->firstOrFail();

        MpesaTransaction::create([
            'tenancy_id' => $tenancy->id,
            'initiated_by' => User::factory()->create()->id,
            'phone' => '254712345678',
            'amount' => 4000,
            'checkout_request_id' => 'checkout-admin-ui-redacted-1',
            'status' => 'pending',
        ]);

        $html = Livewire::actingAs($admin)->test(Index::class)->html();

        $this->assertStringNotContainsString('Mark successful', $html);
        $this->assertStringNotContainsString('Mark failed', $html);
        $this->assertStringNotContainsString('Mark cancelled', $html);
        $this->assertStringNotContainsString($tenancy->tenant->name, $html);
    }
}
