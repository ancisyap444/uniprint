<?php
declare(strict_types=1);

namespace UniPrint\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UniPrint\Core\ApiException;
use UniPrint\Services\Pricing;

final class PricingTest extends TestCase
{
    private const RATES = ['A4' => ['bw' => 2.0, 'color' => 8.0], 'Letter' => ['bw' => 2.0, 'color' => 8.0], 'Legal' => ['bw' => 3.0, 'color' => 10.0]];
    private const FEES = ['staple' => 2.0, 'spiral' => 35.0, 'rush' => 15.0, 'bulk_min_sides' => 100, 'bulk_discount_pct' => 10.0];

    private function quote(array $options): array
    {
        return Pricing::quote($options, self::RATES, self::FEES);
    }

    public function testPageRangeParsing(): void
    {
        self::assertSame([1, 2, 3, 5], Pricing::parsePageRange('1-3, 5', 10));
        self::assertSame([1, 2, 3, 4], Pricing::parsePageRange('', 4), 'empty range means all pages');
    }

    #[DataProvider('badRanges')]
    public function testInvalidPageRangeIs422(string $range): void
    {
        try {
            Pricing::parsePageRange($range, 10);
            self::fail("\"$range\" should be rejected");
        } catch (ApiException $e) {
            self::assertSame(422, $e->status);
            self::assertArrayHasKey('page_range', $e->fields);
        }
    }

    public static function badRanges(): array
    {
        return [['0-2'], ['5-3'], ['abc'], ['1-11']];
    }

    public function testBlackAndWhite(): void
    {
        self::assertSame(20.0, $this->quote(['page_count' => 10, 'color_mode' => 'bw', 'copies' => 1])['amount']);
    }

    public function testColorSenseChargesColorOnlyForColorPages(): void
    {
        $q = $this->quote(['page_count' => 30, 'color_mode' => 'auto', 'detected_color_pages' => [2, 9, 17], 'copies' => 1]);
        self::assertSame(78.0, $q['amount'], '27 x 2 + 3 x 8');
        self::assertSame(162.0, $q['colorsense_savings'], 'compared with all-color printing');
    }

    public function testDuplexSheetsAndSides(): void
    {
        $q = $this->quote(['page_count' => 9, 'color_mode' => 'bw', 'duplex' => true, 'copies' => 2]);
        self::assertSame(18, $q['total_sides']);
        self::assertSame(10, $q['total_sheets']);
    }

    public function testBulkDiscountSpiralAndRush(): void
    {
        $q = $this->quote(['page_count' => 100, 'color_mode' => 'bw', 'rush' => true, 'binding' => 'spiral']);
        self::assertSame(230.0, $q['amount'], '200 - 20 + 35 + 15');
    }

    public function testLegalColor(): void
    {
        self::assertSame(50.0, $this->quote(['page_count' => 5, 'color_mode' => 'color', 'paper_size' => 'Legal'])['amount']);
    }
}
