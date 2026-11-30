<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/db.php';

$source = $argv[1] ?? (__DIR__ . '/../data/l4t_2024_recipients.json');
if (!is_file($source)) {
    throw new RuntimeException('L4T recipient data file is missing.');
}

$payload = json_decode((string)file_get_contents($source), true, 512, JSON_THROW_ON_ERROR);
$pdo = db();
$findSchool = $pdo->prepare('SELECT id, school_name FROM schools WHERE school_id=?');
$findReceipt = $pdo->prepare(
    'SELECT id FROM receipts WHERE school_id=? AND program_year=? AND package_type=?'
);
$insertReceipt = $pdo->prepare(
    'INSERT INTO receipts
     (school_id,program_year,date_received,package_type,quantity,batch_no,delivery_reference,
      funding_source,status,remarks)
     VALUES (:school_id,:program_year,"",:package_type,:quantity,"",:source,
             :funding_source,"Received",:remarks)'
);
$updateReceipt = $pdo->prepare(
    'UPDATE receipts SET quantity=:quantity,delivery_reference=:source,funding_source=:funding_source,
     status="Received",remarks=:remarks,updated_at=CURRENT_TIMESTAMP WHERE id=:id'
);

$added = 0;
$updated = 0;
$unmatched = [];
$importedPackages = 0;
$importedLaptops = 0;

$pdo->beginTransaction();
foreach ($payload['records'] as $record) {
    $findSchool->execute([$record['school_id']]);
    $school = $findSchool->fetch();
    if (!$school) {
        $unmatched[] = [
            'school_id' => $record['school_id'],
            'school_name' => $record['school_name'],
        ];
        continue;
    }

    $remarks = 'Contains ' . (int)$record['laptops'] . ' laptop' .
        ((int)$record['laptops'] === 1 ? '' : 's') . '.';
    if (!empty($record['source_remarks'])) {
        $remarks .= ' Source remarks: ' . implode(' | ', $record['source_remarks']);
    }
    $common = [
        ':quantity' => 5,
        ':source' => $payload['source'],
        ':funding_source' => 'DCP 2024',
        ':remarks' => $remarks,
    ];
    $findReceipt->execute([$school['id'], $payload['program_year'], $payload['package_type']]);
    $receiptId = $findReceipt->fetchColumn();
    if ($receiptId === false) {
        $insertReceipt->execute($common + [
            ':school_id' => $school['id'],
            ':program_year' => $payload['program_year'],
            ':package_type' => $payload['package_type'],
        ]);
        $added++;
    } else {
        $updateReceipt->execute($common + [':id' => $receiptId]);
        $updated++;
    }
    $importedPackages += 5;
    $importedLaptops += (int)$record['laptops'];
}
$pdo->commit();

echo "receipts_added={$added}\n";
echo "receipts_updated={$updated}\n";
echo "matched_schools=" . ($added + $updated) . "\n";
echo "unmatched_schools=" . count($unmatched) . "\n";
echo "imported_packages={$importedPackages}\n";
echo "imported_laptops={$importedLaptops}\n";
if ($unmatched) {
    echo "unmatched_records=" . json_encode($unmatched, JSON_UNESCAPED_UNICODE) . "\n";
}
