<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/r8_functional_report.php';

$failures = [];
$expect = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) { $failures[] = $message; }
};

$headers = r8FunctionalReportHeaderRows('2025-2026');
$expect(count($headers) === 10, 'The report must have ten template header rows.');
foreach ($headers as $index => $row) {
    $expect(count($row) === 204, 'Header row ' . ($index + 1) . ' must have 204 columns.');
}
$expect($headers[9][0] === '#EMISD', 'Column 1 header is incorrect.');
$expect($headers[9][19] === 'Used by learners DepEd DCP Deskop/All-in-One Elem', 'First matrix header is incorrect.');
$expect($headers[9][186] === 'Used by teach-related and non-teach personnel Others Tablet PC ', 'Last matrix header is incorrect.');
$expect($headers[9][203] === 'Remarks / Action Taken', 'Column 204 header is incorrect.');

$expect(r8ReportDeviceType(['item_type'=>'Desktop (package)']) === 0, 'Desktop mapping failed.');
$expect(r8ReportDeviceType(['item_type'=>'Laptop']) === 1, 'Laptop mapping failed.');
$expect(r8ReportDeviceType(['item_type'=>'Tablet']) === 2, 'Tablet mapping failed.');
$expect(r8ReportDeviceType(['item_type'=>'2-in-1 Tablet']) === 3, 'Tablet PC mapping failed.');
$expect(r8ReportDeviceType(['item_type'=>'Printer']) === null, 'Non-computer equipment must be excluded.');
$expect(r8ReportFundingType('DCP 2025', 'NON DCP/MOOE') === 0, 'Explicit DCP funding mapping failed.');
$expect(r8ReportFundingType('General Fund (GF)', 'NON DCP/MOOE') === 1, 'DepEd non-DCP mapping failed.');
$expect(r8ReportFundingType('', 'eLearning Cart Package') === 0, 'Blank funding DCP package detection failed.');
$expect(r8ReportFundingType('School Education Fund (SEF)', 'NON DCP/LGU') === 2, 'LGU/SEF mapping failed.');

$rows = r8FunctionalReportRows(db(), '2025-2026');
$expect(count($rows) > 10, 'The report contains no schools.');
foreach (array_slice($rows, 10) as $index => $row) {
    $expect(count($row) === 204, 'School data row ' . ($index + 11) . ' must have 204 columns.');
}
$requestedIds = r8RequestedSchoolIds();
$requestedRows = r8FunctionalReportRows(db(), '2025-2026', $requestedIds);
$expect(count($requestedIds) === 254, 'The requested School ID list must contain 254 unique schools.');
$expect(count($requestedRows) === 264, 'The requested report must contain ten headers and 254 schools.');
$expect((string)$requestedRows[10][4] === $requestedIds[0], 'Requested schools must retain the supplied order.');
$expect((string)$requestedRows[count($requestedRows)-1][4] === $requestedIds[count($requestedIds)-1], 'The final requested school is missing or out of order.');

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

echo 'R8 functional-computers report checks passed: ' . (count($rows) - 10) . " schools, 204 columns." . PHP_EOL;
