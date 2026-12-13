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
// A Companion window never signed in at 8 West ID and its shell will not leave this origin, so a redirect there leaves
// the private page on screen. Its sign-out ends here, on a page it can show. The token protects a live session. A post
// with none (a double-click's second post, whose session and marker have gone) has nothing left to end from here, so
// the form's field brings it to the same page, which then makes no claim about the connection.
$paired = isset($_SESSION['desktop_companion_session']);
if (($paired || ($_POST['window'] ?? null) === 'companion')
    && (portal_local_identity() === null || portal_csrf_valid($_POST['csrf'] ?? null))) {
    $ended = false;
    if ($paired) {
        require_once __DIR__ . '/../../lib/portal_desktop_sessions.php';
        $record = $_SESSION['desktop_remembered']['id'] ?? null;
        if (is_int($record)) {
            try {
                portal_desktop_remembered_end(db(), $record, 'signed_out');
            } catch (Throwable) {
                portal_desktop_remembered_log('refused', 'sign_out_unconfirmed', $record, 0);
            }
        }
        portal_desktop_remembered_cookie(null, 0);
        $ended = portal_desktop_sign_out();
    }
    portal_destroy_session();
    header('Cache-Control: no-store');
    header('Location: /portal/signed-out.php' . ($ended ? '' : '?connection=open'), true, 302);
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
