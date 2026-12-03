<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Generalized, independently-configurable arrangement record — sits
     * ALONGSIDE (not instead of) landlord_subscriptions.is_exempt/
     * exemption_*, which remains the primary payment-exemption switch.
     * Three types:
     *   - exemption_basis: which PlanTier's capacity/features apply while
     *     is_exempt=true (payload: {"plan_tier_id": N}).
     *   - capacity: additive allowance on top of whatever base entitlement
     *     resolves, independent of any payment exemption (payload e.g.
     *     {"properties": 2}).
     *   - feature: one additional unlocked feature key, same independence
     *     (payload: {"key": "reports.advanced"}).
     * Supports fixed-duration (both dates set), indefinite (ends_at null),
     * and future-scheduled (starts_at in the future) arrangements.
     * Revocation is soft (revoked_at set) — never deleted.
     */
    public function up(): void
    {
        Schema::create('subscription_entitlement_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 20); // exemption_basis | capacity | feature
            $table->json('payload');
            $table->date('starts_at')->nullable();
            $table->date('ends_at')->nullable();
            $table->string('reason')->nullable();
            $table->string('reason_category', 30)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();

            $table->index(['user_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_entitlement_overrides');
    }
};
