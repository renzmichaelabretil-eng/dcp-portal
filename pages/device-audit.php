<?php
$auditSchoolId=filter_input(INPUT_GET,'school_id',FILTER_VALIDATE_INT);
$auditCode=trim((string)($_GET['code']??''));
$stmt=$pdo->prepare('SELECT id,school_id,school_name,district,area FROM schools WHERE id=?');
$stmt->execute([$auditSchoolId]);$auditSchool=$stmt->fetch();
$matchedAsset=null;$history=[];$auditCounts=['total'=>0,'audited'=>0];
if($auditSchool){
    if($auditCode!==''){
        $normalized=preg_replace('/^(PROPERTY|PROP|SERIAL|SN)\s*[:#-]?\s*/i','',$auditCode);
        $stmt=$pdo->prepare('SELECT a.*,r.package_type,r.program_year FROM receipt_assets a JOIN receipts r ON r.id=a.receipt_id WHERE a.school_id=? AND (LOWER(TRIM(a.property_no))=LOWER(TRIM(?)) OR LOWER(TRIM(a.serial_no))=LOWER(TRIM(?))) LIMIT 1');
        $stmt->execute([$auditSchoolId,$normalized,$normalized]);$matchedAsset=$stmt->fetch();
    }
    $stmt=$pdo->prepare('SELECT aa.*,a.item_type,a.property_no,a.serial_no FROM asset_audits aa JOIN receipt_assets a ON a.id=aa.asset_id WHERE aa.school_id=? ORDER BY aa.audited_at DESC,aa.id DESC LIMIT 50');
    $stmt->execute([$auditSchoolId]);$history=$stmt->fetchAll();
    $stmt=$pdo->prepare('SELECT COUNT(DISTINCT a.id) total,COUNT(DISTINCT aa.asset_id) audited FROM receipt_assets a LEFT JOIN asset_audits aa ON aa.asset_id=a.id WHERE a.school_id=?');
    $stmt->execute([$auditSchoolId]);$auditCounts=$stmt->fetch();
}
?>
<?php if(!$auditSchool): ?>
<section class="panel"><div class="empty">School not found. <a href="index.php?page=monitoring">Return to monitoring</a></div></section>
<?php else: ?>
<section class="panel">
  <div class="panel-head"><div><h2><?= e($auditSchool['school_name']) ?></h2><p class="subtitle"><?= e($auditSchool['school_id']) ?> · Area <?= e($auditSchool['area']) ?> · <?= e($auditSchool['district']) ?></p></div><a class="btn secondary" href="index.php?page=school-profile&id=<?= $auditSchool['id'] ?>"><span class="material-symbols-outlined" aria-hidden="true">arrow_back</span> School Profile</a></div>
  <div class="summary-strip"><span class="summary-chip"><strong><?= number_format((int)$auditCounts['total']) ?></strong> registered devices</span><span class="summary-chip"><strong><?= number_format((int)$auditCounts['audited']) ?></strong> audited</span><span class="summary-chip"><strong><?= number_format(max(0,(int)$auditCounts['total']-(int)$auditCounts['audited'])) ?></strong> not yet audited</span></div>
</section>
<div class="grid-2">
  <section class="panel">
    <div class="panel-head"><div><h2>Scan device label</h2><p class="subtitle">Scan its barcode or enter the property/serial number.</p></div></div>
    <video id="audit-camera" playsinline muted style="display:none;width:100%;max-height:330px;border-radius:18px;background:#10261f"></video>
    <div id="scan-message" class="muted" style="margin:10px 0">Camera scanning works in supported Chrome or Edge browsers. Manual entry is always available.</div>
    <form method="get" id="audit-search"><input type="hidden" name="page" value="device-audit"><input type="hidden" name="school_id" value="<?= $auditSchool['id'] ?>"><label>Property or serial number</label><input id="audit-code" name="code" value="<?= e($auditCode) ?>" autocomplete="off" autofocus placeholder="Scan or type the label value"><div class="actions" style="margin-top:14px"><button class="btn" type="button" id="start-scanner">Start Camera Scanner</button><button class="btn secondary" type="submit">Find Device</button></div></form>
    <?php if($auditCode!==''&&!$matchedAsset): ?><div class="empty" style="margin-top:18px">No registered device matched “<?= e($auditCode) ?>”. Check the number or add the asset first.</div><?php endif; ?>
  </section>
  <section class="panel">
    <?php if($matchedAsset): ?>
    <div class="panel-head"><div><h2><?= e($matchedAsset['item_type']) ?></h2><p class="subtitle"><?= e($matchedAsset['package_type']) ?> · <?= e(packageYear($matchedAsset['program_year'])) ?></p></div><span class="badge <?= statusClass($matchedAsset['condition_status']) ?>"><?= e($matchedAsset['condition_status']) ?></span></div>
    <div class="detail-grid"><div><span>Property number</span><strong><?= e($matchedAsset['property_no']?:'Not recorded') ?></strong></div><div><span>Serial number</span><strong><?= e($matchedAsset['serial_no']?:'Not recorded') ?></strong></div><div><span>Brand / Model</span><strong><?= e(trim(($matchedAsset['brand']??'').' '.($matchedAsset['model']??''))?:'Not recorded') ?></strong></div><div><span>Current location</span><strong><?= e($matchedAsset['current_location']?:'Not recorded') ?></strong></div></div>
    <form method="post" style="margin-top:20px"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="save_device_audit"><input type="hidden" name="asset_id" value="<?= $matchedAsset['id'] ?>"><input type="hidden" name="school_id" value="<?= $auditSchool['id'] ?>"><input type="hidden" name="scanned_code" value="<?= e($auditCode) ?>">
      <div class="form-grid"><div><label>Verified condition *</label><select name="condition_status"><?php foreach(['Functional','Serviceable','Partially Functional','For Repair','Unserviceable','For Replacement','Not Yet Inspected'] as $condition): ?><option <?= $matchedAsset['condition_status']===$condition?'selected':'' ?>><?= e($condition) ?></option><?php endforeach; ?></select></div><div><label>Current location</label><input name="current_location" value="<?= e($matchedAsset['current_location']) ?>"></div><div><label>Accountable officer</label><input name="accountable_officer" value="<?= e(properCaseName($matchedAsset['accountable_officer'])) ?>"></div><div><label>End user</label><input name="end_user" value="<?= e(properCaseName($matchedAsset['end_user'])) ?>"></div><div><label>Disposition</label><input name="disposition_status" value="<?= e($matchedAsset['disposition_status']) ?>"></div><div class="wide"><label>Audit remarks</label><textarea name="remarks" rows="3" placeholder="Physical findings, missing accessories, repair needed, etc."></textarea></div></div>
      <div class="actions" style="margin-top:16px"><button class="btn" type="submit">Save Audit &amp; Update Device</button><a class="btn secondary" href="index.php?page=device-audit&school_id=<?= $auditSchool['id'] ?>">Clear</a></div>
    </form>
    <?php else: ?><div class="empty">Scan or enter a device number to begin its audit.</div><?php endif; ?>
  </section>
</div>
<section class="panel"><div class="panel-head"><div><h2>Recent audit history</h2><p class="subtitle">Every verification is retained as a dated record.</p></div></div><div class="table-wrap"><table><thead><tr><th>Audited</th><th>Device</th><th>Property / Serial</th><th>Condition</th><th>Location / User</th><th>Auditor</th><th>Remarks</th></tr></thead><tbody><?php foreach($history as $audit): ?><tr><td><?= e(date('M j, Y g:i A',strtotime($audit['audited_at']))) ?></td><td><strong><?= e($audit['item_type']) ?></strong></td><td><?= e($audit['property_no']?:'—') ?><div class="muted"><?= e($audit['serial_no']?:'—') ?></div></td><td><span class="badge <?= statusClass($audit['condition_status']) ?>"><?= e($audit['condition_status']) ?></span></td><td><?= e($audit['current_location']?:'—') ?><div class="muted"><?= e(properCaseName($audit['end_user'])?:'') ?></div></td><td><?= e($audit['audited_by']) ?></td><td><?= e($audit['remarks']?:'—') ?></td></tr><?php endforeach; ?><?php if(!$history): ?><tr><td colspan="7" class="empty">No device audits recorded yet.</td></tr><?php endif; ?></tbody></table></div></section>
<script>
(()=>{const b=document.getElementById('start-scanner'),v=document.getElementById('audit-camera'),i=document.getElementById('audit-code'),m=document.getElementById('scan-message'),f=document.getElementById('audit-search');if(!b)return;b.addEventListener('click',async()=>{if(!('BarcodeDetector'in window)){m.textContent='Camera barcode detection is not supported here. Please enter the number manually.';return;}try{const s=await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'}}});v.srcObject=s;v.style.display='block';await v.play();b.disabled=true;m.textContent='Point the camera at the device barcode.';const d=new BarcodeDetector();const scan=async()=>{if(!v.srcObject)return;const codes=await d.detect(v);if(codes.length){i.value=codes[0].rawValue;s.getTracks().forEach(t=>t.stop());v.style.display='none';m.textContent='Code scanned. Looking up device…';f.submit();return;}requestAnimationFrame(scan);};scan();}catch(e){m.textContent='Camera could not start. Allow camera access or enter the number manually.';}});})();
</script>
<?php endif; ?>
