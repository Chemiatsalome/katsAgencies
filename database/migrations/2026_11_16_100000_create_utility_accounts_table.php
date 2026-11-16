<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('utility_accounts', function (Blueprint $table) {
            $table->id();

            // Every account always belongs to a property; block/house narrow
            // the scope further depending on arrangement (see the model's
            // own consistency guard). Mirrors expenses' own
            // property_id-required/block_id+house_id-optional shape —
            // nullOnDelete on the narrower two so losing a block/house
            // never destroys this account's history, only Property itself
            // (which nothing in this app actually deletes) cascades.
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->foreignId('block_id')->nullable()->constrained('blocks')->nullOnDelete();
            $table->foreignId('house_id')->nullable()->constrained('houses')->nullOnDelete();

            $table->enum('utility_type', ['electricity', 'water']);
            $table->enum('arrangement', ['individual', 'shared', 'landlord_managed']);
            $table->string('provider')->nullable();

            $table->string('account_or_meter_number')->nullable();
            $table->enum('account_number_source', ['landlord_entered', 'tenant_submitted'])->nullable();
            $table->timestamp('account_number_verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();

            $table->enum('status', ['pending_setup', 'active', 'inactive'])->default('pending_setup');

            // Lifecycle/supersession — see UtilityAccount::supersede(). Never
            // mutate an existing row's identity/scope columns; replace it.
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->foreignId('superseded_by_id')->nullable()->constrained('utility_accounts')->nullOnDelete();
            $table->text('supersession_reason')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['property_id', 'utility_type']);
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('utility_accounts');
    }
};
