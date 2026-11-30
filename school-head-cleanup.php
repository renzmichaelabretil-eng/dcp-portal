<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require __DIR__.'/lib/db.php';
if(empty($_SESSION['authenticated'])){header('Location: admin-login.php');exit;}
$pdo=db();$_SESSION['head_cleanup_csrf']??=bin2hex(random_bytes(24));
function headNameTokens(string $name):array{
 $name=preg_replace('/\s+-\s+\d.*$/','',$name);
 $name=strtoupper((string)iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$name));
 preg_match_all('/[A-Z]+/',$name,$m);$tokens=array_values(array_filter($m[0],fn($v)=>!in_array($v,['JR','SR','II','III','IV'],true)));sort($tokens);return $tokens;
}
function headPhone(string $phone):string{return preg_replace('/\D/','',$phone)===''?'':substr(preg_replace('/\D/','',$phone),-10);}
$error='';$merged=0;$pairs=[];$review=[];
try{
 $rows=$pdo->query('SELECT p.*,s.school_name FROM school_personnel p JOIN schools s ON s.id=p.school_id ORDER BY p.school_id,p.id')->fetchAll(PDO::FETCH_ASSOC);
 $bySchool=[];foreach($rows as $r)$bySchool[(int)$r['school_id']][]=$r;
 foreach($bySchool as $people){
  foreach($people as $a){
   if(trim((string)$a['employee_id'])!=='')continue;
   if(!preg_match('/principal|head teacher|school head/i',(string)$a['position']))continue;
   $names=headNameTokens((string)$a['full_name']);$phone=headPhone((string)$a['mobile_1']);$matches=[];
   foreach($people as $b){
    if($a['id']===$b['id']||trim((string)$b['employee_id'])==='')continue;
    if(!preg_match('/principal|head teacher|school head/i',(string)$b['position']))continue;
    $other=headNameTokens((string)$b['full_name']);$common=array_intersect($names,$other);
    $sameName=count($names)>=3&&$names===$other;
    $samePhone=$phone!==''&&strlen($phone)===10&&$phone===headPhone((string)$b['mobile_1']);
    $sameEmail=trim((string)$a['deped_email'])!==''&&strcasecmp(trim((string)$a['deped_email']),trim((string)$b['deped_email']))===0;
    if($sameName||(($samePhone||$sameEmail)&&count($common)>=2))$matches[]=$b;
   }
   if(count($matches)===1)$pairs[]=[$a,$matches[0]];
   elseif(count($matches)>1)$review[]=$a['school_name'].' — '.$a['full_name'].' has multiple possible employee records';
  }
 }
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!hash_equals($_SESSION['head_cleanup_csrf'],(string)($_POST['csrf']??'')))throw new RuntimeException('Session expired. Reload and try again.');
  if(empty($_POST['backup']))throw new RuntimeException('Confirm your database backup first.');
  $refs=$pdo->query("SELECT TABLE_NAME t,COLUMN_NAME c FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='school_personnel' AND REFERENCED_COLUMN_NAME='id'")->fetchAll(PDO::FETCH_ASSOC);
  $pdo->beginTransaction();
  foreach($pairs as [$duplicate,$keeper]){
   $lock=$pdo->prepare('SELECT * FROM school_personnel WHERE id IN (?,?) FOR UPDATE');$lock->execute([$duplicate['id'],$keeper['id']]);$fresh=[];foreach($lock->fetchAll(PDO::FETCH_ASSOC) as $r)$fresh[(int)$r['id']]=$r;
   if(count($fresh)!==2)continue;$a=$fresh[(int)$duplicate['id']];$b=$fresh[(int)$keeper['id']];
   if($a['school_id']!=$b['school_id']||trim((string)$a['employee_id'])!==''||trim((string)$b['employee_id'])==='')throw new RuntimeException('Personnel changed during cleanup. Reload the preview.');
   $changes=[];foreach(['first_name','middle_name','last_name','suffix','mobile_1','mobile_2','deped_email','personal_email','date_hired','fund_source','plantilla_item_number','oic_office'] as $field){if(array_key_exists($field,$b)&&trim((string)($b[$field]??''))===''&&trim((string)($a[$field]??''))!=='')$changes[$field]=$a[$field];}
   if($changes)$pdo->prepare('UPDATE school_personnel SET '.implode(',',array_map(fn($k)=>$k.'=?',array_keys($changes))).',updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([...array_values($changes),$b['id']]);
   foreach($refs as $ref){if(!preg_match('/^[A-Za-z0-9_]+$/',$ref['t'].$ref['c']))throw new RuntimeException('Unsupported database reference');$pdo->prepare('UPDATE `'.$ref['t'].'` SET `'.$ref['c'].'`=? WHERE `'.$ref['c'].'`=?')->execute([$b['id'],$a['id']]);}
   $pdo->prepare('DELETE FROM school_personnel WHERE id=?')->execute([$a['id']]);$merged++;
  }
  $pdo->commit();
 }
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$error=$e->getMessage();$merged=0;}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>School head duplicate cleanup</title><?php dcpStyles();?></head><body><main style="max-width:1100px;margin:auto;padding:32px"><h1>School head duplicate cleanup</h1><p>Same-school duplicates only. Employee-ID records are retained. Personnel covering different schools remain assigned to each school.</p>
<?php if($error):?><p role="alert"><?= e($error) ?></p><?php elseif($_SERVER['REQUEST_METHOD']==='POST'):?><p role="status"><?= $merged ?> duplicate records merged successfully.</p><a href="school-head-cleanup.php">Check remaining duplicates</a><?php else:?>
<p><?= count($pairs) ?> duplicate records proposed for merging.</p><form method="post"><input type="hidden" name="csrf" value="<?= e($_SESSION['head_cleanup_csrf']) ?>"><label><input type="checkbox" name="backup" required> I have exported a current database backup.</label><button class="btn" type="submit">Merge listed duplicates</button></form>
<div class="table-wrap"><table><thead><tr><th>School</th><th>Duplicate to remove</th><th>Employee record to keep</th><th>Employee ID</th></tr></thead><tbody><?php foreach($pairs as [$a,$b]):?><tr><td><?= e($a['school_name']) ?></td><td><?= e($a['full_name']) ?></td><td><?= e($b['full_name']) ?></td><td><?= e((string)$b['employee_id']) ?></td></tr><?php endforeach;?></tbody></table></div>
<?php endif;?><ul><?php foreach($review as $r):?><li><?= e($r) ?></li><?php endforeach;?></ul></main></body></html>
