<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only subscription-credit ledger, modeled architecturally on
     * SmsWalletEntry — balance is NEVER a stored column, always
     * sum(credit) - sum(debit) for the landlord (see CreditLedgerService).
     * Deliberately never mixed with sms_wallet_entries.
     *
     * idempotency_key is mandatory and non-null (unlike SmsWalletEntry's
     * nullable-FK unique-index trick) because credit-only upgrades have no
     * payment row to key off at all — every ledger write must supply a
     * caller-generated deterministic key
     * (e.g. "upgrade_proration:{payment_id}",
     * "downgrade_adjustment:{coverage_period_id}", "manual_adjustment:{uuid}")
     * so a retried call is a safe no-op via the unique constraint rather
     * than an app-level pre-check that would race.
     */
    public function up(): void
    {
        Schema::create('subscription_credit_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete(); // landlord
            $table->string('type', 10); // credit | debit
            $table->decimal('amount', 10, 2);
            $table->string('source', 30); // upgrade_proration | applied_to_payment | manual_adjustment | downgrade_adjustment
            $table->string('idempotency_key')->unique();
            $table->foreignId('subscription_payment_id')->nullable()->constrained('subscription_payments')->nullOnDelete();
            // Shortened from subscription_coverage_period_id — the natural FK
            // constraint name for that column exceeds MySQL's 64-char
            // identifier limit on this table's long name.
            $table->foreignId('coverage_period_id')->nullable()->constrained('subscription_coverage_periods')->nullOnDelete();
            $table->string('description')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_credit_entries');
    }
};
