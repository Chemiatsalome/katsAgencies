<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Repurposes subscription_plans as "one sellable (tier x billing
     * period) SKU" rather than replacing it — avoids re-pointing the
     * landlord_subscriptions/subscription_payments/mpesa_transactions FK
     * chain. plan_tier_id stays nullable FOREVER, by design: the two
     * pre-existing Basic/Standard rows predate tiers entirely and must
     * keep existing with no tier assigned (see
     * subscriptions:migrate-legacy-plans), not be forced into one. Every
     * row created going forward is required to have a tier at the
     * application layer only (SubscriptionService::createPlan()
     * validation) — the DB column is deliberately never made NOT NULL.
     * restrictOnDelete (not cascade): a tier with any plan SKUs attached
     * can never be deleted at the DB level, only deactivated.
     */
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->foreignId('plan_tier_id')->nullable()->after('id')
                ->constrained('plan_tiers')->restrictOnDelete();
            $table->decimal('discount_percent', 5, 2)->default(0)->after('price');
        });

        // NULL is distinct per row in a MySQL unique index, so the two
        // permanently-null-tier legacy rows never collide with each other
        // or with real (tier, period) SKUs under this constraint.
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->unique(['plan_tier_id', 'billing_period']);
        });
    }

    public function down(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->dropUnique(['plan_tier_id', 'billing_period']);
            $table->dropConstrainedForeignId('plan_tier_id');
            $table->dropColumn('discount_percent');
        });
    }
};
