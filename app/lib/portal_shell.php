<?php
declare(strict_types=1);
require_once __DIR__.'/portal_access.php';
require_once __DIR__.'/portal_desktop_remembered.php';
require_once __DIR__.'/portal_companion_page.php';
require_once __DIR__.'/portal_guide.php';
require_once __DIR__.'/settings_context.php';
require_once __DIR__.'/portal_desktop_controls.php';
require_once __DIR__.'/tenant_branding.php';

const PORTAL_WESTY_COMPUTERS_PATH = '/portal/westy-computers.php';

function portal_direct_customer_browser(array $context): bool
{
    return !isset($context['identity']['customer_access']) && !portal_companion_page();
}

function portal_employee_workspace_default(array $context): bool
{
    return portal_direct_customer_browser($context) && portal_customer_role($context['identity']) === 'client_staff';
}

function portal_branding(?array $context = null): array
{
    $companion = portal_companion_page();
    $brand = $companion
        ? ['name'=>'Westy Companion', 'home'=>'Westy home', 'alt'=>'Westy Companion — 8 West IT',
            'logo'=>'/assets/brand/westy-companion/westy-horizontal-logo-v1.png', 'width'=>2172, 'height'=>724,
            'favicon'=>'/assets/brand/westy-companion/westy-1.png', 'favicon_type'=>'image/png',
            'avatar'=>'/assets/brand/westy-companion/westy-1.png']
        : ['name'=>'Safeharbor', 'home'=>'Safeharbor home', 'alt'=>'8 West IT with Westy',
            'logo'=>'/assets/brand/8-west-it-westy.png', 'width'=>2172, 'height'=>724,
            'favicon'=>'/assets/brand/favicon.svg', 'favicon_type'=>'image/svg+xml',
            'avatar'=>'/assets/img/westy-avatar.png'];
    $config = function_exists('cfg') ? cfg('tenant_branding', []) : [];
    if (safeharbor_tenant_brand_provider($context) !== null && is_array($config)
        && tenant_brand_hex($config['service_secret'] ?? null)) {
        $brand['logo'] = '/portal/tenant-brand-logo.php?surface=' . ($companion ? 'companion' : 'safeharbor');
        $brand['alt'] = 'Company logo';
    }
    return $brand;
}

/** File contents, not mtime or a hand-maintained number, invalidate cached assets. */
function portal_asset_version(string $path):string
{
    $hash=hash_file('sha256',$path);
    if($hash===false)throw new RuntimeException('Portal asset unavailable');
    return substr($hash,0,20);
}

function portal_icon(string $name): string
{
    $paths = [
        'home' => '<path d="m3 10 9-7 9 7v10H3z"/><path d="M9 20v-7h6v7"/>',
        'device' => '<rect x="3" y="3" width="18" height="13" rx="2"/><path d="M8 21h8M12 16v5"/>',
        'requests' => '<path d="M5 3h11l3 3v15H5z"/><path d="M9 9h6M9 13h6M9 17h4"/>',
        'guide' => '<path d="M12 5v16M3 3c4 0 6 0 9 2 3-2 5-2 9-2v16c-4 0-6 0-9 2-3-2-5-2-9-2z"/>',
        'chat' => '<path d="M21 11a8 8 0 0 1-8 8H7l-4 3v-7a8 8 0 1 1 18-4Z"/>',
        'arrow' => '<path d="M4 12h16m-6-6 6 6-6 6"/>',
        'back' => '<path d="m15 18-6-6 6-6"/>',
        'edit' => '<path d="m15 4 5 5M3 21l5-1L21 7l-5-5L3 15z"/>',
        'alert' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v6m0 3v1"/>',
        'check' => '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
        'close' => '<path d="m6 6 12 12M6 18 18 6"/>',
        'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'person' => '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-6 8-6s8 2 8 6"/>',
    ];
    return '<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">' . ($paths[$name] ?? $paths['requests']) . '</svg>';
}

function portal_desktop_remembered_line(bool $staff = false): ?string
{
    $expires = $_SESSION['desktop_remembered']['expires_at'] ?? null;
    if (!is_int($expires) || !isset($_SESSION['desktop_companion_session'])) return null;
    $limit = $_SESSION['desktop_remembered']['limit'] ?? null;
    if (portal_desktop_remembered_renews() && ($limit === null || portal_desktop_remembered_can_move($expires, $limit, $staff))) {
        return 'Westy stays signed in on this computer.';
    }
    $days = portal_desktop_remembered_days($expires);
    return 'This computer stays signed in for '.$days.' more '.($days === 1 ? 'day' : 'days').'.';
}

function portal_shell_start(array $context): void
{
    $identity = $context['identity'];
    $remembered = portal_desktop_remembered_line(isset($identity['customer_access']));
    // The controller has freshly checked the selected binding and any CSA membership.
    // ID rediscovers/rechecks its own target; this fixed link carries no authority.
    $clientAdmin = portal_client_admin($identity);
    $direct = portal_direct_customer_browser($context);
    $employeeHome = portal_employee_workspace_default($context);
    $client = trim((string)($context['binding']['client_name'] ?? '')) ?: 'Your account';
    $workspace=($context['workspace']??false)===true;
    $brand = portal_branding($context);
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/portal/', PHP_URL_PATH);
    if(in_array($path, ['/portal/device_help.php', '/portal/mobile.php', '/portal/security.php'], true))$path='/portal/devices.php';
    if($path === '/portal/index.php')$path='/portal/';
    $westyUrl = $employeeHome ? '/portal/' : '/portal/?view=westy';
    if ($workspace) $path = $westyUrl;
    if ($direct && in_array($path, ['/portal/new.php', '/portal/ticket.php', '/portal/reports.php'], true)) $path = '/portal/requests.php';
    $nav = $employeeHome ? [] : [['/portal/', 'Home', 'home']];
    $nav[] = [$westyUrl, 'Westy', 'chat'];
    $nav[] = ['/portal/devices.php', 'Your devices', 'device'];
    $nav[] = ['/portal/requests.php', $direct ? 'Support Requests' : 'Support requests', 'requests'];
    if (!$direct && $clientAdmin) $nav[] = ['/portal/reports.php', 'Service summaries', 'requests'];
    ?>
<a class="portal-skip" href="#portal-content">Skip to content</a>
<header class="portal-top"><a href="/portal/" aria-label="<?= portal_h($brand['home']) ?>"><img src="<?= portal_h($brand['logo']) ?>" width="<?= $brand['width'] ?>" height="<?= $brand['height'] ?>" alt="<?= portal_h($brand['alt']) ?>"></a><span>8 West IT</span><button type="button" class="portal-icon-button portal-menu" aria-label="Toggle navigation" aria-expanded="false" aria-controls="portal-nav"><?= portal_icon('menu') ?></button><?php if($workspace): ?><div class="portal-workspace-title"><strong>Westy</strong><span>Private conversation</span></div><button type="button" class="portal-icon-button portal-mobile-new" data-chat-new aria-label="New chat"><?= portal_icon('edit') ?></button><?php endif; ?></header>
<aside class="portal-sidebar" id="portal-nav"><?php if($workspace): ?><a class="portal-workspace-brand" href="/portal/" aria-label="<?= portal_h($brand['home']) ?>"><img src="<?= portal_h($brand['logo']) ?>" width="<?= $brand['width'] ?>" height="<?= $brand['height'] ?>" alt="<?= portal_h($brand['alt']) ?>"></a><button class="portal-new-chat" type="button" data-chat-new><?= portal_icon('edit') ?>New chat</button><?php else: ?><p class="portal-business"><?= portal_h($client) ?></p><?php endif; ?>
<nav aria-label="Customer portal">
<?php foreach ($nav as [$url, $label, $icon]): ?>
<a href="<?= portal_h($url) ?>"<?= $path === $url ? ' aria-current="page"' : '' ?>><?= portal_icon($icon) ?><span><?= portal_h($label) ?></span></a>
<?php endforeach; ?>
</nav><?php if($workspace): ?><section class="portal-chat-history" aria-label="Recent chats"><h2>Recent chats</h2><div id="portal-chat-history"></div></section><?php endif; ?>
<section class="portal-account" aria-labelledby="portal-account-heading">
  <h2 id="portal-account-heading">Account</h2>
  <div class="portal-account-identity"><strong><?= portal_h($identity['display_name']) ?></strong><?php if ($remembered !== null): ?><span><?= portal_h($remembered) ?></span><?php endif; ?><span><?= portal_h(portal_role_label(portal_customer_role($identity))) ?></span><span>Selected client: <?= portal_h($client) ?></span></div>
  <?php if(isset($identity['customer_access']) && !isset($_SESSION['desktop_companion_session'])): ?><a class="portal-account-action" href="/portal/clients.php" aria-label="Switch client"><strong>Switch client</strong><span>Choose who to use Westy for</span></a><?php endif; ?>
  <a class="portal-account-action" href="https://id.8westit.com/settings.php" aria-label="My settings"><strong>My settings</strong><span>Your preferences · 8 West ID</span></a>
  <?php if (!array_key_exists('customer_access', $identity)
      || (portal_desktop_remembered_staff_enabled() && portal_access_shape($identity['customer_access'], $identity))): ?>
  <a class="portal-account-action" href="<?= portal_h(PORTAL_WESTY_COMPUTERS_PATH) ?>"<?= $path === PORTAL_WESTY_COMPUTERS_PATH ? ' aria-current="page"' : '' ?>><strong>Where Westy is signed in</strong></a>
  <?php endif; ?>
  <?php if ($clientAdmin): ?>
  <a class="portal-account-action" href="<?= portal_h(safeharbor_settings_panel_url('client_admin')) ?>" aria-label="Client Admin"><strong>Client Admin</strong><span>Client settings · 8 West ID</span></a>
  <a class="portal-account-action" href="https://id.8westit.com/customer-billing.php" aria-label="Plan and billing"><strong>Plan and billing</strong><span>Client billing · 8 West ID</span></a>
  <?php endif; ?>
  <div class="portal-account-help"><a class="portal-account-action" href="/portal/guide.php">Portal guide</a>
  <?php if (!$direct): ?><a class="portal-account-action" href="/portal/guide.php#contact">Contact support</a><?php endif; ?></div>
  <form method="post" action="/portal/logout.php" id="portal-account-logout">
    <?php $logoutCsrf = portal_csrf_token(); ?>
    <input type="hidden" name="csrf" value="<?= portal_h($logoutCsrf) ?>">
    <?php if (isset($_SESSION['desktop_companion_session'])): ?>
      <input type="hidden" name="window" value="companion">
      <?php
      $cookie = $_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE] ?? null;
      if (portal_desktop_remembered_hex($cookie)): ?>
        <input type="hidden" name="saved_logout" value="<?= portal_h(portal_desktop_remembered_logout_proof($logoutCsrf, $cookie)) ?>">
      <?php endif; ?>
    <?php endif; ?>
    <button type="submit" class="portal-account-action portal-account-signout"><?= $remembered === null ? 'Sign out' : 'Sign out of this computer' ?></button>
  </form>
</section></aside>
<div class="portal-content" id="portal-content" tabindex="-1">
<?php
}

/** One chat trigger; device pages place it in their normal header flow. */
function portal_westy_button(): void
{
    ?>
<button id="portal-chat-bubble" type="button" aria-expanded="false" aria-controls="portal-chat-panel"><img src="<?= portal_h(portal_branding()['avatar']) ?>" alt="" width="36" height="36"><strong>Westy</strong><span>Continue chat</span><?= portal_icon('arrow') ?></button>
    <?php
}

function portal_westy_widget(array $context): void
{
    $canWrite = portal_role_can_write_tickets(portal_customer_role($context['identity']));
    $brand = portal_branding();
    ?>
<div id="portal-chat-root" data-csrf="<?= portal_h(portal_csrf_token()) ?>" data-workspace="<?= !empty($context['workspace'])?'1':'0' ?>" data-can-write="<?= $canWrite ? '1' : '0' ?>" data-avatar="<?= portal_h($brand['avatar']) ?>"
     data-help-labels="<?= portal_h(json_encode((object)portal_guide_source_labels($context), JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)) ?>" data-help-id-origin="<?= portal_h(portal_issuer_origin()) ?>">
<?php if (empty($context['workspace']) && ($context['chat_button_placement'] ?? '') !== 'inline') portal_westy_button(); ?>
<section id="portal-chat-panel" class="portal-westy" aria-label="Private conversation with Westy" hidden>
<?php if (!empty($context['workspace']) && ($_SESSION['desktop_remembered_notice'] ?? false) === true && ($line = portal_desktop_remembered_line(isset($context['identity']['customer_access']))) !== null):
    unset($_SESSION['desktop_remembered_notice']); ?>
<div id="desktop-remembered-notice" class="card">
  <span id="desktop-remembered-status" role="status" data-message="Signed in as <?= portal_h($context['identity']['display_name']) ?>. <?= portal_h($line) ?>"></span>
  <button type="submit" form="portal-account-logout" class="btn-link">Sign out of this computer</button>
  <button type="button" id="desktop-remembered-close" class="btn-link">Close</button>
</div>
<script src="/assets/js/desktop-handoff.js?v=<?= portal_asset_version(__DIR__.'/../public/assets/js/desktop-handoff.js') ?>" defer></script>
<?php endif; ?>
<div class="portal-chat-head"><div><strong>Westy</strong><span>Private conversation</span></div><button type="button" class="btn-link" id="portal-chat-new">New chat</button><button type="button" class="portal-icon-button" id="portal-chat-close" aria-label="Close Westy"><?= portal_icon('close') ?></button></div>
<div id="portal-chat-messages" role="log" aria-label="Conversation" aria-live="off"><div id="portal-chat-empty"><img src="<?= portal_h($brand['avatar']) ?>" width="64" height="64" alt=""><h1>What can I help you with?</h1><p>Ask about your computer. We’ll work through it together.</p></div></div>
<button type="button" class="portal-jump" id="portal-chat-jump" hidden>Jump to latest ↓</button>
<div id="portal-chat-draft" hidden></div><p id="portal-chat-status" role="status" aria-live="polite"></p>
<form id="portal-chat-form" class="portal-composer" method="post" action="/portal/westy.php"><label class="sr-only" for="portal-chat-input">Ask Westy about your computer</label><textarea id="portal-chat-input" disabled name="message" rows="2" maxlength="2000" placeholder="Ask Westy about your computer…" required></textarea><div class="portal-composer-foot"><label class="portal-device-choice" for="portal-chat-device"><?= portal_icon('device') ?><span class="sr-only">Computer for this chat</span><select id="portal-chat-device"><option value="">Choose a computer</option></select></label><span class="portal-keyboard-hint">Enter to send · Shift+Enter for a new line</span><button type="button" class="portal-icon-button" id="portal-chat-stop" aria-label="Stop reply" hidden>■</button><button type="submit" class="btn-primary" id="portal-chat-send" disabled aria-label="Send message"><?= portal_icon('arrow') ?></button></div><p id="portal-chat-model" class="portal-chat-model" hidden></p></form>
<?php portal_desktop_controls(); ?>
<div class="portal-chat-foot"><a href="/portal/guide.php#privacy">Private to you</a><?php if (!$canWrite): ?><span>·</span><span>Viewer access · requests are read-only</span><?php elseif (!portal_direct_customer_browser($context)): ?><span>·</span><a href="/portal/new.php">Contact support</a><?php endif; ?></div>
</section></div>
<script src="/assets/js/portal-computer-time.js?v=<?= portal_asset_version(__DIR__.'/../public/assets/js/portal-computer-time.js') ?>" defer></script>
<script src="/assets/js/portal-westy.js?v=<?= portal_asset_version(__DIR__.'/../public/assets/js/portal-westy.js') ?>" defer></script>
<?php
}
