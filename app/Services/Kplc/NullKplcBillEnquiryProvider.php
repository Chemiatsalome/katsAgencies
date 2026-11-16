<?php

namespace App\Services\Kplc;

use App\Models\UtilityAccount;

/**
 * The honest default: Kats has no confirmed, authorised KPLC bill-enquiry
 * integration (no public KPLC developer API, and no confirmed bank-gateway
 * agreement — see the Phase 6 feasibility report). This provider never
 * calls any network endpoint and never fabricates a result; it exists so
 * the retrieval pipeline (scheduled job, manual refresh, UI) has something
 * safe to run against today, and so a real provider can be dropped in later
 * via config('services.kplc.bill_enquiry_provider') without touching any
 * other code.
 */
class NullKplcBillEnquiryProvider implements KplcBillEnquiryProvider
{
    public function fetch(UtilityAccount $account): KplcBillEnquiryResult
    {
        throw new KplcBillEnquiryUnavailableException(
            'No authorised KPLC bill-enquiry integration is configured. Pending onboarding with KPLC or an authorised bank gateway (e.g. I&M Bank) — see the Phase 6 feasibility report.'
        );
    }
}
