<?php
declare(strict_types=1);

namespace UniPrint\Core;

/**
 * Small cURL client used to call EXTERNAL APIs (Brevo, Google, goQR.me, PayMongo).
 * Returns ['status' => int, 'json' => ?array, 'body' => string, 'error' => ?string].
 */
final class Http
{
    public static function request(string $method, string $url, array $headers = [], ?array $json = null, int $timeout = 12): array
    {
        $ch = curl_init($url);
        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = "$k: $v";
        }
        if ($json !== null) {
            $headerLines[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_SLASHES));
        }
        $headerLines[] = 'Accept: application/json';

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headerLines,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_USERAGENT      => 'UniPrint/1.0',
        ]);
        $ca = self::caBundle();
        if ($ca !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $ca);
        }

        $body = curl_exec($ch);
        $error = $body === false ? curl_error($ch) : null;
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $decoded = is_string($body) ? json_decode($body, true) : null;
        return [
            'status' => $status,
            'json'   => is_array($decoded) ? $decoded : null,
            'body'   => is_string($body) ? $body : '',
            'error'  => $error,
        ];
    }

    /** XAMPP on Windows usually has no CA bundle configured, which breaks HTTPS. Find one. */
    private static function caBundle(): ?string
    {
        $configured = Config::get('ca_bundle');
        if ($configured && is_file($configured)) {
            return $configured;
        }
        if (ini_get('curl.cainfo')) {
            return null; // php.ini already has one
        }
        foreach ([
            UNIPRINT_ROOT . '/config/cacert.pem',
            'C:/xampp/apache/bin/curl-ca-bundle.crt',
            'C:/xampp/php/extras/ssl/cacert.pem',
        ] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        return null;
    }
}
