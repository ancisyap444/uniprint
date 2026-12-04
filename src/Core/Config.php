<?php
declare(strict_types=1);

namespace UniPrint\Core;

/** Reads config/config.php (or the example file) and exposes values with dot notation. */
final class Config
{
    private static array $values = [];

    public static function load(): void
    {
        $dir = UNIPRINT_ROOT . '/config';
        $file = is_file($dir . '/config.php') ? $dir . '/config.php' : $dir . '/config.example.php';
        self::$values = require $file;

        // The automated tests run against a separate database (see tests/run.php).
        $testDb = getenv('UNIPRINT_DB_NAME');
        if ($testDb !== false && $testDb !== '') {
            self::$values['db']['name'] = $testDb;
            self::$values['app_url'] = getenv('UNIPRINT_APP_URL') ?: self::$values['app_url'];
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
