<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/../includes/district-psds.php';
$path=__DIR__.'/../outputs/district-psds-database-update.sql';
$sql="CREATE TABLE IF NOT EXISTS district_supervisor_assignments (district_key VARCHAR(100) NOT NULL PRIMARY KEY,supervisor_name VARCHAR(255) NULL,personnel_id INT NULL,central_school_id INT NULL,designation_note VARCHAR(255) NULL,source_reference VARCHAR(255) NOT NULL,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP);\nSTART TRANSACTION;\n";
$q=static fn($s)=>$s===null?'NULL':"CONVERT(0x".bin2hex($s)." USING utf8mb4)";
foreach(districtPsdsSeedRoster() as $district=>$name){
    $note=null;if(str_contains($name,' — '))[$name,$note]=explode(' — ',$name,2);
    $sql.='INSERT INTO district_supervisor_assignments (district_key,supervisor_name,designation_note,source_reference) VALUES ('.implode(',',array_map($q,[$district,$name!==''?$name:null,$note,'Division current PSDS roster supplied 2026-10-31'])).') ON DUPLICATE KEY UPDATE supervisor_name=VALUES(supervisor_name),designation_note=VALUES(designation_note),source_reference=VALUES(source_reference),updated_at=CURRENT_TIMESTAMP;' . "\n";
}
$sql.="COMMIT;\nSELECT district_key,supervisor_name,designation_note FROM district_supervisor_assignments ORDER BY district_key;\n";
file_put_contents($path,$sql);echo count(districtPsdsSeedRoster())." district assignments exported\n";
