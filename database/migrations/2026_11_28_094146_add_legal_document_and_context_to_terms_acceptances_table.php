<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Extends the existing per-account Terms acceptance record (introduced
     * for landlord registration) to also cover property-listing-specific
     * acceptance, and to point at an exact, immutable legal_documents row
     * rather than a bare version string. Nullable/defaulted throughout so
     * no existing row is invalidated — see the model's own docblock.
     */
    public function up(): void
    {
        Schema::table('terms_acceptances', function (Blueprint $table) {
            $table->foreignId('legal_document_id')->nullable()->after('user_id')->constrained('legal_documents')->nullOnDelete();
            // 'registration' | 'property_listing' — existing rows (all
            // from registration, before this column existed) default here.
            $table->string('context', 30)->default('registration')->after('legal_document_id');
            $table->foreignId('property_id')->nullable()->after('context')->constrained('properties')->nullOnDelete();
            // When the property-listing workflow that led to this
            // acceptance actually began — preserved even if the workflow
            // takes the landlord several sessions to finish. Null for a
            // registration-context row, which has no listing workflow.
            $table->timestamp('listing_initiated_at')->nullable()->after('property_id');

            $table->index(['context']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('terms_acceptances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('property_id');
            $table->dropColumn('listing_initiated_at');
            $table->dropColumn('context');
            $table->dropConstrainedForeignId('legal_document_id');
        });
    }
};
