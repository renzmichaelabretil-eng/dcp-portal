<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/inventory_importer.php';
$path=trim((string)($argv[1]??''));
if($path===''){$path=(string)(getenv('INVENTORY_FILE')?:'');}
$preview = extractInventoryWorkbook($path);
echo 'school_id=' . $preview['school']['school_id'] . PHP_EOL;
echo 'school_name=' . $preview['school']['school_name'] . PHP_EOL;
echo 'packages=' . count($preview['packages']) . PHP_EOL;
echo 'assets=' . count($preview['assets']) . PHP_EOL;
echo 'personnel=' . count($preview['personnel']) . PHP_EOL;
echo 'non_dcp_assets=' . count(array_filter($preview['assets'], static fn(array $asset):bool => str_contains($asset['group_key'],'Non-DCP Equipment Inventory'))) . PHP_EOL;
foreach ($preview['packages'] as $package) {
    echo $package['program_year'] . '|' . $package['package_type'] . '|qty=' . $package['quantity'] . '|assets=' . $package['asset_count'] . PHP_EOL;
}
echo 'isp=' . ($preview['connectivity']['isp'] ?? '') . PHP_EOL;
