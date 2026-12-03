<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A tier defines capacity and feature entitlements (free|starter|basic|
     * growth|professional|business|enterprise, plus landlord-private custom
     * tiers). Billing period/price live on subscription_plans, which gains
     * a plan_tier_id FK in the next migration — one tier, many (tier x
     * period) SKUs. `key` is the stable internal identifier; `name` is the
     * admin-editable display label, deliberately independent of it.
     */
    public function up(): void
    {
        Schema::create('plan_tiers', function (Blueprint $table) {
            $table->id();
            $table->string('key', 30)->unique();
            $table->string('name', 100);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedInteger('properties_limit')->nullable();
            $table->unsignedInteger('units_limit')->nullable();
            $table->unsignedInteger('team_seats_limit')->nullable();
            $table->unsignedInteger('tenancies_limit')->nullable();
            $table->json('features')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_custom')->default(false);
            $table->foreignId('restricted_to_landlord_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('description')->nullable();
            $table->timestamps();

            $table->index('is_active');
            $table->index('restricted_to_landlord_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_tiers');
    }
};
