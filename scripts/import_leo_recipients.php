<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/../lib/db.php';
require __DIR__.'/../lib/xlsx_reader.php';

$source='C:/Users/Renz Michael/Downloads/Recipient Schools for LEOs.xlsx';
$sheets=xlsxReadSheets($source,['Recipient Schools','For Replacement']);
$recipientRows=$sheets['Recipient Schools']??[];
$replacementRows=$sheets['For Replacement']??[];
$replacements=[];
foreach($replacementRows as $index=>$row){
    if(str_contains(strtolower((string)($row[0]??'')),'school')){continue;}
    $old=preg_replace('/\.0$/','',trim((string)($row[0]??'')));
    $new=preg_replace('/\.0$/','',trim((string)($row[2]??'')));
    if($old!==''&&$new!==''){$replacements[$old]=['school_id'=>$new,'school_name'=>trim((string)($row[3]??'')),'district'=>trim((string)($row[4]??''))];}
}
$providerMap=[
    'Internet for Remote Schools (PIALEOS x DICT)'=>['PIALEOS / DICT','LEO Satellite','DICT / PIALEOS'],
    'Connectivity for E-Learning (DepEd Funded)'=>['DepEd Funded Connectivity','Managed Internet Service','DepEd'],
    'Leo X Solar (DepEd Funded)'=>['LEO X Solar','Solar-powered LEO Satellite','DepEd'],
    'PBBM Starlink Package'=>['Starlink','LEO Satellite','National Government / PBBM'],
];
$pdo=db();
$findSchool=$pdo->prepare('SELECT id,school_name FROM schools WHERE school_id=?');
$findReceipt=$pdo->prepare('SELECT id FROM receipts WHERE school_id=? AND program_year=2025 AND LOWER(TRIM(package_type))=LOWER(TRIM(?))');
$insertReceipt=$pdo->prepare('INSERT INTO receipts (school_id,program_year,date_received,package_type,quantity,funding_source,status,functionality_status,remarks) VALUES (?,2025,"",?,1,?,"Received","Not Yet Inspected",?)');
$updateReceipt=$pdo->prepare('UPDATE receipts SET quantity=1,funding_source=?,status="Received",remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
$upsertConnection=$pdo->prepare(
    'INSERT INTO school_internet_connections (school_id,provider_name,project_name,access_status,connection_type,subscription_type,purpose,funding_source,source_file)
     VALUES (?,?,?,"Connected",?,"Government Program","School internet connectivity",?,?)
     ON CONFLICT(school_id,provider_name,project_name) DO UPDATE SET access_status="Connected",connection_type=excluded.connection_type,subscription_type=excluded.subscription_type,purpose=excluded.purpose,funding_source=excluded.funding_source,source_file=excluded.source_file,updated_at=CURRENT_TIMESTAMP'
);
$addedReceipts=0;$updatedReceipts=0;$connections=0;$missing=[];$packageCounts=[];$replacementCount=0;
$pdo->beginTransaction();
try{
    foreach($recipientRows as $index=>$row){
        if(strtolower(trim((string)($row[1]??'')))==='school id'){continue;}
        $schoolCode=preg_replace('/\.0$/','',trim((string)($row[1]??'')));
        $package=trim((string)($row[3]??''));
        if($schoolCode===''||$package===''){continue;}
        if(isset($replacements[$schoolCode])){$schoolCode=$replacements[$schoolCode]['school_id'];$replacementCount++;}
        if(!isset($providerMap[$package])){throw new RuntimeException("Unknown package at row ".($index+1).": $package");}
        $findSchool->execute([$schoolCode]);$school=$findSchool->fetch();
        if(!$school){$missing[]=$schoolCode;continue;}
        [$provider,$connectionType,$funding]=$providerMap[$package];
        $remarks='Imported from Recipient Schools for LEOs.xlsx. Program year recorded as 2025.';
        $findReceipt->execute([(int)$school['id'],$package]);$receiptId=$findReceipt->fetchColumn();
        if($receiptId===false){$insertReceipt->execute([(int)$school['id'],$package,$funding,$remarks]);$addedReceipts++;}
        else{$updateReceipt->execute([$funding,$remarks,(int)$receiptId]);$updatedReceipts++;}
        $upsertConnection->execute([(int)$school['id'],$provider,$package,$connectionType,$funding,basename($source)]);$connections++;
        $packageCounts[$package]=($packageCounts[$package]??0)+1;
    }
    if($missing){throw new RuntimeException('School IDs missing from registry: '.implode(', ',array_unique($missing)));}
    $pdo->commit();
}catch(Throwable $error){if($pdo->inTransaction()){$pdo->rollBack();}throw $error;}
echo json_encode(compact('addedReceipts','updatedReceipts','connections','replacementCount','packageCounts'),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;
