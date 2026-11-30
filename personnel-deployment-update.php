<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require __DIR__.'/lib/db.php';
if (empty($_SESSION['authenticated'])) { header('Location: admin-login.php'); exit; }
$pdo=db();
set_time_limit(600);
function deploymentTokens(string $name): array {
    static $cache=[];
    if(isset($cache[$name]))return $cache[$name];
    $original=$name;
    $name=preg_replace('/\s+-\s+\d.*$/u','',$name);
    $name=strtoupper((string)iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$name));
    preg_match_all('/[A-Z0-9]+/',$name,$m);return $cache[$original]=$m[0];
}
function deploymentMatch(string $a,string $b):bool {
    $a=deploymentTokens($a);$b=deploymentTokens($b);
    if(count($a)!==count($b))return false;
    usort($a,fn($x,$y)=>strlen($y)<=>strlen($x));
    foreach($a as $token){$found=false;foreach($b as $i=>$other){if($token===$other||(min(strlen($token),strlen($other))===1&&$token[0]===$other[0])){unset($b[$i]);$found=true;break;}}if(!$found)return false;}
    return true;
}
$_SESSION['deployment_csrf']??=bin2hex(random_bytes(24));
$error='';$result=null;
try {
 $records=json_decode((string)file_get_contents(__DIR__.'/data/directory-deployment-update.json'),true,512,JSON_THROW_ON_ERROR);
 $schools=$pdo->query('SELECT id,school_id,school_name,district FROM schools')->fetchAll(PDO::FETCH_ASSOC);
 $people=$pdo->query('SELECT * FROM school_personnel')->fetchAll(PDO::FETCH_ASSOC);
 $nameIndex=[];$emailIndex=[];
 foreach($people as $i=>$person){
  foreach(array_unique(deploymentTokens((string)$person['full_name'])) as $token){if(strlen($token)>1)$nameIndex[$token][]=$i;}
  $email=strtolower(trim((string)$person['deped_email']));if($email!=='')$emailIndex[$email][]=$i;
 }
 $groups=[];$centralReview=[];
 foreach($records as $r){$k=$r['role'].'|'.implode(' ',deploymentTokens($r['name']));$groups[$k]['record']=$r;
 if(isset($r['district'])){
  $central=array_values(array_filter($schools,fn($s)=>deploymentMatch($r['district'],(string)$s['district'])&&preg_match('/\bCENTRAL\b/i',(string)$s['school_name'])));
  if(count($central)===1){$groups[$k]['schools'][(int)$central[0]['id']]=$r;}
  else{$centralReview[]=$r['name'].' — '.$r['district'].': '.count($central).' central schools found; assignment requires confirmation';$groups[$k]['uncertain']=true;}
 }else{foreach($schools as $s){if(isset($r['school'])&&(string)$s['school_id']===$r['school'])$groups[$k]['schools'][(int)$s['id']]=$r;}}
 }
 $plan=[];$review=$centralReview;
 foreach($groups as $g){$r=$g['record'];if(!empty($g['uncertain']))continue;$targets=$g['schools']??[];if(!$targets){$review[]=$r['name'].' — school/district missing';continue;}
 $candidateIds=[];
 foreach(deploymentTokens($r['name']) as $token){if(strlen($token)>1)foreach($nameIndex[$token]??[] as $i)$candidateIds[$i]=true;}
 foreach($emailIndex[strtolower(trim((string)($r['email']??'')))]??[] as $i)$candidateIds[$i]=true;
 $matches=[];
 foreach(array_keys($candidateIds) as $i){$p=$people[$i];if(deploymentMatch($r['name'],(string)$p['full_name'])||(!empty($r['email'])&&strtolower(trim((string)$p['deped_email']))===strtolower(trim($r['email']))))$matches[]=$p;}
 $ids=array_unique(array_filter(array_column($matches,'employee_id')));
 if(count($ids)>1){$review[]=$r['name'].' — conflicting employee identities';continue;}
 $plan[]=[$r,$targets,$matches];}
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!hash_equals($_SESSION['deployment_csrf'],(string)($_POST['csrf']??'')))throw new RuntimeException('Session expired. Reload this page.');
  if(empty($_POST['backup_confirmed']))throw new RuntimeException('Confirm your database backup first.');
  $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
  $columns=$driver==='sqlite'?array_column($pdo->query('PRAGMA table_info(school_personnel)')->fetchAll(PDO::FETCH_ASSOC),'name'):array_column($pdo->query('SHOW COLUMNS FROM school_personnel')->fetchAll(PDO::FETCH_ASSOC),'Field');
  if(!in_array('plantilla_item_number',$columns,true))$pdo->exec('ALTER TABLE school_personnel ADD COLUMN plantilla_item_number VARCHAR(255) NULL');
  $refs=[];
  if($driver==='mysql'){$refs=$pdo->query("SELECT TABLE_NAME t,COLUMN_NAME c FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='school_personnel' AND REFERENCED_COLUMN_NAME='id'")->fetchAll(PDO::FETCH_ASSOC);}
  else{foreach($pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN) as $t){if(!preg_match('/^[a-zA-Z0-9_]+$/',$t))continue;foreach($pdo->query('PRAGMA foreign_key_list('.$t.')') as $fk)if($fk['table']==='school_personnel')$refs[]=['t'=>$t,'c'=>$fk['from']];}}
  $pdo->beginTransaction();$result=['updated'=>0,'added'=>0,'moved'=>0,'removed'=>0];
  foreach($plan as [$r,$targets,$matches]){
   // Re-read identities after previous groups have moved or merged records.
   $matchIds=array_column($matches,'id');
   if($matchIds){$fresh=$pdo->prepare('SELECT * FROM school_personnel WHERE id IN ('.implode(',',array_fill(0,count($matchIds),'?')).')');$fresh->execute($matchIds);$matches=$fresh->fetchAll(PDO::FETCH_ASSOC);}
   $template=$matches[0]??[];$employee=$template['employee_id']??null;
   // Never move an employee onto another person's occupied school/employee key.
   $conflict=false;
   foreach($targets as $sid=>$unused){
    foreach(array_unique(array_filter(array_column($matches,'employee_id'))) as $eid){
     $occupied=$pdo->prepare('SELECT id FROM school_personnel WHERE school_id=? AND employee_id=?');$occupied->execute([$sid,$eid]);
     foreach($occupied->fetchAll(PDO::FETCH_COLUMN) as $occupiedId){if(!in_array((int)$occupiedId,array_map('intval',array_column($matches,'id')),true))$conflict=true;}
    }
   }
   if($conflict){$review[]=$r['name'].' — destination employee ID belongs to an unmatched record';continue;}
   $old=array_values(array_filter($matches,fn($p)=>!isset($targets[(int)$p['school_id']])));$retained=[];
   foreach($targets as $sid=>$details){$at=array_values(array_filter($matches,fn($p)=>(int)$p['school_id']===$sid));
    // Prefer the established employee-ID record over an unnamed-ID duplicate.
    usort($at,fn($a,$b)=>(!empty($b['employee_id']))<=>(!empty($a['employee_id'])));
    $p=$at[0]??null;
    if(!$p&&$old){$p=array_shift($old);$result['moved']++;}
    $values=['school_id'=>$sid,'position'=>$details['position'],'inactive'=>0];
    foreach(['plantilla'=>'plantilla_item_number','email'=>'deped_email','mobile'=>'mobile_1'] as $from=>$to)if(!empty($details[$from]))$values[$to]=$details[$from];
    if($p){$id=(int)$p['id'];$sql='UPDATE school_personnel SET '.implode(',',array_map(fn($k)=>$k.'=?',array_keys($values))).',updated_at=CURRENT_TIMESTAMP WHERE id=?';$pdo->prepare($sql)->execute([...array_values($values),$id]);$result['updated']++;}
    else{$values+=['employee_id'=>$employee,'full_name'=>$r['name']];$pdo->prepare('INSERT INTO school_personnel ('.implode(',',array_keys($values)).') VALUES ('.implode(',',array_fill(0,count($values),'?')).')')->execute(array_values($values));$id=(int)$pdo->lastInsertId();$result['added']++;}
    $retained[]=$id;
   }
   foreach($matches as $p){if(in_array((int)$p['id'],$retained,true))continue;
    foreach($refs as $ref){if(!preg_match('/^[a-zA-Z0-9_]+$/',$ref['t'].$ref['c']))throw new RuntimeException('Unsupported reference name');$pdo->prepare('UPDATE `'.$ref['t'].'` SET `'.$ref['c'].'`=? WHERE `'.$ref['c'].'`=?')->execute([$retained[0],$p['id']]);}
    $pdo->prepare('DELETE FROM school_personnel WHERE id=?')->execute([$p['id']]);$result['removed']++;}
  }
  $pdo->commit();
 }
}catch(Throwable $ex){if($pdo->inTransaction())$pdo->rollBack();$error=$ex->getMessage();}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Deployment update</title><?php dcpStyles(); ?></head><body><main style="max-width:1000px;margin:auto;padding:32px"><h1>Personnel deployment update</h1><p>Uses the same database connection as this portal.</p>
<?php if($error):?><p role="alert"><?= e($error) ?></p><?php else:?>
<p>Database driver: <?= e((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) ?>.</p>
<p><?= count($plan) ?> personnel identities ready. <?= count($review) ?> cases need review.</p>
<?php if($result):?><h2>Update completed</h2><pre><?= e(json_encode($result,JSON_PRETTY_PRINT)) ?></pre><a href="index.php?page=personnel-directory">Open personnel directory</a><?php else:?><form method="post"><input type="hidden" name="csrf" value="<?= e($_SESSION['deployment_csrf']) ?>"><label><input type="checkbox" name="backup_confirmed" required> I have exported a backup of the portal database.</label><p>Apply current assignments, retain multiple-school coverage, and remove former assignments. Uncertain identities are skipped.</p><button class="btn" type="submit">Apply deployment update</button></form><?php endif;?>
<details><summary>Review cases</summary><ul><?php foreach($review as $r):?><li><?= e($r) ?></li><?php endforeach;?></ul></details>
<?php endif;?></main></body></html>
