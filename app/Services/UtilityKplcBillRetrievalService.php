<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\UtilityAccount;
use App\Models\UtilityBillRetrieval;
use App\Services\Kplc\KplcBillEnquiryProvider;
use App\Services\Kplc\KplcBillEnquiryUnavailableException;
use Throwable;

/**
 * Attempts one KPLC bill retrieval for one account through whatever
 * KplcBillEnquiryProvider is bound (see config('services.kplc.
 * bill_enquiry_provider') — the default NullKplcBillEnquiryProvider always
 * reports unavailable, so in production today every call here records
 * status=unavailable and nothing more; this is the real, honest behaviour
 * until Kats onboards a working provider, not a placeholder to "fix later".
 *
 * Three invariants this service exists to guarantee, all explicitly
 * required by the Phase 6 spec:
 *  - A failed/unavailable attempt NEVER overwrites or hides the last
 *    successful retrieval — there is no denormalized "current bill" column
 *    to overwrite; callers always query the latest status=success row.
 *  - A retried scheduled run never creates a duplicate bill for the same
 *    provider bill_reference — checked before insert, not just relied on
 *    via the table's unique index.
 *  - One account's failure never stops another account's retrieval — this
 *    service only ever handles one account per call; the caller (the
 *    scheduled command) is responsible for isolating each account's
 *    attempt in its own try/catch.
 */
class UtilityKplcBillRetrievalService
{
    public function __construct(private readonly KplcBillEnquiryProvider $provider) {}

    public function retrieveForAccount(UtilityAccount $account, string $triggeredBy = 'scheduled', ?int $byUserId = null): UtilityBillRetrieval
    {
        try {
            $result = $this->provider->fetch($account);
        } catch (KplcBillEnquiryUnavailableException $e) {
            return $this->recordUnavailable($account, $triggeredBy, $byUserId, $e->getMessage());
        } catch (Throwable $e) {
            $retrieval = $this->recordFailure($account, $triggeredBy, $byUserId, $e->getMessage());
            $this->notifyLandlordOfFailure($account);

            return $retrieval;
        }

        $existing = UtilityBillRetrieval::where('utility_account_id', $account->id)
            ->where('status', 'success')
            ->when($result->billReference, fn ($q) => $q->where('bill_reference', $result->billReference))
            ->when(! $result->billReference, fn ($q) => $q->where('billing_period_start', $result->billingPeriodStart)
                ->where('billing_period_end', $result->billingPeriodEnd))
            ->first();

        if ($existing) {
            return $existing;
        }

        $retrieval = UtilityBillRetrieval::create([
            'utility_account_id' => $account->id,
            'status' => 'success',
            'provider' => $account->provider,
            'triggered_by' => $triggeredBy,
            'triggered_by_user_id' => $byUserId,
            'outstanding_amount' => $result->outstandingAmount,
            'bill_reference' => $result->billReference,
            'billing_period_start' => $result->billingPeriodStart,
            'billing_period_end' => $result->billingPeriodEnd,
            'due_date' => $result->dueDate,
            'raw_response_redacted' => $result->raw,
        ]);

        $this->notifyTenantOfNewBill($account, $retrieval);

        return $retrieval;
    }

    private function recordUnavailable(UtilityAccount $account, string $triggeredBy, ?int $byUserId, string $reason): UtilityBillRetrieval
    {
        return UtilityBillRetrieval::create([
            'utility_account_id' => $account->id,
            'status' => 'unavailable',
            'triggered_by' => $triggeredBy,
            'triggered_by_user_id' => $byUserId,
            'failure_reason' => $reason,
        ]);
    }

    private function recordFailure(UtilityAccount $account, string $triggeredBy, ?int $byUserId, string $reason): UtilityBillRetrieval
    {
        return UtilityBillRetrieval::create([
            'utility_account_id' => $account->id,
            'status' => 'failed',
            'triggered_by' => $triggeredBy,
            'triggered_by_user_id' => $byUserId,
            'failure_reason' => $reason,
        ]);
    }

    private function notifyTenantOfNewBill(UtilityAccount $account, UtilityBillRetrieval $retrieval): void
    {
        $tenancy = $account->house?->currentTenancy;

        if (! $tenancy || ! $tenancy->tenant) {
            return;
        }

        app(NotificationService::class)->notify(
            $tenancy->tenant,
            'utility_kplc_bill_retrieved',
            'New KPLC Bill Retrieved',
            'A new KPLC bill of KSh '.number_format($retrieval->outstanding_amount, 2).' was retrieved for your account.',
            ['in_app'],
            $retrieval,
        );
    }

    /** Once per calendar day per account — a failing scheduled job retried every few minutes must not spam the landlord. */
    private function notifyLandlordOfFailure(UtilityAccount $account): void
    {
        $property = $account->property;

        if (! $property) {
            return;
        }

        $eventType = 'utility_kplc_retrieval_failed_'.now()->format('Ymd');

        $alreadySent = AppNotification::where('related_type', $account->getMorphClass())
            ->where('related_id', $account->id)
            ->where('event_type', $eventType)
            ->exists();

        if ($alreadySent) {
            return;
        }

        app(NotificationService::class)->notifyPropertyStakeholders(
            $property,
            $eventType,
            'KPLC Bill Retrieval Failed',
            'Automated KPLC bill retrieval failed for account on '.($account->house?->house_number ?? 'a shared/landlord-managed account').'. The last successfully retrieved bill, if any, is unaffected.',
            ['in_app'],
            $account,
            'utilities.view',
        );
    }
}
