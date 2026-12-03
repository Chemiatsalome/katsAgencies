<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Holds the explicit landlord id list when target_type = 'selected'. Null/unused for 'all'/'segment'. */
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->json('target_landlord_ids')->nullable()->after('target_segment');
        });
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropColumn('target_landlord_ids');
        });
    }
};
