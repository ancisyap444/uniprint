<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\Database;
use UniPrint\Core\Request;

/**
 * Tamper-evident audit trail of staff and admin actions (price changes, restocks,
 * job status changes, cancellations and refunds, ticket replies, station changes, sign-ins).
 *
 * Each row stores prev_hash (the hash of the row before it) and its own
 * hash = SHA-256(prev_hash + its fields). Editing or deleting any row breaks every hash
 * after it, which verify() reports. The newest hash is kept in audit_chain_head; locking
 * that one row makes concurrent writers take turns, so the chain never forks.
 */
final class Audit
{
    private static ?int $actorId = null;
    private static string $actorRole = 'system';
    private static ?string $ip = null;

    /** Called by the router once the user is known. */
    public static function setContext(Request $request): void
    {
        self::$actorId = $request->user ? $request->userId() : null;
        self::$actorRole = $request->user ? $request->role() : 'guest';
        self::$ip = $request->ip();
    }

    /** For actions done by the system itself (scheduled cleanup). */
    public static function asSystem(): void
    {
        self::$actorId = null;
        self::$actorRole = 'system';
        self::$ip = null;
    }

    public static function actorRole(): string
    {
        return self::$actorRole;
    }

    public static function record(
        string $action,
        string $entityType,
        string|int|null $entityId,
        string $summary,
        ?array $before = null,
        ?array $after = null,
        ?int $actorId = null,
        ?string $actorRole = null
    ): void {
        Database::transaction(function () use ($action, $entityType, $entityId, $summary, $before, $after, $actorId, $actorRole) {
            $head = Database::one('SELECT last_hash FROM audit_chain_head WHERE id = 1 FOR UPDATE');
            if ($head === null) {
                Database::insert('audit_chain_head', ['id' => 1, 'last_hash' => str_repeat('0', 64)]);
                $head = Database::one('SELECT last_hash FROM audit_chain_head WHERE id = 1 FOR UPDATE');
            }
            $row = [
                'actor_user_id' => $actorId ?? self::$actorId,
                'actor_role'    => $actorRole ?? self::$actorRole,
                'action'        => $action,
                'entity_type'   => $entityType,
                'entity_id'     => $entityId === null ? null : (string) $entityId,
                'summary'       => mb_substr($summary, 0, 255),
                'before_json'   => $before === null ? null : self::json($before),
                'after_json'    => $after === null ? null : self::json($after),
                'ip'            => self::$ip,
                'created_at'    => date('Y-m-d H:i:s'),
                'prev_hash'     => $head['last_hash'],
            ];
            $row['hash'] = self::hash($row);
            Database::insert('audit_log', $row);
            Database::update('audit_chain_head', ['last_hash' => $row['hash']], 'id = 1');
        });
    }

    /** The hash covers every field that matters, joined with a separator that cannot appear in them. */
    public static function hash(array $row): string
    {
        return hash('sha256', implode("\x1F", [
            $row['prev_hash'],
            (string) ($row['actor_user_id'] ?? ''),
            $row['actor_role'],
            $row['action'],
            $row['entity_type'],
            (string) ($row['entity_id'] ?? ''),
            $row['summary'],
            (string) ($row['before_json'] ?? ''),
            (string) ($row['after_json'] ?? ''),
            (string) ($row['ip'] ?? ''),
            $row['created_at'],
        ]));
    }

    /**
     * Re-computes the whole chain.
     * @return array{ok: bool, checked: int, broken_at: ?int, reason: ?string}
     */
    public static function verify(): array
    {
        return Database::transaction(function () {   // one consistent snapshot of the table
            $expectedPrev = str_repeat('0', 64);
            $checked = 0;
            $lastId = 0;
            do {
                $rows = Database::all('SELECT * FROM audit_log WHERE id > ? ORDER BY id LIMIT 1000', [$lastId]);
                foreach ($rows as $row) {
                    $checked++;
                    $lastId = (int) $row['id'];
                    if ($row['prev_hash'] !== $expectedPrev) {
                        return ['ok' => false, 'checked' => $checked, 'broken_at' => $lastId, 'reason' => 'A row before this one was changed or deleted.'];
                    }
                    if (self::hash($row) !== $row['hash']) {
                        return ['ok' => false, 'checked' => $checked, 'broken_at' => $lastId, 'reason' => 'This row was edited after it was written.'];
                    }
                    $expectedPrev = $row['hash'];
                }
            } while (count($rows) === 1000);

            $head = (string) Database::value('SELECT last_hash FROM audit_chain_head WHERE id = 1');
            if ($head !== '' && $head !== $expectedPrev) {
                return ['ok' => false, 'checked' => $checked, 'broken_at' => null, 'reason' => 'The newest entries were deleted.'];
            }
            return ['ok' => true, 'checked' => $checked, 'broken_at' => null, 'reason' => null];
        });
    }

    private static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
