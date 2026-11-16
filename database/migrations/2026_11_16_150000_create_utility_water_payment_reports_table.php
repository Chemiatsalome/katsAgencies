<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A tenant's self-reported water payment against one
     * UtilityTenantAllocation — the water equivalent of
     * utility_balance_submissions, and deliberately a separate table from
     * utility_allocation_settlements rather than a status column on it:
     * acknowledging a report here must never, by construction, change what
     * UtilityTenantAllocation::outstandingBalance() sums. Only the existing,
     * unchanged landlord-only recordSettlement() flow (utility_allocation_
     * settlements) can ever reduce an outstanding balance — see the Phase 8
     * report for why that boundary needs to be structural, not just
     * disciplined query filtering.
     */
    public function up(): void
    {
        Schema::create('utility_water_payment_reports', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('utility_tenant_allocation_id');
            $table->foreign('utility_tenant_allocation_id', 'u_water_payrpt_allocation_id_foreign')
                ->references('id')->on('utility_tenant_allocations')->cascadeOnDelete();

            // Denormalized, same reasoning as utility_tenant_allocations'
            // own tenancy_id — the one thing that must never silently
            // transfer to a new tenant.
            $table->foreignId('tenancy_id')->constrained('tenancies')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();

            $table->decimal('reported_amount', 12, 2);
            $table->date('payment_date');
            $table->string('reference_text')->nullable();

            $table->enum('status', ['tenant_reported', 'landlord_acknowledged', 'disputed'])->default('tenant_reported');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();

            $table->timestamps();

            $table->index(['utility_tenant_allocation_id', 'tenancy_id'], 'u_water_payrpt_alloc_tenancy_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('utility_water_payment_reports');
    }
};
