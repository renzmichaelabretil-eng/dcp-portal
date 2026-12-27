<?php
declare(strict_types=1);
require_once __DIR__ . '/xlsx.php';

/** Every school with its district, sorted by area, district and school name. */
function schoolsByDistrictRows(PDO $pdo, string $area = '', string $district = ''): array
{
    $where = [];
    $params = [];
    if ($area !== '') { $where[] = 'TRIM(s.area)=?'; $params[] = $area; }
    if ($district !== '') { $where[] = 'LOWER(TRIM(s.district))=LOWER(?)'; $params[] = $district; }
    $stmt = $pdo->prepare('SELECT s.id,s.school_id,s.school_name,TRIM(s.area) area,TRIM(s.district) district,s.school_level,s.curricular_offering,
            d.municipality,d.barangay
        FROM schools s LEFT JOIN school_details d ON d.school_id=s.id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : ''));
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    usort($rows, static fn(array $a, array $b): int =>
        strnatcasecmp((string)$a['area'], (string)$b['area'])
        ?: strnatcasecmp((string)$a['district'], (string)$b['district'])
        ?: strnatcasecmp((string)$a['school_name'], (string)$b['school_name']));
    return $rows;
}

/** Groups the sorted rows as [['area','district','schools','elementary','secondary'], ...]. */
function groupSchoolsByDistrict(array $rows): array
{
    $groups = [];
    foreach ($rows as $row) {
        $key = strtolower($row['area'] . '|' . $row['district']);
        $groups[$key] ??= [
            'area' => (string)$row['area'],
            'district' => (string)$row['district'] !== '' ? (string)$row['district'] : 'No district assigned',
            'schools' => [], 'elementary' => 0, 'secondary' => 0,
        ];
        $groups[$key]['schools'][] = $row;
        if (strcasecmp((string)$row['school_level'], 'Secondary') === 0) { $groups[$key]['secondary']++; }
        else { $groups[$key]['elementary']++; }
    }
    return array_values($groups);
}

/** Summary sheet, one filterable list, then a print-ready sheet for each area. */
function schoolsByDistrictWorkbook(array $groups): string
{
    $areaLabel = static fn(string $area): string => $area !== '' ? 'Area ' . $area : 'No area';
    $summary = [['style' => 'header', 'cells' => ['Area', 'District', 'Elementary', 'Secondary', 'Total Schools']]];
    $list = [['style' => 'header', 'cells' => ['Area', 'District', 'No.', 'School ID', 'School Name', 'Level', 'Curricular Offering', 'Municipality', 'Barangay']]];
    $areas = [];
    $totals = [0, 0, 0];
    foreach ($groups as $group) {
        $count = count($group['schools']);
        $label = $areaLabel($group['area']);
        $summary[] = ['cells' => [$label, $group['district'], $group['elementary'], $group['secondary'], $count]];
        $totals[0] += $group['elementary']; $totals[1] += $group['secondary']; $totals[2] += $count;
        $areas[$label] ??= [];
        if ($areas[$label]) { $areas[$label][] = ['cells' => []]; }
        $areas[$label][] = ['style' => 'band', 'merge' => true, 'cells' => [
            $group['district'] . ' - ' . $count . ($count === 1 ? ' school' : ' schools')
            . ' (' . $group['elementary'] . ' elementary, ' . $group['secondary'] . ' secondary)', '', '', '', '', '', '']];
        $areas[$label][] = ['style' => 'header', 'cells' => ['No.', 'School ID', 'School Name', 'Level', 'Curricular Offering', 'Municipality', 'Barangay']];
        foreach ($group['schools'] as $index => $school) {
            $cells = [$index + 1, (string)$school['school_id'], (string)$school['school_name'], (string)$school['school_level'],
                (string)$school['curricular_offering'], (string)$school['municipality'], (string)$school['barangay']];
            $list[] = ['cells' => array_merge([$label, $group['district']], $cells)];
            $areas[$label][] = ['cells' => $cells];
        }
    }
    $last = max(2, count($summary));
    $summary[] = ['style' => 'total', 'cells' => ['Total', count($groups) . ' districts',
        ['formula' => "SUM(C2:C$last)", 'value' => $totals[0]],
        ['formula' => "SUM(D2:D$last)", 'value' => $totals[1]],
        ['formula' => "SUM(E2:E$last)", 'value' => $totals[2]]]];
    $sheets = [
        ['name' => 'Summary', 'rows' => $summary, 'widths' => [12, 26, 13, 13, 15], 'filterRows' => $last],
        ['name' => 'All Schools', 'rows' => $list, 'widths' => [10, 20, 6, 12, 52, 13, 20, 20, 42], 'filterRows' => count($list), 'landscape' => true],
    ];
    foreach ($areas as $label => $rows) {
        $sheets[] = ['name' => $label, 'rows' => $rows, 'widths' => [6, 12, 52, 13, 20, 20, 42], 'landscape' => true];
    }
    return createXlsxWorkbook($sheets);
}
