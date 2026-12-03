<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only audit trail for payment-destination changes (item 9 of
     * the manual-payment-instructions task) — no existing generic audit
     * log exists in this codebase to reuse, so this is a small, single-
     * purpose table rather than a new generic system. Rows are never
     * updated or deleted by application code. snapshot never holds
     * anything secret — these are plain destination/instruction text, not
     * gateway credentials.
     */
    public function up(): void
    {
        Schema::create('landlord_payment_instruction_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('property_id')->nullable()->constrained('properties')->cascadeOnDelete();
            $table->string('method', 20);
            $table->string('action', 20); // created | updated | enabled | disabled
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('snapshot')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'property_id', 'method'], 'lpi_audits_user_property_method_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('landlord_payment_instruction_audits');
    }
};
