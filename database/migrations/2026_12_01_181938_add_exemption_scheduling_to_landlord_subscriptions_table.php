<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Subscription dashboard task: is_exempt used to be a bare boolean with
     * no dates at all — an exemption granted during NOTICE_PERIOD for a
     * future enforcement date had no way to represent "scheduled, not yet
     * effective" and would have been silently, immediately consumed the
     * moment ENFORCED began, regardless of what the admin actually
     * intended to cover. Both columns nullable and additive: every existing
     * is_exempt=true row with no dates keeps behaving exactly as it always
     * has (open-ended, effective immediately) — see
     * LandlordSubscription::hasCurrentEntitlement()'s own updated docblock.
     */
    public function up(): void
    {
        Schema::table('landlord_subscriptions', function (Blueprint $table) {
            $table->date('exemption_starts_at')->nullable()->after('is_exempt');
            $table->date('exemption_ends_at')->nullable()->after('exemption_starts_at');
            $table->string('exemption_reason_category', 30)->nullable()->after('exemption_reason');
        });
    }

    public function down(): void
    {
        Schema::table('landlord_subscriptions', function (Blueprint $table) {
            $table->dropColumn(['exemption_starts_at', 'exemption_ends_at', 'exemption_reason_category']);
        });
    }
};
