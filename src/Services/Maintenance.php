<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\Database;

/**
 * Housekeeping (at most once a minute, or from cron.php): cancels unpaid GCash jobs (30 min),
 * marks unclaimed jobs (3 days) and deletes old files (24 h).
 */
final class Maintenance
{
    public static function maybeRun(): void
    {
        $last = (int) Settings::get('maintenance_last_run', '0');
        if (time() - $last < 60) {
            return;
        }
        Settings::set('maintenance_last_run', (string) time());
        self::run();
    }

    public static function run(): array
    {
        $report = ['expired' => 0, 'unclaimed' => 0, 'files_deleted' => 0];

        $expired = Database::all(
            "SELECT ref FROM print_jobs WHERE status = 'pending_payment' AND created_at < NOW() - INTERVAL 30 MINUTE"
        );
        foreach ($expired as $row) {
            $job = Jobs::find($row['ref']);
            try {
                Jobs::transition($job, 'cancelled', null, ['reason' => 'Payment was not completed within 30 minutes']);
                $report['expired']++;
            } catch (\Throwable) {
            }
        }

        $stale = Database::all(
            "SELECT ref FROM print_jobs WHERE status = 'ready' AND ready_at < NOW() - INTERVAL 3 DAY"
        );
        foreach ($stale as $row) {
            try {
                Jobs::transition(Jobs::find($row['ref']), 'unclaimed', null);
                $report['unclaimed']++;
            } catch (\Throwable) {
            }
        }

        // Delete files whose every job finished more than 24 hours ago.
        $files = Database::all(
            "SELECT f.id, f.stored_name FROM files f
              WHERE f.deleted_at IS NULL
                AND f.uploaded_at < NOW() - INTERVAL 24 HOUR
                AND NOT EXISTS (
                    SELECT 1 FROM print_jobs j WHERE j.file_id = f.id
                       AND (j.status NOT IN ('claimed','cancelled','unclaimed')
                            OR j.updated_at > NOW() - INTERVAL 24 HOUR))"
        );
        foreach ($files as $f) {
            $path = UNIPRINT_ROOT . '/storage/uploads/' . $f['stored_name'];
            if (is_file($path)) {
                @unlink($path);
            }
            Database::update('files', ['deleted_at' => date('Y-m-d H:i:s')], 'id = ?', [$f['id']]);
            $report['files_deleted']++;
        }

        Database::query('DELETE FROM request_log WHERE created_at < NOW() - INTERVAL 14 DAY');
        Database::query('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY');
        return $report;
    }
}
