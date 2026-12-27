<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/proper-case.php';

require_once __DIR__ . '/serial_lookup.php';

function teacherLaptopPersonKey(string $value): string
{
    $value = teacherLaptopCleanName($value);
    $value = strtolower($value);
    $tokens = preg_split('/[^a-z0-9]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    sort($tokens, SORT_STRING);
    return implode(' ', $tokens);
}

function teacherLaptopCleanName(string $value): string
{
    return trim(preg_replace('/\s+-\s+\d{4,12}\s*$/', '', trim($value)) ?? trim($value));
}

function teacherLaptopEmployeeFromAsset(string $value): string
{
    return preg_match('/(?:\s+-\s+|\b)(\d{4,12})\s*$/', trim($value), $match) ? $match[1] : '';
}

function teacherLaptopAssetCondition(string $value): string
{
    $value = strtolower(trim($value));
    if (str_contains($value, 'unserviceable') || str_contains($value, 'condemn') || str_contains($value, 'beyond repair')) {
        return 'Unserviceable';
    }
    if (str_contains($value, 'repair') || str_contains($value, 'damage') || str_contains($value, 'partial') || str_contains($value, 'defect')) {
        return 'Needs Repair';
    }
    return in_array($value, ['serviceable', 'functional', 'working', 'good', 'good condition'], true) ? 'Working' : 'Needs Repair';
}

function teacherLaptopCampaignsForSchool(PDO $pdo, int $schoolId): array
{
    $stmt = $pdo->prepare('SELECT c.*,cs.status school_status,cs.first_opened_at,cs.last_updated_at,cs.submitted_at,cs.submitted_by_email
        FROM teacher_laptop_campaigns c
        JOIN teacher_laptop_campaign_schools cs ON cs.campaign_id=c.id AND cs.school_id=?
        WHERE c.is_active=1 ORDER BY c.due_date IS NULL,c.due_date,c.created_at DESC');
    $stmt->execute([$schoolId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function markTeacherLaptopCampaignProgress(PDO $pdo, int $schoolId, bool $dataChanged = false): void
{
    $sql = 'UPDATE teacher_laptop_campaign_schools SET
        status=CASE WHEN ?=1 OR status="Not Started" THEN "In Progress" ELSE status END,
        first_opened_at=COALESCE(first_opened_at,CURRENT_TIMESTAMP),
        last_updated_at=CASE WHEN ?=1 THEN CURRENT_TIMESTAMP ELSE last_updated_at END,
        submitted_at=CASE WHEN ?=1 THEN NULL ELSE submitted_at END,
        submitted_by_email=CASE WHEN ?=1 THEN NULL ELSE submitted_by_email END,
        updated_at=CURRENT_TIMESTAMP
        WHERE school_id=? AND campaign_id IN (SELECT id FROM teacher_laptop_campaigns WHERE is_active=1)';
    $changed = $dataChanged ? 1 : 0;
    $pdo->prepare($sql)->execute([$changed,$changed,$changed,$changed,$schoolId]);
}

function submitTeacherLaptopCampaign(PDO $pdo, int $schoolId, int $campaignId, string $email, string $notes = ''): void
{
    $stmt = $pdo->prepare('UPDATE teacher_laptop_campaign_schools SET status="Submitted",first_opened_at=COALESCE(first_opened_at,CURRENT_TIMESTAMP),last_updated_at=COALESCE(last_updated_at,CURRENT_TIMESTAMP),submitted_at=CURRENT_TIMESTAMP,submitted_by_email=?,notes=?,updated_at=CURRENT_TIMESTAMP WHERE campaign_id=? AND school_id=? AND campaign_id IN (SELECT id FROM teacher_laptop_campaigns WHERE is_active=1)');
    $stmt->execute([$email,trim($notes),$campaignId,$schoolId]);
    if (!$stmt->rowCount()) { throw new RuntimeException('This update campaign is no longer active.'); }
}

/** Import teacher-issued laptop assets that are not yet in the accountability module. */
function syncTeacherLaptopsFromAssets(PDO $pdo, ?int $schoolId = null): array
{
    $personSql = 'SELECT id,school_id,employee_id,full_name,position FROM school_personnel WHERE inactive=0';
    $personParams = [];
    if ($schoolId !== null) { $personSql .= ' AND school_id=?'; $personParams[] = $schoolId; }
    $personStmt = $pdo->prepare($personSql);
    $personStmt->execute($personParams);
    $byEmployee = [];
    $byName = [];
    foreach ($personStmt as $person) {
        $sid = (int)$person['school_id'];
        $employee = preg_replace('/[^a-z0-9]/i', '', (string)$person['employee_id']) ?? '';
        if ($employee !== '') { $byEmployee[$sid][strtolower($employee)] = $person; }
        $nameKey = teacherLaptopPersonKey((string)$person['full_name']);
        if ($nameKey !== '') { $byName[$sid][$nameKey] = $person; }
    }

    $assetSql = 'SELECT a.id,a.school_id,a.brand,a.model,a.serial_no,a.property_no,a.end_user,a.accountable_officer,
        a.condition_status,a.received_date,a.remarks,r.program_year,r.package_type,r.batch_no,r.date_received,r.funding_source
        FROM receipt_assets a LEFT JOIN receipts r ON r.id=a.receipt_id
        WHERE (LOWER(COALESCE(a.item_type,"")) LIKE "%laptop%" OR LOWER(COALESCE(a.model,"")) LIKE "%laptop%" OR LOWER(COALESCE(a.specifications,"")) LIKE "%laptop%")
          AND (LOWER(COALESCE(r.package_type,"")) LIKE "%teacher%" OR TRIM(COALESCE(a.end_user,""))<>"")
          AND NOT EXISTS (SELECT 1 FROM teacher_laptops tl WHERE tl.source_asset_id=a.id)';
    $assetParams = [];
    if ($schoolId !== null) { $assetSql .= ' AND a.school_id=?'; $assetParams[] = $schoolId; }
    $assetSql .= ' ORDER BY a.school_id,a.id';
    $assetStmt = $pdo->prepare($assetSql);
    $assetStmt->execute($assetParams);
    $assets = $assetStmt->fetchAll(PDO::FETCH_ASSOC);

    // Serial numbers are unique across all schools (trimmed, case-insensitive).
    $findSerial = $pdo->prepare('SELECT id,source_asset_id FROM teacher_laptops WHERE LOWER(TRIM(serial_number))=LOWER(TRIM(?)) LIMIT 1');
    $linkExisting = $pdo->prepare('UPDATE teacher_laptops SET source_asset_id=?,assigned_personnel_id=COALESCE(assigned_personnel_id,?),assigned_teacher_name=CASE WHEN TRIM(COALESCE(assigned_teacher_name,""))="" THEN ? ELSE assigned_teacher_name END,assigned_employee_id=CASE WHEN TRIM(COALESCE(assigned_employee_id,""))="" THEN ? ELSE assigned_employee_id END,assigned_position=CASE WHEN TRIM(COALESCE(assigned_position,""))="" THEN ? ELSE assigned_position END,updated_at=CURRENT_TIMESTAMP WHERE id=?');
    $insert = $pdo->prepare('INSERT INTO teacher_laptops (school_id,source_asset_id,assigned_personnel_id,assigned_teacher_name,assigned_employee_id,assigned_position,brand,model,serial_number,property_number,source_batch,date_issued,condition_status,assignment_status,remarks) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $history = $pdo->prepare('INSERT INTO teacher_laptop_assignments (laptop_id,school_id,personnel_id,teacher_name,employee_id,position,assigned_at,assignment_status,remarks,created_by) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $started = !$pdo->inTransaction();
    if ($started) { $pdo->beginTransaction(); }
    $imported = 0;
    $linked = 0;
    $skipped = 0;
    try {
        foreach ($assets as $asset) {
            $sid = (int)$asset['school_id'];
            $endUserRaw = trim((string)$asset['end_user']);
            $employee = teacherLaptopEmployeeFromAsset($endUserRaw);
            $nameKey = teacherLaptopPersonKey($endUserRaw);
            $person = ($employee !== '' ? ($byEmployee[$sid][strtolower($employee)] ?? null) : null) ?? ($nameKey !== '' ? ($byName[$sid][$nameKey] ?? null) : null);
            $teacherName = teacherLaptopCleanName((string)($person['full_name'] ?? $endUserRaw));
            $employee = trim((string)($person['employee_id'] ?? $employee));
            $position = trim((string)($person['position'] ?? ''));
            $serialRaw = trim((string)$asset['serial_no']);
            $serial = $serialRaw !== '' ? $serialRaw : 'ASSET-' . (int)$asset['id'] . '-NO-SERIAL';
            $sourceParts = array_filter([
                trim((string)$asset['package_type']),
                trim((string)$asset['program_year']),
                trim((string)$asset['batch_no']),
                trim((string)$asset['funding_source']),
            ], static fn(string $part): bool => $part !== '');
            $source = implode(' · ', array_values(array_unique($sourceParts)));
            $issuedDate = trim((string)$asset['received_date']) ?: trim((string)$asset['date_received']);
            $assignmentStatus = $endUserRaw !== '' ? 'Issued' : 'Returned';
            $remarks = trim((string)$asset['remarks']);

            $existingId = 0;
            if ($serialRaw !== '') {
                $findSerial->execute([$serial]);
                $existing = $findSerial->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($existing && $existing['source_asset_id'] !== null && (int)$existing['source_asset_id'] !== (int)$asset['id']) {
                    $skipped++; // same serial already linked to a different asset record
                    continue;
                }
                $existingId = (int)($existing['id'] ?? 0);
            }
            if ($existingId > 0) {
                $linkExisting->execute([(int)$asset['id'],$person['id']??null,$teacherName,$employee,$position,$existingId]);
                $laptopId = $existingId;
                $linked++;
            } else {
                $insert->execute([
                    $sid,(int)$asset['id'],$person['id']??null,$teacherName,$employee,$position,
                    trim((string)$asset['brand']) ?: 'Not recorded',trim((string)$asset['model']) ?: 'Not recorded',$serial,
                    trim((string)$asset['property_no']),$source,$issuedDate,teacherLaptopAssetCondition((string)$asset['condition_status']),
                    $assignmentStatus,$remarks,
                ]);
                $laptopId = (int)$pdo->lastInsertId();
                $imported++;
            }
            if ($endUserRaw !== '') {
                $history->execute([$laptopId,$sid,$person['id']??null,$teacherName !== '' ? $teacherName : $endUserRaw,$employee,$position,$issuedDate !== '' ? $issuedDate : date('Y-m-d'),'Issued',$remarks,'Asset Inventory Import']);
            }
        }
        if ($started) { $pdo->commit(); }
    } catch (Throwable $error) {
        if ($started && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
    return ['imported'=>$imported,'linked'=>$linked,'skipped'=>$skipped];
}

function teacherLaptopPersonnel(PDO $pdo, int $schoolId, int $personnelId): array
{
    $stmt = $pdo->prepare('SELECT id,school_id,employee_id,full_name,position,inactive FROM school_personnel WHERE id=? AND school_id=?');
    $stmt->execute([$personnelId, $schoolId]);
    $person = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$person || (int)$person['inactive'] === 1) {
        throw new RuntimeException('Select an active personnel record from this school.');
    }
    return $person;
}

function teacherLaptopForSchool(PDO $pdo, int $schoolId, int $laptopId): array
{
    $stmt = $pdo->prepare('SELECT * FROM teacher_laptops WHERE id=? AND school_id=?');
    $stmt->execute([$laptopId, $schoolId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Teacher laptop record was not found for this school.');
    }
    return $row;
}

function saveTeacherLaptop(PDO $pdo, int $schoolId, array $input, string $actor): int
{
    $laptopId = max(0, (int)($input['laptop_id'] ?? 0));
    $personnelId = max(0, (int)($input['personnel_id'] ?? 0));
    $brand = trim((string)($input['brand'] ?? ''));
    $model = trim((string)($input['model'] ?? ''));
    $serial = trim((string)($input['serial_number'] ?? ''));
    $property = trim((string)($input['property_number'] ?? ''));
    $source = trim((string)($input['source_batch'] ?? ''));
    $dateIssued = trim((string)($input['date_issued'] ?? ''));
    $condition = trim((string)($input['condition_status'] ?? 'Working'));
    $status = trim((string)($input['assignment_status'] ?? 'Issued'));
    $remarks = trim((string)($input['remarks'] ?? ''));

    if ($brand === '' || $model === '' || $serial === '') {
        throw new RuntimeException('Brand, model, and serial number are required.');
    }
    if (!in_array($condition, ['Working', 'Needs Repair', 'Unserviceable'], true)) {
        throw new RuntimeException('Select a valid laptop condition.');
    }
    if (!in_array($status, ['Issued', 'Returned', 'Transferred', 'Lost'], true)) {
        throw new RuntimeException('Select a valid laptop assignment status.');
    }
    if ($status === 'Issued' && $personnelId < 1) {
        throw new RuntimeException('An issued laptop must be linked to an active personnel record.');
    }
    $person = $personnelId > 0 ? teacherLaptopPersonnel($pdo, $schoolId, $personnelId) : null;

    // Serial lookup (trimmed, case-insensitive, all schools).
    $linkAssetId = 0;      // existing receipt_assets row to link a NEW laptop record to
    $transferFrom = null;  // existing laptop record owned by another school
    if ($laptopId > 0) {
        if (dcpFindTeacherLaptopBySerial($pdo, $serial, $laptopId)) {
            throw new RuntimeException('This serial number is already registered to another laptop record.');
        }
    } else {
        $existingLaptop = dcpFindTeacherLaptopBySerial($pdo, $serial);
        if (!$existingLaptop) {
            $existingAsset = dcpFindAssetBySerial($pdo, $serial);
            if ($existingAsset) {
                $linkedLaptop = dcpFindTeacherLaptopByAssetId($pdo, (int)$existingAsset['id']);
                if ($linkedLaptop) {
                    $existingLaptop = dcpFindTeacherLaptopBySerial($pdo, (string)$linkedLaptop['serial_number']);
                } else {
                    $linkAssetId = (int)$existingAsset['id'];
                }
            }
        }
        if ($existingLaptop) {
            // Link to the existing record instead of creating a duplicate.
            $laptopId = (int)$existingLaptop['id'];
            if ((int)$existingLaptop['school_id'] !== $schoolId) {
                $transferFrom = $existingLaptop;
            }
        }
    }

    $pdo->beginTransaction();
    try {
        if ($transferFrom) {
            $note = 'Linked by serial lookup from school ' . $transferFrom['school_code'] . ' (' . $transferFrom['school_name'] . ') on ' . date('Y-m-d') . ' by ' . $actor . '.';
            $remarks = trim($remarks . ($remarks !== '' ? ' ' : '') . $note);
            $pdo->prepare('UPDATE teacher_laptop_assignments SET ended_at=CURRENT_TIMESTAMP,assignment_status=? WHERE laptop_id=? AND ended_at IS NULL')
                ->execute(['Transferred', $laptopId]);
            $pdo->prepare('UPDATE teacher_laptops SET school_id=?,assigned_personnel_id=NULL,updated_at=CURRENT_TIMESTAMP WHERE id=?')
                ->execute([$schoolId, $laptopId]);
        }
        $previous = $laptopId > 0 ? teacherLaptopForSchool($pdo, $schoolId, $laptopId) : null;
        if ($previous) {
            $stmt = $pdo->prepare('UPDATE teacher_laptops SET assigned_personnel_id=?,assigned_teacher_name=?,assigned_employee_id=?,assigned_position=?,brand=?,model=?,serial_number=?,property_number=?,source_batch=?,date_issued=?,condition_status=?,assignment_status=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND school_id=?');
            $stmt->execute([$personnelId ?: null,$person['full_name']??'',$person['employee_id']??'',$person['position']??'',$brand,$model,$serial,$property,$source,$dateIssued,$condition,$status,$remarks,$laptopId,$schoolId]);
        } else {
            $stmt = $pdo->prepare('INSERT INTO teacher_laptops (school_id,source_asset_id,assigned_personnel_id,assigned_teacher_name,assigned_employee_id,assigned_position,brand,model,serial_number,property_number,source_batch,date_issued,condition_status,assignment_status,remarks) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $stmt->execute([$schoolId,$linkAssetId ?: null,$personnelId ?: null,$person['full_name']??'',$person['employee_id']??'',$person['position']??'',$brand,$model,$serial,$property,$source,$dateIssued,$condition,$status,$remarks]);
            $laptopId = (int)$pdo->lastInsertId();
        }

        $sourceAssetId = (int)($previous['source_asset_id'] ?? $linkAssetId);
        if ($sourceAssetId > 0) {
            $assetCondition = match ($condition) { 'Working' => 'Serviceable', 'Needs Repair' => 'For Repair', default => 'Unserviceable' };
            $assetEndUser = $status === 'Issued' && $person ? trim((string)$person['full_name'] . ((string)$person['employee_id'] !== '' ? ' - ' . $person['employee_id'] : '')) : '';
            $assetUpdate = $pdo->prepare('UPDATE receipt_assets SET brand=?,model=?,serial_no=?,property_no=?,end_user=?,condition_status=?,received_date=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND school_id=?');
            $assetUpdate->execute([$brand,$model,$serial,$property,$assetEndUser,$assetCondition,$dateIssued,$remarks,$sourceAssetId,$schoolId]);
        }

        $previousPerson = (int)($previous['assigned_personnel_id'] ?? 0);
        $previousStatus = (string)($previous['assignment_status'] ?? '');
        $assignmentChanged = !$previous || $previousPerson !== $personnelId || $previousStatus !== $status;
        if ($assignmentChanged) {
            $close = $pdo->prepare('UPDATE teacher_laptop_assignments SET ended_at=COALESCE(NULLIF(?,""),CURRENT_TIMESTAMP),assignment_status=? WHERE laptop_id=? AND ended_at IS NULL');
            $close->execute([$dateIssued, $status === 'Issued' ? 'Transferred' : $status, $laptopId]);
            if ($person) {
                $history = $pdo->prepare('INSERT INTO teacher_laptop_assignments (laptop_id,school_id,personnel_id,teacher_name,employee_id,position,assigned_at,assignment_status,remarks,created_by) VALUES (?,?,?,?,?,?,?,?,?,?)');
                $history->execute([$laptopId,$schoolId,(int)$person['id'],$person['full_name'],$person['employee_id'],$person['position'],$dateIssued !== '' ? $dateIssued : date('Y-m-d'),$status,$remarks,$actor]);
            }
        }
        $pdo->commit();
        return $laptopId;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function teacherLaptopSummary(PDO $pdo, int $schoolId): array
{
    $teacherSql = "LOWER(COALESCE(position,'')) LIKE '%teacher%' AND LOWER(COALESCE(position,'')) NOT LIKE '%head teacher%'";
    $stmt = $pdo->prepare('SELECT
        (SELECT COUNT(*) FROM school_personnel WHERE school_id=? AND inactive=0 AND ' . $teacherSql . ') total_teachers,
        (SELECT COUNT(DISTINCT COALESCE(NULLIF(assigned_employee_id,""),NULLIF(assigned_teacher_name,""))) FROM teacher_laptops WHERE school_id=? AND assignment_status="Issued" AND COALESCE(NULLIF(assigned_employee_id,""),NULLIF(assigned_teacher_name,"")) IS NOT NULL) teachers_with_laptops,
        (SELECT COUNT(*) FROM teacher_laptops WHERE school_id=? AND condition_status="Working") working_laptops,
        (SELECT COUNT(*) FROM teacher_laptops WHERE school_id=? AND condition_status="Needs Repair") repair_laptops,
        (SELECT COUNT(*) FROM teacher_laptops WHERE school_id=? AND condition_status="Unserviceable") unserviceable_laptops,
        (SELECT COUNT(*) FROM teacher_laptops WHERE school_id=?) total_laptops');
    $stmt->execute([$schoolId,$schoolId,$schoolId,$schoolId,$schoolId,$schoolId]);
    $summary = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $summary['teachers_without_laptops'] = max(0, (int)($summary['total_teachers'] ?? 0) - (int)($summary['teachers_with_laptops'] ?? 0));
    return $summary;
}

function teacherLaptopRows(PDO $pdo, int $schoolId): array
{
    $stmt = $pdo->prepare('SELECT l.*,COALESCE(NULLIF(p.full_name,""),NULLIF(l.assigned_teacher_name,"")) teacher_name,
        COALESCE(NULLIF(p.employee_id,""),NULLIF(l.assigned_employee_id,"")) employee_id,
        COALESCE(NULLIF(p.position,""),NULLIF(l.assigned_position,"")) position
        FROM teacher_laptops l LEFT JOIN school_personnel p ON p.id=l.assigned_personnel_id
        WHERE l.school_id=? ORDER BY l.created_at DESC,l.id DESC');
    $stmt->execute([$schoolId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) { $row['teacher_name'] = teacherLaptopCleanName((string)($row['teacher_name'] ?? '')); $row = properPersonnel($row); }
    unset($row);
    return $rows;
}

