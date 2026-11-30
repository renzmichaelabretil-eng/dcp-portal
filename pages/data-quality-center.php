<?php
$qualityTypes=['overview','personnel','years','serials','unmatched','profiles','coordinates','quantities'];
$qualityType=(string)($_GET['type']??'overview');
if(!in_array($qualityType,$qualityTypes,true)){$qualityType='overview';}
$qualityQ=trim((string)($_GET['q']??''));
$qualityArea=trim((string)($_GET['area']??''));
$qualityDistrict=trim((string)($_GET['district']??''));
$qualityAreas=$pdo->query('SELECT DISTINCT area FROM schools WHERE TRIM(area)<>"" ORDER BY (area+0),area')->fetchAll(PDO::FETCH_COLUMN);
$qualityDistricts=$pdo->query('SELECT DISTINCT district FROM schools WHERE TRIM(district)<>"" ORDER BY district')->fetchAll(PDO::FETCH_COLUMN);
$schoolConditions=[];$schoolParams=[];
if($qualityQ!==''){$schoolConditions[]='(s.school_name LIKE ? OR s.school_id LIKE ? OR s.district LIKE ?)';array_push($schoolParams,"%$qualityQ%","%$qualityQ%","%$qualityQ%");}
if($qualityArea!==''){$schoolConditions[]='s.area=?';$schoolParams[]=$qualityArea;}
if($qualityDistrict!==''){$schoolConditions[]='s.district=?';$schoolParams[]=$qualityDistrict;}
$schoolClause=$schoolConditions?implode(' AND ',$schoolConditions):'1=1';

$schoolCountStmt=$pdo->prepare('SELECT COUNT(*) FROM schools s WHERE '.$schoolClause);$schoolCountStmt->execute($schoolParams);$filteredSchoolCount=(int)$schoolCountStmt->fetchColumn();

$duplicateSql='WITH personnel_match AS (
    SELECT p.*,
      CASE WHEN TRIM(COALESCE(p.employee_id,""))="" THEN 0 ELSE COALESCE(e.matches,0) END employee_matches,
      COALESCE(n.matches,0) name_matches
    FROM school_personnel p
    LEFT JOIN (SELECT LOWER(TRIM(employee_id)) match_key,COUNT(*) matches FROM school_personnel WHERE inactive=0 GROUP BY LOWER(TRIM(employee_id))) e ON e.match_key=LOWER(TRIM(p.employee_id))
    LEFT JOIN (SELECT school_id,LOWER(TRIM(full_name)) match_key,COUNT(*) matches FROM school_personnel WHERE inactive=0 GROUP BY school_id,LOWER(TRIM(full_name))) n ON n.school_id=p.school_id AND n.match_key=LOWER(TRIM(p.full_name))
    WHERE p.inactive=0
  )
  SELECT p.*,s.id school_db_id,s.school_id school_code,s.school_name,s.area,s.district
  FROM personnel_match p JOIN schools s ON s.id=p.school_id
  WHERE (p.employee_matches>1 OR p.name_matches>1) AND '.$schoolClause.' ORDER BY s.area,s.district,s.school_name,p.full_name';
$stmt=$pdo->prepare($duplicateSql);$stmt->execute($schoolParams);$duplicatePersonnel=$stmt->fetchAll();

// A repeated employee ID can be a legitimate assignment for AO IIs and OICs.
// Load every active assignment for the IDs visible in this queue so the audit can
// distinguish multi-school coverage from an actual duplicate record.
$personnelAssignments=[];
$assignmentIds=[];
foreach($duplicatePersonnel as $person){
  $employeeKey=strtolower(trim((string)$person['employee_id']));
  if($employeeKey!==''){$assignmentIds[$employeeKey]=(string)$person['employee_id'];}
}
if($assignmentIds){
  $placeholders=implode(',',array_fill(0,count($assignmentIds),'?'));
  $assignmentStmt=$pdo->prepare('SELECT p.*,s.id school_db_id,s.school_id school_code,s.school_name,s.area,s.district
    FROM school_personnel p JOIN schools s ON s.id=p.school_id
    WHERE p.inactive=0 AND LOWER(TRIM(p.employee_id)) IN ('.$placeholders.')
    ORDER BY p.full_name,s.school_name');
  $assignmentStmt->execute(array_keys($assignmentIds));
  foreach($assignmentStmt->fetchAll() as $assignment){
    $personnelAssignments[strtolower(trim((string)$assignment['employee_id']))][]=$assignment;
  }
}
$isMultiSchoolRole=static function(array $person):bool{
  $position=preg_replace('/[^A-Z0-9]+/',' ',strtoupper((string)($person['position']??'')));
  return !empty($person['is_oic']) || preg_match('/\b(?:ADMINISTRATIVE OFFICER|AO)\s*(?:II|2)\b/',$position)===1;
};
$allowedAssignmentGroups=[];$actualDuplicatePersonnel=[];
foreach($duplicatePersonnel as $person){
  $employeeKey=strtolower(trim((string)$person['employee_id']));
  $assignments=$employeeKey!==''?($personnelAssignments[$employeeKey]??[]):[];
  $schoolCounts=[];
  foreach($assignments as $assignment){$schoolCounts[(int)$assignment['school_id']]=($schoolCounts[(int)$assignment['school_id']]??0)+1;}
  $legitimateMultiSchool=count($assignments)>1 && count($schoolCounts)>1
    && max($schoolCounts)===1
    && count(array_filter($assignments,$isMultiSchoolRole))===count($assignments)
    && (int)$person['name_matches']<=1;
  if($legitimateMultiSchool){
    if(!isset($allowedAssignmentGroups[$employeeKey])){$allowedAssignmentGroups[$employeeKey]=['person'=>$person,'assignments'=>$assignments];}
  }else{$actualDuplicatePersonnel[]=$person;}
}
$duplicatePersonnel=$actualDuplicatePersonnel;

$maxValidYear=(int)date('Y');
$stmt=$pdo->prepare('SELECT r.id receipt_id,r.program_year,r.package_type,r.quantity,s.id school_db_id,s.school_id school_code,s.school_name,s.area,s.district FROM receipts r JOIN schools s ON s.id=r.school_id WHERE (r.program_year<2015 OR r.program_year>?) AND '.$schoolClause.' ORDER BY r.program_year,s.school_name');
$stmt->execute(array_merge([$maxValidYear],$schoolParams));$invalidYears=$stmt->fetchAll();

$missingSerialCondition='(TRIM(COALESCE(a.serial_no,""))="" OR LOWER(TRIM(a.serial_no)) IN ("n/a","na","none","unknown","not available","no serial","no serial number","unreadable"))';
$stmt=$pdo->prepare('SELECT a.id asset_id,a.property_no,a.serial_no,a.item_type,a.brand,a.model,r.id receipt_id,r.program_year,r.package_type,s.id school_db_id,s.school_id school_code,s.school_name,s.area,s.district FROM receipt_assets a JOIN receipts r ON r.id=a.receipt_id JOIN schools s ON s.id=a.school_id WHERE '.$missingSerialCondition.' AND '.$schoolClause.' ORDER BY s.area,s.district,s.school_name,r.program_year,a.item_type');
$stmt->execute($schoolParams);$missingSerials=$stmt->fetchAll();

$stmt=$pdo->prepare('SELECT "Package has no serialized assets" issue,"package" record_kind,r.id record_id,r.id receipt_id,r.program_year,r.package_type,NULL item_type,NULL property_no,NULL serial_no,s.id school_db_id,s.school_id school_code,s.school_name,s.area,s.district FROM receipts r JOIN schools s ON s.id=r.school_id WHERE NOT EXISTS (SELECT 1 FROM receipt_assets a WHERE a.receipt_id=r.id) AND '.$schoolClause.' ORDER BY s.area,s.district,s.school_name,r.program_year DESC,r.package_type');
$stmt->execute($schoolParams);$unmatchedRecords=$stmt->fetchAll();
$stmt=$pdo->prepare('SELECT "Asset school does not match its package school" issue,"asset" record_kind,a.id record_id,r.id receipt_id,r.program_year,r.package_type,a.item_type,a.property_no,a.serial_no,s.id school_db_id,s.school_id school_code,s.school_name,s.area,s.district FROM receipt_assets a JOIN receipts r ON r.id=a.receipt_id JOIN schools s ON s.id=a.school_id WHERE a.school_id<>r.school_id AND '.$schoolClause.' ORDER BY s.area,s.district,s.school_name,a.id');
$stmt->execute($schoolParams);$unmatchedRecords=array_merge($unmatchedRecords,$stmt->fetchAll());

$stmt=$pdo->prepare('SELECT s.id school_db_id,s.school_id school_code,s.school_name,s.area,s.district,s.inventory_uploaded_at,d.school_id detail_school_id,d.complete_address,d.school_head,d.inventory_clerk,d.network_administrator FROM schools s LEFT JOIN school_details d ON d.school_id=s.id WHERE (d.school_id IS NULL OR TRIM(COALESCE(d.complete_address,""))="" OR TRIM(COALESCE(d.school_head,""))="" OR TRIM(COALESCE(d.inventory_clerk,""))="" OR TRIM(COALESCE(d.network_administrator,""))="") AND '.$schoolClause.' ORDER BY s.area,s.district,s.school_name');
$stmt->execute($schoolParams);$incompleteProfiles=$stmt->fetchAll();
foreach($incompleteProfiles as &$school){$missing=[];if(empty($school['detail_school_id'])){$missing[]='School ICT profile';}if(trim((string)$school['complete_address'])===''){$missing[]='Complete address';}if(trim((string)$school['school_head'])===''){$missing[]='School head';}if(trim((string)$school['inventory_clerk'])===''){$missing[]='Inventory clerk';}if(trim((string)$school['network_administrator'])===''){$missing[]='Network administrator';}$school['missing_fields']=implode(', ',array_unique($missing));}unset($school);

$stmt=$pdo->prepare('SELECT s.id school_db_id,s.school_id school_code,s.school_name,s.area,s.district,s.latitude,s.longitude,s.inventory_uploaded_at FROM schools s WHERE (s.latitude IS NULL OR s.longitude IS NULL OR s.latitude=0 OR s.longitude=0) AND '.$schoolClause.' ORDER BY s.area,s.district,s.school_name');
$stmt->execute($schoolParams);$missingCoordinates=$stmt->fetchAll();

$quantitySql='WITH checked AS (
    SELECT r.id receipt_id,r.school_id,r.program_year,r.package_type,r.quantity package_quantity,
      CASE WHEN LOWER(r.package_type) LIKE "%e-learning cart%" OR LOWER(r.package_type)="elc" THEN r.quantity*47
           WHEN LOWER(r.package_type) LIKE "%laptop for teacher%" OR LOWER(r.package_type) LIKE "%l4t%" THEN r.quantity
           WHEN LOWER(r.package_type) LIKE "%smart tv%" THEN r.quantity END expected_items,
      (SELECT COUNT(*) FROM receipt_assets a WHERE a.receipt_id=r.id) uploaded_items
    FROM receipts r WHERE LOWER(r.package_type) LIKE "%e-learning cart%" OR LOWER(r.package_type)="elc"
      OR LOWER(r.package_type) LIKE "%laptop for teacher%" OR LOWER(r.package_type) LIKE "%l4t%" OR LOWER(r.package_type) LIKE "%smart tv%"
  )
  SELECT c.*,s.id school_db_id,s.school_id school_code,s.school_name,s.area,s.district
  FROM checked c JOIN schools s ON s.id=c.school_id WHERE c.expected_items<>c.uploaded_items AND '.$schoolClause.' ORDER BY s.area,s.district,s.school_name,c.program_year DESC,c.package_type';
$stmt=$pdo->prepare($quantitySql);$stmt->execute($schoolParams);$quantityConflicts=$stmt->fetchAll();

$qualityCounts=[
    'personnel'=>count($duplicatePersonnel),'years'=>count($invalidYears),'serials'=>count($missingSerials),
    'unmatched'=>count($unmatchedRecords),'profiles'=>count($incompleteProfiles),'coordinates'=>count($missingCoordinates),
    'quantities'=>count($quantityConflicts),
];
$affectedSchools=[];
foreach([$duplicatePersonnel,$invalidYears,$missingSerials,$unmatchedRecords,$incompleteProfiles,$missingCoordinates,$quantityConflicts] as $issueSet){foreach($issueSet as $issue){if(!empty($issue['school_db_id'])){$affectedSchools[(int)$issue['school_db_id']]=true;}}}
$totalOpenIssues=array_sum($qualityCounts);$affectedSchoolCount=count($affectedSchools);$qualityClearSchools=max(0,$filteredSchoolCount-$affectedSchoolCount);
$qualityLabels=[
 'personnel'=>['group_off','Duplicate Personnel','True duplicate records; valid AO II/OIC multi-school assignments are excluded'],
 'years'=>['event_busy','Invalid Years','Package years before 2015 or after the current year'],
 'serials'=>['qr_code_scanner','Missing Serials','Assets without a usable serial number or barcode'],
 'unmatched'=>['sync_problem','Unmatched Packages / Assets','Packages without serialized assets or cross-school links'],
 'profiles'=>['contact_page','Incomplete Profiles','Missing address, school head, inventory clerk, or network administrator'],
 'coordinates'=>['location_off','Missing Coordinates','Schools without a valid latitude and longitude'],
 'quantities'=>['difference','Conflicting Quantities','Package quantity does not match expected serialized items'],
];
$qualityBase=['page'=>'data-quality','q'=>$qualityQ,'area'=>$qualityArea,'district'=>$qualityDistrict];
$qualityReturnUrl=currentAdminUrl();
?>

<section class="panel">
  <div class="panel-head"><div><h2>Live data-quality audit</h2><p class="subtitle">Issues are calculated from current records and disappear automatically after correction.</p></div><span class="badge <?= $totalOpenIssues?'issue':'' ?>"><?= number_format($totalOpenIssues) ?> open issues</span></div>
  <form class="filters quality-filters" method="get"><input type="hidden" name="page" value="data-quality"><input type="hidden" name="type" value="<?= e($qualityType) ?>"><input name="q" value="<?= e($qualityQ) ?>" placeholder="Search School ID, name, or district"><select name="area"><option value="">All areas</option><?php foreach($qualityAreas as $area): ?><option value="<?= e($area) ?>" <?= $qualityArea===$area?'selected':'' ?>>Area <?= e($area) ?></option><?php endforeach; ?></select><select name="district"><option value="">All districts</option><?php foreach($qualityDistricts as $district): ?><option value="<?= e($district) ?>" <?= $qualityDistrict===$district?'selected':'' ?>><?= e($district) ?></option><?php endforeach; ?></select><button class="btn" type="submit">Recalculate</button><a class="btn secondary" href="index.php?page=data-quality">Clear</a></form>
  <div class="quality-overview"><div><span>Open Issues</span><strong><?= number_format($totalOpenIssues) ?></strong><small>records requiring review</small></div><div><span>Schools Affected</span><strong><?= number_format($affectedSchoolCount) ?></strong><small>unique schools across all queues</small></div><div><span>Quality-Clear Schools</span><strong><?= number_format($qualityClearSchools) ?></strong><small>no detected issues under current filters</small></div><div><span>Schools Checked</span><strong><?= number_format($filteredSchoolCount) ?></strong><small>registry records audited</small></div></div>
</section>

<section class="quality-grid">
<?php foreach($qualityLabels as $type=>$meta): $url='index.php?'.http_build_query(array_merge($qualityBase,['type'=>$type])); ?>
  <a class="quality-card <?= $qualityType===$type?'active':'' ?>" href="<?= e($url) ?>"><span class="quality-icon material-symbols-rounded" aria-hidden="true"><?= e($meta[0]) ?></span><div><span><?= e($meta[1]) ?></span><strong><?= number_format($qualityCounts[$type]) ?></strong><small><?= e($meta[2]) ?></small></div></a>
<?php endforeach; ?>
</section>

<?php if($qualityType==='overview'): ?>
<section class="panel"><div class="panel-head"><div><h2>Choose an issue queue</h2><p class="subtitle">Select a card above to open the complete list and its correction links. Lists are intentionally shown without pagination.</p></div></div><div class="quality-guide"><div><strong>Record-level checks</strong><span>Personnel duplicates, invalid package years, missing serial numbers, unmatched assets, and quantity conflicts.</span></div><div><strong>School-level checks</strong><span>Incomplete ICT profiles and missing map coordinates.</span></div><div><strong>Automatic resolution</strong><span>Edit the underlying record; the issue is removed the next time this page loads.</span></div></div></section>

<?php elseif($qualityType==='personnel'): ?>
<section class="panel">
  <div class="panel-head"><div><h2>Duplicate personnel requiring review</h2><p class="subtitle">Same-school repeats and repeated employee IDs that are not valid AO II/OIC multi-school assignments.</p></div><span class="summary-chip"><strong><?= number_format(count($duplicatePersonnel)) ?></strong> records</span></div>
  <div class="table-wrap"><table><thead><tr><th>Employee</th><th>Position</th><th>School</th><th>Duplicate Basis</th><th>Action</th></tr></thead><tbody>
  <?php foreach($duplicatePersonnel as $person):
    $basis=[];$employeeKey=strtolower(trim((string)$person['employee_id']));$assignments=$employeeKey!==''?($personnelAssignments[$employeeKey]??[]):[];
    if((int)$person['employee_matches']>1){$basis[]=$person['employee_matches'].' active records use employee ID '.$person['employee_id'];}
    if((int)$person['name_matches']>1){$basis[]=$person['name_matches'].' records share this name in the school';}
  ?>
    <tr><td><strong><?= e($person['full_name']) ?></strong><div class="muted"><?= e($person['employee_id']?:'No employee ID') ?></div></td><td><?= e($person['position']?:'Not recorded') ?><?= !empty($person['is_oic'])?' · OIC':'' ?></td><td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= $person['school_db_id'] ?>"><?= e($person['school_name']) ?></a><div class="muted"><?= e($person['school_code'].' · '.$person['district']) ?></div></td><td><?= e(implode('; ',$basis)) ?><?php if(count($assignments)>1): ?><details class="personnel-assignments"><summary>View all <?= count($assignments) ?> records</summary><div class="assignment-list"><?php foreach($assignments as $assignment): ?><a href="index.php?page=school-profile&amp;id=<?= (int)$assignment['school_db_id'] ?>"><strong><?= e($assignment['school_name']) ?></strong><span><?= e($assignment['school_code'].' · '.($assignment['position']?:'Position not recorded').(!empty($assignment['is_oic'])?' · OIC':'')) ?></span></a><?php endforeach; ?></div></details><?php endif; ?></td><td><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=personnel-form&id='.(int)$person['id'].'&return=master',$qualityReturnUrl)) ?>">Edit Personnel</a></td></tr>
  <?php endforeach; ?><?php if(!$duplicatePersonnel): ?><tr><td colspan="5" class="empty">No duplicate active personnel requiring correction.</td></tr><?php endif; ?>
  </tbody></table></div>
</section>

<?php if($allowedAssignmentGroups): ?>
<section class="panel">
  <div class="panel-head"><div><h2>Valid multi-school assignments</h2><p class="subtitle">AO II and OIC personnel may serve multiple schools. These are visible for monitoring but are not counted as duplicate issues.</p></div><span class="summary-chip"><strong><?= number_format(count($allowedAssignmentGroups)) ?></strong> personnel</span></div>
  <div class="table-wrap"><table><thead><tr><th>Employee</th><th>Role</th><th>Schools Assigned</th><th>Assignments</th></tr></thead><tbody>
  <?php foreach($allowedAssignmentGroups as $group): $person=$group['person'];$assignments=$group['assignments']; ?>
    <tr><td><strong><?= e($person['full_name']) ?></strong><div class="muted"><?= e($person['employee_id']) ?></div></td><td><?= e($person['position']?:'Not recorded') ?><?= !empty($person['is_oic'])?' · OIC':'' ?></td><td><strong><?= count($assignments) ?></strong> schools<div class="muted">Allowed multi-school assignment</div></td><td><details class="personnel-assignments"><summary>View assigned schools</summary><div class="assignment-list"><?php foreach($assignments as $assignment): ?><a href="index.php?page=school-profile&amp;id=<?= (int)$assignment['school_db_id'] ?>"><strong><?= e($assignment['school_name']) ?></strong><span><?= e($assignment['school_code'].' · '.$assignment['district'].' · '.($assignment['position']?:'Position not recorded').(!empty($assignment['is_oic'])?' · OIC':'')) ?></span></a><?php endforeach; ?></div></details></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
</section>
<?php endif; ?>

<?php elseif($qualityType==='years'): ?>
<section class="panel"><div class="panel-head"><div><h2>Invalid package years</h2><p class="subtitle">Valid monitoring years are 2015 through <?= $maxValidYear ?>.</p></div><span class="summary-chip"><strong><?= number_format(count($invalidYears)) ?></strong> records</span></div><div class="table-wrap"><table><thead><tr><th>Recorded Year</th><th>School</th><th>Package</th><th>Issue</th><th>Action</th></tr></thead><tbody><?php foreach($invalidYears as $receipt): ?><tr><td><strong><?= e((string)$receipt['program_year']) ?></strong></td><td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= $receipt['school_db_id'] ?>"><?= e($receipt['school_name']) ?></a><div class="muted"><?= e($receipt['school_code'].' · '.$receipt['district']) ?></div></td><td><?= e($receipt['package_type']) ?><div class="muted">Qty <?= number_format((int)$receipt['quantity']) ?></div></td><td><span class="badge issue"><?= (int)$receipt['program_year']<2015?'Before monitoring period':'After current year' ?></span></td><td><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=receipt-form&id='.(int)$receipt['receipt_id'],$qualityReturnUrl)) ?>">Edit Package</a></td></tr><?php endforeach; ?><?php if(!$invalidYears): ?><tr><td colspan="5" class="empty">No invalid package years detected.</td></tr><?php endif; ?></tbody></table></div></section>

<?php elseif($qualityType==='serials'): ?>
<section class="panel"><div class="panel-head"><div><h2>Missing serial numbers</h2><p class="subtitle">Serialized assets without a usable serial number or barcode.</p></div><span class="summary-chip"><strong><?= number_format(count($missingSerials)) ?></strong> assets</span></div><div class="table-wrap"><table><thead><tr><th>Asset</th><th>Property / Serial</th><th>School</th><th>Package</th><th>Action</th></tr></thead><tbody><?php foreach($missingSerials as $asset): ?><tr><td><strong><?= e($asset['item_type']) ?></strong><div class="muted"><?= e(trim($asset['brand'].' '.$asset['model'])?:'Brand/model not recorded') ?></div></td><td><?= e($asset['property_no']?:'No property number') ?><div class="muted">Serial: <?= e($asset['serial_no']?:'Missing') ?></div></td><td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= $asset['school_db_id'] ?>"><?= e($asset['school_name']) ?></a><div class="muted"><?= e($asset['school_code'].' · '.$asset['district']) ?></div></td><td><?= e($asset['package_type']) ?><div class="muted"><?= e((string)$asset['program_year']) ?></div></td><td><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=asset-form&id='.(int)$asset['asset_id'],$qualityReturnUrl)) ?>">Add Serial</a></td></tr><?php endforeach; ?><?php if(!$missingSerials): ?><tr><td colspan="5" class="empty">All recorded assets have usable serial numbers.</td></tr><?php endif; ?></tbody></table></div></section>

<?php elseif($qualityType==='unmatched'): ?>
<section class="panel"><div class="panel-head"><div><h2>Unmatched packages and assets</h2><p class="subtitle">Package receipts without serialized items, plus any asset linked across different schools.</p></div><span class="summary-chip"><strong><?= number_format(count($unmatchedRecords)) ?></strong> records</span></div><div class="table-wrap"><table><thead><tr><th>Issue</th><th>School</th><th>Package</th><th>Asset Identifier</th><th>Action</th></tr></thead><tbody><?php foreach($unmatchedRecords as $record): $unmatchedActionUrl=$record['record_kind']==='asset'?withReturnUrl('index.php?page=asset-form&id='.(int)$record['record_id'],$qualityReturnUrl):withReturnUrl('index.php?page=asset-bulk-upload&receipt_id='.(int)$record['receipt_id'],$qualityReturnUrl); ?><tr><td><span class="badge issue"><?= e($record['issue']) ?></span></td><td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= $record['school_db_id'] ?>"><?= e($record['school_name']) ?></a><div class="muted"><?= e($record['school_code'].' · '.$record['district']) ?></div></td><td><?= e($record['package_type']) ?><div class="muted"><?= e((string)$record['program_year']) ?></div></td><td><?= $record['record_kind']==='asset'?e(($record['property_no']?:'No property').' · '.($record['serial_no']?:'No serial')):'No serialized assets uploaded' ?></td><td><a class="btn secondary small" href="<?= e($unmatchedActionUrl) ?>"><?= $record['record_kind']==='asset'?'Edit Asset':'Upload Assets' ?></a></td></tr><?php endforeach; ?><?php if(!$unmatchedRecords): ?><tr><td colspan="5" class="empty">All packages and assets are correctly linked.</td></tr><?php endif; ?></tbody></table></div></section>

<?php elseif($qualityType==='profiles'): ?>
<section class="panel"><div class="panel-head"><div><h2>Incomplete school ICT profiles</h2><p class="subtitle">Schools missing key profile fields extracted from the inventory workbook or entered manually.</p></div><span class="summary-chip"><strong><?= number_format(count($incompleteProfiles)) ?></strong> schools</span></div><div class="table-wrap"><table><thead><tr><th>School</th><th>Area / District</th><th>Missing Fields</th><th>Action</th></tr></thead><tbody><?php foreach($incompleteProfiles as $school): ?><tr><td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= $school['school_db_id'] ?>"><?= e($school['school_name']) ?></a><div class="muted"><?= e($school['school_code']) ?></div></td><td>Area <?= e($school['area']) ?><div class="muted"><?= e($school['district']) ?></div></td><td><?= e($school['missing_fields']) ?></td><td><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=school-form&id='.(int)$school['school_db_id'],$qualityReturnUrl)) ?>">Edit School Profile</a></td></tr><?php endforeach; ?><?php if(!$incompleteProfiles): ?><tr><td colspan="4" class="empty">All school ICT profiles are complete.</td></tr><?php endif; ?></tbody></table></div></section>

<?php elseif($qualityType==='coordinates'): ?>
<section class="panel"><div class="panel-head"><div><h2>Missing school coordinates</h2><p class="subtitle">Schools requiring a valid map pin, latitude, and longitude.</p></div><span class="summary-chip"><strong><?= number_format(count($missingCoordinates)) ?></strong> schools</span></div><div class="table-wrap"><table><thead><tr><th>School</th><th>Area / District</th><th>Current Coordinates</th><th>Action</th></tr></thead><tbody><?php foreach($missingCoordinates as $school): ?><tr><td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= $school['school_db_id'] ?>"><?= e($school['school_name']) ?></a><div class="muted"><?= e($school['school_code']) ?></div></td><td>Area <?= e($school['area']) ?><div class="muted"><?= e($school['district']) ?></div></td><td><?= e(($school['latitude']??'Not recorded').', '.($school['longitude']??'Not recorded')) ?></td><td><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=school-form&id='.(int)$school['school_db_id'],$qualityReturnUrl)) ?>">Pin on Map</a></td></tr><?php endforeach; ?><?php if(!$missingCoordinates): ?><tr><td colspan="4" class="empty">All schools have valid coordinates.</td></tr><?php endif; ?></tbody></table></div></section>

<?php elseif($qualityType==='quantities'): ?>
<section class="panel"><div class="panel-head"><div><h2>Conflicting package quantities</h2><p class="subtitle">Expected serialized-item counts compared with assets currently uploaded under the package.</p></div><div class="actions"><span class="summary-chip"><strong><?= number_format(count($quantityConflicts)) ?></strong> packages</span><a class="btn secondary small" href="index.php?page=inventory-mismatches">Open Reconciliation View</a></div></div><div class="table-wrap"><table><thead><tr><th>School</th><th>Package / Year</th><th>Package Qty</th><th>Expected Items</th><th>Uploaded Items</th><th>Difference</th><th>Actions</th></tr></thead><tbody><?php foreach($quantityConflicts as $record): $difference=(int)$record['uploaded_items']-(int)$record['expected_items']; ?><tr><td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= $record['school_db_id'] ?>"><?= e($record['school_name']) ?></a><div class="muted"><?= e($record['school_code'].' · '.$record['district']) ?></div></td><td><?= e($record['package_type']) ?><div class="muted"><?= e((string)$record['program_year']) ?></div></td><td><?= number_format((int)$record['package_quantity']) ?></td><td><strong><?= number_format((int)$record['expected_items']) ?></strong></td><td><strong><?= number_format((int)$record['uploaded_items']) ?></strong></td><td><span class="badge issue"><?= $difference>0?'+':'' ?><?= number_format($difference) ?></span></td><td><div class="actions"><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=asset-bulk-upload&receipt_id='.(int)$record['receipt_id'],$qualityReturnUrl)) ?>">Upload Items</a><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=receipt-form&id='.(int)$record['receipt_id'],$qualityReturnUrl)) ?>">Edit Package</a></div></td></tr><?php endforeach; ?><?php if(!$quantityConflicts): ?><tr><td colspan="7" class="empty">No package quantity conflicts detected.</td></tr><?php endif; ?></tbody></table></div></section>
<?php endif; ?>
