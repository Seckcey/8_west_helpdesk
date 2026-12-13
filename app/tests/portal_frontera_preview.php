<?php
/** Synthetic Your devices preview with the real renderer and assets. */
declare(strict_types=1);

if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
    http_response_code(404);
    exit;
}
$public = realpath(__DIR__ . '/../public');
if (PHP_SAPI === 'cli-server') {
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(404);
        exit;
    }
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if (is_string($path) && str_starts_with($path, '/assets/')) {
        $file = realpath($public . $path);
        $types = ['css' => 'text/css', 'js' => 'text/javascript', 'svg' => 'image/svg+xml', 'png' => 'image/png',
            'ico' => 'image/x-icon', 'webp' => 'image/webp', 'woff2' => 'font/woff2'];
        $type = $file === false ? null : ($types[pathinfo($file, PATHINFO_EXTENSION)] ?? null);
        if ($type !== null && str_starts_with($file, realpath($public . '/assets') . DIRECTORY_SEPARATOR) && is_file($file)) {
            header('Content-Type: ' . $type);
            header('X-Content-Type-Options: nosniff');
            readfile($file);
            exit;
        }
    }
    if ($path !== '/portal/devices.php') {
        http_response_code(404);
        exit;
    }
}
$scene = PHP_SAPI === 'cli' ? ($argv[1] ?? 'assigned') : ($_GET['fixture'] ?? 'assigned');
$theme = PHP_SAPI === 'cli' ? ($argv[2] ?? 'light') : ($_GET['theme'] ?? 'light');
if (!in_array($scene, ['hidden', 'assigned', 'empty', 'unavailable', 'wrap', 'duplicate', 'verified', 'declined',
    'connect', 'connect-duplicate', 'launch'], true)
    || !in_array($theme, ['light', 'dark'], true)) {
    http_response_code(404);
    exit(2);
}

function cfg(string $key, mixed $default = null): mixed { return $default; }
function portal_csrf_token(): string { return 'synthetic-csrf'; }
function portal_action_nonce(string $purpose, ?int $now = null): string { return 'synthetic-nonce'; }
require_once __DIR__ . '/../lib/portal_devices_render.php';

if ($scene === 'launch') {
    portal_render_frontera_launch(['handle' => str_repeat('4c', 16), 'label' => 'Project room workstation'],
        portal_csrf_token(), 'synthetic');
    exit;
}

$_SERVER['REQUEST_URI'] = '/portal/devices.php';
$context = [
    'identity' => ['display_name' => 'Example employee', 'role' => 'client_staff', 'theme' => $theme],
    'binding' => ['client_name' => 'Example customer'],
];
$ordinary = ['items' => [[
    'reference' => '31:' . str_repeat('ab', 32), 'label' => 'Front desk computer', 'platform' => 'Windows 11',
    'connection' => 'reporting', 'connection_label' => 'Connected and reporting', 'connection_help' => '',
    'last_seen_at' => null, 'troubleshooting' => 'support_request',
]], 'next_after' => null];
$items = match ($scene) {
    'assigned', 'connect' => [
        ['reference' => str_repeat('8e', 32), 'label' => 'Engineering office computer'],
        ['reference' => str_repeat('f9', 32), 'label' => 'Project room workstation'],
    ],
    'wrap' => [['reference' => str_repeat('8e', 32), 'label' => str_repeat('W', 128)]],
    'duplicate', 'connect-duplicate' => [
        ['reference' => str_repeat('8e', 32), 'label' => 'Engineering office computer'],
        ['reference' => str_repeat('f9', 32), 'label' => 'Engineering Office computer'],
    ],
    default => [],
};
$wfh = match ($scene) {
    'hidden' => null,
    'unavailable' => ['choices' => null],
    'verified' => ['check' => 'Project room workstation'],
    'declined' => ['check' => null],
    default => [
        'connect' => str_starts_with($scene, 'connect'),
        'choices' => portal_frontera_wfh_offer_choices('synthetic-context', portal_frontera_wfh_result([
            'status' => 200,
            'body' => json_encode(['contract' => PORTAL_DEVICES_CONTEXT, 'ok' => true, 'result' => ['items' => $items]], JSON_THROW_ON_ERROR),
        ]) + ['scope' => 'synthetic-scope'], time()),
    ],
};
portal_render_devices($context, $ordinary, [], wfh: $wfh);
