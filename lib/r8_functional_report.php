<?php
declare(strict_types=1);

function r8ReportNormalize(?string $value): string
{
    return trim((string)preg_replace('/[^a-z0-9]+/', ' ', strtolower((string)$value)));
}

/** @return array<int,string> */
function r8RequestedSchoolIds(): array
{
    return preg_split('/\s+/', trim(<<<'IDS'
120892 120897 137363 191542 120903 120911 120913 120914 120915 120916 120918 120919 191501 120929 120934 120935 120941 120953 120958 120960 137292 303336 313331 120962 120965 120981 303392 120991 120995 303345 303343 121027 121038 121043 121062 121067 121068 121073 121074 121076 121077 191503 191563 191578 303346 313320 121150 121160 121163 121167 121169 121171 121178 121179 303354 121189 121205 121215 121222 121228 121231 121242 121244 121250 121253 303341 306023 306326 121256 121276 121281 121284 121286 121289 121291 121292 121294 121302 121306 121308 121319 121326 121327 121337 121340 121347 121354 121364 121372 121373 121374 191544 303352 121376 121380 121382 121387 191545 191547 303365 121397 121398 121399 121402 121403 121406 121411 306330 313329 502717 121416 121418 121421 121424 121432 303377 121433 121439 121440 121442 121447 121451 121453 121454 121460 121465 121466 121468 121469 191559 121478 121479 121481 121487 313336 121492 121497 121501 121504 121506 121515 306453 121517 121518 121531 121532 191514 501387 121537 121558 121559 121564 121565 121567 121568 121569 121571 121573 121575 313332 121590 121597 121605 121607 121611 191570 502719 121616 121624 121625 121626 121628 191539 191556 191565 191569 191574 121637 121641 121650 121652 303398 121662 121665 313339 121682 121687 121691 121699 121700 121715 121716 121718 121722 121726 121728 121731 121733 121735 303408 121741 303415 121761 306387 121767 121772 121773 121775 121780 121781 303396 313306 121784 121786 121788 121789 121792 121793 121797 121801 121806 303359 121823 121824 191511 191555 313330 313343 121833 306182 121886 121888 121892 121897 121915 191521 306324 306460 121934 191523 303437 306216 121959 306328 121977 121978 121979 121983 121984 313345 121588 121595 121601 121551
IDS
    )) ?: [];
}

function r8ReportDcpPackage(?string $package): bool
{
    $value = r8ReportNormalize($package);
    if ($value === '' || str_contains($value, 'non dcp')) { return false; }
    foreach (['dcp','laptop for teacher','laptop for teaching','l4t','e learning cart','elearning cart','smart tv package','ict package','multimedia package'] as $term) {
        if (str_contains($value, $term)) { return true; }
    }
    return $value === 'elc' || preg_match('/^batch\s+\d+/', $value) === 1;
}

function r8ReportDeviceType(array $asset): ?int
{
    $text = r8ReportNormalize(implode(' ', [
        (string)($asset['item_type'] ?? ''),
        (string)($asset['model'] ?? ''),
        (string)($asset['specifications'] ?? ''),
    ]));
    if (preg_match('/\b(tablet pc|2 in 1|two in one)\b/', $text)) { return 3; }
    if (preg_match('/\b(laptop|notebook|netbook)\b/', $text)) { return 1; }
    if (preg_match('/\btablet\b/', $text)) { return 2; }
    if (preg_match('/\b(desktop|all in one|computer set|workstation|system unit|thin client|cpu)\b/', $text)) { return 0; }
    return null;
}

function r8ReportFundingType(?string $funding, ?string $package): int
{
    $source = r8ReportNormalize($funding);
    if (str_contains($source, 'non dcp')) { return 1; }
    if ((str_contains($source, 'dcp') && !str_contains($source, 'non dcp'))
        || (($source === '' || str_contains($source, 'not specified')) && r8ReportDcpPackage($package))) { return 0; }
    if (preg_match('/\b(lgu|sef|school education fund)\b/', $source)) { return 2; }
    if (preg_match('/\b(pta|private|donation|donated)\b/', $source)) { return 3; }
    if (preg_match('/\b(dict|pia|national government|government agenc|other government)\b/', $source)) { return 4; }
    if (preg_match('/\b(general fund|mooe|deped)\b/', $source)) { return 1; }
    return 5;
}

function r8ReportStaffCategory(array $asset, array $staff): ?string
{
    $identityText = r8ReportNormalize(implode(' ', [(string)($asset['end_user'] ?? ''), (string)($asset['accountable_officer'] ?? '')]));
    if ($identityText !== '') {
        foreach ($staff as $person) {
            $employeeId = preg_replace('/\D+/', '', (string)($person['employee_id'] ?? ''));
            $personName = r8ReportNormalize((string)($person['full_name'] ?? ''));
            $matched = strlen($employeeId) >= 4 && str_contains(preg_replace('/\D+/', '', $identityText), $employeeId);
            if (!$matched && strlen($personName) >= 7) {
                $matched = str_contains($identityText, $personName) || str_contains($personName, $identityText);
            }
            if ($matched) { return (string)$person['category']; }
        }
    }
    return null;
}

function r8ReportPersonnelCategory(?string $position): string
{
    $normalized = r8ReportNormalize($position);
    if ($normalized !== '' && str_contains($normalized, 'teacher') && !str_contains($normalized, 'head teacher')) { return 'Teaching'; }
    foreach (['head teacher','principal','district supervisor','psds','school head'] as $term) {
        if (str_contains($normalized, $term)) { return 'Teaching-Related'; }
    }
    return 'Non-Teaching';
}

function r8ReportAudience(array $asset, array $staff): ?string
{
    $staffCategory = r8ReportStaffCategory($asset, $staff);
    if ($staffCategory === 'Teaching') { return 'teacher'; }
    if (in_array($staffCategory, ['Teaching-Related','Non-Teaching'], true)) { return 'admin'; }

    $endUser = r8ReportNormalize((string)($asset['end_user'] ?? ''));
    $location = r8ReportNormalize((string)($asset['current_location'] ?? ''));
    $combined = trim($endUser . ' ' . $location);
    if (preg_match('/\b(learner|student|pupil|classroom|computer lab|ict lab|ict room|e classroom|kindergarten|grade [1-9]|grade 10|grade 11|grade 12)\b/', $combined)) { return 'learner'; }
    if (preg_match('/\b(teacher|faculty)\b/', $combined)) { return 'teacher'; }
    if (preg_match('/\b(principal|school head|administrative|admin office|office|registrar|guidance|library|clinic|property|supply)\b/', $combined)) { return 'admin'; }
    return null;
}

function r8ReportLevel(array $school, array $asset): string
{
    if (strcasecmp((string)($school['school_level'] ?? ''), 'Elementary') === 0) { return 'elem'; }
    $text = r8ReportNormalize(implode(' ', [(string)($asset['end_user'] ?? ''), (string)($asset['current_location'] ?? ''), (string)($asset['remarks'] ?? '')]));
    if (preg_match('/\b(shs|senior high|grade 11|grade 12)\b/', $text)) { return 'shs'; }
    if (preg_match('/\b(jhs|junior high|grade 7|grade 8|grade 9|grade 10)\b/', $text)) { return 'jhs'; }
    $offering = r8ReportNormalize((string)($school['curricular_offering'] ?? ''));
    if (str_contains($offering, 'purely shs')) { return 'shs'; }
    if (str_contains($offering, 'es and jhs') && preg_match('/\b(elementary|kindergarten|grade [1-6])\b/', $text)) { return 'elem'; }
    return 'jhs';
}

/** @return array<int,array<int,string>> */
function r8FunctionalReportHeaderRows(string $schoolYear): array
{
    $rows = array_fill(0, 10, array_fill(0, 204, ''));
    $rows[0][0] = 'FUNCTIONAL COMPUTERS IN THE SCHOOL BY FUNDING SOURCE';
    $rows[1][0] = 'SY ' . $schoolYear;
    $rows[2][0] = 'List of schools is based on the School ICT Monitoring System registry.';
    $rows[3][0] = 'FUNCTIONAL COMPUTERS BY FUNDING SOURCE is generated from current Serviceable and Functional serialized assets.';
    $rows[4][200] = 'REMARKS FROM CO';

    $groups = [
        ['Number of Functional Computers Used by Learners - ELEMENTARY', 'Used by learners', 'Elem'],
        ['Number of Functional Computers Used by Learners - JUNIOR HIGH SCHOOL', 'Used by learners', 'JHS'],
        ['Number of Functional Computers Used by Learners - SENIOR HIGH SCHOOL', 'Used by learners', 'SHS'],
        ['Number of Functional Computers Used by Teachers - ELEMENTARY', 'Used by teachers', 'Elem'],
        ['Number of Functional Computers Used by Teachers - JUNIOR HIGH SCHOOL', 'Used by teachers', 'JHS'],
        ['Number of Functional Computers Used by Teachers - SENIOR HIGH SCHOOL', 'Used by teachers', 'SHS'],
        ['Number of Functional Computers Used by Teaching-Related and Non-Teaching Personnel', 'Used by teach-related and non-teach personnel', ''],
    ];
    $devices = ['Deskop/All-in-One','Laptop','Tablet','Tablet PC'];
    $funding = ['DepEd DCP', "DepEd\nNon-DCP", 'LGU/SEF', 'PTA/Private Donations', 'Other Government Agencies', 'Others'];
    foreach ($groups as $groupIndex => [$groupTitle, $useTitle, $level]) {
        $start = 19 + ($groupIndex * 24);
        $rows[5][$start] = $groupTitle;
        foreach ($devices as $deviceIndex => $device) {
            $deviceStart = $start + ($deviceIndex * 6);
            $rows[6][$deviceStart] = $device;
            foreach ($funding as $fundingIndex => $fund) {
                $rows[7][$deviceStart + $fundingIndex] = $fund;
                $suffix = $level !== '' ? ' ' . $level : ' ';
                $rows[9][$deviceStart + $fundingIndex] = $useTitle . ' ' . $fund . ' ' . $device . $suffix;
            }
        }
    }
    $rows[5][187] = 'SY 2024-2025 Functional Computers';
    $rows[5][200] = 'Increase/Decrease';
    $rows[5][201] = 'ACAD & ADMIN STATUS';
    $rows[5][202] = 'STATUS PER COC';
    foreach ([187=>'ES',190=>'JHS',193=>'SHS',196=>'Grand Total'] as $column => $label) { $rows[6][$column] = $label; }
    foreach ([187=>'ACAD Total',188=>'ADMIN Total',189=>'Total',190=>'ACAD Total',191=>'ADMIN Total',192=>'Total',193=>'ACAD Total',194=>'ADMIN Total',195=>'Total',196=>'ACAD Total',197=>'ADMIN Total',198=>'Total'] as $column => $label) { $rows[7][$column] = $label; }
    foreach (range(0, 203) as $column) { $rows[8][$column] = 'Col. ' . ($column + 1); }
    $rows[9] = array_replace($rows[9], [
        0=>'#EMISD',1=>'Region',2=>'Division',3=>'District',4=>'LIS School ID',5=>'BEIS School ID',6=>'Remarks',7=>'School_name',8=>'street_address',9=>'Mother School ID',10=>'Province',11=>'Municipality',12=>'Leg_district',13=>'Barangay',14=>'Sector',15=>'School_subclassification',16=>'School_type',17=>'IU/NON-IU',18=>'Modified Curricular Offering Classification',
        187=>'ACAD Total',188=>'ADMIN Total',189=>'Total',190=>'ACAD Total',191=>'ADMIN Total',192=>'Total',193=>'ACAD Total',194=>'ADMIN Total',195=>'Total',196=>'ACAD Total',197=>'ADMIN Total',198=>'Total',199=>'1',200=>'Number Increase/Decrease',201=>'ACAD & ADMIN STATUS',202=>'COC vs level of answer',203=>'Remarks / Action Taken',
    ]);
    return $rows;
}

/** @return array<int,array<int,string|int>> */
function r8FunctionalReportRows(PDO $pdo, string $schoolYear = '2025-2026', ?array $schoolCodes = null): array
{
    $rows = r8FunctionalReportHeaderRows($schoolYear);
    $schools = [];
    $schoolOrder = null;
    if ($schoolCodes !== null) {
        $schoolCodes = array_values(array_unique(array_filter(array_map(static fn(mixed $value): string => trim((string)$value), $schoolCodes))));
        $schoolOrder = array_flip($schoolCodes);
    }
    $schoolStmt = $pdo->query(
        'SELECT s.*,d.province,d.municipality,d.barangay,d.street,d.legislative_district
         FROM schools s LEFT JOIN school_details d ON d.school_id=s.id
         ORDER BY s.district,s.school_name'
    );
    foreach ($schoolStmt as $school) {
        if ($schoolOrder !== null && !array_key_exists((string)$school['school_id'], $schoolOrder)) { continue; }
        $school['counts'] = array_fill(0, 168, 0);
        $school['unclassified'] = 0;
        $schools[(int)$school['id']] = $school;
    }
    if ($schoolOrder !== null) {
        $foundCodes = [];
        foreach ($schools as $school) { $foundCodes[(string)$school['school_id']] = true; }
        foreach ($schoolCodes as $schoolCode) {
            if (isset($foundCodes[$schoolCode])) { continue; }
            $schools['missing-' . $schoolCode] = [
                'id'=>0,'school_id'=>$schoolCode,'school_name'=>'School not found in registry','district'=>'','school_level'=>'','curricular_offering'=>'',
                'province'=>'','municipality'=>'','barangay'=>'','street'=>'','legislative_district'=>'','counts'=>array_fill(0,168,0),'unclassified'=>0,'missing_registry'=>true,
            ];
        }
        uasort($schools, static fn(array $a, array $b): int => ($schoolOrder[(string)$a['school_id']] ?? PHP_INT_MAX) <=> ($schoolOrder[(string)$b['school_id']] ?? PHP_INT_MAX));
    }

    $staff = [];
    foreach ($pdo->query('SELECT school_id,employee_id,full_name,position FROM school_personnel WHERE inactive=0') as $person) {
        $person['category'] = r8ReportPersonnelCategory((string)$person['position']);
        $staff[(int)$person['school_id']][] = $person;
    }

    $assetStmt = $pdo->query(
        'SELECT a.school_id,a.item_type,a.model,a.specifications,a.end_user,a.accountable_officer,a.current_location,a.condition_status,a.remarks,
                r.package_type,r.funding_source
         FROM receipt_assets a LEFT JOIN receipts r ON r.id=a.receipt_id
         WHERE LOWER(TRIM(COALESCE(a.condition_status,""))) IN ("serviceable","functional")'
    );
    foreach ($assetStmt as $asset) {
        $schoolId = (int)$asset['school_id'];
        if (!isset($schools[$schoolId])) { continue; }
        $device = r8ReportDeviceType($asset);
        if ($device === null) { continue; }
        $audience = r8ReportAudience($asset, $staff[$schoolId] ?? []);
        if ($audience === null) { $schools[$schoolId]['unclassified']++; continue; }
        $level = r8ReportLevel($schools[$schoolId], $asset);
        $context = $audience === 'admin' ? 6 : match ($audience . ':' . $level) {
            'learner:elem'=>0,'learner:jhs'=>1,'learner:shs'=>2,
            'teacher:elem'=>3,'teacher:jhs'=>4,'teacher:shs'=>5,
            default=>null,
        };
        if ($context === null) { $schools[$schoolId]['unclassified']++; continue; }
        $funding = r8ReportFundingType((string)($asset['funding_source'] ?? ''), (string)($asset['package_type'] ?? ''));
        $offset = ($context * 24) + ($device * 6) + $funding;
        $schools[$schoolId]['counts'][$offset]++;
    }

    foreach ($schools as $school) {
        $row = array_fill(0, 204, '');
        if (!empty($school['missing_registry'])) {
            $row[1]='Region VIII';$row[2]='Leyte';$row[4]=(string)$school['school_id'];$row[5]=(string)$school['school_id'];$row[7]='School not found in registry';
            $row[203]='School ID was requested but is not present in the portal School Registry.';
            $rows[]=$row;
            continue;
        }
        $offering = trim((string)$school['curricular_offering']);
        if (strcasecmp((string)$school['school_level'], 'Elementary') === 0) { $offering = 'Purely ES'; }
        $row[1]='Region VIII';$row[2]='Leyte';$row[3]=(string)$school['district'];$row[4]=(string)$school['school_id'];$row[5]=(string)$school['school_id'];
        $row[7]=(string)$school['school_name'];$row[8]=(string)($school['street'] ?? '');$row[10]=(string)($school['province'] ?: 'LEYTE');$row[11]=(string)($school['municipality'] ?? '');
        $row[12]=(string)($school['legislative_district'] ?? '');$row[13]=(string)($school['barangay'] ?? '');$row[14]='Public';$row[15]='DepED Managed';$row[18]=$offering;
        foreach ($school['counts'] as $offset => $count) { $row[19 + $offset] = (int)$count; }

        $acad = array_sum(array_slice($school['counts'], 0, 144));
        $admin = array_sum(array_slice($school['counts'], 144, 24));
        $row[201] = $acad > 0 && $admin > 0 ? 'With ACAD & ADMIN' : ($acad > 0 ? 'With ACAD only' : ($admin > 0 ? 'With ADMIN only' : 'No classified functional computers'));
        $elem = array_sum(array_slice($school['counts'], 0, 24)) + array_sum(array_slice($school['counts'], 72, 24));
        $jhs = array_sum(array_slice($school['counts'], 24, 24)) + array_sum(array_slice($school['counts'], 96, 24));
        $shs = array_sum(array_slice($school['counts'], 48, 24)) + array_sum(array_slice($school['counts'], 120, 24));
        $offeringKey = r8ReportNormalize($offering);
        $inconsistent = (str_contains($offeringKey, 'purely es') && ($jhs + $shs) > 0)
            || (str_contains($offeringKey, 'purely jhs') && ($elem + $shs) > 0)
            || (str_contains($offeringKey, 'purely shs') && ($elem + $jhs) > 0);
        $row[202] = $inconsistent ? 'Review - computer level differs from school offering' : 'Consistent with recorded school offering';
        if ((int)$school['unclassified'] > 0) {
            $row[203] = number_format((int)$school['unclassified']) . ' functional computer(s) excluded because the end user or location could not be classified.';
        }
        $rows[] = $row;
    }
    return $rows;
}
