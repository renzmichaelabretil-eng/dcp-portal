<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/xlsx.php';
require __DIR__ . '/lib/schools_by_district.php';
require __DIR__ . '/lib/school_map.php';
require __DIR__ . '/lib/internet_map.php';
require __DIR__ . '/lib/simple_pdf.php';
require __DIR__ . '/lib/teacher_laptops.php';
require_once __DIR__ . '/lib/coordinates.php';
require __DIR__ . '/lib/inventory_importer.php';
require __DIR__ . '/lib/ict_items_import.php';
require __DIR__ . '/lib/school_portal.php';
require __DIR__ . '/lib/r8_functional_report.php';
$presenceHelper = __DIR__ . '/lib/online_presence.php';
if (is_file($presenceHelper)) { require_once $presenceHelper; }

$pdo = db();
$page = $_GET['page'] ?? 'dashboard';
$schedulerRequested = $page === 'scheduler' || ($_POST['action'] ?? '') === 'save_schedule' || ($_GET['action']??'')==='export_schedules';
if ($schedulerRequested) { require_once __DIR__ . '/lib/scheduler.php'; }
$allowedPages = ['dashboard', 'area-upload-progress', 'division-devices', 'districts-by-area', 'schools-by-district', 'school-map', 'internet-map', 'leadership-directory', 'schools', 'school-form', 'monitoring', 'school-profile', 'device-dashboard', 'device-audit', 'personnel-form', 'personnel-directory', 'teacher-laptops', 'connectivity-directory', 'connectivity-bulk-upload', 'inventory-mismatches', 'ledger', 'package-recipients', 'allocation-planner', 'data-quality', 'school-submissions', 'school-access', 'school-access-history', 'admins', 'online-accounts', 'receipt-form', 'asset-form', 'asset-bulk-upload', 'inventory-import', 'bulk-upload', 'reports'];
$allowedPages[] = 'scheduler';
if (!in_array($page, $allowedPages, true)) {
    $page = 'dashboard';
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
}

function flash(string $message, string $type = 'success'): void { $_SESSION['flash'] = [$message, $type]; }
function currentAdminUrl(): string {
    $query = (string)($_SERVER['QUERY_STRING'] ?? '');
    return 'index.php' . ($query !== '' ? '?' . $query : '');
}
function localReturnUrl(mixed $value, string $fallback): string {
    $url = trim((string)$value);
    if ($url === '' || preg_match('/[\r\n]/', $url) || str_starts_with($url, 'http://') || str_starts_with($url, 'https://') || str_starts_with($url, '//')) {
        return $fallback;
    }
    return preg_match('/^index\.php(?:\?[^#]*)?(?:#[A-Za-z0-9_-]+)?$/', $url) ? $url : $fallback;
}
function requestReturnUrl(string $fallback): string {
    return localReturnUrl($_POST['return_url'] ?? $_GET['return_url'] ?? '', $fallback);
}
function withReturnUrl(string $url, string $returnUrl): string {
    return $url . (str_contains($url, '?') ? '&' : '?') . 'return_url=' . rawurlencode($returnUrl);
}
/**
 * Runs a device-classification query, reusing the last result while the
 * asset and school columns it depends on are unchanged. The checksum costs
 * ~0.1s; the classification itself costs 1-2s on 60k assets.
 */
function cachedDeviceRows(PDO $pdo, string $sql): array {
    static $signature = null;
    if ($signature === null) {
        $assets = $pdo->query('SELECT COUNT(*),COALESCE(SUM(CRC32(CONCAT_WS("|",id,school_id,item_type,model,specifications,condition_status,acquisition_cost))),0) FROM receipt_assets')->fetch(PDO::FETCH_NUM);
        $schools = $pdo->query('SELECT COUNT(*),COALESCE(SUM(CRC32(CONCAT_WS("|",id,school_id,school_name,area,district))),0) FROM schools')->fetch(PDO::FETCH_NUM);
        $signature = implode(':', array_merge($assets, $schools));
    }
    $dir = __DIR__ . '/data/cache';
    $file = $dir . '/devices-' . md5($sql) . '.json';
    $cached = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (is_array($cached) && ($cached['signature'] ?? '') === $signature && is_array($cached['rows'] ?? null)) {
        return $cached['rows'];
    }
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    if (is_dir($dir) || @mkdir($dir, 0775, true)) {
        @file_put_contents($file . '.tmp', json_encode(['signature' => $signature, 'rows' => $rows]));
        @rename($file . '.tmp', $file);
    }
    return $rows;
}
/** Package options for the school that owns $receiptId (empty when none is selected). */
function schoolPackageOptions(PDO $pdo, int $receiptId): array {
    if ($receiptId < 1) { return []; }
    $stmt = $pdo->prepare('SELECT r.id,r.program_year,r.package_type,s.school_name,s.school_id,(SELECT COUNT(*) FROM receipt_assets a WHERE a.receipt_id=r.id) asset_count FROM receipts r JOIN schools s ON s.id=r.school_id WHERE r.school_id=(SELECT school_id FROM receipts WHERE id=?) ORDER BY r.program_year DESC,r.package_type');
    $stmt->execute([$receiptId]);
    return $stmt->fetchAll();
}
function divisionDeviceTotalsSql(): string {
    return '
        SELECT
          CASE
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%laptop%"
              OR LOWER(COALESCE(a.model,"")) LIKE "%laptop%"
              OR LOWER(COALESCE(a.specifications,"")) LIKE "%laptop%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%notebook%" THEN "Laptop"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%desktop%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%computer set%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%workstation%" THEN "Desktop / Computer Set"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%smart tv%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%television%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%lcd%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%led tv%" THEN "Smart TV / Display"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%printer%" THEN "Printer"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%scanner%" THEN "Scanner"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%external hard%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%external hdd%"
              OR LOWER(COALESCE(a.model,"")) LIKE "%hdd%"
              OR LOWER(COALESCE(a.specifications,"")) LIKE "%hard drive%" THEN "External Hard Drive"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%router%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%modem%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%switch%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%access point%" THEN "Network Device"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%ups%"
              OR LOWER(COALESCE(a.model,"")) LIKE "%ups%" THEN "UPS / Power Backup"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%projector%" THEN "Projector"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%tablet%" THEN "Tablet"
            ELSE "Other ICT Equipment"
          END device_type,
          COUNT(*) total_devices,
          COUNT(DISTINCT a.school_id) school_count,
          SUM(CASE WHEN LOWER(COALESCE(a.condition_status,"")) IN ("serviceable","functional") THEN 1 ELSE 0 END) serviceable_devices,
          SUM(CASE WHEN LOWER(COALESCE(a.condition_status,"")) IN ("for repair","unserviceable","for replacement","partially functional") THEN 1 ELSE 0 END) attention_devices,
          COALESCE(SUM(a.acquisition_cost),0) total_value
        FROM receipt_assets a
        GROUP BY device_type
        ORDER BY total_devices DESC, device_type
    ';
}
function divisionDeviceSchoolTotalsSql(): string {
    return '
        SELECT
          CASE
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%laptop%"
              OR LOWER(COALESCE(a.model,"")) LIKE "%laptop%"
              OR LOWER(COALESCE(a.specifications,"")) LIKE "%laptop%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%notebook%" THEN "Laptop"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%desktop%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%computer set%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%workstation%" THEN "Desktop / Computer Set"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%smart tv%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%television%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%lcd%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%led tv%" THEN "Smart TV / Display"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%printer%" THEN "Printer"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%scanner%" THEN "Scanner"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%external hard%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%external hdd%"
              OR LOWER(COALESCE(a.model,"")) LIKE "%hdd%"
              OR LOWER(COALESCE(a.specifications,"")) LIKE "%hard drive%" THEN "External Hard Drive"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%router%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%modem%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%switch%"
              OR LOWER(COALESCE(a.item_type,"")) LIKE "%access point%" THEN "Network Device"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%ups%"
              OR LOWER(COALESCE(a.model,"")) LIKE "%ups%" THEN "UPS / Power Backup"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%projector%" THEN "Projector"
            WHEN LOWER(COALESCE(a.item_type,"")) LIKE "%tablet%" THEN "Tablet"
            ELSE "Other ICT Equipment"
          END device_type,
          s.id school_db_id,
          s.area,
          s.district,
          s.school_id school_code,
          s.school_name,
          COUNT(*) total_devices,
          SUM(CASE WHEN LOWER(COALESCE(a.condition_status,"")) IN ("serviceable","functional") THEN 1 ELSE 0 END) serviceable_devices,
          SUM(CASE WHEN LOWER(COALESCE(a.condition_status,"")) IN ("for repair","unserviceable","for replacement","partially functional") THEN 1 ELSE 0 END) attention_devices,
          COALESCE(SUM(a.acquisition_cost),0) total_value
        FROM receipt_assets a
        JOIN schools s ON s.id=a.school_id
        GROUP BY device_type,s.id,s.area,s.district,s.school_id,s.school_name
        ORDER BY device_type,total_devices DESC,s.school_name
    ';
}
function nextAssetPropertyNumber(PDO $pdo, int $schoolDbId, string $schoolCode, int $year): string {
    $cleanCode = preg_replace('/[^A-Za-z0-9]/', '', $schoolCode) ?: (string)$schoolDbId;
    $prefix = 'ICT-'.$cleanCode.'-'.$year.'-';
    $stmt = $pdo->prepare('SELECT property_no FROM receipt_assets WHERE school_id=? AND property_no LIKE ? ORDER BY property_no DESC LIMIT 1');
    $stmt->execute([$schoolDbId,$prefix.'%']);
    $last = (string)($stmt->fetchColumn() ?: '');
    $sequence = 1;
    if (preg_match('/(\d+)$/',$last,$match)) { $sequence=(int)$match[1]+1; }
    do {
        $propertyNo=$prefix.str_pad((string)$sequence,5,'0',STR_PAD_LEFT);
        $check=$pdo->prepare('SELECT 1 FROM receipt_assets WHERE school_id=? AND property_no=?');
        $check->execute([$schoolDbId,$propertyNo]);
        $sequence++;
    } while ($check->fetchColumn() !== false);
    return $propertyNo;
}
function navClass(string $name, string $current): string {
    $linkedPages = [
        'dashboard' => ['division-devices'],
        'monitoring' => ['school-profile', 'device-dashboard', 'device-audit', 'connectivity-directory', 'connectivity-bulk-upload', 'inventory-mismatches'],
        'teacher-laptops' => [],
        'schools' => ['school-form'],
        'personnel' => ['personnel-directory', 'personnel-form'],
        'assets' => ['asset-form', 'asset-bulk-upload'],
        'ledger' => ['receipt-form'],
    ];
    return $name === $current || in_array($current, $linkedPages[$name] ?? [], true) ? 'active' : '';
}
function paginationSequence(int $currentPage, int $totalPages): array {
    if ($totalPages <= 7) { return range(1, max(1, $totalPages)); }
    $items = [1];
    $start = max(2, $currentPage - 1);
    $end = min($totalPages - 1, $currentPage + 1);
    if ($currentPage <= 4) { $end = min($totalPages - 1, 5); }
    if ($currentPage >= $totalPages - 3) { $start = max(2, $totalPages - 4); }
    if ($start > 2) { $items[] = 'ellipsis'; }
    for ($pageNumber = $start; $pageNumber <= $end; $pageNumber++) { $items[] = $pageNumber; }
    if ($end < $totalPages - 1) { $items[] = 'ellipsis'; }
    $items[] = $totalPages;
    return $items;
}
/** Reads ?p= and ?per_page= and returns [pageNo, perPage, offset, pages] for a total row count. */
function serverPagination(int $total, int $defaultPerPage = 50): array {
    $perPage = (int)($_GET['per_page'] ?? $defaultPerPage);
    if (!in_array($perPage, [20, 50, 100, 200], true)) { $perPage = $defaultPerPage; }
    $pages = max(1, (int)ceil($total / $perPage));
    $pageNo = min(max(1, (int)($_GET['p'] ?? 1)), $pages);
    return [$pageNo, $perPage, ($pageNo - 1) * $perPage, $pages];
}
function renderServerPagination(int $pageNo, int $perPage, int $pages, int $total, string $noun, string $anchor = ''): string {
    $link = static fn(array $changes): string => '?' . e(http_build_query(array_merge($_GET, $changes))) . ($anchor !== '' ? '#' . $anchor : '');
    $offset = ($pageNo - 1) * $perPage;
    $html = '<div class="pagination modern-pagination"><div class="pagination-summary"><span>Showing ' . ($total ? number_format($offset + 1) : 0) . '–' . number_format(min($offset + $perPage, $total)) . ' of ' . number_format($total) . ' ' . e($noun) . '</span>';
    $html .= '<label>Rows:<select aria-label="Rows per page" onchange="if(this.value){window.location.href=this.value}">';
    foreach ([20, 50, 100, 200] as $size) { $html .= '<option value="' . $link(['per_page' => $size, 'p' => 1]) . '"' . ($size === $perPage ? ' selected' : '') . '>' . $size . '</option>'; }
    $html .= '</select></label></div>';
    if ($pages > 1) {
        $html .= '<nav class="pagination-pages" aria-label="' . e(ucfirst($noun)) . ' pages">';
        $html .= '<a class="pagination-arrow' . ($pageNo <= 1 ? ' disabled" aria-disabled="true"' : '" href="' . $link(['p' => $pageNo - 1]) . '"') . '><span class="button-icon-symbol" aria-hidden="true">chevron_left</span><span class="sr-only">Previous page</span></a>';
        foreach (paginationSequence($pageNo, $pages) as $item) {
            $html .= $item === 'ellipsis' ? '<span class="pagination-ellipsis">…</span>' : '<a class="pagination-page' . ($item === $pageNo ? ' active" aria-current="page"' : '"') . ' href="' . $link(['p' => $item]) . '">' . $item . '</a>';
        }
        $html .= '<a class="pagination-arrow' . ($pageNo >= $pages ? ' disabled" aria-disabled="true"' : '" href="' . $link(['p' => $pageNo + 1]) . '"') . '><span class="button-icon-symbol" aria-hidden="true">chevron_right</span><span class="sr-only">Next page</span></a></nav>';
    }
    return $html . '</div>';
}
function statusClass(string $status): string {
    if (str_contains($status, 'No recorded assets in Excel') || str_contains($status, 'Possible duplicate of')) {
        return 'issue';
    }
    return match ($status) {
        'Pending Documentation', 'For Inspection', 'Partially Functional', 'Not Yet Inspected' => 'pending',
        'With Issue', 'Returned', 'For Repair', 'Unserviceable', 'For Replacement' => 'issue',
        default => ''
    };
}
function cleanAdminUsername(string $username): string {
    return strtolower(trim($username));
}
function normalizedPosition(?string $position): string {
    return trim((string)preg_replace('/[^a-z0-9]+/',' ',strtolower((string)$position)));
}
function isTeachingPosition(?string $position): bool {
    $normalized=normalizedPosition($position);
    return str_contains($normalized,'teacher')&&!str_contains($normalized,'head teacher');
}
function isTeachingRelatedPosition(?string $position): bool {
    $normalized=normalizedPosition($position);
    foreach(['head teacher','principal','district supervisor','psds','school head'] as $teachingTerm){
        if(str_contains($normalized,$teachingTerm)){return true;}
    }
    return false;
}
function personnelCategory(?string $position): string {
    if(normalizedPosition($position)===''){return 'Unclassified';}
    if(isTeachingPosition($position)){return 'Teaching';}
    if(isTeachingRelatedPosition($position)){return 'Teaching-Related';}
    return 'Non-Teaching';
}
/** Formats a personnel record as "First M. Last Suffix" for copying. */
function personnelCopyName(array $person): string {
    $clean=static fn(mixed $value): string=>trim((string)preg_replace(['/\s+-\s*\d+\s*$/','/\s+/'],['',' '],(string)$value)," \t\n\r\0\x0B,");
    $isSuffix=static fn(string $token): bool=>(bool)preg_match('/^(jr|sr|i{1,3}|iv|v|vi{1,3})\.?$/i',$token);
    $formatSuffix=static fn(string $token): string=>preg_match('/^(jr|sr)$/i',$token)?ucfirst(strtolower($token)).'.':strtoupper($token);
    $properCase=static fn(string $value): string=>(string)preg_replace_callback("/(?<=\\b[Oo]')\\p{Ll}/u",static fn(array $m): string=>mb_strtoupper($m[0]),mb_convert_case(mb_strtolower($value),MB_CASE_TITLE));
    $last=$clean($person['last_name']??'');
    $first=$clean($person['first_name']??'');
    $middle=$clean($person['middle_name']??'');
    $suffix=$clean($person['suffix']??'');
    if($first===''||$last===''){
        $full=$clean($person['full_name']??'');
        $first=$middle=$suffix='';
        if(str_contains($full,',')){
            [$last,$given]=array_map('trim',explode(',',$full,2));
            $lastTokens=explode(' ',$last);
            if(count($lastTokens)>1&&$isSuffix(end($lastTokens))){$suffix=array_pop($lastTokens);$last=implode(' ',$lastTokens);}
            $tokens=array_values(array_filter(preg_split('/[\s,]+/',$given)?:[],'strlen'));
            if($tokens&&$isSuffix(end($tokens))){$suffix=array_pop($tokens);}
            if(count($tokens)>1){
                $middle=array_pop($tokens);
                // Keep Filipino middle-name particles together, e.g. "De Guzman", "Dela Cruz", "De los Reyes".
                while(count($tokens)>1&&preg_match('/^(de|del|dela|della|delos|los|las|la|san|sta\.?|santa|santo|sto\.?)$/i',end($tokens))){$middle=array_pop($tokens).' '.$middle;}
            }
            $first=implode(' ',$tokens);
        }else{
            return $full;
        }
    }
    if(preg_match('/^(n\/?a|none|-+)$/i',$middle)){$middle='';}
    $middleInitial=$middle!==''?mb_strtoupper(mb_substr($middle,0,1)).'.':'';
    $suffix=rtrim($suffix,'.');
    return implode(' ',array_filter([$properCase($first),$middleInitial,$properCase($last),$suffix!==''?$formatSuffix($suffix):''],'strlen'));
}
function inventoryTeacherComparison(array $personnel, mixed $previousTeacherCount, bool $personnelSheetPresent = true): array {
    $counts=['teaching'=>0,'teaching_related'=>0,'non_teaching'=>0,'unclassified'=>0,'active_total'=>0];
    $seen=[];
    foreach($personnel as $person){
        if(!empty($person['inactive'])){continue;}
        $employeeId=strtolower(trim((string)($person['employee_id']??'')));
        $fullName=mb_strtolower(trim((string)($person['full_name']??'')),'UTF-8');
        $position=strtolower(trim((string)($person['position']??'')));
        $identity=$employeeId!==''?'employee:'.$employeeId:'name:'.$fullName.'|'.$position;
        if(isset($seen[$identity])){continue;}
        $seen[$identity]=true;
        $counts['active_total']++;
        $category=personnelCategory((string)($person['position']??''));
        if($category==='Teaching'){$counts['teaching']++;}
        elseif($category==='Teaching-Related'){$counts['teaching_related']++;}
        elseif($category==='Non-Teaching'){$counts['non_teaching']++;}
        else{$counts['unclassified']++;}
    }
    $previous=($previousTeacherCount===null||$previousTeacherCount==='')?null:(int)$previousTeacherCount;
    $difference=$previous===null?null:$counts['teaching']-$previous;
    $status=!$personnelSheetPresent?'no-sheet':($previous===null?'no-baseline':($difference===0?'match':($difference>0?'higher':'lower')));
    return $counts+[
        'previous_teacher_count'=>$previous,
        'difference'=>$difference,
        'status'=>$status,
        'personnel_sheet_present'=>$personnelSheetPresent,
    ];
}
function prepareAdminInventoryPreview(PDO $pdo,string $path,string $name):array {
    $preview=extractInventoryWorkbook($path);
    $schoolCheck=$pdo->prepare('SELECT id,school_name,district,area,teacher_count,teacher_count_updated_at FROM schools WHERE school_id=?');
    $schoolCheck->execute([$preview['school']['school_id']]);$registrySchool=$schoolCheck->fetch();
    if(!$registrySchool){throw new RuntimeException('School ID '.$preview['school']['school_id'].' is not in the School Registry');}
    $preview['registry_school']=$registrySchool;
    $preview['teacher_comparison']=inventoryTeacherComparison($preview['personnel']??[],$registrySchool['teacher_count']??null,(bool)($preview['personnel_sheet_present']??false));
    $preview=inventoryResolveBlankPackages($pdo,(int)$registrySchool['id'],$preview);
    $preview['source_file']=basename($name);$preview['file_hash']=hash_file('sha256',$path);
    $preview['duplicate_summary']=inventoryDuplicateSummary($pdo,(int)$registrySchool['id'],$preview);
    return $preview;
}
function activateNextAdminInventoryPreview(PDO $pdo):array {
    $queue=$_SESSION['inventory_preview_queue']??[];$errors=[];
    while($queue){
        $item=array_shift($queue);
        try{
            if(isset($item['queued_path'])){$preview=prepareAdminInventoryPreview($pdo,(string)$item['queued_path'],(string)$item['name']);@unlink((string)$item['queued_path']);}
            else{$preview=$item;}
            $_SESSION['inventory_preview']=$preview;$_SESSION['inventory_preview_file']=$preview['source_file'];$_SESSION['inventory_preview_queue']=$queue;
            return [true,$errors];
        }catch(Throwable $error){if(isset($item['queued_path'])){@unlink((string)$item['queued_path']);}$errors[]=basename((string)($item['name']??'Workbook')).': '.$error->getMessage();}
    }
    unset($_SESSION['inventory_preview_queue']);return [false,$errors];
}
function normalizedPositionSql(string $column): string {
    return 'LOWER(TRIM(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE('.$column.',""),".",""),"-"," "),"/"," "),"  "," "),"  "," ")))';
}
function teachingPositionSql(string $column): string {
    $normalized=normalizedPositionSql($column);
    return '('.$normalized.' LIKE "%teacher%" AND '.$normalized.' NOT LIKE "%head teacher%")';
}
function teachingRelatedSql(string $column): string {
    $normalized=normalizedPositionSql($column);
    return '('.$normalized.' LIKE "%head teacher%" OR '.$normalized.' LIKE "%principal%" OR '.$normalized.' LIKE "%district supervisor%" OR '.$normalized.' LIKE "%psds%" OR '.$normalized.' LIKE "%school head%")';
}
function educationWorkforceSql(string $column): string {
    return '('.teachingPositionSql($column).' OR '.teachingRelatedSql($column).')';
}
function packageRecipientRows(PDO $pdo, array $filters): array {
    $package=trim((string)($filters['package']??''));
    if($package===''){return [];}
    $q=trim((string)($filters['q']??''));
    $year=(int)($filters['year']??0);
    $area=trim((string)($filters['area']??''));
    $district=trim((string)($filters['district']??''));
    $level=trim((string)($filters['level']??''));
    $where=['LOWER(TRIM(r.package_type))=LOWER(TRIM(?))'];$params=[$package];
    if($q!==''){$where[]='(s.school_name LIKE ? OR s.school_id LIKE ?)';array_push($params,"%$q%","%$q%");}
    if($year>=1900){$where[]='r.program_year=?';$params[]=$year;}
    if($area!==''){$where[]='s.area=?';$params[]=$area;}
    if($district!==''){$where[]='s.district=?';$params[]=$district;}
    if(in_array($level,['Elementary','Secondary'],true)){$where[]='s.school_level=?';$params[]=$level;}
    $sql='SELECT r.id receipt_id,r.program_year,r.date_received,r.quantity,r.status,r.functionality_status,r.funding_source,
                 s.id school_db_id,s.school_id school_code,s.school_name,s.area,s.district,s.school_level,s.curricular_offering
          FROM receipts r JOIN schools s ON s.id=r.school_id
          WHERE '.implode(' AND ',$where).'
          ORDER BY (s.area+0),s.area,s.district,s.school_name,r.program_year DESC,
                   CASE WHEN TRIM(COALESCE(r.date_received,""))="" THEN 1 ELSE 0 END,r.date_received DESC,r.id DESC';
    $stmt=$pdo->prepare($sql);$stmt->execute($params);
    $schools=[];
    foreach($stmt as $receipt){
        $schoolId=(int)$receipt['school_db_id'];
        if(!isset($schools[$schoolId])){
            $schools[$schoolId]=[
                'school_db_id'=>$schoolId,'school_code'=>$receipt['school_code'],'school_name'=>$receipt['school_name'],
                'area'=>$receipt['area'],'district'=>$receipt['district'],'school_level'=>$receipt['school_level'],
                'curricular_offering'=>$receipt['curricular_offering'],'receipt_entries'=>0,'total_quantity'=>0,'years'=>[],
                'funding_sources'=>[],'latest_year'=>(int)$receipt['program_year'],'latest_date'=>$receipt['date_received'],
                'latest_status'=>$receipt['status'],'latest_functionality'=>$receipt['functionality_status'],
            ];
        }
        $schools[$schoolId]['receipt_entries']++;
        $schools[$schoolId]['total_quantity']+=(int)$receipt['quantity'];
        $schools[$schoolId]['years'][(int)$receipt['program_year']]=true;
        $funding=withoutMissingYear($receipt['funding_source']);
        if($funding!==''){$schools[$schoolId]['funding_sources'][$funding]=true;}
    }
    foreach($schools as &$school){
        $years=array_keys($school['years']);rsort($years,SORT_NUMERIC);
        $school['years_text']=implode(', ',array_map('packageYear',$years));
        $school['funding_text']=$school['funding_sources']?implode(', ',array_keys($school['funding_sources'])):'Not recorded';
        unset($school['years'],$school['funding_sources']);
    }
    unset($school);
    return array_values($schools);
}
function allocationCandidateRows(PDO $pdo, array $filters, bool $excludeActivePlans=true): array {
    $package=trim((string)($filters['package']??''));
    $targetYear=(int)($filters['target_year']??date('Y'));
    if($package===''||$targetYear<2015){return [];}
    $q=trim((string)($filters['q']??''));
    $area=trim((string)($filters['area']??''));
    $district=trim((string)($filters['district']??''));
    $level=trim((string)($filters['level']??''));
    $offering=trim((string)($filters['offering']??''));
    $where=[];$params=[$package,$package,$package,$package,$targetYear];
    if($q!==''){$where[]='(s.school_name LIKE ? OR s.school_id LIKE ? OR s.district LIKE ?)';array_push($params,"%$q%","%$q%","%$q%");}
    if($area!==''){$where[]='s.area=?';$params[]=$area;}
    if($district!==''){$where[]='s.district=?';$params[]=$district;}
    if(in_array($level,['Elementary','Secondary'],true)){$where[]='s.school_level=?';$params[]=$level;}
    if($offering!==''){$where[]='s.curricular_offering=?';$params[]=$offering;}
    $sql='WITH history AS (
            SELECT r.school_id,
                   COUNT(*) all_entries,COALESCE(SUM(r.quantity),0) all_quantity,MAX(r.program_year) last_any_year,
                   SUM(CASE WHEN LOWER(TRIM(r.package_type))=LOWER(TRIM(?)) THEN 1 ELSE 0 END) same_entries,
                   COALESCE(SUM(CASE WHEN LOWER(TRIM(r.package_type))=LOWER(TRIM(?)) THEN r.quantity ELSE 0 END),0) same_quantity,
                   MAX(CASE WHEN LOWER(TRIM(r.package_type))=LOWER(TRIM(?)) THEN r.program_year END) last_same_year
            FROM receipts r WHERE r.program_year>=2015 GROUP BY r.school_id
          ),
          active_plan AS (
            SELECT aps.school_id,MIN(ap.id) plan_id
            FROM allocation_plan_schools aps JOIN allocation_plans ap ON ap.id=aps.plan_id
            WHERE LOWER(TRIM(ap.package_type))=LOWER(TRIM(?))
              AND ap.target_year=? AND ap.status IN ("Draft","Approved","Completed")
            GROUP BY aps.school_id
          )
          SELECT s.id school_db_id,s.school_id school_code,s.school_name,s.area,s.district,s.school_level,s.curricular_offering,
                 COALESCE(h.all_entries,0) all_entries,COALESCE(h.all_quantity,0) all_quantity,h.last_any_year,
                 COALESCE(h.same_entries,0) same_entries,COALESCE(h.same_quantity,0) same_quantity,h.last_same_year,
                 ap.plan_id active_plan_id
          FROM schools s LEFT JOIN history h ON h.school_id=s.id LEFT JOIN active_plan ap ON ap.school_id=s.id'.
          ($where?' WHERE '.implode(' AND ',$where):'').'
          ORDER BY (s.area+0),s.area,s.district,s.school_name';
    $stmt=$pdo->prepare($sql);$stmt->execute($params);$candidates=[];
    foreach($stmt as $school){
        if($excludeActivePlans&&!empty($school['active_plan_id'])){continue;}
        $sameEntries=(int)$school['same_entries'];$allEntries=(int)$school['all_entries'];
        $lastSame=(int)($school['last_same_year']??0);$lastAny=(int)($school['last_any_year']??0);
        $sameGap=$lastSame>0?max(0,$targetYear-$lastSame):null;
        $anyGap=$lastAny>0?max(0,$targetYear-$lastAny):null;
        $selectedNeed=$sameEntries===0?65.0:(float)min(35,$sameGap*5);
        $overallNeed=$allEntries===0?25.0:(float)max(0,25-min(25,$allEntries*2.5));
        $recencyNeed=$lastAny===0?10.0:(float)min(10,$anyGap*2);
        $score=round($selectedNeed+$overallNeed+$recencyNeed,1);
        $reasons=[];
        $reasons[]=$sameEntries===0?'Never received this package':'Last received this package in '.$lastSame.' ('.$sameGap.' year'.($sameGap===1?'':'s').' ago)';
        $reasons[]=$allEntries===0?'No DCP package history since 2015':$allEntries.' total receipt entr'.($allEntries===1?'y':'ies').' since 2015';
        $reasons[]=$lastAny===0?'No recent allocation on record':'Most recent package allocation: '.$lastAny;
        $school['priority_score']=$score;
        $school['priority_tier']=$score>=80?'Very High':($score>=65?'High':($score>=45?'Moderate':'Lower'));
        $school['rationale']=implode('; ',$reasons).'.';
        $candidates[]=$school;
    }
    usort($candidates,static function(array $a,array $b):int{
        $scoreOrder=(float)$b['priority_score']<=>(float)$a['priority_score'];if($scoreOrder!==0){return $scoreOrder;}
        $sameOrder=(int)$a['same_entries']<=>(int)$b['same_entries'];if($sameOrder!==0){return $sameOrder;}
        $allOrder=(int)$a['all_entries']<=>(int)$b['all_entries'];if($allOrder!==0){return $allOrder;}
        return strcasecmp((string)$a['school_name'],(string)$b['school_name']);
    });
    foreach($candidates as $index=>&$candidate){$candidate['recommendation_rank']=$index+1;}
    unset($candidate);
    return $candidates;
}
function saveReceiptDocuments(PDO $pdo, int $receiptId, array $files): array {
    $errors = [];
    $uploadDir = __DIR__ . '/data/uploads';
    if (!is_dir($uploadDir)) { mkdir($uploadDir, 0775, true); }
    $allowedExtensions = ['pdf','doc','docx','xls','xlsx','csv','jpg','jpeg','png'];
    $names = $files['name'] ?? [];
    foreach ((array)$names as $index => $originalName) {
        $error = (int)($files['error'][$index] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) { continue; }
        if ($error !== UPLOAD_ERR_OK) { $errors[] = "$originalName could not be uploaded"; continue; }
        $tmpName = (string)($files['tmp_name'][$index] ?? '');
        $size = (int)($files['size'][$index] ?? 0);
        $extension = strtolower(pathinfo((string)$originalName, PATHINFO_EXTENSION));
        if (!in_array($extension, $allowedExtensions, true)) { $errors[] = "$originalName has an unsupported file type"; continue; }
        if ($size < 1 || $size > 10 * 1024 * 1024) { $errors[] = "$originalName must be between 1 byte and 10 MB"; continue; }
        if (!is_uploaded_file($tmpName)) { $errors[] = "$originalName is not a valid upload"; continue; }
        $storedName = bin2hex(random_bytes(20)) . '.' . $extension;
        if (!move_uploaded_file($tmpName, $uploadDir . '/' . $storedName)) { $errors[] = "$originalName could not be saved"; continue; }
        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($uploadDir . '/' . $storedName) ?: 'application/octet-stream';
        $stmt = $pdo->prepare('INSERT INTO receipt_documents (receipt_id,original_name,stored_name,mime_type,file_size) VALUES (?,?,?,?,?)');
        $stmt->execute([$receiptId, basename((string)$originalName), $storedName, $mimeType, $size]);
    }
    return $errors;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(419);
        exit('Session expired. Please reload the login page.');
    }
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $lockedMinutes = loginLockedMinutes($pdo, 'admin', $username);
    if ($lockedMinutes > 0) {
        $_SESSION['login_error'] = loginLockedMessage($lockedMinutes);
        redirect('admin-login.php');
    }
    $stmt = $pdo->prepare('SELECT * FROM admin_users WHERE LOWER(username)=LOWER(?) AND is_active=1 LIMIT 1');
    $stmt->execute([$username]);
    $admin = $stmt->fetch();
    if ($admin && password_verify($password, (string)$admin['password_hash'])) {
        clearLoginFailures($pdo, 'admin', $username);
        session_regenerate_id(true);
        $_SESSION['authenticated'] = true;
        $_SESSION['admin_id'] = (int)$admin['id'];
        $_SESSION['admin_username'] = (string)$admin['username'];
        $_SESSION['admin_name'] = trim((string)($admin['display_name'] ?? '')) ?: (string)$admin['username'];
        $updateLogin = $pdo->prepare('UPDATE admin_users SET last_login_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=?');
        $updateLogin->execute([(int)$admin['id']]);
        flash('Welcome back, ' . $_SESSION['admin_name'] . '.');
        redirect('index.php');
    }
    recordLoginFailure($pdo, 'admin', $username);
    $_SESSION['login_error'] = 'Incorrect username or password.';
    redirect('admin-login.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'logout') {
    if (hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        if (function_exists('removeOnlinePresence')) { removeOnlinePresence($pdo, 'admin', (int)($_SESSION['admin_id']??0)); }
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    redirect('index.php');
}

if (empty($_SESSION['authenticated'])) {
    redirect('school-portal.php');
    $loginError = $_SESSION['login_error'] ?? null;
    unset($_SESSION['login_error']);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Login | School ICT Monitor</title>
  <link rel="icon" type="image/png" sizes="192x192" href="assets/images/favicon/dcp-192.png?v=20261130">
  <link rel="shortcut icon" href="assets/images/favicon/favicon.ico?v=20261130">
  <link rel="apple-touch-icon" href="assets/images/favicon/apple-touch-icon.png?v=20261130">
  <?php dcpStyles(); ?>
</head>
<body class="login-page">
  <main class="login-shell portal-choice-shell">
    <section class="login-card portal-choice-card">
      <div class="login-emblem system-login-logo"><img src="assets/images/dcp-logo.webp?v=20261130" alt="DCP Portal logo" width="222" height="256"></div>
      <p class="login-kicker">School ICT Monitoring System</p>
      <h1>Choose your portal</h1>
      <p class="subtitle">Admins manage division records. Schools can view and update their own ICT data directly.</p>
      <?php if ($loginError): ?><div class="flash error"><?= e($loginError) ?></div><?php endif; ?>
      <div class="portal-choice-grid">
        <section class="portal-choice-panel">
          <div class="portal-choice-icon" aria-hidden="true">admin_panel_settings</div>
          <h2>Admin Portal</h2>
          <p class="subtitle">For ICT admin users who manage schools, packages, assets, reports, accounts, and audit trails.</p>
          <div class="summary-strip" style="margin:16px 0">
            <span class="summary-chip">Admin dashboard</span>
            <span class="summary-chip">School activity</span>
            <span class="summary-chip">Reports</span>
          </div>
          <a class="btn" href="admin-login.php" style="width:100%;justify-content:center">Continue as Admin</a>
        </section>
        <section class="portal-choice-panel">
          <div class="portal-choice-icon school" aria-hidden="true">school</div>
          <h2>School Portal</h2>
          <p class="subtitle">For schools signing in with official School ID email like <strong>303380@deped.gov.ph</strong>.</p>
          <div class="summary-strip" style="margin:16px 0">
            <span class="summary-chip">View own DCP data</span>
            <span class="summary-chip">Save updates</span>
            <span class="summary-chip">Direct school access</span>
          </div>
          <a class="btn secondary" href="school-portal.php" style="width:100%;justify-content:center">Continue as School</a>
        </section>
      </div>
      <p class="login-footnote">Authorized users only · School changes are saved directly, so entries should be reviewed carefully before saving.</p>
    </section>
  </main>
<?php dcpScripts(); ?>
</body>
</html>
<?php
    exit;
}

$currentAdminId = (int)($_SESSION['admin_id'] ?? 0);
if ($currentAdminId < 1 && !empty($_SESSION['admin_username'])) {
    $stmt = $pdo->prepare('SELECT id,username,display_name FROM admin_users WHERE LOWER(username)=LOWER(?) LIMIT 1');
    $stmt->execute([(string)$_SESSION['admin_username']]);
    $currentAdmin = $stmt->fetch();
    if ($currentAdmin) {
        $currentAdminId = (int)$currentAdmin['id'];
        $_SESSION['admin_id'] = $currentAdminId;
        $_SESSION['admin_username'] = (string)$currentAdmin['username'];
        $_SESSION['admin_name'] = trim((string)($currentAdmin['display_name'] ?? '')) ?: (string)$currentAdmin['username'];
    }
}
if ($currentAdminId > 0 && function_exists('touchOnlinePresence')) {
    touchOnlinePresence($pdo, 'admin', $currentAdminId, (string)($_SESSION['admin_name']??$_SESSION['admin_username']??'Administrator'), $page);
}

if (($_GET['action'] ?? '') === 'download_document') {
    $documentId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    $stmt = $pdo->prepare('SELECT * FROM receipt_documents WHERE id=?');
    $stmt->execute([$documentId]);
    $document = $stmt->fetch();
    $path = $document ? __DIR__ . '/data/uploads/' . basename($document['stored_name']) : '';
    if (!$document || !is_file($path)) {
        http_response_code(404);
        exit('Document not found.');
    }
    $downloadName = str_replace(['"', "\r", "\n"], '', $document['original_name']);
    header('Content-Type: ' . $document['mime_type']);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . $downloadName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

if (($_GET['action'] ?? '') === 'download_connectivity_template') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="school-internet-access-template.csv"');
    $out=fopen('php://output','wb');
    fputcsv($out,['school_id','access_status','isp','project_name','connection_type','subscription_type','monthly_cost','account_number','plan_description','min_speed_mbps','max_speed_mbps','download_speed_mbps','upload_speed_mbps','ping_ms','signal_quality','service_rating','access_points','classrooms_covered','contract_start','contract_end','purpose','funding_source']);
    fputcsv($out,['120883','Connected','Sample ISP','School Fiber Service','Fiber','Postpaid','2500','ACC-001','100 Mbps Fiber','80','100','92','85','12','Good','Good','3','12','2026-01-01','2026-12-31','School internet','MOOE']);
    fputcsv($out,['120883','Connected','Starlink','PBBM Starlink Package','LEO Satellite','Government Funded','0','','Starlink Kit','','','','','','Good','Good','1','12','','','Backup internet','National Government']);
    fputcsv($out,['120885','Unserved','','Connectivity Survey','','','','','','','','','','','','','','','','','','']);
    fclose($out);exit;
}

if (($_GET['action']??'')==='export_schedules') {
    schedulerEnsureSchema($pdo);
    try {
        $range=schedulerDateRange((string)($_GET['from']??''),(string)($_GET['to']??''));
        $area=trim((string)($_GET['area']??''));$district=trim((string)($_GET['district']??''));
        $areas=schedulerAreas($pdo);
        if (($area!=='' && !array_key_exists($area,$areas)) || ($district!=='' && !in_array($district,$areas[$area]??[],true))) { throw new InvalidArgumentException('Invalid area or district.'); }
        $rows=schedulerReportRows($pdo,schedulerList($pdo,$range['start'],$range['end'],$area,$district));
        $xlsx=createSimpleXlsx($rows,'Schedules',true);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="Schedules-'.$range['start'].'-to-'.$range['end'].'.xlsx"');
        header('Content-Length: '.strlen($xlsx));echo $xlsx;exit;
    } catch(InvalidArgumentException $error) { http_response_code(400);exit($error->getMessage()); }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if(empty($_POST)&&empty($_FILES)&&(int)($_SERVER['CONTENT_LENGTH']??0)>0){
        http_response_code(413);
        exit('The selected files exceed the server batch-upload limit. Reduce the batch size or ask the hosting provider to apply the project .user.ini upload settings.');
    }
    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(419);
        exit('Session expired. Please go back and try again.');
    }

    $action = $_POST['action'] ?? '';
    if ($action === 'save_schedule') {
        if ($currentAdminId < 1) { http_response_code(403); exit('Admin sign-in required.'); }
        schedulerEnsureSchema($pdo);
        try {
            $data=schedulerValidate($_POST,schedulerAreas($pdo));
            $id=filter_var($_POST['id']??0,FILTER_VALIDATE_INT);
            if ($id===false || $id<0) { throw new InvalidArgumentException('Invalid schedule.'); }
            $excluded=schedulerExclusions($pdo,$data,$_POST['excluded_schools']??'[]');
            $pdo->beginTransaction();
            if ($id>0) {
                $check=$pdo->prepare('SELECT id FROM schedules WHERE id=?'); $check->execute([$id]);
                if (!$check->fetchColumn()) { throw new InvalidArgumentException('Schedule no longer exists.'); }
                $stmt=$pdo->prepare('UPDATE schedules SET title=?,schedule_date=?,area=?,district=?,location=?,notes=?,status=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
                $stmt->execute([...array_values($data),$id]);
            } else {
                $stmt=$pdo->prepare('INSERT INTO schedules (title,schedule_date,area,district,location,notes,status,created_by) VALUES (?,?,?,?,?,?,?,?)');
                $stmt->execute([...array_values($data),$currentAdminId]);
                $id=(int)$pdo->lastInsertId();
            }
            $pdo->prepare('DELETE FROM schedule_school_exclusions WHERE schedule_id=?')->execute([$id]);
            $excludeStmt=$pdo->prepare('INSERT INTO schedule_school_exclusions(schedule_id,school_id) VALUES (?,?)');
            foreach($excluded as $schoolId) { $excludeStmt->execute([$id,$schoolId]); }
            $pdo->commit();
            unset($_SESSION['schedule_draft']); flash('Schedule saved.');
            redirect('index.php?'.http_build_query(['page'=>'scheduler','mode'=>'range','from'=>$data['schedule_date'],'to'=>$data['schedule_date'],'area'=>$data['area'],'district'=>$data['district']]));
        } catch (InvalidArgumentException $error) {
            if($pdo->inTransaction()) { $pdo->rollBack(); }
            $_SESSION['schedule_draft']=array_filter($_POST,'is_scalar'); flash($error->getMessage(),'error'); redirect('index.php?page=scheduler#schedule-editor');
        } catch (Throwable $error) {
            if($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $error;
        }
    }
    if($action==='process_fast_inventory_batch'){
        header('Content-Type: application/json; charset=UTF-8');
        $job=$_SESSION['inventory_batch_job']??null;
        if(!$job||empty($job['active'])){echo json_encode(['done'=>true,'message'=>'No active batch job.']);exit;}
        [$activated,$processingErrors]=activateNextAdminInventoryPreview($pdo);
        foreach($processingErrors as $processingError){$job['files'][]=['file'=>'Workbook','school'=>'—','status'=>'Failed validation','details'=>$processingError];$job['totals']['failed']++;$job['processed']++;}
        $currentFile='';$status='';
        if($activated){
            $current=$_SESSION['inventory_preview'];$currentFile=(string)($_SESSION['inventory_preview_file']??'Workbook');
            try{$result=importInventoryWorkbookData($pdo,$current,(bool)$job['overwrite']);$job['totals']['completed']++;foreach(['packagesAdded'=>'packages_added','packagesUpdated'=>'packages_updated','assetsAdded'=>'assets_added','assetsUpdated'=>'assets_updated','personnelAdded'=>'personnel_added','personnelUpdated'=>'personnel_updated'] as $source=>$target){$job['totals'][$target]+=(int)$result[$source];}$job['files'][]=['file'=>$currentFile,'school'=>(string)($current['registry_school']['school_name']??'—'),'status'=>'Imported','details'=>$result['packagesAdded'].' packages added, '.$result['assetsAdded'].' assets added, '.$result['personnelAdded'].' personnel added'.($result['coordinateNotice']!==''?'. '.$result['coordinateNotice']:'')];$status='Imported';}
            catch(Throwable $error){$job['totals']['failed']++;$job['files'][]=['file'=>$currentFile,'school'=>(string)($current['registry_school']['school_name']??'—'),'status'=>'Failed import','details'=>$error->getMessage()];$status='Failed';}
            $job['processed']++;unset($_SESSION['inventory_preview'],$_SESSION['inventory_preview_file']);
        }
        $job['active']=!empty($_SESSION['inventory_preview_queue']);$_SESSION['inventory_batch_job']=$job;
        $_SESSION['inventory_batch_result']=['created_at'=>$job['created_at'],'mode'=>$job['overwrite']?'Update matching records':'Add new records only','totals'=>$job['totals'],'files'=>$job['files']];
        echo json_encode(['done'=>!$job['active'],'processed'=>$job['processed'],'total'=>$job['total'],'file'=>$currentFile,'status'=>$status,'completed'=>$job['totals']['completed'],'failed'=>$job['totals']['failed']]);exit;
    }
    if ($action === 'create_teacher_laptop_campaign') {
        $title = trim((string)($_POST['title'] ?? ''));
        $instructions = trim((string)($_POST['instructions'] ?? ''));
        $startDate = trim((string)($_POST['start_date'] ?? date('Y-m-d')));
        $dueDate = trim((string)($_POST['due_date'] ?? ''));
        if ($title === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || ($dueDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate))) {
            flash('Enter a campaign title and valid campaign dates.', 'error');
            redirect('index.php?page=teacher-laptops#campaigns');
        }
        if ($dueDate !== '' && $dueDate < $startDate) {
            flash('Campaign due date cannot be earlier than its start date.', 'error');
            redirect('index.php?page=teacher-laptops#campaigns');
        }
        $pdo->beginTransaction();
        try {
            $stmt=$pdo->prepare('INSERT INTO teacher_laptop_campaigns (title,instructions,start_date,due_date,is_active,created_by) VALUES (?,?,?,?,1,?)');
            $stmt->execute([$title,$instructions,$startDate,$dueDate,$currentAdminId ?: null]);
            $campaignId=(int)$pdo->lastInsertId();
            $assign=$pdo->prepare(dbInsertIgnoreSql($pdo,'teacher_laptop_campaign_schools',['campaign_id','school_id','status']));
            foreach($pdo->query('SELECT id FROM schools ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $schoolId){$assign->execute([$campaignId,(int)$schoolId,'Not Started']);}
            $pdo->commit();
            flash('Teacher laptop update campaign launched for all schools.');
            redirect('index.php?page=teacher-laptops&campaign_id='.$campaignId.'#campaigns');
        } catch(Throwable $error) {
            if($pdo->inTransaction()){$pdo->rollBack();}
            flash('Campaign could not be created: '.$error->getMessage(),'error');
            redirect('index.php?page=teacher-laptops#campaigns');
        }
    }
    if ($action === 'close_teacher_laptop_campaign') {
        $campaignId=filter_input(INPUT_POST,'campaign_id',FILTER_VALIDATE_INT)?:0;
        $pdo->prepare('UPDATE teacher_laptop_campaigns SET is_active=0,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$campaignId]);
        flash('Teacher laptop update campaign closed.');
        redirect('index.php?page=teacher-laptops&campaign_id='.$campaignId.'#campaigns');
    }
    if ($action === 'validate_school_data') {
        $schoolId = filter_input(INPUT_POST, 'school_id', FILTER_VALIDATE_INT) ?: 0;
        $validationStatus = trim((string)($_POST['validation_status'] ?? 'Validated'));
        $validationNote = trim((string)($_POST['validation_note'] ?? ''));
        if (!in_array($validationStatus, ['Validated', 'Needs Follow-up'], true)) { $validationStatus = 'Validated'; }
        $schoolCheck = $pdo->prepare('SELECT school_name FROM schools WHERE id=?');
        $schoolCheck->execute([$schoolId]);
        $schoolName = $schoolCheck->fetchColumn();
        if (!$schoolName) {
            flash('School record was not found.', 'error');
        } else {
            $sql = dbUpsertSql($pdo, 'school_data_validations',
                ['school_id','status','note','validated_by_admin_id','validated_at'], ['school_id'],
                ['status','note','validated_by_admin_id','validated_at'], ['updated_at'=>'CURRENT_TIMESTAMP']);
            $pdo->prepare($sql)->execute([$schoolId,$validationStatus,$validationNote,$currentAdminId ?: null,date('Y-m-d H:i:s')]);
            flash($schoolName . ' marked as ' . strtolower($validationStatus) . '.');
        }
        $returnPage = max(1, filter_input(INPUT_POST, 'school_page', FILTER_VALIDATE_INT) ?: 1);
        redirect('index.php?page=school-submissions&status=All&school_page='.$returnPage.'#school-participation');
    }

    if ($action === 'clear_school_validation') {
        $schoolId = filter_input(INPUT_POST, 'school_id', FILTER_VALIDATE_INT) ?: 0;
        $pdo->prepare('DELETE FROM school_data_validations WHERE school_id=?')->execute([$schoolId]);
        flash('School validation was cleared.');
        $returnPage = max(1, filter_input(INPUT_POST, 'school_page', FILTER_VALIDATE_INT) ?: 1);
        redirect('index.php?page=school-submissions&status=All&school_page='.$returnPage.'#school-participation');
    }

    if ($action === 'save_school_google_email') {
        $schoolId=filter_input(INPUT_POST,'school_id',FILTER_VALIDATE_INT)?:0;
        $email=strtolower(trim((string)($_POST['google_email']??'')));
        $returnUrl='index.php?page=school-access&school_id='.$schoolId;
        if(!filter_var($email,FILTER_VALIDATE_EMAIL)||!preg_match('/@deped\.gov\.ph$/i',$email)){flash('Enter a valid @deped.gov.ph Google email.','error');redirect($returnUrl);}
        $schoolStmt=$pdo->prepare('SELECT id,school_id,school_name FROM schools WHERE id=?');$schoolStmt->execute([$schoolId]);$school=$schoolStmt->fetch();
        if(!$school){flash('School account was not found.','error');redirect('index.php?page=school-access');}
        $duplicate=$pdo->prepare('SELECT school_id FROM school_portal_accounts WHERE LOWER(email)=LOWER(?) AND school_id<>? LIMIT 1');$duplicate->execute([$email,$schoolId]);
        if($duplicate->fetchColumn()){flash('That Google email is already assigned to another school.','error');redirect($returnUrl);}
        $insert=$pdo->prepare(dbInsertIgnoreSql($pdo,'school_portal_accounts',['school_id','email','password_hash','must_change_password','is_active']));$insert->execute([$schoolId,$email,'',0,1]);
        $pdo->prepare('UPDATE school_portal_accounts SET email=?,password_hash="",must_change_password=0,is_active=1,updated_at=CURRENT_TIMESTAMP WHERE school_id=?')->execute([$email,$schoolId]);
        flash('DepEd Google login assigned to '.$school['school_name'].'.');redirect($returnUrl);
    }

    if ($action === 'toggle_school_portal_access') {
        $schoolId = filter_input(INPUT_POST, 'school_id', FILTER_VALIDATE_INT) ?: 0;
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        $returnUrl = 'index.php?page=school-access&school_id=' . $schoolId;
        $schoolStmt = $pdo->prepare('SELECT id,school_id,school_name FROM schools WHERE id=?');
        $schoolStmt->execute([$schoolId]);
        $school = $schoolStmt->fetch();
        if (!$school) {
            flash('School account was not found.', 'error');
            redirect('index.php?page=school-access');
        }
        $insert = $pdo->prepare(dbInsertIgnoreSql($pdo, 'school_portal_accounts', ['school_id', 'email', 'password_hash', 'must_change_password', 'is_active']));
        $insert->execute([(int)$school['id'], schoolOfficialEmail((string)$school['school_id']), '', 0, 1]);
        $toggle = $pdo->prepare('UPDATE school_portal_accounts SET is_active=?,updated_at=CURRENT_TIMESTAMP WHERE school_id=?');
        $toggle->execute([$isActive, (int)$school['id']]);
        flash('School portal access ' . ($isActive ? 'enabled' : 'disabled') . ' for ' . $school['school_name'] . '.');
        redirect($returnUrl);
    }

    if ($action === 'create_admin_user') {
        $username = cleanAdminUsername((string)($_POST['username'] ?? ''));
        $displayName = trim((string)($_POST['display_name'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        if (!preg_match('/^[a-z0-9._-]{3,40}$/', $username)) {
            flash('Admin username must be 3-40 characters using letters, numbers, dot, dash, or underscore only.', 'error');
            redirect('index.php?page=admins');
        }
        if (strlen($password) < 8) {
            flash('Admin password must be at least 8 characters.', 'error');
            redirect('index.php?page=admins');
        }
        $duplicate = $pdo->prepare('SELECT COUNT(*) FROM admin_users WHERE LOWER(username)=LOWER(?)');
        $duplicate->execute([$username]);
        if ((int)$duplicate->fetchColumn() > 0) {
            flash('That admin username already exists.', 'error');
            redirect('index.php?page=admins');
        }
        $stmt = $pdo->prepare('INSERT INTO admin_users (username,display_name,password_hash,is_active,created_at,updated_at) VALUES (?,?,?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)');
        $stmt->execute([$username, $displayName, password_hash($password, PASSWORD_DEFAULT), $isActive]);
        flash('Admin account created.');
        redirect('index.php?page=admins');
    }

    if ($action === 'update_admin_user') {
        $adminId = filter_input(INPUT_POST, 'admin_id', FILTER_VALIDATE_INT) ?: 0;
        $username = cleanAdminUsername((string)($_POST['username'] ?? ''));
        $displayName = trim((string)($_POST['display_name'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        $returnUrl = 'index.php?page=admins&edit=' . $adminId;
        $stmt = $pdo->prepare('SELECT * FROM admin_users WHERE id=?');
        $stmt->execute([$adminId]);
        $admin = $stmt->fetch();
        if (!$admin) {
            flash('Admin account not found.', 'error');
            redirect('index.php?page=admins');
        }
        if (!preg_match('/^[a-z0-9._-]{3,40}$/', $username)) {
            flash('Admin username must be 3-40 characters using letters, numbers, dot, dash, or underscore only.', 'error');
            redirect($returnUrl);
        }
        if ($password !== '' && strlen($password) < 8) {
            flash('New password must be at least 8 characters.', 'error');
            redirect($returnUrl);
        }
        if ($adminId === $currentAdminId && $isActive !== 1) {
            flash('You cannot deactivate the admin account you are currently using.', 'error');
            redirect($returnUrl);
        }
        $activeAdminCount = (int)$pdo->query('SELECT COUNT(*) FROM admin_users WHERE is_active=1')->fetchColumn();
        if ((int)$admin['is_active'] === 1 && $isActive !== 1 && $activeAdminCount <= 1) {
            flash('Keep at least one active admin account.', 'error');
            redirect($returnUrl);
        }
        $duplicate = $pdo->prepare('SELECT COUNT(*) FROM admin_users WHERE LOWER(username)=LOWER(?) AND id<>?');
        $duplicate->execute([$username, $adminId]);
        if ((int)$duplicate->fetchColumn() > 0) {
            flash('That admin username already exists.', 'error');
            redirect($returnUrl);
        }
        if ($password !== '') {
            $update = $pdo->prepare('UPDATE admin_users SET username=?,display_name=?,password_hash=?,is_active=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
            $update->execute([$username, $displayName, password_hash($password, PASSWORD_DEFAULT), $isActive, $adminId]);
        } else {
            $update = $pdo->prepare('UPDATE admin_users SET username=?,display_name=?,is_active=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
            $update->execute([$username, $displayName, $isActive, $adminId]);
        }
        if ($adminId === $currentAdminId) {
            $_SESSION['admin_username'] = $username;
            $_SESSION['admin_name'] = $displayName ?: $username;
        }
        flash('Admin account updated.');
        redirect($returnUrl);
    }

    if ($action === 'delete_admin_user') {
        $adminId = filter_input(INPUT_POST, 'admin_id', FILTER_VALIDATE_INT) ?: 0;
        $stmt = $pdo->prepare('SELECT * FROM admin_users WHERE id=?');
        $stmt->execute([$adminId]);
        $admin = $stmt->fetch();
        if (!$admin) {
            flash('Admin account not found.', 'error');
            redirect('index.php?page=admins');
        }
        if ($adminId === $currentAdminId) {
            flash('You cannot delete the admin account you are currently using.', 'error');
            redirect('index.php?page=admins');
        }
        $activeAdminCount = (int)$pdo->query('SELECT COUNT(*) FROM admin_users WHERE is_active=1')->fetchColumn();
        if ((int)$admin['is_active'] === 1 && $activeAdminCount <= 1) {
            flash('Keep at least one active admin account.', 'error');
            redirect('index.php?page=admins');
        }
        $delete = $pdo->prepare('DELETE FROM admin_users WHERE id=?');
        $delete->execute([$adminId]);
        flash('Admin account deleted.');
        redirect('index.php?page=admins');
    }

    if ($action === 'save_allocation_plan') {
        $package=trim((string)($_POST['package']??''));
        $targetYear=filter_input(INPUT_POST,'target_year',FILTER_VALIDATE_INT)?:0;
        $batchSize=max(1,min(500,filter_input(INPUT_POST,'batch_size',FILTER_VALIDATE_INT)?:1));
        $batchName=trim((string)($_POST['batch_name']??''));
        $notes=trim((string)($_POST['notes']??''));
        $filters=[
            'package'=>$package,'target_year'=>$targetYear,'q'=>trim((string)($_POST['q']??'')),
            'area'=>trim((string)($_POST['area']??'')),'district'=>trim((string)($_POST['district']??'')),
            'level'=>trim((string)($_POST['level']??'')),'offering'=>trim((string)($_POST['offering']??'')),
        ];
        $returnUrl='index.php?'.http_build_query(array_merge(['page'=>'allocation-planner','batch_size'=>$batchSize],$filters));
        $selectedIds=array_values(array_unique(array_filter(array_map('intval',(array)($_POST['school_ids']??[])),static fn(int $id):bool=>$id>0)));
        if($package===''||$targetYear<2015||$targetYear>(int)date('Y')+5||!$selectedIds){
            flash('Select a valid package, target year, and at least one school.','error');redirect($returnUrl);
        }
        if(count($selectedIds)>$batchSize){
            flash('The selected schools exceed the batch size. Increase the batch size or remove some selections.','error');redirect($returnUrl);
        }
        $candidateRows=allocationCandidateRows($pdo,$filters,true);
        $selectedLookup=array_fill_keys($selectedIds,true);
        $chosen=array_values(array_filter($candidateRows,static fn(array $row):bool=>isset($selectedLookup[(int)$row['school_db_id']])));
        if(count($chosen)!==count($selectedIds)){
            flash('One or more selected schools are no longer eligible or are already included in another non-cancelled plan. Please review the refreshed ranking.','error');redirect($returnUrl);
        }
        if($batchName===''){$batchName=$package.' '.$targetYear.' Allocation';}
        $pdo->beginTransaction();
        try{
            $planStmt=$pdo->prepare('INSERT INTO allocation_plans (batch_name,package_type,target_year,batch_size,status,filters_json,notes,created_by) VALUES (?,?,?,?,"Draft",?,?,?)');
            $planStmt->execute([$batchName,$package,$targetYear,$batchSize,json_encode($filters,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$notes,(string)($_SESSION['admin_username']??'admin')]);
            $planId=(int)$pdo->lastInsertId();
            $itemStmt=$pdo->prepare('INSERT INTO allocation_plan_schools (plan_id,school_id,recommendation_rank,priority_score,rationale) VALUES (?,?,?,?,?)');
            foreach($chosen as $school){$itemStmt->execute([$planId,$school['school_db_id'],$school['recommendation_rank'],$school['priority_score'],$school['rationale']]);}
            $pdo->commit();flash('Allocation plan saved with '.count($chosen).' selected school'.(count($chosen)===1?'':'s').'.');
        }catch(Throwable $error){
            if($pdo->inTransaction()){$pdo->rollBack();}
            flash('The allocation plan could not be saved: '.$error->getMessage(),'error');redirect($returnUrl);
        }
        redirect('index.php?page=allocation-planner&plan_id='.$planId);
    }

    if ($action === 'update_allocation_plan_status') {
        $planId=filter_input(INPUT_POST,'plan_id',FILTER_VALIDATE_INT);
        $planStatus=trim((string)($_POST['plan_status']??''));
        if(!$planId||!in_array($planStatus,['Draft','Approved','Completed','Cancelled'],true)){
            flash('Invalid allocation plan status.','error');redirect('index.php?page=allocation-planner');
        }
        $stmt=$pdo->prepare('UPDATE allocation_plans SET status=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');$stmt->execute([$planStatus,$planId]);
        flash('Allocation plan status updated to '.$planStatus.'.');redirect('index.php?page=allocation-planner&plan_id='.$planId);
    }

    if ($action === 'save_receipt') {
        $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT) ?: null;
        $schoolId = filter_input(INPUT_POST, 'school_id', FILTER_VALIDATE_INT);
        $returnUrl = requestReturnUrl($schoolId ? 'index.php?page=school-profile&id=' . (int)$schoolId . '&section=packages' : 'index.php?page=ledger');
        $receiptFormUrl = withReturnUrl('index.php?page=receipt-form' . ($id ? '&id=' . $id : ($schoolId ? '&school_id=' . (int)$schoolId : '')), $returnUrl);
        $year = filter_input(INPUT_POST, 'program_year', FILTER_VALIDATE_INT);
        $quantity = filter_input(INPUT_POST, 'quantity', FILTER_VALIDATE_INT);
        $dateReceived = trim((string) ($_POST['date_received'] ?? ''));
        $packageType = trim((string) ($_POST['package_type'] ?? ''));
        $status = trim((string) ($_POST['status'] ?? 'Received'));
        $functionalityStatus = trim((string) ($_POST['functionality_status'] ?? 'Not Yet Inspected'));
        $allowedFunctionalityStatuses = ['Functional','Partially Functional','For Repair','Unserviceable','For Replacement','Not Yet Inspected'];
        if (!in_array($functionalityStatus, $allowedFunctionalityStatuses, true)) { $functionalityStatus = 'Not Yet Inspected'; }

        if (!$schoolId || !$year || $year < 2015 || $year > ((int) date('Y') + 1) || !$quantity || !$dateReceived || !$packageType) {
            flash('Please complete all required fields with valid values.', 'error');
            redirect($receiptFormUrl);
        }

        $duplicateStmt = $pdo->prepare(
            'SELECT id FROM receipts
             WHERE school_id=? AND program_year=? AND LOWER(TRIM(package_type))=LOWER(TRIM(?))
               AND (? IS NULL OR id<>?) LIMIT 1'
        );
        $duplicateStmt->execute([$schoolId, $year, $packageType, $id, $id]);
        if ($duplicateStmt->fetchColumn() !== false) {
            flash('This school already has the same package recorded for the selected year.', 'error');
            redirect($receiptFormUrl);
        }

        $params = [
            ':school_id' => $schoolId,
            ':program_year' => $year,
            ':date_received' => $dateReceived,
            ':package_type' => $packageType,
            ':quantity' => $quantity,
            ':batch_no' => trim((string) ($_POST['batch_no'] ?? '')),
            ':delivery_reference' => trim((string) ($_POST['delivery_reference'] ?? '')),
            ':funding_source' => trim((string) ($_POST['funding_source'] ?? '')),
            ':status' => $status,
            ':functionality_status' => $functionalityStatus,
            ':remarks' => trim((string) ($_POST['remarks'] ?? '')),
        ];

        if ($id) {
            $params[':id'] = $id;
            $stmt = $pdo->prepare(
                'UPDATE receipts SET school_id=:school_id, program_year=:program_year, date_received=:date_received,
                 package_type=:package_type, quantity=:quantity, batch_no=:batch_no,
                 delivery_reference=:delivery_reference, funding_source=:funding_source, status=:status, functionality_status=:functionality_status,
                 remarks=:remarks, updated_at=CURRENT_TIMESTAMP WHERE id=:id'
            );
            $stmt->execute($params);
            $receiptId = $id;
            $message = 'DCP receipt record updated.';
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO receipts (school_id, program_year, date_received, package_type, quantity, batch_no,
                 delivery_reference, funding_source, status, functionality_status, remarks)
                 VALUES (:school_id, :program_year, :date_received, :package_type, :quantity, :batch_no,
                 :delivery_reference, :funding_source, :status, :functionality_status, :remarks)'
            );
            $stmt->execute($params);
            $receiptId = (int)$pdo->lastInsertId();
            $message = 'DCP receipt recorded successfully.';
        }
        $documentErrors = saveReceiptDocuments($pdo, $receiptId, $_FILES['documents'] ?? []);
        if ($documentErrors) { $message .= ' Document issue: ' . $documentErrors[0] . '.'; }
        flash($message, $documentErrors ? 'error' : 'success');
        redirect($returnUrl);
    }

    if ($action === 'merge_legacy_package_receipt') {
        $sourceId = filter_input(INPUT_POST, 'source_receipt_id', FILTER_VALIDATE_INT) ?: 0;
        $targetId = filter_input(INPUT_POST, 'target_receipt_id', FILTER_VALIDATE_INT) ?: 0;
        $returnSchoolId = filter_input(INPUT_POST, 'school_id', FILTER_VALIDATE_INT) ?: 0;
        try {
            $merged = mergeLegacyDcpEquipmentReceipt($pdo, $sourceId, $targetId);
            $returnSchoolId = $merged['school_id'];
            flash('Legacy DCP Equipment Package merged into ' . $merged['package_type'] . ' for ' . $merged['program_year'] . '.');
        } catch (Throwable $error) {
            flash('Package records could not be merged: ' . $error->getMessage(), 'error');
        }
        redirect('index.php?page=school-profile&id=' . $returnSchoolId . '&section=packages');
    }

    if ($action === 'delete_receipt') {
        $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
        $returnUrl = requestReturnUrl('index.php?page=ledger');
        if ($id) {
            $documentStmt = $pdo->prepare('SELECT stored_name FROM receipt_documents WHERE receipt_id=?');
            $documentStmt->execute([$id]);
            $storedDocuments = $documentStmt->fetchAll(PDO::FETCH_COLUMN);
            $stmt = $pdo->prepare('DELETE FROM receipts WHERE id = ?');
            $stmt->execute([$id]);
            foreach ($storedDocuments as $storedName) {
                $path = __DIR__ . '/data/uploads/' . basename((string)$storedName);
                if (is_file($path)) { unlink($path); }
            }
            flash('Receipt record deleted.');
        }
        redirect($returnUrl);
    }

    if ($action === 'delete_document') {
        $documentId = filter_input(INPUT_POST, 'document_id', FILTER_VALIDATE_INT);
        $receiptId = filter_input(INPUT_POST, 'receipt_id', FILTER_VALIDATE_INT);
        $returnUrl = requestReturnUrl('index.php?page=receipt-form' . ($receiptId ? '&id=' . $receiptId : ''));
        if ($documentId) {
            $stmt = $pdo->prepare('SELECT stored_name FROM receipt_documents WHERE id=?');
            $stmt->execute([$documentId]);
            $storedName = $stmt->fetchColumn();
            if ($storedName !== false) {
                $pdo->prepare('DELETE FROM receipt_documents WHERE id=?')->execute([$documentId]);
                $path = __DIR__ . '/data/uploads/' . basename((string)$storedName);
                if (is_file($path)) { unlink($path); }
                flash('Document removed.');
            }
        }
        redirect(withReturnUrl('index.php?page=receipt-form' . ($receiptId ? '&id=' . $receiptId : ''), $returnUrl));
    }

    if ($action === 'save_asset') {
        $assetId = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT) ?: null;
        $receiptId = filter_input(INPUT_POST, 'receipt_id', FILTER_VALIDATE_INT);
        $returnUrl = requestReturnUrl('index.php?page=ledger');
        $assetFormUrl = withReturnUrl('index.php?page=asset-form' . ($assetId ? '&id='.$assetId : '&receipt_id='.(int)$receiptId), $returnUrl);
        $itemType = trim((string)($_POST['item_type'] ?? ''));
        if (!$receiptId || $itemType === '') {
            flash('Receipt and item type are required.', 'error');
            redirect($assetFormUrl);
        }
        $receiptStmt = $pdo->prepare('SELECT r.school_id,r.program_year,s.school_id school_code FROM receipts r JOIN schools s ON s.id=r.school_id WHERE r.id=?');
        $receiptStmt->execute([$receiptId]);
        $receiptInfo = $receiptStmt->fetch();
        if (!$receiptInfo) {
            flash('The selected package receipt was not found.', 'error');
            redirect($returnUrl);
        }
        $schoolId = (int)$receiptInfo['school_id'];
        $returnUrl = requestReturnUrl('index.php?page=school-profile&id='.(int)$schoolId.'&section=assets');
        $assetFormUrl = withReturnUrl('index.php?page=asset-form' . ($assetId ? '&id='.$assetId : '&receipt_id='.$receiptId), $returnUrl);
        $propertyNo = trim((string)($_POST['property_no'] ?? ''));
        if (!$assetId && $propertyNo === '') { $propertyNo=nextAssetPropertyNumber($pdo,$schoolId,(string)$receiptInfo['school_code'],(int)$receiptInfo['program_year']); }
        $serialNo = trim((string)($_POST['serial_no'] ?? ''));
        // Serial numbers are unique across all schools (trimmed, case-insensitive).
        $serialOwner = dcpFindAssetBySerial($pdo, $serialNo, $assetId);
        if ($serialOwner) {
            if (!$assetId) {
                flash('Serial '.$serialNo.' already belongs to asset #'.(int)$serialOwner['id'].' ('.$serialOwner['school_code'].' · '.$serialOwner['school_name'].'). The existing record was opened instead of creating a duplicate.', 'error');
                redirect(withReturnUrl('index.php?page=asset-form&id='.(int)$serialOwner['id'], $returnUrl));
            }
            flash('Another asset (#'.(int)$serialOwner['id'].', '.$serialOwner['school_code'].') already uses serial '.$serialNo.'.', 'error');
            redirect($assetFormUrl);
        }
        $duplicateStmt = $pdo->prepare(
            'SELECT id FROM receipt_assets WHERE school_id=? AND ?<>"" AND property_no=? AND (? IS NULL OR id<>?) LIMIT 1'
        );
        $duplicateStmt->execute([(int)$schoolId,$propertyNo,$propertyNo,$assetId,$assetId]);
        if ($duplicateStmt->fetchColumn() !== false) {
            flash('An asset with the same property number already exists for this school.', 'error');
            redirect($assetFormUrl);
        }
        $values = [
            ':receipt_id'=>$receiptId, ':school_id'=>(int)$schoolId, ':property_no'=>$propertyNo, ':serial_no'=>$serialNo,
            ':item_type'=>$itemType, ':brand'=>trim((string)($_POST['brand']??'')), ':model'=>trim((string)($_POST['model']??'')),
            ':specifications'=>trim((string)($_POST['specifications']??'')), ':acquisition_cost'=>($_POST['acquisition_cost']??'')!==''?(float)$_POST['acquisition_cost']:null,
            ':received_date'=>trim((string)($_POST['received_date']??'')), ':warranty_end'=>trim((string)($_POST['warranty_end']??'')),
            ':current_location'=>trim((string)($_POST['current_location']??'')), ':accountable_officer'=>trim((string)($_POST['accountable_officer']??'')),
            ':end_user'=>trim((string)($_POST['end_user']??'')), ':supplier'=>trim((string)($_POST['supplier']??'')),
            ':condition_status'=>trim((string)($_POST['condition_status']??'Not Yet Inspected')),
            ':disposition_status'=>trim((string)($_POST['disposition_status']??'')), ':remarks'=>trim((string)($_POST['remarks']??'')),
        ];
        if ($assetId) {
            $values[':id']=$assetId;
            $stmt=$pdo->prepare('UPDATE receipt_assets SET receipt_id=:receipt_id,school_id=:school_id,property_no=:property_no,serial_no=:serial_no,item_type=:item_type,brand=:brand,model=:model,specifications=:specifications,acquisition_cost=:acquisition_cost,received_date=:received_date,warranty_end=:warranty_end,current_location=:current_location,accountable_officer=:accountable_officer,end_user=:end_user,supplier=:supplier,condition_status=:condition_status,disposition_status=:disposition_status,remarks=:remarks,updated_at=CURRENT_TIMESTAMP WHERE id=:id');
            $stmt->execute($values);
            flash('Asset record updated.');
        } else {
            $stmt=$pdo->prepare('INSERT INTO receipt_assets (receipt_id,school_id,property_no,serial_no,item_type,brand,model,specifications,acquisition_cost,received_date,warranty_end,current_location,accountable_officer,end_user,supplier,condition_status,disposition_status,remarks) VALUES (:receipt_id,:school_id,:property_no,:serial_no,:item_type,:brand,:model,:specifications,:acquisition_cost,:received_date,:warranty_end,:current_location,:accountable_officer,:end_user,:supplier,:condition_status,:disposition_status,:remarks)');
            $stmt->execute($values);
            $newAssetId = (int)$pdo->lastInsertId();
            flash('Asset added to the package inventory.');
            redirect('index.php?page=school-profile&id='.(int)$schoolId.'&section=assets&highlight_asset='.$newAssetId.'#asset-row-'.$newAssetId);
        }
        redirect($returnUrl);
    }

    if ($action === 'save_scanned_assets') {
        $receiptId = filter_input(INPUT_POST, 'receipt_id', FILTER_VALIDATE_INT);
        $returnUrl = requestReturnUrl('index.php?page=ledger');
        $bulkScanUrl = withReturnUrl('index.php?page=asset-form&receipt_id='.(int)$receiptId.'&mode=bulk', $returnUrl);
        $itemType = trim((string)($_POST['item_type'] ?? ''));
        $rawSerials = preg_split('/[\r\n,;]+/', (string)($_POST['serial_numbers'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $serials = [];
        foreach ($rawSerials as $rawSerial) {
            $serial = trim($rawSerial);
            if ($serial !== '') { $serials[strtolower($serial)] = $serial; }
        }
        if (!$receiptId || $itemType === '' || !$serials) {
            flash('Select a package, enter the shared item type, and scan at least one serial number.', 'error');
            redirect($bulkScanUrl);
        }
        $receiptStmt = $pdo->prepare('SELECT r.school_id,r.program_year,s.school_id school_code FROM receipts r JOIN schools s ON s.id=r.school_id WHERE r.id=?');
        $receiptStmt->execute([$receiptId]);
        $receiptInfo = $receiptStmt->fetch();
        if (!$receiptInfo) {
            flash('The selected package receipt was not found.', 'error');
            redirect($returnUrl);
        }
        $schoolId = (int)$receiptInfo['school_id'];
        $returnUrl = requestReturnUrl('index.php?page=school-profile&id='.(int)$schoolId.'&section=assets');
        $bulkScanUrl = withReturnUrl('index.php?page=asset-form&receipt_id='.$receiptId.'&mode=bulk', $returnUrl);
        $duplicates = [];
        foreach ($serials as $serial) {
            $owner = dcpFindAssetBySerial($pdo, $serial);
            if ($owner) { $duplicates[] = $serial.((int)$owner['school_id'] !== $schoolId ? ' ('.$owner['school_code'].')' : ''); }
        }
        if ($duplicates) {
            flash('Nothing was added. These serial numbers already exist: '.implode(', ',array_slice($duplicates,0,12)).(count($duplicates)>12?' and more':''), 'error');
            redirect($bulkScanUrl);
        }
        $insert = $pdo->prepare('INSERT INTO receipt_assets (receipt_id,school_id,property_no,serial_no,item_type,brand,model,specifications,acquisition_cost,received_date,warranty_end,current_location,accountable_officer,end_user,supplier,condition_status,disposition_status,remarks) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $shared = [
            trim((string)($_POST['brand']??'')),trim((string)($_POST['model']??'')),trim((string)($_POST['specifications']??'')),
            ($_POST['acquisition_cost']??'')!==''?(float)$_POST['acquisition_cost']:null,trim((string)($_POST['received_date']??'')),
            trim((string)($_POST['warranty_end']??'')),trim((string)($_POST['current_location']??'')),
            trim((string)($_POST['accountable_officer']??'')),trim((string)($_POST['end_user']??'')),trim((string)($_POST['supplier']??'')),
            trim((string)($_POST['condition_status']??'Not Yet Inspected')),trim((string)($_POST['disposition_status']??'')),trim((string)($_POST['remarks']??''))
        ];
        try {
            $pdo->beginTransaction();
            $newAssetIds = [];
            foreach ($serials as $serial) {
                $propertyNo=nextAssetPropertyNumber($pdo,$schoolId,(string)$receiptInfo['school_code'],(int)$receiptInfo['program_year']);
                $insert->execute(array_merge([$receiptId,$schoolId,$propertyNo,$serial,$itemType],$shared));
                $newAssetIds[] = (int)$pdo->lastInsertId();
            }
            $pdo->commit();
            flash(number_format(count($serials)).' scanned assets added with the same item details and model.');
            $lastAssetId = (int)max($newAssetIds);
            redirect('index.php?page=school-profile&id='.(int)$schoolId.'&section=assets&highlight_asset='.implode(',',$newAssetIds).'#asset-row-'.$lastAssetId);
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            flash('The scanned assets could not be saved: '.$error->getMessage(), 'error');
            redirect($bulkScanUrl);
        }
        redirect($returnUrl);
    }

    if ($action === 'delete_connection') {
        $schoolId=filter_input(INPUT_POST,'school_id',FILTER_VALIDATE_INT)?:0;
        $deleted=deleteSchoolInternetConnection($pdo,$schoolId,filter_input(INPUT_POST,'connection_id',FILTER_VALIDATE_INT)?:0);
        flash($deleted?$deleted['provider_name'].' was deleted from this school.':'Internet provider record was not found.',$deleted?'success':'error');
        redirect('index.php?page=school-profile&id='.$schoolId.'&section=internet');
    }

    if ($action === 'delete_asset') {
        $assetId = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
        $schoolId = filter_input(INPUT_POST, 'school_id', FILTER_VALIDATE_INT);
        $returnUrl = requestReturnUrl('index.php?page=school-profile&id='.(int)$schoolId.'&section=assets');
        if ($assetId) { $pdo->prepare('DELETE FROM receipt_assets WHERE id=?')->execute([$assetId]); flash('Asset record removed.'); }
        redirect($returnUrl);
    }

    if ($action === 'bulk_update_assets') {
        $schoolId=filter_input(INPUT_POST,'school_id',FILTER_VALIDATE_INT);
        $assetIds=array_values(array_unique(array_filter(array_map('intval',(array)($_POST['asset_ids']??[])))));
        $allowed=['receipt_id','item_type','brand','model','specifications','acquisition_cost','warranty_end','current_location','accountable_officer','end_user','supplier','condition_status','disposition_status','remarks'];
        $fields=array_values(array_intersect($allowed,(array)($_POST['apply_fields']??[])));
        if(!$schoolId||!$assetIds||!$fields){flash('Select assets and at least one field to update.','error');redirect('index.php?page=school-profile&id='.(int)$schoolId.'&section=assets#asset-inventory');}
        $marks=implode(',',array_fill(0,count($assetIds),'?'));
        $owned=$pdo->prepare("SELECT id FROM receipt_assets WHERE school_id=? AND id IN ($marks)");$owned->execute(array_merge([$schoolId],$assetIds));
        $ids=array_map('intval',$owned->fetchAll(PDO::FETCH_COLUMN));
        if(!$ids){flash('No selected assets belong to this school.','error');redirect('index.php?page=school-profile&id='.$schoolId.'&section=assets#asset-inventory');}
        if(in_array('receipt_id',$fields,true)){$targetReceipt=filter_input(INPUT_POST,'receipt_id',FILTER_VALIDATE_INT);$receiptCheck=$pdo->prepare('SELECT 1 FROM receipts WHERE id=? AND school_id=?');$receiptCheck->execute([$targetReceipt,$schoolId]);if(!$targetReceipt||!$receiptCheck->fetchColumn()){flash('The selected package does not belong to this school.','error');redirect('index.php?page=school-profile&id='.$schoolId.'&section=assets#asset-inventory');}}
        if(in_array('item_type',$fields,true)&&trim((string)($_POST['item_type']??''))===''){flash('Asset type cannot be blank when it is selected for bulk editing.','error');redirect('index.php?page=school-profile&id='.$schoolId.'&section=assets#asset-inventory');}
        $sets=[];$values=[];
        foreach($fields as $field){$sets[]="$field=?";$raw=trim((string)($_POST[$field]??''));$values[]=$field==='acquisition_cost'?($raw===''?null:(float)$raw):($field==='receipt_id'?(int)$raw:$raw);}
        $idMarks=implode(',',array_fill(0,count($ids),'?'));
        $pdo->prepare('UPDATE receipt_assets SET '.implode(',',$sets).",updated_at=CURRENT_TIMESTAMP WHERE school_id=? AND id IN ($idMarks)")->execute(array_merge($values,[$schoolId],$ids));
        flash(number_format(count($ids)).' selected assets updated.');redirect('index.php?page=school-profile&id='.$schoolId.'&section=assets#asset-inventory');
    }

    if ($action === 'save_device_audit') {
        $assetId=filter_input(INPUT_POST,'asset_id',FILTER_VALIDATE_INT);
        $schoolId=filter_input(INPUT_POST,'school_id',FILTER_VALIDATE_INT);
        $condition=trim((string)($_POST['condition_status']??''));
        $allowedConditions=['Serviceable','Functional','Partially Functional','For Repair','Unserviceable','For Replacement','Not Yet Inspected'];
        $assetStmt=$pdo->prepare('SELECT id FROM receipt_assets WHERE id=? AND school_id=?');
        $assetStmt->execute([$assetId,$schoolId]);
        if(!$assetId||!$schoolId||!$assetStmt->fetchColumn()||!in_array($condition,$allowedConditions,true)){
            flash('The device audit could not be saved. Check the device and condition.','error');
            redirect('index.php?page=device-audit&school_id='.(int)$schoolId);
        }
        $location=trim((string)($_POST['current_location']??''));
        $officer=trim((string)($_POST['accountable_officer']??''));
        $endUser=trim((string)($_POST['end_user']??''));
        $disposition=trim((string)($_POST['disposition_status']??''));
        $remarks=trim((string)($_POST['remarks']??''));
        $scannedCode=trim((string)($_POST['scanned_code']??''));
        $auditedBy=trim((string)($_SESSION['username']??'Administrator'));
        $pdo->beginTransaction();
        try{
            $pdo->prepare('UPDATE receipt_assets SET condition_status=?,current_location=?,accountable_officer=?,end_user=?,disposition_status=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')
                ->execute([$condition,$location,$officer,$endUser,$disposition,$assetId]);
            $pdo->prepare('INSERT INTO asset_audits (asset_id,school_id,scanned_code,condition_status,current_location,accountable_officer,end_user,disposition_status,remarks,audited_by) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$assetId,$schoolId,$scannedCode,$condition,$location,$officer,$endUser,$disposition,$remarks,$auditedBy]);
            $pdo->commit();
            flash('Device audited and its current details were updated.');
        }catch(Throwable $error){
            if($pdo->inTransaction()){$pdo->rollBack();}
            flash('Device audit failed: '.$error->getMessage(),'error');
        }
        redirect('index.php?page=device-audit&school_id='.$schoolId);
    }

    if ($action === 'bulk_update_personnel') {
        $schoolId = filter_input(INPUT_POST, 'school_id', FILTER_VALIDATE_INT) ?: 0;
        $personnelIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['personnel_ids'] ?? [])))));
        $allowedFields = ['position','fund_source','date_hired','is_oic','oic_office','inactive'];
        $fields = array_values(array_intersect($allowedFields, (array)($_POST['apply_fields'] ?? [])));
        $returnUrl = 'index.php?page=school-profile&id='.$schoolId.'&section=personnel#school-personnel';
        if (!$schoolId || count($personnelIds) < 2 || !$fields) {
            flash('Select at least two personnel records and one field to update.', 'error');
            redirect($returnUrl);
        }
        $marks = implode(',', array_fill(0, count($personnelIds), '?'));
        $owned = $pdo->prepare("SELECT id FROM school_personnel WHERE school_id=? AND id IN ($marks)");
        $owned->execute(array_merge([$schoolId], $personnelIds));
        $ids = array_map('intval', $owned->fetchAll(PDO::FETCH_COLUMN));
        if (count($ids) < 2) { flash('The selected personnel records were not found in this school.', 'error'); redirect($returnUrl); }
        $set = []; $values = [];
        foreach ($fields as $field) {
            $set[] = $field.'=?';
            $values[] = in_array($field, ['is_oic','inactive'], true) ? (isset($_POST[$field]) ? 1 : 0) : (string)properPersonnel([$field => trim((string)($_POST[$field] ?? ''))])[$field];
        }
        $set[] = 'updated_at=CURRENT_TIMESTAMP';
        $idMarks = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare('UPDATE school_personnel SET '.implode(',',$set)." WHERE school_id=? AND id IN ($idMarks)")
            ->execute(array_merge($values, [$schoolId], $ids));
        flash(number_format(count($ids)).' personnel records updated.');
        redirect($returnUrl);
    }

    if ($action === 'save_personnel') {
        $personnelId=filter_input(INPUT_POST,'id',FILTER_VALIDATE_INT)?:null;
        $schoolId=filter_input(INPUT_POST,'school_id',FILTER_VALIDATE_INT);
        $returnTo=(string)($_POST['return_to']??'')==='master'?'master':'school';
        $returnQuery=$returnTo==='master'?'&return=master':'';
        $returnUrl=requestReturnUrl($returnTo==='master'?'index.php?page=personnel-directory&type=all':'index.php?page=school-profile&id='.(int)$schoolId.'&section=personnel');
        $personnelFormUrl=withReturnUrl('index.php?page=personnel-form'.($personnelId?'&id='.$personnelId:'&school_id='.(int)$schoolId).$returnQuery,$returnUrl);
        $lastName=trim((string)($_POST['last_name']??''));
        $firstName=trim((string)($_POST['first_name']??''));
        $middleName=trim((string)($_POST['middle_name']??''));
        $suffix=trim((string)($_POST['suffix']??''));
        $fullName=trim(implode(' ',array_filter([$firstName,$middleName,$lastName,$suffix],static fn($v)=>$v!=='')));
        if(!$schoolId||$firstName===''||$lastName===''){
            flash('School, first name, and last name are required.','error');
            redirect($personnelFormUrl);
        }
        $employeeId=trim((string)($_POST['employee_id']??''));
        try { [$destinationId,$transferTarget]=personnelTransferDestination($pdo,(int)$personnelId,(int)$schoolId,$employeeId); }
        catch(Throwable $error){flash($error->getMessage(),'error');redirect($personnelFormUrl);}
        if($employeeId!==''){
            $duplicate=$pdo->prepare('SELECT id FROM school_personnel WHERE school_id=? AND LOWER(TRIM(employee_id))=LOWER(TRIM(?)) AND (? IS NULL OR id<>?) LIMIT 1');
            $duplicate->execute([$destinationId,$employeeId,$personnelId,$personnelId]);
            if($duplicate->fetchColumn()!==false){
                flash('This employee ID is already assigned to another personnel record in the school.','error');
                redirect($personnelFormUrl);
            }
        }
        $position=trim((string)($_POST['position']??''));
        $isOic=(personnelPositionRequiresOic($position)||isset($_POST['is_oic']))?1:0;
        $values=[
            $employeeId,$lastName,$firstName,$middleName,$suffix,$fullName,$position,
            $isOic,trim((string)($_POST['oic_office']??'')),trim((string)($_POST['mobile_1']??'')),
            trim((string)($_POST['mobile_2']??'')),trim((string)($_POST['deped_email']??'')),trim((string)($_POST['personal_email']??'')),
            trim((string)($_POST['date_hired']??'')),trim((string)($_POST['fund_source']??'')),isset($_POST['inactive'])?1:0,
            trim((string)($_POST['separation_date']??'')),trim((string)($_POST['separation_cause']??'')),
            trim((string)($_POST['transferred_from']??'')),trim((string)($_POST['transferred_to']??''))
        ];
        // Saved in Proper Case however it was typed. The order matches the columns below.
        foreach([1,2,3,4,5] as $i){$values[$i]=properCaseName($values[$i]);}
        foreach([6,8,14,17,18,19] as $i){$values[$i]=properCase($values[$i]);}
        foreach([11,12] as $i){$values[$i]=mb_strtolower($values[$i],'UTF-8');}
        if($personnelId){
            $owner=$pdo->prepare('SELECT school_id FROM school_personnel WHERE id=?');$owner->execute([$personnelId]);
            if((int)$owner->fetchColumn()!==$schoolId){flash('Personnel record was not found.','error');redirect($returnUrl);}
            if($transferTarget){$sourceCode=$pdo->prepare('SELECT school_id FROM schools WHERE id=?');$sourceCode->execute([$schoolId]);$values[18]=(string)$sourceCode->fetchColumn();$values[19]=(string)$transferTarget['school_id'];}
            $pdo->prepare('UPDATE school_personnel SET school_id=?,employee_id=?,last_name=?,first_name=?,middle_name=?,suffix=?,full_name=?,position=?,is_oic=?,oic_office=?,mobile_1=?,mobile_2=?,deped_email=?,personal_email=?,date_hired=?,fund_source=?,inactive=?,separation_date=?,separation_cause=?,transferred_from=?,transferred_to=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')
                ->execute(array_merge([$destinationId],$values,[$personnelId]));
            flash('Personnel record updated.'.(isPsdsPosition($position)?' PSDS are not shown in school personnel lists.':''));
        }else{
            $pdo->prepare('INSERT INTO school_personnel (school_id,employee_id,last_name,first_name,middle_name,suffix,full_name,position,is_oic,oic_office,mobile_1,mobile_2,deped_email,personal_email,date_hired,fund_source,inactive,separation_date,separation_cause,transferred_from,transferred_to) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute(array_merge([$schoolId],$values));
            flash('Personnel record added.'.(isPsdsPosition($position)?' PSDS are not shown in school personnel lists.':''));
        }
        redirect($returnUrl);
    }

    if ($action === 'save_school') {
        $schoolDbId=filter_input(INPUT_POST,'id',FILTER_VALIDATE_INT);
        $returnUrl=requestReturnUrl('index.php?page=school-profile&id='.(int)$schoolDbId.'&section=profile');
        $schoolFormUrl=withReturnUrl('index.php?page=school-form&id='.(int)$schoolDbId,$returnUrl);
        $schoolName=trim((string)($_POST['school_name']??''));
        $area=trim((string)($_POST['area']??''));
        $district=canonicalDistrictName((string)($_POST['district']??''));
        $schoolLevel=trim((string)($_POST['school_level']??''));
        $offering=trim((string)($_POST['curricular_offering']??''));
        $latitudeInput=trim((string)($_POST['latitude']??''));
        $longitudeInput=trim((string)($_POST['longitude']??''));
        $latitude=$latitudeInput===''?null:(is_numeric($latitudeInput)?(float)$latitudeInput:null);
        $longitude=$longitudeInput===''?null:(is_numeric($longitudeInput)?(float)$longitudeInput:null);
        $province=trim((string)($_POST['province']??''));$municipality=trim((string)($_POST['municipality']??''));$barangay=trim((string)($_POST['barangay']??''));$street=trim((string)($_POST['street']??''));
        $completeAddress=schoolCompleteAddress($street,$barangay,$municipality,$province);$legislativeDistrict=trim((string)($_POST['legislative_district']??''));$psgc=trim((string)($_POST['psgc']??''));
        $schoolHead=trim((string)($_POST['school_head']??''));$inventoryClerk=trim((string)($_POST['inventory_clerk']??''));$networkAdministrator=trim((string)($_POST['network_administrator']??''));
        $allowedOfferings=['JHS with SHS','Purely JHS','Purely SHS','ES and JHS','All Offering'];
        if(!$schoolDbId||$schoolName===''||$district===''||!in_array($schoolLevel,['Elementary','Secondary'],true)){
            flash('School name, district, and school level are required.','error');
            redirect($schoolFormUrl);
        }
        if($schoolLevel==='Elementary'){$offering='Elementary';}
        elseif(!in_array($offering,$allowedOfferings,true)){
            flash('Select a valid secondary curricular offering.','error');
            redirect($schoolFormUrl);
        }
        if(($latitudeInput==='' xor $longitudeInput==='')||($latitudeInput!==''&&$latitude===null)||($longitudeInput!==''&&$longitude===null)){
            flash('Pin a valid location or enter both latitude and longitude.','error');
            redirect($schoolFormUrl);
        }
        $coordinateProblem=schoolCoordinateProblem($latitude,$longitude);
        if($coordinateProblem!==null){flash($coordinateProblem,'error');redirect($schoolFormUrl);}
        $schoolCheck=$pdo->prepare('SELECT id FROM schools WHERE id=?');$schoolCheck->execute([$schoolDbId]);
        if($schoolCheck->fetchColumn()===false){flash('School record was not found.','error');redirect('index.php?page=schools');}
        $pdo->beginTransaction();
        try{
            $pdo->prepare('UPDATE schools SET school_name=?,area=?,district=?,school_level=?,curricular_offering=?,latitude=?,longitude=? WHERE id=?')
                ->execute([$schoolName,$area,$district,$schoolLevel,$offering,$latitude,$longitude,$schoolDbId]);
            $pdo->prepare(dbUpsertSql($pdo,'school_details',
                ['school_id','province','municipality','barangay','street','complete_address','legislative_district','psgc','longitude','latitude','school_head','inventory_clerk','network_administrator'],
                ['school_id'],
                ['province','municipality','barangay','street','complete_address','legislative_district','psgc','longitude','latitude','school_head','inventory_clerk','network_administrator'],
                ['updated_at'=>'CURRENT_TIMESTAMP']
            ))
                ->execute([$schoolDbId,$province,$municipality,$barangay,$street,$completeAddress,$legislativeDistrict,$psgc,$longitude,$latitude,$schoolHead,$inventoryClerk,$networkAdministrator]);
            $pdo->commit();
        }catch(Throwable $error){if($pdo->inTransaction()){$pdo->rollBack();}flash('School profile could not be updated: '.$error->getMessage(),'error');redirect($schoolFormUrl);}
        flash('School details updated successfully. Existing linked records were preserved.');
        redirect($returnUrl);
    }

    if ($action === 'bulk_upload_connectivity') {
        $upload=$_FILES['csv_file']??null;
        if(!$upload||($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file($upload['tmp_name'])){
            flash('Select a valid internet-access CSV file.','error');redirect('index.php?page=connectivity-bulk-upload');
        }
        $handle=fopen($upload['tmp_name'],'rb');$headers=$handle?fgetcsv($handle):false;
        if(!$handle||!$headers){if($handle){fclose($handle);}flash('The CSV file is empty or unreadable.','error');redirect('index.php?page=connectivity-bulk-upload');}
        $normalize=static fn($v)=>strtolower(trim((string)preg_replace('/[^a-zA-Z0-9]+/','_',trim((string)$v)),'_'));
        $headers=array_map($normalize,$headers);$map=array_flip($headers);
        foreach(['school_id','access_status'] as $required){if(!isset($map[$required])){fclose($handle);flash('Missing required CSV column: '.$required.'.','error');redirect('index.php?page=connectivity-bulk-upload');}}
        $cell=static fn(array $row,string $name)=>trim((string)($row[$map[$name]??-1]??''));
        $schoolLookup=$pdo->prepare('SELECT id FROM schools WHERE school_id=?');
        $exists=$pdo->prepare('SELECT 1 FROM school_internet_connections WHERE school_id=? AND LOWER(provider_name)=LOWER(?) AND LOWER(project_name)=LOWER(?)');
        $upsert=$pdo->prepare(dbUpsertSql($pdo,'school_internet_connections',
            ['school_id','access_status','provider_name','project_name','connection_type','subscription_type','monthly_cost','account_number','plan_description','min_speed_mbps','max_speed_mbps','download_speed_mbps','upload_speed_mbps','ping_ms','signal_quality','service_rating','access_points','classrooms_covered','contract_start','contract_end','purpose','funding_source','source_file'],
            ['school_id','provider_name','project_name'],
            ['access_status','connection_type','subscription_type','monthly_cost','account_number','plan_description','min_speed_mbps','max_speed_mbps','download_speed_mbps','upload_speed_mbps','ping_ms','signal_quality','service_rating','access_points','classrooms_covered','contract_start','contract_end','purpose','funding_source','source_file'],
            ['updated_at'=>'CURRENT_TIMESTAMP']
        ));
        $numeric=static function(string $value,bool $integer=false){if($value===''){return 0;}$clean=str_replace([',','₱'],'',$value);return $integer?(int)$clean:(float)$clean;};
        $added=0;$updated=0;$skipped=0;$rowNo=1;$seen=[];$firstError='';$sourceFile=basename((string)$upload['name']);
        $pdo->beginTransaction();
        try{
            while(($row=fgetcsv($handle))!==false){
                $rowNo++;$code=$cell($row,'school_id');$status=ucwords(strtolower($cell($row,'access_status')));
                if($code===''&&count(array_filter($row,static fn($v)=>trim((string)$v)!==''))===0){continue;}
                if(!in_array($status,['Connected','Underserved','Unserved'],true)){if($status===''){$status='Connected';}else{$skipped++;if($firstError===''){$firstError="Row $rowNo has an invalid access_status";}continue;}}
                $schoolLookup->execute([$code]);$schoolDbId=$schoolLookup->fetchColumn();
                if($schoolDbId===false){$skipped++;if($firstError===''){$firstError="Row $rowNo School ID $code is not in the registry";}continue;}
                $isp=$status==='Unserved'?'No Provider':$cell($row,'isp');$project=$cell($row,'project_name');
                if($status!=='Unserved'&&$isp===''){$skipped++;if($firstError===''){$firstError="Row $rowNo requires an ISP for $status status";}continue;}
                $connectionKey=strtolower($code.'|'.$isp.'|'.$project);
                if(isset($seen[$connectionKey])){$skipped++;if($firstError===''){$firstError="Row $rowNo repeats the same school, provider, and project";}continue;}$seen[$connectionKey]=true;
                $exists->execute([$schoolDbId,$isp,$project]);$wasExisting=(bool)$exists->fetchColumn();
                $upsert->execute([(int)$schoolDbId,$status,$isp,$project,$cell($row,'connection_type'),$cell($row,'subscription_type'),$numeric($cell($row,'monthly_cost')),$cell($row,'account_number'),$cell($row,'plan_description'),$numeric($cell($row,'min_speed_mbps')),$numeric($cell($row,'max_speed_mbps')),$numeric($cell($row,'download_speed_mbps')),$numeric($cell($row,'upload_speed_mbps')),$numeric($cell($row,'ping_ms')),$cell($row,'signal_quality'),$cell($row,'service_rating'),$numeric($cell($row,'access_points'),true),$numeric($cell($row,'classrooms_covered'),true),$cell($row,'contract_start'),$cell($row,'contract_end'),$cell($row,'purpose'),$cell($row,'funding_source'),$sourceFile]);
                $wasExisting?$updated++:$added++;
            }
            $pdo->commit();
        }catch(Throwable $error){if($pdo->inTransaction()){$pdo->rollBack();}fclose($handle);flash('Internet-access CSV import failed: '.$error->getMessage(),'error');redirect('index.php?page=connectivity-bulk-upload');}
        fclose($handle);
        flash("Internet-access CSV completed: $added added, $updated updated, $skipped skipped.".($firstError!==''?' '.$firstError.'.':''),$skipped?'error':'success');
        redirect('index.php?page=connectivity-bulk-upload');
    }

    if ($action === 'bulk_upload_assets') {
        $receiptId = filter_input(INPUT_POST, 'receipt_id', FILTER_VALIDATE_INT);
        $returnUrl = requestReturnUrl('index.php?page=asset-bulk-upload'.($receiptId?'&receipt_id='.$receiptId:''));
        $assetBulkUrl = withReturnUrl('index.php?page=asset-bulk-upload'.($receiptId?'&receipt_id='.$receiptId:''), $returnUrl);
        $receiptStmt = $pdo->prepare('SELECT r.school_id,r.program_year,s.school_id school_code FROM receipts r JOIN schools s ON s.id=r.school_id WHERE r.id=?');
        $receiptStmt->execute([$receiptId]);
        $receiptInfo = $receiptStmt->fetch();
        $schoolId = $receiptInfo['school_id'] ?? false;
        $upload = $_FILES['csv_file'] ?? null;
        if (!$receiptId || $schoolId === false || !$upload || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
            flash('Select a package and a valid asset CSV file.', 'error');
            redirect($assetBulkUrl);
        }
        $handle = fopen($upload['tmp_name'], 'rb');
        $headers = $handle ? fgetcsv($handle) : false;
        if (!$handle || !$headers) {
            if ($handle) { fclose($handle); }
            flash('The asset CSV is empty or unreadable.', 'error');
            redirect($assetBulkUrl);
        }
        $normalize = static fn(string $value):string=>strtolower(preg_replace('/[^a-z0-9]+/i','_',trim($value,"\xEF\xBB\xBF \t\n\r\0\x0B")));
        $map=[];foreach($headers as $index=>$header){$map[$normalize((string)$header)]=$index;}
        if(!array_key_exists('item_type',$map)){
            fclose($handle);flash('Missing required CSV column: Item Type.','error');redirect($assetBulkUrl);
        }
        $cell=static fn(array $row,array $map,string $name):string=>array_key_exists($name,$map)?trim((string)($row[$map[$name]]??'')):'';
        $findAsset=$pdo->prepare('SELECT id,property_no FROM receipt_assets WHERE school_id=? AND ((?<>"" AND property_no=?) OR (?<>"" AND serial_no=?)) LIMIT 1');
        $insertAsset=$pdo->prepare('INSERT INTO receipt_assets (receipt_id,school_id,property_no,serial_no,item_type,brand,model,specifications,acquisition_cost,received_date,warranty_end,current_location,accountable_officer,end_user,supplier,condition_status,disposition_status,remarks) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $updateAsset=$pdo->prepare('UPDATE receipt_assets SET receipt_id=?,property_no=?,serial_no=?,item_type=?,brand=?,model=?,specifications=?,acquisition_cost=?,received_date=?,warranty_end=?,current_location=?,accountable_officer=?,end_user=?,supplier=?,condition_status=?,disposition_status=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
        $added=0;$updated=0;$skipped=0;$rowNumber=1;$firstError='';
        $allowedConditions=['Not Yet Inspected','Serviceable','Functional','Partially Functional','For Repair','Unserviceable','For Replacement'];
        $pdo->beginTransaction();
        try{
            while(($row=fgetcsv($handle))!==false){
                $rowNumber++;if(!array_filter($row,static fn($v):bool=>trim((string)$v)!=='')){continue;}
                $itemType=$cell($row,$map,'item_type');$rawProperty=$cell($row,$map,'property_no');$property=inventoryMatchableProperty($rawProperty);$serial=inventoryMatchableSerial($cell($row,$map,'serial_no'));
                if($itemType===''||($property===''&&$serial==='')){$skipped++;if($firstError===''){$firstError="Row $rowNumber needs an item type and a property or serial number";}continue;}
                $condition=$cell($row,$map,'condition_status')?:'Not Yet Inspected';
                if(!in_array($condition,$allowedConditions,true)){$skipped++;if($firstError===''){$firstError="Row $rowNumber has an invalid condition";}continue;}
                $findAsset->execute([(int)$schoolId,$property,$property,$serial,$serial]);$existingAsset=$findAsset->fetch();$existingId=$existingAsset?(int)$existingAsset['id']:false;
                if($serial!==''&&($serialOwner=dcpFindAssetBySerial($pdo,$serial,$existingId===false?null:$existingId))){$skipped++;if($firstError===''){$firstError="Row $rowNumber serial $serial already belongs to asset #".(int)$serialOwner['id'].' ('.$serialOwner['school_code'].')';}continue;}
                if($property===''){
                    $existingProperty=$existingAsset?inventoryMatchableProperty((string)$existingAsset['property_no']):'';
                    $property=$existingProperty!==''?$existingProperty:nextAssetPropertyNumber($pdo,(int)$schoolId,(string)$receiptInfo['school_code'],(int)$receiptInfo['program_year']);
                }
                $costText=$cell($row,$map,'acquisition_cost');$cost=$costText!==''?(float)str_replace(',','',$costText):null;
                $remarks=$cell($row,$map,'remarks');
                if($rawProperty!==''&&inventoryMatchableProperty($rawProperty)===''){$remarks=trim($remarks.' Source property entry: '.$rawProperty.'.');}
                $values=[$receiptId,(int)$schoolId,$property,$serial,$itemType,$cell($row,$map,'brand'),$cell($row,$map,'model'),$cell($row,$map,'specifications'),$cost,$cell($row,$map,'received_date'),$cell($row,$map,'warranty_end'),$cell($row,$map,'current_location'),$cell($row,$map,'accountable_officer'),$cell($row,$map,'end_user'),$cell($row,$map,'supplier'),$condition,$cell($row,$map,'disposition_status'),$remarks];
                if($existingId===false){$insertAsset->execute($values);$added++;}
                else{$updateAsset->execute(array_merge([$receiptId],array_slice($values,2),[(int)$existingId]));$updated++;}
            }
            $pdo->commit();
        }catch(Throwable $error){
            if($pdo->inTransaction()){$pdo->rollBack();}fclose($handle);flash('Asset import failed: '.$error->getMessage(),'error');redirect($assetBulkUrl);
        }
        fclose($handle);
        flash("Asset CSV completed: $added added, $updated updated, $skipped skipped.".($firstError!==''?' '.$firstError.'.':''),$skipped?'error':'success');
        redirect($returnUrl);
    }

    if (in_array($action, ['preview_ict_items', 'confirm_ict_items', 'cancel_ict_items'], true)) {
        $schoolId = (int)(filter_input(INPUT_POST, 'school_id', FILTER_VALIDATE_INT) ?: 0);
        $returnUrl = 'index.php?page=school-profile&id='.$schoolId.'&section=assets';
        $preview = $_SESSION['ict_items_preview'] ?? null;
        if ($action !== 'confirm_ict_items') { unset($_SESSION['ict_items_preview']); }
        try {
            if ($action === 'preview_ict_items') {
                $upload = $_FILES['csv_file'] ?? null;
                if (!$upload || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$upload['tmp_name'])) { throw new RuntimeException('Choose the ICT items report CSV file.'); }
                if ((int)$upload['size'] > 5 * 1024 * 1024) { throw new RuntimeException('The file is larger than 5 MB.'); }
                $_SESSION['ict_items_preview'] = readIctItemsReport((string)$upload['tmp_name']) + ['school_id' => $schoolId, 'file' => basename((string)$upload['name']), 'token' => bin2hex(random_bytes(8))];
                redirect($returnUrl.'#ict-items-import');
            }
            if ($action === 'confirm_ict_items') {
                if (!$preview || (int)$preview['school_id'] !== $schoolId || !hash_equals((string)$preview['token'], (string)($_POST['token'] ?? ''))) { throw new RuntimeException('The preview expired. Upload the file again.'); }
                $result = importIctItems($pdo, $schoolId, $preview['items'], (array)($_POST['packages'] ?? []));
                unset($_SESSION['ict_items_preview']);
                $skippedRows = array_merge($preview['problems'], $result['skipped']);
                flash($result['added'].' items added, '.$result['updated'].' updated, '.count($skippedRows).' skipped.'.($skippedRows ? ' '.implode('. ', array_slice($skippedRows, 0, 5)).'.' : ''), $skippedRows ? 'error' : 'success');
            }
        } catch (Throwable $error) {
            flash('ICT items were not imported: '.$error->getMessage(), 'error');
        }
        redirect($returnUrl.'#asset-inventory');
    }

    if ($action === 'preview_inventory_workbook') {
        $uploadMode=($_POST['upload_mode']??'review')==='fast'?'fast':'review';
        $fastOverwrite=($_POST['fast_overwrite']??'1')==='1';
        $field=$_FILES['inventory_files']??($_FILES['inventory_file']??null);$uploads=[];
        if($field){
            if(is_array($field['name']??null)){foreach($field['name'] as $i=>$name){$uploads[]=['name'=>$name,'type'=>$field['type'][$i]??'','tmp_name'=>$field['tmp_name'][$i]??'','error'=>$field['error'][$i]??UPLOAD_ERR_NO_FILE,'size'=>$field['size'][$i]??0];}}
            else{$uploads[]=$field;}
        }
        if(!$uploads){flash('Select at least one DCP ICT inventory Excel workbook.','error');redirect('index.php?page=inventory-import');}
        try{
            $queuedFiles=[];$uploadErrors=[];
            $queueDirectory=__DIR__.'/data/inventory-upload-queue/'.hash('sha256',session_id());
            if(!is_dir($queueDirectory)&&!mkdir($queueDirectory,0775,true)&&!is_dir($queueDirectory)){throw new RuntimeException('The upload queue directory could not be created.');}
            foreach($uploads as $upload){
                try{
                    if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)$upload['tmp_name'])){throw new RuntimeException('upload did not complete');}
                    $extension=strtolower(pathinfo((string)$upload['name'],PATHINFO_EXTENSION));
                    if($extension!=='xlsx'||(int)$upload['size']>25*1024*1024){throw new RuntimeException('only .xlsx files up to 25 MB are supported');}
                    $queuedPath=$queueDirectory.'/'.bin2hex(random_bytes(12)).'.xlsx';
                    if(!move_uploaded_file((string)$upload['tmp_name'],$queuedPath)){throw new RuntimeException('could not be placed in the processing queue');}
                    $queuedFiles[]=['queued_path'=>$queuedPath,'name'=>basename((string)$upload['name'])];
                }catch(Throwable $fileError){$uploadErrors[]=basename((string)($upload['name']??'Workbook')).': '.$fileError->getMessage();}
            }
            if(!$queuedFiles){throw new RuntimeException(implode(' · ',$uploadErrors));}
            $acceptedCount=count($queuedFiles);$_SESSION['inventory_preview_queue']=$queuedFiles;
            if($uploadMode==='fast'){
                $batchTotals=['completed'=>0,'failed'=>count($uploadErrors),'packages_added'=>0,'packages_updated'=>0,'assets_added'=>0,'assets_updated'=>0,'personnel_added'=>0,'personnel_updated'=>0];$batchFiles=[];
                foreach($uploadErrors as $uploadError){$batchFiles[]=['file'=>'Upload','school'=>'—','status'=>'Skipped','details'=>$uploadError];}
                $_SESSION['inventory_batch_job']=['active'=>true,'created_at'=>date('Y-m-d H:i:s'),'total'=>$acceptedCount+count($uploadErrors),'processed'=>count($uploadErrors),'overwrite'=>$fastOverwrite,'totals'=>$batchTotals,'files'=>$batchFiles];
                $_SESSION['inventory_batch_result']=['created_at'=>date('Y-m-d H:i:s'),'mode'=>$fastOverwrite?'Update matching records':'Add new records only','totals'=>$batchTotals,'files'=>$batchFiles];
                flash('Fast batch queued. Processing will continue automatically on the progress screen.');
                redirect('index.php?page=inventory-import');
            }
            [$activated,$processingErrors]=activateNextAdminInventoryPreview($pdo);$uploadErrors=array_merge($uploadErrors,$processingErrors);
            if(!$activated){throw new RuntimeException(implode(' · ',$uploadErrors));}
            $message=$acceptedCount.' workbook'.($acceptedCount===1?'':'s').' queued. The first preview is ready; remaining workbooks will be processed one at a time.';
            if($uploadErrors){$message.=' '.count($uploadErrors).' file(s) skipped: '.implode(' · ',$uploadErrors);}
            flash($message,$uploadErrors?'error':'success');
        }catch(Throwable $error){
            unset($_SESSION['inventory_preview'],$_SESSION['inventory_preview_file'],$_SESSION['inventory_preview_queue']);
            flash('Workbook could not be extracted: '.$error->getMessage(),'error');
        }
        redirect('index.php?page=inventory-import');
    }

    if ($action === 'confirm_inventory_import') {
        $preview=$_SESSION['inventory_preview']??null;
        if(!$preview){flash('The inventory preview expired. Upload the workbook again.','error');redirect('index.php?page=inventory-import');}
        try{
            $teacherComparison=$preview['teacher_comparison']??inventoryTeacherComparison(
                $preview['personnel']??[],
                $preview['registry_school']['teacher_count']??null,
                (bool)($preview['personnel_sheet_present']??false)
            );
            $overwriteExisting=($_POST['overwrite_existing']??'0')==='1';
            $result=importInventoryWorkbookData($pdo,$preview,$overwriteExisting);
            unset($_SESSION['inventory_preview'],$_SESSION['inventory_preview_file']);
            $mismatchCheck=$pdo->prepare(
                'SELECT COUNT(*) FROM (
                    SELECT r.id,
                     CASE WHEN LOWER(r.package_type) LIKE "%e-learning cart%" OR LOWER(r.package_type)="elc" THEN r.quantity*47
                          WHEN LOWER(r.package_type) LIKE "%laptop for teacher%" OR LOWER(r.package_type) LIKE "%l4t%" THEN r.quantity
                          WHEN LOWER(r.package_type) LIKE "%smart tv%" THEN r.quantity END expected_items,
                     (SELECT COUNT(*) FROM receipt_assets a WHERE a.receipt_id=r.id) uploaded_items
                    FROM receipts r WHERE r.school_id=? AND (
                     LOWER(r.package_type) LIKE "%e-learning cart%" OR LOWER(r.package_type)="elc"
                     OR LOWER(r.package_type) LIKE "%laptop for teacher%" OR LOWER(r.package_type) LIKE "%l4t%"
                     OR LOWER(r.package_type) LIKE "%smart tv%")
                 ) mismatch_rows WHERE expected_items<>uploaded_items'
            );$mismatchCheck->execute([$result['schoolId']]);$schoolMismatches=(int)$mismatchCheck->fetchColumn();
            $assetConflictCount=count($result['assetConflicts']??[]);
            $importMessage="Inventory imported: {$result['packagesAdded']} packages added, {$result['packagesUpdated']} updated, {$result['packagesSkipped']} skipped; {$result['assetsAdded']} equipment items added, {$result['assetsUpdated']} updated, {$result['assetsSkipped']} skipped; {$result['personnelAdded']} personnel added, {$result['personnelUpdated']} updated, {$result['personnelSkipped']} skipped.";
            if($assetConflictCount){$importMessage.=" $assetConflictCount equipment row(s) had conflicting property and serial identifiers and were safely skipped. ".($result['assetConflicts'][0]??'');}
            if($result['coordinateNotice']!==''){$importMessage.=' '.$result['coordinateNotice'];}
            if($schoolMismatches){$importMessage.=" Warning: $schoolMismatches package record(s) do not match the expected serialized-item count.";}
            if($teacherComparison['status']==='no-sheet'){
                $importMessage.=' Teacher comparison unavailable because the workbook has no Personnel sheet.';
            }elseif($teacherComparison['status']==='no-baseline'){
                $importMessage.=' Teacher comparison: the workbook contains '.number_format((int)$teacherComparison['teaching']).' active Teaching record(s) out of '.number_format((int)$teacherComparison['active_total']).' active personnel, but no previous teacher total is recorded.';
            }elseif($teacherComparison['status']==='match'){
                $importMessage.=' Teacher count matched: the previous total and workbook both show '.number_format((int)$teacherComparison['teaching']).' Teaching personnel.';
            }elseif($teacherComparison['status']==='higher'){
                $importMessage.=' Teacher count increased from '.number_format((int)$teacherComparison['previous_teacher_count']).' to '.number_format((int)$teacherComparison['teaching']).' active Teaching personnel.';
            }else{
                $importMessage.=' Teacher count warning: previous total '.number_format((int)$teacherComparison['previous_teacher_count']).', workbook '.number_format((int)$teacherComparison['teaching']).' active Teaching record(s) — '.number_format(abs((int)$teacherComparison['difference'])).' lower.';
            }
            $remaining=$_SESSION['inventory_preview_queue']??[];
            if($remaining){[$activated,$queueErrors]=activateNextAdminInventoryPreview($pdo);if($activated){$importMessage.=' Next workbook is ready for review ('.(count($_SESSION['inventory_preview_queue']??[])+1).' remaining).';if($queueErrors){$importMessage.=' Skipped '.count($queueErrors).' invalid queued file(s).';}flash($importMessage,($assetConflictCount||$queueErrors)?'error':'success');redirect('index.php?page=inventory-import');}}
            unset($_SESSION['inventory_preview_queue']);flash($importMessage,$assetConflictCount?'error':'success');redirect('index.php?page=school-profile&id='.$result['schoolId']);
        }catch(Throwable $error){
            flash('Inventory import failed: '.$error->getMessage(),'error');redirect('index.php?page=inventory-import');
        }
    }

    if ($action === 'cancel_inventory_import') {
        unset($_SESSION['inventory_preview'],$_SESSION['inventory_preview_file']);
        $remaining=$_SESSION['inventory_preview_queue']??[];
        if($remaining){[$activated,$queueErrors]=activateNextAdminInventoryPreview($pdo);if($activated){flash('Workbook skipped. The next workbook is ready for review.'.($queueErrors?' '.count($queueErrors).' invalid file(s) were also skipped.':''),$queueErrors?'error':'success');}else{flash('No valid workbooks remain in the queue.','error');}}
        else{unset($_SESSION['inventory_preview_queue']);flash('Inventory preview cancelled.');}
        redirect('index.php?page=inventory-import');
    }

    if ($action === 'bulk_upload_receipts') {
        $upload = $_FILES['csv_file'] ?? null;
        if (!$upload || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
            flash('Please select a valid CSV file.', 'error');
            redirect('index.php?page=bulk-upload');
        }

        $handle = fopen($upload['tmp_name'], 'rb');
        $headers = $handle ? fgetcsv($handle) : false;
        if (!$handle || !$headers) {
            if ($handle) { fclose($handle); }
            flash('The CSV file is empty or cannot be read.', 'error');
            redirect('index.php?page=bulk-upload');
        }

        $normalizeHeader = static fn(string $value): string => strtolower(preg_replace('/[^a-z0-9]+/i', '_', trim($value, "\xEF\xBB\xBF \t\n\r\0\x0B")));
        $headerMap = [];
        foreach ($headers as $index => $header) { $headerMap[$normalizeHeader((string)$header)] = $index; }
        $required = ['school_id', 'program_year', 'package_type', 'quantity'];
        $missing = array_values(array_filter($required, static fn(string $name): bool => !array_key_exists($name, $headerMap)));
        if ($missing) {
            fclose($handle);
            flash('Missing required CSV columns: ' . implode(', ', $missing) . '.', 'error');
            redirect('index.php?page=bulk-upload');
        }

        $schoolStmt = $pdo->prepare('SELECT id FROM schools WHERE school_id=?');
        $existingStmt = $pdo->prepare('SELECT id FROM receipts WHERE school_id=? AND program_year=? AND LOWER(TRIM(package_type))=LOWER(TRIM(?)) LIMIT 1');
        $insertStmt = $pdo->prepare(
            'INSERT INTO receipts (school_id,program_year,date_received,package_type,quantity,funding_source,status,functionality_status,remarks)
             VALUES (?,?,?,?,?,?,?,?,?)'
        );
        $updateStmt = $pdo->prepare(
            'UPDATE receipts SET date_received=?,quantity=?,funding_source=?,status=?,functionality_status=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=?'
        );
        $value = static function(array $row, array $map, string $name): string {
            return array_key_exists($name, $map) ? trim((string)($row[$map[$name]] ?? '')) : '';
        };
        $added = 0; $updated = 0; $skipped = 0; $rowNumber = 1; $errors = [];
        $pdo->beginTransaction();
        try {
            while (($row = fgetcsv($handle)) !== false) {
                $rowNumber++;
                if (!array_filter($row, static fn($cell): bool => trim((string)$cell) !== '')) { continue; }
                $schoolCode = $value($row, $headerMap, 'school_id');
                $year = (int)$value($row, $headerMap, 'program_year');
                $packageType = $value($row, $headerMap, 'package_type');
                $quantity = (int)$value($row, $headerMap, 'quantity');
                if ($schoolCode === '' || $year < 2015 || $year > (int)date('Y') + 1 || $packageType === '' || $quantity < 1) {
                    $skipped++; $errors[] = "row $rowNumber: invalid required value"; continue;
                }
                $schoolStmt->execute([$schoolCode]);
                $schoolDbId = $schoolStmt->fetchColumn();
                if ($schoolDbId === false) {
                    $skipped++; $errors[] = "row $rowNumber: School ID $schoolCode was not found"; continue;
                }
                $dateReceived = $value($row, $headerMap, 'date_received');
                if ($dateReceived !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateReceived)) {
                    $skipped++; $errors[] = "row $rowNumber: date must use YYYY-MM-DD"; continue;
                }
                $funding = $value($row, $headerMap, 'funding_source');
                $status = $value($row, $headerMap, 'status') ?: 'Received';
                $functionalityStatus = $value($row, $headerMap, 'functionality_status') ?: 'Not Yet Inspected';
                if (!in_array($functionalityStatus, ['Functional','Partially Functional','For Repair','Unserviceable','For Replacement','Not Yet Inspected'], true)) {
                    $skipped++; $errors[] = "row $rowNumber: invalid functionality status"; continue;
                }
                $remarks = $value($row, $headerMap, 'remarks');
                $existingStmt->execute([(int)$schoolDbId, $year, $packageType]);
                $existingId = $existingStmt->fetchColumn();
                if ($existingId !== false) {
                    $updateStmt->execute([$dateReceived, $quantity, $funding, $status, $functionalityStatus, $remarks, (int)$existingId]);
                    $updated++;
                } else {
                    $insertStmt->execute([(int)$schoolDbId, $year, $dateReceived, $packageType, $quantity, $funding, $status, $functionalityStatus, $remarks]);
                    $added++;
                }
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            fclose($handle);
            flash('The CSV import failed: ' . $error->getMessage(), 'error');
            redirect('index.php?page=bulk-upload');
        }
        fclose($handle);
        $message = "CSV import completed: $added added, $updated existing records updated, $skipped skipped.";
        if ($errors) { $message .= ' First issue: ' . $errors[0] . '.'; }
        flash($message, $skipped ? 'error' : 'success');
        redirect('index.php?page=bulk-upload');
    }
}

if (($_GET['action'] ?? '') === 'lookup_serial') {
    if ($currentAdminId < 1) { dcpSendJson(['status'=>'error','message'=>'Admin sign-in required.'], 403); }
    dcpSendJson(dcpSerialLookup($pdo, (string)($_GET['serial'] ?? '')));
}

// Packages for one school, used by the asset forms instead of embedding all receipts.
if (($_GET['action'] ?? '') === 'school_packages') {
    if ($currentAdminId < 1) { dcpSendJson(['status'=>'error','message'=>'Admin sign-in required.'], 403); }
    $stmt = $pdo->prepare('SELECT r.id,r.program_year,r.package_type,s.school_name FROM receipts r JOIN schools s ON s.id=r.school_id WHERE s.school_id=? ORDER BY r.program_year DESC,r.package_type');
    $stmt->execute([trim((string)($_GET['school'] ?? ''))]);
    $rows = $stmt->fetchAll();
    $schoolName = (string)($rows[0]['school_name'] ?? '');
    if ($schoolName === '') { $nameStmt = $pdo->prepare('SELECT school_name FROM schools WHERE school_id=?'); $nameStmt->execute([trim((string)($_GET['school'] ?? ''))]); $schoolName = (string)($nameStmt->fetchColumn() ?: ''); }
    dcpSendJson(['status'=>'ok','school_name'=>$schoolName,'packages'=>array_map(static fn(array $r): array => ['value'=>(string)$r['id'],'text'=>packageYear($r['program_year']).' · '.$r['package_type']], $rows)]);
}

if (($_GET['action'] ?? '') === 'download_bulk_template') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="DCP-Bulk-Upload-Template.csv"');
    $out = fopen('php://output', 'wb');
    fputcsv($out, ['School ID','Program Year','Date Received','Package Type','Quantity','Funding Source','Status','Functionality Status','Remarks']);
    fputcsv($out, ['120001', date('Y'), date('Y-m-d'), 'Laptop for Teacher (L4T)', 5, 'DCP '.date('Y'), 'Received', 'Functional', 'Sample row - replace or delete']);
    fclose($out);
    exit;
}

if (($_GET['action'] ?? '') === 'download_asset_template') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="DCP-Package-Asset-Template.csv"');
    $out=fopen('php://output','wb');
    fputcsv($out,['Property No','Serial No','Item Type','Brand','Model','Specifications','Acquisition Cost','Received Date','Warranty End','Current Location','Accountable Officer','End User','Supplier','Condition Status','Disposition Status','Remarks']);
    fputcsv($out,['SAMPLE-001','SERIAL-001','Laptop','Sample Brand','Sample Model','Replace this sample row',25000,date('Y-m-d'),'','Computer Laboratory','Juan Dela Cruz','Maria Santos','Sample Supplier','Serviceable','In Use','Delete or replace this sample row']);
    fclose($out);exit;
}

if (($_GET['action'] ?? '') === 'export') {
    $year = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT);
    $sql = 'SELECT r.program_year, r.date_received, s.school_id, s.school_name, s.area, s.district,
                   r.package_type, r.quantity, r.funding_source,
                   r.status, r.functionality_status, r.remarks
            FROM receipts r JOIN schools s ON s.id = r.school_id';
    $params = [];
    if ($year) { $sql .= ' WHERE r.program_year = ?'; $params[] = $year; }
    $sql .= ' ORDER BY r.program_year DESC, r.date_received DESC, s.school_name';
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="dcp-ledger' . ($year ? '-' . $year : '') . '.csv"');
    $out = fopen('php://output', 'wb');
    fputcsv($out, ['Program Year','Date Received','School ID','School Name','Area','District','Package Type','Quantity','Funding Source','Status','Functionality Status','Remarks']);
    foreach ($stmt as $row) { fputcsv($out, $row); }
    fclose($out);
    exit;
}

if (($_GET['action'] ?? '') === 'export_monitoring') {
    $view = ($_GET['view'] ?? 'matrix') === 'year' ? 'year' : 'matrix';
    $q = trim((string)($_GET['q'] ?? ''));
    $area = trim((string)($_GET['area'] ?? ''));
    $district = trim((string)($_GET['district'] ?? ''));
    $coverage = trim((string)($_GET['coverage'] ?? ''));
    $inventoryUpload = trim((string)($_GET['inventory_upload'] ?? ''));
    $where = [];
    $params = [];
    $dcpCoverageSql = dcpPackageSql('rc.package_type');
    if ($q !== '') { $where[]='(s.school_name LIKE ? OR s.school_id LIKE ?)'; $params[]="%$q%"; $params[]="%$q%"; }
    if ($area !== '') { $where[]='s.area=?'; $params[]=$area; }
    if ($district !== '') { $where[]='s.district=?'; $params[]=$district; }
    if ($coverage === 'received') { $where[]='EXISTS (SELECT 1 FROM receipts rc WHERE rc.school_id=s.id AND rc.program_year>=2015 AND '.$dcpCoverageSql.')'; }
    if ($coverage === 'not-received') { $where[]='NOT EXISTS (SELECT 1 FROM receipts rc WHERE rc.school_id=s.id AND rc.program_year>=2015 AND '.$dcpCoverageSql.')'; }
    if ($inventoryUpload === 'uploaded') { $where[]='s.inventory_uploaded_at IS NOT NULL'; }
    if ($inventoryUpload === 'not-uploaded') { $where[]='s.inventory_uploaded_at IS NULL'; }
    $whereSql = $where ? ' WHERE '.implode(' AND ', $where) : '';
    $rows = [];

    if ($view === 'year') {
        $year = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT) ?: (int)date('Y');
        $rows[] = ['Area','District','School ID','School Name','Inventory Excel Status','Inventory Uploaded At','Inventory Source File','Teacher Count','Teacher Count Updated As Of','Year','Received','Package Type','Quantity','Date Received','Funding Source','Status','Functionality Status','Remarks'];
        $sql = 'SELECT s.area,s.district,s.school_id,s.school_name,s.inventory_uploaded_at,s.inventory_source_file,s.teacher_count,s.teacher_count_updated_at,r.package_type,r.quantity,
                       r.date_received,r.funding_source,r.status,r.functionality_status,r.remarks
                FROM schools s LEFT JOIN receipts r ON r.school_id=s.id AND r.program_year=? AND '.dcpPackageSql('r.package_type').'
                '.$whereSql.' ORDER BY s.area,s.district,s.school_name,r.package_type';
        $stmt=$pdo->prepare($sql);$stmt->execute(array_merge([$year],$params));
        foreach($stmt as $row) {
            $rows[] = [$row['area'],$row['district'],$row['school_id'],$row['school_name'],$row['inventory_uploaded_at']?'Uploaded':'Not uploaded',$row['inventory_uploaded_at']??'',$row['inventory_source_file']??'',$row['teacher_count'] ?? '',$row['teacher_count_updated_at'] ?? '',$year,
                $row['package_type'] !== null ? 'Yes' : 'No',$row['package_type'] ?? '',(int)($row['quantity'] ?? 0),
                $row['date_received'] ?? '',$row['funding_source'] ?? '',$row['status'] ?? '',$row['functionality_status'] ?? '',$row['remarks'] ?? ''];
        }
        $filename = 'DCP-School-Monitoring-'.$year.'.xlsx';
        $sheetName = 'Packages '.$year;
    } else {
        $years = range(2015, (int)date('Y'));
        $rows[] = array_merge(['Area','District','School ID','School Name','Inventory Excel Status','Inventory Uploaded At','Inventory Source File','Teacher Count','Teacher Count Updated As Of'], $years);
        $stmt=$pdo->prepare('SELECT s.id,s.area,s.district,s.school_id,s.school_name,s.inventory_uploaded_at,s.inventory_source_file,s.teacher_count,s.teacher_count_updated_at FROM schools s'.$whereSql.' ORDER BY s.area,s.district,s.school_name');
        $stmt->execute($params);
        $coverageStmt=$pdo->prepare('SELECT DISTINCT program_year FROM receipts r WHERE school_id=? AND program_year>=2015 AND '.dcpPackageSql('r.package_type'));
        foreach($stmt as $school) {
            $coverageStmt->execute([$school['id']]);
            $receivedYears=array_flip(array_map('intval',$coverageStmt->fetchAll(PDO::FETCH_COLUMN)));
            $row=[$school['area'],$school['district'],$school['school_id'],$school['school_name'],$school['inventory_uploaded_at']?'Uploaded':'Not uploaded',$school['inventory_uploaded_at']??'',$school['inventory_source_file']??'',$school['teacher_count'] ?? '',$school['teacher_count_updated_at'] ?? ''];
            foreach($years as $year){$row[]=isset($receivedYears[$year])?'/':'';}
            $rows[]=$row;
        }
        $filename = 'DCP-School-Coverage-2015-Onwards.xlsx';
        $sheetName = '2015+ Coverage';
    }

    $xlsx = createSimpleXlsx($rows, $sheetName);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="'.$filename.'"');
    header('Content-Length: '.strlen($xlsx));
    echo $xlsx;
    exit;
}

if (($_GET['action'] ?? '') === 'export_personnel') {
    $type=(string)($_GET['type']??'all');
    if(!in_array($type,['all','teachers','teaching-related','non-teaching','ao-ii'],true)){$type='all';}
    $q=trim((string)($_GET['q']??''));$area=trim((string)($_GET['area']??''));$district=trim((string)($_GET['district']??''));
    $level=trim((string)($_GET['level']??''));$offering=trim((string)($_GET['offering']??''));$status=trim((string)($_GET['status']??''));$inventory=trim((string)($_GET['inventory']??''));
    $where=[notPsdsSql('p.position')];$params=[];
    if($q!==''){$where[]='(p.full_name LIKE ? OR p.employee_id LIKE ? OR p.position LIKE ? OR s.school_name LIKE ? OR s.school_id LIKE ? OR s.district LIKE ?)';array_push($params,"%$q%","%$q%","%$q%","%$q%","%$q%","%$q%");}
    if($area!==''){$where[]='s.area=?';$params[]=$area;}
    if($district!==''){$where[]='s.district=?';$params[]=$district;}
    if(in_array($level,['Elementary','Secondary'],true)){$where[]='s.school_level=?';$params[]=$level;}
    if($offering!==''){$where[]='s.curricular_offering=?';$params[]=$offering;}
    if($inventory==='uploaded'){$where[]='s.inventory_uploaded_at IS NOT NULL';}
    if($status==='active'){$where[]='p.inactive=0';}
    if($status==='inactive'){$where[]='p.inactive=1';}
    $teachingFilter=teachingPositionSql('p.position');
    $teachingRelatedFilter=teachingRelatedSql('p.position');
    $educationWorkforceFilter=educationWorkforceSql('p.position');
    if($type==='teachers'){$where[]=$teachingFilter;}
    if($type==='teaching-related'){$where[]=$teachingRelatedFilter;}
    if($type==='non-teaching'){$where[]='TRIM(COALESCE(p.position,""))<>""';$where[]='NOT '.$educationWorkforceFilter;}
    if($type==='ao-ii'){$where[]='(LOWER(REPLACE(REPLACE(p.position,".",""),"-"," ")) LIKE "%administrative officer ii%" OR LOWER(REPLACE(REPLACE(p.position,".",""),"-"," ")) LIKE "%ao ii%")';}
    $sql='SELECT p.*,s.school_id school_code,s.school_name,s.area,s.district,s.school_level,s.curricular_offering
          FROM school_personnel p JOIN schools s ON s.id=p.school_id'.($where?' WHERE '.implode(' AND ',$where):'').'
          ORDER BY s.area,s.district,s.school_name,p.inactive,p.last_name,p.first_name';
    $stmt=$pdo->prepare($sql);$stmt->execute($params);
    $rows=[['Area','District','School ID','School Name','School Level','Curricular Offering','Employee ID','Last Name','First Name','Middle Name','Suffix','Full Name','Personnel Category','Position','OIC','OIC Office','DepEd Email','Personal Email','Primary Mobile','Secondary Mobile','Date Hired','Fund Source','Employment Status','Separation Date','Separation Cause','Transferred From','Transferred To','Last Updated']];
    foreach($stmt as $person){$person=properPersonnel($person);$person['school_name']=properCase($person['school_name']);$rows[]=[
        $person['area'],$person['district'],$person['school_code'],$person['school_name'],$person['school_level'],$person['curricular_offering'],$person['employee_id'],
        $person['last_name'],$person['first_name'],$person['middle_name'],$person['suffix'],$person['full_name'],personnelCategory($person['position']),$person['position'],
        (int)$person['is_oic']===1?'Yes':'No',$person['oic_office'],$person['deped_email'],$person['personal_email'],$person['mobile_1'],$person['mobile_2'],$person['date_hired'],$person['fund_source'],
        (int)$person['inactive']===1?'Inactive':'Active',$person['separation_date'],$person['separation_cause'],$person['transferred_from'],$person['transferred_to'],$person['updated_at']
    ];}
    $xlsx=createSimpleXlsx($rows,'Personnel Master');
    $filename=match($type){'teachers'=>'Teaching-Personnel','teaching-related'=>'Teaching-Related-Personnel','non-teaching'=>'Non-Teaching-Personnel','ao-ii'=>'Administrative-Officer-II',default=>'Personnel-Master-Database'};
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="'.$filename.'-'.date('Y-m-d').'.xlsx"');
    header('Content-Length: '.strlen($xlsx));echo $xlsx;exit;
}

if (($_GET['action'] ?? '') === 'export_division_isp') {
    $q=trim((string)($_GET['q']??''));$area=trim((string)($_GET['area']??''));$district=trim((string)($_GET['district']??''));$type=trim((string)($_GET['isp_type']??''));$status=trim((string)($_GET['isp_status']??''));$connectivityStatus=(string)($_GET['status']??'connected');
    if(!in_array($connectivityStatus,['connected','underserved','unserved'],true)){$connectivityStatus='connected';}
    $where=[];$params=[];
    if($q!==''){$where[]='(s.school_name LIKE ? OR s.school_id LIKE ? OR c.provider_name LIKE ?)';array_push($params,"%$q%","%$q%","%$q%");}
    if($area!==''){$where[]='s.area=?';$params[]=$area;}if($district!==''){$where[]='s.district=?';$params[]=$district;}if($type!==''){$where[]='c.connection_type=?';$params[]=$type;}if($status!==''){$where[]='COALESCE(NULLIF(c.connection_status,""),"Active")=?';$params[]=$status;}
    $rankSql='CASE WHEN LOWER(COALESCE(access_status,""))="connected" THEN 3 WHEN LOWER(COALESCE(access_status,""))="underserved" THEN 2 WHEN LOWER(COALESCE(access_status,""))="unserved" THEN 1 WHEN (min_speed_mbps>0 AND download_speed_mbps>0 AND download_speed_mbps<min_speed_mbps) OR LOWER(COALESCE(signal_quality,"")) IN ("poor","weak","very poor","no signal") OR LOWER(COALESCE(service_rating,"")) IN ("poor","bad","very poor") THEN 2 ELSE 3 END';
    $where[]=$connectivityStatus==='connected'?'r.access_rank=3':($connectivityStatus==='underserved'?'r.access_rank=2':'(r.access_rank IS NULL OR r.access_rank<=1)');
    $sql='WITH ranked AS (SELECT school_id,MAX('.$rankSql.') access_rank FROM school_internet_connections WHERE COALESCE(NULLIF(connection_status,""),"Active")="Active" GROUP BY school_id) SELECT s.area,s.district,s.school_id school_code,s.school_name,c.*,CASE WHEN r.access_rank=3 THEN "Connected" WHEN r.access_rank=2 THEN "Underserved" ELSE "Unserved / No Active Connection" END overall_status FROM schools s LEFT JOIN ranked r ON r.school_id=s.id LEFT JOIN school_internet_connections c ON c.school_id=s.id WHERE '.implode(' AND ',$where).' ORDER BY s.area,s.district,s.school_name,c.provider_name';
    $stmt=$pdo->prepare($sql);$stmt->execute($params);$records=$stmt->fetchAll();$format=(string)($_GET['format']??'xlsx');
    if($format==='pdf'){$lines=[];foreach($records as $row){$lines[]=$row['school_code'].' - '.$row['school_name'].' | '.$row['overall_status'].' | '.($row['provider_name']?:'No provider recorded').' | '.($row['connection_type']?:'Type not recorded').' | '.(($row['bandwidth_mbps']?:$row['max_speed_mbps'])?:0).' Mbps | '.($row['connection_status']?:'No record');}$pdf=createSimplePdf('Division Internet Service Provider Report',$lines);header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="Division-ISP-Report-'.date('Y-m-d').'.pdf"');header('Content-Length: '.strlen($pdf));echo $pdf;exit;}
    $rows=[['Area','District','School ID','School Name','Overall Connectivity','Provider','Connection Type','Plan','Bandwidth Mbps','Account Number','Funding Source','Date Installed','ISP Status','Remarks']];foreach($records as $row){$rows[]=[$row['area'],$row['district'],$row['school_code'],$row['school_name'],$row['overall_status'],$row['provider_name'],$row['connection_type'],$row['plan_description'],$row['bandwidth_mbps']?:$row['max_speed_mbps'],$row['account_number'],$row['funding_source'],$row['installed_date'],$row['connection_status']?:'No record',$row['remarks']];}$xlsx=createSimpleXlsx($rows,'Division ISP',true);header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header('Content-Disposition: attachment; filename="Division-ISP-Report-'.date('Y-m-d').'.xlsx"');header('Content-Length: '.strlen($xlsx));echo $xlsx;exit;
}

if (($_GET['action'] ?? '') === 'export_division_teacher_laptops') {
    syncTeacherLaptopsFromAssets($pdo);
    $q=trim((string)($_GET['q']??''));$area=trim((string)($_GET['area']??''));$coverage=trim((string)($_GET['coverage']??''));$condition=trim((string)($_GET['condition']??''));$where=[];$params=[];
    if($q!==''){$where[]='(s.school_name LIKE ? OR s.school_id LIKE ? OR s.district LIKE ?)';array_push($params,"%$q%","%$q%","%$q%");}if($area!==''){$where[]='s.area=?';$params[]=$area;}
    if($coverage==='full'){$where[]='COALESCE(c.teachers_with_laptops,0)>=COALESCE(t.total_teachers,0) AND COALESCE(t.total_teachers,0)>0';}elseif($coverage==='partial'){$where[]='COALESCE(c.teachers_with_laptops,0)>0 AND COALESCE(c.teachers_with_laptops,0)<COALESCE(t.total_teachers,0)';}elseif($coverage==='none'){$where[]='COALESCE(c.teachers_with_laptops,0)=0';}
    if($condition!==''){$where[]='EXISTS (SELECT 1 FROM teacher_laptops lx WHERE lx.school_id=s.id AND lx.condition_status=?)';$params[]=$condition;}
    $teacherPredicate="LOWER(COALESCE(position,'')) LIKE '%teacher%' AND LOWER(COALESCE(position,'')) NOT LIKE '%head teacher%'";
    $sql='SELECT s.area,s.district,s.school_id school_code,s.school_name,COALESCE(t.total_teachers,0) total_teachers,COALESCE(c.teachers_with_laptops,0) teachers_with_laptops,COALESCE(l.total_laptops,0) total_laptops,COALESCE(l.working,0) working,COALESCE(l.needs_repair,0) needs_repair,COALESCE(l.unserviceable,0) unserviceable FROM schools s LEFT JOIN (SELECT school_id,COUNT(*) total_teachers FROM school_personnel WHERE inactive=0 AND '.$teacherPredicate.' GROUP BY school_id) t ON t.school_id=s.id LEFT JOIN (SELECT school_id,COUNT(DISTINCT COALESCE(NULLIF(assigned_employee_id,""),NULLIF(assigned_teacher_name,""))) teachers_with_laptops FROM teacher_laptops WHERE assignment_status="Issued" AND COALESCE(NULLIF(assigned_employee_id,""),NULLIF(assigned_teacher_name,"")) IS NOT NULL GROUP BY school_id) c ON c.school_id=s.id LEFT JOIN (SELECT school_id,COUNT(*) total_laptops,SUM(CASE WHEN condition_status="Working" THEN 1 ELSE 0 END) working,SUM(CASE WHEN condition_status="Needs Repair" THEN 1 ELSE 0 END) needs_repair,SUM(CASE WHEN condition_status="Unserviceable" THEN 1 ELSE 0 END) unserviceable FROM teacher_laptops GROUP BY school_id) l ON l.school_id=s.id'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY s.area,s.district,s.school_name';$stmt=$pdo->prepare($sql);$stmt->execute($params);$records=$stmt->fetchAll();$format=(string)($_GET['format']??'xlsx');
    if($format==='pdf'){$lines=[];foreach($records as $row){$without=max(0,(int)$row['total_teachers']-(int)$row['teachers_with_laptops']);$coveragePercent=(int)$row['total_teachers']>0?round((int)$row['teachers_with_laptops']/(int)$row['total_teachers']*100,1):0;$lines[]=$row['school_code'].' - '.$row['school_name'].' | Teachers '.$row['total_teachers'].' | With '.$row['teachers_with_laptops'].' | Without '.$without.' | Coverage '.$coveragePercent.'% | Laptops '.$row['total_laptops'].' | Repair '.$row['needs_repair'].' | Unserviceable '.$row['unserviceable'];}$pdf=createSimplePdf('Division Teacher Laptop Coverage Report',$lines);header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="Division-Teacher-Laptop-Coverage-'.date('Y-m-d').'.pdf"');header('Content-Length: '.strlen($pdf));echo $pdf;exit;}
    $rows=[['Area','District','School ID','School Name','Total Teachers','Teachers With Laptops','Teachers Without Laptops','Coverage Percent','Total Laptops','Working','Needs Repair','Unserviceable']];foreach($records as $row){$without=max(0,(int)$row['total_teachers']-(int)$row['teachers_with_laptops']);$coveragePercent=(int)$row['total_teachers']>0?round((int)$row['teachers_with_laptops']/(int)$row['total_teachers']*100,1):0;$rows[]=[$row['area'],$row['district'],$row['school_code'],$row['school_name'],(int)$row['total_teachers'],(int)$row['teachers_with_laptops'],$without,$coveragePercent,(int)$row['total_laptops'],(int)$row['working'],(int)$row['needs_repair'],(int)$row['unserviceable']];}$xlsx=createSimpleXlsx($rows,'Laptop Coverage',true);header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header('Content-Disposition: attachment; filename="Division-Teacher-Laptop-Coverage-'.date('Y-m-d').'.xlsx"');header('Content-Length: '.strlen($xlsx));echo $xlsx;exit;
}

if (($_GET['action'] ?? '') === 'export_division_device_totals') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="Division-Device-Totals-'.date('Y-m-d').'.csv"');
    $out=fopen('php://output','wb');
    fwrite($out, chr(0xEF).chr(0xBB).chr(0xBF));
    fputcsv($out,['Device Type','Area','District','School ID','School Name','Total Devices','Serviceable / Functional','Needs Attention','Recorded Acquisition Value']);
    $stmt=$pdo->query(divisionDeviceSchoolTotalsSql());
    foreach($stmt as $row){
        fputcsv($out,[
            $row['device_type'],
            $row['area'],
            $row['district'],
            $row['school_code'],
            $row['school_name'],
            (int)$row['total_devices'],
            (int)$row['serviceable_devices'],
            (int)$row['attention_devices'],
            number_format((float)$row['total_value'],2,'.','')
        ]);
    }
    fclose($out);exit;
}
if (($_GET['action'] ?? '') === 'export_r8_functional_computers') {
    $schoolYear = trim((string)($_GET['school_year'] ?? '2025-2026'));
    if (!preg_match('/^20\d{2}-20\d{2}$/', $schoolYear)) { $schoolYear = '2025-2026'; }
    $requestedOnly = ($_GET['scope'] ?? '') === 'requested';
    $rows = r8FunctionalReportRows($pdo, $schoolYear, $requestedOnly ? r8RequestedSchoolIds() : null);
    $scopeName = $requestedOnly ? 'Requested-Schools-' : 'All-Schools-';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="Leyte-'.$scopeName.'SY-'.$schoolYear.'-Functional-Computers-by-Funding-Source.csv"');
    $out = fopen('php://output', 'wb');
    fwrite($out, chr(0xEF).chr(0xBB).chr(0xBF));
    foreach ($rows as $row) { fputcsv($out, $row); }
    fclose($out);exit;
}
if (($_GET['action'] ?? '') === 'school_map') {
    if(!is_file(schoolMapFile())){http_response_code(404);exit('The map file has not been uploaded yet.');}
    // embed=1 blends the map into the portal page; without it the map opens as its own full page.
    $mapHtml=schoolMapHtml($pdo,isset($_GET['embed']));$etag='"'.md5($mapHtml).'"';
    // The sandbox keeps the map's own script away from the portal session.
    header("Content-Security-Policy: sandbox allow-scripts allow-downloads allow-popups allow-popups-to-escape-sandbox; default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data: blob:; worker-src blob:; frame-ancestors 'self'");
    header('Content-Type: text/html; charset=UTF-8');
    header_remove('Pragma');header_remove('Expires');
    header('Cache-Control: private, no-cache');header('ETag: '.$etag);
    if(str_contains((string)($_SERVER['HTTP_IF_NONE_MATCH']??''),trim($etag,'"'))){http_response_code(304);exit;}
    echo $mapHtml;exit;
}
if (($_GET['action'] ?? '') === 'export_schools_by_district') {
    $area=trim((string)($_GET['area']??''));$district=trim((string)($_GET['district']??''));
    $xlsx=schoolsByDistrictWorkbook(groupSchoolsByDistrict(schoolsByDistrictRows($pdo,$area,$district)));
    $slug=trim((string)preg_replace('/[^A-Za-z0-9]+/','-',($area!==''?'Area '.$area:'All Areas').' '.$district),'-');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="Schools-by-District-'.$slug.'-'.date('Y-m-d').'.xlsx"');
    header('Content-Length: '.strlen($xlsx));echo $xlsx;exit;
}
if (($_GET['action'] ?? '') === 'export_school_list') {
    $q=trim((string)($_GET['q']??''));$area=trim((string)($_GET['area']??''));$district=trim((string)($_GET['district']??''));
    $level=trim((string)($_GET['level']??''));$offering=trim((string)($_GET['offering']??''));
    $coverage=trim((string)($_GET['coverage']??''));$inventoryUpload=trim((string)($_GET['inventory_upload']??''));$teacherCountStatus=trim((string)($_GET['teacher_count']??''));
    $where=[];$params=[];
    if($q!==''){$where[]='(s.school_name LIKE ? OR s.school_id LIKE ? OR s.district LIKE ?)';array_push($params,"%$q%","%$q%","%$q%");}
    if($area!==''){$where[]='TRIM(s.area)=?';$params[]=$area;}
    if($district!==''){$where[]='LOWER(TRIM(s.district))=LOWER(?)';$params[]=$district;}
    if(in_array($level,['Elementary','Secondary'],true)){$where[]='s.school_level=?';$params[]=$level;}
    if($offering!==''){$where[]='s.curricular_offering=?';$params[]=$offering;}
    if($coverage==='received'){$where[]='EXISTS(SELECT 1 FROM receipts r0 WHERE r0.school_id=s.id AND r0.program_year>=2015)';}
    if($coverage==='not-received'){$where[]='NOT EXISTS(SELECT 1 FROM receipts r0 WHERE r0.school_id=s.id AND r0.program_year>=2015)';}
    if($inventoryUpload==='uploaded'){$where[]='s.inventory_uploaded_at IS NOT NULL';}
    if($inventoryUpload==='not-uploaded'){$where[]='s.inventory_uploaded_at IS NULL';}
    if($teacherCountStatus==='recorded'){$where[]='s.teacher_count IS NOT NULL';}
    $sql='SELECT s.school_id,s.school_name,s.area,s.district,s.school_level,s.curricular_offering,s.latitude,s.longitude,s.teacher_count,s.teacher_count_updated_at,s.inventory_uploaded_at,s.inventory_source_file,
            (SELECT COUNT(*) FROM receipts r WHERE r.school_id=s.id AND r.program_year>=2015) receipt_count,
            (SELECT COALESCE(SUM(quantity),0) FROM receipts r WHERE r.school_id=s.id AND r.program_year>=2015) package_count,
            (SELECT MAX(program_year) FROM receipts r WHERE r.school_id=s.id AND r.program_year>=2015) latest_year
          FROM schools s'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY s.area,s.district,s.school_name';
    $stmt=$pdo->prepare($sql);$stmt->execute($params);
    $rows=[['Area','District','School ID','School Name','School Level','Curricular Offering','Latitude','Longitude','Teaching Personnel','Teacher Count Updated As Of','Inventory Excel Status','Inventory Uploaded At','Inventory Source File','DCP Receipt Entries (2015+)','Total Package Quantity (2015+)','Latest Package Year','DCP Coverage Status']];
    foreach($stmt as $school){$rows[]=[
        $school['area'],$school['district'],$school['school_id'],$school['school_name'],$school['school_level'],$school['curricular_offering'],$school['latitude']??'',$school['longitude']??'',
        $school['teacher_count']??'',$school['teacher_count_updated_at']??'',$school['inventory_uploaded_at']?'Uploaded':'Not uploaded',$school['inventory_uploaded_at']??'',$school['inventory_source_file']??'',
        (int)$school['receipt_count'],(int)$school['package_count'],$school['latest_year']??'',(int)$school['receipt_count']>0?'Has received DCP':'No DCP received'
    ];}
    $xlsx=createSimpleXlsx($rows,$district!==''?'District Schools':($area!==''?'Area Schools':'All Schools'));
    $reportScope=$area!==''?'-Area-'.(preg_replace('/[^A-Za-z0-9_-]+/','-',$area) ?: 'Selected'): '-All-Areas';
    if($district!==''){$reportScope.='-'.(preg_replace('/[^A-Za-z0-9_-]+/','-',$district) ?: 'District');}
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="School-Registry-Report'.$reportScope.'-'.date('Y-m-d').'.xlsx"');
    header('Content-Length: '.strlen($xlsx));echo $xlsx;exit;
}

if (($_GET['action'] ?? '') === 'export_equipment_report') {
    $reportSchoolId = filter_var($_GET['school_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$reportSchoolId) { http_response_code(400); exit('Please open a school profile before generating its equipment report.'); }
    $reportSchoolStmt = $pdo->prepare('SELECT school_id,school_name FROM schools WHERE id=?');
    $reportSchoolStmt->execute([$reportSchoolId]);
    $reportSchool = $reportSchoolStmt->fetch();
    if (!$reportSchool) { http_response_code(404); exit('School record not found.'); }
    $equipment = $pdo->prepare(
        'SELECT a.id asset_record_id,
                s.area,s.district,s.school_id school_code,s.school_name,s.school_level,s.curricular_offering,
                r.id receipt_record_id,r.program_year,r.package_type,r.quantity package_quantity,
                r.date_received package_date_received,r.funding_source,r.status package_status,
                r.functionality_status package_functionality,r.remarks package_remarks,
                a.property_no,a.serial_no,a.item_type,a.brand,a.model,a.specifications,a.acquisition_cost,
                a.received_date equipment_date_received,a.warranty_end,a.current_location,
                a.accountable_officer,a.end_user,a.supplier,a.condition_status,a.disposition_status,
                a.remarks equipment_remarks,a.inventory_source_row,s.inventory_source_file,
                (SELECT MAX(aa.audited_at) FROM asset_audits aa WHERE aa.asset_id=a.id) last_audited_at,
                (SELECT COUNT(*) FROM asset_audits aa WHERE aa.asset_id=a.id) audit_count,
                a.created_at,a.updated_at
         FROM receipt_assets a
         JOIN schools s ON s.id=a.school_id
         LEFT JOIN receipts r ON r.id=a.receipt_id
         WHERE a.school_id=?
         ORDER BY r.program_year DESC,a.item_type,a.property_no,a.serial_no'
    );
    $equipment->execute([$reportSchoolId]);
    $rows = [[
        'Asset Record ID','Area','District','School ID','School Name','School Level','Curricular Offering',
        'Receipt Record ID','Program Year','Package Type','Package Quantity','Package Date Received','Funding Source',
        'Package Status','Package Functionality','Package Remarks','Property No','Serial No','Item Type','Brand','Model',
        'Specifications','Acquisition Cost','Equipment Date Received','Warranty End','Current Location','Accountable Person',
        'End User','Supplier','Equipment Condition','Disposition Status','Equipment Remarks','Inventory Source Row',
        'Inventory Source File','Last Audited At','Audit Count','Record Created At','Last Updated At'
    ]];
    foreach ($equipment as $asset) {
        $rows[] = [
            (int)$asset['asset_record_id'],$asset['area'],$asset['district'],$asset['school_code'],$asset['school_name'],
            $asset['school_level'],$asset['curricular_offering'],$asset['receipt_record_id'] ?? '',$asset['program_year'] !== null ? packageYear($asset['program_year']) : '',
            $asset['package_type'] ?? '',$asset['package_quantity'] ?? '',$asset['package_date_received'] !== null ? packageDate($asset['package_date_received']) : '',
            $asset['funding_source'] ?? '',$asset['package_status'] ?? '',$asset['package_functionality'] ?? '',
            $asset['package_remarks'] ?? '',$asset['property_no'],$asset['serial_no'],$asset['item_type'],$asset['brand'],
            $asset['model'],$asset['specifications'],$asset['acquisition_cost'] ?? '',$asset['equipment_date_received'] === '1970-01-01' ? '' : $asset['equipment_date_received'],
            $asset['warranty_end'] === '1970-01-01' ? '' : $asset['warranty_end'],$asset['current_location'],properCaseName($asset['accountable_officer']),properCaseName($asset['end_user']),$asset['supplier'],
            $asset['condition_status'],$asset['disposition_status'],$asset['equipment_remarks'],$asset['inventory_source_row'] ?? '',
            $asset['inventory_source_file'] ?? '',$asset['last_audited_at'] ?? '',(int)$asset['audit_count'],$asset['created_at'],$asset['updated_at']
        ];
    }
    $xlsx=createSimpleXlsx($rows,'School Equipment');
    $schoolReportSlug=trim((string)preg_replace('/[^A-Za-z0-9]+/','-',(string)$reportSchool['school_id'].'-'.(string)$reportSchool['school_name']),'-')?:'School';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="'.$schoolReportSlug.'-Equipment-Report-'.date('Y-m-d').'.xlsx"');
    header('Content-Length: '.strlen($xlsx));echo $xlsx;exit;
}

if (($_GET['action'] ?? '') === 'export_package_recipients') {
    $filters=[
        'package'=>trim((string)($_GET['package']??'')),
        'q'=>trim((string)($_GET['q']??'')),
        'year'=>filter_input(INPUT_GET,'year',FILTER_VALIDATE_INT)?:0,
        'area'=>trim((string)($_GET['area']??'')),
        'district'=>trim((string)($_GET['district']??'')),
        'level'=>trim((string)($_GET['level']??'')),
    ];
    if($filters['package']===''){http_response_code(400);exit('Please select a package first.');}
    $recipientRows=packageRecipientRows($pdo,$filters);
    $rows=[['Area','District','School ID','School Name','School Level','Curricular Offering','Years Received','Receipt Entries','Total Package Quantity','Latest Program Year','Latest Delivery Date','Latest Receipt Status','Latest Functionality','Funding Source(s)']];
    foreach($recipientRows as $school){$rows[]=[
        $school['area'],$school['district'],$school['school_code'],$school['school_name'],$school['school_level'],$school['curricular_offering'],
        $school['years_text'],$school['receipt_entries'],$school['total_quantity'],packageYear($school['latest_year']),packageDate($school['latest_date']),
        $school['latest_status'],$school['latest_functionality'],$school['funding_text'],
    ];}
    $xlsx=createSimpleXlsx($rows,'Package Recipients');
    $packageSlug=trim((string)preg_replace('/[^A-Za-z0-9]+/','-',$filters['package']),'-')?:'Package';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="'.$packageSlug.'-Recipients-'.date('Y-m-d').'.xlsx"');
    header('Content-Length: '.strlen($xlsx));echo $xlsx;exit;
}

if (($_GET['action'] ?? '') === 'export_allocation_plan') {
    $planId=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT);
    $planStmt=$pdo->prepare('SELECT * FROM allocation_plans WHERE id=?');$planStmt->execute([$planId]);$plan=$planStmt->fetch();
    if(!$plan){http_response_code(404);exit('Allocation plan not found.');}
    $itemStmt=$pdo->prepare(
        'SELECT aps.recommendation_rank,aps.priority_score,aps.rationale,aps.allocation_status,
                s.area,s.district,s.school_id school_code,s.school_name,s.school_level,s.curricular_offering
         FROM allocation_plan_schools aps JOIN schools s ON s.id=aps.school_id
         WHERE aps.plan_id=? ORDER BY aps.recommendation_rank,s.school_name'
    );
    $itemStmt->execute([$planId]);
    $rows=[['Allocation Plan','Plan Status','Package','Target Year','Recommendation Rank','Priority Score','Area','District','School ID','School Name','School Level','Curricular Offering','Selection Status','Recommendation Basis']];
    foreach($itemStmt as $school){$rows[]=[
        $plan['batch_name'],$plan['status'],$plan['package_type'],$plan['target_year'],$school['recommendation_rank'],$school['priority_score'],
        $school['area'],$school['district'],$school['school_code'],$school['school_name'],$school['school_level'],$school['curricular_offering'],
        $school['allocation_status'],$school['rationale'],
    ];}
    $xlsx=createSimpleXlsx($rows,'Allocation Plan');
    $planSlug=trim((string)preg_replace('/[^A-Za-z0-9]+/','-',$plan['batch_name']),'-')?:'Allocation-Plan';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="'.$planSlug.'-'.date('Y-m-d').'.xlsx"');
    header('Content-Length: '.strlen($xlsx));echo $xlsx;exit;
}

$modalMode = ($_GET['modal'] ?? '') === '1';
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$pageTitles = [
    'dashboard' => ['School ICT Monitoring Dashboard', 'Packages, devices, personnel, and internet connectivity'],
    'area-upload-progress' => ['Area Excel Upload Progress', 'Monitor inventory-workbook participation and completion percentage per area'],
    'division-devices' => ['Schools per Device', 'Division-wide device totals listed under each school'],
    'schools' => ['School Registry', 'All schools in the division'],
    'school-form' => ['Edit School Profile', 'Update the school name and registry classification'],
    'monitoring' => ['School ICT Monitoring', 'Review ICT coverage and school records from 2015 onward'],
    'leadership-directory' => ['School Leadership Directory', 'School leadership and ICT contacts for DCP coordination'],
    'school-map' => ['School Map', 'Barangay borders, school districts and school locations in Leyte'],
    'internet-map' => ['Internet Map', 'Internet speed and access of schools across Leyte'],
    'schools-by-district' => ['Schools by District', 'Every school listed under its district, ready to download'],
    'districts-by-area' => ['Districts by Area', 'Compare elementary and secondary schools across each district'],
    'scheduler' => ['Scheduler', 'Browse schedules by week, day, date range, area and district'],
    'school-access-history' => ['School Access History', 'Review when school accounts signed in to the portal'],
    'school-profile' => ['School ICT Profile', 'Packages, devices, personnel, and connectivity for one school'],
    'device-dashboard' => ['School Device Dashboard', 'Device totals, types, conditions, models, and detailed inventory'],
    'device-audit' => ['Device Audit', 'Scan, verify, and update each school ICT device'],
    'personnel-form' => ['School Personnel Record', 'Add or update personnel information'],
    'personnel-directory' => ['Personnel Master Database', 'Search, maintain, and report all school personnel records'],
    'teacher-laptops' => ['Teacher Laptop Coverage', 'Division-wide teacher laptop accountability, coverage, and condition'],
    'connectivity-directory' => ['School Internet Access', 'Connected, underserved, and unserved school monitoring'],
    'connectivity-bulk-upload' => ['Bulk Update Internet Access', 'Update school connectivity records from CSV'],
    'inventory-mismatches' => ['Package Inventory Reconciliation', 'Schools where package quantities do not match uploaded serialized items'],
    'ledger' => ['DCP Package Ledger', 'Complete receipt history by school, year, and package'],
    'package-recipients' => ['Package Recipient Schools', 'Choose a package and review every school that received it'],
    'allocation-planner' => ['Next-Batch Allocation Planner', 'Rank and select schools using their complete package history'],
    'data-quality' => ['Data Quality Center', 'Find and correct duplicate, incomplete, conflicting, and unmatched records'],
    'school-submissions' => ['School Activity & Validation', 'Monitor direct school updates and record division validation'],
    'school-access' => ['School Portal Access', 'Assign Google accounts and manage school-user access'],
    'admins' => ['Admin Portal', 'Add, edit, deactivate, and delete administrator accounts'],
    'online-accounts' => ['Online Accounts', 'See administrators and school accounts active during the last five minutes'],
    'receipt-form' => ['Record DCP Package', 'Add or update a school package receipt'],
    'asset-form' => ['ICT Asset Record', 'Add or update serialized equipment under a package'],
    'asset-bulk-upload' => ['Bulk Upload ICT Assets', 'Import multiple serialized items under one DCP package'],
    'inventory-import' => ['Import from Excel', 'Bring in older inventory files. Update current records directly in the portal'],
    'bulk-upload' => ['Bulk Upload Package Records', 'Import multiple school package receipts from a CSV file'],
    'reports' => ['Monitoring Reports', 'Annual coverage and district-level summaries'],
];
[$title, $subtitle] = $pageTitles[$page];
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($title) ?> | School ICT Monitor</title>
  <link rel="icon" type="image/png" sizes="192x192" href="assets/images/favicon/dcp-192.png?v=20261130">
  <link rel="shortcut icon" href="assets/images/favicon/favicon.ico?v=20261130">
  <link rel="apple-touch-icon" href="assets/images/favicon/apple-touch-icon.png?v=20261130">
  <?php dcpStyles(); ?>
  <?php if(in_array($page,['school-form','internet-map'],true)): ?><link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin=""><?php endif; ?>
</head>
<body class="<?= $modalMode ? 'admin-modal-page' : '' ?>">
<div class="layout">
  <aside class="sidebar">
    <div class="brand"><div class="brand-mark system-logo-mark"><img src="assets/images/dcp-logo-reverse.webp?v=20261130" alt="DCP Portal logo" width="222" height="256"></div><div><strong>School ICT Monitor</strong><small>Digital resource registry</small></div></div>
    <nav class="nav" aria-label="Administration navigation">
      <div class="nav-group">
        <span class="nav-group-label">Overview</span>
        <a class="<?= navClass('dashboard', $page) ?>" href="index.php"><span class="icon" aria-hidden="true">dashboard</span><span>Dashboard</span></a>
        <a class="<?= navClass('area-upload-progress', $page) ?>" href="index.php?page=area-upload-progress"><span class="icon" aria-hidden="true">cloud_upload</span><span>Area Upload Progress</span></a>
        <a class="<?= navClass('reports', $page) ?>" href="index.php?page=reports"><span class="icon" aria-hidden="true">bar_chart</span><span>Reports</span></a>
      </div>
      <div class="nav-group">
        <span class="nav-group-label">Schools &amp; People</span>
        <a class="<?= navClass('schools', $page) ?>" href="index.php?page=schools"><span class="icon" aria-hidden="true">school</span><span>School Registry</span></a>
        <a class="<?= $page === 'districts-by-area' ? 'active' : '' ?>" href="index.php?page=districts-by-area"><span class="icon" aria-hidden="true">map</span><span>Districts by Area</span></a>
        <a class="<?= $page === 'schools-by-district' ? 'active' : '' ?>" href="index.php?page=schools-by-district"><span class="icon" aria-hidden="true">table_view</span><span>Schools by District</span></a>
        <a class="<?= $page === 'school-map' ? 'active' : '' ?>" href="index.php?page=school-map"><span class="icon" aria-hidden="true">location_on</span><span>School Map</span></a>
        <a class="<?= $page === 'internet-map' ? 'active' : '' ?>" href="index.php?page=internet-map"><span class="icon" aria-hidden="true">wifi</span><span>Internet Map</span></a>
        <a class="<?= $page === 'leadership-directory' ? 'active' : '' ?>" href="index.php?page=leadership-directory"><span class="icon" aria-hidden="true">contact_phone</span><span>School Leadership</span></a>
        <a class="<?= $page === 'scheduler' ? 'active' : '' ?>" href="index.php?page=scheduler"><span class="icon" aria-hidden="true">calendar_month</span><span>Scheduler</span></a>
        <a class="<?= navClass('monitoring', $page) ?>" href="index.php?page=monitoring"><span class="icon" aria-hidden="true">fact_check</span><span>School Monitoring</span></a>
        <a class="<?= navClass('personnel', $page) ?>" href="index.php?page=personnel-directory&amp;type=all"><span class="icon" aria-hidden="true">groups</span><span>Personnel</span></a>
        <a class="<?= navClass('teacher-laptops', $page) ?>" href="index.php?page=teacher-laptops"><span class="icon" aria-hidden="true">laptop_chromebook</span><span>Teacher Laptops</span></a>
      </div>
      <div class="nav-group">
        <span class="nav-group-label">Programs &amp; Inventory</span>
        <a class="<?= navClass('ledger', $page) ?>" href="index.php?page=ledger"><span class="icon" aria-hidden="true">inventory_2</span><span>Package Ledger</span></a>
        <a class="<?= navClass('package-recipients', $page) ?>" href="index.php?page=package-recipients"><span class="icon" aria-hidden="true">domain</span><span>Recipients</span></a>
        <a class="<?= navClass('allocation-planner', $page) ?>" href="index.php?page=allocation-planner"><span class="icon" aria-hidden="true">event_note</span><span>Allocation Planner</span></a>
        <a class="<?= navClass('assets', $page) ?>" href="index.php?page=asset-form"><span class="icon" aria-hidden="true">add_box</span><span>Add Assets</span></a>
      </div>
      <div class="nav-group">
        <span class="nav-group-label">Data &amp; Administration</span>
        <a class="<?= $page === 'bulk-upload' ? 'active' : '' ?>" href="index.php?page=bulk-upload"><span class="icon" aria-hidden="true">upload_file</span><span>Package CSV Upload</span></a>
        <a class="<?= $page === 'inventory-import' ? 'active' : '' ?>" href="index.php?page=inventory-import"><span class="icon" aria-hidden="true">table_view</span><span>Import from Excel</span></a>
        <a class="<?= navClass('data-quality', $page) ?>" href="index.php?page=data-quality"><span class="icon" aria-hidden="true">warning</span><span>Data Quality</span></a>
        <a class="<?= navClass('school-submissions', $page) ?>" href="index.php?page=school-submissions"><span class="icon" aria-hidden="true">rule</span><span>Activity &amp; Validation</span></a>
        <a class="<?= navClass('school-access', $page) ?>" href="index.php?page=school-access"><span class="icon" aria-hidden="true">verified_user</span><span>School Access</span></a>
        <a class="<?= $page === 'school-access-history' ? 'active' : '' ?>" href="index.php?page=school-access-history"><span class="icon" aria-hidden="true">history</span><span>Access History</span></a>
        <a class="<?= navClass('admins', $page) ?>" href="index.php?page=admins"><span class="icon" aria-hidden="true">admin_panel_settings</span><span>Administrators</span></a>
        <a class="<?= $page === 'online-accounts' ? 'active' : '' ?>" href="index.php?page=online-accounts"><span class="icon" aria-hidden="true">account_circle</span><span>Online Accounts</span></a>
      </div>
    </nav>
    <div class="sidebar-note"><strong>Digital-first workflow.</strong><br>Maintain school, package, equipment, personnel, and connectivity records directly. Use Excel only for legacy migration.</div>
  </aside>
  <main>
    <?php if(!$modalMode): ?><button type="button" class="portal-menu-button" aria-expanded="false"><span class="material-symbols-rounded" aria-hidden="true">menu</span>Menu</button><?php endif; ?>
    <header class="topbar">
      <div><h1><?= e($title) ?></h1><p class="subtitle"><?= e($subtitle) ?></p></div>
      <div class="topbar-actions">
        <?php if (!in_array($page, ['schools', 'monitoring', 'school-map'], true)): ?><form class="school-jump" method="get" role="search"><input type="hidden" name="page" value="schools"><input type="search" name="q" placeholder="Find a school" aria-label="Find a school by name, ID or district" required><button class="btn secondary" type="submit">Find</button></form><?php endif; ?>
        <?php if (in_array($page, ['dashboard', 'ledger', 'monitoring', 'package-recipients'], true)): ?><a class="btn" href="index.php?page=receipt-form"><span class="button-icon-symbol" aria-hidden="true">add</span>Record package</a><?php endif; ?>
        <form method="post" class="topbar-logout"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="logout"><button class="btn secondary" type="submit">Log out</button></form>
      </div>
    </header>
    <?php if ($flash): ?><div class="flash <?= $flash[1] === 'error' ? 'error' : '' ?>"><?= e($flash[0]) ?></div><?php endif; ?>

    <?php if ($page === 'dashboard'):
        $metrics = $pdo->query(
            'SELECT (SELECT COUNT(*) FROM schools) total_schools,
                    (SELECT COUNT(DISTINCT school_id) FROM receipts WHERE program_year>=2015) recipient_schools,
                    (SELECT COALESCE(SUM(quantity),0) FROM receipts WHERE program_year>=2015) packages,
                    (SELECT COUNT(*) FROM receipts WHERE program_year>=2015 AND (status IN ("With Issue","Pending Documentation","For Inspection")
                       OR functionality_status IN ("Partially Functional","For Repair","Unserviceable","For Replacement","Not Yet Inspected"))) open_items'
        )->fetch();
        $coverage = $metrics['total_schools'] ? round($metrics['recipient_schools'] / $metrics['total_schools'] * 100, 1) : 0;
        $educationWorkforcePositionSql=educationWorkforceSql('position');
        $inventoryTeachingPositionSql=teachingPositionSql('p.position');
        $workforce = $pdo->query(
            'SELECT
                (SELECT COALESCE(SUM(teacher_count),0) FROM schools) teaching_total,
                (SELECT COUNT(*) FROM schools WHERE teacher_count IS NOT NULL) teaching_schools,
                (SELECT MAX(teacher_count_updated_at) FROM schools WHERE teacher_count_updated_at IS NOT NULL) teaching_updated,
                (SELECT COUNT(*) FROM school_personnel p JOIN schools s ON s.id=p.school_id
                    WHERE p.inactive=0 AND s.inventory_uploaded_at IS NOT NULL AND '.$inventoryTeachingPositionSql.') inventory_teaching_total,
                (SELECT COUNT(DISTINCT p.school_id) FROM school_personnel p JOIN schools s ON s.id=p.school_id
                    WHERE p.inactive=0 AND s.inventory_uploaded_at IS NOT NULL AND '.$inventoryTeachingPositionSql.') inventory_teaching_schools,
                (SELECT COUNT(*) FROM school_personnel WHERE '.notPsdsSql().') personnel_total,
                (SELECT COUNT(*) FROM school_personnel WHERE inactive=0 AND '.notPsdsSql().') active_personnel_total,
                (SELECT COUNT(*) FROM school_personnel WHERE inactive=0 AND TRIM(COALESCE(position,""))<>"" AND NOT '.$educationWorkforcePositionSql.') non_teaching_total,
                (SELECT COUNT(*) FROM school_personnel WHERE inactive=0 AND
                    (LOWER(REPLACE(REPLACE(position,".",""),"-"," ")) LIKE "%administrative officer ii%"
                     OR LOWER(REPLACE(REPLACE(position,".",""),"-"," ")) LIKE "%ao ii%")) ao_ii_total,
                (SELECT COUNT(DISTINCT school_id) FROM school_personnel WHERE '.notPsdsSql().') personnel_schools'
        )->fetch();
        $internet = $pdo->query(
            'WITH ranked AS (
                SELECT school_id,MAX(CASE
                    WHEN LOWER(COALESCE(access_status,""))="connected" THEN 3
                    WHEN LOWER(COALESCE(access_status,""))="underserved" THEN 2
                    WHEN LOWER(COALESCE(access_status,""))="unserved" THEN 1
                    WHEN (min_speed_mbps>0 AND download_speed_mbps>0 AND download_speed_mbps<min_speed_mbps)
                      OR LOWER(COALESCE(signal_quality,"")) IN ("poor","weak","very poor","no signal")
                      OR LOWER(COALESCE(service_rating,"")) IN ("poor","bad","very poor") THEN 2
                    ELSE 3 END) access_rank
                FROM school_internet_connections GROUP BY school_id
             )
             SELECT SUM(CASE WHEN access_rank=3 THEN 1 ELSE 0 END) connected,
                    SUM(CASE WHEN access_rank=2 THEN 1 ELSE 0 END) underserved,
                    SUM(CASE WHEN access_rank IS NULL OR access_rank<=1 THEN 1 ELSE 0 END) unserved
             FROM schools s LEFT JOIN ranked r ON r.school_id=s.id'
        )->fetch();
        $inventoryMismatch = $pdo->query(
            'WITH checked AS (
                SELECT r.id,r.school_id,
                    CASE
                      WHEN LOWER(r.package_type) LIKE "%e-learning cart%" OR LOWER(r.package_type)="elc" THEN r.quantity*47
                      WHEN LOWER(r.package_type) LIKE "%laptop for teacher%" OR LOWER(r.package_type) LIKE "%l4t%" THEN r.quantity
                      WHEN LOWER(r.package_type) LIKE "%smart tv%" THEN r.quantity
                    END expected_items,
                    (SELECT COUNT(*) FROM receipt_assets a WHERE a.receipt_id=r.id) uploaded_items
                FROM receipts r
                WHERE LOWER(r.package_type) LIKE "%e-learning cart%" OR LOWER(r.package_type)="elc"
                   OR LOWER(r.package_type) LIKE "%laptop for teacher%" OR LOWER(r.package_type) LIKE "%l4t%"
                   OR LOWER(r.package_type) LIKE "%smart tv%"
             )
             SELECT COUNT(*) mismatch_records,COUNT(DISTINCT school_id) mismatch_schools
             FROM checked WHERE expected_items<>uploaded_items'
        )->fetch();
        $years = $pdo->query('SELECT program_year, COUNT(DISTINCT school_id) schools, SUM(quantity) packages FROM receipts WHERE program_year>=2015 GROUP BY program_year ORDER BY program_year')->fetchAll();
        $packageTypes = $pdo->query(
            'SELECT package_type,COUNT(DISTINCT school_id) recipient_schools,COUNT(*) receipt_entries
             FROM receipts WHERE program_year>=2015 GROUP BY package_type ORDER BY recipient_schools DESC,package_type LIMIT 8'
        )->fetchAll();
        $largestProjects = $pdo->query(
            'SELECT r.package_type,r.program_year,
                    COALESCE(SUM(r.quantity),0) units,
                    COUNT(DISTINCT r.school_id) recipient_schools,
                    COALESCE(SUM(asset_totals.recorded_value),0) recorded_value,
                    COALESCE(SUM(asset_totals.priced_assets),0) priced_assets
             FROM receipts r
             LEFT JOIN (
                SELECT receipt_id,
                       COALESCE(SUM(acquisition_cost),0) recorded_value,
                       SUM(CASE WHEN acquisition_cost IS NOT NULL THEN 1 ELSE 0 END) priced_assets
                FROM receipt_assets
                GROUP BY receipt_id
             ) asset_totals ON asset_totals.receipt_id=r.id
             WHERE r.program_year>=2015
             GROUP BY r.package_type,r.program_year
             ORDER BY units DESC,recipient_schools DESC,r.program_year DESC
             LIMIT 6'
        )->fetchAll();
        $recent = $pdo->query('SELECT r.*, s.school_name, s.school_id code, s.district, s.area FROM receipts r JOIN schools s ON s.id=r.school_id WHERE r.program_year>=2015 ORDER BY r.program_year DESC, r.date_received DESC, r.id DESC LIMIT 8')->fetchAll();
        $schoolTotals = array_map(fn($r) => (int) $r['schools'], $years);
        $maxSchools = $schoolTotals ? max(1,max($schoolTotals)) : 1;
        $typeTotals = array_map(fn($r) => (int) $r['recipient_schools'], $packageTypes);
        $maxTypeSchools = $typeTotals ? max($typeTotals) : 1;
        $packageColors = ['#0d4f2d','#1f8a50','#f5c242','#5bb37f','#b8860b','#2d6a4f','#95d5b2','#7a8a80'];
        $totalTypeEntries = array_sum(array_map(fn($r) => (int)$r['receipt_entries'], $packageTypes));
        $donutStops = [];
        $donutPosition = 0.0;
        foreach($packageTypes as $index => &$type) {
            $type['color'] = $packageColors[$index % count($packageColors)];
            $type['percentage'] = $totalTypeEntries ? ((int)$type['receipt_entries'] / $totalTypeEntries * 100) : 0;
            $start = $donutPosition;
            $donutPosition += $type['percentage'];
            $donutStops[] = $type['color'].' '.round($start,2).'% '.round($donutPosition,2).'%';
        }
        unset($type);
        $packageDonutGradient = $donutStops ? 'conic-gradient('.implode(',',$donutStops).')' : '#dfe7e9';
        $largestProjectUnits = array_map(static fn(array $project):int => (int)$project['units'], $largestProjects);
        $maxLargestProjectUnits = $largestProjectUnits ? max(1,max($largestProjectUnits)) : 1;
        $projectColors = ['#0d4f2d','#1f8a50','#f5c242','#5bb37f','#b8860b','#7a8a80'];
        $divisionDeviceRows = cachedDeviceRows($pdo, divisionDeviceTotalsSql());
        $divisionDeviceTotal = array_sum(array_map(static fn(array $row): int => (int)$row['total_devices'], $divisionDeviceRows));
        $divisionDeviceGroups = count($divisionDeviceRows);
        $divisionDeviceMax = $divisionDeviceRows ? max(1, max(array_map(static fn(array $row): int => (int)$row['total_devices'], $divisionDeviceRows))) : 1;
        $divisionDeviceValue = array_sum(array_map(static fn(array $row): float => (float)$row['total_value'], $divisionDeviceRows));    ?>
      <?php
        $completion = $pdo->query('SELECT COUNT(*) total, SUM(CASE WHEN inventory_uploaded_at IS NOT NULL THEN 1 ELSE 0 END) uploaded FROM schools')->fetch();
        $completionTotal = (int)$completion['total'];
        $completionUploaded = (int)$completion['uploaded'];
        $completionPercent = $completionTotal ? round(100 * $completionUploaded / $completionTotal, 1) : 0;
      ?>
      <section class="panel" aria-labelledby="inventory-completion-title">
        <div class="panel-head"><div><h2 id="inventory-completion-title">Inventory submission coverage</h2><p class="subtitle"><?= number_format($completionUploaded) ?> of <?= number_format($completionTotal) ?> schools have uploaded inventory workbooks.</p></div><strong><?= $completionTotal ? $completionPercent.'%' : 'No schools yet' ?></strong></div>
        <p class="muted"><?= number_format($completionTotal - $completionUploaded) ?> schools awaiting upload · Upload status does not indicate validation or approval.</p>
        <a class="btn secondary small" href="index.php?page=area-upload-progress">View progress by area</a>
      </section>
      <script defer src="assets/js/bklit-dashboard.js?v=<?= dcpAssetVersion(__DIR__.'/assets/js/bklit-dashboard.js') ?>"></script>
      <svg class="dashboard-icon-sprite" aria-hidden="true">
        <symbol id="dash-school" viewBox="0 0 24 24"><path d="M3 21h18M5 21V9l7-5 7 5v12M9 21v-5h6v5M8 11h2m4 0h2"/></symbol>
        <symbol id="dash-recipient" viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M3.5 20v-2.5A4.5 4.5 0 0 1 8 13h2a4.5 4.5 0 0 1 3.7 1.9M15 9l2 2 4-4M16 19l1.5 1.5L21 17"/></symbol>
        <symbol id="dash-package" viewBox="0 0 24 24"><path d="M4 7l8-4 8 4-8 4-8-4Zm0 0v10l8 4 8-4V7M12 11v10"/></symbol>
        <symbol id="dash-alert" viewBox="0 0 24 24"><path d="M12 3 2.8 20h18.4L12 3Z"/><path d="M12 9v5m0 3h.01"/></symbol>
        <symbol id="dash-sync" viewBox="0 0 24 24"><path d="M20 7h-6V1M4 17h6v6M19 11a7 7 0 0 0-11.8-5L4 10M5 13a7 7 0 0 0 11.8 5L20 14"/></symbol>
      </svg>
      <nav class="dashboard-jump-nav" aria-label="Dashboard sections">
        <a href="#dashboard-summary">Summary</a>
        <a href="#dashboard-coverage">Coverage</a>
        <a href="#dashboard-people">People &amp; Internet</a>
        <a href="#dashboard-inventory">Inventory</a>
        <a href="#dashboard-packages">Packages</a>
        <a href="#dashboard-activity">Recent Activity</a>
      </nav>
      <div class="dashboard-shell">
      <section class="cards dashboard-kpis" id="dashboard-summary">
        <div class="card"><span class="card-icon"><svg><use href="#dash-school"/></svg></span><span>Master School List</span><strong><?= number_format((int)$metrics['total_schools']) ?></strong><small>eligible schools</small></div>
        <div class="card"><span class="card-icon"><svg><use href="#dash-recipient"/></svg></span><span>Recipient Schools</span><strong><?= number_format((int)$metrics['recipient_schools']) ?></strong><small><?= $coverage ?>% coverage</small></div>
        <div class="card"><span class="card-icon"><svg><use href="#dash-package"/></svg></span><span>Packages Received</span><strong><?= number_format((int)$metrics['packages']) ?></strong><small>all years</small></div>
        <div class="card"><span class="card-icon"><svg><use href="#dash-alert"/></svg></span><span>Open Monitoring Items</span><strong><?= number_format((int)$metrics['open_items']) ?></strong><small>requiring attention</small></div>
        <a class="card card-link" href="index.php?page=inventory-mismatches"><span class="card-icon"><svg><use href="#dash-sync"/></svg></span><span>Package / Item Mismatches</span><strong><?= number_format((int)$inventoryMismatch['mismatch_schools']) ?></strong><small><?= number_format((int)$inventoryMismatch['mismatch_records']) ?> package records need reconciliation · View list</small></a>
      </section>
      <section class="panel dashboard-snapshot-panel dashboard-personnel" id="dashboard-people">
        <div class="panel-head"><div><h2>Division personnel snapshot</h2><p class="subtitle">Teaching personnel is counted two ways: the total each school reported, and the names found in uploaded inventory files.</p></div></div>
        <div class="cards">
          <a class="card card-link" href="index.php?page=personnel-directory&amp;type=all"><span>All personnel</span><strong><?= number_format((int)$workforce['personnel_total']) ?></strong><small><?= number_format((int)$workforce['active_personnel_total']) ?> active individual records from <?= number_format((int)$workforce['personnel_schools']) ?> schools · View master list</small></a>
          <a class="card card-link" href="index.php?page=personnel-directory&type=teaching"><span>Teaching personnel (school totals)</span><strong><?= number_format((int)$workforce['teaching_total']) ?></strong><small>aggregate teacher totals from <?= number_format((int)$workforce['teaching_schools']) ?> schools<?= $workforce['teaching_updated']?' · updated '.e(date('M j, Y',strtotime($workforce['teaching_updated']))):'' ?> · View school totals</small></a>
          <a class="card card-link" href="index.php?page=personnel-directory&type=teachers&amp;inventory=uploaded"><span>Teaching personnel (named)</span><strong><?= number_format((int)$workforce['inventory_teaching_total']) ?></strong><small>active named Teaching records from <?= number_format((int)$workforce['inventory_teaching_schools']) ?> schools with inventory uploads · View personnel</small></a>
          <a class="card card-link" href="index.php?page=personnel-directory&type=non-teaching"><span>Non-Teaching Personnel</span><strong><?= number_format((int)$workforce['non_teaching_total']) ?></strong><small>active records from <?= number_format((int)$workforce['personnel_schools']) ?> schools with personnel data · View list</small></a>
          <a class="card card-link" href="index.php?page=personnel-directory&type=ao-ii"><span>Administrative Officer II</span><strong><?= number_format((int)$workforce['ao_ii_total']) ?></strong><small>active AO II records, included in non-teaching total · View list</small></a>
        </div>
      </section>
      <section class="panel dashboard-snapshot-panel dashboard-connectivity">
        <div class="panel-head"><div><h2>School internet access</h2><p class="subtitle">Connectivity status based on uploaded ISP accounts, speed tests, signal quality, and service ratings.</p></div><a class="btn secondary" href="index.php?page=internet-map">Open Internet Map</a></div>
        <div class="cards">
          <a class="card card-link" href="index.php?page=connectivity-directory&status=connected"><span>Connected Schools</span><strong><?= number_format((int)$internet['connected']) ?></strong><small>connection recorded without an underserved indicator · View list</small></a>
          <a class="card card-link" href="index.php?page=connectivity-directory&status=underserved"><span>Underserved Schools</span><strong><?= number_format((int)$internet['underserved']) ?></strong><small>slow, weak, or poorly rated connection · View list</small></a>
          <a class="card card-link" href="index.php?page=connectivity-directory&status=unserved"><span>Unserved / No Record</span><strong><?= number_format((int)$internet['unserved']) ?></strong><small>no active ISP connection currently recorded · View list</small></a>
        </div>
      </section>
      <div class="grid-2 dashboard-coverage" id="dashboard-coverage">
        <section class="panel">
          <div class="panel-head"><h2>Recipient schools by year</h2><a class="muted" href="index.php?page=reports">Full report</a></div>
          <?php if (!$years): ?><div class="empty">No receipt records yet. Start by recording a DCP package.</div>
          <?php else: ?><div class="year-bar-chart" role="img" aria-label="Recipient schools by year">
            <?php foreach ($years as $index=>$row): $barHeight=max(5,round($row['schools']/$maxSchools*100)); ?>
              <div class="year-bar-column" title="<?= e(packageYear($row['program_year'])) ?>: <?= number_format((int)$row['schools']) ?> recipient schools; <?= number_format((int)$row['packages']) ?> recorded package quantity">
                <strong><?= number_format((int)$row['schools']) ?></strong>
                <div class="year-bar-rail"><div class="year-bar" style="--bar-height:<?= $barHeight ?>%;--bar-index:<?= $index ?>"></div></div>
                <span><?= e(packageYear($row['program_year'])) ?></span>
              </div>
            <?php endforeach; ?>
          </div><div class="chart-caption"><span></span>Unique recipient schools per program year</div><?php endif; ?>
        </section>
        <section class="panel">
          <div class="panel-head"><h2>Coverage snapshot</h2></div>
          <div class="donut-layout">
            <div class="donut-chart" style="--coverage:<?= $coverage ?>"><div class="donut-value"><strong><?= $coverage ?>%</strong><span>overall coverage</span></div></div>
            <div>
              <div class="legend-item"><span class="legend-label"><span class="legend-dot"></span>Recipient schools</span><strong><?= number_format((int)$metrics['recipient_schools']) ?></strong></div>
              <div class="legend-item"><span class="legend-label"><span class="legend-dot uncovered"></span>No receipt recorded</span><strong><?= number_format((int)$metrics['total_schools']-(int)$metrics['recipient_schools']) ?></strong></div>
              <div class="legend-item"><span>Total school registry</span><strong><?= number_format((int)$metrics['total_schools']) ?></strong></div>
            </div>
          </div>
        </section>
      </div>
      <section class="panel program-footprint dashboard-projects" id="dashboard-packages">
        <div class="panel-head">
          <div><h2>Largest projects</h2><p class="subtitle">Top package programs by recorded quantity. Values use acquisition costs from linked serialized assets.</p></div>
          <a class="muted" href="index.php?page=package-recipients">View all recipients</a>
        </div>
        <?php if(!$largestProjects): ?><div class="empty">No package programs recorded yet.</div><?php else: ?>
          <div class="program-footprint-list">
            <?php foreach($largestProjects as $projectIndex=>$project):
              $projectName=trim((string)$project['package_type']);
              $projectYear=(int)$project['program_year'];
              $projectLabel=preg_match('/\\b'.preg_quote((string)$projectYear,'/').'\\b/',$projectName) ? $projectName : $projectName.' '.$projectYear;
              $projectWidth=max(1.5,round((int)$project['units']/$maxLargestProjectUnits*100,1));
              $projectColor=$projectColors[$projectIndex%count($projectColors)];
            ?>
              <a class="program-footprint-row" href="index.php?page=package-recipients&amp;package=<?= urlencode($projectName) ?>&amp;year=<?= $projectYear ?>" aria-label="View <?= e($projectLabel) ?> recipient schools">
                <span class="program-footprint-label"><strong><?= e($projectLabel) ?></strong><small><?= number_format((int)$project['units']) ?> units &middot; <?= number_format((int)$project['recipient_schools']) ?> schools</small></span>
                <span class="program-footprint-track"><span class="program-footprint-bar" style="--project-width:<?= $projectWidth ?>%;--project-color:<?= e($projectColor) ?>"></span></span>
                <span class="program-footprint-value"><?php if((int)$project['priced_assets']>0): ?><strong>&#8369;<?= number_format((float)$project['recorded_value'],2) ?></strong><small>recorded asset value</small><?php else: ?><strong>&mdash;</strong><small>value not recorded</small><?php endif; ?></span>
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>
      <section class="panel program-footprint dashboard-devices" id="dashboard-inventory">
        <div class="panel-head">
          <div><h2>Division device totals</h2><p class="subtitle">Total number per device type across the whole Division of Leyte.</p></div>
          <a class="btn secondary small" href="index.php?action=export_division_device_totals"><span class="button-icon-symbol" aria-hidden="true">download</span>Generate Report</a>
        </div>
        <div class="summary-strip">
          <span class="summary-chip"><strong><?= number_format($divisionDeviceTotal) ?></strong> total recorded devices</span>
          <span class="summary-chip"><strong><?= number_format($divisionDeviceGroups) ?></strong> device groups</span>
          <span class="summary-chip"><strong>₱<?= number_format($divisionDeviceValue,2) ?></strong> recorded acquisition value</span>
        </div>
        <?php if(!$divisionDeviceRows): ?><div class="empty">No serialized devices recorded yet.</div><?php else: ?>
          <div class="program-footprint-list">
            <?php foreach(array_slice($divisionDeviceRows,0,12) as $deviceIndex=>$deviceRow):
              $deviceWidth=max(1.5,round((int)$deviceRow['total_devices']/$divisionDeviceMax*100,1));
              $deviceColor=$projectColors[$deviceIndex%count($projectColors)];
            ?>
              <a class="program-footprint-row" href="index.php?page=division-devices&amp;device=<?= urlencode($deviceRow['device_type']) ?>" aria-label="View schools with <?= e($deviceRow['device_type']) ?>">
                <span class="program-footprint-label"><strong><?= e($deviceRow['device_type']) ?></strong><small><?= number_format((int)$deviceRow['school_count']) ?> school<?= (int)$deviceRow['school_count']===1?'':'s' ?> · <?= number_format((int)$deviceRow['serviceable_devices']) ?> serviceable · <?= number_format((int)$deviceRow['attention_devices']) ?> need attention</small></span>
                <span class="program-footprint-track"><span class="program-footprint-bar" style="--project-width:<?= $deviceWidth ?>%;--project-color:<?= e($deviceColor) ?>"></span></span>
                <span class="program-footprint-value"><strong><?= number_format((int)$deviceRow['total_devices']) ?></strong><small>devices · View schools</small></span>
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>
      <section class="panel dashboard-package-mix">
        <div class="panel-head"><h2>Package type distribution</h2><span class="muted">Receipt records and unique schools</span></div>
        <?php if(!$packageTypes): ?><div class="empty">No package types recorded yet.</div><?php else: ?>
          <div class="package-chart-grid">
            <div class="package-donut-block">
              <div class="donut-chart package-mix" style="--donut-gradient:<?= e($packageDonutGradient) ?>"><div class="donut-value"><strong><?= number_format($totalTypeEntries) ?></strong><span>receipt records</span></div></div>
              <div>
                <?php foreach($packageTypes as $type): ?><div class="legend-item"><span class="legend-label"><span class="legend-dot" style="background:<?= e($type['color']) ?>"></span><?= e($type['package_type']) ?></span><strong><?= round($type['percentage']) ?>%</strong></div><?php endforeach; ?>
              </div>
            </div>
            <div>
              <?php foreach($packageTypes as $type): ?><div class="bar-row package-type"><span><a class="school-name" href="index.php?page=package-recipients&amp;package=<?= urlencode($type['package_type']) ?>"><?= e($type['package_type']) ?></a></span><div class="bar-track"><div class="bar-fill" style="width:<?= round($type['recipient_schools']/$maxTypeSchools*100) ?>%"></div></div><strong><?= number_format((int)$type['recipient_schools']) ?></strong></div><?php endforeach; ?>
            </div>
          </div>
        <?php endif; ?>
      </section>
      <section class="panel dashboard-latest" id="dashboard-activity">
        <div class="panel-head"><h2>Latest ledger entries</h2><a class="muted" href="index.php?page=ledger">View ledger</a></div>
        <div class="table-wrap"><table><thead><tr><th>Date</th><th>School</th><th>Year</th><th>Package</th><th>Qty</th><th>Status</th></tr></thead><tbody>
        <?php if (!$recent): ?><tr><td colspan="6" class="empty">No entries yet.</td></tr><?php else: foreach ($recent as $row): ?>
          <tr><td><?= e(packageDate($row['date_received'])) ?></td><td><a class="school-name" href="index.php?page=school-profile&id=<?= $row['school_id'] ?>"><?= e($row['school_name']) ?></a><div class="muted"><?= e($row['code'].' · '.$row['district'].($row['area'] !== '' ? ' · Area '.$row['area'] : '')) ?></div></td><td><?= e(packageYear($row['program_year'])) ?></td><td><?= e($row['package_type']) ?></td><td><?= number_format((int)$row['quantity']) ?></td><td><span class="badge <?= statusClass($row['status']) ?>"><?= e($row['status']) ?></span></td></tr>
        <?php endforeach; endif; ?></tbody></table></div>
      </section>

      </div>

    <?php elseif ($page === 'schools'):
        $q = trim((string)($_GET['q'] ?? '')); $district = trim((string)($_GET['district'] ?? '')); $area = trim((string)($_GET['area'] ?? '')); $coverageFilter = $_GET['coverage'] ?? ''; $inventoryFilter=$_GET['inventory_upload']??'';$schoolLevel=trim((string)($_GET['level']??''));$schoolOffering=trim((string)($_GET['offering']??''));
        $schoolsReturnUrl=currentAdminUrl();
        $pageSizeOptions = [10, 20, 30, 50, 100];
        $pageSize = (int)($_GET['per_page'] ?? 20);
        if (!in_array($pageSize, $pageSizeOptions, true)) { $pageSize = 20; }
        $sortKey = trim((string)($_GET['sort'] ?? 'school_name'));
        $sortDirection = strtolower(trim((string)($_GET['direction'] ?? 'asc'))) === 'desc' ? 'DESC' : 'ASC';
        $schoolSortColumns = ['school_name'=>'s.school_name','school_id'=>'s.school_id','level'=>'s.school_level','district'=>'s.district','area'=>'s.area','inventory'=>'s.inventory_uploaded_at','teachers'=>'s.teacher_count','receipts'=>'receipt_count','packages'=>'package_count','latest_year'=>'latest_year'];
        if (!isset($schoolSortColumns[$sortKey])) { $sortKey = 'school_name'; }
        $schoolOrderSql = $schoolSortColumns[$sortKey].' '.$sortDirection.', s.school_name ASC';
        $pageNo = max(1, (int)($_GET['p'] ?? 1));
        $perPage = $pageSize;
        $where = []; $params = [];
        if ($q !== '') { $where[]='(s.school_name LIKE ? OR s.school_id LIKE ? OR s.district LIKE ?)'; $params[]="%$q%"; $params[]="%$q%"; $params[]="%$q%"; }
        if ($district !== '') { $where[]='s.district = ?'; $params[]=$district; }
        if ($area !== '') { $where[]='s.area = ?'; $params[]=$area; }
        if (in_array($schoolLevel,['Elementary','Secondary'],true)) { $where[]='s.school_level = ?'; $params[]=$schoolLevel; }
        if ($schoolOffering !== '') { $where[]='s.curricular_offering = ?'; $params[]=$schoolOffering; }
        if ($coverageFilter === 'received') { $where[]='EXISTS (SELECT 1 FROM receipts r2 WHERE r2.school_id=s.id)'; }
        if ($coverageFilter === 'not-received') { $where[]='NOT EXISTS (SELECT 1 FROM receipts r2 WHERE r2.school_id=s.id)'; }
        if ($inventoryFilter === 'uploaded') { $where[]='s.inventory_uploaded_at IS NOT NULL'; }
        if ($inventoryFilter === 'not-uploaded') { $where[]='s.inventory_uploaded_at IS NULL'; }
        $whereSql = $where ? ' WHERE '.implode(' AND ', $where) : '';
        $countStmt=$pdo->prepare('SELECT COUNT(*) FROM schools s'.$whereSql); $countStmt->execute($params); $total=(int)$countStmt->fetchColumn();
        if ($district !== '') { $pageNo = 1; $perPage = max(1, $total); }
        $pages=max(1,(int)ceil($total/$perPage));
        $pageNo=min($pageNo,$pages); $offset=($pageNo-1)*$perPage;
        $stmt=$pdo->prepare('SELECT s.*, COUNT(r.id) receipt_count, COALESCE(SUM(r.quantity),0) package_count, MAX(r.program_year) latest_year FROM schools s LEFT JOIN receipts r ON r.school_id=s.id'.$whereSql.' GROUP BY s.id ORDER BY '.$schoolOrderSql.' LIMIT '.$perPage.' OFFSET '.$offset); $stmt->execute($params); $schools=$stmt->fetchAll();
        $districts=$pdo->query('SELECT DISTINCT district FROM schools ORDER BY district')->fetchAll(PDO::FETCH_COLUMN);
        $areas=$pdo->query('SELECT DISTINCT area FROM schools WHERE area <> "" ORDER BY (area+0), area')->fetchAll(PDO::FETCH_COLUMN);
        $schoolOfferings=$pdo->query('SELECT DISTINCT curricular_offering FROM schools WHERE school_level="Secondary" AND curricular_offering<>"" ORDER BY curricular_offering')->fetchAll(PDO::FETCH_COLUMN);
        $inventoryUploaded=(int)$pdo->query('SELECT COUNT(*) FROM schools WHERE inventory_uploaded_at IS NOT NULL')->fetchColumn();
        $inventoryNotUploaded=(int)$pdo->query('SELECT COUNT(*) FROM schools WHERE inventory_uploaded_at IS NULL')->fetchColumn();
        $schoolSortLink = static function(string $key, string $label) use ($sortKey, $sortDirection): string {
            $active = $sortKey === $key;
            $nextDirection = $active && $sortDirection === 'ASC' ? 'desc' : 'asc';
            $url = '?'.http_build_query(array_merge($_GET, ['page'=>'schools','sort'=>$key,'direction'=>$nextDirection,'p'=>1]));
            $icon = !$active ? 'unfold_more' : ($sortDirection === 'ASC' ? 'arrow_upward' : 'arrow_downward');
            $class = 'table-sort-link'.($active ? ' active' : '');
            $state = $active ? ($sortDirection === 'ASC' ? ', ascending' : ', descending') : '';
            return '<a class="'.$class.'" href="'.e($url).'" aria-label="Sort by '.e($label).$state.'">'.e($label).'<span class="button-icon-symbol" aria-hidden="true">'.$icon.'</span></a>';
        };
    ?>
      <section class="panel">
        <form class="filters" method="get"><input type="hidden" name="page" value="schools"><input name="q" value="<?= e($q) ?>" placeholder="Search school name, ID, or district">
          <select name="district"><option value="">All districts</option><?php foreach($districts as $d): ?><option <?= $district===$d?'selected':'' ?> value="<?= e($d) ?>"><?= e($d) ?></option><?php endforeach; ?></select>
          <select name="area"><option value="">All areas</option><?php foreach($areas as $a): ?><option <?= $area===$a?'selected':'' ?> value="<?= e($a) ?>">Area <?= e($a) ?></option><?php endforeach; ?></select>
          <select name="coverage"><option value="">Any receipt status</option><option value="received" <?= $coverageFilter==='received'?'selected':'' ?>>Has received DCP</option><option value="not-received" <?= $coverageFilter==='not-received'?'selected':'' ?>>No DCP record</option></select>
          
          <select name="level"><option value="">Elementary &amp; Secondary</option><option value="Elementary" <?= $schoolLevel==='Elementary'?'selected':'' ?>>Elementary</option><option value="Secondary" <?= $schoolLevel==='Secondary'?'selected':'' ?>>Secondary</option></select>
          <select name="offering"><option value="">All secondary offerings</option><?php foreach($schoolOfferings as $offering): ?><option value="<?= e($offering) ?>" <?= $schoolOffering===$offering?'selected':'' ?>><?= e($offering) ?></option><?php endforeach; ?></select>
          <button class="btn" type="submit">Apply</button><a class="btn secondary" href="index.php?page=schools">Reset</a>
        </form>
        <div class="actions" style="margin-bottom:14px"><a class="btn" href="?<?= e(http_build_query(array_merge($_GET,['action'=>'export_school_list','page'=>null,'p'=>null]))) ?>"><span class="button-icon-symbol" aria-hidden="true">download</span>Download Excel</a><span class="muted">All <?= number_format($total) ?> matching schools.</span></div>
        
        <div class="table-wrap"><table><thead><tr><th data-no-sort><?= $schoolSortLink('school_id','School ID') ?></th><th data-no-sort><?= $schoolSortLink('school_name','School') ?></th><th data-no-sort><?= $schoolSortLink('level','Level / Offering') ?></th><th data-no-sort><?= $schoolSortLink('area','Area') ?></th><th data-no-sort><?= $schoolSortLink('district','District') ?></th><th data-no-sort><?= $schoolSortLink('teachers','Teachers') ?></th><th data-no-sort><?= $schoolSortLink('receipts','Receipts') ?></th><th data-no-sort><?= $schoolSortLink('packages','Total Packages') ?></th><th data-no-sort><?= $schoolSortLink('latest_year','Latest Year') ?></th><th data-no-sort>Action</th></tr></thead><tbody>
        <?php foreach($schools as $school): ?><tr><td><span class="school-id-copy"><span><?= e($school['school_id']) ?></span><button class="school-id-copy-button" type="button" data-school-copy="<?= e($school['school_id']) ?>" onclick="(async()=>{const value=this.dataset.schoolCopy;if(!value)return;try{if(navigator.clipboard&amp;&amp;window.isSecureContext){await navigator.clipboard.writeText(value);}else{const input=document.createElement('textarea');input.value=value;input.style.position='fixed';input.style.opacity='0';document.body.appendChild(input);input.select();document.execCommand('copy');input.remove();}const original=this.innerHTML;this.classList.add('copied');this.innerHTML='&lt;span class=&quot;button-icon-symbol&quot; aria-hidden=&quot;true&quot;&gt;check&lt;/span&gt;';setTimeout(()=>{this.classList.remove('copied');this.innerHTML=original;},1600);}catch(error){window.prompt('Copy the School ID:',value);}})()" title="Copy School ID" aria-label="Copy School ID <?= e($school['school_id']) ?>"><span class="button-icon-symbol" aria-hidden="true">content_copy</span></button></span></td><td><a class="school-name" href="index.php?page=school-profile&id=<?= $school['id'] ?>"><?= e($school['school_name']) ?></a></td><td><strong><?= $school['school_level']==='Secondary'?'Secondary / High School':e($school['school_level']) ?></strong><div class="muted"><?= e($school['curricular_offering']) ?></div></td><td><?= $school['area'] !== '' ? 'Area '.e($school['area']) : '—' ?></td><td><?= e($school['district']) ?></td><td><?= $school['teacher_count'] !== null ? number_format((int)$school['teacher_count']) : '—' ?><?php if($school['teacher_count_updated_at']): ?><div class="muted"><?= e(date('M j, Y', strtotime($school['teacher_count_updated_at']))) ?></div><?php endif; ?></td><td><?= number_format((int)$school['receipt_count']) ?></td><td><?= number_format((int)$school['package_count']) ?></td><td><?= $school['latest_year'] !== null ? e(packageYear($school['latest_year'])) : '—' ?></td><td><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=school-form&id='.(int)$school['id'],$schoolsReturnUrl)) ?>">Edit Profile</a></td></tr><?php endforeach; ?>
        <?php if(!$schools): ?><tr><td colspan="10" class="empty">No schools match the selected filters.</td></tr><?php endif; ?></tbody></table></div>
        <div class="pagination modern-pagination">
          <div class="pagination-summary"><span>Showing <?= $total?number_format($offset+1):0 ?>–<?= number_format(min($offset+$perPage,$total)) ?> of <?= number_format($total) ?> schools</span><?php if($district===''): ?><label>Rows:<select aria-label="Rows per page" onchange="if(this.value){window.location.href=this.value}"><?php foreach($pageSizeOptions as $size): ?><option value="?<?= e(http_build_query(array_merge($_GET,['per_page'=>$size,'p'=>1]))) ?>" <?= $pageSize===$size?'selected':'' ?>><?= $size ?></option><?php endforeach; ?></select></label><?php else: ?><span class="pagination-all-label">All district schools</span><?php endif; ?></div>
          <?php if($pages>1): ?><nav class="pagination-pages" aria-label="School Registry pages">
            <a class="pagination-arrow <?= $pageNo<=1?'disabled':'' ?>" <?= $pageNo>1?'href="?'.e(http_build_query(array_merge($_GET,['p'=>$pageNo-1]))).'"':'aria-disabled="true"' ?>><span class="button-icon-symbol" aria-hidden="true">chevron_left</span><span class="sr-only">Previous page</span></a>
            <?php foreach(paginationSequence($pageNo,$pages) as $pageItem): ?><?php if($pageItem==='ellipsis'): ?><span class="pagination-ellipsis">…</span><?php else: ?><a class="pagination-page <?= $pageItem===$pageNo?'active':'' ?>" href="?<?= e(http_build_query(array_merge($_GET,['p'=>$pageItem]))) ?>" <?= $pageItem===$pageNo?'aria-current="page"':'' ?>><?= $pageItem ?></a><?php endif; ?><?php endforeach; ?>
            <a class="pagination-arrow <?= $pageNo>=$pages?'disabled':'' ?>" <?= $pageNo<$pages?'href="?'.e(http_build_query(array_merge($_GET,['p'=>$pageNo+1]))).'"':'aria-disabled="true"' ?>><span class="button-icon-symbol" aria-hidden="true">chevron_right</span><span class="sr-only">Next page</span></a>
          </nav><?php endif; ?>
        </div>
      </section>

    <?php elseif ($page === 'scheduler'):
        schedulerEnsureSchema($pdo);
        require __DIR__ . '/pages/scheduler.php';
    elseif ($page === 'leadership-directory'):
        require __DIR__ . '/pages/leadership-directory.php';
    elseif ($page === 'school-map'):
        require __DIR__ . '/pages/school-map.php';
    elseif ($page === 'internet-map'):
        require __DIR__ . '/pages/internet-map.php';
    elseif ($page === 'schools-by-district'):
        require __DIR__ . '/pages/schools-by-district.php';
    elseif ($page === 'districts-by-area'):
        require __DIR__ . '/pages/districts-current-supervisors.php';

    elseif ($page === 'school-form'):
        require __DIR__ . '/pages/school-form.php';
    ?>

    <?php elseif ($page === 'monitoring'):
        $view = ($_GET['view'] ?? 'matrix') === 'year' ? 'year' : 'matrix';
        $q = trim((string)($_GET['q'] ?? ''));
        $area = trim((string)($_GET['area'] ?? ''));
        $district = trim((string)($_GET['district'] ?? ''));
        $coverage = trim((string)($_GET['coverage'] ?? ''));
        $inventoryUpload = trim((string)($_GET['inventory_upload'] ?? ''));
        $latestRecordedYear = (int)($pdo->query('SELECT MAX(program_year) FROM receipts r WHERE program_year >= 2015 AND '.dcpPackageSql('r.package_type'))->fetchColumn() ?: date('Y'));
        $selectedYear = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT) ?: $latestRecordedYear;
        if ($selectedYear < 2015 || $selectedYear > (int)date('Y')) { $selectedYear = (int)date('Y'); }
        $pageSizeOptions = [10, 20, 30, 50, 100];
        $pageSize = (int)($_GET['per_page'] ?? 20);
        if (!in_array($pageSize, $pageSizeOptions, true)) { $pageSize = 20; }
        $sortKey = trim((string)($_GET['sort'] ?? 'area'));
        $sortDirection = strtolower(trim((string)($_GET['direction'] ?? 'asc'))) === 'desc' ? 'DESC' : 'ASC';
        $monitorSortColumns = ['school_name'=>'s.school_name','school_id'=>'s.school_id','district'=>'s.district','area'=>'s.area'];
        if (!isset($monitorSortColumns[$sortKey])) { $sortKey = 'area'; }
        $monitorOrderSql = $monitorSortColumns[$sortKey].' '.$sortDirection.', s.district ASC, s.school_name ASC';
        $pageNo = max(1, (int)($_GET['p'] ?? 1));
        $perPage = $pageSize;
        $where = [];
        $params = [];
        $dcpCoverageSql = dcpPackageSql('rc.package_type');
        if ($q !== '') { $where[] = '(s.school_name LIKE ? OR s.school_id LIKE ?)'; $params[] = "%$q%"; $params[] = "%$q%"; }
        if ($area !== '') { $where[] = 's.area = ?'; $params[] = $area; }
        if ($district !== '') { $where[] = 's.district = ?'; $params[] = $district; }
        if ($coverage === 'received') { $where[] = 'EXISTS (SELECT 1 FROM receipts rc WHERE rc.school_id=s.id AND rc.program_year>=2015 AND '.$dcpCoverageSql.')'; }
        if ($coverage === 'not-received') { $where[] = 'NOT EXISTS (SELECT 1 FROM receipts rc WHERE rc.school_id=s.id AND rc.program_year>=2015 AND '.$dcpCoverageSql.')'; }
        if ($inventoryUpload === 'uploaded') { $where[] = 's.inventory_uploaded_at IS NOT NULL'; }
        if ($inventoryUpload === 'not-uploaded') { $where[] = 's.inventory_uploaded_at IS NULL'; }
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM schools s' . $whereSql);
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();
        if ($district !== '') { $pageNo = 1; $perPage = max(1, $total); }
        $pages = max(1, (int)ceil($total / $perPage));
        $pageNo = min($pageNo, $pages);
        $offset = ($pageNo - 1) * $perPage;
        $areas = $pdo->query('SELECT DISTINCT area FROM schools WHERE area <> "" ORDER BY (area+0), area')->fetchAll(PDO::FETCH_COLUMN);
        $districts = $pdo->query('SELECT DISTINCT district FROM schools ORDER BY district')->fetchAll(PDO::FETCH_COLUMN);
        $years = range(2015, (int)date('Y'));
    ?>
      <div class="tabs">
        <a class="<?= $view === 'matrix' ? 'active' : '' ?>" href="?<?= e(http_build_query(array_merge($_GET, ['page'=>'monitoring','view'=>'matrix','p'=>1]))) ?>">All years</a>
        <a class="<?= $view === 'year' ? 'active' : '' ?>" href="?<?= e(http_build_query(array_merge($_GET, ['page'=>'monitoring','view'=>'year','p'=>1]))) ?>">One year in detail</a>
      </div>
      <section class="panel">
        <div class="panel-head">
          <h2><?= $view === 'matrix' ? 'DCP school coverage from 2015 onward' : 'DCP packages by selected year' ?></h2>
          <a class="btn" href="?<?= e(http_build_query(array_merge($_GET, ['action'=>'export_monitoring','page'=>null,'p'=>null]))) ?>"><span class="button-icon-symbol" aria-hidden="true">download</span>Download Excel</a>
        </div>
        <form class="filters" method="get">
          <input type="hidden" name="page" value="monitoring"><input type="hidden" name="view" value="<?= e($view) ?>">
          <input name="q" value="<?= e($q) ?>" placeholder="Search school name or ID">
          <?php if ($view === 'year'): ?><select name="year"><?php foreach(array_reverse($years) as $y): ?><option value="<?= $y ?>" <?= $selectedYear===$y?'selected':'' ?>>School Year <?= $y ?></option><?php endforeach; ?></select><?php endif; ?>
          <select name="area"><option value="">All areas</option><?php foreach($areas as $a): ?><option value="<?= e($a) ?>" <?= $area===$a?'selected':'' ?>>Area <?= e($a) ?></option><?php endforeach; ?></select>
          <select name="district"><option value="">All districts</option><?php foreach($districts as $d): ?><option value="<?= e($d) ?>" <?= $district===$d?'selected':'' ?>><?= e($d) ?></option><?php endforeach; ?></select>
          <select name="coverage"><option value="">All DCP coverage</option><option value="not-received" <?= $coverage==='not-received'?'selected':'' ?>>No DCP received since 2015</option><option value="received" <?= $coverage==='received'?'selected':'' ?>>Has received DCP since 2015</option></select>
          
          <select name="sort" aria-label="Sort schools by" title="Sort schools by"><option value="area" <?= $sortKey==='area'?'selected':'' ?>>Sort: Area</option><option value="district" <?= $sortKey==='district'?'selected':'' ?>>Sort: District</option><option value="school_name" <?= $sortKey==='school_name'?'selected':'' ?>>Sort: School name</option><option value="school_id" <?= $sortKey==='school_id'?'selected':'' ?>>Sort: School ID</option></select>
          <select name="direction" aria-label="Sort direction" title="Sort direction"><option value="asc" <?= $sortDirection==='ASC'?'selected':'' ?>>Ascending</option><option value="desc" <?= $sortDirection==='DESC'?'selected':'' ?>>Descending</option></select>
          <button class="btn" type="submit">Apply Filters</button>
          <a class="btn secondary" href="index.php?page=monitoring&view=<?= e($view) ?>">Reset</a>
        </form>

        <?php if ($view === 'year'):
          $yearWhere = $where;
          $yearParams = $params;
          $yearWhere[] = dcpPackageSql('r.package_type');
          $yearWhere[] = 'r.program_year = ?';
          $yearParams[] = $selectedYear;
          $recipientSql = 'SELECT COUNT(DISTINCT s.id) FROM schools s JOIN receipts r ON r.school_id=s.id WHERE ' . implode(' AND ', $yearWhere);
          $recipientStmt = $pdo->prepare($recipientSql); $recipientStmt->execute($yearParams); $recipientCount = (int)$recipientStmt->fetchColumn();
          $sql = 'SELECT s.id,s.school_id,s.school_name,s.area,s.district,s.inventory_uploaded_at,s.inventory_source_file,
                         COUNT(r.id) receipt_count,COALESCE(SUM(r.quantity),0) package_count
                  FROM schools s LEFT JOIN receipts r ON r.school_id=s.id AND r.program_year=?
                         AND ' . dcpPackageSql('r.package_type') . '
                  ' . $whereSql . ' GROUP BY s.id ORDER BY '.$monitorOrderSql.' LIMIT '.$perPage.' OFFSET '.$offset;
          $stmt = $pdo->prepare($sql); $stmt->execute(array_merge([$selectedYear], $params)); $schoolRows = $stmt->fetchAll();
          $detailStmt = $pdo->prepare('SELECT package_type,quantity,status,date_received FROM receipts r WHERE school_id=? AND program_year=? AND '.dcpPackageSql('r.package_type').' ORDER BY package_type,id');
        ?>
          <div class="summary-strip">
            <span class="summary-chip"><strong><?= number_format($recipientCount) ?></strong> recipient schools in <?= $selectedYear ?></span>
            <span class="summary-chip"><strong><?= number_format(max(0,$total-$recipientCount)) ?></strong> without a receipt in <?= $selectedYear ?></span>
          </div>
          <div class="table-wrap"><table><thead><tr><th>Received?</th><th>School</th><th>Area / District</th><th>DCP packages received in <?= $selectedYear ?></th><th>Total Qty</th></tr></thead><tbody>
          <?php foreach($schoolRows as $school):
            $detailStmt->execute([$school['id'],$selectedYear]); $details=$detailStmt->fetchAll(); ?>
            <tr>
              <td><input class="receipt-check" type="checkbox" disabled <?= $details?'checked':'' ?> aria-label="<?= $details?'Received DCP package':'No DCP package received' ?>"></td>
              <td><a class="school-name" href="index.php?page=school-profile&id=<?= $school['id'] ?>"><?= e($school['school_name']) ?></a><div class="muted"><?= e($school['school_id']) ?></div></td>
              
              <td><?= $school['area']!==''?'Area '.e($school['area']):'—' ?><div class="muted"><?= e($school['district']) ?></div></td>
              <td><?php if($details): ?><div class="package-list"><?php foreach($details as $detail): ?><div class="package-item"><strong><?= e($detail['package_type']) ?></strong> × <?= number_format((int)$detail['quantity']) ?><div class="muted"><?= e($detail['status']) ?><?= packageDate($detail['date_received'])!=='Not recorded'?' · '.e($detail['date_received']):'' ?></div></div><?php endforeach; ?></div><?php else: ?><span class="muted">No DCP package recorded for this year</span><?php endif; ?></td>
              <td><strong><?= number_format((int)$school['package_count']) ?></strong></td>
            </tr>
          <?php endforeach; ?><?php if(!$schoolRows): ?><tr><td colspan="5" class="empty">No schools match the selected filters.</td></tr><?php endif; ?></tbody></table></div>
        <?php else:
          $sql = 'SELECT s.id,s.school_id,s.school_name,s.area,s.district,s.inventory_uploaded_at,s.inventory_source_file FROM schools s'.$whereSql.' ORDER BY '.$monitorOrderSql.' LIMIT '.$perPage.' OFFSET '.$offset;
          $stmt=$pdo->prepare($sql);$stmt->execute($params);$schoolRows=$stmt->fetchAll();
          $coverageStmt=$pdo->prepare('SELECT program_year,COUNT(*) entries,SUM(quantity) packages FROM receipts r WHERE school_id=? AND program_year>=2015 AND '.dcpPackageSql('r.package_type').' GROUP BY program_year');
        ?>
          <div class="summary-strip"><span class="summary-chip">✓ means the school received at least one DCP package that year.</span></div>
          <div class="table-wrap"><table class="matrix"><thead><tr><th>Area</th><th>District</th><th>School ID</th><th>School Name</th><?php foreach($years as $y): ?><th><?= $y ?></th><?php endforeach; ?></tr></thead><tbody>
          <?php foreach($schoolRows as $school):
            $coverageStmt->execute([$school['id']]); $coverageRows=$coverageStmt->fetchAll(); $coverage=[];
            foreach($coverageRows as $row){$coverage[(int)$row['program_year']]=$row;} ?>
            <tr><td><?= $school['area']!==''?e($school['area']):'—' ?></td><td><?= e($school['district']) ?></td><td><?= e($school['school_id']) ?></td><td><a class="school-name" href="index.php?page=school-profile&id=<?= $school['id'] ?>"><?= e($school['school_name']) ?></a></td>
            <?php foreach($years as $y): ?><td><?php if(isset($coverage[$y])): ?><span class="year-mark yes" title="<?= number_format((int)$coverage[$y]['packages']) ?> DCP package(s)"><span aria-hidden="true">✓</span><span class="sr-only">Received</span></span><?php else: ?><span class="year-mark" title="No DCP package recorded"><span aria-hidden="true">–</span><span class="sr-only">None</span></span><?php endif; ?></td><?php endforeach; ?>
            </tr>
          <?php endforeach; ?><?php if(!$schoolRows): ?><tr><td colspan="<?= count($years)+4 ?>" class="empty">No schools match the selected filters.</td></tr><?php endif; ?></tbody></table></div>
        <?php endif; ?>
        <div class="pagination modern-pagination">
          <div class="pagination-summary"><span>Showing <?= $total?number_format($offset+1):0 ?>–<?= number_format(min($offset+$perPage,$total)) ?> of <?= number_format($total) ?> schools</span><?php if($district===''): ?><label>Rows:<select aria-label="Rows per page" onchange="if(this.value){window.location.href=this.value}"><?php foreach($pageSizeOptions as $size): ?><option value="?<?= e(http_build_query(array_merge($_GET,['per_page'=>$size,'p'=>1]))) ?>" <?= $pageSize===$size?'selected':'' ?>><?= $size ?></option><?php endforeach; ?></select></label><?php else: ?><span class="pagination-all-label">All district schools</span><?php endif; ?></div>
          <?php if($pages>1): ?><nav class="pagination-pages" aria-label="School Monitoring pages">
            <a class="pagination-arrow <?= $pageNo<=1?'disabled':'' ?>" <?= $pageNo>1?'href="?'.e(http_build_query(array_merge($_GET,['p'=>$pageNo-1]))).'"':'aria-disabled="true"' ?>><span class="button-icon-symbol" aria-hidden="true">chevron_left</span><span class="sr-only">Previous page</span></a>
            <?php foreach(paginationSequence($pageNo,$pages) as $pageItem): ?><?php if($pageItem==='ellipsis'): ?><span class="pagination-ellipsis">…</span><?php else: ?><a class="pagination-page <?= $pageItem===$pageNo?'active':'' ?>" href="?<?= e(http_build_query(array_merge($_GET,['p'=>$pageItem]))) ?>" <?= $pageItem===$pageNo?'aria-current="page"':'' ?>><?= $pageItem ?></a><?php endif; ?><?php endforeach; ?>
            <a class="pagination-arrow <?= $pageNo>=$pages?'disabled':'' ?>" <?= $pageNo<$pages?'href="?'.e(http_build_query(array_merge($_GET,['p'=>$pageNo+1]))).'"':'aria-disabled="true"' ?>><span class="button-icon-symbol" aria-hidden="true">chevron_right</span><span class="sr-only">Next page</span></a>
          </nav><?php endif; ?>
        </div>
      </section>

    <?php elseif ($page === 'division-devices'):
        require __DIR__ . '/pages/division-devices.php';
    ?>

    <?php elseif ($page === 'device-dashboard'):
        require __DIR__ . '/pages/device-dashboard.php';
    ?>

    <?php elseif ($page === 'school-profile'):
        $schoolDbId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
        $schoolStmt = $pdo->prepare(
            'SELECT s.*, COUNT(r.id) receipt_entries, COALESCE(SUM(r.quantity),0) total_packages,
                    COUNT(DISTINCT NULLIF(r.program_year,1970)) years_covered, MIN(NULLIF(r.program_year,1970)) first_year,
                    MAX(NULLIF(r.program_year,1970)) latest_year
             FROM schools s LEFT JOIN receipts r ON r.school_id=s.id
             WHERE s.id=? GROUP BY s.id'
        );
        $schoolStmt->execute([$schoolDbId]);
        $school = $schoolStmt->fetch();
        if (!$school):
    ?>
      <section class="panel"><div class="empty">School record not found. <a class="school-name" href="index.php?page=monitoring">Return to School Monitoring</a></div></section>
    <?php else:
        $schoolProfileSections = ['overview', 'packages', 'profile', 'assets', 'personnel', 'teacher-laptops', 'internet'];
        $schoolProfileSection = strtolower(trim((string)($_GET['section'] ?? 'overview')));
        if (!in_array($schoolProfileSection, $schoolProfileSections, true)) { $schoolProfileSection = 'overview'; }
        if (!isset($_GET['section']) && isset($_GET['year'])) { $schoolProfileSection = 'packages'; }
        if (!isset($_GET['section']) && trim((string)($_GET['personnel_q'] ?? '')) !== '') { $schoolProfileSection = 'personnel'; }
        $profileYear = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT);
        $receiptSql = 'SELECT r.*,
                              (SELECT COUNT(*) FROM receipt_assets a WHERE a.receipt_id=r.id) linked_asset_count
                       FROM receipts r WHERE r.school_id=?';
        $receiptParams = [$schoolDbId];
        if ($profileYear && $profileYear >= 2015) { $receiptSql .= ' AND program_year=?'; $receiptParams[]=$profileYear; }
        $receiptSql .= ' ORDER BY program_year DESC, date_received DESC, id DESC';
        $receiptStmt=$pdo->prepare($receiptSql);$receiptStmt->execute($receiptParams);$receipts=$receiptStmt->fetchAll();
        if ($school['inventory_uploaded_at']) {
            $assetBackedL4tByYear = [];
            foreach ($receipts as $candidate) {
                $candidatePackage = strtolower(trim((string)$candidate['package_type']));
                $isL4t = str_contains($candidatePackage, 'laptop for teacher')
                    || str_contains($candidatePackage, 'laptop for teaching')
                    || str_contains($candidatePackage, 'l4t');
                if ($isL4t && (int)$candidate['linked_asset_count'] > 0) {
                    $assetBackedL4tByYear[(int)$candidate['program_year']][] = $candidate;
                }
            }
            foreach ($receipts as &$receipt) {
                if ((int)$receipt['linked_asset_count'] === 0) {
                    $isLegacyGeneric = strtolower(trim((string)$receipt['package_type'])) === 'dcp equipment package'
                        && str_contains(strtolower((string)$receipt['remarks']), 'reported equipment: laptops');
                    $matches = $assetBackedL4tByYear[(int)$receipt['program_year']] ?? [];
                    if ($isLegacyGeneric && count($matches) === 1) {
                        $receipt['suggested_merge_receipt_id'] = (int)$matches[0]['id'];
                        $receipt['suggested_merge_package'] = (string)$matches[0]['package_type'];
                        $receipt['status'] = trim((string)$receipt['status']) . ' / Possible duplicate of ' . $matches[0]['package_type'];
                    } else {
                        $receipt['status'] = trim((string)$receipt['status']) . ' / No recorded assets in Excel';
                    }
                }
            }
            unset($receipt);
        }
        $schoolYearsStmt=$pdo->prepare('SELECT DISTINCT program_year FROM receipts WHERE school_id=? ORDER BY program_year DESC');
        $schoolYearsStmt->execute([$schoolDbId]);$schoolYears=$schoolYearsStmt->fetchAll(PDO::FETCH_COLUMN);
        $yearSummaryStmt=$pdo->prepare('SELECT program_year,COUNT(*) entries,SUM(quantity) packages FROM receipts WHERE school_id=? GROUP BY program_year ORDER BY program_year DESC');
        $yearSummaryStmt->execute([$schoolDbId]);$yearSummary=$yearSummaryStmt->fetchAll();
        $profileDocumentStmt=$pdo->prepare('SELECT id,original_name FROM receipt_documents WHERE receipt_id=? ORDER BY uploaded_at DESC,id DESC');
        $detailStmt=$pdo->prepare('SELECT * FROM school_details WHERE school_id=?');$detailStmt->execute([$schoolDbId]);$schoolDetails=$detailStmt->fetch();
        $profileLatitude=$school['latitude']??($schoolDetails['latitude']??null);$profileLongitude=$school['longitude']??($schoolDetails['longitude']??null);
        $profileHasCoordinates=is_numeric($profileLatitude)&&is_numeric($profileLongitude)&&(float)$profileLatitude>=-90&&(float)$profileLatitude<=90&&(float)$profileLongitude>=-180&&(float)$profileLongitude<=180&&(float)$profileLatitude!==0.0&&(float)$profileLongitude!==0.0;
        if(!$profileHasCoordinates){$profileLatitude=null;$profileLongitude=null;}
        $connectivityStmt=$pdo->prepare('SELECT * FROM school_internet_connections WHERE school_id=? ORDER BY provider_name,project_name');$connectivityStmt->execute([$schoolDbId]);$connections=$connectivityStmt->fetchAll();$connectivity=$connections[0]??false;
        $assetStmt=$pdo->prepare('SELECT a.*,r.package_type,r.program_year FROM receipt_assets a JOIN receipts r ON r.id=a.receipt_id WHERE a.school_id=? ORDER BY a.created_at DESC,a.id DESC');
        $assetStmt->execute([$schoolDbId]);$assets=$assetStmt->fetchAll();
        $personnelStmt=$pdo->prepare('SELECT * FROM school_personnel WHERE school_id=? AND '.notPsdsSql().' ORDER BY inactive,position,last_name,first_name');
        $personnelStmt->execute([$schoolDbId]);$personnelRecords=array_map('properPersonnel',$personnelStmt->fetchAll());
        syncTeacherLaptopsFromAssets($pdo,(int)$schoolDbId);
        $profileTeacherLaptops=teacherLaptopRows($pdo,$schoolDbId);$profileLaptopSummary=teacherLaptopSummary($pdo,$schoolDbId);
        $profilePersonnelQ=trim((string)($_GET['personnel_q']??''));
        $profilePersonnelRows=$personnelRecords;
        if($profilePersonnelQ!==''){
            $profilePersonnelNeedle=mb_strtolower($profilePersonnelQ,'UTF-8');
            $profilePersonnelRows=array_values(array_filter($personnelRecords,static function(array $person) use ($profilePersonnelNeedle):bool {
                $searchable=implode(' ',[
                    $person['employee_id']??'',$person['full_name']??'',$person['position']??'',
                    $person['deped_email']??'',$person['personal_email']??'',
                    $person['mobile_1']??'',$person['mobile_2']??''
                ]);
                return str_contains(mb_strtolower($searchable,'UTF-8'),$profilePersonnelNeedle);
            }));
        }
        $profileTeacherComparisonAvailable=!empty($school['inventory_uploaded_at'])||count($personnelRecords)>0;
        $profileTeacherComparison=inventoryTeacherComparison($personnelRecords,$school['teacher_count']??null,$profileTeacherComparisonAvailable);
        $assetValue=array_sum(array_map(static fn(array $asset):float=>(float)($asset['acquisition_cost']??0),$assets));
        $serviceableAssets=count(array_filter($assets,static fn(array $asset):bool=>in_array($asset['condition_status'],['Serviceable','Functional'],true)));
        $schoolProfileReturnUrl=currentAdminUrl();
    ?>
      <div class="panel">
        <div class="panel-head">
          <div><h2><?= e($school['school_name']) ?></h2><p class="subtitle"><?= e($school['school_id']) ?> · Area <?= e($school['area']) ?> · <?= e($school['district']) ?></p></div>
          <div class="actions"><a class="btn secondary" href="index.php?page=monitoring"><span class="button-icon-symbol" aria-hidden="true">arrow_back</span>Monitoring</a><a class="btn secondary" href="index.php?page=device-dashboard&amp;school_id=<?= $school['id'] ?>">Device Dashboard</a><a class="btn secondary" href="<?= e(withReturnUrl('index.php?page=school-form&id='.(int)$school['id'],$schoolProfileReturnUrl)) ?>">Edit School Profile</a><a class="btn secondary" href="index.php?page=device-audit&school_id=<?= $school['id'] ?>">Scan &amp; Audit Devices</a><a class="btn" href="<?= e(withReturnUrl('index.php?page=receipt-form&school_id='.(int)$school['id'],$schoolProfileReturnUrl)) ?>"><span class="button-icon-symbol" aria-hidden="true">add</span>Add Package</a></div>
        </div>
        <div class="summary-strip">
          <span class="summary-chip"><strong><?= $school['teacher_count'] !== null ? number_format((int)$school['teacher_count']) : 'Not available' ?></strong> teachers</span>
          <?php if($school['latitude']!==null&&$school['longitude']!==null): $osmUrl='https://www.openstreetmap.org/?mlat='.rawurlencode((string)$school['latitude']).'&mlon='.rawurlencode((string)$school['longitude']).'#map=17/'.rawurlencode((string)$school['latitude']).'/'.rawurlencode((string)$school['longitude']); ?><a class="summary-chip" href="<?= e($osmUrl) ?>" target="_blank" rel="noopener"><strong><?= e(number_format((float)$school['latitude'],6,'.','')) ?>, <?= e(number_format((float)$school['longitude'],6,'.','')) ?></strong> · View pinned location <span class="material-symbols-rounded link-icon" aria-hidden="true">open_in_new</span></a><?php else: ?><a class="summary-chip" href="<?= e(withReturnUrl('index.php?page=school-form&id='.(int)$school['id'],$schoolProfileReturnUrl)) ?>"><strong>Location not yet pinned</strong> · Add coordinates</a><?php endif; ?>
          <?php if($school['teacher_count_updated_at']): ?><span class="summary-chip">Teacher inventory updated as of <strong><?= e(date('F j, Y', strtotime($school['teacher_count_updated_at']))) ?></strong></span><?php endif; ?>
          <?php if($school['inventory_uploaded_at']): ?><span class="summary-chip"><strong>Inventory Excel uploaded</strong> <?= e(date('F j, Y',strtotime($school['inventory_uploaded_at']))) ?> · <?= e($school['inventory_source_file']??'') ?></span><?php else: ?><span class="summary-chip"><strong>Inventory Excel not yet uploaded</strong></span><?php endif; ?>
        </div>
        <?php if($schoolProfileSection==='overview'): ?>
        <div class="cards">
          <div class="card"><span>Receipt Entries</span><strong><?= number_format((int)$school['receipt_entries']) ?></strong><small>all recorded deliveries</small></div>
          <div class="card"><span>Total Packages</span><strong><?= number_format((int)$school['total_packages']) ?></strong><small>total quantity</small></div>
          <div class="card"><span>Years Covered</span><strong><?= number_format((int)$school['years_covered']) ?></strong><small>from 2015 onward</small></div>
          <div class="card"><span>Coverage Period</span><strong style="font-size:22px"><?= $school['first_year'] ? e((string)$school['first_year']).'–'.e((string)$school['latest_year']) : ((int)$school['receipt_entries'] ? 'Not recorded' : 'None') ?></strong><small>first to latest record</small></div>
        </div>
        <?php endif; ?>
      </div>
      <nav class="tabs portal-section-tabs" aria-label="School profile sections">
        <a class="<?= $schoolProfileSection==='overview'?'active':'' ?>" href="index.php?page=school-profile&amp;id=<?= $schoolDbId ?>&amp;section=overview">Overview</a>
        <a class="<?= $schoolProfileSection==='packages'?'active':'' ?>" href="index.php?page=school-profile&amp;id=<?= $schoolDbId ?>&amp;section=packages">Packages</a>
        <a class="<?= $schoolProfileSection==='assets'?'active':'' ?>" href="index.php?page=school-profile&amp;id=<?= $schoolDbId ?>&amp;section=assets">Assets</a>
        <a class="<?= $schoolProfileSection==='personnel'?'active':'' ?>" href="index.php?page=school-profile&amp;id=<?= $schoolDbId ?>&amp;section=personnel">Personnel</a>
        <a class="<?= $schoolProfileSection==='teacher-laptops'?'active':'' ?>" href="index.php?page=school-profile&amp;id=<?= $schoolDbId ?>&amp;section=teacher-laptops">Teacher Laptops</a>
        <a class="<?= $schoolProfileSection==='profile'?'active':'' ?>" href="index.php?page=school-profile&amp;id=<?= $schoolDbId ?>&amp;section=profile">ICT Profile &amp; Map</a>
        <a class="<?= $schoolProfileSection==='internet'?'active':'' ?>" href="index.php?page=school-profile&amp;id=<?= $schoolDbId ?>&amp;section=internet">Internet</a>
      </nav>
      <?php if($schoolProfileSection==='overview'): ?>
      <section class="panel">
        <div class="panel-head"><div><h2>School record sections</h2><p class="subtitle">Open one section at a time to review or update this school.</p></div></div>
        <div class="quality-grid">
          <a class="quality-card" href="index.php?page=school-profile&amp;id=<?= $schoolDbId ?>&amp;section=packages"><span class="quality-icon material-symbols-rounded" aria-hidden="true">inventory_2</span><div><strong>Packages</strong><small><?= number_format((int)$school['receipt_entries']) ?> receipt entries across <?= number_format((int)$school['years_covered']) ?> years.</small></div></a>
          <a class="quality-card" href="index.php?page=school-profile&amp;id=<?= $schoolDbId ?>&amp;section=assets"><span class="quality-icon material-symbols-rounded" aria-hidden="true">devices</span><div><strong>Assets</strong><small><?= number_format(count($assets)) ?> recorded devices and equipment.</small></div></a>
          <a class="quality-card" href="index.php?page=school-profile&amp;id=<?= $schoolDbId ?>&amp;section=personnel"><span class="quality-icon material-symbols-rounded" aria-hidden="true">groups</span><div><strong>Personnel</strong><small><?= number_format(count($personnelRecords)) ?> personnel records.</small></div></a>
          <a class="quality-card" href="index.php?page=school-profile&amp;id=<?= $schoolDbId ?>&amp;section=teacher-laptops"><span class="quality-icon material-symbols-rounded" aria-hidden="true">laptop_chromebook</span><div><strong>Teacher Laptops</strong><small><?= number_format(count($profileTeacherLaptops)) ?> registered laptops.</small></div></a>
          <a class="quality-card" href="index.php?page=school-profile&amp;id=<?= $schoolDbId ?>&amp;section=internet"><span class="quality-icon material-symbols-rounded" aria-hidden="true">wifi</span><div><strong>Internet</strong><small><?= number_format(count($connections)) ?> provider or project records.</small></div></a>
        </div>
      </section>
      <?php endif; ?>
      <?php if($schoolProfileSection==='packages'): ?>
      <div class="stack-panels">
        <section class="panel">
          <div class="panel-head"><h2>All received packages</h2>
            <form method="get" style="display:flex;gap:8px"><input type="hidden" name="page" value="school-profile"><input type="hidden" name="id" value="<?= $school['id'] ?>"><input type="hidden" name="section" value="packages"><select aria-label="Program year" name="year" onchange="this.form.submit()"><option value="">All years</option><?php foreach($schoolYears as $y): ?><option value="<?= $y ?>" <?= (int)$profileYear===(int)$y?'selected':'' ?>><?= e(packageYear($y)) ?></option><?php endforeach; ?></select></form>
          </div>
          <div class="table-wrap received-packages-wrap"><table class="received-packages-table"><thead><tr><th>Year / Date</th><th>Package</th><th>Qty</th><th>Funding Source</th><th>Receipt Status</th><th>Functionality</th><th>Remarks</th><th>Documents</th><th></th></tr></thead><tbody>
          <?php foreach($receipts as $receipt):
            $profileDocumentStmt->execute([$receipt['id']]);
            $receiptDocuments=$profileDocumentStmt->fetchAll();
          ?>
            <tr>
              <td data-label="Year / Date"><strong><?= e(packageYear($receipt['program_year'])) ?></strong><div class="muted"><?= e(packageDate($receipt['date_received'])) ?></div></td>
              <td data-label="Package" class="school-name"><?= e($receipt['package_type']) ?></td>
              <td data-label="Quantity"><?= number_format((int)$receipt['quantity']) ?></td>
              <td data-label="Funding Source"><?= e($receipt['funding_source'] ?: '—') ?></td>
              <td data-label="Receipt Status"><span class="badge multiline <?= statusClass($receipt['status']) ?>"><?= e($receipt['status']) ?></span></td>
              <td data-label="Functionality"><span class="badge <?= statusClass($receipt['functionality_status']) ?>"><?= e($receipt['functionality_status']) ?></span></td>
              <td data-label="Remarks"><?= e($receipt['remarks'] ?: '—') ?></td>
              <td data-label="Documents"><?php if($receiptDocuments): ?><div class="document-links"><?php foreach($receiptDocuments as $document): ?><a href="index.php?action=download_document&id=<?= $document['id'] ?>">↧ <?= e($document['original_name']) ?></a><?php endforeach; ?></div><?php else: ?><span class="muted">None</span><?php endif; ?></td>
              <td data-label="Actions"><div class="actions"><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=receipt-form&id='.(int)$receipt['id'],$schoolProfileReturnUrl)) ?>">Edit</a><?php if(!empty($receipt['suggested_merge_receipt_id'])): ?><form method="post" onsubmit="return confirm('Merge this legacy DCP Equipment Package into <?= e($receipt['suggested_merge_package']) ?> for <?= e(packageYear($receipt['program_year'])) ?>? The generic duplicate row will be removed after its documents and useful details are preserved.');"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="merge_legacy_package_receipt"><input type="hidden" name="source_receipt_id" value="<?= (int)$receipt['id'] ?>"><input type="hidden" name="target_receipt_id" value="<?= (int)$receipt['suggested_merge_receipt_id'] ?>"><input type="hidden" name="school_id" value="<?= (int)$schoolDbId ?>"><button class="btn danger small" type="submit">Merge duplicate</button></form><?php endif; ?></div></td>
            </tr>
          <?php endforeach; ?>
          <?php if(!$receipts): ?><tr><td colspan="9" class="empty">No package records<?= $profileYear?' for '.$profileYear:'' ?>.</td></tr><?php endif; ?></tbody></table></div>
        </section>
        <section class="panel"><div class="panel-head"><h2>Year summary</h2></div>
          <?php foreach($yearSummary as $summary): ?><a class="statline" href="index.php?page=school-profile&amp;id=<?= $school['id'] ?>&amp;section=packages&amp;year=<?= $summary['program_year'] ?>"><span><strong><?= e(packageYear($summary['program_year'])) ?></strong><span class="muted"> · <?= number_format((int)$summary['entries']) ?> receipt entr<?= (int)$summary['entries']===1?'y':'ies' ?></span></span><strong><?= number_format((int)$summary['packages']) ?> package<?= (int)$summary['packages']===1?'':'s' ?></strong></a><?php endforeach; ?>
          <?php if(!$yearSummary): ?><div class="empty">No package history recorded yet.</div><?php endif; ?>
        </section>
      </div>
      <?php endif; ?>
      <?php if($schoolProfileSection==='profile'): ?>
        <?php if($schoolDetails): ?><section class="panel"><div class="panel-head"><div><h2>School ICT profile</h2><p class="subtitle">Address, responsible personnel, and mapped coordinates.</p></div><div class="actions"><span class="muted">Updated <?= e(date('F j, Y',strtotime($schoolDetails['updated_at']))) ?></span><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=school-form&id='.(int)$schoolDbId,$schoolProfileReturnUrl)) ?>">Edit Profile</a></div></div>
          <div class="detail-grid"><div><span>Complete address</span><strong><?= e($schoolDetails['complete_address'] ?: 'Not specified') ?></strong></div><div><span>Coordinates</span><?php if($profileLatitude!==null&&$profileLongitude!==null): $profileMapUrl='https://www.openstreetmap.org/?mlat='.rawurlencode((string)$profileLatitude).'&mlon='.rawurlencode((string)$profileLongitude).'#map=17/'.rawurlencode((string)$profileLatitude).'/'.rawurlencode((string)$profileLongitude);$profileMapBbox=implode(',',[(float)$profileLongitude-0.006,(float)$profileLatitude-0.004,(float)$profileLongitude+0.006,(float)$profileLatitude+0.004]);$profileMapEmbedUrl='https://www.openstreetmap.org/export/embed.html?'.http_build_query(['bbox'=>$profileMapBbox,'layer'=>'mapnik','marker'=>(string)$profileLatitude.','.(string)$profileLongitude]); ?><strong><?= e(number_format((float)$profileLatitude,6,'.','')) ?>, <?= e(number_format((float)$profileLongitude,6,'.','')) ?></strong><?php else: ?><strong>Not specified</strong><?php endif; ?></div><div><span>School head</span><strong><?= e(properCaseName($schoolDetails['school_head']) ?: 'Not specified') ?></strong></div><div><span>Inventory clerk</span><strong><?= e(properCaseName($schoolDetails['inventory_clerk']) ?: 'Not specified') ?></strong></div><div><span>Network administrator</span><strong><?= e(properCaseName($schoolDetails['network_administrator']) ?: 'Not specified') ?></strong></div><div><span>PSGC</span><strong><?= e($schoolDetails['psgc'] ?: 'Not specified') ?></strong></div></div>
          <?php if($profileLatitude!==null&&$profileLongitude!==null): ?><div class="school-profile-map"><iframe title="Map showing <?= e($school['school_name']) ?>" src="<?= e($profileMapEmbedUrl) ?>" loading="lazy"></iframe><div class="school-profile-map-actions"><span>Map pin based on saved school coordinates</span><div class="actions"><a class="btn secondary small" href="<?= e($profileMapUrl) ?>" target="_blank" rel="noopener">View Full Map <span class="material-symbols-rounded link-icon" aria-hidden="true">open_in_new</span></a><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=school-form&id='.(int)$schoolDbId,$schoolProfileReturnUrl)) ?>">Edit Pin</a></div></div></div><?php else: ?><div class="school-profile-map-empty"><span>⌖</span><div><strong>No map location saved</strong><p class="subtitle">Pin this school to display its location here.</p></div><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=school-form&id='.(int)$schoolDbId,$schoolProfileReturnUrl)) ?>">Pin on Map</a></div><?php endif; ?>
        </section><?php else: ?><section class="panel"><div class="panel-head"><div><h2>School ICT profile and map</h2><p class="subtitle">Address, responsible personnel, and mapped coordinates.</p></div><a class="btn" href="<?= e(withReturnUrl('index.php?page=school-form&id='.(int)$schoolDbId,$schoolProfileReturnUrl)) ?>">Add Profile Details</a></div><div class="empty">No detailed ICT profile is currently recorded for this school.</div></section><?php endif; ?>
      <?php endif; ?>
      <?php if($schoolProfileSection==='teacher-laptops'): ?>
      <section class="cards module-summary-cards"><div class="card"><span>Total Teachers</span><strong><?= number_format((int)$profileLaptopSummary['total_teachers']) ?></strong><small>active teaching personnel</small></div><div class="card"><span>With Laptops</span><strong><?= number_format((int)$profileLaptopSummary['teachers_with_laptops']) ?></strong><small>currently issued</small></div><div class="card"><span>Without Laptops</span><strong><?= number_format((int)$profileLaptopSummary['teachers_without_laptops']) ?></strong><small>coverage gap</small></div><div class="card"><span>Needs Attention</span><strong><?= number_format((int)$profileLaptopSummary['repair_laptops']+(int)$profileLaptopSummary['unserviceable_laptops']) ?></strong><small>repair or unserviceable</small></div></section>
      <section class="panel"><div class="panel-head"><div><h2>Teacher laptop inventory</h2><p class="subtitle">Current assignments maintained by the school.</p></div><a class="btn secondary" href="index.php?page=teacher-laptops">Division Coverage View</a></div><div class="table-wrap"><table><thead><tr><th>Teacher</th><th>Laptop</th><th>Serial / Property</th><th>Source / Date</th><th>Condition</th><th>Status</th></tr></thead><tbody><?php foreach($profileTeacherLaptops as $laptop): ?><tr><td><strong><?= e($laptop['teacher_name']?:'Unassigned') ?></strong><div class="muted"><?= e($laptop['employee_id']?:'No employee ID') ?> · <?= e($laptop['position']?:'No position') ?></div></td><td><?= e($laptop['brand'].' '.$laptop['model']) ?></td><td><?= e($laptop['serial_number']) ?><div class="muted"><?= e($laptop['property_number']?:'No property number') ?></div></td><td><?= e(withoutMissingYear($laptop['source_batch'])?:'Not recorded') ?><div class="muted"><?= e(packageDate($laptop['date_issued'])) ?></div></td><td><span class="badge <?= $laptop['condition_status']==='Working'?'':($laptop['condition_status']==='Needs Repair'?'pending':'issue') ?>"><?= e($laptop['condition_status']) ?></span></td><td><?= e($laptop['assignment_status']) ?></td></tr><?php endforeach; ?><?php if(!$profileTeacherLaptops): ?><tr><td colspan="6" class="empty">No teacher laptops have been registered.</td></tr><?php endif; ?></tbody></table></div></section>
      <?php endif; ?>
      <?php if($schoolProfileSection==='internet'): ?>
      <section class="panel"><div class="panel-head"><div><h2>Internet connectivity</h2><p class="subtitle">All providers and connectivity projects currently recorded for this school.</p></div><a class="btn secondary" href="index.php?page=connectivity-directory">Open Internet Directory</a></div><div class="summary-strip"><span class="summary-chip"><strong><?= number_format(count($connections)) ?></strong> provider / project record<?= count($connections)===1?'':'s' ?></span></div></section>
      <div class="grid-2">
        <?php foreach($connections as $connectivity): ?><section class="panel"><div class="panel-head"><div><h2><?= e($connectivity['provider_name']) ?></h2><p class="subtitle"><?= e($connectivity['plan_description']?:'School internet connection') ?></p></div><span class="badge <?= ($connectivity['connection_status']??'Active')==='Active'?'':'pending' ?>"><?= e($connectivity['connection_status']??'Active') ?></span></div>
          <div class="detail-grid"><div><span>Connection type</span><strong><?= e($connectivity['connection_type'] ?: 'Not specified') ?></strong></div><div><span>Bandwidth</span><strong><?= ($connectivity['bandwidth_mbps']??$connectivity['max_speed_mbps']??0)>0?number_format((float)($connectivity['bandwidth_mbps']??$connectivity['max_speed_mbps']),2).' Mbps':'Not recorded' ?></strong></div><div><span>Account / subscription</span><strong><?= e($connectivity['account_number'] ?: 'Not specified') ?></strong></div><div><span>Funding source</span><strong><?= e($connectivity['funding_source'] ?: 'Not specified') ?></strong></div><div><span>Date installed</span><strong><?= e($connectivity['installed_date'] ?: 'Not recorded') ?></strong></div><div><span>Remarks</span><strong><?= e($connectivity['remarks'] ?: 'None') ?></strong></div><div><span>Source</span><strong><?= e($connectivity['source_file'] ?: 'Not recorded') ?></strong></div></div>
          <form method="post" class="actions" style="margin-top:14px" data-confirm="Delete <?= e($connectivity['provider_name']) ?> from this school? This cannot be undone."><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="delete_connection"><input type="hidden" name="school_id" value="<?= (int)$schoolDbId ?>"><input type="hidden" name="connection_id" value="<?= (int)$connectivity['id'] ?>"><button class="btn danger small" type="submit">Delete provider</button></form>
        </section><?php endforeach; ?>
        <?php if(!$connections): ?><section class="panel"><div class="empty">No internet provider or connectivity record is currently linked to this school.</div></section><?php endif; ?>
      </div>
      <?php endif; ?>
      <?php if($schoolProfileSection==='assets'): ?>
      <section class="panel" id="asset-inventory">
        <div class="panel-head"><div><h2>Serialized ICT asset inventory</h2><p class="subtitle"><?= number_format(count($assets)) ?> individual asset<?= count($assets)===1?'':'s' ?> linked to package records</p></div><div class="actions"><a class="btn secondary" href="index.php?action=export_equipment_report&amp;school_id=<?= $schoolDbId ?>"><span class="button-icon-symbol" aria-hidden="true">download</span>Generate Equipment Report</a><?php if($receipts): ?><a class="btn secondary" href="<?= e(withReturnUrl('index.php?page=asset-bulk-upload&receipt_id='.(int)$receipts[0]['id'],$schoolProfileReturnUrl)) ?>"><span class="button-icon-symbol" aria-hidden="true">upload_file</span>Bulk Upload Assets</a><a class="btn" href="<?= e(withReturnUrl('index.php?page=asset-form&receipt_id='.(int)$receipts[0]['id'],$schoolProfileReturnUrl)) ?>"><span class="button-icon-symbol" aria-hidden="true">add</span>Add Asset</a><?php endif; ?></div></div>
        <div class="summary-strip"><span class="summary-chip"><strong><?= number_format(count($assets)) ?></strong> recorded assets</span><span class="summary-chip"><strong><?= number_format($serviceableAssets) ?></strong> serviceable / functional</span><span class="summary-chip"><strong>₱<?= number_format($assetValue,2) ?></strong> recorded acquisition value</span></div>
        <?php require __DIR__ . '/includes/ict-items-import.php'; ?>
        <form method="post" id="admin-asset-bulk-form" class="panel" style="display:none" onsubmit="return confirm('Apply checked fields to selected assets?');"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="bulk_update_assets"><input type="hidden" name="school_id" value="<?= $schoolDbId ?>"><div class="panel-head"><div><h3>Bulk edit</h3><p class="subtitle"><strong data-bulk-count>0</strong> assets selected</p></div><div class="actions"><button type="button" class="btn secondary small" data-select-all-assets>All</button><button type="button" class="btn secondary small" data-select-same-model>Same model</button><button type="button" class="btn secondary small" data-clear-assets>Clear</button></div></div><div class="form-grid"><?php foreach(['brand'=>'Brand','model'=>'Model','specifications'=>'Specifications','acquisition_cost'=>'Cost','warranty_end'=>'Warranty','current_location'=>'Location','accountable_officer'=>'Accountable person','end_user'=>'End user','supplier'=>'Supplier','condition_status'=>'Condition','disposition_status'=>'Disposition','remarks'=>'Remarks'] as $field=>$label): ?><div><label><input type="checkbox" name="apply_fields[]" value="<?= $field ?>"> <?= $label ?></label><?php if($field==='condition_status'): ?><select name="condition_status" aria-label="New condition"><?php foreach(['Not Yet Inspected','Functional','Serviceable','For Repair','Partially Functional','Unserviceable','For Replacement'] as $condition): ?><option><?= e($condition) ?></option><?php endforeach; ?></select><?php else: ?><input name="<?= $field ?>" aria-label="New <?= e(strtolower($label)) ?>" <?= $field==='warranty_end'?'type="date"':'' ?>><?php endif; ?></div><?php endforeach; ?></div><div class="actions" style="margin-top:12px"><button class="btn">Update selected</button></div></form>
        <div class="table-wrap"><table><thead><tr><th>Select</th><th>Asset / Package</th><th>Property / Serial</th><th>Brand / Model</th><th>Location</th><th>Accountable Person</th><th>End User</th><th>Cost</th><th>Warranty</th><th>Condition</th><th>Actions</th></tr></thead><tbody>
        <?php $highlightAssetIds=dcpHighlightIds((string)($_GET['highlight_asset']??'')); foreach($assets as $asset): ?><tr id="asset-row-<?= (int)$asset['id'] ?>"<?= isset($highlightAssetIds[(int)$asset['id']])?' class="row-highlight"':'' ?>><td><strong><?= e($asset['item_type']) ?></strong><div class="muted"><?= e($asset['package_type']) ?> · <?= e(packageYear($asset['program_year'])) ?></div></td><td><?= e($asset['property_no'] ?: 'No property number') ?><div class="muted"><?= e($asset['serial_no'] ?: 'No serial number') ?></div></td><td><?= e($asset['brand'] ?: '—') ?><div class="muted"><?= e($asset['model'] ?: '—') ?></div></td><td><?= e($asset['current_location'] ?: 'Not recorded') ?></td><td><strong><?= e(properCaseName($asset['accountable_officer']) ?: 'Not recorded') ?></strong></td><td><?= e(properCaseName($asset['end_user']) ?: 'Not recorded') ?></td><td><?= $asset['acquisition_cost']!==null?'₱'.number_format((float)$asset['acquisition_cost'],2):'—' ?></td><td><?= e(packageDate($asset['warranty_end'])) ?></td><td><span class="badge <?= statusClass($asset['condition_status']) ?>"><?= e($asset['condition_status']) ?></span><div class="muted"><?= e($asset['disposition_status'] ?: '') ?></div></td><td><div class="actions"><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=asset-form&id='.(int)$asset['id'],$schoolProfileReturnUrl)) ?>">Edit</a><form method="post" onsubmit="return confirm('Delete this asset record?')"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="delete_asset"><input type="hidden" name="id" value="<?= $asset['id'] ?>"><input type="hidden" name="school_id" value="<?= $schoolDbId ?>"><input type="hidden" name="return_url" value="<?= e($schoolProfileReturnUrl) ?>"><button class="btn danger small">Delete</button></form></div></td></tr><?php endforeach; ?>
        <?php if(!$assets): ?><tr><td colspan="10" class="empty">No serialized assets recorded for this school.</td></tr><?php endif; ?></tbody></table></div>
      </section>
      <?php endif; ?>
      <?php if($schoolProfileSection==='personnel'): ?>
      <section class="panel" id="school-personnel">
        <div class="panel-head"><div><h2>School personnel</h2><p class="subtitle"><?php if($profilePersonnelQ!==''): ?><strong><?= number_format(count($profilePersonnelRows)) ?></strong> matching of <?= number_format(count($personnelRecords)) ?> personnel records<?php else: ?><?= number_format(count($personnelRecords)) ?> personnel record<?= count($personnelRecords)===1?'':'s' ?> from the inventory workbook and manual updates<?php endif; ?></p></div><div class="actions"><form method="get" action="index.php#school-personnel" class="personnel-search"><input type="hidden" name="page" value="school-profile"><input type="hidden" name="id" value="<?= $schoolDbId ?>"><input type="hidden" name="section" value="personnel"><input name="personnel_q" value="<?= e($profilePersonnelQ) ?>" placeholder="Search name, ID, position, or email" aria-label="Search school personnel"><button class="btn secondary" type="submit">Search</button><?php if($profilePersonnelQ!==''): ?><a class="btn secondary" href="index.php?page=school-profile&amp;id=<?= $schoolDbId ?>&amp;section=personnel#school-personnel">Clear</a><?php endif; ?></form><a class="btn" href="<?= e(withReturnUrl('index.php?page=personnel-form&school_id='.(int)$schoolDbId,$schoolProfileReturnUrl)) ?>"><span class="button-icon-symbol" aria-hidden="true">add</span>Add Personnel</a></div></div>
        <?php if($profileTeacherComparisonAvailable): $profileTeacherMismatch=$profileTeacherComparison['status']==='lower';$profileTeacherHealthy=in_array($profileTeacherComparison['status'],['match','higher'],true); ?>
        <details class="teacher-check<?= $profileTeacherMismatch?' needs-review':'' ?>"<?= $profileTeacherMismatch?' open':'' ?>>
          <summary><strong>Teacher count check</strong><span class="badge <?= $profileTeacherMismatch?'issue':($profileTeacherHealthy?'':'pending') ?>"><?= $profileTeacherComparison['status']==='match'?'Matched':($profileTeacherComparison['status']==='higher'?'Increased':($profileTeacherComparison['status']==='no-baseline'?'No previous total':($profileTeacherMismatch?'Review decrease':'Not available'))) ?></span></summary>
          <p class="subtitle">Compares the previous school total with the active Teaching records listed below.</p>
          <div class="summary-strip">
            <span class="summary-chip"><strong><?= $profileTeacherComparison['previous_teacher_count']===null?'—':number_format((int)$profileTeacherComparison['previous_teacher_count']) ?></strong> previous teacher total</span>
            <span class="summary-chip"><strong><?= number_format((int)$profileTeacherComparison['teaching']) ?></strong> active Teaching records</span>
            <span class="summary-chip"><strong><?= number_format((int)$profileTeacherComparison['teaching_related']) ?></strong> Teaching-Related</span>
            <span class="summary-chip"><strong><?= number_format((int)$profileTeacherComparison['active_total']) ?></strong> all active personnel</span>
            <?php if(in_array($profileTeacherComparison['status'],['higher','lower'],true)): ?><span class="summary-chip"><strong><?= (int)$profileTeacherComparison['difference']>0?'+':'' ?><?= number_format((int)$profileTeacherComparison['difference']) ?></strong> difference</span><?php endif; ?>
          </div>
          <?php if($profileTeacherMismatch): ?><p style="margin-top:12px;color:#9a443b"><strong>Review needed:</strong> update the previous teacher total only after confirming which source is more current. The inventory import did not replace it.</p><?php endif; ?>
        </details>
        <?php endif; ?>
        <form method="post" id="admin-personnel-bulk-form" class="panel multi-edit-panel" hidden onsubmit="return confirm('Apply the checked fields to all selected personnel records?');"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="bulk_update_personnel"><input type="hidden" name="school_id" value="<?= $schoolDbId ?>"><div class="panel-head"><div><h3>Multi-edit personnel</h3><p class="subtitle"><strong data-personnel-bulk-count>0</strong> selected · Only checked fields will change.</p></div><div class="actions"><button type="button" class="btn secondary small" data-personnel-select-all>Select all</button><button type="button" class="btn secondary small" data-personnel-clear>Clear</button></div></div><div class="form-grid"><div><label><input type="checkbox" name="apply_fields[]" value="position"> Position</label><input aria-label="New Position" name="position"></div><div><label><input type="checkbox" name="apply_fields[]" value="fund_source"> Fund source</label><input aria-label="New Fund source" name="fund_source"></div><div><label><input type="checkbox" name="apply_fields[]" value="date_hired"> Date hired</label><input aria-label="New Date hired" type="date" name="date_hired"></div><div><label><input type="checkbox" name="apply_fields[]" value="oic_office"> OIC office</label><input aria-label="New OIC office" name="oic_office"></div><div><label><input type="checkbox" name="apply_fields[]" value="is_oic"> OIC status</label><label class="check-option"><input type="checkbox" name="is_oic" value="1"> Mark as OIC</label></div><div><label><input type="checkbox" name="apply_fields[]" value="inactive"> Activity status</label><label class="check-option"><input type="checkbox" name="inactive" value="1"> Mark inactive</label></div></div><div class="actions" style="margin-top:14px"><button class="btn" type="submit">Update selected personnel</button></div></form>
        <div class="table-wrap card-list has-select"><table><thead><tr><th>Select</th><th>Employee</th><th>Category / Position</th><th>Contact</th><th>Date Hired</th><th>Status</th><th>Action</th></tr></thead><tbody>
        <?php foreach($profilePersonnelRows as $person): $schoolPersonCategory=personnelCategory($person['position']);$schoolPersonCategoryClass=$schoolPersonCategory==='Non-Teaching'?'pending':($schoolPersonCategory==='Unclassified'?'issue':''); ?><tr><td><input class="receipt-check" form="admin-personnel-bulk-form" type="checkbox" name="personnel_ids[]" value="<?= (int)$person['id'] ?>" data-personnel-select aria-label="Select <?= e($person['full_name']) ?>"></td><td><strong><?= e(personnelListName($person)) ?></strong><div class="muted">Employee ID: <?= e($person['employee_id']?:'Not recorded') ?></div></td><td data-label="Position"><span class="badge <?= $schoolPersonCategoryClass ?>"><?= e($schoolPersonCategory) ?></span><div class="muted"><?= e($person['position']?:'Position not recorded') ?></div><?php if($person['is_oic']): ?><div><span class="badge pending">OIC</span> <span class="muted"><?= e($person['oic_office']??'') ?></span></div><?php endif; ?></td><td data-label="Contact"><?= e($person['deped_email']?:($person['personal_email']?:'Not recorded')) ?><div class="muted"><?= e($person['mobile_1']?:'') ?></div></td><td data-label="Date hired"><?= e(hiredDate($person['date_hired'])) ?></td><td data-label="Status"><span class="badge <?= $person['inactive']?'issue':'' ?>"><?= $person['inactive']?'Inactive':'Active' ?></span></td><td><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=personnel-form&id='.(int)$person['id'],$schoolProfileReturnUrl)) ?>">Edit</a></td></tr><?php endforeach; ?>
        <?php if(!$profilePersonnelRows): ?><tr><td colspan="7" class="empty"><?= $profilePersonnelQ!==''?'No personnel matched “'.e($profilePersonnelQ).'”.':'No personnel records uploaded for this school.' ?></td></tr><?php endif; ?></tbody></table></div>
        <script>(()=>{const form=document.getElementById('admin-personnel-bulk-form');if(!form)return;const boxes=()=>[...document.querySelectorAll('[data-personnel-select]')];const refresh=()=>{const total=boxes().filter(box=>box.checked).length;form.hidden=total<2;form.querySelector('[data-personnel-bulk-count]').textContent=total};document.addEventListener('change',event=>{if(event.target.matches('[data-personnel-select]'))refresh()});form.querySelector('[data-personnel-select-all]').onclick=()=>{boxes().forEach(box=>box.checked=true);refresh()};form.querySelector('[data-personnel-clear]').onclick=()=>{boxes().forEach(box=>box.checked=false);refresh()};refresh()})();</script>
      </section>
      <?php endif; ?>
    <?php endif; ?>

    <?php elseif ($page === 'device-audit'):
        require __DIR__ . '/pages/device-audit.php';
    ?>

    <?php elseif ($page === 'personnel-form'):
        require __DIR__ . '/pages/personnel-form.php';
    ?>

    <?php elseif ($page === 'personnel-directory'):
        require __DIR__ . '/pages/personnel-directory.php';
    ?>

    <?php elseif ($page === 'teacher-laptops'):
        require __DIR__ . '/pages/teacher-laptops.php';
    ?>

    <?php elseif ($page === 'connectivity-directory'):
        require __DIR__ . '/pages/connectivity-directory.php';
    ?>

    <?php elseif ($page === 'connectivity-bulk-upload'): ?>
      <section class="panel">
        <div class="panel-head"><div><h2>Bulk update school internet access</h2><p class="subtitle">Use one row per school, provider, and project. A school may appear on several rows for multiple internet connections.</p></div><a class="btn secondary" href="index.php?action=download_connectivity_template">Download CSV Template</a></div>
        <div class="summary-strip"><span class="summary-chip">Required: <strong>school_id, access_status</strong></span><span class="summary-chip">Statuses: <strong>Connected, Underserved, Unserved</strong></span><span class="summary-chip">Connected and underserved rows require an ISP</span></div>
        <form method="post" enctype="multipart/form-data" style="margin-top:20px"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="bulk_upload_connectivity"><div class="form-grid"><div class="wide"><label>Internet-access CSV file *</label><input required type="file" name="csv_file" accept=".csv,text/csv"></div></div><div class="actions" style="margin-top:18px"><button class="btn" type="submit" onclick="return confirm('Update school internet-access records from this CSV? Existing records with matching School IDs will be overwritten.')">Upload and Update Internet Access</button><a class="btn secondary" href="index.php?page=connectivity-directory&status=connected">Return to Internet Lists</a></div></form>
        <div class="panel" style="margin-top:22px"><h2>Supported columns</h2><p class="subtitle">Other columns may be left blank when unavailable.</p><div class="summary-strip" style="margin-top:14px"><span class="summary-chip">ISP / connection type</span><span class="summary-chip">Subscription / monthly cost</span><span class="summary-chip">Plan / subscribed speed</span><span class="summary-chip">Download / upload / ping</span><span class="summary-chip">Signal / service rating</span><span class="summary-chip">Access points / classrooms</span><span class="summary-chip">Contract / purpose / funding</span></div></div>
      </section>

    <?php elseif ($page === 'inventory-mismatches'):
        require __DIR__ . '/pages/inventory-mismatches.php';
    ?>

    <?php elseif ($page === 'ledger'):
        $q=trim((string)($_GET['q']??'')); $year=filter_input(INPUT_GET,'year',FILTER_VALIDATE_INT); $area=trim((string)($_GET['area']??'')); $status=$_GET['status']??''; $functionality=$_GET['functionality']??'';
        $ledgerReturnUrl=currentAdminUrl();
        $where=[];$params=[]; if($q!==''){$where[]='(s.school_name LIKE ? OR s.school_id LIKE ? OR r.package_type LIKE ?)';$params[]="%$q%";$params[]="%$q%";$params[]="%$q%";} if($year){$where[]='r.program_year=?';$params[]=$year;} if($area!==''){$where[]='s.area=?';$params[]=$area;} if($status!==''){$where[]='r.status=?';$params[]=$status;} if($functionality!==''){$where[]='r.functionality_status=?';$params[]=$functionality;}
        $ledgerFrom=' FROM receipts r JOIN schools s ON s.id=r.school_id'.($where?' WHERE '.implode(' AND ',$where):'');
        $countStmt=$pdo->prepare('SELECT COUNT(*)'.$ledgerFrom);$countStmt->execute($params);$ledgerTotal=(int)$countStmt->fetchColumn();
        [$ledgerPageNo,$ledgerPerPage,$ledgerOffset,$ledgerPages]=serverPagination($ledgerTotal,50);
        $sql='SELECT r.*,s.school_name,s.school_id code,s.district,s.area'.$ledgerFrom.' ORDER BY r.program_year DESC,r.date_received DESC,r.id DESC LIMIT '.$ledgerPerPage.' OFFSET '.$ledgerOffset;
        $stmt=$pdo->prepare($sql);$stmt->execute($params);$rows=$stmt->fetchAll();
        $years=$pdo->query('SELECT DISTINCT program_year FROM receipts ORDER BY program_year DESC')->fetchAll(PDO::FETCH_COLUMN);
        $areas=$pdo->query('SELECT DISTINCT area FROM schools WHERE area <> "" ORDER BY (area+0), area')->fetchAll(PDO::FETCH_COLUMN);
    ?>
      <section class="panel">
        <form class="filters" method="get"><input type="hidden" name="page" value="ledger"><input name="q" value="<?= e($q) ?>" placeholder="Search school, ID, or package">
          <select name="year"><option value="">All years</option><?php foreach($years as $y): ?><option value="<?= (int)$y ?>" <?= (int)$year===(int)$y?'selected':'' ?>><?= e(packageYear($y)) ?></option><?php endforeach; ?></select>
          <select name="area"><option value="">All areas</option><?php foreach($areas as $a): ?><option <?= $area===$a?'selected':'' ?> value="<?= e($a) ?>">Area <?= e($a) ?></option><?php endforeach; ?></select>
          <select name="status"><option value="">All statuses</option><?php foreach(['Received','For Inspection','Pending Documentation','With Issue','Returned'] as $s): ?><option <?= $status===$s?'selected':'' ?>><?= e($s) ?></option><?php endforeach; ?></select>
          <select name="functionality"><option value="">All functionality</option><?php foreach(['Functional','Partially Functional','For Repair','Unserviceable','For Replacement','Not Yet Inspected'] as $s): ?><option <?= $functionality===$s?'selected':'' ?>><?= e($s) ?></option><?php endforeach; ?></select>
          <button class="btn" type="submit">Filter</button><a class="btn secondary" href="index.php?action=export<?= $year?'&year='.$year:'' ?>">Export CSV</a>
        </form>
        <div class="table-wrap"><table data-no-pagination><thead><tr><th>Date / Year</th><th>School</th><th>Package</th><th>Qty</th><th>Receipt Status</th><th>Functionality</th><th>Actions</th></tr></thead><tbody>
        <?php foreach($rows as $row): ?><tr><td><?= e(packageDate($row['date_received'])) ?><div class="muted">Program <?= e(packageYear($row['program_year'])) ?></div></td><td><a class="school-name" href="index.php?page=school-profile&id=<?= $row['school_id'] ?>"><?= e($row['school_name']) ?></a><div class="muted"><?= e($row['code'].' · '.$row['district'].($row['area'] !== '' ? ' · Area '.$row['area'] : '')) ?></div></td><td><?= e($row['package_type']) ?><div class="muted"><?= e(withoutMissingYear($row['funding_source']) ?: 'No funding source') ?></div></td><td><?= number_format((int)$row['quantity']) ?></td><td><span class="badge <?= statusClass($row['status']) ?>"><?= e($row['status']) ?></span></td><td><span class="badge <?= statusClass($row['functionality_status']) ?>"><?= e($row['functionality_status']) ?></span></td><td><div class="actions"><a class="btn secondary small" href="<?= e(withReturnUrl('index.php?page=receipt-form&id='.(int)$row['id'],$ledgerReturnUrl)) ?>">Edit</a><form method="post" onsubmit="return confirm('Delete this receipt record?')"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="delete_receipt"><input type="hidden" name="return_url" value="<?= e($ledgerReturnUrl) ?>"><input type="hidden" name="id" value="<?= $row['id'] ?>"><button class="btn danger small">Delete</button></form></div></td></tr><?php endforeach; ?>
        <?php if(!$rows): ?><tr><td colspan="7" class="empty">No package receipts match the current filters.</td></tr><?php endif; ?></tbody></table></div>
        <?= renderServerPagination($ledgerPageNo,$ledgerPerPage,$ledgerPages,$ledgerTotal,'package receipts') ?>
      </section>

    <?php elseif ($page === 'package-recipients'):
        require __DIR__ . '/pages/package-recipients.php';
    ?>

    <?php elseif ($page === 'allocation-planner'):
        require __DIR__ . '/pages/allocation-planner.php';
    ?>

    <?php elseif ($page === 'data-quality'):
        require __DIR__ . '/pages/data-quality-center.php';
    ?>

    <?php elseif ($page === 'school-submissions'):
        require __DIR__ . '/pages/school-submissions.php';
    ?>

    <?php elseif ($page === 'area-upload-progress'):
        require __DIR__ . '/pages/area-upload-progress.php';
    ?>

    <?php elseif ($page === 'school-access'):
        require __DIR__ . '/pages/school-access.php';

    elseif ($page === 'school-access-history'):
        require __DIR__ . '/pages/school-access-history.php';
    ?>

    <?php elseif ($page === 'admins'):
        require __DIR__ . '/pages/admin-users.php';
    ?>

    <?php elseif ($page === 'online-accounts'):
        require __DIR__ . '/pages/online-accounts.php';
    ?>

    <?php elseif ($page === 'inventory-import'):
        $inventoryPreview=$_SESSION['inventory_preview']??null;
        $previewFile=$_SESSION['inventory_preview_file']??'';
        $inventoryQueueCount=count($_SESSION['inventory_preview_queue']??[]);
        $inventoryBatchResult=$_SESSION['inventory_batch_result']??null;
        $inventoryBatchJob=$_SESSION['inventory_batch_job']??null;
    ?>
      <?php if(!$inventoryPreview): ?>
      <?php if($inventoryBatchJob&&!empty($inventoryBatchJob['active'])): $jobPercent=$inventoryBatchJob['total']?round($inventoryBatchJob['processed']/$inventoryBatchJob['total']*100):0; ?>
      <section class="panel fast-batch-live" data-fast-batch-job data-csrf="<?= e($_SESSION['csrf']) ?>">
        <div class="panel-head"><div><h2>Fast Batch Import in progress</h2><p class="subtitle" data-batch-message>Preparing the next workbook… You may leave this tab open while each file is validated and imported.</p></div><strong data-batch-percent><?= $jobPercent ?>%</strong></div>
        <div class="excel-upload-progress-track"><i data-batch-bar style="width:<?= $jobPercent ?>%"></i></div>
        <div class="summary-strip" style="margin-top:14px"><span class="summary-chip"><strong data-batch-processed><?= (int)$inventoryBatchJob['processed'] ?></strong> of <?= (int)$inventoryBatchJob['total'] ?> processed</span><span class="summary-chip"><strong data-batch-completed><?= (int)$inventoryBatchJob['totals']['completed'] ?></strong> imported</span><span class="summary-chip"><strong data-batch-failed><?= (int)$inventoryBatchJob['totals']['failed'] ?></strong> failed / skipped</span></div>
      </section>
      <script>(()=>{const panel=document.querySelector('[data-fast-batch-job]');if(!panel)return;const csrf=panel.dataset.csrf,total=<?= (int)$inventoryBatchJob['total'] ?>,message=panel.querySelector('[data-batch-message]'),percent=panel.querySelector('[data-batch-percent]'),bar=panel.querySelector('[data-batch-bar]'),processed=panel.querySelector('[data-batch-processed]'),completed=panel.querySelector('[data-batch-completed]'),failed=panel.querySelector('[data-batch-failed]');const next=async()=>{try{const data=new FormData();data.set('csrf',csrf);data.set('action','process_fast_inventory_batch');const response=await fetch('index.php?page=inventory-import',{method:'POST',body:data,credentials:'same-origin'});if(!response.ok)throw new Error(`Server error ${response.status}`);const result=await response.json(),value=Math.min(100,Math.round((result.processed||0)/total*100));processed.textContent=result.processed||0;completed.textContent=result.completed||0;failed.textContent=result.failed||0;percent.textContent=`${value}%`;bar.style.width=`${value}%`;message.textContent=result.file?`${result.status}: ${result.file}`:'Preparing the next workbook…';if(result.done){message.textContent='Batch complete. Loading the final report…';setTimeout(()=>location.reload(),650);return;}setTimeout(next,120);}catch(error){message.textContent=`Processing paused: ${error.message}. Reload this page to resume.`;panel.classList.add('has-error');}};next()})();</script>
      <?php endif; ?>
      <section class="panel">
        <div class="panel-head"><div><h2>Optional legacy Excel migration</h2><p class="subtitle">Use this to migrate an existing DepEd workbook. Ongoing inventory work should be completed through the direct package, asset, personnel, and school profile forms.</p></div><span class="badge pending">Optional tool</span></div>
        <form method="post" enctype="multipart/form-data" data-inventory-processing>
          <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="preview_inventory_workbook">
          <div class="form-grid"><div class="wide"><label>DCP inventory Excel workbooks *</label><input required multiple type="file" name="inventory_files[]" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"><div class="muted" style="margin-top:6px">Select up to 30 standard workbooks. Each file is validated and reviewed separately. Maximum 25 MB per workbook.</div></div></div>
          <div class="fast-import-options"><div><strong>Admin import mode</strong><span>Review is safest; Fast Batch removes every per-school confirmation.</span></div><label><span>Fast Batch matching records</span><select name="fast_overwrite"><option value="1">Update matching records</option><option value="0">Add new records only</option></select></label></div>
          <div class="actions" style="margin-top:18px"><button class="btn secondary" type="submit" name="upload_mode" value="review">Extract and Review</button><button class="btn" type="submit" name="upload_mode" value="fast" onclick="return confirm('Fast Batch Import will validate and import every selected workbook without individual review screens. Continue?')">Fast Batch Import</button></div>
        </form>
        <?php if($inventoryBatchResult): $batchTotals=$inventoryBatchResult['totals']; ?>
        <section class="batch-result-panel"><div class="panel-head"><div><h2>Latest fast batch result</h2><p class="subtitle"><?= e(date('F j, Y g:i A',strtotime($inventoryBatchResult['created_at']))) ?> · <?= e($inventoryBatchResult['mode']) ?></p></div><span class="badge <?= $batchTotals['failed']?'issue':'' ?>"><?= number_format((int)$batchTotals['completed']) ?> completed · <?= number_format((int)$batchTotals['failed']) ?> failed</span></div><div class="summary-strip"><span class="summary-chip"><strong><?= number_format((int)$batchTotals['packages_added']) ?></strong> packages added</span><span class="summary-chip"><strong><?= number_format((int)$batchTotals['packages_updated']) ?></strong> packages updated</span><span class="summary-chip"><strong><?= number_format((int)$batchTotals['assets_added']) ?></strong> assets added</span><span class="summary-chip"><strong><?= number_format((int)$batchTotals['assets_updated']) ?></strong> assets updated</span><span class="summary-chip"><strong><?= number_format((int)$batchTotals['personnel_added']) ?></strong> personnel added</span><span class="summary-chip"><strong><?= number_format((int)$batchTotals['personnel_updated']) ?></strong> personnel updated</span></div><div class="table-wrap"><table><thead><tr><th>Workbook</th><th>School</th><th>Status</th><th>Details</th></tr></thead><tbody><?php foreach($inventoryBatchResult['files'] as $fileResult): ?><tr><td><strong><?= e($fileResult['file']) ?></strong></td><td><?= e($fileResult['school']) ?></td><td><span class="badge <?= $fileResult['status']==='Imported'?'':'issue' ?>"><?= e($fileResult['status']) ?></span></td><td><?= e($fileResult['details']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
        <?php endif; ?>
        <div class="panel" style="margin-top:22px"><h2>Automatically extracted</h2><div class="summary-strip" style="margin-top:14px"><span class="summary-chip">School identity and address</span><span class="summary-chip">DCP and non-DCP equipment</span><span class="summary-chip">All serialized equipment rows</span><span class="summary-chip">Personnel records</span><span class="summary-chip">Costs and warranty dates</span><span class="summary-chip">Locations, accountable persons, and end users</span><span class="summary-chip">Internet connectivity</span></div></div>
      </section>
      <?php else: $pSchool=$inventoryPreview['school'];$registry=$inventoryPreview['registry_school'];$duplicates=$inventoryPreview['duplicate_summary']??['has_duplicates'=>false,'exact_file'=>false,'same_day_upload'=>'','packages'=>0,'assets'=>0,'personnel'=>0,'workbook_asset_duplicates'=>0];$previewValue=array_sum(array_map(static fn(array $a):float=>(float)($a['acquisition_cost']??0),$inventoryPreview['assets']));$previewConnectivity=$inventoryPreview['connectivity']??null;$previewUnderserved=$previewConnectivity&&(((float)($previewConnectivity['min_speed_mbps']??0)>0&&(float)($previewConnectivity['download_speed_mbps']??0)>0&&(float)$previewConnectivity['download_speed_mbps']<(float)$previewConnectivity['min_speed_mbps'])||in_array(strtolower((string)($previewConnectivity['signal_quality']??'')),['poor','weak','very poor','no signal'],true)||in_array(strtolower((string)($previewConnectivity['service_rating']??'')),['poor','bad','very poor'],true));$previewInternetStatus=!$previewConnectivity?'Unserved / no ISP data in workbook':($previewUnderserved?'Underserved':'Connected'); ?>
      <section class="panel">
        <div class="panel-head"><div><h2>Review extracted inventory</h2><p class="subtitle"><?= e($previewFile) ?> · No database changes have been made yet.</p></div><span class="badge">Ready for review<?= $inventoryQueueCount?' · '.$inventoryQueueCount.' queued':'' ?></span></div>
        <div class="cards">
          <div class="card"><span>Matched School</span><strong style="font-size:20px"><?= e($registry['school_name']) ?></strong><small><?= e($pSchool['school_id']) ?> · <?= e($registry['district']) ?></small></div>
          <div class="card"><span>DCP Packages</span><strong><?= number_format(count($inventoryPreview['packages'])) ?></strong><small>unique package and year combinations</small></div>
          <div class="card"><span>Equipment Assets</span><strong><?= number_format(count($inventoryPreview['assets'])) ?></strong><small>equipment rows available in workbook</small></div>
          <div class="card"><span>Personnel Records</span><strong><?= number_format(count($inventoryPreview['personnel']??[])) ?></strong><small>from the Personnel sheet</small></div>
          <div class="card"><span>Recorded Value</span><strong style="font-size:24px">₱<?= number_format($previewValue,2) ?></strong><small>sum of available acquisition costs</small></div>
        </div>
        <?php if(!empty($inventoryPreview['equipment_sheet_empty'])): ?><div class="panel" style="margin:20px 0;border:1px solid #d8c590;background:#fff9ea"><h2>No equipment rows in this workbook</h2><p class="subtitle">The import can continue. School profile, personnel, and internet connectivity data will still be saved; no packages or assets will be added or changed from the blank Equipment sheet.</p></div><?php endif; ?>
        <?php
          $teacherComparison=$inventoryPreview['teacher_comparison']??inventoryTeacherComparison(
              $inventoryPreview['personnel']??[],
              $registry['teacher_count']??null,
              (bool)($inventoryPreview['personnel_sheet_present']??false)
          );
          $teacherComparisonMismatch=$teacherComparison['status']==='lower';
          $teacherComparisonHealthy=in_array($teacherComparison['status'],['match','higher'],true);
          $teacherComparisonBadge=match($teacherComparison['status']){
              'match'=>'Matches previous total',
              'higher'=>'Teacher count increased',
              'lower'=>'Workbook is lower',
              'no-baseline'=>'No previous total',
              default=>'No Personnel sheet',
          };
        ?>
        <div class="panel" style="margin:20px 0;border:1px solid <?= $teacherComparisonMismatch?'#dfaaa2':($teacherComparisonHealthy?'#8fc7b5':'#d8c590') ?>;background:<?= $teacherComparisonMismatch?'#fff4f2':($teacherComparisonHealthy?'#f1fbf7':'#fff9ea') ?>">
          <div class="panel-head"><div><h2>Teacher count reconciliation</h2><p class="subtitle">Compares the previously uploaded school teacher total with distinct active Teaching records extracted from the workbook. Teaching-Related and Non-Teaching personnel are shown separately.</p></div><span class="badge <?= $teacherComparisonMismatch?'issue':($teacherComparisonHealthy?'':'pending') ?>"><?= e($teacherComparisonBadge) ?></span></div>
          <div class="cards">
            <div class="card"><span>Previous Teacher Total</span><strong><?= $teacherComparison['previous_teacher_count']===null?'—':number_format((int)$teacherComparison['previous_teacher_count']) ?></strong><small><?= !empty($registry['teacher_count_updated_at'])?'updated '.e(date('M j, Y',strtotime($registry['teacher_count_updated_at']))):'no prior update date' ?></small></div>
            <div class="card"><span>Workbook Teaching</span><strong><?= number_format((int)$teacherComparison['teaching']) ?></strong><small>active teachers only</small></div>
            <div class="card"><span>Teaching-Related</span><strong><?= number_format((int)$teacherComparison['teaching_related']) ?></strong><small>principals, PSDS, heads, and similar</small></div>
            <div class="card"><span>All Active Personnel</span><strong><?= number_format((int)$teacherComparison['active_total']) ?></strong><small><?= number_format((int)$teacherComparison['non_teaching']) ?> non-teaching<?= (int)$teacherComparison['unclassified']>0?' · '.number_format((int)$teacherComparison['unclassified']).' unclassified':'' ?></small></div>
          </div>
          <?php if($teacherComparisonMismatch): ?><p style="margin-top:14px;color:#9a443b"><strong>Review needed:</strong> the workbook Teaching count is <?= number_format(abs((int)$teacherComparison['difference'])) ?> lower than the previous teacher total. Importing will not overwrite the previous total.</p><?php elseif($teacherComparison['status']==='higher'): ?><p class="subtitle" style="margin-top:14px">The workbook contains <?= number_format((int)$teacherComparison['difference']) ?> more active Teaching record<?= (int)$teacherComparison['difference']===1?'':'s' ?> than the previous total. This increase does not require review.</p><?php elseif($teacherComparison['status']==='no-baseline'): ?><p class="subtitle" style="margin-top:14px">The workbook count is available, but this school has no previously uploaded teacher total to compare against.</p><?php elseif($teacherComparison['status']==='no-sheet'): ?><p class="subtitle" style="margin-top:14px">This workbook does not contain a Personnel sheet, so no teacher comparison can be made.</p><?php endif; ?>
        </div>
        <?php $packageDetection=$inventoryPreview['package_detection']??['inferred_assets'=>0,'unresolved_blank_assets'=>0,'ambiguous_assets'=>0,'protected_non_dcp_assets'=>0,'details'=>[]]; if((int)$packageDetection['inferred_assets']>0 || (int)$packageDetection['unresolved_blank_assets']>0): ?>
        <div class="panel" style="margin:20px 0;border:1px solid #8fc7b5;background:#f1fbf7">
          <h2>Automatic package detection</h2>
          <p class="subtitle">Blank package cells are matched only from an existing property/serial link, one unambiguous brand-model-year assignment in the same workbook, a verified model rule, or one compatible school package receipt. Ambiguous models remain Non-DCP for review.</p>
          <div class="summary-strip"><span class="summary-chip"><strong><?= number_format((int)$packageDetection['inferred_assets']) ?></strong> assets assigned automatically</span><span class="summary-chip"><strong><?= number_format((int)$packageDetection['unresolved_blank_assets']) ?></strong> blank-package assets kept as Non-DCP</span><?php if((int)($packageDetection['ambiguous_assets']??0)>0): ?><span class="summary-chip"><strong><?= number_format((int)$packageDetection['ambiguous_assets']) ?></strong> ambiguous model assignments</span><?php endif; ?><?php if((int)($packageDetection['protected_non_dcp_assets']??0)>0): ?><span class="summary-chip"><strong><?= number_format((int)$packageDetection['protected_non_dcp_assets']) ?></strong> explicitly marked Non-DCP</span><?php endif; ?></div>
          <?php if(!empty($packageDetection['details'])): ?><p class="muted" style="margin-top:12px"><?= e(implode(' · ',$packageDetection['details'])) ?></p><?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if($duplicates['has_duplicates']): ?>
        <div class="panel" style="margin:20px 0;border:1px solid #c69a45;background:#fff9ea">
          <h2><?= $duplicates['exact_file']?'Warning: this Excel workbook was already uploaded':((int)($duplicates['workbook_asset_duplicates']??0)>0?'Repeated equipment identifiers were found':'Existing matching records were found') ?></h2>
          <?php if(!empty($duplicates['same_day_upload'])): ?><p><strong>Previous upload:</strong> <?= e(date('F j, Y g:i A',strtotime($duplicates['same_day_upload']))) ?>. Confirm only if you intend to update it again today.</p><?php endif; ?>
          <p class="subtitle">Nothing has been changed. Choose whether to update the matching records or keep them and add only new records.</p>
          <div class="summary-strip"><span class="summary-chip"><strong><?= number_format((int)$duplicates['packages']) ?></strong> matching packages</span><span class="summary-chip"><strong><?= number_format((int)$duplicates['assets']) ?></strong> matching equipment items</span><span class="summary-chip"><strong><?= number_format((int)$duplicates['personnel']) ?></strong> matching personnel</span><?php if((int)($duplicates['workbook_asset_duplicates']??0)>0): ?><span class="summary-chip"><strong><?= number_format((int)$duplicates['workbook_asset_duplicates']) ?></strong> repeated property/serial rows inside workbook</span><?php endif; ?></div>
        </div>
        <?php endif; ?>
        <div class="table-wrap"><table><thead><tr><th>Year</th><th>Canonical Package</th><th>Source Name</th><th>Package Qty</th><th>Serialized Items</th><th>Date</th><th>Condition</th></tr></thead><tbody>
          <?php foreach($inventoryPreview['packages'] as $package): ?><tr><td><?= e(packageYear($package['program_year'])) ?></td><td class="school-name"><?= e($package['package_type']) ?></td><td><?= e($package['source_name']) ?></td><td><?= number_format((int)$package['quantity']) ?></td><td><?= number_format((int)$package['asset_count']) ?></td><td><?= e(packageDate($package['date_received'])) ?></td><td><span class="badge <?= statusClass($package['functionality_status']) ?>"><?= e($package['functionality_status']) ?></span></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <div class="panel" style="margin-top:20px"><h2>School profile preview</h2><div class="detail-grid" style="margin-top:14px"><div><span>Workbook school</span><strong><?= e($pSchool['school_name']) ?> · <?= e($pSchool['school_id']) ?></strong></div><div><span>Registry match</span><strong><?= e($registry['school_name']) ?> · Area <?= e($registry['area']) ?></strong></div><div><span>Address</span><strong><?= e($pSchool['complete_address']?:'Not recorded') ?></strong></div><div><span>School head</span><strong><?= e(properCaseName($pSchool['school_head'])?:'Not recorded') ?></strong></div><div><span>Inventory clerk</span><strong><?= e(properCaseName($pSchool['inventory_clerk'])?:'Not recorded') ?></strong></div><div><span>Internet provider</span><strong><?= e($inventoryPreview['connectivity']['isp']??'Not recorded') ?></strong></div></div></div>
        <div class="panel" style="margin-top:20px"><div class="panel-head"><div><h2>Internet access extracted from Excel</h2><p class="subtitle">From the ISP Account and ISP Speed Test Results sheets in <?= e($previewFile) ?>.</p></div><span class="badge <?= $previewInternetStatus==='Underserved'?'issue':'' ?>"><?= e($previewInternetStatus) ?></span></div><div class="detail-grid"><div><span>Provider</span><strong><?= e($previewConnectivity['isp']??'Not recorded') ?></strong></div><div><span>Connection type</span><strong><?= e($previewConnectivity['connection_type']??'Not recorded') ?></strong></div><div><span>Subscribed speed</span><strong><?= $previewConnectivity?number_format((float)$previewConnectivity['min_speed_mbps'],2).'–'.number_format((float)$previewConnectivity['max_speed_mbps'],2).' Mbps':'Not recorded' ?></strong></div><div><span>Measured speed</span><strong><?= $previewConnectivity?number_format((float)($previewConnectivity['download_speed_mbps']??0),2).' ↓ / '.number_format((float)($previewConnectivity['upload_speed_mbps']??0),2).' ↑ Mbps':'Not tested' ?></strong></div><div><span>Signal quality</span><strong><?= e($previewConnectivity['signal_quality']??'Not recorded') ?></strong></div><div><span>Service rating</span><strong><?= e($previewConnectivity['service_rating']??'Not rated') ?></strong></div></div></div>
        <div class="actions">
          <?php if($duplicates['has_duplicates']): ?>
          <form method="post"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="confirm_inventory_import"><input type="hidden" name="overwrite_existing" value="1"><button class="btn" type="submit" onclick="return confirm('Update all matching records with values from this Excel file and add new records?')">Overwrite / Update Existing</button></form>
          <form method="post"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="confirm_inventory_import"><input type="hidden" name="overwrite_existing" value="0"><button class="btn secondary" type="submit" onclick="return confirm('Keep all existing records unchanged and import only records that are new?')">Import New Records Only</button></form>
          <?php else: ?>
          <form method="post"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="confirm_inventory_import"><input type="hidden" name="overwrite_existing" value="1"><button class="btn" type="submit" onclick="return confirm('Import this school profile, packages, equipment, and personnel?')">Confirm and Import</button></form>
          <?php endif; ?>
          <form method="post"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="cancel_inventory_import"><button class="btn secondary" type="submit">Cancel Preview</button></form>
        </div>
      </section>
      <?php endif; ?>

    <?php elseif ($page === 'bulk-upload'): ?>
      <section class="panel">
        <div class="panel-head">
          <div><h2>Upload receipt records</h2><p class="subtitle">Use one row for each school, program year, and package type.</p></div>
          <a class="btn secondary" href="index.php?action=download_bulk_template">Download CSV Template</a>
        </div>
        <div class="summary-strip">
          <span class="summary-chip">Required: <strong>School ID, Program Year, Package Type, Quantity</strong></span>
          <span class="summary-chip">Optional: Date Received, Funding Source, Status, Functionality Status, Remarks</span>
        </div>
        <form method="post" enctype="multipart/form-data">
          <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
          <input type="hidden" name="action" value="bulk_upload_receipts">
          <div class="form-grid">
            <div class="wide"><label for="csv_file">CSV file *</label><input required id="csv_file" type="file" name="csv_file" accept=".csv,text/csv"></div>
          </div>
          <div class="actions" style="margin-top:18px"><button class="btn" type="submit">Upload and Import CSV</button><a class="btn secondary" href="index.php?page=ledger">Return to Ledger</a></div>
        </form>
        <div class="panel" style="margin-top:22px">
          <h2>Import rules</h2>
          <p class="subtitle">School IDs must already exist in the School Registry. Dates must use YYYY-MM-DD. If the same school, year, and package type already exists, the existing record is updated instead of creating a duplicate.</p>
        </div>
      </section>

    <?php elseif ($page === 'receipt-form'):
        $id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT); $record=null;
        if($id){$stmt=$pdo->prepare('SELECT * FROM receipts WHERE id=?');$stmt->execute([$id]);$record=$stmt->fetch();}
        $documents=[];
        if($id){$stmt=$pdo->prepare('SELECT * FROM receipt_documents WHERE receipt_id=? ORDER BY uploaded_at DESC,id DESC');$stmt->execute([$id]);$documents=$stmt->fetchAll();}
        $schools=$pdo->query('SELECT id,school_id,school_name,district FROM schools ORDER BY school_name')->fetchAll();
        $preselectedSchoolId = (int)($record['school_id'] ?? filter_input(INPUT_GET, 'school_id', FILTER_VALIDATE_INT) ?: 0);
        $receiptReturnUrl = requestReturnUrl($preselectedSchoolId ? 'index.php?page=school-profile&id='.$preselectedSchoolId.'&section=packages' : 'index.php?page=ledger');
    ?>
      <section class="panel">
        <form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="save_receipt"><input type="hidden" name="return_url" value="<?= e($receiptReturnUrl) ?>"><input type="hidden" name="id" value="<?= e((string)($record['id']??'')) ?>">
          <div class="form-grid">
            <div class="wide"><label for="school_id">Recipient school *</label><select required id="school_id" name="school_id"><option value="">Select a school</option><?php foreach($schools as $school): ?><option value="<?= $school['id'] ?>" <?= $preselectedSchoolId===(int)$school['id']?'selected':'' ?>><?= e($school['school_name'].' · '.$school['school_id'].' · '.$school['district']) ?></option><?php endforeach; ?></select></div>
            <div><label>Program year *</label><input required type="number" min="2015" max="<?= date('Y')+1 ?>" name="program_year" value="<?= e((string)($record['program_year']??date('Y'))) ?>"></div>
            <div><label>Date received *</label><input required type="date" name="date_received" value="<?= e($record['date_received']??date('Y-m-d')) ?>"></div>
            <div><label>Package type *</label><input required name="package_type" list="package-types" value="<?= e($record['package_type']??'') ?>" placeholder="e.g. E-Classroom Package"></div>
            <div><label>Quantity *</label><input required type="number" min="1" name="quantity" value="<?= e((string)($record['quantity']??1)) ?>"></div>
            <div><label>Funding source</label><input name="funding_source" value="<?= e($record['funding_source']??'') ?>" placeholder="e.g. GAA 2024"></div>
            <div><label>Monitoring status *</label><select name="status"><?php foreach(['Received','For Inspection','Pending Documentation','With Issue','Returned'] as $s): ?><option <?= ($record['status']??'Received')===$s?'selected':'' ?>><?= e($s) ?></option><?php endforeach; ?></select></div>
            <div><label>Functionality status *</label><select name="functionality_status"><?php foreach(['Not Yet Inspected','Functional','Partially Functional','For Repair','Unserviceable','For Replacement'] as $s): ?><option <?= ($record['functionality_status']??'Not Yet Inspected')===$s?'selected':'' ?>><?= e($s) ?></option><?php endforeach; ?></select></div>
            <div class="wide"><label>Remarks</label><textarea name="remarks" rows="4" placeholder="Serial numbers, condition, missing documents, or follow-up notes"><?= e($record['remarks']??'') ?></textarea></div>
            <div class="wide"><label for="documents">Supporting documents</label><input id="documents" type="file" name="documents[]" multiple accept=".pdf,.doc,.docx,.xls,.xlsx,.csv,.jpg,.jpeg,.png"><div class="muted" style="margin-top:6px">PDF, Word, Excel, CSV, JPG, or PNG. Maximum 10 MB per file.</div></div>
          </div>
          <datalist id="package-types"><option value="E-Classroom Package"><option value="Laptop Package"><option value="Computer Laboratory Package"><option value="Smart TV Package"><option value="Network Equipment Package"><option value="Teacher ICT Package"></datalist>
          <div class="actions" style="margin-top:18px"><button class="btn" type="submit"><?= $record?'Update':'Save' ?> Receipt</button><a class="btn secondary" href="<?= e($receiptReturnUrl) ?>">Cancel</a></div>
        </form>
        <?php if($documents): ?>
          <div class="document-list">
            <h2>Attached documents</h2>
            <?php foreach($documents as $document): ?>
              <div class="document-row">
                <div><a class="school-name" href="index.php?action=download_document&id=<?= $document['id'] ?>"><?= e($document['original_name']) ?></a><div class="muted"><?= number_format((int)$document['file_size']/1024,1) ?> KB · Uploaded <?= e(date('F j, Y',strtotime($document['uploaded_at']))) ?></div></div>
                <form method="post" onsubmit="return confirm('Remove this document?')"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="delete_document"><input type="hidden" name="return_url" value="<?= e($receiptReturnUrl) ?>"><input type="hidden" name="document_id" value="<?= $document['id'] ?>"><input type="hidden" name="receipt_id" value="<?= $id ?>"><button class="btn danger small" type="submit">Remove</button></form>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>

    <?php elseif ($page === 'asset-bulk-upload'):
        $selectedReceipt=(int)(filter_input(INPUT_GET,'receipt_id',FILTER_VALIDATE_INT)?:0);
        $receiptOptions=schoolPackageOptions($pdo,$selectedReceipt);
        $schoolChoices=$pdo->query('SELECT school_id,school_name FROM schools ORDER BY school_id')->fetchAll();
        $selectedSchoolCode=(string)($receiptOptions[0]['school_id']??'');
        $selectedPackage=null;
        if($selectedReceipt){foreach($receiptOptions as $option){if((int)$option['id']===$selectedReceipt){$selectedPackage=$option;break;}}}
        $assetBulkReturnUrl=requestReturnUrl($selectedPackage?'index.php?page=school-profile&id='.(int)$pdo->query('SELECT school_id FROM receipts WHERE id='.(int)$selectedReceipt)->fetchColumn().'&section=assets':'index.php?page=asset-bulk-upload'.($selectedReceipt?'&receipt_id='.$selectedReceipt:''));
    ?>
      <section class="panel">
        <div class="panel-head"><div><h2>Import multiple items into one package</h2><p class="subtitle">Choose the package once; every CSV row will be linked to that package and school.</p></div><a class="btn secondary" href="index.php?action=download_asset_template">Download Asset CSV Template</a></div>
        <?php if($selectedPackage): ?><div class="summary-strip"><span class="summary-chip"><strong><?= e($selectedPackage['school_name']) ?></strong> · <?= e($selectedPackage['school_id']) ?></span><span class="summary-chip"><strong><?= e(packageYear($selectedPackage['program_year'])) ?></strong> · <?= e($selectedPackage['package_type']) ?></span><span class="summary-chip"><strong><?= number_format((int)$selectedPackage['asset_count']) ?></strong> assets currently recorded</span></div><?php endif; ?>
        <datalist id="asset-school-ids"><?php foreach($schoolChoices as $schoolChoice): ?><option value="<?= e($schoolChoice['school_id']) ?>"><?= e($schoolChoice['school_name']) ?></option><?php endforeach; ?></datalist>
        <form method="post" enctype="multipart/form-data" data-school-picker>
          <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="bulk_upload_assets"><input type="hidden" name="return_url" value="<?= e($assetBulkReturnUrl) ?>">
          <div class="form-grid">
            <div><label>School ID *</label><input required class="school-id-entry" list="asset-school-ids" value="<?= e($selectedSchoolCode) ?>" autocomplete="off" placeholder="Type or scan School ID"></div>
            <div><label>Selected school</label><input class="school-name-display" value="" readonly placeholder="Enter a valid School ID"></div>
            <div class="wide"><label>Target school package *</label><select required name="receipt_id" class="school-package-select" data-selected="<?= $selectedReceipt ?>"><option value="">Enter School ID first</option><?php foreach($receiptOptions as $option): ?><option value="<?= $option['id'] ?>" data-school-code="<?= e($option['school_id']) ?>" data-school-name="<?= e($option['school_name']) ?>" <?= $selectedReceipt===(int)$option['id']?'selected':'' ?>><?= e(packageYear($option['program_year']).' · '.$option['package_type']) ?></option><?php endforeach; ?></select><small class="field-hint package-picker-status">Only packages belonging to the School ID will be shown.</small></div>
            <div class="wide"><label>Asset CSV file *</label><input required type="file" name="csv_file" accept=".csv,text/csv"></div>
          </div>
          <div class="actions" style="margin-top:18px"><button class="btn" type="submit">Upload Assets to Package</button><a class="btn secondary" href="<?= e($assetBulkReturnUrl) ?>"><?= $selectedPackage?'Return to School':'Cancel' ?></a></div>
        </form>
        <div class="panel" style="margin-top:22px">
          <h2>CSV rules</h2>
          <p class="subtitle">Item Type is required. Every row must also have a Property No or Serial No. Dates use YYYY-MM-DD. Existing assets with the same property or serial number are updated and moved under the selected package instead of duplicated.</p>
          <div class="summary-strip" style="margin-top:14px"><span class="summary-chip">Property No</span><span class="summary-chip">Serial No</span><span class="summary-chip">Item Type *</span><span class="summary-chip">Brand / Model</span><span class="summary-chip">Cost / Dates</span><span class="summary-chip">Location / Accountable Person / End User</span><span class="summary-chip">Condition / Disposition</span></div>
        </div>
      </section>

    <?php elseif ($page === 'asset-form'):
        $assetId=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT);$asset=null;
        if($assetId){$stmt=$pdo->prepare('SELECT * FROM receipt_assets WHERE id=?');$stmt->execute([$assetId]);$asset=$stmt->fetch();}
        $selectedReceipt=(int)($asset['receipt_id']??filter_input(INPUT_GET,'receipt_id',FILTER_VALIDATE_INT)?:0);
        $receiptOptions=schoolPackageOptions($pdo,$selectedReceipt);
        $schoolChoices=$pdo->query('SELECT school_id,school_name FROM schools ORDER BY school_id')->fetchAll();
        $assetMode=$asset?'individual':(($_GET['mode']??'individual')==='bulk'?'bulk':'individual');
        $selectedSchoolCode='';
        foreach($receiptOptions as $option){if((int)$option['id']===$selectedReceipt){$selectedSchoolCode=(string)$option['school_id'];break;}}
        $assetReturnSchoolId=0;
        if($asset){$assetReturnSchoolId=(int)($asset['school_id']??0);}
        elseif($selectedReceipt){$assetSchoolStmt=$pdo->prepare('SELECT school_id FROM receipts WHERE id=?');$assetSchoolStmt->execute([$selectedReceipt]);$assetReturnSchoolId=(int)($assetSchoolStmt->fetchColumn()?:0);}
        $assetReturnUrl=requestReturnUrl($assetReturnSchoolId?'index.php?page=school-profile&id='.$assetReturnSchoolId.'&section=assets':'index.php?page=ledger');
    ?>
      <?php if(!$asset): ?><div class="asset-mode-switch"><a class="asset-mode <?= $assetMode==='individual'?'active':'' ?>" href="<?= e(withReturnUrl('index.php?page=asset-form&mode=individual'.($selectedReceipt?'&receipt_id='.$selectedReceipt:''),$assetReturnUrl)) ?>"><strong>Individual Item</strong><span>Scan and enter one asset</span></a><a class="asset-mode <?= $assetMode==='bulk'?'active':'' ?>" href="<?= e(withReturnUrl('index.php?page=asset-form&mode=bulk'.($selectedReceipt?'&receipt_id='.$selectedReceipt:''),$assetReturnUrl)) ?>"><strong>Bulk Serial Entry</strong><span>Same package and model, multiple serials</span></a></div><?php endif; ?>
      <datalist id="asset-school-ids"><?php foreach($schoolChoices as $schoolChoice): ?><option value="<?= e($schoolChoice['school_id']) ?>"><?= e($schoolChoice['school_name']) ?></option><?php endforeach; ?></datalist>
      <?php if($assetMode==='individual'): ?>
      <section class="panel">
        <div class="panel-head"><div><h2><?= $asset?'Update individual asset':'Add individual asset' ?></h2><p class="subtitle">Type or scan the School ID first, select its package, then scan and enter this item's information.</p></div></div>
        <form method="post" data-school-picker><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="save_asset"><input type="hidden" name="return_url" value="<?= e($assetReturnUrl) ?>"><input type="hidden" name="id" value="<?= e((string)($asset['id']??'')) ?>">
          <div class="form-grid">
            <div><label>School ID *</label><input required class="school-id-entry" list="asset-school-ids" value="<?= e($selectedSchoolCode) ?>" autocomplete="off" placeholder="Type or scan School ID" <?= $asset?'readonly':'' ?>></div>
            <div><label>Selected school</label><input class="school-name-display" value="" readonly placeholder="Enter a valid School ID"></div>
            <div class="wide"><label>School package *</label><select required name="receipt_id" class="school-package-select" data-selected="<?= $selectedReceipt ?>"><option value="">Enter School ID first</option><?php foreach($receiptOptions as $option): ?><option value="<?= $option['id'] ?>" data-school-code="<?= e($option['school_id']) ?>" data-school-name="<?= e($option['school_name']) ?>" <?= $selectedReceipt===(int)$option['id']?'selected':'' ?>><?= e(packageYear($option['program_year']).' · '.$option['package_type']) ?></option><?php endforeach; ?></select><small class="field-hint package-picker-status">Only packages belonging to the School ID will be shown.</small></div>
            <div><label>Item type *</label><input required name="item_type" value="<?= e($asset['item_type']??'') ?>" placeholder="e.g. Smart TV"></div>
            <div><label>Condition *</label><select name="condition_status"><?php foreach(['Not Yet Inspected','Serviceable','Functional','Partially Functional','For Repair','Unserviceable','For Replacement'] as $condition): ?><option <?= ($asset['condition_status']??'Not Yet Inspected')===$condition?'selected':'' ?>><?= e($condition) ?></option><?php endforeach; ?></select></div>
            <div><label>Property number <?= !$asset?'(automatic)':'' ?></label><input name="property_no" value="<?= e($asset['property_no']??'') ?>" <?= !$asset?'readonly placeholder="Generated when the asset is saved"':'' ?>><small class="field-hint"><?= $asset?'You may correct the existing property number.':'Format: ICT–School ID–Year–Sequence' ?></small></div>
            <div class="serial-lookup" data-serial-lookup data-lookup-url="index.php?action=lookup_serial" data-lookup-mode="asset" data-edit-url="<?= e(withReturnUrl('index.php?page=asset-form', $assetReturnUrl)) ?>&amp;id="><label for="asset-serial-no">Serial number / barcode</label><div class="serial-lookup-row"><input id="asset-serial-no" name="serial_no" value="<?= e($asset['serial_no']??'') ?>" <?= !$asset?'autofocus':'' ?> autocomplete="off" placeholder="Scan barcode or type serial" data-serial-input<?= $asset?' data-lookup-disabled="1"':'' ?>><?php if(!$asset): ?><button class="btn secondary small" type="button" data-serial-lookup-button>Look up</button><?php endif; ?></div><small class="field-hint">USB barcode scanners can scan directly into this field; Enter runs the lookup.</small><div class="serial-lookup-status" data-serial-lookup-status role="status" aria-live="polite"></div></div>
            <div><label>Brand / Manufacturer</label><input name="brand" value="<?= e($asset['brand']??'') ?>"></div>
            <div><label>Model</label><input name="model" value="<?= e($asset['model']??'') ?>"></div>
            <div><label>Acquisition cost</label><input type="number" min="0" step="0.01" name="acquisition_cost" value="<?= e((string)($asset['acquisition_cost']??'')) ?>"></div>
            <div><label>Date received</label><input type="date" name="received_date" value="<?= e($asset['received_date']??'') ?>"></div>
            <div><label>Warranty end date</label><input type="date" name="warranty_end" value="<?= e($asset['warranty_end']??'') ?>"></div>
            <div><label>Current location</label><input name="current_location" value="<?= e($asset['current_location']??'') ?>"></div>
            <div><label>Accountable person / officer</label><input name="accountable_officer" value="<?= e(properCaseName($asset['accountable_officer']??'')) ?>"></div>
            <div><label>End user</label><input name="end_user" value="<?= e(properCaseName($asset['end_user']??'')) ?>"></div>
            <div><label>Supplier</label><input name="supplier" value="<?= e($asset['supplier']??'') ?>"></div>
            <div><label>Disposition status</label><input name="disposition_status" value="<?= e($asset['disposition_status']??'') ?>" placeholder="e.g. Transferred"></div>
            <div class="wide"><label>Specifications</label><textarea name="specifications" rows="3"><?= e($asset['specifications']??'') ?></textarea></div>
            <div class="wide"><label>Remarks</label><textarea name="remarks" rows="3"><?= e($asset['remarks']??'') ?></textarea></div>
          </div>
          <div class="actions" style="margin-top:18px"><button class="btn" type="submit"><?= $asset?'Update':'Save' ?> Asset</button><a class="btn secondary" href="<?= e($assetReturnUrl) ?>">Cancel</a></div>
        </form>
      </section>
      <?php endif; ?>

      <?php if(!$asset && $assetMode==='bulk'): ?>
      <section class="panel scanner-panel" id="bulk-scanner">
        <div class="panel-head"><div><h2>Bulk serial-number entry</h2><p class="subtitle">Enter the shared package and model details once, then scan, paste, or type every serial number for the matching equipment.</p></div><span class="badge pending">Scan or paste ready</span></div>
        <form method="post" id="bulk-scan-form" data-school-picker><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="save_scanned_assets"><input type="hidden" name="return_url" value="<?= e($assetReturnUrl) ?>">
          <div class="form-grid">
            <div><label>School ID *</label><input required class="school-id-entry" list="asset-school-ids" value="<?= e($selectedSchoolCode) ?>" autocomplete="off" placeholder="Type or scan School ID"></div>
            <div><label>Selected school</label><input class="school-name-display" value="" readonly placeholder="Enter a valid School ID"></div>
            <div class="wide"><label>School package *</label><select required name="receipt_id" class="school-package-select" data-selected="<?= $selectedReceipt ?>"><option value="">Enter School ID first</option><?php foreach($receiptOptions as $option): ?><option value="<?= $option['id'] ?>" data-school-code="<?= e($option['school_id']) ?>" data-school-name="<?= e($option['school_name']) ?>" <?= $selectedReceipt===(int)$option['id']?'selected':'' ?>><?= e(packageYear($option['program_year']).' · '.$option['package_type']) ?></option><?php endforeach; ?></select><small class="field-hint package-picker-status">Only packages belonging to the School ID will be shown.</small></div>
            <div><label>Item type *</label><input required name="item_type" placeholder="e.g. Laptop Computer"></div>
            <div><label>Brand / Manufacturer</label><input name="brand" placeholder="e.g. Acer"></div>
            <div><label>Model *</label><input required name="model" placeholder="Same model for all scans"></div>
            <div><label>Condition *</label><select name="condition_status"><?php foreach(['Not Yet Inspected','Serviceable','Functional','Partially Functional','For Repair','Unserviceable','For Replacement'] as $condition): ?><option><?= e($condition) ?></option><?php endforeach; ?></select></div>
            <div><label>Acquisition cost per item</label><input type="number" min="0" step="0.01" name="acquisition_cost"></div>
            <div><label>Date received</label><input type="date" name="received_date"></div>
            <div><label>Warranty end date</label><input type="date" name="warranty_end"></div>
            <div><label>Current location</label><input name="current_location"></div>
            <div><label>Accountable person / officer</label><input name="accountable_officer"></div>
            <div><label>End user</label><input name="end_user"></div>
            <div><label>Supplier</label><input name="supplier"></div>
            <div><label>Disposition status</label><input name="disposition_status"></div>
            <div class="wide"><label>Specifications</label><textarea name="specifications" rows="2"></textarea></div>
            <div class="wide"><label>Remarks</label><textarea name="remarks" rows="2"></textarea></div>
          </div>
          <div class="scan-workspace">
            <div class="scan-entry"><label for="barcode-scan-input">Scan, paste, or type serial numbers</label><div class="scan-input-row"><textarea id="barcode-scan-input" rows="3" autocomplete="off" placeholder="One serial per line, or separate with commas or semicolons"></textarea><button class="btn secondary" type="button" id="add-scan-button">Add serials</button></div><p class="subtitle">Most USB scanners send Enter automatically. You can also paste serials separated by commas, semicolons, or new lines.</p></div>
            <div class="scan-counter"><strong id="scan-count">0</strong><span>unique serials scanned</span></div>
            <div class="scan-list-wrap"><div class="scan-list" id="scan-list"><div class="empty">No serial numbers scanned yet.</div></div></div>
            <textarea class="scan-serial-storage" required name="serial_numbers" id="serial-numbers" aria-label="Scanned serial numbers"></textarea>
          </div>
          <div class="actions" style="margin-top:18px"><button class="btn" type="submit">Add All Listed Assets</button><button class="btn secondary" type="button" id="clear-scans">Clear serials</button></div>
        </form>
      </section>
      <script>
      (()=>{
        const input=document.getElementById('barcode-scan-input'),storage=document.getElementById('serial-numbers'),list=document.getElementById('scan-list'),count=document.getElementById('scan-count');
        if(!input)return;
        const serials=new Map();
        const render=()=>{storage.value=[...serials.values()].join('\n');count.textContent=serials.size;list.innerHTML=serials.size?[...serials.entries()].map(([key,serial])=>`<div class="scan-chip"><span>${serial.replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]))}</span><button type="button" data-remove="${key.replace(/"/g,'&quot;')}" aria-label="Remove ${serial.replace(/"/g,'&quot;')}">&times;</button></div>`).join(''):'<div class="empty">No serial numbers scanned yet.</div>';};
        const add=()=>{input.value.split(/[\r\n,;]+/).forEach(value=>{const serial=value.trim(),key=serial.toLowerCase();if(serial&&!serials.has(key))serials.set(key,serial);});input.value='';render();input.focus();};
        input.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();add();}});
        document.getElementById('add-scan-button').addEventListener('click',add);
        document.getElementById('clear-scans').addEventListener('click',()=>{serials.clear();render();input.focus();});
        list.addEventListener('click',event=>{const button=event.target.closest('[data-remove]');if(button){serials.delete(button.dataset.remove);render();input.focus();}});
        document.getElementById('bulk-scan-form').addEventListener('submit',event=>{add();if(!serials.size){event.preventDefault();input.focus();alert('Scan at least one serial number before saving.');}});
      })();
      </script>
      <?php endif; ?>

    <?php elseif ($page === 'reports'):
        $annual=$pdo->query('SELECT r.program_year,COUNT(*) ledger_entries,COUNT(DISTINCT r.school_id) schools,SUM(r.quantity) packages FROM receipts r GROUP BY r.program_year ORDER BY r.program_year DESC')->fetchAll();
        $districtReport=$pdo->query('SELECT s.district,COUNT(DISTINCT s.id) total_schools,COUNT(DISTINCT r.school_id) recipient_schools,COALESCE(SUM(r.quantity),0) packages FROM schools s LEFT JOIN receipts r ON r.school_id=s.id GROUP BY s.district ORDER BY recipient_schools DESC,s.district')->fetchAll();
        $areaReport=$pdo->query('SELECT s.area,COUNT(DISTINCT s.id) total_schools,COUNT(DISTINCT r.school_id) recipient_schools,COALESCE(SUM(r.quantity),0) packages FROM schools s LEFT JOIN receipts r ON r.school_id=s.id WHERE s.area <> "" GROUP BY s.area ORDER BY (s.area+0),s.area')->fetchAll();
        $schoolRegistryCount=(int)$pdo->query('SELECT COUNT(*) FROM schools')->fetchColumn();
    ?>
      <section class="panel"><div class="panel-head"><div><h2>Complete school registry report</h2><p class="subtitle">Download every school in the registry with classification, teacher totals, inventory upload status, and DCP coverage.</p></div><a class="btn" href="index.php?action=export_school_list"><span class="button-icon-symbol" aria-hidden="true">download</span>Generate All Schools Excel Report</a></div><div class="summary-strip"><span class="summary-chip"><strong><?= number_format($schoolRegistryCount) ?></strong> schools will be included</span><span class="summary-chip">No pagination · all registry records</span></div></section>
      <section class="panel"><div class="panel-head"><div><h2>Functional computers by funding source</h2><p class="subtitle">Generate the 204-column Region VIII validation format using functional desktops, laptops, tablets, and tablet PCs recorded in the division inventory.</p></div><div class="actions"><a class="btn" href="index.php?action=export_r8_functional_computers&amp;school_year=2025-2026&amp;scope=requested"><span class="button-icon-symbol" aria-hidden="true">download</span>Generate Selected 254 Schools</a><a class="btn secondary" href="index.php?action=export_r8_functional_computers&amp;school_year=2025-2026"><span class="button-icon-symbol" aria-hidden="true">download</span>All Schools</a></div></div><div class="summary-strip"><span class="summary-chip"><strong>254</strong> requested schools</span><span class="summary-chip">SY 2025-2026 format</span><span class="summary-chip">Functional and Serviceable assets only</span><span class="summary-chip">Recorded funding source with DCP package detection</span></div></section>
      <div class="grid-2">
        <section class="panel"><div class="panel-head"><h2>Annual DCP summary</h2><a class="btn secondary small" href="index.php?action=export">Export full ledger</a></div><div class="table-wrap"><table><thead><tr><th>Year</th><th>Ledger Entries</th><th>Recipient Schools</th><th>Packages</th></tr></thead><tbody><?php foreach($annual as $row): ?><tr><td class="school-name"><?= e(packageYear($row['program_year'])) ?></td><td><?= number_format((int)$row['ledger_entries']) ?></td><td><?= number_format((int)$row['schools']) ?></td><td><?= number_format((int)$row['packages']) ?></td></tr><?php endforeach; ?><?php if(!$annual): ?><tr><td colspan="4" class="empty">No annual data yet.</td></tr><?php endif; ?></tbody></table></div></section>
        <section class="panel"><div class="panel-head"><h2>Monitoring guide</h2></div><div class="statline"><span>Received</span><span class="badge">Completed delivery</span></div><div class="statline"><span>For Inspection</span><span class="badge pending">Validate package</span></div><div class="statline"><span>Pending Documentation</span><span class="badge pending">Follow up</span></div><div class="statline"><span>With Issue / Returned</span><span class="badge issue">Needs action</span></div></section>
      </div>
      <section class="panel"><div class="panel-head"><h2>Coverage by area</h2></div><div class="table-wrap"><table><thead><tr><th>Area</th><th>Registered Schools</th><th>Recipient Schools</th><th>Coverage</th><th>Packages</th></tr></thead><tbody><?php foreach($areaReport as $row): $rate=$row['total_schools']?round($row['recipient_schools']/$row['total_schools']*100,1):0; ?><tr><td class="school-name">Area <?= e($row['area']) ?></td><td><?= number_format((int)$row['total_schools']) ?></td><td><?= number_format((int)$row['recipient_schools']) ?></td><td><?= $rate ?>%</td><td><?= number_format((int)$row['packages']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
      <section class="panel"><div class="panel-head"><h2>Coverage by district</h2></div><div class="table-wrap"><table><thead><tr><th>District</th><th>Master Schools</th><th>Recipient Schools</th><th>Coverage</th><th>Packages</th></tr></thead><tbody><?php foreach($districtReport as $row): $rate=$row['total_schools']?round($row['recipient_schools']/$row['total_schools']*100,1):0; ?><tr><td class="school-name"><?= e($row['district']) ?></td><td><?= number_format((int)$row['total_schools']) ?></td><td><?= number_format((int)$row['recipient_schools']) ?></td><td><?= $rate ?>%</td><td><?= number_format((int)$row['packages']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
    <?php endif; ?>
  </main>
</div>
<script>
(()=>{const form=document.getElementById('admin-asset-bulk-form');if(!form)return;const options=<?= json_encode(array_map(static fn(array $r):array=>['id'=>(int)$r['id'],'label'=>$r['package_type'].' - '.packageYear($r['program_year'])],$receipts ?? []),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;const grid=form.querySelector('.form-grid');if(!grid)return;const type=document.createElement('div');type.innerHTML='<label><input type="checkbox" name="apply_fields[]" value="item_type"> Asset type</label><input name="item_type" aria-label="New asset type" placeholder="Laptop, Smart TV, External Hard Drive">';const pkg=document.createElement('div');pkg.innerHTML='<label><input type="checkbox" name="apply_fields[]" value="receipt_id"> Package</label><select name="receipt_id" aria-label="New package">'+options.map(x=>`<option value="${x.id}">${x.label}</option>`).join('')+'</select>';grid.prepend(pkg);grid.prepend(type)})();
</script>
<script>
(()=>{const form=document.getElementById('admin-asset-bulk-form');if(!form)return;const table=form.nextElementSibling?.querySelector('table');if(!table)return;table.querySelectorAll('tbody tr').forEach(row=>{const link=row.querySelector('a[href*="page=asset-form&id="]');if(!link)return;const id=new URL(link.href).searchParams.get('id');const cells=row.cells;const key=((cells[2]?.textContent||'')+'|'+(cells[0]?.textContent||'')).replace(/\s+/g,' ').toLowerCase().trim();const td=document.createElement('td');td.innerHTML=`<input form="admin-asset-bulk-form" type="checkbox" name="asset_ids[]" value="${id}" data-asset-select aria-label="Select this item" data-model-key="${key.replace(/"/g,'&quot;')}">`;row.prepend(td)});const boxes=()=>[...document.querySelectorAll('[data-asset-select]')];const count=()=>{form.querySelector('[data-bulk-count]').textContent=boxes().filter(x=>x.checked).length};document.addEventListener('change',e=>{if(e.target.matches('[data-asset-select]'))count()});form.querySelector('[data-select-all-assets]').onclick=()=>{boxes().forEach(x=>x.checked=true);count()};form.querySelector('[data-clear-assets]').onclick=()=>{boxes().forEach(x=>x.checked=false);count()};form.querySelector('[data-select-same-model]').onclick=()=>{const seed=boxes().find(x=>x.checked);if(!seed){alert('Select one asset first.');return}boxes().forEach(x=>x.checked=x.dataset.modelKey===seed.dataset.modelKey);count()}})();
</script>
<script>
(()=>{const form=document.getElementById('admin-asset-bulk-form');if(!form)return;const types=<?= json_encode(array_values(array_unique(array_filter(array_map(static fn(array $a):string=>trim((string)$a['item_type']),$assets ?? [])))),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;const input=form.querySelector('input[name="item_type"]');if(input){const select=document.createElement('select');select.setAttribute('aria-label','New asset type');select.name='item_type';select.innerHTML=types.map(x=>`<option value="${x.replace(/"/g,'&quot;')}">${x}</option>`).join('');input.replaceWith(select)}const refresh=()=>{const total=document.querySelectorAll('[data-asset-select]:checked').length;form.style.display=total>=2?'block':'none'};document.addEventListener('change',e=>{if(e.target.matches('[data-asset-select]'))refresh()});refresh()})();
</script>
<script>
(()=>{const form=document.getElementById('admin-asset-bulk-form');if(!form)return;const actions=form.querySelector('.panel-head .actions');if(!actions)return;const close=document.createElement('button');close.type='button';close.className='asset-bulk-modal-close';close.setAttribute('aria-label','Close bulk editor');close.textContent='×';close.onclick=()=>{form.style.display='none'};actions.append(close)})();
</script>
<?php dcpScripts(); ?>
</body>
</html>
