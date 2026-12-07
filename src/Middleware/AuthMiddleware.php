<?php
declare(strict_types=1);

namespace UniPrint\Middleware;

use UniPrint\Core\ApiException;
use UniPrint\Core\Jwt;
use UniPrint\Core\Request;
use UniPrint\Services\Sessions;

/**
 * Runs before protected endpoints.
 *  1. Finds the access token: "Authorization: Bearer <jwt>" (API clients) or the httpOnly
 *     up_access cookie (the web app).
 *  2. Cookies are sent by the browser automatically, so cookie requests that change data must
 *     come from our own pages (CSRF check on the Origin header). SameSite=Lax blocks most of
 *     this already; the Origin check is the second lock.
 *  3. Verifies the JWT (401), that its session was not signed out (401), and the role (403).
 */
final class AuthMiddleware
{
    public static function handle(Request $request, array $allowedRoles): void
    {
        $token = $request->bearerToken();
        $via = 'bearer';
        if ($token === null) {
            $token = $request->cookie(Sessions::ACCESS_COOKIE);
            $via = 'cookie';
        }
        if ($token === null) {
            throw ApiException::unauthorized('Missing token. Sign in, or send the header  Authorization: Bearer <your token>.');
        }
        if ($via === 'cookie') {
            self::checkOrigin($request);
        }

        $payload = Jwt::decode($token);
        if (!isset($payload['sid']) || !Sessions::isActive((int) $payload['sid'])) {
            throw ApiException::unauthorized('You were signed out. Please sign in again.');
        }
        $request->user = $payload;

        if ($allowedRoles !== ['*'] && !in_array($payload['role'] ?? '', $allowedRoles, true)) {
            throw ApiException::forbidden('This endpoint is for ' . implode(' / ', $allowedRoles) . ' accounts only.');
        }
    }

    /** Cross-site request forgery guard for cookie-authenticated writes. */
    public static function checkOrigin(Request $request): void
    {
        if (in_array($request->method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        $source = $request->header('origin') ?? $request->header('referer');
        if ($source === null || $source === '' || $source === 'null') {
            if ($source === 'null') {
                throw ApiException::forbidden('Cross-site request blocked.');
            }
            return;   // non-browser client: it has no cookie jar shared with other sites
        }
        $host = parse_url($source, PHP_URL_HOST);
        $port = parse_url($source, PHP_URL_PORT);
        $origin = $host . ($port ? ":$port" : '');
        $ours = (string) $request->header('host');
        if (strcasecmp($origin, $ours) !== 0) {
            throw ApiException::forbidden('Cross-site request blocked: this request did not come from UniPrint.');
        }
    }
}
