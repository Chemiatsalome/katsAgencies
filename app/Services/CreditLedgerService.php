<?php

namespace App\Services;

use App\Models\SubscriptionCreditEntry;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A landlord's subscription-credit balance — append-only ledger, modeled on
 * SmsWalletService/SmsWalletEntry's balance-derivation and locking idiom,
 * but never mixed with it (different kind of value entirely: subscription
 * coverage, not SMS messages). Balance is never a stored column, only ever
 * derived from subscription_credit_entries. Every write requires a
 * caller-supplied, deterministic idempotency_key — see
 * SubscriptionCreditEntry's own docblock for why (a credit-only operation,
 * e.g. an upgrade's proration, has no payment row to key off).
 *
 * String-decimal throughout (App\Support\Money) — never float.
 */
class CreditLedgerService
{
    public function balance(int $landlordId): string
    {
        $entries = SubscriptionCreditEntry::where('user_id', $landlordId)->get(['type', 'amount']);

        $credits = $entries->where('type', 'credit')->reduce(fn ($carry, $e) => Money::add($carry, (string) $e->amount), '0');
        $debits = $entries->where('type', 'debit')->reduce(fn ($carry, $e) => Money::add($carry, (string) $e->amount), '0');

        return Money::round(Money::sub($credits, $debits));
    }

    /**
     * Records a credit — idempotent: a retried call with the same
     * $idempotencyKey is a safe no-op that returns the original entry,
     * never a duplicate (relies on the mandatory unique DB index plus
     * firstOrCreate()'s own built-in handling of the resulting race,
     * rather than an app-level pre-check, which would itself race). Locks
     * the landlord's own User row first — the same fixed lock order as
     * every other capacity/financial write in this codebase — so a
     * concurrent credit/debit for the same landlord can't interleave with
     * this one.
     */
    public function credit(
        int $landlordId,
        string $amount,
        string $source,
        string $idempotencyKey,
        ?int $paymentId = null,
        ?int $coveragePeriodId = null,
        ?string $description = null,
        ?int $createdBy = null,
    ): SubscriptionCreditEntry {
        if (Money::isZeroOrNegative($amount)) {
            throw new RuntimeException('A credit amount must be positive.');
        }

        return DB::transaction(function () use ($landlordId, $amount, $source, $idempotencyKey, $paymentId, $coveragePeriodId, $description, $createdBy) {
            User::where('id', $landlordId)->lockForUpdate()->first();

            return SubscriptionCreditEntry::firstOrCreate(
                ['idempotency_key' => $idempotencyKey],
                [
                    'user_id' => $landlordId,
                    'type' => 'credit',
                    'amount' => Money::round($amount),
                    'source' => $source,
                    'subscription_payment_id' => $paymentId,
                    'coverage_period_id' => $coveragePeriodId,
                    'description' => $description,
                    'created_by' => $createdBy,
                ]
            );
        });
    }

    /**
     * Records a debit — never allows the balance to go negative (unlike
     * SmsWalletService's deliberate allowance for an already-sent SMS;
     * subscription credit has no equivalent "already happened, must
     * record regardless" case — it only ever funds a purchase that hasn't
     * been committed to yet, so refusing is always safe). Idempotent via
     * the same mechanism as credit() above.
     */
    public function debit(
        int $landlordId,
        string $amount,
        string $source,
        string $idempotencyKey,
        ?int $paymentId = null,
        ?int $coveragePeriodId = null,
        ?string $description = null,
        ?int $createdBy = null,
    ): SubscriptionCreditEntry {
        if (Money::isZeroOrNegative($amount)) {
            throw new RuntimeException('A debit amount must be positive.');
        }

        return DB::transaction(function () use ($landlordId, $amount, $source, $idempotencyKey, $paymentId, $coveragePeriodId, $description, $createdBy) {
            User::where('id', $landlordId)->lockForUpdate()->first();

            $existing = SubscriptionCreditEntry::where('idempotency_key', $idempotencyKey)->first();

            if ($existing) {
                return $existing;
            }

            if (Money::compare($this->balance($landlordId), $amount) < 0) {
                throw new RuntimeException('Insufficient subscription credit balance.');
            }

            return SubscriptionCreditEntry::create([
                'user_id' => $landlordId,
                'type' => 'debit',
                'amount' => Money::round($amount),
                'source' => $source,
                'idempotency_key' => $idempotencyKey,
                'subscription_payment_id' => $paymentId,
                'coverage_period_id' => $coveragePeriodId,
                'description' => $description,
                'created_by' => $createdBy,
            ]);
        });
    }
}
