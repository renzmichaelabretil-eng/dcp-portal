<?php
declare(strict_types=1);

function xlsxColumnIndex(string $reference): int
{
    preg_match('/^[A-Z]+/', strtoupper($reference), $match);
    $letters = $match[0] ?? 'A';
    $index = 0;
    foreach (str_split($letters) as $letter) {
        $index = $index * 26 + (ord($letter) - 64);
    }
    return $index - 1;
}

function xlsxExcelDate(mixed $value): string
{
    if ($value === null || $value === '') { return ''; }
    if (!is_numeric($value)) {
        $timestamp = strtotime((string)$value);
        return $timestamp ? date('Y-m-d', $timestamp) : (string)$value;
    }
    $days = (float)$value;
    if ($days <= 0) { return ''; }
    if ($days >= 1900 && $days <= 2100 && floor($days) === $days) {
        return ((int)$days).'-01-01';
    }
    $timestamp = (int)round(($days - 25569) * 86400);
    return gmdate('Y-m-d', $timestamp);
}

function xlsxReadSheets(string $path, array $wantedSheets): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('The uploaded workbook is not readable. Please upload it again.');
    }

    /*
     * PHP stores browser uploads under names such as /tmp/phpA1B2C3, without
     * an extension. PharData can read the ZIP content of an XLSX workbook,
     * but it refuses to open an extensionless path. Give only that temporary
     * upload a short-lived .zip alias; the original upload remains untouched.
     */
    $archivePath = $path;
    $temporaryArchive = null;
    $pathExtension = strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
    if (!in_array($pathExtension, ['xlsx', 'zip'], true)) {
        $temporaryBase = tempnam(sys_get_temp_dir(), 'dcp_xlsx_');
        if ($temporaryBase === false) {
            throw new RuntimeException('The server could not prepare a temporary workbook reader.');
        }
        $temporaryArchive = $temporaryBase . '.zip';
        @unlink($temporaryBase);
        if (!copy($path, $temporaryArchive)) {
            if (is_file($temporaryArchive)) { @unlink($temporaryArchive); }
            throw new RuntimeException('The server could not prepare the uploaded workbook for extraction.');
        }
        $archivePath = $temporaryArchive;
    }

    $archive = null;
    try {
        $archive = new PharData($archivePath);
        $xml = static function(PharData $archive, string $entry): SimpleXMLElement {
            if (!isset($archive[$entry])) { throw new RuntimeException("Missing workbook entry: $entry"); }
            $document = simplexml_load_string($archive[$entry]->getContent());
            if (!$document) { throw new RuntimeException("Invalid XML in workbook entry: $entry"); }
            return $document;
        };

        $sharedStrings = [];
        if (isset($archive['xl/sharedStrings.xml'])) {
            $sharedXml = $xml($archive, 'xl/sharedStrings.xml');
            $sharedXml->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            foreach ($sharedXml->xpath('//x:si') ?: [] as $item) {
                $item->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $parts = [];
                foreach ($item->xpath('.//x:t') ?: [] as $text) { $parts[] = (string)$text; }
                $sharedStrings[] = implode('', $parts);
            }
        }

        $workbook = $xml($archive, 'xl/workbook.xml');
        $workbook->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $workbook->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
        $relationships = $xml($archive, 'xl/_rels/workbook.xml.rels');
        $relationshipMap = [];
        foreach ($relationships->Relationship as $relationship) {
            $relationshipMap[(string)$relationship['Id']] = 'xl/' . ltrim((string)$relationship['Target'], '/');
        }

        $sheetPaths = [];
        foreach ($workbook->xpath('//x:sheets/x:sheet') ?: [] as $sheet) {
            $attributes = $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            $relationId = (string)$attributes['id'];
            $name = (string)$sheet['name'];
            if (in_array($name, $wantedSheets, true) && isset($relationshipMap[$relationId])) {
                $sheetPaths[$name] = str_replace('xl/../', '', $relationshipMap[$relationId]);
            }
        }

        $result = [];
        foreach ($wantedSheets as $sheetName) {
            if (!isset($sheetPaths[$sheetName])) { continue; }
            $sheetXml = $xml($archive, $sheetPaths[$sheetName]);
            $sheetXml->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $rows = [];
            foreach ($sheetXml->xpath('//x:sheetData/x:row') ?: [] as $row) {
                $row->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $rowNumber = (int)$row['r'];
                foreach ($row->xpath('./x:c') ?: [] as $cell) {
                    $cell->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                    $column = xlsxColumnIndex((string)$cell['r']);
                    $type = (string)$cell['t'];
                    $value = null;
                    if ($type === 'inlineStr') {
                        $parts = [];
                        foreach ($cell->xpath('.//x:is//x:t') ?: [] as $text) { $parts[] = (string)$text; }
                        $value = implode('', $parts);
                    } else {
                        $raw = isset($cell->v) ? (string)$cell->v : '';
                        if ($type === 's') { $value = $sharedStrings[(int)$raw] ?? ''; }
                        elseif ($type === 'b') { $value = $raw === '1'; }
                        elseif ($type === 'str') { $value = $raw; }
                        elseif ($raw !== '') { $value = is_numeric($raw) ? (float)$raw : $raw; }
                    }
                    $rows[$rowNumber][$column] = $value;
                }
                if (isset($rows[$rowNumber])) { ksort($rows[$rowNumber]); }
            }
            ksort($rows);
            $result[$sheetName] = $rows;
        }
        return $result;
    } finally {
        unset($archive);
        if ($temporaryArchive !== null && is_file($temporaryArchive)) {
            @unlink($temporaryArchive);
        }
    }
}

function xlsxRowAssoc(array $headerRow, array $dataRow): array
{
    $record = [];
    foreach ($headerRow as $index => $header) {
        $key = trim((string)$header);
        if ($key !== '') { $record[$key] = $dataRow[$index] ?? null; }
    }
    return $record;
}
