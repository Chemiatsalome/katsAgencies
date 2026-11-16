<?php

namespace App\Services\Kplc;

use Illuminate\Support\Carbon;

/**
 * What an authorised KPLC bill-enquiry provider returns for one account.
 * Deliberately a plain value object, not an Eloquent model — it never
 * touches the database itself; UtilityKplcBillRetrievalService is the only
 * thing that turns one of these into a UtilityBillRetrieval row.
 */
final class KplcBillEnquiryResult
{
    public function __construct(
        public readonly float $outstandingAmount,
        public readonly ?string $billReference,
        public readonly ?Carbon $billingPeriodStart,
        public readonly ?Carbon $billingPeriodEnd,
        public readonly ?Carbon $dueDate,
        /** @var array<string, mixed> Redacted before this DTO is built — never the raw provider payload verbatim if it could carry credentials. */
        public readonly array $raw = [],
    ) {}
}
