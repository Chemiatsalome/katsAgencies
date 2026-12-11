<?php

namespace Tests\Feature;

use App\Livewire\Tenants\Import;
use App\Models\House;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class TenantImportModuleTest extends TestCase
{
    use RefreshDatabase;

    private function vacantHousesFor(User $landlord, int $count = 2)
    {
        $houses = House::vacant()
            ->with('block.property')
            ->whereHas('block.property', fn ($q) => $q->where('landlord_id', $landlord->id))
            ->take($count)
            ->get();

        $this->assertGreaterThanOrEqual($count, $houses->count(), 'Seed data should include enough vacant units for this landlord.');

        return $houses;
    }

    public function test_csv_import_buckets_rows_correctly_and_commits_only_valid_ones(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        [$houseA, $houseB] = $this->vacantHousesFor($landlord, 2);

        $csv = "Property,Block,Unit,Name,Phone,Rent,Due Date\n";
        $csv .= "{$houseA->block->property->name},{$houseA->block->name},{$houseA->house_number},Valid Tenant One,0700111222,{$houseA->monthly_rent},5\n";
        $csv .= "{$houseB->block->property->name},{$houseB->block->name},{$houseB->house_number},Valid Tenant Two,0700111333,{$houseB->monthly_rent},1\n";
        $csv .= "Not A Real Property,Block Z,99,Ghost Tenant,0700111444,10000,1\n";
        $csv .= "{$houseA->block->property->name},NoSuchBlock,999,Missing Unit Tenant,0700111555,10000,1\n";
        $csv .= ",,,,,,\n"; // fully blank line, should be skipped
        $csv .= "{$houseA->block->property->name},{$houseA->block->name},{$houseA->house_number},No Rent Tenant,0700111666,,1\n"; // invalid: no rent

        $file = UploadedFile::fake()->createWithContent('tenants.csv', $csv);

        $component = Livewire::actingAs($landlord)
            ->test(Import::class)
            ->set('file', $file)
            ->call('preview')
            ->assertHasNoErrors();

        $rows = $component->get('rows');
        $this->assertCount(5, $rows); // blank line skipped

        $buckets = collect($rows)->pluck('bucket')->all();
        $this->assertEqualsCanonicalizing(
            ['valid', 'valid', 'unknown_property', 'missing_unit', 'invalid'],
            $buckets
        );

        $component->call('commit');

        $this->assertDatabaseHas('tenants', ['name' => 'Valid Tenant One', 'phone' => '0700111222']);
        $this->assertDatabaseHas('tenants', ['name' => 'Valid Tenant Two', 'phone' => '0700111333']);
        $this->assertDatabaseMissing('tenants', ['name' => 'Ghost Tenant']);
        $this->assertDatabaseMissing('tenants', ['name' => 'Missing Unit Tenant']);
        $this->assertDatabaseMissing('tenants', ['name' => 'No Rent Tenant']);

        $this->assertEquals('occupied', $houseA->fresh()->status);
        $this->assertEquals('occupied', $houseB->fresh()->status);
    }

    public function test_importing_the_same_row_twice_marks_the_second_as_duplicate(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        [$house] = $this->vacantHousesFor($landlord, 1);

        $csv = "Property,Block,Unit,Name,Phone,Rent,Due Date\n";
        $csv .= "{$house->block->property->name},{$house->block->name},{$house->house_number},Dup Tenant,0700999888,{$house->monthly_rent},1\n";
        $csv .= "{$house->block->property->name},{$house->block->name},{$house->house_number},Dup Tenant,0700999888,{$house->monthly_rent},1\n";

        $file = UploadedFile::fake()->createWithContent('tenants.csv', $csv);

        $component = Livewire::actingAs($landlord)
            ->test(Import::class)
            ->set('file', $file)
            ->call('preview');

        $rows = $component->get('rows');
        $this->assertEquals('valid', $rows[0]['bucket']);
        $this->assertEquals('duplicate', $rows[1]['bucket']);
    }

    public function test_landlord_can_send_a_claim_invitation_to_an_imported_tenant(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        [$house] = $this->vacantHousesFor($landlord, 1);

        $csv = "Property,Block,Unit,Name,Phone,Rent,Due Date\n";
        $csv .= "{$house->block->property->name},{$house->block->name},{$house->house_number},Import Claim Tenant,0700555444,{$house->monthly_rent},1\n";

        $file = UploadedFile::fake()->createWithContent('tenants.csv', $csv);

        Livewire::actingAs($landlord)
            ->test(Import::class)
            ->set('file', $file)
            ->call('preview')
            ->call('commit');

        $tenant = Tenant::where('phone', '0700555444')->firstOrFail();
        $this->assertNull($tenant->user_id);

        Livewire::actingAs($landlord)
            ->test(Import::class)
            ->call('sendInvitation', $tenant->id);

        $this->assertDatabaseHas('tenant_invitations', [
            'existing_tenant_id' => $tenant->id,
            'status' => 'pending',
        ]);
    }

    // --- Phase 10: row-level phone validation and format-tolerant duplicate detection ---

    public function test_a_csv_row_with_an_invalid_phone_number_is_skipped_with_a_clear_reason_while_valid_rows_still_import(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        [$houseA, $houseB] = $this->vacantHousesFor($landlord, 2);

        $csv = "Property,Block,Unit,Name,Phone,Rent,Due Date\n";
        $csv .= "{$houseA->block->property->name},{$houseA->block->name},{$houseA->house_number},Good Phone Tenant,0700222111,{$houseA->monthly_rent},5\n";
        $csv .= "{$houseB->block->property->name},{$houseB->block->name},{$houseB->house_number},Bad Phone Tenant,not-a-phone-number,{$houseB->monthly_rent},1\n";

        $file = UploadedFile::fake()->createWithContent('tenants.csv', $csv);

        $component = Livewire::actingAs($landlord)
            ->test(Import::class)
            ->set('file', $file)
            ->call('preview')
            ->assertHasNoErrors();

        $rows = $component->get('rows');
        $this->assertEquals('valid', $rows[0]['bucket']);
        $this->assertEquals('invalid', $rows[1]['bucket']);
        $this->assertStringContainsString('not a valid Kenyan phone number', $rows[1]['reason']);

        $component->call('commit');

        $this->assertDatabaseHas('tenants', ['name' => 'Good Phone Tenant', 'phone' => '0700222111']);
        $this->assertDatabaseMissing('tenants', ['name' => 'Bad Phone Tenant']);
    }

    /** The same real number, written differently across two rows for the same unit, must be caught as a duplicate — not imported as two separate attempts. */
    public function test_differently_formatted_duplicate_phone_numbers_for_the_same_unit_within_one_file_are_detected(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        [$house] = $this->vacantHousesFor($landlord, 1);

        $csv = "Property,Block,Unit,Name,Phone,Rent,Due Date\n";
        $csv .= "{$house->block->property->name},{$house->block->name},{$house->house_number},Format Dup Tenant,0712345678,{$house->monthly_rent},1\n";
        $csv .= "{$house->block->property->name},{$house->block->name},{$house->house_number},Format Dup Tenant,+254712345678,{$house->monthly_rent},1\n";

        $file = UploadedFile::fake()->createWithContent('tenants.csv', $csv);

        $component = Livewire::actingAs($landlord)
            ->test(Import::class)
            ->set('file', $file)
            ->call('preview');

        $rows = $component->get('rows');
        $this->assertEquals('valid', $rows[0]['bucket']);
        $this->assertEquals('duplicate', $rows[1]['bucket'], 'A differently-formatted repeat of the same number for the same unit must be flagged as a duplicate.');
    }

    /** An existing tenant stored in a legacy/different raw format must still be recognised as the same person when a CSV row for their unit uses a different format. */
    public function test_a_csv_row_matching_an_existing_tenant_stored_in_a_different_phone_format_is_detected_as_duplicate(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        [$house] = $this->vacantHousesFor($landlord, 1);

        $existingTenant = Tenant::create(['name' => 'Legacy Format Tenant', 'phone' => '+254722334455', 'payment_due_day' => 1]);
        \App\Models\Tenancy::create([
            'tenant_id' => $existingTenant->id, 'house_id' => $house->id,
            'move_in_date' => now()->subYear()->format('Y-m-d'),
            'monthly_rent' => $house->monthly_rent, 'deposit_required' => $house->deposit_amount, 'deposit_paid' => $house->deposit_amount,
            'status' => 'active',
        ]);
        $house->update(['status' => 'occupied']);

        $csv = "Property,Block,Unit,Name,Phone,Rent,Due Date\n";
        $csv .= "{$house->block->property->name},{$house->block->name},{$house->house_number},Legacy Format Tenant,0722334455,{$house->monthly_rent},1\n";

        $file = UploadedFile::fake()->createWithContent('tenants.csv', $csv);

        $component = Livewire::actingAs($landlord)
            ->test(Import::class)
            ->set('file', $file)
            ->call('preview');

        $rows = $component->get('rows');
        $this->assertEquals('duplicate', $rows[0]['bucket'], 'The existing tenant\'s legacy-format phone must still be recognised as the same number.');
    }

    /**
     * A row that validated as 'valid' at preview time can still fail at
     * commit time (here: its property was deactivated in between) — this
     * must reclassify the row with a clear reason, never just silently
     * shrink the created count with no explanation.
     */
    public function test_a_row_that_fails_at_commit_time_is_reported_with_a_clear_reason_not_silently_dropped(): void
    {
        $this->seed();

        $landlord = User::role('landlord')->firstOrFail();
        [$house] = $this->vacantHousesFor($landlord, 1);
        $property = $house->block->property;

        $csv = "Property,Block,Unit,Name,Phone,Rent,Due Date\n";
        $csv .= "{$property->name},{$house->block->name},{$house->house_number},Late Skip Tenant,0700222111,{$house->monthly_rent},1\n";

        $file = UploadedFile::fake()->createWithContent('tenants.csv', $csv);

        $component = Livewire::actingAs($landlord)
            ->test(Import::class)
            ->set('file', $file)
            ->call('preview');

        $this->assertEquals('valid', $component->get('rows')[0]['bucket']);

        // Deactivated after preview validated the row as fine, before commit actually runs.
        $property->update(['status' => 'inactive']);

        $component->call('commit');

        $this->assertDatabaseMissing('tenants', ['name' => 'Late Skip Tenant']);

        $rows = $component->get('rows');
        $this->assertEquals('subscription_restricted', $rows[0]['bucket']);
        $this->assertStringContainsString('deactivated', $rows[0]['reason']);

        $component->assertSee('Late Skip Tenant')->assertSee($rows[0]['reason']);
    }
}
