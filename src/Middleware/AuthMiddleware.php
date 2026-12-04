<?php
declare(strict_types=1);

namespace UniPrint\Middleware;

use UniPrint\Core\ApiException;
use UniPrint\Core\Jwt;
use UniPrint\Core\Request;

/**
 * Runs before protected endpoints.
 *  1. Authentication: reads "Authorization: Bearer <token>" and verifies the JWT  -> 401 if missing/invalid
 *  2. Authorization:  checks the user's role is allowed on this endpoint           -> 403 if not
 */
final class AuthMiddleware
{
    public static function handle(Request $request, array $allowedRoles): void
    {
        $token = $request->bearerToken();
        if ($token === null) {
            throw ApiException::unauthorized('Missing token. Send the header  Authorization: Bearer <your token>.');
        }

        $payload = Jwt::decode($token);
        $request->user = $payload;

        if ($allowedRoles !== ['*'] && !in_array($payload['role'] ?? '', $allowedRoles, true)) {
            throw ApiException::forbidden('This endpoint is for ' . implode(' / ', $allowedRoles) . ' accounts only.');
        }
    }
}
