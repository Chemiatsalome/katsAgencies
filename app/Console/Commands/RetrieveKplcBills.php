<?php

namespace App\Console\Commands;

use App\Models\UtilityAccount;
use App\Services\UtilityKplcBillRetrievalService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Scheduled for the 5th of every month, Africa/Nairobi (see bootstrap/
 * app.php) — the spec's own chosen initial retrieval date, not an
 * assumption that every KPLC account is actually billed that day. Loops
 * every active electricity account with a number to look up and asks
 * UtilityKplcBillRetrievalService to attempt one retrieval each; one
 * account's exception never stops the rest (explicit requirement).
 *
 * With the default NullKplcBillEnquiryProvider bound, every single account
 * ends this run recorded status=unavailable — that is the correct, honest
 * outcome today, not a bug: see the Phase 6 feasibility report for what
 * Kats needs to onboard before this can ever succeed.
 */
#[Signature('utilities:retrieve-kplc-bills')]
#[Description('Attempt a KPLC postpaid bill retrieval for every active electricity account with a registered account number.')]
class RetrieveKplcBills extends Command
{
    public function handle(UtilityKplcBillRetrievalService $service): int
    {
        $counts = ['success' => 0, 'failed' => 0, 'unavailable' => 0];

        UtilityAccount::query()
            ->where('utility_type', 'electricity')
            ->where('status', 'active')
            ->whereNotNull('account_or_meter_number')
            ->whereNull('superseded_by_id')
            ->with('house.block.property', 'property')
            ->chunkById(200, function ($accounts) use ($service, &$counts) {
                foreach ($accounts as $account) {
                    try {
                        $retrieval = $service->retrieveForAccount($account, 'scheduled');
                        $counts[$retrieval->status]++;
                    } catch (Throwable $e) {
                        // retrieveForAccount() already catches everything it
                        // knows how to classify; reaching here means a truly
                        // unexpected error (e.g. a DB write failure) — log
                        // and move on rather than aborting the whole run.
                        $this->error("Unexpected error retrieving KPLC bill for account #{$account->id}: {$e->getMessage()}");
                        $counts['failed']++;
                    }
                }
            });

        $this->info("KPLC bill retrieval complete — success: {$counts['success']}, failed: {$counts['failed']}, unavailable: {$counts['unavailable']}.");

        return self::SUCCESS;
    }
}
