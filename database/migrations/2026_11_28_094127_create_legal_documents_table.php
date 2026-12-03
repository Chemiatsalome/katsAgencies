<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per published (or drafted) version of a legal document
     * (Terms and Conditions, Privacy Policy, ...). Published rows are
     * treated as immutable everywhere in the app (see
     * LegalDocument::publish() and its own docblock) — a later change in
     * business details or document wording always means a *new* row, never
     * an edit to an existing published one. A TermsAcceptance always
     * references the exact row the user actually saw and accepted, so
     * historical acceptances stay correct even after a later version (or a
     * change of contracting entity) is published.
     */
    public function up(): void
    {
        Schema::create('legal_documents', function (Blueprint $table) {
            $table->id();
            $table->string('type', 30); // 'terms' | 'privacy_policy'
            $table->string('version', 20);
            // Fixed per version — never recalculated on view, see
            // LegalDocument's own docblock on effective_date.
            $table->date('effective_date');
            $table->timestamp('published_at')->nullable();
            $table->longText('content');
            // Frozen copy of config('legal.*') at publish time — see
            // config/legal.php's own docblock for why this is a snapshot,
            // not a live reference.
            $table->json('contracting_entity');
            $table->string('status', 20)->default('draft'); // 'draft' | 'published'
            $table->string('content_hash', 64)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['type', 'status']);
            $table->unique(['type', 'version']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('legal_documents');
    }
};
