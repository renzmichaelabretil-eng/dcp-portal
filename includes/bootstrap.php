<?php
declare(strict_types=1);
require_once __DIR__.'/personnel-transfer.php';
require_once __DIR__.'/proper-case.php';
require_once __DIR__.'/personnel-psds.php';
require_once __DIR__.'/list-paging.php';

if (!defined('DCP_ROOT')) {
    define('DCP_ROOT', dirname(__DIR__));
}

$dcpSessionPath = DCP_ROOT . '/data/sessions';
if (!is_dir($dcpSessionPath)) {
    mkdir($dcpSessionPath, 0775, true);
}
ini_set('session.save_path', $dcpSessionPath);
// Keep page scripts from reading the sign-in cookie.
ini_set('session.cookie_httponly', '1');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Portal responses contain live, session-specific information.
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('X-LiteSpeed-Cache-Control: no-cache');
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function dcpAssetVersion(string $path): string
{
    // Archive extraction can preserve timestamps; version the actual contents.
    $hash = hash_file('sha256', $path);
    if ($hash === false) {
        throw new RuntimeException('Unable to version a required portal asset.');
    }
    return substr($hash, 0, 16);
}

function dcpStyles(): void
{
    $base = DCP_ROOT . '/assets/css/';
    $version = dcpAssetVersion($base . 'app.css');
    echo '<link rel="preload" href="assets/fonts/material-symbols-rounded.woff2" as="font" type="font/woff2" crossorigin>' . PHP_EOL;
    echo '<link rel="stylesheet" href="assets/css/app.css?v=' . $version . '">' . PHP_EOL;
    // Draw the page only after the scripts at the end have arranged the menu and tables, so nothing jumps.
    // Browsers that do not know this line ignore it.
    echo '<link rel="expect" href="#portal-ready" blocking="render">' . PHP_EOL;
}

function dcpScripts(bool $loginOnly = false): void
{
    $base = DCP_ROOT . '/assets/js/';
    $files = $loginOnly ? ['portal-ui.js'] : ['crud-modal.js', 'table-pagination.js', 'upload-progress.js', 'portal-feedback.js', 'portal-ui.js', 'portal-tables.js', 'serial-lookup.js', 'package-picker.js'];
    foreach ($files as $file) {
        echo '<script src="assets/js/' . $file . '?v=' . dcpAssetVersion($base . $file) . '"></script>' . PHP_EOL;
    }
    echo '<span id="portal-ready" hidden></span>' . PHP_EOL;
}
