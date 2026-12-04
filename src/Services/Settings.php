<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\Database;

/** Key-value settings stored in the `settings` table (fees, thresholds, maintenance timestamps). */
final class Settings
{
    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach (Database::all('SELECT `key`, `value` FROM settings') as $row) {
                self::$cache[$row['key']] = $row['value'];
            }
        }
        return self::$cache;
    }

    public static function get(string $key, string $default = ''): string
    {
        return self::all()[$key] ?? $default;
    }

    public static function float(string $key, float $default = 0.0): float
    {
        $v = self::all()[$key] ?? null;
        return $v === null ? $default : (float) $v;
    }

    public static function set(string $key, string $value): void
    {
        Database::query(
            'INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
            [$key, $value]
        );
        self::$cache = null;
    }
}
