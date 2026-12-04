<?php
declare(strict_types=1);

namespace UniPrint\Core;

/**
 * Minimal JSON Web Token (JWT) implementation using HS256.
 *
 * A JWT has three parts separated by dots:  HEADER.PAYLOAD.SIGNATURE
 *   HEADER    = base64url({"alg":"HS256","typ":"JWT"})
 *   PAYLOAD   = base64url({"sub":12,"role":"student","exp":...})   <- readable by anyone!
 *   SIGNATURE = base64url(HMAC-SHA256(HEADER.PAYLOAD, secret))       <- proves we issued it
 *
 * The server never stores sessions: it just re-computes the signature on each request.
 * If someone edits the payload (e.g. changes role to "admin"), the signature no longer matches.
 */
final class Jwt
{
    public static function encode(array $payload, ?int $ttlSeconds = null): string
    {
        $now = time();
        $payload['iat'] = $now;
        $payload['exp'] = $now + ($ttlSeconds ?? (int) Config::get('jwt_ttl_days', 7) * 86400);

        $header = self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = self::b64(json_encode($payload));
        $signature = self::b64(hash_hmac('sha256', "$header.$body", self::secret(), true));
        return "$header.$body.$signature";
    }

    /** Returns the payload, or throws 401 if the token is malformed, tampered with or expired. */
    public static function decode(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw ApiException::unauthorized('Invalid token format.');
        }
        [$header, $body, $signature] = $parts;

        $expected = self::b64(hash_hmac('sha256', "$header.$body", self::secret(), true));
        if (!hash_equals($expected, $signature)) {        // constant-time comparison
            throw ApiException::unauthorized('Invalid token signature.');
        }
        $payload = json_decode(self::unb64($body), true);
        if (!is_array($payload)) {
            throw ApiException::unauthorized('Invalid token payload.');
        }
        if (($payload['exp'] ?? 0) < time()) {
            throw ApiException::unauthorized('Your session has expired. Please sign in again.');
        }
        return $payload;
    }

    private static function secret(): string
    {
        return (string) Config::get('jwt_secret');
    }

    private static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function unb64(string $data): string
    {
        return (string) base64_decode(strtr($data, '-_', '+/'));
    }
}
