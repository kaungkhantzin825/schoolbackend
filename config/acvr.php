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

    // ── Prepaid credits ──
    //
    // Prices are in credits and live here, never in the client: a verification
    // charge is applied server-side from these values only.
    //
    // The two checks cost different amounts because they cost ACVR different
    // amounts: an instant lookup is one indexed query, while an archive review
    // is a registrar reading paper records for up to five days.
    'credits' => [
        'instant_check'  => (int) env('ACVR_PRICE_INSTANT', 1),
        'archive_review' => (int) env('ACVR_PRICE_ARCHIVE', 5),

        // Shown on the top-up screen and used to price a top-up request.
        'mmk_per_credit' => (int) env('ACVR_MMK_PER_CREDIT', 1000),

        // Give the credits back when a registrar cannot find the record. The
        // verifier waited days and received nothing; charging anyway is the
        // fastest way to lose their trust.
        'refund_on_reject' => (bool) env('ACVR_REFUND_ON_REJECT', true),

        // Bank details shown to a verifier who wants to top up.
        'bank_name'           => env('ACVR_BANK_NAME', 'KBZ Bank'),
        'bank_account_name'   => env('ACVR_BANK_ACCOUNT_NAME', 'ACVR'),
        'bank_account_number' => env('ACVR_BANK_ACCOUNT_NUMBER', ''),
    ],

    // ── Online payment: Octoverse gateway (KBZ Pay / CB Pay / A+ PIN, QR, web) ──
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
        // Largest single online payment (most wallets cap at 5,000,000 MMK).
        'max_amount'  => (int) env('OCTOVERSE_MAX_AMOUNT', 5000000),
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
