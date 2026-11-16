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
        Schema::create('utility_balance_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('utility_account_id')->constrained('utility_accounts')->cascadeOnDelete();
            // Null for a shared/master account not attributable to one
            // tenant — never guess an attribution for those.
            $table->foreignId('tenancy_id')->nullable()->constrained('tenancies')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();

            $table->decimal('reported_balance', 10, 2);
            $table->date('checked_at');
            $table->string('reference_text')->nullable();

            // 'landlord_acknowledged' means a landlord reviewed this
            // submission — never that Kats independently verified the KPLC
            // balance itself (it has no channel to do so).
            $table->enum('status', ['tenant_reported', 'landlord_acknowledged', 'disputed'])->default('tenant_reported');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();

            $table->timestamps();

            $table->index(['utility_account_id', 'checked_at']);
            $table->index('tenancy_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('utility_balance_submissions');
    }
};
