<?php
declare(strict_types=1);

namespace UniPrint\Support;

/**
 * Generates small, valid PDF files (no libraries). Used for the demo sample document
 * and the automated tests. Pages listed in $colorPages get a colored "chart" so that
 * ColorSense detects them as color pages; all other pages are black text only.
 */
final class SamplePdf
{
    public static function make(int $pages, array $colorPages = [], string $title = 'UniPrint Sample Report'): string
    {
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';

        $kids = [];
        $next = 5;
        for ($p = 1; $p <= $pages; $p++) {
            $pageObj = $next++;
            $contentObj = $next++;
            $kids[] = "$pageObj 0 R";

            $isColor = in_array($p, $colorPages, true);
            $stream = "BT /F2 22 Tf 60 770 Td (" . self::esc($title) . ") Tj ET\n";
            $stream .= "BT /F1 11 Tf 60 748 Td (Page $p of $pages" . ($isColor ? ' - contains a color chart' : ' - black and white text') . ") Tj ET\n";
            $y = 712;
            for ($line = 0; $line < 22; $line++) {
                $text = 'Lorem ipsum dolor sit amet, consectetur adipiscing elit. Line ' . ($line + 1) . ' of the sample text body.';
                $stream .= "BT /F1 10 Tf 60 $y Td (" . self::esc($text) . ") Tj ET\n";
                $y -= 16;
            }
            if ($isColor) {
                // a small bar chart in orange, teal and blue
                $bars = [['1 0.35 0.21', 120], ['0.07 0.6 0.55', 170], ['0.2 0.4 0.9', 90], ['1 0.35 0.21', 140]];
                $x = 80;
                foreach ($bars as [$rgb, $h]) {
                    $stream .= "$rgb rg $x 120 60 $h re f\n";
                    $x += 90;
                }
                $stream .= "0 0 0 rg\n";
            } else {
                $stream .= "0.85 g 60 120 440 180 re f 0 g\n";   // grey box (still black & white)
            }
            $objects[$pageObj] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents $contentObj 0 R >>";
            $objects[$contentObj] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . "] /Count $pages >>";
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "$num 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $count = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 $count\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
        return $pdf;
    }

    private static function esc(string $s): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
    }
}
