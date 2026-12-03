<?php

namespace Tests\Feature;

use App\Models\SubscriptionCreditEntry;
use App\Models\User;
use App\Services\CreditLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Correction 6 (subscription rewrite, Revision 2 §7): an append-only,
 * string-decimal, mandatory-idempotency-key credit ledger. Balance is
 * always derived, never stored.
 */
class CreditLedgerServiceTest extends TestCase
{
    use RefreshDatabase;

    private function landlord(): User
    {
        $landlord = User::create(['name' => 'Ledger Landlord', 'email' => 'ledger-landlord@test.test', 'password' => bcrypt('password'), 'email_verified_at' => now()]);
        $landlord->assignRole('landlord');

        return $landlord;
    }

    public function test_balance_is_zero_with_no_entries(): void
    {
        $this->seed();
        $landlord = $this->landlord();

        $this->assertEquals('0.00', app(CreditLedgerService::class)->balance($landlord->id));
    }

    public function test_credit_then_debit_nets_the_correct_balance(): void
    {
        $this->seed();
        $landlord = $this->landlord();
        $ledger = app(CreditLedgerService::class);

        $ledger->credit($landlord->id, '500.00', 'upgrade_proration', 'credit-1');
        $this->assertEquals('500.00', $ledger->balance($landlord->id));

        $ledger->debit($landlord->id, '200.00', 'upgrade', 'debit-1');
        $this->assertEquals('300.00', $ledger->balance($landlord->id));
    }

    public function test_a_retried_credit_with_the_same_idempotency_key_is_a_no_op(): void
    {
        $this->seed();
        $landlord = $this->landlord();
        $ledger = app(CreditLedgerService::class);

        $ledger->credit($landlord->id, '500.00', 'upgrade_proration', 'same-key');
        $ledger->credit($landlord->id, '500.00', 'upgrade_proration', 'same-key');

        $this->assertEquals('500.00', $ledger->balance($landlord->id));
        $this->assertEquals(1, SubscriptionCreditEntry::where('idempotency_key', 'same-key')->count());
    }

    public function test_a_retried_debit_with_the_same_idempotency_key_is_a_no_op(): void
    {
        $this->seed();
        $landlord = $this->landlord();
        $ledger = app(CreditLedgerService::class);

        $ledger->credit($landlord->id, '500.00', 'upgrade_proration', 'seed-credit');
        $ledger->debit($landlord->id, '200.00', 'upgrade', 'same-debit-key');
        $ledger->debit($landlord->id, '200.00', 'upgrade', 'same-debit-key');

        $this->assertEquals('300.00', $ledger->balance($landlord->id));
        $this->assertEquals(1, SubscriptionCreditEntry::where('idempotency_key', 'same-debit-key')->count());
    }

    public function test_a_debit_exceeding_the_balance_is_refused(): void
    {
        $this->seed();
        $landlord = $this->landlord();
        $ledger = app(CreditLedgerService::class);

        $ledger->credit($landlord->id, '100.00', 'upgrade_proration', 'small-credit');

        $this->expectException(RuntimeException::class);
        $ledger->debit($landlord->id, '200.00', 'upgrade', 'too-much-debit');
    }

    public function test_balances_are_isolated_per_landlord(): void
    {
        $this->seed();
        $landlordA = $this->landlord();
        $landlordB = User::create(['name' => 'Other Landlord', 'email' => 'other-ledger-landlord@test.test', 'password' => bcrypt('password'), 'email_verified_at' => now()]);
        $landlordB->assignRole('landlord');

        $ledger = app(CreditLedgerService::class);
        $ledger->credit($landlordA->id, '500.00', 'upgrade_proration', 'a-credit');

        $this->assertEquals('500.00', $ledger->balance($landlordA->id));
        $this->assertEquals('0.00', $ledger->balance($landlordB->id));
    }
}
