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
        Schema::create('utility_meter_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('utility_account_id')->constrained('utility_accounts')->cascadeOnDelete();
            // Null for a shared master-meter reading — it belongs to the
            // account, not to any one tenant.
            $table->foreignId('tenancy_id')->nullable()->constrained('tenancies')->nullOnDelete();

            // Water readings can carry more precision than money (m³ to
            // three decimal places on most meters).
            $table->decimal('reading_value', 12, 3);
            $table->date('reading_date');

            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('submission_source', ['tenant_submitted', 'landlord_recorded']);
            $table->enum('verification_status', ['tenant_reported', 'landlord_verified', 'disputed'])->default('tenant_reported');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();

            $table->timestamps();

            $table->index(['utility_account_id', 'reading_date']);
            $table->index('tenancy_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('utility_meter_readings');
    }
};
