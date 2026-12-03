<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Consolidated, append-only audit trail covering every arrangement
     * type: the existing payment-exemption grant/modify/revoke flow AND
     * every subscription_entitlement_overrides create/revoke (via
     * override_id). Mirrors LandlordPaymentInstructionAudit's
     * subject/actor/action/snapshot convention. No UPDATED_AT, no update()
     * calls in application code.
     */
    public function up(): void
    {
        Schema::create('subscription_exemption_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('action', 20); // granted | modified | revoked | expired
            $table->foreignId('override_id')->nullable()->constrained('subscription_entitlement_overrides')->nullOnDelete();
            $table->foreignId('plan_tier_id')->nullable()->constrained('plan_tiers')->nullOnDelete();
            $table->date('starts_at')->nullable();
            $table->date('ends_at')->nullable();
            $table->string('reason')->nullable();
            $table->string('reason_category', 30)->nullable();
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('performed_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'performed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_exemption_history');
    }
};
