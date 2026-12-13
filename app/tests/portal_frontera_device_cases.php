<?php
/** Synthetic wire, scope and rendering tests included by portal_add_computer_test.php. */
declare(strict_types=1);

function portal_frontera_device_checks(callable $check, array &$settings): void
{
    $reference = str_repeat('8e', 32);
    $otherReference = str_repeat('f9', 32);
    $item = ['reference' => $reference, 'label' => '<Office> café'];
    $reply = static fn(mixed $items): array => ['status' => 200, 'body' => json_encode(
        ['contract' => PORTAL_DEVICES_CONTEXT, 'ok' => true, 'result' => ['items' => $items]], JSON_THROW_ON_ERROR
    )];
    $checked = static fn(array $result): array => ['status' => 200, 'body' => json_encode(
        ['contract' => PORTAL_DEVICES_CONTEXT, 'ok' => true, 'result' => $result], JSON_THROW_ON_ERROR
    )];
    $refuses = static function (callable $read, string $reason = 'service_unavailable', int $status = 503): bool {
        try {
            $read();
            return false;
        } catch (PortalDevicesException $e) {
            return $e->reason === $reason && $e->status === $status;
        }
    };

    $check('WFH accepts plain labels, long words, and spaces at the producer’s truncation point',
        portal_frontera_wfh_result($reply([$item, ['reference' => $otherReference, 'label' => str_repeat('W', 127) . ' ']]))
            === ['items' => [$item, ['reference' => $otherReference, 'label' => str_repeat('W', 127)]]]
        && portal_frontera_wfh_result($reply([array_replace($item, ['label' => str_repeat('W', 128)])]))
            === ['items' => [array_replace($item, ['label' => str_repeat('W', 128)])]]
        && portal_frontera_wfh_result($reply([])) === ['items' => []]);
    foreach ([
        'an empty object pretending to be a list' => (object)[],
        'a numeric-keyed object pretending to be a list' => (object)['0' => $item],
        'an extra item field' => [$item + ['agent_id' => 31]],
        'a duplicate reference' => [$item, $item],
        'a public ID prefixed to the reference' => [array_replace($item, ['reference' => '31:' . $reference])],
        'an all-zero reference' => [array_replace($item, ['reference' => str_repeat('0', 64)])],
        'a label with a directional control' => [array_replace($item, ['label' => "Desk \u{202e} 1"])],
        'a Unicode whitespace-only label' => [array_replace($item, ['label' => "\u{00a0}\u{2003} "])],
        'an overlong label' => [array_replace($item, ['label' => str_repeat('w', 129)])],
        'an oversized choice list' => array_map(static fn(int $i): array => ['reference' => hash('sha256', (string)$i), 'label' => "Desk $i"],
            range(0, PORTAL_FRONTERA_WFH_CHOICE_LIMIT)),
        'another item’s reference embedded in longer text' => [
            array_replace($item, ['label' => 'Desk a' . strtoupper($otherReference) . 'a']),
            ['reference' => $otherReference, 'label' => 'Other desk'],
        ],
    ] as $label => $candidate) {
        $check("WFH refuses $label", $refuses(static fn() => portal_frontera_wfh_result($reply($candidate))));
    }
    $extra = $reply([]);
    $extra['body'] = substr($extra['body'], 0, -1) . ',"enrollment":31}';
    $check('WFH refuses extra envelope fields and untrusted error text',
        $refuses(static fn() => portal_frontera_wfh_result($extra))
        && $refuses(static fn() => portal_frontera_wfh_result(['status' => 403, 'body' => '{"reason":"identity_unavailable"}'])));
    $duplicate = ['status' => 200, 'body' => '{"contract":"safeharbor-customer-devices-v1","ok":true,"result":{"items":[],"it\u0065ms":[]}}'];
    $check('WFH rejects duplicate JSON names including escaped equivalents without rejecting repeated names on different items',
        $refuses(static fn() => portal_frontera_wfh_result($duplicate))
        && portal_frontera_wfh_result($reply([$item, ['reference' => $otherReference, 'label' => 'Desk {"name": "quoted"}']]))['items'][1]['label'] === 'Desk {"name": "quoted"}');
    $grant = ['state' => 'authorized', 'session' => str_repeat('A', 21) . 'Q', 'viewer_key' => str_repeat('A', 42) . 'E'];
    $check('WFH accepts canonical nonzero viewer credentials and rejects noncanonical, zero, and extra fields',
        portal_frontera_wfh_session_result('wfh_viewer', $checked($grant)) === $grant
        && $refuses(static fn() => portal_frontera_wfh_session_result('wfh_viewer', $checked(array_replace($grant, ['session' => str_repeat('A', 21) . 'R']))))
        && $refuses(static fn() => portal_frontera_wfh_session_result('wfh_viewer', $checked(array_replace($grant, ['viewer_key' => str_repeat('A', 43)]))))
        && $refuses(static fn() => portal_frontera_wfh_session_result('wfh_viewer', $checked($grant + ['host_key' => $grant['viewer_key']]))));
    $positive = ['state' => 'eligible', 'label' => $item['label']];
    $check('WFH accepts only the eligibility state and current plain label from a successful check',
        portal_frontera_wfh_checked_result($checked($positive)) === $positive
        && $refuses(static fn() => portal_frontera_wfh_checked_result($checked($positive + ['session' => 'synthetic-unexpected'])))
        && $refuses(static fn() => portal_frontera_wfh_checked_result($checked(['state' => 'connected', 'label' => 'Computer'])))
        && $refuses(static fn() => portal_frontera_wfh_checked_result($checked(['state' => 'eligible', 'label' => 'Desk ' . $reference]))));

    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec(<<<'SQL'
        CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT);
        INSERT INTO tenants VALUES (1, 'preview-provider');
        CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT);
        INSERT INTO clients VALUES (11, 1, 'Example customer');
        CREATE TABLE customer_portal_bindings (
            id INTEGER PRIMARY KEY, identity_tenant_slug TEXT, tenant_id INTEGER, client_id INTEGER, status TEXT,
            prepared_by_user_id INTEGER, prepared_at TEXT, last_changed_by_user_id INTEGER, status_changed_at TEXT, status_reason TEXT
        );
        INSERT INTO customer_portal_bindings (id, identity_tenant_slug, tenant_id, client_id, status)
            VALUES (3, 'example-customer', 1, 11, 'active');
        CREATE TABLE suite_customer_sync_bindings (tenant_id INTEGER, client_id INTEGER, customer_id TEXT, status TEXT);
        INSERT INTO suite_customer_sync_bindings VALUES (1, 11, '00000000-0000-4000-8000-000000000011', 'active');
        SQL
    );
    $customer = '00000000-0000-4000-8000-000000000011';
    $identity = [
        'binding_id' => 3, 'tenant_id' => 1, 'client_id' => 11, 'identity_tenant_slug' => 'example-customer',
        'subject' => 't9u21', 'session_version' => '1.1', 'role' => 'client_staff', 'display_name' => 'Example employee',
    ];
    $context = ['identity' => $identity, 'binding' => ['client_name' => 'Example customer']];
    $secret = str_repeat('a7', 32);
    $saved = $settings['portal_devices'];
    $settings['portal_devices'] = ['enabled' => true, 'endpoint' => PORTAL_DEVICES_ENDPOINT, 'secret' => $secret];
    try {
        $calls = [];
        $transport = static function (string $url, string $body, array $headers) use (&$calls, $reply, $item): array {
            $calls[] = [$url, $body, $headers];
            return $reply([$item]);
        };
        $request = static fn(array $scope = [], array $input = []): array =>
            portal_devices_request($pdo, $scope ?: $context, 'wfh_devices', $input, $transport);
        $check('WFH is disabled by default and requires an exact boolean opt-in', $refuses($request));
        $settings['portal_devices']['wfh_preview_enabled'] = 'true';
        $check('WFH sends nothing for a truthy nonboolean preview setting', $refuses($request) && $calls === []);
        $settings['portal_devices']['wfh_preview_enabled'] = true;
        $check('WFH refuses browser-selected parameters before signing',
            $refuses(static fn() => $request(input: ['reference' => $reference]), 'invalid_request', 400) && $calls === []);
        $viewer = ['identity' => array_replace($identity, ['role' => 'client_viewer'])];
        $staff = ['identity' => array_replace($identity, ['role' => 'msp_tech', 'customer_access' => ['role' => 'client_staff']])];
        $check('WFH does not contact the device service for a viewer or provider staff acting as a customer',
            $refuses(static fn() => $request($viewer), 'role', 403)
            && $refuses(static fn() => $request($staff), 'role', 403) && $calls === []);
        $result = $request();
        [$url, $body, $headers] = $calls[0];
        $wire = json_decode($body, true, 10, JSON_THROW_ON_ERROR);
        $signatureFields = [];
        foreach ($headers as $header) {
            [$name, $value] = explode(': ', $header, 2);
            $signatureFields[$name] = $value;
        }
        $preimage = PORTAL_DEVICES_CONTEXT . "\nPOST\n/api/svc/customer_portal.php\n"
            . $signatureFields['X-Portal-Timestamp'] . "\n" . $signatureFields['X-Portal-Nonce'] . "\n" . hash('sha256', $body);
        $scope = [
            'provider_slug' => 'preview-provider', 'customer_id' => $customer, 'identity_tenant_slug' => 'example-customer',
            'subject' => 't9u21', 'session_version' => '1.1', 'role' => 'client_staff',
        ];
        $check('WFH signs the bound subject and customer with exact empty input and keeps references in the wire items',
            $url === PORTAL_DEVICES_ENDPOINT && $wire === ['action' => 'wfh_devices', 'scope' => $scope, 'input' => []]
            && hash_equals(hash_hmac('sha256', $preimage, $secret), $signatureFields['X-Portal-Signature'])
            && $result === ['items' => [$item], 'scope' => hash('sha256', serialize($scope))]);
        foreach (['client_owner', 'client_admin'] as $role) {
            $check("$role may review their own WFH assignments",
                $request(['identity' => array_replace($identity, ['role' => $role])])['items'] === [$item]
                && json_decode(end($calls)[1], true)['scope']['role'] === $role);
        }

        $selection = [
            'provider_slug' => $scope['provider_slug'], 'customer_id' => $customer,
            'identity_tenant_slug' => $scope['identity_tenant_slug'], 'role' => 'client_staff',
            'access' => ['reference' => str_repeat('a', 32), 'generation' => 2, 'identity_role' => 'client_staff',
                'identity_tenant_slug' => 'employee-home'],
        ];
        $member = ['identity' => array_replace($identity, ['identity_tenant_slug' => 'employee-home', 'customer_access' => $selection])];
        $accessReads = 0;
        $memberAccess = static function () use (&$accessReads, $selection): array {
            $accessReads++;
            return ['status' => 200, 'body' => json_encode(['ok' => true, 'contract' => PORTAL_DEVICES_CONTEXT,
                'result' => ['item' => $selection, 'automatic' => false]], JSON_THROW_ON_ERROR)];
        };
        $check('WFH checks and signs the exact selected customer membership before and after the lookup',
            portal_devices_request($pdo, $member, 'wfh_devices', [], $transport, $memberAccess)['items'] === [$item]
            && $accessReads === 2 && json_decode(end($calls)[1], true)['scope'] === $scope + ['access' => $selection['access']]);

        foreach ([false, true] as $outage) {
            $switchCustomer = static function () use ($pdo, $outage, $reply, $item): array {
                $pdo->exec("UPDATE suite_customer_sync_bindings SET customer_id='00000000-0000-4000-8000-000000000012'");
                if ($outage) throw new PortalDevicesException('service_unavailable');
                return $reply([$item]);
            };
            $check('WFH requires sign-in when the customer scope changes during ' . ($outage ? 'an outage' : 'a successful service read'),
                $refuses(static fn() => portal_devices_request($pdo, $context, 'wfh_devices', [], $switchCustomer), 'sign_in', 401));
            $pdo->prepare('UPDATE suite_customer_sync_bindings SET customer_id=?')->execute([$customer]);
        }

        session_start(['use_cookies' => 0, 'cache_limiter' => '', 'use_strict_mode' => 1, 'save_path' => sys_get_temp_dir()]);
        try {
            $lookupCalls = [];
            $post = static fn(string $choice): array => ['csrf' => portal_csrf_token(), 'action' => 'wfh_check', 'choice' => $choice];
            $other = ['reference' => $otherReference, 'label' => 'Project room'];
            $contextKey = portal_frontera_wfh_choice_context($context);
            $offer = static fn(?int $issued = null, ?array $items = null): array => portal_frontera_wfh_offer_choices(
                $contextKey, ['items' => $items ?? [$item, $other], 'scope' => $result['scope']], $issued ?? time()
            );
            [$first, $second] = $offer();
            $lookupTransport = static function (string $url, string $body, array $headers) use (&$lookupCalls, $reply, $checked, $item, $other, $second): array {
                $stillPending = isset($_SESSION[PORTAL_FRONTERA_WFH_CHOICES]['digests'][$second['choice']]);
                $wire = json_decode($body, true, 10, JSON_THROW_ON_ERROR);
                $lookupCalls[] = [$url, $wire, $headers, $stillPending];
                return $wire['action'] === 'wfh_devices' ? $reply([$other, $item]) : $checked(['state' => 'eligible', 'label' => $other['label']]);
            };
            $submit = static fn(array $form, ?callable $sender = null, ?array $actor = null): string =>
                portal_frontera_wfh_submit($pdo, $actor ?? $context, $form, $sender ?? $lookupTransport);
            $check('WFH selects the exact offered row through a one-use opaque choice and rejects missing CSRF and raw references before signing',
                preg_match('/\A[a-f0-9]{32}\z/', $first['choice']) === 1 && $first['choice'] !== $second['choice']
                && !str_contains(json_encode([$first, $second]), $otherReference)
                && !str_contains(serialize($_SESSION), $reference) && !str_contains(serialize($_SESSION), $otherReference)
                && $refuses(static fn() => $submit(['action' => 'wfh_check', 'choice' => $second['choice']]), 'sign_in', 403)
                && $refuses(static fn() => $submit($post($second['choice']) + ['reference' => $reference]), 'device_unavailable', 404)
                && $refuses(static fn() => $submit($post($reference)), 'device_unavailable', 404)
                && $refuses(static fn() => $submit($post(str_repeat('d', 32))), 'device_unavailable', 404)
                && $lookupCalls === []);
            $check('WFH consumes before service contact, reloads the list and signs only the freshly matched reference even if the list order changes',
                $submit($post($second['choice'])) === $other['label']
                && $refuses(static fn() => $submit($post($second['choice'])), 'device_unavailable', 404)
                && count($lookupCalls) === 2
                && $lookupCalls[0][0] === PORTAL_DEVICES_ENDPOINT && $lookupCalls[1][0] === PORTAL_DEVICES_ENDPOINT
                && $lookupCalls[0][1] === ['action' => 'wfh_devices', 'scope' => $scope, 'input' => []]
                && $lookupCalls[1][1] === ['action' => 'wfh_check', 'scope' => $scope, 'input' => ['reference' => $otherReference]]
                && array_filter($lookupCalls[1][2], static fn(string $line): bool => str_starts_with($line, 'X-Portal-Signature: ')) !== []
                && !$lookupCalls[0][3] && !$lookupCalls[1][3]);

            $replyForCheck = static fn(array $response): Closure => static function (string $url, string $body) use ($reply, $item, $response): array {
                return json_decode($body, true, 10, JSON_THROW_ON_ERROR)['action'] === 'wfh_devices' ? $reply([$item]) : $response;
            };
            $renamed = $replyForCheck($checked(['state' => 'eligible', 'label' => 'Renamed since listing']));
            $denied = $replyForCheck(['status' => 404, 'body' => '{"ok":false,"reason":"device_unavailable"}']);
            $check('WFH withholds a different current label and consumes the selection even when denied or renamed',
                $refuses(static fn() => $submit($post($first['choice']), $renamed), 'device_unavailable', 404)
                && $refuses(static fn() => $submit($post($first['choice'])), 'device_unavailable', 404)
                && $refuses(static fn() => $submit($post($offer()[0]['choice']), $denied))
                && count($lookupCalls) === 2);

            foreach ([
                'removed assignment' => [],
                'rotated reference with the same name' => [array_replace($item, ['reference' => $otherReference])],
                'changed name with the same reference' => [array_replace($item, ['label' => 'Renamed since listing'])],
                'newly ambiguous name' => [$item, array_replace($other, ['label' => '<office>  café'])],
            ] as $change => $currentItems) {
                [$prior] = $offer();
                $operations = [];
                $refreshed = static function (string $url, string $body) use (&$operations, $reply, $currentItems): array {
                    $operations[] = json_decode($body, true, 10, JSON_THROW_ON_ERROR)['action'];
                    return $reply($currentItems);
                };
                $check("WFH refuses a $change after the refresh without sending a check",
                    $refuses(static fn() => $submit($post($prior['choice']), $refreshed), 'device_unavailable', 404)
                    && $refuses(static fn() => $submit($post($prior['choice']), $refreshed), 'device_unavailable', 404)
                    && $operations === ['wfh_devices']);
            }

            [$expired] = $offer(time() - PORTAL_FRONTERA_WFH_CHOICE_SECONDS);
            $check('WFH offers expire and cannot be resurrected from a page that no longer has any assigned choices',
                $refuses(static fn() => $submit($post($expired['choice'])), 'device_unavailable', 404)
                && !isset($_SESSION[PORTAL_FRONTERA_WFH_CHOICES])
                && ($old = $offer()[0]['choice']) !== ''
                && $offer(items: []) === []
                && $refuses(static fn() => $submit($post($old)), 'device_unavailable', 404)
                && count($lookupCalls) === 2);
            $check('WFH lists a duplicate name without offering an ambiguous selection',
                $offer(items: [$item, array_replace($other, ['label' => '<office>  café'])]) === [['label' => $item['label'], 'choice' => null]]
                && !isset($_SESSION[PORTAL_FRONTERA_WFH_CHOICES]));

            $changed = [
                'another user' => array_replace($context, ['identity' => array_replace($identity, ['subject' => 't9u22'])]),
                'another suite session version' => array_replace($context, ['identity' => array_replace($identity, ['session_version' => '2.1'])]),
                'another binding' => array_replace($context, ['binding' => ['client_name' => 'Different customer']]),
                'provider staff' => $staff + ['binding' => $context['binding']],
            ];
            foreach ($changed as $change => $candidate) {
                [$old] = $offer();
                $check("WFH clears offers for $change",
                    $refuses(static fn() => $submit($post($old['choice']), actor: $candidate), 'device_unavailable', 404)
                    && !isset($_SESSION[PORTAL_FRONTERA_WFH_CHOICES]) && count($lookupCalls) === 2);
            }
            [$old] = $offer();
            $check('WFH refuses an offer after the local session ID rotates',
                session_regenerate_id(true)
                && $refuses(static fn() => $submit($post($old['choice'])), 'device_unavailable', 404)
                && !isset($_SESSION[PORTAL_FRONTERA_WFH_CHOICES]) && count($lookupCalls) === 2);

            $currentContextKey = portal_frontera_wfh_choice_context($context);
            $makeChoice = static fn(): string => portal_frontera_wfh_offer_choices($currentContextKey, $result, time())[0]['choice'];
            $remap = static fn() => $pdo->exec("UPDATE suite_customer_sync_bindings SET customer_id='00000000-0000-4000-8000-000000000012'");
            $old = $makeChoice();
            $remap();
            $check('WFH never refreshes the list or sends a check using an offer made under a prior signed customer scope',
                $refuses(static fn() => $submit($post($old)), 'sign_in', 401) && count($lookupCalls) === 2);
            $pdo->prepare('UPDATE suite_customer_sync_bindings SET customer_id=?')->execute([$customer]);
            foreach (['wfh_devices', 'wfh_check'] as $changedDuring) {
                $operations = [];
                $changedWhileChecking = static function (string $url, string $body) use (&$operations, $changedDuring, $remap, $reply, $item, $checked, $positive): array {
                    $action = json_decode($body, true, 10, JSON_THROW_ON_ERROR)['action'];
                    $operations[] = $action;
                    if ($action === $changedDuring) $remap();
                    return $action === 'wfh_devices' ? $reply([$item]) : $checked($positive);
                };
                $check("WFH discards a successful $changedDuring reply if the signed scope changed in flight",
                    $refuses(static fn() => $submit($post($makeChoice()), $changedWhileChecking), 'sign_in', 401)
                    && $operations === ($changedDuring === 'wfh_devices' ? ['wfh_devices'] : ['wfh_devices', 'wfh_check']));
                $pdo->prepare('UPDATE suite_customer_sync_bindings SET customer_id=?')->execute([$customer]);
            }
            $old = $makeChoice();
            $settings['portal_devices']['wfh_preview_enabled'] = false;
            $check('Disabling WFH clears outstanding choices and sends no check',
                $refuses(static fn() => $submit($post($old)), 'device_unavailable', 404)
                && !isset($_SESSION[PORTAL_FRONTERA_WFH_CHOICES]) && count($lookupCalls) === 2);
        } finally {
            session_destroy();
        }
    } finally {
        $settings['portal_devices'] = $saved;
    }
}
