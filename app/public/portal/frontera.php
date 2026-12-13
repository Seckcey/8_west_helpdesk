<?php
declare(strict_types=1);
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once __DIR__ . '/../../lib/portal_frontera_sessions.php';
require_once __DIR__ . '/../../lib/portal_devices_render.php';

enforce_https();
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header('X-Frame-Options: DENY');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    json_out(['ok' => false, 'reason' => 'method'], 405);
}
if (($_SERVER['QUERY_STRING'] ?? '') !== '') {
    json_out(['ok' => false, 'reason' => 'invalid_request'], 400);
}
$type = $_SERVER['CONTENT_TYPE'] ?? '';
$form = preg_match('/\Aapplication\/x-www-form-urlencoded(?:;\s*charset=utf-8)?\z/i', $type) === 1;
$json = preg_match('/\Aapplication\/json(?:;\s*charset=utf-8)?\z/i', $type) === 1;
if (!$form && !$json) {
    json_out(['ok' => false, 'reason' => 'invalid_request'], 415);
}

try {
    if (!portal_enabled() || !portal_frontera_wfh_sessions_enabled()) {
        throw new PortalDevicesException('device_unavailable', 404);
    }
    $pdo = db();
    $authenticate = static fn(): ?array => portal_authenticated_context($pdo);
    $context = $authenticate();
    if ($context === null) {
        throw new PortalDevicesException('sign_in', 401);
    }
    if ($json) {
        if (!portal_csrf_valid($_SERVER['HTTP_X_PORTAL_CSRF'] ?? null)) {
            throw new PortalDevicesException('sign_in', 403);
        }
        $raw = file_get_contents('php://input', false, null, 0, 1025);
        $input = is_string($raw) && strlen($raw) <= 1024 ? portal_frontera_wfh_json_object($raw, 4) : null;
        $input = $input === null ? [] : get_object_vars($input);
        if (!portal_devices_keys($input, ['action', 'handle'])
            || !in_array($input['action'], PORTAL_FRONTERA_WFH_SESSION_ACTIONS, true)
            || !portal_frontera_wfh_token($input['handle'])) {
            throw new PortalDevicesException('invalid_request', 400);
        }
        $result = portal_frontera_wfh_launch_action($pdo, $context, $input['action'], $input['handle'], $authenticate);
        if (!session_write_close()) {
            throw new PortalDevicesException('service_unavailable');
        }
        json_out(['ok' => true, 'result' => $result]);
    }
    $launch = portal_frontera_wfh_prepare_launch($pdo, $context, $_POST, $authenticate);
    $csrf = portal_csrf_token();
    $version = portal_asset_version(__DIR__ . '/../assets/js/portal-frontera.js');
    if (!session_write_close()) {
        throw new PortalDevicesException('service_unavailable');
    }
} catch (Throwable $error) {
    $failure = $error instanceof PortalDevicesException ? $error : new PortalDevicesException('service_unavailable');
    if ($json) {
        json_out(['ok' => false, 'reason' => $failure->reason], $failure->status);
    }
    http_response_code($failure->status);
    portal_page_start('Connection unavailable', 'portal-devices-page');
    ?>
<main class="portal-devices portal-device-help">
 <section class="portal-device-setup" aria-labelledby="remote-connection-heading">
  <h1 id="remote-connection-heading">Connection unavailable</h1>
  <p role="alert"><?= $failure->reason === 'sign_in' ? 'Open Your devices and sign in again.' : 'We couldn’t start this connection. Refresh Your devices to try again.' ?></p>
  <a class="btn-link" href="/portal/devices.php">Your devices</a>
 </section>
</main>
    <?php
    portal_page_end();
    exit;
}

portal_render_frontera_launch($launch, $csrf, $version);
