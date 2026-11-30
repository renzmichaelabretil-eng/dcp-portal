<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/school_portal.php';
require __DIR__ . '/lib/google_oauth.php';
require __DIR__ . '/lib/xlsx.php';
require __DIR__ . '/lib/simple_pdf.php';
require __DIR__ . '/lib/teacher_laptops.php';
$presenceHelper = __DIR__ . '/lib/online_presence.php';
if (is_file($presenceHelper)) { require_once $presenceHelper; }

$pdo = db();
if (empty($_SESSION['school_csrf'])) {
    $_SESSION['school_csrf'] = bin2hex(random_bytes(24));
}

function schoolPortalRedirect(string $url): never { header('Location: ' . $url); exit; }
function schoolPortalFlash(string $message, string $type = 'success'): void { $_SESSION['school_flash'] = [$message, $type]; }
function schoolLoadInventoryImporter(): void {
    $importer = __DIR__ . '/lib/inventory_importer.php';
    $reader = __DIR__ . '/lib/xlsx_reader.php';
    if (!is_file($importer) || !is_file($reader)) {
        throw new RuntimeException('The Excel importer files are missing on the server. Upload lib/inventory_importer.php and lib/xlsx_reader.php.');
    }
    require_once $importer;
}

if (isset($_GET['google_login'])) {
    try { schoolPortalRedirect(schoolGoogleAuthorizationUrl()); }
    catch(Throwable $error){ schoolPortalFlash($error->getMessage(),'error'); schoolPortalRedirect('school-portal.php'); }
}

if (isset($_GET['google_callback'])) {
    try {
        $googleUser=schoolGoogleCallbackUser();
        $email=normalizeSchoolPortalEmail((string)($googleUser['email']??''));
        if(empty($googleUser['email_verified'])||!preg_match('/@deped\.gov\.ph$/i',$email)){
            throw new RuntimeException('Access is limited to verified @deped.gov.ph Google accounts.');
        }
        $account=ensureSchoolPortalAccount($pdo,$email);
        if(!$account||(int)$account['is_active']!==1||normalizeSchoolPortalEmail((string)$account['email'])!==$email){
            throw new RuntimeException('This DepEd Google account is not assigned to an active school portal account. Contact the ICT administrator.');
        }
        session_regenerate_id(true);
        $_SESSION['school_authenticated']=true;
        $_SESSION['school_account_id']=(int)$account['id'];
        $_SESSION['school_id']=(int)$account['school_id'];
        $_SESSION['school_email']=$email;
        $_SESSION['school_google_name']=trim((string)($googleUser['name']??''));
        $pdo->prepare('UPDATE school_portal_accounts SET last_login_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([(int)$account['id']]);
        if(function_exists('recordSchoolAccess')){recordSchoolAccess($pdo,(int)$account['school_id'],(int)$account['id'],$email,'google');}
        schoolPortalFlash('Signed in with Google. Welcome, '.$account['school_name'].'.');
        schoolPortalRedirect('school-portal.php');
    } catch(Throwable $error){ schoolPortalFlash($error->getMessage(),'error'); schoolPortalRedirect('school-portal.php'); }
}
function schoolPersonnelCategory(?string $position): string {
    $normalized = strtolower(trim((string)$position));
    $normalized = preg_replace('/[^a-z0-9]+/', ' ', $normalized) ?: '';
    $normalized = trim(preg_replace('/\s+/', ' ', $normalized) ?: '');
    if ($normalized === '') { return 'Unclassified'; }
    if (str_contains($normalized, 'teacher') && !str_contains($normalized, 'head teacher')) { return 'Teaching'; }
    foreach (['head teacher', 'principal', 'district supervisor', 'psds', 'school head'] as $term) {
        if (str_contains($normalized, $term)) { return 'Teaching-Related'; }
    }
    return 'Non-Teaching';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if(empty($_POST)&&empty($_FILES)&&(int)($_SERVER['CONTENT_LENGTH']??0)>0){http_response_code(413);exit('The selected files exceed the server batch-upload limit. Reduce the batch size or ask the hosting provider to apply the project .user.ini upload settings.');}
    if (!hash_equals($_SESSION['school_csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(419);
        exit('Session expired. Please reload and try again.');
    }
    $action = (string)($_POST['action'] ?? '');

    if(in_array($action,['request_school_setup_link','complete_school_password_setup','school_login','change_school_password'],true)){
        schoolPortalFlash('Password login has been replaced. Continue with your verified DepEd Google account.','error');
        schoolPortalRedirect('school-portal.php');
    }

    if ($action === 'school_logout') {
        if (function_exists('removeOnlinePresence')) { removeOnlinePresence($pdo, 'school', (int)($_SESSION['school_account_id']??0)); }
        unset($_SESSION['school_authenticated'], $_SESSION['school_account_id'], $_SESSION['school_id'], $_SESSION['school_email'], $_SESSION['school_inventory_preview'], $_SESSION['school_inventory_preview_file']);
        schoolPortalRedirect('school-portal.php');
    }

    if ($action === 'request_school_setup_link') {
        $email = normalizeSchoolPortalEmail((string)($_POST['school_setup_email'] ?? $_POST['email'] ?? ''));
        $account = ensureSchoolPortalAccount($pdo, $email);
        if (!$account) {
            schoolPortalFlash('Use the school login email assigned by the ICT administrator, or the official School ID email such as 303380@deped.gov.ph.', 'error');
            schoolPortalRedirect('school-portal.php');
        }
        if ((int)$account['is_active'] !== 1) {
            schoolPortalFlash('This school portal account is disabled. Please contact the ICT admin.', 'error');
            schoolPortalRedirect('school-portal.php');
        }
        $token = createSchoolPortalPasswordToken($pdo, (int)$account['id']);
        $setupUrl = schoolPortalPasswordSetupUrl($token['token']);
        $sent = sendSchoolPortalPasswordSetupEmail((string)$account['email'], (string)$account['school_name'], $setupUrl, (string)$token['expires_at']);
        if ($sent) {
            schoolPortalFlash('A password setup link was sent to ' . $account['email'] . '. Please check the school email inbox.');
        } elseif (schoolPortalIsLocalRequest()) {
            schoolPortalFlash('Local email sending is not configured. Test setup link: ' . $setupUrl);
        } else {
            schoolPortalFlash('The setup link could not be emailed. Please contact the ICT admin to check mail settings.', 'error');
        }
        schoolPortalRedirect('school-portal.php');
    }

    if ($action === 'complete_school_password_setup') {
        $tokenValue = trim((string)($_POST['setup_token'] ?? ''));
        $password = (string)($_POST['setup_password'] ?? '');
        $confirm = (string)($_POST['setup_password_confirm'] ?? '');
        $account = schoolPortalAccountForSetupToken($pdo, $tokenValue);
        if (!$account) {
            schoolPortalFlash('This password setup link is invalid, expired, or already used. Please request a new link.', 'error');
            schoolPortalRedirect('school-portal.php');
        }
        if (strlen($password) < 8 || $password !== $confirm) {
            schoolPortalFlash('Password must be at least 8 characters and both password fields must match.', 'error');
            schoolPortalRedirect('school-portal.php?setup_token=' . urlencode($tokenValue));
        }
        $stmt = $pdo->prepare('UPDATE school_portal_accounts SET password_hash=?,must_change_password=0,last_login_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=?');
        $stmt->execute([password_hash($password, PASSWORD_DEFAULT), (int)$account['id']]);
        markSchoolPortalTokenUsed($pdo, (int)$account['token_id']);
        session_regenerate_id(true);
        $_SESSION['school_authenticated'] = true;
        $_SESSION['school_account_id'] = (int)$account['id'];
        $_SESSION['school_id'] = (int)$account['school_id'];
        $_SESSION['school_email'] = (string)$account['email'];
        if(function_exists('recordSchoolAccess')){recordSchoolAccess($pdo,(int)$account['school_id'],(int)$account['id'],(string)$account['email'],'password_setup');}
        schoolPortalFlash('Password set. Welcome to your School Portal.');
        schoolPortalRedirect('school-portal.php');
    }

    if ($action === 'school_login') {
        $email = normalizeSchoolPortalEmail((string)($_POST['school_login_email'] ?? $_POST['email'] ?? ''));
        $password = (string)($_POST['school_login_password'] ?? $_POST['password'] ?? '');
        $lockedMinutes = loginLockedMinutes($pdo, 'school', $email);
        if ($lockedMinutes > 0) {
            schoolPortalFlash(loginLockedMessage($lockedMinutes), 'error');
            schoolPortalRedirect('school-portal.php');
        }
        $account = ensureSchoolPortalAccount($pdo, $email);
        if (!$account || (int)$account['is_active'] !== 1) {
            recordLoginFailure($pdo, 'school', $email);
            schoolPortalFlash('School portal account was not found or is disabled.', 'error');
            schoolPortalRedirect('school-portal.php');
        }
        if (trim((string)($account['password_hash'] ?? '')) === '') {
            schoolPortalFlash('Please request a password setup link first using the first-time access form.', 'error');
            schoolPortalRedirect('school-portal.php');
        }
        if (!password_verify($password, (string)$account['password_hash'])) {
            recordLoginFailure($pdo, 'school', $email);
            schoolPortalFlash('Incorrect email or password.', 'error');
            schoolPortalRedirect('school-portal.php');
        }
        clearLoginFailures($pdo, 'school', $email);
        session_regenerate_id(true);
        $_SESSION['school_authenticated'] = true;
        $_SESSION['school_account_id'] = (int)$account['id'];
        $_SESSION['school_id'] = (int)$account['school_id'];
        $_SESSION['school_email'] = (string)$account['email'];
        $stmt = $pdo->prepare('UPDATE school_portal_accounts SET last_login_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=?');
        $stmt->execute([(int)$account['id']]);
        if(function_exists('recordSchoolAccess')){recordSchoolAccess($pdo,(int)$account['school_id'],(int)$account['id'],(string)$account['email'],'password');}
        schoolPortalFlash('Welcome back, ' . $account['school_name'] . '.');
        schoolPortalRedirect('school-portal.php');
    }

    if ($action === 'change_school_password') {
        if (empty($_SESSION['school_authenticated'])) {
            schoolPortalRedirect('school-portal.php');
        }
        $current = (string)($_POST['current_password'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['password_confirm'] ?? '');
        $stmt = $pdo->prepare('SELECT * FROM school_portal_accounts WHERE id=?');
        $stmt->execute([(int)$_SESSION['school_account_id']]);
        $account = $stmt->fetch();
        if (!$account || !password_verify($current, (string)$account['password_hash'])) {
            schoolPortalFlash('Current password is incorrect.', 'error');
            schoolPortalRedirect('school-portal.php');
        }
        if (strlen($password) < 8 || $password !== $confirm) {
            schoolPortalFlash('New password must be at least 8 characters and both fields must match.', 'error');
            schoolPortalRedirect('school-portal.php');
        }
        $update = $pdo->prepare('UPDATE school_portal_accounts SET password_hash=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
        $update->execute([password_hash($password, PASSWORD_DEFAULT), (int)$account['id']]);
        schoolPortalFlash('Password updated.');
        schoolPortalRedirect('school-portal.php?view=account');
    }

    if ($action === 'save_school_submission') {
        if (empty($_SESSION['school_authenticated'])) {
            schoolPortalRedirect('school-portal.php');
        }
        try {
            $payload = buildSchoolPortalSubmissionPayload($_POST);
            $payload = schoolPortalAttachProfileChanges($pdo, (int)$_SESSION['school_id'], $payload);
            $submissionId = saveSchoolPortalSubmission($pdo, (int)$_SESSION['school_id'], (string)$_SESSION['school_email'], $payload);
            $stmt = $pdo->prepare('SELECT * FROM school_profile_submissions WHERE id=?');
            $stmt->execute([$submissionId]);
            $submission = $stmt->fetch();
            if ($submission) {
                applySchoolProfileSubmission($pdo, $submission, 0, 'Applied directly by school portal.');
            }
            schoolPortalFlash('School profile details were saved directly.');
        } catch (Throwable $error) {
            schoolPortalFlash($error->getMessage(), 'error');
        }
        schoolPortalRedirect('school-portal.php?view=profile');
    }

    if ($action === 'submit_school_package_request') {
        if (empty($_SESSION['school_authenticated'])) {
            schoolPortalRedirect('school-portal.php');
        }
        try {
            $payload = buildSchoolPortalPackageRequestPayload($_POST);
            $targetReceiptId = filter_input(INPUT_POST, 'target_receipt_id', FILTER_VALIDATE_INT) ?: 0;
            if ($targetReceiptId > 0) {
                $stmt=$pdo->prepare('UPDATE receipts SET program_year=?,date_received=?,package_type=?,quantity=?,funding_source=?,status=?,functionality_status=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND school_id=?');
                $stmt->execute([$payload['program_year'],$payload['date_received'],$payload['package_type'],$payload['quantity'],$payload['funding_source'],$payload['status'],$payload['functionality_status'],$payload['remarks'],$targetReceiptId,(int)$_SESSION['school_id']]);
                if (!$stmt->rowCount()) { $owner=$pdo->prepare('SELECT 1 FROM receipts WHERE id=? AND school_id=?');$owner->execute([$targetReceiptId,(int)$_SESSION['school_id']]);if(!$owner->fetchColumn()){throw new RuntimeException('Package record was not found in your school.');} }
                $receiptId=$targetReceiptId;
            } else {
                $receiptId = saveSchoolPortalPackageDirect($pdo, (int)$_SESSION['school_id'], (string)$_SESSION['school_email'], $payload);
            }
            schoolPortalFlash('Package record was saved directly. Receipt #' . $receiptId . '.');
        } catch (Throwable $error) {
            schoolPortalFlash($error->getMessage(), 'error');
        }
        schoolPortalRedirect('school-portal.php?view=packages&section=history');
    }

    if ($action === 'submit_school_asset_request') {
        if (empty($_SESSION['school_authenticated'])) {
            schoolPortalRedirect('school-portal.php');
        }
        try {
            $request = buildSchoolPortalAssetRequest($pdo, (int)$_SESSION['school_id'], $_POST);
            $entryMode = (string)($_POST['asset_entry_mode'] ?? 'single');
            if ($entryMode === 'bulk' && (string)($request['request_type'] ?? '') === 'asset_add') {
                $serialNumbers = schoolPortalParseSerialNumbers((string)($_POST['serial_numbers'] ?? ''));
                $assetIds = saveSchoolPortalAssetsBulk($pdo, (int)$_SESSION['school_id'], (string)$_SESSION['school_email'], $request, $serialNumbers);
                schoolPortalFlash(number_format(count($assetIds)) . ' assets were added under the same package and model.');
            } else {
                $assetId = saveSchoolPortalAssetDirect($pdo, (int)$_SESSION['school_id'], (string)$_SESSION['school_email'], $request);
                schoolPortalFlash('Asset record was saved directly. Asset #' . $assetId . '.');
            }
        } catch (Throwable $error) {
            schoolPortalFlash($error->getMessage(), 'error');
        }
        schoolPortalRedirect('school-portal.php?view=assets&section=inventory');
    }

    if (in_array($action, ['delete_school_package','delete_school_asset','delete_school_personnel'], true)) {
        if (empty($_SESSION['school_authenticated'])) { schoolPortalRedirect('school-portal.php'); }
        $schoolId = (int)$_SESSION['school_id'];
        $config = match ($action) {
            'delete_school_package' => ['receipts', 'package_id', 'packages&section=history', 'Package'],
            'delete_school_asset' => ['receipt_assets', 'asset_id', 'assets&section=inventory', 'Asset'],
            default => ['school_personnel', 'personnel_id', 'personnel', 'Personnel record'],
        };
        $recordId = filter_input(INPUT_POST, $config[1], FILTER_VALIDATE_INT) ?: 0;
        try {
            $delete = $pdo->prepare('DELETE FROM '.$config[0].' WHERE id=? AND school_id=?');
            $delete->execute([$recordId, $schoolId]);
            schoolPortalFlash($delete->rowCount() ? $config[3].' deleted.' : $config[3].' was not found in your school.', $delete->rowCount() ? 'success' : 'error');
        } catch (Throwable $error) {
            schoolPortalFlash($config[3].' could not be deleted because other records still depend on it.', 'error');
        }
        schoolPortalRedirect('school-portal.php?view='.$config[2]);
    }

    if ($action === 'save_school_personnel') {
        if (empty($_SESSION['school_authenticated'])) { schoolPortalRedirect('school-portal.php'); }
        $schoolId = (int)$_SESSION['school_id'];
        $personnelId = filter_input(INPUT_POST, 'personnel_id', FILTER_VALIDATE_INT) ?: 0;
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        if ($fullName === '') { schoolPortalFlash('Personnel name is required.', 'error'); schoolPortalRedirect('school-portal.php?view=personnel'); }
        $values = [trim((string)($_POST['employee_id']??'')), $fullName, trim((string)($_POST['position']??'')), isset($_POST['is_oic'])?1:0, trim((string)($_POST['oic_office']??'')), trim((string)($_POST['mobile_1']??'')), trim((string)($_POST['deped_email']??'')), trim((string)($_POST['personal_email']??'')), trim((string)($_POST['date_hired']??'')), trim((string)($_POST['fund_source']??'')), isset($_POST['inactive'])?1:0];
        try {
            // Transfer requests are validated against the signed-in school's ownership.
            if ($action === 'save_school_personnel') {
                [$personDestinationId,$personTransferTarget]=personnelTransferDestination($pdo,$personnelId,$schoolId,(string)$values[0]);
            }
            if ($personnelId > 0) {
                $owner=$pdo->prepare('SELECT 1 FROM school_personnel WHERE id=? AND school_id=?');$owner->execute([$personnelId,$schoolId]);
                if (!$owner->fetchColumn()) { throw new RuntimeException('Personnel record was not found in your school.'); }
                $stmt=$pdo->prepare('UPDATE school_personnel SET school_id=?,employee_id=?,full_name=?,position=?,is_oic=?,oic_office=?,mobile_1=?,deped_email=?,personal_email=?,date_hired=?,fund_source=?,inactive=?,transferred_from=CASE WHEN ?=1 THEN ? ELSE transferred_from END,transferred_to=CASE WHEN ?=1 THEN ? ELSE transferred_to END,updated_at=CURRENT_TIMESTAMP WHERE id=? AND school_id=?');
                $sourceCode=$pdo->prepare('SELECT school_id FROM schools WHERE id=?');$sourceCode->execute([$schoolId]);
                $stmt->execute(array_merge([$personDestinationId],$values,[$personTransferTarget?1:0,(string)$sourceCode->fetchColumn(),$personTransferTarget?1:0,(string)($personTransferTarget['school_id']??''),$personnelId,$schoolId]));
                recordSchoolPortalDataActivity($pdo,$schoolId,(string)$_SESSION['school_email'],'personnel_direct_update',null,null,['personnel_id'=>$personnelId,'full_name'=>$fullName,'position'=>$values[2]],'Applied');
                schoolPortalFlash('Personnel record updated.');
            } else {
                $stmt=$pdo->prepare('INSERT INTO school_personnel (school_id,employee_id,full_name,position,is_oic,oic_office,mobile_1,deped_email,personal_email,date_hired,fund_source,inactive) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
                $stmt->execute(array_merge([$schoolId],$values));
                $personnelId=(int)$pdo->lastInsertId();
                recordSchoolPortalDataActivity($pdo,$schoolId,(string)$_SESSION['school_email'],'personnel_direct_add',null,null,['personnel_id'=>$personnelId,'full_name'=>$fullName,'position'=>$values[2]],'Applied');
                schoolPortalFlash('Personnel record added.');
            }
        } catch (Throwable $error) { schoolPortalFlash('Personnel could not be saved: '.$error->getMessage(), 'error'); }
        schoolPortalRedirect('school-portal.php?view=personnel');
    }

    if ($action === 'save_school_isp') {
        if (empty($_SESSION['school_authenticated'])) { schoolPortalRedirect('school-portal.php'); }
        $schoolId = (int)$_SESSION['school_id'];
        $connectionId = filter_input(INPUT_POST, 'connection_id', FILTER_VALIDATE_INT) ?: 0;
        $isNewConnection = $connectionId < 1;
        $provider = trim((string)($_POST['provider_name'] ?? ''));
        $type = trim((string)($_POST['connection_type'] ?? ''));
        $bandwidthRaw = trim((string)($_POST['bandwidth_mbps'] ?? ''));
        $status = trim((string)($_POST['connection_status'] ?? 'Active'));
        if ($provider === '' || $type === '') { schoolPortalFlash('Provider and connection type are required.','error'); schoolPortalRedirect('school-portal.php?view=internet'); }
        if ($type === '' || strlen($type) > 100 || !in_array($status,['Active','Inactive','Disconnected'],true)) { schoolPortalFlash('Enter a valid ISP connection type and status.','error'); schoolPortalRedirect('school-portal.php?view=internet'); }
        $values = [
            $provider,
            trim((string)($_POST['account_number'] ?? '')),
            trim((string)($_POST['plan_description'] ?? '')),
            $bandwidthRaw === '' ? null : max(0,(float)$bandwidthRaw),
            $type,
            trim((string)($_POST['funding_source'] ?? '')),
            trim((string)($_POST['installed_date'] ?? '')),
            $status,
            trim((string)($_POST['remarks'] ?? '')),
        ];
        try {
            if ($connectionId > 0) {
                $stmt=$pdo->prepare('UPDATE school_internet_connections SET provider_name=?,account_number=?,plan_description=?,bandwidth_mbps=?,connection_type=?,funding_source=?,installed_date=?,connection_status=?,remarks=?,access_status=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND school_id=?');
                $stmt->execute(array_merge($values,[$status==='Active'?'Connected':'Unserved',$connectionId,$schoolId]));
                if (!$stmt->rowCount()) { $check=$pdo->prepare('SELECT 1 FROM school_internet_connections WHERE id=? AND school_id=?');$check->execute([$connectionId,$schoolId]);if(!$check->fetchColumn()){throw new RuntimeException('ISP record was not found in your school.');} }
            } else {
                $project = trim((string)($_POST['account_number'] ?? '')) ?: ('School ISP '.date('YmdHis').'-'.bin2hex(random_bytes(3)));
                $stmt=$pdo->prepare('INSERT INTO school_internet_connections (school_id,provider_name,project_name,account_number,plan_description,bandwidth_mbps,min_speed_mbps,max_speed_mbps,connection_type,funding_source,installed_date,connection_status,remarks,access_status,source_file) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $stmt->execute([$schoolId,$provider,$project,$values[1],$values[2],$values[3],$values[3],$values[3],$type,$values[5],$values[6],$status,$values[8],$status==='Active'?'Connected':'Unserved','School Portal']);
                $connectionId=(int)$pdo->lastInsertId();
            }
            recordSchoolPortalDataActivity($pdo,$schoolId,(string)$_SESSION['school_email'],$isNewConnection?'isp_add':'isp_update',null,null,['connection_id'=>$connectionId,'provider'=>$provider,'status'=>$status],'Applied');
            schoolPortalFlash('ISP connection saved.');
        } catch (Throwable $error) { schoolPortalFlash('ISP connection could not be saved: '.$error->getMessage(),'error'); }
        schoolPortalRedirect('school-portal.php?view=internet');
    }

    if ($action === 'deactivate_school_isp') {
        if (empty($_SESSION['school_authenticated'])) { schoolPortalRedirect('school-portal.php'); }
        $schoolId=(int)$_SESSION['school_id'];$connectionId=filter_input(INPUT_POST,'connection_id',FILTER_VALIDATE_INT)?:0;
        $stmt=$pdo->prepare('UPDATE school_internet_connections SET connection_status="Inactive",access_status="Unserved",updated_at=CURRENT_TIMESTAMP WHERE id=? AND school_id=?');
        $stmt->execute([$connectionId,$schoolId]);
        if($stmt->rowCount()){recordSchoolPortalDataActivity($pdo,$schoolId,(string)$_SESSION['school_email'],'isp_deactivate',null,null,['connection_id'=>$connectionId],'Applied');}
        schoolPortalFlash($stmt->rowCount()?'ISP connection deactivated.':'ISP connection was not found.',$stmt->rowCount()?'success':'error');
        schoolPortalRedirect('school-portal.php?view=internet');
    }

    if ($action === 'save_teacher_laptop') {
        if (empty($_SESSION['school_authenticated'])) { schoolPortalRedirect('school-portal.php'); }
        try {
            $laptopId=saveTeacherLaptop($pdo,(int)$_SESSION['school_id'],$_POST,(string)$_SESSION['school_email']);
            markTeacherLaptopCampaignProgress($pdo,(int)$_SESSION['school_id'],true);
            recordSchoolPortalDataActivity($pdo,(int)$_SESSION['school_id'],(string)$_SESSION['school_email'],'teacher_laptop_save',null,null,['laptop_id'=>$laptopId,'serial_number'=>trim((string)($_POST['serial_number']??''))],'Applied');
            schoolPortalFlash('Teacher laptop and assignment history saved.');
            schoolPortalRedirect('school-portal.php?view=teacher-laptops&highlight_laptop='.$laptopId.'#laptop-row-'.$laptopId);
        } catch(Throwable $error){schoolPortalFlash('Teacher laptop could not be saved: '.$error->getMessage(),'error');}
        schoolPortalRedirect('school-portal.php?view=teacher-laptops');
    }

    if ($action === 'submit_teacher_laptop_campaign') {
        if (empty($_SESSION['school_authenticated'])) { schoolPortalRedirect('school-portal.php'); }
        $campaignId=filter_input(INPUT_POST,'campaign_id',FILTER_VALIDATE_INT)?:0;
        try {
            submitTeacherLaptopCampaign($pdo,(int)$_SESSION['school_id'],$campaignId,(string)$_SESSION['school_email'],(string)($_POST['campaign_notes']??''));
            recordSchoolPortalDataActivity($pdo,(int)$_SESSION['school_id'],(string)$_SESSION['school_email'],'teacher_laptop_campaign_submit',null,null,['campaign_id'=>$campaignId],'Applied');
            schoolPortalFlash('Teacher laptop update submitted to the ICT Unit.');
        } catch(Throwable $error){schoolPortalFlash($error->getMessage(),'error');}
        schoolPortalRedirect('school-portal.php?view=teacher-laptops');
    }

    if ($action === 'bulk_update_school_assets') {
        if (empty($_SESSION['school_authenticated'])) { schoolPortalRedirect('school-portal.php'); }
        $schoolId=(int)$_SESSION['school_id'];
        $assetIds=array_values(array_unique(array_filter(array_map('intval',(array)($_POST['asset_ids']??[])))));
        $allowed=['receipt_id','item_type','brand','model','specifications','acquisition_cost','warranty_end','current_location','accountable_officer','end_user','supplier','condition_status','disposition_status','remarks'];
        $fields=array_values(array_intersect($allowed,(array)($_POST['apply_fields']??[])));
        if(!$assetIds||!$fields){schoolPortalFlash('Select assets and at least one field to update.','error');schoolPortalRedirect('school-portal.php?view=assets&section=inventory#bulk-school-assets');}
        $marks=implode(',',array_fill(0,count($assetIds),'?'));
        $owned=$pdo->prepare("SELECT id FROM receipt_assets WHERE school_id=? AND id IN ($marks)");$owned->execute(array_merge([$schoolId],$assetIds));$ids=array_map('intval',$owned->fetchAll(PDO::FETCH_COLUMN));
        if(!$ids){schoolPortalFlash('No selected assets belong to your school.','error');schoolPortalRedirect('school-portal.php?view=assets&section=inventory#bulk-school-assets');}
        if(in_array('receipt_id',$fields,true)){$targetReceipt=filter_input(INPUT_POST,'receipt_id',FILTER_VALIDATE_INT);$receiptCheck=$pdo->prepare('SELECT 1 FROM receipts WHERE id=? AND school_id=?');$receiptCheck->execute([$targetReceipt,$schoolId]);if(!$targetReceipt||!$receiptCheck->fetchColumn()){schoolPortalFlash('The selected package does not belong to your school.','error');schoolPortalRedirect('school-portal.php?view=assets&section=inventory#bulk-school-assets');}}
        if(in_array('item_type',$fields,true)&&trim((string)($_POST['item_type']??''))===''){schoolPortalFlash('Asset type cannot be blank when selected for bulk editing.','error');schoolPortalRedirect('school-portal.php?view=assets&section=inventory#bulk-school-assets');}
        $sets=[];$values=[];foreach($fields as $field){$sets[]="$field=?";$raw=trim((string)($_POST[$field]??''));$values[]=$field==='acquisition_cost'?($raw===''?null:(float)$raw):($field==='receipt_id'?(int)$raw:$raw);}
        $idMarks=implode(',',array_fill(0,count($ids),'?'));
        $pdo->prepare('UPDATE receipt_assets SET '.implode(',',$sets).",updated_at=CURRENT_TIMESTAMP WHERE school_id=? AND id IN ($idMarks)")->execute(array_merge($values,[$schoolId],$ids));
        schoolPortalFlash(number_format(count($ids)).' selected assets updated.');schoolPortalRedirect('school-portal.php?view=assets&section=inventory#bulk-school-assets');
    }

    if ($action === 'preview_school_inventory_workbook') {
        if (empty($_SESSION['school_authenticated'])) { schoolPortalRedirect('school-portal.php'); }
        $field=$_FILES['inventory_files']??($_FILES['inventory_file']??null);$uploads=[];
        if($field){
            if(is_array($field['name']??null)){foreach($field['name'] as $i=>$name){$uploads[]=['name'=>$name,'type'=>$field['type'][$i]??'','tmp_name'=>$field['tmp_name'][$i]??'','error'=>$field['error'][$i]??UPLOAD_ERR_NO_FILE,'size'=>$field['size'][$i]??0];}}
            else{$uploads[]=$field;}
        }
        if(!$uploads){schoolPortalFlash('Select at least one DCP ICT inventory Excel workbook.','error');schoolPortalRedirect('school-portal.php?view=inventory-upload');}
        try {
            schoolLoadInventoryImporter();
            $schoolCheck = $pdo->prepare('SELECT id,school_id,school_name,district,area,teacher_count,teacher_count_updated_at FROM schools WHERE id=?');
            $schoolCheck->execute([(int)$_SESSION['school_id']]);
            $registrySchool = $schoolCheck->fetch();
            if(!$registrySchool){throw new RuntimeException('The logged-in school could not be found.');}
            $previews=[];$uploadErrors=[];
            foreach($uploads as $upload){
              try{
                if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)$upload['tmp_name'])){throw new RuntimeException('upload did not complete');}
                $extension=strtolower(pathinfo((string)$upload['name'],PATHINFO_EXTENSION));
                if($extension!=='xlsx'||(int)$upload['size']>25*1024*1024){throw new RuntimeException('only .xlsx files up to 25 MB are supported');}
                $preview=extractInventoryWorkbook($upload['tmp_name']);
                if((string)$preview['school']['school_id']!==(string)$registrySchool['school_id']){throw new RuntimeException('belongs to School ID '.($preview['school']['school_id']?:'not identified').', not '.$registrySchool['school_id']);}
                $preview['registry_school']=$registrySchool;
                $preview=inventoryResolveBlankPackages($pdo,(int)$registrySchool['id'],$preview);
                $preview['source_file']=basename((string)$upload['name']);$preview['file_hash']=hash_file('sha256',$upload['tmp_name']);
                $preview['duplicate_summary']=inventoryDuplicateSummary($pdo,(int)$registrySchool['id'],$preview);
                $previews[]=$preview;
              }catch(Throwable $fileError){$uploadErrors[]=basename((string)($upload['name']??'Workbook')).': '.$fileError->getMessage();}
            }
            if(!$previews){throw new RuntimeException(implode(' · ',$uploadErrors));}
            $_SESSION['school_inventory_preview']=array_shift($previews);$_SESSION['school_inventory_preview_file']=$_SESSION['school_inventory_preview']['source_file'];$_SESSION['school_inventory_preview_queue']=$previews;
            $message=(count($previews)+1).' workbook'.(count($previews)===0?'':'s').' extracted. Review each before importing.';
            if($uploadErrors){$message.=' '.count($uploadErrors).' file(s) skipped: '.implode(' · ',$uploadErrors);}
            schoolPortalFlash($message,$uploadErrors?'error':'success');
        } catch (Throwable $error) {
            unset($_SESSION['school_inventory_preview'],$_SESSION['school_inventory_preview_file'],$_SESSION['school_inventory_preview_queue']);
            schoolPortalFlash('Workbook could not be extracted: '.$error->getMessage(), 'error');
        }
        schoolPortalRedirect('school-portal.php?view=inventory-upload');
    }

    if ($action === 'confirm_school_inventory_import') {
        if (empty($_SESSION['school_authenticated'])) { schoolPortalRedirect('school-portal.php'); }
        $preview = $_SESSION['school_inventory_preview'] ?? null;
        if (!$preview || (int)($preview['registry_school']['id'] ?? 0) !== (int)$_SESSION['school_id']) {
            unset($_SESSION['school_inventory_preview'], $_SESSION['school_inventory_preview_file']);
            schoolPortalFlash('The inventory preview expired or does not belong to your school. Upload the workbook again.', 'error');
            schoolPortalRedirect('school-portal.php?view=inventory-upload');
        }
        try {
            schoolLoadInventoryImporter();
            $overwriteExisting = ($_POST['overwrite_existing'] ?? '0') === '1';
            $result = importInventoryWorkbookData($pdo, $preview, $overwriteExisting);
            unset($_SESSION['school_inventory_preview'], $_SESSION['school_inventory_preview_file']);
            $message="Inventory imported: {$result['packagesAdded']} packages added, {$result['packagesUpdated']} updated, {$result['assetsAdded']} equipment items added, {$result['assetsUpdated']} updated, {$result['personnelAdded']} personnel added, and {$result['personnelUpdated']} updated.";
            $remaining=$_SESSION['school_inventory_preview_queue']??[];
            if($remaining){$_SESSION['school_inventory_preview']=array_shift($remaining);$_SESSION['school_inventory_preview_file']=$_SESSION['school_inventory_preview']['source_file'];$_SESSION['school_inventory_preview_queue']=$remaining;$message.=' Next workbook is ready for review ('.(count($remaining)+1).' remaining).';}
            else{unset($_SESSION['school_inventory_preview_queue']);}
            schoolPortalFlash($message);
        } catch (Throwable $error) {
            schoolPortalFlash('Inventory import failed: '.$error->getMessage(), 'error');
        }
        schoolPortalRedirect('school-portal.php?view=inventory-upload');
    }

    if ($action === 'cancel_school_inventory_import') {
        if (empty($_SESSION['school_authenticated'])) { schoolPortalRedirect('school-portal.php'); }
        unset($_SESSION['school_inventory_preview'], $_SESSION['school_inventory_preview_file']);
        $remaining=$_SESSION['school_inventory_preview_queue']??[];
        if($remaining){$_SESSION['school_inventory_preview']=array_shift($remaining);$_SESSION['school_inventory_preview_file']=$_SESSION['school_inventory_preview']['source_file'];$_SESSION['school_inventory_preview_queue']=$remaining;schoolPortalFlash('Workbook skipped. The next workbook is ready for review.');}
        else{unset($_SESSION['school_inventory_preview_queue']);schoolPortalFlash('Inventory preview cancelled.');}
        schoolPortalRedirect('school-portal.php?view=inventory-upload');
    }
}

$flash = $_SESSION['school_flash'] ?? null;
unset($_SESSION['school_flash']);
$setupTokenValue = trim((string)($_GET['setup_token'] ?? ''));
$setupAccount = null;
if ($setupTokenValue !== '' && empty($_SESSION['school_authenticated'])) {
    $setupAccount = schoolPortalAccountForSetupToken($pdo, $setupTokenValue);
    if (!$setupAccount) {
        schoolPortalFlash('This password setup link is invalid, expired, or already used. Please request a new link.', 'error');
        schoolPortalRedirect('school-portal.php');
    }
}

if (empty($_SESSION['school_authenticated'])):
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>School Portal | School ICT Monitor</title>
  <link rel="icon" type="image/png" sizes="192x192" href="assets/images/favicon/dcp-192.png?v=20261130">
  <link rel="shortcut icon" href="assets/images/favicon/favicon.ico?v=20261130">
  <link rel="apple-touch-icon" href="assets/images/favicon/apple-touch-icon.png?v=20261130">
  <?php dcpStyles(); ?>
</head>
<body class="login-page school-login-page">
  <main class="login-shell school-login-shell">
    <section class="login-card school-login-card">
      <aside class="school-login-brand-panel">
        <div class="school-login-seal system-login-logo"><img src="assets/images/dcp-logo-reverse.webp?v=20261130" alt="DCP Portal logo" width="222" height="256"></div>
        <p class="login-kicker">Schools Division of Leyte</p>
        <h2>School ICT Inventory</h2>
        <p>Maintain your school's equipment, packages, personnel, and connectivity records in one secure digital workspace.</p>
        <div class="school-login-feature-list"><span><i class="material-symbols-rounded" aria-hidden="true">devices</i> Manage ICT equipment directly</span><span><i class="material-symbols-rounded" aria-hidden="true">inventory_2</i> Track DCP and ICT packages</span><span><i class="material-symbols-rounded" aria-hidden="true">groups</i> Maintain personnel records</span><span><i class="material-symbols-rounded" aria-hidden="true">wifi</i> Update internet connectivity</span><span><i class="material-symbols-rounded" aria-hidden="true">check_circle</i> No spreadsheet required</span></div>
      </aside>
      <div class="school-login-content">
      <div class="login-emblem system-login-logo"><img src="assets/images/dcp-logo.webp?v=20261130" alt="DCP Portal logo" width="222" height="256"></div>
      <p class="login-kicker">School Access</p>
      <h1>School Login</h1>
      <p class="subtitle">Sign in with the official DepEd Google account assigned to your school.</p>
      <?php if ($flash): ?><div class="flash <?= $flash[1] === 'error' ? 'error' : '' ?>"><?= e($flash[0]) ?></div><?php endif; ?>
      <section class="google-school-login-card">
        <div class="google-school-login-label"><span class="google-logo-tile"><img src="assets/images/google-logo.png" alt=""></span><div><strong>For DepEd school accounts</strong><small>Only verified @deped.gov.ph accounts assigned in this system can continue.</small></div></div>
        <?php if(schoolGoogleConfigured()): ?><a class="btn google-school-login-button" href="school-portal.php?google_login=1"><img class="google-g-logo" src="assets/images/google-logo.png" alt=""> Continue with DepEd Google</a><?php else: ?><div class="flash error">Google sign-in is not configured yet. The ICT administrator must add the Google OAuth credentials.</div><?php endif; ?>
        <p class="muted">Google verifies your identity. Your password is never shared with or stored by this portal.</p>
      </section>
      <?php if (false): ?>
      <form method="post" class="panel school-setup-panel">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>">
        <input type="hidden" name="action" value="complete_school_password_setup">
        <input type="hidden" name="setup_token" value="<?= e($setupTokenValue) ?>">
        <h2>Set your school password</h2>
        <p class="subtitle"><?= e($setupAccount['school_name']) ?> · <?= e($setupAccount['email']) ?></p>
        <label for="setup_password">Create password</label>
        <input required id="setup_password" type="password" name="setup_password" minlength="8" autocomplete="new-password" autofocus>
        <label for="setup_password_confirm">Confirm password</label>
        <input required id="setup_password_confirm" type="password" name="setup_password_confirm" minlength="8" autocomplete="new-password">
        <button class="btn" type="submit" style="margin-top:14px;width:100%">Set Password and Enter Portal</button>
      </form>
      <?php endif; if (false): ?>
      <div class="school-login-grid">
        <form method="post" class="panel school-login-panel">
          <input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>">
          <input type="hidden" name="action" value="school_login">
          <input class="autofill-decoy" type="text" name="username" autocomplete="username" tabindex="-1" aria-hidden="true">
          <input class="autofill-decoy" type="password" name="password" autocomplete="current-password" tabindex="-1" aria-hidden="true">
          <h2>Sign in</h2>
          <p class="subtitle">For schools that already created a password.</p>
          <label for="school_login_email">School email</label>
          <input required id="school_login_email" type="email" name="school_login_email" placeholder="303380@deped.gov.ph" autocomplete="off" autocapitalize="none" spellcheck="false" readonly onfocus="this.removeAttribute('readonly')">
          <label for="school_login_password">Password</label>
          <input required id="school_login_password" type="password" name="school_login_password" autocomplete="new-password" readonly onfocus="this.removeAttribute('readonly')">
          <button class="btn" type="submit" style="margin-top:14px;width:100%">Sign In</button>
        </form>
        <form method="post" class="panel school-login-panel">
          <input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>">
          <input type="hidden" name="action" value="request_school_setup_link">
          <input class="autofill-decoy" type="text" name="new_username" autocomplete="username" tabindex="-1" aria-hidden="true">
          <input class="autofill-decoy" type="password" name="new_password" autocomplete="new-password" tabindex="-1" aria-hidden="true">
          <h2>First-time access</h2>
          <p class="subtitle">Enter the school login email assigned by the ICT administrator. We will send a secure password setup link.</p>
          <label for="school_setup_email">School email</label>
          <input required id="school_setup_email" type="email" name="school_setup_email" placeholder="303380@deped.gov.ph" autocomplete="off" autocapitalize="none" spellcheck="false" readonly onfocus="this.removeAttribute('readonly')">
          <div class="summary-strip" style="margin:14px 0">
            <span class="summary-chip">Link expires in 24 hours</span>
            <span class="summary-chip">Official email only</span>
          </div>
          <button class="btn secondary" type="submit" style="margin-top:14px;width:100%">Send Setup Link</button>
        </form>
      </div>
      <?php endif; ?>
      <p class="login-footnote">Authorized school accounts only. Updates are saved directly after confirmation.</p>
      <div class="school-admin-login-divider"><span>ICT ADMINISTRATION</span></div>
      <a class="btn secondary school-admin-login-button" href="admin-login.php"><span class="button-icon-symbol" aria-hidden="true">admin_panel_settings</span>Admin Login</a>
      </div>
    </section>
  </main>
<?php dcpScripts(true); ?>
</body>
</html>
<?php
exit;
endif;

$schoolId = (int)$_SESSION['school_id'];
$schoolStmt = $pdo->prepare('SELECT * FROM schools WHERE id=?');
$schoolStmt->execute([$schoolId]);
$school = $schoolStmt->fetch();
if (!$school) {
    unset($_SESSION['school_authenticated']);
    schoolPortalFlash('School account could not be matched to a registry record.', 'error');
    schoolPortalRedirect('school-portal.php');
}
syncTeacherLaptopsFromAssets($pdo, $schoolId);
if ((string)($_GET['view'] ?? '') === 'teacher-laptops') { markTeacherLaptopCampaignProgress($pdo,$schoolId,false); }
$activeTeacherLaptopCampaigns=teacherLaptopCampaignsForSchool($pdo,$schoolId);
if (($_GET['action'] ?? '') === 'lookup_serial') {
    dcpSendJson(dcpSerialLookup($pdo, (string)($_GET['serial'] ?? ''), $schoolId));
}
if (($_GET['action'] ?? '') === 'export_school_teacher_laptops') {
    $format = (string)($_GET['format'] ?? 'xlsx');
    $rows = teacherLaptopRows($pdo, $schoolId);
    $filenameBase = preg_replace('/[^A-Za-z0-9]+/','-',(string)$school['school_name']) . '-Teacher-Laptops-' . date('Y-m-d');
    if ($format === 'pdf') {
        $summary=teacherLaptopSummary($pdo,$schoolId);
        $lines=['School ID: '.$school['school_id'],'Summary: '.$summary['total_teachers'].' teachers; '.$summary['teachers_with_laptops'].' with laptops; '.$summary['teachers_without_laptops'].' without laptops',''];
        foreach($rows as $row){$lines[]=(string)($row['teacher_name']?:'Unassigned').' | '.(string)($row['employee_id']?:'No employee ID').' | '.$row['brand'].' '.$row['model'].' | SN '.$row['serial_number'].' | '.$row['condition_status'].' | '.$row['assignment_status'];}
        $pdf=createSimplePdf((string)$school['school_name'].' - Teacher Laptop Inventory',$lines);
        header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="'.$filenameBase.'.pdf"');header('Content-Length: '.strlen($pdf));echo $pdf;exit;
    }
    $sheet=[['Teacher Name','Employee ID','Position','Brand','Model','Serial Number','Property Number','Source / Batch','Date Issued','Condition','Status','Remarks']];
    foreach($rows as $row){$sheet[]=[(string)($row['teacher_name']??''),(string)($row['employee_id']??''),(string)($row['position']??''),$row['brand'],$row['model'],$row['serial_number'],$row['property_number'],$row['source_batch'],$row['date_issued'],$row['condition_status'],$row['assignment_status'],$row['remarks']];}
    $xlsx=createSimpleXlsx($sheet,'Teacher Laptops',true);header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header('Content-Disposition: attachment; filename="'.$filenameBase.'.xlsx"');header('Content-Length: '.strlen($xlsx));echo $xlsx;exit;
}
if (function_exists('touchOnlinePresence')) { touchOnlinePresence($pdo, 'school', (int)$_SESSION['school_account_id'], (string)$school['school_name'].' · '.(string)$school['school_id'], (string)($_GET['view']??'dashboard')); }
$detailStmt = $pdo->prepare('SELECT * FROM school_details WHERE school_id=?');
$detailStmt->execute([$schoolId]);
$details = $detailStmt->fetch() ?: [];
$connectionsStmt = $pdo->prepare('SELECT * FROM school_internet_connections WHERE school_id=? ORDER BY updated_at DESC,id DESC');
$connectionsStmt->execute([$schoolId]);
$connections = $connectionsStmt->fetchAll();
$primaryConnection = $connections[0] ?? [];
$editConnectionId = filter_input(INPUT_GET,'edit_isp',FILTER_VALIDATE_INT) ?: 0;
$editConnection = null;
if($editConnectionId>0){$stmt=$pdo->prepare('SELECT * FROM school_internet_connections WHERE id=? AND school_id=?');$stmt->execute([$editConnectionId,$schoolId]);$editConnection=$stmt->fetch()?:null;}
$pendingSubmission = null;
$pendingPayload = null;
$pendingProfile = is_array($pendingPayload) ? ($pendingPayload['profile'] ?? []) : [];
$pendingConnectivity = is_array($pendingPayload) ? ($pendingPayload['connectivity'] ?? []) : [];
$profileValue = static fn(string $key, string $default = ''): string => (string)($pendingProfile[$key] ?? $details[$key] ?? $default);
$connectionValue = static fn(string $key, string $default = ''): string => (string)($pendingConnectivity[$key] ?? $primaryConnection[$key] ?? $default);
$receiptsStmt = $pdo->prepare('SELECT * FROM receipts WHERE school_id=? ORDER BY program_year DESC,package_type');
$receiptsStmt->execute([$schoolId]);
$receipts = $receiptsStmt->fetchAll();
$editReceiptId = filter_input(INPUT_GET, 'edit_receipt', FILTER_VALIDATE_INT) ?: 0;
$editReceipt = null;
if ($editReceiptId > 0) { $stmt=$pdo->prepare('SELECT * FROM receipts WHERE id=? AND school_id=?');$stmt->execute([$editReceiptId,$schoolId]);$editReceipt=$stmt->fetch()?:null; }
$assetsStmt = $pdo->prepare(
    'SELECT a.*,r.program_year,r.package_type
     FROM receipt_assets a JOIN receipts r ON r.id=a.receipt_id
     WHERE a.school_id=?
     ORDER BY a.updated_at DESC,a.id DESC
     LIMIT 250'
);
$assetsStmt->execute([$schoolId]);
$assets = $assetsStmt->fetchAll();
$chartAssetsStmt = $pdo->prepare('SELECT item_type,condition_status FROM receipt_assets WHERE school_id=?');
$chartAssetsStmt->execute([$schoolId]);
$chartAssets = $chartAssetsStmt->fetchAll();
$editAssetId = filter_input(INPUT_GET, 'edit_asset', FILTER_VALIDATE_INT) ?: 0;
$editAsset = $editAssetId > 0 ? schoolPortalAssetForSchool($pdo, $editAssetId, $schoolId) : null;
$dataRequests = [];
if (dbTableExists($pdo, 'school_portal_requests')) {
    $dataRequestsStmt = $pdo->prepare('SELECT * FROM school_portal_requests WHERE school_id=? ORDER BY created_at DESC,id DESC LIMIT 8');
    $dataRequestsStmt->execute([$schoolId]);
    $dataRequests = $dataRequestsStmt->fetchAll();
}
$pendingDataRequestCount = 0;
foreach ($dataRequests as $requestRow) {
    if ((string)$requestRow['status'] === 'Pending Review') {
        $pendingDataRequestCount++;
    }
}
$assetValue = static fn(string $key, string $default = ''): string => (string)($editAsset[$key] ?? $default);
$requestTypeLabel = static fn(string $type): string => match ($type) {
    'package_upload' => 'Package Upload',
    'package_direct_update' => 'Package Saved',
    'asset_add' => 'Asset Add',
    'asset_update' => 'Asset Edit',
    'asset_direct_add' => 'Asset Added',
    'asset_direct_update' => 'Asset Edited',
    default => ucwords(str_replace('_', ' ', $type)),
};
$assetCountStmt = $pdo->prepare('SELECT COUNT(*) FROM receipt_assets WHERE school_id=?');
$assetCountStmt->execute([$schoolId]);
$assetCount = (int)$assetCountStmt->fetchColumn();
$personnelStmt = $pdo->prepare('SELECT * FROM school_personnel WHERE school_id=? ORDER BY inactive,position,last_name,first_name');
$personnelStmt->execute([$schoolId]);
$personnelRecords = $personnelStmt->fetchAll();
$editPersonnelId = filter_input(INPUT_GET, 'edit_personnel', FILTER_VALIDATE_INT) ?: 0;
$editPersonnel = null;
if ($editPersonnelId > 0) { $stmt=$pdo->prepare('SELECT * FROM school_personnel WHERE id=? AND school_id=?');$stmt->execute([$editPersonnelId,$schoolId]);$editPersonnel=$stmt->fetch()?:null; }
$personnelSearch = trim((string)($_GET['personnel_q'] ?? ''));
$personnelRows = $personnelRecords;
if ($personnelSearch !== '') {
    $personnelNeedle = strtolower($personnelSearch);
    $personnelRows = array_values(array_filter($personnelRecords, static function(array $person) use ($personnelNeedle): bool {
        return str_contains(strtolower(implode(' ', [
            (string)($person['full_name'] ?? ''), (string)($person['employee_id'] ?? ''),
            (string)($person['position'] ?? ''), (string)($person['deped_email'] ?? ''),
            (string)($person['personal_email'] ?? ''), (string)($person['mobile_1'] ?? ''),
        ])), $personnelNeedle);
    }));
}
$personnelActiveCount = count(array_filter($personnelRecords, static fn(array $person): bool => empty($person['inactive'])));
$personnelTeachingCount = count(array_filter($personnelRecords, static fn(array $person): bool => empty($person['inactive']) && schoolPersonnelCategory((string)($person['position'] ?? '')) === 'Teaching'));
$personnelNonTeachingCount = count(array_filter($personnelRecords, static fn(array $person): bool => empty($person['inactive']) && schoolPersonnelCategory((string)($person['position'] ?? '')) === 'Non-Teaching'));
$teacherLaptopRows = teacherLaptopRows($pdo,$schoolId);
$teacherLaptopSummary = teacherLaptopSummary($pdo,$schoolId);
$editTeacherLaptopId = filter_input(INPUT_GET,'edit_laptop',FILTER_VALIDATE_INT) ?: 0;
$editTeacherLaptop = null;
if($editTeacherLaptopId>0){try{$editTeacherLaptop=teacherLaptopForSchool($pdo,$schoolId,$editTeacherLaptopId);}catch(Throwable){} }
$teacherLaptopHistory = [];
if($editTeacherLaptop){$stmt=$pdo->prepare('SELECT * FROM teacher_laptop_assignments WHERE laptop_id=? AND school_id=? ORDER BY assigned_at DESC,id DESC');$stmt->execute([$editTeacherLaptopId,$schoolId]);$teacherLaptopHistory=$stmt->fetchAll();}
$schoolPortalViews = [
    'dashboard' => ['Dashboard', 'Your school at a glance, with what still needs attention'],
    'analytics' => ['Reports & Charts', 'Charts of your packages and equipment'],
    'packages' => ['Packages', 'DCP and other ICT packages your school received'],
    'assets' => ['ICT Inventory', 'Add, find and update your school equipment'],
    'personnel' => ['Personnel', 'Keep your staff list and contact details current'],
    'teacher-laptops' => ['Teacher Laptops', 'Which teachers have laptops, and their condition'],
    'internet' => ['Internet Providers', 'Internet connections and providers for your school'],
    'inventory-upload' => ['Legacy Excel Import', 'Optional: bring in records from an old inventory workbook'],
    'profile' => ['School Profile', 'Address, school head and location'],
    'activity' => ['Change History', 'Updates saved from this school account'],
    'account' => ['Account', 'Your Google sign-in and portal access'],
];
$schoolPortalView = (string)($_GET['view'] ?? 'dashboard');
if (!isset($schoolPortalViews[$schoolPortalView])) {
    $schoolPortalView = 'dashboard';
}
$schoolPortalSections = [
    'packages' => ['history', 'manage'],
    'assets' => ['inventory', 'manage'],
];
$schoolPortalSectionDefaults = ['packages' => 'history', 'assets' => 'inventory'];
$schoolPortalSection = (string)($_GET['section'] ?? ($schoolPortalSectionDefaults[$schoolPortalView] ?? ''));
if ($editAsset) {
    $schoolPortalView = 'assets';
    $schoolPortalSection = 'manage';
}
if (isset($schoolPortalSections[$schoolPortalView]) && !in_array($schoolPortalSection, $schoolPortalSections[$schoolPortalView], true)) {
    $schoolPortalSection = $schoolPortalSectionDefaults[$schoolPortalView];
}
$schoolPortalNavClass = static fn(string $view): string => $schoolPortalView === $view ? 'active' : '';
$recentReceipts = array_slice($receipts, 0, 5);
$recentAssets = array_slice($assets, 0, 5);
$recentDataRequests = array_slice($dataRequests, 0, 5);
$packageYearTotals = [];
$packageTypeTotals = [];
foreach ($receipts as $receipt) {
    $year = trim((string)($receipt['program_year'] ?? 'Not specified')) ?: 'Not specified';
    $package = trim((string)($receipt['package_type'] ?? 'Unspecified package')) ?: 'Unspecified package';
    $quantity = max(0, (int)($receipt['quantity'] ?? 0));
    $packageYearTotals[$year] = ($packageYearTotals[$year] ?? 0) + $quantity;
    $packageTypeTotals[$package] = ($packageTypeTotals[$package] ?? 0) + $quantity;
}
ksort($packageYearTotals, SORT_NATURAL);
arsort($packageTypeTotals);
$packageTypeTotals = array_slice($packageTypeTotals, 0, 6, true);
$assetConditionCounts = [];
$assetItemCounts = [];
foreach ($chartAssets as $asset) {
    $condition = trim((string)($asset['condition_status'] ?? 'Not recorded')) ?: 'Not recorded';
    $itemType = trim((string)($asset['item_type'] ?? 'Unspecified item')) ?: 'Unspecified item';
    $assetConditionCounts[$condition] = ($assetConditionCounts[$condition] ?? 0) + 1;
    $assetItemCounts[$itemType] = ($assetItemCounts[$itemType] ?? 0) + 1;
}
arsort($assetConditionCounts);
arsort($assetItemCounts);
$assetItemCounts = array_slice($assetItemCounts, 0, 8, true);
$maxPackageYearTotal = max(array_merge([1], array_values($packageYearTotals)));
$maxAssetConditionTotal = max(array_merge([1], array_values($assetConditionCounts)));
$maxAssetItemTotal = max(array_merge([1], array_values($assetItemCounts)));
$schoolChartColors = ['#0d4f2d', '#1f8a50', '#f5c242', '#5bb37f', '#b8860b', '#7a8a80'];
$packageTypeGrandTotal = array_sum($packageTypeTotals);
$packageDonutSegments = [];
$packageDonutStart = 0.0;
foreach (array_values($packageTypeTotals) as $index => $total) {
    $slice = $packageTypeGrandTotal > 0 ? ($total / $packageTypeGrandTotal) * 100 : 0;
    $packageDonutEnd = $packageDonutStart + $slice;
    $packageDonutSegments[] = $schoolChartColors[$index % count($schoolChartColors)] . ' ' . round($packageDonutStart, 2) . '% ' . round($packageDonutEnd, 2) . '%';
    $packageDonutStart = $packageDonutEnd;
}
$packageDonutGradient = $packageDonutSegments ? 'conic-gradient(' . implode(', ', $packageDonutSegments) . ')' : 'conic-gradient(#e9edf3 0 100%)';
$profileReady = trim((string)($details['complete_address']??''))!=='' && trim((string)($details['school_head']??''))!=='';
$connectivityReady = trim((string)($primaryConnection['access_status']??''))!=='';
$inventoryReady = $assetCount > 0;
$personnelReady = count($personnelRecords) > 0;
$workspaceStepsComplete = count(array_filter([$profileReady,$connectivityReady,$inventoryReady,$personnelReady]));
$workspacePercent = (int)round(($workspaceStepsComplete/4)*100);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($school['school_name']) ?> | School Portal</title>
  <link rel="icon" type="image/png" sizes="192x192" href="assets/images/favicon/dcp-192.png?v=20261130">
  <link rel="shortcut icon" href="assets/images/favicon/favicon.ico?v=20261130">
  <link rel="apple-touch-icon" href="assets/images/favicon/apple-touch-icon.png?v=20261130">
  <?php dcpStyles(); ?>
  <?php if(($schoolPortalView??'')==='profile'): ?><link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin=""><?php endif; ?>
</head>
<body class="school-portal-app">
<div class="layout">
  <aside class="sidebar">
    <div class="brand"><div class="brand-mark system-logo-mark"><img src="assets/images/dcp-logo-reverse.webp?v=20261130" alt="DCP Portal logo" width="222" height="256"></div><div><strong>School Portal</strong><small><?= e($school['school_id']) ?></small></div></div>
    <nav class="nav" aria-label="School portal navigation">
      <div class="nav-group"><span class="nav-group-label">Overview</span>
        <a class="<?= $schoolPortalNavClass('dashboard') ?>" href="school-portal.php?view=dashboard"><span class="icon" aria-hidden="true">dashboard</span><span>Dashboard</span></a>
        <a class="<?= $schoolPortalNavClass('analytics') ?>" href="school-portal.php?view=analytics"><span class="icon" aria-hidden="true">bar_chart</span><span>Reports &amp; Charts</span></a>
      </div>
      <div class="nav-group"><span class="nav-group-label">Manage School Data</span>
        <a class="<?= $schoolPortalNavClass('assets') ?>" href="school-portal.php?view=assets&amp;section=inventory"><span class="icon" aria-hidden="true">devices</span><span>ICT Inventory</span></a>
        <a class="<?= $schoolPortalNavClass('packages') ?>" href="school-portal.php?view=packages&amp;section=history"><span class="icon" aria-hidden="true">inventory_2</span><span>Packages</span></a>
        <a class="<?= $schoolPortalNavClass('personnel') ?>" href="school-portal.php?view=personnel"><span class="icon" aria-hidden="true">groups</span><span>Personnel</span></a>
        <a class="<?= $schoolPortalNavClass('teacher-laptops') ?>" href="school-portal.php?view=teacher-laptops"><span class="icon" aria-hidden="true">laptop_chromebook</span><span>Teacher Laptops</span></a>
        <a class="<?= $schoolPortalNavClass('internet') ?>" href="school-portal.php?view=internet"><span class="icon" aria-hidden="true">wifi</span><span>Internet Providers</span></a>
        <a class="<?= $schoolPortalNavClass('profile') ?>" href="school-portal.php?view=profile"><span class="icon" aria-hidden="true">school</span><span>School Profile</span></a>
      </div>
      <div class="nav-group"><span class="nav-group-label">Tools &amp; Account</span>
        <a class="<?= $schoolPortalNavClass('activity') ?>" href="school-portal.php?view=activity"><span class="icon" aria-hidden="true">history</span><span>Change History</span></a>
        <a class="<?= $schoolPortalNavClass('inventory-upload') ?>" href="school-portal.php?view=inventory-upload"><span class="icon" aria-hidden="true">table_view</span><span>Legacy Excel Import</span></a>
        <a class="<?= $schoolPortalNavClass('account') ?>" href="school-portal.php?view=account"><span class="icon" aria-hidden="true">settings</span><span>Account</span></a>
        <form method="post" class="nav-logout-form"><input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>"><input type="hidden" name="action" value="school_logout"><button class="nav-logout-button" type="submit"><span class="icon" aria-hidden="true">logout</span><span>Log Out</span></button></form>
      </div>
    </nav>
    <div class="sidebar-note"><strong>Excel is optional.</strong><br>Maintain packages, equipment, personnel, and connectivity directly in this portal.</div>
  </aside>
  <main>
    <header class="topbar">
      <div class="school-topbar-title">
        <h1><?= e($schoolPortalViews[$schoolPortalView][0]) ?></h1>
        <p class="subtitle"><?= e(ucfirst($schoolPortalViews[$schoolPortalView][1])) ?></p>
      </div>
      <?php if (false): ?>
      <div><h1><?= e($school['school_name']) ?></h1><p class="subtitle"><?= e($school['school_id']) ?> · <?= e($_SESSION['school_email']) ?> · <?= e($school['district']) ?></p></div>
      <?php endif; ?>
      <div class="school-identity" title="<?= e($_SESSION['school_email']) ?>">
        <span class="school-identity-icon material-symbols-rounded" aria-hidden="true">school</span>
        <div><strong><?= e($school['school_name']) ?></strong><small>School ID <?= e($school['school_id']) ?><?= trim((string)$school['district'])!=='' ? ' · '.e($school['district']) : '' ?></small></div>
      </div>
    </header>
    <?php if ($flash): ?><div class="flash <?= $flash[1] === 'error' ? 'error' : '' ?>"><?= e($flash[0]) ?></div><?php endif; ?>

    <?php if($activeTeacherLaptopCampaigns && in_array($schoolPortalView,['dashboard','teacher-laptops'],true)): ?>
    <section class="panel campaign-callout" id="teacher-laptop-campaign">
      <div class="panel-head"><div><span class="badge pending">ICT Unit Update Campaign</span><h2>Update teachers with laptops</h2><p class="subtitle">Review the automatically consolidated asset records, correct teacher assignments and laptop conditions, then submit your update.</p></div><a class="btn <?= $schoolPortalView==='teacher-laptops'?'secondary':'' ?>" href="school-portal.php?view=teacher-laptops#teacher-laptop-campaign"><?= $schoolPortalView==='teacher-laptops'?'Review records below':'Start update' ?></a></div>
      <?php foreach($activeTeacherLaptopCampaigns as $campaign): ?><div class="campaign-row"><div><strong><?= e($campaign['title']) ?></strong><?php if($campaign['instructions']): ?><p class="muted"><?= nl2br(e($campaign['instructions'])) ?></p><?php endif; ?><small>Started <?= e(date('M j, Y',strtotime($campaign['start_date']))) ?><?= $campaign['due_date']?' · Due '.e(date('M j, Y',strtotime($campaign['due_date']))):'' ?></small></div><span class="badge <?= $campaign['school_status']==='Submitted'?'':($campaign['school_status']==='In Progress'?'pending':'issue') ?>"><?= e($campaign['school_status']) ?></span><?php if($schoolPortalView==='teacher-laptops'): ?><form method="post" onsubmit="return confirm('Submit your teacher laptop update to the ICT Unit?');"><input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>"><input type="hidden" name="action" value="submit_teacher_laptop_campaign"><input type="hidden" name="campaign_id" value="<?= (int)$campaign['id'] ?>"><input name="campaign_notes" placeholder="Optional submission note" value=""><button class="btn small" type="submit"><?= $campaign['school_status']==='Submitted'?'Resubmit Update':'Submit Update' ?></button></form><?php endif; ?></div><?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php if ($schoolPortalView === 'dashboard'): ?>
    <section class="school-workspace-hero">
      <div><span class="school-hero-kicker"><?php $schoolHour=(int)(new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('G'); ?><?= $schoolHour < 12 ? 'Good morning' : ($schoolHour < 18 ? 'Good afternoon' : 'Good evening') ?></span><h2><?= e($school['school_name']) ?></h2><p>Keep your school's ICT records up to date: equipment, packages, personnel and internet access, all in one place. No spreadsheet needed.</p></div>
      <div class="workspace-progress"><strong><?= $workspacePercent ?>%</strong><span>basic setup complete</span><div class="workspace-progress-track"><i style="width:<?= $workspacePercent ?>%"></i></div></div>
    </section>
    <section class="cards">
      <div class="card"><span>Package Records</span><strong><?= number_format(count($receipts)) ?></strong><small>DCP and ICT packages linked to your school</small></div>
      <div class="card"><span>ICT Equipment</span><strong><?= number_format($assetCount) ?></strong><small>items maintained in your digital inventory</small></div>
      <div class="card"><span>Personnel</span><strong><?= number_format(count($personnelRecords)) ?></strong><small>school workforce records</small></div>
      <div class="card"><span>Internet Connections</span><strong><?= number_format(count($connections)) ?></strong><small>provider records for your school</small></div>
    </section>

    <section class="panel workspace-checklist"><div class="panel-head"><div><h2>School data checklist</h2><p class="subtitle">Complete these sections once, then update records whenever something changes.</p></div><span class="summary-chip"><strong><?= $workspaceStepsComplete ?>/4</strong> ready</span></div><div class="workspace-step-grid"><a href="school-portal.php?view=profile" class="workspace-step <?= $profileReady?'complete':'' ?>"><span class="<?= $profileReady?'step-icon':'' ?>"><?= $profileReady?'check':'1' ?></span><div><strong>School profile</strong><small><?= $profileReady?'Basic information recorded':'Add address and school head' ?></small></div></a><a href="school-portal.php?view=internet" class="workspace-step <?= $connectivityReady?'complete':'' ?>"><span class="<?= $connectivityReady?'step-icon':'' ?>"><?= $connectivityReady?'check':'2' ?></span><div><strong>Internet access</strong><small><?= $connectivityReady?'Connectivity recorded':'Add at least one ISP connection' ?></small></div></a><a href="school-portal.php?view=assets&amp;section=inventory" class="workspace-step <?= $inventoryReady?'complete':'' ?>"><span class="<?= $inventoryReady?'step-icon':'' ?>"><?= $inventoryReady?'check':'3' ?></span><div><strong>ICT inventory</strong><small><?= $inventoryReady?number_format($assetCount).' equipment items':'Add equipment directly' ?></small></div></a><a href="school-portal.php?view=personnel" class="workspace-step <?= $personnelReady?'complete':'' ?>"><span class="<?= $personnelReady?'step-icon':'' ?>"><?= $personnelReady?'check':'4' ?></span><div><strong>Personnel</strong><small><?= $personnelReady?number_format(count($personnelRecords)).' personnel records':'Add personnel directly' ?></small></div></a></div></section>

    <section class="panel">
      <div class="panel-head"><div><h2>Quick actions</h2><p class="subtitle">Choose a task to maintain your records directly.</p></div></div>
      <div class="quality-grid">
        <a class="quality-card" href="school-portal.php?view=packages&amp;section=manage"><span class="quality-icon material-symbols-rounded" aria-hidden="true">add_box</span><div><span>Add / update package</span><strong>Package</strong><small>Record received DCP, L4T, eLC, Starlink, or other ICT package.</small></div></a>
        <a class="quality-card" href="school-portal.php?view=assets&amp;section=manage"><span class="quality-icon material-symbols-rounded" aria-hidden="true">devices</span><div><span>Add / edit serialized equipment</span><strong>Assets</strong><small>Add device serials or correct location, user, condition, and other details.</small></div></a>
        <a class="quality-card" href="school-portal.php?view=personnel"><span class="quality-icon material-symbols-rounded" aria-hidden="true">person_add</span><div><span>Add or update staff</span><strong>Personnel</strong><small>Maintain names, positions, contact details, and employment status.</small></div></a>
        <a class="quality-card" href="school-portal.php?view=profile"><span class="quality-icon material-symbols-rounded" aria-hidden="true">edit_location_alt</span><div><span>Update school details</span><strong>Profile</strong><small>Correct address, responsible personnel, and coordinates.</small></div></a>
      </div>
      <?php if (false): ?>
      <div class="quality-grid">
        <a class="quality-card" href="school-portal.php?view=packages#school-data-requests"><span class="quality-icon material-symbols-rounded" aria-hidden="true">add_box</span><div><span>Add / update package</span><strong>Package</strong><small>Record received DCP, L4T, eLC, Starlink, or other ICT package.</small></div></a>
        <a class="quality-card" href="#asset-request"><span class="quality-icon material-symbols-rounded" aria-hidden="true">devices</span><div><span>Add / edit serialized equipment</span><strong>Assets</strong><small>Add device serials or correct location, user, condition, and other details.</small></div></a>
        <a class="quality-card" href="#profile-connectivity"><span class="quality-icon material-symbols-rounded" aria-hidden="true">edit_location_alt</span><div><span>Update school details</span><strong>Profile</strong><small>Correct address, personnel, coordinates, and internet information.</small></div></a>
      </div>
      <?php endif; ?>
    </section>

    <?php endif; ?>
    <?php if ($schoolPortalView === 'personnel'): ?>
      <section class="cards">
        <div class="card"><span>Total Records</span><strong><?= number_format(count($personnelRecords)) ?></strong><small>all personnel records for your school</small></div>
        <div class="card"><span>Active Personnel</span><strong><?= number_format($personnelActiveCount) ?></strong><small><?= number_format(count($personnelRecords)-$personnelActiveCount) ?> inactive</small></div>
        <div class="card"><span>Teaching</span><strong><?= number_format($personnelTeachingCount) ?></strong><small>active teaching personnel</small></div>
        <div class="card"><span>Non-Teaching</span><strong><?= number_format($personnelNonTeachingCount) ?></strong><small>active non-teaching personnel</small></div>
      </section>
      <section class="panel" id="school-personnel">
        <div class="panel-head">
          <div><h2>School personnel</h2><p class="subtitle"><?= $personnelSearch!==''?number_format(count($personnelRows)).' matching of '.number_format(count($personnelRecords)):number_format(count($personnelRecords)) ?> personnel record<?= count($personnelRecords)===1?'':'s' ?>.</p></div>
          <form method="get" action="school-portal.php#school-personnel" style="display:flex;gap:8px;align-items:center"><input type="hidden" name="view" value="personnel"><input name="personnel_q" value="<?= e($personnelSearch) ?>" placeholder="Search name, ID, position, or email" aria-label="Search school personnel"><button class="btn secondary" type="submit">Search</button><?php if($personnelSearch!==''): ?><a class="btn secondary" href="school-portal.php?view=personnel#school-personnel">Clear</a><?php endif; ?></form>
        </div>
        <form method="post" class="panel" style="margin-bottom:18px" onsubmit="return confirm('Save this personnel record?');"><input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>"><input type="hidden" name="action" value="save_school_personnel"><input type="hidden" name="personnel_id" value="<?= $editPersonnel?(int)$editPersonnel['id']:0 ?>"><h3><?= $editPersonnel?'Edit Personnel':'Add Personnel' ?></h3><div class="form-grid" style="margin-top:12px"><div><label>Full name *</label><input required name="full_name" value="<?= e($editPersonnel['full_name']??'') ?>"></div><div><label>Employee ID</label><input name="employee_id" value="<?= e($editPersonnel['employee_id']??'') ?>"></div><div><label>Position</label><input name="position" value="<?= e($editPersonnel['position']??'') ?>"></div><div><label>DepEd email</label><input type="email" name="deped_email" value="<?= e($editPersonnel['deped_email']??'') ?>"></div><div><label>Personal email</label><input type="email" name="personal_email" value="<?= e($editPersonnel['personal_email']??'') ?>"></div><div><label>Mobile</label><input name="mobile_1" value="<?= e($editPersonnel['mobile_1']??'') ?>"></div><div><label>Date hired</label><input type="date" name="date_hired" value="<?= e($editPersonnel['date_hired']??'') ?>"></div><div><label>Fund source</label><input name="fund_source" value="<?= e($editPersonnel['fund_source']??'') ?>"></div><div><label><input type="checkbox" name="is_oic" <?= !empty($editPersonnel['is_oic'])?'checked':'' ?>> OIC</label><input name="oic_office" value="<?= e($editPersonnel['oic_office']??'') ?>" placeholder="OIC office"></div><?php if($editPersonnel): personnelTransferControl($pdo); endif; ?><div><label><input type="checkbox" name="inactive" <?= !empty($editPersonnel['inactive'])?'checked':'' ?>> Inactive</label></div></div><div class="actions" style="margin-top:14px"><button class="btn" type="submit"><?= $editPersonnel?'Save Changes':'Add Personnel' ?></button><?php if($editPersonnel): ?><a class="btn secondary" href="school-portal.php?view=personnel">Cancel Edit</a><?php endif; ?></div></form>
        <div class="table-wrap"><table><thead><tr><th>Personnel / Employee ID</th><th>Category / Position</th><th>Contact</th><th>Date Hired</th><th>Fund Source</th><th>Status</th><th>Action</th></tr></thead><tbody>
          <?php foreach($personnelRows as $person): $personCategory=schoolPersonnelCategory((string)($person['position']??'')); $personCategoryClass=$personCategory==='Non-Teaching'?'pending':($personCategory==='Unclassified'?'issue':''); ?><tr><td><strong><?= e($person['full_name']) ?></strong><div class="muted">Employee ID: <?= e($person['employee_id']?:'Not recorded') ?></div></td><td><span class="badge <?= $personCategoryClass ?>"><?= e($personCategory) ?></span><div class="muted"><?= e($person['position']?:'Position not recorded') ?></div><?php if($person['is_oic']): ?><div><span class="badge pending">OIC</span> <span class="muted"><?= e($person['oic_office']??'') ?></span></div><?php endif; ?></td><td><?= e($person['deped_email']?:($person['personal_email']?:'Not recorded')) ?><div class="muted"><?= e($person['mobile_1']?:'') ?></div></td><td><?= e($person['date_hired']?:'Not recorded') ?></td><td><?= e($person['fund_source']?:'Not recorded') ?></td><td><span class="badge <?= $person['inactive']?'issue':'' ?>"><?= $person['inactive']?'Inactive':'Active' ?></span></td><td><div class="actions"><a class="btn secondary small" href="school-portal.php?view=personnel&amp;edit_personnel=<?= (int)$person['id'] ?>#school-personnel">Edit</a><form method="post" onsubmit="return confirm('Delete this personnel record? This cannot be undone.');"><input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>"><input type="hidden" name="action" value="delete_school_personnel"><input type="hidden" name="personnel_id" value="<?= (int)$person['id'] ?>"><button class="btn secondary small" type="submit">Delete</button></form></div></td></tr><?php endforeach; ?>
          <?php if(!$personnelRows): ?><tr><td colspan="7" class="empty"><?= $personnelSearch!==''?'No personnel matched your search.':'No personnel records uploaded for this school yet.' ?></td></tr><?php endif; ?>
        </tbody></table></div>
      </section>
    <?php endif; ?>
    <?php if ($schoolPortalView === 'inventory-upload'): $inventoryPreview=$_SESSION['school_inventory_preview']??null; $previewFile=$_SESSION['school_inventory_preview_file']??''; $inventoryQueueCount=count($_SESSION['school_inventory_preview_queue']??[]); ?>
      <?php if (!$inventoryPreview): ?>
      <section class="panel">
        <div class="panel-head"><div><h2>Optional legacy Excel migration</h2><p class="subtitle">Use this only to move an existing workbook into the portal. For daily inventory work, add and update records directly under ICT Inventory, Packages, and Personnel.</p></div><span class="badge pending">Optional tool</span></div>
        <form method="post" enctype="multipart/form-data" data-inventory-processing>
          <input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>"><input type="hidden" name="action" value="preview_school_inventory_workbook">
          <div class="form-grid"><div class="wide"><label>DCP inventory Excel workbooks *</label><input required multiple type="file" name="inventory_files[]" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"><div class="muted" style="margin-top:6px">Select one or several standard workbooks for this school. Each is reviewed separately; maximum 25 MB per file.</div></div></div>
          <div class="actions" style="margin-top:18px"><button class="btn" type="submit">Preview Legacy Workbooks</button><a class="btn secondary" href="school-portal.php?view=assets&amp;section=inventory">Manage Inventory Directly</a></div>
        </form>
        <div class="summary-strip" style="margin-top:20px"><span class="summary-chip">School profile</span><span class="summary-chip">Packages and equipment</span><span class="summary-chip">Personnel</span><span class="summary-chip">Internet connectivity</span></div>
      </section>
      <?php else: $duplicates=$inventoryPreview['duplicate_summary']??['has_duplicates'=>false]; $previewValue=array_sum(array_map(static fn(array $a):float=>(float)($a['acquisition_cost']??0),$inventoryPreview['assets'])); ?>
      <section class="panel">
        <div class="panel-head"><div><h2>Review extracted inventory</h2><p class="subtitle"><?= e($previewFile) ?> &middot; No database changes have been made yet.</p></div><span class="badge">Ready for review<?= $inventoryQueueCount?' · '.$inventoryQueueCount.' queued':'' ?></span></div>
        <div class="cards">
          <div class="card"><span>Matched School</span><strong style="font-size:20px"><?= e($inventoryPreview['registry_school']['school_name']) ?></strong><small><?= e($inventoryPreview['school']['school_id']) ?></small></div>
          <div class="card"><span>DCP Packages</span><strong><?= number_format(count($inventoryPreview['packages'])) ?></strong><small>package/year combinations</small></div>
          <div class="card"><span>Equipment Assets</span><strong><?= number_format(count($inventoryPreview['assets'])) ?></strong><small>equipment rows</small></div>
          <div class="card"><span>Personnel</span><strong><?= number_format(count($inventoryPreview['personnel']??[])) ?></strong><small>personnel records</small></div>
          <div class="card"><span>Recorded Value</span><strong style="font-size:24px">&#8369;<?= number_format($previewValue,2) ?></strong><small>available acquisition costs</small></div>
        </div>
        <?php if (!empty($duplicates['has_duplicates'])): ?><div class="panel" style="margin:20px 0;border:1px solid #c69a45;background:#fff9ea"><h2>Existing matching records found</h2><p class="subtitle">Choose whether to update matches or keep existing records and add only new ones.</p></div><?php endif; ?>
        <div class="table-wrap"><table><thead><tr><th>Year</th><th>Package</th><th>Quantity</th><th>Serialized Items</th><th>Condition</th></tr></thead><tbody><?php foreach($inventoryPreview['packages'] as $package): ?><tr><td><?= e((string)$package['program_year']) ?></td><td class="school-name"><?= e($package['package_type']) ?></td><td><?= number_format((int)$package['quantity']) ?></td><td><?= number_format((int)$package['asset_count']) ?></td><td><?= e($package['functionality_status']) ?></td></tr><?php endforeach; ?></tbody></table></div>
        <div class="actions" style="margin-top:20px">
          <form method="post" data-inventory-processing><input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>"><input type="hidden" name="action" value="confirm_school_inventory_import"><input type="hidden" name="overwrite_existing" value="1"><button class="btn" type="submit" onclick="return confirm('Import this workbook and update matching records?')"><?= !empty($duplicates['has_duplicates'])?'Overwrite / Update Existing':'Confirm and Import' ?></button></form>
          <?php if (!empty($duplicates['has_duplicates'])): ?><form method="post" data-inventory-processing><input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>"><input type="hidden" name="action" value="confirm_school_inventory_import"><input type="hidden" name="overwrite_existing" value="0"><button class="btn secondary" type="submit" onclick="return confirm('Keep existing records unchanged and import only new records?')">Import New Records Only</button></form><?php endif; ?>
          <form method="post"><input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>"><input type="hidden" name="action" value="cancel_school_inventory_import"><button class="btn secondary" type="submit">Cancel Preview</button></form>
        </div>
      </section>
      <?php endif; ?>
      <script>
      (()=>{document.querySelectorAll('[data-inventory-processing]:not([enctype="multipart/form-data"])').forEach(form=>form.addEventListener('submit',event=>{if(form.dataset.busy==='1'){event.preventDefault();return;}event.preventDefault();form.dataset.busy='1';const button=form.querySelector('button[type="submit"]');if(button){button.disabled=true;button.dataset.originalText=button.textContent;button.innerHTML='<span class="button-spinner" aria-hidden="true"></span> Processing workbook…';}let status=form.querySelector('.inventory-processing-status');if(!status){status=document.createElement('div');status.className='inventory-processing-status';status.setAttribute('role','status');status.setAttribute('aria-live','polite');status.innerHTML='<strong>Processing the Excel file…</strong><span>Reading sheets, checking duplicates, and preparing records.</span><i></i>';form.append(status);}status.scrollIntoView({behavior:'smooth',block:'nearest'});requestAnimationFrame(()=>requestAnimationFrame(()=>setTimeout(()=>HTMLFormElement.prototype.submit.call(form),80)));}))})();
      </script>
    <?php endif; ?>
    <?php if ($schoolPortalView === 'analytics'): ?>
    <section class="panel">
      <div class="panel-head">
        <div><h2>School package charts</h2><p class="subtitle">Visual summary of all package quantities currently recorded for your school.</p></div>
        <a class="btn secondary small" href="school-portal.php?view=packages&amp;section=history">Open packages</a>
      </div>
      <div class="package-chart-grid">
        <div class="package-donut-block">
          <div class="donut-chart package-mix" style="--donut-gradient: <?= e($packageDonutGradient) ?>">
            <div class="donut-value"><strong><?= number_format($packageTypeGrandTotal) ?></strong><span>package qty</span></div>
          </div>
          <div>
            <?php $packageTypeIndex = 0; foreach ($packageTypeTotals as $packageName => $packageTotal): ?>
              <?php
                $packageColor = $schoolChartColors[$packageTypeIndex % count($schoolChartColors)];
                $packagePercent = $packageTypeGrandTotal > 0 ? round(($packageTotal / $packageTypeGrandTotal) * 100, 1) : 0;
              ?>
              <div class="legend-item">
                <span class="legend-label"><span class="legend-dot" style="background: <?= e($packageColor) ?>"></span><?= e($packageName) ?></span>
                <strong><?= number_format((int)$packageTotal) ?> <span class="muted"><?= e((string)$packagePercent) ?>%</span></strong>
              </div>
            <?php $packageTypeIndex++; endforeach; ?>
            <?php if (!$packageTypeTotals): ?><div class="empty">No package data yet.</div><?php endif; ?>
          </div>
        </div>

        <div>
          <h2>Package quantities by year</h2>
          <p class="subtitle">Total recorded quantity per program year.</p>
          <?php foreach ($packageYearTotals as $yearLabel => $yearTotal): ?>
            <?php $yearWidth = round(($yearTotal / $maxPackageYearTotal) * 100, 1); ?>
            <div class="bar-row">
              <span><?= e((string)$yearLabel) ?></span>
              <div class="bar-track"><div class="bar-fill" style="width: <?= e((string)$yearWidth) ?>%"></div></div>
              <strong><?= number_format((int)$yearTotal) ?></strong>
            </div>
          <?php endforeach; ?>
          <?php if (!$packageYearTotals): ?><div class="empty">No yearly package data yet.</div><?php endif; ?>
        </div>
      </div>
    </section>

    <div class="grid-2">
      <section class="panel">
        <div class="panel-head"><div><h2>Asset condition chart</h2><p class="subtitle">How your serialized equipment is currently classified.</p></div><a class="btn secondary small" href="school-portal.php?view=assets&amp;section=inventory">Open assets</a></div>
        <?php foreach ($assetConditionCounts as $conditionLabel => $conditionTotal): ?>
          <?php $conditionWidth = round(($conditionTotal / $maxAssetConditionTotal) * 100, 1); ?>
          <div class="bar-row package-type">
            <span><?= e($conditionLabel) ?></span>
            <div class="bar-track"><div class="bar-fill" style="width: <?= e((string)$conditionWidth) ?>%"></div></div>
            <strong><?= number_format((int)$conditionTotal) ?></strong>
          </div>
        <?php endforeach; ?>
        <?php if (!$assetConditionCounts): ?><div class="empty">No asset condition data yet.</div><?php endif; ?>
      </section>

      <section class="panel">
        <div class="panel-head"><div><h2>Asset item type chart</h2><p class="subtitle">Top serialized equipment types recorded for your school.</p></div></div>
        <?php foreach ($assetItemCounts as $itemLabel => $itemTotal): ?>
          <?php $itemWidth = round(($itemTotal / $maxAssetItemTotal) * 100, 1); ?>
          <div class="bar-row package-type">
            <span><?= e($itemLabel) ?></span>
            <div class="bar-track"><div class="bar-fill" style="width: <?= e((string)$itemWidth) ?>%"></div></div>
            <strong><?= number_format((int)$itemTotal) ?></strong>
          </div>
        <?php endforeach; ?>
        <?php if (!$assetItemCounts): ?><div class="empty">No asset item data yet.</div><?php endif; ?>
      </section>
    </div>

    <?php endif; ?>
    <?php if ($schoolPortalView === 'dashboard'): ?>
    <div class="grid-2">
      <section class="panel">
        <div class="panel-head"><div><h2>Recent packages</h2><p class="subtitle">Latest recorded package entries for your school.</p></div><a class="btn secondary small" href="school-portal.php?view=packages&amp;section=history">View all</a></div>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Year</th><th>Package</th><th>Qty</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($recentReceipts as $receipt): ?>
              <tr><td><?= e((string)$receipt['program_year']) ?></td><td class="school-name"><?= e($receipt['package_type']) ?></td><td><?= number_format((int)$receipt['quantity']) ?></td><td><span class="badge"><?= e($receipt['status']) ?></span></td></tr>
            <?php endforeach; ?>
            <?php if (!$recentReceipts): ?><tr><td colspan="4" class="empty">No package records yet.</td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <section class="panel">
        <div class="panel-head"><div><h2>Internet providers</h2><p class="subtitle">All connectivity subscriptions registered for your school.</p></div><a class="btn secondary small" href="school-portal.php?view=internet">Manage</a></div>
        <?php foreach(array_slice($connections,0,5) as $connection): ?><div class="statline"><span><strong><?= e($connection['provider_name']) ?></strong><small><?= e($connection['connection_type']?:'Type not recorded') ?> · <?= e($connection['plan_description']?:'Plan not recorded') ?></small></span><span class="badge <?= ($connection['connection_status']??'Active')==='Active'?'':'pending' ?>"><?= e($connection['connection_status']??'Active') ?></span></div><?php endforeach; ?>
        <?php if(!$connections): ?><div class="empty">No ISP connections recorded yet.</div><?php endif; ?>
        <div class="summary-strip"><span class="summary-chip"><strong><?= number_format(count($connections)) ?></strong> total connections</span><span class="summary-chip"><strong><?= number_format(count(array_filter($connections,static fn($row)=>(string)($row['connection_status']??'Active')==='Active'))) ?></strong> active</span></div>
      </section>
    </div>

    <section class="panel dashboard-laptop-summary">
      <div class="panel-head"><div><h2>Teacher laptop coverage</h2><p class="subtitle">Current teacher-to-laptop accountability for this school.</p></div><a class="btn secondary small" href="school-portal.php?view=teacher-laptops">Manage laptops</a></div>
      <div class="summary-strip"><span class="summary-chip"><strong><?= number_format((int)$teacherLaptopSummary['total_teachers']) ?></strong> teachers</span><span class="summary-chip"><strong><?= number_format((int)$teacherLaptopSummary['teachers_with_laptops']) ?></strong> with laptops</span><span class="summary-chip"><strong><?= number_format((int)$teacherLaptopSummary['teachers_without_laptops']) ?></strong> without laptops</span><span class="summary-chip"><strong><?= number_format((int)$teacherLaptopSummary['repair_laptops']+(int)$teacherLaptopSummary['unserviceable_laptops']) ?></strong> need attention</span></div>
    </section>

    <div class="grid-2">
      <section class="panel">
        <div class="panel-head"><div><h2>Recent assets</h2><p class="subtitle">Newest serialized equipment records.</p></div><a class="btn secondary small" href="school-portal.php?view=assets&amp;section=inventory">View all</a></div>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Item</th><th>Serial</th><th>Condition</th></tr></thead>
            <tbody>
            <?php foreach ($recentAssets as $asset): ?>
              <tr><td class="school-name"><?= e($asset['item_type']) ?><div class="muted"><?= e($asset['package_type']) ?> - <?= e((string)$asset['program_year']) ?></div></td><td><?= e($asset['serial_no'] ?: 'No serial no.') ?></td><td><span class="badge"><?= e($asset['condition_status']) ?></span></td></tr>
            <?php endforeach; ?>
            <?php if (!$recentAssets): ?><tr><td colspan="3" class="empty">No serialized assets yet.</td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <section class="panel">
        <div class="panel-head"><div><h2>Recent portal updates</h2><p class="subtitle">Latest direct saves made by your school account.</p></div></div>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Ref</th><th>Type</th><th>Saved</th></tr></thead>
            <tbody>
            <?php foreach ($recentDataRequests as $requestRow): ?>
              <tr><td>#<?= (int)$requestRow['id'] ?></td><td><?= e($requestTypeLabel((string)$requestRow['request_type'])) ?></td><td><?= e(date('M j, Y g:i A', strtotime($requestRow['created_at']))) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$recentDataRequests): ?><tr><td colspan="3" class="empty">No school portal activity logged yet.</td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </div>
    <?php endif; ?>

    <?php if ($schoolPortalView === 'packages'): ?>
    <nav class="tabs portal-section-tabs" aria-label="Package sections">
      <a class="<?= $schoolPortalSection === 'history' ? 'active' : '' ?>" href="school-portal.php?view=packages&amp;section=history">Package History</a>
      <a class="<?= $schoolPortalSection === 'manage' ? 'active' : '' ?>" href="school-portal.php?view=packages&amp;section=manage">Add or Update Package</a>
    </nav>
    <?php if ($schoolPortalSection === 'history'): ?>
    <section class="panel">
      <div class="panel-head">
        <div><h2>Package history</h2><p class="subtitle">Review the packages currently recorded for your school.</p></div>
      </div>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Year</th><th>Package</th><th>Qty</th><th>Status</th><th>Functionality</th><th>Remarks</th></tr></thead>
          <tbody>
          <?php foreach ($receipts as $receipt): ?>
            <tr><td><?= e((string)$receipt['program_year']) ?></td><td class="school-name"><?= e($receipt['package_type']) ?></td><td><?= number_format((int)$receipt['quantity']) ?></td><td><span class="badge"><?= e($receipt['status']) ?></span></td><td><span class="badge"><?= e($receipt['functionality_status']) ?></span></td><td><?= e($receipt['remarks'] ?: '—') ?></td></tr>
          <?php endforeach; ?>
          <?php if (!$receipts): ?><tr><td colspan="6" class="empty">No DCP package records are currently linked to this school.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
      <?php if($receipts): ?><div class="panel" style="margin-top:16px"><h3>Manage package records</h3><?php foreach($receipts as $receipt): ?><div class="statline"><span><?= e($receipt['package_type']) ?> (<?= e((string)$receipt['program_year']) ?>)</span><div class="actions"><a class="btn secondary small" href="school-portal.php?view=packages&amp;section=manage&amp;edit_receipt=<?= (int)$receipt['id'] ?>">Edit</a><form method="post" onsubmit="return confirm('Delete this package and all assets linked to it? This cannot be undone.');"><input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>"><input type="hidden" name="action" value="delete_school_package"><input type="hidden" name="package_id" value="<?= (int)$receipt['id'] ?>"><button class="btn secondary small" type="submit">Delete</button></form></div></div><?php endforeach; ?></div><?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($schoolPortalSection === 'manage'): ?>
    <section class="panel" id="school-data-requests">
      <div class="panel-head">
        <div>
          <h2>Add or update package</h2>
          <p class="subtitle">Package changes save immediately. If the same package/year already exists, it will be updated.</p>
        </div>
        <span class="badge">Direct save</span>
      </div>
      <div class="grid-2">
        <form method="post" id="school-package-form" data-crud-modal-form data-crud-title="<?= $editReceipt?'Edit Package':'Add Package' ?>" data-crud-auto-open="1" class="panel" onsubmit="return confirm('Save this package record now? If the same package/year already exists, it will be updated.');">
          <input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>">
          <input type="hidden" name="action" value="submit_school_package_request">
          <input type="hidden" name="target_receipt_id" value="<?= $editReceipt?(int)$editReceipt['id']:0 ?>">
          <h2>Add or update package</h2>
          <p class="subtitle">Use this if your school received a package that is missing above, or to correct the same package/year.</p>
          <div class="form-grid" style="margin-top:14px">
            <div><label>Program year</label><input required name="program_year" inputmode="numeric" value="<?= e((string)($editReceipt['program_year']??date('Y'))) ?>"></div>
            <div><label>Date received</label><input name="date_received" type="date" value="<?= e($editReceipt['date_received']??'') ?>"></div>
            <div class="wide"><label>Package type</label><input required name="package_type" value="<?= e($editReceipt['package_type']??'') ?>" placeholder="e.g. DCP Equipment Package, Laptop for Teacher (L4T), Starlink Package"></div>
            <div><label>Quantity</label><input required name="quantity" inputmode="numeric" value="<?= e((string)($editReceipt['quantity']??1)) ?>"></div>
            <div><label>Funding source</label><input name="funding_source" value="<?= e($editReceipt['funding_source']??'School Portal Upload') ?>"></div>
            <div><label>Status</label><select name="status"><?php foreach(['Received','For Validation','Pending Documentation'] as $option): ?><option <?= ($editReceipt['status']??'Received')===$option?'selected':'' ?>><?= e($option) ?></option><?php endforeach; ?></select></div>
            <div><label>Functionality</label><select name="functionality_status"><?php foreach(['Not Yet Inspected','Functional','For Repair','Partially Functional','Unserviceable'] as $option): ?><option <?= ($editReceipt['functionality_status']??'Not Yet Inspected')===$option?'selected':'' ?>><?= e($option) ?></option><?php endforeach; ?></select></div>
            <div class="wide"><label>Remarks</label><textarea name="remarks" rows="3" placeholder="Short description, delivery note, or other details"><?= e($editReceipt['remarks']??'') ?></textarea></div>
            <div class="wide"><label>School note</label><textarea name="school_note" rows="3" placeholder="Optional explanation for this package update"></textarea></div>
          </div>
          <div class="actions" style="margin-top:16px"><button class="btn" type="submit"><?= $editReceipt?'Save Package Changes':'Save Package Now' ?></button><?php if($editReceipt): ?><a class="btn secondary" href="school-portal.php?view=packages&amp;section=manage">Cancel Edit</a><?php endif; ?></div>
        </form>
      </div>
      <?php if (false): ?>

        <form method="post" class="panel" id="asset-request" onsubmit="return confirm('<?= $editAsset ? 'Warning: this will immediately update the selected asset record. Continue?' : 'Save this new asset record now?' ?>');">
          <input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>">
          <input type="hidden" name="action" value="submit_school_asset_request">
          <input type="hidden" name="asset_request_mode" value="<?= $editAsset ? 'update' : 'add' ?>">
          <input type="hidden" name="target_asset_id" value="<?= $editAsset ? (int)$editAsset['id'] : 0 ?>">
          <h2><?= $editAsset ? 'Edit asset' : 'Add asset under a package' ?></h2>
          <p class="subtitle"><?= $editAsset ? 'Warning: saving will immediately update this asset record.' : 'Use this to add serialized items under one package record.' ?></p>
          <?php if ($editAsset): ?>
            <div class="flash">You are editing asset #<?= (int)$editAsset['id'] ?>. Review carefully before saving. <a href="school-portal.php#asset-request">Cancel edit</a></div>
          <?php endif; ?>
          <div class="form-grid" style="margin-top:14px">
            <div class="wide"><label>Package record</label><select required name="receipt_id" <?= !$receipts ? 'disabled' : '' ?>>
              <option value="">Choose package</option>
              <?php foreach ($receipts as $receipt): ?>
                <option value="<?= (int)$receipt['id'] ?>" <?= (int)($editAsset['receipt_id'] ?? 0) === (int)$receipt['id'] ? 'selected' : '' ?>><?= e($receipt['package_type']) ?> - <?= e((string)$receipt['program_year']) ?></option>
              <?php endforeach; ?>
            </select></div>
            <div><label>Item type *</label><input required name="item_type" value="<?= e($assetValue('item_type')) ?>" placeholder="Laptop, Printer, Smart TV"></div>
            <div><label>Property no.</label><input name="property_no" value="<?= e($assetValue('property_no')) ?>" placeholder="<?= $editAsset ? '' : 'Auto-generated if blank' ?>"></div>
            <div><label>Serial no. / Barcode</label><input name="serial_no" value="<?= e($assetValue('serial_no')) ?>" placeholder="Scan or type serial number"></div>
            <div><label>Brand</label><input name="brand" value="<?= e($assetValue('brand')) ?>"></div>
            <div><label>Model</label><input name="model" value="<?= e($assetValue('model')) ?>"></div>
            <div><label>Acquisition cost</label><input name="acquisition_cost" value="<?= e($assetValue('acquisition_cost')) ?>" inputmode="decimal"></div>
            <div><label>Received date</label><input name="received_date" type="date" value="<?= e($assetValue('received_date')) ?>"></div>
            <div><label>Warranty end</label><input name="warranty_end" type="date" value="<?= e($assetValue('warranty_end')) ?>"></div>
            <div><label>Current location</label><input name="current_location" value="<?= e($assetValue('current_location')) ?>"></div>
            <div><label>Accountable person / officer</label><input name="accountable_officer" value="<?= e($assetValue('accountable_officer')) ?>"></div>
            <div><label>End user</label><input name="end_user" value="<?= e($assetValue('end_user')) ?>"></div>
            <div><label>Supplier</label><input name="supplier" value="<?= e($assetValue('supplier')) ?>"></div>
            <div><label>Condition</label><select name="condition_status"><?php foreach (['Not Yet Inspected','Functional','Serviceable','For Repair','Partially Functional','Unserviceable','For Replacement'] as $condition): ?><option <?= $assetValue('condition_status', 'Not Yet Inspected') === $condition ? 'selected' : '' ?>><?= e($condition) ?></option><?php endforeach; ?></select></div>
            <div><label>Disposition</label><input name="disposition_status" value="<?= e($assetValue('disposition_status')) ?>" placeholder="Normal, damaged, transferred, etc."></div>
            <div class="wide"><label>Specifications</label><textarea name="specifications" rows="3"><?= e($assetValue('specifications')) ?></textarea></div>
            <div class="wide"><label>Remarks</label><textarea name="asset_remarks" rows="3"><?= e($assetValue('remarks')) ?></textarea></div>
            <div class="wide"><label>School note</label><textarea name="school_note" rows="3" placeholder="Optional explanation for this asset update"></textarea></div>
          </div>
          <div class="actions" style="margin-top:16px"><button class="btn" type="submit" <?= !$receipts ? 'disabled' : '' ?>><?= $editAsset ? 'Save Asset Edit Now' : 'Save New Asset Now' ?></button></div>
        </form>
      </div>

      <div class="panel" style="margin-top:20px">
        <div class="panel-head">
          <div><h2>Serialized assets</h2><p class="subtitle">Click Edit to correct an asset. Edits save immediately after warning confirmation.</p></div>
          <span class="summary-chip"><strong><?= number_format(count($assets)) ?></strong> shown</span>
        </div>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Asset / Package</th><th>Property / Serial</th><th>Brand / Model</th><th>Location</th><th>Accountable Person</th><th>End User</th><th>Condition</th><th>Action</th></tr></thead>
            <tbody>
            <?php foreach ($assets as $asset): ?>
              <tr>
                <td><strong><?= e($asset['item_type']) ?></strong><div class="muted"><?= e($asset['package_type']) ?> - <?= e((string)$asset['program_year']) ?></div></td>
                <td><?= e($asset['property_no'] ?: 'No property no.') ?><div class="muted"><?= e($asset['serial_no'] ?: 'No serial no.') ?></div></td>
                <td><?= e($asset['brand'] ?: '-') ?><div class="muted"><?= e($asset['model'] ?: '-') ?></div></td>
                <td><?= e($asset['current_location'] ?: 'Not recorded') ?></td>
                <td><strong><?= e($asset['accountable_officer'] ?: 'Not recorded') ?></strong></td>
                <td><?= e($asset['end_user'] ?: 'Not recorded') ?></td>
                <td><span class="badge"><?= e($asset['condition_status']) ?></span><div class="muted"><?= e($asset['disposition_status'] ?: '') ?></div></td>
                <td><a class="btn secondary small" href="school-portal.php?edit_asset=<?= (int)$asset['id'] ?>#asset-request">Edit</a></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$assets): ?><tr><td colspan="8" class="empty">No serialized assets are currently recorded for this school.</td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>

      <div class="panel" style="margin-top:20px">
        <div class="panel-head"><div><h2>Recent direct updates</h2><p class="subtitle">Latest package and asset updates saved through this school portal.</p></div></div>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Reference</th><th>Type</th><th>Status</th><th>Saved</th><th>Note</th></tr></thead>
            <tbody>
            <?php foreach ($dataRequests as $requestRow): ?>
              <tr>
                <td>#<?= (int)$requestRow['id'] ?></td>
                <td><?= e($requestTypeLabel((string)$requestRow['request_type'])) ?></td>
                <td><span class="badge <?= (string)$requestRow['status'] === 'Pending Review' ? 'pending' : '' ?>"><?= e($requestRow['status']) ?></span></td>
                <td><?= e(date('M j, Y g:i A', strtotime($requestRow['created_at']))) ?></td>
                <td><?= e($requestRow['admin_note'] ?: '-') ?></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$dataRequests): ?><tr><td colspan="5" class="empty">No package or asset activity logged yet.</td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($schoolPortalView === 'assets'): ?>
    <nav class="tabs portal-section-tabs" aria-label="Asset sections">
      <a class="<?= $schoolPortalSection === 'inventory' ? 'active' : '' ?>" href="school-portal.php?view=assets&amp;section=inventory">Asset Inventory</a>
      <a class="<?= $schoolPortalSection === 'manage' ? 'active' : '' ?>" href="school-portal.php?view=assets&amp;section=manage"><?= $editAsset ? 'Edit Asset' : 'Add Asset' ?></a>
    </nav>
    <?php if ($schoolPortalSection === 'manage'): ?>
    <section class="panel" id="asset-request">
      <div class="panel-head">
        <div>
          <h2>Assets and serialized equipment</h2>
          <p class="subtitle">Add new devices or edit existing assets. Changes save immediately after the warning confirmation.</p>
        </div>
        <span class="badge">Direct save</span>
      </div>
      <form method="post" id="school-asset-form" data-crud-modal-form data-crud-title="<?= $editAsset?'Edit Asset':'Add Assets' ?>" data-crud-auto-open="1" class="panel" onsubmit="return confirm('<?= $editAsset ? 'Warning: this will immediately update the selected asset record. Continue?' : 'Save the asset record or records now?' ?>');">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>">
        <input type="hidden" name="action" value="submit_school_asset_request">
        <input type="hidden" name="asset_request_mode" value="<?= $editAsset ? 'update' : 'add' ?>">
        <input type="hidden" name="asset_entry_mode" value="single" data-asset-entry-mode-value>
        <input type="hidden" name="target_asset_id" value="<?= $editAsset ? (int)$editAsset['id'] : 0 ?>">
        <h2><?= $editAsset ? 'Edit asset' : 'Add asset under a package' ?></h2>
        <p class="subtitle"><?= $editAsset ? 'Warning: saving will immediately update this asset record.' : 'Choose one item or bulk serial entry. Shared package, model, and equipment details only need to be entered once.' ?></p>
        <?php if ($editAsset): ?>
          <div class="flash">You are editing asset #<?= (int)$editAsset['id'] ?>. Review carefully before saving. <a href="school-portal.php?view=assets&amp;section=inventory">Cancel edit</a></div>
        <?php else: ?>
          <div class="asset-mode-switch" data-school-asset-modes style="margin-top:16px">
            <button class="asset-mode active" type="button" data-entry-mode="single"><strong>Individual Item</strong><span>Enter one property and serial number</span></button>
            <button class="asset-mode" type="button" data-entry-mode="bulk"><strong>Bulk Serial Entry</strong><span>Same package and model, multiple serials</span></button>
          </div>
        <?php endif; ?>
        <div class="form-grid" style="margin-top:14px">
          <div class="wide"><label>Package record</label><select required name="receipt_id" <?= !$receipts ? 'disabled' : '' ?>>
            <option value="">Choose package</option>
            <?php foreach ($receipts as $receipt): ?>
              <option value="<?= (int)$receipt['id'] ?>" <?= (int)($editAsset['receipt_id'] ?? 0) === (int)$receipt['id'] ? 'selected' : '' ?>><?= e($receipt['package_type']) ?> - <?= e((string)$receipt['program_year']) ?></option>
            <?php endforeach; ?>
          </select></div>
          <div><label>Item type *</label><input required name="item_type" value="<?= e($assetValue('item_type')) ?>" placeholder="Laptop, Printer, Smart TV"></div>
          <div data-single-asset-field><label>Property no.</label><input name="property_no" value="<?= e($assetValue('property_no')) ?>" placeholder="<?= $editAsset ? '' : 'Auto-generated if blank' ?>"></div>
          <div data-single-asset-field><label>Serial no. / Barcode</label><input name="serial_no" value="<?= e($assetValue('serial_no')) ?>" placeholder="Scan or type serial number"></div>
          <div><label>Brand</label><input name="brand" value="<?= e($assetValue('brand')) ?>"></div>
          <div><label>Model <span data-bulk-required-mark hidden>*</span></label><input name="model" value="<?= e($assetValue('model')) ?>" placeholder="Required for bulk entry"></div>
          <div><label>Acquisition cost</label><input name="acquisition_cost" value="<?= e($assetValue('acquisition_cost')) ?>" inputmode="decimal"></div>
          <div><label>Received date</label><input name="received_date" type="date" value="<?= e($assetValue('received_date')) ?>"></div>
          <div><label>Warranty end</label><input name="warranty_end" type="date" value="<?= e($assetValue('warranty_end')) ?>"></div>
          <div><label>Current location</label><input name="current_location" value="<?= e($assetValue('current_location')) ?>"></div>
          <div><label>Accountable person / officer</label><input name="accountable_officer" value="<?= e($assetValue('accountable_officer')) ?>"></div>
          <div><label>End user</label><input name="end_user" value="<?= e($assetValue('end_user')) ?>"></div>
          <div><label>Supplier</label><input name="supplier" value="<?= e($assetValue('supplier')) ?>"></div>
          <div><label>Condition</label><select name="condition_status"><?php foreach (['Not Yet Inspected','Functional','Serviceable','For Repair','Partially Functional','Unserviceable','For Replacement'] as $condition): ?><option <?= $assetValue('condition_status', 'Not Yet Inspected') === $condition ? 'selected' : '' ?>><?= e($condition) ?></option><?php endforeach; ?></select></div>
          <div><label>Disposition</label><input name="disposition_status" value="<?= e($assetValue('disposition_status')) ?>" placeholder="Normal, damaged, transferred, etc."></div>
          <div class="wide"><label>Specifications</label><textarea name="specifications" rows="3"><?= e($assetValue('specifications')) ?></textarea></div>
          <div class="wide"><label>Remarks</label><textarea name="asset_remarks" rows="3"><?= e($assetValue('remarks')) ?></textarea></div>
          <div class="wide"><label>School note</label><textarea name="school_note" rows="3" placeholder="Optional explanation for this asset update"></textarea></div>
        </div>
        <?php if (!$editAsset): ?>
        <div class="scan-workspace" data-bulk-serial-workspace hidden>
          <div class="scan-entry"><label for="school-barcode-scan-input">Scan, paste, or type serial numbers</label><div class="scan-input-row"><textarea id="school-barcode-scan-input" rows="3" autocomplete="off" placeholder="One serial per line, or separate with commas or semicolons"></textarea><button class="btn secondary" type="button" data-add-school-serials>Add serials</button></div><p class="subtitle">Duplicate entries in this list are removed automatically. Property numbers will be generated by the system.</p></div>
          <div class="scan-counter"><strong data-school-serial-count>0</strong><span>unique serial numbers</span></div>
          <div class="scan-list-wrap"><div class="scan-list" data-school-serial-list><div class="empty">No serial numbers added yet.</div></div></div>
          <textarea class="scan-serial-storage" name="serial_numbers" data-school-serial-storage aria-label="Serial numbers to add"></textarea>
        </div>
        <?php endif; ?>
        <div class="actions" style="margin-top:16px"><button class="btn" type="submit" data-school-asset-submit <?= !$receipts ? 'disabled' : '' ?>><?= $editAsset ? 'Save Asset Edit Now' : 'Save New Asset Now' ?></button><?php if (!$editAsset): ?><button class="btn secondary" type="button" data-clear-school-serials hidden>Clear serials</button><?php endif; ?></div>
      </form>
    </section>
    <?php endif; ?>

    <?php if ($schoolPortalSection === 'inventory'): ?>
    <section class="panel">
      <div class="panel-head">
        <div><h2>Serialized assets</h2><p class="subtitle">Click Edit to correct an asset. Edits save immediately after warning confirmation.</p></div>
        <span class="summary-chip"><strong><?= number_format(count($assets)) ?></strong> shown</span>
      </div>
      <form method="post" id="school-asset-bulk-form" class="panel" style="display:none" onsubmit="return confirm('Apply checked fields to the selected assets in your school?');"><input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>"><input type="hidden" name="action" value="bulk_update_school_assets"><div class="panel-head"><div><h3 id="bulk-school-assets">Bulk edit</h3><p class="subtitle"><strong data-bulk-count>0</strong> assets selected</p></div><div class="actions"><button type="button" class="btn secondary small" data-select-all-assets>All</button><button type="button" class="btn secondary small" data-select-same-model>Same model</button><button type="button" class="btn secondary small" data-clear-assets>Clear</button></div></div><div class="form-grid"><?php foreach(['brand'=>'Brand','model'=>'Model','specifications'=>'Specifications','acquisition_cost'=>'Cost','warranty_end'=>'Warranty','current_location'=>'Location','accountable_officer'=>'Accountable person','end_user'=>'End user','supplier'=>'Supplier','condition_status'=>'Condition','disposition_status'=>'Disposition','remarks'=>'Remarks'] as $field=>$label): ?><div><label><input type="checkbox" name="apply_fields[]" value="<?= $field ?>"> <?= $label ?></label><?php if($field==='condition_status'): ?><select name="condition_status"><?php foreach(['Not Yet Inspected','Functional','Serviceable','For Repair','Partially Functional','Unserviceable','For Replacement'] as $condition): ?><option><?= e($condition) ?></option><?php endforeach; ?></select><?php else: ?><input name="<?= $field ?>" <?= $field==='warranty_end'?'type="date"':'' ?>><?php endif; ?></div><?php endforeach; ?></div><div class="actions" style="margin-top:12px"><button class="btn">Update selected</button></div></form>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Select</th><th>Asset / Package</th><th>Property / Serial</th><th>Brand / Model</th><th>Location</th><th>Accountable Person</th><th>End User</th><th>Condition</th><th>Action</th></tr></thead>
          <tbody>
          <?php foreach ($assets as $asset): ?>
            <tr>
              <td><strong><?= e($asset['item_type']) ?></strong><div class="muted"><?= e($asset['package_type']) ?> - <?= e((string)$asset['program_year']) ?></div></td>
              <td><?= e($asset['property_no'] ?: 'No property no.') ?><div class="muted"><?= e($asset['serial_no'] ?: 'No serial no.') ?></div></td>
              <td><?= e($asset['brand'] ?: '-') ?><div class="muted"><?= e($asset['model'] ?: '-') ?></div></td>
              <td><?= e($asset['current_location'] ?: 'Not recorded') ?></td>
              <td><strong><?= e($asset['accountable_officer'] ?: 'Not recorded') ?></strong></td>
              <td><?= e($asset['end_user'] ?: 'Not recorded') ?></td>
              <td><span class="badge"><?= e($asset['condition_status']) ?></span><div class="muted"><?= e($asset['disposition_status'] ?: '') ?></div></td>
              <td><div class="actions"><a class="btn secondary small" href="school-portal.php?view=assets&amp;section=manage&amp;edit_asset=<?= (int)$asset['id'] ?>">Edit</a><form method="post" onsubmit="return confirm('Delete this asset? This cannot be undone.');"><input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>"><input type="hidden" name="action" value="delete_school_asset"><input type="hidden" name="asset_id" value="<?= (int)$asset['id'] ?>"><button class="btn secondary small" type="submit">Delete</button></form></div></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$assets): ?><tr><td colspan="8" class="empty">No serialized assets are currently recorded for this school.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($schoolPortalView === 'internet'): ?>
    <section class="cards module-summary-cards">
      <div class="card"><span>Total ISP Records</span><strong><?= number_format(count($connections)) ?></strong><small>all registered school connections</small></div>
      <div class="card"><span>Active</span><strong><?= number_format(count(array_filter($connections,static fn($row)=>(string)($row['connection_status']??'Active')==='Active'))) ?></strong><small>currently active connections</small></div>
      <div class="card"><span>Fiber</span><strong><?= number_format(count(array_filter($connections,static fn($row)=>strtolower((string)($row['connection_type']??''))==='fiber'))) ?></strong><small>fiber connections</small></div>
      <div class="card"><span>Wireless / Satellite</span><strong><?= number_format(count(array_filter($connections,static fn($row)=>in_array((string)($row['connection_type']??''),['Starlink','LTE/5G','Satellite'],true)))) ?></strong><small>alternative connections</small></div>
    </section>
    <section class="panel">
      <div class="panel-head"><div><h2>Internet service providers</h2><p class="subtitle">Maintain every internet subscription separately. Inactive records remain visible for history.</p></div><div class="actions"><button class="btn" type="button" data-open-crud-modal="school-isp-form"><span class="material-symbols-rounded" aria-hidden="true">add</span> Add ISP</button></div></div>
      <div class="table-wrap"><table><thead><tr><th>Provider</th><th>Type</th><th>Plan / Bandwidth</th><th>Account</th><th>Funding</th><th>Installed</th><th>Status</th><th>Actions</th></tr></thead><tbody>
      <?php foreach($connections as $connection): ?><tr><td><strong><?= e($connection['provider_name']) ?></strong><div class="muted"><?= e($connection['remarks']?:$connection['project_name']) ?></div></td><td><?= e($connection['connection_type']?:'Not specified') ?></td><td><?= e($connection['plan_description']?:'Not specified') ?><div class="muted"><?= ($connection['bandwidth_mbps']??$connection['max_speed_mbps']??'')!==''?number_format((float)($connection['bandwidth_mbps']??$connection['max_speed_mbps']),2).' Mbps':'Bandwidth not recorded' ?></div></td><td><?= e($connection['account_number']?:'—') ?></td><td><?= e($connection['funding_source']?:'Not recorded') ?></td><td><?= e($connection['installed_date']?:'Not recorded') ?></td><td><span class="badge <?= ($connection['connection_status']??'Active')==='Active'?'':(($connection['connection_status']??'')==='Inactive'?'pending':'issue') ?>"><?= e($connection['connection_status']??'Active') ?></span></td><td><div class="actions"><a class="btn secondary small" href="school-portal.php?view=internet&amp;edit_isp=<?= (int)$connection['id'] ?>">Edit</a><?php if(($connection['connection_status']??'Active')==='Active'): ?><form method="post" onsubmit="return confirm('Deactivate this ISP connection? The record will remain in history.');"><input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>"><input type="hidden" name="action" value="deactivate_school_isp"><input type="hidden" name="connection_id" value="<?= (int)$connection['id'] ?>"><button class="btn danger small">Deactivate</button></form><?php endif; ?></div></td></tr><?php endforeach; ?>
      <?php if(!$connections): ?><tr><td colspan="8" class="empty">No ISP connections recorded yet. Add the school's first provider.</td></tr><?php endif; ?>
      </tbody></table></div>
    </section>
    <?php $ispTypes=['Fiber','Starlink','DSL','LTE/5G','Satellite','Fixed Wireless','Wireless Broadband','Mobile Data','Cable','Microwave','Leased Line','Other'];$currentIspType=trim((string)($editConnection['connection_type']??''));if($currentIspType!==''&&!in_array($currentIspType,$ispTypes,true)){$ispTypes[]=$currentIspType;}$ispFundingSources=['MOOE','DepEd Central','LGU','Donation','Program Support Funds (PSF)','National Government','Other'];$ispThirdPartySources=['DICT - Free Wi-Fi for All','DICT - PIALEOS (LEO Satellite)','DICT - Other Program'];$currentIspFunding=trim((string)($editConnection['funding_source']??''));if($currentIspFunding!==''&&!in_array($currentIspFunding,$ispFundingSources,true)&&!in_array($currentIspFunding,$ispThirdPartySources,true)){if(stripos($currentIspFunding,'DICT')!==false){$ispThirdPartySources[]=$currentIspFunding;}else{$ispFundingSources[]=$currentIspFunding;}} ?>
    <form method="post" id="school-isp-form" data-crud-modal-form data-crud-title="<?= $editConnection?'Edit ISP Connection':'Add ISP Connection' ?>" data-crud-auto-open="<?= $editConnection?'1':'0' ?>" class="panel" onsubmit="return confirm('Save this ISP connection?');">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>"><input type="hidden" name="action" value="save_school_isp"><input type="hidden" name="connection_id" value="<?= (int)($editConnection['id']??0) ?>">
      <div class="form-grid">
        <div><label>Connection type *</label><select required name="connection_type"><option value="">Select type</option><?php foreach($ispTypes as $option): ?><option <?= strcasecmp($currentIspType,$option)===0?'selected':'' ?>><?= e($option) ?></option><?php endforeach; ?></select></div>
        <div><label>Provider name *</label><input required name="provider_name" value="<?= e($editConnection['provider_name']??'') ?>" placeholder="PLDT, Globe, Converge, Starlink, DITO"></div>
        <div><label>Plan</label><input name="plan_description" value="<?= e($editConnection['plan_description']??'') ?>" placeholder="Business Fiber 200 Mbps"></div>
        <div><label>Bandwidth (Mbps)</label><input type="number" min="0" step="0.01" name="bandwidth_mbps" value="<?= e((string)($editConnection['bandwidth_mbps']??$editConnection['max_speed_mbps']??'')) ?>"></div>
        <div><label>Account / subscription number</label><input name="account_number" value="<?= e($editConnection['account_number']??'') ?>"></div>
        <div><label>Funding source</label><select name="funding_source"><option value="">Select source</option><?php foreach($ispFundingSources as $option): ?><option <?= strcasecmp($currentIspFunding,$option)===0?'selected':'' ?>><?= e($option) ?></option><?php endforeach; ?><optgroup label="3rd Party"><?php foreach($ispThirdPartySources as $option): ?><option <?= strcasecmp($currentIspFunding,$option)===0?'selected':'' ?>><?= e($option) ?></option><?php endforeach; ?></optgroup></select></div>
        <div><label>Date installed</label><input type="date" name="installed_date" value="<?= e($editConnection['installed_date']??'') ?>"></div>
        <div><label>Status *</label><select required name="connection_status"><?php foreach(['Active','Inactive','Disconnected'] as $option): ?><option <?= (string)($editConnection['connection_status']??'Active')===$option?'selected':'' ?>><?= e($option) ?></option><?php endforeach; ?></select></div>
        <div class="wide"><label>Remarks</label><textarea name="remarks" rows="3"><?= e($editConnection['remarks']??'') ?></textarea></div>
      </div><div class="actions"><button class="btn" type="submit">Save ISP Connection</button></div>
    </form>
    <?php if($editConnection): ?><script>document.addEventListener('DOMContentLoaded',()=>setTimeout(()=>{const form=document.getElementById('school-isp-form');if(form&&!form.closest('dialog[open]'))document.querySelector('[data-open-crud-modal="school-isp-form"]')?.click()},0));</script><?php endif; ?>
    <?php endif; ?>

    <?php if ($schoolPortalView === 'teacher-laptops'): ?>
    <section class="cards module-summary-cards">
      <div class="card"><span>Total Teachers</span><strong><?= number_format((int)$teacherLaptopSummary['total_teachers']) ?></strong><small>active teaching personnel</small></div>
      <div class="card"><span>With Laptops</span><strong><?= number_format((int)$teacherLaptopSummary['teachers_with_laptops']) ?></strong><small>teachers currently issued a laptop</small></div>
      <div class="card"><span>Without Laptops</span><strong><?= number_format((int)$teacherLaptopSummary['teachers_without_laptops']) ?></strong><small>remaining coverage gap</small></div>
      <div class="card"><span>Working</span><strong><?= number_format((int)$teacherLaptopSummary['working_laptops']) ?></strong><small>working laptops</small></div>
      <div class="card"><span>Needs Attention</span><strong><?= number_format((int)$teacherLaptopSummary['repair_laptops']+(int)$teacherLaptopSummary['unserviceable_laptops']) ?></strong><small>repair or unserviceable</small></div>
    </section>
    <section class="panel">
      <div class="panel-head"><div><h2>Consolidated teacher laptop inventory</h2><p class="subtitle">Laptop assets and their recorded end users appear here automatically. Edit or reassign a record to maintain its complete accountability history.</p></div><div class="actions"><a class="btn secondary" href="school-portal.php?action=export_school_teacher_laptops&amp;format=xlsx"><span class="material-symbols-rounded" aria-hidden="true">table_view</span> Excel</a><a class="btn secondary" href="school-portal.php?action=export_school_teacher_laptops&amp;format=pdf"><span class="material-symbols-rounded" aria-hidden="true">picture_as_pdf</span> PDF</a><button class="btn" type="button" data-open-crud-modal="teacher-laptop-form"><span class="material-symbols-rounded" aria-hidden="true">add</span> Add Laptop</button></div></div>
      <div class="table-wrap"><table><thead><tr><th>Teacher</th><th>Laptop</th><th>Identifiers</th><th>Source / Date</th><th>Condition</th><th>Status</th><th>Action</th></tr></thead><tbody>
      <?php $highlightLaptopIds=dcpHighlightIds((string)($_GET['highlight_laptop']??'')); foreach($teacherLaptopRows as $laptop): ?><tr id="laptop-row-<?= (int)$laptop['id'] ?>"<?= isset($highlightLaptopIds[(int)$laptop['id']])?' class="row-highlight"':'' ?>><td><strong><?= e($laptop['teacher_name']?:'Unassigned') ?></strong><div class="muted"><?= e($laptop['employee_id']?:'No employee ID') ?> · <?= e($laptop['position']?:'Position not recorded') ?></div></td><td><?= e($laptop['brand'].' '.$laptop['model']) ?></td><td>SN: <?= e($laptop['serial_number']) ?><div class="muted">Property: <?= e($laptop['property_number']?:'—') ?></div></td><td><?= e($laptop['source_batch']?:'Not recorded') ?><div class="muted"><?= e($laptop['date_issued']?:'No issue date') ?></div></td><td><span class="badge <?= $laptop['condition_status']==='Working'?'':($laptop['condition_status']==='Needs Repair'?'pending':'issue') ?>"><?= e($laptop['condition_status']) ?></span></td><td><span class="badge <?= $laptop['assignment_status']==='Issued'?'':'pending' ?>"><?= e($laptop['assignment_status']) ?></span></td><td><a class="btn secondary small" href="school-portal.php?view=teacher-laptops&amp;edit_laptop=<?= (int)$laptop['id'] ?>">Edit / Reassign</a></td></tr><?php endforeach; ?>
      <?php if(!$teacherLaptopRows): ?><tr><td colspan="7" class="empty">No teacher laptops recorded yet.</td></tr><?php endif; ?>
      </tbody></table></div>
    </section>
    <form method="post" id="teacher-laptop-form" data-crud-modal-form data-crud-title="<?= $editTeacherLaptop?'Edit or Reassign Laptop':'Add Teacher Laptop' ?>" data-crud-auto-open="<?= $editTeacherLaptop?'1':'0' ?>" class="panel" onsubmit="return confirm('Save this laptop and update assignment history?');">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>"><input type="hidden" name="action" value="save_teacher_laptop"><input type="hidden" name="laptop_id" value="<?= (int)($editTeacherLaptop['id']??0) ?>">
      <div class="form-grid">
        <div class="wide"><label>Assigned teacher / personnel</label><select name="personnel_id"><option value="">Unassigned</option><?php foreach($personnelRecords as $person): if(!empty($person['inactive']))continue; ?><option value="<?= (int)$person['id'] ?>" <?= (int)($editTeacherLaptop['assigned_personnel_id']??0)===(int)$person['id']?'selected':'' ?>><?= e($person['full_name']) ?> · <?= e($person['employee_id']?:'No employee ID') ?> · <?= e($person['position']?:'No position') ?></option><?php endforeach; ?></select></div>
        <div><label>Brand *</label><input required name="brand" value="<?= e($editTeacherLaptop['brand']??'') ?>"></div><div><label>Model *</label><input required name="model" value="<?= e($editTeacherLaptop['model']??'') ?>"></div>
        <div class="wide serial-lookup" data-serial-lookup data-lookup-url="school-portal.php?action=lookup_serial" data-lookup-mode="laptop" data-edit-url="school-portal.php?view=teacher-laptops&amp;edit_laptop="><label for="teacher-laptop-serial">Serial number * <span class="muted">(scan or type, then Enter / Look up)</span></label><div class="serial-lookup-row"><input required id="teacher-laptop-serial" name="serial_number" value="<?= e($editTeacherLaptop['serial_number']??'') ?>" autocomplete="off" placeholder="Scan barcode or type serial number" data-serial-input<?= $editTeacherLaptop?' data-lookup-disabled="1"':'' ?>><button class="btn secondary small" type="button" data-serial-lookup-button<?= $editTeacherLaptop?' hidden':'' ?>>Look up</button></div><div class="serial-lookup-status" data-serial-lookup-status role="status" aria-live="polite"></div></div><div><label>Property number</label><input name="property_number" value="<?= e($editTeacherLaptop['property_number']??'') ?>"></div>
        <div><label>Source / batch</label><input name="source_batch" value="<?= e($editTeacherLaptop['source_batch']??'') ?>" placeholder="DCP Batch, MOOE, Donation"></div><div><label>Date issued</label><input type="date" name="date_issued" value="<?= e($editTeacherLaptop['date_issued']??'') ?>"></div>
        <div><label>Condition</label><select name="condition_status"><?php foreach(['Working','Needs Repair','Unserviceable'] as $option): ?><option <?= (string)($editTeacherLaptop['condition_status']??'Working')===$option?'selected':'' ?>><?= e($option) ?></option><?php endforeach; ?></select></div><div><label>Status</label><select name="assignment_status"><?php foreach(['Issued','Returned','Transferred','Lost'] as $option): ?><option <?= (string)($editTeacherLaptop['assignment_status']??'Issued')===$option?'selected':'' ?>><?= e($option) ?></option><?php endforeach; ?></select></div>
        <div class="wide"><label>Remarks</label><textarea name="remarks" rows="3"><?= e($editTeacherLaptop['remarks']??'') ?></textarea></div>
      </div><div class="actions"><button class="btn" type="submit">Save Laptop &amp; Assignment</button></div>
      <?php if($teacherLaptopHistory): ?><div class="assignment-history"><h3>Assignment history</h3><?php foreach($teacherLaptopHistory as $history): ?><div class="history-item"><strong><?= e(teacherLaptopCleanName((string)$history['teacher_name'])) ?></strong><span><?= e($history['employee_id']?:'No employee ID') ?> · <?= e($history['position']?:'No position') ?></span><small><?= e($history['assigned_at']) ?><?= $history['ended_at']?' to '.e($history['ended_at']):' to present' ?> · <?= e($history['assignment_status']) ?></small></div><?php endforeach; ?></div><?php endif; ?>
    </form>
    <?php endif; ?>

    <?php if ($schoolPortalView === 'activity'): ?>
    <section class="panel">
      <div class="panel-head"><div><h2>School portal activity</h2><p class="subtitle">Package and asset updates saved through this school account.</p></div><span class="summary-chip"><strong><?= number_format(count($dataRequests)) ?></strong> recent records</span></div>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Reference</th><th>Type</th><th>Status</th><th>Saved</th><th>Note</th></tr></thead>
          <tbody>
          <?php foreach ($dataRequests as $requestRow): ?>
            <tr>
              <td>#<?= (int)$requestRow['id'] ?></td>
              <td><?= e($requestTypeLabel((string)$requestRow['request_type'])) ?></td>
              <td><span class="badge <?= (string)$requestRow['status'] === 'Pending Review' ? 'pending' : '' ?>"><?= e($requestRow['status']) ?></span></td>
              <td><?= e(date('M j, Y g:i A', strtotime($requestRow['created_at']))) ?></td>
              <td><?= e($requestRow['admin_note'] ?: '-') ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$dataRequests): ?><tr><td colspan="5" class="empty">No package or asset activity logged yet.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>
    <?php endif; ?>

    <?php if ($schoolPortalView === 'profile'): ?>
    <section class="panel" id="profile-connectivity">
      <div class="panel-head">
        <div><h2>School profile</h2><p class="subtitle">Save corrections to the school's official profile details.</p></div>
        <span class="badge">Direct save</span>
      </div>
      <form method="post" onsubmit="return confirm('Save school profile and internet access details now?');">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['school_csrf']) ?>">
        <input type="hidden" name="action" value="save_school_submission">
        <div class="form-grid">
          <div><label>Province</label><input name="province" value="<?= e($profileValue('province', 'Leyte')) ?>"></div>
          <div><label>Municipality / City</label><input name="municipality" value="<?= e($profileValue('municipality')) ?>"></div>
          <div><label>Barangay</label><input name="barangay" value="<?= e($profileValue('barangay')) ?>"></div>
          <div><label>Street / Sitio</label><input name="street" value="<?= e($profileValue('street')) ?>"></div>
          <div><label>Legislative District</label><input name="legislative_district" value="<?= e($profileValue('legislative_district')) ?>"></div>
          <div><label>PSGC</label><input name="psgc" value="<?= e($profileValue('psgc')) ?>"></div>
          <div class="wide school-coordinate-editor"><div class="coordinate-heading"><div><label>School location</label><small class="field-hint">Open the map and click the exact spot of the school. You can still type the coordinates if needed.</small></div><button class="btn" type="button" id="open-school-map"><span class="material-symbols-rounded" aria-hidden="true">location_on</span> Pin on Map</button></div><div class="coordinate-inputs"><div><label for="school-latitude">Latitude</label><input id="school-latitude" name="latitude" type="number" min="-90" max="90" step="any" value="<?= e($profileValue('latitude')) ?>" placeholder="e.g. 11.118477"></div><div><label for="school-longitude">Longitude</label><input id="school-longitude" name="longitude" type="number" min="-180" max="180" step="any" value="<?= e($profileValue('longitude')) ?>" placeholder="e.g. 124.908103"></div></div><small class="field-hint" id="coordinate-swap-hint" hidden>These look swapped — in Leyte, latitude is about 10–12 and longitude about 124–126. <button type="button" class="btn secondary small" id="swap-coordinates">Swap them</button></small></div>
          <div><label>School Head</label><input name="school_head" value="<?= e($profileValue('school_head')) ?>"></div>
          <div><label>Inventory Clerk</label><input name="inventory_clerk" value="<?= e($profileValue('inventory_clerk')) ?>"></div>
          <div class="wide"><label>Network Administrator</label><input name="network_administrator" value="<?= e($profileValue('network_administrator')) ?>"></div>
        </div>
        <div class="actions" style="margin-top:18px"><button class="btn" type="submit">Save School Profile</button></div>
      </form>
      <dialog class="school-map-dialog" id="school-map-dialog">
        <div class="school-map-dialog-head"><div><h2>Pin school location</h2><p class="subtitle">Search for a place, then click the map or drag the marker to the exact school location.</p></div><button class="map-dialog-close" type="button" id="close-school-map" aria-label="Close map">×</button></div>
        <div class="school-map-toolbar"><form id="map-search-form" class="map-search" role="search"><input id="map-search-input" type="search" placeholder="Search barangay, town, or landmark (e.g. Manaybanay, Pastrana)" autocomplete="off"><button class="btn secondary small" type="submit">Search</button></form><button class="btn secondary small" type="button" id="use-current-location"><span class="material-symbols-rounded" aria-hidden="true">my_location</span> My Location</button><button class="btn secondary small" type="button" id="clear-school-location">Clear Pin</button><span class="map-coordinate-readout" id="map-coordinate-readout">No location pinned</span></div>
        <div id="school-location-map" aria-label="Interactive map for pinning the school location"></div>
        <div class="map-dialog-foot"><p class="subtitle" id="map-help-text">Map data © OpenStreetMap contributors.</p><button class="btn" type="button" id="use-pinned-location">Use This Location</button></div>
      </dialog>
      <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
      <script>
      (()=>{
        const dialog=document.getElementById('school-map-dialog'),openButton=document.getElementById('open-school-map');
        const latitudeInput=document.getElementById('school-latitude'),longitudeInput=document.getElementById('school-longitude');
        const readout=document.getElementById('map-coordinate-readout'),help=document.getElementById('map-help-text');
        const swapHint=document.getElementById('coordinate-swap-hint');
        if(!dialog||!openButton||!latitudeInput||!longitudeInput)return;
        let map=null,marker=null;
        const leyteCenter=[11.0,124.85];
        const coordinates=()=>{const la=Number.parseFloat(latitudeInput.value),lo=Number.parseFloat(longitudeInput.value);return Number.isFinite(la)&&Number.isFinite(lo)&&Math.abs(la)<=90&&Math.abs(lo)<=180?[la,lo]:null;};
        const checkSwap=()=>{const la=Number.parseFloat(latitudeInput.value),lo=Number.parseFloat(longitudeInput.value);swapHint.hidden=!(Number.isFinite(la)&&Number.isFinite(lo)&&Math.abs(la)>90&&Math.abs(lo)<=90);};
        const updateReadout=()=>{const point=coordinates();readout.textContent=point?`Lat ${point[0].toFixed(6)} · Long ${point[1].toFixed(6)}`:'No location pinned';checkSwap();};
        const setLocation=(la,lo,pan=true)=>{
          latitudeInput.value=Number(la).toFixed(6);longitudeInput.value=Number(lo).toFixed(6);updateReadout();
          if(!map)return;
          if(!marker){marker=L.marker([la,lo],{draggable:true}).addTo(map);marker.on('dragend',event=>{const p=event.target.getLatLng();setLocation(p.lat,p.lng,false);});}
          else marker.setLatLng([la,lo]);
          if(pan)map.setView([la,lo],Math.max(map.getZoom(),17));
        };
        const initializeMap=()=>{
          if(map||!window.L)return;
          const point=coordinates();
          map=L.map('school-location-map',{zoomControl:true}).setView(point||leyteCenter,point?17:9);
          L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors'}).addTo(map);
          map.on('click',event=>{setLocation(event.latlng.lat,event.latlng.lng,false);help.textContent='Pinned. Drag the marker to fine-tune, then click "Use This Location".';});
          if(point)setLocation(point[0],point[1],false);
        };
        openButton.addEventListener('click',()=>{
          dialog.showModal();
          if(!window.L){help.textContent='The map could not load (no internet?). You can still type the latitude and longitude.';return;}
          initializeMap();setTimeout(()=>{map.invalidateSize();const p=coordinates();if(p)map.setView(p,17);},80);
        });
        document.getElementById('close-school-map').addEventListener('click',()=>dialog.close());
        document.getElementById('use-pinned-location').addEventListener('click',()=>dialog.close());
        document.getElementById('clear-school-location').addEventListener('click',()=>{latitudeInput.value='';longitudeInput.value='';if(map&&marker){map.removeLayer(marker);marker=null;}updateReadout();});
        document.getElementById('use-current-location').addEventListener('click',()=>{
          if(!navigator.geolocation){help.textContent='This browser cannot detect the current location.';return;}
          help.textContent='Getting your current location…';
          navigator.geolocation.getCurrentPosition(pos=>{setLocation(pos.coords.latitude,pos.coords.longitude);help.textContent='Current location pinned. Drag the marker if it is not exactly on the school.';},()=>{help.textContent='Current location unavailable. Search or click the map instead.';},{enableHighAccuracy:true,timeout:12000});
        });
        document.getElementById('map-search-form').addEventListener('submit',async event=>{
          event.preventDefault();
          const q=document.getElementById('map-search-input').value.trim();if(!q||!map)return;
          help.textContent='Searching…';
          try{
            const url='https://nominatim.openstreetmap.org/search?format=json&limit=1&countrycodes=ph&q='+encodeURIComponent(q.toLowerCase().includes('leyte')?q:q+', Leyte');
            const results=await (await fetch(url,{headers:{'Accept':'application/json'}})).json();
            if(!results.length){help.textContent='No match found. Try the barangay or town name, or zoom in and click the map.';return;}
            map.setView([Number(results[0].lat),Number(results[0].lon)],16);
            help.textContent='Found: '+results[0].display_name+'. Now click the exact school spot.';
          }catch(error){help.textContent='Search is unavailable right now. Zoom and click the map instead.';}
        });
        document.getElementById('swap-coordinates')?.addEventListener('click',()=>{const la=latitudeInput.value;latitudeInput.value=longitudeInput.value;longitudeInput.value=la;updateReadout();});
        latitudeInput.addEventListener('input',updateReadout);longitudeInput.addEventListener('input',updateReadout);updateReadout();
      })();
      </script>
      <div class="panel" style="margin-top:20px"><div class="panel-head"><div><h2>Registered internet providers</h2><p class="subtitle">All ISP subscriptions are maintained as separate records.</p></div><a class="btn" href="school-portal.php?view=internet">Manage ISPs</a></div><div class="summary-strip"><?php foreach($connections as $connection): ?><span class="summary-chip"><strong><?= e($connection['provider_name']) ?></strong><?= e($connection['connection_type']?:'Type not recorded') ?> · <?= e($connection['connection_status']??'Active') ?></span><?php endforeach; ?><?php if(!$connections): ?><span class="muted">No ISP records yet.</span><?php endif; ?></div></div>
    </section>
    <?php endif; ?>

    <?php if ($schoolPortalView === 'account'): ?>
    <section class="panel">
      <div class="panel-head">
        <div><h2>Google account access</h2><p class="subtitle">Your school signs in securely through its assigned DepEd Google account.</p></div>
        <span class="badge">Google managed</span>
      </div>
      <div class="detail-grid">
        <div><span>Authorized Google account</span><strong><?= e((string)$_SESSION['school_email']) ?></strong></div>
        <div><span>Authentication</span><strong>Google OAuth</strong></div>
        <div><span>School portal password</span><strong>Not required</strong></div>
        <div><span>Portal access</span><strong>Active</strong></div>
      </div>
      <div class="panel" style="margin-top:18px">
        <h3>Password and account recovery</h3>
        <p class="subtitle">The DCP School Portal does not create, store, reset, or change your Google password. Use your DepEd Google account recovery process or contact the DepEd account administrator for assistance.</p>
        <div class="actions" style="margin-top:14px"><a class="btn secondary" href="https://myaccount.google.com/security" target="_blank" rel="noopener">Open Google Account Security</a></div>
      </div>
    </section>
    <?php endif; ?>
  </main>
</div>
<script>
(()=>{const form=document.getElementById('school-asset-bulk-form');if(!form)return;const options=<?= json_encode(array_map(static fn(array $r):array=>['id'=>(int)$r['id'],'label'=>$r['package_type'].' - '.$r['program_year']],$receipts),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;const grid=form.querySelector('.form-grid');if(!grid)return;const type=document.createElement('div');type.innerHTML='<label><input type="checkbox" name="apply_fields[]" value="item_type"> Asset type</label><input name="item_type" placeholder="Laptop, Smart TV, External Hard Drive">';const pkg=document.createElement('div');pkg.innerHTML='<label><input type="checkbox" name="apply_fields[]" value="receipt_id"> Package</label><select name="receipt_id">'+options.map(x=>`<option value="${x.id}">${x.label}</option>`).join('')+'</select>';grid.prepend(pkg);grid.prepend(type)})();
</script>
<script>
(()=>{const form=document.getElementById('school-asset-bulk-form');if(!form)return;const table=form.nextElementSibling?.querySelector('table');if(!table)return;table.querySelectorAll('tbody tr').forEach(row=>{const link=row.querySelector('a[href*="edit_asset="]');if(!link)return;const id=new URL(link.href).searchParams.get('edit_asset');const cells=row.cells;const key=((cells[2]?.innerText||'')+'|'+(cells[0]?.innerText||'')).toLowerCase().trim();const td=document.createElement('td');td.innerHTML=`<input form="school-asset-bulk-form" type="checkbox" name="asset_ids[]" value="${id}" data-asset-select data-model-key="${key.replace(/"/g,'&quot;')}">`;row.prepend(td)});const boxes=()=>[...document.querySelectorAll('[data-asset-select]')];const count=()=>{form.querySelector('[data-bulk-count]').textContent=boxes().filter(x=>x.checked).length};document.addEventListener('change',e=>{if(e.target.matches('[data-asset-select]'))count()});form.querySelector('[data-select-all-assets]').onclick=()=>{boxes().forEach(x=>x.checked=true);count()};form.querySelector('[data-clear-assets]').onclick=()=>{boxes().forEach(x=>x.checked=false);count()};form.querySelector('[data-select-same-model]').onclick=()=>{const seed=boxes().find(x=>x.checked);if(!seed){alert('Select one asset first.');return}boxes().forEach(x=>x.checked=x.dataset.modelKey===seed.dataset.modelKey);count()}})();
</script>
<script>
(()=>{const form=document.getElementById('school-asset-bulk-form');if(!form)return;const types=<?= json_encode(array_values(array_unique(array_filter(array_map(static fn(array $a):string=>trim((string)$a['item_type']),$assets)))),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;const input=form.querySelector('input[name="item_type"]');if(input){const select=document.createElement('select');select.name='item_type';select.innerHTML=types.map(x=>`<option value="${x.replace(/"/g,'&quot;')}">${x}</option>`).join('');input.replaceWith(select)}const refresh=()=>{const total=document.querySelectorAll('[data-asset-select]:checked').length;form.style.display=total>=2?'block':'none'};document.addEventListener('change',e=>{if(e.target.matches('[data-asset-select]'))refresh()});refresh()})();
</script>
<script>
(()=>{const form=document.getElementById('school-asset-bulk-form');if(!form)return;const actions=form.querySelector('.panel-head .actions');if(!actions)return;const close=document.createElement('button');close.type='button';close.className='asset-bulk-modal-close';close.setAttribute('aria-label','Close bulk editor');close.textContent='×';close.onclick=()=>{form.style.display='none'};actions.append(close)})();
</script>
<?php if ($schoolPortalView === 'assets' && $schoolPortalSection === 'manage' && !$editAsset): ?>
<script>
(()=>{
  const form=document.getElementById('school-asset-form');
  if(!form)return;
  const modeValue=form.querySelector('[data-asset-entry-mode-value]');
  const modeButtons=[...form.querySelectorAll('[data-entry-mode]')];
  const singleFields=[...form.querySelectorAll('[data-single-asset-field]')];
  const workspace=form.querySelector('[data-bulk-serial-workspace]');
  const input=form.querySelector('#school-barcode-scan-input');
  const storage=form.querySelector('[data-school-serial-storage]');
  const list=form.querySelector('[data-school-serial-list]');
  const count=form.querySelector('[data-school-serial-count]');
  const addButton=form.querySelector('[data-add-school-serials]');
  const clearButton=form.querySelector('[data-clear-school-serials]');
  const submitButton=form.querySelector('[data-school-asset-submit]');
  const model=form.querySelector('input[name="model"]');
  const requiredMark=form.querySelector('[data-bulk-required-mark]');
  const serials=new Map();
  const escapeHtml=value=>value.replace(/[&<>"']/g,char=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[char]));
  const render=()=>{
    storage.value=[...serials.values()].join('\n');
    count.textContent=serials.size;
    list.innerHTML=serials.size?[...serials.entries()].map(([key,serial])=>`<div class="scan-chip"><span>${escapeHtml(serial)}</span><button type="button" data-remove-school-serial="${escapeHtml(key)}" aria-label="Remove ${escapeHtml(serial)}">&times;</button></div>`).join(''):'<div class="empty">No serial numbers added yet.</div>';
  };
  const addSerials=()=>{
    input.value.split(/[\r\n,;]+/).forEach(value=>{const serial=value.trim().replace(/\s+/g,' '),key=serial.toLocaleLowerCase();if(serial&&!serials.has(key))serials.set(key,serial)});
    input.value='';render();input.focus();
  };
  const setMode=mode=>{
    const bulk=mode==='bulk';
    modeValue.value=bulk?'bulk':'single';
    modeButtons.forEach(button=>button.classList.toggle('active',button.dataset.entryMode===mode));
    singleFields.forEach(field=>{field.hidden=bulk;field.querySelectorAll('input,select,textarea').forEach(control=>control.disabled=bulk)});
    workspace.hidden=!bulk;storage.disabled=!bulk;model.required=bulk;requiredMark.hidden=!bulk;
    clearButton.hidden=!bulk;submitButton.textContent=bulk?'Add All Listed Assets':'Save New Asset Now';
    if(bulk)setTimeout(()=>input.focus(),0);
  };
  modeButtons.forEach(button=>button.addEventListener('click',()=>setMode(button.dataset.entryMode)));
  addButton.addEventListener('click',addSerials);
  input.addEventListener('keydown',event=>{if(event.key==='Enter'&&!event.shiftKey){event.preventDefault();addSerials()}});
  clearButton.addEventListener('click',()=>{serials.clear();render();input.focus()});
  list.addEventListener('click',event=>{const button=event.target.closest('[data-remove-school-serial]');if(button){serials.delete(button.dataset.removeSchoolSerial);render();input.focus()}});
  form.addEventListener('submit',event=>{if(modeValue.value==='bulk'){addSerials();if(!serials.size){event.preventDefault();input.focus();alert('Add at least one serial number before saving.')}}});
  setMode('single');render();
})();
</script>
<?php endif; ?>
<?php dcpScripts(); ?>
</body>
</html>
