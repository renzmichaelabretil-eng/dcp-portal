<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/db.php';

$source = $argv[1] ?? (__DIR__ . '/../data/school_areas.json');
if (!is_file($source)) {
    throw new RuntimeException('Area assignment file is missing.');
}

$payload = json_decode((string) file_get_contents($source), true, 512, JSON_THROW_ON_ERROR);
$records = $payload['records'] ?? [];
$pdo = db();
$find = $pdo->prepare('SELECT id, area FROM schools WHERE school_id = ?');
$update = $pdo->prepare('UPDATE schools SET area = :area WHERE id = :id');
$matched = 0;
$changed = 0;
$unmatched = [];

$pdo->beginTransaction();
foreach ($records as $record) {
    $find->execute([$record['school_id']]);
    $school = $find->fetch();
    if (!$school) {
        $unmatched[] = $record;
        continue;
    }
    $matched++;
    if ((string) $school['area'] !== (string) $record['area']) {
        $update->execute([':area' => $record['area'], ':id' => $school['id']]);
        $changed++;
    }
}
$pdo->commit();

$canonicalAreas = ['1', '2A', '2B', '3', '4', '5A', '5B'];
$reconciledByDistrict = 0;
$needsReconciliation = $pdo->query(
    "SELECT id, district FROM schools WHERE area = '' OR area NOT IN ('1','2A','2B','3','4','5A','5B')"
)->fetchAll();
$districtAreas = $pdo->prepare(
    "SELECT DISTINCT area FROM schools
     WHERE LOWER(TRIM(district)) = LOWER(TRIM(?))
       AND area IN ('1','2A','2B','3','4','5A','5B')"
);
$setArea = $pdo->prepare('UPDATE schools SET area = ? WHERE id = ?');
foreach ($needsReconciliation as $school) {
    $districtAreas->execute([$school['district']]);
    $possibleAreas = $districtAreas->fetchAll(PDO::FETCH_COLUMN);
    if (count($possibleAreas) === 1) {
        $setArea->execute([$possibleAreas[0], $school['id']]);
        $reconciledByDistrict++;
    }
}

$unassigned = $pdo->query("SELECT school_id, school_name, district FROM schools WHERE area = '' ORDER BY school_name")->fetchAll();
$nonWorkbookAreas = $pdo->query(
    "SELECT school_id, school_name, district, area FROM schools
     WHERE area NOT IN ('1','2A','2B','3','4','5A','5B') ORDER BY school_name"
)->fetchAll();
$validAreas = $pdo->query("SELECT area, COUNT(*) schools FROM schools WHERE area <> '' GROUP BY area ORDER BY area")->fetchAll();

echo "matched={$matched}\n";
echo "changed={$changed}\n";
echo "workbook_unmatched=" . count($unmatched) . "\n";
echo "database_unassigned=" . count($unassigned) . "\n";
echo "reconciled_by_unique_district={$reconciledByDistrict}\n";
echo "non_workbook_area_records=" . count($nonWorkbookAreas) . "\n";
echo "areas=" . json_encode($validAreas, JSON_UNESCAPED_UNICODE) . "\n";
if ($unmatched) {
    echo "workbook_unmatched_records=" . json_encode($unmatched, JSON_UNESCAPED_UNICODE) . "\n";
}
if ($unassigned) {
    echo "database_unassigned_records=" . json_encode($unassigned, JSON_UNESCAPED_UNICODE) . "\n";
}
if ($nonWorkbookAreas) {
    echo "non_workbook_area_details=" . json_encode($nonWorkbookAreas, JSON_UNESCAPED_UNICODE) . "\n";
}
