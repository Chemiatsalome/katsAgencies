<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Forces a password change before anything else is reachable — used for
     * the seeded admin account (a known, shared default password) and,
     * potentially, any other account an admin creates with a temporary
     * password rather than a self-chosen one. Cleared the moment the user
     * actually sets their own password, via either the normal "Update
     * Password" form or the "Forgot Password" email-reset flow.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_change_password')->default(false)->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('must_change_password');
        });
    }
};
