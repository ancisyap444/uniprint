<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\Config;
use UniPrint\Core\Database;
use UniPrint\Core\Http;

/**
 * EXTERNAL API: Brevo email.
 * POST https://api.brevo.com/v3/smtp/email  (header: api-key)  -> 201 Created
 * Called by EmailQueue (never directly from a request). Every attempt is saved in email_log.
 */
final class Mailer
{
    private const ENDPOINT = 'https://api.brevo.com/v3/smtp/email';

    /**
     * Sends one email.
     * @return array{status: 'sent'|'failed'|'skipped', retryable: bool, error: ?string}
     *   retryable = the failure may go away on its own (network error, 429, 5xx), so try again later.
     */
    public static function send(string $toEmail, string $toName, string $subject, string $html, string $template): array
    {
        $apiKey = (string) Config::get('brevo.api_key');
        $sender = (string) Config::get('brevo.sender_email');

        if ($apiKey === '' || $sender === '') {
            $error = 'Brevo API key or sender not configured';
            self::log($toEmail, $subject, $template, 'skipped', null, $error);
            return ['status' => 'skipped', 'retryable' => false, 'error' => $error];
        }

        $res = Http::request('POST', self::ENDPOINT, ['api-key' => $apiKey], [
            'sender' => ['name' => Config::get('brevo.sender_name', 'UniPrint Services'), 'email' => $sender],
            'to' => [['email' => $toEmail, 'name' => $toName]],
            'subject' => $subject,
            'htmlContent' => self::wrap($subject, $html),
        ]);

        if ($res['status'] >= 200 && $res['status'] < 300) {
            self::log($toEmail, $subject, $template, 'sent', $res['json']['messageId'] ?? null, null);
            return ['status' => 'sent', 'retryable' => false, 'error' => null];
        }
        $error = mb_substr((string) ($res['error'] ?? ($res['json']['message'] ?? ('HTTP ' . $res['status']))), 0, 290);
        self::log($toEmail, $subject, $template, 'failed', null, $error);
        // 0 = no response (network), 429 = rate limited, 5xx = Brevo is having trouble.
        $retryable = $res['status'] === 0 || $res['status'] === 429 || $res['status'] >= 500;
        return ['status' => 'failed', 'retryable' => $retryable, 'error' => $error];
    }

    private static function log(string $to, string $subject, string $template, string $status, ?string $messageId, ?string $error): void
    {
        try {
            Database::insert('email_log', [
                'to_email' => $to,
                'subject' => mb_substr($subject, 0, 200),
                'template' => $template,
                'status' => $status,
                'provider_message_id' => $messageId,
                'error' => $error,
            ]);
        } catch (\Throwable) {
            // logging must never break the request
        }
    }

    /** Simple branded HTML email layout. */
    private static function wrap(string $title, string $inner): string
    {
        $app = htmlspecialchars((string) Config::get('app_name', 'UniPrint Services'));
        $t = htmlspecialchars($title);
        return <<<HTML
<div style="background:#F4F6F9;padding:32px 12px;font-family:Segoe UI,Arial,sans-serif;color:#1A1E29">
  <div style="max-width:520px;margin:0 auto;background:#fff;border-radius:14px;overflow:hidden;border:1px solid #E3E7EE">
    <div style="background:#1A1E29;color:#fff;padding:18px 24px;font-weight:700;letter-spacing:.3px">
      <span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#E5007E;margin-right:8px"></span>$app
    </div>
    <div style="padding:24px">
      <h2 style="margin:0 0 12px;font-size:20px">$t</h2>
      $inner
    </div>
    <div style="padding:14px 24px;background:#F4F6F9;color:#5D6474;font-size:12px">
      This is an automated message from $app. Please do not reply.
    </div>
  </div>
</div>
HTML;
    }
}
