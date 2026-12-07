<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\Config;
use UniPrint\Core\Database;

/**
 * Transactional outbox for emails.
 *
 *  1. enqueue() writes a row in the SAME transaction as the change that caused it
 *     (e.g. a job becoming "ready"). If that transaction rolls back, the email disappears with it.
 *  2. work() is run by worker.php (or cron.php, or after a response on simple hosts).
 *     It claims due rows atomically, sends them through Brevo, and on a temporary failure
 *     schedules a retry with exponential backoff: 1, 5, 25, 125 minutes.
 */
final class EmailQueue
{
    /** A row stuck in "sending" this long belongs to a worker that crashed: retry it. */
    private const STALE_CLAIM_MINUTES = 5;

    public static function enqueue(int $userId, string $subject, string $html, string $template): ?int
    {
        $user = Database::one('SELECT name, email FROM users WHERE id = ?', [$userId]);
        if (!$user) {
            return null;
        }
        return Database::insert('email_queue', [
            'user_id' => $userId,
            'to_email' => $user['email'],
            'to_name' => $user['name'],
            'subject' => mb_substr($subject, 0, 200),
            'html' => $html,
            'template' => $template,
            'max_attempts' => (int) Config::get('queue.max_attempts', 5),
        ]);
    }

    /** Seconds to wait before attempt number $attempt + 1 (after $attempt failures). */
    public static function backoffSeconds(int $attempt): int
    {
        return 60 * (5 ** max(0, $attempt - 1));   // 60 s, 5 min, 25 min, 125 min, ...
    }

    /**
     * Sends up to $limit due emails.
     * @return array{sent: int, failed: int, retrying: int, skipped: int}
     */
    public static function work(int $limit = 20): array
    {
        $report = ['sent' => 0, 'failed' => 0, 'retrying' => 0, 'skipped' => 0];

        // Give back rows claimed by a worker that died halfway.
        Database::query(
            "UPDATE email_queue SET status = 'pending', claim_token = NULL
              WHERE status = 'sending' AND claimed_at < NOW() - INTERVAL " . self::STALE_CLAIM_MINUTES . ' MINUTE'
        );

        // Claim atomically: two workers running at once can never take the same row,
        // because UPDATE ... LIMIT only touches rows that are still 'pending'.
        $token = bin2hex(random_bytes(8));
        Database::query(
            "UPDATE email_queue SET status = 'sending', claim_token = ?, claimed_at = NOW()
              WHERE status = 'pending' AND next_attempt_at <= NOW()
              ORDER BY id LIMIT " . max(1, $limit),
            [$token]
        );
        $rows = Database::all('SELECT * FROM email_queue WHERE claim_token = ? ORDER BY id', [$token]);

        foreach ($rows as $row) {
            $attempt = (int) $row['attempts'] + 1;
            try {
                $result = Mailer::send($row['to_email'], $row['to_name'], $row['subject'], $row['html'], $row['template']);
            } catch (\Throwable $e) {
                $result = ['status' => 'failed', 'retryable' => true, 'error' => mb_substr($e->getMessage(), 0, 290)];
            }

            $update = ['attempts' => $attempt, 'claim_token' => null, 'last_error' => $result['error']];
            if ($result['status'] === 'sent') {
                $update += ['status' => 'sent', 'sent_at' => date('Y-m-d H:i:s')];
                $report['sent']++;
            } elseif ($result['status'] === 'skipped') {
                $update += ['status' => 'skipped'];
                $report['skipped']++;
            } elseif ($result['retryable'] && $attempt < (int) $row['max_attempts']) {
                $update += ['status' => 'pending', 'next_attempt_at' => date('Y-m-d H:i:s', time() + self::backoffSeconds($attempt))];
                $report['retrying']++;
            } else {
                $update += ['status' => 'failed'];
                $report['failed']++;
            }
            Database::update('email_queue', $update, 'id = ?', [$row['id']]);
        }
        return $report;
    }

    /** Admin "retry now": put a failed (or waiting) email back at the front of the queue. */
    public static function retryNow(int $id): bool
    {
        return Database::update(
            'email_queue',
            ['status' => 'pending', 'next_attempt_at' => date('Y-m-d H:i:s'), 'claim_token' => null, 'max_attempts' => 5, 'attempts' => 0],
            "id = ? AND status IN ('failed','pending')",
            [$id]
        ) > 0;
    }

    /** Counts by status, for the admin API activity page. */
    public static function stats(): array
    {
        $out = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
        foreach (Database::all('SELECT status, COUNT(*) AS n FROM email_queue GROUP BY status') as $r) {
            $out[$r['status']] = (int) $r['n'];
        }
        return $out;
    }
}
