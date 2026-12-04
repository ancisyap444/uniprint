<?php
declare(strict_types=1);

namespace UniPrint\Services;

/**
 * Counts the pages of a PDF on the server without external libraries.
 *
 * A PDF stores its pages in a "page tree". The root node looks like
 *     << /Type /Pages /Kids [...] /Count 12 >>
 * so the largest /Count on a /Type /Pages object is the total page count.
 * Newer PDFs compress these objects inside "object streams", so we also
 * inflate compressed streams and search inside them.
 *
 * Returns null if the count cannot be determined (the API then falls back
 * to the count computed in the browser by PDF.js and marks it as such).
 */
final class PdfInspector
{
    public static function isPdf(string $path): bool
    {
        $fh = fopen($path, 'rb');
        $head = $fh ? fread($fh, 1024) : '';
        if ($fh) {
            fclose($fh);
        }
        return is_string($head) && str_contains($head, '%PDF-');
    }

    public static function countPages(string $path): ?int
    {
        $data = @file_get_contents($path);
        if ($data === false || $data === '') {
            return null;
        }

        $best = self::maxPagesCount($data);

        // Look inside compressed object streams (PDF 1.5+)
        if (preg_match_all('/<<(.{0,400}?)>>\s*stream\r?\n/s', $data, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[1] as $i => $dict) {
                if (!str_contains($dict[0], '/ObjStm') || !str_contains($dict[0], '/FlateDecode')) {
                    continue;
                }
                $start = $matches[0][$i][1] + strlen($matches[0][$i][0]);
                $end = strpos($data, 'endstream', $start);
                if ($end === false) {
                    continue;
                }
                $inflated = @gzuncompress(substr($data, $start, $end - $start));
                if ($inflated === false) {
                    $inflated = @gzinflate(substr($data, $start + 2, $end - $start - 2));
                }
                if (is_string($inflated)) {
                    $best = max($best ?? 0, self::maxPagesCount($inflated) ?? 0) ?: $best;
                }
            }
        }

        if ($best !== null && $best > 0) {
            return $best;
        }

        // Last resort: count individual /Type /Page objects (not /Pages)
        $leaf = preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $data);
        return $leaf > 0 ? $leaf : null;
    }

    private static function maxPagesCount(string $data): ?int
    {
        $max = null;
        // Find dictionaries containing /Type /Pages and read their /Count
        if (preg_match_all('#/Type\s*/Pages\b#', $data, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $hit) {
                $pos = $hit[1];
                $windowStart = max(0, $pos - 250);
                $window = substr($data, $windowStart, 500);
                if (preg_match_all('#/Count\s+(\d+)#', $window, $c)) {
                    foreach ($c[1] as $count) {
                        $max = max($max ?? 0, (int) $count);
                    }
                }
            }
        }
        return $max;
    }
}
