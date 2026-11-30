<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/db.php';

$source = $argv[1] ?? (__DIR__ . '/../data/teacher_counts.json');
$payload = json_decode((string)file_get_contents($source), true, 512, JSON_THROW_ON_ERROR);
$pdo = db();
$find = $pdo->prepare('SELECT id FROM schools WHERE school_id=?');
$update = $pdo->prepare(
    'UPDATE schools SET teacher_count=:teacher_count,teacher_count_updated_at=:updated_at WHERE id=:id'
);
$updated = 0;
$unmatched = [];
foreach ($payload['records'] as $record) {
    $find->execute([$record['school_id']]);
    $id = $find->fetchColumn();
    if ($id === false) {
        $unmatched[] = $record;
        continue;
    }
    $update->execute([
        ':teacher_count'=>$record['teacher_count'],
        ':updated_at'=>$payload['updated_as_of'],
        ':id'=>$id,
    ]);
    $updated++;
}
echo "schools_updated={$updated}\n";
echo "unmatched_schools=".count($unmatched)."\n";
if ($unmatched) echo "unmatched_details=".json_encode($unmatched, JSON_UNESCAPED_UNICODE)."\n";
