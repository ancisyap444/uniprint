<?php
/**
 * Scheduled maintenance (optional). The API already runs this automatically at most once a minute
 * while people use the site; a cron job just keeps it going when nobody is online.
 *
 *   - cancels GCash jobs left unpaid for 30 minutes
 *   - marks jobs not picked up after 3 days as "unclaimed"
 *   - deletes uploaded files 24 hours after a job is finished (privacy)
 *
 * Run:   C:\xampp\php\php.exe cron.php
 * Linux: * / 5 * * * * php /path/to/uniprint/cron.php      (every 5 minutes, without the spaces around /)
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {   // never runnable from a browser
    http_response_code(404);
    exit;
}

require __DIR__ . '/src/bootstrap.php';

$result = UniPrint\Services\Maintenance::run();
UniPrint\Services\Notifier::flush();
echo date('Y-m-d H:i:s') . ' ' . json_encode($result) . PHP_EOL;
