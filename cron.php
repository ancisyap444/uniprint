<?php
/**
 * Scheduled cleanup + email outbox, one pass (optional; the API also runs it while the site is in use).
 * Run: php cron.php        For a long-running worker use: php worker.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {   // never runnable from a browser
    http_response_code(404);
    exit;
}

require __DIR__ . '/src/bootstrap.php';

$result = UniPrint\Services\Maintenance::run();
$result['emails'] = UniPrint\Services\EmailQueue::work(100);
echo date('Y-m-d H:i:s') . ' ' . json_encode($result) . PHP_EOL;
