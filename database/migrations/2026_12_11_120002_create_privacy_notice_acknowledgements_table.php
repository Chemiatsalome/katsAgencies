<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Deliberately a separate table from terms_acceptances, not a shared
     * row with a "kind" discriminator — Section 4 of the Legal & Compliance
     * task is explicit that a Privacy Policy acknowledgement must never be
     * conflated with contractual Terms acceptance, and must never be read
     * anywhere as consent to any specific personal-data processing
     * activity (consent, where the Data Protection Act, 2019 requires it,
     * is a separate, purpose-specific act that this table does not and
     * cannot represent). Keeping the model and table distinct makes that
     * boundary structural rather than a convention someone can forget.
     *
     * Same evidentiary shape as terms_acceptances (points at the exact
     * immutable LegalDocument version actually shown, captured
     * IP/user-agent, one immutable row per event) for the same reasons —
     * see TermsAcceptance's own docblock.
     */
    public function up(): void
    {
        Schema::create('privacy_notice_acknowledgements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // Nullable so the FK's ON DELETE SET NULL is valid (MySQL
            // rejects SET NULL on a NOT NULL column) — in practice a
            // published LegalDocument row is never deleted, so this column
            // is only ever actually null if that assumption is ever broken.
            $table->foreignId('legal_document_id')->nullable()->constrained('legal_documents')->nullOnDelete();
            $table->string('version', 20);
            // 'registration' | 'property_listing' — mirrors
            // TermsAcceptance::CONTEXT_* for the same workflows, since the
            // existing single checkbox on both pages covers Terms
            // acceptance and Privacy Policy acknowledgement together.
            $table->string('context', 30)->default('registration');
            $table->foreignId('property_id')->nullable()->constrained('properties')->nullOnDelete();
            $table->timestamp('acknowledged_at');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamps();

            $table->index(['user_id']);
            $table->index(['context']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('privacy_notice_acknowledgements');
    }
};
