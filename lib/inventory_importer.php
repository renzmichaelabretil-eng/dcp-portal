<?php
declare(strict_types=1);
require_once __DIR__ . '/xlsx_reader.php';
require_once __DIR__ . '/coordinates.php';
require_once __DIR__ . '/../includes/proper-case.php';

function inventoryCanonicalPackage(string $name, int $programYear = 0): string
{
    $normalized = strtolower(trim($name));
    $compact = (string)preg_replace('/[^a-z0-9]+/', '', $normalized);
    $isGradeFourToSix = str_contains($compact, 'g4g6')
        || str_contains($compact, 'g4to6')
        || str_contains($compact, 'grades4to6');
    if (str_contains($normalized, 'batch 42') || ($programYear === 2018 && $isGradeFourToSix)) {
        return 'DCP Batch 42 - New e-Classroom for Grades 4-6';
    }
    if (str_contains($normalized, 'laptop for non-teaching') || str_contains($normalized, 'laptop for non teaching') || str_contains($normalized, 'l4nt')) {
        return 'Laptop for Non-Teaching';
    }
    if (str_contains($normalized, 'laptop for teaching') || str_contains($normalized, 'laptop for teacher')) {
        return 'Laptop for Teacher (L4T)';
    }
    if (str_contains($normalized, 'smart tv')) { return 'Smart TV Package'; }
    if (str_contains($normalized, 'e-learning') || str_contains($normalized, 'elc')) { return 'E-Learning Cart (eLC)'; }
    return trim($name) !== '' ? trim($name) : 'DCP Equipment Package';
}

function inventoryProfileValue(array $rows, int $row): string
{
    return trim((string)($rows[$row][3] ?? ''));
}

/** Resolve an official School ID entered in Personnel > Transferred To. */
function personnelTransferSchool(PDO $pdo, string $schoolCode): ?array
{
    $schoolCode = trim((string)preg_replace('/\.0$/', '', trim($schoolCode)));
    if ($schoolCode === '') { return null; }
    $stmt = $pdo->prepare('SELECT id,school_id,school_name FROM schools WHERE TRIM(school_id)=? LIMIT 1');
    $stmt->execute([$schoolCode]);
    $school = $stmt->fetch();
    return $school ?: null;
}

function inventoryEquipmentHeaders(array $rows): array
{
    $aliases = [
        'property_no'=>'property_no','property_number'=>'property_no','property_no_type_freely_alphanumeric'=>'property_no',
        'item'=>'item','equipment_item'=>'item','item_description'=>'item',
        'serial_number'=>'serial_number','serial_no'=>'serial_number',
        'dcp_package'=>'dcp_package','dcp_package_name'=>'dcp_package','package'=>'dcp_package','package_name'=>'dcp_package',
        'non_dcp'=>'non_dcp','non_dcp_equipment'=>'non_dcp',
        'dcp_year'=>'dcp_year','program_year'=>'dcp_year','year'=>'dcp_year',
        'received_date'=>'received_date','acquisition_received_date'=>'received_date','acquisition_date'=>'received_date',
        'source_of_funds'=>'source_of_funds','source_of_fund'=>'source_of_funds','funding_source'=>'source_of_funds',
    ];
    foreach (array_slice($rows, 0, 12, true) as $rowNumber => $row) {
        $canonical = [];
        foreach ($row as $column => $header) {
            $key = strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '_', trim((string)$header)), '_'));
            foreach ($aliases as $alias => $target) {
                if ($key === $alias || str_starts_with($key, $alias . '_')) { $key = $target; break; }
            }
            $canonical[$column] = $key;
        }
        if (in_array('property_no', $canonical, true) && in_array('item', $canonical, true)) {
            return ['row'=>(int)$rowNumber,'headers'=>$canonical];
        }
    }
    return ['row'=>1,'headers'=>$rows[1] ?? []];
}

function inventoryEquipmentRecordHasData(array $record): bool
{
    foreach ([
        'property_no','serial_number','item','brand_manufacturer','model','specifications',
        'dcp_package','non_dcp','dcp_year','received_date','acquisition_cost',
        'equipment_location','accountable_officer','end_user','supplier',
        'erquipment_condition','disposition_status','remarks',
    ] as $field) {
        if (trim((string)($record[$field] ?? '')) !== '') { return true; }
    }
    return false;
}

function inventoryMatchableSerial(string $serial): string
{
    $value=trim($serial);
    $normalized=strtolower(trim(preg_replace('/[^a-z0-9]+/i',' ', $value)));
    $placeholders=['','n a','na','none','unknown','not available','no serial','no serial number','unreadable','unreadable fade','faded','illegible'];
    return in_array($normalized,$placeholders,true) ? '' : $value;
}

function inventoryMatchableProperty(string $property): string
{
    $value = trim($property);
    $normalized = strtolower(trim((string)preg_replace('/[^a-z0-9]+/i',' ', $value)));
    $placeholders = [
        '', 'n a', 'na', 'none', 'unknown', 'not available', 'unassigned',
        'no property', 'no property number', 'no property no', 'for assignment',
        'to be assigned', 'temporary', 'temp',
    ];
    if (in_array($normalized,$placeholders,true)) { return ''; }
    $digitsOnly = (string)preg_replace('/[^0-9]+/','',$value);
    if ($digitsOnly !== '' && preg_match('/^(?:0{5,}|9{5,})$/',$digitsOnly)) { return ''; }
    return $value;
}

function inventoryGeneratedPropertyNumber(PDO $pdo, int $schoolId, string $schoolCode, int $year): string
{
    $cleanCode=preg_replace('/[^A-Za-z0-9]/','',$schoolCode) ?: (string)$schoolId;
    $prefix='ICT-'.$cleanCode.'-'.$year.'-';
    $stmt=$pdo->prepare('SELECT property_no FROM receipt_assets WHERE school_id=? AND property_no LIKE ? ORDER BY property_no DESC LIMIT 1');
    $stmt->execute([$schoolId,$prefix.'%']);
    $last=(string)($stmt->fetchColumn()?:'');$sequence=1;
    if(preg_match('/(\d+)$/',$last,$match)){$sequence=(int)$match[1]+1;}
    return $prefix.str_pad((string)$sequence,5,'0',STR_PAD_LEFT);
}

function inventoryPackageFundingSource(array $group): string
{
    $packageType = strtolower(trim((string)($group['package_type'] ?? '')));
    $sourceName = strtolower(trim((string)($group['source_name'] ?? '')));
    $isNonDcp = str_contains($packageType, 'non-dcp') || str_contains($packageType, 'non dcp');
    $recordedSources = array_values(array_unique(array_filter(array_map(
        static fn(mixed $value): string => trim((string)$value),
        (array)($group['funding_sources'] ?? [])
    ), static fn(string $value): bool => $value !== '')));

    if ($recordedSources) { return $recordedSources[0]; }
    if ($isNonDcp) { return 'Non-DCP / Not specified'; }
    if (str_contains($packageType, 'batch 42')) {
        return 'DCP FY 2017';
    }
    $dcpPackageText = trim($sourceName . ' ' . $packageType);
    $compactDcpPackageText = (string)preg_replace('/[^a-z0-9]+/', '', $dcpPackageText);
    $isRecognizedDcpPackage = str_contains($dcpPackageText, 'dcp')
        || str_contains($dcpPackageText, 'smart tv')
        || str_contains($dcpPackageText, 'laptop for teacher')
        || str_contains($dcpPackageText, 'laptop for teaching')
        || str_contains($dcpPackageText, 'laptop for non-teaching')
        || str_contains($dcpPackageText, 'laptop for non teaching')
        || str_contains($dcpPackageText, 'e-learning')
        || str_contains($compactDcpPackageText, 'elearningcart')
        || str_contains($dcpPackageText, 'elc');
    if (!$isRecognizedDcpPackage) { return 'Not specified'; }

    if (preg_match('/\b(20\d{2})\b/', $dcpPackageText, $yearMatch)) {
        return 'DCP ' . $yearMatch[1];
    }
    return 'DCP ' . (int)($group['program_year'] ?? 0);
}

function inventoryBuildPackagesFromAssets(array $assets): array
{
    $groups = [];
    foreach ($assets as $asset) {
        $year = (int)($asset['program_year'] ?? 2015);
        $packageType = trim((string)($asset['package_type'] ?? '')) ?: 'Non-DCP Equipment Inventory';
        $key = $year . '|' . $packageType;
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'program_year'=>$year,
                'package_type'=>$packageType,
                'source_name'=>trim((string)($asset['source_package'] ?? '')) ?: 'Non-DCP / Unspecified',
                'dates'=>[],
                'items'=>[],
                'funding_sources'=>[],
                'serviceable'=>true,
            ];
        }
        if (!empty($asset['package_inferred'])) {
            $groups[$key]['source_name'] = 'Auto-detected from workbook and school package evidence';
        } elseif (!empty($asset['package_explicit'])) {
            $groups[$key]['source_name'] = trim((string)$asset['source_package']);
        }
        $propertyKey = strtolower(inventoryMatchableProperty((string)($asset['property_no'] ?? '')));
        $serialKey = strtolower(inventoryMatchableSerial((string)($asset['serial_no'] ?? '')));
        $isDuplicate = ($propertyKey !== '' && isset($groups[$key]['seen_properties'][$propertyKey]))
            || ($serialKey !== '' && isset($groups[$key]['seen_serials'][$serialKey]));
        if ($propertyKey !== '') { $groups[$key]['seen_properties'][$propertyKey] = true; }
        if ($serialKey !== '') { $groups[$key]['seen_serials'][$serialKey] = true; }
        if ($isDuplicate) { continue; }
        $groups[$key]['items'][] = trim((string)($asset['item_type'] ?? ''));
        $groups[$key]['funding_sources'][] = trim((string)($asset['funding_source'] ?? ''));
        if (trim((string)($asset['received_date'] ?? '')) !== '') { $groups[$key]['dates'][] = $asset['received_date']; }
        if (!in_array(strtolower(trim((string)($asset['condition_status'] ?? ''))), ['serviceable','functional'], true)) {
            $groups[$key]['serviceable'] = false;
        }
    }

    $packages = [];
    foreach ($groups as $key => $group) {
        $lower = strtolower($group['package_type']);
        if (str_contains($lower, 'batch 42')) {
            $quantity = 1;
        } elseif (str_contains($lower, 'smart tv')) {
            $quantity = count(array_filter($group['items'], static fn(string $item):bool=>str_contains(strtolower($item),'smart tv')));
        } elseif (str_contains($lower, 'laptop')) {
            $quantity = count(array_filter($group['items'], static fn(string $item):bool=>str_contains(strtolower($item),'laptop')));
        } elseif (str_contains($lower, 'e-learning')) {
            $quantity = 1;
        } else {
            $quantity = count($group['items']);
        }
        $packages[$key] = [
            'program_year'=>$group['program_year'],
            'package_type'=>$group['package_type'],
            'source_name'=>$group['source_name'],
            'quantity'=>max(1,$quantity),
            'funding_source'=>inventoryPackageFundingSource($group),
            'date_received'=>$group['dates'] ? min($group['dates']) : '',
            'functionality_status'=>$group['serviceable']?'Functional':'Not Yet Inspected',
            'asset_count'=>count($group['items']),
        ];
    }
    return $packages;
}

function inventoryKnownPackageHint(string $itemType, string $brand, string $model): ?array
{
    $combined = strtolower(trim($itemType . ' ' . $brand . ' ' . $model));
    $compact = (string)preg_replace('/[^a-z0-9]+/', '', $combined);
    if (str_contains($compact, 'msimodern14hd12mg')) {
        return [
            'family'=>'l4t',
            'preferred_year'=>2023,
            'reason'=>'MSI Modern 14H D12MG matched the school\'s L4T 2023 package record',
        ];
    }
    return null;
}

function inventoryCheckboxMarked(mixed $value): bool
{
    if (is_bool($value)) { return $value; }
    if (is_int($value) || is_float($value)) { return (float)$value !== 0.0; }
    $normalized = strtolower(trim((string)$value));
    return in_array($normalized, ['1','true','yes','y','checked','check','x','✓','✔','/'], true);
}

function inventoryModelSignature(array $asset): string
{
    $brand = strtolower((string)preg_replace('/[^a-z0-9]+/i', '', trim((string)($asset['brand'] ?? ''))));
    $model = strtolower((string)preg_replace('/[^a-z0-9]+/i', '', trim((string)($asset['model'] ?? ''))));
    $subtype = inventoryAssetSubtype((string)($asset['item_type'] ?? ''));
    $year = (int)($asset['program_year'] ?? 0);
    if ($brand === '' || $model === '' || in_array($model, ['na','none','unknown','notspecified'], true) || $subtype === '' || $year < 1900) {
        return '';
    }
    // A common inventory typo transposes the P and C in Coby NBPC model codes.
    if ($brand === 'coby' && preg_match('/^nb(?:pc|cp)(\d{4})/', $model, $match)) {
        $model = 'nbpc' . $match[1];
    }
    return implode('|', [$subtype,$brand,$model,(string)$year]);
}

function inventoryWorkbookPackageSignatures(array $assets): array
{
    $sets = [];
    foreach ($assets as $asset) {
        if (empty($asset['package_explicit'])) { continue; }
        $family = inventoryReceiptFamily((string)($asset['package_type'] ?? ''));
        if (!in_array($family, ['l4t','l4nt'], true)) { continue; }
        $signature = inventoryModelSignature($asset);
        if ($signature === '') { continue; }
        $packageType = inventoryCanonicalPackage((string)$asset['package_type'], (int)$asset['program_year']);
        $packageKey = strtolower($packageType);
        $sets[$signature][$packageKey] = [
            'program_year'=>(int)$asset['program_year'],
            'package_type'=>$packageType,
            'quantity'=>0,
            'linked_assets'=>0,
            'linked_smart_tvs'=>0,
            'linked_external_hdds'=>0,
        ];
    }

    $resolved = [];
    $ambiguous = [];
    foreach ($sets as $signature => $packages) {
        if (count($packages) === 1) {
            $resolved[$signature] = reset($packages);
        } else {
            $ambiguous[$signature] = true;
        }
    }
    return ['resolved'=>$resolved, 'ambiguous'=>$ambiguous];
}

function inventoryReceiptFamily(string $packageType): string
{
    $normalized = strtolower(trim($packageType));
    if (str_contains($normalized, 'laptop for non-teaching') || str_contains($normalized, 'laptop for non teaching') || str_contains($normalized, 'l4nt')) { return 'l4nt'; }
    if (str_contains($normalized, 'laptop for teacher') || str_contains($normalized, 'laptop for teaching') || str_contains($normalized, 'l4t')) { return 'l4t'; }
    if (str_contains($normalized, 'smart tv')) { return 'smart-tv'; }
    return '';
}

function inventoryAssetFamily(string $itemType): string
{
    $normalized = strtolower(trim($itemType));
    if (str_contains($normalized, 'laptop')) { return 'laptop'; }
    if (str_contains($normalized, 'smart tv') || str_contains($normalized, 'smart television') || str_contains($normalized, 'external hard drive') || str_contains($normalized, 'external hdd')) { return 'smart-tv'; }
    return '';
}

function inventoryAssetSubtype(string $itemType): string
{
    $normalized = strtolower(trim($itemType));
    if (str_contains($normalized, 'smart tv') || str_contains($normalized, 'smart television')) { return 'smart-tv'; }
    if (str_contains($normalized, 'external hard drive') || str_contains($normalized, 'external hdd')) { return 'external-hdd'; }
    if (str_contains($normalized, 'laptop')) { return 'laptop'; }
    return '';
}

/**
 * Smart TV deliveries are sometimes entered under local or misspelled package
 * names. The bundle contents are more reliable: a Smart TV plus an external
 * hard drive identifies the standard Smart TV Package.
 */
function inventoryDetectSmartTvBundles(array $assets): array
{
    $bundleCounts = [];
    foreach ($assets as $asset) {
        if (empty($asset['package_explicit'])) { continue; }
        $key = (int)($asset['program_year'] ?? 0) . '|' . strtolower(trim((string)($asset['source_package'] ?? '')));
        $subtype = inventoryAssetSubtype((string)($asset['item_type'] ?? ''));
        if ($subtype === 'smart-tv') { $bundleCounts[$key]['smart_tv'] = ($bundleCounts[$key]['smart_tv'] ?? 0) + 1; }
        if ($subtype === 'external-hdd') { $bundleCounts[$key]['external_hdd'] = ($bundleCounts[$key]['external_hdd'] ?? 0) + 1; }
    }
    foreach ($assets as &$asset) {
        if (empty($asset['package_explicit'])) { continue; }
        $key = (int)($asset['program_year'] ?? 0) . '|' . strtolower(trim((string)($asset['source_package'] ?? '')));
        $counts = $bundleCounts[$key] ?? [];
        if (($counts['smart_tv'] ?? 0) < 1 || ($counts['external_hdd'] ?? 0) < 1) { continue; }
        if (strtolower(trim((string)$asset['package_type'])) === 'smart tv package') { continue; }
        $original = trim((string)$asset['source_package']);
        $asset['package_type'] = 'Smart TV Package';
        $asset['group_key'] = (int)$asset['program_year'] . '|Smart TV Package';
        $asset['package_inferred'] = true;
        $asset['package_inference_reason'] = 'Bundle contains both Smart TV and external hard drive items';
        $asset['remarks'] = trim(implode(' ', array_filter([
            trim((string)($asset['remarks'] ?? '')),
            'Package auto-detected as Smart TV Package from bundle contents. Original package name: ' . $original . '.',
        ])));
    }
    unset($asset);
    return $assets;
}

/**
 * Assign blank package cells only when the school's existing receipt history gives
 * one reliable target. Ambiguous items remain Non-DCP for manual review.
 */
function inventoryResolveBlankPackages(PDO $pdo, int $schoolId, array $preview): array
{
    $stmt = $pdo->prepare(
        'SELECT r.id,r.program_year,r.package_type,r.quantity,
            (SELECT COUNT(*) FROM receipt_assets a WHERE a.receipt_id=r.id) linked_assets,
            (SELECT COUNT(*) FROM receipt_assets a WHERE a.receipt_id=r.id AND (LOWER(a.item_type) LIKE "%smart tv%" OR LOWER(a.item_type) LIKE "%smart television%")) linked_smart_tvs,
            (SELECT COUNT(*) FROM receipt_assets a WHERE a.receipt_id=r.id AND (LOWER(a.item_type) LIKE "%external hard drive%" OR LOWER(a.item_type) LIKE "%external hdd%")) linked_external_hdds
         FROM receipts r WHERE r.school_id=? ORDER BY r.program_year DESC,r.id DESC'
    );
    $stmt->execute([$schoolId]);
    $receiptsByFamily = [];
    foreach ($stmt->fetchAll() as $receipt) {
        $family = inventoryReceiptFamily((string)$receipt['package_type']);
        if ($family !== '') { $receiptsByFamily[$family][] = $receipt; }
    }
    $workbookSignatures = inventoryWorkbookPackageSignatures($preview['assets']);

    $blankByFamily = [];
    $blankSmartTvs = 0;
    $blankExternalHdds = 0;
    foreach ($preview['assets'] as $asset) {
        if (!empty($asset['package_explicit'])) { continue; }
        if (!empty($asset['non_dcp_marked'])) { continue; }
        $signature = inventoryModelSignature($asset);
        if ($signature !== '' && isset($workbookSignatures['ambiguous'][$signature])) { continue; }
        $hint = inventoryKnownPackageHint((string)$asset['item_type'], (string)$asset['brand'], (string)$asset['model']);
        $signatureTarget = $signature !== '' ? ($workbookSignatures['resolved'][$signature] ?? null) : null;
        $family = $signatureTarget
            ? inventoryReceiptFamily((string)$signatureTarget['package_type'])
            : (string)($hint['family'] ?? inventoryAssetFamily((string)$asset['item_type']));
        if ($family !== '') { $blankByFamily[$family] = ($blankByFamily[$family] ?? 0) + 1; }
        $subtype = inventoryAssetSubtype((string)$asset['item_type']);
        if ($subtype === 'smart-tv') { $blankSmartTvs++; }
        if ($subtype === 'external-hdd') { $blankExternalHdds++; }
    }
    $findExistingAssetReceipt = $pdo->prepare(
        'SELECT r.id,r.program_year,r.package_type,r.quantity,
            (SELECT COUNT(*) FROM receipt_assets linked WHERE linked.receipt_id=r.id) linked_assets,
            (SELECT COUNT(*) FROM receipt_assets linked WHERE linked.receipt_id=r.id AND (LOWER(linked.item_type) LIKE "%smart tv%" OR LOWER(linked.item_type) LIKE "%smart television%")) linked_smart_tvs,
            (SELECT COUNT(*) FROM receipt_assets linked WHERE linked.receipt_id=r.id AND (LOWER(linked.item_type) LIKE "%external hard drive%" OR LOWER(linked.item_type) LIKE "%external hdd%")) linked_external_hdds
         FROM receipt_assets a JOIN receipts r ON r.id=a.receipt_id
         WHERE a.school_id=? AND ((?<>"" AND LOWER(TRIM(a.property_no))=LOWER(TRIM(?))) OR (?<>"" AND LOWER(TRIM(a.serial_no))=LOWER(TRIM(?))))
         ORDER BY a.id LIMIT 1'
    );

    $inferred = 0;
    $unresolved = 0;
    $ambiguous = 0;
    $protectedNonDcp = 0;
    $details = [];
    foreach ($preview['assets'] as &$asset) {
        if (!empty($asset['package_explicit'])) { continue; }
        if (!empty($asset['non_dcp_marked'])) {
            $protectedNonDcp++;
            $unresolved++;
            continue;
        }
        $signature = inventoryModelSignature($asset);
        $signatureTarget = $signature !== '' ? ($workbookSignatures['resolved'][$signature] ?? null) : null;
        $signatureAmbiguous = $signature !== '' && isset($workbookSignatures['ambiguous'][$signature]);
        $hint = inventoryKnownPackageHint((string)$asset['item_type'], (string)$asset['brand'], (string)$asset['model']);
        $family = $signatureTarget
            ? inventoryReceiptFamily((string)$signatureTarget['package_type'])
            : (string)($hint['family'] ?? inventoryAssetFamily((string)$asset['item_type']));
        $candidates = $family === 'laptop'
            ? array_merge($receiptsByFamily['l4t'] ?? [], $receiptsByFamily['l4nt'] ?? [])
            : ($receiptsByFamily[$family] ?? []);
        $target = null;
        $reason = '';

        $propertyNo = trim((string)$asset['property_no']);
        $serialNo = inventoryMatchableSerial((string)$asset['serial_no']);
        if ($propertyNo !== '' || $serialNo !== '') {
            $findExistingAssetReceipt->execute([$schoolId,$propertyNo,$propertyNo,$serialNo,$serialNo]);
            $existingTarget = $findExistingAssetReceipt->fetch();
            if ($existingTarget && inventoryReceiptFamily((string)$existingTarget['package_type']) !== '') {
                $target = $existingTarget;
                $reason = 'Existing property or serial number is already linked to this school package';
            }
        }

        if (!$target && $signatureTarget) {
            $target = $signatureTarget;
            $reason = 'The same brand, model, item type, and year are explicitly assigned to one package in this workbook';
        }
        if (!$target && $signatureAmbiguous) {
            $ambiguous++;
            $unresolved++;
            continue;
        }
        if (!$target && $hint && !empty($hint['preferred_year'])) {
            $preferred = array_values(array_filter($candidates, static fn(array $receipt):bool=>(int)$receipt['program_year']===(int)$hint['preferred_year']));
            if (count($preferred) === 1) { $target = $preferred[0]; }
        }
        if (!$target && $hint && count($candidates) === 1) {
            $target = $candidates[0];
            $reason = 'Exact known model matched the school\'s only L4T package receipt';
        }
        if (!$target && $family === 'smart-tv' && $blankSmartTvs > 0 && $blankExternalHdds > 0) {
            $assetYear = (int)($asset['program_year'] ?? 0);
            $sameYear = array_values(array_filter($candidates, static fn(array $receipt): bool => (int)$receipt['program_year'] === $assetYear));
            if (count($sameYear) === 1) {
                $target = $sameYear[0];
                $reason = 'Smart TV and external hard drive bundle matched the school\'s existing Smart TV Package for the same year';
            } elseif (count($sameYear) > 1) {
                $quantityMatches = array_values(array_filter($sameYear, static function(array $receipt) use ($blankSmartTvs, $blankExternalHdds): bool {
                    $remainingTvs = max(0, (int)$receipt['quantity'] - (int)$receipt['linked_smart_tvs']);
                    $remainingHdds = max(0, (int)$receipt['quantity'] - (int)$receipt['linked_external_hdds']);
                    return $remainingTvs === $blankSmartTvs && $remainingHdds === $blankExternalHdds;
                }));
                if (count($quantityMatches) === 1) {
                    $target = $quantityMatches[0];
                    $reason = 'Smart TV and external hard drive quantities matched one existing Smart TV Package for the same year';
                }
            }
        }
        if (!$target && $family !== '' && count($candidates) === 1) {
            $candidate = $candidates[0];
            $subtype = inventoryAssetSubtype((string)$asset['item_type']);
            if ($family === 'smart-tv' && in_array($subtype,['smart-tv','external-hdd'],true)) {
                $remainingSmartTvs = max(0,(int)$candidate['quantity']-(int)$candidate['linked_smart_tvs']);
                $remainingExternalHdds = max(0,(int)$candidate['quantity']-(int)$candidate['linked_external_hdds']);
                $tvCountsMatch = $blankSmartTvs === 0 || ($remainingSmartTvs > 0 && $blankSmartTvs === $remainingSmartTvs);
                $hddCountsMatch = $blankExternalHdds === 0 || ($remainingExternalHdds > 0 && $blankExternalHdds === $remainingExternalHdds);
                $currentCountsMatch = $subtype === 'smart-tv'
                    ? ($blankSmartTvs > 0 && $blankSmartTvs === $remainingSmartTvs)
                    : ($blankExternalHdds > 0 && $blankExternalHdds === $remainingExternalHdds);
                if ($currentCountsMatch && $tvCountsMatch && $hddCountsMatch) {
                    $target = $candidate;
                    $reason = 'Bundle quantities match the Smart TV Package: equal Smart TVs and external hard drives';
                }
            } else {
                $remainingExpected = max(0,(int)$candidate['quantity']-(int)$candidate['linked_assets']);
                if ($remainingExpected > 0 && $remainingExpected === (int)($blankByFamily[$family] ?? 0)) {
                    $target = $candidate;
                    $reason = 'Item type and batch quantity match the school\'s only compatible package receipt';
                }
            }
        }

        if (!$target) {
            $unresolved++;
            continue;
        }

        $asset['program_year'] = (int)$target['program_year'];
        $asset['package_type'] = (string)$target['package_type'];
        $asset['source_package'] = (string)$target['package_type'];
        $asset['group_key'] = $asset['program_year'] . '|' . $asset['package_type'];
        $asset['package_inferred'] = true;
        if ($reason === '') { $reason = (string)($hint['reason'] ?? ('Item matched the school\'s ' . $target['package_type'] . ' receipt')); }
        $asset['package_inference_reason'] = $reason;
        $note = 'Package auto-detected: ' . $target['package_type'] . ' ' . $target['program_year'] . '.';
        $asset['remarks'] = trim(implode(' ', array_filter([trim((string)$asset['remarks']), $note])));
        $details[$asset['group_key']] = $reason;
        $inferred++;
    }
    unset($asset);

    $preview['packages'] = inventoryBuildPackagesFromAssets($preview['assets']);
    $preview['package_detection'] = [
        'inferred_assets'=>$inferred,
        'unresolved_blank_assets'=>$unresolved,
        'ambiguous_assets'=>$ambiguous,
        'protected_non_dcp_assets'=>$protectedNonDcp,
        'details'=>array_values($details),
    ];
    return $preview;
}

function extractInventoryWorkbook(string $path): array
{
    $sheets = xlsxReadSheets($path, ['Stakeholder Profile','Personnel','Equipment','ISP Account','ISP Speed Test Results']);
    foreach (['Stakeholder Profile','Equipment'] as $required) {
        if (!isset($sheets[$required])) { throw new RuntimeException("Required sheet \"$required\" is missing."); }
    }
    $profile = $sheets['Stakeholder Profile'];
    $schoolCode = preg_replace('/\.0$/', '', inventoryProfileValue($profile, 8));
    if ($schoolCode === '') { throw new RuntimeException('School ID could not be extracted from Stakeholder Profile cell D8.'); }

    $equipmentRows = $sheets['Equipment'];
    $equipmentHeader = inventoryEquipmentHeaders($equipmentRows);
    $headers = $equipmentHeader['headers'];
    $equipmentHeaderRow = (int)$equipmentHeader['row'];
    $equipmentDataRow = max(6, $equipmentHeaderRow + 1);
    if (!in_array('property_no', $headers, true) || !in_array('item', $headers, true)) {
        throw new RuntimeException('The Equipment sheet does not match the supported DCP PSF inventory template.');
    }
    $assets = [];
    $packageGroups = [];
    foreach ($equipmentRows as $rowNumber => $row) {
        if ($rowNumber < $equipmentDataRow) { continue; }
        $record = xlsxRowAssoc($headers, $row);
        $rawPropertyNo = trim((string)($record['property_no'] ?? ''));
        $propertyNo = inventoryMatchableProperty($rawPropertyNo);
        $rawSerialNo = trim((string)($record['serial_number'] ?? ''));
        $serialNo = inventoryMatchableSerial($rawSerialNo);
        $itemType = trim((string)($record['item']??''));
        if (!inventoryEquipmentRecordHasData($record)) { continue; }
        $sourcePackage = trim((string)($record['dcp_package'] ?? ''));
        $workbookPackageName = $sourcePackage;
        $nonDcpMarked = inventoryCheckboxMarked($record['non_dcp'] ?? '');
        $fundingSource = trim((string)($record['source_of_funds'] ?? $record['source_of_fund'] ?? $record['funding_source'] ?? ''));
        $receivedDate = xlsxExcelDate($record['received_date'] ?? '');
        $year = (int)($record['dcp_year'] ?? 0);
        $receivedYear = (int)substr($receivedDate, 0, 4);
        $propertyYear = preg_match('/^(19|20)\d{2}/',$propertyNo,$yearMatch) ? (int)$yearMatch[0] : 0;
        if ($year < 1900 || $year > (int)date('Y')+1) {
            $year = ($receivedYear >= 1900 && $receivedYear <= (int)date('Y')+1) ? $receivedYear : $propertyYear;
        }
        if ($year < 1900 || $year > (int)date('Y')+1) { $year = 2015; }
        // The workbook's Non-DCP checkbox is authoritative. A checked row must
        // never be moved into a DCP package by a package label or auto-detection.
        $packageExplicit = !$nonDcpMarked && $sourcePackage !== '';
        $packageType = $packageExplicit ? inventoryCanonicalPackage($sourcePackage, $year) : 'Non-DCP Equipment Inventory';
        $sourcePackage = $nonDcpMarked
            ? 'Non-DCP (checked in workbook)'
            : ($packageExplicit ? $sourcePackage : 'Non-DCP / Unspecified');
        $groupKey = $year . '|' . $packageType;
        $condition = trim((string)($record['erquipment_condition'] ?? '')) ?: 'Not Yet Inspected';
        $assets[] = [
            'group_key'=>$groupKey,'program_year'=>$year,'package_type'=>$packageType,
            'source_package'=>$sourcePackage,'package_explicit'=>$packageExplicit,'non_dcp_marked'=>$nonDcpMarked,
            'funding_source'=>$fundingSource,
            'source_row'=>$rowNumber,'property_no'=>$propertyNo,'serial_no'=>$serialNo,
            'item_type'=>$itemType ?: 'ICT Equipment',
            'brand'=>trim((string)($record['brand_manufacturer']??'')),
            'model'=>trim((string)($record['model']??'')),
            'specifications'=>trim((string)($record['specifications']??'')),
            'acquisition_cost'=>($record['acquisition_cost']??'')!==''?(float)$record['acquisition_cost']:null,
            'received_date'=>$receivedDate,
            'warranty_end'=>xlsxExcelDate($record['end_warranty_date']??''),
            'current_location'=>trim((string)($record['equipment_location']??'')),
            'accountable_officer'=>trim((string)($record['accountable_officer']??'')),
            'end_user'=>trim((string)($record['end_user']??'')),
            'supplier'=>trim((string)($record['supplier']??'')),
            'condition_status'=>$condition,
            'disposition_status'=>trim((string)($record['disposition_status']??'')),
            'remarks'=>trim(implode(' · ',array_filter([
                trim((string)($record['remarks']??'')),
                $nonDcpMarked&&$workbookPackageName!==''?'Non-DCP checkbox is marked; workbook package text was ignored: '.$workbookPackageName.'.':'',
                $rawPropertyNo!==''&&$propertyNo===''?'Source property entry: '.$rawPropertyNo:'',
                $rawSerialNo!==''&&$serialNo===''?'Source serial entry: '.$rawSerialNo:''
            ]))),
        ];
        if (!isset($packageGroups[$groupKey])) {
            $packageGroups[$groupKey] = ['program_year'=>$year,'package_type'=>$packageType,'source_name'=>$sourcePackage,'dates'=>[],'items'=>[],'serviceable'=>true];
        }
        $packageGroups[$groupKey]['items'][] = trim((string)($record['item']??''));
        if ($receivedDate !== '') { $packageGroups[$groupKey]['dates'][] = $receivedDate; }
        if (!in_array(strtolower($condition), ['serviceable','functional'], true)) { $packageGroups[$groupKey]['serviceable'] = false; }
    }
    $equipmentSheetEmpty = !$assets;

    $packages = [];
    foreach ($packageGroups as $key => $group) {
        $lower = strtolower($group['package_type']);
        if (str_contains($lower, 'smart tv')) {
            $quantity = count(array_filter($group['items'], static fn(string $item):bool=>str_contains(strtolower($item),'smart tv')));
        } elseif (str_contains($lower, 'laptop')) {
            $quantity = count(array_filter($group['items'], static fn(string $item):bool=>str_contains(strtolower($item),'laptop')));
        } elseif (str_contains($lower, 'e-learning')) {
            $quantity = 1;
        } else {
            $quantity = count($group['items']);
        }
        $packages[$key] = [
            'program_year'=>$group['program_year'],'package_type'=>$group['package_type'],
            'source_name'=>$group['source_name'],'quantity'=>max(1,$quantity),
            'date_received'=>$group['dates'] ? min($group['dates']) : '',
            'functionality_status'=>$group['serviceable']?'Functional':'Not Yet Inspected',
            'asset_count'=>count($group['items']),
        ];
    }
    $assets = inventoryDetectSmartTvBundles($assets);
    $packages = inventoryBuildPackagesFromAssets($assets);

    $personnel = [];
    $personnelSheetPresent = isset($sheets['Personnel']);
    $personnelRows = $sheets['Personnel'] ?? [];
    $personnelHeaders = $personnelRows[1] ?? [];
    foreach ($personnelRows as $rowNumber => $row) {
        if ($rowNumber < 4) { continue; }
        $record = xlsxRowAssoc($personnelHeaders, $row);
        $employeeId = trim((string)($record['employee_id'] ?? ''));
        $fullName = trim((string)($record['computed_field'] ?? ''));
        $firstName = trim((string)($record['first_name'] ?? ''));
        $lastName = trim((string)($record['last_name'] ?? ''));
        if ($employeeId === '' && $fullName === '' && $firstName === '' && $lastName === '') { continue; }
        if ($fullName === '') { $fullName = trim(implode(' ', array_filter([$firstName,trim((string)($record['middle_name']??'')),$lastName,trim((string)($record['suffix']??''))]))); }
        $position = trim((string)($record['position']??''));
        $personnel[] = properPersonnel([
            'employee_id'=>$employeeId,'last_name'=>$lastName,'first_name'=>$firstName,
            'middle_name'=>trim((string)($record['middle_name']??'')),'suffix'=>trim((string)($record['suffix']??'')),
            'full_name'=>$fullName,'position'=>$position,
            'is_oic'=>(personnelPositionRequiresOic($position)||!empty($record['oic']))?1:0,'oic_office'=>trim((string)($record['oic_office']??'')),
            'mobile_1'=>trim((string)($record['mobile_1']??'')),'mobile_2'=>trim((string)($record['mobile_2']??'')),
            'deped_email'=>trim((string)($record['deped_email']??'')),'personal_email'=>trim((string)($record['personal_email']??'')),
            'date_hired'=>xlsxExcelDate($record['date_hired']??''),'fund_source'=>trim((string)($record['fund_source']??'')),
            'inactive'=>!empty($record['inactive'])?1:0,'separation_date'=>xlsxExcelDate($record['separation_date']??''),
            'separation_cause'=>trim((string)($record['separation_cause']??'')),
            'transferred_from'=>trim((string)($record['transferred_from']??'')),'transferred_to'=>trim((string)($record['transferred_to']??'')),
        ]);
    }

    $isp = null;
    $ispRows = $sheets['ISP Account'] ?? [];
    if (isset($ispRows[1],$ispRows[4])) {
        $record = xlsxRowAssoc($ispRows[1],$ispRows[4]);
        if (trim((string)($record['isp']??'')) !== '') {
            $isp = [
                'isp'=>(string)$record['isp'],'monthly_cost'=>(float)($record['cost_per_month']??0),
                'account_number'=>(string)($record['isp_billing_account_no']??''),
                'plan_description'=>(string)($record['package_purchased_inclusion']??''),
                'min_speed_mbps'=>(float)($record['min_speed']??0),'max_speed_mbps'=>(float)($record['max_speed']??0),
                'subscription_type'=>(string)($record['subscription_type']??''),'connection_type'=>(string)($record['isp_connection_types']??''),
                'contract_start'=>xlsxExcelDate($record['contract_start_date']??''),'contract_end'=>xlsxExcelDate($record['contract_end_date']??''),
                'purpose'=>(string)($record['purpose_of_subscription']??''),'funding_source'=>(string)($record['fund_source']??''),
                'access_points'=>(int)($record['number_access_points_linked']??0),'classrooms_covered'=>(int)($record['number_classrooms_covered']??0),
            ];
        }
    }
    $speedRows = $sheets['ISP Speed Test Results'] ?? [];
    if ($isp && isset($speedRows[1],$speedRows[4])) {
        $speed = xlsxRowAssoc($speedRows[1],$speedRows[4]);
        $isp += [
            'download_speed_mbps'=>(float)($speed['download_speed']??0),'upload_speed_mbps'=>(float)($speed['upload_speed']??0),
            'ping_ms'=>(float)($speed['ping']??0),'signal_quality'=>(string)($speed['signal_quality']??''),
            'service_rating'=>(string)($speed['rate_isp_service']??''),
        ];
    }

    return [
        'school'=>[
            'school_id'=>$schoolCode,'school_name'=>inventoryProfileValue($profile,7),'district'=>inventoryProfileValue($profile,6),
            'province'=>inventoryProfileValue($profile,9),'municipality'=>inventoryProfileValue($profile,10),
            'legislative_district'=>inventoryProfileValue($profile,11),'barangay'=>inventoryProfileValue($profile,12),
            'street'=>inventoryProfileValue($profile,13),'psgc'=>inventoryProfileValue($profile,14),
            'complete_address'=>schoolCompleteAddress(inventoryProfileValue($profile,13),inventoryProfileValue($profile,12),inventoryProfileValue($profile,10),inventoryProfileValue($profile,9)) ?: inventoryProfileValue($profile,15),'school_head'=>inventoryProfileValue($profile,25),
            'inventory_clerk'=>inventoryProfileValue($profile,30),'network_administrator'=>inventoryProfileValue($profile,36),
            'longitude'=>(float)inventoryProfileValue($profile,39),'latitude'=>(float)inventoryProfileValue($profile,40),
        ],
        'packages'=>$packages,'assets'=>$assets,'equipment_sheet_empty'=>$equipmentSheetEmpty,'personnel'=>$personnel,
        'personnel_sheet_present'=>$personnelSheetPresent,'connectivity'=>$isp,
    ];
}

function inventoryDuplicateSummary(PDO $pdo, int $schoolId, array $preview): array
{
    $history=$pdo->prepare('SELECT imported_at,source_file FROM inventory_upload_log WHERE school_id=? AND (file_hash=? OR (LOWER(source_file)=LOWER(?) AND '.dbSameDayUploadCondition($pdo).')) ORDER BY imported_at DESC LIMIT 1');
    $history->execute([$schoolId,(string)($preview['file_hash']??''),(string)($preview['source_file']??'')]);
    $priorUpload=$history->fetch();
    $exactFile=(bool)$priorUpload;

    // Load existing keys once. The previous implementation issued one SELECT
    // per workbook row, which made large uploads unnecessarily slow.
    $receiptStmt = $pdo->prepare('SELECT program_year,package_type FROM receipts WHERE school_id=?');
    $receiptStmt->execute([$schoolId]);
    $receiptKeys = [];
    foreach ($receiptStmt as $row) { $receiptKeys[(int)$row['program_year'].'|'.strtolower(trim((string)$row['package_type']))] = true; }
    $assetStmt = $pdo->prepare('SELECT property_no,serial_no,inventory_source_row FROM receipt_assets WHERE school_id=?');
    $assetStmt->execute([$schoolId]);
    $assetProperties=[];$assetSerials=[];$assetSourceRows=[];
    foreach ($assetStmt as $row) {
        $property=strtolower(inventoryMatchableProperty((string)$row['property_no']));
        $serial=strtolower(inventoryMatchableSerial((string)$row['serial_no']));
        if($property!==''){$assetProperties[$property]=true;} if($serial!==''){$assetSerials[$serial]=true;}
        if((int)$row['inventory_source_row']>0){$assetSourceRows[(int)$row['inventory_source_row']]=true;}
    }
    $personnelStmt = $pdo->prepare('SELECT employee_id,full_name FROM school_personnel WHERE school_id=?');
    $personnelStmt->execute([$schoolId]);
    $employeeIds=[];$personnelNames=[];
    foreach($personnelStmt as $row){$employee=trim((string)$row['employee_id']);if($employee!==''){$employeeIds[mb_strtolower($employee,'UTF-8')]=true;}$personnelNames[mb_strtolower(trim((string)$row['full_name']),'UTF-8')]=true;}
    $counts = ['packages'=>0,'assets'=>0,'personnel'=>0];
    foreach ($preview['packages'] as $package) {
        $key=(int)$package['program_year'].'|'.strtolower(trim((string)$package['package_type']));
        if (isset($receiptKeys[$key])) { $counts['packages']++; }
    }
    $seenProperties=[];$seenSerials=[];$workbookAssetDuplicates=0;
    foreach ($preview['assets'] as $item) {
        $matchSerial=inventoryMatchableSerial((string)$item['serial_no']);
        $matchProperty=inventoryMatchableProperty((string)$item['property_no']);
        $propertyKey=strtolower($matchProperty);$serialKey=strtolower(trim($matchSerial));
        $repeatedIdentifier=($propertyKey!==''&&isset($seenProperties[$propertyKey]))||($serialKey!==''&&isset($seenSerials[$serialKey]));
        if($repeatedIdentifier){$workbookAssetDuplicates++;}
        if($propertyKey!==''){$seenProperties[$propertyKey]=true;}if($serialKey!==''){$seenSerials[$serialKey]=true;}
        $existingMatch=($propertyKey!==''&&isset($assetProperties[$propertyKey]))
            ||($serialKey!==''&&isset($assetSerials[$serialKey]))
            ||($propertyKey===''&&$serialKey===''&&isset($assetSourceRows[(int)$item['source_row']]));
        if ($existingMatch) { $counts['assets']++; }
    }
    foreach ($preview['personnel'] ?? [] as $person) {
        $employee=trim((string)$person['employee_id']);$name=mb_strtolower(trim((string)$person['full_name']),'UTF-8');
        if (($employee!==''&&isset($employeeIds[mb_strtolower($employee,'UTF-8')]))||($employee===''&&isset($personnelNames[$name]))) { $counts['personnel']++; }
    }
    return $counts + ['workbook_asset_duplicates'=>$workbookAssetDuplicates,'exact_file'=>$exactFile,'same_day_upload'=>$priorUpload?(string)$priorUpload['imported_at']:'','has_duplicates'=>$exactFile || array_sum($counts) > 0 || $workbookAssetDuplicates>0];
}

function importInventoryWorkbookData(PDO $pdo, array $preview, bool $overwriteExisting = true): array
{
    $schoolCode = $preview['school']['school_id'];
    $stmt = $pdo->prepare('SELECT id,school_name FROM schools WHERE school_id=?');
    $stmt->execute([$schoolCode]);
    $school = $stmt->fetch();
    if (!$school) { throw new RuntimeException("School ID $schoolCode is not in the School Registry."); }
    $schoolId = (int)$school['id'];
    $sourceFile=basename((string)($preview['source_file']??'DCP inventory workbook'));
    $pdo->beginTransaction();
    try {
        $s = $preview['school'];
        $generatedAddress=schoolCompleteAddress($s['street']??'',$s['barangay']??'',$s['municipality']??'',$s['province']??'');
        if($generatedAddress!==''){$s['complete_address']=$generatedAddress;}
        // A workbook with bad GPS still imports, but it must not replace the saved location.
        $importLatitude=is_numeric($s['latitude']??null)?(float)$s['latitude']:null;
        $importLongitude=is_numeric($s['longitude']??null)?(float)$s['longitude']:null;
        if($importLatitude===0.0&&$importLongitude===0.0){$importLatitude=$importLongitude=null;}
        $coordinateProblem=schoolCoordinateProblem($importLatitude,$importLongitude);
        $coordinatesUsable=$importLatitude!==null&&$coordinateProblem===null;
        if(!$coordinatesUsable){
            $savedStmt=$pdo->prepare('SELECT latitude,longitude FROM schools WHERE id=?');$savedStmt->execute([$schoolId]);$saved=$savedStmt->fetch(PDO::FETCH_ASSOC)?:[];
            $s['latitude']=$saved['latitude']??null;$s['longitude']=$saved['longitude']??null;
        }
        $coordinateNotice='';
        $detailsExist=(bool)$pdo->query('SELECT 1 FROM school_details WHERE school_id='.(int)$schoolId.' LIMIT 1')->fetchColumn();
        if ($overwriteExisting || !$detailsExist) {
        $pdo->prepare(dbUpsertSql($pdo,'school_details',
            ['school_id','province','municipality','barangay','street','complete_address','legislative_district','psgc','longitude','latitude','school_head','inventory_clerk','network_administrator'],
            ['school_id'],
            ['province','municipality','barangay','street','complete_address','legislative_district','psgc','longitude','latitude','school_head','inventory_clerk','network_administrator'],
            ['updated_at'=>'CURRENT_TIMESTAMP']
        ))->execute([$schoolId,$s['province'],$s['municipality'],$s['barangay'],$s['street'],$s['complete_address'],$s['legislative_district'],$s['psgc'],$s['longitude'],$s['latitude'],$s['school_head'],$s['inventory_clerk'],$s['network_administrator']]);
        if($coordinateProblem!==null){$coordinateNotice='GPS in the workbook was not saved: '.$coordinateProblem;}
        if($coordinatesUsable){
            $pdo->prepare('UPDATE schools SET latitude=?,longitude=? WHERE id=?')->execute([$importLatitude,$importLongitude,$schoolId]);
        }
        }
        $connectivityExists=false;
        if ($preview['connectivity']) {
            $c = $preview['connectivity'];
            $providerName=trim((string)$c['isp'])?:'Unspecified Provider';
            $connectionCheck=$pdo->prepare('SELECT 1 FROM school_internet_connections WHERE school_id=? AND LOWER(provider_name)=LOWER(?) AND project_name="Inventory Workbook"');
            $connectionCheck->execute([$schoolId,$providerName]);$connectivityExists=(bool)$connectionCheck->fetchColumn();
        }
        if ($preview['connectivity'] && ($overwriteExisting || !$connectivityExists)) {
            $c = $preview['connectivity'];
            $pdo->prepare(dbUpsertSql($pdo,'school_internet_connections',
                ['school_id','provider_name','project_name','access_status','monthly_cost','account_number','plan_description','min_speed_mbps','max_speed_mbps','subscription_type','connection_type','contract_start','contract_end','purpose','funding_source','access_points','classrooms_covered','download_speed_mbps','upload_speed_mbps','ping_ms','signal_quality','service_rating','source_file'],
                ['school_id','provider_name','project_name'],
                ['monthly_cost','account_number','plan_description','min_speed_mbps','max_speed_mbps','subscription_type','connection_type','contract_start','contract_end','purpose','funding_source','access_points','classrooms_covered','download_speed_mbps','upload_speed_mbps','ping_ms','signal_quality','service_rating','source_file'],
                ['access_status'=>'NULL','updated_at'=>'CURRENT_TIMESTAMP']
            ))->execute([$schoolId,$providerName,'Inventory Workbook',null,$c['monthly_cost'],$c['account_number'],$c['plan_description'],$c['min_speed_mbps'],$c['max_speed_mbps'],$c['subscription_type'],$c['connection_type'],$c['contract_start'],$c['contract_end'],$c['purpose'],$c['funding_source'],$c['access_points'],$c['classrooms_covered'],$c['download_speed_mbps']??0,$c['upload_speed_mbps']??0,$c['ping_ms']??0,$c['signal_quality']??'',$c['service_rating']??'',$sourceFile]);
        }
        $selectReceipt=$pdo->prepare('SELECT id FROM receipts WHERE school_id=? AND program_year=? AND LOWER(TRIM(package_type))=LOWER(TRIM(?))');
        $insertReceipt=$pdo->prepare('INSERT INTO receipts (school_id,program_year,date_received,package_type,quantity,funding_source,status,functionality_status,remarks) VALUES (?,?,?,?,?,?,?,?,?)');
        $updateReceipt=$pdo->prepare('UPDATE receipts SET date_received=?,quantity=?,funding_source=?,status="Received",functionality_status=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
        $receiptIds=[];$packagesAdded=0;$packagesUpdated=0;$packagesSkipped=0;
        foreach($preview['packages'] as $key=>$package){
            $remarks='Automatically extracted from DCP PSF ICT Inventory workbook. Source package name: '.$package['source_name'].'. '.$package['asset_count'].' serialized items linked.';
            $selectReceipt->execute([$schoolId,$package['program_year'],$package['package_type']]);$receiptId=$selectReceipt->fetchColumn();
            if($receiptId===false){
                $insertReceipt->execute([$schoolId,$package['program_year'],$package['date_received'],$package['package_type'],$package['quantity'],$package['funding_source']??('DCP '.$package['program_year']),'Received',$package['functionality_status'],$remarks]);
                $receiptId=$pdo->lastInsertId();$packagesAdded++;
            }elseif($overwriteExisting){
                $updateReceipt->execute([$package['date_received'],$package['quantity'],$package['funding_source']??('DCP '.$package['program_year']),$package['functionality_status'],$remarks,$receiptId]);$packagesUpdated++;
            }else{
                $packagesSkipped++;
            }
            $receiptIds[$key]=(int)$receiptId;
        }
        $findAsset=$pdo->prepare('SELECT id,property_no FROM receipt_assets WHERE school_id=? AND ((?<>"" AND LOWER(TRIM(property_no))=LOWER(TRIM(?))) OR (?<>"" AND LOWER(TRIM(serial_no))=LOWER(TRIM(?))) OR (?="" AND ?="" AND inventory_source_row=?)) ORDER BY CASE WHEN ?<>"" AND LOWER(TRIM(serial_no))=LOWER(TRIM(?)) THEN 0 ELSE 1 END,id LIMIT 1');
        $findAssetConflict=$pdo->prepare('SELECT id,property_no,serial_no FROM receipt_assets WHERE id<>? AND ((school_id=? AND ?<>"" AND LOWER(TRIM(property_no))=LOWER(TRIM(?))) OR (?<>"" AND LOWER(TRIM(serial_no))=LOWER(TRIM(?)))) LIMIT 1'); // serials unique across schools
        $insertAsset=$pdo->prepare('INSERT INTO receipt_assets (receipt_id,school_id,inventory_source_row,property_no,serial_no,item_type,brand,model,specifications,acquisition_cost,received_date,warranty_end,current_location,accountable_officer,end_user,supplier,condition_status,disposition_status,remarks) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $updateAsset=$pdo->prepare('UPDATE receipt_assets SET receipt_id=?,inventory_source_row=?,property_no=?,serial_no=?,item_type=?,brand=?,model=?,specifications=?,acquisition_cost=?,received_date=?,warranty_end=?,current_location=?,accountable_officer=?,end_user=?,supplier=?,condition_status=?,disposition_status=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
        $assetsAdded=0;$assetsUpdated=0;$assetsSkipped=0;$assetConflicts=[];
        foreach($preview['assets'] as $asset){
            $matchSerial=inventoryMatchableSerial((string)$asset['serial_no']);
            $matchProperty=inventoryMatchableProperty((string)$asset['property_no']);
            $findAsset->execute([$schoolId,$matchProperty,$matchProperty,$matchSerial,$matchSerial,$matchProperty,$matchSerial,$asset['source_row'],$matchSerial,$matchSerial]);$existingAsset=$findAsset->fetch();
            $assetId=$existingAsset?(int)$existingAsset['id']:false;
            $propertyNo=$matchProperty;
            if($propertyNo===''){
                $existingProperty=$existingAsset?inventoryMatchableProperty((string)$existingAsset['property_no']):'';
                $propertyNo=$existingProperty!==''?$existingProperty:inventoryGeneratedPropertyNumber($pdo,$schoolId,(string)$s['school_id'],(int)$preview['packages'][$asset['group_key']]['program_year']);
            }
            $findAssetConflict->execute([$assetId===false?0:(int)$assetId,$schoolId,$propertyNo,$propertyNo,$matchSerial,$matchSerial]);
            $conflictingAsset=$findAssetConflict->fetch();
            if($conflictingAsset){
                $assetsSkipped++;
                $assetConflicts[]='Equipment row '.(int)$asset['source_row'].' conflicts with existing asset #'.(int)$conflictingAsset['id'].' (property '.((string)$conflictingAsset['property_no']?:'none').', serial '.((string)$conflictingAsset['serial_no']?:'none').')';
                continue;
            }
            $storedSerial=trim((string)$asset['serial_no']);$assetRemarks=(string)$asset['remarks'];
            if($storedSerial!==''&&$matchSerial===''){$assetRemarks=trim($assetRemarks.' Source serial entry: '.$storedSerial.'.');$storedSerial='';} // placeholder like "N/A" would collide with the all-schools serial UNIQUE index
            $values=[$receiptIds[$asset['group_key']],$schoolId,$asset['source_row'],$propertyNo,$storedSerial,$asset['item_type'],$asset['brand'],$asset['model'],$asset['specifications'],$asset['acquisition_cost'],$asset['received_date'],$asset['warranty_end'],$asset['current_location'],$asset['accountable_officer'],$asset['end_user'],$asset['supplier'],$asset['condition_status'],$asset['disposition_status'],$assetRemarks];
            if($assetId===false){$insertAsset->execute($values);$assetsAdded++;}
            elseif($overwriteExisting){$updateAsset->execute(array_merge([$values[0]],array_slice($values,2),[(int)$assetId]));$assetsUpdated++;}
            else{$assetsSkipped++;}
        }
        $findPersonnel=$pdo->prepare('SELECT id FROM school_personnel WHERE school_id=? AND ((?<>"" AND employee_id=?) OR (?="" AND full_name=?)) LIMIT 1');
        $insertPersonnel=$pdo->prepare('INSERT INTO school_personnel (school_id,employee_id,last_name,first_name,middle_name,suffix,full_name,position,is_oic,oic_office,mobile_1,mobile_2,deped_email,personal_email,date_hired,fund_source,inactive,separation_date,separation_cause,transferred_from,transferred_to) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $updatePersonnel=$pdo->prepare('UPDATE school_personnel SET school_id=?,employee_id=?,last_name=?,first_name=?,middle_name=?,suffix=?,full_name=?,position=?,is_oic=?,oic_office=?,mobile_1=?,mobile_2=?,deped_email=?,personal_email=?,date_hired=?,fund_source=?,inactive=?,separation_date=?,separation_cause=?,transferred_from=?,transferred_to=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
        $personnelAdded=0;$personnelUpdated=0;$personnelSkipped=0;$personnelTransferred=0;$invalidPersonnelTransfers=[];
        foreach($preview['personnel']??[] as $person){
            $personSchoolId=$schoolId;$transferredFrom=trim((string)$person['transferred_from']);$transferredTo=trim((string)$person['transferred_to']);
            $isTransfer=false;
            if($transferredTo!==''){
                $destination=personnelTransferSchool($pdo,$transferredTo);
                if($destination&&(int)$destination['id']!==$schoolId){$personSchoolId=(int)$destination['id'];$isTransfer=true;if($transferredFrom===''){$transferredFrom=(string)$s['school_id'];}$personnelTransferred++;}
                elseif(!$destination){$invalidPersonnelTransfers[]=$person['full_name'].' → '.$transferredTo;}
            }
            if($isTransfer){$findPersonnel->execute([$schoolId,$person['employee_id'],$person['employee_id'],$person['employee_id'],$person['full_name']]);$personId=$findPersonnel->fetchColumn();}
            else{$personId=false;}
            if($personId===false){$findPersonnel->execute([$personSchoolId,$person['employee_id'],$person['employee_id'],$person['employee_id'],$person['full_name']]);$personId=$findPersonnel->fetchColumn();}
            $values=[$person['employee_id'],$person['last_name'],$person['first_name'],$person['middle_name'],$person['suffix'],$person['full_name'],$person['position'],$person['is_oic'],$person['oic_office'],$person['mobile_1'],$person['mobile_2'],$person['deped_email'],$person['personal_email'],$person['date_hired'],$person['fund_source'],$person['inactive'],$person['separation_date'],$person['separation_cause'],$transferredFrom,$transferredTo];
            if($personId===false){$insertPersonnel->execute(array_merge([$personSchoolId],$values));$personnelAdded++;}
            elseif($overwriteExisting||$isTransfer){$updatePersonnel->execute(array_merge([$personSchoolId],$values,[(int)$personId]));$personnelUpdated++;}
            else{$personnelSkipped++;}
        }
        $pdo->prepare('UPDATE schools SET inventory_uploaded_at=?,inventory_source_file=?,inventory_file_hash=? WHERE id=?')->execute([date('Y-m-d'),$sourceFile,(string)($preview['file_hash']??''),$schoolId]);
        $pdo->prepare('INSERT INTO inventory_upload_log (school_id,source_file,file_hash) VALUES (?,?,?)')->execute([$schoolId,$sourceFile,(string)($preview['file_hash']??'')]);
        $pdo->commit();
        return compact('schoolId','coordinateNotice','packagesAdded','packagesUpdated','packagesSkipped','assetsAdded','assetsUpdated','assetsSkipped','assetConflicts','personnelAdded','personnelUpdated','personnelSkipped','personnelTransferred','invalidPersonnelTransfers');
    } catch(Throwable $error) {
        if($pdo->inTransaction()){$pdo->rollBack();}
        throw $error;
    }
}
