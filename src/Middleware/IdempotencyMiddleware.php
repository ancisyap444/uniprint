<?php
declare(strict_types=1);

namespace UniPrint\Middleware;

use UniPrint\Core\ApiException;
use UniPrint\Core\Database;
use UniPrint\Core\Request;
use UniPrint\Core\Response;

/**
 * Idempotency-Key support for signed-in POST/PATCH/PUT requests.
 *
 * A client that is not sure its request went through (timeout, lost connection, double click)
 * can send it again with the same Idempotency-Key header:
 *   - first time:            the request runs and its response is saved
 *   - same key, same body:   the saved response is replayed (header Idempotent-Replayed: true),
 *                            so the job is created / the payment is taken only once
 *   - still running:         409 idempotency_in_progress
 *   - same key, other body:  422 idempotency_key_reused
 * Failed requests (4xx/5xx) free the key so the client can fix the input and retry.
 * Keys are kept for 24 hours (Maintenance cleans them up).
 */
final class IdempotencyMiddleware
{
    private const HEADER = 'idempotency-key';

    /** Returns a saved response to replay, or null to run the handler. */
    public static function before(Request $request): ?Response
    {
        $key = self::key($request);
        if ($key === null) {
            return null;
        }
        $hash = self::requestHash($request);
        try {
            Database::insert('idempotency_keys', [
                'user_id' => $request->userId(),
                'idem_key' => $key,
                'method' => $request->method,
                'path' => mb_substr($request->path, 0, 200),
                'request_hash' => $hash,
            ]);
            return null;   // we own this key now
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) {   // 1062 = duplicate key
                throw $e;
            }
        }

        $saved = Database::one('SELECT * FROM idempotency_keys WHERE user_id = ? AND idem_key = ?', [$request->userId(), $key]);
        if ($saved === null) {
            return null;   // freed between our insert and this read: just run it
        }
        if (!hash_equals($saved['request_hash'], $hash)) {
            throw new ApiException(422, 'idempotency_key_reused', 'This Idempotency-Key was already used for a different request. Use a new key for a new request.');
        }
        if ($saved['state'] !== 'done') {
            throw new ApiException(409, 'idempotency_in_progress', 'The first request with this Idempotency-Key is still being processed. Try again in a moment.');
        }
        $response = new Response((int) $saved['response_status'], json_decode((string) $saved['response_body'], true));
        $response->headers['Idempotent-Replayed'] = 'true';
        return $response;
    }

    /** Saves a successful response so a retry gets the same answer. */
    public static function after(Request $request, Response $response): void
    {
        $key = self::key($request);
        if ($key === null) {
            return;
        }
        if ($response->status >= 400 || $response->raw || $response->stream !== null) {
            self::release($request);
            return;
        }
        Database::update('idempotency_keys', [
            'state' => 'done',
            'response_status' => $response->status,
            'response_body' => json_encode($response->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
        ], 'user_id = ? AND idem_key = ?', [$request->userId(), $key]);
    }

    /** The handler failed: free the key so the request can be retried. */
    public static function release(Request $request): void
    {
        $key = self::key($request);
        if ($key !== null) {
            Database::query(
                "DELETE FROM idempotency_keys WHERE user_id = ? AND idem_key = ? AND state = 'processing'",
                [$request->userId(), $key]
            );
        }
    }

    private static function key(Request $request): ?string
    {
        if (!in_array($request->method, ['POST', 'PUT', 'PATCH'], true) || !$request->user) {
            return null;
        }
        $key = trim((string) $request->header(self::HEADER));
        if ($key === '') {
            return null;
        }
        if (!preg_match('/^[A-Za-z0-9_\-:.]{8,80}$/', $key)) {
            throw new ApiException(400, 'invalid_idempotency_key', 'Idempotency-Key must be 8 to 80 letters, digits, dashes or underscores (a UUID works).');
        }
        return $key;
    }

    /** Fingerprint of the request: method, path, body, form fields and uploaded file contents. */
    private static function requestHash(Request $request): string
    {
        $parts = [$request->method, $request->path, $request->rawBody(), json_encode($_POST)];
        foreach ($_FILES as $name => $f) {
            $parts[] = $name . ':' . (is_string($f['tmp_name'] ?? null) && is_file($f['tmp_name']) ? sha1_file($f['tmp_name']) : '');
        }
        return hash('sha256', implode("\n", $parts));
    }
}
