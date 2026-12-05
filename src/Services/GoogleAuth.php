<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\ApiException;
use UniPrint\Core\Config;
use UniPrint\Core\Http;

/**
 * EXTERNAL API: Google Identity Services ("Sign in with Google").
 * GET https://oauth2.googleapis.com/tokeninfo?id_token=...  -> 200 { aud, email, email_verified }
 * The token is accepted only if aud is our Client ID and the email is verified.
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
