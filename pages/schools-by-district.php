<?php
$sbdArea = trim((string)($_GET['area'] ?? ''));
$sbdAreas = $pdo->query('SELECT DISTINCT TRIM(area) FROM schools WHERE TRIM(COALESCE(area,""))<>""')->fetchAll(PDO::FETCH_COLUMN);
natcasesort($sbdAreas);
if (!in_array($sbdArea, $sbdAreas, true)) { $sbdArea = ''; }
$sbdGroups = groupSchoolsByDistrict(schoolsByDistrictRows($pdo, $sbdArea));
$sbdElementary = array_sum(array_column($sbdGroups, 'elementary'));
$sbdSecondary = array_sum(array_column($sbdGroups, 'secondary'));
$sbdExport = static fn(array $extra = []): string => e('index.php?' . http_build_query(['action' => 'export_schools_by_district'] + array_filter($extra, static fn($v) => $v !== '')));
?>
<section class="cards sbd-cards">
  <article class="card"><span>Districts</span><strong><?= number_format(count($sbdGroups)) ?></strong><small><?= $sbdArea !== '' ? 'in Area ' . e($sbdArea) : 'across all areas' ?></small></article>
  <article class="card"><span>Schools</span><strong><?= number_format($sbdElementary + $sbdSecondary) ?></strong><small>listed below</small></article>
  <article class="card"><span>Elementary</span><strong><?= number_format($sbdElementary) ?></strong><small>schools</small></article>
  <article class="card"><span>Secondary</span><strong><?= number_format($sbdSecondary) ?></strong><small>schools</small></article>
</section>

<section class="panel sbd">
  <div class="panel-head">
    <div><h2>Schools by district</h2><p class="subtitle">Click a district to see its schools, or search for a school.</p></div>
    <a class="btn" href="<?= $sbdExport(['area' => $sbdArea]) ?>"><span class="button-icon-symbol" aria-hidden="true">download</span>Download <?= $sbdArea !== '' ? 'Area ' . e($sbdArea) : 'all areas' ?> (Excel)</a>
  </div>
  <nav class="sbd-areas" aria-label="Filter by area">
    <a href="index.php?page=schools-by-district" <?= $sbdArea === '' ? 'class="active" aria-current="page"' : '' ?>>All areas</a>
    <?php foreach ($sbdAreas as $area): ?><a href="index.php?page=schools-by-district&amp;area=<?= urlencode($area) ?>" <?= $area === $sbdArea ? 'class="active" aria-current="page"' : '' ?>>Area <?= e($area) ?></a><?php endforeach; ?>
  </nav>
  <div class="sbd-tools">
    <input type="search" id="sbd-search" placeholder="Search school, ID, district, municipality or barangay" aria-label="Search schools" autocomplete="off">
    <button class="btn secondary" type="button" id="sbd-toggle">Open all</button>
  </div>
  <p class="subtitle" id="sbd-status" role="status"></p>

  <?php $sbdLastArea = null; foreach ($sbdGroups as $group): $count = count($group['schools']); ?>
    <?php if ($group['area'] !== $sbdLastArea): $sbdLastArea = $group['area']; ?><h3 class="sbd-area" data-area="<?= e($group['area']) ?>"><?= $group['area'] !== '' ? 'Area ' . e($group['area']) : 'No area' ?></h3><?php endif; ?>
    <details class="sbd-district" data-area="<?= e($group['area']) ?>" data-name="<?= e(mb_strtolower($group['district'])) ?>">
      <summary><strong><?= e($group['district']) ?></strong><span class="sbd-count"><?= $count ?> <?= $count === 1 ? 'school' : 'schools' ?></span><small><?= $group['elementary'] ?> elementary · <?= $group['secondary'] ?> secondary</small></summary>
      <div class="sbd-body">
        <table><thead><tr><th>No.</th><th>School ID</th><th>School</th><th>Level / Offering</th><th>Municipality</th><th>Barangay</th></tr></thead><tbody>
        <?php foreach ($group['schools'] as $i => $school): ?><tr><td><?= $i + 1 ?></td><td><?= e($school['school_id']) ?></td><td><a href="index.php?page=school-profile&amp;id=<?= (int)$school['id'] ?>"><?= e($school['school_name']) ?></a></td><td><?= e($school['school_level']) ?><?= $school['curricular_offering'] !== $school['school_level'] ? ' · ' . e($school['curricular_offering']) : '' ?></td><td><?= e($school['municipality']) ?: '—' ?></td><td><?= e($school['barangay']) ?: '—' ?></td></tr>
        <?php endforeach; ?></tbody></table>
        <?php if ($group['district'] !== 'No district assigned'): ?><a class="btn secondary small" href="<?= $sbdExport(['area' => $group['area'], 'district' => $group['district']]) ?>">Download <?= e($group['district']) ?> (Excel)</a><?php endif; ?>
      </div>
    </details>
  <?php endforeach; ?>
  <?php if (!$sbdGroups): ?><div class="empty">No schools are recorded yet.</div><?php endif; ?>
</section>
<script>
(() => {
  const search = document.getElementById('sbd-search'), toggle = document.getElementById('sbd-toggle'), status = document.getElementById('sbd-status');
  const districts = [...document.querySelectorAll('.sbd-district')].map(el => ({
    el, name: el.dataset.name, rows: [...el.querySelectorAll('tbody tr')].map(row => ({row, text: row.textContent.toLowerCase()}))
  }));
  const headings = [...document.querySelectorAll('.sbd-area')];
  const label = () => { toggle.textContent = districts.some(d => !d.el.hidden && !d.el.open) ? 'Open all' : 'Close all'; };
  const apply = () => {
    const q = search.value.trim().toLowerCase();
    let schools = 0, shown = 0;
    districts.forEach(d => {
      const whole = q !== '' && d.name.includes(q);
      let hits = 0;
      d.rows.forEach(r => { const ok = !q || whole || r.text.includes(q); r.row.hidden = !ok; if (ok) hits++; });
      d.el.hidden = hits === 0; d.el.open = q !== '' && hits > 0;
      schools += hits; if (hits) shown++;
    });
    headings.forEach(h => { h.hidden = !districts.some(d => !d.el.hidden && d.el.dataset.area === h.dataset.area); });
    status.textContent = !q ? '' : schools ? `${schools} school${schools === 1 ? '' : 's'} found in ${shown} district${shown === 1 ? '' : 's'}` : 'No schools match your search.';
    label();
  };
  let timer;
  search.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(apply, 120); });
  toggle.addEventListener('click', () => { const open = toggle.textContent === 'Open all'; districts.forEach(d => { if (!d.el.hidden) d.el.open = open; }); label(); });
  districts.forEach(d => d.el.addEventListener('toggle', label));
})();
</script>
