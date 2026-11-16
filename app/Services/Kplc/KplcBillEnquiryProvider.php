<?php

namespace App\Services\Kplc;

use App\Models\UtilityAccount;

/**
 * Contract for an authorised KPLC postpaid bill-enquiry backend — e.g. a
 * bank's API gateway (such as I&M Bank's) that KPLC has approved for
 * postpaid bill-fetch, or a direct KPLC partner API, should Kats ever
 * onboard with one. See config('services.kplc.bill_enquiry_provider') for
 * how an implementation gets bound; the default binding is
 * NullKplcBillEnquiryProvider, which always reports unavailable — this app
 * ships with no working integration (see the Phase 6 feasibility report).
 *
 * An implementation must throw KplcBillEnquiryUnavailableException rather
 * than ever inventing a zero/placeholder result.
 */
interface KplcBillEnquiryProvider
{
    /**
     * @throws KplcBillEnquiryUnavailableException
     */
    public function fetch(UtilityAccount $account): KplcBillEnquiryResult;
}
