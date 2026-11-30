<?php
ensureSchoolAccessHistoryTable($pdo);
$historySearch=trim((string)($_GET['q']??''));
$historyArea=trim((string)($_GET['area']??''));
$historyMethod=trim((string)($_GET['method']??''));
if(!in_array($historyMethod,['','google','password','password_setup'],true)){$historyMethod='';}
$historyPage=max(1,filter_input(INPUT_GET,'p',FILTER_VALIDATE_INT)?:1);
$historyPageSize=50;
$historyWhere=[];$historyParams=[];
if($historySearch!==''){$historyWhere[]='(s.school_name LIKE ? OR s.school_id LIKE ? OR h.account_email LIKE ? OR s.district LIKE ?)';for($i=0;$i<4;$i++){$historyParams[]='%'.$historySearch.'%';}}
if($historyArea!==''){$historyWhere[]='s.area=?';$historyParams[]=$historyArea;}
if($historyMethod!==''){$historyWhere[]='h.login_method=?';$historyParams[]=$historyMethod;}
$historySqlWhere=$historyWhere?' WHERE '.implode(' AND ',$historyWhere):'';
$countStmt=$pdo->prepare('SELECT COUNT(*) FROM school_access_history h JOIN schools s ON s.id=h.school_id'.$historySqlWhere);
$countStmt->execute($historyParams);$historyTotal=(int)$countStmt->fetchColumn();
$historyPages=max(1,(int)ceil($historyTotal/$historyPageSize));$historyPage=min($historyPage,$historyPages);$historyOffset=($historyPage-1)*$historyPageSize;
$historyStmt=$pdo->prepare('SELECT h.*,s.school_id school_code,s.school_name,s.area,s.district FROM school_access_history h JOIN schools s ON s.id=h.school_id'.$historySqlWhere.' ORDER BY h.accessed_at DESC,h.id DESC LIMIT '.$historyPageSize.' OFFSET '.$historyOffset);
$historyStmt->execute($historyParams);$historyRows=$historyStmt->fetchAll();
$historyToday=(int)$pdo->query('SELECT COUNT(*) FROM school_access_history WHERE accessed_at>=CURRENT_DATE')->fetchColumn();
$historyUnique=(int)$pdo->query('SELECT COUNT(DISTINCT school_id) FROM school_access_history')->fetchColumn();
$historyLast7=dbIsMysql($pdo)?(int)$pdo->query('SELECT COUNT(*) FROM school_access_history WHERE accessed_at>=DATE_SUB(CURRENT_TIMESTAMP,INTERVAL 7 DAY)')->fetchColumn():(int)$pdo->query("SELECT COUNT(*) FROM school_access_history WHERE accessed_at>=datetime('now','-7 days')")->fetchColumn();
$historyAreas=$pdo->query('SELECT DISTINCT area FROM schools WHERE TRIM(area)<>"" ORDER BY (area+0),area')->fetchAll(PDO::FETCH_COLUMN);
$historyUrl=static function(array $changes)use($historySearch,$historyArea,$historyMethod,$historyPage):string{return 'index.php?'.http_build_query(array_merge(['page'=>'school-access-history','q'=>$historySearch,'area'=>$historyArea,'method'=>$historyMethod,'p'=>$historyPage],$changes));};
$deviceLabel=static function(string $agent):string{
  $browser=str_contains($agent,'Edg/')?'Edge':(str_contains($agent,'Chrome/')?'Chrome':(str_contains($agent,'Firefox/')?'Firefox':(str_contains($agent,'Safari/')?'Safari':'Other browser')));
  $device=preg_match('/Android|iPhone|iPad|Mobile/i',$agent)?'Mobile / tablet':'Desktop';
  return $browser.' · '.$device;
};
?>
<section class="cards">
  <div class="card"><span>Total Sign-ins</span><strong><?= number_format($historyTotal) ?></strong><small>matching the current filters</small></div>
  <div class="card"><span>Today</span><strong><?= number_format($historyToday) ?></strong><small>successful school sign-ins</small></div>
  <div class="card"><span>Last 7 Days</span><strong><?= number_format($historyLast7) ?></strong><small>recent portal access</small></div>
  <div class="card"><span>Schools Seen</span><strong><?= number_format($historyUnique) ?></strong><small>unique schools with history</small></div>
</section>
<section class="panel">
  <div class="panel-head"><div><h2>School sign-in history</h2><p class="subtitle">A record is created after each successful school portal authentication.</p></div></div>
  <form method="get" class="filters"><input type="hidden" name="page" value="school-access-history"><label>Search<input name="q" value="<?= e($historySearch) ?>" placeholder="School, ID, email, or district"></label><label>Area<select name="area"><option value="">All areas</option><?php foreach($historyAreas as $area): ?><option value="<?= e((string)$area) ?>" <?= (string)$area===$historyArea?'selected':'' ?>>Area <?= e((string)$area) ?></option><?php endforeach; ?></select></label><label>Method<select name="method"><option value="">All methods</option><option value="google" <?= $historyMethod==='google'?'selected':'' ?>>Google</option><option value="password" <?= $historyMethod==='password'?'selected':'' ?>>Password</option><option value="password_setup" <?= $historyMethod==='password_setup'?'selected':'' ?>>Password setup</option></select></label><button class="btn" type="submit"><span class="button-icon-symbol" aria-hidden="true">search</span>Filter</button><?php if($historySearch!==''||$historyArea!==''||$historyMethod!==''): ?><a class="btn secondary" href="index.php?page=school-access-history">Clear</a><?php endif; ?></form>
  <div class="table-wrap"><table><thead><tr><th>Accessed</th><th>School</th><th>Account</th><th>Method</th><th>IP Address</th><th>Browser / Device</th></tr></thead><tbody>
  <?php foreach($historyRows as $row): ?><tr><td><strong><?= e(date('M j, Y',strtotime((string)$row['accessed_at']))) ?></strong><div class="muted"><?= e(date('g:i:s A',strtotime((string)$row['accessed_at']))) ?></div></td><td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= (int)$row['school_id'] ?>"><?= e((string)$row['school_name']) ?></a><div class="muted"><?= e((string)$row['school_code']) ?> · Area <?= e((string)$row['area']) ?> · <?= e((string)$row['district']) ?></div></td><td><?= e((string)$row['account_email']) ?></td><td><span class="badge"><?= e(ucwords(str_replace('_',' ',(string)$row['login_method']))) ?></span></td><td><?= e((string)($row['ip_address']?:'Not available')) ?></td><td><?= e($deviceLabel((string)$row['user_agent'])) ?><div class="muted access-agent" title="<?= e((string)$row['user_agent']) ?>"><?= e(mb_strimwidth((string)$row['user_agent'],0,75,'…')) ?></div></td></tr><?php endforeach; ?>
  <?php if(!$historyRows): ?><tr><td colspan="6" class="empty">No school sign-ins have been recorded<?= $historySearch!==''||$historyArea!==''||$historyMethod!==''?' for these filters':' yet' ?>. New successful logins will appear here.</td></tr><?php endif; ?>
  </tbody></table></div>
  <?php if($historyPages>1): ?><div class="pagination"><span>Page <?= $historyPage ?> of <?= $historyPages ?> · <?= number_format($historyTotal) ?> sign-ins</span><div class="actions"><?php if($historyPage>1): ?><a class="btn secondary small" href="<?= e($historyUrl(['p'=>$historyPage-1])) ?>">Previous</a><?php endif; ?><?php if($historyPage<$historyPages): ?><a class="btn secondary small" href="<?= e($historyUrl(['p'=>$historyPage+1])) ?>">Next</a><?php endif; ?></div></div><?php endif; ?>
</section>
