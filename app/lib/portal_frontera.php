<?php
declare(strict_types=1);

const PORTAL_FRONTERA_WFH_ROLES = ['client_owner', 'client_admin', 'client_staff'];
const PORTAL_FRONTERA_WFH_CHOICES = 'portal_frontera_wfh_choices';
const PORTAL_FRONTERA_WFH_CHOICE_LIMIT = 64;
const PORTAL_FRONTERA_WFH_CHOICE_SECONDS = 120;
const PORTAL_FRONTERA_WFH_CONNECT_CHOICES = 'portal_frontera_wfh_connect_choices';
const PORTAL_FRONTERA_WFH_CONNECT_CHOICE_LIMIT = 256;
const PORTAL_FRONTERA_WFH_SESSION_PATH = '/portal/frontera.php';
const PORTAL_FRONTERA_WFH_SESSION_ACTIONS = ['wfh_connect', 'wfh_progress', 'wfh_viewer', 'wfh_stop'];

function portal_frontera_wfh_enabled(): bool
{
    $config = cfg('portal_devices', []);
    return is_array($config)
        && ($config['enabled'] ?? null) === true
        && ($config['wfh_preview_enabled'] ?? null) === true;
}

function portal_frontera_wfh_sessions_enabled(): bool
{
    return portal_frontera_wfh_enabled() && (cfg('portal_devices', [])['wfh_sessions_enabled'] ?? null) === true;
}

function portal_frontera_wfh_can_list(array $context): bool
{
    $identity = $context['identity'] ?? null;
    // A provider principal can have a customer role through automatic access.
    if (!is_array($identity) || !in_array($identity['role'] ?? null, PORTAL_FRONTERA_WFH_ROLES, true)) {
        return false;
    }
    return !array_key_exists('customer_access', $identity)
        || (portal_access_shape($identity['customer_access'], $identity)
            && in_array(portal_customer_role($identity), PORTAL_FRONTERA_WFH_ROLES, true));
}

function portal_frontera_wfh_reference(mixed $value): bool
{
    return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1 && $value !== str_repeat('0', 64);
}

function portal_frontera_wfh_token(mixed $value): bool
{
    return is_string($value) && preg_match('/\A[a-f0-9]{32}\z/', $value) === 1 && $value !== str_repeat('0', 32);
}

function portal_frontera_wfh_credential(mixed $value, int $size): bool
{
    if (!is_string($value) || strlen($value) !== intdiv($size * 8 + 5, 6)
        || preg_match('/\A[A-Za-z0-9_-]+\z/', $value) !== 1) {
        return false;
    }
    $decoded = base64_decode(strtr($value, '-_', '+/'), true);
    return is_string($decoded) && strlen($decoded) === $size && $decoded !== str_repeat("\0", $size)
        && $value === rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=');
}

function portal_frontera_wfh_session_result(string $action, array $response): array
{
    $result = get_object_vars(portal_frontera_wfh_reply($response));
    $state = $result['state'] ?? null;
    $valid = match ($action) {
        'wfh_connect' => portal_devices_keys($result, ['state', 'attempt']) && $state === 'pending'
            && portal_frontera_wfh_token($result['attempt']),
        'wfh_progress' => portal_devices_keys($result, ['state']) && in_array($state, ['pending', 'authorized'], true),
        'wfh_viewer' => portal_devices_keys($result, ['state', 'session', 'viewer_key']) && $state === 'authorized'
            && portal_frontera_wfh_credential($result['session'], 16) && portal_frontera_wfh_credential($result['viewer_key'], 32),
        'wfh_stop' => portal_devices_keys($result, ['state']) && in_array($state, ['stopped', 'stop_confirmed', 'stop_unconfirmed'], true),
        default => false,
    };
    if (!$valid) {
        throw new PortalDevicesException('service_unavailable');
    }
    return $result;
}

/** PHP accepts duplicate object members. Compare decoded names within each object. */
function portal_frontera_wfh_json_object(string $body, int $depth): ?stdClass
{
    try {
        $data = json_decode($body, false, $depth, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }
    $tokens = <<<'REGEX'
        ~("(?:[^"\\]++|\\.)*+")[\x20\x09\x0a\x0d]*(:)?|[{}]~s
        REGEX;
    if (!$data instanceof stdClass || preg_match_all($tokens, $body, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === false) {
        return null;
    }
    $objects = [];
    foreach ($matches as [$match, $quoted, $colon]) {
        if ($match === '{') {
            $objects[] = [];
        } elseif ($match === '}') {
            array_pop($objects);
        } elseif ($colon === ':') {
            $object = count($objects) - 1;
            $name = json_decode($quoted, true, 2, JSON_THROW_ON_ERROR);
            if (isset($objects[$object][$name])) {
                return null;
            }
            $objects[$object][$name] = true;
        }
    }
    return $data;
}

function portal_frontera_wfh_reply(array $response): stdClass
{
    if (($response['status'] ?? null) !== 200 || !is_string($response['body'] ?? null)) {
        throw new PortalDevicesException('service_unavailable');
    }
    $data = portal_frontera_wfh_json_object($response['body'], 16);
    if ($data === null || !portal_devices_keys(get_object_vars($data), ['contract', 'ok', 'result'])
        || $data->ok !== true || $data->contract !== PORTAL_DEVICES_CONTEXT || !$data->result instanceof stdClass) {
        throw new PortalDevicesException('service_unavailable');
    }
    return $data->result;
}

function portal_frontera_wfh_label(mixed $value): string
{
    if (!is_string($value) || mb_strlen($value, 'UTF-8') > 128
        || preg_match('/[\p{C}\p{Zl}\p{Zp}]|[a-f0-9]{64}/iu', $value) !== 0) {
        throw new PortalDevicesException('service_unavailable');
    }
    $label = preg_replace('/\A\p{Zs}+|\p{Zs}+\z/u', '', $value);
    if (!is_string($label) || $label === '') {
        throw new PortalDevicesException('service_unavailable');
    }
    return $label;
}

/** Validated wire items stay on the server. The renderer receives only portal choices and labels. */
function portal_frontera_wfh_result(array $response): array
{
    $result = portal_frontera_wfh_reply($response);
    if (!portal_devices_keys(get_object_vars($result), ['items']) || !is_array($result->items)
        || count($result->items) > PORTAL_FRONTERA_WFH_CHOICE_LIMIT) {
        throw new PortalDevicesException('service_unavailable');
    }
    $items = [];
    $seen = [];
    foreach ($result->items as $item) {
        if (!$item instanceof stdClass || !portal_devices_keys(get_object_vars($item), ['reference', 'label'])
            || !portal_frontera_wfh_reference($item->reference) || isset($seen[$item->reference])) {
            throw new PortalDevicesException('service_unavailable');
        }
        $seen[$item->reference] = true;
        $items[] = ['reference' => $item->reference, 'label' => portal_frontera_wfh_label($item->label)];
    }
    return ['items' => $items];
}

function portal_frontera_wfh_checked_result(array $response): array
{
    $result = portal_frontera_wfh_reply($response);
    if (!portal_devices_keys(get_object_vars($result), ['state', 'label']) || $result->state !== 'eligible') {
        throw new PortalDevicesException('service_unavailable');
    }
    return ['state' => 'eligible', 'label' => portal_frontera_wfh_label($result->label)];
}

function portal_frontera_wfh_choice_context(?array $context): ?string
{
    if ($context === null || session_status() !== PHP_SESSION_ACTIVE
        || !portal_frontera_wfh_enabled() || !portal_frontera_wfh_can_list($context)) {
        return null;
    }
    return hash('sha256', serialize([session_id(), $context['identity'], $context['binding']]));
}

function portal_frontera_wfh_clear_stale_choices(?string $context, int $now): void
{
    $stored = $_SESSION[PORTAL_FRONTERA_WFH_CHOICES] ?? null;
    if ($context === null || ($stored['context'] ?? null) !== $context || ($stored['expires_at'] ?? 0) <= $now
        || !is_array($stored['digests'] ?? null)) {
        unset($_SESSION[PORTAL_FRONTERA_WFH_CHOICES]);
    }
}

/** Compare names as they appear on the page, including collapsed spaces. */
function portal_frontera_wfh_group_items(array $items): array
{
    $groups = [];
    foreach ($items as $item) {
        $name = preg_replace('/\p{Zs}+/u', ' ', mb_strtolower($item['label'], 'UTF-8'));
        $groups[$name][] = $item;
    }
    return $groups;
}

function portal_frontera_wfh_choice_digest(string $context, string $scope, array $item): string
{
    return hash('sha256', "portal-frontera-wfh-choice-v1\0" . serialize([$context, $scope, $item['reference'], $item['label']]));
}

/** Keep the service references out of the session and the view. */
function portal_frontera_wfh_offer_choices(string $context, array $result, int $now, bool $connect = false): array
{
    unset($_SESSION[PORTAL_FRONTERA_WFH_CHOICES]);
    $prior = $connect ? ($_SESSION[PORTAL_FRONTERA_WFH_CONNECT_CHOICES] ?? []) : [];
    $scope = $result['scope'];
    $view = [];
    $digests = [];
    foreach (portal_frontera_wfh_group_items($result['items']) as $group) {
        $item = $group[0];
        $choice = null;
        if (count($group) === 1) {
            do {
                $choice = bin2hex(random_bytes(16));
            } while (!portal_frontera_wfh_token($choice) || isset($digests[$choice]) || isset($prior[$choice]));
            $digests[$choice] = portal_frontera_wfh_choice_digest($context, $scope, $item);
        }
        $view[] = ['label' => $item['label'], 'choice' => $choice];
    }
    if ($connect) {
        // A second tab can choose from its own page. A new list invalidates offers for removed or changed choices.
        $current = array_fill_keys($digests, true);
        $offers = array_filter($prior, static fn(array $offer): bool => $offer['context'] === $context
            && $offer['scope'] === $scope && $offer['expires_at'] > $now && isset($current[$offer['digest']]));
        foreach ($digests as $choice => $digest) {
            $offers[$choice] = ['context' => $context, 'scope' => $scope, 'digest' => $digest,
                'expires_at' => $now + PORTAL_FRONTERA_WFH_CHOICE_SECONDS];
        }
        $_SESSION[PORTAL_FRONTERA_WFH_CONNECT_CHOICES] = array_slice($offers, -PORTAL_FRONTERA_WFH_CONNECT_CHOICE_LIMIT, null, true);
    } elseif ($digests !== []) {
        $_SESSION[PORTAL_FRONTERA_WFH_CHOICES] = [
            'context' => $context, 'scope' => $scope, 'expires_at' => $now + PORTAL_FRONTERA_WFH_CHOICE_SECONDS,
            'digests' => $digests,
        ];
    }
    return $view;
}

function portal_frontera_wfh_match_choice(string $context, string $scope, string $digest, array $items): array
{
    $matches = [];
    foreach (portal_frontera_wfh_group_items($items) as $group) {
        $item = $group[0];
        if (count($group) === 1 && hash_equals($digest, portal_frontera_wfh_choice_digest($context, $scope, $item))) {
            $matches[] = $item;
        }
    }
    if (count($matches) !== 1) {
        throw new PortalDevicesException('device_unavailable', 404);
    }
    return $matches[0];
}

/** Consume the selected offer while the signed-in PHP session still holds its lock. */
function portal_frontera_wfh_submit(
    PDO $pdo,
    array $context,
    array $post,
    ?callable $transport = null,
    ?callable $accessTransport = null,
): string {
    if (!portal_csrf_valid($post['csrf'] ?? null)) {
        throw new PortalDevicesException('sign_in', 403);
    }
    $current = portal_frontera_wfh_choice_context($context);
    portal_frontera_wfh_clear_stale_choices($current, time());
    if ($current === null || !portal_devices_keys($post, ['csrf', 'action', 'choice']) || $post['action'] !== 'wfh_check'
        || !portal_frontera_wfh_token($post['choice'])
        || !is_string($_SESSION[PORTAL_FRONTERA_WFH_CHOICES]['digests'][$post['choice']] ?? null)) {
        throw new PortalDevicesException('device_unavailable', 404);
    }
    $digest = $_SESSION[PORTAL_FRONTERA_WFH_CHOICES]['digests'][$post['choice']];
    $scope = $_SESSION[PORTAL_FRONTERA_WFH_CHOICES]['scope'];
    unset($_SESSION[PORTAL_FRONTERA_WFH_CHOICES]['digests'][$post['choice']]);

    $list = portal_devices_request($pdo, $context, 'wfh_devices', [], $transport, $accessTransport, $scope);
    $item = portal_frontera_wfh_match_choice($current, $scope, $digest, $list['items']);
    $result = portal_devices_request($pdo, $context, 'wfh_check', ['reference' => $item['reference']], $transport, $accessTransport, $scope);
    if ($result['label'] !== $item['label']) {
        throw new PortalDevicesException('device_unavailable', 404);
    }
    return $result['label'];
}
