<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Nullable, never backfilled for existing rows — there is no reliable
     * way to know retroactively which environment an already-created
     * transaction was made under, and a null value is itself informative
     * (predates this column, from before sandbox/production tracking
     * existed). Every new transaction from here on always gets one — see
     * PaymentGatewayService::currentEnvironment().
     */
    public function up(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table) {
            $table->string('environment')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table) {
            $table->dropColumn('environment');
        });
    }
};
