<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/time_entries.php';
require_once __DIR__ . '/../lib/westy_workflow.php';

// Give each service its own connection. Return lock failures to the parent so
// it can report both sides of the race. A timeout never counts as a deadlock.
if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (PHP_SAPI !== 'cli' || getenv('SAFEHARBOR_TICKET_ACTION_TEST_DISPOSABLE_SERVER') !== '1') exit(2);
    [$login, $job, $event, $writer] = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    $db = new PDO(...$login);
    $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->exec('SET innodb_lock_wait_timeout=20');
    $db->exec("SET time_zone='+00:00'");
    echo $db->query('SELECT CONNECTION_ID()')->fetchColumn() . "\n";
    flush();
    try {
        $ticketId = (int)substr($event['alert_key'], 6);
        if ($job === 'receiver') {
            $result = westy_time_send($db, $event);
        } elseif ($writer === 'legacy') {
            $db->prepare("INSERT INTO time_entries(ticket_id,user_id,minutes,note,billable) VALUES(?,301,5,'Legacy work',0)")
                ->execute([$ticketId]);
            $entry = $db->prepare('SELECT ticket_id,approval_status,source FROM time_entries WHERE tenant_id=3 AND ticket_id=?');
            $entry->execute([$ticketId]);
            $result = $entry->fetch(PDO::FETCH_ASSOC) ?: [];
        } else {
            // With an explicit transaction, the ticket/client SELECT inside
            // time_entry_create opens a read view before the receiver commits.
            if ($writer === 'transaction') $db->beginTransaction();
            $result = time_entry_create($db, 3, 301, [
                'ticket_id' => $ticketId, 'source' => 'suggestion',
                'entry_key' => 'time:' . $event['event_key'], 'minutes' => 5, 'billable' => false,
                'worked_at' => $event['occurred_at'], 'note' => 'Synthetic technician work',
            ]);
            if ($writer === 'transaction') $db->commit();
        }
        echo json_encode($result, JSON_THROW_ON_ERROR);
    } catch (PDOException $e) {
        $errno = (int)($e->errorInfo[1] ?? 0);
        if (!in_array([$e->getCode(), $errno], [['40001', 1213], ['HY000', 1205]], true)) throw $e;
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['sqlstate' => $e->getCode(), 'mysql_error' => $errno], JSON_THROW_ON_ERROR);
    }
    exit;
}

function westy_time_send(PDO $db, array $event): array
{
    $body = json_encode($event, JSON_THROW_ON_ERROR);
    return westy_workflow_receive($db, ['enabled' => true, 'hmac_secret' => str_repeat('x', 32)],
        westy_workflow_request($body), hash('sha256', $body));
}

function westy_time_event(int $ticketId, string $action): array
{
    return [
        'schema_version' => 1, 'event_key' => '44444444-4444-4444-8444-' . bin2hex(random_bytes(6)),
        'workflow_key' => sprintf('ae238bd5-59ac-4816-ab9d-%012d', $ticketId),
        'tenant_slug' => 'internal', 'customer_id' => '22222222-2222-4222-8222-222222222223',
        'alert_key' => 'alert:' . $ticketId, 'action' => $action, 'expected_version' => $action === 'claim' ? 0 : 1,
        'summary' => 'Checking the device', 'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'evidence_sha256' => null, 'verification_method' => null, 'job_id' => null, 'job_completed_at' => null,
        'alert_resolved_at' => null, 'assignee_id' => null,
    ];
}

function westy_time_race(PDO $admin, array $login, int $ticketId, string $action, string $writer = 'autocommit'): array
{
    $event = westy_time_event($ticketId, $action);
    $admin->prepare("INSERT INTO tickets(id,tenant_id,client_id,subject,channel,status,external_key,auto_close_eligible,sla_due_at)
        VALUES(?,3,31,'Race fixture','alert',?,?,?,UTC_TIMESTAMP())")
        ->execute([$ticketId, $action === 'claim' ? 'open' : 'in_progress', $event['alert_key'], (int)($action === 'claim')]);
    if ($action === 'progress') {
        $admin->prepare("INSERT INTO westy_workflows(tenant_id,client_id,customer_id,ticket_id,workflow_key,alert_key,state,version,summary,started_at,updated_at)
            VALUES(3,31,?,?,?,?,'working',1,'Checking',UTC_TIMESTAMP(),UTC_TIMESTAMP())")
            ->execute([$event['customer_id'], $ticketId, $event['workflow_key'], $event['alert_key']]);
    }

    // Hold the binding so the receiver owns the tenant but has not reached the
    // ticket or workflow. Only release it once InnoDB shows the time writer
    // waiting on that same receiver's tenant lock.
    $wait = $admin->prepare('SELECT 1 FROM performance_schema.data_lock_waits w
        JOIN performance_schema.threads r ON r.THREAD_ID=w.REQUESTING_THREAD_ID
        JOIN performance_schema.threads b ON b.THREAD_ID=w.BLOCKING_THREAD_ID
        JOIN performance_schema.data_locks l ON l.ENGINE=w.ENGINE AND l.ENGINE_LOCK_ID=w.REQUESTING_ENGINE_LOCK_ID
        WHERE r.PROCESSLIST_ID=? AND b.PROCESSLIST_ID=? AND l.OBJECT_SCHEMA=DATABASE() AND l.OBJECT_NAME=?');
    $blocker = (int)$admin->query('SELECT CONNECTION_ID()')->fetchColumn();
    $children = [];
    $admin->beginTransaction();
    try {
        $admin->query('SELECT id FROM suite_customer_sync_bindings WHERE tenant_id=3 AND client_id=31 FOR UPDATE')->fetchColumn();
        foreach (['receiver' => 'suite_customer_sync_bindings', 'time' => 'tenants'] as $job => $table) {
            $proc = proc_open([PHP_BINARY, __FILE__], [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']], $pipes);
            if (!is_resource($proc)) throw new RuntimeException("Failed to start $job");
            $children[$job] = [$proc, $pipes];
            fwrite($pipes[0], json_encode([$login, $job, $event, $writer], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 25);
            $id = (int)fgets($pipes[1]);
            $deadline = microtime(true) + 8;
            do {
                $wait->execute([$id, $blocker, $table]);
                if ($wait->fetchColumn()) break;
                if (!proc_get_status($proc)['running']) {
                    throw new RuntimeException("$job exited before waiting on $table: "
                        . stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
                }
                if (microtime(true) >= $deadline) throw new RuntimeException("$job did not wait on $table for connection $blocker");
                usleep(20000);
            } while (true);
            $blocker = $id;
        }
        // Record the time writer's granted row locks before the receiver advances.
        $held = $admin->prepare("SELECT l.OBJECT_NAME AS table_name, l.INDEX_NAME AS index_name,
                l.LOCK_MODE AS lock_mode, l.LOCK_DATA AS record_key FROM performance_schema.data_locks l
            JOIN performance_schema.threads t ON t.THREAD_ID=l.THREAD_ID
            WHERE t.PROCESSLIST_ID=? AND l.OBJECT_SCHEMA=DATABASE() AND l.LOCK_TYPE='RECORD'
              AND l.LOCK_STATUS='GRANTED' AND l.OBJECT_NAME IN ('tickets','westy_workflows')");
        $held->execute([$blocker]);
        $results = ['held_before_tenant' => $held->fetchAll(PDO::FETCH_ASSOC)];
        $admin->commit();
        foreach ($children as $job => [$proc, $pipes]) {
            $result = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
            if ($exit !== 0 || $error !== '') {
                $results[$job] = ['exit' => $exit, 'error' => trim($error)];
                continue;
            }
            $results[$job] = array_intersect_key(json_decode($result, true, 16, JSON_THROW_ON_ERROR),
                array_flip(['ticket_id', 'state', 'version', 'approval_status', 'source', 'replayed', 'sqlstate', 'mysql_error']));
        }
        $run = $admin->prepare('SELECT state,version FROM westy_workflows WHERE tenant_id=3 AND ticket_id=?');
        $run->execute([$ticketId]);
        $results['final'] = $run->fetch(PDO::FETCH_ASSOC) ?: null;
        $counts = $admin->prepare("SELECT (SELECT COUNT(*) FROM westy_workflow_receipts WHERE tenant_id=3 AND event_key=?) AS receipts,
            (SELECT COUNT(*) FROM time_entries WHERE tenant_id=3 AND ticket_id=?) AS time_entries");
        $counts->execute([$event['event_key'], $ticketId]);
        $results['committed'] = array_map('intval', $counts->fetch(PDO::FETCH_ASSOC));
        if (isset($results['receiver']['error']) || isset($results['time']['error'])) {
            throw new RuntimeException('Race worker failed: ' . json_encode($results, JSON_THROW_ON_ERROR));
        }
        return $results;
    } finally {
        if ($admin->inTransaction()) $admin->rollBack();
        foreach ($children as [$proc, $pipes]) {
            if (!is_resource($proc)) continue;
            proc_terminate($proc);
            foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
            proc_close($proc);
        }
    }
}

function westy_time_lock_checks(PDO $admin, array $login, callable $check): void
{
    $admin->exec("INSERT INTO tenants(id,name,slug,plan) VALUES(3,'Race fixture','internal','suite')");
    $admin->exec("INSERT INTO clients(id,tenant_id,name) VALUES(31,3,'Race client')");
    $admin->exec("INSERT INTO users(id,tenant_id,email,password_hash,full_name,initials,role,is_active)
        VALUES(301,3,'race@example.test','synthetic','Race Tech','RT','tech',1)");
    $admin->exec("INSERT INTO svc_identities(tenant_id,service,display_name) VALUES(3,'milepost-workflow','Test receiver')");
    $admin->exec("INSERT INTO suite_customer_sync_bindings(tenant_id,customer_id,client_id,source_version,display_name,status,last_event_id,last_occurred_at,last_request_sha256)
        VALUES(3,'22222222-2222-4222-8222-222222222223',31,1,'Race client','active','33333333-3333-4333-8333-333333333333',UTC_TIMESTAMP(),REPEAT('a',64))");

    $health = 'SELECT westy_close_no_action_schema_health()';
    $check((int)$admin->query($health)->fetchColumn() === 1, 'the full fresh schema publishes a healthy no-action capability');
    // Reproduce 476dbea first, with its trigger in its original position after
    // the time validator. All other full-schema triggers and foreign keys run.
    $admin->exec('DROP TRIGGER trg_westy_no_action_time_insert');
    $oldTrigger = "CREATE TRIGGER trg_westy_no_action_time_insert BEFORE INSERT ON time_entries FOR EACH ROW %s BEGIN
        IF (SELECT state FROM westy_workflows WHERE tenant_id=NEW.tenant_id AND ticket_id=NEW.ticket_id FOR UPDATE) = 'closed_no_action' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No time for a no-action closure';
        END IF;
    END";
    $admin->exec(sprintf($oldTrigger, ''));
    $old = westy_time_race($admin, $login, 7101, 'progress');
    $deadlocks = (int)(($old['receiver']['mysql_error'] ?? 0) === 1213) + (int)(($old['time']['mysql_error'] ?? 0) === 1213);
    $oldTables = array_column($old['held_before_tenant'], 'table_name');
    $check(in_array('westy_workflows', $oldTables, true) && $deadlocks === 1
        && !in_array(1205, [$old['receiver']['mysql_error'] ?? null, $old['time']['mysql_error'] ?? null], true),
        "476dbea time insert vs progress: observed $deadlocks InnoDB 1213, tables already locked before the tenant: "
        . (implode(', ', $oldTables) ?: 'none') . ' ' . json_encode($old, JSON_THROW_ON_ERROR));
    $admin->exec('DROP TRIGGER trg_westy_no_action_time_insert');
    $admin->exec(sprintf($oldTrigger, 'PRECEDES trg_time_entries_before_insert'));
    $check((int)$admin->query($health)->fetchColumn() === 0,
        'the final health routine rejects the old workflow-first insert body even in the correct trigger position');
    // Keep the SQL from 1579282 as a second control. The joined ticket is
    // read inside a stored SET expression before the tenant can be granted.
    $admin->exec('DROP TRIGGER trg_westy_no_action_time_insert');
    $admin->exec("CREATE TRIGGER trg_westy_no_action_time_insert BEFORE INSERT ON time_entries
        FOR EACH ROW PRECEDES trg_time_entries_before_insert BEGIN
        DECLARE time_tenant_id INT UNSIGNED;
        DECLARE time_ticket_id INT UNSIGNED;
        SET time_tenant_id = (SELECT tenant.id FROM tenants AS tenant JOIN tickets AS ticket ON ticket.tenant_id=tenant.id
            WHERE ticket.id=NEW.ticket_id FOR SHARE OF tenant);
        IF NEW.tenant_id IS NOT NULL AND NEW.tenant_id <> time_tenant_id THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry tenant must match ticket';
        END IF;
        SET time_ticket_id = (SELECT id FROM tickets WHERE tenant_id=time_tenant_id AND id=NEW.ticket_id FOR UPDATE);
        IF time_ticket_id IS NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry ticket does not exist';
        END IF;
        IF (SELECT state FROM westy_workflows WHERE tenant_id=time_tenant_id AND ticket_id=time_ticket_id FOR UPDATE) = 'closed_no_action' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No time for a no-action closure';
        END IF;
    END");
    $previous = westy_time_race($admin, $login, 7105, 'progress');
    $previousHealth = (int)$admin->query($health)->fetchColumn();
    echo '1579282 time insert vs progress ' . json_encode($previous, JSON_THROW_ON_ERROR) . "\n";
    test_execute_sql_file($admin, __DIR__ . '/../db/migrations/041_westy_close_no_action.sql');
    $check((int)$admin->query($health)->fetchColumn() === 1,
        '041 recognizes its installed time guard');
    $failures = [];
    foreach ([
        [7102, 'progress', 'autocommit'], [7103, 'claim', 'autocommit'],
        [7106, 'progress', 'transaction'], [7107, 'claim', 'transaction'],
        [7108, 'progress', 'legacy'],
    ] as [$ticketId, $action, $writer]) {
        $label = "041 time insert vs $action on ticket $ticketId ($writer)";
        try {
            $r = westy_time_race($admin, $login, $ticketId, $action, $writer);
        } catch (Throwable $e) {
            $failures[] = "$label: " . $e->getMessage();
            continue;
        }
        $observed = "$label " . json_encode($r, JSON_THROW_ON_ERROR);
        $receiver = $r['receiver'];
        $time = $r['time'];
        $version = $action === 'progress' ? 2 : 1;
        // The five-column SQL writer has no replay response. Its persisted
        // source and row count distinguish it from the application path.
        $freshTime = $writer === 'legacy'
            ? ($time['source'] ?? null) === 'legacy'
            : ($time['replayed'] ?? null) === false;
        if ($r['held_before_tenant'] === []
            && ($receiver['state'] ?? null) === 'working' && ($receiver['ticket_id'] ?? null) === $ticketId
            && ($receiver['replayed'] ?? null) === false && ($receiver['version'] ?? null) === $version
            && ($time['approval_status'] ?? null) === 'pending' && (int)($time['ticket_id'] ?? 0) === $ticketId
            && $freshTime && ($r['final']['state'] ?? null) === 'human_owned'
            && (int)($r['final']['version'] ?? 0) === $receiver['version'] + 1
            && $r['committed'] === ['receipts' => 1, 'time_entries' => 1]) {
            $check(true, $observed);
        } else {
            $failures[] = $observed;
        }
    }
    if ($failures) $check(false, implode("\nFAIL ", $failures));
    $check(in_array('tickets', array_column($previous['held_before_tenant'], 'table_name'), true),
        '1579282 holds a ticket record before acquiring the tenant: ' . json_encode($previous, JSON_THROW_ON_ERROR));
    $check($previousHealth === 0, "the final health routine rejects the 1579282 joined SET guard (observed $previousHealth)");
}
