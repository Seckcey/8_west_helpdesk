<?php
/** Tenant-scoped staff controls and hourly contact reconciliation for managed weekly reports. */
declare(strict_types=1);
require_once __DIR__ . '/business_reports.php';
require_once __DIR__ . '/managed_customer_activation.php';
require_once __DIR__ . '/managed_customer_id_evidence.php';

const MWR_REASON_PREPARED = 'Prepared from the weekly report address saved in 8 West ID. Off until staff turn it on.';
const MWR_REASON_CHANGED = 'The weekly report address changed in 8 West ID. Off until staff turn it on.';
const MWR_REASON_REMOVED = '8 West ID no longer has a weekly report address. Turned off automatically.';
const MWR_REASON_CONFLICT = '8 West ID address evidence did not match. Turned off automatically.';
const MWR_REASON_ADOPTED = 'Moved to the all-managed-clients mode. Off until staff turn it on.';
const MWR_REASON_STAFF_ON = 'Turned on by staff on the client page.';
const MWR_REASON_STAFF_OFF = 'Turned off by staff on the client page.';

function managed_weekly_report_notice(string $code): ?string
{
    return match ($code) {
        'on' => 'Weekly reports are on for this client.',
        'off' => 'Weekly reports are off for this client.',
        'stale' => 'Weekly report settings changed. Refresh the client page and try again.',
        'address' => 'Confirm the weekly report address in 8 West ID before turning reports on.',
        'other_active' => 'Another weekly report schedule is on for this client. Turn it off first.',
        'not_ready' => 'Weekly reports for all managed clients are not switched on yet.',
        'refused' => 'The weekly report setting could not be changed.',
        default => null,
    };
}

function managed_weekly_report_result(string $code): array
{
    return [
        'ok' => in_array($code, ['on', 'off'], true),
        'code' => $code,
        'message' => managed_weekly_report_notice($code),
    ];
}

function managed_weekly_report_state_label(string $state): string
{
    return match ($state) {
        'on' => 'On', 'off' => 'Off', default => 'Not set up',
    };
}

/** Older schedule reasons and display names can contain addresses entered by staff. */
function managed_weekly_report_staff_text(string $text): string
{
    return preg_replace('/[^\s<>]+@[^\s<>]+/u', '[email]', $text) ?? '';
}

function managed_weekly_report_change_text(array $state): string
{
    $when = empty($state['changed_at']) ? '' : $state['changed_at'] . ' UTC';
    $who = (string)($state['changed_by'] ?? '');
    $change = trim(($state['reason'] ?? '') . ' ' . $when . ($who === '' ? '' : ', ' . $who));
    return managed_weekly_report_staff_text($change);
}

function managed_weekly_report_last_text(array $report): string
{
    return $report['period_end'] . ' UTC · ' . ucfirst($report['status'] ?? 'status unavailable');
}

function managed_weekly_report_tenant_slug(PDO $pdo, int $tenantId): ?string
{
    $query = $pdo->prepare('SELECT slug FROM tenants WHERE id = ?');
    $query->execute([$tenantId]);
    $slug = $query->fetchColumn();
    return is_string($slug) ? $slug : null;
}

/** Staff page visibility uses tenant enrollment even before sending is enabled. */
function managed_weekly_report_tenant_configured(PDO $pdo, int $tenantId, ?array $rawConfig = null): bool
{
    try {
        $config = business_report_config($rawConfig);
    } catch (BusinessReportException) {
        return false;
    }
    return $config['managed_clients_actors'] !== []
        && isset($config['managed_clients_actors'][managed_weekly_report_tenant_slug($pdo, $tenantId)]);
}

function managed_weekly_report_state_row(?array $row): array
{
    $state = match (true) {
        $row === null => 'not_linked',
        $row['version_no'] === null => 'not_set_up',
        $row['schedule_status'] === 'active' => 'on',
        default => 'off',
    };
    return [
        'state' => $state,
        'schedule_key' => $row === null ? null : managed_customer_activation_schedule_key($row['customer_id']),
        'version_no' => (int)($row['version_no'] ?? 0),
        'canary' => isset($row['canary']) ? (int)$row['canary'] : null,
        'recipient_email' => $row['recipient_email'] ?? null,
        'never_on' => (int)($row['ever_on'] ?? 0) === 0,
        'changed_at' => $row['changed_at'] ?? null,
        'changed_by' => $row['changed_by'] ?? null,
        'reason' => $row['reason'] ?? null,
        'other_active_keys' => (int)($row['active_keys'] ?? 0) - ($state === 'on' ? 1 : 0),
        'last_report' => isset($row['period_end']) ? ['period_end' => $row['period_end'], 'status' => $row['delivery_status']] : null,
    ];
}

/** Compare the exact bytes of the canonical key across the UUID and schedule column collations. */
function managed_weekly_report_key_match(PDO $pdo): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'v.schedule_key = (? || b.customer_id) COLLATE BINARY'
        : 'CAST(v.schedule_key AS BINARY) = CONCAT(CAST(? AS BINARY), CAST(b.customer_id AS BINARY))';
}

/** One read for a tenant's list, or the same projection restricted to a single client's card. */
function managed_weekly_report_clients(PDO $pdo, int $tenantId, ?int $clientId = null): array
{
    $scheduleKeyMatch = managed_weekly_report_key_match($pdo);
    $params = [MANAGED_CUSTOMER_ACTIVATION_PREFIX, $tenantId, BUSINESS_REPORT_MASTER_CUSTOMER_ID];
    $clientFilter = '';
    if ($clientId !== null) {
        $clientFilter = ' AND b.client_id = ?';
        $params[] = $clientId;
    }
    $query = $pdo->prepare(
        "SELECT b.client_id, c.name AS client_name, b.customer_id, b.status, s.version_no, s.status AS schedule_status,
                s.canary, s.recipient_email, s.created_at AS changed_at, u.full_name AS changed_by, s.reason,
                EXISTS (SELECT 1 FROM business_report_schedule_versions past
                         WHERE past.tenant_id = b.tenant_id AND past.client_id = b.client_id
                           AND past.schedule_key = s.schedule_key AND past.status = 'active') AS ever_on,
                (SELECT COUNT(*) FROM business_report_schedule_versions v
                  WHERE v.tenant_id = b.tenant_id AND v.client_id = b.client_id AND v.status = 'active'
                    AND NOT EXISTS (SELECT 1 FROM business_report_schedule_versions newer
                                     WHERE newer.tenant_id = v.tenant_id AND newer.schedule_key = v.schedule_key
                                       AND newer.version_no > v.version_no)) AS active_keys,
                a.period_end, d.status AS delivery_status
           FROM suite_customer_sync_bindings b
           JOIN clients c ON c.tenant_id = b.tenant_id AND c.id = b.client_id
           LEFT JOIN business_report_schedule_versions s ON s.tenant_id = b.tenant_id AND s.client_id = b.client_id
            AND s.id = (SELECT v.id FROM business_report_schedule_versions v
                         WHERE v.tenant_id = b.tenant_id AND v.client_id = b.client_id AND {$scheduleKeyMatch}
                         ORDER BY v.version_no DESC LIMIT 1)
           LEFT JOIN users u ON u.tenant_id = s.tenant_id AND u.id = s.created_by_user_id
           LEFT JOIN business_report_archives a ON a.tenant_id = b.tenant_id
            AND a.id = (SELECT ar.id FROM business_report_archives ar
                         WHERE ar.tenant_id = b.tenant_id AND ar.client_id = b.client_id
                         ORDER BY ar.period_end DESC, ar.id DESC LIMIT 1)
           LEFT JOIN business_report_deliveries d ON d.tenant_id = a.tenant_id AND d.archive_id = a.id
          WHERE b.tenant_id = ? AND b.customer_id <> ?{$clientFilter}
          ORDER BY c.name, b.client_id"
    );
    $query->execute($params);
    $clients = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $clients[] = ['client_id' => (int)$row['client_id'], 'client_name' => $row['client_name'], 'status' => $row['status']]
            + managed_weekly_report_state_row($row);
    }
    return $clients;
}

function managed_weekly_report_state(PDO $pdo, int $tenantId, int $clientId): array
{
    return managed_weekly_report_clients($pdo, $tenantId, $clientId)[0] ?? managed_weekly_report_state_row(null);
}

/** A null list is hidden. An enrolled tenant with no clients sees zero counts. */
function managed_weekly_report_list_for_staff(PDO $pdo, int $tenantId, string $role, ?array $rawConfig = null): ?array
{
    if (!in_array($role, ['owner', 'admin'], true) || !managed_weekly_report_tenant_configured($pdo, $tenantId, $rawConfig)) {
        return null;
    }
    return managed_weekly_report_clients($pdo, $tenantId);
}

/** A linked client with any schedule history keeps its card even with missing or invalid settings. */
function managed_weekly_report_card_state(PDO $pdo, int $tenantId, int $clientId, ?array $rawConfig = null): ?array
{
    $configured = managed_weekly_report_tenant_configured($pdo, $tenantId, $rawConfig);
    if (!$configured) {
        try {
            $history = $pdo->prepare('SELECT 1 FROM business_report_schedule_versions WHERE tenant_id = ? AND client_id = ? LIMIT 1');
            $history->execute([$tenantId, $clientId]);
            if ($history->fetchColumn() === false) return null;
        } catch (PDOException $error) {
            // Older installations without report tables have no schedule history to display.
            if ($error->getCode() === '42S02' || ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                && str_contains($error->getMessage(), 'no such table: business_report_schedule_versions'))) {
                return null;
            }
            throw $error;
        }
    }
    $state = managed_weekly_report_state($pdo, $tenantId, $clientId);
    return $state['state'] === 'not_linked' ? null : $state + ['configured' => $configured];
}

/** @return array{ok:bool,code:string,message:string} */
function managed_weekly_report_set(
    PDO $pdo, int $tenantId, int $clientId, int $actorUserId, bool $on, int $expectedVersion, ?array $rawConfig = null
): array {
    $slug = managed_weekly_report_tenant_slug($pdo, $tenantId);
    if ($slug === null) return managed_weekly_report_result('refused');
    try {
        $actor = business_report_actor($pdo, $slug, $actorUserId);
    } catch (BusinessReportException) {
        return managed_weekly_report_result('refused');
    }
    if ((int)$actor['tenant_id'] !== $tenantId) return managed_weekly_report_result('refused');

    try {
        if (!$on) {
            $active = $pdo->prepare(
                "SELECT s.schedule_key, s.version_no FROM suite_customer_sync_bindings b
                   LEFT JOIN business_report_schedule_versions s ON s.tenant_id = b.tenant_id
                    AND s.client_id = b.client_id AND s.status = 'active'
                    AND NOT EXISTS (SELECT 1 FROM business_report_schedule_versions newer
                                     WHERE newer.tenant_id = s.tenant_id AND newer.schedule_key = s.schedule_key
                                       AND newer.version_no > s.version_no)
                  WHERE b.tenant_id = ? AND b.client_id = ? AND b.customer_id <> ?
                  ORDER BY s.schedule_key"
            );
            $params = [$tenantId, $clientId, BUSINESS_REPORT_MASTER_CUSTOMER_ID];
            $active->execute($params);
            $rows = $active->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) return managed_weekly_report_result('refused');
            if ($rows[0]['schedule_key'] === null) return managed_weekly_report_result('off');
            foreach ($rows as $row) {
                try {
                    business_report_transition_schedule($pdo, $slug, $row['schedule_key'], (int)$row['version_no'],
                        'disabled', $actorUserId, MWR_REASON_STAFF_OFF);
                } catch (BusinessReportConflictException) {
                    // Another transition won. Check the actual remaining active keys after stopping the rest.
                }
            }
            $active->execute($params);
            $remaining = $active->fetch(PDO::FETCH_ASSOC);
            if ($remaining === false) return managed_weekly_report_result('refused');
            return managed_weekly_report_result($remaining['schedule_key'] === null ? 'off' : 'stale');
        }

        $state = managed_weekly_report_state($pdo, $tenantId, $clientId);
        if ($state['version_no'] !== $expectedVersion) return managed_weekly_report_result('stale');
        if ($state['state'] !== 'off') return managed_weekly_report_result('refused');
        if (in_array($state['reason'], [MWR_REASON_REMOVED, MWR_REASON_CONFLICT], true)) return managed_weekly_report_result('address');
        if ($state['other_active_keys'] > 0) return managed_weekly_report_result('other_active');

        $config = business_report_config($rawConfig);
        $schedule = $state + ['tenant_id' => $tenantId, 'tenant_slug' => $slug];
        // This staff ON is specifically for the managed lane, even if the old lists admit the same key.
        if (!$config['managed_clients_enabled'] || $config['canary_only']
            || !business_report_managed_client_schedule_allowed($pdo, $schedule, $config)) {
            return managed_weekly_report_result('not_ready');
        }
        business_report_transition_schedule($pdo, $slug, $state['schedule_key'], $expectedVersion,
            'active', $actorUserId, MWR_REASON_STAFF_ON, $config);
        return managed_weekly_report_result('on');
    } catch (BusinessReportConflictException) {
        return managed_weekly_report_result('stale');
    } catch (BusinessReportGateException) {
        return managed_weekly_report_result($on ? 'not_ready' : 'refused');
    } catch (BusinessReportException) {
        return managed_weekly_report_result('refused');
    }
}

/** Only a verified schema-2 answer carries evidence. A single exact unsigned 409 denotes absence. */
function managed_weekly_reports_probe(string $customerId, array $idConfig, ?callable $transport = null, ?int $now = null): array
{
    $transport ??= 'id_report_contact_curl';
    $absent = false;
    $observe = static function (string $url, array $headers, string $request, int $timeout, int $limit) use ($transport, &$absent) {
        $reply = $transport($url, $headers, $request, $timeout, $limit);
        if (is_array($reply) && ($reply['status'] ?? null) === 409 && is_array($reply['headers'] ?? null)
            && (!array_key_exists('effective_url', $reply) || $reply['effective_url'] === $url)
            && (!array_key_exists('redirect_count', $reply) || $reply['redirect_count'] === 0)
            && is_string($reply['body'] ?? null) && strlen($reply['body']) <= $limit) {
            $body = $reply['body'];
            $document = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            $absent = is_array($document) && ($document['ok'] ?? null) === false
                && ($document['error'] ?? null) === 'contact unavailable' && id_report_contact_member_count($body) === 2;
        }
        return $reply;
    };
    try {
        $evidence = managed_customer_id_evidence_fetch($customerId, $idConfig, $observe, $now);
        return ['state' => 'ok', 'evidence' => $evidence];
    } catch (Throwable) {
        return ['state' => $absent ? 'no_contact' : 'unavailable', 'evidence' => null];
    }
}

function managed_weekly_reports_contact(array $evidence): array
{
    return business_report_id_contact_validate([
        'tenant_key' => $evidence['tenant_key'], 'tenant_slug' => $evidence['tenant_slug'],
        'contact_version' => $evidence['contact_version'], 'recipient_email' => $evidence['recipient_email'],
        'generated_at' => str_replace(' ', 'T', $evidence['generated_at_db']) . 'Z',
        'generated_at_db' => $evidence['generated_at_db'], 'request_nonce_sha256' => $evidence['request_nonce_sha256'],
        'response_sha256' => $evidence['response_sha256'],
    ], null);
}

const MWR_MAX_PROBES = 60;
const MWR_RUN_SECONDS = 240;
const MWR_LOCK = 'safeharbor_managed_weekly_reports_v1';

/** The optional client filter repeats the same read after an external probe, before a write. */
function managed_weekly_reports_bindings(PDO $pdo, int $tenantId, ?int $clientId = null): array
{
    $keyMatch = managed_weekly_report_key_match($pdo);
    $params = [MANAGED_CUSTOMER_ACTIVATION_PREFIX, $tenantId, BUSINESS_REPORT_MASTER_CUSTOMER_ID];
    $filter = '';
    if ($clientId !== null) {
        $filter = ' AND b.client_id = ?';
        $params[] = $clientId;
    }
    $query = $pdo->prepare(
        "SELECT b.tenant_id, b.client_id, b.customer_id, b.source_version, b.last_event_id,
                s.id AS schedule_id, s.version_no, s.status AS schedule_status, s.canary, s.reason,
                s.recipient_email, s.definition_version_id, s.schedule_timezone
           FROM suite_customer_sync_bindings b
           LEFT JOIN business_report_schedule_versions s ON s.tenant_id = b.tenant_id
            AND s.id = (SELECT v.id FROM business_report_schedule_versions v
                         WHERE v.tenant_id = b.tenant_id AND v.client_id = b.client_id AND {$keyMatch}
                         ORDER BY v.version_no DESC LIMIT 1)
          WHERE b.tenant_id = ? AND b.customer_id <> ? AND b.status = 'active'{$filter}
          ORDER BY b.customer_id"
    );
    $query->execute($params);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

/** Check the immutable scope and the same client-wide contact history used by preparation before stopping a canary. */
function managed_weekly_reports_adoption_allowed(PDO $pdo, array $row, string $key, array $contact): bool
{
    $tenantId = (int)$row['tenant_id'];
    $exactKey = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'schedule_key = ? COLLATE BINARY' : 'CAST(schedule_key AS BINARY) = CAST(? AS BINARY)';
    $scope = $pdo->prepare("SELECT contact_scope FROM business_report_contact_scope_bindings WHERE tenant_id = ? AND $exactKey");
    $scope->execute([$tenantId, $key]);
    if ($scope->fetchColumn() !== BUSINESS_REPORT_CONTACT_SCOPE_CLIENT) return false;

    $history = $pdo->prepare(
        'SELECT b.id_tenant_key, b.id_tenant_slug, s.contact_version, s.recipient_email
           FROM business_report_id_client_bindings b
           JOIN business_report_id_client_contact_snapshots s ON s.tenant_id = b.tenant_id
            AND s.client_id = b.client_id AND s.id_tenant_key = b.id_tenant_key
          WHERE b.tenant_id = ? AND b.client_id = ? ORDER BY s.contact_version DESC, s.id DESC LIMIT 1'
    );
    $history->execute([$tenantId, (int)$row['client_id']]);
    $pin = $history->fetch(PDO::FETCH_ASSOC);
    if (!$pin || $pin['id_tenant_key'] !== $contact['tenant_key'] || $pin['id_tenant_slug'] !== $contact['tenant_slug']
        || (int)$row['definition_version_id'] !== $row['definition_id']
        || $row['schedule_timezone'] !== MANAGED_CUSTOMER_ACTIVATION_TIMEZONE
        || $contact['contact_version'] < (int)$pin['contact_version']
        || ($contact['contact_version'] === (int)$pin['contact_version'] && $contact['recipient_email'] !== $pin['recipient_email'])) {
        throw new BusinessReportConflictException('Canary preparation conflicts with the existing binding.');
    }
    return true;
}

/** Re-read the source event at each write boundary. The ID request can outlive its original binding. */
function managed_weekly_reports_current_binding(PDO $pdo, array $row): ?array
{
    $tenantId = (int)$row['tenant_id'];
    $clientId = (int)$row['client_id'];
    $current = managed_weekly_reports_bindings($pdo, $tenantId, $clientId)[0] ?? null;
    if (!$current || $current['customer_id'] !== $row['customer_id'] || $current['source_version'] !== $row['source_version']
        || $current['last_event_id'] !== $row['last_event_id'] || !managed_customer_operational($pdo, $tenantId, $clientId)) {
        return null;
    }
    return $current;
}

/** Reconcile one pre-probed schedule. Disable and prepare deliberately have separate commits. */
function managed_weekly_reports_reconcile(
    PDO $pdo, array $row, array $answer, bool $allowRemoval, callable $clock, float $deadline
): string
{
    $active = $row['schedule_status'] === 'active';
    $canary = (int)$row['canary'] === 1;
    $tenantId = (int)$row['tenant_id'];
    $clientId = (int)$row['client_id'];
    $key = managed_customer_activation_schedule_key($row['customer_id']);
    if ($answer['state'] === 'unavailable') return 'unavailable';
    if ($answer['state'] === 'no_contact') {
        if (!$active || $canary) return 'no_address';
        if (!$allowRemoval) return 'deferred';
    }
    $evidence = $answer['evidence'] ?? null;
    if ($answer['state'] === 'ok' && (($evidence['customer_id'] ?? null) !== $row['customer_id']
        || ($evidence['source_version'] ?? null) !== (int)$row['source_version']
        || ($evidence['customer_event_id'] ?? null) !== $row['last_event_id'])) return 'mismatch';

    $current = managed_weekly_reports_current_binding($pdo, $row);
    if ($current === null) return 'mismatch';
    if ($current['schedule_id'] !== $row['schedule_id']) {
        throw new BusinessReportConflictException('Schedule changed during the probe.');
    }
    if ($answer['state'] === 'no_contact') {
        $outcome = 'removed';
        $reason = MWR_REASON_REMOVED;
    } else {
        $contact = managed_weekly_reports_contact($evidence);
        if ($row['schedule_id'] === null) {
            // A case-insensitive MySQL unique key may already belong to a differently spelled schedule.
            if (business_report_latest_schedule($pdo, $tenantId, $key) !== null) return 'mismatch';
            $outcome = 'prepared';
            $reason = MWR_REASON_PREPARED;
        } elseif ($canary) {
            if (!managed_weekly_reports_adoption_allowed($pdo, $row, $key, $contact)) return 'scope_refused';
            $outcome = 'adopted';
            $reason = MWR_REASON_ADOPTED;
        } else {
            $pin = business_report_latest_id_client_contact_for_key($pdo, $tenantId, $key);
            if ($pin === null) throw new BusinessReportGateException('Managed report contact snapshot is missing.');
            $version = (int)$pin['contact_version'];
            $sameAddress = $row['recipient_email'] === $contact['recipient_email'];
            if ($contact['contact_version'] < $version || ($contact['contact_version'] === $version && !$sameAddress)) {
                if (!$active) return 'conflict';
                $outcome = 'conflict';
                $reason = MWR_REASON_CONFLICT;
            } elseif (!$sameAddress) {
                $outcome = 'changed';
                $reason = MWR_REASON_CHANGED;
            } elseif (!$active && in_array($row['reason'], [MWR_REASON_REMOVED, MWR_REASON_CONFLICT], true)) {
                $outcome = 'prepared';
                $reason = MWR_REASON_PREPARED;
            } else {
                return 'unchanged';
            }
        }
    }

    if ($clock() >= $deadline) return 'deferred';
    if ($active) {
        $disabled = business_report_transition_schedule($pdo, $row['tenant_slug'], $key, (int)$row['version_no'],
            'disabled', $row['actor_id'], $reason);
        if ($outcome === 'removed' || $outcome === 'conflict') return $outcome;
        if ($clock() >= $deadline) return 'deferred';
        $current = managed_weekly_reports_current_binding($pdo, $row);
        if ($current === null || (int)$current['schedule_id'] !== (int)$disabled['schedule']['id']) {
            throw new BusinessReportConflictException('Source or schedule changed after disable.');
        }
        if ($clock() >= $deadline) return 'deferred';
    }
    business_report_prepare_customer_schedule_from_id($pdo, $row['tenant_slug'], $key, $clientId, $row['definition_id'],
        $row['customer_id'], $contact, MANAGED_CUSTOMER_ACTIVATION_TIMEZONE, MANAGED_CUSTOMER_ACTIVATION_WEEKDAY,
        MANAGED_CUSTOMER_ACTIVATION_LOCAL_TIME, false, $row['actor_id'], $reason);
    return $outcome;
}

function managed_weekly_reports_record(array &$result, string $outcome, ?string $uuid = null, ?Throwable $error = null): void
{
    $result['counts'][$outcome] = ($result['counts'][$outcome] ?? 0) + 1;
    if ($uuid !== null) $result['clients'][] = ['customer_id_sha256' => hash('sha256', $uuid), 'outcome' => $outcome];
    if ($error !== null) {
        $class = hash('sha256', $error::class);
        $result['error_classes'][$class] = ($result['error_classes'][$class] ?? 0) + 1;
    }
}

/** Resolve only configured tenants. Pin the current binding and schedule version before contacting ID. */
function managed_weekly_reports_candidates(PDO $pdo, array $config, array &$result, callable $clock, float $deadline): array
{
    require_once __DIR__ . '/suite_managed_provider.php';
    $candidates = [];
    foreach ($config['managed_clients_actors'] as $slug => $actorId) {
        if ($clock() >= $deadline) return [];
        try {
            $actor = business_report_actor($pdo, $slug, $actorId);
        } catch (BusinessReportGateException) {
            managed_weekly_reports_record($result, 'tenant_refused');
            continue;
        }
        $tenantId = (int)$actor['tenant_id'];
        if ($actor['tenant_slug'] !== $slug || suite_managed_provider_enrolled($pdo, $tenantId)) {
            managed_weekly_reports_record($result, 'tenant_refused');
            continue;
        }
        $definition = $pdo->prepare('SELECT * FROM business_report_definition_versions
            WHERE tenant_id = ? AND definition_key = ? AND version_no = ?');
        $definition->execute([$tenantId, BUSINESS_REPORT_DEFINITION_KEY, BUSINESS_REPORT_CONTRACT_VERSION_V3]);
        $v3 = $definition->fetch(PDO::FETCH_ASSOC);
        if (!$v3 || !business_report_definition_supported($v3)) {
            managed_weekly_reports_record($result, 'tenant_refused');
            continue;
        }
        foreach (managed_weekly_reports_bindings($pdo, $tenantId) as $row) {
            if ($clock() >= $deadline) return [];
            try {
                if (!managed_customer_operational($pdo, $tenantId, (int)$row['client_id'])) continue;
                $key = managed_customer_activation_schedule_key($row['customer_id']);
                $candidates[] = $row + ['tenant_slug' => $slug, 'actor_id' => $actorId, 'definition_id' => (int)$v3['id'],
                    'hand_listed' => (int)$row['canary'] === 1 && in_array($key, $config['schedule_keys'], true)];
            } catch (Throwable $error) {
                managed_weekly_reports_record($result, 'error', $row['customer_id'], $error);
            }
        }
    }
    usort($candidates, static fn(array $a, array $b): int => strcmp($a['customer_id'], $b['customer_id']));
    return $candidates;
}

/** The clock is monotonic. Wall time determines only the hourly rotation. */
function managed_weekly_reports_run(
    PDO $pdo, array $rawReportConfig, array $idConfig, ?callable $probe = null, ?int $now = null, ?callable $clock = null
): array {
    if (($rawReportConfig['managed_clients_enrollment_enabled'] ?? false) !== true) return ['disabled' => true];
    $result = ['counts' => [], 'clients' => [], 'suspicious' => false, 'error_classes' => []];
    $clock ??= static fn(): float => hrtime(true) / 1e9;
    $deadline = $clock() + MWR_RUN_SECONDS;
    $now ??= time();
    $probe ??= 'managed_weekly_reports_probe';
    $clients = managed_weekly_reports_candidates($pdo, business_report_config($rawReportConfig), $result, $clock, $deadline);
    if ($clock() >= $deadline) {
        managed_weekly_reports_record($result, 'deferred');
        return $result;
    }
    if (!$clients) return $result;
    $start = intdiv($now, 3600) % count($clients);
    $rotated = array_merge(array_slice($clients, $start), array_slice($clients, 0, $start));
    $isActive = static fn(array $row): bool => $row['schedule_status'] === 'active' && (int)$row['canary'] === 0;
    $eligibilityComplete = empty($result['counts']['error']);
    $allActive = count(array_filter($rotated, $isActive));
    // Include every active pin first when it fits. For larger cohorts rotate the entire window
    // so an inactive client still gets a turn; an incomplete all-absent sample cannot authorize removal.
    if ($allActive >= MWR_MAX_PROBES) $rotated = array_slice($rotated, 0, MWR_MAX_PROBES);
    $active = array_values(array_filter($rotated, $isActive));
    $others = array_filter($rotated, static fn(array $row): bool => !$isActive($row));
    $attempts = 0;
    $read = static function (array $row) use ($probe, $idConfig, &$attempts, $deadline, $clock): ?array {
        $seconds = (int)floor($deadline - $clock());
        if ($attempts >= MWR_MAX_PROBES || $seconds < 1) return null;
        $timeout = $idConfig['timeout_seconds'] ?? 10;
        if (is_int($timeout) && $timeout >= 1 && $timeout <= 30) $idConfig['timeout_seconds'] = min($seconds, $timeout);
        ++$attempts;
        $answer = $probe($row['customer_id'], $idConfig);
        if (!is_array($answer) || !in_array($answer['state'] ?? null, ['no_contact','unavailable','ok'], true)
            || ($answer['state'] === 'ok' && !is_array($answer['evidence'] ?? null))) {
            return ['state' => 'unavailable', 'evidence' => null];
        }
        return $answer;
    };
    $observed = [];
    $absent = 0;
    $hasVerifiedContact = false;
    foreach ($active as $row) {
        try {
            $answer = $read($row);
            if ($answer === null) break;
            if ($answer['state'] === 'no_contact') ++$absent;
            if ($answer['state'] === 'ok') $hasVerifiedContact = true;
            $observed[] = [$row, $answer];
        } catch (Throwable $error) {
            managed_weekly_reports_record($result, 'error', $row['customer_id'], $error);
        }
    }
    if ($attempts >= 3 && !$hasVerifiedContact) {
        $result['suspicious'] = true;
        foreach ($observed as [$row]) managed_weekly_reports_record($result, 'suspicious', $row['customer_id']);
        return $result;
    }
    $complete = count($observed) === count($active);
    $allowRemoval = $eligibilityComplete && $complete && ($allActive === count($active) || $absent < count($observed));
    $apply = static function (array $row, array $answer) use ($pdo, &$result, $allowRemoval, $clock, $deadline): void {
        try {
            $outcome = $clock() >= $deadline && $answer['state'] !== 'unavailable'
                ? 'deferred' : managed_weekly_reports_reconcile($pdo, $row, $answer, $allowRemoval, $clock, $deadline);
            managed_weekly_reports_record($result, $outcome, $row['customer_id']);
        } catch (Throwable $error) {
            managed_weekly_reports_record($result, 'error', $row['customer_id'], $error);
        }
    };
    foreach ($observed as [$row, $answer]) $apply($row, $answer);
    foreach ($others as $row) {
        if ($clock() >= $deadline) break;
        if ($row['hand_listed']) {
            managed_weekly_reports_record($result, 'hand_listed', $row['customer_id']);
            continue;
        }
        try {
            $answer = $read($row);
            if ($answer === null) break;
            $apply($row, $answer);
        } catch (Throwable $error) {
            managed_weekly_reports_record($result, 'error', $row['customer_id'], $error);
        }
    }
    return $result;
}

/** The scheduler lock is global across tenants and connections, including manual CLI runs. */
function managed_weekly_reports_locked_run(PDO $pdo, array $rawReportConfig, array $idConfig, ?callable $probe = null): array
{
    if (($rawReportConfig['managed_clients_enrollment_enabled'] ?? false) !== true) return ['disabled' => true];
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([MWR_LOCK]);
    if (business_report_advisory_lock_state($lock->fetchColumn()) === 'contended') return ['busy' => true];
    try {
        return managed_weekly_reports_run($pdo, $rawReportConfig, $idConfig, $probe);
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([MWR_LOCK]);
        business_report_advisory_lock_release($release->fetchColumn());
    }
}

function managed_weekly_reports_exit_code(array $result): int
{
    return !empty($result['suspicious']) || !empty($result['counts']['tenant_refused']) || !empty($result['counts']['error']) ? 1 : 0;
}
