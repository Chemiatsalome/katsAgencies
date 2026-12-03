<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mirrors payment_id/deposit_payment_id — the single-FK trace from an
     * mpesa_transactions row back to the ledger it actually belongs to,
     * for the new purpose 'subscription_payment' (STK push into Kats' own
     * subscription Paybill, entirely separate from rent/deposit/SMS-wallet
     * transactions). tenancy_id stays null for this purpose, same as
     * 'sms_topup' — see PaymentGatewayService::initiateSubscriptionStkPush().
     */
    public function up(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table) {
            $table->foreignId('subscription_payment_id')->nullable()->after('deposit_payment_id')->constrained('subscription_payments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('subscription_payment_id');
        });
    }
};
