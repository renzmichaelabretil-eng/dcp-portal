<?php
declare(strict_types=1);

function normalizeSchoolPortalEmail(string $email): string
{
    return strtolower(trim($email));
}

function schoolCodeFromPortalEmail(string $email): ?string
{
    $email = normalizeSchoolPortalEmail($email);
    if (!preg_match('/^([0-9]+)@deped\.gov\.ph$/i', $email, $match)) {
        return null;
    }
    return $match[1];
}

function ensureSchoolPortalAccount(PDO $pdo, string $email): ?array
{
    $email = normalizeSchoolPortalEmail($email);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }

    $accountSql =
        'SELECT a.*,s.school_id school_code,s.school_name,s.district,s.area,s.school_level,s.curricular_offering
         FROM school_portal_accounts a JOIN schools s ON s.id=a.school_id
         WHERE LOWER(a.email)=LOWER(?) LIMIT 1';
    $accountStmt = $pdo->prepare($accountSql);
    $accountStmt->execute([$email]);
    $existingAccount = $accountStmt->fetch();
    if ($existingAccount) {
        return $existingAccount;
    }

    $schoolCode = schoolCodeFromPortalEmail($email);
    if ($schoolCode === null) {
        return null;
    }

    $schoolStmt = $pdo->prepare('SELECT * FROM schools WHERE school_id=? LIMIT 1');
    $schoolStmt->execute([$schoolCode]);
    $school = $schoolStmt->fetch();
    if (!$school) {
        return null;
    }

    $insert = $pdo->prepare(dbInsertIgnoreSql($pdo, 'school_portal_accounts', ['school_id', 'email', 'password_hash', 'must_change_password', 'is_active']));
    $insert->execute([(int)$school['id'], schoolOfficialEmail($schoolCode), '', 0, 1]);

    // The school may have an administrator-assigned delivery/login email.
    // When the official School ID email was entered, resolve the existing
    // account by school so the setup link is sent to its assigned address.
    $accountStmt = $pdo->prepare(
        'SELECT a.*,s.school_id school_code,s.school_name,s.district,s.area,s.school_level,s.curricular_offering
         FROM school_portal_accounts a JOIN schools s ON s.id=a.school_id
         WHERE a.school_id=? LIMIT 1'
    );
    $accountStmt->execute([(int)$school['id']]);
    return $accountStmt->fetch() ?: null;
}

function schoolPortalTokenHash(string $token): string
{
    return hash('sha256', $token);
}

function createSchoolPortalPasswordToken(PDO $pdo, int $accountId): array
{
    $token = bin2hex(random_bytes(32));
    $expiresAt = date('Y-m-d H:i:s', time() + 24 * 60 * 60);
    $stmt = $pdo->prepare(
        'INSERT INTO school_portal_tokens (account_id,token_hash,purpose,expires_at,request_ip,user_agent)
         VALUES (?,?,?,?,?,?)'
    );
    $stmt->execute([
        $accountId,
        schoolPortalTokenHash($token),
        'password_setup',
        $expiresAt,
        (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1000),
    ]);
    return ['token' => $token, 'expires_at' => $expiresAt];
}

function schoolPortalAccountForSetupToken(PDO $pdo, string $token): ?array
{
    $token = trim($token);
    if ($token === '' || !preg_match('/^[a-f0-9]{64}$/i', $token)) {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT t.id token_id,t.expires_at,a.*,s.school_id school_code,s.school_name,s.district,s.area
         FROM school_portal_tokens t
         JOIN school_portal_accounts a ON a.id=t.account_id
         JOIN schools s ON s.id=a.school_id
         WHERE t.token_hash=? AND t.purpose="password_setup" AND t.used_at IS NULL AND t.expires_at>CURRENT_TIMESTAMP AND a.is_active=1
         LIMIT 1'
    );
    $stmt->execute([schoolPortalTokenHash($token)]);
    return $stmt->fetch() ?: null;
}

function markSchoolPortalTokenUsed(PDO $pdo, int $tokenId): void
{
    $stmt = $pdo->prepare('UPDATE school_portal_tokens SET used_at=CURRENT_TIMESTAMP WHERE id=? AND used_at IS NULL');
    $stmt->execute([$tokenId]);
}

function schoolPortalBaseUrl(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $scheme = $https ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $scriptDir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/school-portal.php')));
    $scriptDir = $scriptDir === '/' ? '' : rtrim($scriptDir, '/');
    return $scheme . '://' . $host . $scriptDir;
}

function schoolPortalPasswordSetupUrl(string $token): string
{
    return schoolPortalBaseUrl() . '/school-portal.php?setup_token=' . rawurlencode($token);
}

function schoolPortalMailConfig(): array
{
    $configFile = __DIR__ . '/../config/mail.php';
    $config = [];
    if (is_file($configFile)) {
        $loaded = require $configFile;
        if (is_array($loaded)) {
            $config = $loaded;
        }
    }
    $host = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
    $isLocal = in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true);
    return [
        'driver' => strtolower(trim((string)($config['driver'] ?? ($isLocal ? 'mail' : 'smtp')))),
        'from_email' => trim((string)($config['from_email'] ?? '')),
        'from_name' => trim((string)($config['from_name'] ?? 'School ICT Monitor')),
        'smtp_host' => trim((string)($config['smtp_host'] ?? '')),
        'smtp_port' => (int)($config['smtp_port'] ?? 465),
        'smtp_encryption' => strtolower(trim((string)($config['smtp_encryption'] ?? 'ssl'))),
        'smtp_username' => trim((string)($config['smtp_username'] ?? '')),
        'smtp_password' => (string)($config['smtp_password'] ?? ''),
    ];
}

function schoolPortalSmtpRead($socket, array $expectedCodes): bool
{
    $response = '';
    while (($line = fgets($socket, 515)) !== false) {
        $response .= $line;
        if (strlen($line) < 4 || $line[3] === ' ') {
            break;
        }
    }
    $code = (int)substr($response, 0, 3);
    if (!in_array($code, $expectedCodes, true)) {
        error_log('School portal SMTP rejected a command with code ' . $code . ': ' . trim($response));
        return false;
    }
    return true;
}

function schoolPortalSmtpCommand($socket, string $command, array $expectedCodes): bool
{
    if (fwrite($socket, $command . "\r\n") === false) {
        error_log('School portal SMTP connection could not write a command.');
        return false;
    }
    return schoolPortalSmtpRead($socket, $expectedCodes);
}

function schoolPortalSendSmtp(array $mail, string $toEmail, string $subject, string $message): bool
{
    if ($mail['smtp_host'] === '' || $mail['smtp_username'] === '' || $mail['smtp_password'] === '' || $mail['from_email'] === '') {
        error_log('School portal SMTP is not configured. Check config/mail.php.');
        return false;
    }

    $encryption = in_array($mail['smtp_encryption'], ['ssl', 'tls', 'none'], true) ? $mail['smtp_encryption'] : 'ssl';
    $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $mail['smtp_host'] . ':' . max(1, (int)$mail['smtp_port']);
    $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]]);
    $errorNumber = 0;
    $errorMessage = '';
    $socket = @stream_socket_client($remote, $errorNumber, $errorMessage, 20, STREAM_CLIENT_CONNECT, $context);
    if (!is_resource($socket)) {
        error_log('School portal SMTP connection failed: ' . $errorNumber . ' ' . $errorMessage);
        return false;
    }
    stream_set_timeout($socket, 20);

    try {
        if (!schoolPortalSmtpRead($socket, [220])) { return false; }
        $helloHost = preg_replace('/[^A-Za-z0-9.-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
        if (!schoolPortalSmtpCommand($socket, 'EHLO ' . $helloHost, [250])) { return false; }
        if ($encryption === 'tls') {
            if (!schoolPortalSmtpCommand($socket, 'STARTTLS', [220])) { return false; }
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                error_log('School portal SMTP TLS negotiation failed.');
                return false;
            }
            if (!schoolPortalSmtpCommand($socket, 'EHLO ' . $helloHost, [250])) { return false; }
        }
        if (!schoolPortalSmtpCommand($socket, 'AUTH LOGIN', [334])) { return false; }
        if (!schoolPortalSmtpCommand($socket, base64_encode($mail['smtp_username']), [334])) { return false; }
        if (!schoolPortalSmtpCommand($socket, base64_encode($mail['smtp_password']), [235])) { return false; }
        if (!schoolPortalSmtpCommand($socket, 'MAIL FROM:<' . $mail['from_email'] . '>', [250])) { return false; }
        if (!schoolPortalSmtpCommand($socket, 'RCPT TO:<' . $toEmail . '>', [250, 251])) { return false; }
        if (!schoolPortalSmtpCommand($socket, 'DATA', [354])) { return false; }

        $fromName = str_replace(["\r", "\n", '"'], '', $mail['from_name']);
        $headers = [
            'Date: ' . date(DATE_RFC2822),
            'From: "' . $fromName . '" <' . $mail['from_email'] . '>',
            'To: <' . $toEmail . '>',
            'Subject: ' . str_replace(["\r", "\n"], '', $subject),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ];
        $payload = implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n.", "\n..", str_replace(["\r\n", "\r"], "\n", $message));
        if (fwrite($socket, str_replace("\n", "\r\n", $payload) . "\r\n.\r\n") === false) { return false; }
        if (!schoolPortalSmtpRead($socket, [250])) { return false; }
        schoolPortalSmtpCommand($socket, 'QUIT', [221]);
        return true;
    } finally {
        fclose($socket);
    }
}

function sendSchoolPortalPasswordSetupEmail(string $toEmail, string $schoolName, string $setupUrl, string $expiresAt): bool
{
    $mail = schoolPortalMailConfig();
    $subject = 'School ICT Monitor password setup link';
    $message = "Hello {$schoolName},\n\n"
        . "Please use this secure link to set up or reset your School ICT Monitor password:\n\n"
        . $setupUrl . "\n\n"
        . "This link expires on " . date('F j, Y g:i A', strtotime($expiresAt)) . ".\n\n"
        . "If you did not request this link, please ignore this email or contact the Division ICT admin.\n\n"
        . "School ICT Monitor";

    if ($mail['driver'] === 'smtp') {
        return schoolPortalSendSmtp($mail, $toEmail, $subject, $message);
    }
    if ($mail['driver'] !== 'mail' || $mail['from_email'] === '') {
        error_log('School portal mail driver or sender is not configured in config/mail.php.');
        return false;
    }
    $fromHeader = sprintf('%s <%s>', str_replace(["\r", "\n"], '', $mail['from_name']), str_replace(["\r", "\n"], '', $mail['from_email']));
    $headers = [
        'From: ' . $fromHeader,
        'Reply-To: ' . $fromHeader,
        'Content-Type: text/plain; charset=UTF-8',
        'X-Mailer: PHP/' . PHP_VERSION,
    ];
    $sent = @mail($toEmail, $subject, $message, implode("\r\n", $headers));
    if (!$sent) {
        error_log('School portal PHP mail() failed for ' . $toEmail . '.');
    }
    return $sent;
}
function schoolPortalIsLocalRequest(): bool
{
    $host = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
    return in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true);
}

function schoolPortalNumberOrNull(string $value, float $min, float $max, string $label): ?float
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    if (!is_numeric($value)) {
        throw new InvalidArgumentException($label . ' must be a number.');
    }
    $number = (float)$value;
    if ($number < $min || $number > $max) {
        throw new InvalidArgumentException($label . ' is outside the allowed range.');
    }
    return $number;
}

function schoolPortalText(array $post, string $key, int $max = 255): string
{
    $value = trim((string)($post[$key] ?? ''));
    $value = (string)preg_replace('/\s+/u', ' ', $value);
    return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
}

function buildSchoolPortalSubmissionPayload(array $post): array
{
    $latitudeInput = trim((string)($post['latitude'] ?? ''));
    $longitudeInput = trim((string)($post['longitude'] ?? ''));
    if ($latitudeInput === '' xor $longitudeInput === '') {
        throw new InvalidArgumentException('Enter both latitude and longitude, or leave both blank.');
    }

    $latitude = schoolPortalNumberOrNull($latitudeInput, -90, 90, 'Latitude');
    $longitude = schoolPortalNumberOrNull($longitudeInput, -180, 180, 'Longitude');
    $province = schoolPortalText($post, 'province');
    $municipality = schoolPortalText($post, 'municipality');
    $barangay = schoolPortalText($post, 'barangay');
    $street = schoolPortalText($post, 'street');

    $connectivityNumber = static function (string $key) use ($post): ?float {
        $value = trim((string)($post[$key] ?? ''));
        return $value === '' ? null : (is_numeric($value) ? (float)$value : null);
    };

    return [
        'profile' => [
            'province' => $province,
            'municipality' => $municipality,
            'barangay' => $barangay,
            'street' => $street,
            'complete_address' => schoolCompleteAddress($street, $barangay, $municipality, $province),
            'legislative_district' => schoolPortalText($post, 'legislative_district'),
            'psgc' => schoolPortalText($post, 'psgc'),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'school_head' => schoolPortalText($post, 'school_head'),
            'inventory_clerk' => schoolPortalText($post, 'inventory_clerk'),
            'network_administrator' => schoolPortalText($post, 'network_administrator'),
        ],
        'connectivity' => [
            'access_status' => schoolPortalText($post, 'access_status'),
            'provider_name' => schoolPortalText($post, 'provider_name') ?: 'No Provider Recorded',
            'project_name' => schoolPortalText($post, 'project_name') ?: 'School Portal Update',
            'connection_type' => schoolPortalText($post, 'connection_type'),
            'plan_description' => schoolPortalText($post, 'plan_description', 1000),
            'min_speed_mbps' => $connectivityNumber('min_speed_mbps'),
            'max_speed_mbps' => $connectivityNumber('max_speed_mbps'),
            'download_speed_mbps' => $connectivityNumber('download_speed_mbps'),
            'upload_speed_mbps' => $connectivityNumber('upload_speed_mbps'),
            'signal_quality' => schoolPortalText($post, 'signal_quality'),
            'service_rating' => schoolPortalText($post, 'service_rating'),
        ],
        'notes' => schoolPortalText($post, 'notes', 2000),
    ];
}

function saveSchoolPortalSubmission(PDO $pdo, int $schoolId, string $email, array $payload): int
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('Could not encode school submission.');
    }

    $insert = $pdo->prepare('INSERT INTO school_profile_submissions (school_id,submitted_by_email,profile_json,status) VALUES (?,?,?,"Applied")');
    $insert->execute([$schoolId, $email, $json]);
    return (int)$pdo->lastInsertId();
}

/** Add an audit-friendly before/after list without changing the submitted data. */
function schoolPortalAttachProfileChanges(PDO $pdo, int $schoolId, array $payload): array
{
    $detailsStmt=$pdo->prepare('SELECT * FROM school_details WHERE school_id=? LIMIT 1');
    $detailsStmt->execute([$schoolId]);
    $details=$detailsStmt->fetch()?:[];
    $connectivityStmt=$pdo->prepare('SELECT * FROM school_internet_connections WHERE school_id=? ORDER BY updated_at DESC,id DESC LIMIT 1');
    $connectivityStmt->execute([$schoolId]);
    $existingConnectivity=$connectivityStmt->fetch()?:[];
    $labels=[
        'complete_address'=>'Complete address','province'=>'Province','municipality'=>'Municipality','barangay'=>'Barangay','street'=>'Street',
        'legislative_district'=>'Legislative district','psgc'=>'PSGC','longitude'=>'Longitude','latitude'=>'Latitude',
        'school_head'=>'School head','inventory_clerk'=>'Inventory clerk','network_administrator'=>'Network administrator',
        'access_status'=>'Internet access status','provider_name'=>'Internet provider','project_name'=>'Connectivity project',
        'connection_type'=>'Connection type','plan_description'=>'Internet plan','min_speed_mbps'=>'Minimum speed',
        'max_speed_mbps'=>'Maximum speed','download_speed_mbps'=>'Download speed','upload_speed_mbps'=>'Upload speed',
        'signal_quality'=>'Signal quality','service_rating'=>'Service rating',
    ];
    $changes=[];
    foreach(['profile'=>$details,'connectivity'=>$existingConnectivity] as $section=>$beforeRow){
        foreach((array)($payload[$section]??[]) as $field=>$after){
            if(!array_key_exists($field,$labels)){continue;}
            $before=$beforeRow[$field]??'';
            $normalize=static fn(mixed $value):string=>trim((string)$value);
            if($normalize($before)===$normalize($after)){continue;}
            $changes[]=['section'=>$section,'field'=>$field,'label'=>$labels[$field],'before'=>$before,'after'=>$after];
        }
    }
    $payload['audit_changes']=$changes;
    return $payload;
}

function applySchoolProfileSubmission(PDO $pdo, array $submission, int $adminId, string $adminNote): void
{
    $payload = json_decode((string)$submission['profile_json'], true);
    if (!is_array($payload)) {
        throw new RuntimeException('Submission data is invalid.');
    }
    $profile = $payload['profile'] ?? [];
    $connectivity = $payload['connectivity'] ?? [];
    $schoolId = (int)$submission['school_id'];
    $latitude = $profile['latitude'] ?? null;
    $longitude = $profile['longitude'] ?? null;

    $pdo->beginTransaction();
    try {
        $pdo->prepare(dbUpsertSql($pdo, 'school_details',
            ['school_id', 'province', 'municipality', 'barangay', 'street', 'complete_address', 'legislative_district', 'psgc', 'longitude', 'latitude', 'school_head', 'inventory_clerk', 'network_administrator'],
            ['school_id'],
            ['province', 'municipality', 'barangay', 'street', 'complete_address', 'legislative_district', 'psgc', 'longitude', 'latitude', 'school_head', 'inventory_clerk', 'network_administrator'],
            ['updated_at' => 'CURRENT_TIMESTAMP']
        ))->execute([
            $schoolId,
            $profile['province'] ?? '',
            $profile['municipality'] ?? '',
            $profile['barangay'] ?? '',
            $profile['street'] ?? '',
            $profile['complete_address'] ?? '',
            $profile['legislative_district'] ?? '',
            $profile['psgc'] ?? '',
            $longitude,
            $latitude,
            $profile['school_head'] ?? '',
            $profile['inventory_clerk'] ?? '',
            $profile['network_administrator'] ?? '',
        ]);

        $pdo->prepare('UPDATE schools SET latitude=?,longitude=? WHERE id=?')->execute([$latitude, $longitude, $schoolId]);

        if (trim((string)($connectivity['access_status'] ?? '')) !== '' || trim((string)($connectivity['provider_name'] ?? '')) !== '') {
            $pdo->prepare(dbUpsertSql($pdo, 'school_internet_connections',
                ['school_id', 'access_status', 'provider_name', 'project_name', 'connection_type', 'plan_description', 'min_speed_mbps', 'max_speed_mbps', 'download_speed_mbps', 'upload_speed_mbps', 'signal_quality', 'service_rating', 'source_file'],
                ['school_id', 'provider_name', 'project_name'],
                ['access_status', 'connection_type', 'plan_description', 'min_speed_mbps', 'max_speed_mbps', 'download_speed_mbps', 'upload_speed_mbps', 'signal_quality', 'service_rating', 'source_file'],
                ['updated_at' => 'CURRENT_TIMESTAMP']
            ))->execute([
                $schoolId,
                $connectivity['access_status'] ?? '',
                $connectivity['provider_name'] ?? 'No Provider Recorded',
                $connectivity['project_name'] ?? 'School Portal Update',
                $connectivity['connection_type'] ?? '',
                $connectivity['plan_description'] ?? '',
                $connectivity['min_speed_mbps'] ?? null,
                $connectivity['max_speed_mbps'] ?? null,
                $connectivity['download_speed_mbps'] ?? null,
                $connectivity['upload_speed_mbps'] ?? null,
                $connectivity['signal_quality'] ?? '',
                $connectivity['service_rating'] ?? '',
                'School Portal submission #' . (int)$submission['id'],
            ]);
        }

        $review = $pdo->prepare('UPDATE school_profile_submissions SET status="Applied",admin_note=?,reviewed_by_admin_id=NULL,reviewed_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=?');
        $review->execute([$adminNote, (int)$submission['id']]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function schoolPortalIntInRange(string $value, int $min, int $max, string $label): int
{
    $value = trim($value);
    if ($value === '' || !preg_match('/^-?\d+$/', $value)) {
        throw new InvalidArgumentException($label . ' must be a whole number.');
    }
    $number = (int)$value;
    if ($number < $min || $number > $max) {
        throw new InvalidArgumentException($label . ' must be between ' . $min . ' and ' . $max . '.');
    }
    return $number;
}

function schoolPortalMoneyOrNull(string $value, string $label): ?float
{
    $value = trim(str_replace([',', '₱', 'PHP'], '', $value));
    if ($value === '') {
        return null;
    }
    if (!is_numeric($value)) {
        throw new InvalidArgumentException($label . ' must be a valid amount.');
    }
    return (float)$value;
}

function schoolPortalReceiptForSchool(PDO $pdo, int $receiptId, int $schoolId): ?array
{
    if ($receiptId <= 0) {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT r.*,s.school_id school_code,s.school_name
         FROM receipts r JOIN schools s ON s.id=r.school_id
         WHERE r.id=? AND r.school_id=? LIMIT 1'
    );
    $stmt->execute([$receiptId, $schoolId]);
    return $stmt->fetch() ?: null;
}

function schoolPortalAssetForSchool(PDO $pdo, int $assetId, int $schoolId): ?array
{
    if ($assetId <= 0) {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT a.*,r.program_year,r.package_type,s.school_id school_code
         FROM receipt_assets a
         JOIN receipts r ON r.id=a.receipt_id
         JOIN schools s ON s.id=a.school_id
         WHERE a.id=? AND a.school_id=? LIMIT 1'
    );
    $stmt->execute([$assetId, $schoolId]);
    return $stmt->fetch() ?: null;
}

function buildSchoolPortalPackageRequestPayload(array $post): array
{
    $maxYear = ((int)date('Y')) + 5;
    $year = schoolPortalIntInRange((string)($post['program_year'] ?? ''), 2015, $maxYear, 'Program year');
    $packageType = schoolPortalText($post, 'package_type');
    if ($packageType === '') {
        throw new InvalidArgumentException('Package type is required.');
    }
    $quantity = schoolPortalIntInRange((string)($post['quantity'] ?? '1'), 1, 10000, 'Quantity');
    return [
        'program_year' => $year,
        'date_received' => schoolPortalText($post, 'date_received', 80),
        'package_type' => $packageType,
        'quantity' => $quantity,
        'funding_source' => schoolPortalText($post, 'funding_source') ?: 'School Portal Upload',
        'status' => schoolPortalText($post, 'status') ?: 'Received',
        'functionality_status' => schoolPortalText($post, 'functionality_status') ?: 'Not Yet Inspected',
        'remarks' => schoolPortalText($post, 'remarks', 2000),
        'school_note' => schoolPortalText($post, 'school_note', 2000),
    ];
}

function buildSchoolPortalAssetRequest(PDO $pdo, int $schoolId, array $post): array
{
    $mode = (string)($post['asset_request_mode'] ?? 'add');
    if (!in_array($mode, ['add', 'update'], true)) {
        $mode = 'add';
    }

    $targetAssetId = null;
    $existingAsset = null;
    if ($mode === 'update') {
        $targetAssetId = filter_var($post['target_asset_id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
        $existingAsset = schoolPortalAssetForSchool($pdo, (int)$targetAssetId, $schoolId);
        if (!$existingAsset) {
            throw new InvalidArgumentException('The selected asset could not be found for this school.');
        }
    }

    $receiptId = filter_var($post['receipt_id'] ?? ($existingAsset['receipt_id'] ?? 0), FILTER_VALIDATE_INT) ?: 0;
    $receipt = schoolPortalReceiptForSchool($pdo, $receiptId, $schoolId);
    if (!$receipt) {
        throw new InvalidArgumentException('Please choose one official package record for this asset.');
    }

    $itemType = schoolPortalText($post, 'item_type');
    if ($itemType === '') {
        throw new InvalidArgumentException('Item type is required.');
    }

    $payload = [
        'receipt_id' => (int)$receipt['id'],
        'receipt_label' => (string)$receipt['package_type'] . ' - ' . (string)$receipt['program_year'],
        'program_year' => (int)$receipt['program_year'],
        'property_no' => schoolPortalText($post, 'property_no'),
        'serial_no' => schoolPortalText($post, 'serial_no'),
        'item_type' => $itemType,
        'brand' => schoolPortalText($post, 'brand'),
        'model' => schoolPortalText($post, 'model'),
        'specifications' => schoolPortalText($post, 'specifications', 2000),
        'acquisition_cost' => schoolPortalMoneyOrNull((string)($post['acquisition_cost'] ?? ''), 'Acquisition cost'),
        'received_date' => schoolPortalText($post, 'received_date', 80),
        'warranty_end' => schoolPortalText($post, 'warranty_end', 80),
        'current_location' => schoolPortalText($post, 'current_location'),
        'accountable_officer' => schoolPortalText($post, 'accountable_officer'),
        'end_user' => schoolPortalText($post, 'end_user'),
        'supplier' => schoolPortalText($post, 'supplier'),
        'condition_status' => schoolPortalText($post, 'condition_status') ?: 'Not Yet Inspected',
        'disposition_status' => schoolPortalText($post, 'disposition_status'),
        'remarks' => schoolPortalText($post, 'asset_remarks', 2000),
        'school_note' => schoolPortalText($post, 'school_note', 2000),
        'transfer_to_school_id' => schoolPortalText($post, 'transfer_to_school_id', 50),
    ];

    return [
        'request_type' => $mode === 'update' ? 'asset_update' : 'asset_add',
        'target_receipt_id' => (int)$receipt['id'],
        'target_asset_id' => $mode === 'update' ? (int)$targetAssetId : null,
        'payload' => $payload,
    ];
}

function saveSchoolPortalDataRequest(PDO $pdo, int $schoolId, string $email, string $requestType, ?int $targetReceiptId, ?int $targetAssetId, array $payload): int
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('Could not encode school request.');
    }
    $stmt = $pdo->prepare(
        'INSERT INTO school_portal_requests (school_id,submitted_by_email,request_type,target_receipt_id,target_asset_id,payload_json,status)
         VALUES (?,?,?,?,?,?,"Pending Review")'
    );
    $stmt->execute([$schoolId, $email, $requestType, $targetReceiptId, $targetAssetId, $json]);
    return (int)$pdo->lastInsertId();
}

function recordSchoolPortalDataActivity(PDO $pdo, int $schoolId, string $email, string $requestType, ?int $targetReceiptId, ?int $targetAssetId, array $payload, string $status = 'Applied'): ?int
{
    if (!dbTableExists($pdo, 'school_portal_requests')) {
        return null;
    }
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return null;
    }
    $stmt = $pdo->prepare(
        'INSERT INTO school_portal_requests
         (school_id,submitted_by_email,request_type,target_receipt_id,target_asset_id,payload_json,status,admin_note,reviewed_at,updated_at)
         VALUES (?,?,?,?,?,?,?,"Applied directly by school portal.",CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)'
    );
    $stmt->execute([$schoolId, $email, $requestType, $targetReceiptId, $targetAssetId, $json, $status]);
    return (int)$pdo->lastInsertId();
}

function saveSchoolPortalPackageDirect(PDO $pdo, int $schoolId, string $email, array $payload): int
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(dbUpsertSql($pdo, 'receipts',
            ['school_id', 'program_year', 'date_received', 'package_type', 'quantity', 'batch_no', 'delivery_reference', 'funding_source', 'status', 'functionality_status', 'remarks'],
            ['school_id', 'program_year', 'package_type'],
            ['date_received', 'quantity', 'funding_source', 'status', 'functionality_status', 'remarks'],
            ['updated_at' => 'CURRENT_TIMESTAMP']
        ));
        $stmt->execute([
            $schoolId,
            (int)($payload['program_year'] ?? date('Y')),
            (string)($payload['date_received'] ?? ''),
            (string)($payload['package_type'] ?? ''),
            (int)($payload['quantity'] ?? 1),
            null,
            'School Portal direct update',
            (string)($payload['funding_source'] ?? 'School Portal Upload'),
            (string)($payload['status'] ?? 'Received'),
            (string)($payload['functionality_status'] ?? 'Not Yet Inspected'),
            (string)($payload['remarks'] ?? ''),
        ]);

        $select = $pdo->prepare('SELECT id FROM receipts WHERE school_id=? AND program_year=? AND package_type=? LIMIT 1');
        $select->execute([$schoolId, (int)$payload['program_year'], (string)$payload['package_type']]);
        $receiptId = (int)($select->fetchColumn() ?: 0);
        recordSchoolPortalDataActivity($pdo, $schoolId, $email, 'package_direct_update', $receiptId ?: null, null, $payload, 'Applied');
        $pdo->commit();
        return $receiptId;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function updateSchoolPortalPackageDirect(PDO $pdo, int $schoolId, string $email, int $receiptId, array $payload): int
{
    $pdo->beginTransaction();
    try {
        if (!schoolPortalReceiptForSchool($pdo, $receiptId, $schoolId)) {
            throw new RuntimeException('Package record was not found in your school.');
        }
        $stmt = $pdo->prepare('UPDATE receipts SET program_year=?,date_received=?,package_type=?,quantity=?,funding_source=?,status=?,functionality_status=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND school_id=?');
        $stmt->execute([
            (int)$payload['program_year'], (string)$payload['date_received'], (string)$payload['package_type'], (int)$payload['quantity'],
            (string)$payload['funding_source'], (string)$payload['status'], (string)$payload['functionality_status'], (string)$payload['remarks'],
            $receiptId, $schoolId,
        ]);
        recordSchoolPortalDataActivity($pdo, $schoolId, $email, 'package_direct_update', $receiptId, null, $payload, 'Applied');
        $pdo->commit();
        return $receiptId;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function deleteSchoolPortalRecordDirect(PDO $pdo, int $schoolId, string $email, string $type, int $recordId): array
{
    if ($recordId <= 0) { throw new InvalidArgumentException('A valid record was not selected.'); }
    $pdo->beginTransaction();
    try {
        if ($type === 'package') {
            if (!schoolPortalReceiptForSchool($pdo, $recordId, $schoolId)) { throw new RuntimeException('Package record was not found in your school.'); }
            $assetStmt = $pdo->prepare('SELECT id FROM receipt_assets WHERE receipt_id=? AND school_id=?');
            $assetStmt->execute([$recordId, $schoolId]);
            $assetIds = array_map('intval', $assetStmt->fetchAll(PDO::FETCH_COLUMN));
            $pdo->prepare('DELETE FROM receipts WHERE id=? AND school_id=?')->execute([$recordId, $schoolId]);
            recordSchoolPortalDataActivity($pdo, $schoolId, $email, 'package_direct_delete', null, null, ['package_id' => $recordId, 'deleted_asset_ids' => $assetIds], 'Applied');
            $result = ['label' => 'Package', 'deleted_assets' => count($assetIds)];
        } elseif ($type === 'asset') {
            $asset = schoolPortalAssetForSchool($pdo, $recordId, $schoolId);
            if (!$asset) { throw new RuntimeException('Asset was not found in your school.'); }
            $pdo->prepare('DELETE FROM receipt_assets WHERE id=? AND school_id=?')->execute([$recordId, $schoolId]);
            recordSchoolPortalDataActivity($pdo, $schoolId, $email, 'asset_direct_delete', (int)$asset['receipt_id'], null, ['asset_id' => $recordId], 'Applied');
            $result = ['label' => 'Asset', 'deleted_assets' => 0];
        } elseif ($type === 'personnel') {
            $check = $pdo->prepare('SELECT full_name FROM school_personnel WHERE id=? AND school_id=?');
            $check->execute([$recordId, $schoolId]);
            $person = $check->fetch();
            if (!$person) { throw new RuntimeException('Personnel record was not found in your school.'); }
            $pdo->prepare('DELETE FROM school_personnel WHERE id=? AND school_id=?')->execute([$recordId, $schoolId]);
            recordSchoolPortalDataActivity($pdo, $schoolId, $email, 'personnel_direct_delete', null, null, ['personnel_id' => $recordId, 'full_name' => $person['full_name']], 'Applied');
            $result = ['label' => 'Personnel record', 'deleted_assets' => 0];
        } else { throw new InvalidArgumentException('Unsupported record type.'); }
        $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}
function schoolPortalNextAssetPropertyNumber(PDO $pdo, int $schoolDbId, string $schoolCode, int $year): string
{
    $cleanCode = preg_replace('/[^A-Za-z0-9]/', '', $schoolCode) ?: (string)$schoolDbId;
    $prefix = 'ICT-' . $cleanCode . '-' . $year . '-';
    $stmt = $pdo->prepare('SELECT property_no FROM receipt_assets WHERE school_id=? AND property_no LIKE ? ORDER BY property_no DESC LIMIT 1');
    $stmt->execute([$schoolDbId, $prefix . '%']);
    $last = (string)($stmt->fetchColumn() ?: '');
    $sequence = 1;
    if (preg_match('/(\d+)$/', $last, $match)) {
        $sequence = (int)$match[1] + 1;
    }
    do {
        $propertyNo = $prefix . str_pad((string)$sequence, 5, '0', STR_PAD_LEFT);
        $check = $pdo->prepare('SELECT 1 FROM receipt_assets WHERE school_id=? AND property_no=?');
        $check->execute([$schoolDbId, $propertyNo]);
        $sequence++;
    } while ($check->fetchColumn() !== false);
    return $propertyNo;
}

function schoolPortalAssertNoAssetDuplicate(PDO $pdo, int $schoolId, ?int $exceptAssetId, string $propertyNo, string $serialNo): void
{
    $propertyNo = trim($propertyNo);
    $serialNo = trim($serialNo);
    if ($propertyNo === '' && $serialNo === '') {
        return;
    }
    $stmt = $pdo->prepare(
        'SELECT id,property_no,serial_no FROM receipt_assets
         WHERE (? IS NULL OR id<>?)
           AND ((school_id=? AND ?<>"" AND LOWER(TRIM(property_no))=LOWER(TRIM(?)))
                OR (?<>"" AND LOWER(TRIM(serial_no))=LOWER(TRIM(?))))
         LIMIT 1'
    ); // property numbers are unique per school; serial numbers across all schools
    $stmt->execute([$exceptAssetId, $exceptAssetId, $schoolId, $propertyNo, $propertyNo, $serialNo, $serialNo]);
    $duplicate = $stmt->fetch();
    if ($duplicate) {
        throw new RuntimeException('Another asset already uses that property number or serial number. Existing asset #' . (int)$duplicate['id'] . '.');
    }
}

function saveSchoolPortalAssetDirect(PDO $pdo, int $schoolId, string $email, array $request): int
{
    $requestType = (string)($request['request_type'] ?? 'asset_add');
    $payload = (array)($request['payload'] ?? []);
    $targetAssetId = $request['target_asset_id'] !== null ? (int)$request['target_asset_id'] : null;

    $pdo->beginTransaction();
    try {
        $receipt = schoolPortalReceiptForSchool($pdo, (int)($payload['receipt_id'] ?? 0), $schoolId);
        if (!$receipt) {
            throw new RuntimeException('The selected package record no longer exists for this school.');
        }

        $existingAsset = $targetAssetId ? schoolPortalAssetForSchool($pdo, $targetAssetId, $schoolId) : null;
        if ($requestType === 'asset_update' && !$existingAsset) {
            throw new RuntimeException('The selected asset no longer exists for this school.');
        }

        $propertyNo = trim((string)($payload['property_no'] ?? ''));
        if ($propertyNo === '' && $requestType === 'asset_add') {
            $propertyNo = schoolPortalNextAssetPropertyNumber($pdo, $schoolId, (string)$receipt['school_code'], (int)$receipt['program_year']);
        }
        $serialNo = trim((string)($payload['serial_no'] ?? ''));
        schoolPortalAssertNoAssetDuplicate($pdo, $schoolId, $targetAssetId, $propertyNo, $serialNo);

        $values = [
            'receipt_id' => (int)$receipt['id'],
            'school_id' => $schoolId,
            'property_no' => $propertyNo,
            'serial_no' => $serialNo,
            'item_type' => (string)($payload['item_type'] ?? ''),
            'brand' => (string)($payload['brand'] ?? ''),
            'model' => (string)($payload['model'] ?? ''),
            'specifications' => (string)($payload['specifications'] ?? ''),
            'acquisition_cost' => $payload['acquisition_cost'] ?? null,
            'received_date' => (string)($payload['received_date'] ?? ''),
            'warranty_end' => (string)($payload['warranty_end'] ?? ''),
            'current_location' => (string)($payload['current_location'] ?? ''),
            'accountable_officer' => (string)($payload['accountable_officer'] ?? ''),
            'end_user' => (string)($payload['end_user'] ?? ''),
            'supplier' => (string)($payload['supplier'] ?? ''),
            'condition_status' => (string)($payload['condition_status'] ?? 'Not Yet Inspected'),
            'disposition_status' => (string)($payload['disposition_status'] ?? ''),
            'remarks' => (string)($payload['remarks'] ?? ''),
        ];

        if ($requestType === 'asset_update') {
            $stmt = $pdo->prepare(
                'UPDATE receipt_assets SET
                 receipt_id=:receipt_id,school_id=:school_id,property_no=:property_no,serial_no=:serial_no,item_type=:item_type,
                 brand=:brand,model=:model,specifications=:specifications,acquisition_cost=:acquisition_cost,received_date=:received_date,
                 warranty_end=:warranty_end,current_location=:current_location,accountable_officer=:accountable_officer,end_user=:end_user,
                 supplier=:supplier,condition_status=:condition_status,disposition_status=:disposition_status,remarks=:remarks,updated_at=CURRENT_TIMESTAMP
                 WHERE id=:id AND school_id=:where_school_id'
            );
            $values['id'] = $targetAssetId;
            $values['where_school_id'] = $schoolId;
            $stmt->execute($values);
            $assetId = (int)$targetAssetId;
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO receipt_assets
                 (receipt_id,school_id,property_no,serial_no,item_type,brand,model,specifications,acquisition_cost,received_date,warranty_end,current_location,accountable_officer,end_user,supplier,condition_status,disposition_status,remarks)
                 VALUES (:receipt_id,:school_id,:property_no,:serial_no,:item_type,:brand,:model,:specifications,:acquisition_cost,:received_date,:warranty_end,:current_location,:accountable_officer,:end_user,:supplier,:condition_status,:disposition_status,:remarks)'
            );
            $stmt->execute($values);
            $assetId = (int)$pdo->lastInsertId();
        }

        recordSchoolPortalDataActivity($pdo, $schoolId, $email, $requestType === 'asset_update' ? 'asset_direct_update' : 'asset_direct_add', (int)$receipt['id'], $assetId, $payload, 'Applied');
        $pdo->commit();
        return $assetId;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function schoolPortalParseSerialNumbers(string $input, int $limit = 500): array
{
    $parts = preg_split('/[\r\n,;]+/u', $input) ?: [];
    $serials = [];
    $seen = [];
    foreach ($parts as $part) {
        $serial = trim((string)preg_replace('/\s+/u', ' ', trim($part)));
        if ($serial === '') {
            continue;
        }
        if ((function_exists('mb_strlen') ? mb_strlen($serial) : strlen($serial)) > 255) {
            throw new InvalidArgumentException('Each serial number must be 255 characters or fewer.');
        }
        $key = function_exists('mb_strtolower') ? mb_strtolower($serial) : strtolower($serial);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $serials[] = $serial;
        if (count($serials) > $limit) {
            throw new InvalidArgumentException('A maximum of ' . number_format($limit) . ' serial numbers can be added at once.');
        }
    }
    if (!$serials) {
        throw new InvalidArgumentException('Enter at least one serial number.');
    }
    return $serials;
}

function transferSchoolPortalAssetDirect(PDO $pdo, int $sourceSchoolId, string $email, array $request, string $destinationSchoolCode): array
{
    $assetId = (int)($request['target_asset_id'] ?? 0);
    if ((string)($request['request_type'] ?? '') !== 'asset_update' || $assetId <= 0) {
        throw new InvalidArgumentException('Only an existing asset can be transferred.');
    }
    $destinationSchoolCode = trim($destinationSchoolCode);
    if ($destinationSchoolCode === '') {
        throw new InvalidArgumentException('Enter the receiving School ID to transfer this asset.');
    }
    $pdo->beginTransaction();
    try {
        $asset = schoolPortalAssetForSchool($pdo, $assetId, $sourceSchoolId);
        if (!$asset) { throw new RuntimeException('The selected asset was not found in your school.'); }
        $destination = $pdo->prepare('SELECT id,school_id,school_name FROM schools WHERE school_id=? LIMIT 1');
        $destination->execute([$destinationSchoolCode]);
        $targetSchool = $destination->fetch();
        if (!$targetSchool) { throw new RuntimeException('No school matches School ID ' . $destinationSchoolCode . '. Check the School ID and try again.'); }
        $targetSchoolId = (int)$targetSchool['id'];
        if ($targetSchoolId === $sourceSchoolId) { throw new RuntimeException('The receiving School ID is the same as your school.'); }
        $sourceReceipt = schoolPortalReceiptForSchool($pdo, (int)$asset['receipt_id'], $sourceSchoolId);
        if (!$sourceReceipt) { throw new RuntimeException('The source package for this asset is no longer available.'); }
        $receipt = $pdo->prepare('SELECT id FROM receipts WHERE school_id=? AND program_year=? AND package_type=? LIMIT 1');
        $receipt->execute([$targetSchoolId, (int)$sourceReceipt['program_year'], (string)$sourceReceipt['package_type']]);
        $targetReceiptId = (int)($receipt->fetchColumn() ?: 0);
        if ($targetReceiptId <= 0) {
            $create = $pdo->prepare('INSERT INTO receipts (school_id,program_year,date_received,package_type,quantity,batch_no,delivery_reference,funding_source,status,functionality_status,remarks) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            $create->execute([$targetSchoolId, (int)$sourceReceipt['program_year'], (string)$sourceReceipt['date_received'], (string)$sourceReceipt['package_type'], 1, $sourceReceipt['batch_no'], 'Transferred from School ID ' . (string)$sourceReceipt['school_code'], (string)$sourceReceipt['funding_source'], (string)$sourceReceipt['status'], (string)$sourceReceipt['functionality_status'], 'Package record created automatically for a transferred asset.']);
            $targetReceiptId = (int)$pdo->lastInsertId();
        }
        $payload = (array)($request['payload'] ?? []);
        $propertyNo = trim((string)($payload['property_no'] ?? $asset['property_no']));
        $serialNo = trim((string)($payload['serial_no'] ?? $asset['serial_no']));
        schoolPortalAssertNoAssetDuplicate($pdo, $targetSchoolId, null, $propertyNo, $serialNo);
        $remarks = trim((string)($payload['remarks'] ?? $asset['remarks']));
        $transferNote = 'Transferred from School ID ' . (string)$sourceReceipt['school_code'] . ' to School ID ' . (string)$targetSchool['school_id'] . '.';
        if (!str_contains($remarks, $transferNote)) { $remarks = trim($remarks . ' ' . $transferNote); }
        $update = $pdo->prepare('UPDATE receipt_assets SET receipt_id=?,school_id=?,property_no=?,serial_no=?,item_type=?,brand=?,model=?,specifications=?,acquisition_cost=?,received_date=?,warranty_end=?,current_location=?,accountable_officer=?,end_user=?,supplier=?,condition_status=?,disposition_status=?,remarks=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND school_id=?');
        $update->execute([$targetReceiptId, $targetSchoolId, $propertyNo, $serialNo, (string)$payload['item_type'], (string)$payload['brand'], (string)$payload['model'], (string)$payload['specifications'], $payload['acquisition_cost'] ?? null, (string)$payload['received_date'], (string)$payload['warranty_end'], (string)$payload['current_location'], (string)$payload['accountable_officer'], (string)$payload['end_user'], (string)$payload['supplier'], (string)$payload['condition_status'], 'Transferred', $remarks, $assetId, $sourceSchoolId]);
        recordSchoolPortalDataActivity($pdo, $sourceSchoolId, $email, 'asset_direct_transfer', (int)$sourceReceipt['id'], $assetId, ['asset_id' => $assetId, 'to_school_id' => $targetSchool['school_id'], 'to_school_name' => $targetSchool['school_name']], 'Applied');
        recordSchoolPortalDataActivity($pdo, $targetSchoolId, $email, 'asset_received_transfer', $targetReceiptId, $assetId, ['asset_id' => $assetId, 'from_school_id' => $sourceReceipt['school_code']], 'Applied');
        $pdo->commit();
        return ['asset_id' => $assetId, 'school_name' => (string)$targetSchool['school_name'], 'school_code' => (string)$targetSchool['school_id']];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}
function saveSchoolPortalAssetsBulk(PDO $pdo, int $schoolId, string $email, array $request, array $serialNumbers): array
{
    $payload = (array)($request['payload'] ?? []);
    if (trim((string)($payload['model'] ?? '')) === '') {
        throw new InvalidArgumentException('Model is required when adding multiple assets.');
    }

    $pdo->beginTransaction();
    try {
        $receipt = schoolPortalReceiptForSchool($pdo, (int)($payload['receipt_id'] ?? 0), $schoolId);
        if (!$receipt) {
            throw new RuntimeException('The selected package record no longer exists for this school.');
        }

        $insert = $pdo->prepare(
            'INSERT INTO receipt_assets
             (receipt_id,school_id,property_no,serial_no,item_type,brand,model,specifications,acquisition_cost,received_date,warranty_end,current_location,accountable_officer,end_user,supplier,condition_status,disposition_status,remarks)
             VALUES (:receipt_id,:school_id,:property_no,:serial_no,:item_type,:brand,:model,:specifications,:acquisition_cost,:received_date,:warranty_end,:current_location,:accountable_officer,:end_user,:supplier,:condition_status,:disposition_status,:remarks)'
        );
        $assetIds = [];
        foreach ($serialNumbers as $serialNumber) {
            $serialNo = trim((string)$serialNumber);
            $propertyNo = schoolPortalNextAssetPropertyNumber($pdo, $schoolId, (string)$receipt['school_code'], (int)$receipt['program_year']);
            schoolPortalAssertNoAssetDuplicate($pdo, $schoolId, null, $propertyNo, $serialNo);
            $values = [
                'receipt_id' => (int)$receipt['id'],
                'school_id' => $schoolId,
                'property_no' => $propertyNo,
                'serial_no' => $serialNo,
                'item_type' => (string)($payload['item_type'] ?? ''),
                'brand' => (string)($payload['brand'] ?? ''),
                'model' => (string)($payload['model'] ?? ''),
                'specifications' => (string)($payload['specifications'] ?? ''),
                'acquisition_cost' => $payload['acquisition_cost'] ?? null,
                'received_date' => (string)($payload['received_date'] ?? ''),
                'warranty_end' => (string)($payload['warranty_end'] ?? ''),
                'current_location' => (string)($payload['current_location'] ?? ''),
                'accountable_officer' => (string)($payload['accountable_officer'] ?? ''),
                'end_user' => (string)($payload['end_user'] ?? ''),
                'supplier' => (string)($payload['supplier'] ?? ''),
                'condition_status' => (string)($payload['condition_status'] ?? 'Not Yet Inspected'),
                'disposition_status' => (string)($payload['disposition_status'] ?? ''),
                'remarks' => (string)($payload['remarks'] ?? ''),
            ];
            $insert->execute($values);
            $assetId = (int)$pdo->lastInsertId();
            $assetIds[] = $assetId;
            $activityPayload = $payload;
            $activityPayload['property_no'] = $propertyNo;
            $activityPayload['serial_no'] = $serialNo;
            $activityPayload['bulk_add'] = true;
            recordSchoolPortalDataActivity($pdo, $schoolId, $email, 'asset_direct_bulk_add', (int)$receipt['id'], $assetId, $activityPayload, 'Applied');
        }
        $pdo->commit();
        return $assetIds;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function applySchoolPortalDataRequest(PDO $pdo, array $request, int $adminId, string $adminNote): void
{
    $payload = json_decode((string)$request['payload_json'], true);
    if (!is_array($payload)) {
        throw new RuntimeException('Request payload is invalid.');
    }
    $schoolId = (int)$request['school_id'];
    $requestType = (string)$request['request_type'];

    $pdo->beginTransaction();
    try {
        if ($requestType === 'package_upload') {
            $stmt = $pdo->prepare(dbUpsertSql($pdo, 'receipts',
                ['school_id', 'program_year', 'date_received', 'package_type', 'quantity', 'batch_no', 'delivery_reference', 'funding_source', 'status', 'functionality_status', 'remarks'],
                ['school_id', 'program_year', 'package_type'],
                ['date_received', 'quantity', 'funding_source', 'status', 'functionality_status', 'remarks'],
                ['updated_at' => 'CURRENT_TIMESTAMP']
            ));
            $stmt->execute([
                $schoolId,
                (int)($payload['program_year'] ?? date('Y')),
                (string)($payload['date_received'] ?? ''),
                (string)($payload['package_type'] ?? ''),
                (int)($payload['quantity'] ?? 1),
                null,
                'School Portal request #' . (int)$request['id'],
                (string)($payload['funding_source'] ?? 'School Portal Upload'),
                (string)($payload['status'] ?? 'Received'),
                (string)($payload['functionality_status'] ?? 'Not Yet Inspected'),
                (string)($payload['remarks'] ?? ''),
            ]);
        } elseif (in_array($requestType, ['asset_add', 'asset_update'], true)) {
            $receipt = schoolPortalReceiptForSchool($pdo, (int)($payload['receipt_id'] ?? 0), $schoolId);
            if (!$receipt) {
                throw new RuntimeException('The selected package record no longer exists for this school.');
            }

            $targetAssetId = $requestType === 'asset_update' ? (int)($request['target_asset_id'] ?? 0) : null;
            $existingAsset = $targetAssetId ? schoolPortalAssetForSchool($pdo, $targetAssetId, $schoolId) : null;
            if ($requestType === 'asset_update' && !$existingAsset) {
                throw new RuntimeException('The selected asset no longer exists for this school.');
            }

            $propertyNo = trim((string)($payload['property_no'] ?? ''));
            if ($propertyNo === '' && $requestType === 'asset_add') {
                $propertyNo = schoolPortalNextAssetPropertyNumber($pdo, $schoolId, (string)$receipt['school_code'], (int)$receipt['program_year']);
            }
            $serialNo = trim((string)($payload['serial_no'] ?? ''));
            schoolPortalAssertNoAssetDuplicate($pdo, $schoolId, $targetAssetId, $propertyNo, $serialNo);

            $values = [
                'receipt_id' => (int)$receipt['id'],
                'school_id' => $schoolId,
                'property_no' => $propertyNo,
                'serial_no' => $serialNo,
                'item_type' => (string)($payload['item_type'] ?? ''),
                'brand' => (string)($payload['brand'] ?? ''),
                'model' => (string)($payload['model'] ?? ''),
                'specifications' => (string)($payload['specifications'] ?? ''),
                'acquisition_cost' => $payload['acquisition_cost'] ?? null,
                'received_date' => (string)($payload['received_date'] ?? ''),
                'warranty_end' => (string)($payload['warranty_end'] ?? ''),
                'current_location' => (string)($payload['current_location'] ?? ''),
                'accountable_officer' => (string)($payload['accountable_officer'] ?? ''),
                'end_user' => (string)($payload['end_user'] ?? ''),
                'supplier' => (string)($payload['supplier'] ?? ''),
                'condition_status' => (string)($payload['condition_status'] ?? 'Not Yet Inspected'),
                'disposition_status' => (string)($payload['disposition_status'] ?? ''),
                'remarks' => (string)($payload['remarks'] ?? ''),
            ];

            if ($requestType === 'asset_update') {
                $stmt = $pdo->prepare(
                    'UPDATE receipt_assets SET
                     receipt_id=:receipt_id,school_id=:school_id,property_no=:property_no,serial_no=:serial_no,item_type=:item_type,
                     brand=:brand,model=:model,specifications=:specifications,acquisition_cost=:acquisition_cost,received_date=:received_date,
                     warranty_end=:warranty_end,current_location=:current_location,accountable_officer=:accountable_officer,end_user=:end_user,
                     supplier=:supplier,condition_status=:condition_status,disposition_status=:disposition_status,remarks=:remarks,updated_at=CURRENT_TIMESTAMP
                     WHERE id=:id AND school_id=:where_school_id'
                );
                $values['id'] = $targetAssetId;
                $values['where_school_id'] = $schoolId;
                $stmt->execute($values);
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO receipt_assets
                     (receipt_id,school_id,property_no,serial_no,item_type,brand,model,specifications,acquisition_cost,received_date,warranty_end,current_location,accountable_officer,end_user,supplier,condition_status,disposition_status,remarks)
                     VALUES (:receipt_id,:school_id,:property_no,:serial_no,:item_type,:brand,:model,:specifications,:acquisition_cost,:received_date,:warranty_end,:current_location,:accountable_officer,:end_user,:supplier,:condition_status,:disposition_status,:remarks)'
                );
                $stmt->execute($values);
            }
        } else {
            throw new RuntimeException('Unsupported request type.');
        }

        $review = $pdo->prepare('UPDATE school_portal_requests SET status="Approved",admin_note=?,reviewed_by_admin_id=?,reviewed_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=?');
        $review->execute([$adminNote, $adminId ?: null, (int)$request['id']]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}
