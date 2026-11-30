<?php
declare(strict_types=1);

require_once __DIR__ . '/login_throttle.php';

/**
 * SQL predicate for package names that belong in DCP coverage monitoring.
 * Generic historical names such as "BATCH 29" are DCP packages. Funding source
 * is intentionally not used because imported funding values may be inconsistent.
 */
function dcpPackageSql(string $packageColumn = 'package_type'): string
{
    if (!preg_match('/^[a-z_][a-z0-9_]*(?:\.[a-z_][a-z0-9_]*)?$/i', $packageColumn)) {
        throw new InvalidArgumentException('Invalid package column reference.');
    }
    $package = "LOWER(TRIM(COALESCE($packageColumn, '')))";
    return '(' . $package . " NOT LIKE '%non-dcp%' AND ("
        . $package . " LIKE '%dcp%' OR "
        . $package . " LIKE '%laptop for teacher%' OR "
        . $package . " LIKE '%laptop for teaching%' OR "
        . $package . " LIKE '%l4t%' OR "
        . $package . " LIKE '%e-learning cart%' OR "
        . $package . " LIKE '%elearning cart%' OR "
        . $package . " = 'elc' OR "
        . $package . " LIKE '%smart tv package%' OR "
        . $package . " LIKE '%ict package%' OR "
        . $package . " LIKE '%multimedia package%' OR "
        . $package . " LIKE 'batch %' OR "
        . $package . " LIKE 'batch-%'"
        . '))';
}

/**
 * Merge a legacy generic DCP laptop receipt into the one asset-backed L4T
 * receipt that represents the same school and program year.
 *
 * @return array{school_id:int,program_year:int,package_type:string}
 */
function mergeLegacyDcpEquipmentReceipt(PDO $pdo, int $sourceId, int $targetId): array
{
    $stmt = $pdo->prepare(
        'SELECT r.*,
                (SELECT COUNT(*) FROM receipt_assets a WHERE a.receipt_id=r.id) linked_asset_count
         FROM receipts r WHERE r.id IN (?,?) ORDER BY r.id'
    );
    $stmt->execute([$sourceId,$targetId]);
    $byId = [];
    foreach ($stmt->fetchAll() as $row) { $byId[(int)$row['id']] = $row; }
    $source = $byId[$sourceId] ?? null;
    $target = $byId[$targetId] ?? null;
    $sourceRemarks = strtolower((string)($source['remarks'] ?? ''));
    $targetPackage = strtolower(trim((string)($target['package_type'] ?? '')));
    $validTarget = str_contains($targetPackage, 'laptop for teacher')
        || str_contains($targetPackage, 'laptop for teaching')
        || str_contains($targetPackage, 'l4t');
    $valid = $source && $target
        && (int)$source['school_id'] === (int)$target['school_id']
        && (int)$source['program_year'] === (int)$target['program_year']
        && strtolower(trim((string)$source['package_type'])) === 'dcp equipment package'
        && str_contains($sourceRemarks, 'reported equipment: laptops')
        && (int)$source['linked_asset_count'] === 0
        && (int)$target['linked_asset_count'] > 0
        && $validTarget;
    if (!$valid) {
        throw new RuntimeException('These records are not a safe legacy DCP-to-L4T match.');
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) { $pdo->beginTransaction(); }
    try {
        $pdo->prepare('UPDATE receipt_documents SET receipt_id=? WHERE receipt_id=?')->execute([$targetId,$sourceId]);
        if (dbTableExists($pdo, 'school_portal_requests')) {
            $pdo->prepare('UPDATE school_portal_requests SET target_receipt_id=? WHERE target_receipt_id=?')->execute([$targetId,$sourceId]);
        }
        $legacyPrefix = 'Reconciled with legacy DCP Equipment Package recipient record.';
        $targetRemarks = trim((string)$target['remarks']);
        if (!str_contains($targetRemarks, $legacyPrefix)) {
            $targetRemarks = trim($targetRemarks . ' ' . $legacyPrefix . ' ' . trim((string)$source['remarks']));
        }
        $targetDate = trim((string)$target['date_received']) !== '' ? (string)$target['date_received'] : (string)$source['date_received'];
        $targetFunding = trim((string)$target['funding_source']) !== '' ? (string)$target['funding_source'] : (string)$source['funding_source'];
        $pdo->prepare('UPDATE receipts SET date_received=?,funding_source=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')
            ->execute([$targetDate,$targetFunding,$targetRemarks,$targetId]);
        $pdo->prepare('DELETE FROM receipts WHERE id=?')->execute([$sourceId]);
        if ($ownsTransaction) { $pdo->commit(); }
    } catch (Throwable $error) {
        if ($ownsTransaction && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
    return [
        'school_id'=>(int)$source['school_id'],
        'program_year'=>(int)$target['program_year'],
        'package_type'=>(string)$target['package_type'],
    ];
}

function packageAliasFamily(?string $packageType): string
{
    $name = strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', ' ', (string)$packageType)));
    $compact = str_replace(' ', '', $name);
    if ($compact === 'elc' || str_contains($compact, 'elearningcart')) { return 'elc'; }
    if ($compact === 'l4t' || str_contains($compact, 'laptopforteacher') || str_contains($compact, 'laptopforteaching')) { return 'l4t'; }
    return '';
}

/** Merge safe aliases when one imported receipt has assets and the other does not. */
function reconcilePackageAliasDuplicates(PDO $pdo): int
{
    $rows = $pdo->query('SELECT r.*,(SELECT COUNT(*) FROM receipt_assets a WHERE a.receipt_id=r.id) linked_asset_count FROM receipts r ORDER BY r.school_id,r.program_year,r.id')->fetchAll();
    $groups = [];
    foreach ($rows as $row) {
        $family = packageAliasFamily((string)$row['package_type']);
        if ($family !== '') { $groups[(int)$row['school_id'].'|'.(int)$row['program_year'].'|'.$family][] = $row; }
    }
    $merged = 0;
    foreach ($groups as $group) {
        $targets = array_values(array_filter($group, static fn(array $row): bool => (int)$row['linked_asset_count'] > 0));
        $sources = array_values(array_filter($group, static fn(array $row): bool => (int)$row['linked_asset_count'] === 0));
        if (count($targets) !== 1 || !$sources) { continue; }
        $target = $targets[0];
        foreach ($sources as $source) {
            $sourceRemarks = strtolower((string)$source['remarks']);
            if (!str_contains($sourceRemarks, 'imported recipient record') && !str_contains($sourceRemarks, 'reported equipment:') && !str_contains($sourceRemarks, 'no recorded assets in excel')) { continue; }
            $ownsTransaction = !$pdo->inTransaction();
            if ($ownsTransaction) { $pdo->beginTransaction(); }
            try {
                $pdo->prepare('UPDATE receipt_documents SET receipt_id=? WHERE receipt_id=?')->execute([(int)$target['id'],(int)$source['id']]);
                if (dbTableExists($pdo, 'school_portal_requests')) { $pdo->prepare('UPDATE school_portal_requests SET target_receipt_id=? WHERE target_receipt_id=?')->execute([(int)$target['id'],(int)$source['id']]); }
                $note = 'Automatically merged equivalent package label "'.trim((string)$source['package_type']).'".';
                $remarks = trim((string)$target['remarks']);
                if (!str_contains($remarks, $note)) { $remarks = trim($remarks.' '.$note.' '.trim((string)$source['remarks'])); }
                $date = trim((string)$target['date_received']) !== '' ? (string)$target['date_received'] : (string)$source['date_received'];
                $funding = trim((string)$target['funding_source']) !== '' ? (string)$target['funding_source'] : (string)$source['funding_source'];
                $pdo->prepare('UPDATE receipts SET date_received=?,funding_source=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$date,$funding,$remarks,(int)$target['id']]);
                $pdo->prepare('DELETE FROM receipts WHERE id=?')->execute([(int)$source['id']]);
                if ($ownsTransaction) { $pdo->commit(); }
                $merged++;
            } catch (Throwable $error) {
                if ($ownsTransaction && $pdo->inTransaction()) { $pdo->rollBack(); }
                throw $error;
            }
        }
    }
    return $merged;
}

/**
 * Normalize 2018 workbook labels for the FY 2017 DCP Batch 42 package.
 * The receipt year remains 2018 because that is the recorded delivery year;
 * the funding source retains the official FY 2017 procurement year.
 */
function reconcileBatch42PackageNames(PDO $pdo): int
{
    $canonical = 'DCP Batch 42 - New e-Classroom for Grades 4-6';
    $officialNote = 'Official classification: DCP Batch 42 - New e-Classroom for Grades 4-6 (FY 2017 DCP; delivered/recorded in 2018).';
    $rows = $pdo->query(
        "SELECT r.*,
                (SELECT COUNT(*) FROM receipt_assets a WHERE a.receipt_id=r.id) linked_asset_count
         FROM receipts r WHERE r.program_year=2018"
    )->fetchAll();
    if (!$rows) { return 0; }
    $targetCheck = $pdo->prepare(
        'SELECT id FROM receipts
         WHERE school_id=? AND program_year=2018
           AND LOWER(TRIM(package_type))=LOWER(TRIM(?)) AND id<>? LIMIT 1'
    );
    $update = $pdo->prepare(
        'UPDATE receipts SET package_type=?,quantity=?,funding_source=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=?'
    );
    $changed = 0;
    $pdo->beginTransaction();
    try {
        foreach ($rows as $row) {
            $name = strtolower(trim((string)$row['package_type']));
            if ($name === strtolower($canonical)) { continue; }
            $compact = (string)preg_replace('/[^a-z0-9]+/', '', $name);
            $isGradeFourToSix = str_contains($compact, 'g4g6')
                || str_contains($compact, 'g4to6')
                || str_contains($compact, 'grades4to6');
            if (!$isGradeFourToSix && !str_contains($compact, 'batch42')) { continue; }
            $targetCheck->execute([(int)$row['school_id'],$canonical,(int)$row['id']]);
            if ($targetCheck->fetchColumn() !== false) { continue; }
            $remarks = trim((string)$row['remarks']);
            if (!str_contains($remarks, $officialNote)) { $remarks = trim($remarks . ' ' . $officialNote); }
            $automaticInventoryRecord = str_starts_with($remarks, 'Automatically extracted from DCP PSF ICT Inventory workbook.');
            $quantity = ((int)$row['linked_asset_count'] > 0 || $automaticInventoryRecord) ? 1 : max(1,(int)$row['quantity']);
            $update->execute([$canonical,$quantity,'DCP FY 2017',$remarks,(int)$row['id']]);
            $changed++;
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
    return $changed;
}

function canonicalDistrictName(?string $district): string
{
    $clean = trim((string) preg_replace('/\s+/u', ' ', (string) $district));
    if ($clean === '') { return ''; }
    $canonical = ucwords(strtolower($clean));
    $canonical = preg_replace_callback('/\b(?:i|ii|iii|iv|v|vi|vii|viii|ix|x)\b/i', static fn(array $match): string => strtoupper($match[0]), $canonical);
    $canonical = preg_replace('/\bMacarthur\b/', 'MacArthur', (string) $canonical);
    return (string) $canonical;
}

function personnelPositionRequiresOic(?string $position): bool
{
    $normalized = trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) $position)));
    return str_contains($normalized, 'head teacher') || str_contains($normalized, 'principal');
}

function schoolCompleteAddress(?string $street, ?string $barangay, ?string $municipality, ?string $province): string
{
    $clean = static fn(?string $value): string => trim((string) preg_replace('/\s+/u', ' ', trim((string) $value, " \t\n\r\0\x0B,")));
    $street = $clean($street);
    $barangay = $clean($barangay);
    $municipality = $clean($municipality);
    $province = $clean($province);
    if ($barangay !== '' && !preg_match('/^(?:brgy\.?|barangay)\s+/i', $barangay)) { $barangay = 'Brgy. ' . $barangay; }
    $parts = [];
    foreach ([$street, $barangay, $municipality, $province] as $part) {
        if ($part === '') { continue; }
        $key = strtolower($part);
        if (!isset($parts[$key])) { $parts[$key] = $part; }
    }
    return implode(', ', array_values($parts));
}

function schoolOfficialEmail(?string $schoolCode): string
{
    $schoolCode = trim((string) $schoolCode);
    return strtolower($schoolCode . '@deped.gov.ph');
}

/**
 * Idempotent repair for high-confidence package matches that older imports
 * placed under Non-DCP because the workbook package cells were blank.
 */
function reconcileKnownDcpAssetPackages(PDO $pdo): int
{
    $wrongAssets = $pdo->query(
        "SELECT a.id,a.school_id,a.receipt_id,a.item_type,a.brand,a.model,r.program_year source_year
         FROM receipt_assets a
         JOIN receipts r ON r.id=a.receipt_id
         WHERE LOWER(TRIM(r.package_type))='non-dcp equipment inventory'"
    )->fetchAll();
    if (!$wrongAssets) { return 0; }

    $findTargets = $pdo->prepare(
        "SELECT id,program_year FROM receipts
         WHERE school_id=?
           AND (LOWER(package_type) LIKE '%laptop for teacher%'
             OR LOWER(package_type) LIKE '%laptop for teaching%'
             OR LOWER(package_type) LIKE '%l4t%')
         ORDER BY program_year DESC,id"
    );
    $move = $pdo->prepare('UPDATE receipt_assets SET receipt_id=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
    $oldReceiptIds = [];
    $movedAssetIds = [];
    $moved = 0;

    $pdo->beginTransaction();
    try {
        foreach ($wrongAssets as $asset) {
            $brand = (string)preg_replace('/[^a-z0-9]+/', '', strtolower((string)$asset['brand']));
            $model = (string)preg_replace('/[^a-z0-9]+/', '', strtolower((string)$asset['model']));
            if ((!str_contains($brand, 'msi') && !str_contains($model, 'msi')) || !str_contains($model, 'modern14hd12mg')) { continue; }
            $findTargets->execute([(int)$asset['school_id']]);
            $targets = $findTargets->fetchAll();
            $preferredTargets = array_values(array_filter($targets, static fn(array $target):bool=>(int)$target['program_year']===2023));
            $targetId = count($preferredTargets) === 1
                ? (int)$preferredTargets[0]['id']
                : (count($targets) === 1 ? (int)$targets[0]['id'] : 0);
            if ($targetId < 1) { continue; }
            $move->execute([(int)$targetId,(int)$asset['id']]);
            $oldReceiptIds[(int)$asset['receipt_id']] = true;
            $movedAssetIds[(int)$asset['id']] = true;
            $moved++;
        }

        $smartTvBundles = [];
        foreach ($wrongAssets as $asset) {
            if (isset($movedAssetIds[(int)$asset['id']])) { continue; }
            $itemType = strtolower(trim((string)$asset['item_type']));
            $bundleKey = (int)$asset['school_id'].'|'.(int)$asset['source_year'];
            if (str_contains($itemType, 'smart tv') || str_contains($itemType, 'smart television')) {
                $smartTvBundles[$bundleKey]['school_id'] = (int)$asset['school_id'];
                $smartTvBundles[$bundleKey]['source_year'] = (int)$asset['source_year'];
                $smartTvBundles[$bundleKey]['smart_tvs'][] = $asset;
            } elseif (str_contains($itemType, 'external hard drive') || str_contains($itemType, 'external hdd')) {
                $smartTvBundles[$bundleKey]['school_id'] = (int)$asset['school_id'];
                $smartTvBundles[$bundleKey]['source_year'] = (int)$asset['source_year'];
                $smartTvBundles[$bundleKey]['external_hdds'][] = $asset;
            }
        }
        $findSmartTvTargets = $pdo->prepare(
            "SELECT r.id,r.program_year,r.quantity,
                (SELECT COUNT(*) FROM receipt_assets linked WHERE linked.receipt_id=r.id AND (LOWER(linked.item_type) LIKE '%smart tv%' OR LOWER(linked.item_type) LIKE '%smart television%')) linked_smart_tvs,
                (SELECT COUNT(*) FROM receipt_assets linked WHERE linked.receipt_id=r.id AND (LOWER(linked.item_type) LIKE '%external hard drive%' OR LOWER(linked.item_type) LIKE '%external hdd%')) linked_external_hdds
             FROM receipts r WHERE r.school_id=? AND LOWER(r.package_type) LIKE '%smart tv%' ORDER BY r.program_year DESC,r.id"
        );
        foreach ($smartTvBundles as $bundle) {
            $findSmartTvTargets->execute([(int)$bundle['school_id']]);
            $targets = $findSmartTvTargets->fetchAll();
            $sameYearTargets = array_values(array_filter($targets,static fn(array $target):bool=>(int)$target['program_year']===(int)$bundle['source_year']));
            $target = count($sameYearTargets) === 1 ? $sameYearTargets[0] : (count($targets) === 1 ? $targets[0] : null);
            if (!$target) { continue; }
            $assetGroups = [
                'smart_tvs'=>max(0,(int)$target['quantity']-(int)$target['linked_smart_tvs']),
                'external_hdds'=>max(0,(int)$target['quantity']-(int)$target['linked_external_hdds']),
            ];
            foreach ($assetGroups as $groupName => $remainingExpected) {
                $assets = $bundle[$groupName] ?? [];
                if ($remainingExpected < 1 || count($assets) !== $remainingExpected) { continue; }
                foreach ($assets as $asset) {
                    $move->execute([(int)$target['id'],(int)$asset['id']]);
                    $oldReceiptIds[(int)$asset['receipt_id']] = true;
                    $movedAssetIds[(int)$asset['id']] = true;
                    $moved++;
                }
            }
        }

        $countAssets = $pdo->prepare('SELECT COUNT(*) FROM receipt_assets WHERE receipt_id=?');
        $receiptInfo = $pdo->prepare('SELECT package_type,remarks FROM receipts WHERE id=?');
        $documentCount = $pdo->prepare('SELECT COUNT(*) FROM receipt_documents WHERE receipt_id=?');
        $updateReceipt = $pdo->prepare('UPDATE receipts SET quantity=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
        $deleteReceipt = $pdo->prepare('DELETE FROM receipts WHERE id=?');
        foreach (array_keys($oldReceiptIds) as $oldReceiptId) {
            $receiptInfo->execute([$oldReceiptId]);
            $oldReceipt = $receiptInfo->fetch();
            if (!$oldReceipt || strtolower(trim((string)$oldReceipt['package_type'])) !== 'non-dcp equipment inventory') { continue; }
            $countAssets->execute([$oldReceiptId]);
            $remaining = (int)$countAssets->fetchColumn();
            $remarks = (string)$oldReceipt['remarks'];
            $automatic = str_starts_with($remarks, 'Automatically extracted from DCP PSF ICT Inventory workbook.');
            if ($remaining === 0 && $automatic) {
                $documentCount->execute([$oldReceiptId]);
                if ((int)$documentCount->fetchColumn() === 0) { $deleteReceipt->execute([$oldReceiptId]); continue; }
            }
            if ($automatic) {
                $remarks = (string)preg_replace('/\d+\s+serialized items linked\./i', $remaining.' serialized items linked.', $remarks);
                $updateReceipt->execute([max(1,$remaining),$remarks,$oldReceiptId]);
            }
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
    return $moved;
}

function normalizeSchoolCompleteAddresses(PDO $pdo): int
{
    $changes = [];
    foreach ($pdo->query('SELECT school_id,street,barangay,municipality,province,complete_address FROM school_details')->fetchAll() as $details) {
        $generated = schoolCompleteAddress($details['street'], $details['barangay'], $details['municipality'], $details['province']);
        if ($generated !== '' && $generated !== trim((string) $details['complete_address'])) { $changes[] = [(int) $details['school_id'], $generated]; }
    }
    if (!$changes) { return 0; }
    $pdo->beginTransaction();
    try {
        $update = $pdo->prepare('UPDATE school_details SET complete_address=?,updated_at=CURRENT_TIMESTAMP WHERE school_id=?');
        foreach ($changes as [$schoolId, $address]) { $update->execute([$address, $schoolId]); }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
    return count($changes);
}

function normalizeSchoolDistricts(PDO $pdo): int
{
    $changes = [];
    foreach ($pdo->query('SELECT id,district FROM schools')->fetchAll() as $school) {
        $canonical = canonicalDistrictName($school['district']);
        if ($canonical !== (string) $school['district']) { $changes[] = [(int) $school['id'], $canonical]; }
    }
    if (!$changes) { return 0; }
    $pdo->beginTransaction();
    try {
        $update = $pdo->prepare('UPDATE schools SET district=? WHERE id=?');
        foreach ($changes as [$schoolId, $district]) { $update->execute([$district, $schoolId]); }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
    return count($changes);
}

function dbDriver(PDO $pdo): string
{
    return (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
}

function dbIsMysql(PDO $pdo): bool
{
    return in_array(dbDriver($pdo), ['mysql'], true);
}

function dbIdent(string $identifier): string
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

function dbInsertIgnoreSql(PDO $pdo, string $table, array $columns): string
{
    $insert = dbIsMysql($pdo) ? 'INSERT IGNORE INTO ' : 'INSERT OR IGNORE INTO ';
    return $insert . dbIdent($table) . ' (' . implode(', ', array_map('dbIdent', $columns)) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')';
}

function dbUpsertSql(PDO $pdo, string $table, array $columns, array $conflictColumns, array $updateColumns, array $literalUpdates = []): string
{
    $quotedColumns = implode(', ', array_map('dbIdent', $columns));
    $placeholders = implode(',', array_fill(0, count($columns), '?'));
    if (dbIsMysql($pdo)) {
        $updates = [];
        foreach ($updateColumns as $column) {
            $updates[] = dbIdent($column) . '=VALUES(' . dbIdent($column) . ')';
        }
        foreach ($literalUpdates as $column => $expression) {
            $updates[] = dbIdent((string) $column) . '=' . $expression;
        }
        return 'INSERT INTO ' . dbIdent($table) . ' (' . $quotedColumns . ') VALUES (' . $placeholders . ') ON DUPLICATE KEY UPDATE ' . implode(',', $updates);
    }

    $updates = [];
    foreach ($updateColumns as $column) {
        $updates[] = dbIdent($column) . '=excluded.' . dbIdent($column);
    }
    foreach ($literalUpdates as $column => $expression) {
        $updates[] = dbIdent((string) $column) . '=' . $expression;
    }
    return 'INSERT INTO ' . dbIdent($table) . ' (' . $quotedColumns . ') VALUES (' . $placeholders . ') ON CONFLICT(' . implode(',', array_map('dbIdent', $conflictColumns)) . ') DO UPDATE SET ' . implode(',', $updates);
}

function dbSameDayUploadCondition(PDO $pdo): string
{
    return dbIsMysql($pdo) ? 'DATE(imported_at)=CURRENT_DATE' : 'DATE(imported_at,"localtime")=DATE("now","localtime")';
}

function dbColumnExists(PDO $pdo, string $table, string $column): bool
{
    if (dbIsMysql($pdo)) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $stmt->execute([$table, $column]);
        return (int) $stmt->fetchColumn() > 0;
    }

    $columns = $pdo->query('PRAGMA table_info(' . dbIdent($table) . ')')->fetchAll();
    return in_array($column, array_column($columns, 'name'), true);
}

function dbTableExists(PDO $pdo, string $table): bool
{
    if (dbIsMysql($pdo)) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $stmt->execute([$table]);
        return (int) $stmt->fetchColumn() > 0;
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?");
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

function dbIndexExists(PDO $pdo, string $table, string $index): bool
{
    if (dbIsMysql($pdo)) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?');
        $stmt->execute([$table, $index]);
        return (int) $stmt->fetchColumn() > 0;
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='index' AND tbl_name=? AND name=?");
    $stmt->execute([$table, $index]);
    return (int) $stmt->fetchColumn() > 0;
}

function dbCreateIndex(PDO $pdo, string $name, string $table, array $columns, bool $unique = false): void
{
    if (dbIndexExists($pdo, $table, $name)) {
        return;
    }
    $sql = 'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX ' . dbIdent($name) . ' ON ' . dbIdent($table) . ' (' . implode(',', array_map('dbIdent', $columns)) . ')';
    $pdo->exec($sql);
}

/**
 * On a brand-new install only, create the first admin with a random password
 * and save it to data/initial-admin-password.txt (not web-accessible).
 * Sign in, change the password under Admin Users, then delete that file.
 */
function seedAdminUsers(PDO $pdo): void
{
    $count = (int) $pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();
    if ($count > 0) {
        return;
    }

    $password = rtrim(strtr(base64_encode(random_bytes(15)), '+/', '-_'), '=');
    $stmt = $pdo->prepare('INSERT INTO admin_users (username,display_name,password_hash,is_active) VALUES (?,?,?,1)');
    $stmt->execute(['admin', 'Administrator', password_hash($password, PASSWORD_DEFAULT)]);
    @file_put_contents(
        __DIR__ . '/../data/initial-admin-password.txt',
        "First admin account for this install
Username: admin
Password: {$password}

Change this password after signing in, then delete this file.
"
    );
}

function seedSchoolPortalAccounts(PDO $pdo): void
{
    // This runs during every web request. Once every school has an account,
    // avoid issuing one INSERT/IGNORE statement per school again.
    $schoolCount = (int)$pdo->query('SELECT COUNT(*) FROM schools')->fetchColumn();
    $accountCount = (int)$pdo->query('SELECT COUNT(*) FROM school_portal_accounts')->fetchColumn();
    if ($schoolCount > 0 && $accountCount >= $schoolCount) {
        return;
    }
    $stmt = $pdo->prepare(dbInsertIgnoreSql($pdo, 'school_portal_accounts', ['school_id', 'email', 'password_hash', 'must_change_password', 'is_active']));
    foreach ($pdo->query('SELECT id,school_id FROM schools ORDER BY id') as $school) {
        $schoolCode = (string) $school['school_id'];
        $stmt->execute([
            (int) $school['id'],
            schoolOfficialEmail($schoolCode),
            '',
            0,
            1,
        ]);
    }
}

function databaseConfig(): array
{
    $config = [];
    $configFile = __DIR__ . '/../config/database.php';
    if (is_file($configFile)) {
        $loaded = require $configFile;
        if (is_array($loaded)) {
            $config = $loaded;
        }
    }

    $driver = getenv('DCP_DB_CONNECTION') ?: ($config['driver'] ?? 'mysql');
    if ($driver !== 'mysql') {
        throw new RuntimeException('This portal requires MySQL. Configure config/database.php with the MySQL connection. SQLite is no longer supported for the portal.');
    }
    if ($driver === 'mysql') {
        return [
            'driver' => 'mysql',
            'host' => getenv('DCP_DB_HOST') ?: ($config['host'] ?? 'localhost'),
            'port' => getenv('DCP_DB_PORT') ?: ($config['port'] ?? '3306'),
            'database' => getenv('DCP_DB_DATABASE') ?: ($config['database'] ?? ''),
            'username' => getenv('DCP_DB_USERNAME') ?: ($config['username'] ?? ''),
            'password' => getenv('DCP_DB_PASSWORD') ?: ($config['password'] ?? ''),
        ];
    }

    throw new RuntimeException('A MySQL connection is required.');
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = databaseConfig();
    if ($config['driver'] === 'mysql') {
        if (trim((string) $config['database']) === '') {
            throw new RuntimeException('MySQL database name is missing. Set config/database.php before uploading online.');
        }
        $dsn = 'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $config['database'] . ';charset=utf8mb4';
        $pdo = new PDO($dsn, (string) $config['username'], (string) $config['password']);
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    if (dbIsMysql($pdo)) {
        $pdo->exec('SET NAMES utf8mb4');
        $mode = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $modes = array_filter(explode(',', $mode), static fn(string $item): bool => !in_array($item, ['ONLY_FULL_GROUP_BY', 'ANSI_QUOTES'], true));
        $pdo->exec('SET SESSION sql_mode=' . $pdo->quote(implode(',', $modes)));
    } else {
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
    }

    dbRunMaintenanceIfDue($pdo);
    return $pdo;
}

/** Seconds between routine data clean-ups. Schema changes always run immediately. */
const DB_MAINTENANCE_INTERVAL = 1800;

/**
 * Migrations, seeding and data reconciliation used to run on every request,
 * which added 1-2 seconds to each page. They now run only when this file
 * changes (new deployment) or when the clean-up interval has passed.
 */
function dbRunMaintenanceIfDue(PDO $pdo): void
{
    $version = (string) md5_file(__FILE__);
    $state = [];
    try {
        foreach ($pdo->query("SELECT name,value FROM app_meta WHERE name IN ('schema_version','maintained_at')") as $row) {
            $state[(string) $row['name']] = (string) $row['value'];
        }
    } catch (PDOException $error) {
        $state = [];
    }
    $schemaCurrent = ($state['schema_version'] ?? '') === $version;
    $maintenanceDue = time() - (int) ($state['maintained_at'] ?? 0) >= DB_MAINTENANCE_INTERVAL;
    if ($schemaCurrent && !$maintenanceDue) {
        return;
    }

    // Let one request do the work; others continue unless the schema is still missing.
    $locked = (int) $pdo->query("SELECT GET_LOCK('dcp_portal_maintenance', " . ($schemaCurrent ? 0 : 30) . ')')->fetchColumn() === 1;
    if (!$locked) {
        return;
    }
    try {
        runDatabaseMaintenance($pdo);
        $pdo->exec('CREATE TABLE IF NOT EXISTS `app_meta` (`name` VARCHAR(64) NOT NULL PRIMARY KEY, `value` TEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $save = $pdo->prepare(dbUpsertSql($pdo, 'app_meta', ['name', 'value'], ['name'], ['value']));
        $save->execute(['schema_version', $version]);
        $save->execute(['maintained_at', (string) time()]);
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('dcp_portal_maintenance')");
    }
}

function runDatabaseMaintenance(PDO $pdo): void
{
    migrate($pdo);
    ensureSchoolDataValidationTable($pdo);
    seedAdminUsers($pdo);
    ensureLoginAttemptsTable($pdo);
    seedSchools($pdo);
    seedSchoolPortalAccounts($pdo);
    reconcileKnownDcpAssetPackages($pdo);
    reconcilePackageAliasDuplicates($pdo);
    reconcileBatch42PackageNames($pdo);
}

function ensureSchoolDataValidationTable(PDO $pdo): void
{
    if (dbIsMysql($pdo)) {
        $pdo->exec('CREATE TABLE IF NOT EXISTS school_data_validations (
            school_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            status VARCHAR(40) NOT NULL DEFAULT "Validated",
            note TEXT NULL,
            validated_by_admin_id BIGINT UNSIGNED NULL,
            validated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_school_data_validation_school FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE,
            CONSTRAINT fk_school_data_validation_admin FOREIGN KEY (validated_by_admin_id) REFERENCES admin_users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        return;
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS school_data_validations (
        school_id INTEGER PRIMARY KEY,
        status TEXT NOT NULL DEFAULT "Validated",
        note TEXT,
        validated_by_admin_id INTEGER,
        validated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE,
        FOREIGN KEY (validated_by_admin_id) REFERENCES admin_users(id) ON DELETE SET NULL
    )');
}

function migrate(PDO $pdo): void
{
    if (dbIsMysql($pdo)) {
        migrateMysql($pdo);
        return;
    }
    migrateSqlite($pdo);
}

function migrateSqlite(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS admin_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            display_name TEXT,
            password_hash TEXT,
            is_active INTEGER NOT NULL DEFAULT 1,
            last_login_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS school_portal_accounts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            school_id INTEGER NOT NULL UNIQUE,
            email TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            must_change_password INTEGER NOT NULL DEFAULT 1,
            is_active INTEGER NOT NULL DEFAULT 1,
            last_login_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE
        )'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS school_profile_submissions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            school_id INTEGER NOT NULL,
            submitted_by_email TEXT NOT NULL,
            profile_json TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT "Pending Review",
            admin_note TEXT,
            reviewed_by_admin_id INTEGER,
            reviewed_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE,
            FOREIGN KEY (reviewed_by_admin_id) REFERENCES admin_users(id) ON DELETE SET NULL
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_school_profile_submissions_school ON school_profile_submissions(school_id,status,created_at)');

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS school_portal_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            account_id INTEGER NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            purpose TEXT NOT NULL DEFAULT "password_setup",
            expires_at TEXT NOT NULL,
            used_at TEXT,
            request_ip TEXT,
            user_agent TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (account_id) REFERENCES school_portal_accounts(id) ON DELETE CASCADE
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_school_portal_tokens_account ON school_portal_tokens(account_id,purpose,expires_at)');

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS school_portal_requests (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            school_id INTEGER NOT NULL,
            submitted_by_email TEXT NOT NULL,
            request_type TEXT NOT NULL,
            target_receipt_id INTEGER,
            target_asset_id INTEGER,
            payload_json TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT "Pending Review",
            admin_note TEXT,
            reviewed_by_admin_id INTEGER,
            reviewed_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE,
            FOREIGN KEY (target_receipt_id) REFERENCES receipts(id) ON DELETE SET NULL,
            FOREIGN KEY (target_asset_id) REFERENCES receipt_assets(id) ON DELETE SET NULL,
            FOREIGN KEY (reviewed_by_admin_id) REFERENCES admin_users(id) ON DELETE SET NULL
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_school_portal_requests_school ON school_portal_requests(school_id,status,request_type,created_at)');

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS schools (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            school_id TEXT NOT NULL UNIQUE,
            school_name TEXT NOT NULL,
            district TEXT NOT NULL,
            area TEXT NOT NULL DEFAULT "",
            attended INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'
    );
    $schoolColumns = $pdo->query('PRAGMA table_info(schools)')->fetchAll();
    $schoolColumnNames = array_column($schoolColumns, 'name');
    if (!in_array('area', $schoolColumnNames, true)) {
        $pdo->exec('ALTER TABLE schools ADD COLUMN area TEXT NOT NULL DEFAULT ""');
    }
    if (!in_array('teacher_count', $schoolColumnNames, true)) {
        $pdo->exec('ALTER TABLE schools ADD COLUMN teacher_count INTEGER');
    }
    if (!in_array('teacher_count_updated_at', $schoolColumnNames, true)) {
        $pdo->exec('ALTER TABLE schools ADD COLUMN teacher_count_updated_at TEXT');
    }
    if (!in_array('inventory_uploaded_at', $schoolColumnNames, true)) {
        $pdo->exec('ALTER TABLE schools ADD COLUMN inventory_uploaded_at TEXT');
    }
    if (!in_array('inventory_source_file', $schoolColumnNames, true)) {
        $pdo->exec('ALTER TABLE schools ADD COLUMN inventory_source_file TEXT');
    }
    if (!in_array('inventory_file_hash', $schoolColumnNames, true)) {
        $pdo->exec('ALTER TABLE schools ADD COLUMN inventory_file_hash TEXT');
    }
    if (!in_array('school_level', $schoolColumnNames, true)) {
        $pdo->exec('ALTER TABLE schools ADD COLUMN school_level TEXT NOT NULL DEFAULT "Elementary"');
    }
    if (!in_array('curricular_offering', $schoolColumnNames, true)) {
        $pdo->exec('ALTER TABLE schools ADD COLUMN curricular_offering TEXT NOT NULL DEFAULT "Elementary"');
    }
    if (!in_array('latitude', $schoolColumnNames, true)) {
        $pdo->exec('ALTER TABLE schools ADD COLUMN latitude REAL');
    }
    if (!in_array('longitude', $schoolColumnNames, true)) {
        $pdo->exec('ALTER TABLE schools ADD COLUMN longitude REAL');
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS receipts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            school_id INTEGER NOT NULL,
            program_year INTEGER NOT NULL CHECK(program_year >= 1900),
            date_received TEXT NOT NULL,
            package_type TEXT NOT NULL,
            quantity INTEGER NOT NULL DEFAULT 1 CHECK(quantity > 0),
            batch_no TEXT,
            delivery_reference TEXT,
            funding_source TEXT,
            status TEXT NOT NULL DEFAULT "Received",
            remarks TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE RESTRICT
        )'
    );

    $receiptDefinition = (string)$pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='receipts'")->fetchColumn();
    if (stripos($receiptDefinition, 'CHECK(program_year >= 2018)') !== false) {
        $pdo->exec('PRAGMA foreign_keys = OFF');
        try {
            $pdo->beginTransaction();
            $pdo->exec(
                'CREATE TABLE receipts_rebuilt (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    school_id INTEGER NOT NULL,
                    program_year INTEGER NOT NULL CHECK(program_year >= 1900),
                    date_received TEXT NOT NULL,
                    package_type TEXT NOT NULL,
                    quantity INTEGER NOT NULL DEFAULT 1 CHECK(quantity > 0),
                    batch_no TEXT,
                    delivery_reference TEXT,
                    funding_source TEXT,
                    status TEXT NOT NULL DEFAULT "Received",
                    remarks TEXT,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    functionality_status TEXT NOT NULL DEFAULT "Not Yet Inspected",
                    FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE RESTRICT
                )'
            );
            $hasFunctionality = in_array('functionality_status',array_column($pdo->query('PRAGMA table_info(receipts)')->fetchAll(),'name'),true);
            $functionalitySource = $hasFunctionality ? 'functionality_status' : '"Not Yet Inspected"';
            $pdo->exec('INSERT INTO receipts_rebuilt (id,school_id,program_year,date_received,package_type,quantity,batch_no,delivery_reference,funding_source,status,remarks,created_at,updated_at,functionality_status) SELECT id,school_id,program_year,date_received,package_type,quantity,batch_no,delivery_reference,funding_source,status,remarks,created_at,updated_at,'.$functionalitySource.' FROM receipts');
            $pdo->exec('DROP TABLE receipts');
            $pdo->exec('ALTER TABLE receipts_rebuilt RENAME TO receipts');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $pdo->exec('PRAGMA foreign_keys = ON');
            throw $error;
        }
        $pdo->exec('PRAGMA foreign_keys = ON');
    }

    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_receipts_school ON receipts(school_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_receipts_year ON receipts(program_year)');
    $receiptColumns = $pdo->query('PRAGMA table_info(receipts)')->fetchAll();
    $receiptColumnNames = array_column($receiptColumns, 'name');
    if (!in_array('functionality_status', $receiptColumnNames, true)) {
        $pdo->exec('ALTER TABLE receipts ADD COLUMN functionality_status TEXT NOT NULL DEFAULT "Not Yet Inspected"');
    }
    $pdo->exec(
        'CREATE UNIQUE INDEX IF NOT EXISTS ux_receipts_school_year_package
         ON receipts(school_id, program_year, package_type)'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_schools_district ON schools(district)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_schools_area ON schools(area)');
    normalizeSchoolDistricts($pdo);

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS receipt_documents (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            receipt_id INTEGER NOT NULL,
            original_name TEXT NOT NULL,
            stored_name TEXT NOT NULL UNIQUE,
            mime_type TEXT NOT NULL,
            file_size INTEGER NOT NULL,
            uploaded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (receipt_id) REFERENCES receipts(id) ON DELETE CASCADE
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_receipt_documents_receipt ON receipt_documents(receipt_id)');

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS school_details (
            school_id INTEGER PRIMARY KEY,
            province TEXT,
            municipality TEXT,
            barangay TEXT,
            street TEXT,
            complete_address TEXT,
            legislative_district TEXT,
            psgc TEXT,
            longitude REAL,
            latitude REAL,
            school_head TEXT,
            inventory_clerk TEXT,
            network_administrator TEXT,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE
        )'
    );
    normalizeSchoolCompleteAddresses($pdo);
    $pdo->exec('UPDATE schools SET latitude=(SELECT d.latitude FROM school_details d WHERE d.school_id=schools.id),longitude=(SELECT d.longitude FROM school_details d WHERE d.school_id=schools.id)
                WHERE latitude IS NULL AND longitude IS NULL AND EXISTS (SELECT 1 FROM school_details d WHERE d.school_id=schools.id AND d.latitude IS NOT NULL AND d.longitude IS NOT NULL AND NOT (d.latitude=0 AND d.longitude=0))');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS school_connectivity (
            school_id INTEGER PRIMARY KEY,
            isp TEXT,
            monthly_cost REAL,
            account_number TEXT,
            plan_description TEXT,
            min_speed_mbps REAL,
            max_speed_mbps REAL,
            subscription_type TEXT,
            connection_type TEXT,
            contract_start TEXT,
            contract_end TEXT,
            purpose TEXT,
            funding_source TEXT,
            access_points INTEGER,
            classrooms_covered INTEGER,
            download_speed_mbps REAL,
            upload_speed_mbps REAL,
            ping_ms REAL,
            signal_quality TEXT,
            service_rating TEXT,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE
        )'
    );
    $connectivityColumns=$pdo->query('PRAGMA table_info(school_connectivity)')->fetchAll();
    if(!in_array('source_file',array_column($connectivityColumns,'name'),true)){
        $pdo->exec('ALTER TABLE school_connectivity ADD COLUMN source_file TEXT');
    }
    if(!in_array('access_status',array_column($connectivityColumns,'name'),true)){
        $pdo->exec('ALTER TABLE school_connectivity ADD COLUMN access_status TEXT');
    }
    $pdo->exec('UPDATE school_connectivity SET source_file=(SELECT inventory_source_file FROM schools WHERE schools.id=school_connectivity.school_id) WHERE TRIM(COALESCE(source_file,""))=""');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS school_internet_connections (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            school_id INTEGER NOT NULL,
            provider_name TEXT NOT NULL,
            project_name TEXT NOT NULL DEFAULT "",
            access_status TEXT,
            monthly_cost REAL,
            account_number TEXT,
            plan_description TEXT,
            min_speed_mbps REAL,
            max_speed_mbps REAL,
            subscription_type TEXT,
            connection_type TEXT,
            contract_start TEXT,
            contract_end TEXT,
            purpose TEXT,
            funding_source TEXT,
            access_points INTEGER,
            classrooms_covered INTEGER,
            download_speed_mbps REAL,
            upload_speed_mbps REAL,
            ping_ms REAL,
            signal_quality TEXT,
            service_rating TEXT,
            source_file TEXT,
            bandwidth_mbps REAL,
            installed_date TEXT,
            connection_status TEXT NOT NULL DEFAULT "Active",
            remarks TEXT,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE,
            UNIQUE(school_id,provider_name,project_name)
        )'
    );
    foreach ([
        'bandwidth_mbps' => 'REAL',
        'installed_date' => 'TEXT',
        'connection_status' => 'TEXT NOT NULL DEFAULT "Active"',
        'remarks' => 'TEXT',
    ] as $column => $definition) {
        if (!dbColumnExists($pdo, 'school_internet_connections', $column)) {
            $pdo->exec('ALTER TABLE school_internet_connections ADD COLUMN ' . $column . ' ' . $definition);
        }
    }
    $pdo->exec('UPDATE school_internet_connections SET connection_status="Active" WHERE TRIM(COALESCE(connection_status,""))=""');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_school_internet_connections_school ON school_internet_connections(school_id)');
    $pdo->exec(
        'INSERT OR IGNORE INTO school_internet_connections
         (school_id,provider_name,project_name,access_status,monthly_cost,account_number,plan_description,min_speed_mbps,max_speed_mbps,subscription_type,connection_type,contract_start,contract_end,purpose,funding_source,access_points,classrooms_covered,download_speed_mbps,upload_speed_mbps,ping_ms,signal_quality,service_rating,source_file,updated_at)
         SELECT school_id,COALESCE(NULLIF(TRIM(isp),""),"Unspecified Provider"),"",access_status,monthly_cost,account_number,plan_description,min_speed_mbps,max_speed_mbps,subscription_type,connection_type,contract_start,contract_end,purpose,funding_source,access_points,classrooms_covered,download_speed_mbps,upload_speed_mbps,ping_ms,signal_quality,service_rating,source_file,updated_at
         FROM school_connectivity'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS inventory_upload_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            school_id INTEGER NOT NULL,
            source_file TEXT NOT NULL,
            file_hash TEXT NOT NULL,
            imported_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_inventory_upload_log_hash ON inventory_upload_log(file_hash,imported_at)');
    $pdo->exec(
        'INSERT INTO inventory_upload_log (school_id,source_file,file_hash,imported_at)
         SELECT id,COALESCE(inventory_source_file,"Imported workbook"),inventory_file_hash,COALESCE(inventory_uploaded_at,CURRENT_TIMESTAMP)
         FROM schools s WHERE TRIM(COALESCE(inventory_file_hash,""))<>""
           AND NOT EXISTS (SELECT 1 FROM inventory_upload_log l WHERE l.school_id=s.id AND l.file_hash=s.inventory_file_hash)'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS receipt_assets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            receipt_id INTEGER NOT NULL,
            school_id INTEGER NOT NULL,
            property_no TEXT,
            serial_no TEXT,
            item_type TEXT NOT NULL,
            brand TEXT,
            model TEXT,
            specifications TEXT,
            acquisition_cost REAL,
            received_date TEXT,
            warranty_end TEXT,
            current_location TEXT,
            accountable_officer TEXT,
            end_user TEXT,
            supplier TEXT,
            condition_status TEXT NOT NULL DEFAULT "Not Yet Inspected",
            disposition_status TEXT,
            remarks TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (receipt_id) REFERENCES receipts(id) ON DELETE CASCADE,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE
        )'
    );
    $assetColumns = $pdo->query('PRAGMA table_info(receipt_assets)')->fetchAll();
    $assetColumnNames = array_column($assetColumns, 'name');
    if (!in_array('inventory_source_row', $assetColumnNames, true)) {
        $pdo->exec('ALTER TABLE receipt_assets ADD COLUMN inventory_source_row INTEGER');
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_receipt_assets_receipt ON receipt_assets(receipt_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_receipt_assets_school ON receipt_assets(school_id)');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS ux_receipt_assets_property ON receipt_assets(school_id,property_no) WHERE property_no IS NOT NULL AND property_no<>""');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS ux_receipt_assets_serial ON receipt_assets(school_id,serial_no) WHERE serial_no IS NOT NULL AND serial_no<>""');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS asset_audits (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            school_id INTEGER NOT NULL,
            scanned_code TEXT,
            condition_status TEXT NOT NULL,
            current_location TEXT,
            accountable_officer TEXT,
            end_user TEXT,
            disposition_status TEXT,
            remarks TEXT,
            audited_by TEXT NOT NULL,
            audited_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (asset_id) REFERENCES receipt_assets(id) ON DELETE CASCADE,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_asset_audits_asset ON asset_audits(asset_id,audited_at DESC)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_asset_audits_school ON asset_audits(school_id,audited_at DESC)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS school_personnel (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            school_id INTEGER NOT NULL,
            employee_id TEXT,
            last_name TEXT,
            first_name TEXT,
            middle_name TEXT,
            suffix TEXT,
            full_name TEXT NOT NULL,
            position TEXT,
            is_oic INTEGER NOT NULL DEFAULT 0,
            oic_office TEXT,
            mobile_1 TEXT,
            mobile_2 TEXT,
            deped_email TEXT,
            personal_email TEXT,
            date_hired TEXT,
            fund_source TEXT,
            inactive INTEGER NOT NULL DEFAULT 0,
            separation_date TEXT,
            separation_cause TEXT,
            transferred_from TEXT,
            transferred_to TEXT,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_school_personnel_school ON school_personnel(school_id)');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS ux_school_personnel_employee ON school_personnel(school_id,employee_id) WHERE employee_id IS NOT NULL AND employee_id<>""');
    $pdo->exec('UPDATE school_personnel SET is_oic=1,updated_at=CURRENT_TIMESTAMP
                WHERE is_oic<>1 AND (LOWER(COALESCE(position,"")) LIKE "%head teacher%" OR LOWER(COALESCE(position,"")) LIKE "%principal%")');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS teacher_laptops (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            school_id INTEGER NOT NULL,
            source_asset_id INTEGER,
            assigned_personnel_id INTEGER,
            assigned_teacher_name TEXT,
            assigned_employee_id TEXT,
            assigned_position TEXT,
            brand TEXT NOT NULL,
            model TEXT NOT NULL,
            serial_number TEXT NOT NULL,
            property_number TEXT,
            source_batch TEXT,
            date_issued TEXT,
            condition_status TEXT NOT NULL DEFAULT "Working",
            assignment_status TEXT NOT NULL DEFAULT "Issued",
            remarks TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE,
            FOREIGN KEY (source_asset_id) REFERENCES receipt_assets(id) ON DELETE SET NULL,
            FOREIGN KEY (assigned_personnel_id) REFERENCES school_personnel(id) ON DELETE SET NULL,
            UNIQUE(school_id,serial_number)
        )'
    );
    foreach ([
        'source_asset_id' => 'INTEGER',
        'assigned_teacher_name' => 'TEXT',
        'assigned_employee_id' => 'TEXT',
        'assigned_position' => 'TEXT',
    ] as $column => $definition) {
        if (!dbColumnExists($pdo, 'teacher_laptops', $column)) {
            $pdo->exec('ALTER TABLE teacher_laptops ADD COLUMN ' . $column . ' ' . $definition);
        }
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_teacher_laptops_school ON teacher_laptops(school_id,assignment_status)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_teacher_laptops_personnel ON teacher_laptops(assigned_personnel_id)');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS ux_teacher_laptops_source_asset ON teacher_laptops(source_asset_id) WHERE source_asset_id IS NOT NULL');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS teacher_laptop_assignments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            laptop_id INTEGER NOT NULL,
            school_id INTEGER NOT NULL,
            personnel_id INTEGER,
            teacher_name TEXT NOT NULL,
            employee_id TEXT,
            position TEXT,
            assigned_at TEXT NOT NULL,
            ended_at TEXT,
            assignment_status TEXT NOT NULL DEFAULT "Issued",
            remarks TEXT,
            created_by TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (laptop_id) REFERENCES teacher_laptops(id) ON DELETE CASCADE,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE,
            FOREIGN KEY (personnel_id) REFERENCES school_personnel(id) ON DELETE SET NULL
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_teacher_laptop_assignments_laptop ON teacher_laptop_assignments(laptop_id,assigned_at DESC)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_teacher_laptop_assignments_school ON teacher_laptop_assignments(school_id,assigned_at DESC)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS teacher_laptop_campaigns (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        title TEXT NOT NULL,
        instructions TEXT,
        start_date TEXT NOT NULL,
        due_date TEXT,
        is_active INTEGER NOT NULL DEFAULT 1,
        created_by INTEGER,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (created_by) REFERENCES admin_users(id) ON DELETE SET NULL
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS teacher_laptop_campaign_schools (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        campaign_id INTEGER NOT NULL,
        school_id INTEGER NOT NULL,
        status TEXT NOT NULL DEFAULT "Not Started",
        first_opened_at TEXT,
        last_updated_at TEXT,
        submitted_at TEXT,
        submitted_by_email TEXT,
        notes TEXT,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (campaign_id) REFERENCES teacher_laptop_campaigns(id) ON DELETE CASCADE,
        FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE,
        UNIQUE(campaign_id,school_id)
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_teacher_laptop_campaigns_active ON teacher_laptop_campaigns(is_active,due_date)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_teacher_laptop_campaign_schools_status ON teacher_laptop_campaign_schools(campaign_id,status,updated_at)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS allocation_plans (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            batch_name TEXT NOT NULL,
            package_type TEXT NOT NULL,
            target_year INTEGER NOT NULL,
            batch_size INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT "Draft",
            filters_json TEXT,
            notes TEXT,
            created_by TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS allocation_plan_schools (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            plan_id INTEGER NOT NULL,
            school_id INTEGER NOT NULL,
            recommendation_rank INTEGER NOT NULL,
            priority_score REAL NOT NULL,
            rationale TEXT NOT NULL,
            allocation_status TEXT NOT NULL DEFAULT "Planned",
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (plan_id) REFERENCES allocation_plans(id) ON DELETE CASCADE,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE,
            UNIQUE(plan_id,school_id)
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_allocation_plans_package_year ON allocation_plans(package_type,target_year,status)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_allocation_plan_schools_plan ON allocation_plan_schools(plan_id,recommendation_rank)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_allocation_plan_schools_school ON allocation_plan_schools(school_id)');
}

function migrateMysql(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS `admin_users` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `username` VARCHAR(80) NOT NULL,
        `display_name` VARCHAR(255) NULL,
        `password_hash` VARCHAR(255) NULL,
        `is_active` INT NOT NULL DEFAULT 1,
        `last_login_at` DATETIME NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `ux_admin_users_username` (`username`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `allocation_plans` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `batch_name` VARCHAR(255) NOT NULL,
        `package_type` VARCHAR(255) NOT NULL,
        `target_year` INT NOT NULL,
        `batch_size` INT NOT NULL,
        `status` VARCHAR(255) NOT NULL DEFAULT "Draft",
        `filters_json` TEXT NULL,
        `notes` TEXT NULL,
        `created_by` VARCHAR(255) NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `schools` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `school_id` VARCHAR(255) NOT NULL,
        `school_name` VARCHAR(255) NOT NULL,
        `district` VARCHAR(255) NOT NULL,
        `area` VARCHAR(255) NOT NULL DEFAULT "",
        `attended` INT NOT NULL DEFAULT 0,
        `teacher_count` INT NULL,
        `teacher_count_updated_at` VARCHAR(255) NULL,
        `inventory_uploaded_at` VARCHAR(255) NULL,
        `inventory_source_file` VARCHAR(255) NULL,
        `inventory_file_hash` VARCHAR(255) NULL,
        `school_level` VARCHAR(255) NOT NULL DEFAULT "Elementary",
        `curricular_offering` VARCHAR(255) NOT NULL DEFAULT "Elementary",
        `latitude` DOUBLE NULL,
        `longitude` DOUBLE NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `ux_schools_school_id` (`school_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `school_portal_accounts` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `school_id` INT NOT NULL,
        `email` VARCHAR(255) NOT NULL,
        `password_hash` VARCHAR(255) NOT NULL,
        `must_change_password` INT NOT NULL DEFAULT 1,
        `is_active` INT NOT NULL DEFAULT 1,
        `last_login_at` DATETIME NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `ux_school_portal_accounts_school` (`school_id`),
        UNIQUE KEY `ux_school_portal_accounts_email` (`email`),
        CONSTRAINT `fk_school_portal_accounts_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `school_profile_submissions` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `school_id` INT NOT NULL,
        `submitted_by_email` VARCHAR(255) NOT NULL,
        `profile_json` TEXT NOT NULL,
        `status` VARCHAR(255) NOT NULL DEFAULT "Pending Review",
        `admin_note` TEXT NULL,
        `reviewed_by_admin_id` INT NULL,
        `reviewed_at` DATETIME NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_school_profile_submissions_school` (`school_id`,`status`,`created_at`),
        KEY `idx_school_profile_submissions_admin` (`reviewed_by_admin_id`),
        CONSTRAINT `fk_school_profile_submissions_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_school_profile_submissions_admin` FOREIGN KEY (`reviewed_by_admin_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `school_portal_tokens` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `account_id` INT NOT NULL,
        `token_hash` VARCHAR(255) NOT NULL,
        `purpose` VARCHAR(255) NOT NULL DEFAULT "password_setup",
        `expires_at` DATETIME NOT NULL,
        `used_at` DATETIME NULL,
        `request_ip` VARCHAR(255) NULL,
        `user_agent` TEXT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `ux_school_portal_tokens_hash` (`token_hash`),
        KEY `idx_school_portal_tokens_account` (`account_id`,`purpose`,`expires_at`),
        CONSTRAINT `fk_school_portal_tokens_account` FOREIGN KEY (`account_id`) REFERENCES `school_portal_accounts` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `receipts` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `school_id` INT NOT NULL,
        `program_year` INT NOT NULL,
        `date_received` VARCHAR(255) NOT NULL,
        `package_type` VARCHAR(255) NOT NULL,
        `quantity` INT NOT NULL DEFAULT 1,
        `batch_no` VARCHAR(255) NULL,
        `delivery_reference` VARCHAR(255) NULL,
        `funding_source` VARCHAR(255) NULL,
        `status` VARCHAR(255) NOT NULL DEFAULT "Received",
        `functionality_status` VARCHAR(255) NOT NULL DEFAULT "Not Yet Inspected",
        `remarks` TEXT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `ux_receipts_school_year_package` (`school_id`,`program_year`,`package_type`),
        KEY `idx_receipts_school` (`school_id`),
        KEY `idx_receipts_year` (`program_year`),
        CONSTRAINT `fk_receipts_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `receipt_documents` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `receipt_id` INT NOT NULL,
        `original_name` VARCHAR(255) NOT NULL,
        `stored_name` VARCHAR(255) NOT NULL,
        `mime_type` VARCHAR(255) NOT NULL,
        `file_size` INT NOT NULL,
        `uploaded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `ux_receipt_documents_stored` (`stored_name`),
        KEY `idx_receipt_documents_receipt` (`receipt_id`),
        CONSTRAINT `fk_receipt_documents_receipt` FOREIGN KEY (`receipt_id`) REFERENCES `receipts` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `school_details` (
        `school_id` INT NOT NULL,
        `province` VARCHAR(255) NULL,
        `municipality` VARCHAR(255) NULL,
        `barangay` VARCHAR(255) NULL,
        `street` VARCHAR(255) NULL,
        `complete_address` TEXT NULL,
        `legislative_district` VARCHAR(255) NULL,
        `psgc` VARCHAR(255) NULL,
        `longitude` DOUBLE NULL,
        `latitude` DOUBLE NULL,
        `school_head` VARCHAR(255) NULL,
        `inventory_clerk` VARCHAR(255) NULL,
        `network_administrator` VARCHAR(255) NULL,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`school_id`),
        CONSTRAINT `fk_school_details_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `school_connectivity` (
        `school_id` INT NOT NULL,
        `isp` VARCHAR(255) NULL,
        `monthly_cost` DOUBLE NULL,
        `account_number` VARCHAR(255) NULL,
        `plan_description` TEXT NULL,
        `min_speed_mbps` DOUBLE NULL,
        `max_speed_mbps` DOUBLE NULL,
        `subscription_type` VARCHAR(255) NULL,
        `connection_type` VARCHAR(255) NULL,
        `contract_start` VARCHAR(255) NULL,
        `contract_end` VARCHAR(255) NULL,
        `purpose` VARCHAR(255) NULL,
        `funding_source` VARCHAR(255) NULL,
        `access_points` INT NULL,
        `classrooms_covered` INT NULL,
        `download_speed_mbps` DOUBLE NULL,
        `upload_speed_mbps` DOUBLE NULL,
        `ping_ms` DOUBLE NULL,
        `signal_quality` VARCHAR(255) NULL,
        `service_rating` VARCHAR(255) NULL,
        `source_file` VARCHAR(255) NULL,
        `access_status` VARCHAR(255) NULL,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`school_id`),
        CONSTRAINT `fk_school_connectivity_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `school_internet_connections` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `school_id` INT NOT NULL,
        `provider_name` VARCHAR(255) NOT NULL,
        `project_name` VARCHAR(255) NOT NULL DEFAULT "",
        `access_status` VARCHAR(255) NULL,
        `monthly_cost` DOUBLE NULL,
        `account_number` VARCHAR(255) NULL,
        `plan_description` TEXT NULL,
        `min_speed_mbps` DOUBLE NULL,
        `max_speed_mbps` DOUBLE NULL,
        `subscription_type` VARCHAR(255) NULL,
        `connection_type` VARCHAR(255) NULL,
        `contract_start` VARCHAR(255) NULL,
        `contract_end` VARCHAR(255) NULL,
        `purpose` VARCHAR(255) NULL,
        `funding_source` VARCHAR(255) NULL,
        `access_points` INT NULL,
        `classrooms_covered` INT NULL,
        `download_speed_mbps` DOUBLE NULL,
        `upload_speed_mbps` DOUBLE NULL,
        `ping_ms` DOUBLE NULL,
        `signal_quality` VARCHAR(255) NULL,
        `service_rating` VARCHAR(255) NULL,
        `source_file` VARCHAR(255) NULL,
        `bandwidth_mbps` DOUBLE NULL,
        `installed_date` VARCHAR(255) NULL,
        `connection_status` VARCHAR(50) NOT NULL DEFAULT "Active",
        `remarks` TEXT NULL,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `ux_school_internet_connections_provider` (`school_id`,`provider_name`,`project_name`),
        KEY `idx_school_internet_connections_school` (`school_id`),
        CONSTRAINT `fk_school_internet_connections_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    foreach ([
        'bandwidth_mbps' => 'DOUBLE NULL',
        'installed_date' => 'VARCHAR(255) NULL',
        'connection_status' => 'VARCHAR(50) NOT NULL DEFAULT "Active"',
        'remarks' => 'TEXT NULL',
    ] as $column => $definition) {
        if (!dbColumnExists($pdo, 'school_internet_connections', $column)) {
            $pdo->exec('ALTER TABLE `school_internet_connections` ADD COLUMN `' . $column . '` ' . $definition);
        }
    }
    $pdo->exec('UPDATE `school_internet_connections` SET `connection_status`="Active" WHERE TRIM(COALESCE(`connection_status`,""))=""');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `inventory_upload_log` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `school_id` INT NOT NULL,
        `source_file` VARCHAR(255) NOT NULL,
        `file_hash` VARCHAR(255) NOT NULL,
        `imported_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_inventory_upload_log_hash` (`file_hash`,`imported_at`),
        CONSTRAINT `fk_inventory_upload_log_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `receipt_assets` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `receipt_id` INT NOT NULL,
        `school_id` INT NOT NULL,
        `inventory_source_row` INT NULL,
        `property_no` VARCHAR(255) NULL,
        `serial_no` VARCHAR(255) NULL,
        `item_type` VARCHAR(255) NOT NULL,
        `brand` VARCHAR(255) NULL,
        `model` VARCHAR(255) NULL,
        `specifications` TEXT NULL,
        `acquisition_cost` DOUBLE NULL,
        `received_date` VARCHAR(255) NULL,
        `warranty_end` VARCHAR(255) NULL,
        `current_location` VARCHAR(255) NULL,
        `accountable_officer` VARCHAR(255) NULL,
        `end_user` VARCHAR(255) NULL,
        `supplier` VARCHAR(255) NULL,
        `condition_status` VARCHAR(255) NOT NULL DEFAULT "Not Yet Inspected",
        `disposition_status` VARCHAR(255) NULL,
        `remarks` TEXT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_receipt_assets_receipt` (`receipt_id`),
        KEY `idx_receipt_assets_school` (`school_id`),
        KEY `idx_receipt_assets_property` (`school_id`,`property_no`),
        KEY `idx_receipt_assets_serial` (`school_id`,`serial_no`),
        CONSTRAINT `fk_receipt_assets_receipt` FOREIGN KEY (`receipt_id`) REFERENCES `receipts` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_receipt_assets_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `school_portal_requests` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `school_id` INT NOT NULL,
        `submitted_by_email` VARCHAR(255) NOT NULL,
        `request_type` VARCHAR(255) NOT NULL,
        `target_receipt_id` INT NULL,
        `target_asset_id` INT NULL,
        `payload_json` TEXT NOT NULL,
        `status` VARCHAR(255) NOT NULL DEFAULT "Pending Review",
        `admin_note` TEXT NULL,
        `reviewed_by_admin_id` INT NULL,
        `reviewed_at` DATETIME NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_school_portal_requests_school` (`school_id`,`status`,`request_type`,`created_at`),
        KEY `idx_school_portal_requests_receipt` (`target_receipt_id`),
        KEY `idx_school_portal_requests_asset` (`target_asset_id`),
        KEY `idx_school_portal_requests_admin` (`reviewed_by_admin_id`),
        CONSTRAINT `fk_school_portal_requests_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_school_portal_requests_receipt` FOREIGN KEY (`target_receipt_id`) REFERENCES `receipts` (`id`) ON DELETE SET NULL,
        CONSTRAINT `fk_school_portal_requests_asset` FOREIGN KEY (`target_asset_id`) REFERENCES `receipt_assets` (`id`) ON DELETE SET NULL,
        CONSTRAINT `fk_school_portal_requests_admin` FOREIGN KEY (`reviewed_by_admin_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `asset_audits` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `asset_id` INT NOT NULL,
        `school_id` INT NOT NULL,
        `scanned_code` VARCHAR(255) NULL,
        `condition_status` VARCHAR(255) NOT NULL,
        `current_location` VARCHAR(255) NULL,
        `accountable_officer` VARCHAR(255) NULL,
        `end_user` VARCHAR(255) NULL,
        `disposition_status` VARCHAR(255) NULL,
        `remarks` TEXT NULL,
        `audited_by` VARCHAR(255) NOT NULL,
        `audited_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_asset_audits_asset` (`asset_id`,`audited_at`),
        KEY `idx_asset_audits_school` (`school_id`,`audited_at`),
        CONSTRAINT `fk_asset_audits_asset` FOREIGN KEY (`asset_id`) REFERENCES `receipt_assets` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_asset_audits_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `school_personnel` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `school_id` INT NOT NULL,
        `employee_id` VARCHAR(255) NULL,
        `last_name` VARCHAR(255) NULL,
        `first_name` VARCHAR(255) NULL,
        `middle_name` VARCHAR(255) NULL,
        `suffix` VARCHAR(255) NULL,
        `full_name` VARCHAR(255) NOT NULL,
        `position` VARCHAR(255) NULL,
        `is_oic` INT NOT NULL DEFAULT 0,
        `oic_office` VARCHAR(255) NULL,
        `mobile_1` VARCHAR(255) NULL,
        `mobile_2` VARCHAR(255) NULL,
        `deped_email` VARCHAR(255) NULL,
        `personal_email` VARCHAR(255) NULL,
        `date_hired` VARCHAR(255) NULL,
        `fund_source` VARCHAR(255) NULL,
        `inactive` INT NOT NULL DEFAULT 0,
        `separation_date` VARCHAR(255) NULL,
        `separation_cause` VARCHAR(255) NULL,
        `transferred_from` VARCHAR(255) NULL,
        `transferred_to` VARCHAR(255) NULL,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_school_personnel_school` (`school_id`),
        KEY `idx_school_personnel_employee` (`school_id`,`employee_id`),
        CONSTRAINT `fk_school_personnel_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `teacher_laptops` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `school_id` INT NOT NULL,
        `source_asset_id` INT NULL,
        `assigned_personnel_id` INT NULL,
        `assigned_teacher_name` VARCHAR(255) NULL,
        `assigned_employee_id` VARCHAR(255) NULL,
        `assigned_position` VARCHAR(255) NULL,
        `brand` VARCHAR(255) NOT NULL,
        `model` VARCHAR(255) NOT NULL,
        `serial_number` VARCHAR(255) NOT NULL,
        `property_number` VARCHAR(255) NULL,
        `source_batch` VARCHAR(255) NULL,
        `date_issued` VARCHAR(255) NULL,
        `condition_status` VARCHAR(50) NOT NULL DEFAULT "Working",
        `assignment_status` VARCHAR(50) NOT NULL DEFAULT "Issued",
        `remarks` TEXT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `ux_teacher_laptops_school_serial` (`school_id`,`serial_number`),
        UNIQUE KEY `ux_teacher_laptops_source_asset` (`source_asset_id`),
        KEY `idx_teacher_laptops_school` (`school_id`,`assignment_status`),
        KEY `idx_teacher_laptops_personnel` (`assigned_personnel_id`),
        CONSTRAINT `fk_teacher_laptops_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_teacher_laptops_source_asset` FOREIGN KEY (`source_asset_id`) REFERENCES `receipt_assets` (`id`) ON DELETE SET NULL,
        CONSTRAINT `fk_teacher_laptops_personnel` FOREIGN KEY (`assigned_personnel_id`) REFERENCES `school_personnel` (`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    foreach ([
        'source_asset_id' => 'INT NULL',
        'assigned_teacher_name' => 'VARCHAR(255) NULL',
        'assigned_employee_id' => 'VARCHAR(255) NULL',
        'assigned_position' => 'VARCHAR(255) NULL',
    ] as $column => $definition) {
        if (!dbColumnExists($pdo, 'teacher_laptops', $column)) {
            $pdo->exec('ALTER TABLE `teacher_laptops` ADD COLUMN `' . $column . '` ' . $definition);
        }
    }
    dbCreateIndex($pdo, 'ux_teacher_laptops_source_asset', 'teacher_laptops', ['source_asset_id'], true);
    $pdo->exec('CREATE TABLE IF NOT EXISTS `teacher_laptop_assignments` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `laptop_id` INT NOT NULL,
        `school_id` INT NOT NULL,
        `personnel_id` INT NULL,
        `teacher_name` VARCHAR(255) NOT NULL,
        `employee_id` VARCHAR(255) NULL,
        `position` VARCHAR(255) NULL,
        `assigned_at` VARCHAR(255) NOT NULL,
        `ended_at` VARCHAR(255) NULL,
        `assignment_status` VARCHAR(50) NOT NULL DEFAULT "Issued",
        `remarks` TEXT NULL,
        `created_by` VARCHAR(255) NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_teacher_laptop_assignments_laptop` (`laptop_id`,`assigned_at`),
        KEY `idx_teacher_laptop_assignments_school` (`school_id`,`assigned_at`),
        CONSTRAINT `fk_teacher_laptop_assignments_laptop` FOREIGN KEY (`laptop_id`) REFERENCES `teacher_laptops` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_teacher_laptop_assignments_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_teacher_laptop_assignments_personnel` FOREIGN KEY (`personnel_id`) REFERENCES `school_personnel` (`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec('CREATE TABLE IF NOT EXISTS `teacher_laptop_campaigns` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `title` VARCHAR(255) NOT NULL,
        `instructions` TEXT NULL,
        `start_date` VARCHAR(50) NOT NULL,
        `due_date` VARCHAR(50) NULL,
        `is_active` TINYINT NOT NULL DEFAULT 1,
        `created_by` INT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_teacher_laptop_campaigns_active` (`is_active`,`due_date`),
        CONSTRAINT `fk_teacher_laptop_campaigns_admin` FOREIGN KEY (`created_by`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec('CREATE TABLE IF NOT EXISTS `teacher_laptop_campaign_schools` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `campaign_id` INT NOT NULL,
        `school_id` INT NOT NULL,
        `status` VARCHAR(50) NOT NULL DEFAULT "Not Started",
        `first_opened_at` DATETIME NULL,
        `last_updated_at` DATETIME NULL,
        `submitted_at` DATETIME NULL,
        `submitted_by_email` VARCHAR(255) NULL,
        `notes` TEXT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `ux_teacher_laptop_campaign_school` (`campaign_id`,`school_id`),
        KEY `idx_teacher_laptop_campaign_schools_status` (`campaign_id`,`status`,`updated_at`),
        CONSTRAINT `fk_teacher_laptop_campaign_schools_campaign` FOREIGN KEY (`campaign_id`) REFERENCES `teacher_laptop_campaigns` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_teacher_laptop_campaign_schools_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS `allocation_plan_schools` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `plan_id` INT NOT NULL,
        `school_id` INT NOT NULL,
        `recommendation_rank` INT NOT NULL,
        `priority_score` DOUBLE NOT NULL,
        `rationale` TEXT NOT NULL,
        `allocation_status` VARCHAR(255) NOT NULL DEFAULT "Planned",
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `ux_allocation_plan_schools_plan_school` (`plan_id`,`school_id`),
        KEY `idx_allocation_plan_schools_plan` (`plan_id`,`recommendation_rank`),
        KEY `idx_allocation_plan_schools_school` (`school_id`),
        CONSTRAINT `fk_allocation_plan_schools_plan` FOREIGN KEY (`plan_id`) REFERENCES `allocation_plans` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_allocation_plan_schools_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    normalizeSchoolDistricts($pdo);
    normalizeSchoolCompleteAddresses($pdo);
    $pdo->exec('UPDATE `schools` s JOIN `school_details` d ON d.school_id=s.id
                SET s.latitude=d.latitude,s.longitude=d.longitude
                WHERE s.latitude IS NULL AND s.longitude IS NULL AND d.latitude IS NOT NULL AND d.longitude IS NOT NULL AND NOT (d.latitude=0 AND d.longitude=0)');
    $pdo->exec('INSERT IGNORE INTO `school_internet_connections`
         (`school_id`,`provider_name`,`project_name`,`access_status`,`monthly_cost`,`account_number`,`plan_description`,`min_speed_mbps`,`max_speed_mbps`,`subscription_type`,`connection_type`,`contract_start`,`contract_end`,`purpose`,`funding_source`,`access_points`,`classrooms_covered`,`download_speed_mbps`,`upload_speed_mbps`,`ping_ms`,`signal_quality`,`service_rating`,`source_file`,`updated_at`)
         SELECT school_id,COALESCE(NULLIF(TRIM(isp),""),"Unspecified Provider"),"",access_status,monthly_cost,account_number,plan_description,min_speed_mbps,max_speed_mbps,subscription_type,connection_type,contract_start,contract_end,purpose,funding_source,access_points,classrooms_covered,download_speed_mbps,upload_speed_mbps,ping_ms,signal_quality,service_rating,source_file,updated_at
         FROM `school_connectivity`');
    $pdo->exec('INSERT INTO `inventory_upload_log` (`school_id`,`source_file`,`file_hash`,`imported_at`)
         SELECT s.id,COALESCE(s.inventory_source_file,"Imported workbook"),s.inventory_file_hash,COALESCE(s.inventory_uploaded_at,CURRENT_TIMESTAMP)
         FROM `schools` s WHERE TRIM(COALESCE(s.inventory_file_hash,""))<>""
           AND NOT EXISTS (SELECT 1 FROM `inventory_upload_log` l WHERE l.school_id=s.id AND l.file_hash=s.inventory_file_hash)');
    $pdo->exec('UPDATE `school_personnel` SET is_oic=1,updated_at=CURRENT_TIMESTAMP
                WHERE is_oic<>1 AND (LOWER(COALESCE(position,"")) LIKE "%head teacher%" OR LOWER(COALESCE(position,"")) LIKE "%principal%")');
}

function seedSchools(PDO $pdo): void
{
    $count = (int) $pdo->query('SELECT COUNT(*) FROM schools')->fetchColumn();
    if ($count > 0) {
        return;
    }

    $seedFile = __DIR__ . '/../data/schools.json';
    if (!is_file($seedFile)) {
        throw new RuntimeException('School seed file is missing.');
    }

    $schools = json_decode((string) file_get_contents($seedFile), true, 512, JSON_THROW_ON_ERROR);
    $insert = $pdo->prepare(dbInsertIgnoreSql($pdo, 'schools', ['school_id', 'school_name', 'district', 'attended']));

    $pdo->beginTransaction();
    foreach ($schools as $school) {
        $insert->execute([$school['school_id'], $school['school_name'], canonicalDistrictName($school['district']), $school['attended'] ? 1 : 0]);
    }
    $pdo->commit();
}
