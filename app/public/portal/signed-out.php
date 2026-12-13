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
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    portal_render_error(405, 'Method not allowed', 'Sign in again from your Westy window.');
    exit;
}

// Starts no session: the page says nothing about who is looking, and what follows a sign-out must not set a cookie.
// Any site can send a browser here, by a link or by a forged Companion sign-out that ends nothing, and the GET carries
// the Lax portal cookie. So the page only says "signed out" once the session that cookie names is no longer signed in.
if (portal_peek_signed_in()) {
    portal_render_still_signed_in();
    exit;
}
require_once __DIR__ . '/../../lib/portal_desktop_remembered.php';
$connectionOpen = ($_GET['connection'] ?? null) === 'open';
$saved = $_GET['saved'] ?? null;
portal_render_signed_out($connectionOpen,
    $saved === 'open' || isset($_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]),
    !$connectionOpen || $saved === 'ended');
