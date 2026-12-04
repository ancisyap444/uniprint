<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\Database;

/**
 * Queue order and estimated waiting time for a station.
 *
 * Order: jobs already printing first, then RUSH jobs, then everyone else by the time
 * they entered the queue (first come, first served).
 * ETA:   for each job ahead (and the job itself):  sides / printer pages-per-minute + 1 min handling.
 */
final class Queue
{
    public const ACTIVE = ['queued', 'printing'];
    private const HANDLING_MINUTES = 1.0;

    public static function ordered(int $stationId): array
    {
        return Database::all(
            "SELECT id, ref, status, rush, total_sides, queued_at
               FROM print_jobs
              WHERE station_id = ? AND status IN ('queued','printing')
              ORDER BY (status = 'printing') DESC, rush DESC, queued_at ASC, id ASC",
            [$stationId]
        );
    }

    /** Returns ['position' => int|null, 'jobs_ahead' => int, 'eta_minutes' => int|null]. */
    public static function positionOf(array $job, int $pagesPerMinute): array
    {
        if (!in_array($job['status'], self::ACTIVE, true)) {
            return ['position' => null, 'jobs_ahead' => 0, 'eta_minutes' => null];
        }
        $minutes = 0.0;
        $position = 0;
        foreach (self::ordered((int) $job['station_id']) as $i => $row) {
            $minutes += self::jobMinutes((int) $row['total_sides'], $pagesPerMinute);
            if ((int) $row['id'] === (int) $job['id']) {
                $position = $i + 1;
                break;
            }
        }
        return [
            'position'    => $position ?: null,
            'jobs_ahead'  => max(0, $position - 1),
            'eta_minutes' => $position ? (int) ceil($minutes) : null,
        ];
    }

    /** Load of a station for the station picker: jobs waiting and minutes until a NEW job would be done. */
    public static function stationLoad(int $stationId, int $pagesPerMinute): array
    {
        $jobs = self::ordered($stationId);
        $minutes = 0.0;
        foreach ($jobs as $row) {
            $minutes += self::jobMinutes((int) $row['total_sides'], $pagesPerMinute);
        }
        return ['jobs_in_queue' => count($jobs), 'wait_minutes' => (int) ceil($minutes)];
    }

    private static function jobMinutes(int $sides, int $ppm): float
    {
        return $sides / max(1, $ppm) + self::HANDLING_MINUTES;
    }
}
