<?php
require_once __DIR__.'/../includes/district-psds.php';
$leadQ=trim((string)($_GET['q']??''));
$leadArea=trim((string)($_GET['area']??''));
$leadDistrict=trim((string)($_GET['district']??''));
$conditions=[];$args=[];
if($leadQ!==''){$conditions[]='(s.school_name LIKE ? OR s.school_id LIKE ? OR d.school_head LIKE ? OR d.inventory_clerk LIKE ? OR d.network_administrator LIKE ?)';for($i=0;$i<5;$i++)$args[]='%'.$leadQ.'%';}
if($leadArea!==''){$conditions[]='s.area=?';$args[]=$leadArea;}
if($leadDistrict!==''){$conditions[]='s.district=?';$args[]=$leadDistrict;}
$query=$pdo->prepare('SELECT s.id,s.school_id,s.school_name,s.area,s.district,d.school_head,d.inventory_clerk,d.network_administrator FROM schools s LEFT JOIN school_details d ON d.school_id=s.id'.($conditions?' WHERE '.implode(' AND ',$conditions):'').' ORDER BY s.area,s.district,s.school_name');
$query->execute($args);$leadSchools=$query->fetchAll(PDO::FETCH_ASSOC);
$contacts=$pdo->query('SELECT p.*,s.district FROM school_personnel p JOIN schools s ON s.id=p.school_id WHERE p.inactive=0 AND (LOWER(p.position) LIKE "%principal%" OR LOWER(p.position) LIKE "%head teacher%" OR LOWER(p.position) LIKE "%district supervisor%" OR LOWER(TRIM(p.position))="psds") ORDER BY p.full_name')->fetchAll(PDO::FETCH_ASSOC);
$heads=[];$supervisors=[];
foreach($contacts as $c){$c=properPersonnel($c);$position=strtolower((string)$c['position']);if(str_contains($position,'district supervisor')||trim($position)==='psds'){$key=trim((string)$c['employee_id'])?:strtolower(trim((string)$c['full_name']));$supervisors[strtolower(trim((string)$c['district']))][$key]=$c;}else{$heads[(int)$c['school_id']][]=$c;}}
$areas=$pdo->query('SELECT DISTINCT area FROM schools WHERE area<>"" ORDER BY area')->fetchAll(PDO::FETCH_COLUMN);
$districtOptions=$pdo->query('SELECT DISTINCT district FROM schools WHERE district<>"" ORDER BY district')->fetchAll(PDO::FETCH_COLUMN);
$renderContact=static function(array $person):void { ?>
<div><strong><?= e(personDisplayName($person['full_name'])) ?></strong><div class="muted"><?= e((string)$person['position']) ?></div>
<?php if($person['deped_email']):?><div><a href="mailto:<?= e((string)$person['deped_email']) ?>"><?= e((string)$person['deped_email']) ?></a></div><?php endif;?>
<?php if($person['mobile_1']):?><div class="muted"><?= e((string)$person['mobile_1']) ?></div><?php endif;?></div>
<?php }; ?>
<section class="panel"><div class="panel-head"><div><h2>School leadership and ICT contacts</h2><p class="subtitle">Contacts for DCP coordination, equipment accountability, inventory validation, and network support. Profile contacts are shown as recorded; no ICT designation is inferred.</p></div></div>
<form method="get" class="filters"><input type="hidden" name="page" value="leadership-directory"><input name="q" value="<?= e($leadQ) ?>" aria-label="Search schools or profile contacts" placeholder="Search school, ID, or profile contact">
<select name="area" aria-label="Area"><option value="">All areas</option><?php foreach($areas as $a):?><option value="<?= e((string)$a) ?>" <?= $a===$leadArea?'selected':'' ?>>Area <?= e((string)$a) ?></option><?php endforeach;?></select>
<select name="district" aria-label="District"><option value="">All districts</option><?php foreach($districtOptions as $d):?><option value="<?= e((string)$d) ?>" <?= $d===$leadDistrict?'selected':'' ?>><?= e((string)$d) ?></option><?php endforeach;?></select>
<button class="btn" type="submit">Filter</button><a class="btn secondary" href="index.php?page=leadership-directory">Clear</a></form>
<p class="muted"><?= number_format(count($leadSchools)) ?> schools · Contact details depend on the latest applied personnel deployments and school profiles.</p>
<div id="leadership-list" class="table-wrap"><table data-no-pagination><?php $pagedRows=pagedList($leadSchools,['School'=>'school_name','Area / District'=>static fn($s)=>$s['area'].' '.$s['district'],'PSDS'=>static fn($s)=>(string)currentDistrictPsds((string)$s['district']),'School leadership'=>static fn($s)=>(string)($heads[(int)$s['id']][0]['full_name']??$s['school_head']),'Inventory contact'=>'inventory_clerk','Network administrator'=>'network_administrator','Action'=>null],'schools','leadership-list'); ?><thead><tr><?= $pagedRows['head'] ?></tr></thead><tbody>
<?php foreach($pagedRows['rows'] as $school):?><tr><td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= (int)$school['id'] ?>"><?= e((string)$school['school_name']) ?></a><div class="muted"><?= e((string)$school['school_id']) ?></div></td><td>Area <?= e((string)$school['area']) ?><div class="muted"><?= e((string)$school['district']) ?></div></td>
<td><?php $currentPsds=currentDistrictPsds((string)$school['district']); ?><strong><?= e($currentPsds ?: ($currentPsds === '' ? 'Not designated in current roster' : 'District requires roster mapping')) ?></strong></td>
<td><?php $list=$heads[(int)$school['id']]??[];if($list){foreach($list as $person)$renderContact($person);}else{echo e(personDisplayName($school['school_head'])?:'Not recorded');}?></td>
<td><?= e(personDisplayName($school['inventory_clerk'])?:'Not recorded') ?></td><td><?= e(personDisplayName($school['network_administrator'])?:'Not recorded') ?></td>
<td><a class="btn secondary small" href="index.php?page=school-form&amp;id=<?= (int)$school['id'] ?>">Update contacts</a></td></tr><?php endforeach;?>
<?php if(!$leadSchools):?><tr><td class="empty" colspan="7">No schools match these filters.</td></tr><?php endif;?></tbody></table></div>
<?= $pagedRows['foot'] ?></section>
