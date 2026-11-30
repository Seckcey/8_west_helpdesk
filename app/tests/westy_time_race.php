<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/time_entries.php';
require_once __DIR__ . '/../lib/westy_workflow.php';

// Run each real service call on its own connection. Report only InnoDB's deadlock
// error as a deadlock; a timeout, validation failure or child crash fails the test.
if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (PHP_SAPI !== 'cli' || getenv('SAFEHARBOR_TICKET_ACTION_TEST_DISPOSABLE_SERVER') !== '1') exit(2);
    [$login, $job, $event] = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    $db = new PDO(...$login);
    $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->exec('SET innodb_lock_wait_timeout=20');
    $db->exec("SET time_zone='+00:00'");
    echo $db->query('SELECT CONNECTION_ID()')->fetchColumn() . "\n";
    flush();
    try {
        if ($job === 'time') {
            $result = time_entry_create($db, 3, 301, [
                'ticket_id' => (int)substr($event['alert_key'], 6), 'source' => 'suggestion',
                'entry_key' => 'time:' . $event['event_key'], 'minutes' => 5, 'billable' => false,
                'worked_at' => $event['occurred_at'], 'note' => 'Synthetic technician work',
            ]);
        } else {
            $result = westy_time_send($db, $event);
        }
        echo json_encode($result, JSON_THROW_ON_ERROR);
    } catch (PDOException $e) {
        if ($e->getCode() !== '40001' || (int)($e->errorInfo[1] ?? 0) !== 1213) throw $e;
        echo '{"mysql_error":1213}';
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

function westy_time_race(PDO $admin, array $login, int $ticketId, string $action): array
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
            fwrite($pipes[0], json_encode([$login, $job, $event], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 25);
            $id = (int)fgets($pipes[1]);
            $deadline = microtime(true) + 8;
            do {
                $wait->execute([$id, $blocker, $table]);
                if ($wait->fetchColumn()) break;
                if (!proc_get_status($proc)['running']) throw new RuntimeException("$job exited before waiting: " . stream_get_contents($pipes[2]));
                if (microtime(true) >= $deadline) throw new RuntimeException("$job did not wait on $table for connection $blocker");
                usleep(20000);
            } while (true);
            $blocker = $id;
        }
        // Record the time writer's granted row locks before the receiver advances.
        $held = $admin->prepare("SELECT DISTINCT l.OBJECT_NAME FROM performance_schema.data_locks l
            JOIN performance_schema.threads t ON t.THREAD_ID=l.THREAD_ID
            WHERE t.PROCESSLIST_ID=? AND l.OBJECT_SCHEMA=DATABASE() AND l.LOCK_TYPE='RECORD'
              AND l.LOCK_STATUS='GRANTED' AND l.OBJECT_NAME IN ('tickets','westy_workflows')");
        $held->execute([$blocker]);
        $results = ['held_before_tenant' => $held->fetchAll(PDO::FETCH_COLUMN)];
        $admin->commit();
        foreach ($children as $job => [$proc, $pipes]) {
            $result = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($proc) !== 0 || $error !== '') throw new RuntimeException("$job failed: $error");
            $results[$job] = json_decode($result, true, 16, JSON_THROW_ON_ERROR);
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
    $check(in_array('westy_workflows', $old['held_before_tenant'], true) && $deadlocks === 1,
        "476dbea time insert vs progress: observed $deadlocks InnoDB 1213, tables already locked before the tenant: "
        . (implode(', ', $old['held_before_tenant']) ?: 'none'));
    $admin->exec('DROP TRIGGER trg_westy_no_action_time_insert');
    $admin->exec(sprintf($oldTrigger, 'PRECEDES trg_time_entries_before_insert'));
    $check((int)$admin->query($health)->fetchColumn() === 0,
        'the final health routine rejects the old workflow-first insert body even in the correct trigger position');
    test_execute_sql_file($admin, __DIR__ . '/../db/migrations/041_westy_close_no_action.sql');
    $check((int)$admin->query($health)->fetchColumn() === 1,
        '041 recognizes its installed time guard');
    foreach ([7102 => 'progress', 7103 => 'claim'] as $ticketId => $action) {
        $r = westy_time_race($admin, $login, $ticketId, $action);
        $run = $admin->prepare('SELECT state,version FROM westy_workflows WHERE tenant_id=3 AND ticket_id=?');
        $run->execute([$ticketId]);
        $final = $run->fetch(PDO::FETCH_ASSOC);
        $check($r['held_before_tenant'] === [] && ($r['receiver']['state'] ?? '') === 'working' && (int)$r['receiver']['ticket_id'] === $ticketId
            && ($r['time']['approval_status'] ?? '') === 'pending' && $r['time']['replayed'] === false
            && $final['state'] === 'human_owned' && (int)$final['version'] === (int)$r['receiver']['version'] + 1,
            "041 time insert vs workflow $action both commit once, with the usual human takeover and no deadlock");
    }
}
