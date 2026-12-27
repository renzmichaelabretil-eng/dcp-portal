<?php
$packageOptions=$pdo->query(
    'SELECT package_type,COUNT(DISTINCT school_id) recipient_schools,COUNT(*) receipt_entries,COALESCE(SUM(quantity),0) total_quantity,
            MIN(program_year) first_year,MAX(program_year) latest_year
     FROM receipts
     WHERE TRIM(COALESCE(package_type,""))<>"" AND UPPER(TRIM(package_type))<>"NONE"
     GROUP BY package_type ORDER BY recipient_schools DESC,package_type'
)->fetchAll();
$selectedPackage=trim((string)($_GET['package']??''));
if($selectedPackage===''&&$packageOptions){$selectedPackage=(string)$packageOptions[0]['package_type'];}
$recipientQ=trim((string)($_GET['q']??''));
$recipientYear=filter_input(INPUT_GET,'year',FILTER_VALIDATE_INT)?:0;
$recipientArea=trim((string)($_GET['area']??''));
$recipientDistrict=trim((string)($_GET['district']??''));
$recipientLevel=trim((string)($_GET['level']??''));
if(!in_array($recipientLevel,['','Elementary','Secondary'],true)){$recipientLevel='';}
$recipientYears=[];
if($selectedPackage!==''){
    $yearStmt=$pdo->prepare('SELECT DISTINCT program_year FROM receipts WHERE LOWER(TRIM(package_type))=LOWER(TRIM(?)) ORDER BY program_year DESC');
    $yearStmt->execute([$selectedPackage]);$recipientYears=$yearStmt->fetchAll(PDO::FETCH_COLUMN);
}
$recipientAreas=$pdo->query('SELECT DISTINCT area FROM schools WHERE TRIM(area)<>"" ORDER BY (area+0),area')->fetchAll(PDO::FETCH_COLUMN);
$recipientDistricts=$pdo->query('SELECT DISTINCT district FROM schools WHERE TRIM(district)<>"" ORDER BY district')->fetchAll(PDO::FETCH_COLUMN);
$recipientFilters=['package'=>$selectedPackage,'q'=>$recipientQ,'year'=>$recipientYear,'area'=>$recipientArea,'district'=>$recipientDistrict,'level'=>$recipientLevel];
$recipientRows=packageRecipientRows($pdo,$recipientFilters);
$recipientSchools=count($recipientRows);
$recipientEntries=array_sum(array_column($recipientRows,'receipt_entries'));
$recipientQuantity=array_sum(array_column($recipientRows,'total_quantity'));
$coveredYears=[];$coveredDistricts=[];$coveredAreas=[];
foreach($recipientRows as $school){
    foreach(array_filter(array_map('trim',explode(',',$school['years_text']))) as $year){if($year!=='Not recorded'){$coveredYears[$year]=true;}}
    if(trim((string)$school['district'])!==''){$coveredDistricts[$school['district']]=true;}
    if(trim((string)$school['area'])!==''){$coveredAreas[$school['area']]=true;}
}
$exportUrl='index.php?'.http_build_query(array_merge(['action'=>'export_package_recipients'],$recipientFilters));
?>

<section class="panel">
  <div class="panel-head">
    <div><h2>Choose a package</h2><p class="subtitle">Select one package to see its recipient schools. Each school appears once, with all matching receipt years combined.</p></div>
    <?php if($selectedPackage!==''): ?><div class="actions"><a class="btn" href="index.php?page=allocation-planner&amp;package=<?= urlencode($selectedPackage) ?>"><span class="button-icon-symbol" aria-hidden="true">event_note</span>Plan Next Batch</a><a class="btn secondary" href="<?= e($exportUrl) ?>"><span class="button-icon-symbol" aria-hidden="true">download</span>Generate Recipient Excel</a></div><?php endif; ?>
  </div>
  <form class="filters package-recipient-filters" method="get">
    <input type="hidden" name="page" value="package-recipients">
    <select required name="package"><option value="">Select package</option><?php foreach($packageOptions as $option): ?><option value="<?= e($option['package_type']) ?>" <?= $selectedPackage===$option['package_type']?'selected':'' ?>><?= e($option['package_type']) ?> · <?= number_format((int)$option['recipient_schools']) ?> schools</option><?php endforeach; ?></select>
    <input name="q" value="<?= e($recipientQ) ?>" placeholder="Search school name or School ID">
    <select name="year"><option value="">All received years</option><?php foreach($recipientYears as $year): ?><option value="<?= e((string)$year) ?>" <?= $recipientYear===(int)$year?'selected':'' ?>><?= e(packageYear($year)) ?></option><?php endforeach; ?></select>
    <select name="area"><option value="">All areas</option><?php foreach($recipientAreas as $area): ?><option value="<?= e($area) ?>" <?= $recipientArea===$area?'selected':'' ?>>Area <?= e($area) ?></option><?php endforeach; ?></select>
    <select name="district"><option value="">All districts</option><?php foreach($recipientDistricts as $district): ?><option value="<?= e($district) ?>" <?= $recipientDistrict===$district?'selected':'' ?>><?= e($district) ?></option><?php endforeach; ?></select>
    <select name="level"><option value="">Elementary &amp; Secondary</option><option value="Elementary" <?= $recipientLevel==='Elementary'?'selected':'' ?>>Elementary</option><option value="Secondary" <?= $recipientLevel==='Secondary'?'selected':'' ?>>Secondary</option></select>
    <div class="actions"><button class="btn" type="submit">Show Recipients</button><a class="btn secondary" href="index.php?page=package-recipients">Clear Filters</a></div>
  </form>
</section>

<?php if($selectedPackage!==''): ?>
<div class="cards package-recipient-summary">
  <div class="card"><span>Selected Package</span><strong class="package-recipient-name"><?= e($selectedPackage) ?></strong><small><?= $recipientYear?(packageYear($recipientYear)==='Not recorded'?'year not recorded':$recipientYear.' recipients'):'all recorded years' ?></small></div>
  <div class="card"><span>Recipient Schools</span><strong><?= number_format($recipientSchools) ?></strong><small>unique schools in current filters</small></div>
  <div class="card"><span>Receipt Entries</span><strong><?= number_format($recipientEntries) ?></strong><small>matching delivery records</small></div>
  <div class="card"><span>Total Package Quantity</span><strong><?= number_format($recipientQuantity) ?></strong><small>sum of recorded quantities</small></div>
  <div class="card"><span>Coverage Reach</span><strong><?= number_format(count($coveredDistricts)) ?></strong><small>districts · <?= number_format(count($coveredAreas)) ?> areas · <?= number_format(count($coveredYears)) ?> years</small></div>
</div>

<section class="panel">
  <div class="panel-head"><div><h2>Recipient school list</h2><p class="subtitle"><?= e($selectedPackage) ?><?= $recipientYear?' · '.(packageYear($recipientYear)==='Not recorded'?'Year not recorded':$recipientYear):'' ?></p></div><span class="summary-chip"><strong><?= number_format($recipientSchools) ?></strong> schools</span></div>
  <div id="recipient-list" class="table-wrap"><table data-no-pagination><?php $pagedRows=pagedList($recipientRows,['Area'=>'area','District'=>'district','School ID'=>'school_code','Recipient School'=>'school_name','Level / Offering'=>static fn($s)=>$s['school_level'].' '.$s['curricular_offering'],'Year(s) Received'=>'years_text','Receipt Entries'=>'receipt_entries','Total Qty'=>'total_quantity','Latest Status'=>'latest_status','Action'=>null],'schools','recipient-list'); ?><thead><tr><?= $pagedRows['head'] ?></tr></thead><tbody>
  <?php foreach($pagedRows['rows'] as $school): ?>
    <tr>
      <td><?= e($school['area']!==''?'Area '.$school['area']:'—') ?></td>
      <td><?= e($school['district']?:'Not recorded') ?></td>
      <td><strong><?= e($school['school_code']) ?></strong></td>
      <td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= $school['school_db_id'] ?>"><?= e($school['school_name']) ?></a><div class="muted"><?= e($school['funding_text']) ?></div></td>
      <td><strong><?= e($school['school_level']) ?></strong><div class="muted"><?= e($school['curricular_offering']) ?></div></td>
      <td><strong><?= e($school['years_text']) ?></strong><div class="muted"><?= e(packageDate($school['latest_date'])) ?></div></td>
      <td><?= number_format((int)$school['receipt_entries']) ?></td>
      <td><strong><?= number_format((int)$school['total_quantity']) ?></strong></td>
      <td><span class="badge <?= statusClass($school['latest_status']) ?>"><?= e($school['latest_status']) ?></span><div class="muted"><?= e($school['latest_functionality']) ?></div></td>
      <td><a class="btn secondary small" href="index.php?page=school-profile&amp;id=<?= $school['school_db_id'] ?>">View School</a></td>
    </tr>
  <?php endforeach; ?>
  <?php if(!$recipientRows): ?><tr><td colspan="10" class="empty">No recipient schools match the selected package and filters.</td></tr><?php endif; ?>
  </tbody></table></div>
<?= $pagedRows['foot'] ?>
</section>
<?php else: ?>
<section class="panel"><div class="empty">No package records are available yet.</div></section>
<?php endif; ?>
