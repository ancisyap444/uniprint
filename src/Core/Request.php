<?php
declare(strict_types=1);

namespace UniPrint\Core;

/** Wraps the incoming HTTP request: method, path, query string, JSON body, headers, route params, user. */
final class Request
{
    public array $params = [];      // route parameters, e.g. {ref}
    public ?array $user = null;     // decoded JWT payload after authentication
    private ?array $jsonBody = null;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        private readonly string $rawBody,
        private readonly array $headers,
        private readonly array $cookies = []
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $path = '/' . trim($path, '/');

        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
            }
        }
        // Apache may hide the Authorization header; .htaccess copies it into these variables.
        if (!isset($headers['authorization'])) {
            $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_AUTHORIZATION'] ?? null;
            if ($auth === null && function_exists('getallheaders')) {
                foreach (getallheaders() as $name => $value) {
                    if (strtolower($name) === 'authorization') {
                        $auth = $value;
                    }
                }
            }
            if ($auth !== null) {
                $headers['authorization'] = $auth;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

        return new self($method, $path, $_GET, (string) file_get_contents('php://input'), $headers, $_COOKIE);
    }

    public function cookie(string $name): ?string
    {
        $v = $this->cookies[$name] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    /** True when the browser reached us over HTTPS (directly or through a proxy). */
    public function isSecure(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string) $this->header('x-forwarded-proto')) === 'https';
    }

    public function userAgent(): string
    {
        return mb_substr((string) $this->header('user-agent'), 0, 200);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function rawBody(): string
    {
        return $this->rawBody;
    }

    /** JSON body as an array. Throws 400 if the body is not valid JSON. */
    public function body(): array
    {
        if ($this->jsonBody !== null) {
            return $this->jsonBody;
        }
        $contentType = $this->header('content-type') ?? '';
        if (str_contains($contentType, 'multipart/form-data') || str_contains($contentType, 'application/x-www-form-urlencoded')) {
            return $this->jsonBody = $_POST;
        }
        if (trim($this->rawBody) === '') {
            return $this->jsonBody = [];
        }
        $data = json_decode($this->rawBody, true);
        if (!is_array($data)) {
            throw ApiException::badRequest('The request body must be valid JSON. Did you set the header Content-Type: application/json?');
        }
        return $this->jsonBody = $data;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body()[$key] ?? $default;
    }

    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization');
        if ($auth && preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) {
            return $m[1];
        }
        return null;
    }

    public function ip(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    public function userId(): int
    {
        return (int) ($this->user['sub'] ?? 0);
    }

    public function role(): string
    {
        return (string) ($this->user['role'] ?? '');
    }
}
