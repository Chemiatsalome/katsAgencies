<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Tenancy;
use App\Models\UtilityAccount;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Tenant-assisted account registration — Utilities Phase 3, Workstream A.
 * Deliberately thin: the actual identity/history rules already live on
 * UtilityAccount itself (its saving guard) and on UtilityAccountPolicy
 * (submitAsTenant()/reviewSubmission()); this is just where the tenant
 * submission and the landlord's verify/reject decision are recorded and
 * notified, mirroring TenancyChangeRequestService's own shape.
 */
class UtilityAccountSubmissionService
{
    public function submit(UtilityAccount $account, Tenancy $tenancy, string $accountNumber, int $tenantUserId, ?UploadedFile $evidence = null): UtilityAccount
    {
        $account->update([
            'account_or_meter_number' => $accountNumber,
            'account_number_source' => 'tenant_submitted',
            'status' => $account->status === 'pending_setup' ? 'active' : $account->status,
        ]);

        if ($evidence) {
            $path = $evidence->store('documents', 'local');

            Document::create([
                'documentable_type' => $account->getMorphClass(),
                'documentable_id' => $account->id,
                'category' => 'utility_account_evidence',
                'original_filename' => $evidence->getClientOriginalName(),
                'path' => $path,
                'mime_type' => $evidence->getMimeType(),
                'size' => $evidence->getSize(),
                'uploaded_by' => $tenantUserId,
            ]);
        }

        app(NotificationService::class)->notifyPropertyStakeholders(
            $tenancy->house->block->property,
            'utility_account_number_submitted',
            'Tenant Submitted a '.ucfirst($account->utility_type).' Account Number',
            $tenancy->tenant->name.' submitted an account/meter number for '.$tenancy->house->house_number.' — review it under Utilities.',
            ['in_app'],
            $account,
            'utilities.review_submissions',
        );

        return $account->fresh();
    }

    public function verify(UtilityAccount $account, int $landlordOrManagerId): UtilityAccount
    {
        if ($account->account_or_meter_number === null) {
            throw new InvalidArgumentException('There is no account/meter number to verify yet.');
        }

        $account->update([
            'account_number_verified_at' => now(),
            'verified_by' => $landlordOrManagerId,
        ]);

        $this->notifyTenant($account, 'utility_account_verified', 'Your Account Number Was Verified',
            'Your landlord verified the '.$account->utility_type.' account number you submitted.');

        return $account->fresh();
    }

    /**
     * Declines a tenant-submitted number without superseding the account —
     * this is still the same pending account, just with its proposed
     * number cleared back out so the tenant can try again. Never used once
     * a number is already verified/historical; that correction has to go
     * through supersede() instead (see UtilityAccountPolicy::
     * reviewSubmission() vs supersede()).
     */
    public function reject(UtilityAccount $account, int $landlordOrManagerId, string $reason): UtilityAccount
    {
        if ($account->account_number_verified_at !== null) {
            throw new InvalidArgumentException('This account is already verified — use supersede() for a correction instead.');
        }

        return DB::transaction(function () use ($account, $reason) {
            $account->update([
                'account_or_meter_number' => null,
                'account_number_source' => null,
                'status' => $account->hasHistoricalRecords() ? $account->status : 'pending_setup',
            ]);

            $this->notifyTenant($account, 'utility_account_rejected', 'Your Submitted Account Number Was Declined',
                'Your landlord declined the '.$account->utility_type.' account number you submitted: "'.$reason.'" — please check and resubmit.');

            return $account->fresh();
        });
    }

    private function notifyTenant(UtilityAccount $account, string $eventType, string $title, string $body): void
    {
        $tenancy = $account->house?->currentTenancy;

        if (! $tenancy || ! $tenancy->tenant) {
            return;
        }

        app(NotificationService::class)->notify($tenancy->tenant, $eventType, $title, $body, ['in_app'], $account);
    }
}
