<?php
declare(strict_types=1);
require __DIR__ . '/../lib/db.php';
$rows=db()->query('SELECT s.school_id,s.school_name,COUNT(a.id) assets,s.inventory_uploaded_at FROM receipt_assets a JOIN schools s ON s.id=a.school_id GROUP BY s.id ORDER BY assets DESC')->fetchAll();
foreach($rows as $row){echo implode('|',$row),PHP_EOL;}
