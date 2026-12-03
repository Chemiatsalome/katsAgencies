<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * support.priority (Professional+, see FeatureEntitlementService) is
     * additive, not restrictive — it classifies a ticket as priority-
     * eligible at creation time so admin staff can identify and filter on
     * it, never a gate on submitting a ticket at all.
     */
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->boolean('is_priority')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->dropColumn('is_priority');
        });
    }
};
