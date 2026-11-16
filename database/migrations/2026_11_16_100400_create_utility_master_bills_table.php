<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Covers all three water arrangements with one table — an
        // individually-billed account's bill just uses allocation_method
        // 'individual_direct' (one bill, one resulting allocation, no split
        // math), rather than a separate individual-bill table.
        Schema::create('utility_master_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('utility_account_id')->constrained('utility_accounts')->cascadeOnDelete();

            $table->date('billing_period_start');
            $table->date('billing_period_end');
            $table->decimal('total_amount', 12, 2);

            // Populated for a shared/consumption-based bill; left null for
            // e.g. a flat landlord-managed supplier invoice with no meter.
            $table->decimal('meter_reading_start', 12, 3)->nullable();
            $table->decimal('meter_reading_end', 12, 3)->nullable();

            $table->enum('allocation_method', [
                'individual_direct', 'equal_split', 'per_unit_fixed',
                'consumption_proportional', 'manual', 'not_allocated',
            ]);

            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Explicit short name — see utility_account_spaces's own
            // migration for why (MySQL's 64-char identifier limit).
            $table->index(['utility_account_id', 'billing_period_start'], 'umb_account_period_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('utility_master_bills');
    }
};
