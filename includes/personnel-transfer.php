<?php
function personnelTransferDestination(PDO $pdo,int $personId,int $sourceId,string $employeeId):array {
    if(empty($_POST['transfer_enabled']))return [$sourceId,null];
    if($personId<1)throw new RuntimeException('Save the personnel record before transferring it.');
    $owner=$pdo->prepare('SELECT id FROM school_personnel WHERE id=? AND school_id=?');$owner->execute([$personId,$sourceId]);
    if(!$owner->fetchColumn())throw new RuntimeException('Personnel is no longer assigned to this school.');
    $code=trim((string)($_POST['transfer_school_code']??''));
    $lookup=$pdo->prepare('SELECT id,school_id,school_name FROM schools WHERE school_id=?');$lookup->execute([$code]);$target=$lookup->fetch(PDO::FETCH_ASSOC);
    if(!$target||(int)$target['id']===$sourceId)throw new RuntimeException('Choose a different school from the School Registry.');
    if($employeeId!==''){$dup=$pdo->prepare('SELECT id FROM school_personnel WHERE school_id=? AND LOWER(TRIM(employee_id))=LOWER(TRIM(?)) AND id<>?');$dup->execute([$target['id'],$employeeId,$personId]);if($dup->fetchColumn())throw new RuntimeException('This employee already has a record at the destination school. Resolve the duplicate before transferring.');}
    return [(int)$target['id'],$target];
}
function personnelTransferControl(PDO $pdo):void {
    $options=$pdo->query('SELECT school_id,school_name FROM schools ORDER BY school_name')->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <div class="wide"><label class="check-option"><input type="checkbox" name="transfer_enabled" value="1" onchange="const s=this.closest('div').querySelector('select');s.disabled=!this.checked;s.required=this.checked;"> Transfer to another school</label>
    <select name="transfer_school_code" disabled aria-label="Destination School ID and school name"><option value="">Choose School ID — School name</option><?php foreach($options as $o):?><option value="<?= e((string)$o['school_id']) ?>"><?= e($o['school_id'].' — '.$o['school_name']) ?></option><?php endforeach;?></select>
    <div class="muted">Saving moves this personnel record to the selected school. Equipment assignments are not transferred.</div></div>
    <?php
}
