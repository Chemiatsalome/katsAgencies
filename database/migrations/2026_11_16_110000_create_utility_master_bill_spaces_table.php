<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Utilities Phase 2, §7 — a minimal additive schema refinement identified
 * while reviewing Phase 1 before building any allocation functionality
 * (none is built in this phase; this is schema-readiness only).
 *
 * Gap: utility_account_spaces only ever holds *current* shared-account
 * membership. A UtilityMasterBill's own utility_tenant_allocations rows
 * already record WHO was actually charged and WHY (calculation_basis), but
 * nothing records the full set of spaces the account was considered to
 * cover at billing time — which can differ from who got an allocation (a
 * vacant space is covered by the meter but gets no allocation row at all)
 * and can drift from today's utility_account_spaces membership once spaces
 * are later added to or removed from the account. Without this, "why did
 * only 3 of 4 physically-connected shops get charged" becomes
 * unreconstructable once membership changes.
 *
 * This table is the fix: a point-in-time snapshot, written once when a
 * bill is recorded (a later phase's job — nothing in this phase writes to
 * it), of exactly which houses the account covered for that specific bill.
 * Deliberately not a new generic versioning framework — just one small
 * table with the same shape as utility_account_spaces, scoped to a single
 * bill instead of being an account's ongoing, mutable membership.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('utility_master_bill_spaces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('utility_master_bill_id')->constrained('utility_master_bills')->cascadeOnDelete();
            // restrictOnDelete, not cascade/null — same reasoning as
            // utility_tenant_allocations.tenancy_id: this is a fixed
            // historical fact about one bill, never silently lost.
            $table->foreignId('house_id')->constrained('houses')->restrictOnDelete();
            $table->timestamps();

            // Explicit short name — see utility_account_spaces's own
            // migration for why (MySQL's 64-char identifier limit).
            $table->unique(['utility_master_bill_id', 'house_id'], 'u_bill_spaces_bill_house_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('utility_master_bill_spaces');
    }
};
