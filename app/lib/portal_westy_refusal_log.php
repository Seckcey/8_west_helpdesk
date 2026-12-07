<?php
declare(strict_types=1);

/** Share one GET refusal window across PHP workers. POST refusals always go to the journal. */
function portal_westy_refusal_log_line(
    string $method, string $reason, int $status, bool $streaming, ?int $now = null, ?string $stateFile = null,
): ?string {
    if (preg_match('/\A[a-z0-9_]{1,48}\z/', $reason) !== 1) $reason = 'other';
    $prefix = '[safeharbor-portal-westy] refused ';
    if ($method === 'POST') {
        return $prefix . 'reason=' . $reason . ' status=' . $status . ($streaming ? ' stream=1' : '');
    }
    if ($method !== 'GET' || $status < 500) return null;

    $line = $prefix . 'method=GET reason=' . $reason . ' status=' . $status . ' suppressed=';
    $stateFile ??= sys_get_temp_dir() . '/safeharbor-portal-westy-refusals.json';
    $mask = umask(0077);
    try {
        $file = @fopen($stateFile, 'c+b');
    } catch (ValueError) {
        return $line . '0';
    } finally {
        umask($mask);
    }
    if ($file === false) return $line . '0';

    try {
        // A fixed name in the temp directory must refer to the private, regular file we opened.
        clearstatcache(true, $stateFile);
        $path = @lstat($stateFile);
        $stat = fstat($file);
        if (! $path || ! $stat || ($path['mode'] & 0170000) !== 0100000
            || $path['dev'] !== $stat['dev'] || $path['ino'] !== $stat['ino']
            || (PHP_OS_FAMILY !== 'Windows' && (($stat['mode'] & 0777) !== 0600 || $stat['nlink'] !== 1))
            || ! @flock($file, LOCK_EX)) return $line . '0';

        $now ??= time();
        $stored = json_decode((string)stream_get_contents($file, 8192), true);
        $windows = is_array($stored) ? array_filter($stored, static fn($w): bool =>
            is_array($w) && is_int($w[0] ?? null) && is_int($w[1] ?? null) && $w[1] >= 0) : [];
        $key = $reason . ':' . $status;
        $window = $windows[$key] ?? null;
        $count = $window[1] ?? 0;
        if (isset($window[0]) && $now < $window[0] + 60) {
            $windows[$key][1] = $count + 1;
            $result = null;
        } else {
            $windows[$key] = [$now, 0];
            $result = $line . $count;
        }
        if (count($windows) > 32) {
            uasort($windows, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
            $windows = array_slice($windows, -32, null, true);
        }
        $json = json_encode($windows, JSON_THROW_ON_ERROR);
        if (! @rewind($file) || ! @ftruncate($file, 0) || @fwrite($file, $json) !== strlen($json) || ! @fflush($file)) {
            return $line . $count;
        }
        return $result;
    } finally {
        fclose($file); // Releases the lock after the new counters have been written.
    }
}
