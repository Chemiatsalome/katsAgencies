<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Legal / Business Identity
    |--------------------------------------------------------------------------
    |
    | The *current* operating entity behind the Kats Agencies platform —
    | read by the Terms and Conditions, the website footer, and anywhere
    | else the contracting entity needs to be named.
    |
    | This is deliberately NOT what a published LegalDocument's own
    | "contracting_entity" snapshot reads from after publication — a
    | published document freezes a copy of these values at publish time
    | (see LegalDocument::publish()), so that changing these later never
    | silently rewrites which entity a landlord's existing acceptance was
    | actually made with. This config only ever supplies the values for a
    | *new* document being published, or for display contexts that are
    | explicitly "always current" (e.g. the footer's legal line).
    |
    | Every value below is env-driven so it can be updated without a code
    | change — see .env's LEGAL_* keys.
    |
    */

    'platform_name' => env('LEGAL_PLATFORM_NAME', 'Kats Agencies'),

    'business_name' => env('LEGAL_BUSINESS_NAME', "MONTHE KAT'S INVESTMENT"),

    'proprietor' => env('LEGAL_PROPRIETOR', 'Lucy Katilo Wamwandu'),

    'registration_number' => env('LEGAL_REGISTRATION_NUMBER', 'BN-ZMCAPDQ'),

    'registration_date' => env('LEGAL_REGISTRATION_DATE', '2019-02-27'),

    // Deliberately not "Limited" / incorporated-company wording anywhere
    // that reads this — Kats Agencies currently operates as a registered
    // business name / sole proprietorship, not a company. See Section 8
    // of the task this config was introduced for: when that changes, a
    // new LegalDocument version is published with the new structure, the
    // old one is never edited in place.
    'legal_structure' => env('LEGAL_STRUCTURE', 'Registered business name / sole proprietorship'),

    'business_address' => env('LEGAL_BUSINESS_ADDRESS', 'Monthe Building, New Malindi Road, Mombasa, Kenya'),

    'postal_address' => env('LEGAL_POSTAL_ADDRESS', 'P.O. Box 40785–80100, Mombasa, Kenya'),

    'website' => env('LEGAL_WEBSITE', 'https://katsagencies.com'),

    'jurisdiction' => env('LEGAL_JURISDICTION', 'Republic of Kenya'),

    // Display timezone for legal/acceptance dates shown to users — every
    // timestamp is still stored in the database in UTC (see migrations);
    // this only governs how LegalDocument/TermsAcceptance present them.
    // Deliberately scoped to legal/acceptance display only, not a
    // platform-wide timezone change (rent due dates, payment dates, etc.
    // are unrelated and untouched).
    'display_timezone' => env('LEGAL_DISPLAY_TIMEZONE', 'Africa/Nairobi'),

    /*
    |--------------------------------------------------------------------------
    | Not yet available
    |--------------------------------------------------------------------------
    |
    | No verified value exists anywhere in this codebase for these — left
    | unset (null) rather than invented. See the final report for how to
    | supply them once available.
    |
    */

    'support_email' => env('LEGAL_SUPPORT_EMAIL'),

    'support_phone' => env('LEGAL_SUPPORT_PHONE'),

    'tax_pin' => env('LEGAL_TAX_PIN'),

];
