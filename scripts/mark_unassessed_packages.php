<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/db.php';

$pdo = db();
$updated = $pdo->exec(
    'UPDATE receipts
     SET functionality_status="Not Yet Inspected", updated_at=CURRENT_TIMESTAMP
     WHERE NOT EXISTS (SELECT 1 FROM receipt_assets a WHERE a.receipt_id=receipts.id)'
);
echo 'unassessed_packages=' . $updated . PHP_EOL;
