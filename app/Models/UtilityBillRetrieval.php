<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An audit row for one attempt (scheduled or manual) to retrieve a KPLC
 * postpaid bill for a UtilityAccount through an authorised bill-enquiry
 * provider — see App\Services\Kplc\KplcBillEnquiryProvider. This app ships
 * with no working provider (see NullKplcBillEnquiryProvider), so in
 * production every row is currently status=unavailable until Kats actually
 * onboards with KPLC or an authorised bank gateway; see the Phase 6 report
 * for exactly what that onboarding requires.
 */
#[Fillable([
    'utility_account_id', 'status', 'provider', 'triggered_by', 'triggered_by_user_id',
    'outstanding_amount', 'bill_reference', 'billing_period_start', 'billing_period_end', 'due_date',
    'failure_reason', 'raw_response_redacted',
])]
class UtilityBillRetrieval extends Model
{
    protected function casts(): array
    {
        return [
            'outstanding_amount' => 'decimal:2',
            'billing_period_start' => 'date',
            'billing_period_end' => 'date',
            'due_date' => 'date',
            'raw_response_redacted' => 'array',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(UtilityAccount::class, 'utility_account_id');
    }

    public function triggeredByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by_user_id');
    }
}
