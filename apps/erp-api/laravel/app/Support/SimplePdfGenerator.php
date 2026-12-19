<?php

namespace App\Support;

/**
 * Generates a valid single-page PDF 1.4 document with Helvetica text lines (zero external deps),
 * used by DemoAuditSeeder so "View PDF" renders the actual invoice content in any browser PDF viewer.
 */
class SimplePdfGenerator
{
    /**
     * @param  array<int, string>  $lines
     */
    public static function render(array $lines): string
    {
        $contentCommands = ["BT", "/F1 11 Tf", "48 760 Td", "16 TL"];
        foreach ($lines as $idx => $line) {
            $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $line);
            $safe = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $ascii !== false ? $ascii : $line);
            if ($idx === 0) {
                $contentCommands[] = "/F2 15 Tf ({$safe}) Tj /F1 10 Tf";
            } else {
                $contentCommands[] = "T* ({$safe}) Tj";
            }
        }
        $contentCommands[] = "ET";
        $stream = implode("\n", $contentCommands);
        $streamLen = strlen($stream);

        $objects = [
            1 => "<< /Type /Catalog /Pages 2 0 R >>",
            2 => "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
            3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>",
            4 => "<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>",
            5 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>",
            6 => "<< /Length {$streamLen} >>\nstream\n{$stream}\nendstream",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF";

        return $pdf;
    }
}
