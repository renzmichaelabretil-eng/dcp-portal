<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/inventory_importer.php';

function autodetectTestAsset(array $values): array
{
    return $values + [
        'group_key'=>'2023|Non-DCP Equipment Inventory',
        'program_year'=>2023,
        'package_type'=>'Non-DCP Equipment Inventory',
        'source_package'=>'Non-DCP / Unspecified',
        'package_explicit'=>false,
        'non_dcp_marked'=>false,
        'funding_source'=>'',
        'source_row'=>6,
        'property_no'=>'',
        'serial_no'=>'',
        'item_type'=>'Laptop',
        'brand'=>'Coby',
        'model'=>'',
        'received_date'=>'',
        'condition_status'=>'Serviceable',
        'remarks'=>'',
    ];
}

function autodetectAssertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$visibleHeader = inventoryEquipmentHeaders([
    1=>['Property No. (type freely - alphanumeric)','Item','Serial Number','Source of Funds'],
]);
autodetectAssertSame('property_no', $visibleHeader['headers'][0], 'Visible Property No. heading should map to the technical field');
autodetectAssertSame('source_of_funds', $visibleHeader['headers'][3], 'Visible Source of Funds heading should map to the technical field');
autodetectAssertSame(true, inventoryEquipmentRecordHasData(['serial_number'=>'','property_no'=>'','item'=>'','brand_manufacturer'=>'Samsung','model'=>'UA58']), 'Equipment with blank serial and property numbers must still be imported');
autodetectAssertSame(false, inventoryEquipmentRecordHasData(['serial_number'=>'','property_no'=>'','item'=>'']), 'A completely blank equipment row should still be ignored');

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE receipts (id INTEGER PRIMARY KEY, school_id INTEGER, program_year INTEGER, package_type TEXT, quantity INTEGER)');
$pdo->exec('CREATE TABLE receipt_assets (id INTEGER PRIMARY KEY, receipt_id INTEGER, school_id INTEGER, property_no TEXT, serial_no TEXT, item_type TEXT)');

$assets = [
    autodetectTestAsset(['source_row'=>6,'package_type'=>'Laptop for Teacher (L4T)','source_package'=>'Laptop for Teaching','package_explicit'=>true,'property_no'=>'A-1','serial_no'=>'L4T-1','model'=>'NBPC1958']),
    autodetectTestAsset(['source_row'=>7,'property_no'=>'A-2','serial_no'=>'L4T-2','model'=>'NBPC1958']),
    autodetectTestAsset(['source_row'=>8,'package_type'=>'Laptop for Teacher (L4T)','source_package'=>'Laptop for Teaching','package_explicit'=>true,'property_no'=>'B-1','serial_no'=>'AMB-1','model'=>'NBCP2168']),
    autodetectTestAsset(['source_row'=>9,'package_type'=>'Laptop for Non-Teaching','source_package'=>'Laptop for Non-Teaching','package_explicit'=>true,'property_no'=>'B-2','serial_no'=>'AMB-2','model'=>'NBPC2168']),
    autodetectTestAsset(['source_row'=>10,'property_no'=>'B-3','serial_no'=>'AMB-3','model'=>'NBPC2168']),
    autodetectTestAsset(['source_row'=>11,'property_no'=>'C-1','serial_no'=>'NON-DCP-1','brand'=>'Epson','model'=>'L121','item_type'=>'Printer','non_dcp_marked'=>true]),
];
$resolved = inventoryResolveBlankPackages($pdo, 1, ['assets'=>$assets,'packages'=>[]]);
autodetectAssertSame('Laptop for Teacher (L4T)', $resolved['assets'][1]['package_type'], 'Unambiguous same-workbook model should inherit L4T');
autodetectAssertSame('Non-DCP Equipment Inventory', $resolved['assets'][4]['package_type'], 'Coby NBPC2168 should stay unresolved when both package uses are present');
autodetectAssertSame(1, $resolved['package_detection']['inferred_assets'], 'One asset should be inferred');
autodetectAssertSame(1, $resolved['package_detection']['ambiguous_assets'], 'One asset should be flagged ambiguous');
autodetectAssertSame(1, $resolved['package_detection']['protected_non_dcp_assets'], 'One marked Non-DCP asset should be protected');

$nonDcpPackages = inventoryBuildPackagesFromAssets([
    autodetectTestAsset([
        'program_year'=>2025,
        'package_type'=>'Non-DCP Equipment Inventory',
        'property_no'=>'NON-DCP-2',
        'funding_source'=>'General Fund (GF)',
    ]),
]);
$nonDcpPackage = array_values($nonDcpPackages)[0];
autodetectAssertSame('General Fund (GF)', $nonDcpPackage['funding_source'], 'Non-DCP package should retain the workbook source of funds');

$unspecifiedNonDcpPackages = inventoryBuildPackagesFromAssets([
    autodetectTestAsset([
        'program_year'=>2025,
        'package_type'=>'Non-DCP Equipment Inventory',
        'property_no'=>'NON-DCP-3',
    ]),
]);
$unspecifiedNonDcpPackage = array_values($unspecifiedNonDcpPackages)[0];
autodetectAssertSame('Non-DCP / Not specified', $unspecifiedNonDcpPackage['funding_source'], 'A blank Non-DCP source must not be mislabeled as DCP');

$dcpWithRecordedSource = inventoryBuildPackagesFromAssets([
    autodetectTestAsset([
        'program_year'=>2024,
        'package_type'=>'Smart TV Package',
        'source_package'=>'Smart TV Package',
        'package_explicit'=>true,
        'property_no'=>'SMART-TV-1',
        'item_type'=>'Smart TV',
        'funding_source'=>'Not Applicable',
    ]),
]);
$recordedDcpPackage = array_values($dcpWithRecordedSource)[0];
autodetectAssertSame('Not Applicable', $recordedDcpPackage['funding_source'], 'An explicit workbook source must take precedence for every package');

$blankNamedDcpPackage = inventoryBuildPackagesFromAssets([
    autodetectTestAsset([
        'program_year'=>2024,
        'package_type'=>'DCP Computer Package 2023',
        'source_package'=>'DCP Computer Package 2023',
        'package_explicit'=>true,
        'property_no'=>'DCP-2023-1',
        'funding_source'=>'',
    ]),
]);
$inferredNamedDcpPackage = array_values($blankNamedDcpPackage)[0];
autodetectAssertSame('DCP 2023', $inferredNamedDcpPackage['funding_source'], 'A blank DCP source should infer its year from the package name');

$blankDonationPackage = inventoryBuildPackagesFromAssets([
    autodetectTestAsset([
        'program_year'=>2024,
        'package_type'=>'Donation',
        'source_package'=>'Donation',
        'package_explicit'=>true,
        'property_no'=>'DONATION-1',
        'funding_source'=>'',
    ]),
]);
$unfundedDonationPackage = array_values($blankDonationPackage)[0];
autodetectAssertSame('Not specified', $unfundedDonationPackage['funding_source'], 'A blank donation source must not be inferred as DCP');

$blankElearningPackage = inventoryBuildPackagesFromAssets([
    autodetectTestAsset([
        'program_year'=>2025,
        'package_type'=>'eLearning Cart Package',
        'source_package'=>'eLearning Cart Package',
        'package_explicit'=>true,
        'property_no'=>'ELC-2025-1',
        'funding_source'=>'',
    ]),
]);
$inferredElearningPackage = array_values($blankElearningPackage)[0];
autodetectAssertSame('DCP 2025', $inferredElearningPackage['funding_source'], 'eLearning without a hyphen should be recognized as a DCP package');

$oddNamedSmartTvBundle = inventoryDetectSmartTvBundles([
    autodetectTestAsset(['program_year'=>2025,'package_type'=>'ICT Multimedia Set','source_package'=>'ICT Multimedia Set','package_explicit'=>true,'property_no'=>'TV-1','item_type'=>'Smart TV']),
    autodetectTestAsset(['program_year'=>2025,'package_type'=>'ICT Multimedia Set','source_package'=>'ICT Multimedia Set','package_explicit'=>true,'property_no'=>'HDD-1','item_type'=>'External Hard Drive']),
]);
autodetectAssertSame('Smart TV Package', $oddNamedSmartTvBundle[0]['package_type'], 'Smart TV plus external drive should identify an unusually named Smart TV bundle');
autodetectAssertSame('Smart TV Package', $oddNamedSmartTvBundle[1]['package_type'], 'Every item in the detected bundle should use the Smart TV package');

$pdo->exec("INSERT INTO receipts (id,school_id,program_year,package_type,quantity) VALUES (30,3,2024,'Smart TV Package',2),(31,3,2025,'Smart TV Package',2)");
$historyMatchedBundle = inventoryResolveBlankPackages($pdo, 3, [
    'assets'=>[
        autodetectTestAsset(['program_year'=>2025,'property_no'=>'BLANK-TV-1','item_type'=>'Smart TV']),
        autodetectTestAsset(['program_year'=>2025,'property_no'=>'BLANK-HDD-1','item_type'=>'External Hard Drive']),
    ],
    'packages'=>[],
]);
autodetectAssertSame('Smart TV Package', $historyMatchedBundle['assets'][0]['package_type'], 'Blank Smart TV should inherit the school Smart TV package for the matching year');
autodetectAssertSame('Smart TV Package', $historyMatchedBundle['assets'][1]['package_type'], 'Blank external drive should follow its Smart TV bundle into the matching package');
autodetectAssertSame(2025, $historyMatchedBundle['assets'][0]['program_year'], 'Bundle should not attach to a Smart TV delivery from another year');

$pdo->exec("INSERT INTO receipts (id,school_id,program_year,package_type,quantity) VALUES (20,2,2024,'Laptop for Non-Teaching',1)");
$generic = inventoryResolveBlankPackages($pdo, 2, [
    'assets'=>[autodetectTestAsset(['source_row'=>12,'program_year'=>2024,'property_no'=>'D-1','serial_no'=>'L4NT-1','brand'=>'Other','model'=>'OfficeBook'])],
    'packages'=>[],
]);
autodetectAssertSame('Laptop for Non-Teaching', $generic['assets'][0]['package_type'], 'A generic laptop should match the only compatible non-teaching receipt when quantities agree');

echo "inventory autodetect tests passed\n";
