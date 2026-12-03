<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Current subscription state, one row per landlord — created lazily
     * (see SubscriptionService::statusFor()) rather than backfilled for
     * every existing landlord, since the deployment default (item 11) is
     * FREE_ACCESS for everyone regardless of whether this row exists yet.
     * Entirely separate from LandlordSetting's rent-collection keys and
     * from Payment/MpesaTransaction/Disbursement — a landlord's
     * subscription ledger must never be confused with their rent-collection
     * ledger (see subscription_payments' own docblock).
     */
    public function up(): void
    {
        Schema::create('landlord_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('subscription_plan_id')->nullable()->constrained('subscription_plans')->nullOnDelete();
            $table->string('status', 20)->default('inactive'); // inactive | active | expired | exempt
            $table->date('current_period_start')->nullable();
            $table->date('current_period_end')->nullable();
            $table->date('grace_period_ends_at')->nullable();
            $table->boolean('is_exempt')->default(false);
            $table->string('exemption_reason')->nullable();
            $table->foreignId('exempted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('exempted_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('landlord_subscriptions');
    }
};
