<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per account — accepted once at landlord registration, like
     * any ordinary account-level Terms acceptance, not re-collected per
     * property. Never updated or reused across a later, materially
     * different Terms version — each row instead points at the exact
     * LegalDocument version actually shown at acceptance time (see the
     * later migration adding legal_document_id/context/property_id).
     * Accounts that registered before this feature existed simply have no
     * row here; nothing elsewhere in the app queries this table to gate
     * access to an existing account, property or workflow.
     */
    public function up(): void
    {
        Schema::create('terms_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('version', 20);
            $table->timestamp('accepted_at');
            // Data minimisation: captured because it is directly relevant
            // evidence of a specific acceptance event, not collected for
            // any other purpose. Nullable — never blocks recording
            // acceptance if unavailable for any reason.
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamps();

            $table->index(['user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('terms_acceptances');
    }
};
