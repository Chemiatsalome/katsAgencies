<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\House;
use App\Models\Property;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityBalanceSubmission;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class UtilityAccountLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    private Block $block;

    private House $house;

    private User $landlord;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->landlord = User::factory()->create();
        $this->landlord->syncRoles(['landlord']);

        $this->property = Property::create([
            'landlord_id' => $this->landlord->id,
            'name' => 'Lifecycle Test Property',
            'type' => 'apartment',
            'address' => '1 Test Road',
            'status' => 'active',
        ]);

        $this->block = Block::create(['property_id' => $this->property->id, 'name' => 'Block A']);

        $this->house = House::create([
            'block_id' => $this->block->id,
            'house_number' => 'A1',
            'type' => 'one_bedroom',
            'monthly_rent' => 10000,
            'deposit_amount' => 10000,
            'electricity_arrangement' => 'separate_meter',
            'water_arrangement' => 'separate_meter',
            'status' => 'vacant',
        ]);
    }

    private function makeIndividualAccount(): UtilityAccount
    {
        return UtilityAccount::create([
            'property_id' => $this->property->id,
            'block_id' => $this->block->id,
            'house_id' => $this->house->id,
            'utility_type' => 'electricity',
            'arrangement' => 'individual',
            'status' => 'pending_setup',
            'effective_from' => now()->toDateString(),
        ]);
    }

    public function test_filling_in_a_still_pending_unverified_account_number_for_the_first_time_is_allowed(): void
    {
        $account = $this->makeIndividualAccount();

        $account->update(['account_or_meter_number' => '00123456789']);

        $this->assertSame('00123456789', $account->fresh()->account_or_meter_number);
    }

    public function test_account_number_cannot_be_changed_once_verified(): void
    {
        $account = $this->makeIndividualAccount();
        $account->update([
            'account_or_meter_number' => '00123456789',
            'account_number_verified_at' => now(),
        ]);

        $this->expectException(LogicException::class);
        $account->fresh()->update(['account_or_meter_number' => '99999999999']);
    }

    public function test_account_number_cannot_be_changed_once_historical_records_exist(): void
    {
        $account = $this->makeIndividualAccount();
        $account->update(['account_or_meter_number' => '00123456789']);

        UtilityBalanceSubmission::create([
            'utility_account_id' => $account->id,
            'reported_balance' => 500,
            'checked_at' => now()->toDateString(),
        ]);

        $this->expectException(LogicException::class);
        $account->fresh()->update(['account_or_meter_number' => '99999999999']);
    }

    public function test_identity_and_scope_fields_can_never_be_changed_on_an_existing_account(): void
    {
        $account = $this->makeIndividualAccount();

        $this->expectException(LogicException::class);
        $account->update(['arrangement' => 'shared']);
    }

    public function test_supersede_preserves_the_original_account_and_links_it_to_the_replacement(): void
    {
        $original = $this->makeIndividualAccount();
        $original->update(['account_or_meter_number' => 'OLD-ACCT-1']);

        $replacement = $original->supersede(
            ['account_or_meter_number' => 'NEW-ACCT-2'],
            'KPLC account number changed',
            $this->landlord->id
        );

        $original->refresh();

        $this->assertSame('inactive', $original->status);
        $this->assertNotNull($original->effective_to);
        $this->assertSame($replacement->id, $original->superseded_by_id);
        $this->assertSame('KPLC account number changed', $original->supersession_reason);

        $this->assertSame('pending_setup', $replacement->status);
        $this->assertSame('NEW-ACCT-2', $replacement->account_or_meter_number);
        $this->assertSame($original->house_id, $replacement->house_id);
        $this->assertSame($original->utility_type, $replacement->utility_type);
    }

    public function test_historical_records_remain_associated_with_the_original_account_after_supersession(): void
    {
        $original = $this->makeIndividualAccount();
        $submission = UtilityBalanceSubmission::create([
            'utility_account_id' => $original->id,
            'reported_balance' => 750,
            'checked_at' => now()->toDateString(),
        ]);

        $replacement = $original->supersede(['account_or_meter_number' => 'NEW-ACCT'], 'meter replaced');

        $this->assertSame($original->id, $submission->fresh()->utility_account_id);
        $this->assertNotSame($replacement->id, $submission->fresh()->utility_account_id);
    }

    public function test_an_already_superseded_account_cannot_be_superseded_again(): void
    {
        $original = $this->makeIndividualAccount();
        $original->supersede(['account_or_meter_number' => 'A'], 'first change');

        $this->expectException(LogicException::class);
        $original->refresh()->supersede(['account_or_meter_number' => 'B'], 'second change');
    }

    public function test_a_shared_account_can_cover_selected_houses_without_covering_the_whole_block(): void
    {
        $houseB = House::create([
            'block_id' => $this->block->id,
            'house_number' => 'A2',
            'type' => 'one_bedroom',
            'monthly_rent' => 10000,
            'deposit_amount' => 10000,
            'electricity_arrangement' => 'shared',
            'water_arrangement' => 'shared',
            'status' => 'vacant',
        ]);
        $houseC = House::create([
            'block_id' => $this->block->id,
            'house_number' => 'A3',
            'type' => 'one_bedroom',
            'monthly_rent' => 10000,
            'deposit_amount' => 10000,
            'electricity_arrangement' => 'shared',
            'water_arrangement' => 'shared',
            'status' => 'vacant',
        ]);

        $sharedAccount = UtilityAccount::create([
            'property_id' => $this->property->id,
            'block_id' => $this->block->id,
            'utility_type' => 'water',
            'arrangement' => 'shared',
            'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);

        $sharedAccount->addSpace($houseB);

        $this->assertTrue($sharedAccount->spaces()->whereKey($houseB->id)->exists());
        $this->assertFalse($sharedAccount->spaces()->whereKey($houseC->id)->exists());
    }

    public function test_a_house_cannot_have_two_overlapping_active_memberships_on_the_same_account(): void
    {
        $sharedAccount = UtilityAccount::create([
            'property_id' => $this->property->id,
            'block_id' => $this->block->id,
            'utility_type' => 'water',
            'arrangement' => 'shared',
            'status' => 'active',
            'effective_from' => now()->toDateString(),
        ]);

        $sharedAccount->addSpace($this->house);

        $this->expectException(LogicException::class);
        $sharedAccount->addSpace($this->house);
    }

    public function test_adding_a_space_to_a_non_shared_account_is_rejected(): void
    {
        $account = $this->makeIndividualAccount();

        $this->expectException(LogicException::class);
        $account->addSpace($this->house);
    }
}
