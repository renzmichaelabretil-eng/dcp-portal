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
