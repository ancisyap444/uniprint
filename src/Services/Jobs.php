<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\ApiException;
use UniPrint\Core\Database;

/**
 * Print-job status rules. transition() checks the move, saves it with a timeline event,
 * and updates stock, sales and notifications in one transaction.
 *   pending_payment -> queued -> printing -> ready -> claimed  (or cancelled / unclaimed)
 */
final class Jobs
{
    public const TRANSITIONS = [
        'pending_payment' => ['queued', 'cancelled'],
        'queued'          => ['printing', 'cancelled'],
        'printing'        => ['ready', 'cancelled'],
        'ready'           => ['claimed', 'unclaimed', 'cancelled'],
        'unclaimed'       => ['claimed'],
        'claimed'         => [],
        'cancelled'       => [],
    ];

    public const LABELS = [
        'pending_payment' => 'Awaiting payment',
        'queued'          => 'In queue',
        'printing'        => 'Printing',
        'ready'           => 'Ready for pickup',
        'claimed'         => 'Claimed',
        'cancelled'       => 'Cancelled',
        'unclaimed'       => 'Unclaimed',
    ];

    public static function find(string $ref): ?array
    {
        return Database::one(
            'SELECT j.*, s.name AS station_name, s.location AS station_location, s.pages_per_minute,
                    f.original_name, f.page_count, f.deleted_at AS file_deleted_at,
                    u.name AS customer_name, u.email AS customer_email, u.student_no
               FROM print_jobs j
               JOIN stations s ON s.id = j.station_id
               JOIN files f    ON f.id = j.file_id
               JOIN users u    ON u.id = j.user_id
              WHERE j.ref = ?',
            [$ref]
        );
    }

    public static function findById(int $id): ?array
    {
        $ref = Database::value('SELECT ref FROM print_jobs WHERE id = ?', [$id]);
        return $ref ? self::find((string) $ref) : null;
    }

    public static function event(int $jobId, string $status, ?string $note, ?int $actorId): void
    {
        Database::insert('job_events', [
            'job_id' => $jobId,
            'status' => $status,
            'note' => $note,
            'actor_user_id' => $actorId,
        ]);
    }

    /**
     * @param array $opts  reason (for cancel), payment_txn_id (for gcash payment)
     */
    public static function transition(array $job, string $to, ?int $actorId, array $opts = []): array
    {
        return Database::transaction(function () use ($job, $to, $actorId, $opts) {
            // Re-read with a row lock so two people cannot change the same job at the same time.
            $current = Database::one('SELECT status FROM print_jobs WHERE id = ? FOR UPDATE', [$job['id']]);
            $from = $current['status'];
            if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                throw ApiException::conflict(sprintf(
                    'This job is "%s" and cannot be moved to "%s".',
                    self::LABELS[$from] ?? $from,
                    self::LABELS[$to] ?? $to
                ));
            }
            $job['status'] = $from;
            $now = date('Y-m-d H:i:s');
            $update = ['status' => $to];
            $note = null;

            switch ($to) {
                case 'queued':
                    $update['queued_at'] = $now;
                    if ($from === 'pending_payment' && $job['payment_method'] === 'gcash') {
                        $update['payment_status'] = 'paid';
                        $update['paid_at'] = $now;
                        if (!empty($opts['payment_txn_id'])) {
                            $update['payment_txn_id'] = $opts['payment_txn_id'];
                        }
                        Erp::recordSale($job);
                        $note = 'GCash payment received';
                    }
                    break;

                case 'printing':
                    $update['printing_at'] = $now;
                    Erp::consumeForJob($job, $actorId);
                    break;

                case 'ready':
                    $update['ready_at'] = $now;
                    break;

                case 'claimed':
                    $update['claimed_at'] = $now;
                    if ($job['payment_status'] === 'unpaid') {       // cash on pickup
                        $update['payment_status'] = 'paid';
                        $update['paid_at'] = $now;
                        Erp::recordSale($job);
                        $note = 'Cash payment of ₱' . number_format((float) $job['amount'], 2) . ' received at pickup';
                    }
                    break;

                case 'cancelled':
                    $update['cancelled_at'] = $now;
                    $update['cancel_reason'] = $opts['reason'] ?? null;
                    $note = $opts['reason'] ?? null;
                    if ($job['payment_status'] === 'paid') {
                        $refunded = Payments::refund($job, (string) ($opts['reason'] ?? 'Cancelled'));
                        $update['payment_status'] = $refunded ? 'refunded' : 'refund_due';
                        Erp::recordRefund($job);
                    }
                    break;

                case 'unclaimed':
                    $note = 'Not picked up within 3 days';
                    break;
            }

            Database::update('print_jobs', $update, 'id = ?', [$job['id']]);
            self::event((int) $job['id'], $to, $note, $actorId);
            Live::jobChanged($job, $to);

            // Audit trail: everything staff, admins and the system do to a job, plus every refund.
            $refunded = isset($update['payment_status']) && in_array($update['payment_status'], ['refunded', 'refund_due'], true);
            if (Audit::actorRole() !== 'student' || $refunded) {
                Audit::record(
                    $refunded ? 'job.refunded' : 'job.' . $to,
                    'job',
                    $job['ref'],
                    sprintf('%s: %s -> %s%s%s', $job['ref'], $from, $to,
                        $refunded ? sprintf(' (₱%s %s)', number_format((float) $job['amount'], 2), $update['payment_status']) : '',
                        !empty($opts['reason']) ? ' — ' . $opts['reason'] : ''),
                    ['status' => $from, 'payment_status' => $job['payment_status']],
                    ['status' => $to, 'payment_status' => $update['payment_status'] ?? $job['payment_status']]
                );
            }

            $fresh = self::findById((int) $job['id']);
            self::notifyStudent($fresh, $to);
            return $fresh;
        });
    }

    private static function notifyStudent(array $job, string $status): void
    {
        $link = '/app/job.html?ref=' . $job['ref'];
        $uid = (int) $job['user_id'];
        $station = $job['station_name'];

        switch ($status) {
            case 'queued':
                $q = Queue::positionOf($job, (int) $job['pages_per_minute']);
                $pos = $q['position'] ? "You're #{$q['position']} in line (about {$q['eta_minutes']} min)." : '';
                Notifier::notify($uid, "Job {$job['ref']} is in the queue", "$station received your document. $pos", $link, [
                    'template' => 'job_received',
                    'subject' => "We got your print job {$job['ref']}",
                    'html' => Notifier::jobEmail($job, "Your document is in the queue at <b>" . htmlspecialchars($station) . "</b>. $pos We'll email you when it's ready."),
                ]);
                break;
            case 'printing':
                Notifier::notify($uid, "Printing {$job['ref']} now", "Your document is on the printer at $station.", $link);
                break;
            case 'ready':
                $pay = $job['payment_status'] === 'paid' ? 'Already paid.' : 'Pay ₱' . number_format((float) $job['amount'], 2) . ' in cash at pickup.';
                Notifier::notify($uid, "Ready for pickup: {$job['ref']}", "Show your QR code or PIN {$job['pickup_pin']} at $station. $pay", $link, [
                    'template' => 'job_ready',
                    'subject' => "Your print {$job['ref']} is ready for pickup",
                    'html' => Notifier::jobEmail(
                        $job,
                        'Your document is printed and waiting at <b>' . htmlspecialchars($station) . '</b>. ' . htmlspecialchars($pay),
                        '<p style="margin:18px 0 0;padding:14px;background:#fff4ef;border-radius:10px;text-align:center">Pickup PIN<br><b style="font-size:28px;letter-spacing:6px">' . $job['pickup_pin'] . '</b></p>'
                    ),
                ]);
                break;
            case 'claimed':
                Notifier::notify($uid, "Picked up: {$job['ref']}", 'Thanks for printing with UniPrint! Your file will be deleted within 24 hours for your privacy.', $link);
                break;
            case 'cancelled':
                $refund = match ($job['payment_status']) {
                    'refunded'   => ' Your GCash payment of ₱' . number_format((float) $job['amount'], 2) . ' has been refunded.',
                    'refund_due' => ' A refund of ₱' . number_format((float) $job['amount'], 2) . ' is due; the station will return it.',
                    default      => '',
                };
                $reason = $job['cancel_reason'] ? ' Reason: ' . $job['cancel_reason'] . '.' : '';
                Notifier::notify($uid, "Job {$job['ref']} was cancelled", trim($reason . $refund) ?: 'Your print job was cancelled.', $link, [
                    'template' => 'job_cancelled',
                    'subject' => "Print job {$job['ref']} was cancelled",
                    'html' => Notifier::jobEmail($job, 'Your print job was cancelled.' . htmlspecialchars($reason . $refund)),
                ]);
                break;
            case 'unclaimed':
                Notifier::notify($uid, "Unclaimed: {$job['ref']}", "Your document was not picked up within 3 days. Visit $station if you still need it.", $link);
                break;
        }
    }

    /** Public JSON shape of a job for students (no secrets like pickup_token). */
    public static function present(array $job, bool $includeSecrets = false): array
    {
        $out = [
            'id'               => (int) $job['id'],
            'ref'              => $job['ref'],
            'title'            => $job['title'],
            'status'           => $job['status'],
            'status_label'     => self::LABELS[$job['status']] ?? $job['status'],
            'station'          => ['id' => (int) $job['station_id'], 'name' => $job['station_name'], 'location' => $job['station_location']],
            'options'          => [
                'page_range'   => $job['page_range'],
                'copies'       => (int) $job['copies'],
                'paper_size'   => $job['paper_size'],
                'color_mode'   => $job['color_mode'],
                'duplex'       => (bool) $job['duplex'],
                'binding'      => $job['binding'],
                'rush'         => (bool) $job['rush'],
            ],
            'pages_selected'   => (int) $job['pages_selected'],
            'color_pages'      => (int) $job['color_pages'],
            'bw_pages'         => (int) $job['bw_pages'],
            'total_sides'      => (int) $job['total_sides'],
            'total_sheets'     => (int) $job['total_sheets'],
            'amount'           => (float) $job['amount'],
            'price_breakdown'  => json_decode((string) $job['price_breakdown'], true) ?: [],
            'payment'          => [
                'method' => $job['payment_method'],
                'status' => $job['payment_status'],
                'paid_at' => $job['paid_at'],
            ],
            'notes'            => $job['notes'],
            'cancel_reason'    => $job['cancel_reason'],
            'file'             => ['name' => $job['original_name'], 'pages' => (int) $job['page_count'], 'deleted' => $job['file_deleted_at'] !== null],
            'timestamps'       => [
                'created_at' => $job['created_at'], 'queued_at' => $job['queued_at'], 'printing_at' => $job['printing_at'],
                'ready_at' => $job['ready_at'], 'claimed_at' => $job['claimed_at'], 'cancelled_at' => $job['cancelled_at'],
            ],
        ];
        if ($includeSecrets) {
            $out['pickup_pin'] = $job['pickup_pin'];
        }
        return $out;
    }
}
