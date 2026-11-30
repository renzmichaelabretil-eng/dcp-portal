<?php
declare(strict_types=1);

/*
 * Login lockout for admin and school password sign-in.
 * - 5 failed attempts for the same account within 15 minutes locks that
 *   account for the rest of the window.
 * - 20 failed attempts from one IP address within 15 minutes locks that IP.
 * A successful sign-in clears the account's failures.
 */

const LOGIN_WINDOW_SECONDS = 900;
const LOGIN_MAX_ACCOUNT_FAILURES = 5;
const LOGIN_MAX_IP_FAILURES = 20;

function ensureLoginAttemptsTable(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS `login_attempts` (
        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        `scope` VARCHAR(20) NOT NULL,
        `identifier` VARCHAR(255) NOT NULL,
        `ip_address` VARCHAR(45) NOT NULL,
        `attempted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_login_attempts_account` (`scope`,`identifier`,`attempted_at`),
        KEY `idx_login_attempts_ip` (`ip_address`,`attempted_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec('DELETE FROM `login_attempts` WHERE attempted_at < (NOW() - INTERVAL 1 DAY)');
}

function loginClientIp(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 45);
}

function loginIdentifier(string $identifier): string
{
    return substr(strtolower(trim($identifier)), 0, 255);
}

/** Minutes until the account or IP may try again; 0 when sign-in is allowed. */
function loginLockedMinutes(PDO $pdo, string $scope, string $identifier): int
{
    // Times are compared inside MySQL so PHP and database time zones never mix.
    $window = LOGIN_WINDOW_SECONDS;
    $remainingSql = "COUNT(*),TIMESTAMPDIFF(SECOND,NOW(),MIN(attempted_at) + INTERVAL $window SECOND)";
    try {
        $account = $pdo->prepare("SELECT $remainingSql FROM login_attempts WHERE scope=? AND identifier=? AND attempted_at >= NOW() - INTERVAL $window SECOND");
        $account->execute([$scope, loginIdentifier($identifier)]);
        [$accountFailures, $accountRemaining] = $account->fetch(PDO::FETCH_NUM);
        $ip = $pdo->prepare("SELECT $remainingSql FROM login_attempts WHERE ip_address=? AND attempted_at >= NOW() - INTERVAL $window SECOND");
        $ip->execute([loginClientIp()]);
        [$ipFailures, $ipRemaining] = $ip->fetch(PDO::FETCH_NUM);
    } catch (PDOException $error) {
        return 0; // table not created yet; never block sign-in because of the throttle itself
    }
    $remaining = 0;
    if ((int)$accountFailures >= LOGIN_MAX_ACCOUNT_FAILURES) { $remaining = max($remaining, (int)$accountRemaining); }
    if ((int)$ipFailures >= LOGIN_MAX_IP_FAILURES) { $remaining = max($remaining, (int)$ipRemaining); }
    return $remaining > 0 ? (int)ceil($remaining / 60) : 0;
}

function recordLoginFailure(PDO $pdo, string $scope, string $identifier): void
{
    try {
        $pdo->prepare('INSERT INTO login_attempts (scope,identifier,ip_address) VALUES (?,?,?)')
            ->execute([$scope, loginIdentifier($identifier), loginClientIp()]);
    } catch (PDOException $error) {
        // Throttle storage problems must not break sign-in.
    }
}

function clearLoginFailures(PDO $pdo, string $scope, string $identifier): void
{
    try {
        $pdo->prepare('DELETE FROM login_attempts WHERE scope=? AND identifier=?')->execute([$scope, loginIdentifier($identifier)]);
    } catch (PDOException $error) {
    }
}

function loginLockedMessage(int $minutes): string
{
    return 'Too many failed sign-in attempts. Please wait ' . $minutes . ' minute' . ($minutes === 1 ? '' : 's') . ' and try again.';
}
