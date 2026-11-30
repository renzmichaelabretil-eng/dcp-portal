<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/inventory_importer.php';

$path = $argv[1] ?? '';
$preview = extractInventoryWorkbook($path);
$pdo = db();
$schoolStmt = $pdo->prepare('SELECT id,school_id,school_name,district,area FROM schools WHERE school_id=?');
$schoolStmt->execute([$preview['school']['school_id']]);
$school = $schoolStmt->fetch();
if (!$school) {
    throw new RuntimeException('Workbook school is not in the registry.');
}
$receiptStmt = $pdo->prepare('SELECT id,program_year,date_received,package_type,quantity,functionality_status,remarks FROM receipts WHERE school_id=? ORDER BY program_year,package_type');
$receiptStmt->execute([$school['id']]);
$receipts = $receiptStmt->fetchAll();
$assetStmt = $pdo->prepare('SELECT property_no,serial_no,item_type FROM receipt_assets WHERE school_id=?');
$assetStmt->execute([$school['id']]);
$assets = $assetStmt->fetchAll();

$databasePackages = [];
foreach ($receipts as $receipt) {
    $databasePackages[$receipt['program_year'].'|'.strtolower(trim($receipt['package_type']))] = $receipt;
}
$comparisons = [];
foreach ($preview['packages'] as $package) {
    $key = $package['program_year'].'|'.strtolower(trim($package['package_type']));
    $existing = $databasePackages[$key] ?? null;
    $comparisons[] = [
        'workbook'=>$package,
        'database'=>$existing,
        'result'=>$existing === null ? 'new' : ((int)$existing['quantity']===(int)$package['quantity'] ? 'match' : 'quantity_conflict'),
    ];
}

echo json_encode([
    'school'=>$school,
    'workbook_school'=>$preview['school'],
    'database_receipts'=>$receipts,
    'workbook_packages'=>$preview['packages'],
    'comparisons'=>$comparisons,
    'database_assets'=>count($assets),
    'workbook_assets'=>count($preview['assets']),
], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE), PHP_EOL;
