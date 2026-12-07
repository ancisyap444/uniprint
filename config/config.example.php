<?php
/**
 * Config template. Copy it to config/config.php and put your real keys there
 * (config.php is git-ignored and blocked from the web).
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

    // Sign-in sessions. The browser keeps both tokens in httpOnly cookies (JavaScript cannot read them):
    // a short-lived access token (JWT) and a long-lived refresh token that is rotated on every use.
    'auth' => [
        'access_minutes' => 15,
        'refresh_days'   => 30,
    ],

    // Email outbox. Emails are queued in the database and sent with retries by worker.php.
    // drain_after_response: also send due emails at the end of API requests, for hosts where
    // you cannot run a worker (shared hosting, the local php -S server). Docker turns this off.
    'queue' => [
        'drain_after_response' => true,
        'max_attempts'         => 5,
    ],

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
