<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Genuinely immutable published snapshot of a PlanTier's commercial
     * terms. A new row is appended every time an admin publishes a change
     * to a tier's limits, features, or prices — never updated after
     * creation (no UPDATED_AT, application code never calls update() on
     * this model). Purchases/quotations reference the specific revision
     * they were quoted/activated against (subscription_payments.
     * quoted_plan_tier_revision_id, subscription_coverage_periods.
     * plan_tier_revision_id), so a later edit to the live PlanTier can
     * never retroactively change what an in-flight or historical purchase
     * actually got.
     */
    public function up(): void
    {
        Schema::create('plan_tier_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_tier_id')->constrained('plan_tiers')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('name_snapshot', 100);
            $table->unsignedInteger('properties_limit')->nullable();
            $table->unsignedInteger('units_limit')->nullable();
            $table->unsignedInteger('team_seats_limit')->nullable();
            $table->unsignedInteger('tenancies_limit')->nullable();
            $table->json('features_snapshot')->nullable();
            $table->json('prices_snapshot')->nullable(); // {billing_period: {price, discount_percent}}
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at');
            $table->timestamp('created_at')->nullable();

            $table->unique(['plan_tier_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_tier_revisions');
    }
};
