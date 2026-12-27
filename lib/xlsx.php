<?php
declare(strict_types=1);

function xlsxColumnName(int $index): string
{
    $name = '';
    while ($index > 0) {
        $index--;
        $name = chr(65 + ($index % 26)) . $name;
        $index = intdiv($index, 26);
    }
    return $name;
}

function xlsxXml(string $value): string
{
    return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function createSimpleXlsx(array $rows, string $sheetName = 'School Monitoring', bool $printReady = false): string
{
    $sheetRows = [];
    foreach ($rows as $rowIndex => $row) {
        $cells = [];
        foreach (array_values($row) as $columnIndex => $value) {
            $reference = xlsxColumnName($columnIndex + 1) . ($rowIndex + 1);
            $style = $rowIndex === 0 ? ' s="1"' : '';
            if (is_int($value) || is_float($value)) {
                $cells[] = '<c r="' . $reference . '"' . $style . '><v>' . $value . '</v></c>';
            } else {
                $cells[] = '<c r="' . $reference . '" t="inlineStr"' . $style . '><is><t xml:space="preserve">' .
                    xlsxXml((string)$value) . '</t></is></c>';
            }
        }
        $sheetRows[] = '<row r="' . ($rowIndex + 1) . '">' . implode('', $cells) . '</row>';
    }

    $columnCount = count($rows[0] ?? []);
    $columns = [];
    for ($i = 1; $i <= $columnCount; $i++) {
        $width = $printReady ? ([14,28,14,42,10,22,24,14,35][$i-1]??16) : ($i === 4 ? 42 : ($i <= 3 ? 16 : 12));
        $columns[] = '<col min="' . $i . '" max="' . $i . '" width="' . $width . '" customWidth="1"/>';
    }

    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' .
            '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' .
            '<Default Extension="xml" ContentType="application/xml"/>' .
            '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' .
            '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' .
            '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' .
            '</Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>' .
            '</Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' .
            '<sheets><sheet name="' . xlsxXml(substr($sheetName, 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets>' . ($printReady ? '<definedNames><definedName name="_xlnm.Print_Titles" localSheetId="0">&apos;'.xlsxXml(str_replace("'","''",substr($sheetName,0,31))).'&apos;!$1:$1</definedName></definedNames>' : '') . '</workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>' .
            '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>' .
            '</Relationships>',
        'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' .
            '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font></fonts>' .
            '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF15324A"/><bgColor indexed="64"/></patternFill></fill></fills>' .
            '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>' .
            '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>' .
            '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs>' .
            '</styleSheet>',
        'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' .
            ($printReady ? '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>' : '') .
            '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>' .
            '<cols>' . implode('', $columns) . '</cols><sheetData>' . implode('', $sheetRows) . '</sheetData>' .
            '<autoFilter ref="A1:' . xlsxColumnName(max(1, $columnCount)) . max(1, count($rows)) . '"/>' .
            ($printReady ? '<pageMargins left="0.25" right="0.25" top="0.5" bottom="0.5" header="0.2" footer="0.2"/><pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>' : '') . '</worksheet>',
    ];

    return xlsxZip($files);
}

/** Packs named XML parts into an .xlsx (zip) string. */
function xlsxZip(array $files): string
{
    $output = '';
    $central = '';
    $offset = 0;
    $entries = 0;
    foreach ($files as $name => $data) {
        $compressed = gzdeflate($data, 6);
        $crc = crc32($data);
        $nameLength = strlen($name);
        $local = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 8, 0, 0, $crc, strlen($compressed), strlen($data), $nameLength, 0) . $name . $compressed;
        $output .= $local;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 8, 0, 0, $crc, strlen($compressed), strlen($data), $nameLength, 0, 0, 0, 0, 0, $offset) . $name;
        $offset += strlen($local);
        $entries++;
    }
    $output .= $central;
    $output .= pack('VvvvvVVv', 0x06054b50, 0, 0, $entries, $entries, strlen($central), $offset, 0);
    return $output;
}

/**
 * Builds a workbook with several sheets.
 * Sheet: name, rows, widths, optional filterRows (freeze + filter row 1) and landscape.
 * Row: cells, optional style (header|band|total) and merge (join the whole row).
 * Cell: string, number, or ['formula' => 'SUM(A1:A9)', 'value' => 9].
 */
function createXlsxWorkbook(array $sheets): string
{
    $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $styles = ['header' => 1, 'band' => 2, 'total' => 3];
    $types = $sheetList = $sheetRels = $names = '';
    $parts = [];
    foreach (array_values($sheets) as $sheetIndex => $sheet) {
        $number = $sheetIndex + 1;
        $data = '';
        $merges = [];
        foreach (array_values($sheet['rows']) as $rowIndex => $row) {
            $r = $rowIndex + 1;
            $style = $styles[$row['style'] ?? ''] ?? 0;
            $cells = array_values($row['cells']);
            $data .= '<row r="' . $r . '"' . ($style === 2 ? ' ht="20" customHeight="1"' : '') . '>';
            foreach ($cells as $c => $value) {
                $open = '<c r="' . xlsxColumnName($c + 1) . $r . '" s="' . $style . '"';
                if (is_array($value)) { $data .= $open . '><f>' . xlsxXml($value['formula']) . '</f><v>' . $value['value'] . '</v></c>'; }
                elseif (is_int($value) || is_float($value)) { $data .= $open . '><v>' . $value . '</v></c>'; }
                elseif ($value === '') { $data .= $open . '/>'; }
                else { $data .= $open . ' t="inlineStr"><is><t xml:space="preserve">' . xlsxXml((string)$value) . '</t></is></c>'; }
            }
            $data .= '</row>';
            if (!empty($row['merge']) && count($cells) > 1) { $merges[] = 'A' . $r . ':' . xlsxColumnName(count($cells)) . $r; }
        }
        $cols = '';
        foreach (array_values($sheet['widths']) as $c => $width) { $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $width . '" customWidth="1"/>'; }
        $lastColumn = xlsxColumnName(count($sheet['widths']));
        $filterRows = (int)($sheet['filterRows'] ?? 0);
        $parts['xl/worksheets/sheet' . $number . '.xml'] = $head . '<worksheet xmlns="' . $main . '"><sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><sheetViews><sheetView workbookViewId="0"' . ($number === 1 ? ' tabSelected="1"' : '') . '>'
            . ($filterRows ? '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>' : '') . '</sheetView></sheetViews><cols>' . $cols . '</cols><sheetData>' . $data . '</sheetData>'
            . ($filterRows ? '<autoFilter ref="A1:' . $lastColumn . $filterRows . '"/>' : '')
            . ($merges ? '<mergeCells count="' . count($merges) . '"><mergeCell ref="' . implode('"/><mergeCell ref="', $merges) . '"/></mergeCells>' : '')
            . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.6" header="0.2" footer="0.3"/><pageSetup paperSize="9" orientation="' . (!empty($sheet['landscape']) ? 'landscape' : 'portrait') . '" fitToWidth="1" fitToHeight="0"/>'
            . '<headerFooter><oddFooter>&amp;L&amp;A&amp;RPage &amp;P of &amp;N</oddFooter></headerFooter>'
            . '<ignoredErrors><ignoredError sqref="A1:' . $lastColumn . max(1, count($sheet['rows'])) . '" numberStoredAsText="1"/></ignoredErrors></worksheet>';
        $name = xlsxXml(mb_substr($sheet['name'], 0, 31));
        $quoted = "'" . str_replace("'", "''", mb_substr($sheet['name'], 0, 31)) . "'";
        $types .= '<Override PartName="/xl/worksheets/sheet' . $number . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $sheetList .= '<sheet name="' . $name . '" sheetId="' . $number . '" r:id="rId' . $number . '"/>';
        $sheetRels .= '<Relationship Id="rId' . $number . '" Type="' . $rel . '/worksheet" Target="worksheets/sheet' . $number . '.xml"/>';
        if ($filterRows) {
            $names .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $sheetIndex . '" hidden="1">' . xlsxXml($quoted . '!$A$1:$' . $lastColumn . '$' . $filterRows) . '</definedName>'
                . '<definedName name="_xlnm.Print_Titles" localSheetId="' . $sheetIndex . '">' . xlsxXml($quoted . '!$1:$1') . '</definedName>';
        }
    }
    $font = static fn(string $extra): string => '<font>' . $extra . '<name val="Calibri"/></font>';
    $fill = static fn(string $color): string => '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $color . '"/><bgColor indexed="64"/></patternFill></fill>';
    $xf = static fn(int $fontId, int $fillId): string => '<xf numFmtId="0" fontId="' . $fontId . '" fillId="' . $fillId . '" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>';
    return xlsxZip([
        '[Content_Types].xml' => $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $types . '</Types>',
        '_rels/.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => $head . '<workbook xmlns="' . $main . '" xmlns:r="' . $rel . '"><sheets>' . $sheetList . '</sheets>' . ($names !== '' ? '<definedNames>' . $names . '</definedNames>' : '') . '</workbook>',
        'xl/_rels/workbook.xml.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $sheetRels . '<Relationship Id="rId' . (count($sheets) + 1) . '" Type="' . $rel . '/styles" Target="styles.xml"/></Relationships>',
        'xl/styles.xml' => $head . '<styleSheet xmlns="' . $main . '"><fonts count="4">' . $font('<sz val="11"/>') . $font('<b/><sz val="11"/><color rgb="FFFFFFFF"/>') . $font('<b/><sz val="12"/><color rgb="FF0D4F2D"/>') . $font('<b/><sz val="11"/>')
            . '</fonts><fills count="5"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>' . $fill('17663B') . $fill('FDF4D8') . $fill('E9F4EC')
            . '</fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4">'
            . $xf(0, 0) . $xf(1, 2) . $xf(2, 3) . $xf(3, 4) . '</cellXfs></styleSheet>',
    ] + $parts);
}
