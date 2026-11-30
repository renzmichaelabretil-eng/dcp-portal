<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$p = new PharData('C:/Users/Renz Michael/Downloads/120884-Bahay Elementary School_ict-equipment-inventory.xlsx');
echo count($p), PHP_EOL;
echo isset($p['xl/workbook.xml']) ? 'workbook=yes' : 'workbook=no', PHP_EOL;
