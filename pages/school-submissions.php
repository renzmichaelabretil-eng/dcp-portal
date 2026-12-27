<?php
$status = (string)($_GET['status'] ?? 'All');
if (!in_array($status, ['Applied', 'Pending Review', 'Approved', 'Rejected', 'All'], true)) {
    $status = 'All';
}
$selectedSubmissionId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
$selectedRequestId = filter_input(INPUT_GET, 'request_id', FILTER_VALIDATE_INT) ?: 0;
$schoolSearch=trim((string)($_GET['school_q']??''));
$pageSize = 20;
$schoolPage = max(1, filter_input(INPUT_GET, 'school_page', FILTER_VALIDATE_INT) ?: 1);
$activityPage = max(1, filter_input(INPUT_GET, 'activity_page', FILTER_VALIDATE_INT) ?: 1);
$profilePage = max(1, filter_input(INPUT_GET, 'profile_page', FILTER_VALIDATE_INT) ?: 1);
$schoolSort = (string)($_GET['school_sort'] ?? 'latest_activity');
$schoolDir = strtolower((string)($_GET['school_dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
$schoolSortFields = ['school','portal_changes','profile_submissions','inventory_upload','latest_activity','validation'];
if(!in_array($schoolSort,$schoolSortFields,true)){$schoolSort='latest_activity';}
$pageUrl = static function(array $changes, string $anchor = '') use ($status,$schoolSearch, &$schoolPage, &$activityPage, &$profilePage): string {
    $query = array_merge(['page'=>'school-submissions','status'=>$status,'school_q'=>$schoolSearch,'school_page'=>$schoolPage,'activity_page'=>$activityPage,'profile_page'=>$profilePage,'school_sort'=>$_GET['school_sort']??'latest_activity','school_dir'=>$_GET['school_dir']??'desc'], $changes);
    return 'index.php?' . http_build_query($query) . ($anchor !== '' ? '#'.$anchor : '');
};
$hasPortalRequests = dbTableExists($pdo, 'school_portal_requests');
$requestTypeLabel = static fn(string $type): string => match ($type) {
    'package_upload' => 'Package Upload',
    'package_direct_update' => 'Package Saved',
    'asset_add' => 'Asset Add',
    'asset_update' => 'Asset Edit',
    'asset_direct_add' => 'Asset Added',
    'asset_direct_update' => 'Asset Edited',
    'personnel_direct_add' => 'Personnel Added',
    'personnel_direct_update' => 'Personnel Edited',
    default => ucwords(str_replace('_', ' ', $type)),
};
$payloadLabel = static fn(string $key): string => ucwords(str_replace('_', ' ', $key));

$conditions=[];$params=[];
if($status!=='All'){$conditions[]='ps.status=?';$params[]=$status;}
if($schoolSearch!==''){$conditions[]='(s.school_name LIKE ? OR s.school_id LIKE ? OR s.district LIKE ? OR s.area LIKE ?)';array_push($params,"%$schoolSearch%","%$schoolSearch%","%$schoolSearch%","%$schoolSearch%");}
$where=$conditions?' WHERE '.implode(' AND ',$conditions):'';
$stmt = $pdo->prepare(
    'SELECT ps.*,s.school_id school_code,s.school_name,s.area,s.district
     FROM school_profile_submissions ps JOIN schools s ON s.id=ps.school_id' . $where . '
     ORDER BY CASE ps.status WHEN "Pending Review" THEN 0 WHEN "Approved" THEN 1 ELSE 2 END, ps.updated_at DESC, ps.id DESC'
);
$stmt->execute($params);
$submissionRows = $stmt->fetchAll();
$submissionTotal = count($submissionRows);
$profilePages = max(1, (int)ceil($submissionTotal / $pageSize));
$profilePage = min($profilePage, $profilePages);
$submissionRows = array_slice($submissionRows, ($profilePage - 1) * $pageSize, $pageSize);

$requestRows = [];
if ($hasPortalRequests) {
    $requestConditions=[];$requestParams=[];
    if($status!=='All'){$requestConditions[]='pr.status=?';$requestParams[]=$status;}
    if($schoolSearch!==''){$requestConditions[]='(s.school_name LIKE ? OR s.school_id LIKE ? OR s.district LIKE ? OR s.area LIKE ?)';array_push($requestParams,"%$schoolSearch%","%$schoolSearch%","%$schoolSearch%","%$schoolSearch%");}
    $requestWhere=$requestConditions?' WHERE '.implode(' AND ',$requestConditions):'';
    $requestStmt = $pdo->prepare(
        'SELECT pr.*,s.school_id school_code,s.school_name,s.area,s.district
         FROM school_portal_requests pr JOIN schools s ON s.id=pr.school_id' . $requestWhere . '
         ORDER BY CASE pr.status WHEN "Pending Review" THEN 0 WHEN "Applied" THEN 1 WHEN "Approved" THEN 2 ELSE 3 END, pr.updated_at DESC, pr.id DESC'
    );
    $requestStmt->execute($requestParams);
    $requestRows = $requestStmt->fetchAll();
}
$requestTotal = count($requestRows);
$activityPages = max(1, (int)ceil($requestTotal / $pageSize));
$activityPage = min($activityPage, $activityPages);
$requestRows = array_slice($requestRows, ($activityPage - 1) * $pageSize, $pageSize);

$selectedSubmission = null;
if ($selectedSubmissionId > 0) {
    $detailStmt = $pdo->prepare(
        'SELECT ps.*,s.school_id school_code,s.school_name,s.area,s.district,d.complete_address,d.school_head,d.inventory_clerk,d.network_administrator
         FROM school_profile_submissions ps
         JOIN schools s ON s.id=ps.school_id
         LEFT JOIN school_details d ON d.school_id=s.id
         WHERE ps.id=?'
    );
    $detailStmt->execute([$selectedSubmissionId]);
    $selectedSubmission = $detailStmt->fetch() ?: null;
}

$selectedRequest = null;
if ($selectedRequestId > 0 && $hasPortalRequests) {
    $requestDetailStmt = $pdo->prepare(
        'SELECT pr.*,s.school_id school_code,s.school_name,s.area,s.district
         FROM school_portal_requests pr
         JOIN schools s ON s.id=pr.school_id
         WHERE pr.id=?'
    );
    $requestDetailStmt->execute([$selectedRequestId]);
    $selectedRequest = $requestDetailStmt->fetch() ?: null;
}

$profilePendingCount = (int)$pdo->query('SELECT COUNT(*) FROM school_profile_submissions WHERE status="Pending Review"')->fetchColumn();
$requestPendingCount = $hasPortalRequests ? (int)$pdo->query('SELECT COUNT(*) FROM school_portal_requests WHERE status="Pending Review"')->fetchColumn() : 0;
$directActivityCount = $hasPortalRequests ? (int)$pdo->query('SELECT COUNT(*) FROM school_portal_requests WHERE status="Applied"')->fetchColumn() : 0;
$approvedCount = (int)$pdo->query('SELECT COUNT(*) FROM school_profile_submissions WHERE status="Approved"')->fetchColumn()
    + ($hasPortalRequests ? (int)$pdo->query('SELECT COUNT(*) FROM school_portal_requests WHERE status="Approved"')->fetchColumn() : 0);
$rejectedCount = (int)$pdo->query('SELECT COUNT(*) FROM school_profile_submissions WHERE status="Rejected"')->fetchColumn()
    + ($hasPortalRequests ? (int)$pdo->query('SELECT COUNT(*) FROM school_portal_requests WHERE status="Rejected"')->fetchColumn() : 0);

$participationRows = $pdo->query(
    'SELECT s.id,s.school_id school_code,s.school_name,s.area,s.district,s.inventory_uploaded_at,
            COALESCE(pa.activity_count,0) portal_activity_count,pa.last_activity_at,pa.last_activity_type,
            COALESCE(ps.submission_count,0) submission_count,ps.last_submission_at,
            v.status validation_status,v.note validation_note,v.validated_at,a.display_name validated_by
     FROM schools s
     LEFT JOIN (
       SELECT school_id,COUNT(*) activity_count,MAX(updated_at) last_activity_at,
              MAX(request_type) last_activity_type FROM school_portal_requests GROUP BY school_id
     ) pa ON pa.school_id=s.id
     LEFT JOIN (
       SELECT school_id,COUNT(*) submission_count,MAX(updated_at) last_submission_at
       FROM school_profile_submissions GROUP BY school_id
     ) ps ON ps.school_id=s.id
     LEFT JOIN school_data_validations v ON v.school_id=s.id
     LEFT JOIN admin_users a ON a.id=v.validated_by_admin_id
     ORDER BY CASE WHEN v.status="Needs Follow-up" THEN 0 WHEN v.status IS NULL THEN 1 ELSE 2 END,
              COALESCE(pa.last_activity_at,ps.last_submission_at,s.inventory_uploaded_at) DESC,s.school_name'
)->fetchAll();
if($schoolSearch!==''){$needle=strtolower($schoolSearch);$participationRows=array_values(array_filter($participationRows,static fn(array $row):bool=>str_contains(strtolower(implode(' ',[$row['school_name'],$row['school_code'],$row['district'],$row['area']])), $needle)));}
$participatingSchoolCount = count($participationRows);
$validatedSchoolCount = count(array_filter($participationRows, static fn(array $row): bool => ($row['validation_status'] ?? '') === 'Validated'));
$followUpSchoolCount = count(array_filter($participationRows, static fn(array $row): bool => ($row['validation_status'] ?? '') === 'Needs Follow-up'));
$schoolSortValue=static function(array $row,string $field):mixed{return match($field){
    'school'=>strtolower((string)$row['school_name']),
    'portal_changes'=>(int)$row['portal_activity_count']+(int)$row['submission_count'],
    'profile_submissions'=>(int)$row['submission_count'],
    'inventory_upload'=>strtotime((string)$row['inventory_uploaded_at'])?:0,
    'latest_activity'=>max(array_filter(array_map('strtotime',[$row['last_activity_at'],$row['last_submission_at'],$row['inventory_uploaded_at']]))?:[0]),
    'validation'=>match((string)($row['validation_status']??'')){'Needs Follow-up'=>0,''=>1,'Validated'=>2,default=>3},
    default=>'',
};};
usort($participationRows,static function(array $left,array $right)use($schoolSort,$schoolDir,$schoolSortValue):int{$a=$schoolSortValue($left,$schoolSort);$b=$schoolSortValue($right,$schoolSort);$result=is_numeric($a)&&is_numeric($b)?($a<=>$b):strnatcasecmp((string)$a,(string)$b);if($result===0){$result=strnatcasecmp((string)$left['school_name'],(string)$right['school_name']);}return $schoolDir==='asc'?$result:-$result;});
$schoolPages = max(1, (int)ceil($participatingSchoolCount / $pageSize));
$schoolPage = min($schoolPage, $schoolPages);
$participationRows = array_slice($participationRows, ($schoolPage - 1) * $pageSize, $pageSize);

$payload = $selectedSubmission ? json_decode((string)$selectedSubmission['profile_json'], true) : null;
$profile = is_array($payload) ? ($payload['profile'] ?? []) : [];
$connectivity = is_array($payload) ? ($payload['connectivity'] ?? []) : [];
$notes = is_array($payload) ? (string)($payload['notes'] ?? '') : '';
$profileChanges = is_array($payload) && is_array($payload['audit_changes'] ?? null) ? $payload['audit_changes'] : [];
$requestPayload = $selectedRequest ? json_decode((string)$selectedRequest['payload_json'], true) : null;
$requestPayload = is_array($requestPayload) ? $requestPayload : [];
$schoolSortHeader=static function(string $field,string $label)use($schoolSort,$schoolDir,$pageUrl):string{
    $active=$schoolSort===$field;$nextDir=$active&&$schoolDir==='asc'?'desc':'asc';$arrow=$active?($schoolDir==='asc'?'↑':'↓'):'↕';
    return '<a class="table-sort-link'.($active?' active':'').'" href="'.e($pageUrl(['school_sort'=>$field,'school_dir'=>$nextDir,'school_page'=>1],'school-participation')).'">'.e($label).'<span aria-hidden="true">'.$arrow.'</span></a>';
};
?>

<section class="cards">
  <a class="card card-link" href="#school-participation"><span>Schools in Directory</span><strong><?= number_format($participatingSchoolCount) ?></strong><small>all schools available for validation</small></a>
  <a class="card card-link" href="#school-participation"><span>Validated</span><strong><?= number_format($validatedSchoolCount) ?></strong><small>reviewed by the division</small></a>
  <a class="card card-link" href="#school-participation"><span>Needs Follow-up</span><strong><?= number_format($followUpSchoolCount) ?></strong><small>schools requiring another check</small></a>
</section>

<section class="panel" id="school-participation">
  <div class="panel-head">
    <div><h2>School data validation directory</h2><p class="subtitle">All schools are listed here. Upload and portal activity appears when available, and each school can be validated after reviewing its records.</p></div>
    <div class="actions">
      <span class="summary-chip"><strong><?= number_format($participatingSchoolCount) ?></strong> schools</span>
      <span class="summary-chip"><strong><?= number_format($validatedSchoolCount) ?></strong> validated</span>
      <?php if($followUpSchoolCount): ?><span class="summary-chip"><strong><?= number_format($followUpSchoolCount) ?></strong> need follow-up</span><?php endif; ?>
    </div>
  </div>
  <form method="get" class="activity-school-search"><input type="hidden" name="page" value="school-submissions"><input type="hidden" name="status" value="<?= e($status) ?>"><input type="hidden" name="school_sort" value="<?= e($schoolSort) ?>"><input type="hidden" name="school_dir" value="<?= e($schoolDir) ?>"><input name="school_q" value="<?= e($schoolSearch) ?>" placeholder="Search school name, School ID, district, or area" aria-label="Search schools in activity and validation"><button class="btn" type="submit">Search</button><?php if($schoolSearch!==''): ?><a class="btn secondary" href="<?= e($pageUrl(['school_q'=>'','school_page'=>1,'activity_page'=>1,'profile_page'=>1],'school-participation')) ?>">Clear</a><?php endif; ?></form>
  <div class="table-wrap participation-monitor-wrap"><table class="participation-monitor-table">
    <thead><tr><th data-no-sort><?= $schoolSortHeader('school','School') ?></th><th data-no-sort><?= $schoolSortHeader('portal_changes','Portal Changes') ?></th><th data-no-sort><?= $schoolSortHeader('profile_submissions','Profile Submissions') ?></th><th data-no-sort><?= $schoolSortHeader('latest_activity','Latest Activity') ?></th><th data-no-sort><?= $schoolSortHeader('validation','Validation') ?></th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach($participationRows as $row):
      $latestDates=array_filter([$row['last_activity_at'],$row['last_submission_at'],$row['inventory_uploaded_at']]);
      $latestActivity=$latestDates?max(array_map('strtotime',$latestDates)):false;
    ?>
      <tr>
        <td data-label="School"><a class="school-name" href="index.php?page=school-profile&amp;id=<?= (int)$row['id'] ?>"><?= e($row['school_name']) ?></a><div class="muted"><?= e($row['school_code']) ?> · Area <?= e($row['area']) ?> · <?= e($row['district']) ?></div></td>
        <td data-label="Portal Changes"><strong><?= number_format((int)$row['portal_activity_count']+(int)$row['submission_count']) ?></strong><div class="muted"><?= number_format((int)$row['portal_activity_count']) ?> data · <?= number_format((int)$row['submission_count']) ?> profile</div><?php $combinedLast=max(array_filter(array_map('strtotime',[$row['last_activity_at'],$row['last_submission_at']]))?:[0]);if($combinedLast): ?><div class="muted">Last <?= e(date('M j, Y g:i A',$combinedLast)) ?></div><?php endif; ?></td>
        <td data-label="Profile Submissions"><strong><?= number_format((int)$row['submission_count']) ?></strong><?php if($row['last_submission_at']): ?><div class="muted">Last <?= e(date('M j, Y g:i A',strtotime($row['last_submission_at']))) ?></div><?php endif; ?></td>
        
        <td data-label="Latest Activity"><?= $latestActivity?e(date('M j, Y g:i A',$latestActivity)):'—' ?></td>
        <td data-label="Validation"><?php if($row['validation_status']): ?><span class="badge <?= $row['validation_status']==='Needs Follow-up'?'issue':'' ?>"><?= e($row['validation_status']) ?></span><div class="muted"><?= e(date('M j, Y g:i A',strtotime($row['validated_at']))) ?><?= $row['validated_by']?' · '.e($row['validated_by']):'' ?></div><?php if($row['validation_note']): ?><div class="muted"><?= e($row['validation_note']) ?></div><?php endif; ?><?php else: ?><span class="badge pending">Not validated</span><?php endif; ?></td>
        <td data-label="Action"><form method="post" class="validation-form"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="validate_school_data"><input type="hidden" name="school_id" value="<?= (int)$row['id'] ?>"><input type="hidden" name="school_page" value="<?= $schoolPage ?>"><select name="validation_status" aria-label="Validation status for <?= e($row['school_name']) ?>"><option>Validated</option><option <?= $row['validation_status']==='Needs Follow-up'?'selected':'' ?>>Needs Follow-up</option></select><input name="validation_note" aria-label="Validation note" value="<?= e($row['validation_note']??'') ?>" placeholder="Optional note"><button class="btn small" type="submit">Save</button></form><?php if($row['validation_status']): ?><form method="post" style="margin-top:6px"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="clear_school_validation"><input type="hidden" name="school_id" value="<?= (int)$row['id'] ?>"><input type="hidden" name="school_page" value="<?= $schoolPage ?>"><button class="btn secondary small" type="submit">Clear</button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if(!$participationRows): ?><tr><td colspan="6" class="empty"><?= $schoolSearch!==''?'No schools match “'.e($schoolSearch).'”.':'No schools are recorded yet.' ?></td></tr><?php endif; ?>
    </tbody>
  </table></div>
  <?php if($schoolPages > 1): ?><div class="pagination"><span>Page <?= $schoolPage ?> of <?= $schoolPages ?> · <?= number_format($participatingSchoolCount) ?> schools</span><div class="actions"><?php if($schoolPage>1): ?><a class="btn secondary small" href="<?= e($pageUrl(['school_page'=>$schoolPage-1],'school-participation')) ?>">← Previous</a><?php endif; ?><?php if($schoolPage<$schoolPages): ?><a class="btn secondary small" href="<?= e($pageUrl(['school_page'=>$schoolPage+1],'school-participation')) ?>">Next →</a><?php endif; ?></div></div><?php endif; ?>
</section>

<?php if ($selectedRequest): ?>
<section class="panel">
  <div class="panel-head">
    <div>
      <h2><?= e($requestTypeLabel((string)$selectedRequest['request_type'])) ?> - <?= e($selectedRequest['school_name']) ?></h2>
      <p class="subtitle"><?= e($selectedRequest['school_code']) ?> · Area <?= e($selectedRequest['area']) ?> · <?= e($selectedRequest['district']) ?> · Submitted by <?= e($selectedRequest['submitted_by_email']) ?></p>
    </div>
    <span class="badge <?= statusClass($selectedRequest['status']) ?>"><?= e($selectedRequest['status']) ?></span>
  </div>
  <div class="detail-grid">
    <?php foreach ($requestPayload as $key => $value): ?>
      <?php if (is_array($value) || is_object($value)) { continue; } ?>
      <div><span><?= e($payloadLabel((string)$key)) ?></span><strong><?= e($value === null || $value === '' ? 'Not provided' : (string)$value) ?></strong></div>
    <?php endforeach; ?>
    <?php if (!$requestPayload): ?><div><span>Request data</span><strong>Could not read request payload.</strong></div><?php endif; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($selectedSubmission): ?>
<section class="panel">
  <div class="panel-head">
    <div>
      <h2><?= e($selectedSubmission['school_name']) ?></h2>
      <p class="subtitle"><?= e($selectedSubmission['school_code']) ?> · Area <?= e($selectedSubmission['area']) ?> · <?= e($selectedSubmission['district']) ?> · Submitted by <?= e($selectedSubmission['submitted_by_email']) ?></p>
    </div>
    <span class="badge <?= statusClass($selectedSubmission['status']) ?>"><?= e($selectedSubmission['status']) ?></span>
  </div>
  <div class="grid-2">
    <div>
      <h2 style="margin-bottom:12px">Submitted profile data</h2>
      <div class="detail-grid">
        <div><span>Complete address</span><strong><?= e($profile['complete_address'] ?? 'Not provided') ?></strong></div>
        <div><span>Coordinates</span><strong><?= e((string)($profile['latitude'] ?? '')) ?>, <?= e((string)($profile['longitude'] ?? '')) ?></strong></div>
        <div><span>School head</span><strong><?= e(properCaseName($profile['school_head'] ?? 'Not provided')) ?></strong></div>
        <div><span>Inventory clerk</span><strong><?= e(properCaseName($profile['inventory_clerk'] ?? 'Not provided')) ?></strong></div>
        <div><span>Network administrator</span><strong><?= e(properCaseName($profile['network_administrator'] ?? 'Not provided')) ?></strong></div>
        <div><span>PSGC</span><strong><?= e($profile['psgc'] ?? 'Not provided') ?></strong></div>
      </div>
    </div>
    <div>
      <h2 style="margin-bottom:12px">Submitted internet data</h2>
      <div class="detail-grid">
        <div><span>Status</span><strong><?= e($connectivity['access_status'] ?? 'Not provided') ?></strong></div>
        <div><span>Provider</span><strong><?= e($connectivity['provider_name'] ?? 'Not provided') ?></strong></div>
        <div><span>Project</span><strong><?= e($connectivity['project_name'] ?? 'Not provided') ?></strong></div>
        <div><span>Connection type</span><strong><?= e($connectivity['connection_type'] ?? 'Not provided') ?></strong></div>
        <div><span>Subscribed speed</span><strong><?= e((string)($connectivity['min_speed_mbps'] ?? '')) ?>-<?= e((string)($connectivity['max_speed_mbps'] ?? '')) ?> Mbps</strong></div>
        <div><span>Measured speed</span><strong><?= e((string)($connectivity['download_speed_mbps'] ?? '')) ?> down / <?= e((string)($connectivity['upload_speed_mbps'] ?? '')) ?> up Mbps</strong></div>
      </div>
    </div>
  </div>
  <div class="profile-change-audit">
    <h2>What the school changed</h2>
    <?php if($profileChanges): ?>
      <div class="table-wrap"><table><thead><tr><th>Section / Field</th><th>Previous value</th><th>New value</th></tr></thead><tbody>
      <?php foreach($profileChanges as $change): ?><tr><td><strong><?= e((string)($change['label']??$change['field']??'Field')) ?></strong><div class="muted"><?= e(ucfirst((string)($change['section']??'profile'))) ?></div></td><td><?= e(trim((string)($change['before']??''))!==''?(string)$change['before']:'Not recorded') ?></td><td class="school-name"><?= e(trim((string)($change['after']??''))!==''?(string)$change['after']:'Cleared') ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
    <?php else: ?><p class="subtitle">This older activity record contains the submitted snapshot but was created before field-level change tracking was enabled.</p><?php endif; ?>
  </div>
  <?php if ($notes !== ''): ?><div class="panel" style="margin-top:18px"><h2>School note</h2><p><?= e($notes) ?></p></div><?php endif; ?>
</section>
<?php endif; ?>

<?php if ($requestRows): ?>
<section class="panel" id="portal-activity">
  <div class="panel-head">
    <div>
      <h2>Detailed portal activity</h2>
      <p class="subtitle">Audit history of changes saved directly by school accounts.</p>
    </div>
  </div>
  <div class="table-wrap">
    <table>
      <thead><tr><th>School</th><th>Type</th><th>Submitted By</th><th>Status</th><th>Updated</th><th>Action</th></tr></thead>
      <tbody>
      <?php foreach ($requestRows as $row): ?>
        <tr>
          <td><div class="school-name"><?= e($row['school_name']) ?></div><div class="muted"><?= e($row['school_code']) ?> · Area <?= e($row['area']) ?> · <?= e($row['district']) ?></div></td>
          <td><?= e($requestTypeLabel((string)$row['request_type'])) ?></td>
          <td><?= e($row['submitted_by_email']) ?></td>
          <td><span class="badge <?= statusClass($row['status']) ?>"><?= e($row['status']) ?></span></td>
          <td><?= e(date('M j, Y g:i A', strtotime($row['updated_at']))) ?></td>
          <td><a class="btn secondary small" href="index.php?page=school-submissions&amp;status=<?= urlencode($status) ?>&amp;request_id=<?= (int)$row['id'] ?>">Review</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if($activityPages > 1): ?><div class="pagination"><span>Page <?= $activityPage ?> of <?= $activityPages ?> · <?= number_format($requestTotal) ?> changes</span><div class="actions"><?php if($activityPage>1): ?><a class="btn secondary small" href="<?= e($pageUrl(['activity_page'=>$activityPage-1],'portal-activity')) ?>">← Previous</a><?php endif; ?><?php if($activityPage<$activityPages): ?><a class="btn secondary small" href="<?= e($pageUrl(['activity_page'=>$activityPage+1],'portal-activity')) ?>">Next →</a><?php endif; ?></div></div><?php endif; ?>
</section>
<?php endif; ?>

<?php if ($submissionRows): ?>
<section class="panel" id="profile-activity">
  <div class="panel-head">
    <div>
      <h2>Profile and connectivity activity</h2>
      <p class="subtitle">Audit history of profile, map, and internet changes saved directly by schools.</p>
    </div>
  </div>
  <div class="table-wrap">
    <table>
      <thead><tr><th>School</th><th>Submitted By</th><th>Status</th><th>Updated</th><th>Action</th></tr></thead>
      <tbody>
      <?php foreach ($submissionRows as $row): ?>
        <tr>
          <td><div class="school-name"><?= e($row['school_name']) ?></div><div class="muted"><?= e($row['school_code']) ?> · Area <?= e($row['area']) ?> · <?= e($row['district']) ?></div></td>
          <td><?= e($row['submitted_by_email']) ?></td>
          <td><span class="badge <?= statusClass($row['status']) ?>"><?= e($row['status']) ?></span></td>
          <td><?= e(date('M j, Y g:i A', strtotime($row['updated_at']))) ?></td>
          <td><a class="btn secondary small" href="index.php?page=school-submissions&amp;status=<?= urlencode($status) ?>&amp;id=<?= (int)$row['id'] ?>">View changes</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if($profilePages > 1): ?><div class="pagination"><span>Page <?= $profilePage ?> of <?= $profilePages ?> · <?= number_format($submissionTotal) ?> changes</span><div class="actions"><?php if($profilePage>1): ?><a class="btn secondary small" href="<?= e($pageUrl(['profile_page'=>$profilePage-1],'profile-activity')) ?>">← Previous</a><?php endif; ?><?php if($profilePage<$profilePages): ?><a class="btn secondary small" href="<?= e($pageUrl(['profile_page'=>$profilePage+1],'profile-activity')) ?>">Next →</a><?php endif; ?></div></div><?php endif; ?>
</section>
<?php endif; ?>
