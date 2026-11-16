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
        // Which houses a *shared* UtilityAccount actually serves — never
        // inferred from block_id/property_id alone, since a shared account
        // can cover a subset of a block (see the architecture assessment's
        // "mixed arrangements within the same property" example).
        //
        // effective_from/effective_to give a basic membership lifecycle
        // (a house can be removed from one shared account and later added
        // to another), but a DB-level "no two overlapping active periods for
        // the same pair" constraint is not portable across this project's
        // two drivers (MySQL in production, SQLite in tests — neither
        // supports a partial/conditional unique index the same way), so that
        // rule is enforced in UtilityAccount::addSpace()/removeSpace()
        // instead. The unique index below only prevents an exact duplicate
        // (same account, house and start date), not an overlap — a
        // deliberate, documented limitation rather than a silent gap.
        Schema::create('utility_account_spaces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('utility_account_id')->constrained('utility_accounts')->cascadeOnDelete();
            $table->foreignId('house_id')->constrained('houses')->cascadeOnDelete();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->timestamps();

            // Explicit short name — the auto-generated one exceeds MySQL's
            // 64-character identifier limit (SQLite, which the test suite
            // runs on, doesn't enforce that, so this only ever surfaced
            // against the real database).
            $table->unique(['utility_account_id', 'house_id', 'effective_from'], 'u_acct_spaces_account_house_from_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('utility_account_spaces');
    }
};
