<?php
declare(strict_types=1);

/**
 * Serial-number lookup shared by the admin "Add Asset" form and the school
 * portal "Add Laptop" form.
 *
 * Matching rule (must stay identical to the UNIQUE indexes created by
 * scripts/migrate_serial_unique.php): trimmed, case-insensitive, across ALL
 * schools. Blank serials never match.
 */

/** Existing receipt_assets row with this serial (any school), or null. */
function dcpFindAssetBySerial(PDO $pdo, string $serial, ?int $excludeAssetId = null): ?array
{
    $serial = trim($serial);
    if ($serial === '') {
        return null;
    }
    $stmt = $pdo->prepare(
        "SELECT a.id,a.school_id,a.receipt_id,a.property_no,a.serial_no,a.item_type,a.brand,a.model,a.received_date,
                a.condition_status,a.end_user,r.package_type,r.program_year,r.batch_no,r.funding_source,
                s.school_id AS school_code,s.school_name
           FROM receipt_assets a
           JOIN schools s ON s.id=a.school_id
           LEFT JOIN receipts r ON r.id=a.receipt_id
          WHERE LOWER(TRIM(a.serial_no))=LOWER(TRIM(?)) AND TRIM(COALESCE(a.serial_no,''))<>'' AND (? IS NULL OR a.id<>?)
          ORDER BY a.id LIMIT 1"
    );
    $stmt->execute([$serial, $excludeAssetId, $excludeAssetId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Existing teacher_laptops row with this serial (any school), or null. */
function dcpFindTeacherLaptopBySerial(PDO $pdo, string $serial, ?int $excludeLaptopId = null): ?array
{
    $serial = trim($serial);
    if ($serial === '') {
        return null;
    }
    $stmt = $pdo->prepare(
        "SELECT l.id,l.school_id,l.source_asset_id,l.brand,l.model,l.serial_number,l.property_number,l.source_batch,
                l.date_issued,l.condition_status,l.assignment_status,s.school_id AS school_code,s.school_name
           FROM teacher_laptops l
           JOIN schools s ON s.id=l.school_id
          WHERE LOWER(TRIM(l.serial_number))=LOWER(TRIM(?)) AND TRIM(COALESCE(l.serial_number,''))<>'' AND (? IS NULL OR l.id<>?)
          ORDER BY l.id LIMIT 1"
    );
    $stmt->execute([$serial, $excludeLaptopId, $excludeLaptopId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Teacher laptop already linked to a given asset id, or null. */
function dcpFindTeacherLaptopByAssetId(PDO $pdo, int $assetId): ?array
{
    $stmt = $pdo->prepare('SELECT id,school_id,serial_number FROM teacher_laptops WHERE source_asset_id=? LIMIT 1');
    $stmt->execute([$assetId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Lookup result for the browser. Deliberately returns only equipment fields
 * (no teacher names or end users) because a school may see another school's match.
 *
 * status: "laptop" (teacher laptop record exists), "asset" (asset exists, no laptop
 * record yet), "none" (new), "invalid" (blank serial).
 */
function dcpSerialLookup(PDO $pdo, string $serial, ?int $currentSchoolId = null): array
{
    $serial = trim($serial);
    if ($serial === '') {
        return ['status' => 'invalid', 'message' => 'Enter or scan a serial number.'];
    }
    $pick = static function (array $row, array $keys): array {
        $out = [];
        foreach ($keys as $key) { $out[$key] = $row[$key] ?? null; }
        return $out;
    };
    $result = ['status' => 'none', 'serial' => $serial, 'laptop' => null, 'asset' => null];

    $asset = dcpFindAssetBySerial($pdo, $serial);
    if ($asset) {
        $result['asset'] = $pick($asset, ['id','school_id','school_code','school_name','property_no','serial_no','item_type','brand','model','received_date','package_type','program_year','batch_no','funding_source']);
        $result['asset']['same_school'] = $currentSchoolId !== null && (int)$asset['school_id'] === $currentSchoolId;
        $result['status'] = 'asset';
    }
    $laptop = dcpFindTeacherLaptopBySerial($pdo, $serial);
    if (!$laptop && $asset) {
        $laptop = dcpFindTeacherLaptopByAssetId($pdo, (int)$asset['id']);
        if ($laptop) { $laptop = dcpFindTeacherLaptopBySerial($pdo, (string)$laptop['serial_number']); }
    }
    if ($laptop) {
        $result['laptop'] = $pick($laptop, ['id','school_id','school_code','school_name','source_asset_id','brand','model','serial_number','property_number','source_batch','date_issued','condition_status','assignment_status']);
        $result['laptop']['same_school'] = $currentSchoolId !== null && (int)$laptop['school_id'] === $currentSchoolId;
        $result['status'] = 'laptop';
    }
    return $result;
}

function dcpSendJson(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Parse "?highlight=1,2,3" style lists into a set of ints. */
function dcpHighlightIds(string $raw): array
{
    $ids = [];
    foreach (explode(',', $raw) as $part) {
        $id = (int)trim($part);
        if ($id > 0) { $ids[$id] = true; }
    }
    return $ids;
}
