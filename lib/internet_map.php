<?php
declare(strict_types=1);
require_once __DIR__ . '/coordinates.php';

/** Speed bands in Mbps: [lowest speed in the band, label]. The middle band holds about half of all tested schools. */
const INTERNET_SPEED_BANDS = [[0, 'Under 5 Mbps'], [5, '5 to 15 Mbps'], [15, '15 to 50 Mbps'], [50, '50 to 100 Mbps'], [100, '100 Mbps and up']];

/**
 * One record per school: its internet status and its fastest measured download speed.
 * Status uses the same rules as the dashboard, counting active connections only.
 */
function internetMapRecords(PDO $pdo): array
{
    $rows = $pdo->query('SELECT s.id,s.school_id,s.school_name,TRIM(s.district) district,TRIM(s.area) area,s.latitude,s.longitude,
            c.id connection_id,c.provider_name,c.connection_type,c.download_speed_mbps,
            CASE
                WHEN c.id IS NULL THEN 0
                WHEN LOWER(COALESCE(c.access_status,""))="connected" THEN 3
                WHEN LOWER(COALESCE(c.access_status,""))="underserved" THEN 2
                WHEN LOWER(COALESCE(c.access_status,""))="unserved" THEN 1
                WHEN (c.min_speed_mbps>0 AND c.download_speed_mbps>0 AND c.download_speed_mbps<c.min_speed_mbps)
                  OR LOWER(COALESCE(c.signal_quality,"")) IN ("poor","weak","very poor","no signal")
                  OR LOWER(COALESCE(c.service_rating,"")) IN ("poor","bad","very poor") THEN 2
                ELSE 3 END access_rank
        FROM schools s
        LEFT JOIN school_internet_connections c ON c.school_id=s.id AND COALESCE(NULLIF(c.connection_status,""),"Active")="Active"
        ORDER BY s.school_name,s.id')->fetchAll(PDO::FETCH_ASSOC);
    $records = [];
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        if (!isset($records[$id])) {
            $latitude = $row['latitude'] === null ? null : (float)$row['latitude'];
            $longitude = $row['longitude'] === null ? null : (float)$row['longitude'];
            if (schoolCoordinateProblem($latitude, $longitude) !== null) { $latitude = $longitude = null; }
            $records[$id] = [
                'id' => $id, 'code' => (string)$row['school_id'], 'name' => (string)$row['school_name'],
                'district' => (string)$row['district'], 'area' => (string)$row['area'],
                'lat' => $latitude, 'lon' => $longitude, 'speed' => null, 'rank' => 0, 'providers' => [],
            ];
        }
        $record = &$records[$id];
        $record['rank'] = max($record['rank'], (int)$row['access_rank']);
        $speed = (float)$row['download_speed_mbps'];
        if ($speed > 0 && $speed > (float)$record['speed']) { $record['speed'] = round($speed, 2); }
        if ($row['connection_id'] !== null) {
            $label = trim((string)$row['provider_name']) ?: 'Provider not recorded';
            if (trim((string)$row['connection_type']) !== '') { $label .= ' (' . trim((string)$row['connection_type']) . ')'; }
            if (!in_array($label, $record['providers'], true)) { $record['providers'][] = $label; }
        }
        unset($record);
    }
    return array_values($records);
}

function internetMedian(array $values): ?float
{
    if (!$values) { return null; }
    sort($values);
    $middle = intdiv(count($values), 2);
    return count($values) % 2 ? (float)$values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
}

/** District totals, slowest typical speed first. Districts without any speed test come last. */
function internetMapDistricts(array $records): array
{
    $districts = [];
    foreach ($records as $record) {
        $key = $record['area'] . '|' . $record['district'];
        $districts[$key] ??= ['area' => $record['area'], 'district' => $record['district'], 'schools' => 0, 'speeds' => [], 'under5' => 0, 'underserved' => 0, 'unserved' => 0];
        $districts[$key]['schools']++;
        if ($record['speed'] !== null) {
            $districts[$key]['speeds'][] = $record['speed'];
            if ($record['speed'] < 5) { $districts[$key]['under5']++; }
        }
        if ($record['rank'] === 2) { $districts[$key]['underserved']++; }
        if ($record['rank'] < 2) { $districts[$key]['unserved']++; }
    }
    foreach ($districts as &$district) {
        $district['tested'] = count($district['speeds']);
        $district['median'] = internetMedian($district['speeds']);
        unset($district['speeds']);
    }
    unset($district);
    usort($districts, static fn(array $a, array $b): int => [$a['median'] ?? INF, $a['district']] <=> [$b['median'] ?? INF, $b['district']]);
    return $districts;
}
