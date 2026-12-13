<?php
declare(strict_types=1);

require_once __DIR__ . '/../../lib/bootstrap.php';
require_once __DIR__ . '/../../lib/portal_auth.php';
require_once __DIR__ . '/../../lib/portal_render.php';

enforce_https();
if (! portal_enabled()) {
    http_response_code(404);
    exit('Not found.');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    portal_render_error(405, 'Method not allowed', 'Sign out from the customer portal page.');
    exit;
}

portal_session_start();
// Companion sign-out stays on this origin. A saved form can outlive the short session.
$paired = isset($_SESSION['desktop_companion_session']);
if ($paired || ($_POST['window'] ?? null) === 'companion') {
    require_once __DIR__ . '/../../lib/portal_desktop_sessions.php';
    $record = $_SESSION['desktop_remembered']['id'] ?? null;
    $cookie = $_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE] ?? null;
    $csrf = $_POST['csrf'] ?? null;
    $proof = $_POST['saved_logout'] ?? null;
    $hasCookie = portal_desktop_remembered_hex($cookie);
    $hasSession = $paired || is_int($record) || isset($_SESSION[PORTAL_SESSION_KEY]);
    $authorized = $hasSession
        ? portal_csrf_valid($csrf)
        : ($cookie === null || ($hasCookie && portal_desktop_remembered_hex($csrf) && is_string($proof)
            && hash_equals(portal_desktop_remembered_logout_proof($csrf, $cookie), $proof)));
    $foreign = ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin' || session_request_is_cross_site_post($_SERVER);
    if (!$authorized || ($foreign && ($hasSession || $cookie !== null))) {
        portal_render_error(403, 'Request rejected', 'The sign-out request expired. Return to the portal and try again.');
        exit;
    }
    $savedOpen = false;
    if (is_int($record) || $hasCookie) {
        try {
            $pdo = db();
            $pdo->beginTransaction();
            if ($hasCookie) portal_desktop_remembered_forget($pdo, $cookie);
            if (is_int($record)) portal_desktop_remembered_end($pdo, $record, 'signed_out');
            $pdo->commit();
        } catch (Throwable) {
            try {
                if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            } catch (Throwable) {
                // Continue with local sign-out.
            }
            $savedOpen = true;
            portal_desktop_remembered_log('refused', 'sign_out_unconfirmed', (int)$record, 0);
        }
    }
    if ($paired || $hasCookie) portal_desktop_remembered_cookie(null, 0);
    $ended = $paired && portal_desktop_sign_out();
    portal_destroy_session();
    header('Cache-Control: no-store');
    $query = [];
    if (!$ended) $query['connection'] = 'open';
    if ($savedOpen) $query['saved'] = 'open';
    elseif (!$ended && ($hasCookie || is_int($record))) $query['saved'] = 'ended';
    header('Location: /portal/signed-out.php' . ($query ? '?' . http_build_query($query) : ''), true, 302);
    exit;
}

// The token protects a signed-in customer from a forged sign-out. With nobody signed in here, a double-click's second
// post or a tab left open must still reach 8 West ID, whose /logout.php takes no token, or the customer stays signed in there.
if (portal_local_identity() !== null && ! portal_csrf_valid($_POST['csrf'] ?? null)) {
    portal_render_error(403, 'Request rejected', 'The sign-out request expired. Return to the portal and try again.');
    exit;
}

try {
    $destination = portal_central_logout_url();
} catch (PortalAuthConfigurationException $error) {
    error_log('[safeharbor-portal] logout_config_failed');
    $destination = 'https://id.8westit.com/logout.php';
}
portal_destroy_session();
header('Cache-Control: no-store');
header('Location: ' . $destination, true, 302);
exit;
