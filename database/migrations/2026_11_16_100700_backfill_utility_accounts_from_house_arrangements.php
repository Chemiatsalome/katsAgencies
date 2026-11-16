<?php

use App\Services\UtilityAccountBackfillService;
use Illuminate\Database\Migrations\Migration;

/**
 * House.electricity_arrangement/water_arrangement are descriptive labels a
 * landlord picked when setting up a house — they are not proof that an
 * actual account/meter is registered anywhere, and they carry no
 * information at all about which houses share an account. Per arrangement
 * value, independently for electricity and water:
 *
 *   - 'included'       -> nothing to create; the tenant-facing reality is
 *                         already fully described (no separate billing
 *                         relationship exists to track).
 *   - 'separate_meter' -> exactly one house maps to exactly one account, so
 *                         this is the one case where cardinality is safe to
 *                         infer. Creates a single pending_setup
 *                         UtilityAccount with no invented account/meter
 *                         number — a placeholder for the landlord to
 *                         complete, not a real account.
 *   - 'shared'          -> creates nothing. There is no existing data
 *                         linking which houses actually share an account,
 *                         so any automatic grouping would be a guess. See
 *                         App\Console\Commands\ReportSharedUtilityArrangements
 *                         for the read-only, re-runnable advisory report
 *                         that surfaces these for manual landlord setup —
 *                         deliberately not generated here, since "houses
 *                         still needing shared-account setup" is a living
 *                         question, not a one-time migration fact.
 *
 * The actual per-house logic lives in UtilityAccountBackfillService, not
 * here, so it can be exercised directly in tests (a fresh test database has
 * no houses yet at migration time — this migration itself can never be
 * meaningfully tested against real data inside the suite).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        app(UtilityAccountBackfillService::class)->run();
    }

    /**
     * Reverse the migrations.
     *
     * Only removes rows that are still exactly as this backfill left them:
     * no account/meter number ever entered, still pending_setup, and never
     * touched by an actual acting user (created_by is only ever set when a
     * landlord creates an account through the application itself — this
     * backfill never sets it). A landlord who has since started completing
     * one of these placeholders is excluded by that same filter, so a
     * rollback can never discard real landlord input.
     */
    public function down(): void
    {
        app(UtilityAccountBackfillService::class)->revert();
    }
};
