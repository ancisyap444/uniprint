<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\Database;

/**
 * Creates in-app notifications (the bell icon) and queues emails.
 * Emails are sent AFTER the database transaction commits and the API response
 * is ready (see flush()), so a slow email service never blocks or breaks an order.
 */
final class Notifier
{
    private static array $pendingEmails = [];

    public static function notify(int $userId, string $title, string $body, ?string $link = null, ?array $email = null): void
    {
        Database::insert('notifications', [
            'user_id' => $userId,
            'title' => $title,
            'body' => $body,
            'link' => $link,
        ]);
        if ($email !== null) {
            self::$pendingEmails[] = ['user_id' => $userId, 'title' => $title] + $email;
        }
    }

    /** Called by api/index.php after the response has been prepared. */
    public static function flush(): void
    {
        $emails = self::$pendingEmails;
        self::$pendingEmails = [];
        foreach ($emails as $e) {
            $user = Database::one('SELECT name, email FROM users WHERE id = ?', [$e['user_id']]);
            if ($user) {
                Mailer::send($user['email'], $user['name'], $e['subject'] ?? $e['title'], $e['html'], $e['template']);
            }
        }
    }

    /** Drop queued emails (used when a transaction is rolled back). */
    public static function discard(): void
    {
        self::$pendingEmails = [];
    }

    public static function jobEmail(array $job, string $lead, string $extra = ''): string
    {
        $ref = htmlspecialchars($job['ref']);
        $title = htmlspecialchars($job['title']);
        $station = htmlspecialchars($job['station_name'] ?? '');
        $amount = number_format((float) $job['amount'], 2);
        return <<<HTML
<p style="margin:0 0 16px;line-height:1.55">$lead</p>
<table style="width:100%;border-collapse:collapse;font-size:14px">
  <tr><td style="padding:6px 0;color:#5D6474">Job</td><td style="padding:6px 0;text-align:right;font-weight:600">$ref</td></tr>
  <tr><td style="padding:6px 0;color:#5D6474">Document</td><td style="padding:6px 0;text-align:right">$title</td></tr>
  <tr><td style="padding:6px 0;color:#5D6474">Station</td><td style="padding:6px 0;text-align:right">$station</td></tr>
  <tr><td style="padding:6px 0;color:#5D6474">Amount</td><td style="padding:6px 0;text-align:right">₱$amount</td></tr>
</table>
$extra
HTML;
    }
}
