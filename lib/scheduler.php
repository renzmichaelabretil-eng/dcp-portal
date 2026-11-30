<?php
declare(strict_types=1);

function schedulerEnsureSchema(PDO $pdo): void
{
    $id = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $suffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS schedules (
        id $id, title VARCHAR(200) NOT NULL, schedule_date VARCHAR(10) NOT NULL,
        start_time VARCHAR(5) NOT NULL DEFAULT '', end_time VARCHAR(5) NOT NULL DEFAULT '',
        area VARCHAR(100) NOT NULL, district VARCHAR(200) NOT NULL DEFAULT '',
        location VARCHAR(255) NOT NULL DEFAULT '', notes TEXT NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'Scheduled', created_by INTEGER NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    )$suffix");
    $pdo->exec("CREATE TABLE IF NOT EXISTS schedule_school_exclusions (schedule_id INTEGER NOT NULL, school_id INTEGER NOT NULL, PRIMARY KEY(schedule_id,school_id))$suffix");
}

function schedulerSchools(PDO $pdo, array $schedule, bool $includeRemoved=false): array
{
    $sql='SELECT s.id,s.school_id,s.school_name,TRIM(s.district) AS district, CASE WHEN x.school_id IS NULL THEN 0 ELSE 1 END AS removed FROM schools s LEFT JOIN schedule_school_exclusions x ON x.school_id=s.id AND x.schedule_id=? WHERE TRIM(s.area)=?';
    $params=[(int)($schedule['id']??0),$schedule['area']];
    if ($schedule['district']!=='') { $sql.=' AND TRIM(s.district)=?'; $params[]=$schedule['district']; }
    if (!$includeRemoved) { $sql.=' AND x.school_id IS NULL'; }
    $stmt=$pdo->prepare($sql.' ORDER BY s.district,s.school_name,s.school_id');$stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function schedulerExclusions(PDO $pdo, array $data, mixed $json): array
{
    if (!is_string($json) || strlen($json)>100000) { throw new InvalidArgumentException('Invalid school selection.'); }
    $ids=json_decode($json,true);
    if (!is_array($ids) || !array_is_list($ids)) { throw new InvalidArgumentException('Invalid school selection.'); }
    $valid=array_column(schedulerSchools($pdo,$data,true),'id'); $result=[];
    foreach($ids as $id) {
        if (!is_int($id) || !in_array($id,$valid)) { throw new InvalidArgumentException('A removed school does not belong to the selected area and district.'); }
        $result[$id]=$id;
    }
    return array_values($result);
}

function schedulerReportRows(PDO $pdo, array $schedules): array
{
    $rows=[['Date','Schedule','School ID','School Name','Area','District','Location','Status','Notes']];
    foreach($schedules as $schedule) {
        $schools=schedulerSchools($pdo,$schedule);
        foreach($schools ?: [['school_id'=>'','school_name'=>'No included schools','district'=>$schedule['district']]] as $school) {
            $rows[]=[$schedule['schedule_date'],$schedule['title'],(string)$school['school_id'],$school['school_name'],(string)$schedule['area'],$school['district'],$schedule['location'],$schedule['status'],$schedule['notes']];
        }
    }
    return $rows;
}

function schedulerWeeks(string $month): array
{
    $first = DateTimeImmutable::createFromFormat('!Y-m', $month, new DateTimeZone('Asia/Manila'));
    if (!$first || $first->format('Y-m') !== $month || !preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/', $month)) {
        throw new InvalidArgumentException('Choose a valid month.');
    }
    $last = $first->modify('last day of this month');
    $weeks = [];
    for ($start = $first; $start <= $last; $start = $end->modify('+1 day')) {
        $end = $start->modify('+' . (7 - (int)$start->format('N')) . ' days');
        if ($end > $last) { $end = $last; }
        $weeks[] = ['start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d')];
    }
    return $weeks;
}

function schedulerAreas(PDO $pdo): array
{
    $map = [];
    foreach ($pdo->query("SELECT DISTINCT TRIM(area) AS area, TRIM(district) AS district FROM schools WHERE area IS NOT NULL AND TRIM(area)<>'' ORDER BY TRIM(area),TRIM(district)") as $row) {
        $map[(string)$row['area']] ??= [];
        if (trim((string)$row['district']) !== '') { $map[(string)$row['area']][] = (string)$row['district']; }
    }
    return $map;
}

function schedulerValidate(array $input, array $areas): array
{
    $data = [];
    foreach (['title'=>200,'schedule_date'=>10,'area'=>100,'district'=>200,'location'=>255,'notes'=>5000,'status'=>20] as $key=>$limit) {
        if (!is_scalar($input[$key] ?? '')) { throw new InvalidArgumentException('Invalid schedule field.'); }
        $data[$key] = trim((string)($input[$key] ?? ''));
        if (strlen($data[$key]) > $limit) { throw new InvalidArgumentException(ucfirst($key).' is too long.'); }
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $data['schedule_date']);
    if ($data['title']==='' || !$date || $date->format('Y-m-d')!==$data['schedule_date']) { throw new InvalidArgumentException('A title and valid date are required.'); }
    if (!array_key_exists($data['area'], $areas) || ($data['district']!=='' && !in_array($data['district'], $areas[$data['area']], true))) { throw new InvalidArgumentException('Choose an area and a district belonging to that area.'); }
    if (!in_array($data['status'], ['Scheduled','Completed','Cancelled'], true)) { throw new InvalidArgumentException('Invalid status.'); }
    return $data;
}

function schedulerList(PDO $pdo, string $start, string $end, string $area='', string $district=''): array
{
    $sql='SELECT * FROM schedules WHERE schedule_date>=? AND schedule_date<=?'; $params=[$start,$end];
    if ($area!=='') { $sql.=' AND area=?'; $params[]=$area; }
    if ($district!=='') { $sql.=' AND district=?'; $params[]=$district; }
    $stmt=$pdo->prepare($sql.' ORDER BY schedule_date,title,id'); $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function schedulerDateRange(string $start, string $end): array
{
    foreach ([$start,$end] as $value) {
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if (!$date || !preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/',$value) || $date->format('Y-m-d')!==$value) { throw new InvalidArgumentException('Choose valid start and end dates.'); }
    }
    if ($end<$start) { throw new InvalidArgumentException('End date must be on or after start date.'); }
    return ['start'=>$start,'end'=>$end];
}
