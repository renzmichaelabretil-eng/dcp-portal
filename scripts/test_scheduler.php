<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/../lib/scheduler.php';
function verify(bool $ok,string $message):void { if(!$ok){throw new RuntimeException($message);} }
function rejected(callable $fn):void { try{$fn();}catch(InvalidArgumentException $e){return;} throw new RuntimeException('Invalid input accepted'); }
$pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
schedulerEnsureSchema($pdo);schedulerEnsureSchema($pdo);
$pdo->exec("CREATE TABLE schools (area TEXT,district TEXT); INSERT INTO schools VALUES ('1','North'),('1','South'),('2','East')");
$areas=schedulerAreas($pdo);
foreach(['2026-02','2024-02','2026-10','2026-03','2026-12'] as $month){
 $weeks=schedulerWeeks($month);$days=[];
 foreach($weeks as $w){for($d=new DateTimeImmutable($w['start']);$d->format('Y-m-d')<=$w['end'];$d=$d->modify('+1 day')){$days[]=$d->format('Y-m-d');}}
 verify(count($days)===(int)(new DateTimeImmutable($month.'-01'))->format('t'),'Every day covered');verify(count($days)===count(array_unique($days)),'No overlapping weeks');
}
rejected(fn()=>schedulerWeeks('2026-13'));rejected(fn()=>schedulerDateRange('2026-02-30','2026-03-01'));rejected(fn()=>schedulerDateRange('2026-10-09','2026-10-08'));
$base=['title'=>'Visit','schedule_date'=>'2026-10-08','start_time'=>'08:00','end_time'=>'09:00','area'=>'1','district'=>'North','location'=>'Office','notes'=>'','status'=>'Scheduled'];
rejected(fn()=>schedulerValidate(array_merge($base,['district'=>'East']),$areas));
verify(!array_key_exists('start_time',schedulerValidate($base,$areas)),'Legacy time inputs ignored');
foreach([['2026-10-08','1','North'],['2026-10-09','1','South'],['2026-10-09','2','East'],['2026-10-10','1','North']] as [$day,$area,$district]){
 $data=schedulerValidate(array_merge($base,['schedule_date'=>$day,'area'=>$area,'district'=>$district]),$areas);
 $pdo->prepare('INSERT INTO schedules(title,schedule_date,area,district,location,notes,status,created_by) VALUES (?,?,?,?,?,?,?,?)')->execute([...array_values($data),1]);
}
verify(count(schedulerList($pdo,'2026-10-08','2026-10-09'))===3,'Inclusive range');verify(count(schedulerList($pdo,'2026-10-08','2026-10-09','1'))===2,'Area filter');verify(count(schedulerList($pdo,'2026-10-08','2026-10-09','1','North'))===1,'District filter');verify(count(schedulerList($pdo,'2026-10-08','2026-10-08'))===1,'Specific day');verify(count(schedulerList($pdo,'2026-10-08','2026-10-09',"1' OR 1=1 --"))===0,'Bound query parameters');
function e($s):string{return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
$_SESSION=['csrf'=>'test'];$_GET=['mode'=>'range','from'=>'2026-10-08','to'=>'2026-10-09','area'=>'1','district'=>'North'];
ob_start();require __DIR__.'/../pages/scheduler.php';$html=ob_get_clean();verify(str_contains($html,'1 schedule(s)'),'Rendered range result');
verify(!str_contains($html,'type="time"') && !str_contains($html,'Date / Time'),'Date-only interface');
echo "PASS: calendar coverage, leap year, date validation, schedule validation, area/district filters, inclusive dates, injection input and date-only rendered page.\n";
