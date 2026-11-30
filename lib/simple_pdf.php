<?php
declare(strict_types=1);

function simplePdfEscape(string $value): string
{
    $value = preg_replace('/[^\x20-\x7E]/u', ' ', $value) ?? '';
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $value);
}

/** @param list<string> $lines */
function createSimplePdf(string $title, array $lines): string
{
    $wrapped = [];
    foreach ($lines as $line) {
        $parts = explode("\n", wordwrap((string)$line, 92, "\n", true));
        foreach ($parts as $part) { $wrapped[] = $part; }
    }
    $pages = array_chunk($wrapped, 45);
    if (!$pages) { $pages = [[]]; }
    $objects = [];
    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $pageIds = [];
    $nextId = 4;
    foreach ($pages as $pageIndex => $pageLines) {
        $pageId = $nextId++;
        $contentId = $nextId++;
        $pageIds[] = $pageId . ' 0 R';
        $content = "BT /F1 16 Tf 42 760 Td (" . simplePdfEscape($title) . ") Tj /F1 8 Tf 0 -16 Td (Generated " . date('F j, Y') . " | Page " . ($pageIndex + 1) . " of " . count($pages) . ") Tj /F1 9 Tf 0 -22 Td";
        foreach ($pageLines as $line) {
            $content .= " (" . simplePdfEscape($line) . ") Tj 0 -15 Td";
        }
        $content .= " ET BT /F1 8 Tf 42 24 Td (Schools Division of Leyte - ICT Unit) Tj ET";
        $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents ' . $contentId . ' 0 R >>';
        $objects[$contentId] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageIds) . '] /Count ' . count($pageIds) . ' >>';
    $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
    ksort($objects);
    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $id => $object) {
        $offsets[$id] = strlen($pdf);
        $pdf .= $id . " 0 obj\n" . $object . "\nendobj\n";
    }
    $xref = strlen($pdf);
    $max = max(array_keys($objects));
    $pdf .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
    for ($id = 1; $id <= $max; $id++) {
        $pdf .= sprintf('%010d 00000 n ', $offsets[$id] ?? 0) . "\n";
    }
    return $pdf . "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
}
