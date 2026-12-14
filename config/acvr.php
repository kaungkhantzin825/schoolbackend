<?php

/*
|--------------------------------------------------------------------------
| ACVR platform settings
|--------------------------------------------------------------------------
|
| Branding and contact details that are not mail-transport configuration.
| Kept in config (not scattered as string literals) so the domain can change
| in one place when the platform moves to its production host.
|
*/

return [

    // Short brand name. Used as the display name on every outgoing email so
    // recipients see "ACVR <address>" instead of the framework default.
    'name' => env('ACVR_NAME', 'ACVR'),

    // Long name used in email footers and page subtitles.
    'long_name' => env('ACVR_LONG_NAME', 'Academic Credential Verification & Registry'),

    // Where the public contact form is delivered. A real mailbox on the
    // platform domain, not the SMTP account used to send.
    'support_email' => env('ACVR_SUPPORT_EMAIL', 'support@acvr.edu.mm'),

    // Public site, used in email links and the contact page.
    'website' => env('ACVR_WEBSITE', 'https://acvr.edu.mm'),

    // Extra frontend origins allowed to appear in emailed links, comma
    // separated — useful while the site lives on two domains during a move.
    // A request's Origin header is honoured ONLY if it is listed here:
    // trusting an arbitrary Origin would let an attacker request a reset for
    // someone else's account and have the token emailed to a link on their
    // own domain. FRONTEND_URL remains the default.
    'frontend_urls' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('ACVR_FRONTEND_URLS', ''))
    ))),

    // ── Verification prices (MMK), paid by Visa / Mastercard per request ──
    //
    // Decided from what the verifier typed, never from the search result —
    // otherwise the price itself would reveal whether a record exists.
    // Recent: graduated this year or the two before (instant answer).
    // Archive: older years and certificate uploads (may need a registrar).
    'pricing' => [
        'recent_mmk'  => (int) env('ACVR_PRICE_RECENT_MMK', 1000),
        'archive_mmk' => (int) env('ACVR_PRICE_ARCHIVE_MMK', 5000),
    ],

    // ── Card payment: Visa / Mastercard through the Octoverse gateway ──
    //
    // The three keys come from the merchant key file Octoverse issues. They
    // live in .env only — never in code, the frontend bundle or git.
    // UAT:        https://test.octoverse.com.mm/api/payment
    // Production: https://octoverse.com.mm/api/payment
    'octoverse' => [
        'base_url'    => rtrim((string) env('OCTOVERSE_BASE_URL', 'https://test.octoverse.com.mm/api/payment'), '/'),
        'merchant_id' => env('OCTOVERSE_MERCHANT_ID', ''),
        'secret_key'  => env('OCTOVERSE_SECRET_KEY', ''),
        'data_key'    => env('OCTOVERSE_DATA_KEY', ''),
        'currency'    => 'MMK',
        // Where the gateway posts the result. Must be reachable from the
        // internet; defaults to APP_URL + /api/billing/octoverse/callback.
        'callback_url' => env('OCTOVERSE_CALLBACK_URL'),
        'timeout'     => (int) env('OCTOVERSE_TIMEOUT', 25),
    ],

    // Resolve a country name for logged IPs (one cached lookup per address per
    // day, 2s timeout). Set to false on a server with no outbound internet —
    // the log then simply shows "Unknown" instead of waiting on DNS.
    'geo_lookup' => (bool) env('ACVR_GEO_LOOKUP', true),

    // Sign-in sessions (API tokens). Both limits are enforced by the server —
    // the browser's countdown is only a courtesy warning.
    //  - idle_minutes: no request for this long → signed out. 0 disables.
    //  - lifetime_hours: hard cap from sign-in, however active the user is.
    'session' => [
        'idle_minutes' => (int) env('ACVR_SESSION_IDLE_MINUTES', 30),
        'lifetime_hours' => (int) env('ACVR_SESSION_LIFETIME_HOURS', 12),
    ],

];
