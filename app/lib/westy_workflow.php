<?php
/** Signed, tenant-bound controller events. Chat/model output has no authority here. */
declare(strict_types=1);
require_once __DIR__ . '/suite_managed_provider.php';
require_once __DIR__ . '/managed_customer_status.php';

const WESTY_WORKFLOW_SERVICE = 'milepost-workflow';
const WESTY_WORKFLOW_CONTEXT = 'safeharbor-westy-workflow-v1';
const WESTY_WORKFLOW_UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D';
const WESTY_WORKFLOW_FIELDS = ['schema_version','event_key','workflow_key','tenant_slug','customer_id','alert_key','action','expected_version','summary','occurred_at','evidence_sha256','verification_method','job_id','job_completed_at','alert_resolved_at','assignee_id'];
const WESTY_WORKFLOW_V2_FIELDS = ['schema_version','action','event_key','workflow_key','tenant_slug','customer_id','alert_key','expected_version','grant_key','continuation_key','summary','occurred_at'];
const WESTY_WORKFLOW_NO_CHARGE_STATES = ['closed_no_action','closed_self_recovered'];
const WESTY_WORKFLOW_SELF_RECOVERY_METHODS = ['alert_self_recovery','alert_self_recovery_after_handoff'];
final class WestyWorkflowConflict extends RuntimeException {}

function westy_workflow_settings(array $config): array
{
    $config+=['tenant_slugs'=>[],'customer_ids'=>[]];
    if (($config['enabled'] ?? false) !== true || !is_string($config['hmac_secret'] ?? null)
        || strlen($config['hmac_secret']) < 32
        || !is_bool($config['managed_providers_enabled'] ?? false)
        || !is_array($config['tenant_slugs'] ?? null) || !array_is_list($config['tenant_slugs'])
        || !is_array($config['customer_ids'] ?? null) || !array_is_list($config['customer_ids'])
        || count($config['tenant_slugs']) > 1000 || count($config['customer_ids']) > 1000) {
        throw new RuntimeException('workflow_unavailable');
    }
    foreach ($config['tenant_slugs'] as $slug) {
        if (!is_string($slug) || preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $slug) !== 1) throw new RuntimeException('workflow_unavailable');
    }
    foreach ($config['customer_ids'] as $id) {
        if (!is_string($id) || preg_match(WESTY_WORKFLOW_UUID, $id) !== 1) throw new RuntimeException('workflow_unavailable');
    }
    return $config;
}

function westy_workflow_authenticated(array $settings, array $headers, string $body, ?int $now = null): bool
{
    $timestamp = $headers['timestamp'] ?? '';
    $signature = $headers['signature'] ?? '';
    return ($headers['service'] ?? '') === WESTY_WORKFLOW_SERVICE
        && is_string($timestamp) && preg_match('/\A[1-9][0-9]{0,11}\z/D', $timestamp) === 1
        && abs(($now ?? time()) - (int)$timestamp) <= 300
        && is_string($signature) && preg_match('/\A[0-9a-f]{64}\z/D', $signature) === 1
        && strlen($body) <= 16384 && $body !== ''
        && hash_equals(hash_hmac('sha256', WESTY_WORKFLOW_CONTEXT . "\n" . $timestamp . "\n" . $body, $settings['hmac_secret']), $signature);
}

function westy_workflow_date(mixed $value): bool
{
    if (!is_string($value)) return false;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
    return $date !== false && $date->format('Y-m-d\TH:i:s\Z') === $value;
}

function westy_workflow_request(string $body, ?int $now = null, ?callable $requireCloseNoAction = null, ?callable $requireCloseSelfRecovered = null): array
{
    if ($body === '' || strlen($body) > 16384) throw new InvalidArgumentException('invalid_body');
    // Probe only v4 here; keep the legacy decoder's depth and refusal behavior intact.
    try { $v4 = json_decode($body, true, 8, JSON_THROW_ON_ERROR); }
    catch (JsonException) { $v4 = null; }
    if (is_array($v4) && ($v4['schema_version'] ?? null) === 4) {
        require_once __DIR__ . '/westy_work_log.php';
        return westy_workflow_v4_request($body, $now);
    }
    try { $p = json_decode($body, true, 4, JSON_THROW_ON_ERROR); }
    catch (JsonException) { throw new InvalidArgumentException('invalid_json'); }
    if (!is_array($p) || array_is_list($p)) throw new InvalidArgumentException('invalid_payload');
    if (($p['schema_version'] ?? null) === 3) {
        require_once __DIR__.'/westy_hardware.php';
        return westy_hardware_request($body,$now);
    }
    $v2 = ($p['schema_version'] ?? null) === 2;
    if (!$v2 && ($p['action'] ?? null) === 'close_self_recovered') {
        return westy_workflow_self_recovered_request($p,$body,$now ?? time(),$requireCloseSelfRecovered);
    }
    $takeback = $v2 && ($p['action'] ?? null) === 'takeback';
    $keys = array_keys($p); $expected = $v2 ? WESTY_WORKFLOW_V2_FIELDS : WESTY_WORKFLOW_FIELDS;
    if ($takeback) $expected[] = 'attempt';
    sort($keys); sort($expected);
    // Flat scalars only: counting key separators outside quoted values detects
    // duplicate members that json_decode would otherwise silently replace.
    $withoutStrings = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/s', '""', $body);
    if ($keys !== $expected || substr_count((string)$withoutStrings, ':') !== count($keys)) throw new InvalidArgumentException('invalid_fields');
    if ((!$v2 && $p['schema_version'] !== 1) || !is_int($p['expected_version']) || $p['expected_version'] < 0) throw new InvalidArgumentException('invalid_version');
    foreach (['event_key','workflow_key','customer_id'] as $key) {
        if (!is_string($p[$key]) || preg_match(WESTY_WORKFLOW_UUID, $p[$key]) !== 1) throw new InvalidArgumentException('invalid_' . $key);
    }
    if (!is_string($p['tenant_slug']) || preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $p['tenant_slug']) !== 1) throw new InvalidArgumentException('invalid_tenant');
    if (!is_string($p['alert_key']) || preg_match('/\Aalert:([1-9][0-9]{0,19})\z/D', $p['alert_key'], $alert) !== 1
        || (strlen($alert[1]) === 20 && strcmp($alert[1], '18446744073709551615') > 0)) throw new InvalidArgumentException('invalid_alert');
    if (!in_array($p['action'], $v2 ? ['status','resume','takeback'] : ['claim','progress','escalate','resolve','close_no_action','status'], true)) throw new InvalidArgumentException('invalid_action');
    // Preserve the old receiver's invalid_action precedence when this extension is absent.
    if ($p['action'] === 'close_no_action' && $requireCloseNoAction !== null) $requireCloseNoAction();
    if (!$takeback) {
        if (!is_string($p['summary']) || !mb_check_encoding($p['summary'], 'UTF-8') || mb_strlen($p['summary']) > 2000
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $p['summary']) === 1) throw new InvalidArgumentException('invalid_summary');
        if ($p['action'] !== 'status' && trim($p['summary']) === '') throw new InvalidArgumentException('summary_required');
    }
    if (!westy_workflow_date($p['occurred_at']) || abs(($now ?? time()) - strtotime($p['occurred_at'])) > 86400
        || strtotime($p['occurred_at']) > ($now ?? time()) + 30) throw new InvalidArgumentException('invalid_occurred_at');
    if ($v2) {
        if ($p['action'] === 'status') {
            if ($p['expected_version'] !== 0 || $p['grant_key'] !== null || $p['continuation_key'] !== null || $p['summary'] !== '') throw new InvalidArgumentException('invalid_status');
        } elseif ($takeback) {
            if ($p['expected_version'] < 1) throw new InvalidArgumentException('invalid_version');
            if (!is_string($p['grant_key']) || preg_match(WESTY_WORKFLOW_UUID,$p['grant_key']) !== 1) throw new InvalidArgumentException('invalid_grant_key');
            if ($p['continuation_key'] !== null || $p['summary'] !== '') throw new InvalidArgumentException('invalid_takeback');
            if (!in_array($p['attempt'],[1,2],true)) throw new InvalidArgumentException('invalid_attempt');
            if ($p['event_key'] === $p['grant_key']) throw new InvalidArgumentException('distinct_keys_required');
        } else {
            if ($p['expected_version'] < 1) throw new InvalidArgumentException('invalid_version');
            foreach (['grant_key','continuation_key'] as $key) {
                if (!is_string($p[$key]) || preg_match(WESTY_WORKFLOW_UUID, $p[$key]) !== 1) throw new InvalidArgumentException('invalid_' . $key);
            }
            if (count(array_unique([$p['event_key'],$p['grant_key'],$p['continuation_key']])) !== 3) throw new InvalidArgumentException('distinct_keys_required');
        }
        return $p;
    }
    foreach (['job_id','assignee_id'] as $key) {
        if ($p[$key] !== null && (!is_int($p[$key]) || $p[$key] < 1)) throw new InvalidArgumentException('invalid_' . $key);
    }
    if ($p['assignee_id'] !== null && $p['action'] !== 'escalate') throw new InvalidArgumentException('assignee_only_on_escalation');
    if ($p['action'] === 'resolve') {
        if ($p['verification_method'] !== 'agent_job_and_alert_recovery' || $p['job_id'] === null
            || !is_string($p['evidence_sha256']) || preg_match('/\A[0-9a-f]{64}\z/D', $p['evidence_sha256']) !== 1
            || !westy_workflow_date($p['job_completed_at']) || !westy_workflow_date($p['alert_resolved_at'])
            || $p['job_completed_at'] > $p['alert_resolved_at'] || $p['alert_resolved_at'] > $p['occurred_at']
            || strtotime($p['occurred_at']) - strtotime($p['alert_resolved_at']) > 900) throw new InvalidArgumentException('independent_recovery_required');
    } elseif ($p['action'] === 'close_no_action') {
        if ($p['verification_method'] !== 'agent_read_only_check' || $p['job_id'] === null
            || !is_string($p['evidence_sha256']) || preg_match('/\A[0-9a-f]{64}\z/D', $p['evidence_sha256']) !== 1
            || $p['alert_resolved_at'] !== null || !westy_workflow_date($p['job_completed_at'])
            || $p['job_completed_at'] > $p['occurred_at']
            || strtotime($p['occurred_at']) - strtotime($p['job_completed_at']) > 3600) throw new InvalidArgumentException('read_only_check_required');
    } else {
        foreach (['verification_method','evidence_sha256','job_id','job_completed_at','alert_resolved_at'] as $key) {
            if ($p[$key] !== null) throw new InvalidArgumentException('verification_only_on_resolution');
        }
    }
    return $p;
}

/** The self-recovery extension has one validation error once the receiver advertises it. */
function westy_workflow_self_recovered_request(array $p, string $body, int $now, ?callable $requireCapability): array
{
    if ($requireCapability === null || $requireCapability() === false) throw new InvalidArgumentException('invalid_action');

    $keys = array_keys($p);
    $fields = WESTY_WORKFLOW_FIELDS;
    sort($keys); sort($fields);
    $withoutStrings = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/s', '""', $body);
    if ($keys !== $fields || substr_count((string)$withoutStrings, ':') !== count($fields)) throw new InvalidArgumentException('invalid_request');
    foreach (['event_key','workflow_key','customer_id'] as $key) {
        if (!is_string($p[$key]) || preg_match(WESTY_WORKFLOW_UUID,$p[$key]) !== 1) throw new InvalidArgumentException('invalid_request');
    }
    if ($p['schema_version'] !== 1 || !is_int($p['expected_version']) || $p['expected_version'] < 1
        || !is_string($p['tenant_slug']) || preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D',$p['tenant_slug']) !== 1
        || !is_string($p['alert_key']) || preg_match('/\Aalert:([1-9][0-9]{0,19})\z/D',$p['alert_key'],$alert) !== 1
        || (strlen($alert[1]) === 20 && strcmp($alert[1],'18446744073709551615') > 0)) throw new InvalidArgumentException('invalid_request');
    if (!is_string($p['summary']) || !mb_check_encoding($p['summary'],'UTF-8') || mb_strlen($p['summary'],'UTF-8') > 2000
        || trim($p['summary']) === '' || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$p['summary'])
        || !in_array($p['verification_method'], WESTY_WORKFLOW_SELF_RECOVERY_METHODS, true) || $p['job_id'] !== null || $p['job_completed_at'] !== null || $p['assignee_id'] !== null
        || !is_string($p['evidence_sha256']) || preg_match('/\A[0-9a-f]{64}\z/D',$p['evidence_sha256']) !== 1
        || !westy_workflow_date($p['occurred_at']) || !westy_workflow_date($p['alert_resolved_at'])) throw new InvalidArgumentException('invalid_request');
    $occurred = strtotime($p['occurred_at']);
    $age = $occurred - strtotime($p['alert_resolved_at']);
    if ($occurred < $now - 86400 || $occurred > $now + 30 || $age < 900 || $age > 86400) throw new InvalidArgumentException('invalid_request');
    return $p;
}

function westy_workflow_lock(PDO $pdo): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

function westy_workflow_row(PDO $pdo, string $sql, array $args): ?array
{
    $query = $pdo->prepare($sql); $query->execute($args);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** A partly applied migration must never enable unattended ticket closure. */
function westy_workflow_schema_ready(PDO $pdo, ?string $action = null): void
{
    if ($action === 'close_no_action' || $action === 'close_self_recovered') {
        $health = $action === 'close_no_action' ? 'westy_close_no_action_schema_health' : 'westy_close_self_recovered_schema_health';
        try {
            $ready = (int)$pdo->query('SELECT '.$health.'()')->fetchColumn();
        } catch (PDOException $error) {
            // Missing routine / EXECUTE means this receiver has no such capability.
            // A connection failure is still an unavailable receiver, not a definite refusal.
            if (!in_array((int)($error->errorInfo[1] ?? 0), [1305,1370], true)
                && !str_contains($error->getMessage(), 'no such function: '.$health)) throw $error;
            throw new InvalidArgumentException('invalid_action', 0, $error);
        }
        if ($ready !== 1) throw new InvalidArgumentException('invalid_action');
    }
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return;
    if ((int)$pdo->query('SELECT westy_workflow_schema_health()')->fetchColumn() !== 1) throw new RuntimeException('workflow_schema_unavailable');
}

function westy_workflow_result(array $run, string $action, ?string $receiptId, bool $replayed = false): array
{
    return ['ok'=>true, 'action'=>$action, 'ticket_id'=>(int)$run['ticket_id'], 'workflow_key'=>$run['workflow_key'],
        'version'=>(int)$run['version'], 'state'=>$run['state'], 'ticket_url'=>'https://safeharbor.8westit.com/ticket.php?id=' . (int)$run['ticket_id'],
        'receipt_id'=>$receiptId, 'replayed'=>$replayed];
}

/** A merge into this ticket or a non-system message at the boundary counts as human work. */
function westy_workflow_human_activity_since(PDO $pdo, int $tenantId, int $ticketId, string $since): bool
{
    // Lock the merge source. A note's trigger already takes the run lock after inserting the message.
    $lock = westy_workflow_lock($pdo);
    $scope = [$tenantId,$ticketId,$since];
    return westy_workflow_row($pdo,'SELECT id FROM tickets WHERE tenant_id=? AND merged_into_id=? AND resolved_at>=? LIMIT 1'.$lock,$scope) !== null
        || westy_workflow_row($pdo,"SELECT m.id FROM messages m JOIN tickets t ON t.id=m.ticket_id
            WHERE t.tenant_id=? AND t.id=? AND m.kind<>'system' AND m.created_at>=? LIMIT 1",$scope) !== null;
}

/** Use the wire order for both incoming unordered objects and receipts read back from MySQL JSON. */
function westy_workflow_self_recovered_result(array $run, array $facts): array
{
    return westy_workflow_result($run,'close_self_recovered',$facts['event_key'])
        + ['event_key'=>$facts['event_key'],'tenant_slug'=>$facts['tenant_slug'],'customer_id'=>$facts['customer_id'],'alert_key'=>$facts['alert_key']];
}

function westy_workflow_close_self_recovered(PDO $pdo, int $tenantId, array $binding, ?array $ticket, ?array $run, array $p, string $requestHash, string $now): array
{
    // Receive already holds tenant, binding, ticket and run locks and checked their identities.
    if (!$ticket || !$run || (int)$run['client_id'] !== (int)$binding['client_id']) throw new WestyWorkflowConflict('binding_changed');
    if ($run['state'] === 'human_owned') throw new WestyWorkflowConflict('ticket_touched');
    $ticketId = (int)$ticket['id'];
    $afterHandoff = ($p['verification_method'] ?? null) === 'alert_self_recovery_after_handoff';
    if ($afterHandoff) {
        westy_workflow_recovered_after_handoff_guard($pdo,$tenantId,$ticket,$run,$p);
    } else {
        if ($run['state'] !== 'working') throw new WestyWorkflowConflict('not_working');
        if ($ticket['status'] !== 'in_progress' || $ticket['assignee_id'] !== null || $ticket['merged_into_id'] !== null
            || $ticket['resolved_at'] !== null) throw new WestyWorkflowConflict('ticket_touched');

        $claim = westy_workflow_row($pdo,"SELECT received_at FROM westy_workflow_receipts WHERE tenant_id=? AND workflow_id=? AND action='claim'",
            [$tenantId,$run['id']]);
        if (!$claim || westy_workflow_human_activity_since($pdo,$tenantId,$ticketId,$claim['received_at'])
            || westy_workflow_row($pdo,'SELECT id FROM time_entries WHERE tenant_id=? AND ticket_id=? LIMIT 1',[$tenantId,$ticketId])) {
            throw new WestyWorkflowConflict('ticket_touched');
        }
        if ((int)$run['version'] !== $p['expected_version']) throw new WestyWorkflowConflict('version_conflict');
    }

    $summary = $p['summary'];
    $pdo->prepare("UPDATE tickets SET status='resolved',resolved_at=?,auto_close_eligible=0 WHERE tenant_id=? AND id=?")
        ->execute([$now,$tenantId,$ticketId]);
    // Closing the ticket fired takeover. Set the final state from the version we locked.
    $run['state'] = 'closed_self_recovered';
    $run['version'] = $p['expected_version'] + 1;
    $pdo->prepare("UPDATE westy_workflows SET state=?,version=?,summary=?,evidence_sha256=?,job_id=NULL,job_completed_at=NULL,
        alert_resolved_at=?,closed_at=?,updated_at=? WHERE tenant_id=? AND id=?")
        ->execute([$run['state'],$run['version'],$summary,$p['evidence_sha256'],gmdate('Y-m-d H:i:s',strtotime($p['alert_resolved_at'])),
            $now,$now,$tenantId,$run['id']]);
    // Migration 018's message trigger updates tickets. Use the ticket ID already locked for this tenant.
    $pdo->prepare("INSERT INTO messages(ticket_id,author_name,kind,body) VALUES(?,'Westy workflow','system',?)")
        ->execute([$ticketId,'Westy close_self_recovered: '.$summary]);
    $result = westy_workflow_self_recovered_result($run,$p);
    // Keep the legacy no-charge receipt class for rollback and immutable closure lookups.
    $pdo->prepare("INSERT INTO westy_workflow_receipts(tenant_id,workflow_id,event_key,request_sha256,action,version,response_json,received_at)
        VALUES(?,?,?,?,'close_no_action',?,?,?)")->execute([$tenantId,$run['id'],$p['event_key'],$requestHash,$run['version'],json_encode($result,JSON_THROW_ON_ERROR),$now]);
    return $result;
}

/** One local transaction; zero network, mail, AI, financial, or endpoint calls. */
function westy_workflow_receive(PDO $pdo, array $settings, array $p, string $requestHash, ?int $clock = null): array
{
    $self = ($p['action'] ?? null) === 'close_self_recovered';
    if ($self && ($p['schema_version'] ?? null) !== 1) throw new InvalidArgumentException('invalid_action');
    if (($p['schema_version'] ?? null) === 4) {
        require_once __DIR__ . '/westy_work_log.php';
        return westy_workflow_v4_receive($pdo, $settings, $p, $requestHash);
    }
    if (($p['schema_version'] ?? null) === 3) {
        require_once __DIR__.'/westy_hardware.php';
        return westy_hardware_receive($pdo,$settings,$p,$requestHash);
    }
    $settings = westy_workflow_settings($settings);
    westy_workflow_schema_ready($pdo, $p['action']);
    if ($self && (!is_string($p['summary'] ?? null) || !mb_check_encoding($p['summary'],'UTF-8'))) {
        throw new InvalidArgumentException('invalid_request');
    }
    if (($p['schema_version'] ?? null) === 2) {
        require_once __DIR__ . '/westy_workflow_grants.php';
        westy_workflow_resume_schema_ready($pdo);
    }
    if ($self && ($p['verification_method'] ?? null) === 'alert_self_recovery_after_handoff') {
        require_once __DIR__ . '/westy_workflow_grants.php';
        westy_workflow_resume_schema_ready($pdo);
    }
    $takeback = ($p['schema_version'] ?? null) === 2 && $p['action'] === 'takeback';
    $managed = !in_array($p['tenant_slug'], ['8west', 'internal'], true);
    if ($managed && ($settings['managed_providers_enabled'] ?? false) !== true) throw new RuntimeException('unauthorized');
    if ($pdo->inTransaction()) throw new RuntimeException('transaction_ownership_required');
    $pdo->beginTransaction();
    try {
        $lock = westy_workflow_lock($pdo);
        // Tenant -> customer binding -> ticket -> run is the shared lock order.
        $tenant = westy_workflow_row($pdo, 'SELECT id,slug FROM tenants WHERE slug = ?' . $lock, [$p['tenant_slug']]);
        if (!$tenant || $tenant['slug'] !== $p['tenant_slug']) throw new RuntimeException('unauthorized');
        $tid = (int)$tenant['id'];
        if ($managed) {
            $provider = suite_managed_provider($pdo, $p['tenant_slug'], true);
            if ($provider === null || (int)$provider['tenant_id'] !== $tid) throw new RuntimeException('unauthorized');
        }
        $identity = westy_workflow_row($pdo, 'SELECT id FROM svc_identities WHERE tenant_id = ? AND service = ? AND is_active = 1' . $lock, [$tid, WESTY_WORKFLOW_SERVICE]);
        if (!$identity) throw new RuntimeException('unauthorized');
        $binding = westy_workflow_row($pdo, 'SELECT client_id FROM suite_customer_sync_bindings WHERE tenant_id = ? AND customer_id = ? AND status = ?' . $lock, [$tid,$p['customer_id'],'active']);
        if (!$binding || !managed_customer_operational($pdo, $tid, (int)$binding['client_id'], true)) {
            throw new WestyWorkflowConflict(($takeback || $self) ? 'binding_changed' : 'active_customer_binding_required');
        }
        $prior = westy_workflow_row($pdo, 'SELECT request_sha256,response_json FROM westy_workflow_receipts WHERE tenant_id = ? AND event_key = ?', [$tid,$p['event_key']]);
        if ($prior) {
            if ($takeback) throw new WestyWorkflowConflict('version_conflict');
            if (!hash_equals($prior['request_sha256'], $requestHash)) throw new WestyWorkflowConflict($self ? 'version_conflict' : 'event_key_conflict');
            $result = ($p['schema_version'] ?? null) === 2
                ? westy_workflow_v2_replay($pdo,$tid,$p,$requestHash)
                : json_decode($prior['response_json'], true, 16, JSON_THROW_ON_ERROR);
            if ($self) {
                // MySQL sorts JSON object keys. Restore the wire order and retain every frozen value.
                $result = array_replace(westy_workflow_self_recovered_result($result,$result),$result);
            }
            $result['replayed'] = true; $pdo->commit(); return $result;
        }
        $ticket = westy_workflow_row($pdo, 'SELECT * FROM tickets WHERE tenant_id = ? AND external_key = ?' . $lock, [$tid,$p['alert_key']]);
        $run = westy_workflow_row($pdo, 'SELECT * FROM westy_workflows WHERE tenant_id = ? AND workflow_key = ?' . $lock, [$tid,$p['workflow_key']]);
        if ($run && ($run['customer_id'] !== $p['customer_id'] || $run['alert_key'] !== $p['alert_key'] || !$ticket || (int)$run['ticket_id'] !== (int)$ticket['id'])) throw new WestyWorkflowConflict(($takeback || $self) ? 'binding_changed' : 'workflow_scope_conflict');
        if ($ticket && (int)$ticket['client_id'] !== (int)$binding['client_id']) throw new WestyWorkflowConflict(($takeback || $self) ? 'binding_changed' : 'ticket_customer_conflict');
        if ($p['action'] === 'status') {
            if (!$run) throw new WestyWorkflowConflict('workflow_not_found');
            if (($p['schema_version'] ?? null) === 2) {
                $result = westy_workflow_v2_status($pdo,$tid,$binding,$ticket,$run,$p);
                $pdo->commit(); return $result;
            }
            $result = westy_workflow_result($run, 'status', null) + array_intersect_key($p, array_flip(['event_key','tenant_slug','customer_id','alert_key'])); $pdo->commit(); return $result;
        }
        if ($takeback) {
            if (!$run || !$ticket) throw new WestyWorkflowConflict('binding_changed');
            $result = westy_workflow_takeback($pdo,$tid,$binding,$ticket,$run,$p,$requestHash,gmdate('Y-m-d H:i:s',$clock));
            $pdo->commit(); return $result;
        }
        $now = gmdate('Y-m-d H:i:s');
        if ($self) {
            $result = westy_workflow_close_self_recovered($pdo,$tid,$binding,$ticket,$run,$p,$requestHash,$now);
            $pdo->commit(); return $result;
        }
        if (($p['schema_version'] ?? null) === 2) {
            $result = westy_workflow_resume($pdo,$tid,$binding,$ticket,$run,$p,$requestHash,$now);
            $pdo->commit(); return $result;
        }
        if ($p['action'] === 'claim') {
            if ($run || $p['expected_version'] !== 0) throw new WestyWorkflowConflict('workflow_already_claimed');
            if ($ticket) {
                $other = westy_workflow_row($pdo, 'SELECT id FROM westy_workflows WHERE tenant_id = ? AND ticket_id = ?', [$tid,$ticket['id']]);
                $work = westy_workflow_row($pdo, "SELECT id FROM messages WHERE ticket_id = ? AND kind <> 'system' LIMIT 1", [$ticket['id']]);
                $time = westy_workflow_row($pdo, 'SELECT id FROM time_entries WHERE tenant_id = ? AND ticket_id = ? LIMIT 1', [$tid,$ticket['id']]);
                if ($other || $work || $time || $ticket['status'] !== 'open' || $ticket['assignee_id'] !== null || $ticket['merged_into_id'] !== null || (int)$ticket['auto_close_eligible'] !== 1) throw new WestyWorkflowConflict('human_owns_ticket');
            } else {
                $goal = service_goal_snapshot_for_new_ticket($pdo, $tid, (int)$binding['client_id'], 'normal');
                $pdo->prepare('INSERT INTO tickets (tenant_id,client_id,subject,priority,channel,external_key,auto_close_eligible,sla_due_at,service_goal_target_id,created_at,updated_at) VALUES (?,?,?,?,?,?,0,?,?,?,?)')
                    ->execute([$tid,$binding['client_id'],'Milepost ' . $p['alert_key'] . ' - Westy troubleshooting','normal','alert',$p['alert_key'],$goal['due_at'],$goal['target_id'],$goal['opened_at'],$goal['opened_at']]);
                $ticket = ['id'=>(int)$pdo->lastInsertId()];
            }
            $pdo->prepare("UPDATE tickets SET status = 'in_progress',auto_close_eligible = 0 WHERE id = ? AND tenant_id = ?")->execute([$ticket['id'],$tid]);
            $pdo->prepare('INSERT INTO westy_workflows (tenant_id,client_id,customer_id,ticket_id,workflow_key,alert_key,state,version,summary,started_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$tid,$binding['client_id'],$p['customer_id'],$ticket['id'],$p['workflow_key'],$p['alert_key'],'working',1,$p['summary'],$now,$now]);
            $run = ['id'=>(int)$pdo->lastInsertId(),'ticket_id'=>$ticket['id'],'workflow_key'=>$p['workflow_key'],'version'=>1,'state'=>'working'];
        } else {
            if (!$run) throw new WestyWorkflowConflict('workflow_not_found');
            if ((int)$run['version'] !== $p['expected_version']) throw new WestyWorkflowConflict('version_conflict');
            if ($run['state'] !== 'working' || $ticket['status'] !== 'in_progress' || $ticket['assignee_id'] !== null || $ticket['merged_into_id'] !== null) throw new WestyWorkflowConflict('human_owns_ticket');
            $closing = in_array($p['action'], ['resolve','close_no_action'], true);
            if ($closing && str_replace(' ', 'T', $run['started_at']) . 'Z' > $p['job_completed_at']) throw new WestyWorkflowConflict('job_predates_workflow');
            $state = match ($p['action']) { 'resolve'=>'resolved', 'close_no_action'=>'closed_no_action', 'escalate'=>'needs_human', default=>'working' };
            if ($p['action'] === 'escalate') {
                if ($p['assignee_id'] !== null && !westy_workflow_row($pdo, "SELECT id FROM users WHERE tenant_id = ? AND id = ? AND is_active = 1 AND role IN ('owner','admin','tech')" . $lock, [$tid,$p['assignee_id']])) throw new WestyWorkflowConflict('assignee_unavailable');
                $pdo->prepare("UPDATE tickets SET status = 'open',assignee_id = ?,auto_close_eligible = 0 WHERE tenant_id = ? AND id = ?")->execute([$p['assignee_id'],$tid,$ticket['id']]);
            } elseif ($closing) {
                if ($p['action'] === 'resolve') {
                    require_once __DIR__ . '/westy_work_log.php';
                    westy_work_log_schema_ready($pdo);
                }
                $pdo->prepare("UPDATE tickets SET status = 'resolved',resolved_at = ?,auto_close_eligible = 0 WHERE tenant_id = ? AND id = ?")->execute([$now,$tid,$ticket['id']]);
            }
            $run['version'] = (int)$run['version'] + 1; $run['state'] = $state;
            $pdo->prepare('UPDATE westy_workflows SET state = ?,version = ?,summary = ?,evidence_sha256 = ?,job_id = ?,job_completed_at = ?,alert_resolved_at = ?,closed_at = ?,updated_at = ? WHERE tenant_id = ? AND id = ?')
                ->execute([$state,$run['version'],$p['summary'],$p['evidence_sha256'],$p['job_id'],$p['job_completed_at'] === null ? null : gmdate('Y-m-d H:i:s',strtotime($p['job_completed_at'])),$p['alert_resolved_at'] === null ? null : gmdate('Y-m-d H:i:s',strtotime($p['alert_resolved_at'])),$closing ? $now : null,$now,$tid,$run['id']]);
        }
        // System evidence is never a customer reply or an approved time entry.
        $pdo->prepare('INSERT INTO messages (ticket_id,author_name,kind,body) VALUES (?,?,?,?)')->execute([$ticket['id'],'Westy workflow','system','Westy ' . $p['action'] . ': ' . $p['summary']]);
        $result = westy_workflow_result($run, $p['action'], $p['event_key']) + array_intersect_key($p, array_flip(['event_key','tenant_slug','customer_id','alert_key']));
        $pdo->prepare('INSERT INTO westy_workflow_receipts (tenant_id,workflow_id,event_key,request_sha256,action,version,response_json,received_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$tid,$run['id'],$p['event_key'],$requestHash,$p['action'],$run['version'],json_encode($result,JSON_THROW_ON_ERROR),$now]);
        if ($p['action'] === 'resolve') {
            $billingEvent = 'safeharbor-billing:' . substr(hash('sha256',$p['tenant_slug'] . ':' . $p['workflow_key']),0,32);
            $pdo->prepare("INSERT INTO westy_billing_outbox (tenant_id,workflow_id,event_key,state,detail_code,created_at,updated_at)
                VALUES (?,?,?,'qa_pending','qa_review_required',?,?)")
                ->execute([$tid,$run['id'],$billingEvent,$now,$now]);
        }
        // The stable event UUID is also the public receipt ID; database IDs
        // remain internal, and an exact replay returns identical source facts.
        $pdo->commit(); return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

/** Read-only ticket card. Absence before migration is normal while gated off. */
function westy_workflow_ticket(PDO $pdo, int $tenantId, int $ticketId): ?array
{
    try {
        return westy_workflow_row($pdo, 'SELECT workflow.*,billing.state AS billing_state,billing.detail_code AS billing_detail,billing.response_json AS billing_response FROM westy_workflows workflow LEFT JOIN westy_billing_outbox billing ON billing.tenant_id=workflow.tenant_id AND billing.workflow_id=workflow.id WHERE workflow.tenant_id = ? AND workflow.ticket_id = ?', [$tenantId,$ticketId]);
    } catch (PDOException $error) {
        // Historical evidence stays visible when automation is disabled. Before
        // migration, the ordinary ticket page remains quiet and fully usable.
        if (($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' && (int)($error->errorInfo[1]??0)===1146)
            || ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite' && str_contains($error->getMessage(),'no such table:'))) return null;
        throw $error;
    }
}

/** Current service ownership and final no-action closures, in one scoped read per batch even with automation disabled. */
function westy_workflow_ticket_owners(PDO $pdo, int $tenantId, array $tickets): array
{
    $ids = [];
    foreach ($tickets as &$ticket) {
        $ticket['westy_owned'] = false;
        $ticket['closed_no_action'] = false;
        if ((int)($ticket['tenant_id'] ?? 0) === $tenantId && (int)($ticket['id'] ?? 0) > 0) {
            $ids[(int)$ticket['id']] = (int)$ticket['id'];
        }
    }
    unset($ticket);
    $runs = [];
    try {
        foreach (array_chunk(array_values($ids), 500) as $batch) {
            $s = $pdo->prepare("SELECT w.ticket_id,w.client_id,w.state FROM westy_workflows w
                JOIN tickets t ON t.id=w.ticket_id AND t.tenant_id=w.tenant_id AND t.client_id=w.client_id
                WHERE w.tenant_id=? AND t.tenant_id=?
                AND (w.state IN ('closed_no_action','closed_self_recovered') OR (w.state='working' AND t.status='in_progress' AND t.assignee_id IS NULL))
                AND t.id IN (" . implode(',', array_fill(0, count($batch), '?')) . ")");
            $s->execute(array_merge([$tenantId,$tenantId], $batch));
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) $runs[(int)$row['ticket_id']] = $row;
        }
    } catch (PDOException $error) {
        if (!(($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' && (int)($error->errorInfo[1]??0)===1146)
            || ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite' && str_contains($error->getMessage(),'no such table:')))) throw $error;
    }
    foreach ($tickets as &$ticket) {
        $run = $runs[(int)($ticket['id'] ?? 0)] ?? null;
        if ($run && (int)($ticket['tenant_id'] ?? 0) === $tenantId && (int)$run['client_id'] === (int)($ticket['client_id'] ?? 0)) {
            $ticket['closed_no_action'] = in_array($run['state'],WESTY_WORKFLOW_NO_CHARGE_STATES,true);
            $ticket['westy_owned'] = $run['state'] === 'working' && ($ticket['status'] ?? '') === 'in_progress' && empty($ticket['assignee_id']);
        }
    }
    unset($ticket);
    return $tickets;
}

function westy_billing_released_without_review(?string $detail): bool
{
    return $detail === 'qa_not_received' || str_starts_with($detail ?? '', 'qa_not_received:');
}

/** Keep the timeout visible alongside the current dispatch or QA outcome in the existing 64-byte detail. */
function westy_billing_next_detail(?string $previous, string $reason): string
{
    $prefix = westy_billing_released_without_review($previous) ? 'qa_not_received:' : '';
    if (preg_match('/\A[a-z_]+\z/D', $reason) !== 1 || strlen($prefix . $reason) > 64) $reason = 'billing_review_required';
    return $prefix . $reason;
}

function westy_workflow_card(array $run): string
{
    $billingReceipt=is_string($run['billing_response']??null)?json_decode($run['billing_response'],true):null;
    $included=($run['state']??null)==='resolved' && ($run['billing_state']??null)==='accepted' && ($billingReceipt['completion']['state']??null)==='included'
        && ($billingReceipt['completion']['additional_amount_cents']??null)===0
        && ($billingReceipt['completion']['source']['run_key']??null)===($run['workflow_key']??null);
    $labels = ['working'=>'Westy is troubleshooting','needs_human'=>'A technician is needed','human_owned'=>'A technician owns this ticket',
        'resolved'=>'Recovery verified','closed_no_action'=>'Closed without action','closed_self_recovered'=>'Alert recovered by itself'];
    $explanations = ['working'=>'Review progress and approve commands in Milepost. Taking over here pauses Westy before his next action.',
        'needs_human'=>'Westy stopped and left the findings below. Review the assigned technician or assign one to continue.',
        'human_owned'=>'Someone changed the ticket or added work. Westy cannot close it automatically.',
        'closed_no_action'=>'No action was needed. A read-only check found this alert is normal for this computer.',
        'closed_self_recovered'=>'The alert cleared before Westy ran a repair. No repair, time entry, QA review or charge.',
        'resolved'=>'Milepost recorded a completed agent job and fresh recovery of the original alert.'];
    $state = (string)$run['state'];
    $noCharge = in_array($state,WESTY_WORKFLOW_NO_CHARGE_STATES,true);
    $escape = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    $html = '<section class="card westy-workflow-card" aria-labelledby="westy-workflow-title" data-workflow-state="' . $escape($state) . '">'
        . '<div class="westy-workflow-heading"><span class="westy-workflow-mark" aria-hidden="true">W</span><div><span class="rail-k">Troubleshooting</span>'
        . '<h2 id="westy-workflow-title">' . $escape($labels[$state] ?? 'Workflow status unavailable') . '</h2></div></div>'
        . '<p>' . $escape($explanations[$state] ?? 'Open Milepost to review this workflow.') . '</p>'
        . '<p class="westy-workflow-summary">' . $escape($run['summary']) . '</p>'
        . '<div class="westy-workflow-actions"><a class="btn-primary btn-sm" href="https://support.8westit.com/westy_diag.php?workflow=' . rawurlencode($run['workflow_key']) . '">Open troubleshooting</a>';
    if ($state === 'working') {
        $html .= '<button type="button" class="btn-ghost btn-sm" data-action="assignee" data-id="' . (int)$run['ticket_id'] . '">Take over ticket</button>';
    }
    $grantControl = $run['grant_control'] ?? '';
    if (in_array($grantControl,['create','cancel'],true)) {
        $html .= '<button type="button" class="btn-primary btn-sm" data-workflow-grant="'.$escape($grantControl).'" data-ticket-id="'.(int)$run['ticket_id'].'"'
            . ' data-workflow-key="'.$escape($run['workflow_key']).'" data-version="'.(int)$run['grant_version'].'" data-grant-key="'.$escape($run['grant_key'] ?? '').'">'
            . ($grantControl === 'create' ? 'Return to Westy' : 'Cancel return request') . '</button>';
    }
    if (!$noCharge && !$included && ($state === 'resolved' || !empty($run['closed_at']))) $html .= '<a class="btn-ghost btn-sm" href="/time.php">Review time &amp; billing</a>';
    $html .= '</div>';
    if ($grantControl === 'create') $html .= '<p class="rail-note">You stay assigned until Milepost confirms the earlier commands were not sent and Westy accepts your return request.</p>';
    elseif (in_array($grantControl,['pending','cancel'],true)) $html .= '<p class="rail-note">A return request is recorded. It does not change the current owner. Its creator can cancel it until Westy accepts it.</p>';
    if ($grantControl !== '') $html .= '<p class="rail-note" data-workflow-grant-notice role="status" aria-live="polite"></p>';
    if (!$noCharge && isset($run['billing_state'])) {
        $billingLabels = ['qa_pending'=>'Waiting for the 24-hour review', 'waiting_for_time'=>'Billing is waiting for approved time and its Coastmark export.', 'ready'=>'Billing handoff is ready.',
            'sending'=>'Checking the billing handoff.', 'uncertain'=>'Billing receipt is being reconciled. No invoice email has been sent by Safeharbor.',
            'accepted'=>'Coastmark received the handoff. Review the invoice before sending.', 'blocked'=>'Billing needs a technician review before it can continue.'];
        if ($included) $billingLabels['accepted']='Service complete. Coastmark confirmed this work is covered by the customer plan. No extra charge.';
        $detail=$run['billing_detail']??null;
        if ($detail==='qa_review_required') $billingLabels['waiting_for_time']=$billingLabels['qa_pending'];
        $billingLabels['accepted']=match ($detail) {
            'ai_service_priced'=>'AI service recorded. Coastmark added the fee to a draft invoice for review.',
            'ai_service_included'=>'AI service recorded. Covered by the customer plan. No extra charge.',
            'ai_service_unmapped','ai_service_held'=>'AI service recorded. Coastmark is holding it for a person to review. No charge yet.',
            'ai_service_superseded_by_time'=>'AI service recorded. Staff time is billed for this ticket instead.',
            default=>$billingLabels['accepted'],
        };
        $html .= '<p class="rail-note">' . $escape($billingLabels[$run['billing_state']] ?? 'Billing status unavailable.') . '</p>';
        if (westy_billing_released_without_review($run['billing_detail'] ?? null)) {
            $html .= '<p class="rail-note">Released without a review (billed as staff time only)</p>';
        }
        if ($run['billing_state'] === 'accepted' && is_string($run['billing_response'] ?? null)) {
            $receipt = json_decode($run['billing_response'], true);
            foreach (array_slice(is_array($receipt['invoices'] ?? null) ? $receipt['invoices'] : [], 0, 10) as $invoice) {
                if (is_int($invoice['invoice_id'] ?? null) && $invoice['invoice_id'] > 0) $html .= '<a class="link" href="https://coastmark.8westit.com/invoices/' . $invoice['invoice_id'] . '">Open invoice ' . $invoice['invoice_id'] . ' for review</a> ';
            }
        }
    }
    if (!empty($run['evidence_sha256'])) {
        $evidenceLabel = match ($state) {
            'closed_self_recovered'=>'Self-recovery evidence', 'closed_no_action'=>'Read-only check evidence', default=>'Recovery evidence',
        };
        $evidence = $state === 'closed_self_recovered' ? 'Alert recovered ' . $escape($run['alert_resolved_at']) . ' UTC' : 'Agent job ' . (int)$run['job_id'];
        $html .= '<details class="westy-workflow-evidence"><summary>' . $evidenceLabel . '</summary><p>' . $evidence . '</p><code>' . $escape($run['evidence_sha256']) . '</code><p>Closed ' . $escape($run['closed_at']) . ' UTC</p></details>';
    }
    return $html . '</section>';
}
