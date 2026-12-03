<?php

namespace App\Policies;

use App\Models\Payment;
use App\Models\Tenancy;
use App\Models\User;

/**
 * Manual payment corrections. Deliberately landlord-only — not wired to
 * tenancies.terminate or any other manager permission. TenancyPolicy::update()
 * (which gates confirmPayment/disputePayment/RecordPayment) already passes for
 * a manager holding only tenancies.terminate, but PermissionSeeder documents
 * this app's own existing principle that financial actions beyond
 * finance.view_rent_status "stay landlord-only and are never delegable" — a
 * payment amount correction is more sensitive than confirming or recording
 * one, so it must not inherit that looser coupling. If manager-assisted
 * corrections are ever wanted, the minimum safe addition is a new, separate
 * permission (e.g. 'payments.correct') added to PermissionSeeder's Finance
 * group alongside finance.view_rent_status — not a reuse of tenancies.terminate.
 */
class PaymentPolicy
{
    public function correct(User $user, Payment $payment): bool
    {
        if (! $user->hasRole('landlord')) {
            return false;
        }

        if (! $payment->isCorrectable()) {
            return false;
        }

        return Tenancy::accessibleBy($user)->whereKey($payment->tenancy_id)->exists();
    }
}
