<?php
declare(strict_types=1);

namespace UniPrint\Core;

/**
 * Thrown anywhere in the API to stop the request and return a JSON error:
 *   { "error": { "code": "...", "message": "...", "fields": { ... } } }
 */
final class ApiException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = []
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $message): self
    {
        return new self(400, 'bad_request', $message);
    }

    public static function unauthorized(string $message = 'Please sign in to continue.'): self
    {
        return new self(401, 'unauthorized', $message);
    }

    public static function forbidden(string $message = 'You are not allowed to do this.'): self
    {
        return new self(403, 'forbidden', $message);
    }

    public static function notFound(string $message = 'Not found.'): self
    {
        return new self(404, 'not_found', $message);
    }

    public static function conflict(string $message): self
    {
        return new self(409, 'conflict', $message);
    }

    public static function validation(array $fields, string $message = 'Please check the highlighted fields.'): self
    {
        return new self(422, 'validation_failed', $message, $fields);
    }

    public static function tooMany(string $message): self
    {
        return new self(429, 'too_many_requests', $message);
    }

    public static function upstream(string $message): self
    {
        return new self(502, 'upstream_error', $message);
    }
}
