<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marks a payment created by SubscriptionPaymentService::upgradeNow()
     * when existing credit alone doesn't fully cover the new plan's cost.
     * activateSubscriptionFor() reads this to decide whether superseding
     * the landlord's current/future coverage into credit happens as part
     * of THIS activation (deferred until the payment is actually
     * confirmed, per Correction 6/Safeguard 7 — never speculatively
     * beforehand, so a failed/cancelled upgrade payment leaves the
     * original coverage completely untouched) rather than at request
     * time.
     */
    public function up(): void
    {
        Schema::table('subscription_payments', function (Blueprint $table) {
            $table->boolean('is_upgrade')->default(false)->after('activated_at');
        });
    }

    public function down(): void
    {
        Schema::table('subscription_payments', function (Blueprint $table) {
            $table->dropColumn('is_upgrade');
        });
    }
};
