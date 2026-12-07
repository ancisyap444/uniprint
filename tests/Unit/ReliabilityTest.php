<?php
declare(strict_types=1);

namespace UniPrint\Tests\Unit;

use PHPUnit\Framework\TestCase;
use UniPrint\Services\Audit;
use UniPrint\Services\EmailQueue;

/** Email retry schedule and the audit hash chain. */
final class ReliabilityTest extends TestCase
{
    public function testEmailRetriesBackOffExponentially(): void
    {
        self::assertSame([60, 300, 1500, 7500], array_map([EmailQueue::class, 'backoffSeconds'], [1, 2, 3, 4]));
    }

    private static function row(array $over = []): array
    {
        return $over + [
            'prev_hash' => str_repeat('0', 64),
            'actor_user_id' => 1,
            'actor_role' => 'admin',
            'action' => 'pricing.updated',
            'entity_type' => 'pricing',
            'entity_id' => null,
            'summary' => 'Pricing changed: rates.A4.bw 2 -> 2.5',
            'before_json' => '{"rates":{"A4":{"bw":2}}}',
            'after_json' => '{"rates":{"A4":{"bw":2.5}}}',
            'ip' => '127.0.0.1',
            'created_at' => '2026-12-07 12:00:00',
        ];
    }

    public function testAuditHashIsDeterministic(): void
    {
        self::assertSame(Audit::hash(self::row()), Audit::hash(self::row()));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', Audit::hash(self::row()));
    }

    public function testChangingAnyFieldChangesTheHash(): void
    {
        $original = Audit::hash(self::row());
        foreach ([
            'summary' => 'Pricing changed: nothing',
            'after_json' => '{"rates":{"A4":{"bw":0.5}}}',
            'actor_user_id' => 2,
            'created_at' => '2026-12-07 12:00:01',
            'ip' => '10.0.0.9',
            'prev_hash' => str_repeat('f', 64),
        ] as $field => $value) {
            self::assertNotSame($original, Audit::hash(self::row([$field => $value])), "editing $field must break the hash");
        }
    }

    public function testRowsAreChained(): void
    {
        $first = self::row();
        $first['hash'] = Audit::hash($first);
        $second = self::row(['prev_hash' => $first['hash'], 'action' => 'inventory.restocked']);
        $second['hash'] = Audit::hash($second);

        // Tamper with the first row: its recomputed hash no longer matches what row two points to.
        $tampered = self::row(['summary' => 'nothing to see here']);
        self::assertNotSame($second['prev_hash'], Audit::hash($tampered));
    }
}
