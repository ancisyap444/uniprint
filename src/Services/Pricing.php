<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\ApiException;
use UniPrint\Core\Database;

/**
 * Computes the price of a print job. Used for the live quote AND again on the server
 * when the job is created, so the client can never choose its own price.
 *
 *   print cost = (B&W sides x B&W rate + color sides x color rate) x copies
 *   - bulk discount (10% when 100+ printed sides)
 *   + binding fee per copy  + rush fee
 *
 * ColorSense ("auto" mode): only the pages the browser detected as colored are charged
 * at the color rate; every other page is charged as black & white.
 */
final class Pricing
{
    public const SIZES = ['A4', 'Letter', 'Legal'];
    public const MODES = ['bw', 'color', 'auto'];
    public const BINDINGS = ['none', 'staple', 'spiral'];

    /** Rates table: ['A4' => ['bw' => 2.0, 'color' => 8.0], ...] */
    public static function rates(): array
    {
        $rates = [];
        foreach (Database::all('SELECT paper_size, color, price_per_side FROM pricing_rules') as $r) {
            $rates[$r['paper_size']][$r['color']] = (float) $r['price_per_side'];
        }
        return $rates;
    }

    public static function fees(): array
    {
        return [
            'staple'             => Settings::float('fee_staple', 2.00),
            'spiral'             => Settings::float('fee_spiral', 35.00),
            'rush'               => Settings::float('fee_rush', 15.00),
            'bulk_min_sides'     => (int) Settings::float('bulk_min_sides', 100),
            'bulk_discount_pct'  => Settings::float('bulk_discount_pct', 10),
        ];
    }

    /**
     * Turns "1-3, 5, 8-9" into [1,2,3,5,8,9]. Empty means all pages.
     * Throws a 422 on the page_range field when the text is invalid or out of range.
     */
    public static function parsePageRange(?string $range, int $pageCount): array
    {
        $range = trim((string) $range);
        if ($range === '' || strtolower($range) === 'all') {
            return range(1, max(1, $pageCount));
        }
        $pages = [];
        foreach (explode(',', $range) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (!preg_match('/^(\d+)\s*(?:-\s*(\d+))?$/', $part, $m)) {
                throw ApiException::validation(['page_range' => "\"$part\" is not a valid page or range. Use a format like 1-3, 5."]);
            }
            $start = (int) $m[1];
            $end = isset($m[2]) ? (int) $m[2] : $start;
            if ($start < 1 || $end > $pageCount || $start > $end) {
                throw ApiException::validation(['page_range' => "Pages must be between 1 and $pageCount (got \"$part\")."]);
            }
            for ($p = $start; $p <= $end; $p++) {
                $pages[$p] = true;
            }
        }
        if (!$pages) {
            throw ApiException::validation(['page_range' => 'Select at least one page.']);
        }
        $list = array_keys($pages);
        sort($list);
        return $list;
    }

    /**
     * @param array $o  keys: page_count, page_range, detected_color_pages (int[]), copies,
     *                  paper_size, color_mode, duplex, binding, rush
     */
    public static function quote(array $o, ?array $rates = null, ?array $fees = null): array
    {
        $rates ??= self::rates();
        $fees ??= self::fees();

        $pages = self::parsePageRange($o['page_range'] ?? null, (int) $o['page_count']);
        $n = count($pages);
        $copies = max(1, (int) ($o['copies'] ?? 1));
        $size = $o['paper_size'] ?? 'A4';
        $mode = $o['color_mode'] ?? 'bw';
        $duplex = (bool) ($o['duplex'] ?? false);
        $binding = $o['binding'] ?? 'none';
        $rush = (bool) ($o['rush'] ?? false);

        $detected = array_values(array_unique(array_map('intval', (array) ($o['detected_color_pages'] ?? []))));
        $detectedInSelection = array_values(array_intersect($pages, $detected));

        $colorPages = match ($mode) {
            'color' => $n,
            'auto'  => count($detectedInSelection),
            default => 0,
        };
        $bwPages = $n - $colorPages;

        $bwRate = $rates[$size]['bw'] ?? 2.0;
        $colorRate = $rates[$size]['color'] ?? 8.0;

        $sheetsPerCopy = $duplex ? (int) ceil($n / 2) : $n;
        $totalSides = $n * $copies;
        $totalSheets = $sheetsPerCopy * $copies;

        $lines = [];
        $bwCost = $bwPages * $bwRate * $copies;
        $colorCost = $colorPages * $colorRate * $copies;
        if ($bwPages > 0) {
            $lines[] = ['label' => "B&W: $bwPages page(s) × $copies cop" . ($copies > 1 ? 'ies' : 'y') . " @ ₱" . number_format($bwRate, 2), 'amount' => round($bwCost, 2)];
        }
        if ($colorPages > 0) {
            $lines[] = ['label' => "Color: $colorPages page(s) × $copies cop" . ($copies > 1 ? 'ies' : 'y') . " @ ₱" . number_format($colorRate, 2), 'amount' => round($colorCost, 2)];
        }

        $printCost = $bwCost + $colorCost;
        $discount = 0.0;
        if ($totalSides >= $fees['bulk_min_sides']) {
            $discount = round($printCost * $fees['bulk_discount_pct'] / 100, 2);
            $lines[] = ['label' => "Bulk discount ({$fees['bulk_discount_pct']}% for {$fees['bulk_min_sides']}+ sides)", 'amount' => -$discount];
        }
        if ($binding !== 'none') {
            $fee = ($binding === 'spiral' ? $fees['spiral'] : $fees['staple']) * $copies;
            $lines[] = ['label' => ucfirst($binding) . " binding × $copies", 'amount' => round($fee, 2)];
        } else {
            $fee = 0.0;
        }
        $rushFee = $rush ? $fees['rush'] : 0.0;
        if ($rush) {
            $lines[] = ['label' => 'Rush (priority in queue)', 'amount' => round($rushFee, 2)];
        }

        $total = round($printCost - $discount + $fee + $rushFee, 2);

        // What ColorSense saved compared with printing everything in color
        $allColorCost = $n * $colorRate * $copies;
        $colorSenseSavings = $mode === 'auto' ? round($allColorCost - $printCost, 2) : 0.0;

        return [
            'pages'                => $pages,
            'pages_selected'       => $n,
            'color_pages'          => $colorPages,
            'bw_pages'             => $bwPages,
            'color_page_numbers'   => $mode === 'color' ? $pages : ($mode === 'auto' ? $detectedInSelection : []),
            'copies'               => $copies,
            'total_sides'          => $totalSides,
            'total_sheets'         => $totalSheets,
            'sheets_saved'         => $totalSides - $totalSheets,
            'colorsense_savings'   => $colorSenseSavings,
            'lines'                => $lines,
            'amount'               => $total,
        ];
    }
}
