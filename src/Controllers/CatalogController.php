<?php
declare(strict_types=1);

namespace UniPrint\Controllers;

use UniPrint\Core\Config;
use UniPrint\Core\Database;
use UniPrint\Core\Request;
use UniPrint\Core\Validator;
use UniPrint\Services\Pricing;
use UniPrint\Services\Queue;
use UniPrint\Services\StationAdvisor;

/** Public endpoints: health, config, stations, pricing, quotes, campus eco stats. */
final class CatalogController
{
    /** GET /api/health — quick check that the API and database are up. */
    public function health(Request $r): array
    {
        $dbOk = true;
        try {
            Database::value('SELECT 1');
        } catch (\Throwable) {
            $dbOk = false;
        }
        return ['status' => $dbOk ? 'ok' : 'degraded', 'database' => $dbOk ? 'connected' : 'unreachable', 'time' => date('c')];
    }

    /** GET /api/config — public settings the frontend needs (never secrets). */
    public function config(Request $r): array
    {
        return [
            'app_name' => Config::get('app_name'),
            'google_client_id' => Config::get('google.client_id') ?: null,
            'min_online_amount' => (float) Config::get('payments.min_online_amount', 20),
            'max_upload_mb' => (int) Config::get('uploads.max_mb', 25),
        ];
    }

    /** GET /api/stations — every station with live queue length and waiting time. */
    public function stations(Request $r): array
    {
        $rows = Database::all('SELECT * FROM stations ORDER BY id');
        return ['stations' => array_map(fn ($s) => self::presentStation($s), $rows)];
    }

    public static function presentStation(array $s): array
    {
        $load = Queue::stationLoad((int) $s['id'], (int) $s['pages_per_minute']);
        return [
            'id' => (int) $s['id'],
            'code' => $s['code'],
            'name' => $s['name'],
            'location' => $s['location'],
            'status' => $s['status'],
            'status_note' => $s['status_note'],
            'accepting_jobs' => $s['status'] === 'open',
            'color_capable' => (bool) $s['color_capable'],
            'pages_per_minute' => (int) $s['pages_per_minute'],
            'hours' => substr($s['opens_at'], 0, 5) . '–' . substr($s['closes_at'], 0, 5),
            'jobs_in_queue' => $load['jobs_in_queue'],
            'wait_minutes' => $load['wait_minutes'],
        ];
    }

    /** GET /api/pricing — price per side and extra fees. */
    public function pricing(Request $r): array
    {
        return ['rates' => Pricing::rates(), 'fees' => Pricing::fees()];
    }

    /** POST /api/quotes — calculate a price WITHOUT creating a job (used by the live price box). */
    public function quote(Request $r): array
    {
        $quote = Pricing::quote($this->jobOptions($r));
        unset($quote['pages']);
        return ['quote' => $quote];
    }

    /**
     * POST /api/stations/recommend — same body as /api/quotes. Ranks the stations for this job:
     * when it would be ready at each one, and which can actually print it (color, stock, status).
     */
    public function recommend(Request $r): array
    {
        $d = $this->jobOptions($r);
        $quote = Pricing::quote($d);
        $need = [
            'total_sides' => $quote['total_sides'],
            'total_sheets' => $quote['total_sheets'],
            'color_pages' => $quote['color_pages'],
            'bw_pages' => $quote['bw_pages'],
            'copies' => $quote['copies'],
            'paper_size' => $d['paper_size'] ?? 'A4',
            'rush' => (bool) ($d['rush'] ?? false),
        ];
        return ['need' => $need] + StationAdvisor::recommend($need);
    }

    /** Validated print options shared by /api/quotes and /api/stations/recommend. */
    private function jobOptions(Request $r): array
    {
        $body = $r->body();
        $d = Validator::check($body, [
            'page_count' => 'required|int|min:1|max:2000',
            'page_range' => 'string|max:100',
            'copies'     => 'int|min:1|max:50',
            'paper_size' => 'in:A4,Letter,Legal',
            'color_mode' => 'in:bw,color,auto',
            'duplex'     => 'bool',
            'binding'    => 'in:none,staple,spiral',
            'rush'       => 'bool',
        ]);
        $d['detected_color_pages'] = is_array($body['detected_color_pages'] ?? null) ? $body['detected_color_pages'] : [];
        return $d;
    }

    /** GET /api/stats/eco — campus-wide sustainability counter. */
    public function eco(Request $r): array
    {
        $row = Database::one(
            "SELECT COUNT(*) AS jobs, COALESCE(SUM(total_sides),0) AS sides, COALESCE(SUM(total_sheets),0) AS sheets
               FROM print_jobs WHERE status IN ('claimed','ready','printing','unclaimed')"
        );
        $saved = (int) $row['sides'] - (int) $row['sheets'];
        return [
            'jobs_printed' => (int) $row['jobs'],
            'pages_printed' => (int) $row['sides'],
            'sheets_used' => (int) $row['sheets'],
            'sheets_saved_by_duplex' => $saved,
            // ~8,333 sheets of office paper come from one tree (common estimate)
            'trees_saved' => round($saved / 8333, 3),
        ];
    }
}
