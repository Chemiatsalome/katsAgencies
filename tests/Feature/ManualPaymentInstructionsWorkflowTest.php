<?php

namespace Tests\Feature;

use App\Livewire\Settings\Index as SettingsIndex;
use App\Livewire\Tenant\PayRent;
use App\Models\House;
use App\Models\LandlordPaymentInstruction;
use App\Models\Property;
use App\Models\Tenancy;
use App\Models\Tenant;
use App\Services\PaymentGatewayService;
use App\Services\TenancyProvisioningService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Manual payment instructions correction — the exact dropdown-driven
 * workflow the user specified, end to end, using the SAME real persisted
 * landlord/property/tenancy throughout (never a fresh fixture per
 * assertion, which is exactly what let the original tenant-visibility
 * defect go unnoticed: a correct service with a wrong/stale UI on top of
 * it is not "done").
 */
class ManualPaymentInstructionsWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function tenancyFor(User $landlord, ?Property $property = null): Tenancy
    {
        $property ??= $landlord->properties()->firstOrFail();
        $house = House::whereHas('block', fn ($q) => $q->where('property_id', $property->id))->vacant()->first()
            ?? House::whereHas('block', fn ($q) => $q->where('property_id', $property->id))->firstOrFail();

        $tenant = Tenant::create([
            'name' => 'Workflow Tenant '.uniqid(),
            'phone' => '0700'.random_int(100000, 999999),
            'payment_due_day' => 1,
        ]);

        $tenancy = app(TenancyProvisioningService::class)->createTenancyForExistingTenant($tenant, [
            'house_id' => $house->id,
            'move_in_date' => now()->subMonth()->format('Y-m-d'),
            'monthly_rent' => 20000,
            'deposit_required' => $house->deposit_amount,
            'rent_due_day' => 1,
        ]);

        app(TenancyProvisioningService::class)->createPortalAccount($tenant, $tenant->name, 'tenant-'.uniqid().'@example.test', 'password');

        return $tenancy;
    }

    private function tenantUser(Tenancy $tenancy): User
    {
        return $tenancy->tenant->user;
    }

    public function test_the_full_dropdown_driven_workflow_end_to_end_with_real_rendered_html(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');
        $tenancy = $this->tenancyFor($landlord);
        $tenantUser = $this->tenantUser($tenancy);

        // --- Step 1: open Settings on Manual, nothing configured yet ---
        $settings = Livewire::actingAs($landlord)->test(SettingsIndex::class)
            ->set('tab', 'payout')
            ->set('collection_method', 'manual');

        $html = $settings->html();
        fwrite(STDERR, "\n=== LANDLORD SETTINGS: no methods configured ===\n");
        fwrite(STDERR, (str_contains($html, 'No payment methods added yet') ? "Contains empty-state reminder: YES\n" : "Contains empty-state reminder: NO\n"));
        $this->assertStringContainsString('No payment methods added yet', $html);
        $this->assertStringNotContainsString('paybill_number', $html); // no method fields rendered when nothing is added
        $this->assertStringContainsString('Add a Payment Method', $html);

        // --- Step 2: add Paybill via the dropdown — only its fields show ---
        $settings->set('piAddMethod', 'mpesa_paybill');
        $html = $settings->html();
        $this->assertStringContainsString('Paybill Number', $html);
        $this->assertStringNotContainsString('Till Number', $html); // other methods' fields never dumped alongside
        $this->assertStringNotContainsString('Bank Name', $html);

        $settings->set('pi.mpesa_paybill.details.paybill_number', '123345')
            ->set('pi.mpesa_paybill.details.recipient_name', 'MONTHE KATS')
            ->set('pi.mpesa_paybill.details.account_instructions', '1234')
            ->set('pi.mpesa_paybill.additional_instructions', 'PAY HERE');

        // --- Step 3: Add Another Payment Method (Cash) ---
        $settings->set('piAddMethod', 'cash');
        $settings->set('pi.cash.details.payment_location', 'Head Office')
            ->set('pi.cash.details.authorized_recipient', 'Caretaker');

        $html = $settings->html();
        $this->assertStringContainsString('M-Pesa Paybill', $html);
        $this->assertStringContainsString('Cash Payment', $html);
        fwrite(STDERR, "=== LANDLORD SETTINGS: 2 methods added, preview panel ===\n");
        $this->assertStringContainsString('Preview — what tenants will see', $html);
        $this->assertStringContainsString('123345', $html);

        // --- Step 4: ONE click — "Update Collection Method" saves collection method + both instructions together ---
        $settings->call('saveCollectionMethod')->assertHasNoErrors();

        $this->assertEquals('manual', app(PaymentGatewayService::class)->collectionMethod($landlord->id));
        $this->assertDatabaseHas('landlord_payment_instructions', [
            'user_id' => $landlord->id, 'property_id' => null, 'method' => 'mpesa_paybill', 'enabled' => true,
        ]);
        $this->assertDatabaseHas('landlord_payment_instructions', [
            'user_id' => $landlord->id, 'property_id' => null, 'method' => 'cash', 'enabled' => true,
        ]);

        // --- Step 5: refresh preserves the saved configuration (order of
        // the two methods on reload isn't guaranteed by the DB without an
        // explicit sort, and the spec doesn't require one — only that
        // nothing is lost) ---
        $reloaded = Livewire::actingAs($landlord)->test(SettingsIndex::class)->set('tab', 'payout');
        $reloadedMethods = $reloaded->get('piMethods');
        sort($reloadedMethods);
        $this->assertEquals(['cash', 'mpesa_paybill'], $reloadedMethods);

        // --- Step 6: the SAME real tenant immediately sees it, rendered on the actual Pay Rent page ---
        $tenantPage = Livewire::actingAs($tenantUser)->test(PayRent::class);
        $tenantHtml = $tenantPage->html();

        fwrite(STDERR, "=== TENANT PAY RENT PAGE: rendered HTML excerpt ===\n");
        $start = strpos($tenantHtml, 'How to pay your rent');
        fwrite(STDERR, $start !== false ? substr($tenantHtml, $start, 900)."\n" : "'How to pay your rent' NOT FOUND — still showing fallback/old message\n");

        $tenantPage->assertSee('How to pay your rent')
            ->assertSee('123345')
            ->assertSee('MONTHE KATS')
            ->assertSee('PAY HERE')
            ->assertSee('Head Office')
            ->assertDontSee('Your landlord has not yet provided payment instructions')
            // Disabled online-payment controls still render, completely untouched.
            ->assertSee('M-Pesa Phone Number')
            ->assertSee('Pay Now');

        // Livewire::actingAs() sets the application's global authenticated
        // user for the rest of the test, not just for that one component
        // instance — re-establish the landlord before resuming landlord
        // actions on $settings, or its next saveCollectionMethod() call
        // would run as the tenant.
        $this->actingAs($landlord);

        // --- Step 7: edit one method, remove the other, re-save — tenant sees the update ---
        $settings->set('piEditing', 'mpesa_paybill')
            ->set('pi.mpesa_paybill.details.paybill_number', '999999')
            ->call('removePaymentMethod', 'cash')
            ->call('saveCollectionMethod')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('landlord_payment_instructions', [
            'user_id' => $landlord->id, 'property_id' => null, 'method' => 'mpesa_paybill', 'enabled' => true,
        ]);
        $this->assertDatabaseHas('landlord_payment_instructions', [
            'user_id' => $landlord->id, 'property_id' => null, 'method' => 'cash', 'enabled' => false,
        ]);

        $updatedTenantHtml = Livewire::actingAs($tenantUser)->test(PayRent::class)->html();
        $this->assertStringContainsString('999999', $updatedTenantHtml);
        $this->assertStringNotContainsString('Head Office', $updatedTenantHtml, 'A removed method must actually disappear from the tenant-facing page, not just look removed in the admin form.');
    }

    /**
     * Explicit multi-method verification: "Add Another Payment Method"
     * must let a landlord configure 2+ methods simultaneously (not one
     * overwriting the previous), and the tenant must see ALL of them
     * together, each correctly labeled with its own details — never just
     * the first or last one saved. Same real persisted landlord/property/
     * tenant as the rest of this file.
     */
    public function test_two_or_more_configured_methods_all_appear_together_on_the_tenant_page(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');
        $tenancy = $this->tenancyFor($landlord);
        $tenantUser = $this->tenantUser($tenancy);

        $settings = Livewire::actingAs($landlord)->test(SettingsIndex::class)
            ->set('tab', 'payout')
            ->set('collection_method', 'manual');

        // Add Paybill first.
        $settings->set('piAddMethod', 'mpesa_paybill')
            ->set('pi.mpesa_paybill.details.paybill_number', '700111')
            ->set('pi.mpesa_paybill.details.recipient_name', 'Jane Landlord')
            ->set('pi.mpesa_paybill.details.account_instructions', 'Unit B4');

        // Confirm adding a SECOND method does not overwrite/replace the first.
        $midHtml = $settings->html();
        $this->assertStringContainsString('700111', $midHtml, 'Paybill must still be present after being added, before adding a second method.');

        $settings->set('piAddMethod', 'bank_transfer')
            ->set('pi.bank_transfer.details.bank_name', 'Equity Bank')
            ->set('pi.bank_transfer.details.account_holder_name', 'Jane Landlord')
            ->set('pi.bank_transfer.details.account_number', '0099887766')
            ->set('pi.bank_transfer.details.reference_instructions', 'Use tenant name as reference');

        $bothAddedHtml = $settings->html();
        $this->assertStringContainsString('700111', $bothAddedHtml, 'Paybill must NOT be lost/overwritten once a second method is added.');
        $this->assertStringContainsString('Equity Bank', $bothAddedHtml);
        $this->assertSame(2, $settings->get('piMethods') ? count($settings->get('piMethods')) : 0);

        $settings->call('saveCollectionMethod')->assertHasNoErrors();

        $this->assertDatabaseHas('landlord_payment_instructions', ['user_id' => $landlord->id, 'property_id' => null, 'method' => 'mpesa_paybill', 'enabled' => true]);
        $this->assertDatabaseHas('landlord_payment_instructions', ['user_id' => $landlord->id, 'property_id' => null, 'method' => 'bank_transfer', 'enabled' => true]);

        // --- The real check: the tenant's actual Pay Rent page shows BOTH, correctly labeled, each with its own details ---
        $tenantPage = Livewire::actingAs($tenantUser)->test(PayRent::class);
        $tenantHtml = $tenantPage->html();

        fwrite(STDERR, "\n=== TENANT PAY RENT PAGE: multi-method rendering ===\n");
        $start = strpos($tenantHtml, 'How to pay your rent');
        fwrite(STDERR, $start !== false ? substr($tenantHtml, $start, 1400)."\n" : "NOT FOUND\n");

        $tenantPage->assertSee('M-Pesa Paybill')
            ->assertSee('700111')
            ->assertSee('Unit B4')
            ->assertSee('Bank Transfer')
            ->assertSee('Equity Bank')
            ->assertSee('0099887766')
            ->assertSee('Use tenant name as reference')
            // Both methods' own labels/details appear — neither replaced the other.
            ->assertDontSee('Your landlord has not yet provided payment instructions');

        // Count: exactly 2 method cards rendered, not 1 (catches a "last
        // save wins" regression that would still technically "contain" one
        // method's text but silently drop the other from a second render pass).
        $methodCardCount = substr_count($tenantHtml, 'rounded-md border border-brand-border p-3 text-sm');
        $this->assertEquals(2, $methodCardCount, 'Both configured methods must render as their own distinct card on the tenant page.');
    }

    public function test_validation_only_applies_to_methods_actually_added_never_all_five(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');

        // Selecting the collection method alone, with zero methods added,
        // must save cleanly — manual tracking must remain selectable with
        // no instructions configured at all.
        Livewire::actingAs($landlord)->test(SettingsIndex::class)
            ->set('tab', 'payout')
            ->set('collection_method', 'manual')
            ->call('saveCollectionMethod')
            ->assertHasNoErrors();

        // Adding Paybill but leaving its fields blank must error ONLY on
        // paybill — never pull in validation for till/bank/send-money/cash,
        // which were never added to the form at all.
        Livewire::actingAs($landlord)->test(SettingsIndex::class)
            ->set('tab', 'payout')
            ->set('collection_method', 'manual')
            ->set('piAddMethod', 'mpesa_paybill')
            ->call('saveCollectionMethod')
            ->assertHasErrors(['pi.mpesa_paybill'])
            ->assertHasNoErrors(['pi.mpesa_till', 'pi.bank_transfer', 'pi.mpesa_send_money', 'pi.cash']);
    }

    public function test_a_property_override_is_simple_and_secondary_and_shows_only_to_its_own_property(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');
        $properties = $landlord->properties()->take(2)->get();
        $this->assertGreaterThanOrEqual(2, $properties->count());
        [$propertyA, $propertyB] = $properties;
        $tenancyA = $this->tenancyFor($landlord, $propertyA);
        $tenancyB = $this->tenancyFor($landlord, $propertyB);

        $settings = Livewire::actingAs($landlord)->test(SettingsIndex::class)
            ->set('tab', 'payout')
            ->set('collection_method', 'manual')
            ->set('piAddMethod', 'cash')
            ->set('pi.cash.details.payment_location', 'Default Office')
            ->set('pi.cash.details.authorized_recipient', 'Default Caretaker')
            ->call('saveCollectionMethod')
            ->assertHasNoErrors();

        $settings->set('piOverridePropertyId', (string) $propertyA->id)
            ->set('piOverrideAddMethod', 'cash')
            ->set('piOverride.cash.details.payment_location', 'Property A Office')
            ->set('piOverride.cash.details.authorized_recipient', 'Caretaker A')
            ->call('savePiOverride')
            ->assertHasNoErrors();

        $tenantAHtml = Livewire::actingAs($this->tenantUser($tenancyA))->test(PayRent::class)->html();
        $tenantBHtml = Livewire::actingAs($this->tenantUser($tenancyB))->test(PayRent::class)->html();

        $this->assertStringContainsString('Property A Office', $tenantAHtml);
        $this->assertStringNotContainsString('Default Office', $tenantAHtml, 'The override must entirely replace the default for its own property.');
        $this->assertStringContainsString('Default Office', $tenantBHtml);
        $this->assertStringNotContainsString('Property A Office', $tenantBHtml, 'An unrelated property must never see another property\'s override.');
    }

    public function test_existing_saved_instructions_are_not_lost_when_the_settings_page_reloads(): void
    {
        $this->seed();
        $landlord = User::role('landlord')->firstOrFail();
        app(PaymentGatewayService::class)->confirmCollectionMethod($landlord->id, 'manual');

        Livewire::actingAs($landlord)->test(SettingsIndex::class)
            ->set('tab', 'payout')->set('collection_method', 'manual')
            ->set('piAddMethod', 'bank_transfer')
            ->set('pi.bank_transfer.details.bank_name', 'Equity')
            ->set('pi.bank_transfer.details.account_holder_name', 'Jane')
            ->set('pi.bank_transfer.details.account_number', '001122')
            ->set('pi.bank_transfer.details.reference_instructions', 'House number')
            ->call('saveCollectionMethod')
            ->assertHasNoErrors();

        $this->assertEquals(1, LandlordPaymentInstruction::where('user_id', $landlord->id)->where('enabled', true)->count());

        // A brand new component instance (simulating a real page reload)
        // must show the already-saved method, not a blank form.
        Livewire::actingAs($landlord)->test(SettingsIndex::class)
            ->set('tab', 'payout')
            ->assertSet('piMethods', ['bank_transfer'])
            ->assertSee('Equity');
    }
}
