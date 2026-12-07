<?php
declare(strict_types=1);

namespace UniPrint\Services;

use DateTimeImmutable;
use UniPrint\Core\Database;

/**
 * Smart station picker: "where will THIS job be ready soonest?"
 *
 * For every station it estimates when the job would be ready, using the live queue
 * (a rush job skips the queued non-rush jobs), the printer's speed and opening hours,
 * then checks that the station can actually print it (open, color support, enough paper
 * and toner) and ranks the stations. rank() is pure, so it is unit-tested without a database.
 */
final class StationAdvisor
{
    /** Extra minutes added to the score when this job would push a supply below its reorder level. */
    private const LOW_STOCK_PENALTY = 5;

    /** Gathers live data from the database and ranks the stations for $need (a Pricing::quote result). */
    public static function recommend(array $need, ?DateTimeImmutable $now = null): array
    {
        $stations = [];
        foreach (Database::all('SELECT * FROM stations ORDER BY id') as $s) {
            $stock = [];
            foreach (Database::all('SELECT kind, paper_size, toner_color, quantity, reorder_level FROM inventory_items WHERE station_id = ?', [$s['id']]) as $i) {
                $key = $i['kind'] === 'paper' ? 'paper:' . $i['paper_size'] : 'toner:' . $i['toner_color'];
                $stock[$key] = ['quantity' => (int) $i['quantity'], 'reorder_level' => (int) $i['reorder_level']];
            }
            $stations[] = [
                'id' => (int) $s['id'],
                'name' => $s['name'],
                'status' => $s['status'],
                'color_capable' => (bool) $s['color_capable'],
                'pages_per_minute' => (int) $s['pages_per_minute'],
                'opens_at' => substr($s['opens_at'], 0, 5),
                'closes_at' => substr($s['closes_at'], 0, 5),
                'queue' => array_map(fn ($q) => ['status' => $q['status'], 'rush' => (bool) $q['rush'], 'total_sides' => (int) $q['total_sides']], Queue::ordered((int) $s['id'])),
                'stock' => $stock,
            ];
        }
        return self::rank($stations, $need, $now ?? new DateTimeImmutable());
    }

    /**
     * @param array $need  total_sides, total_sheets, color_pages, bw_pages, copies, paper_size, rush
     * @return array{recommended_id: ?int, stations: array}
     */
    public static function rank(array $stations, array $need, DateTimeImmutable $now): array
    {
        $copies = max(1, (int) ($need['copies'] ?? 1));
        $needsColor = (int) ($need['color_pages'] ?? 0) > 0;
        $paperKey = 'paper:' . ($need['paper_size'] ?? 'A4');
        $usage = [
            $paperKey => ['qty' => (int) ($need['total_sheets'] ?? 0), 'label' => ($need['paper_size'] ?? 'A4') . ' paper'],
            'toner:bw' => ['qty' => (int) ($need['bw_pages'] ?? 0) * $copies, 'label' => 'black toner'],
            'toner:color' => ['qty' => (int) ($need['color_pages'] ?? 0) * $copies, 'label' => 'color ink'],
        ];

        $out = [];
        foreach ($stations as $s) {
            $blockers = [];
            $notes = [];
            $penalty = 0;

            if ($s['status'] !== 'open') {
                $blockers[] = 'Not taking jobs (' . str_replace('_', ' ', $s['status']) . ')';
            }
            if ($needsColor && !$s['color_capable']) {
                $blockers[] = 'Prints black & white only';
            }
            foreach ($usage as $key => $u) {
                if ($u['qty'] <= 0 || !isset($s['stock'][$key])) {
                    continue;   // not needed, or not tracked at this station
                }
                $left = $s['stock'][$key]['quantity'] - $u['qty'];
                if ($left < 0) {
                    $blockers[] = "Not enough {$u['label']}";
                } elseif ($left < $s['stock'][$key]['reorder_level']) {
                    $penalty += self::LOW_STOCK_PENALTY;
                    $notes[] = "Low on {$u['label']}";
                }
            }

            // Wait in line: a rush job only waits for what is printing and other rush jobs.
            $ppm = max(1, $s['pages_per_minute']);
            $ahead = array_filter($s['queue'], fn ($q) => !($need['rush'] ?? false) || $q['status'] === 'printing' || $q['rush']);
            $waitMinutes = array_sum(array_map(fn ($q) => Queue::jobMinutes($q['total_sides'], $ppm), $ahead));
            $ownMinutes = Queue::jobMinutes((int) ($need['total_sides'] ?? 0), $ppm);

            // Closed right now? The job starts when the station opens.
            [$openAt, $closeAt] = [self::at($now, $s['opens_at']), self::at($now, $s['closes_at'])];
            $startDelay = 0;
            if ($now < $openAt) {
                $startDelay = ($openAt->getTimestamp() - $now->getTimestamp()) / 60;
                $notes[] = "Opens at {$s['opens_at']}";
            } elseif ($now >= $closeAt) {
                $startDelay = ($openAt->modify('+1 day')->getTimestamp() - $now->getTimestamp()) / 60;
                $notes[] = "Closed now, opens {$s['opens_at']} tomorrow";
            }
            $readyIn = (int) ceil($startDelay + $waitMinutes + $ownMinutes);
            $readyBy = $now->modify("+$readyIn minutes");
            if ($startDelay === 0 && $readyBy > $closeAt) {
                $notes[] = "Might not finish before closing ({$s['closes_at']})";
                $penalty += 30;
            }

            $out[] = [
                'id' => $s['id'],
                'name' => $s['name'],
                'eligible' => !$blockers,
                'ready_in_minutes' => $readyIn,
                'ready_by' => $readyBy->format('H:i'),
                'jobs_ahead' => count($ahead),
                'score' => $readyIn + $penalty,
                'blockers' => $blockers,
                'notes' => $notes,
                'reasons' => [],
                'badges' => [],
            ];
        }

        // Best first: eligible stations by score, then the rest.
        usort($out, fn ($a, $b) => [$b['eligible'], $a['score'], $a['id']] <=> [$a['eligible'], $b['score'], $b['id']]);
        $eligible = array_values(array_filter($out, fn ($s) => $s['eligible']));
        $best = $eligible[0] ?? null;

        if ($best !== null) {
            $fastest = min(array_column($eligible, 'ready_in_minutes'));
            foreach ($out as &$s) {
                if (!$s['eligible']) {
                    continue;
                }
                if ($s['ready_in_minutes'] === $fastest) {
                    $s['badges'][] = 'fastest';
                }
                if ($s['jobs_ahead'] === 0) {
                    $s['reasons'][] = 'No line right now';
                } else {
                    $s['reasons'][] = $s['jobs_ahead'] . ' ' . ($s['jobs_ahead'] === 1 ? 'job' : 'jobs') . ' ahead';
                }
            }
            unset($s);
            $out[0]['badges'][] = 'recommended';
            $runnerUp = $eligible[1] ?? null;
            if ($runnerUp !== null && $runnerUp['ready_in_minutes'] > $best['ready_in_minutes']) {
                array_unshift($out[0]['reasons'], sprintf('%d min faster than %s', $runnerUp['ready_in_minutes'] - $best['ready_in_minutes'], $runnerUp['name']));
            }
        }

        return ['recommended_id' => $best['id'] ?? null, 'stations' => $out];
    }

    private static function at(DateTimeImmutable $day, string $hhmm): DateTimeImmutable
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));
        return $day->setTime($h, $m);
    }
}
