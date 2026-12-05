<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\Config;
use UniPrint\Core\Database;

/**
 * Simulated GCash (no real money): pay.html calls POST /api/jobs/{ref}/simulate-payment.
 * Cash jobs are marked paid when they are claimed.
 */
final class Payments
{
    /** Starts a checkout and returns the URL the browser should open. */
    public static function startCheckout(array $job): array
    {
        $appUrl = rtrim((string) Config::get('app_url'), '/');
        $ref = 'SIM-' . strtoupper(bin2hex(random_bytes(4)));
        Database::update('print_jobs', ['payment_ref' => $ref], 'id = ?', [$job['id']]);
        return ['checkout_url' => "$appUrl/app/pay.html?ref=" . urlencode($job['ref'])];
    }

    /** Refund a paid GCash job. Simulated payments are always returned in full. */
    public static function refund(array $job, string $reason): bool
    {
        return true;
    }
}
