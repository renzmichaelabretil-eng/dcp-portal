<?php
$viewPlanId=filter_input(INPUT_GET,'plan_id',FILTER_VALIDATE_INT)?:0;
$viewPlan=null;$viewPlanItems=[];$viewPlanFilters=[];
if($viewPlanId){
    $planStmt=$pdo->prepare('SELECT ap.*,(SELECT COUNT(*) FROM allocation_plan_schools aps WHERE aps.plan_id=ap.id) selected_schools FROM allocation_plans ap WHERE ap.id=?');
    $planStmt->execute([$viewPlanId]);$viewPlan=$planStmt->fetch();
    if($viewPlan){
        $viewPlanFilters=json_decode((string)($viewPlan['filters_json']??''),true)?:[];
        $itemStmt=$pdo->prepare('SELECT aps.*,s.school_id school_code,s.school_name,s.area,s.district,s.school_level,s.curricular_offering FROM allocation_plan_schools aps JOIN schools s ON s.id=aps.school_id WHERE aps.plan_id=? ORDER BY aps.recommendation_rank,s.school_name');
        $itemStmt->execute([$viewPlanId]);$viewPlanItems=$itemStmt->fetchAll();
    }
}
$allocationPackages=$pdo->query('SELECT package_type,COUNT(DISTINCT school_id) recipient_schools FROM receipts WHERE TRIM(COALESCE(package_type,""))<>"" AND UPPER(TRIM(package_type))<>"NONE" GROUP BY package_type ORDER BY recipient_schools DESC,package_type')->fetchAll();
$allocationPackage=trim((string)($_GET['package']??($viewPlan['package_type']??($allocationPackages[0]['package_type']??''))));
$allocationYear=filter_input(INPUT_GET,'target_year',FILTER_VALIDATE_INT)?:((int)($viewPlan['target_year']??date('Y')));
$allocationYear=max(2015,min((int)date('Y')+5,$allocationYear));
$allocationBatchSize=filter_input(INPUT_GET,'batch_size',FILTER_VALIDATE_INT)?:((int)($viewPlan['batch_size']??50));
$allocationBatchSize=max(1,min(500,$allocationBatchSize));
$allocationQ=trim((string)($_GET['q']??($viewPlanFilters['q']??'')));
$allocationArea=trim((string)($_GET['area']??($viewPlanFilters['area']??'')));
$allocationDistrict=trim((string)($_GET['district']??($viewPlanFilters['district']??'')));
$allocationLevel=trim((string)($_GET['level']??($viewPlanFilters['level']??'')));
$allocationOffering=trim((string)($_GET['offering']??($viewPlanFilters['offering']??'')));
if(!in_array($allocationLevel,['','Elementary','Secondary'],true)){$allocationLevel='';}
$allocationAreas=$pdo->query('SELECT DISTINCT area FROM schools WHERE TRIM(area)<>"" ORDER BY (area+0),area')->fetchAll(PDO::FETCH_COLUMN);
$allocationDistricts=$pdo->query('SELECT DISTINCT district FROM schools WHERE TRIM(district)<>"" ORDER BY district')->fetchAll(PDO::FETCH_COLUMN);
$allocationOfferings=$pdo->query('SELECT DISTINCT curricular_offering FROM schools WHERE school_level="Secondary" AND TRIM(curricular_offering)<>"" ORDER BY curricular_offering')->fetchAll(PDO::FETCH_COLUMN);
$allocationFilters=['package'=>$allocationPackage,'target_year'=>$allocationYear,'q'=>$allocationQ,'area'=>$allocationArea,'district'=>$allocationDistrict,'level'=>$allocationLevel,'offering'=>$allocationOffering];
$allocationCandidates=allocationCandidateRows($pdo,$allocationFilters,true);
$recommendedCount=min($allocationBatchSize,count($allocationCandidates));
$neverSelectedCount=count(array_filter($allocationCandidates,static fn(array $school):bool=>(int)$school['same_entries']===0));
$noHistoryCount=count(array_filter($allocationCandidates,static fn(array $school):bool=>(int)$school['all_entries']===0));
$veryHighCount=count(array_filter($allocationCandidates,static fn(array $school):bool=>(float)$school['priority_score']>=80));
$activePlannedCount=0;
if($allocationPackage!==''){
    $plannedStmt=$pdo->prepare('SELECT COUNT(DISTINCT aps.school_id) FROM allocation_plan_schools aps JOIN allocation_plans ap ON ap.id=aps.plan_id WHERE LOWER(TRIM(ap.package_type))=LOWER(TRIM(?)) AND ap.target_year=? AND ap.status IN ("Draft","Approved","Completed")');
    $plannedStmt->execute([$allocationPackage,$allocationYear]);$activePlannedCount=(int)$plannedStmt->fetchColumn();
}
$savedPlans=$pdo->query('SELECT ap.*,(SELECT COUNT(*) FROM allocation_plan_schools aps WHERE aps.plan_id=ap.id) selected_schools FROM allocation_plans ap ORDER BY ap.created_at DESC,ap.id DESC LIMIT 12')->fetchAll();
$defaultBatchName='Next '.$allocationPackage.' Batch '.$allocationYear;
?>

<?php if($viewPlan): ?>
<section class="panel allocation-saved-plan">
  <div class="panel-head">
    <div><h2><?= e($viewPlan['batch_name']) ?></h2><p class="subtitle"><?= e($viewPlan['package_type']) ?> · target year <?= e((string)$viewPlan['target_year']) ?> · saved <?= e(date('M j, Y g:i A',strtotime($viewPlan['created_at']))) ?></p></div>
    <div class="actions"><span class="badge <?= $viewPlan['status']==='Cancelled'?'issue':($viewPlan['status']==='Draft'?'pending':'') ?>"><?= e($viewPlan['status']) ?></span><a class="btn" href="index.php?action=export_allocation_plan&amp;id=<?= $viewPlan['id'] ?>"><span class="button-icon-symbol" aria-hidden="true">download</span>Export Allocation Excel</a></div>
  </div>
  <div class="summary-strip"><span class="summary-chip"><strong><?= number_format((int)$viewPlan['selected_schools']) ?></strong> selected schools</span><span class="summary-chip"><strong><?= number_format((int)$viewPlan['batch_size']) ?></strong> target batch size</span><span class="summary-chip">Created by <?= e($viewPlan['created_by']?:'admin') ?></span><?php if(trim((string)$viewPlan['notes'])!==''): ?><span class="summary-chip"><?= e($viewPlan['notes']) ?></span><?php endif; ?></div>
  <form class="actions allocation-status-form" method="post"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="update_allocation_plan_status"><input type="hidden" name="plan_id" value="<?= $viewPlan['id'] ?>"><select name="plan_status"><?php foreach(['Draft','Approved','Completed','Cancelled'] as $status): ?><option <?= $viewPlan['status']===$status?'selected':'' ?>><?= e($status) ?></option><?php endforeach; ?></select><button class="btn secondary" type="submit">Update Plan Status</button></form>
  <div class="table-wrap" style="margin-top:16px"><table><thead><tr><th>Rank</th><th>Score</th><th>School</th><th>Area / District</th><th>Level</th><th>Recommendation Basis</th></tr></thead><tbody><?php foreach($viewPlanItems as $school): ?><tr><td><strong>#<?= number_format((int)$school['recommendation_rank']) ?></strong></td><td><span class="allocation-score"><?= number_format((float)$school['priority_score'],1) ?></span></td><td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= $school['school_id'] ?>"><?= e($school['school_name']) ?></a><div class="muted"><?= e($school['school_code']) ?></div></td><td>Area <?= e($school['area']) ?><div class="muted"><?= e($school['district']) ?></div></td><td><?= e($school['school_level']) ?><div class="muted"><?= e($school['curricular_offering']) ?></div></td><td><?= e($school['rationale']) ?></td></tr><?php endforeach; ?></tbody></table></div>
</section>
<?php endif; ?>

<section class="panel">
  <div class="panel-head"><div><h2>Build the next-batch recommendation</h2><p class="subtitle">Choose the package, target year, batch capacity, and eligibility filters. The planner ranks schools using package history from 2015 onward.</p></div><span class="badge">Decision support</span></div>
  <form class="filters allocation-planner-filters" method="get"><input type="hidden" name="page" value="allocation-planner">
    <select required name="package"><option value="">Select package</option><?php foreach($allocationPackages as $package): ?><option value="<?= e($package['package_type']) ?>" <?= $allocationPackage===$package['package_type']?'selected':'' ?>><?= e($package['package_type']) ?></option><?php endforeach; ?></select>
    <div><label>Target year</label><input required type="number" min="2015" max="<?= (int)date('Y')+5 ?>" name="target_year" value="<?= $allocationYear ?>"></div>
    <div><label>School slots</label><input required type="number" min="1" max="500" name="batch_size" value="<?= $allocationBatchSize ?>"></div>
    <input name="q" value="<?= e($allocationQ) ?>" placeholder="Search school, ID, or district">
    <select name="area"><option value="">All areas</option><?php foreach($allocationAreas as $area): ?><option value="<?= e($area) ?>" <?= $allocationArea===$area?'selected':'' ?>>Area <?= e($area) ?></option><?php endforeach; ?></select>
    <select name="district"><option value="">All districts</option><?php foreach($allocationDistricts as $district): ?><option value="<?= e($district) ?>" <?= $allocationDistrict===$district?'selected':'' ?>><?= e($district) ?></option><?php endforeach; ?></select>
    <select name="level"><option value="">Elementary &amp; Secondary</option><option value="Elementary" <?= $allocationLevel==='Elementary'?'selected':'' ?>>Elementary</option><option value="Secondary" <?= $allocationLevel==='Secondary'?'selected':'' ?>>Secondary</option></select>
    <select name="offering"><option value="">All secondary offerings</option><?php foreach($allocationOfferings as $offering): ?><option value="<?= e($offering) ?>" <?= $allocationOffering===$offering?'selected':'' ?>><?= e($offering) ?></option><?php endforeach; ?></select>
    <div class="actions"><button class="btn" type="submit">Calculate Best Matches</button><a class="btn secondary" href="index.php?page=allocation-planner">Reset</a></div>
  </form>
</section>

<div class="cards allocation-summary-cards">
  <div class="card"><span>Eligible Schools</span><strong><?= number_format(count($allocationCandidates)) ?></strong><small>after filters and active-plan exclusions</small></div>
  <div class="card"><span>Recommended This Batch</span><strong><?= number_format($recommendedCount) ?></strong><small>highest-ranked schools preselected</small></div>
  <div class="card"><span>Never Received This Package</span><strong><?= number_format($neverSelectedCount) ?></strong><small>strongest selected-package need</small></div>
  <div class="card"><span>No DCP History Since 2015</span><strong><?= number_format($noHistoryCount) ?></strong><small>schools without any recorded receipt</small></div>
  <div class="card"><span>Already in Saved Plans</span><strong><?= number_format($activePlannedCount) ?></strong><small>non-cancelled <?= e((string)$allocationYear) ?> selections excluded to prevent duplication</small></div>
</div>

<section class="panel allocation-method-panel">
  <div class="panel-head"><div><h2>How the priority score works</h2><p class="subtitle">The score is transparent and based only on package-allocation history. It recommends; you retain the final decision.</p></div><span class="summary-chip"><strong><?= number_format($veryHighCount) ?></strong> very-high-priority schools</span></div>
  <div class="allocation-method-grid"><div><strong>65 points</strong><span>Never received the selected package</span></div><div><strong>Up to 35</strong><span>Years since the same package was last received</span></div><div><strong>Up to 25</strong><span>Fewer total receipt entries since 2015</span></div><div><strong>Up to 10</strong><span>Longer time since any package allocation</span></div></div>
</section>

<section class="panel">
  <div class="panel-head"><div><h2>Ranked school recommendations</h2><p class="subtitle"><?= e($allocationPackage) ?> · <?= e((string)$allocationYear) ?> · your ticks are kept when you change page</p></div><div class="actions"><button class="btn secondary small" type="button" id="allocation-select-recommended">Select Recommended</button><button class="btn secondary small" type="button" id="allocation-clear-selection">Clear Selection</button></div></div>
  <form method="post" id="allocation-selection-form"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="save_allocation_plan"><input type="hidden" name="package" value="<?= e($allocationPackage) ?>"><input type="hidden" name="target_year" value="<?= $allocationYear ?>"><input type="hidden" name="batch_size" value="<?= $allocationBatchSize ?>"><input type="hidden" name="q" value="<?= e($allocationQ) ?>"><input type="hidden" name="area" value="<?= e($allocationArea) ?>"><input type="hidden" name="district" value="<?= e($allocationDistrict) ?>"><input type="hidden" name="level" value="<?= e($allocationLevel) ?>"><input type="hidden" name="offering" value="<?= e($allocationOffering) ?>">
    <div class="allocation-save-bar"><div><label>Allocation plan name</label><input required name="batch_name" value="<?= e($defaultBatchName) ?>"></div><div class="allocation-notes"><label>Notes</label><input name="notes" placeholder="Optional basis, funding source, or approval note"></div><div class="allocation-selected-counter"><strong id="allocation-selected-count"><?= number_format($recommendedCount) ?></strong><span>of <?= number_format($allocationBatchSize) ?> slots selected</span></div><button class="btn" type="submit" <?= !$allocationCandidates?'disabled':'' ?>>Save Draft Allocation</button></div>
    <div id="ranked-schools" class="table-wrap"><table data-no-pagination><?php $pagedRows=pagedList($allocationCandidates,['Select'=>null,'Rank / Score'=>'recommendation_rank','School'=>'school_name','Area / District'=>static fn($s)=>$s['area'].' '.$s['district'],'Level / Offering'=>static fn($s)=>$s['school_level'].' '.$s['curricular_offering'],'Selected Package History'=>'same_entries','All Package History'=>'all_entries','Why Recommended'=>null],'schools','ranked-schools'); ?><thead><tr><?= $pagedRows['head'] ?></tr></thead><tbody>
    <?php foreach($pagedRows['rows'] as $school): $recommended=(int)$school['recommendation_rank']<=$recommendedCount;$tierClass=$school['priority_tier']==='Very High'?'':($school['priority_tier']==='High'?'pending':'issue'); ?>
      <tr class="<?= $recommended?'allocation-recommended-row':'' ?>"><td><input class="allocation-school-check" type="checkbox" aria-label="Select <?= e((string)$school['school_name']) ?>" name="school_ids[]" value="<?= $school['school_db_id'] ?>" data-recommended="<?= $recommended?'1':'0' ?>" <?= $recommended?'checked':'' ?>></td><td><strong>#<?= number_format((int)$school['recommendation_rank']) ?></strong><div><span class="allocation-score"><?= number_format((float)$school['priority_score'],1) ?></span> <span class="badge <?= $tierClass ?>"><?= e($school['priority_tier']) ?></span></div><?php if($recommended): ?><div class="muted">Recommended slot</div><?php endif; ?></td><td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= $school['school_db_id'] ?>"><?= e($school['school_name']) ?></a><div class="muted"><?= e($school['school_code']) ?></div></td><td>Area <?= e($school['area']) ?><div class="muted"><?= e($school['district']) ?></div></td><td><?= e($school['school_level']) ?><div class="muted"><?= e($school['curricular_offering']) ?></div></td><td><?= (int)$school['same_entries']===0?'<span class="badge">Never received</span>':'<strong>'.number_format((int)$school['same_entries']).' entr'.((int)$school['same_entries']===1?'y':'ies').'</strong><div class="muted">Last: '.e((string)$school['last_same_year']).' · Qty '.number_format((int)$school['same_quantity']).'</div>' ?></td><td><strong><?= number_format((int)$school['all_entries']) ?> entries</strong><div class="muted">Last: <?= e($school['last_any_year']?(string)$school['last_any_year']:'None') ?> · Qty <?= number_format((int)$school['all_quantity']) ?></div></td><td><?= e($school['rationale']) ?></td></tr>
    <?php endforeach; ?>
    <?php if(!$allocationCandidates): ?><tr><td colspan="8" class="empty">No eligible schools remain for the selected filters, package, and target year.</td></tr><?php endif; ?>
    </tbody></table></div>
<?= $pagedRows['foot'] ?>
  </form>
</section>

<section class="panel"><div class="panel-head"><div><h2>Saved allocation plans</h2><p class="subtitle">Draft, approve, complete, or cancel a plan without changing the package receipt ledger.</p></div></div><div class="table-wrap"><table><thead><tr><th>Created</th><th>Plan</th><th>Package / Year</th><th>Selected Schools</th><th>Status</th><th>Actions</th></tr></thead><tbody><?php foreach($savedPlans as $plan): ?><tr><td><?= e(date('M j, Y',strtotime($plan['created_at']))) ?></td><td><strong><?= e($plan['batch_name']) ?></strong><div class="muted"><?= e($plan['created_by']?:'admin') ?></div></td><td><?= e($plan['package_type']) ?><div class="muted">Target <?= e((string)$plan['target_year']) ?></div></td><td><strong><?= number_format((int)$plan['selected_schools']) ?></strong><div class="muted"><?= number_format((int)$plan['batch_size']) ?> planned slots</div></td><td><span class="badge <?= $plan['status']==='Cancelled'?'issue':($plan['status']==='Draft'?'pending':'') ?>"><?= e($plan['status']) ?></span></td><td><div class="actions"><a class="btn secondary small" href="index.php?page=allocation-planner&amp;plan_id=<?= $plan['id'] ?>">View</a><a class="btn secondary small" href="index.php?action=export_allocation_plan&amp;id=<?= $plan['id'] ?>">Excel</a></div></td></tr><?php endforeach; ?><?php if(!$savedPlans): ?><tr><td colspan="6" class="empty">No allocation plans saved yet.</td></tr><?php endif; ?></tbody></table></div></section>

<script>
(()=>{
  const form=document.getElementById('allocation-selection-form');if(!form)return;
  const count=document.getElementById('allocation-selected-count'),limit=<?= $allocationBatchSize ?>;
  const boxes=[...form.querySelectorAll('.allocation-school-check')];
  const recommended=<?= json_encode(array_map(static fn(array $school):string=>(string)$school['school_db_id'],array_slice($allocationCandidates,0,$recommendedCount))) ?>;
  // The list is paged, so ticks are kept for this browser tab until the plan is saved.
  // The key changes with the filters and the recommendations, so old ticks are never reused.
  const key='allocation:'+<?= json_encode(md5(json_encode([$allocationFilters,$allocationBatchSize,array_column($allocationCandidates,'school_db_id')]))) ?>;
  let selected=new Set(recommended);
  try{if(/Allocation plan saved/.test(document.querySelector('.flash')?.textContent||''))sessionStorage.removeItem(key);const saved=JSON.parse(sessionStorage.getItem(key));if(Array.isArray(saved))selected=new Set(saved)}catch{}
  const show=()=>{boxes.forEach(box=>{box.checked=selected.has(box.value)});count.textContent=selected.size.toLocaleString();count.parentElement.classList.toggle('issue',selected.size>limit)};
  const change=()=>{try{sessionStorage.setItem(key,JSON.stringify([...selected]))}catch{}show()};
  boxes.forEach(box=>box.addEventListener('change',()=>{if(box.checked)selected.add(box.value);else selected.delete(box.value);change()}));
  document.getElementById('allocation-select-recommended')?.addEventListener('click',()=>{selected=new Set(recommended);change()});
  document.getElementById('allocation-clear-selection')?.addEventListener('click',()=>{selected.clear();change()});
  form.addEventListener('submit',event=>{if(selected.size<1||selected.size>limit){event.preventDefault();alert(selected.size<1?'Select at least one school.':'You selected '+selected.size+' schools but this batch has only '+limit+' slots.')}});
  form.addEventListener('formdata',event=>{event.formData.delete('school_ids[]');selected.forEach(id=>event.formData.append('school_ids[]',id))});
  show();
})();
</script>
