<?php

namespace App\Services;

/**
 * Kenyan phone number normalization — used wherever an MSISDN needs to be
 * in Safaricom's 2547XXXXXXXX form, which is more than just M-Pesa: SMS
 * (SmsService) and WhatsApp click-to-chat links (Tenancies\Index) both
 * reuse this rather than duplicating the same digit-shuffling logic.
 *
 * The actual STK-push integration lives in PaymentGatewayService, which is
 * landlord-aware (each landlord's own shortcode/passkey) rather than a
 * single shared merchant account.
 */
class MpesaService
{
    /** Normalizes 07XXXXXXXX / +2547XXXXXXXX / 2547XXXXXXXX into 2547XXXXXXXX. */
    public function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        if (str_starts_with($digits, '0')) {
            $digits = '254'.substr($digits, 1);
        } elseif (str_starts_with($digits, '7') || str_starts_with($digits, '1')) {
            $digits = '254'.$digits;
        }

        return $digits;
    }

    /**
     * Phase 10: every raw string a phone number might already be stored as
     * in the database for a given normalized 2547XXXXXXXX value — tenants.
     * phone has never been normalized at write time before this phase, so
     * the same real number can legitimately be on file as "0712345678",
     * "254712345678", "+254712345678", or bare "712345678". Used to match
     * an existing Tenant via `whereIn('phone', ...)` (an indexed lookup on
     * a handful of literal values) instead of normalizing every row
     * already in the table, which would mean a full scan.
     *
     * @return string[]
     */
    public function equivalentRawPhoneFormats(string $normalized): array
    {
        $subscriberNumber = substr($normalized, 3);

        return [$normalized, '+'.$normalized, '0'.$subscriberNumber, $subscriberNumber];
    }
}
