<?php
declare(strict_types=1);
require_once __DIR__ . '/coordinates.php';

/** The line in the map file that follows its data. Live school data is added just before it. */
const SCHOOL_MAP_MARKER = "\nconst $=i=>";

/** The map is kept in data/ (not in Git), so only signed-in admins can open it. */
function schoolMapFile(): string
{
    return dirname(__DIR__) . '/data/maps/leyte-school-map.html';
}

/** False when a replaced map file no longer has the place where live data is added. */
function schoolMapIsLive(string $mapHtml): bool
{
    return substr_count($mapHtml, SCHOOL_MAP_MARKER) === 1;
}

/** Current school records for the map. GPS the portal would refuse is sent as "bad", not as a point. */
function schoolMapRecords(PDO $pdo): array
{
    $rows = $pdo->query('SELECT s.id,s.school_id,s.school_name,TRIM(s.district) district,TRIM(s.area) area,s.school_level,s.curricular_offering,
            s.latitude,s.longitude,s.teacher_count,d.barangay,COALESCE(r.packages,0) packages
        FROM schools s
        LEFT JOIN school_details d ON d.school_id=s.id
        LEFT JOIN (SELECT school_id,SUM(quantity) packages FROM receipts WHERE program_year>=2015 GROUP BY school_id) r ON r.school_id=s.id
        ORDER BY s.school_name')->fetchAll(PDO::FETCH_ASSOC);
    $records = [];
    foreach ($rows as $row) {
        $latitude = $row['latitude'] === null ? null : (float)$row['latitude'];
        $longitude = $row['longitude'] === null ? null : (float)$row['longitude'];
        if ($latitude === 0.0 && $longitude === 0.0) { $latitude = $longitude = null; }
        $bad = schoolCoordinateProblem($latitude, $longitude) !== null;
        $records[] = [
            'id' => (int)$row['id'],
            'code' => (string)$row['school_id'],
            'name' => (string)$row['school_name'],
            'district' => (string)$row['district'],
            'area' => (string)$row['area'],
            'secondary' => strcasecmp((string)$row['school_level'], 'Secondary') === 0 ? 1 : 0,
            'offering' => (string)$row['curricular_offering'],
            'barangay' => (string)$row['barangay'],
            'lat' => $bad ? null : $latitude,
            'lon' => $bad ? null : $longitude,
            'bad' => $bad,
            'teachers' => $row['teacher_count'] === null ? null : (int)$row['teacher_count'],
            'packages' => (int)$row['packages'],
        ];
    }
    return $records;
}

/** The map page with current school records in place of the schools saved in the file. */
function schoolMapHtml(PDO $pdo, bool $embed): string
{
    $html = (string)file_get_contents(schoolMapFile());
    if (schoolMapIsLive($html)) {
        $json = json_encode(schoolMapRecords($pdo), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
        $script = (string)file_get_contents(dirname(__DIR__) . '/pages/school-map-live.js');
        $script .= "\n" . (string)file_get_contents(dirname(__DIR__) . '/pages/school-map-fast.js');
        $html = substr_replace($html, "\nconst LIVE=" . $json . ";\n" . $script, (int)strpos($html, SCHOOL_MAP_MARKER), 0);
    }
    $extra = $embed
        ? (string)file_get_contents(dirname(__DIR__) . '/pages/school-map-embed.html')
        : '<style>@media(max-width:760px){body{grid-template-columns:minmax(0,1fr)!important}}</style>';
    $headEnd = strpos($html, '</head>');
    return $headEnd === false ? $html : substr_replace($html, $extra, $headEnd, 0);
}
