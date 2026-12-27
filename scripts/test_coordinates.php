<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/school_portal.php';

// Portal form: [latitude, longitude, word expected in the error, or null when it must be accepted]
$cases = [
    ['11.1573', '124.9908', null], ['', '', null], ['11.25', '124.5031', null], ['10.185136', '124.286085', null],
    ['124.9908', '11.1573', 'swapped'], ['124', '11', 'swapped'],
    ['11', '124', 'incomplete'], ['11.0', '124.3815', 'incomplete'], ['11.25', '124.5', 'incomplete'],
    ['14.6346734', '121.0983031', 'outside Leyte'], ['10.962981', '10.962981', 'outside Leyte'], ['0', '124', 'incomplete'],
    ['11.1573', '', 'both'], ['11.1573', '124503567', 'allowed range'], ['abc', '124.9', 'number'],
];
$failed = 0;
foreach ($cases as [$latitude, $longitude, $expected]) {
    try {
        buildSchoolPortalSubmissionPayload(['latitude' => $latitude, 'longitude' => $longitude]);
        $message = null;
    } catch (InvalidArgumentException $error) {
        $message = $error->getMessage();
    }
    $ok = $expected === null ? $message === null : ($message !== null && str_contains($message, $expected));
    $failed += $ok ? 0 : 1;
    echo ($ok ? 'PASS' : 'FAIL') . " [$latitude, $longitude] " . ($message ?? 'accepted') . PHP_EOL;
}
echo $failed === 0 ? "All coordinate checks passed.\n" : "$failed failed.\n";
exit($failed === 0 ? 0 : 1);
