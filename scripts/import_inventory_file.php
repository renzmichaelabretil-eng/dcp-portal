<?php
declare(strict_types=1);
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/inventory_importer.php';

$path = trim((string)($argv[1] ?? ''));
if ($path === '') { $path = (string)(getenv('INVENTORY_FILE') ?: ''); }
if ($path === '' || !is_file($path)) { throw new RuntimeException('Provide a valid inventory workbook path.'); }
$preview = extractInventoryWorkbook($path);
$preview['source_file'] = basename($path);
$result = importInventoryWorkbookData(db(), $preview);
echo json_encode($result, JSON_PRETTY_PRINT), PHP_EOL;
