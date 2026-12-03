<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Billing-duration/price variants an admin configures (never
     * hardcoded — see SubscriptionService::plans()). Every active plan
     * grants the same full entitlement once paid for; this phase does not
     * model per-plan differential feature access (restrictions are a single
     * global list, configured separately — see
     * FeatureEntitlementService) since the spec asks for "configure
     * plans and pricing" and "configure feature restrictions" as separate
     * capabilities, not a per-plan feature matrix.
     */
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('billing_period', 20); // monthly | quarterly | annual
            $table->decimal('price', 10, 2);
            $table->string('currency', 3)->default('KES');
            $table->boolean('is_active')->default(true);
            $table->text('description')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_plans');
    }
};
