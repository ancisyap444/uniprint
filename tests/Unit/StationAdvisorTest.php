<?php
declare(strict_types=1);

namespace UniPrint\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use UniPrint\Services\StationAdvisor;

final class StationAdvisorTest extends TestCase
{
    private DateTimeImmutable $noon;

    protected function setUp(): void
    {
        $this->noon = new DateTimeImmutable('2026-12-07 12:00:00');
    }

    private static function station(int $id, array $over = []): array
    {
        return $over + [
            'id' => $id,
            'name' => "Station $id",
            'status' => 'open',
            'color_capable' => true,
            'pages_per_minute' => 30,
            'opens_at' => '07:30',
            'closes_at' => '19:00',
            'queue' => [],
            'stock' => ['paper:A4' => ['quantity' => 5000, 'reorder_level' => 1000]],
        ];
    }

    private static function job(array $over = []): array
    {
        return $over + ['total_sides' => 30, 'total_sheets' => 30, 'color_pages' => 0, 'bw_pages' => 30, 'copies' => 1, 'paper_size' => 'A4', 'rush' => false];
    }

    /** 10 queued jobs of 30 sides each at 30 ppm = 10 x (1 + 1) = 20 minutes of waiting. */
    private static function busyQueue(): array
    {
        return array_fill(0, 10, ['status' => 'queued', 'rush' => false, 'total_sides' => 30]);
    }

    public function testPicksTheStationThatFinishesFirst(): void
    {
        $r = StationAdvisor::rank([self::station(1, ['queue' => self::busyQueue()]), self::station(2)], self::job(), $this->noon);
        self::assertSame(2, $r['recommended_id']);
        self::assertSame(2, $r['stations'][0]['ready_in_minutes'], '30 sides at 30 ppm + 1 min handling');
        self::assertContains('recommended', $r['stations'][0]['badges']);
        self::assertSame('20 min faster than Station 1', $r['stations'][0]['reasons'][0]);
    }

    public function testFastPrinterCanBeatAShortLine(): void
    {
        $slowEmpty = self::station(1, ['pages_per_minute' => 5]);            // 300 sides / 5 = 60 min
        $fastBusy = self::station(2, ['pages_per_minute' => 60, 'queue' => [['status' => 'queued', 'rush' => false, 'total_sides' => 600]]]);
        $r = StationAdvisor::rank([$slowEmpty, $fastBusy], self::job(['total_sides' => 300, 'total_sheets' => 300]), $this->noon);
        self::assertSame(2, $r['recommended_id']);
    }

    public function testColorJobSkipsBlackAndWhiteStation(): void
    {
        $r = StationAdvisor::rank([self::station(1, ['color_capable' => false]), self::station(2, ['queue' => self::busyQueue()])], self::job(['color_pages' => 2, 'bw_pages' => 28]), $this->noon);
        self::assertSame(2, $r['recommended_id']);
        $bw = array_values(array_filter($r['stations'], fn ($s) => $s['id'] === 1))[0];
        self::assertFalse($bw['eligible']);
        self::assertContains('Prints black & white only', $bw['blockers']);
    }

    public function testNotEnoughPaperIsABlockerAndLowPaperIsAPenalty(): void
    {
        $empty = self::station(1, ['stock' => ['paper:A4' => ['quantity' => 10, 'reorder_level' => 100]]]);
        $low = self::station(2, ['stock' => ['paper:A4' => ['quantity' => 120, 'reorder_level' => 100]]]);
        $r = StationAdvisor::rank([$empty, $low], self::job(), $this->noon);
        $byId = array_column($r['stations'], null, 'id');
        self::assertContains('Not enough A4 paper', $byId[1]['blockers']);
        self::assertTrue($byId[2]['eligible']);
        self::assertContains('Low on A4 paper', $byId[2]['notes']);
        self::assertSame($byId[2]['ready_in_minutes'] + 5, $byId[2]['score']);
    }

    public function testRushJobOnlyWaitsForPrintingAndOtherRushJobs(): void
    {
        $queue = [['status' => 'printing', 'rush' => false, 'total_sides' => 30], ...self::busyQueue()];
        $normal = StationAdvisor::rank([self::station(1, ['queue' => $queue])], self::job(), $this->noon)['stations'][0];
        $rush = StationAdvisor::rank([self::station(1, ['queue' => $queue])], self::job(['rush' => true]), $this->noon)['stations'][0];
        self::assertSame(11, $normal['jobs_ahead']);
        self::assertSame(1, $rush['jobs_ahead']);
        self::assertLessThan($normal['ready_in_minutes'], $rush['ready_in_minutes']);
    }

    public function testClosedStationStartsWhenItOpens(): void
    {
        $evening = new DateTimeImmutable('2026-12-07 20:00:00');
        $r = StationAdvisor::rank([self::station(1)], self::job(), $evening)['stations'][0];
        self::assertSame('07:32', $r['ready_by'], 'opens 07:30 tomorrow, then 2 minutes of printing');
        self::assertContains('Closed now, opens 07:30 tomorrow', $r['notes']);
    }

    public function testNothingEligibleMeansNoRecommendation(): void
    {
        $r = StationAdvisor::rank([self::station(1, ['status' => 'maintenance'])], self::job(), $this->noon);
        self::assertNull($r['recommended_id']);
        self::assertSame([], $r['stations'][0]['badges']);
    }
}
