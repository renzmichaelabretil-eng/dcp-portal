<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/db.php';

$source = $argv[1] ?? (__DIR__ . '/../data/consolidated_receipts_2020_2024.json');
if (!is_file($source)) {
    throw new RuntimeException('Consolidated receipt data file is missing.');
}
$payload = json_decode((string)file_get_contents($source), true, 512, JSON_THROW_ON_ERROR);
$pdo = db();

function mergeRemarks(string $existing, string $incoming): string
{
    $existing = trim($existing);
    $incoming = trim($incoming);
    if ($existing === '') return $incoming;
    if ($incoming === '' || str_contains($existing, $incoming)) return $existing;
    return $existing . ' ' . $incoming;
}

$sourceSchools = [];
foreach ($payload['records'] as $record) {
    $sourceSchools[$record['school_id']] = $record['school_name'];
}

$findSchool = $pdo->prepare('SELECT * FROM schools WHERE school_id=?');
$findParent = $pdo->prepare('SELECT * FROM schools WHERE school_id=?');
$insertSchool = $pdo->prepare(
    'INSERT INTO schools (school_id,school_name,district,area,attended)
     VALUES (:school_id,:school_name,:district,:area,0)'
);
$schoolsAdded = 0;
$unmatched = [];
foreach ($sourceSchools as $schoolCode => $schoolName) {
    $findSchool->execute([$schoolCode]);
    if ($findSchool->fetch()) continue;
    $parentCode = $payload['new_school_parent_map'][$schoolCode] ?? null;
    if (!$parentCode) {
        $unmatched[] = ['school_id'=>$schoolCode,'school_name'=>$schoolName];
        continue;
    }
    $findParent->execute([$parentCode]);
    $parent = $findParent->fetch();
    if (!$parent) {
        $unmatched[] = ['school_id'=>$schoolCode,'school_name'=>$schoolName,'parent_id'=>$parentCode];
        continue;
    }
    $insertSchool->execute([
        ':school_id'=>$schoolCode,
        ':school_name'=>$schoolName,
        ':district'=>$parent['district'],
        ':area'=>$parent['area'],
    ]);
    $schoolsAdded++;
}

$findReceipt = $pdo->prepare(
    'SELECT * FROM receipts WHERE school_id=? AND program_year=? AND package_type=?'
);
$insertReceipt = $pdo->prepare(
    'INSERT INTO receipts
     (school_id,program_year,date_received,package_type,quantity,batch_no,delivery_reference,
      funding_source,status,remarks)
     VALUES (:school_id,:program_year,"",:package_type,:quantity,"",:source,
             :funding_source,:status,:remarks)'
);
$updateReceipt = $pdo->prepare(
    'UPDATE receipts SET quantity=:quantity,delivery_reference=:source,funding_source=:funding_source,
     status=:status,remarks=:remarks,updated_at=CURRENT_TIMESTAMP WHERE id=:id'
);

$added = 0;
$updated = 0;
$skippedUnmatched = 0;
$pdo->beginTransaction();
foreach ($payload['records'] as $record) {
    $findSchool->execute([$record['school_id']]);
    $school = $findSchool->fetch();
    if (!$school) {
        $skippedUnmatched++;
        continue;
    }
    $findReceipt->execute([$school['id'],$record['program_year'],$record['package_type']]);
    $existing = $findReceipt->fetch();
    if ($existing) {
        $updateReceipt->execute([
            ':quantity'=>$record['quantity'],
            ':source'=>$payload['source'],
            ':funding_source'=>$record['funding_source'],
            ':status'=>$record['status'],
            ':remarks'=>mergeRemarks((string)$existing['remarks'], $record['remarks']),
            ':id'=>$existing['id'],
        ]);
        $updated++;
    } else {
        $insertReceipt->execute([
            ':school_id'=>$school['id'],
            ':program_year'=>$record['program_year'],
            ':package_type'=>$record['package_type'],
            ':quantity'=>$record['quantity'],
            ':source'=>$payload['source'],
            ':funding_source'=>$record['funding_source'],
            ':status'=>$record['status'],
            ':remarks'=>$record['remarks'],
        ]);
        $added++;
    }
}
$pdo->commit();

$l4tNormalized = $pdo->exec(
    "UPDATE receipts SET quantity=5, updated_at=CURRENT_TIMESTAMP
     WHERE package_type='Laptop for Teacher (L4T)' AND quantity<>5"
);

echo "schools_added={$schoolsAdded}\n";
echo "receipts_added={$added}\n";
echo "receipts_merged={$updated}\n";
echo "l4t_quantities_normalized={$l4tNormalized}\n";
echo "unmatched_schools=" . count($unmatched) . "\n";
echo "records_skipped_unmatched={$skippedUnmatched}\n";
if ($unmatched) {
    echo "unmatched_details=" . json_encode($unmatched, JSON_UNESCAPED_UNICODE) . "\n";
}
