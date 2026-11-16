<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Tenancy;
use App\Models\UtilityAccount;
use App\Models\UtilityBalanceSubmission;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * Tenant-assisted KPLC postpaid balance reporting — Utilities Phase 3,
 * Workstream B. "Acknowledged" here means a landlord has reviewed the
 * figure, never that Kats independently verified it against KPLC — see
 * UtilityBalanceSubmission's own docblock; this service doesn't change
 * that meaning, just records the decision and notifies.
 */
class UtilityBalanceReportingService
{
    public function submit(
        UtilityAccount $account,
        Tenancy $tenancy,
        float $reportedBalance,
        string $checkedAt,
        int $tenantUserId,
        ?string $referenceText = null,
        ?UploadedFile $evidence = null,
        bool $paymentConfirmed = false,
    ): UtilityBalanceSubmission {
        // Guards against a double-click or network-retry creating two
        // identical rows for the one report the tenant actually meant to
        // send — matches on every reported value, not just the account, so
        // it can never suppress a genuinely new/different report; only an
        // exact repeat within the last few seconds is treated as a retry.
        $recentDuplicate = UtilityBalanceSubmission::where('utility_account_id', $account->id)
            ->where('tenancy_id', $tenancy->id)
            ->where('reported_balance', $reportedBalance)
            // whereDate(), not where() — the 'date' cast on checked_at
            // doesn't actually truncate the stored value to date-only on
            // every DB driver (MySQL silently truncates on write; SQLite
            // does not), so a raw string-equality compare here would
            // intermittently never match depending on driver.
            ->whereDate('checked_at', $checkedAt)
            ->where('payment_confirmed', $paymentConfirmed)
            ->where('created_at', '>=', now()->subSeconds(10))
            ->latest('id')
            ->first();

        if ($recentDuplicate) {
            return $recentDuplicate;
        }

        // Always a new row — never updates/overwrites a previous report.
        // "Latest" is derived by callers ordering on id/created_at, so an
        // earlier report's acknowledgement/dispute history is untouched by
        // this or any later submission (see UtilityBalanceSubmissionPolicy
        // and the Phase 7 report for why submitting is never blocked by an
        // earlier report still awaiting review).
        $submission = UtilityBalanceSubmission::create([
            'utility_account_id' => $account->id,
            'tenancy_id' => $tenancy->id,
            'submitted_by' => $tenantUserId,
            'reported_balance' => $reportedBalance,
            'checked_at' => $checkedAt,
            'reference_text' => $referenceText,
            'payment_confirmed' => $paymentConfirmed,
        ]);

        if ($evidence) {
            $path = $evidence->store('documents', 'local');

            Document::create([
                'documentable_type' => $submission->getMorphClass(),
                'documentable_id' => $submission->id,
                'category' => 'utility_balance_evidence',
                'original_filename' => $evidence->getClientOriginalName(),
                'path' => $path,
                'mime_type' => $evidence->getMimeType(),
                'size' => $evidence->getSize(),
                'uploaded_by' => $tenantUserId,
            ]);
        }

        $body = $paymentConfirmed
            ? $tenancy->tenant->name.' reported that they paid their KPLC bill for '.$tenancy->house->house_number.'. Remaining balance reported: KSh '.number_format($reportedBalance, 2).'.'
            : $tenancy->tenant->name.' reported a KPLC balance of KSh '.number_format($reportedBalance, 2).' for '.$tenancy->house->house_number.'.';

        app(NotificationService::class)->notifyPropertyStakeholders(
            $tenancy->house->block->property,
            'utility_balance_submitted',
            $paymentConfirmed ? 'Tenant Reported a KPLC Payment' : 'Tenant Reported a KPLC Balance',
            $body,
            ['in_app'],
            $submission,
            'utilities.review_submissions',
        );

        return $submission;
    }

    public function acknowledge(UtilityBalanceSubmission $submission, int $landlordOrManagerId): UtilityBalanceSubmission
    {
        if ($submission->status === 'disputed') {
            throw new InvalidArgumentException('This submission was already disputed — ask the tenant to resubmit instead.');
        }

        // Idempotent — a retried/duplicate click on an already-acknowledged
        // report must not send the tenant a second notification.
        if ($submission->status === 'landlord_acknowledged') {
            return $submission;
        }

        $submission->update([
            'status' => 'landlord_acknowledged',
            'reviewed_by' => $landlordOrManagerId,
            'reviewed_at' => now(),
        ]);

        if ($submission->tenancy && $submission->tenancy->tenant) {
            app(NotificationService::class)->notify(
                $submission->tenancy->tenant,
                'utility_balance_acknowledged',
                'Your Reported KPLC Balance Was Acknowledged',
                'Your landlord reviewed your reported balance of KSh '.number_format((float) $submission->reported_balance, 2).' ('.$submission->checked_at->format('d M Y').'). This means it was reviewed — Kats has not independently verified it with KPLC.',
                ['in_app'],
                $submission,
            );
        }

        return $submission;
    }

    public function dispute(UtilityBalanceSubmission $submission, int $landlordOrManagerId, string $reason): UtilityBalanceSubmission
    {
        // Idempotent — same reasoning as acknowledge() above.
        if ($submission->status === 'disputed') {
            return $submission;
        }

        $submission->update([
            'status' => 'disputed',
            'reviewed_by' => $landlordOrManagerId,
            'reviewed_at' => now(),
        ]);

        if ($submission->tenancy && $submission->tenancy->tenant) {
            app(NotificationService::class)->notify(
                $submission->tenancy->tenant,
                'utility_balance_disputed',
                'Your Reported KPLC Balance Was Disputed',
                'Your landlord disputed your reported balance of KSh '.number_format((float) $submission->reported_balance, 2).': "'.$reason.'" — please check and resubmit.',
                ['in_app'],
                $submission,
            );
        }

        return $submission;
    }
}
