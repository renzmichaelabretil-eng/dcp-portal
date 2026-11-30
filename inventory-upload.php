<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');

function uploadResponse(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function decodeUploadName(string $encodedName, int $index): string
{
    $encodedName = strtr($encodedName, '-_', '+/');
    $padding = strlen($encodedName) % 4;
    if ($padding) { $encodedName .= str_repeat('=', 4 - $padding); }
    $decodedName = base64_decode($encodedName, true);
    return basename(is_string($decodedName) && $decodedName !== '' ? $decodedName : ('Workbook-' . ($index + 1) . '.xlsx'));
}

function readExactBytes($stream, int $length): string
{
    $data = '';
    while (strlen($data) < $length && !feof($stream)) {
        $part = fread($stream, min(1048576, $length - strlen($data)));
        if ($part === false || $part === '') { break; }
        $data .= $part;
    }
    return $data;
}

function discardBytes($stream, int $length): bool
{
    $remaining = $length;
    while ($remaining > 0 && !feof($stream)) {
        $part = fread($stream, min(1048576, $remaining));
        if ($part === false || $part === '') { return false; }
        $remaining -= strlen($part);
    }
    return $remaining === 0;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    uploadResponse(405, ['ok' => false, 'message' => 'POST upload required.']);
}
if (empty($_SESSION['authenticated']) || (int)($_SESSION['admin_id'] ?? 0) < 1) {
    uploadResponse(401, ['ok' => false, 'message' => 'Administrator session expired. Please sign in again.']);
}
if (!str_starts_with(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/octet-stream')) {
    uploadResponse(415, ['ok' => false, 'message' => 'The browser used an outdated upload format. Refresh the page and try again.']);
}

$input = fopen('php://input', 'rb');
$prefix = $input ? fgets($input, 80) : false;
if (!is_resource($input) || !is_string($prefix) || !preg_match('/^DCPUPLOAD1:(\d{1,7})\r?\n$/', $prefix, $match)) {
    uploadResponse(422, ['ok' => false, 'message' => 'The inventory upload stream header is invalid.']);
}
$headerLength = (int)$match[1];
if ($headerLength < 2 || $headerLength > 1000000) {
    uploadResponse(422, ['ok' => false, 'message' => 'The inventory upload metadata is invalid.']);
}
$headerJson = readExactBytes($input, $headerLength);
$payload = strlen($headerJson) === $headerLength ? json_decode($headerJson, true) : null;
if (!is_array($payload)) {
    uploadResponse(422, ['ok' => false, 'message' => 'The inventory upload metadata could not be read.']);
}
if (empty($_SESSION['csrf']) || !hash_equals((string)$_SESSION['csrf'], (string)($payload['csrf'] ?? ''))) {
    uploadResponse(419, ['ok' => false, 'message' => 'Session expired. Reload the import page and try again.']);
}

$token = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($payload['batch_token'] ?? ''));
$total = (int)($payload['batch_total'] ?? 0);
$overwrite = ($payload['fast_overwrite'] ?? '1') === '1';
$reset = !empty($payload['batch_reset']);
$files = is_array($payload['files'] ?? null) ? array_values($payload['files']) : [];
if ($token === '' || $total < 1 || $total > 30 || !$files || count($files) > 20) {
    uploadResponse(422, ['ok' => false, 'message' => 'Invalid inventory upload group.']);
}
$groupBytes = 0;
foreach ($files as $fileMeta) {
    $index = (int)($fileMeta['index'] ?? -1);
    $size = (int)($fileMeta['size'] ?? 0);
    if ($index < 0 || $index >= $total || $size < 1 || $size > 25 * 1024 * 1024) {
        uploadResponse(422, ['ok' => false, 'message' => 'A workbook in this upload group has invalid metadata.']);
    }
    $groupBytes += $size;
}
if ($groupBytes > 50 * 1024 * 1024) {
    uploadResponse(413, ['ok' => false, 'message' => 'This workbook group exceeds the 50 MB upload limit.']);
}

$queueDirectory = __DIR__ . '/data/inventory-upload-queue/' . hash('sha256', session_id());
if ($reset) {
    foreach ((array)($_SESSION['inventory_chunk_upload']['files'] ?? []) as $oldItem) {
        $oldPath = (string)($oldItem['queued_path'] ?? '');
        if ($oldPath !== '' && is_file($oldPath)) { @unlink($oldPath); }
    }
    unset($_SESSION['inventory_preview'], $_SESSION['inventory_preview_file'], $_SESSION['inventory_preview_queue'], $_SESSION['inventory_batch_job']);
    $_SESSION['inventory_chunk_upload'] = [
        'token' => $token,
        'total' => $total,
        'received' => 0,
        'overwrite' => $overwrite,
        'files' => [],
        'errors' => [],
        'indexes' => [],
    ];
}

$batch = $_SESSION['inventory_chunk_upload'] ?? null;
if (!$batch || !hash_equals((string)$batch['token'], $token) || (int)$batch['total'] !== $total) {
    uploadResponse(409, ['ok' => false, 'message' => 'Inventory upload session expired. Select the files again.']);
}
if (!is_dir($queueDirectory) && !mkdir($queueDirectory, 0775, true) && !is_dir($queueDirectory)) {
    uploadResponse(500, ['ok' => false, 'message' => 'The upload queue directory could not be created.']);
}

$requestErrors = [];
$queuedThisRequest = 0;
foreach ($files as $fileMeta) {
    $index = (int)$fileMeta['index'];
    $size = (int)$fileMeta['size'];
    $fileName = decodeUploadName((string)($fileMeta['name'] ?? ''), $index);
    if (!empty($batch['indexes'][(string)$index])) {
        if (!discardBytes($input, $size)) { uploadResponse(422, ['ok' => false, 'message' => 'A repeated upload stream ended unexpectedly.']); }
        continue;
    }

    $queuedPath = $queueDirectory . '/' . bin2hex(random_bytes(12)) . '.xlsx';
    $destination = fopen($queuedPath, 'wb');
    $copied = is_resource($destination) ? stream_copy_to_stream($input, $destination, $size) : false;
    if (is_resource($destination)) { fclose($destination); }
    try {
        if ($copied !== $size || !is_file($queuedPath) || filesize($queuedPath) !== $size) { throw new RuntimeException('upload stream ended before the workbook was complete'); }
        if (strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'xlsx') { throw new RuntimeException('only .xlsx workbooks are supported'); }
        $signatureHandle = fopen($queuedPath, 'rb');
        $signature = is_resource($signatureHandle) ? fread($signatureHandle, 4) : false;
        if (is_resource($signatureHandle)) { fclose($signatureHandle); }
        if (!is_string($signature) || !str_starts_with($signature, 'PK')) { throw new RuntimeException('file is not a valid Excel workbook'); }
        $batch['files'][] = ['queued_path' => $queuedPath, 'name' => $fileName];
        $queuedThisRequest++;
    } catch (Throwable $errorObject) {
        if (is_file($queuedPath)) { @unlink($queuedPath); }
        $message = $fileName . ': ' . $errorObject->getMessage();
        $batch['errors'][] = $message;
        $requestErrors[] = ['file' => $fileName, 'message' => $errorObject->getMessage()];
    }
    $batch['indexes'][(string)$index] = true;
    $batch['received'] = max((int)$batch['received'], $index + 1);
}

fclose($input);
$_SESSION['inventory_chunk_upload'] = $batch;
session_write_close();
uploadResponse(200, [
    'ok' => true,
    'received' => (int)$batch['received'],
    'total' => $total,
    'queued' => $queuedThisRequest,
    'errors' => $requestErrors,
]);