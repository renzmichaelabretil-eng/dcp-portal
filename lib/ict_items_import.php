<?php
declare(strict_types=1);

/**
 * Import of the "ICT items report" CSV into one school's assets.
 *
 * Columns: No., Property No., Serial No., Item, Model / Detail, Category, Status,
 * Accountable Person / Location, Date Acquired, Acquisition Cost.
 * The report names no school and no package, so the admin previews it inside the school's
 * profile and picks a package for each kind of item before anything is saved.
 */
const ICT_ITEMS_MAX_ROWS = 5000;
const ICT_ITEMS_DEFAULT_PACKAGE = 'Non-DCP Equipment Inventory';

function ictItemsText(mixed $value): string
{
    return trim((string)preg_replace('/[\s\x{00A0}]+/u', ' ', (string)$value));
}

/** Accepts 2024-07-06, or 7/6/2024 as Excel rewrites it. Returns null when it is not a real date. */
function ictItemsDate(string $value): ?string
{
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?: .*)?$/', $value, $m)) { [$year, $month, $day] = [(int)$m[1], (int)$m[2], (int)$m[3]]; }
    elseif (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $m)) { [$year, $month, $day] = [(int)$m[3], (int)$m[1], (int)$m[2]]; }
    else { return null; }
    return $year >= 1990 && $year <= (int)date('Y') + 1 && checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
}

/** "Lenovo Laptop" in category "Laptop" becomes item type Laptop, brand Lenovo. */
function ictItemsKind(string $item, string $category, string $model): array
{
    $types = ['laptop' => 'Laptop', 'printer' => 'Printer', 'router' => 'Modem / Router', 'tv' => 'Smart TV', 'monitor' => 'Monitor', 'projector' => 'Projector', 'tablet' => 'Tablet', 'desktop' => 'Desktop', 'keyboard' => 'Keyboard', 'mouse' => 'Mouse', 'ups' => 'UPS'];
    if (preg_match('/^mac\s?book\b/i', $item)) { return ['Laptop', 'Apple', trim('MacBook ' . trim((string)preg_replace('/^mac\s?book\b/i', '', $model)))]; }
    $words = explode(' ', $item);
    $type = $types[strtolower((string)end($words))] ?? null;
    if ($type !== null) {
        array_pop($words);
        $brand = implode(' ', $words);
        // "MSI" with model "MSI Modern 14H" would read as "MSI MSI Modern 14H".
        if ($brand !== '' && stripos($model, $brand . ' ') === 0) { $model = substr($model, strlen($brand) + 1); }
        return [$type, $brand, $model];
    }
    $categoryType = $types[strtolower($category)] ?? ($category !== '' ? $category : 'ICT Equipment');
    return [$categoryType, $item, $model];
}

/** Reads the report. Returns ['items' => rows ready to save, 'problems' => rows left out, with the reason]. */
function readIctItemsReport(string $path): array
{
    $text = (string)file_get_contents($path);
    if (str_starts_with($text, "\xEF\xBB\xBF")) { $text = substr($text, 3); }
    if (!mb_check_encoding($text, 'UTF-8')) { $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252'); }
    $handle = fopen('php://temp', 'r+b');
    fwrite($handle, $text);
    rewind($handle);
    $headers = fgetcsv($handle, null, ',', '"', '') ?: [];
    $map = [];
    foreach ($headers as $index => $header) { $map[trim((string)preg_replace('/[^a-z0-9]+/', '_', strtolower((string)$header)), '_')] = $index; }
    $names = ['property' => 'property_no', 'serial' => 'serial_no', 'item' => 'item', 'model' => 'model_detail', 'category' => 'category', 'status' => 'status', 'person' => 'accountable_person_location', 'date' => 'date_acquired', 'cost' => 'acquisition_cost'];
    $missing = array_diff($names, array_keys($map));
    if ($missing) {
        fclose($handle);
        throw new RuntimeException('This is not an ICT items report. Missing columns: ' . implode(', ', array_map(static fn(string $name): string => ucwords(str_replace('_', ' ', $name)), $missing)) . '.');
    }
    $conditions = ['serviceable' => 'Serviceable', 'functional' => 'Functional', 'for repair' => 'For Repair', 'under repair' => 'For Repair', 'defective' => 'Unserviceable', 'unserviceable' => 'Unserviceable'];
    $items = $problems = $seen = [];
    $line = 1;
    while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
        $line++;
        $cell = static fn(string $name): string => ictItemsText($row[$map[$names[$name]]] ?? '');
        if (!array_filter($row, static fn(mixed $value): bool => ictItemsText($value) !== '')) { continue; }
        if (count($items) >= ICT_ITEMS_MAX_ROWS) { fclose($handle); throw new RuntimeException('The file has more than ' . number_format(ICT_ITEMS_MAX_ROWS) . ' items. Split it into smaller files.'); }
        $property = inventoryMatchableProperty($cell('property'));
        $serial = inventoryMatchableSerial($cell('serial'));
        $costText = str_replace([',', '₱', ' '], '', $cell('cost'));
        $date = $cell('date') === '' ? '' : ictItemsDate($cell('date'));
        $problem = match (true) {
            $cell('item') === '' => 'has no item name',
            $property === '' && $serial === '' => 'has no property or serial number',
            (bool)preg_match('/^\d(\.\d+)?E\+\d+$/i', $serial) => "has a serial number that Excel changed to $serial",
            $serial !== '' && isset($seen['s' . strtolower($serial)]) => "repeats serial $serial",
            $property !== '' && isset($seen['p' . strtolower($property)]) => "repeats property number $property",
            $date === null => 'has a date that cannot be read: ' . $cell('date'),
            $costText !== '' && (!is_numeric($costText) || (float)$costText < 0) => 'has a cost that cannot be read: ' . $cell('cost'),
            default => null,
        };
        if ($problem !== null) { $problems[] = "Row $line $problem"; continue; }
        if ($serial !== '') { $seen['s' . strtolower($serial)] = true; }
        if ($property !== '') { $seen['p' . strtolower($property)] = true; }
        [$type, $brand, $model] = ictItemsKind($cell('item'), $cell('category'), $cell('model'));
        // The report joins the two as "Person / Location".
        [$person, $location] = array_pad(array_map('trim', explode(' / ', $cell('person'), 2)), 2, '');
        $items[] = [
            'row' => $line, 'property_no' => $property, 'serial_no' => $serial, 'item_type' => $type, 'brand' => $brand, 'model' => $model,
            'acquisition_cost' => $costText === '' ? null : (float)$costText, 'received_date' => $date, 'current_location' => $location,
            'accountable_officer' => $person, 'end_user' => strcasecmp($cell('status'), 'In Use') === 0 ? $person : '',
            'disposition_status' => $cell('status'), 'condition_status' => $conditions[strtolower($cell('status'))] ?? '',
            'year' => $date === '' ? 1970 : (int)substr($date, 0, 4),
        ];
    }
    fclose($handle);
    if (!$items && !$problems) { throw new RuntimeException('The file has no items.'); }
    return ['items' => $items, 'problems' => $problems];
}

/** Items of the same kind, model and year, which normally came in one delivery. */
function ictItemsGroupKey(array $item): string
{
    return md5(strtolower(implode('|', [$item['item_type'], $item['brand'], $item['model'], $item['year']])));
}

/**
 * Compares the items with saved records. Each item gains 'asset_id' (0 when new) and 'conflict'
 * (null, or why it cannot be saved). Serial numbers are unique across all schools.
 */
function matchIctItems(PDO $pdo, int $schoolId, array $items): array
{
    $bySerial = $byProperty = [];
    foreach (array_chunk(array_values(array_filter(array_column($items, 'serial_no'), 'strlen')), 500) as $serials) {
        $stmt = $pdo->prepare('SELECT a.id,a.school_id,a.serial_no,s.school_name FROM receipt_assets a JOIN schools s ON s.id=a.school_id WHERE LOWER(TRIM(a.serial_no)) IN (' . implode(',', array_fill(0, count($serials), '?')) . ') ORDER BY a.id');
        $stmt->execute(array_map('strtolower', $serials));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) { $bySerial[strtolower(trim((string)$row['serial_no']))] ??= $row; }
    }
    $stmt = $pdo->prepare('SELECT id,property_no,serial_no FROM receipt_assets WHERE school_id=? AND TRIM(COALESCE(property_no,""))<>"" ORDER BY id');
    $stmt->execute([$schoolId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) { $byProperty[strtolower(trim((string)$row['property_no']))] ??= $row; }
    $claimed = [];
    foreach ($items as &$item) {
        $serialOwner = $item['serial_no'] === '' ? null : ($bySerial[strtolower($item['serial_no'])] ?? null);
        $propertyOwner = $item['property_no'] === '' ? null : ($byProperty[strtolower($item['property_no'])] ?? null);
        $item['asset_id'] = (int)($serialOwner['id'] ?? $propertyOwner['id'] ?? 0);
        $item['conflict'] = match (true) {
            $serialOwner !== null && (int)$serialOwner['school_id'] !== $schoolId => "serial {$item['serial_no']} is already recorded in {$serialOwner['school_name']}",
            $serialOwner !== null && $propertyOwner !== null && (int)$serialOwner['id'] !== (int)$propertyOwner['id'] => "serial {$item['serial_no']} and property number {$item['property_no']} belong to two different saved items",
            $serialOwner === null && $propertyOwner !== null && $item['serial_no'] !== '' && inventoryMatchableSerial((string)$propertyOwner['serial_no']) !== '' => "property number {$item['property_no']} is already saved with serial {$propertyOwner['serial_no']}",
            $item['asset_id'] > 0 && isset($claimed[$item['asset_id']]) => 'matches the same saved item as another row',
            default => null,
        };
        if ($item['asset_id'] > 0) { $claimed[$item['asset_id']] = true; }
    }
    unset($item);
    return $items;
}

/**
 * Saves the items. $packages maps a group key to a receipt id of this school. New items without a choice go
 * to the school's Non-DCP package for the year they were acquired. Saved items keep their package and any
 * details the report leaves blank.
 */
function importIctItems(PDO $pdo, int $schoolId, array $items, array $packages): array
{
    $schoolStmt = $pdo->prepare('SELECT school_id FROM schools WHERE id=?');
    $schoolStmt->execute([$schoolId]);
    $schoolCode = $schoolStmt->fetchColumn();
    if ($schoolCode === false) { throw new RuntimeException('School record not found.'); }
    $receiptStmt = $pdo->prepare('SELECT id FROM receipts WHERE school_id=?');
    $receiptStmt->execute([$schoolId]);
    $receiptIds = array_map('intval', $receiptStmt->fetchAll(PDO::FETCH_COLUMN));
    $result = ['added' => 0, 'updated' => 0, 'skipped' => [], 'ids' => []];
    $pdo->beginTransaction();
    try {
        $findDefault = $pdo->prepare('SELECT id FROM receipts WHERE school_id=? AND program_year=? AND LOWER(TRIM(package_type))=LOWER(?)');
        $addDefault = $pdo->prepare('INSERT INTO receipts (school_id,program_year,date_received,package_type,quantity,funding_source,status,functionality_status,remarks) VALUES (?,?,?,?,1,"Non-DCP / Not specified","Received","Not Yet Inspected","Created from an ICT items report.")');
        $insert = $pdo->prepare('INSERT INTO receipt_assets (receipt_id,school_id,property_no,serial_no,item_type,brand,model,acquisition_cost,received_date,current_location,accountable_officer,end_user,condition_status,disposition_status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $defaults = $firstDates = [];
        foreach ($items as $item) { if ($item['received_date'] !== '') { $firstDates[$item['year']] = min($firstDates[$item['year']] ?? '9999', $item['received_date']); } }
        foreach (matchIctItems($pdo, $schoolId, $items) as $item) {
            if ($item['conflict'] !== null) { $result['skipped'][] = "Row {$item['row']}: {$item['conflict']}"; continue; }
            if ($item['asset_id'] > 0) {
                $set = $values = [];
                foreach (['property_no', 'serial_no', 'item_type', 'brand', 'model', 'acquisition_cost', 'received_date', 'current_location', 'accountable_officer', 'end_user', 'condition_status', 'disposition_status'] as $field) {
                    if ($item[$field] !== null && $item[$field] !== '') { $set[] = "$field=?"; $values[] = $item[$field]; }
                }
                $pdo->prepare('UPDATE receipt_assets SET ' . implode(',', $set) . ',updated_at=CURRENT_TIMESTAMP WHERE id=? AND school_id=?')->execute([...$values, $item['asset_id'], $schoolId]);
                $result['updated']++;
                continue;
            }
            $receiptId = (int)($packages[ictItemsGroupKey($item)] ?? 0);
            if ($receiptId > 0 && !in_array($receiptId, $receiptIds, true)) { throw new RuntimeException('A selected package does not belong to this school. Upload the file again.'); }
            if ($receiptId === 0) {
                if (!isset($defaults[$item['year']])) {
                    $findDefault->execute([$schoolId, $item['year'], ICT_ITEMS_DEFAULT_PACKAGE]);
                    $found = $findDefault->fetchColumn();
                    if ($found === false) { $addDefault->execute([$schoolId, $item['year'], $firstDates[$item['year']] ?? '', ICT_ITEMS_DEFAULT_PACKAGE]); $found = $pdo->lastInsertId(); }
                    $defaults[$item['year']] = (int)$found;
                }
                $receiptId = $defaults[$item['year']];
            }
            $property = $item['property_no'] !== '' ? $item['property_no'] : inventoryGeneratedPropertyNumber($pdo, $schoolId, (string)$schoolCode, $item['year']);
            $insert->execute([$receiptId, $schoolId, $property, $item['serial_no'], $item['item_type'], $item['brand'], $item['model'], $item['acquisition_cost'], $item['received_date'], $item['current_location'], $item['accountable_officer'], $item['end_user'], $item['condition_status'] ?: 'Not Yet Inspected', $item['disposition_status']]);
            $result['ids'][] = (int)$pdo->lastInsertId();
            $result['added']++;
        }
        // A Non-DCP package counts its items, the same as in the Excel inventory import.
        foreach ($defaults as $receiptId) {
            $pdo->prepare('UPDATE receipts SET quantity=(SELECT COUNT(*) FROM receipt_assets WHERE receipt_id=?),updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$receiptId, $receiptId]);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
    return $result;
}
