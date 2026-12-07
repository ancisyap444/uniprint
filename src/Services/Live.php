<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\Database;

/**
 * Live updates. Writers publish small events to channels in the live_events table
 * (inside their own transaction, so a rolled-back change never announces itself).
 * The Server-Sent Events endpoint (StreamController) reads new rows and pushes them to browsers.
 *
 * Channels: job:<ref> (one job), station:<id> (a staff queue board), user:<id> (notifications).
 */
final class Live
{
    public static function publish(string $channel, string $type, array $payload = []): void
    {
        Database::insert('live_events', [
            'channel' => $channel,
            'type' => $type,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    /** A job changed: tell the student's tracker and the station's queue board. */
    public static function jobChanged(array $job, string $status): void
    {
        $payload = ['ref' => $job['ref'], 'status' => $status];
        self::publish('job:' . $job['ref'], 'job.updated', $payload);
        self::publish('station:' . $job['station_id'], 'queue.updated', $payload);
    }

    public static function latestId(): int
    {
        return (int) Database::value('SELECT COALESCE(MAX(id), 0) FROM live_events');
    }

    /** Events on $channels with id > $afterId, oldest first. */
    public static function since(array $channels, int $afterId, int $limit = 100): array
    {
        if (!$channels) {
            return [];
        }
        $in = implode(',', array_fill(0, count($channels), '?'));
        return Database::all(
            "SELECT id, channel, type, payload, created_at FROM live_events
              WHERE id > ? AND channel IN ($in) ORDER BY id LIMIT " . max(1, $limit),
            [$afterId, ...$channels]
        );
    }
}
