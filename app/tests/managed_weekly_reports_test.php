<?php
/** Staff weekly-report switch against an isolated SQLite database. */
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
echo "Managed weekly report checks passed.\n";
