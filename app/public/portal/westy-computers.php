<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/bootstrap.php';
require_once __DIR__.'/../../lib/portal_desktop_sessions.php';
require_once __DIR__.'/../../lib/portal_render.php';

enforce_https();
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
if (!portal_enabled()) { http_response_code(404); exit('Not found.'); }
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    portal_render_error(405, 'Method not allowed', 'Open Where Westy is signed in from Account.');
    exit;
}
try {
    $pdo = db();
    $context = portal_authenticated_context($pdo);
    if ($context === null) { portal_require_sign_in(); exit; }
    $notice = $error = null;
    $noticeSuccess = true;
    if ($method === 'POST') {
        if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin'
            || session_request_is_cross_site_post($_SERVER) || !portal_csrf_valid($_POST['csrf'] ?? null)) {
            portal_render_error(403, 'Request rejected', 'The sign-out request expired. Return to the portal and try again.');
            exit;
        }
        $reference = is_string($_POST['reference'] ?? null) ? $_POST['reference'] : '';
        $result = portal_desktop_remembered_sign_out($pdo, $context, $reference);
        $fresh = portal_authenticated_context($pdo);
        if ($fresh === null || $fresh['identity'] !== $context['identity']) {
            portal_require_sign_in('Please sign in again.');
            exit;
        }
        $context = $fresh;
    }
    $computers = portal_desktop_remembered_list($pdo, $context);
    $staff = isset($context['identity']['customer_access']);
    $otherCount = $staff ? portal_desktop_remembered_other_count($pdo, $context) : 0;
    if ($method === 'POST') {
        if ($result === null) {
            foreach ($computers as $computer) {
                if (hash_equals($computer['reference'], $reference)) {
                    $error = "Westy could not sign out on {$computer['name']}. Try again.";
                    break;
                }
            }
            if ($error === null) $notice = 'That computer is already signed out.';
        } else {
            $name = $result['name'];
            $noticeSuccess = $result['connection_ended'];
            $notice = $noticeSuccess
                ? "Westy is signed out on $name. It will ask for a sign-in next time."
                : "Westy is signed out on $name. If it's open there now, the chat closes right away and its connection to the computer ends within 30 minutes.";
        }
    }
    $context['chat_button_placement'] = 'inline';
    portal_page_start('Where Westy is signed in', 'portal-devices-page', $context);
    ?>
<main class="portal-devices portal-computer-access">
  <header class="portal-devices-heading">
    <div><h1>Where Westy is signed in</h1>
      <?php if ($staff && $computers): ?>
      <p>Westy stays signed in as you for <?= portal_h($context['binding']['client_name']) ?> on these computers. Sign out of any computer that isn't your own.</p>
      <?php elseif ($computers): ?>
      <p>Westy stays signed in on these computers. Sign out any you don't use or don't recognize.</p>
      <?php endif; ?>
      <?php if ($otherCount): ?>
      <p>You also stay signed in on <?= $otherCount ?> <?= $otherCount === 1 ? 'computer' : 'computers' ?> for other clients. <?= isset($_SESSION['desktop_companion_session']) ? 'Open the portal in your browser and switch client to see them.' : 'Switch client to see them.' ?></p>
      <?php endif; ?>
    </div>
    <div class="portal-devices-actions"><?php portal_westy_button(); ?></div>
  </header>
  <?php if ($error !== null): ?><p class="portal-device-notice portal-device-details" role="alert"><?= portal_h($error) ?></p><?php endif; ?>
  <?php if ($notice !== null): ?><p class="portal-device-notice portal-device-details<?= $noticeSuccess ? ' is-success' : '' ?>" role="status"><?= portal_h($notice) ?></p><?php endif; ?>
  <?php if (!$computers): ?>
    <p class="portal-device-empty">Westy isn't staying signed in on any computer<?= $staff ? ' for this client' : '' ?>.</p>
  <?php else: ?>
    <section class="portal-device-links portal-westy-computers" aria-label="Computers">
      <?php foreach ($computers as $computer): ?>
      <article>
        <div class="portal-device-details">
          <div>
            <strong><?= portal_h($computer['name']) ?></strong>
            <?php if ($computer['current']): ?><span class="portal-device-state is-online">This computer</span><?php endif; ?>
            <div>Signed in <?= portal_h(portal_format_utc($computer['created_at'])) ?></div>
            <div><?= $computer['last_used_at'] === null ? 'Not opened since' : 'Last opened ' . portal_h(portal_format_utc($computer['last_used_at'])) ?></div>
            <div>Stays signed in until <?= portal_h(portal_format_utc($computer['expires_at'])) ?></div>
            <?php if (portal_desktop_remembered_renews()):
                $limit = portal_desktop_remembered_limit($computer['created_at'], $staff);
                if (!portal_desktop_remembered_can_move(strtotime($computer['expires_at'] . ' UTC'), $limit, $staff)): ?>
              <div>Westy will ask for a sign-in then.</div>
            <?php else: ?>
              <div>Each time Westy starts there, this moves later, up to <?= portal_h(portal_format_utc(gmdate('Y-m-d H:i:s', $limit))) ?>.</div>
            <?php endif; endif; ?>
          </div>
        </div>
        <?php if ($computer['current']): ?>
          <button class="btn-link" type="submit" form="portal-account-logout" aria-label="Sign out of Westy on <?= portal_h($computer['name']) ?>">Sign out</button>
        <?php else: ?>
          <form method="post" action="<?= portal_h(PORTAL_WESTY_COMPUTERS_PATH) ?>">
            <input type="hidden" name="csrf" value="<?= portal_h(portal_csrf_token()) ?>">
            <input type="hidden" name="reference" value="<?= portal_h($computer['reference']) ?>">
            <button class="btn-link" type="submit" aria-label="Sign out of Westy on <?= portal_h($computer['name']) ?>">Sign out</button>
          </form>
        <?php endif; ?>
      </article>
      <?php endforeach; ?>
    </section>
  <?php endif; ?>
  <p>Macs, and computers where you didn't choose to stay signed in, aren't listed.</p>
  <?php if ($computers): ?>
  <p>If you don't recognize a computer, also change your password in <a href="<?= portal_h(portal_issuer_origin()) ?>/settings.php">My settings</a>.</p>
  <?php endif; ?>
</main>
<?php
    portal_page_end();
} catch (Throwable) {
    portal_render_error(503, 'Where Westy is signed in', 'We could not load your computers. Try again.');
}
