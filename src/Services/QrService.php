<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\ApiException;
use UniPrint\Core\Config;
use UniPrint\Core\Database;
use UniPrint\Core\Http;

/**
 * EXTERNAL API: goQR.me QR code generator (no API key needed).
 *
 *   GET https://api.qrserver.com/v1/create-qr-code/?size=300x300&data=<text>
 *   Success: 200 OK, body = PNG image bytes
 *
 * Each code is generated ONCE and cached in the qr_cache table, so repeated views
 * (and the pickup counter) keep working even if the external service is slow.
 */
final class QrService
{
    public static function dataUri(string $content): string
    {
        $key = sha1($content);
        $cached = Database::value('SELECT png_base64 FROM qr_cache WHERE cache_key = ?', [$key]);
        if ($cached) {
            return 'data:image/png;base64,' . $cached;
        }

        $url = Config::get('qr.endpoint', 'https://api.qrserver.com/v1/create-qr-code/') . '?' . http_build_query([
            'size' => '300x300',
            'margin' => 10,
            'format' => 'png',
            'data' => $content,
        ]);
        $res = Http::request('GET', $url, [], null, 10);

        if ($res['status'] !== 200 || !str_starts_with($res['body'], "\x89PNG")) {
            throw ApiException::upstream('The QR code service is unavailable right now. Use the 4-digit pickup PIN instead.');
        }
        $b64 = base64_encode($res['body']);
        Database::query(
            'INSERT IGNORE INTO qr_cache (cache_key, png_base64, source) VALUES (?, ?, ?)',
            [$key, $b64, 'goqr']
        );
        return 'data:image/png;base64,' . $b64;
    }

    /** The text inside a job's QR code. The secret token means a ref alone cannot claim a job. */
    public static function jobPayload(array $job): string
    {
        return 'UNIPRINT:' . $job['ref'] . ':' . $job['pickup_token'];
    }
}
