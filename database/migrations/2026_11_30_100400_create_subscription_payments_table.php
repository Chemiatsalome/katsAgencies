<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Subscription payment ledger — entirely separate from Payment/
     * MpesaTransaction/Disbursement (rent collection) by design (Phase 2,
     * item 5): a landlord paying Kats a subscription fee is never mixed
     * into tenant rent, landlord balances, or disbursement records.
     *
     * reference is this platform's own unique-per-request identifier
     * (shown to the landlord as what to quote), generated before any
     * payment happens — see SubscriptionPaymentService::createPaymentRequest().
     * mpesa_receipt is what the landlord submits afterward (the actual
     * M-Pesa transaction code) and is NEVER sufficient on its own to
     * activate anything — status only ever becomes 'verified' through an
     * admin's explicit action (verified_by/verified_at), matching the
     * spec's "a submitted transaction reference must never automatically
     * activate a subscription without verification."
     *
     * mpesa_receipt is unique (nullable, so many never-submitted requests
     * can coexist) — the direct database-level guard against the same
     * M-Pesa code being used to claim two different subscription payments.
     */
    public function up(): void
    {
        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('subscription_plan_id')->constrained('subscription_plans')->cascadeOnDelete();
            $table->string('reference', 40)->unique();
            $table->string('mpesa_receipt', 40)->nullable()->unique();
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('KES');
            $table->string('status', 20)->default('pending_submission'); // pending_submission | submitted | verified | rejected
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
    }
};
