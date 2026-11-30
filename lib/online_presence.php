<?php
declare(strict_types=1);

function ensureOnlinePresenceTable(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $pdo->exec('CREATE TABLE IF NOT EXISTS online_sessions (
            session_key VARCHAR(64) NOT NULL PRIMARY KEY,
            account_type VARCHAR(20) NOT NULL,
            account_id INT NOT NULL,
            account_label VARCHAR(255) NOT NULL,
            current_page VARCHAR(255) NULL,
            ip_address VARCHAR(64) NULL,
            user_agent VARCHAR(500) NULL,
            signed_in_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_online_sessions_seen (last_seen_at),
            KEY idx_online_sessions_account (account_type,account_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } else {
        $pdo->exec('CREATE TABLE IF NOT EXISTS online_sessions (
            session_key TEXT PRIMARY KEY,
            account_type TEXT NOT NULL,
            account_id INTEGER NOT NULL,
            account_label TEXT NOT NULL,
            current_page TEXT,
            ip_address TEXT,
            user_agent TEXT,
            signed_in_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_online_sessions_seen ON online_sessions(last_seen_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_online_sessions_account ON online_sessions(account_type,account_id)');
    }
}

function onlinePresenceSessionKey(string $accountType = '', int $accountId = 0): string
{
    return hash('sha256', session_id().'|'.$accountType.'|'.$accountId);
}

function touchOnlinePresence(PDO $pdo, string $accountType, int $accountId, string $label, string $page): void
{
    ensureOnlinePresenceTable($pdo);
    $sql = dbUpsertSql($pdo, 'online_sessions',
        ['session_key','account_type','account_id','account_label','current_page','ip_address','user_agent'],
        ['session_key'],
        ['account_type','account_id','account_label','current_page','ip_address','user_agent'],
        ['last_seen_at'=>'CURRENT_TIMESTAMP']
    );
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        onlinePresenceSessionKey($accountType,$accountId), $accountType, $accountId, mb_substr($label,0,255), mb_substr($page,0,255),
        mb_substr((string)($_SERVER['REMOTE_ADDR']??''),0,64), mb_substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500),
    ]);
    $pdo->prepare('DELETE FROM online_sessions WHERE last_seen_at<?')->execute([date('Y-m-d H:i:s', time()-86400)]);
}

function removeOnlinePresence(PDO $pdo, string $accountType = '', int $accountId = 0): void
{
    ensureOnlinePresenceTable($pdo);
    $pdo->prepare('DELETE FROM online_sessions WHERE session_key=?')->execute([onlinePresenceSessionKey($accountType,$accountId)]);
}

function onlinePresenceRows(PDO $pdo, int $onlineSeconds = 300): array
{
    ensureOnlinePresenceTable($pdo);
    $onlineSeconds=max(30,min(3600,$onlineSeconds));
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $stmt=$pdo->query('SELECT * FROM online_sessions WHERE last_seen_at>=DATE_SUB(CURRENT_TIMESTAMP,INTERVAL '.$onlineSeconds.' SECOND) ORDER BY last_seen_at DESC');
    } else {
        $stmt=$pdo->query("SELECT * FROM online_sessions WHERE last_seen_at>=datetime('now','-".$onlineSeconds." seconds') ORDER BY last_seen_at DESC");
    }
    return $stmt->fetchAll();
}

function ensureSchoolAccessHistoryTable(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $pdo->exec('CREATE TABLE IF NOT EXISTS school_access_history (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            school_id INT NOT NULL,
            account_id INT NOT NULL,
            account_email VARCHAR(255) NOT NULL,
            login_method VARCHAR(30) NOT NULL DEFAULT "google",
            ip_address VARCHAR(64) NULL,
            user_agent VARCHAR(500) NULL,
            session_key VARCHAR(64) NULL,
            accessed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_school_access_history_time (accessed_at),
            KEY idx_school_access_history_school (school_id,accessed_at),
            CONSTRAINT fk_school_access_history_school FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE,
            CONSTRAINT fk_school_access_history_account FOREIGN KEY (account_id) REFERENCES school_portal_accounts(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } else {
        $pdo->exec('CREATE TABLE IF NOT EXISTS school_access_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            school_id INTEGER NOT NULL,
            account_id INTEGER NOT NULL,
            account_email TEXT NOT NULL,
            login_method TEXT NOT NULL DEFAULT "google",
            ip_address TEXT,
            user_agent TEXT,
            session_key TEXT,
            accessed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE,
            FOREIGN KEY (account_id) REFERENCES school_portal_accounts(id) ON DELETE CASCADE
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_school_access_history_time ON school_access_history(accessed_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_school_access_history_school ON school_access_history(school_id,accessed_at)');
    }
}

function recordSchoolAccess(PDO $pdo, int $schoolId, int $accountId, string $email, string $method = 'google'): void
{
    ensureSchoolAccessHistoryTable($pdo);
    $stmt=$pdo->prepare('INSERT INTO school_access_history
        (school_id,account_id,account_email,login_method,ip_address,user_agent,session_key)
        VALUES (?,?,?,?,?,?,?)');
    $stmt->execute([
        $schoolId,
        $accountId,
        mb_substr($email,0,255),
        mb_substr($method,0,30),
        mb_substr((string)($_SERVER['REMOTE_ADDR']??''),0,64),
        mb_substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500),
        onlinePresenceSessionKey('school',$accountId),
    ]);
}
