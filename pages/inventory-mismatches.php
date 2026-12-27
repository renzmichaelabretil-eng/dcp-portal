<?php
$mismatchQ=trim((string)($_GET['q']??''));$mismatchArea=trim((string)($_GET['area']??''));
$areas=$pdo->query('SELECT DISTINCT area FROM schools WHERE area<>"" ORDER BY (area+0),area')->fetchAll(PDO::FETCH_COLUMN);
$where=[];$params=[];
if($mismatchArea!==''){$where[]='s.area=?';$params[]=$mismatchArea;}
if($mismatchQ!==''){$where[]='(s.school_name LIKE ? OR s.school_id LIKE ? OR r.package_type LIKE ?)';array_push($params,"%$mismatchQ%","%$mismatchQ%","%$mismatchQ%");}
$sql='WITH checked AS (
 SELECT r.id receipt_id,r.school_id,r.program_year,r.package_type,r.quantity package_quantity,
  CASE WHEN LOWER(r.package_type) LIKE "%e-learning cart%" OR LOWER(r.package_type)="elc" THEN r.quantity*47
       WHEN LOWER(r.package_type) LIKE "%laptop for teacher%" OR LOWER(r.package_type) LIKE "%l4t%" THEN r.quantity
       WHEN LOWER(r.package_type) LIKE "%smart tv%" THEN r.quantity END expected_items,
  (SELECT COUNT(*) FROM receipt_assets a WHERE a.receipt_id=r.id) uploaded_items
 FROM receipts r WHERE LOWER(r.package_type) LIKE "%e-learning cart%" OR LOWER(r.package_type)="elc"
 OR LOWER(r.package_type) LIKE "%laptop for teacher%" OR LOWER(r.package_type) LIKE "%l4t%" OR LOWER(r.package_type) LIKE "%smart tv%"
)
SELECT c.*,s.id school_db_id,s.school_id school_code,s.school_name,s.area,s.district
FROM checked c JOIN schools s ON s.id=c.school_id WHERE c.expected_items<>c.uploaded_items'.($where?' AND '.implode(' AND ',$where):'').' ORDER BY s.area,s.district,s.school_name,c.program_year DESC,c.package_type';
$stmt=$pdo->prepare($sql);$stmt->execute($params);$rows=$stmt->fetchAll();
$schoolCount=count(array_unique(array_column($rows,'school_id')));
$mismatchReturnUrl=currentAdminUrl();
?>
<section class="panel">
 <div class="panel-head"><div><h2>Package and serialized-item mismatches</h2><p class="subtitle">Reconciles only package types with a defined item-count rule. DCP Equipment and connectivity packages are excluded until their bundle contents are defined.</p></div><a class="btn secondary" href="index.php"><span class="material-symbols-outlined" aria-hidden="true">arrow_back</span> Dashboard</a></div>
 <div class="summary-strip"><span class="summary-chip"><strong><?= number_format($schoolCount) ?></strong> affected schools</span><span class="summary-chip"><strong><?= number_format(count($rows)) ?></strong> package records</span><span class="summary-chip">eLC: <strong>47 items per bundle</strong></span><span class="summary-chip">L4T / Smart TV: <strong>receipt quantity</strong></span></div>
 <form class="filters" method="get"><input type="hidden" name="page" value="inventory-mismatches"><input name="q" value="<?= e($mismatchQ) ?>" placeholder="Search school, ID, or package"><select name="area"><option value="">All areas</option><?php foreach($areas as $area): ?><option value="<?= e($area) ?>" <?= $mismatchArea===$area?'selected':'' ?>>Area <?= e($area) ?></option><?php endforeach; ?></select><button class="btn">Filter</button><a class="btn secondary" href="index.php?page=inventory-mismatches">Clear</a></form>
 <div id="mismatch-list" class="table-wrap"><table data-no-pagination><?php $pagedRows=pagedList($rows,['School'=>'school_name','Year / Package'=>static fn($r)=>$r['program_year'].' '.$r['package_type'],'Package Qty'=>'package_quantity','Expected Items'=>'expected_items','Uploaded Items'=>'uploaded_items','Difference'=>static fn($r)=>(int)$r['uploaded_items']-(int)$r['expected_items'],'Status'=>static fn($r)=>(int)$r['uploaded_items']-(int)$r['expected_items'],'Action'=>null],'package records','mismatch-list'); ?><thead><tr><?= $pagedRows['head'] ?></tr></thead><tbody>
 <?php foreach($pagedRows['rows'] as $row): $difference=(int)$row['uploaded_items']-(int)$row['expected_items']; ?><tr><td><a class="school-name" href="index.php?page=school-profile&id=<?= $row['school_db_id'] ?>"><?= e($row['school_name']) ?></a><div class="muted"><?= e($row['school_code']) ?> · Area <?= e($row['area']) ?> · <?= e($row['district']) ?></div></td><td><strong><?= e(packageYear($row['program_year'])) ?></strong><div class="muted"><?= e($row['package_type']) ?></div></td><td><?= number_format((int)$row['package_quantity']) ?></td><td><strong><?= number_format((int)$row['expected_items']) ?></strong></td><td><strong><?= number_format((int)$row['uploaded_items']) ?></strong></td><td><?= $difference>0?'+':'' ?><?= number_format($difference) ?></td><td><span class="badge issue"><?= $difference<0?'Missing '.number_format(abs($difference)):'Excess '.number_format($difference) ?></span></td><td><div class="actions"><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=asset-bulk-upload&receipt_id='.(int)$row['receipt_id'],$mismatchReturnUrl)) ?>">Upload Items</a><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=receipt-form&id='.(int)$row['receipt_id'],$mismatchReturnUrl)) ?>">Edit Package</a></div></td></tr><?php endforeach; ?>
 <?php if(!$rows): ?><tr><td colspan="8" class="empty">All checked package records match their uploaded serialized-item counts.</td></tr><?php endif; ?></tbody></table></div>
<?= $pagedRows['foot'] ?>
</section>
