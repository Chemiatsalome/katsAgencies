<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Immutable purchased-coverage history — the actual entitlement
     * enforcement source for any active/grace paid subscription (never the
     * live PlanTier; see FeatureEntitlementService::entitlementSnapshotFor()).
     * Append-only (no UPDATED_AT, no update() calls in application code
     * except setting superseded_at when an upgrade supersedes a future,
     * not-yet-started, already-paid period). Multiple rows per
     * landlord_subscription_id are expected and required — e.g. a current
     * period plus an already-paid future renewal.
     */
    public function up(): void
    {
        Schema::create('subscription_coverage_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('landlord_subscription_id')->constrained('landlord_subscriptions')->cascadeOnDelete();
            $table->foreignId('subscription_payment_id')->nullable()->constrained('subscription_payments')->nullOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained('subscription_plans')->nullOnDelete();
            $table->foreignId('plan_tier_id')->nullable()->constrained('plan_tiers')->nullOnDelete();
            $table->foreignId('plan_tier_revision_id')->nullable()->constrained('plan_tier_revisions')->nullOnDelete();
            $table->string('source', 20); // purchase | renewal | advance | upgrade | downgrade | billing_period_change | exemption | extension
            $table->date('period_start');
            $table->date('period_end')->nullable();
            $table->decimal('amount_paid', 10, 2)->nullable();
            $table->string('currency', 3)->default('KES');
            $table->string('plan_name_snapshot', 150)->nullable();
            $table->decimal('price_snapshot', 10, 2)->nullable();
            $table->json('tier_limits_snapshot')->nullable(); // {properties_limit,units_limit,team_seats_limit,tenancies_limit,features}
            $table->timestamp('superseded_at')->nullable(); // set when an upgrade converts this future, already-paid period into credit
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'period_start']);
            $table->index('landlord_subscription_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_coverage_periods');
    }
};
