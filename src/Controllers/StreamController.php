<?php
declare(strict_types=1);

namespace UniPrint\Controllers;

use UniPrint\Core\ApiException;
use UniPrint\Core\Database;
use UniPrint\Core\Request;
use UniPrint\Core\Response;
use UniPrint\Services\Live;

/**
 * GET /api/stream?channels=job:UP-7F3K2Q,user:15 — Server-Sent Events (text/event-stream).
 *
 * The browser keeps one EventSource open; the server pushes an event the moment a job,
 * a queue board or a notification changes, instead of the page asking every 5 seconds.
 *
 * How long one connection stays open depends on the server:
 *  - Apache / PHP-FPM / Docker: up to 25 s, checking for new events every second, then the
 *    browser reconnects by itself (Last-Event-ID makes sure nothing is missed).
 *  - PHP's built-in dev server (php -S) handles ONE request at a time, so an open stream would
 *    freeze the whole site. There it answers right away and asks the browser to reconnect in 3 s.
 */
final class StreamController
{
    private const MAX_CHANNELS = 5;
    private const HOLD_SECONDS = 25;

    public function stream(Request $r): Response
    {
        $channels = $this->authorizedChannels($r);
        $lastId = (int) ($r->header('last-event-id') ?? $r->query['last_event_id'] ?? 0);
        if ($lastId <= 0) {
            $lastId = Live::latestId();   // a new connection starts from "now"
        }
        $short = PHP_SAPI === 'cli-server';
        Database::pdo();   // connect before streaming so errors still become JSON

        return Response::stream(function () use ($channels, $lastId, $short) {
            @set_time_limit(self::HOLD_SECONDS + 15);
            @ini_set('zlib.output_compression', '0');
            if (function_exists('apache_setenv')) {
                @apache_setenv('no-gzip', '1');   // mod_deflate would hold events back until the stream ends
            }
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            $send = function (string $text) {
                echo $text;
                flush();
            };

            $send('retry: ' . ($short ? 3000 : 1500) . "\n");
            // "hello" carries the current position, so a reconnect resumes from here.
            $send("id: $lastId\nevent: hello\ndata: " . json_encode(['channels' => $channels, 'mode' => $short ? 'short' : 'stream']) . "\n\n");

            $deadline = time() + ($short ? 0 : self::HOLD_SECONDS);
            $lastBeat = time();
            do {
                foreach (Live::since($channels, $lastId) as $e) {
                    $lastId = (int) $e['id'];
                    $data = json_encode(['channel' => $e['channel'], 'at' => $e['created_at']] + (json_decode($e['payload'], true) ?: []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $send("id: $lastId\nevent: {$e['type']}\ndata: $data\n\n");
                }
                if (time() >= $deadline || connection_aborted()) {
                    break;
                }
                if (time() - $lastBeat >= 10) {
                    $send(": keep-alive\n\n");   // comment line: keeps proxies from closing an idle connection
                    $lastBeat = time();
                }
                usleep(1_000_000);
            } while (true);
        }, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',   // nginx: do not buffer
        ]);
    }

    /** Only channels this user may listen to: their own notifications, their jobs, their station. */
    private function authorizedChannels(Request $r): array
    {
        $requested = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($r->query['channels'] ?? ''))))));
        if (!$requested) {
            throw ApiException::validation(['channels' => 'Give at least one channel, e.g. channels=user:15,job:UP-7F3K2Q']);
        }
        if (count($requested) > self::MAX_CHANNELS) {
            throw ApiException::validation(['channels' => 'At most ' . self::MAX_CHANNELS . ' channels per stream.']);
        }
        $role = $r->role();
        $staffStation = $role === 'staff' ? (int) Database::value('SELECT station_id FROM users WHERE id = ?', [$r->userId()]) : null;

        foreach ($requested as $ch) {
            if (!preg_match('/^(user|job|station):([A-Za-z0-9\-]{1,20})$/', $ch, $m)) {
                throw ApiException::validation(['channels' => "Unknown channel \"$ch\"."]);
            }
            [, $kind, $id] = $m;
            $allowed = match ($kind) {
                'user' => (int) $id === $r->userId(),
                'station' => $role === 'admin' || ($role === 'staff' && (int) $id === $staffStation),
                'job' => $this->canWatchJob($r, $id, $role, $staffStation),
            };
            if (!$allowed) {
                throw ApiException::forbidden("You cannot listen to $ch.");
            }
        }
        return $requested;
    }

    private function canWatchJob(Request $r, string $ref, string $role, ?int $staffStation): bool
    {
        $job = Database::one('SELECT user_id, station_id FROM print_jobs WHERE ref = ?', [$ref]);
        if ($job === null) {
            return false;
        }
        return $role === 'admin'
            || ($role === 'student' && (int) $job['user_id'] === $r->userId())
            || ($role === 'staff' && (int) $job['station_id'] === $staffStation);
    }
}
