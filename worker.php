<?php
/**
 * Background worker: sends queued emails (with retries) and runs the scheduled cleanup.
 *   php worker.php          run until stopped (Ctrl+C); Docker runs this as the "worker" service
 *   php worker.php --once   one pass, then exit
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {   // never runnable from a browser
    http_response_code(404);
    exit;
}

require __DIR__ . '/src/bootstrap.php';

use UniPrint\Services\EmailQueue;
use UniPrint\Services\Maintenance;

$once = in_array('--once', $argv, true);
$log = fn (string $msg) => fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] $msg" . PHP_EOL);
$log('UniPrint worker started' . ($once ? ' (one pass)' : ''));

$running = true;
if (function_exists('pcntl_signal')) {   // stop cleanly on docker stop / Ctrl+C (Linux)
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, function () use (&$running) { $running = false; });
    pcntl_signal(SIGINT, function () use (&$running) { $running = false; });
}

$lastMaintenance = 0;
do {
    try {
        $r = EmailQueue::work(50);
        if (array_sum($r) > 0) {
            $log('emails ' . json_encode($r));
        }
        if (time() - $lastMaintenance >= 60) {
            $m = Maintenance::run();
            $lastMaintenance = time();
            if (array_sum($m) > 0) {
                $log('maintenance ' . json_encode($m));
            }
        }
    } catch (\Throwable $e) {
        // Usually the database is restarting. Wait and try again instead of dying.
        $log('error: ' . $e->getMessage());
        \UniPrint\Core\Database::reset();
        sleep(5);
    }
    if (!$once && $running) {
        sleep(2);
    }
} while (!$once && $running);

$log('worker stopped');
