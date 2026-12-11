<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Separates "who authored this draft" (created_by, already existed)
     * from "who actually made the decision to publish it" (published_by) —
     * the Legal & Compliance admin UI collects a draft over however many
     * edits, then requires an explicit, separately-confirmed publish
     * action; those can be two different administrators. Nullable because
     * a draft row has no publisher yet, and because every version created
     * via the original one-shot LegalDocument::publish() path (the
     * Terms v1.2 seeder, and any direct publish before this column
     * existed) has no distinct author/publisher split to backfill.
     */
    public function up(): void
    {
        Schema::table('legal_documents', function (Blueprint $table) {
            $table->foreignId('published_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('legal_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('published_by');
        });
    }
};
