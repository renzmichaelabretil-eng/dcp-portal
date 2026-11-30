<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/db.php';

$source = $argv[1] ?? (__DIR__ . '/../data/dcp_recipients_2022_2025.json');
$payload = json_decode((string)file_get_contents($source), true, 512, JSON_THROW_ON_ERROR);
$pdo = db();

function mergeDcpRemarks(string $existing, string $incoming): string
{
    $existing = trim($existing);
    $incoming = trim($incoming);
    if ($existing === '') return $incoming;
    if ($incoming === '' || str_contains($existing, $incoming)) return $existing;
    return $existing . ' ' . $incoming;
}

$findSchool = $pdo->prepare('SELECT id FROM schools WHERE school_id=?');
$schoolMap = [];
$unmatched = [];
foreach ($payload['records'] as $record) {
    if (array_key_exists($record['school_id'], $schoolMap)) continue;
    $findSchool->execute([$record['school_id']]);
    $id = $findSchool->fetchColumn();
    if ($id === false) {
        $schoolMap[$record['school_id']] = null;
        $unmatched[$record['school_id']] = $record['school_name'];
    } else {
        $schoolMap[$record['school_id']] = (int)$id;
    }
}

$allowedL4t = [];
foreach ($payload['records'] as $record) {
    if ($record['package_type'] === 'Laptop for Teacher (L4T)' && $schoolMap[$record['school_id']] !== null) {
        $allowedL4t[$record['program_year']][$schoolMap[$record['school_id']]] = true;
    }
}

$deletedIncorrectL4t = 0;
$existingL4t = $pdo->prepare(
    'SELECT id,school_id FROM receipts WHERE package_type=? AND program_year=?'
);
$deleteReceipt = $pdo->prepare('DELETE FROM receipts WHERE id=?');
foreach ($payload['authoritative_l4t_years'] as $year) {
    $existingL4t->execute(['Laptop for Teacher (L4T)', $year]);
    foreach ($existingL4t as $receipt) {
        if (!isset($allowedL4t[$year][(int)$receipt['school_id']])) {
            $deleteReceipt->execute([$receipt['id']]);
            $deletedIncorrectL4t++;
        }
    }
}

$findReceipt = $pdo->prepare(
    'SELECT * FROM receipts WHERE school_id=? AND program_year=? AND package_type=?'
);
$insertReceipt = $pdo->prepare(
    'INSERT INTO receipts
     (school_id,program_year,date_received,package_type,quantity,batch_no,delivery_reference,
      funding_source,status,remarks)
     VALUES (:school_id,:year,"",:package_type,:quantity,"",:source,:funding_source,:status,:remarks)'
);
$updateReceipt = $pdo->prepare(
    'UPDATE receipts SET quantity=:quantity,delivery_reference=:source,funding_source=:funding_source,
     status=:status,remarks=:remarks,updated_at=CURRENT_TIMESTAMP WHERE id=:id'
);

$added = 0;
$merged = 0;
$pdo->beginTransaction();
foreach ($payload['records'] as $record) {
    $schoolId = $schoolMap[$record['school_id']] ?? null;
    if ($schoolId === null) continue;
    $findReceipt->execute([$schoolId,$record['program_year'],$record['package_type']]);
    $existing = $findReceipt->fetch();
    if ($existing) {
        $updateReceipt->execute([
            ':quantity'=>$record['quantity'],
            ':source'=>$payload['source'],
            ':funding_source'=>$record['funding_source'],
            ':status'=>$record['status'],
            ':remarks'=>mergeDcpRemarks((string)$existing['remarks'], $record['remarks']),
            ':id'=>$existing['id'],
        ]);
        $merged++;
    } else {
        $insertReceipt->execute([
            ':school_id'=>$schoolId,
            ':year'=>$record['program_year'],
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

echo "incorrect_l4t_records_removed={$deletedIncorrectL4t}\n";
echo "receipts_added={$added}\n";
echo "receipts_merged={$merged}\n";
echo "unmatched_schools=".count($unmatched)."\n";
if ($unmatched) echo "unmatched_details=".json_encode($unmatched, JSON_UNESCAPED_UNICODE)."\n";
