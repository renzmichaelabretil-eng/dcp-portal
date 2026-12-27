<?php
$personnelId=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT);
$schoolId=filter_input(INPUT_GET,'school_id',FILTER_VALIDATE_INT);
$returnTo=(string)($_GET['return']??'')==='master'?'master':'school';
$schoolCode=trim((string)($_GET['school_code']??''));
$invalidSchoolCode=false;
$schoolOptions=[];
$person=null;
if(!$schoolId&&$schoolCode!==''){
    $schoolLookup=$pdo->prepare('SELECT id FROM schools WHERE school_id=?');$schoolLookup->execute([$schoolCode]);$schoolId=(int)($schoolLookup->fetchColumn()?:0);
    $invalidSchoolCode=!$schoolId;
}
if($personnelId){
    $stmt=$pdo->prepare('SELECT * FROM school_personnel WHERE id=?');$stmt->execute([$personnelId]);$person=$stmt->fetch();
    if($person){$schoolId=(int)$person['school_id'];$person=properPersonnel($person);}
}
$stmt=$pdo->prepare('SELECT id,school_id,school_name,district,area FROM schools WHERE id=?');$stmt->execute([$schoolId]);$personSchool=$stmt->fetch();
$schoolOptions=$pdo->query('SELECT school_id,school_name,district FROM schools ORDER BY school_id')->fetchAll();
$personnelReturnUrl=requestReturnUrl($returnTo==='master'?'index.php?page=personnel-directory&type=all':($personSchool?'index.php?page=school-profile&id='.(int)$personSchool['id'].'&section=personnel':'index.php?page=monitoring'));
?>
<?php if(!$personSchool&&!$personnelId&&!$schoolId): ?>
<section class="panel"><div class="panel-head"><div><h2>Select a school</h2><p class="subtitle">Enter the School ID before adding the personnel record to the master database.</p></div><a class="btn secondary" href="index.php?page=personnel-directory&amp;type=all"><span class="material-symbols-outlined" aria-hidden="true">arrow_back</span> Personnel Master</a></div>
  <?php if($invalidSchoolCode): ?><div class="flash error">School ID <?= e($schoolCode) ?> was not found in the School Registry.</div><?php endif; ?>
  <form method="get"><input type="hidden" name="page" value="personnel-form"><input type="hidden" name="return" value="master"><input type="hidden" name="return_url" value="<?= e($personnelReturnUrl) ?>"><div class="form-grid"><div class="wide"><label>School ID *</label><input required autofocus name="school_code" list="personnel-school-options" value="<?= e($schoolCode) ?>" placeholder="Type a School ID, for example 120883"><datalist id="personnel-school-options"><?php foreach($schoolOptions as $option): ?><option value="<?= e($option['school_id']) ?>"><?= e($option['school_name'].' · '.$option['district']) ?></option><?php endforeach; ?></datalist></div></div><div class="actions" style="margin-top:18px"><button class="btn" type="submit">Continue to Personnel Form</button></div></form>
</section>
<?php elseif(!$personSchool||($personnelId&&!$person)): ?>
<section class="panel"><div class="empty">Personnel or school record not found. <a href="index.php?page=monitoring">Return to monitoring</a></div></section>
<?php else: ?>
<section class="panel">
  <div class="panel-head"><div><h2><?= $person?'Edit personnel':'Add personnel' ?></h2><p class="subtitle"><?= e($personSchool['school_name']) ?> · <?= e($personSchool['school_id']) ?> · <?= e($personSchool['district']) ?></p></div></div>
  <form method="post"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="save_personnel"><input type="hidden" name="return_url" value="<?= e($personnelReturnUrl) ?>"><input type="hidden" name="id" value="<?= e((string)($person['id']??'')) ?>"><input type="hidden" name="school_id" value="<?= $personSchool['id'] ?>"><input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
    <div class="form-grid">
      <div><label>Employee ID</label><input name="employee_id" value="<?= e($person['employee_id']??'') ?>"></div>
      <div><label>Position</label><input id="personnel-position" name="position" value="<?= e($person['position']??'') ?>"></div>
      <div><label>First name *</label><input required name="first_name" value="<?= e($person['first_name']??'') ?>"></div>
      <div><label>Middle name</label><input name="middle_name" value="<?= e($person['middle_name']??'') ?>"></div>
      <div><label>Last name *</label><input required name="last_name" value="<?= e($person['last_name']??'') ?>"></div>
      <div><label>Suffix</label><input name="suffix" value="<?= e($person['suffix']??'') ?>"></div>
      <div><label>DepEd email</label><input type="email" name="deped_email" value="<?= e($person['deped_email']??'') ?>"></div>
      <div><label>Personal email</label><input type="email" name="personal_email" value="<?= e($person['personal_email']??'') ?>"></div>
      <div><label>Primary mobile</label><input name="mobile_1" value="<?= e($person['mobile_1']??'') ?>"></div>
      <div><label>Secondary mobile</label><input name="mobile_2" value="<?= e($person['mobile_2']??'') ?>"></div>
      <div><label>Date hired</label><input type="date" name="date_hired" value="<?= e($person['date_hired']??'') ?>"></div>
      <div><label>Fund source</label><input name="fund_source" value="<?= e($person['fund_source']??'') ?>"></div>
      <div><label>OIC office</label><input name="oic_office" value="<?= e($person['oic_office']??'') ?>"></div>
      <div><label>Separation date</label><input type="date" name="separation_date" value="<?= e($person['separation_date']??'') ?>"></div>
      <div><label>Separation cause</label><input name="separation_cause" value="<?= e($person['separation_cause']??'') ?>"></div>
      <div><label>Transferred from</label><input name="transferred_from" value="<?= e($person['transferred_from']??'') ?>"></div>
      <?php if($person): personnelTransferControl($pdo); endif; ?>
      <div class="wide"><label class="check-option"><input id="personnel-is-oic" type="checkbox" name="is_oic" value="1" <?= !empty($person['is_oic'])?'checked':'' ?>> Officer-in-Charge (OIC)</label><div class="muted">Head Teacher and Principal positions are automatically marked OIC.</div><label class="check-option"><input type="checkbox" name="inactive" value="1" <?= !empty($person['inactive'])?'checked':'' ?>> Inactive personnel record</label></div>
    </div>
    <div class="actions" style="margin-top:18px"><button class="btn" type="submit"><?= $person?'Update Personnel':'Save Personnel' ?></button><a class="btn secondary" href="<?= e($personnelReturnUrl) ?>">Cancel</a></div>
  </form>
  <script>
  (()=>{const position=document.getElementById('personnel-position'),oic=document.getElementById('personnel-is-oic');if(!position||!oic)return;const sync=()=>{const required=/\b(head\s+teacher|principal)\b/i.test(position.value);if(required){oic.checked=true;oic.disabled=true;}else{oic.disabled=false;}};position.addEventListener('input',sync);sync();})();
  </script>
</section>
<?php endif; ?>
