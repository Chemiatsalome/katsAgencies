<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per attempted KPLC bill-enquiry retrieval (scheduled or
     * landlord-triggered manual refresh) against a UtilityAccount — never
     * one row per "current balance". The *latest successful* row for an
     * account is always queried fresh rather than denormalized onto
     * UtilityAccount, so a failed/unavailable attempt can never overwrite
     * or hide the last good bill — see UtilityKplcBillRetrievalService.
     */
    public function up(): void
    {
        Schema::create('utility_bill_retrievals', function (Blueprint $table) {
            $table->id();

            $table->foreignId('utility_account_id')->constrained('utility_accounts')->cascadeOnDelete();

            $table->enum('status', ['success', 'failed', 'unavailable']);
            $table->string('provider')->nullable();
            $table->enum('triggered_by', ['scheduled', 'manual'])->default('scheduled');
            $table->foreignId('triggered_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->decimal('outstanding_amount', 12, 2)->nullable();
            $table->string('bill_reference')->nullable();
            $table->date('billing_period_start')->nullable();
            $table->date('billing_period_end')->nullable();
            $table->date('due_date')->nullable();

            $table->text('failure_reason')->nullable();
            // Redacted provider payload for audit — never the raw response
            // verbatim if it could carry credentials/PII beyond the bill
            // itself; callers are responsible for redacting before storing.
            $table->json('raw_response_redacted')->nullable();

            $table->timestamps();

            $table->index(['utility_account_id', 'status']);
            // Defense-in-depth against a retried scheduled run double-
            // inserting the same bill — the service's own dedup check
            // (by bill_reference before insert) is the primary guard.
            // Nulls are not considered duplicates by either MySQL or
            // SQLite, so failed/unavailable attempts (no reference) are
            // never blocked by this index.
            $table->unique(['utility_account_id', 'bill_reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('utility_bill_retrievals');
    }
};
