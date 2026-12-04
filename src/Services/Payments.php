<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\Config;
use UniPrint\Core\Database;

/**
 * GCash payments (SIMULATED: no real money moves).
 *
 * The student is sent to a practice e-wallet page (/app/pay.html). That page calls
 *   POST /api/jobs/{ref}/simulate-payment { action: "pay" | "fail" }
 * and a successful payment moves the job from "pending_payment" to "queued".
 *
 * Cash payments do not go through this class: they are marked paid when the job is claimed.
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
