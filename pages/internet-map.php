<?php
$internetRecords = internetMapRecords($pdo);
$internetDistricts = internetMapDistricts($internetRecords);
$internetAreas = array_values(array_unique(array_filter(array_column($internetRecords, 'area'), 'strlen')));
natsort($internetAreas);
$internetDistrictNames = $internetDistricts;
usort($internetDistrictNames, static fn(array $a, array $b): int => strnatcasecmp($a['district'], $b['district']));
$internetNoGps = count(array_filter($internetRecords, static fn(array $r): bool => $r['lat'] === null));
$internetJson = json_encode(['schools' => $internetRecords, 'bands' => INTERNET_SPEED_BANDS], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
?>
<section class="panel internet-map" id="internet-map">
  <div class="internet-map-tools">
    <div class="internet-map-switch" role="group" aria-label="What the map shows">
      <button type="button" data-view="speed" aria-pressed="true">Internet speed</button>
      <button type="button" data-view="status" aria-pressed="false">Schools with internet</button>
    </div>
    <label><span>Area</span><select id="internet-area"><option value="">All areas</option><?php foreach ($internetAreas as $area): ?><option value="<?= e($area) ?>">Area <?= e($area) ?></option><?php endforeach; ?></select></label>
    <label><span>District</span><select id="internet-district"><option value="">All districts</option><?php foreach ($internetDistrictNames as $district): if ($district['district'] === '') { continue; } ?><option value="<?= e($district['district']) ?>" data-area="<?= e($district['area']) ?>"><?= e($district['district']) ?></option><?php endforeach; ?></select></label>
    <button type="button" class="button secondary" id="internet-reset" hidden>Show all districts</button>
  </div>
  <div class="summary-strip" id="internet-summary" aria-live="polite"></div>
  <div class="internet-map-legend" id="internet-legend"></div>
  <div class="internet-map-body">
  <div class="internet-map-frame"><p class="internet-map-hint" id="internet-hint"></p><div id="internet-map-canvas" role="region" aria-label="Map of school internet. The table below lists the same results by district."></div></div>
  <aside class="internet-map-rank" aria-labelledby="internet-rank-title"><h2 id="internet-rank-title"></h2><ol id="internet-rank"></ol></aside>
  </div>
  <p class="internet-map-note"><span id="internet-note"></span><?php if ($internetNoGps): ?> <a href="index.php?page=data-quality&amp;type=coordinates"><?= number_format($internetNoGps) ?> schools are not on the map</a> because their GPS is missing or wrong. They are still counted in the totals and the table.<?php endif; ?></p>
</section>
<section class="panel">
  <div class="panel-head"><div><h2>Districts, slowest first</h2><p class="subtitle">Typical speed is the middle measured download speed of the tested schools. Choose a district to see it on the map.</p></div></div>
  <div class="table-wrap"><table class="internet-district-table" data-no-pagination><thead><tr><th>District</th><th>Area</th><th>Schools</th><th>Speed tested</th><th>Typical speed</th><th>Under 10 Mbps</th><th>Underserved</th><th>No internet recorded</th></tr></thead><tbody>
  <?php foreach ($internetDistricts as $row): ?><tr data-area="<?= e($row['area']) ?>" data-district="<?= e($row['district']) ?>"><td><?php if ($row['district'] !== ''): ?><button type="button" class="internet-district-link"><?= e($row['district']) ?></button><?php else: ?>No district<?php endif; ?></td><td><?= e($row['area'] ?: 'Not recorded') ?></td><td><?= number_format($row['schools']) ?></td><td><?= number_format($row['tested']) ?></td><td><?= $row['median'] === null ? 'Not recorded' : number_format($row['median'], 1) . ' Mbps' ?></td><td><?= number_format($row['under10']) ?></td><td><?= number_format($row['underserved']) ?></td><td><?= number_format($row['unserved']) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
</section>
<script type="application/json" id="internet-map-data"><?= $internetJson ?></script>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script src="assets/js/internet-map.js?v=<?= dcpAssetVersion(DCP_ROOT . '/assets/js/internet-map.js') ?>"></script>
