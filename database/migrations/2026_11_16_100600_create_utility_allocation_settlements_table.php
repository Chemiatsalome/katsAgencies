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
        // Landlord-recorded "this was paid outside Kats" record. No FK
        // anywhere near payments/rent_charges/deposits/disbursements —
        // deliberately: this table must never be reachable from a rent or
        // deposit report by construction, not just by convention. Outstanding
        // balance is always computed (allocation.allocated_amount minus the
        // sum of its settlement rows), never stored, so there is nothing
        // here that can drift out of sync with its own history.
        Schema::create('utility_allocation_settlements', function (Blueprint $table) {
            $table->id();
            // Both the FK constraint and the index below need an explicit
            // short name — the table name plus this column name together
            // exceed MySQL's 64-character identifier limit (SQLite, which
            // the test suite runs on, doesn't enforce that).
            $table->unsignedBigInteger('utility_tenant_allocation_id');
            $table->foreign('utility_tenant_allocation_id', 'u_alloc_settle_allocation_id_foreign')
                ->references('id')->on('utility_tenant_allocations')->cascadeOnDelete();

            $table->decimal('amount_paid', 12, 2);
            $table->date('payment_date');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();

            $table->timestamps();

            $table->index('utility_tenant_allocation_id', 'u_alloc_settle_allocation_id_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('utility_allocation_settlements');
    }
};
