<?php
declare(strict_types=1);

namespace UniPrint\Controllers;

use UniPrint\Core\ApiException;
use UniPrint\Core\Config;
use UniPrint\Core\Database;
use UniPrint\Core\Request;
use UniPrint\Core\Response;
use UniPrint\Core\Validator;
use UniPrint\Services\Jobs;
use UniPrint\Services\Payments;
use UniPrint\Services\Pricing;
use UniPrint\Services\QrService;
use UniPrint\Services\Queue;

/** /api/jobs/* — students create, track, pay for, cancel and re-print their jobs. */
final class JobController
{
    private const REF_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O/1/I to avoid confusion

    /** POST /api/jobs — submit a print job. 201 { job, next } */
    public function create(Request $r): Response
    {
        $body = $r->body();
        $d = Validator::check($body, [
            'file_id'        => 'required|int|min:1',
            'station_id'     => 'required|int|min:1',
            'title'          => 'string|max:200',
            'page_range'     => 'string|max:100',
            'copies'         => 'int|min:1|max:50',
            'paper_size'     => 'in:A4,Letter,Legal',
            'color_mode'     => 'in:bw,color,auto',
            'duplex'         => 'bool',
            'binding'        => 'in:none,staple,spiral',
            'rush'           => 'bool',
            'payment_method' => 'required|in:cash,gcash',
            'notes'          => 'string|max:300',
        ]);
        $detected = is_array($body['detected_color_pages'] ?? null) ? array_slice($body['detected_color_pages'], 0, 2000) : [];

        $file = Database::one('SELECT * FROM files WHERE id = ? AND user_id = ?', [$d['file_id'], $r->userId()]);
        if (!$file) {
            throw ApiException::validation(['file_id' => 'Upload the file first (POST /api/files) and use the id it returns.']);
        }
        if ($file['deleted_at'] !== null) {
            throw ApiException::conflict('This file was already deleted for privacy. Please upload it again.');
        }

        $job = $this->createFromOptions($r->userId(), $file, $d, $detected);
        return Response::created($job);
    }

    /** Shared by create() and reprint(). */
    private function createFromOptions(int $userId, array $file, array $d, array $detected): array
    {
        $station = Database::one('SELECT * FROM stations WHERE id = ?', [$d['station_id']]);
        if (!$station) {
            throw ApiException::validation(['station_id' => 'Choose a valid print station.']);
        }
        if ($station['status'] !== 'open') {
            $why = str_replace('_', ' ', $station['status']);
            throw ApiException::conflict("{$station['name']} is not accepting jobs right now ($why). Please choose another station.");
        }
        $mode = $d['color_mode'] ?? 'bw';
        if ($mode !== 'bw' && !(int) $station['color_capable']) {
            throw ApiException::validation(['color_mode' => "{$station['name']} prints black & white only. Choose B&W or another station."]);
        }

        $options = [
            'page_count' => (int) $file['page_count'],
            'page_range' => $d['page_range'] ?? null,
            'detected_color_pages' => $detected,
            'copies' => $d['copies'] ?? 1,
            'paper_size' => $d['paper_size'] ?? 'A4',
            'color_mode' => $mode,
            'duplex' => $d['duplex'] ?? false,
            'binding' => $d['binding'] ?? 'none',
            'rush' => $d['rush'] ?? false,
        ];
        $quote = Pricing::quote($options);   // the SERVER decides the price

        $method = $d['payment_method'];
        $minOnline = (float) Config::get('payments.min_online_amount', 20);
        if ($method === 'gcash' && $quote['amount'] < $minOnline) {
            throw ApiException::validation(['payment_method' => 'GCash is available for orders of ₱' . number_format($minOnline, 2) . ' or more. Choose cash on pickup.']);
        }

        $jobId = Database::transaction(function () use ($userId, $file, $station, $options, $quote, $method, $d) {
            $id = Database::insert('print_jobs', [
                'ref' => $this->newRef(),
                'user_id' => $userId,
                'station_id' => $station['id'],
                'file_id' => $file['id'],
                'title' => $d['title'] ?? $file['original_name'],
                'page_range' => ($options['page_range'] ?? '') !== '' ? $options['page_range'] : null,
                'pages_selected' => $quote['pages_selected'],
                'color_pages' => $quote['color_pages'],
                'bw_pages' => $quote['bw_pages'],
                'detected_color_pages' => json_encode($quote['color_page_numbers']),
                'copies' => $quote['copies'],
                'paper_size' => $options['paper_size'],
                'color_mode' => $options['color_mode'],
                'duplex' => (int) $options['duplex'],
                'binding' => $options['binding'],
                'rush' => (int) $options['rush'],
                'total_sides' => $quote['total_sides'],
                'total_sheets' => $quote['total_sheets'],
                'amount' => $quote['amount'],
                'price_breakdown' => json_encode($quote['lines'], JSON_UNESCAPED_UNICODE),
                'payment_method' => $method,
                'payment_status' => 'unpaid',
                'status' => 'pending_payment',
                'notes' => $d['notes'] ?? null,
                'pickup_pin' => str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT),
                'pickup_token' => bin2hex(random_bytes(8)),
            ]);
            Jobs::event($id, 'submitted', $method === 'cash' ? 'Pay in cash at pickup' : 'Waiting for GCash payment', $userId);
            if ($method === 'cash') {
                Jobs::transition(Jobs::findById($id), 'queued', $userId);
            }
            return $id;
        });

        $job = Jobs::findById($jobId);
        $next = null;
        if ($method === 'gcash') {
            try {
                $next = ['action' => 'pay'] + Payments::startCheckout($job);
            } catch (ApiException $e) {
                // The job is saved; the student can retry payment from the job page.
                $next = ['action' => 'pay', 'checkout_url' => null, 'error' => $e->getMessage()];
            }
        }
        return ['job' => Jobs::present(Jobs::findById($jobId), true), 'next' => $next];
    }

    /** GET /api/jobs?scope=active|history — the signed-in student's jobs. */
    public function index(Request $r): array
    {
        $scope = $r->query['scope'] ?? 'all';
        $where = match ($scope) {
            'active'  => "AND j.status IN ('pending_payment','queued','printing','ready')",
            'history' => "AND j.status IN ('claimed','cancelled','unclaimed')",
            default   => '',
        };
        $refs = Database::all("SELECT j.ref FROM print_jobs j WHERE j.user_id = ? $where ORDER BY j.created_at DESC, j.id DESC LIMIT 50", [$r->userId()]);
        $jobs = [];
        foreach ($refs as $row) {
            $job = Jobs::find($row['ref']);
            $item = Jobs::present($job);
            $item['queue'] = Queue::positionOf($job, (int) $job['pages_per_minute']);
            $jobs[] = $item;
        }
        return ['jobs' => $jobs];
    }

    /** GET /api/jobs/{ref} — details, timeline and live queue position. */
    public function show(Request $r): array
    {
        $job = $this->ownedJob($r);
        $out = Jobs::present($job, $this->isOwner($r, $job));
        $out['queue'] = Queue::positionOf($job, (int) $job['pages_per_minute']);
        $out['timeline'] = Database::all(
            'SELECT status, note, created_at FROM job_events WHERE job_id = ? ORDER BY id ASC',
            [$job['id']]
        );
        $out['payment_driver'] = Payments::driver();
        return ['job' => $out];
    }

    /** POST /api/jobs/{ref}/cancel — students may cancel before printing starts. */
    public function cancel(Request $r): array
    {
        $job = $this->ownedJob($r, true);
        if (!in_array($job['status'], ['pending_payment', 'queued'], true)) {
            throw ApiException::conflict('This job is already being printed, so it can no longer be cancelled online. Please talk to the station staff.');
        }
        $fresh = Jobs::transition($job, 'cancelled', $r->userId(), ['reason' => 'Cancelled by student']);
        return ['job' => Jobs::present($fresh, true)];
    }

    /** POST /api/jobs/{ref}/checkout — (re)start the GCash checkout for an unpaid job. */
    public function checkout(Request $r): array
    {
        $job = $this->ownedJob($r, true);
        if ($job['status'] !== 'pending_payment' || $job['payment_method'] !== 'gcash') {
            throw ApiException::conflict('This job is not waiting for a GCash payment.');
        }
        return ['next' => ['action' => 'pay'] + Payments::startCheckout($job)];
    }

    /** POST /api/jobs/{ref}/verify-payment — after returning from PayMongo, ask PayMongo if it was paid. */
    public function verifyPayment(Request $r): array
    {
        $job = $this->ownedJob($r, true);
        if ($job['status'] === 'pending_payment' && Payments::driver() === 'paymongo' && $job['payment_ref']) {
            $paymentId = Payments::fetchPaidPaymentId($job['payment_ref']);
            if ($paymentId !== null) {
                $job = Jobs::transition($job, 'queued', $r->userId(), ['payment_txn_id' => $paymentId]);
            }
        }
        return ['paid' => $job['payment_status'] === 'paid', 'job' => Jobs::present(Jobs::find($job['ref']), true)];
    }

    /** POST /api/jobs/{ref}/simulate-payment { action: "pay" | "fail" } — practice checkout (simulated driver only). */
    public function simulatePayment(Request $r): array
    {
        if (Payments::driver() !== 'simulated') {
            throw ApiException::forbidden('Simulated payments are disabled because real PayMongo test payments are configured.');
        }
        $d = Validator::check($r->body(), ['action' => 'required|in:pay,fail']);
        $job = $this->ownedJob($r, true);
        if ($job['status'] !== 'pending_payment') {
            throw ApiException::conflict('This job is not waiting for payment.');
        }
        if ($d['action'] === 'pay') {
            $job = Jobs::transition($job, 'queued', $r->userId(), ['payment_txn_id' => 'SIMPAY-' . strtoupper(bin2hex(random_bytes(4)))]);
        } else {
            Jobs::event((int) $job['id'], 'payment_failed', 'Simulated payment was declined', $r->userId());
        }
        return ['paid' => $d['action'] === 'pay', 'job' => Jobs::present(Jobs::find($job['ref']), true)];
    }

    /** POST /api/jobs/{ref}/reprint — "Print again" with the same file and options. */
    public function reprint(Request $r): Response
    {
        $old = $this->ownedJob($r, true);
        $file = Database::one('SELECT * FROM files WHERE id = ?', [$old['file_id']]);
        if ($file['deleted_at'] !== null) {
            throw ApiException::conflict('The original file was deleted for privacy after pickup. Please upload it again.');
        }
        $body = $r->body();
        $d = [
            'station_id' => (int) ($body['station_id'] ?? $old['station_id']),
            'title' => $old['title'],
            'page_range' => $old['page_range'],
            'copies' => (int) $old['copies'],
            'paper_size' => $old['paper_size'],
            'color_mode' => $old['color_mode'],
            'duplex' => (bool) $old['duplex'],
            'binding' => $old['binding'],
            'rush' => false,
            'payment_method' => in_array($body['payment_method'] ?? '', ['cash', 'gcash'], true) ? $body['payment_method'] : $old['payment_method'],
        ];
        $detected = json_decode((string) $old['detected_color_pages'], true) ?: [];
        return Response::created($this->createFromOptions($r->userId(), $file, $d, $detected));
    }

    /** GET /api/jobs/{ref}/qr — the pickup QR code (as a data URI) and PIN. */
    public function qr(Request $r): array
    {
        $job = $this->ownedJob($r, true);
        return [
            'ref' => $job['ref'],
            'pickup_pin' => $job['pickup_pin'],
            'qr' => QrService::dataUri(QrService::jobPayload($job)),
        ];
    }

    /** GET /api/me/stats — personal eco and spending stats. */
    public function myStats(Request $r): array
    {
        $row = Database::one(
            "SELECT COUNT(*) AS jobs,
                    COALESCE(SUM(total_sides),0) AS sides,
                    COALESCE(SUM(total_sheets),0) AS sheets,
                    COALESCE(SUM(CASE WHEN payment_status = 'paid' THEN amount ELSE 0 END),0) AS spent,
                    COALESCE(SUM(color_pages * copies),0) AS color_sides
               FROM print_jobs WHERE user_id = ? AND status NOT IN ('cancelled','pending_payment')",
            [$r->userId()]
        );
        $saved = (int) $row['sides'] - (int) $row['sheets'];
        $badge = match (true) {
            $saved >= 200 => ['name' => 'Forest Guardian', 'icon' => '🌳'],
            $saved >= 50  => ['name' => 'Paper Saver', 'icon' => '🌿'],
            $saved >= 1   => ['name' => 'Eco Starter', 'icon' => '🌱'],
            default       => ['name' => 'Try duplex printing to earn your first eco badge', 'icon' => '📄'],
        };
        return ['stats' => [
            'jobs' => (int) $row['jobs'],
            'pages_printed' => (int) $row['sides'],
            'sheets_used' => (int) $row['sheets'],
            'sheets_saved' => $saved,
            'color_pages' => (int) $row['color_sides'],
            'total_spent' => (float) $row['spent'],
            'badge' => $badge,
        ]];
    }

    // ---------------------------------------------------------------

    private function ownedJob(Request $r, bool $ownerOnly = false): array
    {
        $job = Jobs::find((string) ($r->params['ref'] ?? ''));
        if (!$job) {
            throw ApiException::notFound('No print job with that reference.');
        }
        if ($this->isOwner($r, $job)) {
            return $job;
        }
        // staff of the same station and admins can VIEW any job
        $canView = $r->role() === 'admin'
            || ($r->role() === 'staff' && (int) ($r->user['station_id'] ?? 0) === (int) $job['station_id']);
        if ($ownerOnly || !$canView) {
            // 404 instead of 403 so others cannot discover which references exist
            throw ApiException::notFound('No print job with that reference.');
        }
        return $job;
    }

    private function isOwner(Request $r, array $job): bool
    {
        return (int) $job['user_id'] === $r->userId();
    }

    private function newRef(): string
    {
        do {
            $ref = 'UP-';
            for ($i = 0; $i < 6; $i++) {
                $ref .= self::REF_ALPHABET[random_int(0, strlen(self::REF_ALPHABET) - 1)];
            }
        } while (Database::value('SELECT 1 FROM print_jobs WHERE ref = ?', [$ref]));
        return $ref;
    }
}
