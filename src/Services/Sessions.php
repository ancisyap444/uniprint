<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\ApiException;
use UniPrint\Core\Config;
use UniPrint\Core\Database;
use UniPrint\Core\Jwt;
use UniPrint\Core\Request;
use UniPrint\Core\Response;

/**
 * Sign-in sessions with two httpOnly cookies:
 *   up_access  — a short-lived JWT (15 min), sent to /api on every request
 *   up_refresh — a random token (30 days), sent only to /api/auth, rotated on every use
 *
 * Only a SHA-256 of the refresh token is stored. When it is rotated, the old hash is kept in
 * prev_token_hash: if someone presents that old token later, the token was copied, so the whole
 * session is revoked (refresh token reuse detection). A 30-second grace period lets two tabs
 * that refresh at the same moment both succeed.
 */
final class Sessions
{
    public const ACCESS_COOKIE = 'up_access';
    public const REFRESH_COOKIE = 'up_refresh';
    private const ACCESS_PATH = '/api';
    private const REFRESH_PATH = '/api/auth';
    private const REUSE_GRACE_SECONDS = 30;

    public static function accessTtl(): int
    {
        return 60 * (int) Config::get('auth.access_minutes', 15);
    }

    private static function refreshTtl(): int
    {
        return 86400 * (int) Config::get('auth.refresh_days', 30);
    }

    /** New session after a successful sign-in. Returns the response with both cookies. */
    public static function start(array $user, Request $request, int $status = 200): Response
    {
        $refresh = self::newToken();
        $sid = Database::insert('auth_sessions', [
            'user_id' => $user['id'],
            'token_hash' => hash('sha256', $refresh),
            'user_agent' => $request->userAgent(),
            'ip' => $request->ip(),
            'expires_at' => date('Y-m-d H:i:s', time() + self::refreshTtl()),
        ]);
        return self::respond($user, $sid, $refresh, $request, $status);
    }

    /** POST /api/auth/refresh: swap the refresh cookie for a new access token (and a new refresh token). */
    public static function refresh(Request $request): Response
    {
        $token = $request->cookie(self::REFRESH_COOKIE);
        if ($token === null) {
            throw ApiException::unauthorized('No session. Please sign in.');
        }
        $hash = hash('sha256', $token);

        $response = Database::transaction(function () use ($hash, $request) {
            $s = Database::one('SELECT * FROM auth_sessions WHERE token_hash = ? FOR UPDATE', [$hash]);
            if ($s !== null) {
                self::assertUsable($s);
                $refresh = self::newToken();
                Database::update('auth_sessions', [
                    'token_hash' => hash('sha256', $refresh),
                    'prev_token_hash' => $hash,
                    'rotated_at' => date('Y-m-d H:i:s'),
                    'last_used_at' => date('Y-m-d H:i:s'),
                    'ip' => $request->ip(),
                ], 'id = ?', [$s['id']]);
                return self::respond(self::user((int) $s['user_id']), (int) $s['id'], $refresh, $request);
            }

            $old = Database::one('SELECT * FROM auth_sessions WHERE prev_token_hash = ? FOR UPDATE', [$hash]);
            if ($old === null) {
                throw ApiException::unauthorized('Your session has ended. Please sign in again.');
            }
            self::assertUsable($old);
            $grace = (int) Config::get('auth.reuse_grace_seconds', self::REUSE_GRACE_SECONDS);
            if (time() - strtotime((string) $old['rotated_at']) < $grace) {
                // Another tab refreshed a moment ago: give this one an access token, keep the newer refresh cookie.
                return self::respond(self::user((int) $old['user_id']), (int) $old['id'], null, $request);
            }
            // An already-used refresh token came back: someone copied it. End the session for everyone.
            Database::update('auth_sessions', ['revoked_at' => date('Y-m-d H:i:s'), 'revoke_reason' => 'token_reuse'], 'id = ?', [$old['id']]);
            $u = self::user((int) $old['user_id']);
            Audit::record('auth.token_reuse', 'session', $old['id'], "Reused refresh token detected for {$u['email']}; session revoked", null, null, (int) $u['id'], $u['role']);
            return null;   // commit the revocation first, then refuse (throwing here would roll it back)
        });
        if ($response === null) {
            throw ApiException::unauthorized('For your security this session was ended. Please sign in again.');
        }
        return $response;
    }

    /** Revoke one session (sign out). */
    public static function revoke(int $sid, string $reason): void
    {
        Database::update('auth_sessions', ['revoked_at' => date('Y-m-d H:i:s'), 'revoke_reason' => $reason], 'id = ? AND revoked_at IS NULL', [$sid]);
    }

    /** Used by AuthMiddleware: a signed-out or expired session invalidates its access tokens at once. */
    public static function isActive(int $sid): bool
    {
        return (bool) Database::value('SELECT 1 FROM auth_sessions WHERE id = ? AND revoked_at IS NULL AND expires_at > NOW()', [$sid]);
    }

    /** Clears both cookies (sign out). */
    public static function clearCookies(Response $response, Request $request): Response
    {
        return $response
            ->withCookie(self::ACCESS_COOKIE, '', 0, self::ACCESS_PATH, $request->isSecure())
            ->withCookie(self::REFRESH_COOKIE, '', 0, self::REFRESH_PATH, $request->isSecure());
    }

    /** Active sessions of a user, for the "Signed-in devices" list. */
    public static function listFor(int $userId, ?int $currentSid): array
    {
        $rows = Database::all(
            'SELECT id, user_agent, ip, created_at, last_used_at FROM auth_sessions
              WHERE user_id = ? AND revoked_at IS NULL AND expires_at > NOW() ORDER BY last_used_at DESC',
            [$userId]
        );
        return array_map(fn ($s) => [
            'id' => (int) $s['id'],
            'device' => self::describe((string) $s['user_agent']),
            'ip' => $s['ip'],
            'signed_in_at' => $s['created_at'],
            'last_active_at' => $s['last_used_at'],
            'current' => (int) $s['id'] === $currentSid,
        ], $rows);
    }

    /** "Chrome on Windows" from a user-agent string. */
    public static function describe(string $ua): string
    {
        if ($ua === '') {
            return 'Unknown device';
        }
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') => 'Opera',
            str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Safari/') => 'Safari',
            str_contains($ua, 'curl') => 'curl',
            str_contains($ua, 'PostmanRuntime') => 'Postman',
            default => 'Browser',
        };
        $os = match (true) {
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone'), str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Mac OS') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => '',
        };
        return $os ? "$browser on $os" : $browser;
    }

    // ------------------------------------------------------------------

    private static function respond(array $user, int $sid, ?string $refresh, Request $request, int $status = 200): Response
    {
        $access = Jwt::encode([
            'sub' => $user['id'],
            'role' => $user['role'],
            'name' => $user['name'],
            'station_id' => $user['station_id'],
            'sid' => $sid,
        ], self::accessTtl());

        // The body still carries the token for API clients (Postman, Swagger, the tests),
        // but the web app ignores it and relies on the httpOnly cookie.
        $response = new Response($status, [
            'token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => self::accessTtl(),
            'user' => $user,
        ]);
        $response->withCookie(self::ACCESS_COOKIE, $access, self::accessTtl(), self::ACCESS_PATH, $request->isSecure());
        if ($refresh !== null) {
            $response->withCookie(self::REFRESH_COOKIE, $refresh, self::refreshTtl(), self::REFRESH_PATH, $request->isSecure());
        }
        return $response;
    }

    private static function assertUsable(array $s): void
    {
        if ($s['revoked_at'] !== null || strtotime((string) $s['expires_at']) < time()) {
            throw ApiException::unauthorized('Your session has ended. Please sign in again.');
        }
    }

    private static function user(int $id): array
    {
        $u = \UniPrint\Controllers\AuthController::userById($id);
        if ($u === null) {
            throw ApiException::unauthorized('This account no longer exists.');
        }
        return $u;
    }

    private static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
