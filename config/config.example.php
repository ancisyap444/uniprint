<?php
/**
 * UniPrint configuration TEMPLATE.
 *
 * Copy this file to config/config.php and put your real values there.
 * config/config.php is listed in .gitignore and blocked by .htaccess,
 * so your secrets (DB password, JWT secret, API keys) are never committed or served.
 *
 * If config/config.php does not exist, the app falls back to this file,
 * so the project runs locally out of the box with XAMPP defaults.
 */
return [
    'app_name' => 'UniPrint Services',
    // Base URL where the site is served (no trailing slash). Used for payment return links.
    'app_url'  => 'http://localhost:8000',
    'timezone' => 'Asia/Manila',
    'debug'    => true,   // set to false on the live server (hides internal error details)

    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'uniprint',
        'user' => 'root',
        'pass' => '',
    ],

    // Secret used to sign JSON Web Tokens. CHANGE THIS on the live server (any long random string).
    'jwt_secret'   => 'change-me-to-a-long-random-string-uniprint-dev-only',
    'jwt_ttl_days' => 7,

    'uploads' => [
        'max_mb' => 25,
    ],

    // ---- External API 1: Brevo transactional email (https://app.brevo.com) ----
    // Leave api_key empty to skip sending (emails are still logged as "skipped").
    'brevo' => [
        'api_key'      => '',
        'sender_email' => '',                 // must be a sender you verified in Brevo
        'sender_name'  => 'UniPrint Services',
    ],

    // ---- External API 2: Google Identity Services ("Sign in with Google") ----
    // Leave empty to hide the Google button.
    'google' => [
        'client_id' => '',
    ],

    // ---- External API 3: goQR.me QR code API (no key needed) ----
    'qr' => [
        'endpoint' => 'https://api.qrserver.com/v1/create-qr-code/',
    ],

    // ---- GCash payments are SIMULATED (practice e-wallet page, no real money) ----
    'payments' => [
        'min_online_amount' => 20.00,          // smallest order that can be paid by GCash
    ],

    // Path to a CA bundle for HTTPS calls. XAMPP on Windows often needs this.
    // Leave null to auto-detect XAMPP's bundle.
    'ca_bundle' => null,
];
