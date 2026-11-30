<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/db.php';

$pdo = db();
$schoolStmt = $pdo->prepare('SELECT id FROM schools WHERE school_id=?');
$schoolStmt->execute(['120883']);
$schoolId = (int)$schoolStmt->fetchColumn();
if (!$schoolId) {
    throw new RuntimeException('Bagacay Elementary School (120883) was not found.');
}

$pdo->beginTransaction();
try {
    $details = [
        $schoolId,'Leyte','Abuyog','Bagacay','Bagacay Road','Bagacay Road, Bagacay, Abuyog, Leyte',
        '5th District','083701004',125.1727,10.60055,'Ernesto J. Felizarta, Jr.','Adalia P. Buta','Ernesto J. Felizarta, Jr.'
    ];
    $pdo->prepare(
        'INSERT INTO school_details (school_id,province,municipality,barangay,street,complete_address,legislative_district,psgc,longitude,latitude,school_head,inventory_clerk,network_administrator)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
         ON CONFLICT(school_id) DO UPDATE SET province=excluded.province,municipality=excluded.municipality,barangay=excluded.barangay,street=excluded.street,complete_address=excluded.complete_address,legislative_district=excluded.legislative_district,psgc=excluded.psgc,longitude=excluded.longitude,latitude=excluded.latitude,school_head=excluded.school_head,inventory_clerk=excluded.inventory_clerk,network_administrator=excluded.network_administrator,updated_at=CURRENT_TIMESTAMP'
    )->execute($details);

    $pdo->prepare(
        'INSERT INTO school_connectivity (school_id,isp,monthly_cost,account_number,plan_description,min_speed_mbps,max_speed_mbps,subscription_type,connection_type,contract_start,contract_end,purpose,funding_source,access_points,classrooms_covered,download_speed_mbps,upload_speed_mbps,ping_ms,signal_quality,service_rating)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
         ON CONFLICT(school_id) DO UPDATE SET isp=excluded.isp,monthly_cost=excluded.monthly_cost,account_number=excluded.account_number,plan_description=excluded.plan_description,min_speed_mbps=excluded.min_speed_mbps,max_speed_mbps=excluded.max_speed_mbps,subscription_type=excluded.subscription_type,connection_type=excluded.connection_type,contract_start=excluded.contract_start,contract_end=excluded.contract_end,purpose=excluded.purpose,funding_source=excluded.funding_source,access_points=excluded.access_points,classrooms_covered=excluded.classrooms_covered,download_speed_mbps=excluded.download_speed_mbps,upload_speed_mbps=excluded.upload_speed_mbps,ping_ms=excluded.ping_ms,signal_quality=excluded.signal_quality,service_rating=excluded.service_rating,updated_at=CURRENT_TIMESTAMP'
    )->execute([
        $schoolId,'PLDT',1000,'ACCT01192026000264','30 Mbps',30,10,'Prepaid','Leased Line',
        '2026-01-15','2028-01-15','For both administrative and classroom instruction use',
        'Program Support Funds (PSF)',1,4,57.23,10,92,'Stable','★★★'
    ]);

    $receiptSelect = $pdo->prepare('SELECT id FROM receipts WHERE school_id=? AND program_year=? AND LOWER(TRIM(package_type))=LOWER(TRIM(?))');
    $receiptInsert = $pdo->prepare('INSERT INTO receipts (school_id,program_year,date_received,package_type,quantity,funding_source,status,functionality_status,remarks) VALUES (?,?,?,?,?,?,?,?,?)');
    $receiptUpdate = $pdo->prepare('UPDATE receipts SET date_received=?,quantity=?,funding_source=?,status=?,functionality_status=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
    $packages = [
        'laptop' => [2023,'','Laptop for Teacher (L4T)',2,'DCP 2023','Received','Functional','Source inventory calls this "Laptop for Teaching". Two serialized Coby laptops are serviceable. Delivery and inspection documents were damaged during the 2024 flash flood.'],
        'stv' => [2024,'2024-09-16','Smart TV Package',5,'DCP 2024','Received','Functional','Bundle inventory contains 5 Smart TVs and 5 external hard drives. Recorded component value: PHP 204,440. Warranty through July 6, 2027.'],
    ];
    $receiptIds = [];
    foreach ($packages as $key => $package) {
        [$year,$date,$type,$quantity,$funding,$status,$functionality,$remarks] = $package;
        $receiptSelect->execute([$schoolId,$year,$type]);
        $receiptId = $receiptSelect->fetchColumn();
        if ($receiptId === false) {
            $receiptInsert->execute([$schoolId,$year,$date,$type,$quantity,$funding,$status,$functionality,$remarks]);
            $receiptId = $pdo->lastInsertId();
        } else {
            $receiptUpdate->execute([$date,$quantity,$funding,$status,$functionality,$remarks,$receiptId]);
        }
        $receiptIds[$key] = (int)$receiptId;
    }

    $assets = [
        ['laptop','BA2024-120883-001','RDPBMNBPC1958202109017001','Laptop','Coby','NBPC1958','14" NOTEBOOK PC; INPUT: 19V=3.0A',null,'',null,'Classroom','REMEDIOS B. CATAPTE','SYRYLYNE C. SILAO','', 'Serviceable','Transferred','Delivery receipts and IAR were damaged during the 2024 flash flood.'],
        ['laptop','BA2024-120883-002','RDPBMNBPC1958202109013420','Laptop','Coby','NBPC1958','14" NOTEBOOK PC; INPUT: 19V=3.0A',null,'',null,'Office','REMEDIOS B. CATAPTE','SHEKINAH MAE C. CAMINONG','', 'Serviceable','Transferred','Delivery receipts and IAR were damaged during the 2024 flash flood.'],
        ['stv','BA2024-120883-003','24107830','Smart TV','Others','MF-6500V','Smart TV with modem HDMI cable, wall mounting kit, leg stand, remote with battery, and external HDD mounting kit.',32308,'2024-09-16','2027-07-06',"Principal's Office",'REMEDIOS B. CATAPTE','RONNEL G. ALICER','SILICON VALLEY COMPUTER GROUP PHILS. INC. JV SI TECHNOLOGIES INC.','Serviceable','Transferred',''],
        ['stv','BA2024-120883-004','24107828','Smart TV','Others','MF-6500V','Smart TV with modem HDMI cable, wall mounting kit, leg stand, remote with battery, and external HDD mounting kit.',32308,'2024-09-16','2027-07-06','Grade 5 & 6 Classroom','REMEDIOS B. CATAPTE','ROSELYN A. MORTA','SILICON VALLEY COMPUTER GROUP PHILS. INC. JV SI TECHNOLOGIES INC.','Serviceable','Transferred',''],
        ['stv','BA2024-120883-005','24107835','Smart TV','Others','MF-6500V','Smart TV with modem HDMI cable, wall mounting kit, leg stand, remote with battery, and external HDD mounting kit.',32308,'2024-09-16','2027-07-06','Grade 3 & 4 Classroom','REMEDIOS B. CATAPTE','JONATHAN T. REGIS','SILICON VALLEY COMPUTER GROUP PHILS. INC. JV SI TECHNOLOGIES INC.','Serviceable','Transferred',''],
        ['stv','BA2024-120883-006','24107110','Smart TV','Others','MF-6500V','Smart TV with modem HDMI cable, wall mounting kit, leg stand, remote with battery, and external HDD mounting kit.',32308,'2024-09-16','2027-07-06','Kindergarten Classroom','REMEDIOS B. CATAPTE','REAVETH L. TULANG','SILICON VALLEY COMPUTER GROUP PHILS. INC. JV SI TECHNOLOGIES INC.','Serviceable','Transferred',''],
        ['stv','BA2024-120883-007','24107312','Smart TV','Others','MF-6500V','Smart TV with modem HDMI cable, wall mounting kit, leg stand, remote with battery, and external HDD mounting kit.',32308,'2024-09-16','2027-07-06','Grade 1 & 2 Classroom','REMEDIOS B. CATAPTE','SYRYLYNE C. SILAO','SILICON VALLEY COMPUTER GROUP PHILS. INC. JV SI TECHNOLOGIES INC.','Serviceable','Transferred',''],
        ['stv','BA2024-120883-008','SPA 625TBCBT106072','External Hard Drive','Others','SILICON POWER 5TB ARMOR A62','5 TB external hard drive bundled with Smart TV Package.',8580,'2024-09-16','2027-07-06',"Principal's Office",'REMEDIOS B. CATAPTE','RONNEL G. ALICER','SILICON VALLEY COMPUTER GROUP PHILS. INC. JV SI TECHNOLOGIES INC.','Serviceable','Transferred',''],
        ['stv','BA2024-120883-009','SPA 625TBCBT106071','External Hard Drive','Others','SILICON POWER 5TB ARMOR A63','5 TB external hard drive bundled with Smart TV Package.',8580,'2024-09-16','2027-07-06','Classroom','REMEDIOS B. CATAPTE','SYRYLYNE C. SILAO','SILICON VALLEY COMPUTER GROUP PHILS. INC. JV SI TECHNOLOGIES INC.','Serviceable','Transferred',''],
        ['stv','BA2024-120883-010','SPA 625TBCBT108971','External Hard Drive','Others','SILICON POWER 5TB ARMOR A64','5 TB external hard drive bundled with Smart TV Package.',8580,'2024-09-16','2027-07-06','Classroom','REMEDIOS B. CATAPTE','ROSELYN A. MORTA','SILICON VALLEY COMPUTER GROUP PHILS. INC. JV SI TECHNOLOGIES INC.','Serviceable','Transferred',''],
        ['stv','BA2024-120883-011','SPA 625TBCBT109248','External Hard Drive','Others','SILICON POWER 5TB ARMOR A65','5 TB external hard drive bundled with Smart TV Package.',8580,'2024-09-16','2027-07-06','Classroom','REMEDIOS B. CATAPTE','REMEDIOS B. CATAPTE','SILICON VALLEY COMPUTER GROUP PHILS. INC. JV SI TECHNOLOGIES INC.','Serviceable','Transferred',''],
        ['stv','BA2024-120883-012','SPA 625TBCBT108970','External Hard Drive','Others','SILICON POWER 5TB ARMOR A66','5 TB external hard drive bundled with Smart TV Package.',8580,'2024-09-16','2027-07-06','Classroom','REMEDIOS B. CATAPTE','JONATHAN T. REGIS','SILICON VALLEY COMPUTER GROUP PHILS. INC. JV SI TECHNOLOGIES INC.','Serviceable','Transferred',''],
    ];
    $selectAsset=$pdo->prepare('SELECT id FROM receipt_assets WHERE school_id=? AND property_no=?');
    $insertAsset=$pdo->prepare('INSERT INTO receipt_assets (receipt_id,school_id,property_no,serial_no,item_type,brand,model,specifications,acquisition_cost,received_date,warranty_end,current_location,accountable_officer,end_user,supplier,condition_status,disposition_status,remarks) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $updateAsset=$pdo->prepare('UPDATE receipt_assets SET receipt_id=?,serial_no=?,item_type=?,brand=?,model=?,specifications=?,acquisition_cost=?,received_date=?,warranty_end=?,current_location=?,accountable_officer=?,end_user=?,supplier=?,condition_status=?,disposition_status=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
    foreach($assets as $asset){
        [$packageKey,$property,$serial,$item,$brand,$model,$specs,$cost,$received,$warranty,$location,$accountable,$endUser,$supplier,$condition,$disposition,$remarks]=$asset;
        $selectAsset->execute([$schoolId,$property]);$assetId=$selectAsset->fetchColumn();
        if($assetId===false){
            $insertAsset->execute([$receiptIds[$packageKey],$schoolId,$property,$serial,$item,$brand,$model,$specs,$cost,$received,$warranty,$location,$accountable,$endUser,$supplier,$condition,$disposition,$remarks]);
        }else{
            $updateAsset->execute([$receiptIds[$packageKey],$serial,$item,$brand,$model,$specs,$cost,$received,$warranty,$location,$accountable,$endUser,$supplier,$condition,$disposition,$remarks,$assetId]);
        }
    }
    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    throw $error;
}

echo "school_id=120883\n";
echo "receipts=" . count($receiptIds) . "\n";
echo "assets=" . count($assets) . "\n";
