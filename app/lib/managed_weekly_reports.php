<?php
/** Tenant-scoped staff views and transitions for managed weekly reports. */
declare(strict_types=1);
require_once __DIR__ . '/business_reports.php';
require_once __DIR__ . '/managed_customer_activation.php';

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

/** One read for a tenant's list, or the same projection restricted to a single client's card. */
function managed_weekly_report_clients(PDO $pdo, int $tenantId, ?int $clientId = null): array
{
    // The MySQL UUID is ascii_bin, while the bound prefix and stored key can have different collations.
    $scheduleKeyMatch = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'v.schedule_key = (? || b.customer_id) COLLATE BINARY'
        : 'CAST(v.schedule_key AS BINARY) = CONCAT(CAST(? AS BINARY), CAST(b.customer_id AS BINARY))';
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
