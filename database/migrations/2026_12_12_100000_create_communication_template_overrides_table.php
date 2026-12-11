<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per customised communication, for one channel, at one scope.
 * The catalogue of communication EVENTS and their DEFAULT content lives in
 * code (App\Support\CommunicationTemplateCatalog) — this table only ever
 * stores a deviation from that default, never the catalogue itself, the
 * same split LegalDocument uses between a published row and
 * App\Support\LegalDocumentTemplates.
 *
 * scope = 'platform' (landlord_id NULL) is the platform-wide default an
 * administrator has edited for a given template_key/channel. scope =
 * 'landlord' (landlord_id set) is that one landlord's own override, which
 * takes precedence over the platform override for that landlord only.
 * Resolution order (CommunicationTemplateService::resolve()): landlord
 * override -> platform override -> code default. "Restore default" deletes
 * the row rather than soft-deactivating it — the code default itself is
 * never stored here and is never at risk, so there is nothing a delete
 * could lose beyond the override's own history, which the activity log
 * already preserves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('communication_template_overrides', function (Blueprint $table) {
            $table->id();
            $table->string('template_key');
            $table->string('scope'); // 'platform' | 'landlord'
            $table->foreignId('landlord_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('channel'); // 'email' | 'sms' | 'in_app'
            $table->string('subject')->nullable(); // email only
            $table->text('content');
            $table->string('content_hash', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Lookup index, not a uniqueness guarantee — MySQL's unique
            // index would let multiple NULL landlord_id rows (every
            // platform-scope row) coexist for the same key/channel
            // regardless of a unique constraint anyway, so "only one
            // active override per key+scope+landlord+channel" is enforced
            // in CommunicationTemplateService via updateOrCreate() on this
            // exact tuple, not at the schema level.
            $table->index(['template_key', 'scope', 'landlord_id', 'channel'], 'comm_template_overrides_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('communication_template_overrides');
    }
};
