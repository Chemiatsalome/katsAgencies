<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Distinguishes "tenant confirmed they paid KPLC" (via the Mark as Paid
     * action) from an ordinary balance-check submission — both still just
     * tenant-reported, never independently verified, but the UI needs to
     * show "Tenant Reports Paid" only for the former. See
     * UtilityBalanceSubmission::displayStatusKey().
     */
    public function up(): void
    {
        Schema::table('utility_balance_submissions', function (Blueprint $table) {
            $table->boolean('payment_confirmed')->default(false)->after('reference_text');
        });
    }

    public function down(): void
    {
        Schema::table('utility_balance_submissions', function (Blueprint $table) {
            $table->dropColumn('payment_confirmed');
        });
    }
};
