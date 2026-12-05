<?php
/**
 * Scheduled cleanup (optional; the API also runs it while the site is in use).
 * Run: php cron.php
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
