<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/portal_westy_refusal_log.php';

$checks = 0;
function refusal_check(bool $ok, string $case): void
{
    global $checks;
    if (! $ok) throw new RuntimeException($case);
    $checks++;
}

$stateFile = sys_get_temp_dir() . '/westy-refusal-test-' . bin2hex(random_bytes(12));
$prefix = '[safeharbor-portal-westy] refused ';
try {
    foreach ([false, false, true, true] as $streaming) {
        refusal_check(portal_westy_refusal_log_line('POST', 'cost_limit', 429, $streaming, 100, $stateFile)
            === $prefix . 'reason=cost_limit status=429' . ($streaming ? ' stream=1' : ''), 'Every refused POST is logged');
    }
    foreach ([400, 401, 404] as $status) {
        refusal_check(portal_westy_refusal_log_line('GET', 'unavailable', $status, false, 100, $stateFile) === null,
            "GET {$status} is quiet");
    }
    refusal_check(! file_exists($stateFile), 'POST and GET client errors do not need the state file');
    $get = static fn(string $reason, int $status, int $now): ?string =>
        portal_westy_refusal_log_line('GET', $reason, $status, false, $now, $stateFile);

    refusal_check($get('unavailable', 503, 100) === $prefix . 'method=GET reason=unavailable status=503 suppressed=0',
        'The first server error is logged');
    if (PHP_OS_FAMILY !== 'Windows') {
        refusal_check((fileperms($stateFile) & 0777) === 0600, 'The shared counter is readable and writable only by its owner');
    }
    for ($i = 0; $i < 50; $i++) {
        refusal_check($get('unavailable', 503, 110 + $i) === null, 'Repeated polls inside the minute stay quiet');
    }
    refusal_check($get('identity_unavailable', 503, 159) === $prefix . 'method=GET reason=identity_unavailable status=503 suppressed=0',
        'Another reason has its own window');
    refusal_check($get('unavailable', 500, 159) === $prefix . 'method=GET reason=unavailable status=500 suppressed=0',
        'Another status has its own window');
    refusal_check($get('unavailable', 503, 160) === $prefix . 'method=GET reason=unavailable status=503 suppressed=50',
        'The next window reports every suppressed GET');
    refusal_check($get('unavailable', 503, 220) === $prefix . 'method=GET reason=unavailable status=503 suppressed=0',
        'The suppressed count starts again after each logged line');

    $private = 'person@example.test';
    foreach (['two words', $private, "unavailable\n", str_repeat('a', 49)] as $i => $invalid) {
        $status = 500 + $i;
        refusal_check($get($invalid, $status, 220) === $prefix . "method=GET reason=other status={$status} suppressed=0",
            'GET never logs a malformed reason');
        refusal_check(portal_westy_refusal_log_line('POST', $invalid, 500, true, 220, $stateFile)
            === $prefix . 'reason=other status=500 stream=1', 'POST also logs only safe reason codes');
    }
    refusal_check(portal_westy_refusal_log_line('GET', 'unavailable', 503, false, 220, $stateFile . '/missing')
        === $prefix . 'method=GET reason=unavailable status=503 suppressed=0', 'A failed state open still logs the refusal');

    for ($i = 0; $i < 33; $i++) {
        refusal_check($get('reason_' . $i, 503, 300 + $i) !== null, 'Each new reason starts a window');
    }
    $state = json_decode(file_get_contents($stateFile), true, 16, JSON_THROW_ON_ERROR);
    refusal_check(count($state) === 32, 'The counter file holds at most 32 windows');
    refusal_check($get('reason_1', 503, 333) === null && $get('reason_0', 503, 333) !== null,
        'The oldest window was evicted first');
    file_put_contents($stateFile, json_encode(['unavailable:503'=>[333, $private]], JSON_THROW_ON_ERROR));
    refusal_check($get('unavailable', 503, 334) === $prefix . 'method=GET reason=unavailable status=503 suppressed=0',
        'An invalid counter starts a fresh window without exposing its contents');
} finally {
    if (is_file($stateFile)) unlink($stateFile);
}
echo "Portal Westy refusal logging: {$checks} checks passed\n";
