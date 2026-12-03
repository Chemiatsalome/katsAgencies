<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;

/**
 * Validates a phone number against the dialing plan of a given country —
 * not just "is this a string of plausible length" like the old `max:20`
 * rules did. The country comes from wherever the form collected it (a
 * country selector at registration, or stored on the user's own account
 * elsewhere) rather than being hardcoded to Kenya, so this same rule works
 * for both.
 */
class ValidPhoneNumber implements ValidationRule
{
    public function __construct(private readonly string $countryCode) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        $util = PhoneNumberUtil::getInstance();

        try {
            $parsed = $util->parse($value, strtoupper($this->countryCode));
        } catch (NumberParseException) {
            $fail('The :attribute is not a valid phone number.');

            return;
        }

        if (! $util->isValidNumber($parsed)) {
            $fail('The :attribute is not a valid phone number for the selected country.');
        }
    }
}
