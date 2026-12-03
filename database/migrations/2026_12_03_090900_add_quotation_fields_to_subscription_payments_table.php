<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The authoritative purchase quotation, captured once by
     * createPaymentRequest() and never modified afterward — verify()/
     * confirmStkPayment()/activateSubscriptionFor() read these columns
     * instead of re-deriving terms from the (possibly since-edited) live
     * plan. activated_at is deliberately separate from verified_at: a
     * genuinely confirmed payment (verified_at set, status=verified) whose
     * quotation has since expired or whose quoted capacity is no longer
     * met must still be preserved and reconciled (never rejected/
     * discarded) — activation_hold_reason explains why activated_at is
     * still null, pending admin review, rather than the payment itself
     * being treated as invalid.
     */
    public function up(): void
    {
        Schema::table('subscription_payments', function (Blueprint $table) {
            $table->foreignId('quoted_plan_tier_id')->nullable()->after('subscription_plan_id')
                ->constrained('plan_tiers')->nullOnDelete();
            $table->foreignId('quoted_plan_tier_revision_id')->nullable()->after('quoted_plan_tier_id')
                ->constrained('plan_tier_revisions')->nullOnDelete();
            $table->string('quoted_plan_name', 150)->nullable()->after('quoted_plan_tier_revision_id');
            $table->decimal('quoted_price', 10, 2)->nullable()->after('quoted_plan_name');
            $table->decimal('quoted_discount_percent', 5, 2)->nullable()->after('quoted_price');
            $table->json('quoted_tier_limits')->nullable()->after('quoted_discount_percent');
            $table->json('quoted_features')->nullable()->after('quoted_tier_limits');
            $table->date('quoted_period_start')->nullable()->after('quoted_features');
            $table->date('quoted_period_end')->nullable()->after('quoted_period_start');
            $table->decimal('credit_applied', 10, 2)->default(0)->after('quoted_period_end');
            $table->decimal('final_amount_payable', 10, 2)->nullable()->after('credit_applied');
            $table->timestamp('quotation_expires_at')->nullable()->after('final_amount_payable');
            $table->string('activation_hold_reason')->nullable()->after('quotation_expires_at');
            $table->timestamp('activated_at')->nullable()->after('activation_hold_reason');
        });
    }

    public function down(): void
    {
        Schema::table('subscription_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('quoted_plan_tier_revision_id');
            $table->dropConstrainedForeignId('quoted_plan_tier_id');
            $table->dropColumn([
                'quoted_plan_name', 'quoted_price', 'quoted_discount_percent', 'quoted_tier_limits',
                'quoted_features', 'quoted_period_start', 'quoted_period_end', 'credit_applied',
                'final_amount_payable', 'quotation_expires_at', 'activation_hold_reason', 'activated_at',
            ]);
        });
    }
};
