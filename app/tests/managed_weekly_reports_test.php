<?php
/** Staff weekly-report switch, hourly worker and CLI against isolated fixtures. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/managed_weekly_reports.php';

$configReads = 0;
function cfg(string $key, mixed $default = null): mixed
{
    global $configReads;
    if ($key !== 'business_reports') return $default;
    $configReads++;
    return ['managed_clients_actors' => null];
}

function weekly_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach ([
    'tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)',
    'clients (tenant_id INTEGER, id INTEGER, name TEXT, PRIMARY KEY(tenant_id,id))',
    'users (id INTEGER PRIMARY KEY, tenant_id INTEGER, full_name TEXT, role TEXT, is_active INTEGER)',
    'suite_customer_sync_bindings (tenant_id INTEGER, client_id INTEGER, customer_id TEXT, status TEXT, PRIMARY KEY(tenant_id,client_id))',
    'business_report_definition_versions (id INTEGER PRIMARY KEY, tenant_id INTEGER, definition_key TEXT, version_no INTEGER,
        report_type TEXT, contract_json TEXT, contract_sha256 TEXT, created_by_user_id INTEGER, reason TEXT)',
    'business_report_schedule_versions (id INTEGER PRIMARY KEY, tenant_id INTEGER, schedule_key TEXT, version_no INTEGER,
        definition_version_id INTEGER, client_id INTEGER, recipient_email TEXT, schedule_timezone TEXT, delivery_weekday INTEGER,
        delivery_local_time TEXT, canary INTEGER, status TEXT, created_by_user_id INTEGER, reason TEXT,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,schedule_key,version_no))',
    'business_report_contact_scope_bindings (tenant_id INTEGER, schedule_key TEXT, contact_scope TEXT, created_by_user_id INTEGER, reason TEXT)',
    'business_report_id_tenant_bindings (tenant_id INTEGER, id_tenant_key TEXT)',
    'business_report_id_contact_snapshots (id INTEGER PRIMARY KEY, tenant_id INTEGER, schedule_version_id INTEGER)',
    'business_report_id_client_bindings (tenant_id INTEGER, client_id INTEGER, id_tenant_key TEXT, id_tenant_slug TEXT,
        created_by_user_id INTEGER, reason TEXT, PRIMARY KEY(tenant_id,client_id))',
    'business_report_id_client_contact_snapshots (id INTEGER PRIMARY KEY, tenant_id INTEGER, client_id INTEGER,
        schedule_version_id INTEGER, id_tenant_key TEXT, contact_version INTEGER, recipient_email TEXT, response_generated_at TEXT,
        request_nonce_sha256 TEXT, response_sha256 TEXT, created_by_user_id INTEGER, reason TEXT)',
    'business_report_archives (id INTEGER PRIMARY KEY, tenant_id INTEGER, client_id INTEGER, schedule_key TEXT,
        schedule_version_id INTEGER, definition_version_id INTEGER, period_start TEXT, period_end TEXT, generated_at TEXT,
        metrics_json TEXT, report_text TEXT, content_sha256 TEXT)',
    'business_report_deliveries (id INTEGER PRIMARY KEY, tenant_id INTEGER, archive_id INTEGER, schedule_version_id INTEGER,
        recipient_email TEXT, status TEXT, lease_token_hash TEXT, lease_expires_at TEXT, last_attempt_at TEXT, updated_at TEXT, submitted_at TEXT)',
    'business_report_delivery_attempts (id INTEGER PRIMARY KEY, tenant_id INTEGER, delivery_id INTEGER, attempt_key TEXT,
        provider TEXT, status TEXT, started_at TEXT, completed_at TEXT, provider_http INTEGER, outcome_code TEXT)',
    'tickets (id INTEGER, tenant_id INTEGER, client_id INTEGER, created_at TEXT, resolved_at TEXT, sla_due_at TEXT,
        service_goal_target_id INTEGER, merged_into_id INTEGER)',
    'messages (ticket_id INTEGER, kind TEXT, created_at TEXT)',
    'time_entries (id INTEGER, tenant_id INTEGER, client_id INTEGER, minutes INTEGER, billable INTEGER, approval_status TEXT,
        worked_at TEXT, reviewed_at TEXT)',
    'time_entry_approval_adjustments (id INTEGER, tenant_id INTEGER, time_entry_id INTEGER, version_no INTEGER,
        effective_minutes INTEGER, effective_billable INTEGER, created_at TEXT)',
    'csat (ticket_id INTEGER, created_at TEXT, responded_at TEXT, score INTEGER)',
] as $table) {
    $pdo->prepare('CREATE TABLE ' . $table)->execute();
}
$pdo->prepare("INSERT INTO tenants VALUES (1,'one','One'),(2,'two','Two')")->execute();
$pdo->prepare("INSERT INTO users VALUES (101,1,'Owner One','owner',1),(102,1,'Admin One','admin',1),
    (103,1,'Tech One','tech',1),(104,1,'Inactive Admin','admin',0),(201,2,'Owner Two','owner',1)")->execute();
$pdo->prepare("INSERT INTO clients VALUES (1,11,'Bravo'),(1,12,'Alpha'),(1,13,'Master'),(1,14,'Unlinked'),
    (2,11,'Other Bravo'),(2,21,'Other Only')")->execute();
$customerId = '11111111-1111-4111-8111-111111111111';
$bind = $pdo->prepare('INSERT INTO suite_customer_sync_bindings VALUES (?,?,?,?)');
$bind->execute([1, 11, $customerId, 'active']);
$bind->execute([1, 12, '22222222-2222-4222-8222-222222222222', 'inactive']);
$bind->execute([1, 13, BUSINESS_REPORT_MASTER_CUSTOMER_ID, 'active']);
$bind->execute([2, 21, '33333333-3333-4333-8333-333333333333', 'active']);
$key = managed_customer_activation_schedule_key($customerId);
$config = ['managed_clients_enabled' => true, 'managed_clients_actors' => ['one' => 101],
    'canary_only' => false, 'generation_enabled' => true, 'delivery_enabled' => true];
$state = static fn() => managed_weekly_report_state($pdo, 1, 11);
$set = static fn(int $actor, bool $on, int $version, ?array $raw) =>
    managed_weekly_report_set($pdo, 1, 11, $actor, $on, $version, $raw);
$changes = $pdo->prepare('SELECT total_changes()');
$writes = static function () use ($changes): int {
    $changes->execute();
    return (int)$changes->fetchColumn();
};
$status = static fn(int $tenant, string $scheduleKey) => business_report_latest_schedule($pdo, $tenant, $scheduleKey);
$contact = ['tenant_key' => 'ewid-t11', 'tenant_slug' => 'bravo', 'contact_version' => 1,
    'recipient_email' => 'bravo@example.test', 'generated_at' => '2026-09-01T00:00:00Z',
    'generated_at_db' => '2026-09-01 00:00:00', 'request_nonce_sha256' => str_repeat('a', 64),
    'response_sha256' => str_repeat('b', 64)];
foreach ([1, 2, 3] as $version) {
    $published = business_report_publish_definition($pdo, 'one', 101, 'Fixture', $version);
}
$definitionId = (int)$published['definition']['id'];
$prepare = static fn(string $scheduleKey, bool $canary) => business_report_prepare_customer_schedule_from_id(
    $pdo, 'one', $scheduleKey, 11, $definitionId, $customerId, $contact, 'UTC', 3, '09:00:00',
    $canary, 101, MWR_REASON_PREPARED
);
weekly_check(managed_weekly_report_state($pdo, 1, 14)['state'] === 'not_linked'
    && managed_weekly_report_state($pdo, 1, 13)['state'] === 'not_linked'
    && managed_weekly_report_state($pdo, 1, 21)['state'] === 'not_linked', 'missing, master and foreign bindings');
weekly_check($state()['state'] === 'not_set_up' && $state()['schedule_key'] === $key && $state()['never_on']
    && $state()['recipient_email'] === null, 'linked client before setup');
$before = $writes();
weekly_check($set(101, false, 0, null)['code'] === 'off'
    && $set(101, true, 0, $config)['code'] === 'refused'
    && managed_weekly_report_set($pdo, 1, 13, 101, false, 0)['code'] === 'refused'
    && managed_weekly_report_set($pdo, 1, 21, 101, false, 0)['code'] === 'refused'
    && $writes() === $before && $configReads === 0, 'already off applies only to a managed client in this tenant');
weekly_check(managed_weekly_report_card_state($pdo, 1, 11, []) === null
    && managed_weekly_report_card_state($pdo, 1, 11, ['managed_clients_actors' => null]) === null
    && managed_weekly_report_card_state($pdo, 1, 11, $config)['state'] === 'not_set_up'
    && managed_weekly_report_card_state($pdo, 1, 13, $config) === null, 'card visibility before setup');
$prepare($key, false);
$brokenCard = managed_weekly_report_card_state($pdo, 1, 11, ['managed_clients_actors' => null]);
weekly_check($brokenCard['state'] === 'off' && !$brokenCard['configured'], 'existing schedule stays readable with invalid config');
$off = $state();
weekly_check($off['state'] === 'off' && $off['version_no'] === 1 && $off['never_on']
    && $off['changed_by'] === 'Owner One' && $off['reason'] === MWR_REASON_PREPARED && $off['changed_at'] !== null
    && $off['recipient_email'] === $contact['recipient_email'] && $off['other_active_keys'] === 0
    && $off['last_report'] === null, 'prepared state uses the pinned contact and version history');

$before = $writes();
foreach ([103, 104, 201] as $actor) {
    weekly_check(!$set($actor, true, 1, $config)['ok'] && !$set($actor, false, 1, [])['ok'], 'role and tenant required');
}
weekly_check($set(101, true, 9, $config)['code'] === 'stale', 'a stale enable is refused');
foreach ([['managed_clients_enabled' => false], ['canary_only' => true], ['managed_clients_actors' => ['two' => 201]]] as $change) {
    $result = $set(101, true, 1, array_replace($config, $change));
    weekly_check(!$result['ok'] && $result['code'] === 'not_ready'
        && $result['message'] === 'Weekly reports for all managed clients are not switched on yet.', 'enable gate refusal');
}
weekly_check(!$set(101, true, 1, ['managed_clients_actors' => null])['ok'] && $writes() === $before,
    'refusals including invalid configuration make no writes');
$reason = $pdo->prepare('UPDATE business_report_schedule_versions SET reason=? WHERE tenant_id=? AND schedule_key=? AND version_no=?');
foreach ([MWR_REASON_REMOVED, MWR_REASON_CONFLICT] as $hold) {
    $reason->execute([$hold, 1, $key, 1]);
    $before = $writes();
    weekly_check($set(101, true, 1, $config)['code'] === 'address' && $before === $writes(), 'a removed or conflicting address stays off');
}
$reason->execute([MWR_REASON_PREPARED, 1, $key, 1]);

$legacyKey = 'legacy-weekly';
$legacy = ['schedule_keys' => [$legacyKey], 'tenant_slugs' => ['one'], 'client_keys' => ['safeharbor-client:11'],
    'recipient_emails' => [$contact['recipient_email']]];
$prepare($legacyKey, true);
business_report_transition_schedule($pdo, 'one', $legacyKey, 1, 'active', 101, 'Legacy schedule', $legacy);
weekly_check($state()['other_active_keys'] === 1 && $set(102, true, 1, $config)['code'] === 'other_active', 'another active key blocks ON');
business_report_transition_schedule($pdo, 'one', $legacyKey, 2, 'disabled', 101, 'Disable legacy schedule');
$before = $writes();
$enabled = $set(102, true, 1, $config);
weekly_check($enabled['ok'] && $enabled['code'] === 'on' && $enabled['message'] === managed_weekly_report_notice('on')
    && $writes() === $before + 1 && $state()['version_no'] === 2 && $state()['state'] === 'on'
    && !$state()['never_on'] && $state()['changed_by'] === 'Admin One'
    && $status(1, $key)['created_by_user_id'] == 102 && $state()['reason'] === MWR_REASON_STAFF_ON, 'audited admin enable');
$now = time() + 14 * 86400;
$generated = business_report_generate($pdo, 'one', $key, $config, $now);
$archive = $generated['archive'];
weekly_check($state()['last_report'] === ['period_end' => $archive['period_end'], 'status' => 'pending'], 'last report and delivery');

// Active schedules in another client and another tenant (using the same client number and key).
$foreignDefinition = business_report_publish_definition($pdo, 'two', 201, 'Foreign fixture');
foreach ([['one', 14, 101, $definitionId, 'other-local-weekly'],
    ['two', 11, 201, (int)$foreignDefinition['definition']['id'], $legacyKey]] as [$slug, $client, $actor, $def, $otherKey]) {
    business_report_prepare_schedule($pdo, $slug, $otherKey, $client, $def, $contact['recipient_email'],
        'UTC', 3, '09:00:00', true, $actor, 'Other scope');
    business_report_transition_schedule($pdo, $slug, $otherKey, 1, 'active', $actor, 'Other scope',
        array_replace($legacy, ['schedule_keys' => [$otherKey], 'tenant_slugs' => [$slug], 'client_keys' => ['safeharbor-client:' . $client]]));
}
business_report_transition_schedule($pdo, 'one', $legacyKey, 3, 'active', 101, 'Legacy schedule', $legacy);
$before = $writes();
weekly_check(!$set(103, false, 2, [])['ok'] && $before === $writes(), 'tech cannot stop active schedules');
$disabled = $set(102, false, 1, ['managed_clients_enabled' => false, 'generation_enabled' => false, 'delivery_enabled' => false]);
weekly_check($disabled['ok'] && $disabled['code'] === 'off' && $state()['other_active_keys'] === 0, 'OFF stops all active keys');
foreach ([$key, $legacyKey] as $stopped) {
    $row = $status(1, $stopped);
    weekly_check($row['status'] === 'disabled' && (int)$row['created_by_user_id'] === 102 && $row['reason'] === MWR_REASON_STAFF_OFF,
        'every disabled key records the staff actor and reason');
}
weekly_check($status(2, $legacyKey)['status'] === 'active' && $status(1, 'other-local-weekly')['status'] === 'active',
    'OFF preserves another tenant and another client');
$before = $writes();
weekly_check(managed_weekly_report_set($pdo, 1, 14, 101, false, 0)['code'] === 'refused' && $before === $writes(),
    'a direct staff request cannot switch an unlinked manual schedule');
weekly_check($set(101, true, $state()['version_no'], $config)['ok'], 'fresh ON after OFF');
$calls = 0;
try {
    business_report_deliver($pdo, (int)$archive['id'], $config, static function () use (&$calls): array {
        $calls++;
        return ['outcome' => 'submitted', 'provider_http' => 202, 'outcome_code' => 'graph_accepted'];
    }, $now);
    throw new RuntimeException('Revoked archive passed delivery');
} catch (BusinessReportGateException $error) {
    weekly_check($calls === 0 && str_contains($error->getMessage(), 'no longer the active version'), 'OFF/ON revokes the pending delivery');
}
weekly_check($set(101, false, 0, null)['ok'] && $configReads === 0, 'OFF never reads broken gate config');
$before = $writes();
weekly_check($set(101, false, 0, null)['ok'] && $writes() === $before && $configReads === 0, 'repeated OFF is read-only');
$rows = managed_weekly_report_clients($pdo, 1);
weekly_check(array_column($rows, 'client_id') === [12, 11] && $rows[0]['status'] === 'inactive'
    && $rows[1]['last_report'] === $state()['last_report'] && $rows[1]['never_on'] === false,
    'tenant list includes only its non-master bindings, ordered by client name, with report history');
weekly_check(managed_weekly_report_notice('untrusted') === null, 'unknown notice has no display text');
foreach (['owner', 'admin'] as $role) {
    weekly_check(managed_weekly_report_list_for_staff($pdo, 1, $role, $config) === $rows,
        'configured owners and admins see their real tenant list');
}
$bind->execute([1, 14, '44444444-4444-4444-8444-444444444444', 'active']);
$legacyCard = managed_weekly_report_card_state($pdo, 1, 14, []);
weekly_check($legacyCard['state'] === 'not_set_up' && !$legacyCard['configured'] && $legacyCard['other_active_keys'] === 1,
    'a linked client with only legacy schedule history keeps the card');
weekly_check(managed_weekly_report_set($pdo, 1, 14, 101, false, 0)['code'] === 'off'
    && $status(1, 'other-local-weekly')['reason'] === MWR_REASON_STAFF_OFF && $configReads === 0,
    'staff can stop a legacy-only client with invalid settings');
// Feed the real schema-2 verifier the nonce it generated for this request.
$probeTime = 1788105600;
$probeConfig = ['enabled' => true, 'hmac_secret' => str_repeat('a', 64)];
$signed = static function (string $url, array $headers, string $request) use ($probeTime, $probeConfig): array {
    $nonce = substr(current(preg_grep('/^X-8W-Nonce: /', $headers)), strlen('X-8W-Nonce: '));
    $body = json_encode([
        'ok' => true, 'schema_version' => 2, 'customer_id' => json_decode($request, true)['customer_id'],
        'customer_source_version' => 1, 'customer_receipt_id' => str_repeat('b', 64),
        'customer_event_id' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 'customer_status' => 'active',
        'lifecycle_version' => 1, 'lifecycle_transition_id' => 19, 'lifecycle_action' => 'observed_active',
        'lifecycle_evidence_sha256' => str_repeat('c', 64), 'identity_tenant_status' => 'active',
        'identity_oauth_session_version' => 6, 'lifecycle_owned' => false,
        'identity_tenant_key' => 'ewid-t91', 'identity_tenant_slug' => 'managed-one',
        'contact_version' => 3, 'weekly_report_email' => 'pin@example.test',
        'generated_at' => gmdate('Y-m-d\TH:i:s\Z', $probeTime), 'request_nonce' => $nonce,
    ], JSON_THROW_ON_ERROR);
    $signature = hash_hmac('sha256', ID_REPORT_CONTACT_RESPONSE_CONTEXT . "\n$nonce\n" . hash('sha256', $body), $probeConfig['hmac_secret']);
    return ['status' => 200, 'headers' => ['x-8w-report-contact-signature' => [$signature]], 'body' => $body];
};
$verified = managed_weekly_reports_probe($customerId, $probeConfig, $signed, $probeTime);
weekly_check($verified['state'] === 'ok' && $verified['evidence']['customer_id'] === $customerId, 'verified signed contact');
$mapped = managed_weekly_reports_contact($verified['evidence']);
weekly_check(business_report_id_contact_validate($mapped, 'managed-one') === $mapped
    && $mapped['generated_at'] === gmdate('Y-m-d\TH:i:s\Z', $probeTime)
    && $mapped['recipient_email'] === 'pin@example.test', 'exact eight-field immutable contact');
$absence = ['status' => 409, 'headers' => [], 'body' => '{"ok":false,"error":"contact unavailable"}'];
foreach ([
    [$absence, 'no_contact'],
    [array_replace($absence, ['body' => '{ "error":"contact unavailable", "ok":false }']), 'no_contact'],
    [array_replace($absence, ['body' => '{"ok":false,"error":"contact unavailable","extra":1}']), 'unavailable'],
    [array_replace($absence, ['body' => '{"ok":true,"ok":false,"error":"contact unavailable"}']), 'unavailable'],
    [array_replace($absence, ['body' => '{"ok":0,"error":"contact unavailable"}']), 'unavailable'],
    [array_replace($absence, ['body' => '{']), 'unavailable'],
    [array_replace($absence, ['status' => 404]), 'unavailable'],
    [array_replace($absence, ['status' => 500]), 'unavailable'],
    [array_replace($absence, ['redirect_count' => 1]), 'unavailable'],
    [array_replace($absence, ['effective_url' => 'https://invalid.example/']), 'unavailable'],
    [array_replace($absence, ['headers' => null]), 'unavailable'],
    [array_replace($absence, ['body' => str_repeat(' ', ID_REPORT_CONTACT_MAX_RESPONSE_BYTES) . $absence['body']]), 'unavailable'],
] as [$response, $expected]) {
    weekly_check(managed_weekly_reports_probe($customerId, $probeConfig, static fn() => $response, $probeTime)
        === ['state' => $expected, 'evidence' => null], 'only the exact 409 absence document is authoritative');
}
$badSignature = static function (...$args) use ($signed): array {
    $response = $signed(...$args);
    $response['headers']['x-8w-report-contact-signature'] = [str_repeat('0', 64)];
    return $response;
};
foreach ([[$probeConfig, $badSignature], [$probeConfig, static fn() => throw new RuntimeException('transport fixture')],
    [[], static fn() => throw new LogicException('disabled transport called')]] as [$settings, $transport]) {
    weekly_check(managed_weekly_reports_probe($customerId, $settings, $transport, $probeTime)
        === ['state' => 'unavailable', 'evidence' => null], 'invalid signature, timeout or disabled transport');
}

function weekly_sql(PDO $db, string $sql, array $parameters = []): PDOStatement
{
    $statement = $db->prepare($sql);
    $statement->execute($parameters);
    return $statement;
}

// Each worker case gets the same report schema as the staff tests and its own two tenants.
function weekly_worker_db(): PDO
{
    global $pdo;
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    foreach (weekly_sql($pdo, "SELECT sql FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN) as $ddl) {
        weekly_sql($db, $ddl);
    }
    weekly_sql($db, 'ALTER TABLE suite_customer_sync_bindings ADD COLUMN source_version INTEGER DEFAULT 1');
    weekly_sql($db, 'ALTER TABLE suite_customer_sync_bindings ADD COLUMN last_event_id TEXT');
    weekly_sql($db, 'ALTER TABLE suite_customer_sync_bindings ADD COLUMN id INTEGER');
    weekly_sql($db, 'CREATE TABLE suite_customer_sync_events (tenant_id INTEGER,binding_id INTEGER,status TEXT)');
    weekly_sql($db, 'CREATE TABLE suite_managed_providers (tenant_id INTEGER PRIMARY KEY)');
    foreach (['customer_portal_bindings','managed_customer_activation_receipts'] as $table) {
        weekly_sql($db, "CREATE TABLE $table (tenant_id INTEGER,id INTEGER)");
    }
    weekly_sql($db, "INSERT INTO tenants VALUES (1,'one','One'),(2,'two','Two')");
    weekly_sql($db, "INSERT INTO users VALUES (101,1,'Owner','owner',1),(102,1,'Admin','admin',0),
        (103,1,'Technician','tech',1),(201,2,'Other','admin',1)");
    foreach ([1,2,3] as $version) {
        business_report_publish_definition($db, 'one', 101, 'Worker fixture', $version);
        business_report_publish_definition($db, 'two', 201, 'Foreign worker fixture', $version);
    }
    weekly_worker_client($db, 99, 2);
    weekly_seed($db, 99, false, true, 2);
    return $db;
}

function weekly_uuid(int $id): string
{
    return sprintf('10000000-0000-4000-8000-%012d', $id);
}

function weekly_worker_client(PDO $db, int $id, int $tenant = 1): void
{
    $db->prepare('INSERT INTO clients VALUES (?,?,?)')->execute([$tenant, $id, "Private client $id"]);
    $db->prepare("INSERT INTO suite_customer_sync_bindings VALUES (?,?,?,'active',1,?,?)")
        ->execute([$tenant, $id, weekly_uuid($id), weekly_uuid($id + 1000), $id]);
}

function weekly_evidence(int $id, array $changes = []): array
{
    global $verified;
    return array_replace($verified['evidence'], ['customer_id' => weekly_uuid($id),
        'customer_event_id' => weekly_uuid($id + 1000), 'tenant_key' => "ewid-t$id", 'tenant_slug' => "private-$id",
        'contact_version' => 3, 'recipient_email' => "pin$id@example.test"], $changes);
}

function weekly_seed(PDO $db, int $id, bool $canary, bool $active, int $tenant = 1): array
{
    [$slug, $actor] = $tenant === 1 ? ['one', 101] : ['two', 201];
    $uuid = weekly_uuid($id);
    $key = managed_customer_activation_schedule_key($uuid);
    $contact = managed_weekly_reports_contact(weekly_evidence($id));
    $def = $db->prepare('SELECT id FROM business_report_definition_versions WHERE tenant_id=? AND version_no=3');
    $def->execute([$tenant]);
    $row = business_report_prepare_customer_schedule_from_id($db, $slug, $key, $id, (int)$def->fetchColumn(),
        $uuid, $contact, MANAGED_CUSTOMER_ACTIVATION_TIMEZONE, 3, '09:00:00', $canary, $actor, MWR_REASON_PREPARED)['schedule'];
    if ($active) {
        $row = business_report_transition_schedule($db, $slug, $key, 1, 'active', $actor, MWR_REASON_STAFF_ON,
            ['canary_only' => false, 'schedule_keys' => [$key], 'tenant_slugs' => [$slug],
            'client_keys' => ["safeharbor-client:$id"], 'recipient_emails' => [$contact['recipient_email']]])['schedule'];
    }
    return $row;
}

function weekly_digest(PDO $db, ?int $tenant = null, ?array $only = null): string
{
    $rows = [];
    $tables = $only ?? weekly_sql($db, "SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $columns = weekly_sql($db, "PRAGMA table_info($table)")->fetchAll(PDO::FETCH_COLUMN, 1);
        if ($tenant !== null && $table !== 'tenants' && !in_array('tenant_id', $columns, true)) continue;
        $where = $tenant === null ? '' : ' WHERE ' . ($table === 'tenants' ? 'id' : 'tenant_id') . '=?';
        $query = $db->prepare("SELECT * FROM $table$where ORDER BY rowid");
        $query->execute($tenant === null ? [] : [$tenant]);
        $rows[$table] = $query->fetchAll(PDO::FETCH_ASSOC);
    }
    return hash('sha256', serialize($rows));
}

function weekly_run(PDO $db, callable $probe, array $changes = [], int $hour = 0, ?callable $clock = null): array
{
    $config = array_replace(['managed_clients_enrollment_enabled' => true, 'managed_clients_actors' => ['one' => 101]], $changes);
    $protected = ['business_report_archives','business_report_deliveries','business_report_delivery_attempts',
        'customer_portal_bindings','managed_customer_activation_receipts'];
    $active = static fn() => weekly_sql($db, "SELECT tenant_id || ':' || schedule_key FROM business_report_schedule_versions s
        WHERE status='active' AND NOT EXISTS (SELECT 1 FROM business_report_schedule_versions n
        WHERE n.tenant_id=s.tenant_id AND n.schedule_key=s.schedule_key AND n.version_no>s.version_no)")->fetchAll(PDO::FETCH_COLUMN);
    $before = $active();
    $activeHistory = $db->prepare("SELECT id FROM business_report_schedule_versions WHERE status='active' ORDER BY id");
    $activeHistory->execute();
    $beforeHistory = $activeHistory->fetchAll(PDO::FETCH_COLUMN);
    $other = weekly_digest($db, 2);
    $protectedBefore = weekly_digest($db, null, $protected);
    $testSecret = str_repeat('d', 64);
    $result = managed_weekly_reports_run($db, $config, ['hmac_secret' => $testSecret], $probe, $hour * 3600, $clock);
    $activeHistory->execute();
    weekly_check($activeHistory->fetchAll(PDO::FETCH_COLUMN) === $beforeHistory && !array_diff($active(), $before)
        && weekly_digest($db, null, $protected) === $protectedBefore,
        'every worker run preserves protected rows and only subtracts latest-active keys');
    weekly_check(weekly_digest($db, 2) === $other, 'foreign tenant digest preserved');
    $json = json_encode($result, JSON_THROW_ON_ERROR);
    weekly_check(!str_contains($json, '@') && !str_contains($json, 'Private client') && !str_contains($json, 'private-')
        && !str_contains($json, '10000000-') && !str_contains($json, $testSecret)
        && !str_contains($json, 'contact unavailable'), 'worker output excludes secrets, bodies, contact and customer data');
    foreach ($result['clients'] ?? [] as $line) {
        weekly_check(array_keys($line) === ['customer_id_sha256','outcome']
            && preg_match('/^[0-9a-f]{64}$/D', $line['customer_id_sha256']) === 1
            && preg_match('/^[a-z_]+$/D', $line['outcome']) === 1, 'one hash and outcome per client');
    }
    return $result;
}

function weekly_answer(string $state, int $id = 11, array $changes = []): array
{
    return ['state' => $state, 'evidence' => $state === 'ok' ? weekly_evidence($id, $changes) : null];
}

$db = weekly_worker_db();
weekly_worker_client($db, 11);
$neverProbe = static fn() => throw new LogicException('unexpected probe');
$baseline = weekly_digest($db);
weekly_check(weekly_run($db, $neverProbe, ['managed_clients_enrollment_enabled' => false]) === ['disabled' => true]
    && weekly_digest($db) === $baseline, 'disabled worker leaves the full database unchanged');
$noDatabase = new PDO('sqlite::memory:');
weekly_check(managed_weekly_reports_run($noDatabase, [], [], $neverProbe) === ['disabled' => true],
    'default disabled worker needs no tables or probe');
// Expire before the tenant lookup, during its binding list, or as the final binding read finishes.
foreach ([1, 2, 3] as $checksBeforeExpiry) {
    $ticks = 0;
    $listingClock = static function () use (&$ticks, $checksBeforeExpiry): float {
        return $ticks++ < $checksBeforeExpiry ? 0 : MWR_RUN_SECONDS;
    };
    $deferred = weekly_run($db, $neverProbe, [], 0, $listingClock);
    weekly_check($deferred['counts'] === ['deferred' => 1] && $deferred['clients'] === []
        && managed_weekly_reports_exit_code($deferred) === 0 && weekly_digest($db) === $baseline,
        'an expired inventory records one deferral without a client or a write');
}
foreach ([102, 103, 201] as $wrongActor) {
    $denied = weekly_run($db, $neverProbe, ['managed_clients_actors' => ['one' => $wrongActor]]);
    weekly_check($denied['counts']['tenant_refused'] === 1 && managed_weekly_reports_exit_code($denied) === 1
        && weekly_digest($db) === $baseline, 'inactive, tech and foreign actors cannot enroll a tenant');
}
weekly_sql($db, 'INSERT INTO suite_managed_providers VALUES (?)', [1]);
weekly_check(weekly_run($db, $neverProbe)['counts']['tenant_refused'] === 1, 'provider lane excluded');
weekly_sql($db, 'DELETE FROM suite_managed_providers WHERE tenant_id=?', [1]);
weekly_sql($db, "UPDATE business_report_definition_versions SET contract_sha256='wrong' WHERE tenant_id=? AND version_no=3", [1]);
weekly_check(weekly_run($db, $neverProbe)['counts']['tenant_refused'] === 1, 'unsupported definition refused');
weekly_sql($db, 'DELETE FROM business_report_definition_versions WHERE tenant_id=? AND version_no=3', [1]);
weekly_check(weekly_run($db, $neverProbe)['counts']['tenant_refused'] === 1, 'missing v3 definition refused');

// A named independent fixture for each decision, including both active and already-off versions.
$cases = [
    // initial state, probe, changes to authenticated evidence, result, newly appended versions, latest reason
    ['none', 'ok', [], 'prepared', 1, MWR_REASON_PREPARED],
    ['none', 'no_contact', [], 'no_address', 0, null],
    ['none', 'unavailable', [], 'unavailable', 0, null],
    ['listed', 'ok', [], 'hand_listed', 0, MWR_REASON_STAFF_ON],
    ['listed', 'no_contact', [], 'hand_listed', 0, MWR_REASON_STAFF_ON],
    ['listed', 'unavailable', [], 'hand_listed', 0, MWR_REASON_STAFF_ON],
    ['canary', 'ok', [], 'adopted', 2, MWR_REASON_ADOPTED],
    ['off_canary', 'ok', [], 'adopted', 1, MWR_REASON_ADOPTED],
    ['canary', 'no_contact', [], 'no_address', 0, MWR_REASON_STAFF_ON],
    ['canary', 'unavailable', [], 'unavailable', 0, MWR_REASON_STAFF_ON],
    ['on', 'ok', [], 'unchanged', 0, MWR_REASON_STAFF_ON],
    ['staff_off', 'ok', [], 'unchanged', 0, MWR_REASON_STAFF_OFF],
    ['staff_off', 'ok', ['contact_version' => 4], 'unchanged', 0, MWR_REASON_STAFF_OFF],
    ['removed', 'ok', [], 'prepared', 1, MWR_REASON_PREPARED],
    ['conflict', 'ok', [], 'prepared', 1, MWR_REASON_PREPARED],
    ['conflict', 'ok', ['contact_version' => 4], 'prepared', 1, MWR_REASON_PREPARED],
    ['conflict', 'ok', ['contact_version' => 2], 'conflict', 0, MWR_REASON_CONFLICT],
    ['conflict', 'ok', ['recipient_email' => 'next@example.test'], 'conflict', 0, MWR_REASON_CONFLICT],
    ['on', 'ok', ['contact_version' => 4,'recipient_email' => 'next@example.test'], 'changed', 2, MWR_REASON_CHANGED],
    ['off', 'ok', ['contact_version' => 4,'recipient_email' => 'next@example.test'], 'changed', 1, MWR_REASON_CHANGED],
    ['on', 'ok', ['contact_version' => 2], 'conflict', 1, MWR_REASON_CONFLICT],
    ['on', 'ok', ['recipient_email' => 'next@example.test'], 'conflict', 1, MWR_REASON_CONFLICT],
    ['off', 'ok', ['contact_version' => 2], 'conflict', 0, MWR_REASON_PREPARED],
    ['on', 'no_contact', [], 'removed', 1, MWR_REASON_REMOVED],
    ['off', 'no_contact', [], 'no_address', 0, MWR_REASON_PREPARED],
    ['on', 'unavailable', [], 'unavailable', 0, MWR_REASON_STAFF_ON],
    ['on', 'ok', ['source_version' => 2], 'mismatch', 0, MWR_REASON_STAFF_ON],
    ['on', 'ok', ['customer_id' => weekly_uuid(12)], 'mismatch', 0, MWR_REASON_STAFF_ON],
    ['on', 'ok', ['customer_event_id' => weekly_uuid(888)], 'mismatch', 0, MWR_REASON_STAFF_ON],
];
$testKey = managed_customer_activation_schedule_key(weekly_uuid(11));
$disableReasons = ['staff_off' => MWR_REASON_STAFF_OFF, 'removed' => MWR_REASON_REMOVED, 'conflict' => MWR_REASON_CONFLICT];
foreach ($cases as [$initial, $answer, $changes, $outcome, $added, $reason]) {
    $db = weekly_worker_db();
    weekly_worker_client($db, 11);
    $row = null;
    if ($initial !== 'none') {
        $row = weekly_seed($db, 11, in_array($initial, ['listed','canary','off_canary'], true),
            !in_array($initial, ['off','off_canary'], true));
        if (isset($disableReasons[$initial])) {
            $row = business_report_transition_schedule($db, 'one', $testKey, 2, 'disabled', 101,
                $disableReasons[$initial])['schedule'];
        }
    }
    $probe = static fn() => weekly_answer($answer, 11, $changes);
    $before = weekly_digest($db);
    $run = weekly_run($db, $probe, $initial === 'listed' ? ['schedule_keys' => [$testKey]] : []);
    $latest = business_report_latest_schedule($db, 1, $testKey);
    weekly_check($run['counts'] === [$outcome => 1]
        && $run['clients'] === [['customer_id_sha256' => hash('sha256', weekly_uuid(11)), 'outcome' => $outcome]]
        && (int)($latest['version_no'] ?? 0) === (int)($row['version_no'] ?? 0) + $added
        && ($latest['reason'] ?? null) === $reason, "decision $initial / $answer / $outcome");
    if ($added === 0) weekly_check(weekly_digest($db) === $before, "decision $initial / $answer / $outcome writes nothing");
    if (in_array($outcome, ['adopted','prepared','changed'], true)) {
        $snapshot = business_report_id_client_contact_for_schedule($db, 1, (int)$latest['id']);
        weekly_check($latest['status'] === 'disabled' && (int)$latest['canary'] === 0
            && $latest['recipient_email'] === weekly_evidence(11, $changes)['recipient_email']
            && $snapshot['recipient_email'] === $latest['recipient_email']
            && (int)$snapshot['contact_version'] === weekly_evidence(11, $changes)['contact_version'], 'disabled version pins verified snapshot');
    }
    if ($initial === 'staff_off') {
        $digest = weekly_digest($db);
        weekly_run($db, $probe);
        weekly_run($db, $probe);
        weekly_check($digest === weekly_digest($db), 'unchanged address respects repeated staff OFF');
    }
}

foreach (['MANUAL','TENANT',null] as $scope) {
    $db = weekly_worker_db();
    weekly_worker_client($db, 11);
    weekly_seed($db, 11, true, true);
    if ($scope === null) {
        weekly_sql($db, 'DELETE FROM business_report_contact_scope_bindings WHERE tenant_id=?', [1]);
    } else {
        weekly_sql($db, 'UPDATE business_report_contact_scope_bindings SET contact_scope=? WHERE tenant_id=?', [$scope, 1]);
    }
    weekly_sql($db, 'DELETE FROM business_report_id_client_contact_snapshots WHERE tenant_id=?', [1]);
    if ($scope === 'TENANT') {
        weekly_sql($db, 'INSERT INTO business_report_id_contact_snapshots (tenant_id,schedule_version_id)
            SELECT tenant_id,id FROM business_report_schedule_versions WHERE tenant_id=? AND version_no=1', [1]);
    }
    $before = weekly_digest($db);
    weekly_check(weekly_run($db, static fn() => weekly_answer('ok'))['counts'] === ['scope_refused' => 1]
        && weekly_digest($db) === $before, 'incompatible scope keeps its active canary');
}

$db = weekly_worker_db();
foreach ([10,11,12,13,14,15,16] as $id) weekly_worker_client($db, $id);
weekly_sql($db, "UPDATE suite_customer_sync_bindings SET status='inactive' WHERE tenant_id=? AND client_id=?", [1,14]);
weekly_sql($db, "INSERT INTO suite_customer_sync_events VALUES (?,?,'inactive')", [1,15]);
$db->prepare('UPDATE suite_customer_sync_bindings SET customer_id=? WHERE tenant_id=? AND client_id=?')
    ->execute([BUSINESS_REPORT_MASTER_CUSTOMER_ID, 1, 16]);
foreach ([11,12,13] as $id) weekly_seed($db, $id, false, true);
$before = weekly_digest($db);
$seen = [];
$allAbsent = static function (string $uuid) use (&$seen): array {
    $seen[] = $uuid;
    return weekly_answer('no_contact');
};
$stop = weekly_run($db, $allAbsent);
weekly_check($stop['suspicious'] && managed_weekly_reports_exit_code($stop) === 1
    && $seen === array_map('weekly_uuid', [11,12,13]) && weekly_digest($db) === $before,
    'all three active clients are probed first and an all-absent run writes nothing');
$seconds = 0;
$clock = static function () use (&$seconds): float { return $seconds; };
$partial = weekly_run($db, static function () use (&$seconds): array {
    $seconds += 120;
    return weekly_answer('no_contact');
}, [], 0, $clock);
weekly_check(count($partial['clients']) === 2 && weekly_digest($db) === $before, 'time limit cannot partially remove the active cohort');
$seen = [];
$mixed = weekly_run($db, static function (string $uuid) use ($db, &$seen, $before): array {
    if (count($seen) < 3) weekly_check(weekly_digest($db) === $before, 'no removal before the last active probe');
    $seen[] = $uuid;
    return weekly_answer($uuid === weekly_uuid(13) ? 'unavailable' : 'no_contact');
});
weekly_check($mixed['suspicious'] && $mixed['counts'] === ['suspicious' => 3] && managed_weekly_reports_exit_code($mixed) === 1
    && $seen === array_map('weekly_uuid', [11,12,13]) && weekly_digest($db) === $before,
    'absent and unavailable active clients stop the whole run before any write');
$unavailable = weekly_run($db, static fn() => weekly_answer('unavailable'));
weekly_check($unavailable['suspicious'] && $unavailable['counts'] === ['suspicious' => 3] && weekly_digest($db) === $before,
    'an entirely unavailable active group also stops the run');
$seen = [];
$healthy = weekly_run($db, static function (string $uuid) use ($db, &$seen, $before): array {
    if (count($seen) < 3) weekly_check(weekly_digest($db) === $before, 'all active probes precede removal');
    $seen[] = $uuid;
    return match ($uuid) {
        weekly_uuid(12) => weekly_answer('unavailable'),
        weekly_uuid(13) => weekly_answer('ok', 13),
        default => weekly_answer('no_contact'),
    };
});
weekly_check(!$healthy['suspicious'] && managed_weekly_reports_exit_code($healthy) === 0
    && $healthy['counts'] === ['removed' => 1, 'unavailable' => 1, 'unchanged' => 1, 'no_address' => 1]
    && $seen === array_map('weekly_uuid', [11,12,13,10]) && managed_weekly_report_state($db, 1, 11)['reason'] === MWR_REASON_REMOVED
    && managed_weekly_report_state($db, 1, 12)['state'] === 'on' && managed_weekly_report_state($db, 1, 13)['state'] === 'on',
    'one verified active contact permits only the confirmed removal and skips foreign, master, inactive and unrestored clients');
$pair = weekly_run($db, static fn(string $uuid) => weekly_answer($uuid === weekly_uuid(12) ? 'no_contact' : 'unavailable'));
weekly_check(!$pair['suspicious'] && ($pair['counts']['removed'] ?? 0) === 1
    && managed_weekly_report_state($db, 1, 12)['reason'] === MWR_REASON_REMOVED && managed_weekly_report_state($db, 1, 13)['state'] === 'on',
    'two active clients still permit an individual confirmed removal without an ok answer');

$db = weekly_worker_db();
foreach (range(1, 64) as $id) weekly_worker_client($db, $id);
foreach ([0,1,63,64] as $hour) {
    $seen = [];
    $run = weekly_run($db, static function (string $uuid) use (&$seen): array {
        $seen[] = $uuid;
        return weekly_answer('no_contact');
    }, [], $hour);
    weekly_check($seen === array_map(static fn(int $offset) => weekly_uuid(1 + ($hour + $offset) % 64), range(0,59))
        && $run['counts'] === ['no_address' => 60], '60 probes globally, stable hourly start and wraparound');
}
$seen = [];
weekly_run($db, static function (string $uuid) use (&$seen): array {
    $seen[] = $uuid;
    return weekly_answer('unavailable');
}, ['managed_clients_actors' => ['one' => 101, 'two' => 201]]);
weekly_check(count($seen) === 60 && $seen[0] === weekly_uuid(99) && $seen[59] === weekly_uuid(59),
    'two configured tenants share one probe budget and one active-first safety check');
$seconds = 0;
$seen = [];
$timed = weekly_run($db, static function (string $uuid) use (&$seconds, &$seen): array {
    $seen[] = $uuid;
    $seconds += 30;
    return weekly_answer('unavailable');
}, [], 4, $clock);
weekly_check(count($seen) === 8 && $timed['counts'] === ['unavailable' => 8] && $seconds === 240, '240-second clock bound');
$seconds = 0;
$timeouts = [];
weekly_run($db, static function (string $uuid, array $idConfig) use (&$seconds, &$timeouts): array {
    $timeouts[] = $idConfig['timeout_seconds'];
    $seconds += $seconds === 0 ? 237 : 3;
    return weekly_answer('unavailable');
}, [], 0, $clock);
weekly_check($timeouts === [10,3], 'final ID request timeout fits the remaining run budget');

$db = weekly_worker_db();
foreach (range(1, 62) as $id) {
    weekly_worker_client($db, $id);
    if ($id <= 61) weekly_seed($db, $id, false, true);
}
$digest = weekly_digest($db);
$seen = [];
$largeStop = weekly_run($db, static function (string $uuid) use (&$seen): array {
    $seen[] = $uuid;
    return weekly_answer('no_contact');
});
weekly_check($largeStop['suspicious'] && count($seen) === 60 && weekly_digest($db) === $digest,
    'a rotating window of absent active clients stops before any removal');
$seen = [];
weekly_run($db, static function (string $uuid) use (&$seen): array {
    $seen[] = $uuid;
    return $uuid === weekly_uuid(1) ? weekly_answer('ok', 1) : weekly_answer('unavailable');
}, [], 61);
weekly_check(count($seen) === 60 && end($seen) === weekly_uuid(62), 'a waiting client gets a turn even with 61 active schedules');

$db = weekly_worker_db();
weekly_worker_client($db, 11);
weekly_seed($db, 11, false, true);
$raced = weekly_run($db, static function () use ($db): array {
    $db->prepare('UPDATE suite_customer_sync_bindings SET source_version=2,last_event_id=? WHERE tenant_id=? AND client_id=?')
        ->execute([weekly_uuid(1012), 1, 11]);
    return weekly_answer('no_contact');
});
weekly_check($raced['counts'] === ['mismatch' => 1] && managed_weekly_report_state($db, 1, 11)['state'] === 'on',
    'an absence cannot disable a newer binding event');
$raced = weekly_run($db, static function () use ($db): array {
    $db->prepare('UPDATE suite_customer_sync_bindings SET source_version=3 WHERE tenant_id=? AND client_id=?')->execute([1,11]);
    return weekly_answer('ok', 11, ['source_version' => 2, 'customer_event_id' => weekly_uuid(1012)]);
});
weekly_check($raced['counts'] === ['mismatch' => 1], 'a changed binding also invalidates an otherwise unchanged signed pin');

$db = weekly_worker_db();
foreach ([11,12,13] as $id) {
    weekly_worker_client($db, $id);
    weekly_seed($db, $id, false, true);
}
weekly_sql($db, 'UPDATE suite_customer_sync_bindings SET source_version=0 WHERE tenant_id=? AND client_id=?', [1,11]);
$digest = weekly_digest($db);
$uncertainGroup = weekly_run($db, static fn() => weekly_answer('no_contact'));
weekly_check($uncertainGroup['counts']['error'] === 1 && ($uncertainGroup['counts']['deferred'] ?? 0) === 2
    && weekly_digest($db) === $digest, 'indeterminate operational status cannot bypass the all-active safety check');

// Force the second transaction to fail after the disable commits. The next client must still be prepared.
$db = weekly_worker_db();
weekly_worker_client($db, 11);
weekly_worker_client($db, 12);
weekly_seed($db, 11, false, true);
weekly_sql($db, "CREATE TRIGGER fail_snapshot BEFORE INSERT ON business_report_id_client_contact_snapshots
    WHEN NEW.client_id=11 BEGIN SELECT RAISE(ABORT,'private@example.test'); END");
$newAddress = ['contact_version' => 4, 'recipient_email' => 'changed@example.test'];
$change = static fn(string $uuid) => $uuid === weekly_uuid(11) ? weekly_answer('ok', 11, $newAddress) : weekly_answer('ok', 12);
$interrupted = weekly_run($db, $change);
$off = managed_weekly_report_state($db, 1, 11);
weekly_check($interrupted['counts']['error'] === 1 && $interrupted['counts']['prepared'] === 1
    && $interrupted['error_classes'] === [hash('sha256', PDOException::class) => 1]
    && managed_weekly_reports_exit_code($interrupted) === 1 && $off['version_no'] === 3 && $off['state'] === 'off'
    && $off['reason'] === MWR_REASON_CHANGED, 'failed prepare rolls back only its own transaction and hides diagnostics');
weekly_sql($db, 'DROP TRIGGER fail_snapshot');
$retry = weekly_run($db, $change);
$repaired = managed_weekly_report_state($db, 1, 11);
weekly_check($retry['counts']['changed'] === 1 && $repaired['version_no'] === 4 && $repaired['state'] === 'off'
    && $repaired['recipient_email'] === $newAddress['recipient_email'], 'rerun finishes the prepared version');
foreach ([BusinessReportConflictException::class, BusinessReportGateException::class, PDOException::class] as $class) {
    $errors = weekly_run($db, static fn(string $uuid) => $uuid === weekly_uuid(11)
        ? throw new $class('private@example.test') : weekly_answer('unavailable'));
    weekly_check($errors['counts'] === ['error' => 1,'unavailable' => 1]
        && $errors['error_classes'] === [hash('sha256', $class) => 1], 'isolated client error and next client processed');
}

$db = weekly_worker_db();
weekly_worker_client($db, 11);
weekly_seed($db, 11, true, true);
$seconds = 0;
$db->sqliteCreateFunction('expire_run', static function () use (&$seconds): int { return $seconds = 240; }, 0);
weekly_sql($db, "CREATE TRIGGER expire_after_disable AFTER INSERT ON business_report_schedule_versions
    WHEN NEW.client_id=11 AND NEW.status='disabled' BEGIN SELECT expire_run(); END");
$later = weekly_run($db, static fn() => weekly_answer('ok'), [], 0, $clock);
$between = managed_weekly_report_state($db, 1, 11);
weekly_check($later['counts'] === ['deferred' => 1] && $between['version_no'] === 3 && $between['state'] === 'off'
    && $between['canary'] === 1, 'expiry between adoption transactions defers the prepare');
weekly_check(weekly_run($db, static fn() => weekly_answer('ok'))['counts'] === ['adopted' => 1]
    && managed_weekly_report_state($db, 1, 11)['canary'] === 0, 'deferred adoption converges on the following run');

$db = weekly_worker_db();
weekly_worker_client($db, 11);
weekly_seed($db, 11, false, true);
weekly_sql($db, "CREATE TRIGGER move_after_disable AFTER INSERT ON business_report_schedule_versions
    WHEN NEW.client_id=11 AND NEW.status='disabled' BEGIN UPDATE suite_customer_sync_bindings SET source_version=2
    WHERE tenant_id=NEW.tenant_id AND client_id=NEW.client_id; END");
$changedBinding = weekly_run($db, $change);
weekly_check($changedBinding['counts'] === ['error' => 1] && managed_weekly_report_state($db, 1, 11)['version_no'] === 3,
    'a source change between the two commits leaves the client off without pinning old evidence');

// Execute the shipped CLI with a stand-in bootstrap in a disposable directory. No installation settings are loaded.
$root = sys_get_temp_dir() . '/managed-weekly-test-' . bin2hex(random_bytes(8));
mkdir($root . '/cron', 0700, true);
mkdir($root . '/lib', 0700);
try {
    $cliDb = weekly_worker_db();
    weekly_worker_client($cliDb, 11);
    weekly_worker_client($cliDb, 12);
    $cliDb->prepare('VACUUM INTO ?')->execute([$root . '/fixture.sqlite']);
    copy(__DIR__ . '/../cron/managed_weekly_reports.php', $root . '/cron/managed_weekly_reports.php');
    file_put_contents($root . '/lib/managed_weekly_reports.php', '<?php require_once '
        . var_export(realpath(__DIR__ . '/../lib/managed_weekly_reports.php'), true) . ';');
    file_put_contents($root . '/lib/bootstrap.php', <<<'PHP'
<?php
function cfg($key, $default) {
    global $argv;
    if ($argv[1] === 'disabled' || $key !== 'business_reports') return $default;
    return ['managed_clients_enrollment_enabled'=>true,
        'managed_clients_actors'=>in_array($argv[1], ['refused','lines','error'], true) ? ['one'=>101] : []];
}
function db() {
    global $argv;
    if ($argv[1] === 'disabled' || $argv[1] === 'exception') throw new RuntimeException('private@example.test');
    $fixture = in_array($argv[1], ['lines','error'], true);
    $pdo = new PDO($fixture ? 'sqlite:' . dirname(__DIR__) . '/fixture.sqlite' : 'sqlite::memory:');
    $pdo->sqliteCreateFunction('GET_LOCK', static fn() => $argv[1] === 'busy' ? 0 : 1, 2);
    $pdo->sqliteCreateFunction('RELEASE_LOCK', static fn() => 1, 1);
    if (!$fixture) {
        $pdo->prepare('CREATE TABLE tenants (id INTEGER, slug TEXT)')->execute();
        $pdo->prepare('CREATE TABLE users (id INTEGER, tenant_id INTEGER, is_active INTEGER, role TEXT)')->execute();
    } elseif ($argv[1] === 'error') {
        $pdo->prepare('UPDATE suite_customer_sync_bindings SET customer_id=? WHERE tenant_id=? AND client_id=?')
            ->execute(['private@example.test',1,11]);
    }
    return $pdo;
}
PHP);
    foreach (['disabled'=>0, 'busy'=>0, 'clean'=>0, 'refused'=>1, 'lines'=>0, 'error'=>1, 'exception'=>1] as $mode => $exit) {
        $process = proc_open([PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . $root . '/php-errors.log',
            $root . '/cron/managed_weekly_reports.php', $mode],
            [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $log = is_file($root . '/php-errors.log') ? file_get_contents($root . '/php-errors.log') : '';
        $output = $stdout . $stderr . $log;
        weekly_check(proc_close($process) === $exit && !str_contains($output, '@') && !str_contains($output, 'private-')
            && !str_contains($output, 'Private client') && !str_contains($output, '10000000-'), "runner status and output privacy for $mode");
        if ($mode === 'disabled') weekly_check(trim($stdout) === 'managed_weekly_reports: disabled' && $stderr === '', 'default runner output');
        if ($mode === 'busy') weekly_check(str_contains($stdout, 'busy'), 'lock contention reported');
        if ($mode === 'exception') weekly_check(preg_match('/^managed_weekly_reports: refused [0-9a-f]{64}$/D', trim($stderr)) === 1, 'hashed fatal error');
        if (in_array($mode, ['clean','refused'], true)) {
            $summary = json_decode(trim($stdout), true, 8, JSON_THROW_ON_ERROR);
            weekly_check(isset($summary['counts']) && ($summary['counts']['tenant_refused'] ?? 0) === ($mode === 'refused' ? 1 : 0), 'runner JSON counts');
        }
        if ($mode === 'lines' || $mode === 'error') {
            $lines = array_map(static fn(string $line) => json_decode($line, true, 8, JSON_THROW_ON_ERROR), explode("\n", trim($stdout)));
            $summary = array_shift($lines);
            $expected = $mode === 'lines' ? ['unavailable' => 2] : ['error' => 1, 'unavailable' => 1];
            weekly_check($stderr === '' && count($lines) === 2 && $summary['counts'] === $expected
                && array_count_values(array_column($lines, 'outcome')) === $expected, 'actual CLI summary matches per-client JSON');
            foreach ($lines as $line) {
                weekly_check(array_keys($line) === ['customer_id_sha256','outcome']
                    && preg_match('/^[0-9a-f]{64}$/D', $line['customer_id_sha256']) === 1, 'actual CLI prints only a hash and outcome');
            }
        }
    }
    // Exercise the deployed Bash command on Linux with a disposable lock, a short timeout and a local log sink.
    if (PHP_OS_FAMILY === 'Linux') {
        $cronLines = file(__DIR__ . '/../../deploy/safeharbor-managed-weekly-reports.cron', FILE_IGNORE_NEW_LINES);
        $jobs = array_values(preg_grep('/^[0-9*]/', $cronLines));
        $prefix = '50 * * * * eightwest-safeharbor ';
        weekly_check(count($jobs) === 1 && str_starts_with($jobs[0], $prefix) && !str_contains($jobs[0], '%'), 'one hourly cron command');
        $lockFile = $root . '/deploy.lock';
        foreach ([124 => '', 137 => 'trap "" TERM; '] as $timeoutStatus => $signalSetup) {
            $child = $signalSetup . 'if /usr/bin/flock --exclusive --nonblock ' . escapeshellarg($lockFile)
                . ' /usr/bin/true; then exit 64; fi; echo partial-worker-output; exec /usr/bin/sleep 3';
            $command = strtr(substr($jobs[0], strlen($prefix)), [
                '/var/lib/safeharbor-report-scheduler/business-reports-deploy.lock' => escapeshellarg($lockFile),
                '/usr/bin/php /srv/8west/apps/safeharbor/current/cron/managed_weekly_reports.php' => '/usr/bin/bash -c ' . escapeshellarg($child),
                '--signal=TERM --kill-after=5 300 ' => '--signal=TERM --kill-after=0.2 1 ',
                '/usr/bin/logger' => 'capture_log',
            ]);
            weekly_check(!str_contains($command, '/srv/') && !str_contains($command, '/var/lib/'), 'cron fixture uses only disposable paths');
            $process = proc_open(['/usr/bin/bash', '-c', 'capture_log() { echo "$*"; cat; }' . "\n" . $command],
                [1 => ['pipe','w'], 2 => ['redirect',1]], $pipes);
            $log = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            weekly_check(proc_close($process) === $timeoutStatus && str_contains($log, '--priority user.err')
                && str_contains($log, 'partial-worker-output') && str_contains($log, "timed out with status $timeoutStatus"),
                'cron logs and returns the timeout status even after partial output');
            $exclusive = proc_open(['/usr/bin/flock', '--exclusive', '--nonblock', $lockFile, '/usr/bin/true'], [], $pipes);
            weekly_check(proc_close($exclusive) === 0, 'an exclusive deploy lock is available after the timeout');
        }
    }
} finally {
    unlink($root . '/cron/managed_weekly_reports.php');
    unlink($root . '/lib/managed_weekly_reports.php');
    unlink($root . '/lib/bootstrap.php');
    unlink($root . '/fixture.sqlite');
    if (is_file($root . '/php-errors.log')) unlink($root . '/php-errors.log');
    if (is_file($root . '/deploy.lock')) unlink($root . '/deploy.lock');
    rmdir($root . '/cron');
    rmdir($root . '/lib');
    rmdir($root);
}
echo "Managed weekly report checks passed.\n";
