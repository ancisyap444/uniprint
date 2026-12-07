<?php
declare(strict_types=1);

namespace UniPrint\Core;

/** An HTTP response. Controllers return one of these (or a plain array = 200 JSON). */
final class Response
{
    /** For streamed responses (Server-Sent Events): writes the body itself. */
    public ?\Closure $stream = null;

    /** Set-Cookie headers (several are allowed, so they are kept apart from $headers). */
    public array $cookies = [];

    public function __construct(
        public int $status = 200,
        public mixed $body = null,
        public array $headers = ['Content-Type' => 'application/json; charset=utf-8'],
        public bool $raw = false
    ) {
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self($status, $data);
    }

    public static function created(mixed $data): self
    {
        return new self(201, $data);
    }

    public static function noContent(): self
    {
        return new self(204, null);
    }

    public static function error(int $status, string $code, string $message, array $fields = []): self
    {
        $error = ['code' => $code, 'message' => $message];
        if ($fields) {
            $error['fields'] = $fields;
        }
        return new self($status, ['error' => $error]);
    }

    /** Send a file (used for staff downloading a document to print). */
    public static function file(string $path, string $mime, string $downloadName): self
    {
        return new self(200, $path, [
            'Content-Type' => $mime,
            'Content-Length' => (string) filesize($path),
            'Content-Disposition' => 'inline; filename="' . str_replace('"', '', $downloadName) . '"',
            'Cache-Control' => 'private, no-store',
        ], true);
    }

    /** A streamed response: $writer echoes and flushes the body as it goes. */
    public static function stream(callable $writer, array $headers): self
    {
        $r = new self(200, null, $headers);
        $r->stream = \Closure::fromCallable($writer);
        return $r;
    }

    /** Adds a cookie. httpOnly cookies cannot be read by JavaScript, so XSS cannot steal them. */
    public function withCookie(string $name, string $value, int $maxAge, string $path, bool $secure): self
    {
        $this->cookies[] = sprintf(
            '%s=%s; Max-Age=%d; Path=%s; HttpOnly; SameSite=Lax%s',
            $name,
            rawurlencode($value),
            $maxAge,
            $path,
            $secure ? '; Secure' : ''
        );
        return $this;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        foreach ($this->cookies as $cookie) {
            header('Set-Cookie: ' . $cookie, false);
        }
        if ($this->stream !== null) {
            ($this->stream)();
            return;
        }
        if ($this->status === 204) {
            return;
        }
        if ($this->raw) {
            readfile((string) $this->body);
            return;
        }
        echo json_encode($this->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
