<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/xlsx_reader.php';
$path = $argv[1] ?? '';
$sheets = xlsxReadSheets($path, ['Stakeholder Profile','Equipment','ISP Account','ISP Speed Test Results']);
$profile = $sheets['Stakeholder Profile'] ?? [];
echo 'school=' . ($profile[7][3] ?? '') . PHP_EOL;
echo 'school_id=' . ($profile[8][3] ?? '') . PHP_EOL;
$equipment = $sheets['Equipment'] ?? [];
$headers = $equipment[1] ?? [];
$count = 0; $packages = [];
foreach ($equipment as $rowNumber => $row) {
    if ($rowNumber < 6) { continue; }
    $record = xlsxRowAssoc($headers, $row);
    if (($record['property_no'] ?? '') === '' && ($record['serial_number'] ?? '') === '') { continue; }
    $count++;
    $packages[] = ($record['dcp_package'] ?? '') . ':' . ($record['dcp_year'] ?? '');
}
echo 'assets=' . $count . PHP_EOL;
echo 'packages=' . implode(',', array_unique($packages)) . PHP_EOL;
