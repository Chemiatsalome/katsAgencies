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
use App\Models\UtilityBillRetrieval;
use App\Services\Kplc\KplcBillEnquiryProvider;
use App\Services\Kplc\KplcBillEnquiryResult;
use App\Services\Kplc\KplcBillEnquiryUnavailableException;
use App\Services\Kplc\NullKplcBillEnquiryProvider;
use App\Services\TenancyProvisioningService;
use App\Services\UtilityKplcBillRetrievalService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Utilities Phase 6 — KPLC automated bill retrieval and the "Pay KPLC Bill"
 * fallback. There is no confirmed, authorised KPLC bill-enquiry provider or
 * direct-STK capability (see the Phase 6 feasibility report), so production
 * runs on NullKplcBillEnquiryProvider — these tests substitute a fake
 * provider bound to the same KplcBillEnquiryProvider contract to exercise
 * UtilityKplcBillRetrievalService's own logic (dedup, failure isolation,
 * never-overwrite-on-failure), the same way this codebase already fakes
 * HTTP-based providers elsewhere rather than hitting a live sandbox it
 * doesn't have credentials for.
 */
class UtilityKplcBillRetrievalTest extends TestCase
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

        $this->seed(RoleSeeder::class);

        $this->landlord = User::factory()->create();
        $this->landlord->syncRoles(['landlord']);
        $property = Property::create(['landlord_id' => $this->landlord->id, 'name' => 'KPLC Property', 'type' => 'apartment', 'address' => '1 Road', 'status' => 'active']);
        $block = Block::create(['property_id' => $property->id, 'name' => 'Block A']);
        $this->house = House::create([
            'block_id' => $block->id, 'house_number' => 'A1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'included', 'status' => 'occupied',
        ]);
        $this->account = UtilityAccount::create([
            'property_id' => $property->id, 'block_id' => $block->id, 'house_id' => $this->house->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'active',
            'account_or_meter_number' => '00112233445', 'account_number_source' => 'landlord_entered', 'provider' => 'KPLC',
            'effective_from' => now()->toDateString(),
        ]);

        $this->tenant = Tenant::create(['name' => 'KPLC Tenant', 'phone' => '0700000001', 'payment_due_day' => 1]);
        app(TenancyProvisioningService::class)->createTenancyForExistingTenant($this->tenant, [
            'house_id' => $this->house->id, 'move_in_date' => now()->subMonth()->toDateString(),
            'monthly_rent' => 10000, 'deposit_required' => 10000, 'rent_due_day' => 1,
        ]);
        $this->tenantUser = User::factory()->create();
        $this->tenantUser->syncRoles(['tenant']);
        $this->tenant->update(['user_id' => $this->tenantUser->id]);
    }

    private function fakeProvider(?KplcBillEnquiryResult $result = null, ?\Throwable $throw = null): void
    {
        $this->app->bind(KplcBillEnquiryProvider::class, fn () => new class($result, $throw) implements KplcBillEnquiryProvider
        {
            public function __construct(private ?KplcBillEnquiryResult $result, private ?\Throwable $throw) {}

            public function fetch(UtilityAccount $account): KplcBillEnquiryResult
            {
                if ($this->throw) {
                    throw $this->throw;
                }

                return $this->result;
            }
        });
    }

    public function test_default_production_binding_is_the_honest_unavailable_provider(): void
    {
        $this->assertInstanceOf(NullKplcBillEnquiryProvider::class, app(KplcBillEnquiryProvider::class));

        $retrieval = app(UtilityKplcBillRetrievalService::class)->retrieveForAccount($this->account);

        $this->assertSame('unavailable', $retrieval->status);
        $this->assertNull($retrieval->outstanding_amount);
    }

    public function test_successful_retrieval_is_recorded_and_tenant_is_notified(): void
    {
        $this->fakeProvider(new KplcBillEnquiryResult(
            outstandingAmount: 1234.50,
            billReference: 'REF-001',
            billingPeriodStart: Carbon::parse('2026-10-01'),
            billingPeriodEnd: Carbon::parse('2026-10-31'),
            dueDate: Carbon::parse('2026-11-20'),
        ));

        $retrieval = app(UtilityKplcBillRetrievalService::class)->retrieveForAccount($this->account);

        $this->assertSame('success', $retrieval->status);
        $this->assertEqualsWithDelta(1234.50, (float) $retrieval->outstanding_amount, 0.01);
        $this->assertSame('REF-001', $retrieval->bill_reference);
        $this->assertTrue(AppNotification::where('notifiable_type', $this->tenant->getMorphClass())
            ->where('notifiable_id', $this->tenant->id)
            ->where('event_type', 'utility_kplc_bill_retrieved')->exists());
    }

    public function test_retrying_the_same_bill_reference_does_not_create_a_duplicate(): void
    {
        $result = new KplcBillEnquiryResult(1234.50, 'REF-001', Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), Carbon::parse('2026-11-20'));
        $this->fakeProvider($result);

        app(UtilityKplcBillRetrievalService::class)->retrieveForAccount($this->account);
        app(UtilityKplcBillRetrievalService::class)->retrieveForAccount($this->account);

        $this->assertSame(1, UtilityBillRetrieval::where('utility_account_id', $this->account->id)->where('status', 'success')->count());
    }

    public function test_a_failed_retrieval_never_overwrites_the_last_successful_bill(): void
    {
        $this->fakeProvider(new KplcBillEnquiryResult(1234.50, 'REF-001', Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), Carbon::parse('2026-11-20')));
        app(UtilityKplcBillRetrievalService::class)->retrieveForAccount($this->account);

        $this->fakeProvider(null, new \RuntimeException('Gateway timeout'));
        $failedRetrieval = app(UtilityKplcBillRetrievalService::class)->retrieveForAccount($this->account);

        $this->assertSame('failed', $failedRetrieval->status);

        $latestSuccessful = UtilityBillRetrieval::where('utility_account_id', $this->account->id)
            ->where('status', 'success')->latest('created_at')->first();

        $this->assertNotNull($latestSuccessful);
        $this->assertEqualsWithDelta(1234.50, (float) $latestSuccessful->outstanding_amount, 0.01);
    }

    public function test_unavailable_is_never_interpreted_as_a_zero_balance(): void
    {
        $retrieval = app(UtilityKplcBillRetrievalService::class)->retrieveForAccount($this->account);

        $this->assertSame('unavailable', $retrieval->status);
        $this->assertNull($retrieval->outstanding_amount);
        $this->assertNotSame(0.0, $retrieval->outstanding_amount);
    }

    public function test_one_failing_account_does_not_stop_the_scheduled_command_from_processing_others(): void
    {
        $property2 = Property::create(['landlord_id' => $this->landlord->id, 'name' => 'Second Property', 'type' => 'apartment', 'address' => '2 Road', 'status' => 'active']);
        $block2 = Block::create(['property_id' => $property2->id, 'name' => 'Block B']);
        $house2 = House::create([
            'block_id' => $block2->id, 'house_number' => 'B1', 'type' => 'one_bedroom',
            'monthly_rent' => 10000, 'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter', 'water_arrangement' => 'included', 'status' => 'vacant',
        ]);
        UtilityAccount::create([
            'property_id' => $property2->id, 'block_id' => $block2->id, 'house_id' => $house2->id,
            'utility_type' => 'electricity', 'arrangement' => 'individual', 'status' => 'active',
            'account_or_meter_number' => '00999888777', 'account_number_source' => 'landlord_entered',
            'effective_from' => now()->toDateString(),
        ]);

        $this->fakeProvider(null, new \RuntimeException('Simulated provider crash'));

        $this->artisan('utilities:retrieve-kplc-bills')->assertSuccessful();

        $this->assertSame(2, UtilityBillRetrieval::count());
        $this->assertSame(2, UtilityBillRetrieval::where('status', 'failed')->count());
    }

    /**
     * Phase 8 removed the landlord UI's "Refresh now" button/action (see
     * the Utilities Electricity tab cleanup) — the underlying service call
     * it used to drive is unchanged and still covered directly here,
     * exercising the same 'manual' trigger path a future UI entry point
     * could reuse.
     */
    public function test_a_manually_triggered_retrieval_records_an_honest_unavailable_result(): void
    {
        $retrieval = app(UtilityKplcBillRetrievalService::class)->retrieveForAccount($this->account, 'manual', $this->landlord->id);

        $this->assertSame('unavailable', $retrieval->status);
        $this->assertSame('manual', $retrieval->triggered_by);
        $this->assertSame($this->landlord->id, $retrieval->triggered_by_user_id);
    }

    /**
     * Phase 8's final cleanup removed the dormant "Automatically Retrieved
     * Bill" section and its "Pay KPLC Bill" action from the tenant page
     * entirely (not just the landlord's "Refresh now") — nothing in
     * UtilityBillRetrieval is surfaced to a tenant anywhere any more, so
     * there's no longer a tenant-facing scoping property to prove here.
     * The backend architecture/model stays intact (see the other tests in
     * this file) for a possible future authorised integration.
     */
    public function test_retrieved_bill_data_is_not_surfaced_on_the_tenant_page(): void
    {
        $this->fakeProvider(new KplcBillEnquiryResult(500.00, 'REF-A', Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), null));
        app(UtilityKplcBillRetrievalService::class)->retrieveForAccount($this->account);

        $html = $this->actingAs($this->tenantUser)->get(route('tenant.utilities'))->getContent();

        $this->assertStringNotContainsString('REF-A', $html);
        $this->assertStringNotContainsString('Automatically Retrieved Bill', $html);
        $this->assertStringNotContainsString('payKplcBill', $html);
    }

    public function test_landlord_entering_a_non_numeric_electricity_account_number_is_rejected(): void
    {
        $pending = UtilityAccount::create([
            'property_id' => $this->account->property_id, 'block_id' => $this->account->block_id,
            'utility_type' => 'electricity', 'arrangement' => 'landlord_managed', 'status' => 'pending_setup',
            'effective_from' => now()->toDateString(),
        ]);

        Livewire::actingAs($this->landlord)->test(LandlordIndex::class)
            ->call('startEdit', $pending->id)
            ->set('edit_account_or_meter_number', 'NOT-A-NUMBER')
            ->call('saveEdit')
            ->assertHasErrors(['edit_account_or_meter_number']);
    }

    public function test_tenant_submitting_a_non_numeric_account_number_is_rejected(): void
    {
        Livewire::actingAs($this->tenantUser)->test(TenantIndex::class)
            ->call('openAccountNumberForm')
            ->set('account_number_input', 'ABC123XYZ')
            ->call('submitAccountNumber')
            ->assertHasErrors(['account_number_input']);
    }
}
