<?php
$selectedArea=trim((string)($_GET['area']??''));
$uploadStatus=trim((string)($_GET['status']??''));
if(!in_array($uploadStatus,['','uploaded','pending'],true)){$uploadStatus='';}
$areaRows=$pdo->query('SELECT area,COUNT(*) total_schools,SUM(CASE WHEN inventory_uploaded_at IS NOT NULL THEN 1 ELSE 0 END) uploaded_schools,MAX(inventory_uploaded_at) latest_upload FROM schools WHERE TRIM(area)<>"" GROUP BY area ORDER BY (area+0),area')->fetchAll();
$knownAreas=array_map(static fn(array $row):string=>(string)$row['area'],$areaRows);
if($selectedArea!==''&&!in_array($selectedArea,$knownAreas,true)){$selectedArea='';}
$divisionTotal=array_sum(array_map(static fn(array $row):int=>(int)$row['total_schools'],$areaRows));
$divisionUploaded=array_sum(array_map(static fn(array $row):int=>(int)$row['uploaded_schools'],$areaRows));
$divisionPercent=$divisionTotal?round($divisionUploaded/$divisionTotal*100,1):0;
$progressTone=static fn(float $percent):string=>$percent>=100?'complete':($percent>=75?'high':($percent>=50?'mid':($percent>=25?'developing':'low')));
$divisionTone=$progressTone((float)$divisionPercent);
$districtRows=[];$areaSchools=[];
if($selectedArea!==''){
  $districtStmt=$pdo->prepare('SELECT district,COUNT(*) total_schools,SUM(CASE WHEN inventory_uploaded_at IS NOT NULL THEN 1 ELSE 0 END) uploaded_schools,MAX(inventory_uploaded_at) latest_upload FROM schools WHERE area=? GROUP BY district ORDER BY district');
  $districtStmt->execute([$selectedArea]);$districtRows=$districtStmt->fetchAll();
  $schoolWhere=['area=?'];$schoolParams=[$selectedArea];
  if($uploadStatus==='uploaded'){$schoolWhere[]='inventory_uploaded_at IS NOT NULL';}
  if($uploadStatus==='pending'){$schoolWhere[]='inventory_uploaded_at IS NULL';}
  $schoolStmt=$pdo->prepare('SELECT id,school_id,school_name,district,school_level,inventory_uploaded_at,inventory_source_file FROM schools WHERE '.implode(' AND ',$schoolWhere).' ORDER BY district,school_name');
  $schoolStmt->execute($schoolParams);$areaSchools=$schoolStmt->fetchAll();
}
?>

<section class="area-upload-hero progress-tone <?= e($divisionTone) ?>">
  <div><span class="area-eyebrow">Division monitoring</span><h2>Inventory workbook participation</h2><p>Track submission progress across <?= number_format(count($areaRows)) ?> areas and identify where follow-up is needed.</p></div>
  <div class="area-hero-progress"><strong><?= e((string)$divisionPercent) ?>%</strong><span>division completion</span></div>
</section>

<section class="area-kpi-grid">
  <div class="area-kpi total"><span>Registered schools</span><strong><?= number_format($divisionTotal) ?></strong><small>complete registry population</small></div>
  <div class="area-kpi uploaded"><span>Excel uploaded</span><strong><?= number_format($divisionUploaded) ?></strong><small><?= e((string)$divisionPercent) ?>% of all schools</small></div>
  <div class="area-kpi pending"><span>Still pending</span><strong><?= number_format(max(0,$divisionTotal-$divisionUploaded)) ?></strong><small><?= e((string)round(100-$divisionPercent,1)) ?>% require follow-up</small></div>
  <div class="area-kpi areas"><span>Areas monitored</span><strong><?= number_format(count($areaRows)) ?></strong><small>click an area for details</small></div>
</section>

<section class="area-chart-grid">
  <article class="area-chart-panel">
    <div class="area-chart-heading"><div><span>Area comparison</span><h2>Excel upload completion</h2></div><small>Percentage of registered schools</small></div>
    <div class="area-bar-chart" role="img" aria-label="Excel upload completion percentage by area">
      <?php foreach($areaRows as $area): $chartTotal=(int)$area['total_schools'];$chartUploaded=(int)$area['uploaded_schools'];$chartPercent=$chartTotal?round($chartUploaded/$chartTotal*100,1):0;$chartTone=$progressTone((float)$chartPercent); ?>
      <a class="area-chart-row progress-tone <?= e($chartTone) ?>" href="index.php?page=area-upload-progress&amp;area=<?= rawurlencode((string)$area['area']) ?>">
        <strong>Area <?= e((string)$area['area']) ?></strong><div class="area-chart-track"><i style="width:<?= min(100,$chartPercent) ?>%"></i></div><b><?= e((string)$chartPercent) ?>%</b><small><?= number_format($chartUploaded) ?>/<?= number_format($chartTotal) ?></small>
      </a>
      <?php endforeach; ?>
    </div>
    <div class="area-chart-axis"><span>0%</span><span>25%</span><span>50%</span><span>75%</span><span>100%</span></div>
  </article>
  <article class="area-chart-panel area-donut-panel progress-tone <?= e($divisionTone) ?>">
    <div class="area-chart-heading"><div><span>Division status</span><h2>Uploaded vs pending</h2></div></div>
    <div class="area-donut-layout">
      <div class="area-donut" style="--angle:<?= number_format(min(100,$divisionPercent)*3.6,2,'.','') ?>deg" aria-label="<?= e((string)$divisionPercent) ?> percent complete"><div><strong><?= e((string)$divisionPercent) ?>%</strong><span>complete</span></div></div>
      <div class="area-chart-legend"><div><i class="uploaded"></i><span>Uploaded<strong><?= number_format($divisionUploaded) ?></strong></span></div><div><i class="pending"></i><span>Pending<strong><?= number_format(max(0,$divisionTotal-$divisionUploaded)) ?></strong></span></div><?php if($divisionUploaded<(int)ceil($divisionTotal*.5)): ?><div class="area-target-note"><strong><?= number_format(max(0,(int)ceil($divisionTotal*.5)-$divisionUploaded)) ?></strong><span>more uploads to reach 50%</span></div><?php endif; ?></div>
    </div>
  </article>
</section>

<div class="area-section-heading"><div><span>Area overview</span><h2>Select an area to inspect its schools</h2></div><small>Updated from recorded inventory workbook uploads</small></div>

<section class="area-progress-grid">
<?php foreach($areaRows as $area): $total=(int)$area['total_schools'];$uploaded=(int)$area['uploaded_schools'];$pending=$total-$uploaded;$percent=$total?round($uploaded/$total*100,1):0;$areaTone=$progressTone((float)$percent); ?>
  <a class="area-progress-card progress-tone <?= e($areaTone) ?> <?= $selectedArea===(string)$area['area']?'active':'' ?>" href="index.php?page=area-upload-progress&amp;area=<?= rawurlencode((string)$area['area']) ?>">
    <div class="area-progress-head"><strong>Area <?= e((string)$area['area']) ?></strong><b><?= e((string)$percent) ?>%</b></div>
    <div class="upload-progress-track"><i style="width:<?= min(100,$percent) ?>%"></i></div>
    <div class="area-progress-stats"><span><strong><?= number_format($uploaded) ?></strong><small>uploaded</small></span><span><strong><?= number_format($pending) ?></strong><small>pending</small></span><span><strong><?= number_format($total) ?></strong><small>total</small></span></div>
    <small><?= $area['latest_upload']?'Latest upload '.e(date('M j, Y',strtotime($area['latest_upload']))):'No uploads recorded' ?></small>
  </a>
<?php endforeach; ?>
</section>

<?php if($selectedArea!==''): ?>
<section class="panel">
  <div class="panel-head"><div><h2>Area <?= e($selectedArea) ?> district progress</h2><p class="subtitle">Upload completion grouped by district.</p></div><a class="btn secondary small" href="index.php?page=area-upload-progress">View all areas</a></div>
  <div class="table-wrap"><table><thead><tr><th>District</th><th>Uploaded</th><th>Pending</th><th>Total Schools</th><th>Completion</th><th>Latest Upload</th></tr></thead><tbody><?php foreach($districtRows as $district): $total=(int)$district['total_schools'];$uploaded=(int)$district['uploaded_schools'];$percent=$total?round($uploaded/$total*100,1):0; ?><tr><td class="school-name"><?= e($district['district']?:'Not assigned') ?></td><td><?= number_format($uploaded) ?></td><td><?= number_format($total-$uploaded) ?></td><td><?= number_format($total) ?></td><td data-sort-value="<?= e((string)$percent) ?>"><strong><?= e((string)$percent) ?>%</strong><div class="upload-progress-track compact"><i style="width:<?= min(100,$percent) ?>%"></i></div></td><td><?= $district['latest_upload']?e(date('M j, Y g:i A',strtotime($district['latest_upload']))):'No uploads' ?></td></tr><?php endforeach; ?></tbody></table></div>
</section>

<section class="panel">
  <div class="panel-head"><div><h2>Area <?= e($selectedArea) ?> schools</h2><p class="subtitle"><?= number_format(count($areaSchools)) ?> school<?= count($areaSchools)===1?'':'s' ?> under the selected status.</p></div><form method="get" class="actions"><input type="hidden" name="page" value="area-upload-progress"><input type="hidden" name="area" value="<?= e($selectedArea) ?>"><select name="status" onchange="this.form.submit()"><option value="">All upload statuses</option><option value="uploaded" <?= $uploadStatus==='uploaded'?'selected':'' ?>>Uploaded</option><option value="pending" <?= $uploadStatus==='pending'?'selected':'' ?>>Pending upload</option></select></form></div>
  <div class="table-wrap"><table><thead><tr><th>School ID</th><th>School</th><th>District</th><th>Level</th></tr></thead><tbody><?php foreach($areaSchools as $school): ?><tr><td><?= e($school['school_id']) ?></td><td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= (int)$school['id'] ?>"><?= e($school['school_name']) ?></a></td><td><?= e($school['district']) ?></td><td><?= e($school['school_level']) ?></td></tr><?php endforeach; ?><?php if(!$areaSchools): ?><tr><td colspan="4" class="empty">No schools match this status.</td></tr><?php endif; ?></tbody></table></div>
</section>
<?php endif; ?>
