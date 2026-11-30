<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/db.php';

$pdo = db();
$knownFiles = [
    '120883' => '120883-Bagacay Elementary School_ict-equipment-inventory.xlsx',
    '120884' => '120884-Bahay Elementary School_ict-equipment-inventory.xlsx',
];
$stmt = $pdo->prepare(
    'UPDATE schools
     SET inventory_uploaded_at=COALESCE(
            (SELECT DATE(MIN(a.created_at)) FROM receipt_assets a WHERE a.school_id=schools.id),
            DATE("now")
         ),
         inventory_source_file=?
     WHERE school_id=? AND EXISTS (SELECT 1 FROM receipt_assets a WHERE a.school_id=schools.id)'
);
foreach ($knownFiles as $schoolCode => $filename) {
    $stmt->execute([$filename,$schoolCode]);
    echo $schoolCode . '=' . $stmt->rowCount() . PHP_EOL;
}
$updated = $pdo->exec(
    'UPDATE schools
     SET inventory_uploaded_at=COALESCE(
            (SELECT DATE(MIN(a.created_at)) FROM receipt_assets a WHERE a.school_id=schools.id),
            DATE("now")
         ),
         inventory_source_file=COALESCE(inventory_source_file,"Imported before upload tracking was enabled")
     WHERE inventory_uploaded_at IS NULL
       AND EXISTS (SELECT 1 FROM receipt_assets a WHERE a.school_id=schools.id)'
);
echo 'other_asset_schools=' . $updated . PHP_EOL;
