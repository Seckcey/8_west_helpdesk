<?php
/**
 * Customer-portal binding lifecycle and tenant-bound ticket workflows.
 *
 * The identity tenant slug is only a lookup key into an explicit operator
 * binding. It is never derived from a numeric claim, email, domain, client
 * name, or source key. After that one trust-resolution lookup, every portal
 * read is constrained by the resolved provider tenant and client together.
 */
declare(strict_types=1);

require_once __DIR__ . '/service_goals.php';
require_once __DIR__ . '/managed_customer_status.php';
require_once __DIR__ . '/portal_ticket_access.php';
require_once __DIR__ . '/ticket_mail_address.php';

class PortalDataException extends RuntimeException
{
}

final class PortalDataValidationException extends PortalDataException
{
}

final class PortalDataConflictException extends PortalDataException
{
}

final class PortalDataNotFoundException extends PortalDataException
{
}

final class PortalDataForbiddenException extends PortalDataException
{
}

const PORTAL_IDENTITY_TENANT_SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{0,63}$/D';
const PORTAL_FIXED_RESERVED_IDENTITY_TENANT_SLUGS = ['8west', 'internal'];
const PORTAL_CLIENT_ROLES = ['client_owner', 'client_admin', 'client_staff', 'client_viewer'];
const PORTAL_TICKET_WRITE_ROLES = ['client_owner', 'client_admin', 'client_staff'];
const PORTAL_TICKET_PRIORITIES = ['low', 'normal', 'high', 'urgent'];
const PORTAL_TICKET_BODY_MAX_CHARACTERS = 8000;
const PORTAL_REPORT_ARCHIVE_LIST_LIMIT = 24;

/** @return list<string> */
function portal_reserved_identity_tenant_slugs(?array $configured = null): array
{
    if ($configured === null) {
        $configured = function_exists('cfg')
            ? cfg('portal.reserved_identity_tenant_slugs', [])
            : [];
    }
    if (! is_array($configured) || ! array_is_list($configured)) {
        throw new PortalDataValidationException('The configured reserved identity tenant slugs are invalid.');
    }

    $reserved = PORTAL_FIXED_RESERVED_IDENTITY_TENANT_SLUGS;
    foreach ($configured as $slug) {
        if (! is_string($slug)
            || preg_match(PORTAL_IDENTITY_TENANT_SLUG_PATTERN, $slug) !== 1
            || strtolower($slug) !== $slug) {
            throw new PortalDataValidationException('The configured reserved identity tenant slugs are invalid.');
        }
        if (! in_array($slug, $reserved, true)) {
            $reserved[] = $slug;
        }
    }
    return $reserved;
}

function portal_identity_tenant_slug(string $input, ?array $configuredReserved = null): string
{
    $slug = trim($input);
    if ($slug === ''
        || $slug !== $input
        || strtolower($slug) !== $slug
        || preg_match(PORTAL_IDENTITY_TENANT_SLUG_PATTERN, $slug) !== 1) {
        throw new PortalDataValidationException(
            'Identity tenant slug must already be normalized lowercase ASCII (letters, numbers, and hyphens).'
        );
    }
    if (in_array($slug, portal_reserved_identity_tenant_slugs($configuredReserved), true)) {
        throw new PortalDataValidationException('That identity tenant slug is reserved and cannot be mapped.');
    }
    return $slug;
}

function portal_transition_reason(string $input): string
{
    $reason = trim($input);
    if ($reason === '' || mb_strlen($reason) > 500) {
        throw new PortalDataValidationException('A transition reason between 1 and 500 characters is required.');
    }
    return $reason;
}

/** @return array<string,mixed> */
function portal_mapping_target(PDO $pdo, int $tenantId, int $clientId, int $actorUserId): array
{
    if ($tenantId < 1 || $clientId < 1 || $actorUserId < 1) {
        throw new PortalDataValidationException('Provider tenant, client, and actor ids must be positive integers.');
    }
    $stmt = $pdo->prepare(
        "SELECT t.id AS tenant_id, t.slug AS provider_tenant_slug,
                c.id AS client_id, c.name AS client_name,
                u.id AS actor_user_id, u.role AS actor_role
           FROM tenants t
           JOIN clients c ON c.tenant_id = t.id AND c.id = :client_id
           JOIN users u ON u.tenant_id = t.id AND u.id = :actor_user_id
                        AND u.is_active = 1 AND u.role IN ('owner','admin')
          WHERE t.id = :tenant_id"
    );
    $stmt->execute([
        'tenant_id' => $tenantId,
        'client_id' => $clientId,
        'actor_user_id' => $actorUserId,
    ]);
    $row = $stmt->fetch();
    if (! is_array($row)) {
        throw new PortalDataForbiddenException(
            'The exact provider tenant/client target was not found, or the actor is not an active owner/admin in that tenant.'
        );
    }
    return $row;
}

function portal_binding_select_sql(): string
{
    return "SELECT b.id, b.identity_tenant_slug, b.tenant_id, b.client_id, b.status,
                   b.prepared_by_user_id, b.prepared_at, b.last_changed_by_user_id,
                   b.status_changed_at, b.status_reason,
                   t.slug AS provider_tenant_slug, c.name AS client_name
              FROM customer_portal_bindings b
              JOIN tenants t ON t.id = b.tenant_id
              JOIN clients c ON c.tenant_id = b.tenant_id AND c.id = b.client_id";
}

/**
 * Initial trust-resolution lookup. This is the only portal query that cannot
 * already bind provider tenant/client because discovering those exact ids is
 * the purpose of the explicit mapping. Callers immediately perform the exact
 * id-bound recheck before creating a local session.
 *
 * @return array<string,mixed>|null
 */
function portal_active_binding_by_identity(PDO $pdo, string $identityTenantSlug): ?array
{
    $slug = portal_identity_tenant_slug($identityTenantSlug);
    $stmt = $pdo->prepare(
        portal_binding_select_sql()
        . " WHERE b.identity_tenant_slug = :identity_tenant_slug
              AND b.status = 'active'
            LIMIT 1"
    );
    $stmt->execute(['identity_tenant_slug' => $slug]);
    $row = $stmt->fetch();
    if (!is_array($row)) return null;
    return managed_customer_operational($pdo, (int)$row['tenant_id'], (int)$row['client_id'])
        ? $row
        : null;
}

/** @return array<string,mixed>|null */
function portal_active_binding_recheck(
    PDO $pdo,
    int $bindingId,
    string $identityTenantSlug,
    int $tenantId,
    int $clientId,
): ?array {
    if ($bindingId < 1 || $tenantId < 1 || $clientId < 1) return null;
    $slug = portal_identity_tenant_slug($identityTenantSlug);
    $stmt = $pdo->prepare(
        portal_binding_select_sql()
        . " WHERE b.id = :binding_id
              AND b.identity_tenant_slug = :identity_tenant_slug
              AND b.tenant_id = :tenant_id
              AND b.client_id = :client_id
              AND b.status = 'active'
            LIMIT 1"
    );
    $stmt->execute([
        'binding_id' => $bindingId,
        'identity_tenant_slug' => $slug,
        'tenant_id' => $tenantId,
        'client_id' => $clientId,
    ]);
    $row = $stmt->fetch();
    if (!is_array($row)) return null;
    return managed_customer_operational($pdo, $tenantId, $clientId) ? $row : null;
}

/** @return array<string,mixed> */
function portal_inspect_binding(
    PDO $pdo,
    int $bindingId,
    string $identityTenantSlug,
    int $tenantId,
    int $clientId,
    bool $forUpdate = false,
): array {
    if ($bindingId < 1 || $tenantId < 1 || $clientId < 1) {
        throw new PortalDataValidationException('Binding, provider tenant, and client ids must be positive integers.');
    }
    $slug = portal_identity_tenant_slug($identityTenantSlug);
    $sql = portal_binding_select_sql()
        . " WHERE b.id = :binding_id
              AND b.identity_tenant_slug = :identity_tenant_slug
              AND b.tenant_id = :tenant_id
              AND b.client_id = :client_id
            LIMIT 1"
        . ($forUpdate ? ' FOR UPDATE' : '');
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        'binding_id' => $bindingId,
        'identity_tenant_slug' => $slug,
        'tenant_id' => $tenantId,
        'client_id' => $clientId,
    ]);
    $row = $stmt->fetch();
    if (! is_array($row)) {
        throw new PortalDataNotFoundException('No binding matched every expected identity/provider/client fact.');
    }
    return $row;
}

/** @return list<array<string,mixed>> */
function portal_binding_events(PDO $pdo, int $bindingId, int $tenantId, int $clientId): array
{
    $stmt = $pdo->prepare(
        'SELECT e.id, e.event_kind, e.actor_user_id, e.reason, e.snapshot_json, e.created_at
           FROM customer_portal_binding_events e
          WHERE e.binding_id = :binding_id
            AND e.tenant_id = :tenant_id
            AND e.client_id = :client_id
          ORDER BY e.id ASC'
    );
    $stmt->execute([
        'binding_id' => $bindingId,
        'tenant_id' => $tenantId,
        'client_id' => $clientId,
    ]);
    return $stmt->fetchAll();
}

/** @return array<string,mixed> */
function portal_prepare_binding(
    PDO $pdo,
    string $identityTenantSlug,
    int $tenantId,
    int $clientId,
    int $actorUserId,
    string $reason,
): array {
    $slug = portal_identity_tenant_slug($identityTenantSlug);
    $reason = portal_transition_reason($reason);
    portal_mapping_target($pdo, $tenantId, $clientId, $actorUserId);

    $pdo->beginTransaction();
    try {
        $existing = $pdo->prepare(
            'SELECT id, identity_tenant_slug, tenant_id, client_id
               FROM customer_portal_bindings
              WHERE identity_tenant_slug = :identity_tenant_slug
                 OR (tenant_id = :tenant_id AND client_id = :client_id)
              FOR UPDATE'
        );
        $existing->execute([
            'identity_tenant_slug' => $slug,
            'tenant_id' => $tenantId,
            'client_id' => $clientId,
        ]);
        if ($existing->fetch()) {
            throw new PortalDataConflictException(
                'The identity tenant slug or exact provider tenant/client already has a binding.'
            );
        }

        $insert = $pdo->prepare(
            "INSERT INTO customer_portal_bindings
                (identity_tenant_slug, tenant_id, client_id, status,
                 prepared_by_user_id, last_changed_by_user_id, status_reason)
             VALUES (:identity_tenant_slug, :tenant_id, :client_id, 'disabled',
                     :prepared_by_user_id, :last_changed_by_user_id, :status_reason)"
        );
        $insert->execute([
            'identity_tenant_slug' => $slug,
            'tenant_id' => $tenantId,
            'client_id' => $clientId,
            'prepared_by_user_id' => $actorUserId,
            'last_changed_by_user_id' => $actorUserId,
            'status_reason' => $reason,
        ]);
        $bindingId = (int) $pdo->lastInsertId();
        $row = portal_inspect_binding($pdo, $bindingId, $slug, $tenantId, $clientId);
        $pdo->commit();
        return $row;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($error instanceof PortalDataException) throw $error;
        if ($error instanceof PDOException && (string)$error->getCode() === '23000') {
            throw new PortalDataConflictException(
                'The identity tenant slug or exact provider tenant/client already has a binding.',
                0,
                $error,
            );
        }
        throw $error;
    }
}

/** @return array<string,mixed> */
function portal_transition_binding(
    PDO $pdo,
    int $bindingId,
    string $identityTenantSlug,
    int $tenantId,
    int $clientId,
    int $actorUserId,
    string $decision,
    string $reason,
): array {
    if (! in_array($decision, ['active', 'disabled'], true)) {
        throw new PortalDataValidationException('Binding decision must be active or disabled.');
    }
    $slug = portal_identity_tenant_slug($identityTenantSlug);
    $reason = portal_transition_reason($reason);
    portal_mapping_target($pdo, $tenantId, $clientId, $actorUserId);

    $pdo->beginTransaction();
    try {
        $current = portal_inspect_binding($pdo, $bindingId, $slug, $tenantId, $clientId, true);
        if ((string)$current['status'] === $decision) {
            $pdo->commit();
            return $current;
        }
        $update = $pdo->prepare(
            'UPDATE customer_portal_bindings
                SET status = :status,
                    last_changed_by_user_id = :actor_user_id,
                    status_reason = :status_reason
              WHERE id = :binding_id
                AND identity_tenant_slug = :identity_tenant_slug
                AND tenant_id = :tenant_id
                AND client_id = :client_id
                AND status <> :current_status'
        );
        $update->execute([
            'status' => $decision,
            'actor_user_id' => $actorUserId,
            'status_reason' => $reason,
            'binding_id' => $bindingId,
            'identity_tenant_slug' => $slug,
            'tenant_id' => $tenantId,
            'client_id' => $clientId,
            'current_status' => $decision,
        ]);
        if ($update->rowCount() !== 1) {
            throw new PortalDataConflictException('The binding changed concurrently; inspect it again before retrying.');
        }
        $row = portal_inspect_binding($pdo, $bindingId, $slug, $tenantId, $clientId);
        $pdo->commit();
        return $row;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

/** Display-list inputs only. These never choose the tenant, client or requester. */
function portal_request_list_options(array $query): array
{
    $search = $query['q'] ?? '';
    $status = $query['status'] ?? '';
    $page = $query['page'] ?? '1';
    if (!is_string($search) || !mb_check_encoding($search, 'UTF-8') || mb_strlen($search) > 190 || str_contains($search, "\0")
        || !is_string($status) || !in_array($status, ['', 'open', 'in_progress', 'waiting', 'resolved'], true)
        || (!is_int($page) && !is_string($page)) || preg_match('/\A[1-9][0-9]{0,8}\z/D', (string)$page) !== 1) {
        throw new PortalDataValidationException('Use a subject or request number, a listed status, and a valid page number.');
    }
    return ['q'=>trim($search), 'status'=>$status, 'page'=>(int)$page];
}

/** The optional list inputs add filters and paging; existing Home callers keep their original summary. */
function portal_ticket_summary(PDO $pdo, int $tenantId, int $clientId, int $limit = 50, ?array $identity = null, ?array $listOptions = null): array
{
    $visibility = portal_ticket_visibility(portal_ticket_actor($identity, $tenantId, $clientId));
    if ($tenantId < 1 || $clientId < 1 || $limit < 1 || $limit > 100) {
        throw new PortalDataValidationException('The ticket-summary boundary is invalid.');
    }
    $filterSql = '';
    $filterParams = [];
    if ($listOptions !== null) {
        $listOptions = portal_request_list_options($listOptions);
        $limit = min($limit, 50);
        if ($listOptions['q'] !== '') {
            $filterParams['request_search'] = '%' . strtr($listOptions['q'], ['!'=>'!!', '%'=>'!%', '_'=>'!_']) . '%';
            $filterSql .= " AND (t.subject LIKE :request_search ESCAPE '!'";
            if (preg_match('/\A#?([1-9][0-9]{0,17})\z/D', $listOptions['q'], $number) === 1) {
                $filterSql .= ' OR t.id = :request_number';
                $filterParams['request_number'] = (int)$number[1];
            }
            $filterSql .= ')';
        }
        if ($listOptions['status'] !== '') {
            $filterSql .= ' AND t.status = :request_status';
            $filterParams['request_status'] = $listOptions['status'];
        }
    }

    $client = $pdo->prepare(
        'SELECT id, tenant_id, name
           FROM clients
          WHERE tenant_id = :tenant_id AND id = :client_id
          LIMIT 1'
    );
    $client->execute(['tenant_id' => $tenantId, 'client_id' => $clientId]);
    $clientRow = $client->fetch();
    if (! is_array($clientRow)) {
        throw new PortalDataNotFoundException('The mapped provider tenant/client no longer exists.');
    }

    $counts = ['open' => 0, 'in_progress' => 0, 'waiting' => 0, 'resolved' => 0];
    $countStmt = $pdo->prepare(
        'SELECT status, COUNT(*) AS total
           FROM tickets t
          WHERE t.tenant_id = :tenant_id
            AND t.client_id = :client_id
            AND t.merged_into_id IS NULL' . $visibility['sql'] . '
            AND NOT EXISTS (
                SELECT 1 FROM tickets merged_source
                 WHERE merged_source.tenant_id = t.tenant_id
                   AND merged_source.merged_into_id = t.id
            )' . $filterSql . '
          GROUP BY t.status'
    );
    $params = ['tenant_id' => $tenantId, 'client_id' => $clientId] + $visibility['params'] + $filterParams;
    $countStmt->execute($params);
    foreach ($countStmt->fetchAll() as $row) {
        if (isset($counts[$row['status']])) $counts[$row['status']] = (int)$row['total'];
    }
    $total = array_sum($counts);
    $pages = max(1, (int)ceil($total / $limit));
    $page = min($listOptions['page'] ?? 1, $pages);
    $offset = ($page - 1) * $limit;

    $tickets = $pdo->prepare(
        // Four facts about each row's conversation ride along: the kind and time of its newest
        // customer-visible message (one lookup of that one row), when the first reply was sent, and whether
        // any reply from the team is visible. Each is tied to a row this query already returns, so the
        // tenant, client and requester filter below decides what they can ever describe. Nothing else
        // about a conversation is read here: no text, no author, and only the two kinds a customer can see.
        "SELECT t.id, t.subject, t.status, t.priority, t.created_at, t.updated_at, t.resolved_at, t.sla_due_at,
                newest.kind AS last_message_kind, newest.created_at AS last_message_at,
                (SELECT MIN(first_reply.created_at) FROM messages first_reply
                  WHERE first_reply.ticket_id = t.id AND first_reply.kind = 'tech'
                    AND first_reply.created_at >= t.created_at
                    AND first_reply.created_at <= CURRENT_TIMESTAMP) AS first_response_at,
                EXISTS (SELECT 1 FROM messages team_reply
                         WHERE team_reply.ticket_id = t.id AND team_reply.kind = 'tech') AS has_team_reply
           FROM tickets t
           LEFT JOIN messages newest
             ON newest.ticket_id = t.id
            AND newest.id = (SELECT MAX(visible.id) FROM messages visible
                              WHERE visible.ticket_id = t.id AND visible.kind IN ('client','tech'))
          WHERE t.tenant_id = :tenant_id
            AND t.client_id = :client_id
            AND t.merged_into_id IS NULL" . $visibility['sql'] . "
            AND NOT EXISTS (
                SELECT 1 FROM tickets merged_source
                 WHERE merged_source.tenant_id = t.tenant_id
                   AND merged_source.merged_into_id = t.id
            )" . $filterSql . "
          ORDER BY CASE t.status
                     WHEN 'waiting' THEN 0
                     WHEN 'in_progress' THEN 1
                     WHEN 'open' THEN 2
                     WHEN 'resolved' THEN 3
                     ELSE 4
                   END,
                   -- Newest customer-visible activity first. Never the row's own change time: that moves on
                   -- staff-side edits the customer must not be able to notice.
                   COALESCE(newest.created_at, t.created_at) DESC, t.id DESC
          LIMIT :request_limit OFFSET :request_offset"
    );
    foreach ($params as $name => $value) $tickets->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    $tickets->bindValue('request_limit', $limit, PDO::PARAM_INT);
    $tickets->bindValue('request_offset', $offset, PDO::PARAM_INT);
    $tickets->execute();
    $rows = $tickets->fetchAll();
    if ($listOptions !== null) $listOptions['page'] = $page;

    return [
        'client' => $clientRow,
        'counts' => $counts,
        'tickets' => $rows,
    ] + ($listOptions === null ? [] : ['listing' => $listOptions + [
        'page_size'=>$limit, 'pages'=>$pages, 'total'=>$total,
        'from'=>$rows === [] ? 0 : $offset + 1, 'to'=>$rows === [] ? 0 : $offset + count($rows),
    ]]);
}

function portal_report_archive_select_sql(): string
{
    return "SELECT a.id, a.tenant_id, a.client_id, a.schedule_key,
                   a.schedule_version_id, a.definition_version_id,
                   a.period_start, a.period_end, a.generated_at,
                   a.metrics_json, a.report_text, a.content_sha256,
                   t.slug AS tenant_slug,
                   s.schedule_timezone,
                   d.definition_key, d.version_no AS definition_version_no,
                   d.report_type, d.contract_json, d.contract_sha256
              FROM business_report_archives a
              JOIN tenants t ON t.id = a.tenant_id
              JOIN clients c ON c.tenant_id = a.tenant_id AND c.id = a.client_id
              JOIN business_report_schedule_versions s
                ON s.tenant_id = a.tenant_id
               AND s.id = a.schedule_version_id
               AND s.schedule_key = a.schedule_key
               AND s.client_id = a.client_id
               AND s.definition_version_id = a.definition_version_id
              JOIN business_report_definition_versions d
                ON d.tenant_id = a.tenant_id AND d.id = a.definition_version_id";
}

/**
 * Re-verify the immutable archive before any customer sees it. This is more
 * than a hash check: the definition, canonical JSON/text, tenant key, client
 * key, period, and generated timestamp must all agree with the exact database
 * scope selected for the signed-in portal session.
 *
 * @return array<string,mixed>
 */
function portal_report_archive_verified(array $row, int $tenantId, int $clientId): array
{
    require_once __DIR__ . '/business_reports.php';
    if ((int)($row['tenant_id'] ?? 0) !== $tenantId
        || (int)($row['client_id'] ?? 0) !== $clientId
        || ! business_report_definition_supported($row)) {
        throw new PortalDataConflictException('The archived service summary could not be verified.');
    }

    try {
        $content = business_report_archived_content($row);
        $metrics = $content['metrics'];
        business_report_archived_source_for_scope($metrics, [
            'tenant_slug' => (string)$row['tenant_slug'],
            'client_id' => $clientId,
            'schedule_timezone' => (string)$row['schedule_timezone'],
        ]);
    } catch (BusinessReportException $error) {
        throw new PortalDataConflictException(
            'The archived service summary could not be verified.',
            0,
            $error,
        );
    }

    $definition = $metrics['definition'] ?? null;
    $period = $metrics['period'] ?? null;
    $source = $metrics['source'] ?? null;
    $expectedStart = str_replace(' ', 'T', (string)$row['period_start']) . 'Z';
    $expectedEnd = str_replace(' ', 'T', (string)$row['period_end']) . 'Z';
    $expectedGenerated = str_replace(' ', 'T', (string)$row['generated_at']) . 'Z';
    if (! is_array($definition)
        || ! is_array($period)
        || ! is_array($source)
        || ! hash_equals((string)$row['definition_key'], (string)($definition['key'] ?? ''))
        || (int)$row['definition_version_no'] !== (int)($definition['version'] ?? 0)
        || ! hash_equals((string)$row['contract_sha256'], (string)($definition['sha256'] ?? ''))
        || ! hash_equals($expectedStart, (string)($period['start_utc'] ?? ''))
        || ! hash_equals($expectedEnd, (string)($period['end_utc_exclusive'] ?? ''))
        || ! hash_equals($expectedGenerated, (string)($metrics['generated_at'] ?? ''))
        || ! is_string($source['client_name'] ?? null)
        || trim((string)$source['client_name']) === '') {
        throw new PortalDataConflictException('The archived service summary scope does not match its content.');
    }

    return [
        'id' => (int)$row['id'],
        'period_start' => (string)$row['period_start'],
        'period_end' => (string)$row['period_end'],
        'generated_at' => (string)$row['generated_at'],
        'content_sha256' => (string)$row['content_sha256'],
        'definition_version' => (int)$row['definition_version_no'],
        'metrics' => $metrics,
        'text' => (string)$content['text'],
    ];
}

/** @return list<array<string,mixed>> */
function portal_report_archives(PDO $pdo, int $tenantId, int $clientId, int $limit = 24, ?array $identity = null): array
{
    portal_require_client_admin($identity, $tenantId, $clientId);
    require_once __DIR__ . '/business_reports.php';
    if ($tenantId < 1 || $clientId < 1 || $limit < 1 || $limit > 52) {
        throw new PortalDataValidationException('The service-summary boundary is invalid.');
    }
    $query = $pdo->prepare(
        portal_report_archive_select_sql()
        . " WHERE a.tenant_id = :tenant_id
              AND a.client_id = :client_id
              AND d.definition_key = :definition_key
              AND d.report_type = :report_type
            ORDER BY a.period_end DESC, a.id DESC
            LIMIT {$limit}"
    );
    $query->execute([
        'tenant_id' => $tenantId,
        'client_id' => $clientId,
        'definition_key' => BUSINESS_REPORT_DEFINITION_KEY,
        'report_type' => BUSINESS_REPORT_TYPE,
    ]);

    $archives = [];
    foreach ($query->fetchAll() as $row) {
        if (! is_array($row)) {
            throw new PortalDataConflictException('The archived service summary row is invalid.');
        }
        $archives[] = portal_report_archive_verified($row, $tenantId, $clientId);
    }
    return $archives;
}

/** @return array<string,mixed> */
function portal_report_archive(PDO $pdo, int $tenantId, int $clientId, int $archiveId, ?array $identity = null): array
{
    portal_require_client_admin($identity, $tenantId, $clientId);
    require_once __DIR__ . '/business_reports.php';
    if ($tenantId < 1 || $clientId < 1 || $archiveId < 1) {
        throw new PortalDataValidationException('The service-summary boundary is invalid.');
    }
    $query = $pdo->prepare(
        portal_report_archive_select_sql()
        . " WHERE a.id = :archive_id
              AND a.tenant_id = :tenant_id
              AND a.client_id = :client_id
              AND d.definition_key = :definition_key
              AND d.report_type = :report_type
            LIMIT 1"
    );
    $query->execute([
        'archive_id' => $archiveId,
        'tenant_id' => $tenantId,
        'client_id' => $clientId,
        'definition_key' => BUSINESS_REPORT_DEFINITION_KEY,
        'report_type' => BUSINESS_REPORT_TYPE,
    ]);
    $row = $query->fetch();
    if (! is_array($row)) {
        throw new PortalDataNotFoundException('That service summary is not available for this business.');
    }
    return portal_report_archive_verified($row, $tenantId, $clientId);
}

function portal_role_can_write_tickets(string $role): bool
{
    return in_array($role, PORTAL_TICKET_WRITE_ROLES, true);
}

/** Both sign-in paths carry these verified contact details for requests the person opens. */
function portal_requester_profile(EightWest\Id\Identity $identity): array
{
    return ['display_name' => $identity->name, 'email' => $identity->email];
}

function portal_requester_email(?array $identity): ?string
{
    $email = $identity['email'] ?? null;
    if (! is_string($email)) return null;
    require_once __DIR__ . '/utf8.php';
    try {
        return ticket_requester_address(utf8_clean($email));
    } catch (Throwable) {
        return null; // Saving the request does not depend on a usable reply address.
    }
}

function portal_text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function portal_ticket_subject(mixed $value): string
{
    if (! is_string($value) || preg_match('//u', $value) !== 1) {
        throw new PortalDataValidationException('Enter a valid ticket subject.');
    }
    $value = trim($value);
    if ($value === ''
        || portal_text_length($value) > 190
        || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
        throw new PortalDataValidationException('Enter a ticket subject between 1 and 190 characters.');
    }
    return $value;
}

function portal_ticket_body(mixed $value): string
{
    if (! is_string($value) || preg_match('//u', $value) !== 1) {
        throw new PortalDataValidationException('Enter a valid message.');
    }
    $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
    if ($value === ''
        || portal_text_length($value) > PORTAL_TICKET_BODY_MAX_CHARACTERS
        || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value) === 1) {
        throw new PortalDataValidationException(
            'Enter a message between 1 and ' . PORTAL_TICKET_BODY_MAX_CHARACTERS . ' characters.'
        );
    }
    return $value;
}

function portal_ticket_priority(mixed $value): string
{
    if (! is_string($value) || ! in_array($value, PORTAL_TICKET_PRIORITIES, true)) {
        throw new PortalDataValidationException('Choose a supported ticket priority.');
    }
    return $value;
}

function portal_ticket_author(mixed $value): string
{
    if (! is_string($value) || preg_match('//u', $value) !== 1) {
        throw new PortalDataValidationException('The signed-in customer name is invalid.');
    }
    $value = trim($value);
    if ($value === ''
        || strlen($value) > 190
        || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
        throw new PortalDataValidationException('The signed-in customer name is invalid.');
    }
    if (portal_text_length($value) > 128) {
        if (function_exists('mb_substr')) {
            $value = mb_substr($value, 0, 127, 'UTF-8') . '…';
        } else {
            $characters = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
            if (! is_array($characters)) {
                throw new PortalDataValidationException('The signed-in customer name is invalid.');
            }
            $value = implode('', array_slice($characters, 0, 127)) . '…';
        }
    }
    return $value;
}

/**
 * Return one customer-visible ticket, its public conversation and reviewed work log.
 *
 * @return array{ticket:array<string,mixed>,messages:list<array<string,mixed>>,customer_summary:?string,work_log:list<array{occurred_at:string,summary:string}>}
 */
function portal_ticket_detail(PDO $pdo, int $tenantId, int $clientId, int $ticketId, ?array $identity = null): array
{
    $visibility = portal_ticket_visibility(portal_ticket_actor($identity, $tenantId, $clientId));
    if ($tenantId < 1 || $clientId < 1 || $ticketId < 1) {
        throw new PortalDataValidationException('The ticket boundary is invalid.');
    }
    $ticket = $pdo->prepare(
        "SELECT t.id, t.subject, t.status, t.priority, t.channel,
                t.sla_due_at, t.created_at, t.updated_at, t.resolved_at,
                goal_policy.display_name AS service_goal_policy_name,
                goal_policy.version_no AS service_goal_version_no,
                goal_target.first_response_minutes AS service_goal_response_minutes,
                (SELECT MIN(first_reply.created_at)
                   FROM messages first_reply
                  WHERE first_reply.ticket_id = t.id
                    AND first_reply.kind = 'tech'
                    AND first_reply.created_at >= t.created_at
                    AND first_reply.created_at <= CURRENT_TIMESTAMP) AS first_response_at
           FROM tickets t
           LEFT JOIN service_goal_policy_targets goal_target
             ON goal_target.tenant_id = t.tenant_id
            AND goal_target.id = t.service_goal_target_id
           LEFT JOIN service_goal_policy_versions goal_policy
             ON goal_policy.tenant_id = t.tenant_id
            AND goal_policy.id = goal_target.policy_version_id
          WHERE t.id = :ticket_id
            AND t.tenant_id = :tenant_id
            AND t.client_id = :client_id
            AND t.merged_into_id IS NULL" . $visibility['sql'] . "
            AND NOT EXISTS (
                SELECT 1 FROM tickets merged_source
                 WHERE merged_source.tenant_id = t.tenant_id
                   AND merged_source.merged_into_id = t.id
            )
          LIMIT 1"
    );
    $ticket->execute([
        'ticket_id' => $ticketId,
        'tenant_id' => $tenantId,
        'client_id' => $clientId,
    ] + $visibility['params']);
    $ticketRow = $ticket->fetch();
    if (! is_array($ticketRow)) {
        throw new PortalDataNotFoundException('That request is not available for this business.');
    }

    $messages = $pdo->prepare(
        "SELECT m.id, m.author_name, m.kind, m.body, m.created_at
           FROM messages m
           JOIN tickets t ON t.id = m.ticket_id
          WHERE m.ticket_id = :ticket_id
            AND t.tenant_id = :tenant_id
            AND t.client_id = :client_id
            AND t.merged_into_id IS NULL" . $visibility['sql'] . "
            AND NOT EXISTS (
                SELECT 1 FROM tickets merged_source
                 WHERE merged_source.tenant_id = t.tenant_id
                   AND merged_source.merged_into_id = t.id
            )
            AND m.kind IN ('client','tech')
          ORDER BY m.id ASC"
    );
    $messages->execute([
        'ticket_id' => $ticketId,
        'tenant_id' => $tenantId,
        'client_id' => $clientId,
    ] + $visibility['params']);
    $detail = ['ticket' => $ticketRow, 'messages' => $messages->fetchAll()];
    try {
        require_once __DIR__ . '/customer_summary.php';
        return $detail + customer_summary_portal_work($pdo, $tenantId, $ticketId, $clientId);
    } catch (Throwable $error) {
        error_log('[safeharbor-portal] work_log_unavailable type=' . $error::class);
    }
    return $detail + ['customer_summary' => null, 'work_log' => []];
}

function portal_create_ticket(
    PDO $pdo,
    int $tenantId,
    int $clientId,
    string $role,
    string $authorName,
    mixed $subject,
    mixed $priority,
    mixed $body,
    ?array $identity = null,
): int {
    if ($tenantId < 1 || $clientId < 1) {
        throw new PortalDataValidationException('The customer boundary is invalid.');
    }
    if (! portal_role_can_write_tickets($role)) {
        throw new PortalDataForbiddenException('This customer role cannot open tickets.');
    }
    $identity = portal_ticket_actor($identity, $tenantId, $clientId);
    if (($identity['customer_access']['role'] ?? $identity['role']) !== $role) {
        throw new PortalDataForbiddenException('The effective customer role changed.');
    }
    $authorName = portal_ticket_author($authorName);
    $subject = portal_ticket_subject($subject);
    $priority = portal_ticket_priority($priority);
    $body = portal_ticket_body($body);

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        $client = $pdo->prepare(
            'SELECT id FROM clients WHERE tenant_id = :tenant_id AND id = :client_id LIMIT 1'
        );
        $client->execute(['tenant_id' => $tenantId, 'client_id' => $clientId]);
        if ($client->fetchColumn() === false) {
            throw new PortalDataNotFoundException('The mapped customer no longer exists.');
        }
        $goal = service_goal_snapshot_for_new_ticket($pdo, $tenantId, $clientId, $priority);
        $insert = $pdo->prepare(
            "INSERT INTO tickets
                (tenant_id, client_id, contact_id, subject, status, priority, assignee_id,
                 channel, sla_due_at, service_goal_target_id, created_at, updated_at)
             VALUES
                (:tenant_id, :client_id, NULL, :subject, 'open', :priority, NULL,
                 'portal', :sla_due_at, :service_goal_target_id, :created_at, :updated_at)"
        );
        $insert->execute([
            'tenant_id' => $tenantId,
            'client_id' => $clientId,
            'subject' => $subject,
            'priority' => $priority,
            'sla_due_at' => $goal['due_at'],
            'service_goal_target_id' => $goal['target_id'],
            'created_at' => $goal['opened_at'],
            'updated_at' => $goal['opened_at'],
        ]);
        $ticketId = (int)$pdo->lastInsertId();
        $requester = $pdo->prepare('INSERT INTO portal_ticket_requesters
            (ticket_id, tenant_id, client_id, subject, identity_tenant_slug, requester_email) VALUES (?, ?, ?, ?, ?, ?)');
        $requester->execute([$ticketId, $tenantId, $clientId, $identity['subject'],
            $identity['identity_tenant_slug'], portal_requester_email($identity)]);
        $message = $pdo->prepare(
            "INSERT INTO messages (ticket_id, author_name, kind, body)
             VALUES (:ticket_id, :author_name, 'client', :body)"
        );
        $message->execute([
            'ticket_id' => $ticketId,
            'author_name' => $authorName,
            'body' => $body,
        ]);
        if ($ownsTransaction) $pdo->commit();
        return $ticketId;
    } catch (Throwable $error) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function portal_reply_to_ticket(
    PDO $pdo,
    int $tenantId,
    int $clientId,
    int $ticketId,
    string $role,
    string $authorName,
    mixed $body,
    ?array $identity = null,
): int {
    if ($tenantId < 1 || $clientId < 1 || $ticketId < 1) {
        throw new PortalDataValidationException('The ticket boundary is invalid.');
    }
    if (! portal_role_can_write_tickets($role)) {
        throw new PortalDataForbiddenException('This customer role cannot reply to tickets.');
    }
    $identity = portal_ticket_actor($identity, $tenantId, $clientId);
    if (($identity['customer_access']['role'] ?? $identity['role']) !== $role) {
        throw new PortalDataForbiddenException('The effective customer role changed.');
    }
    $authorName = portal_ticket_author($authorName);
    $body = portal_ticket_body($body);
    $visibility = portal_ticket_visibility($identity);
    $pdo->beginTransaction();
    try {
        $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $ticketSql = "SELECT t.id, t.status, t.updated_at
                        FROM tickets t
                       WHERE t.id = :ticket_id
                         AND t.tenant_id = :tenant_id
                         AND t.client_id = :client_id
                         AND t.merged_into_id IS NULL" . $visibility['sql'] . "
                         AND NOT EXISTS (
                             SELECT 1 FROM tickets merged_source
                              WHERE merged_source.tenant_id = t.tenant_id
                                AND merged_source.merged_into_id = t.id
                         )
                       LIMIT 1" . ($driver === 'mysql' ? ' FOR UPDATE' : '');
        $ticket = $pdo->prepare($ticketSql);
        $ticket->execute([
            'ticket_id' => $ticketId,
            'tenant_id' => $tenantId,
            'client_id' => $clientId,
        ] + $visibility['params']);
        $ticketRow = $ticket->fetch();
        if (! is_array($ticketRow)) {
            throw new PortalDataNotFoundException('That request is not available for this business.');
        }
        if (($ticketRow['status'] ?? '') === 'resolved') {
            throw new PortalDataConflictException('This request is resolved. Send a new support request if you still need help.');
        }
        $previousUpdatedAt = service_goal_timestamp($ticketRow['updated_at'] ?? null);
        if ($previousUpdatedAt === null) {
            throw new PortalDataConflictException('The ticket activity time is invalid.');
        }
        // Never move activity backward when PHP and MySQL clocks differ or a
        // later timestamp is already present. Same-second equality is valid;
        // the locked postcondition below proves the write without rowCount.
        $touchAt = gmdate('Y-m-d H:i:s', max(time(), $previousUpdatedAt));
        $message = $pdo->prepare(
            "INSERT INTO messages (ticket_id, author_name, kind, body)
             VALUES (:ticket_id, :author_name, 'client', :body)"
        );
        $message->execute([
            'ticket_id' => $ticketId,
            'author_name' => $authorName,
            'body' => $body,
        ]);
        $messageId = (int)$pdo->lastInsertId();
        $touch = $pdo->prepare(
            "UPDATE tickets
                SET status = CASE WHEN status = 'waiting' THEN 'open' ELSE status END,
                    updated_at = CASE
                        WHEN updated_at > :updated_at_floor THEN updated_at
                        ELSE :updated_at_value
                    END
              WHERE id = :ticket_id
                AND tenant_id = :tenant_id
                AND client_id = :client_id
                AND status <> 'resolved'
                AND merged_into_id IS NULL"
        );
        $touch->execute([
            'updated_at_floor' => $touchAt,
            'updated_at_value' => $touchAt,
            'ticket_id' => $ticketId,
            'tenant_id' => $tenantId,
            'client_id' => $clientId,
        ]);
        // PDO MySQL reports changed rows, so a same-second open-ticket touch
        // can legitimately be zero. Prove the exact postcondition instead of
        // treating rowCount as matched rows. The merged-source check also
        // closes a merge race before the customer message commits.
        $confirm = $pdo->prepare(
            "SELECT t.id
               FROM tickets t
              WHERE t.id = :ticket_id
                AND t.tenant_id = :tenant_id
                AND t.client_id = :client_id
                AND t.status <> 'resolved'
                AND t.merged_into_id IS NULL" . $visibility['sql'] . "
                AND t.updated_at >= :updated_at_floor
                AND NOT EXISTS (
                    SELECT 1 FROM tickets merged_source
                     WHERE merged_source.tenant_id = t.tenant_id
                       AND merged_source.merged_into_id = t.id
                )
              LIMIT 1" . ($driver === 'mysql' ? ' FOR UPDATE' : '')
        );
        $confirm->execute([
            'ticket_id' => $ticketId,
            'tenant_id' => $tenantId,
            'client_id' => $clientId,
            'updated_at_floor' => $touchAt,
        ] + $visibility['params']);
        if ($confirm->fetchColumn() === false) {
            throw new PortalDataConflictException('The request changed while your reply was being saved. Try again.');
        }
        $pdo->commit();
        return $messageId;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
