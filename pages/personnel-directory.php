<?php
$directoryType=(string)($_GET['type']??'all');
if(!in_array($directoryType,['all','teaching','teachers','teaching-related','non-teaching','ao-ii'],true)){$directoryType='all';}
$directoryQ=trim((string)($_GET['q']??''));
$directoryArea=trim((string)($_GET['area']??''));
$directoryDistrict=trim((string)($_GET['district']??''));
$directoryLevel=trim((string)($_GET['level']??''));
$directoryOffering=trim((string)($_GET['offering']??''));
$directoryStatus=trim((string)($_GET['status']??''));
$directoryInventory=trim((string)($_GET['inventory']??''));
if(!in_array($directoryLevel,['','Elementary','Secondary'],true)){$directoryLevel='';}
if(!in_array($directoryStatus,['','active','inactive'],true)){$directoryStatus='';}
if(!in_array($directoryInventory,['','uploaded'],true)){$directoryInventory='';}
if(!array_key_exists('status',$_GET)&&in_array($directoryType,['teachers','teaching-related','non-teaching','ao-ii'],true)){$directoryStatus='active';}

$directoryAreas=$pdo->query('SELECT DISTINCT area FROM schools WHERE area<>"" ORDER BY (area+0),area')->fetchAll(PDO::FETCH_COLUMN);
$directoryDistricts=$pdo->query('SELECT DISTINCT district FROM schools WHERE TRIM(district)<>"" ORDER BY district')->fetchAll(PDO::FETCH_COLUMN);
$directoryOfferings=$pdo->query('SELECT DISTINCT curricular_offering FROM schools WHERE school_level="Secondary" AND TRIM(curricular_offering)<>"" ORDER BY curricular_offering')->fetchAll(PDO::FETCH_COLUMN);
$masterStats=$pdo->query('SELECT COUNT(*) total_records,SUM(CASE WHEN inactive=0 THEN 1 ELSE 0 END) active_records,SUM(CASE WHEN inactive=1 THEN 1 ELSE 0 END) inactive_records,COUNT(DISTINCT school_id) schools FROM school_personnel WHERE '.notPsdsSql())->fetch();

$params=[];$where=[];
if($directoryArea!==''){$where[]='s.area=?';$params[]=$directoryArea;}
if($directoryDistrict!==''){$where[]='s.district=?';$params[]=$directoryDistrict;}
if($directoryLevel!==''){$where[]='s.school_level=?';$params[]=$directoryLevel;}
if($directoryOffering!==''){$where[]='s.curricular_offering=?';$params[]=$directoryOffering;}
if($directoryInventory==='uploaded'){$where[]='s.inventory_uploaded_at IS NOT NULL';}

if($directoryType==='teaching'){
    $where[]='s.teacher_count IS NOT NULL';
    if($directoryQ!==''){$where[]='(s.school_name LIKE ? OR s.school_id LIKE ? OR s.district LIKE ?)';array_push($params,"%$directoryQ%","%$directoryQ%","%$directoryQ%");}
    $stmt=$pdo->prepare('SELECT s.id,s.school_id,s.school_name,s.area,s.district,s.school_level,s.curricular_offering,s.teacher_count,s.teacher_count_updated_at FROM schools s WHERE '.implode(' AND ',$where).' ORDER BY s.area,s.district,s.school_name');
    $stmt->execute($params);$directoryRows=$stmt->fetchAll();
    $directoryTotal=array_sum(array_map(static fn($row)=>(int)$row['teacher_count'],$directoryRows));
    $divisionTeachingTotal=(int)$pdo->query('SELECT COALESCE(SUM(teacher_count),0) FROM schools')->fetchColumn();
    $summaryWhere=['teacher_count IS NOT NULL','TRIM(district)<>""'];$summaryParams=[];
    if($directoryArea!==''){$summaryWhere[]='area=?';$summaryParams[]=$directoryArea;}
    if($directoryLevel!==''){$summaryWhere[]='school_level=?';$summaryParams[]=$directoryLevel;}
    if($directoryOffering!==''){$summaryWhere[]='curricular_offering=?';$summaryParams[]=$directoryOffering;}
    $summaryStmt=$pdo->prepare('SELECT district,COUNT(*) schools,COALESCE(SUM(teacher_count),0) teachers FROM schools WHERE '.implode(' AND ',$summaryWhere).' GROUP BY district ORDER BY district');
    $summaryStmt->execute($summaryParams);$districtTeachingSummary=$summaryStmt->fetchAll();
}else{
    $where[]=notPsdsSql('p.position');
    if($directoryStatus==='active'){$where[]='p.inactive=0';}
    if($directoryStatus==='inactive'){$where[]='p.inactive=1';}
    $teachingFilter=teachingPositionSql('p.position');
    $teachingRelatedFilter=teachingRelatedSql('p.position');
    $educationWorkforceFilter=educationWorkforceSql('p.position');
    if($directoryType==='teachers'){$where[]=$teachingFilter;}
    if($directoryType==='teaching-related'){$where[]=$teachingRelatedFilter;}
    if($directoryType==='non-teaching'){$where[]='TRIM(COALESCE(p.position,""))<>""';$where[]='NOT '.$educationWorkforceFilter;}
    if($directoryType==='ao-ii'){$where[]='(LOWER(REPLACE(REPLACE(p.position,".",""),"-"," ")) LIKE "%administrative officer ii%" OR LOWER(REPLACE(REPLACE(p.position,".",""),"-"," ")) LIKE "%ao ii%")';}
    if($directoryQ!==''){$where[]='(p.full_name LIKE ? OR p.employee_id LIKE ? OR p.position LIKE ? OR s.school_name LIKE ? OR s.school_id LIKE ? OR s.district LIKE ?)';array_push($params,"%$directoryQ%","%$directoryQ%","%$directoryQ%","%$directoryQ%","%$directoryQ%","%$directoryQ%");}
    $whereSql=$where?' WHERE '.implode(' AND ',$where):'';
    // Totals come from one aggregate query; only the current page of rows is sent to the browser.
    $statsStmt=$pdo->prepare('SELECT COUNT(*) total,COALESCE(SUM(CASE WHEN p.inactive=0 THEN 1 ELSE 0 END),0) active,COUNT(DISTINCT p.school_id) schools FROM school_personnel p JOIN schools s ON s.id=p.school_id'.$whereSql);
    $statsStmt->execute($params);$filteredStats=$statsStmt->fetch();
    $directoryTotal=(int)$filteredStats['total'];
    $filteredActive=(int)$filteredStats['active'];
    $filteredInactive=$directoryTotal-$filteredActive;
    $filteredSchools=(int)$filteredStats['schools'];
    [$directoryPageNo,$directoryPerPage,$directoryOffset,$directoryPages]=serverPagination($directoryTotal,50);
    $stmt=$pdo->prepare('SELECT p.*,s.school_name,s.school_id school_code,s.area,s.district,s.school_level,s.curricular_offering FROM school_personnel p JOIN schools s ON s.id=p.school_id'.$whereSql.' ORDER BY s.area,s.district,s.school_name,p.inactive,p.last_name,p.first_name,p.id LIMIT '.$directoryPerPage.' OFFSET '.$directoryOffset);
    $stmt->execute($params);$directoryRows=$stmt->fetchAll();
}

$directoryLabel=[
    'all'=>'Personnel Master Database',
    'teaching'=>'Teaching Personnel Totals',
    'teachers'=>'Teaching Personnel',
    'teaching-related'=>'Teaching-Related Personnel',
    'non-teaching'=>'Non-Teaching Personnel',
    'ao-ii'=>'Administrative Officer II',
][$directoryType];
$schoolReportUrl='index.php?'.http_build_query(['action'=>'export_school_list','q'=>$directoryQ,'area'=>$directoryArea,'district'=>$directoryDistrict,'level'=>$directoryLevel,'offering'=>$directoryOffering,'teacher_count'=>'recorded']);
$personnelReportUrl='index.php?'.http_build_query(['action'=>'export_personnel','type'=>$directoryType,'q'=>$directoryQ,'area'=>$directoryArea,'district'=>$directoryDistrict,'level'=>$directoryLevel,'offering'=>$directoryOffering,'status'=>$directoryStatus,'inventory'=>$directoryInventory]);
$directoryReturnUrl=currentAdminUrl();
$aoMasterlistItems=[];
if($directoryType==='ao-ii' && dbTableExists($pdo,'ao_masterlist_assignments')){
    foreach($pdo->query("SELECT personnel_id,final_item_assignment FROM ao_masterlist_assignments WHERE school_year='2026-2027'") as $assignment){
        $aoMasterlistItems[(int)$assignment['personnel_id']]=(string)$assignment['final_item_assignment'];
    }
}
?>
<section class="panel">
  <div class="panel-head">
    <div><h2><?= e($directoryLabel) ?></h2><p class="subtitle"><?= $directoryType==='teaching'?'School-level teacher totals from the first division teacher-count dataset. Open Teaching for named classroom and Master Teachers, or Teaching-Related for principals, head teachers, and school heads.':($directoryType==='teachers'&&$directoryInventory==='uploaded'?'Active named Teaching records at schools with an uploaded inventory Excel workbook.':'The centralized, editable personnel registry built from uploaded school workbooks and manual updates.') ?></p></div>
    <div class="actions">
      <?php if($directoryType==='teaching'): ?><a class="btn" href="<?= e($schoolReportUrl) ?>"><span class="button-icon-symbol" aria-hidden="true">download</span>Generate Teacher-School Excel</a><?php else: ?><a class="btn secondary" href="<?= e($personnelReportUrl) ?>"><span class="button-icon-symbol" aria-hidden="true">download</span>Export Excel</a><a class="btn" href="<?= e(withReturnUrl('index.php?page=personnel-form&return=master',$directoryReturnUrl)) ?>"><span class="button-icon-symbol" aria-hidden="true">person_add</span>Add Personnel</a><?php endif; ?>
      <a class="btn secondary" href="index.php">← Dashboard</a>
    </div>
  </div>

  <?php if($directoryType==='teaching'): ?>
    <div class="personnel-total-cards"><div class="personnel-total-card primary"><span>Division Teaching Personnel</span><strong><?= number_format($divisionTeachingTotal) ?></strong><small>all districts</small></div><div class="personnel-total-card"><span><?= $directoryDistrict!==''?'Selected District Total':'Filtered Total' ?></span><strong><?= number_format($directoryTotal) ?></strong><small><?= $directoryDistrict!==''?e($directoryDistrict):'current filters' ?></small></div><div class="personnel-total-card"><span>Schools Included</span><strong><?= number_format(count($directoryRows)) ?></strong><small>with teacher totals</small></div></div>
  <?php elseif($directoryType==='all'): ?>
    <div class="cards personnel-master-cards"><div class="card"><span>Individual Records</span><strong><?= number_format((int)$masterStats['total_records']) ?></strong><small>master personnel database</small></div><div class="card"><span>Active Personnel</span><strong><?= number_format((int)$masterStats['active_records']) ?></strong><small>active individual records</small></div><div class="card"><span>Inactive Personnel</span><strong><?= number_format((int)$masterStats['inactive_records']) ?></strong><small>retained for history</small></div><div class="card"><span>Schools with Records</span><strong><?= number_format((int)$masterStats['schools']) ?></strong><small>workbooks or manual entries</small></div></div>
    <div class="summary-strip"><span class="summary-chip"><strong><?= number_format($directoryTotal) ?></strong> matching records</span><span class="summary-chip"><strong><?= number_format($filteredActive) ?></strong> active</span><span class="summary-chip"><strong><?= number_format($filteredInactive) ?></strong> inactive</span><span class="summary-chip"><strong><?= number_format($filteredSchools) ?></strong> schools in current results</span><span class="summary-chip">Named records only; aggregate teacher counts remain under Teacher Totals.</span></div>
  <?php else: ?>
    <div class="summary-strip"><span class="summary-chip"><strong><?= number_format($directoryTotal) ?></strong> matching personnel</span><span class="summary-chip"><strong><?= number_format($filteredActive) ?></strong> active</span><span class="summary-chip"><strong><?= number_format($filteredInactive) ?></strong> inactive</span><span class="summary-chip"><strong><?= number_format($filteredSchools) ?></strong> schools</span></div>
  <?php endif; ?>

  <div class="actions personnel-tabs" style="margin:18px 0"><a class="btn <?= $directoryType==='all'?'':'secondary' ?>" href="index.php?page=personnel-directory&amp;type=all">Master Database</a><a class="btn <?= $directoryType==='teaching'?'':'secondary' ?>" href="index.php?page=personnel-directory&amp;type=teaching">Teacher Totals</a><a class="btn <?= $directoryType==='teachers'?'':'secondary' ?>" href="index.php?page=personnel-directory&amp;type=teachers">Teaching</a><a class="btn <?= $directoryType==='teaching-related'?'':'secondary' ?>" href="index.php?page=personnel-directory&amp;type=teaching-related">Teaching-Related</a><a class="btn <?= $directoryType==='non-teaching'?'':'secondary' ?>" href="index.php?page=personnel-directory&amp;type=non-teaching">Non-Teaching</a><a class="btn <?= $directoryType==='ao-ii'?'':'secondary' ?>" href="index.php?page=personnel-directory&amp;type=ao-ii">AO II</a></div>

  <form class="filters personnel-filters" method="get">
    <input type="hidden" name="page" value="personnel-directory"><input type="hidden" name="type" value="<?= e($directoryType) ?>">
    <input name="q" value="<?= e($directoryQ) ?>" placeholder="Search person, employee ID, position, school, or district">
    <select name="area"><option value="">All areas</option><?php foreach($directoryAreas as $area): ?><option value="<?= e($area) ?>" <?= $directoryArea===$area?'selected':'' ?>>Area <?= e($area) ?></option><?php endforeach; ?></select>
    <select name="district"><option value="">All districts</option><?php foreach($directoryDistricts as $district): ?><option value="<?= e($district) ?>" <?= $directoryDistrict===$district?'selected':'' ?>><?= e($district) ?></option><?php endforeach; ?></select>
    <select name="level"><option value="">Elementary &amp; Secondary</option><option value="Elementary" <?= $directoryLevel==='Elementary'?'selected':'' ?>>Elementary</option><option value="Secondary" <?= $directoryLevel==='Secondary'?'selected':'' ?>>Secondary</option></select>
    <select name="offering"><option value="">All secondary offerings</option><?php foreach($directoryOfferings as $offering): ?><option value="<?= e($offering) ?>" <?= $directoryOffering===$offering?'selected':'' ?>><?= e($offering) ?></option><?php endforeach; ?></select>
    <select name="inventory"><option value="">All schools</option><option value="uploaded" <?= $directoryInventory==='uploaded'?'selected':'' ?>>With inventory Excel upload</option></select>
    <?php if($directoryType!=='teaching'): ?><select name="status"><option value="">Active &amp; inactive</option><option value="active" <?= $directoryStatus==='active'?'selected':'' ?>>Active only</option><option value="inactive" <?= $directoryStatus==='inactive'?'selected':'' ?>>Inactive only</option></select><?php endif; ?>
    <button class="btn" type="submit">Filter</button><a class="btn secondary" href="index.php?page=personnel-directory&amp;type=<?= e($directoryType) ?>">Clear</a>
  </form>

  <?php if($directoryType==='teaching'): ?>
    <div class="district-teacher-panel"><div class="panel-head"><div><h2>Teacher totals by district</h2><p class="subtitle">Select a district below to view its schools and teacher total.</p></div><span class="summary-chip"><strong><?= number_format(count($districtTeachingSummary)) ?></strong> districts</span></div><div class="district-teacher-grid"><?php foreach($districtTeachingSummary as $districtRow): $districtUrl='index.php?'.http_build_query(['page'=>'personnel-directory','type'=>'teaching','district'=>$districtRow['district'],'area'=>$directoryArea,'level'=>$directoryLevel,'offering'=>$directoryOffering]); ?><a class="district-teacher-card <?= $directoryDistrict===$districtRow['district']?'active':'' ?>" href="<?= e($districtUrl) ?>"><span><?= e($districtRow['district']) ?></span><strong><?= number_format((int)$districtRow['teachers']) ?></strong><small><?= number_format((int)$districtRow['schools']) ?> schools</small></a><?php endforeach; ?></div></div>
    <div class="table-wrap"><table><thead><tr><th>Area</th><th>District</th><th>School ID</th><th>School</th><th>Level / Offering</th><th>Teaching Personnel</th><th>Updated</th></tr></thead><tbody><?php foreach($directoryRows as $row): ?><tr><td><?= e($row['area']) ?></td><td><?= e($row['district']) ?></td><td><?= e($row['school_id']) ?></td><td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= $row['id'] ?>"><?= e($row['school_name']) ?></a></td><td><strong><?= e($row['school_level']) ?></strong><div class="muted"><?= e($row['curricular_offering']) ?></div></td><td><strong><?= number_format((int)$row['teacher_count']) ?></strong></td><td><?= $row['teacher_count_updated_at']?e(date('M j, Y',strtotime($row['teacher_count_updated_at']))):'Not recorded' ?></td></tr><?php endforeach; ?><?php if(!$directoryRows): ?><tr><td colspan="7" class="empty">No schools match the filters.</td></tr><?php endif; ?></tbody></table></div>
  <?php else: ?>
    <div class="table-wrap"><table data-no-pagination><thead><tr><th>Personnel / Employee ID</th><th>Category / Position</th><th>School</th><th>Area / District</th><th>Contact</th><th>Employment</th><th>Updated</th><th>Action</th></tr></thead><tbody>
    <?php foreach($directoryRows as $row): $personCategory=personnelCategory($row['position']);$personCategoryClass=$personCategory==='Non-Teaching'?'pending':($personCategory==='Unclassified'?'issue':'');$normalizedPosition=normalizedPosition($row['position']);$isAo=str_contains($normalizedPosition,'administrative officer ii')||str_contains($normalizedPosition,'ao ii');
      if(!empty($aoMasterlistItems[(int)$row['id']])){$row['position'].=' · '.$aoMasterlistItems[(int)$row['id']];}
    ?>
      <tr><td><?php $copyName=personnelCopyName($row); ?><span class="personnel-name-copy"><strong><?= e($row['full_name']) ?></strong><?php if($copyName!==''): ?><button class="school-id-copy-button" type="button" data-copy="<?= e($copyName) ?>" data-copy-label="name" title="Copy name: <?= e($copyName) ?>" aria-label="Copy name <?= e($copyName) ?>"><span class="button-icon-symbol" aria-hidden="true">content_copy</span></button><?php endif; ?></span><div class="muted"><?= e($row['employee_id']?:'No employee ID') ?></div></td><td><span class="badge <?= $personCategoryClass ?>"><?= e($personCategory) ?></span><?php if($isAo): ?> <span class="badge">AO II</span><?php endif; ?><div class="muted"><?= e($row['position']?:'Position not recorded') ?><?= !empty($row['is_oic'])?' · OIC':'' ?></div></td><td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= $row['school_id'] ?>"><?= e($row['school_name']) ?></a><div class="muted"><?= e($row['school_code']) ?> · <?= e($row['school_level']) ?></div></td><td>Area <?= e($row['area']) ?><div class="muted"><?= e($row['district']) ?></div></td><td><?= e($row['deped_email']?:($row['personal_email']?:'Not recorded')) ?><div class="muted"><?= e($row['mobile_1']?:'') ?></div></td><td><span class="badge <?= (int)$row['inactive']===1?'issue':'' ?>"><?= (int)$row['inactive']===1?'Inactive':'Active' ?></span><?php if($row['date_hired']): ?><div class="muted">Hired <?= e($row['date_hired']) ?></div><?php endif; ?></td><td><?= $row['updated_at']?e(date('M j, Y',strtotime($row['updated_at']))):'Not recorded' ?></td><td><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=personnel-form&id='.(int)$row['id'].'&return=master',$directoryReturnUrl)) ?>">Edit</a></td></tr>
    <?php endforeach; ?><?php if(!$directoryRows): ?><tr><td colspan="8" class="empty">No personnel match the selected filters.</td></tr><?php endif; ?></tbody></table></div>
    <?= renderServerPagination($directoryPageNo,$directoryPerPage,$directoryPages,$directoryTotal,'personnel') ?>
  <?php endif; ?>
</section>
