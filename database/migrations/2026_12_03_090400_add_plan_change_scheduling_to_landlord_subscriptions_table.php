<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Scheduled downgrade / billing-period-only change, applied at period
     * end (SubscriptionService::scheduleDowngrade()/schedulePeriodChange()/
     * applyScheduledPlanChanges()). Cancellable any time before
     * pending_change_effective_at. The exemption entitlement basis
     * deliberately does NOT live here — it's a subscription_entitlement_
     * overrides row (type=exemption_basis), so it is historyable/revocable
     * like every other override instead of a single overwritten column.
     */
    public function up(): void
    {
        Schema::table('landlord_subscriptions', function (Blueprint $table) {
            $table->foreignId('pending_plan_id')->nullable()->after('cancelled_at')
                ->constrained('subscription_plans')->nullOnDelete();
            $table->string('pending_change_type', 20)->nullable()->after('pending_plan_id'); // downgrade | billing_period_change
            $table->date('pending_change_effective_at')->nullable()->after('pending_change_type');
            $table->timestamp('pending_change_requested_at')->nullable()->after('pending_change_effective_at');
            $table->foreignId('pending_change_requested_by')->nullable()->after('pending_change_requested_at')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('landlord_subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pending_change_requested_by');
            $table->dropColumn(['pending_change_type', 'pending_change_effective_at', 'pending_change_requested_at']);
            $table->dropConstrainedForeignId('pending_plan_id');
        });
    }
};
