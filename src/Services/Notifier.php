<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\Database;

/**
 * In-app notifications and emails.
 * Both are written in the caller's transaction: the notification row, a live event for the
 * student's open tabs, and the email in the outbox (EmailQueue). Nothing is sent from here.
 */
final class Notifier
{
    public static function notify(int $userId, string $title, string $body, ?string $link = null, ?array $email = null): void
    {
        $id = Database::insert('notifications', [
            'user_id' => $userId,
            'title' => $title,
            'body' => $body,
            'link' => $link,
        ]);
        Live::publish("user:$userId", 'notification', ['id' => $id, 'title' => $title, 'body' => $body, 'link' => $link]);

        if ($email !== null) {
            EmailQueue::enqueue($userId, $email['subject'] ?? $title, $email['html'], $email['template']);
        }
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
