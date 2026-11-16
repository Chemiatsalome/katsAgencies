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
        Schema::create('utility_tenant_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('utility_master_bill_id')->constrained('utility_master_bills')->cascadeOnDelete();

            // Unlike submissions/readings, an allocation always belongs to
            // exactly one tenancy — that's the whole point of it (a
            // per-tenant charge). restrictOnDelete, not nullOnDelete: this
            // is the one row type where "never transfer liability to
            // another tenant" matters most, so losing the tenancy
            // reference silently is specifically guarded against here (see
            // the same restrictOnDelete treatment already used for
            // disbursements.landlord_id).
            $table->foreignId('tenancy_id')->constrained('tenancies')->restrictOnDelete();
            // Denormalized for direct per-house queries without joining
            // through the bill; safe to lose (nullOnDelete) since
            // tenancy_id above is the authoritative attribution.
            $table->foreignId('house_id')->nullable()->constrained('houses')->nullOnDelete();

            $table->decimal('allocated_amount', 12, 2);
            $table->text('calculation_basis');
            $table->date('period_start');
            $table->date('period_end');

            $table->timestamps();

            $table->index(['tenancy_id', 'period_start']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('utility_tenant_allocations');
    }
};
