<?php
declare(strict_types=1);

namespace UniPrint\Controllers;

use UniPrint\Core\ApiException;
use UniPrint\Core\Database;
use UniPrint\Core\Request;
use UniPrint\Core\Response;
use UniPrint\Core\Validator;
use UniPrint\Services\Jobs;
use UniPrint\Services\Queue;

/** Staff console endpoints. Staff only see their own station; admins pick one with ?station_id=. */
final class StaffController
{
    /** GET /api/staff/queue */
    public function queue(Request $r): array
    {
        $stationId = $this->stationId($r);
        $station = Database::one('SELECT * FROM stations WHERE id = ?', [$stationId]);
        if (!$station) {
            throw ApiException::notFound('Station not found.');
        }

        $order = array_column(Queue::ordered($stationId), 'id');
        $rows = Database::all(
            "SELECT j.ref FROM print_jobs j
              WHERE j.station_id = ?
                AND (j.status IN ('queued','printing','ready','pending_payment')
                     OR (j.status IN ('claimed','cancelled','unclaimed') AND j.updated_at > NOW() - INTERVAL 12 HOUR))
              ORDER BY j.id ASC",
            [$stationId]
        );
        $columns = ['pending_payment' => [], 'queued' => [], 'printing' => [], 'ready' => [], 'done' => []];
        foreach ($rows as $row) {
            $job = Jobs::find($row['ref']);
            $item = Jobs::present($job);
            $item['customer'] = ['name' => $job['customer_name'], 'student_no' => $job['student_no']];
            $item['queue_position'] = ($p = array_search((int) $job['id'], $order, true)) === false ? null : $p + 1;
            $key = in_array($job['status'], ['claimed', 'cancelled', 'unclaimed'], true) ? 'done' : $job['status'];
            $columns[$key][] = $item;
        }
        usort($columns['queued'], fn ($a, $b) => $a['queue_position'] <=> $b['queue_position']);
        usort($columns['done'], fn ($a, $b) => strcmp((string) $b['timestamps']['claimed_at'], (string) $a['timestamps']['claimed_at']));

        $today = Database::one(
            "SELECT COUNT(*) AS jobs, COALESCE(SUM(amount),0) AS revenue, COALESCE(SUM(sides),0) AS sides
               FROM sales_ledger WHERE station_id = ? AND DATE(created_at) = CURDATE() AND entry_type = 'sale'",
            [$stationId]
        );
        $inventory = Database::all(
            'SELECT id, sku, name, kind, unit, quantity, reorder_level FROM inventory_items WHERE station_id = ? ORDER BY kind, name',
            [$stationId]
        );

        return [
            'station' => CatalogController::presentStation($station),
            'columns' => $columns,
            'today' => ['jobs' => (int) $today['jobs'], 'revenue' => (float) $today['revenue'], 'sides' => (int) $today['sides']],
            'inventory' => $inventory,
        ];
    }

    /** PATCH /api/staff/jobs/{ref}/status { status: printing|ready|cancelled|unclaimed, reason? } */
    public function updateStatus(Request $r): array
    {
        $d = Validator::check($r->body(), [
            'status' => 'required|in:printing,ready,cancelled,unclaimed',
            'reason' => 'string|max:200',
        ]);
        $job = $this->stationJob($r, (string) $r->params['ref']);
        if ($d['status'] === 'cancelled' && empty($d['reason'])) {
            throw ApiException::validation(['reason' => 'Tell the student why the job is being cancelled.']);
        }
        $fresh = Jobs::transition($job, $d['status'], $r->userId(), ['reason' => $d['reason'] ?? null]);
        return ['job' => Jobs::present($fresh)];
    }

    /** GET /api/staff/jobs/{ref}/file — stream the document so staff can print it. */
    public function file(Request $r): Response
    {
        $job = $this->stationJob($r, (string) $r->params['ref']);
        $file = Database::one('SELECT * FROM files WHERE id = ?', [$job['file_id']]);
        $path = UNIPRINT_ROOT . '/storage/uploads/' . $file['stored_name'];
        if ($file['deleted_at'] !== null || !is_file($path)) {
            throw new ApiException(410, 'file_deleted', 'This file has been deleted for privacy.');
        }
        return Response::file($path, $file['mime'], $file['original_name']);
    }

    /** POST /api/staff/scan { code } or { ref, pin } — look up a job before handing it over. */
    public function scan(Request $r): array
    {
        $job = $this->resolvePickup($r);
        $out = Jobs::present($job);
        $out['customer'] = ['name' => $job['customer_name'], 'student_no' => $job['student_no']];
        $out['amount_to_collect'] = $job['payment_status'] === 'paid' ? 0.0 : (float) $job['amount'];
        $out['can_claim'] = in_array($job['status'], ['ready', 'unclaimed'], true);
        return ['job' => $out];
    }

    /** POST /api/staff/claim { code } or { ref, pin } — hand over the print (cash is collected now). */
    public function claim(Request $r): array
    {
        $job = $this->resolvePickup($r);
        if (!in_array($job['status'], ['ready', 'unclaimed'], true)) {
            throw ApiException::conflict('This job is "' . Jobs::LABELS[$job['status']] . '" and cannot be claimed yet.');
        }
        $fresh = Jobs::transition($job, 'claimed', $r->userId());
        return ['job' => Jobs::present($fresh)];
    }

    /** PATCH /api/staff/station { status, status_note } — e.g. "out_of_paper". Students see it instantly. */
    public function updateStation(Request $r): array
    {
        $d = Validator::check($r->body(), [
            'status' => 'required|in:open,closed,out_of_paper,maintenance',
            'status_note' => 'string|max:160',
        ]);
        $stationId = $this->stationId($r);
        $before = Database::one('SELECT * FROM stations WHERE id = ?', [$stationId]);
        $changes = ['status' => $d['status'], 'status_note' => $d['status_note'] ?? null];
        Database::update('stations', $changes, 'id = ?', [$stationId]);
        AdminController::stationChanged($before, $changes);
        return ['station' => CatalogController::presentStation(Database::one('SELECT * FROM stations WHERE id = ?', [$stationId]))];
    }

    // ---------------------------------------------------------------

    private function stationId(Request $r): int
    {
        if ($r->role() === 'admin') {
            $id = (int) ($r->query['station_id'] ?? $r->body()['station_id'] ?? 0);
            return $id ?: (int) Database::value('SELECT MIN(id) FROM stations');
        }
        $id = (int) Database::value('SELECT station_id FROM users WHERE id = ?', [$r->userId()]);
        if (!$id) {
            throw ApiException::forbidden('Your staff account is not assigned to a station. Ask an admin.');
        }
        return $id;
    }

    private function stationJob(Request $r, string $ref): array
    {
        $job = Jobs::find($ref);
        if (!$job) {
            throw ApiException::notFound('No print job with that reference.');
        }
        if ($r->role() !== 'admin' && (int) $job['station_id'] !== $this->stationId($r)) {
            throw ApiException::forbidden('This job belongs to another station (' . $job['station_name'] . ').');
        }
        return $job;
    }

    /** Accepts the QR text "UNIPRINT:<ref>:<token>" or a ref + 4-digit PIN. */
    private function resolvePickup(Request $r): array
    {
        $b = $r->body();
        $code = trim((string) ($b['code'] ?? ''));
        if ($code !== '') {
            if (!preg_match('/^UNIPRINT:(UP-[A-Z0-9]{6}):([a-f0-9]{16})$/', $code, $m)) {
                throw ApiException::validation(['code' => 'This is not a UniPrint pickup QR code.']);
            }
            $job = $this->stationJob($r, $m[1]);
            if (!hash_equals($job['pickup_token'], $m[2])) {
                throw ApiException::validation(['code' => 'This QR code is not valid for that job.']);
            }
            return $job;
        }
        $d = Validator::check($b, [
            'ref' => 'required|string|regex:/^UP-[A-Z0-9]{6}$/',
            'pin' => 'required|string|regex:/^\d{4}$/',
        ]);
        $job = $this->stationJob($r, strtoupper($d['ref']));
        if (!hash_equals($job['pickup_pin'], $d['pin'])) {
            throw ApiException::validation(['pin' => 'Wrong PIN for this job.']);
        }
        return $job;
    }
}
