<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\ApiException;
use UniPrint\Core\Config;
use UniPrint\Core\Http;

/**
 * EXTERNAL API: Google Identity Services ("Sign in with Google").
 *
 * 1. The browser shows Google's button and receives an ID token (a JWT signed by Google).
 * 2. The browser sends it to our API: POST /api/auth/google { "credential": "<id token>" }
 * 3. We ask Google if it is genuine:
 *      GET https://oauth2.googleapis.com/tokeninfo?id_token=<id token>
 *      Success: 200 OK { "aud": "<client id>", "sub": "...", "email": "...", "email_verified": "true", ... }
 * 4. We check the token was issued for OUR client id (aud) and the email is verified.
 */
final class GoogleAuth
{
    public static function verify(string $idToken): array
    {
        $clientId = (string) Config::get('google.client_id');
        if ($clientId === '') {
            throw new ApiException(503, 'google_not_configured', 'Google sign-in is not configured on this server.');
        }

        $res = Http::request('GET', 'https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($idToken));
        if ($res['error']) {
            throw ApiException::upstream('Could not reach Google to verify the sign-in: ' . $res['error']);
        }
        if ($res['status'] !== 200 || !$res['json']) {
            throw ApiException::unauthorized('Google rejected this sign-in token.');
        }
        $info = $res['json'];

        if (($info['aud'] ?? '') !== $clientId) {
            throw ApiException::unauthorized('This Google token was issued for a different app.');
        }
        if (!in_array($info['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)) {
            throw ApiException::unauthorized('Invalid token issuer.');
        }
        if (($info['email_verified'] ?? '') !== 'true' && ($info['email_verified'] ?? false) !== true) {
            throw ApiException::unauthorized('Your Google email address is not verified.');
        }
        return $info;
    }
}
