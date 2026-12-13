<?php
declare(strict_types=1);
require_once __DIR__ . '/portal_auth.php';
require_once __DIR__ . '/portal_devices.php';

const PORTAL_FRONTERA_WFH_SESSIONS = 'portal_frontera_wfh_sessions';
const PORTAL_FRONTERA_WFH_SESSION_LIMIT = 4;
const PORTAL_FRONTERA_WFH_SESSION_SECONDS = 1800;
const PORTAL_FRONTERA_WFH_IDLE_SECONDS = 30;

function portal_frontera_wfh_session_context(?array $context): string
{
    $key = portal_frontera_wfh_choice_context($context);
    if ($key === null) {
        throw new PortalDevicesException('sign_in', 401);
    }
    if (!portal_frontera_wfh_sessions_enabled()) {
        throw new PortalDevicesException('service_unavailable');
    }
    return $key;
}

function portal_frontera_wfh_launches(string $context, int $now): array
{
    $launches = array_filter($_SESSION[PORTAL_FRONTERA_WFH_SESSIONS] ?? [],
        static fn(array $launch): bool => $launch['context'] === $context && $launch['expires_at'] > $now
            && ($launch['state'] === 'ready' ? $launch['start_before'] > $now
                : $launch['last_seen'] + PORTAL_FRONTERA_WFH_IDLE_SECONDS > $now));
    $_SESSION[PORTAL_FRONTERA_WFH_SESSIONS] = $launches;
    return $launches;
}

function portal_frontera_wfh_current_launch_context(array $launch, callable $authenticate): array
{
    $context = $authenticate();
    if (portal_frontera_wfh_session_context($context) !== $launch['context']) {
        throw new PortalDevicesException('sign_in', 401);
    }
    if ($launch['expires_at'] <= time()) {
        throw new PortalDevicesException('device_unavailable', 404);
    }
    return $context;
}

/** The device client checks the current signed scope on both sides of the call. */
function portal_frontera_wfh_launch_request(
    PDO $pdo,
    array $launch,
    callable $authenticate,
    string $action,
    array $input,
    ?callable $transport,
    ?callable $accessTransport,
): array {
    $context = portal_frontera_wfh_current_launch_context($launch, $authenticate);
    try {
        return portal_devices_request($pdo, $context, $action, $input, $transport, $accessTransport, $launch['scope']);
    } finally {
        portal_frontera_wfh_current_launch_context($launch, $authenticate);
    }
}

/** Consume one choice and reserve a local launch before the browser contacts the broker. */
function portal_frontera_wfh_prepare_launch(
    PDO $pdo,
    array $context,
    array $form,
    callable $authenticate,
    ?callable $transport = null,
    ?callable $accessTransport = null,
): array {
    if (!portal_csrf_valid($form['csrf'] ?? null)) {
        throw new PortalDevicesException('sign_in', 403);
    }
    $key = portal_frontera_wfh_session_context($context);
    if (!portal_devices_keys($form, ['action', 'choice', 'csrf']) || $form['action'] !== 'wfh_connect'
        || !portal_frontera_wfh_token($form['choice'])) {
        throw new PortalDevicesException('invalid_request', 400);
    }
    $choice = $form['choice'];
    $offer = $_SESSION[PORTAL_FRONTERA_WFH_CONNECT_CHOICES][$choice] ?? null;
    unset($_SESSION[PORTAL_FRONTERA_WFH_CONNECT_CHOICES][$choice]);
    if ($offer === null || $offer['context'] !== $key || $offer['expires_at'] <= time()) {
        throw new PortalDevicesException('device_unavailable', 404);
    }
    $launches = portal_frontera_wfh_launches($key, time());
    if (count($launches) >= PORTAL_FRONTERA_WFH_SESSION_LIMIT) {
        throw new PortalDevicesException('rate_limited', 429);
    }

    $list = portal_frontera_wfh_launch_request($pdo, $offer, $authenticate, 'wfh_devices', [], $transport, $accessTransport);
    $item = portal_frontera_wfh_match_choice($key, $offer['scope'], $offer['digest'], $list['items']);
    $now = time();
    do {
        $handle = bin2hex(random_bytes(16));
    } while (!portal_frontera_wfh_token($handle) || isset($launches[$handle]));
    $_SESSION[PORTAL_FRONTERA_WFH_SESSIONS][$handle] = array_replace($offer, [
        'expires_at' => $now + PORTAL_FRONTERA_WFH_SESSION_SECONDS,
        'start_before' => $offer['expires_at'],
        'state' => 'ready',
        'attempt' => null,
        'last_seen' => $now,
    ]);
    return ['handle' => $handle, 'label' => $item['label']];
}

/** The portal session lock serializes connect, the one-use viewer claim, and stop. */
function portal_frontera_wfh_launch_action(
    PDO $pdo,
    array $context,
    string $action,
    string $handle,
    callable $authenticate,
    ?callable $transport = null,
    ?callable $accessTransport = null,
): array {
    $key = portal_frontera_wfh_session_context($context);
    $launch = portal_frontera_wfh_launches($key, time())[$handle] ?? null;
    $state = $launch['state'] ?? null;
    $allowed = match ($action) {
        'wfh_connect' => $state === 'ready',
        'wfh_progress' => in_array($state, ['pending', 'authorized', 'claimed'], true),
        'wfh_viewer' => $state === 'authorized',
        'wfh_stop' => $launch !== null,
        default => false,
    };
    if (!$allowed) {
        throw new PortalDevicesException('device_unavailable', 404);
    }
    if ($action === 'wfh_stop') {
        unset($_SESSION[PORTAL_FRONTERA_WFH_SESSIONS][$handle]);
        if ($launch['attempt'] === null) {
            return ['state' => in_array($state, ['ready', 'cancelled'], true) ? 'cancelled' : 'stop_unconfirmed'];
        }
    }

    try {
        $list = portal_frontera_wfh_launch_request($pdo, $launch, $authenticate, 'wfh_devices', [], $transport, $accessTransport);
        $item = portal_frontera_wfh_match_choice($key, $launch['scope'], $launch['digest'], $list['items']);
        $input = ['reference' => $item['reference']];
        if ($action === 'wfh_connect') {
            if ($launch['start_before'] <= time()) {
                throw new PortalDevicesException('device_unavailable', 404);
            }
            $_SESSION[PORTAL_FRONTERA_WFH_SESSIONS][$handle]['state'] = 'starting';
        } else {
            $input['attempt'] = $launch['attempt'];
        }
        if ($action === 'wfh_viewer') {
            $_SESSION[PORTAL_FRONTERA_WFH_SESSIONS][$handle]['state'] = 'claimed';
        }
        $result = portal_frontera_wfh_launch_request($pdo, $launch, $authenticate, $action, $input, $transport, $accessTransport);
        if ($action !== 'wfh_stop') {
            $_SESSION[PORTAL_FRONTERA_WFH_SESSIONS][$handle]['last_seen'] = time();
        }
        if ($action === 'wfh_connect') {
            $_SESSION[PORTAL_FRONTERA_WFH_SESSIONS][$handle]['attempt'] = $result['attempt'];
            $_SESSION[PORTAL_FRONTERA_WFH_SESSIONS][$handle]['state'] = 'pending';
            return ['state' => 'pending'];
        }
        if ($action === 'wfh_progress' && $state !== 'claimed') {
            if ($state === 'authorized' && $result['state'] !== 'authorized') {
                throw new PortalDevicesException('service_unavailable');
            }
            $_SESSION[PORTAL_FRONTERA_WFH_SESSIONS][$handle]['state'] = $result['state'];
        } elseif ($action === 'wfh_progress' && $result['state'] !== 'authorized') {
            throw new PortalDevicesException('service_unavailable');
        }
        return $result;
    } catch (Throwable $error) {
        $current = $_SESSION[PORTAL_FRONTERA_WFH_SESSIONS][$handle]['state'] ?? null;
        if ($current !== null) {
            $_SESSION[PORTAL_FRONTERA_WFH_SESSIONS][$handle]['state'] = $current === 'ready' ? 'cancelled' : 'failed';
        }
        throw $error;
    }
}
