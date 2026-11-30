<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/db.php';

$source = $argv[1] ?? '';
if ($source === '' || !is_file($source)) {
    fwrite(STDERR, "Usage: php import_elc_recipients.php <source.csv>\n");
    exit(1);
}

$pdo = db();
$handle = fopen($source, 'rb');
if ($handle === false) {
    throw new RuntimeException('Unable to open source CSV.');
}

fgetcsv($handle); // Descriptive title row.
$headers = fgetcsv($handle);
if ($headers === false) {
    throw new RuntimeException('CSV header row is missing.');
}
$headers = array_map(static fn($value) => trim((string) $value), $headers);

$findSchool = $pdo->prepare('SELECT id FROM schools WHERE school_id = ?');
$insertSchool = $pdo->prepare(
    'INSERT INTO schools (school_id, school_name, district, area, attended)
     VALUES (:school_id, :school_name, :district, :area, 0)'
);
$updateSchool = $pdo->prepare(
    'UPDATE schools SET area = CASE WHEN area = "" THEN :area ELSE area END WHERE id = :id'
);
$findReceipt = $pdo->prepare(
    'SELECT id FROM receipts
     WHERE school_id = :school_id AND program_year = :program_year AND package_type = :package_type'
);
$insertReceipt = $pdo->prepare(
    'INSERT INTO receipts
     (school_id, program_year, date_received, package_type, quantity, batch_no,
      delivery_reference, funding_source, status, remarks)
     VALUES
     (:school_id, :program_year, "", :package_type, 1, :batch_no,
      :delivery_reference, :funding_source, "Received", :remarks)'
);

$addedSchools = 0;
$updatedAreas = 0;
$addedReceipts = 0;
$duplicates = 0;
$sourceName = basename($source);

$pdo->beginTransaction();
while (($row = fgetcsv($handle)) !== false) {
    if (count($row) < count($headers)) {
        $row = array_pad($row, count($headers), '');
    }
    $record = array_combine($headers, array_slice($row, 0, count($headers)));
    if ($record === false) {
        continue;
    }

    $schoolCode = trim((string) ($record['School ID'] ?? ''));
    $schoolName = trim((string) ($record['School Name'] ?? ''));
    $district = trim((string) ($record['District'] ?? ''));
    $area = trim((string) ($record['Area'] ?? ''));
    if ($schoolCode === '' || $schoolName === '') {
        continue;
    }

    $findSchool->execute([$schoolCode]);
    $schoolDbId = $findSchool->fetchColumn();
    if ($schoolDbId === false) {
        $insertSchool->execute([
            ':school_id' => $schoolCode,
            ':school_name' => $schoolName,
            ':district' => $district,
            ':area' => $area,
        ]);
        $schoolDbId = (int) $pdo->lastInsertId();
        $addedSchools++;
    } else {
        $updateSchool->execute([':area' => $area, ':id' => $schoolDbId]);
        if ($updateSchool->rowCount() > 0) {
            $updatedAreas++;
        }
    }

    foreach ([2022, 2023, 2024] as $year) {
        $marker = trim((string) ($record['DCP ' . $year] ?? ''));
        if ($marker === '') {
            continue;
        }
        $findReceipt->execute([
            ':school_id' => $schoolDbId,
            ':program_year' => $year,
            ':package_type' => 'E-Learning Cart (eLC)',
        ]);
        if ($findReceipt->fetchColumn() !== false) {
            $duplicates++;
            continue;
        }
        $insertReceipt->execute([
            ':school_id' => $schoolDbId,
            ':program_year' => $year,
            ':package_type' => 'E-Learning Cart (eLC)',
            ':batch_no' => 'DCP ' . $year,
            ':delivery_reference' => $sourceName,
            ':funding_source' => 'DCP ' . $year,
            ':remarks' => 'Imported recipient record; exact delivery date not provided in source CSV.',
        ]);
        $addedReceipts++;
    }
}
$pdo->commit();
fclose($handle);

echo "schools_added={$addedSchools}\n";
echo "school_areas_updated={$updatedAreas}\n";
echo "receipts_added={$addedReceipts}\n";
echo "duplicates_skipped={$duplicates}\n";
