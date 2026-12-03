<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Manual Payment Tracking's own payment destinations — distinct from
     * LandlordSetting's mpesa_* keys (those are Daraja gateway credentials
     * for Direct Collection; these are plain destination/instruction text
     * for tenants paying a manual-tracking landlord directly, outside the
     * app, with no gateway involved at all). property_id null is the
     * landlord-wide default for a method; a non-null row overrides it for
     * that one property only — never both existing redundantly is enforced
     * by the unique index, not application logic alone.
     */
    public function up(): void
    {
        Schema::create('landlord_payment_instructions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('property_id')->nullable()->constrained('properties')->cascadeOnDelete();
            $table->string('method', 20); // mpesa_paybill | mpesa_till | bank_transfer | mpesa_send_money | cash
            $table->boolean('enabled')->default(true);
            $table->json('details');
            $table->text('additional_instructions')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'property_id', 'method']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('landlord_payment_instructions');
    }
};
