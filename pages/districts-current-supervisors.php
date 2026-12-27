<?php
require_once __DIR__.'/../includes/district-psds.php';

$divisionOverview = db()->query("SELECT COUNT(*) AS schools, COUNT(DISTINCT NULLIF(LOWER(TRIM(district)), '')) AS districts, COUNT(DISTINCT NULLIF(TRIM(area), '')) AS areas, SUM(CASE WHEN COALESCE(TRIM(area), '') = '' OR COALESCE(TRIM(district), '') = '' THEN 1 ELSE 0 END) AS unassigned FROM schools")->fetch(PDO::FETCH_ASSOC);
$areaOverview = db()->query("SELECT TRIM(area) AS area, COUNT(*) AS schools, COUNT(DISTINCT NULLIF(LOWER(TRIM(district)), '')) AS districts FROM schools WHERE area IS NOT NULL AND TRIM(area) <> '' GROUP BY TRIM(area) ORDER BY TRIM(area)")->fetchAll(PDO::FETCH_ASSOC);
usort($areaOverview, static fn(array $a, array $b): int => strnatcasecmp((string)$a['area'], (string)$b['area']));

$areaRows = array_map(static fn(array $row): string => (string)$row['area'], $areaOverview);

$selectedArea = trim((string) ($_GET['area'] ?? ''));
if ($selectedArea === '' || !in_array($selectedArea, $areaRows, true)) {
    $selectedArea = (string) ($areaRows[0] ?? '');
}

$districts = [];
if ($selectedArea !== '') {
    $stmt = db()->prepare(
        "SELECT
            MIN(TRIM(s.district)) AS district,
            COUNT(*) AS total_schools,
            SUM(CASE WHEN LOWER(COALESCE(s.school_level, '')) = 'elementary' THEN 1 ELSE 0 END) AS elementary_schools,
            SUM(CASE WHEN LOWER(COALESCE(s.school_level, '')) = 'secondary' THEN 1 ELSE 0 END) AS secondary_schools,
            COALESCE(SUM(s.teacher_count), 0) AS teacher_count,
            SUM(CASE WHEN s.inventory_uploaded_at IS NOT NULL THEN 1 ELSE 0 END) AS inventory_uploaded
         FROM schools s
         WHERE TRIM(s.area) = ?
           AND s.district IS NOT NULL
           AND TRIM(s.district) <> ''
         GROUP BY LOWER(TRIM(s.district))
         ORDER BY MIN(TRIM(s.district))"
    );
    $stmt->execute([$selectedArea]);
    $districts = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$districtPsds = [];
if ($selectedArea !== '') {
    $psdsQuery = db()->prepare('SELECT p.employee_id,p.full_name,p.deped_email,p.mobile_1,s.school_name,s.district
        FROM school_personnel p JOIN schools s ON s.id=p.school_id
        WHERE TRIM(s.area)=? AND p.inactive=0
        AND (LOWER(TRIM(p.position)) LIKE "%public schools district supervisor%" OR LOWER(TRIM(p.position))="psds")
        ORDER BY s.district,p.full_name');
    $psdsQuery->execute([$selectedArea]);
    foreach ($psdsQuery->fetchAll(PDO::FETCH_ASSOC) as $person) {
        $person = properPersonnel($person);
        $districtKey = strtolower(trim((string)$person['district']));
        $personKey = trim((string)$person['employee_id']) ?: strtolower(trim((string)$person['full_name']));
        if (!isset($districtPsds[$districtKey][$personKey]) || stripos((string)$person['school_name'], 'central') !== false) {
            $districtPsds[$districtKey][$personKey] = $person;
        }
    }
}
$totals = [
    'schools' => 0,
    'elementary' => 0,
    'secondary' => 0,
    'teachers' => 0,
];
$largestSchoolCount = 1;
foreach ($districts as $district) {
    $totals['schools'] += (int) $district['total_schools'];
    $totals['elementary'] += (int) $district['elementary_schools'];
    $totals['secondary'] += (int) $district['secondary_schools'];
    $totals['teachers'] += (int) $district['teacher_count'];
    $largestSchoolCount = max(
        $largestSchoolCount,
        (int) $district['elementary_schools'],
        (int) $district['secondary_schools']
    );
}
?>

<section class="panel">
    <div class="panel-head">
        <div><h2>Division district dashboard</h2><p class="subtitle">Division totals remain visible regardless of the selected area.</p></div>
        <a class="btn" href="index.php?action=export_school_list">All Areas - Excel Report</a>
    </div>
    <div class="cards">
        <article class="card"><span>Total Districts</span><strong><?= number_format((int)$divisionOverview['districts']) ?></strong><small>distinct district names across the division</small></article>
        <article class="card"><span>Total Areas</span><strong><?= number_format((int)$divisionOverview['areas']) ?></strong><small>with registered schools</small></article>
        <article class="card"><span>Total Schools</span><strong><?= number_format((int)$divisionOverview['schools']) ?></strong><small>included in the all-areas report</small></article>
        <article class="card"><span>Missing Area / District</span><strong><?= number_format((int)$divisionOverview['unassigned']) ?></strong><small>schools needing classification; included in the full report</small></article>
    </div>
</section>
<section class="panel">
    <div class="panel-head"><div><h2>District totals per area</h2><p class="subtitle">Excel reports include all matching schools, sorted by area, district, and school name.</p></div></div>
    <div class="table-wrap"><table>
        <thead><tr><th>Area</th><th>Districts</th><th>Schools</th><th>Directory &amp; Reports</th></tr></thead><tbody>
        <?php foreach ($areaOverview as $overview): ?>
            <tr>
                <td><strong>Area <?= e((string)$overview['area']) ?></strong><?= (string)$overview['area'] === $selectedArea ? ' (Selected)' : '' ?></td>
                <td><?= number_format((int)$overview['districts']) ?></td><td><?= number_format((int)$overview['schools']) ?></td>
                <td><div class="actions">
                    <a class="btn secondary small" href="index.php?page=districts-by-area&amp;area=<?= urlencode((string)$overview['area']) ?>">View Districts</a>
                    <a class="btn secondary small" href="index.php?action=export_school_list&amp;area=<?= urlencode((string)$overview['area']) ?>">Download Area Excel</a>
                </div></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$areaOverview): ?><tr><td colspan="4" class="empty">No areas have been assigned yet.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
    <p class="subtitle">Blank district names are excluded. A district name recorded in multiple areas counts once division-wide and once in each applicable area.</p>
</section>

<section class="panel">
    <div class="panel-head">
        <div>
            <h2>Choose an area</h2>
            <p class="subtitle">The district list and totals update for the selected area.</p>
        </div>
    </div>
    <form method="get" action="index.php" class="filters">
        <input type="hidden" name="page" value="districts-by-area">
        <label>Area
            <select name="area" onchange="this.form.submit()">
                <?php foreach ($areaRows as $area): ?>
                    <option value="<?= e($area) ?>" <?= $area === $selectedArea ? 'selected' : '' ?>>Area <?= e($area) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="btn" type="submit">View Area</button>
        <?php if ($selectedArea !== ''): ?><a class="btn secondary" href="index.php?action=export_school_list&amp;area=<?= urlencode($selectedArea) ?>">Download Selected Area Excel</a><?php endif; ?>
    </form>
</section>

<section class="cards">
    <article class="card">
        <span>Selected Area</span>
        <strong><?= $selectedArea !== '' ? 'Area ' . e($selectedArea) : 'No area' ?></strong>
        <small>current directory view</small>
    </article>
    <article class="card">
        <span>Districts</span>
        <strong><?= number_format(count($districts)) ?></strong>
        <small>under this area</small>
    </article>
    <article class="card">
        <span>Elementary Schools</span>
        <strong><?= number_format($totals['elementary']) ?></strong>
        <small>across the whole selected area</small>
    </article>
    <article class="card">
        <span>High Schools</span>
        <strong><?= number_format($totals['secondary']) ?></strong>
        <small><?= number_format($totals['schools']) ?> schools with an assigned district</small>
    </article>
</section>

<?php if ($districts): ?>
<section class="panel">
    <div class="panel-head">
        <div>
            <h2>Elementary and high schools by district</h2>
            <p class="subtitle">Compare the number of schools at each level throughout Area <?= e($selectedArea) ?>.</p>
        </div>
        <div class="level-legend" aria-label="Chart legend">
            <span><i class="level-dot elementary"></i>Elementary</span>
            <span><i class="level-dot high-school"></i>High School</span>
        </div>
    </div>
    <div class="district-level-grid">
        <?php foreach ($districts as $district):
            $elementaryCount = (int) $district['elementary_schools'];
            $highSchoolCount = (int) $district['secondary_schools'];
        ?>
            <article class="district-level-card">
                <div class="district-level-title">
                    <strong><?= e($district['district']) ?></strong>
                    <span><?= number_format((int) $district['total_schools']) ?> total</span>
                </div>
                <div class="level-bar-row">
                    <span>Elementary</span>
                    <div class="level-bar-track"><i class="level-bar elementary" style="width: <?= number_format(($elementaryCount / $largestSchoolCount) * 100, 2, '.', '') ?>%"></i></div>
                    <strong><?= number_format($elementaryCount) ?></strong>
                </div>
                <div class="level-bar-row">
                    <span>High School</span>
                    <div class="level-bar-track"><i class="level-bar high-school" style="width: <?= number_format(($highSchoolCount / $largestSchoolCount) * 100, 2, '.', '') ?>%"></i></div>
                    <strong><?= number_format($highSchoolCount) ?></strong>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<section class="panel">
    <div class="panel-head">
        <div>
            <h2>Districts under <?= $selectedArea !== '' ? 'Area ' . e($selectedArea) : 'the selected area' ?></h2>
            <p>Select a district to open its schools in the School Registry.</p>
            <p class="muted">Current PSDS roster · Database-backed · Version 2026-10-31-B</p>
        </div>
    </div>

    <?php if (!$districts): ?>
        <div class="empty">No districts are recorded for this area.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>District</th>
                        <th>PSDS</th>
                        <th>Total Schools</th>
                        <th>Elementary</th>
                        <th>High Schools</th>
                        <th>Teachers</th>
                        
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($districts as $district): ?>
                        <tr>
                            <td><strong><?= e($district['district']) ?></strong></td>
                            <td>
                                <?php $currentPsds=currentDistrictPsds((string)$district['district']); ?><strong><?= e($currentPsds ?: ($currentPsds === '' ? 'Not designated in current roster' : 'District requires roster mapping')) ?></strong>
                            </td>
                            <td><?= number_format((int) $district['total_schools']) ?></td>
                            <td><?= number_format((int) $district['elementary_schools']) ?></td>
                            <td><?= number_format((int) $district['secondary_schools']) ?></td>
                            <td><?= number_format((int) $district['teacher_count']) ?></td>
                            
                            <td>
                                <a class="btn secondary small" href="index.php?page=schools&amp;area=<?= urlencode($selectedArea) ?>&amp;district=<?= urlencode((string) $district['district']) ?>">View Schools</a>
                                <a class="btn secondary small" href="index.php?action=export_school_list&amp;area=<?= urlencode($selectedArea) ?>&amp;district=<?= urlencode((string)$district['district']) ?>">Download District Excel</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
