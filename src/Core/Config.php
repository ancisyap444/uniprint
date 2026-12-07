<?php
declare(strict_types=1);

namespace UniPrint\Core;

/**
 * Reads config/config.php (or the example file) and exposes values with dot notation.
 * Environment variables override the file (Docker, CI, the test runner): see ENV below.
 */
final class Config
{
    /** Environment variable => config key. */
    private const ENV = [
        'UNIPRINT_APP_URL'        => 'app_url',
        'UNIPRINT_DEBUG'          => 'debug',
        'UNIPRINT_DB_HOST'        => 'db.host',
        'UNIPRINT_DB_PORT'        => 'db.port',
        'UNIPRINT_DB_NAME'        => 'db.name',
        'UNIPRINT_DB_USER'        => 'db.user',
        'UNIPRINT_DB_PASS'        => 'db.pass',
        'UNIPRINT_JWT_SECRET'     => 'jwt_secret',
        'UNIPRINT_BREVO_API_KEY'  => 'brevo.api_key',
        'UNIPRINT_BREVO_SENDER'   => 'brevo.sender_email',
        'UNIPRINT_GOOGLE_CLIENT_ID' => 'google.client_id',
        'UNIPRINT_QUEUE_DRAIN_AFTER_RESPONSE' => 'queue.drain_after_response',
        'UNIPRINT_AUTH_REUSE_GRACE' => 'auth.reuse_grace_seconds',   // tests set 0
    ];

    private static array $values = [];

    public static function load(): void
    {
        $dir = UNIPRINT_ROOT . '/config';
        $file = is_file($dir . '/config.php') ? $dir . '/config.php' : $dir . '/config.example.php';
        self::$values = require $file;

        foreach (self::ENV as $env => $key) {
            $v = getenv($env);
            if ($v === false || $v === '') {
                continue;
            }
            if (in_array(strtolower($v), ['true', 'false'], true)) {
                $v = strtolower($v) === 'true';
            }
            self::set($key, $v);
        }
    }

    /** Config::get('db.host') */
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = self::$values;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }

    /** Used by tests to override a value at runtime. */
    public static function set(string $key, mixed $val): void
    {
        $ref = &self::$values;
        foreach (explode('.', $key) as $part) {
            if (!isset($ref[$part]) || !is_array($ref[$part])) {
                $ref[$part] = $ref[$part] ?? [];
            }
            $ref = &$ref[$part];
        }
        $ref = $val;
    }
}
