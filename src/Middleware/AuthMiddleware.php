<?php
declare(strict_types=1);

namespace UniPrint\Middleware;

use UniPrint\Core\ApiException;
use UniPrint\Core\Jwt;
use UniPrint\Core\Request;

/** Runs before protected endpoints: checks the Bearer JWT (401) and the user's role (403). */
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
