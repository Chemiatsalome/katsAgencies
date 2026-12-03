<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_tiers', function (Blueprint $table) {
            $table->foreignId('current_revision_id')->nullable()->after('is_custom')
                ->constrained('plan_tier_revisions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('plan_tiers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('current_revision_id');
        });
    }
};
