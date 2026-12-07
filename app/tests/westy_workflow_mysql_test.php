<?php
/** Real migration/replay/ownership proof on a newly created disposable DB. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('SAFEHARBOR_WESTY_TEST_DISPOSABLE_SERVER') !== '1') exit(2);
$host=getenv('SAFEHARBOR_WESTY_TEST_HOST') ?: '127.0.0.1';
$port=getenv('SAFEHARBOR_WESTY_TEST_PORT') ?: '3306';
$base=getenv('SAFEHARBOR_WESTY_TEST_DB') ?: '';
if (!in_array($host,['127.0.0.1','localhost','::1'],true) || !ctype_digit($port) || (int)$port<1 || (int)$port>65535
    || preg_match('/\Asafeharbor_westy_test(?:_[a-z0-9_]+)?\z/D',$base)!==1 || strlen($base)>44) exit(2);
$database=$base.'_'.bin2hex(random_bytes(6));
$server=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",getenv('SAFEHARBOR_WESTY_TEST_USER')?:'root',getenv('SAFEHARBOR_WESTY_TEST_PASS')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
function ww_sql(PDO $pdo,string $file,?string $stopAfter=null,?string &$currentStatement=null): void {
    $delimiter=';';$buffer='';
    foreach (preg_split('/\R/',file_get_contents($file)) as $line) {
        if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i',$line,$m)) { $delimiter=$m[1]; $buffer=''; continue; }
        if (str_starts_with(ltrim($line),'--')) continue;
        $buffer.=$line."\n";
        if (str_ends_with(rtrim($buffer),$delimiter)) {
            $statement=trim(substr(rtrim($buffer),0,-strlen($delimiter)));
            $currentStatement=$statement;
            if ($statement!=='') { $q=$pdo->query($statement); while ($q->nextRowset()) {} $q->closeCursor(); }
            if ($statement===$stopAfter) return;
            $buffer='';
        }
    }
    if (trim($buffer)!=='') throw new RuntimeException('Unterminated SQL');
    if ($stopAfter!==null) throw new RuntimeException('Migration did not reach the requested interruption point');
}
function ww_wait_for_race_locks(PDO $server, array $ids, ?string $table = null): void {
    $placeholders=implode(',',array_fill(0,count($ids),'?'));
    $sql="SELECT COUNT(DISTINCT t.PROCESSLIST_ID) FROM performance_schema.data_lock_waits w
        JOIN performance_schema.threads t ON t.THREAD_ID=w.REQUESTING_THREAD_ID WHERE t.PROCESSLIST_ID IN ($placeholders)";
    $args=$ids;
    if ($table !== null) {
        $sql.=' AND EXISTS (SELECT 1 FROM performance_schema.data_locks l WHERE l.ENGINE=w.ENGINE
            AND l.ENGINE_LOCK_ID=w.REQUESTING_ENGINE_LOCK_ID AND l.OBJECT_SCHEMA=DATABASE() AND l.OBJECT_NAME=?)';
        $args[]=$table;
    }
    $waiting=$server->prepare($sql);
    $deadline=microtime(true)+8;
    do { $waiting->execute($args); $count=(int)$waiting->fetchColumn(); if ($count===count($ids)) break; usleep(20000); } while (microtime(true)<$deadline);
    ww_check($count===count($ids),'every race connection demonstrably waits at InnoDB lock'.($table === null ? '' : ' on '.$table));
}
/** Real independent connections wait at the common lock; infrastructure errors cannot pass a race. */
function ww_race(PDO $server, array $login, array $settings, array $jobs, ?int $humanTicket = null, ?int $holdAssignee = null, ?int $holdGrant = null): array {
    $code = <<<'PHP'
require $argv[1];
$in=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
$db=new PDO($in['login']['dsn'],$in['login']['user'],$in['login']['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("SET time_zone='+00:00'"); $db->exec('SET innodb_lock_wait_timeout=15');
echo $db->query('SELECT CONNECTION_ID()')->fetchColumn()."\n"; flush();
try {
  $j=$in['job'];
  if ($j['kind']==='note') {
    $db->beginTransaction();
    $ticket=westy_workflow_row($db,'SELECT id FROM tickets WHERE tenant_id=? AND id=?',[1,$j['ticket_id']]);
    if (!$ticket) throw new RuntimeException('Missing note ticket');
    $db->prepare("INSERT INTO messages(ticket_id,author_name,kind,body,created_at) VALUES(?,'Technician','note',?,UTC_TIMESTAMP())")->execute([$ticket['id'],$j['body']]);
    $r=['message_id'=>(int)$db->lastInsertId()];
    // Pause before commit when the note goes first. Its real AFTER INSERT trigger already owns the run lock.
    if (isset($j['hold_grant'])) westy_workflow_row($db,'SELECT id FROM westy_workflow_grants WHERE tenant_id=? AND id=? FOR UPDATE',[1,$j['hold_grant']]);
    else westy_workflow_row($db,'SELECT id FROM users WHERE tenant_id=? AND id=? FOR UPDATE',[1,$j['assignee_id']]);
    $db->commit();
  } elseif ($j['kind']==='grant') {
    $r=westy_workflow_grant_action($db,1,1,$j['p']);
  } else {
    $parsed=westy_workflow_request($j['raw'],$j['clock']??null,requireCloseSelfRecovered:static fn()=>westy_workflow_schema_ready($db,'close_self_recovered'));
    $r=westy_workflow_receive($db,$in['settings'],$parsed,hash('sha256',$j['raw']),$j['clock']??null);
  }
  echo json_encode(['result'=>$r],JSON_THROW_ON_ERROR);
} catch (WestyWorkflowConflict $e) { echo json_encode(['conflict'=>$e->getMessage()],JSON_THROW_ON_ERROR); }
PHP;
    $children=[]; $server->beginTransaction();
    try {
        if ($holdGrant !== null) westy_workflow_row($server,'SELECT id FROM westy_workflow_grants WHERE tenant_id=? AND id=? FOR UPDATE',[1,$holdGrant]);
        elseif ($holdAssignee !== null) westy_workflow_row($server,'SELECT id FROM users WHERE tenant_id=? AND id=? FOR UPDATE',[1,$holdAssignee]);
        elseif ($humanTicket !== null) $server->prepare("UPDATE tickets SET priority='urgent' WHERE tenant_id=1 AND id=?")->execute([$humanTicket]);
        else $server->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetchColumn();
        foreach ($jobs as $job) {
            $process=proc_open([PHP_BINARY,'-r',$code,__DIR__.'/../lib/westy_workflow_grants.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if (!is_resource($process)) throw new RuntimeException('race child failed to start');
            fwrite($pipes[0],json_encode(['login'=>$login,'settings'=>$settings,'job'=>$job],JSON_THROW_ON_ERROR)); fclose($pipes[0]);
            stream_set_timeout($pipes[1],10);
            $id=(int)trim((string)fgets($pipes[1]));
            $children[]=[$process,$pipes,$id];
            if ($id<1) throw new RuntimeException('race connection missing');
            if ($holdGrant !== null) {
                // Both writers lock the ticket. Hold the winner on consumed grant history until the other needs that ticket.
                ww_wait_for_race_locks($server,[$id],count($children)===1 ? 'westy_workflow_grants' : 'tickets');
            } elseif ($holdAssignee !== null) {
                // Start the second writer only once the first owns the run. Release it only once the second needs that run.
                ww_wait_for_race_locks($server,[$id],count($children)===1 ? 'users' : 'westy_workflows');
            }
        }
        ww_wait_for_race_locks($server,array_column($children,2));
        $server->commit(); $results=[];
        foreach ($children as [$process,$pipes,$id]) {
            $out=stream_get_contents($pipes[1]); $err=stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]); $exit=proc_close($process);
            ww_check($exit===0 && $err==='','race process completes without database/runtime error: '.$err);
            $results[]=json_decode($out,true,32,JSON_THROW_ON_ERROR);
        }
        $children=[]; return $results;
    } finally {
        if ($server->inTransaction()) $server->rollBack();
        foreach ($children as [$process,$pipes]) if (is_resource($process)) {
            proc_terminate($process);
            foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
            proc_close($process);
        }
    }
}
function ww_takeback_mysql(PDO $server, PDO $runtime, array $login, array $settings, array $base): void {
    [$local,$resume,$status]=ww_human_case($runtime,$settings,$base,30000);
    $at=ww_handoff_time($runtime,1,$local)+21600;
    $first=ww_takeback($status,2,30010,1,$at);
    $granted=ww_send_at($runtime,$settings,$first,$at);
    ww_check($granted['pending_grant']['issuer']==='system' && !$granted['replayed']
        && ww_send_at($runtime,$settings,$first,$at)===array_replace($granted,['replayed'=>true]),'takeback on real schema: DML creates and replays');
    $accepted=ww_send($runtime,$settings,array_replace($resume,['grant_key'=>$first['grant_key']]));
    westy_workflow_resume_schema_ready($runtime);
    ww_check($accepted['version']===3 && ww_same(ww_send($runtime,$settings,$status)['accepted_continuation']['original_receipt'],$accepted)
        && str_contains(ww_last_message($runtime,1,$local['ticket_id'])['body'],'try 1 of 2'),'DML runtime resumes the system grant and the existing schema check passes');

    foreach (['merge-out','message kind update'] as $i=>$kind) {
        $seed=30100+$i*20;
        [$touched,,$fresh]=ww_human_case($runtime,$settings,$base,$seed);
        $at=ww_handoff_time($runtime,1,$touched)+21600;
        if ($kind==='merge-out') {
            $runtime->prepare("UPDATE tickets SET merged_into_id=?,status='resolved',resolved_at=UTC_TIMESTAMP() WHERE tenant_id=? AND id=?")
                ->execute([$local['ticket_id'],1,$touched['ticket_id']]);
        } else {
            $runtime->prepare("UPDATE messages m JOIN tickets t ON t.id=m.ticket_id SET m.kind='note'
                WHERE t.tenant_id=? AND t.id=? AND m.kind='system' AND m.body LIKE 'Westy escalate:%'")->execute([1,$touched['ticket_id']]);
        }
        $request=ww_takeback($fresh,2,$seed+10,1,$at);
        ww_error(fn()=>ww_send_at($runtime,$settings,$request,$at),'ticket_touched','takeback real triggers: '.$kind);
        $current=ww_send($runtime,$settings,$fresh);
        ww_check($current['state']==='human_owned' && $current['version']===3 && $current['pending_grant']===null,'real '.$kind.' took ownership');
    }
    foreach (['takeback','assignee'] as $i=>$competitor) {
        $seed=30200+$i*30;
        [$assignee,,$fresh]=ww_human_case($runtime,$settings,$base,$seed);
        $at=ww_handoff_time($runtime,1,$assignee)+21600;
        $request=ww_takeback($fresh,2,$seed+10,1,$at);
        $job=['kind'=>'takeback','raw'=>json_encode($request,JSON_THROW_ON_ERROR),'clock'=>$at];
        $other=$competitor==='assignee' ? ['kind'=>'grant','p'=>$assignee]
            : ['kind'=>'takeback','raw'=>json_encode(ww_takeback($fresh,2,$seed+12,1,$at),JSON_THROW_ON_ERROR),'clock'=>$at];
        $race=ww_race($server,$login,$settings,[$job,$other]);
        $wins=array_column($race,'result'); $losses=array_column($race,'conflict');
        ww_check(count($wins)===1 && count($losses)===1,'takeback race commits exactly one grant against '.$competitor);
        $system=$wins[0]['action']==='takeback';
        $conflict=$competitor==='takeback' ? 'version_conflict' : ($system ? 'pending_grant_exists' : 'ticket_touched');
        $winner=$system ? $wins[0]['pending_grant']['grant_key'] : $wins[0]['grant_key'];
        $counts=westy_workflow_row($runtime,'SELECT COUNT(*) AS total,COUNT(pending_workflow_id) AS pending FROM westy_workflow_grants
            WHERE tenant_id=? AND workflow_key=?',[1,$assignee['workflow_key']]);
        ww_check($losses===[$conflict] && (int)$counts['total']===1 && (int)$counts['pending']===1
            && ww_send($runtime,$settings,$fresh)['pending_grant']['grant_key']===$winner,'takeback race leaves only the winner pending against '.$competitor);
    }
    foreach (['note first','takeback first'] as $i=>$order) {
        $seed=30500+$i*20;
        [$local,,$status]=ww_human_case($runtime,$settings,$base,$seed);
        $at=ww_handoff_time($runtime,1,$local)+21600;
        $request=ww_takeback($status,2,$seed+10,1,$at);
        $takeback=['kind'=>'takeback','raw'=>json_encode($request,JSON_THROW_ON_ERROR),'clock'=>$at];
        $note=['kind'=>'note','assignee_id'=>1,'ticket_id'=>$local['ticket_id'],'body'=>'Technician note during takeback'];
        if ($order==='note first') {
            [$written,$reply]=ww_race($server,$login,$settings,[$note,$takeback],holdAssignee:1);
            ww_check($reply===['conflict'=>'ticket_touched'],'a takeback waiting on a note refuses after the note commits');
        } else {
            [$reply,$written]=ww_race($server,$login,$settings,[$takeback,$note],holdAssignee:1);
            ww_check(($reply['result']['pending_grant']['grant_key']??null)===$request['grant_key'],'a takeback holding the run commits before the waiting note');
        }
        $saved=westy_workflow_row($runtime,"SELECT m.kind,m.body FROM messages m JOIN tickets t ON t.id=m.ticket_id
            WHERE t.tenant_id=? AND t.id=? AND m.id=?",[1,$local['ticket_id'],$written['result']['message_id']]);
        $storedGrant=westy_workflow_row($runtime,'SELECT grant_key FROM westy_workflow_grants WHERE tenant_id=? AND workflow_key=?',[1,$local['workflow_key']]);
        ww_check($storedGrant===($order==='note first' ? null : ['grant_key'=>$request['grant_key']]),'only a takeback that committed before the note leaves a grant');
        $current=ww_send($runtime,$settings,$status);
        ww_check($saved===['kind'=>'note','body'=>$note['body']] && $current['state']==='human_owned'
            && $current['version']===3 && $current['pending_grant']===null,'tech note commits and takes ownership: '.$order);
    }
    ww_takeback_tenants($runtime,$settings,$base,30300);
}

/** Exact shipped endpoints, real auth/CSRF/HMAC and DML DB login; only synthetic session files. */
function ww_http_server(array $config, callable $checks): void {
    $dir=sys_get_temp_dir().'/safeharbor-workflow-http-'.bin2hex(random_bytes(8)); $process=null;
    try {
        foreach (['lib','config','public/api/svc','sessions'] as $part) mkdir($dir.'/'.$part,0700,true);
        $source=realpath(__DIR__.'/../lib');
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST) as $file) {
            $target=$dir.'/lib/'.substr($file->getPathname(),strlen($source)+1);
            $file->isDir() ? mkdir($target,0700,true) : copy($file->getPathname(),$target);
        }
        foreach (['api/westy_workflow_grant.php','api/svc/westy_workflow.php','api/svc/westy_device_ownership.php'] as $file)
            copy(__DIR__.'/../public/'.$file,$dir.'/public/'.$file);
        file_put_contents($dir.'/config/config.php','<?php return '.var_export($config,true).';');
        $csrf=bin2hex(random_bytes(32)); $session=bin2hex(random_bytes(16));
        file_put_contents($dir.'/sessions/sess_'.$session,'user_id|i:1;tenant_id|i:1;csrf|s:64:"'.$csrf.'";');
        $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error); if (!$socket) throw new RuntimeException('HTTP bind failed');
        $address=stream_socket_get_name($socket,false); fclose($socket);
        $process=proc_open([PHP_BINARY,'-d','session.save_path='.$dir.'/sessions','-S',$address,'-t',$dir.'/public'],[0=>['pipe','r'],1=>['file',$dir.'/http.log','a'],2=>['file',$dir.'/http.log','a']],$pipes);
        if (!is_resource($process)) throw new RuntimeException('HTTP server failed'); fclose($pipes[0]);
        $deadline=microtime(true)+5;
        do { $probe=@stream_socket_client('tcp://'.$address,$errno,$error,0.1); if ($probe) { fclose($probe); break; } usleep(20000); } while (microtime(true)<$deadline);
        if (!$probe) throw new RuntimeException('HTTP server readiness failed');
        $send=static function(string $path,string $body,array $headers=[],string $method='POST')use($address):array {
            $http_response_header=[];
            $result=file_get_contents('http://'.$address.$path,false,stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",array_merge(['Content-Type: application/json'],$headers)),'content'=>$body,'ignore_errors'=>true,'follow_location'=>0,'timeout'=>8]]));
            if ($result===false || !preg_match('/\s(\d{3})\s/',$http_response_header[0]??'',$match)) throw new RuntimeException('HTTP request failed');
            return [(int)$match[1],$result];
        };
        $signed=static function(array $p)use($send,$config):array {
            $raw=json_encode($p,JSON_THROW_ON_ERROR); $ts=(string)time();
            return $send('/api/svc/westy_workflow.php',$raw,['X-8W-Service: milepost-workflow','X-8W-Timestamp: '.$ts,'X-8W-Signature: '.hash_hmac('sha256',WESTY_WORKFLOW_CONTEXT."\n".$ts."\n".$raw,$config['westy_workflow']['hmac_secret'])]);
        };
        $checks($send,$signed,$session,$csrf);
    } finally {
        if (is_resource($process)) { proc_terminate($process); proc_close($process); }
        if (is_dir($dir)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file) $file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());
            rmdir($dir);
        }
    }
}

function ww_http(PDO $pdo, array $config, array $base, callable $installCloseNoAction, callable $grantCloseNoAction): void {
    ww_http_server($config,static function(callable $send, callable $signed, string $session, string $csrf) use ($pdo,$config,$base,$installCloseNoAction,$grantCloseNoAction): void {
        [$grant,$resume,$status]=ww_human_case($pdo,$config['westy_workflow'],$base,7300);
        $raw=json_encode($grant,JSON_THROW_ON_ERROR); $before=ww_snapshot($pdo);
        ww_check($send('/api/westy_workflow_grant.php',$raw)[0]===302,'anonymous grant redirects to real login');
        ww_check($send('/api/westy_workflow_grant.php',$raw,['Cookie: PHPSESSID='.$session])[0]===419,'real endpoint refuses missing CSRF');
        ww_check($send('/api/westy_workflow_grant.php',$raw,['Cookie: PHPSESSID='.$session,'X-CSRF: wrong'])[0]===419,'real endpoint refuses wrong CSRF');
        ww_check($send('/api/westy_workflow_grant.php','',[],'GET')[0]===405 && ww_snapshot($pdo)===$before,'method/auth/CSRF refusals write nothing');
        $headers=['Cookie: PHPSESSID='.$session,'X-CSRF: '.$csrf];
        [$code,$result]=$send('/api/westy_workflow_grant.php',$raw,$headers);
        ww_check($code===200 && json_decode($result,true)['grant_state']==='pending','real authenticated CSRF create succeeds');
        ww_check(ww_snapshot($pdo,false)===array_diff_key($before,['westy_workflow_grants'=>true]),'HTTP grant preserves assignment/version/history');
        [$handoff,,$takebackStatus]=ww_human_case($pdo,$config['westy_workflow'],$base,30400);
        $takeback=ww_takeback($takebackStatus,$handoff['expected_version'],30410,1,time());
        $beforeTakeback=ww_snapshot($pdo);
        ww_check($signed($takeback)===[409,'{"ok":false,"error":"too_soon"}'],'takeback HTTP shapes: exact signed 409 before six hours');
        ww_check($signed($takeback+['extra'=>null])===[422,'{"ok":false,"error":"invalid_fields"}'],'takeback HTTP shapes: fourteen keys return 422');
        ww_check(ww_snapshot($pdo)===$beforeTakeback,'signed takeback refusals write nothing');
        ww_check($send('/api/svc/westy_workflow.php',json_encode($status))[0]===401,'unsigned v2 cannot read intent');
        [$code,$result]=$signed($status); $read=json_decode($result,true,32,JSON_THROW_ON_ERROR);
        ww_check($code===200 && count($read)===18 && $read['schema_version']===2 && $read['pending_grant']['grant_key']===$grant['grant_key'],'signed exact v2 status interoperates over actual receiver');
        [$code,$result]=$signed($resume); $accepted=json_decode($result,true,32,JSON_THROW_ON_ERROR);
        ww_check($code===200 && count($accepted)===18 && $accepted['request_sha256']===hash('sha256',json_encode($resume)),'signed actual receiver returns complete original raw-body proof');
        [$code,$result]=$signed($resume);
        ww_check($code===200 && ww_same(json_decode($result,true),array_replace($accepted,['replayed'=>true])),'HTTP lost-response replay preserves original proof');
        ww_check($send('/api/westy_workflow_grant.php',json_encode(array_replace($grant,['action'=>'cancel'])),$headers)[0]===409,'HTTP cancellation cannot reverse consumption');
        $claim = array_replace($base,['event_key'=>ww_key(8210),'workflow_key'=>ww_key(8211),'alert_key'=>'alert:8212']);
        $claimed = ww_send($pdo,$config['westy_workflow'],$claim);
        $close = ww_close_request($claim,8213,time());
        $before = ww_snapshot($pdo);
        $bad = ['X-8W-Service: milepost-workflow','X-8W-Timestamp: '.time(),'X-8W-Signature: '.str_repeat('0',64)];
        ww_check($send('/api/svc/westy_workflow.php',json_encode($close),$bad)[0]===401,'wrong close_no_action signature refused');
        [$code,$result] = $signed(array_replace($claim,['action'=>'status']));
        ww_check($code===409 && json_decode($result,true)===['ok'=>false,'error'=>'event_key_conflict'],
            'status cannot reuse the receipted claim key for a different body');
        $checkUnavailable = static function(string $phase,int $statusEvent) use ($pdo,$signed,$claim,$claimed,$close,$before):void {
            [$code,$result] = $signed($close);
            ww_check($code===422 && json_decode($result,true)===['ok'=>false,'error'=>'invalid_action'],
                "$phase: signed close gets the unknown-action response");
            [$code,$result] = $signed(array_replace($close,['summary'=>'']));
            ww_check($code===422 && json_decode($result,true)===['ok'=>false,'error'=>'invalid_action'],
                "$phase: unknown-action refusal precedes validation of malformed close facts");
            $status = array_replace($claim,['action'=>'status','event_key'=>ww_key($statusEvent)]);
            [$code,$result] = $signed($status);
            $read = json_decode($result,true,32,JSON_THROW_ON_ERROR);
            ww_check($code===200 && $read['action']==='status' && $read['event_key']===$status['event_key']
                && $read['ticket_id']===$claimed['ticket_id'] && $read['workflow_key']===$claim['workflow_key']
                && $read['state']==='working' && $read['version']===$claimed['version'] && $read['receipt_id']===null && $read['replayed']===false,
                "$phase: fresh status reads the claimed workflow (HTTP $code)");
            ww_check(ww_snapshot($pdo)===$before,"$phase: refusals and status leave every workflow snapshot row unchanged");
        };
        $checkUnavailable('Before migration 041',8214);
        $installCloseNoAction();
        $checkUnavailable('Before the runtime EXECUTE grant',8215);
        // The earlier v2 resume was a real legacy write before 041. Its workflow stays writable without the new grant.
        $progress = array_replace($base,['action'=>'progress','event_key'=>ww_key(8216),'workflow_key'=>$resume['workflow_key'],
            'alert_key'=>$resume['alert_key'],'expected_version'=>$accepted['version'],'summary'=>'Continuing the original investigation.']);
        [$code,$result] = $signed($progress);
        $advanced = json_decode($result,true,32,JSON_THROW_ON_ERROR);
        ww_check($code===200 && $advanced['action']==='progress' && $advanced['replayed']===false
            && $advanced['receipt_id']===$progress['event_key'] && $advanced['version']===$accepted['version']+1,
            'ordinary signed progress commits a fresh receipt without the new EXECUTE grant');
        $before = ww_snapshot($pdo);
        $grantCloseNoAction();
        ww_check($send('/api/svc/westy_workflow.php',json_encode($close),$bad)[0]===401 && ww_snapshot($pdo)===$before,
            'enabling the action does not admit a bad signature');
        [$code,$result] = $signed($close);
        $closed = json_decode($result,true);
        ww_check($code===200 && $closed['state']==='closed_no_action' && $closed['version']===2,'published endpoint closes using the signed v1 envelope');
        [$code,$result] = $signed($close);
        ww_check($code===200 && ww_same(json_decode($result,true),array_replace($closed,['replayed'=>true])),'HTTP retry returns the frozen closure');
        ww_closed_device_ownership($pdo,$config['westy_workflow'],$base,$closed,static function(array $request) use ($send,$config): array {
            $path = '/api/svc/westy_device_ownership.php';
            $raw = json_encode($request,JSON_THROW_ON_ERROR);
            $ts = (string)time();
            $signature = hash_hmac('sha256',"safeharbor-westy-device-ownership-v1\nPOST\n$path\n$ts\n".$raw,$config['westy_workflow']['hmac_secret']);
            [$code,$body] = $send($path,$raw,['X-8W-Service: milepost-workflow','X-8W-Timestamp: '.$ts,'X-8W-Signature: '.$signature]);
            ww_check($code===200,"signed device ownership must return the batch (HTTP $code)");
            return json_decode($body,true,32,JSON_THROW_ON_ERROR);
        });
    });
}

function ww_self_http(PDO $pdo, array $config, array $base): void {
    ww_http_server($config,static function(callable $send, callable $signed) use($pdo,$config,$base): void {
        [$claim,$id] = ww_self_claim($pdo,$config['westy_workflow'],$base,42000);
        $self = ww_self_request($claim,42002,time());
        $before = ww_snapshot($pdo);
        $bad = ['X-8W-Service: milepost-workflow','X-8W-Timestamp: '.time(),'X-8W-Signature: '.str_repeat('0',64)];
        ww_check($send('/api/svc/westy_workflow.php',json_encode($self),$bad)===[401,'{"ok":false,"error":"unauthorized"}'],'self-recovery HTTP rejects a bad signature');
        ww_check($signed(array_replace($self,['job_id'=>1]))===[422,'{"ok":false,"error":"invalid_request"}'],'self-recovery HTTP invalid fields');
        ww_check($signed(array_replace($self,['expected_version'=>2]))===[409,'{"ok":false,"error":"version_conflict"}'],'self-recovery HTTP version conflict');
        ww_check($signed(array_replace($self,['workflow_key'=>ww_key(8123)]))===[409,'{"ok":false,"error":"binding_changed"}']
            && ww_snapshot($pdo)===$before,'self-recovery HTTP binding conflict and no writes');
        $expected = ['ok'=>true,'action'=>'close_self_recovered','ticket_id'=>$id,'workflow_key'=>$claim['workflow_key'],'version'=>2,
            'state'=>'closed_self_recovered','ticket_url'=>'https://safeharbor.8westit.com/ticket.php?id='.$id,'receipt_id'=>$self['event_key'],
            'replayed'=>false,'event_key'=>$self['event_key'],'tenant_slug'=>'8west','customer_id'=>$claim['customer_id'],'alert_key'=>$claim['alert_key']];
        ww_check($signed($self)===[200,json_encode($expected,JSON_UNESCAPED_SLASHES)],'published self-recovery receipt has exact bytes');
        $expected['replayed'] = true;
        ww_check($signed($self)===[200,json_encode($expected,JSON_UNESCAPED_SLASHES)],'published self-recovery replay preserves key order on MySQL');
        ww_check($signed(array_replace($self,['summary'=>'Changed finding.']))===[409,'{"ok":false,"error":"version_conflict"}'],'self-recovery changed-body HTTP replay');
        ww_check($signed(array_replace($self,['event_key'=>ww_key(42003)]))===[409,'{"ok":false,"error":"not_working"}'],'self-recovery HTTP terminal refusal');
        [$touched,$id] = ww_self_claim($pdo,$config['westy_workflow'],$base,42010);
        $pdo->prepare("INSERT INTO messages(ticket_id,author_name,kind,body) SELECT id,'Tech','note','Investigating' FROM tickets WHERE tenant_id=? AND id=?")->execute([1,$id]);
        ww_check($signed(ww_self_request($touched,42012,time()))===[409,'{"ok":false,"error":"ticket_touched"}'],'published receiver preserves a human note');
    });
}

function ww_after_http(PDO $pdo, array $config, array $base, array $v2status): void {
    ww_http_server($config,static function(callable $send, callable $signed) use ($pdo,$base,$v2status): void {
        $now = time();
        $handoff = $now-3600;
        [$id,$escalate] = ww_past_handoff($pdo,$base,$v2status,66300,$handoff);
        $close = ww_after_request($escalate,66304,$now);
        $before = ww_snapshot($pdo);
        ww_check($signed(array_replace($close,['verification_method'=>'unknown']))===[422,'{"ok":false,"error":"invalid_request"}'],
            'signed after-handoff request with unknown method returns the exact validation refusal');
        ww_check($signed(array_replace($close,['alert_resolved_at'=>gmdate('Y-m-d\TH:i:s\Z',$handoff-1)]))===[409,'{"ok":false,"error":"recovered_before_handoff"}']
            && ww_snapshot($pdo)===$before,'signed early recovery returns the exact 409 and preserves the handoff');
        $expected = ['ok'=>true,'action'=>'close_self_recovered','ticket_id'=>$id,'workflow_key'=>$close['workflow_key'],'version'=>3,
            'state'=>'closed_self_recovered','ticket_url'=>'https://safeharbor.8westit.com/ticket.php?id='.$id,'receipt_id'=>$close['event_key'],
            'replayed'=>false,'event_key'=>$close['event_key'],'tenant_slug'=>'8west','customer_id'=>$close['customer_id'],'alert_key'=>$close['alert_key']];
        ww_check($signed($close)===[200,json_encode($expected,JSON_UNESCAPED_SLASHES)],'signed after-handoff endpoint commits the exact 200 receipt');
        $before = ww_snapshot($pdo);
        $pdo->exec('ALTER TABLE westy_workflow_grants DROP INDEX uq_westy_grant_continuation');
        try {
            ww_check($signed($close)===[503,'{"ok":false,"error":"workflow unavailable"}'],'after-handoff requires the v2 schema even before looking up a replay');
            $workingMethod = array_replace($close,['event_key'=>ww_key(66305),'verification_method'=>'alert_self_recovery']);
            ww_check($signed($workingMethod)===[409,'{"ok":false,"error":"not_working"}'] && ww_snapshot($pdo)===$before,
                'the working method still checks its own entry state with partial v2 schema');
        } finally {
            $pdo->exec('ALTER TABLE westy_workflow_grants ADD UNIQUE KEY uq_westy_grant_continuation(tenant_id,continuation_key)');
        }
    });
}

function ww_after_mysql_guards(PDO $runtime, array $run): void {
    foreach ([
        ['INSERT INTO time_entries(tenant_id,ticket_id) VALUES(?,?)',[1,$run['ticket_id']],'No time for a no-action closure'],
        ['INSERT INTO westy_billing_outbox(tenant_id,workflow_id,event_key) VALUES(?,?,?)',[1,$run['id'],'after-handoff-fee'],'No billing for a no-action closure'],
    ] as [$sql,$args,$reason]) {
        try { $runtime->prepare($sql)->execute($args); throw new RuntimeException('Accepted '.$reason); }
        catch (PDOException $e) { ww_check($e->getCode()==='45000' && str_contains($e->getMessage(),$reason),'after handoff: '.$reason); }
    }
    $id = (int)$run['ticket_id'];
    $runtime->prepare("INSERT INTO messages(ticket_id,author_name,kind,body,created_at) VALUES(?,'Technician','note','Reviewed',UTC_TIMESTAMP())")->execute([$id]);
    ww_check(westy_workflow_ticket($runtime,1,$id)===$run && ww_last_message($runtime,1,$id)['body']==='Reviewed','staff note commits and preserves after-handoff final state and version');
    $runtime->prepare("UPDATE tickets SET status='open',resolved_at=NULL WHERE tenant_id=? AND id=?")->execute([1,$id]);
    $ticket = westy_workflow_row($runtime,'SELECT status,assignee_id FROM tickets WHERE tenant_id=? AND id=?',[1,$id]);
    ww_check($ticket['status']==='open' && (int)$ticket['assignee_id']===1 && westy_workflow_ticket($runtime,1,$id)===$run,
        'staff reopen commits and preserves after-handoff final state and version');
}

function ww_after_note_races(PDO $admin, PDO $runtime, array $login, array $settings, array $base, array $v2status): void {
    // The reduced fixture lacks the message FK's ticket share lock and 018's subsequent ticket update.
    try {
        $admin->exec("CREATE TRIGGER ww_note_ticket_share BEFORE INSERT ON messages FOR EACH ROW
            BEGIN DECLARE locked_ticket INT UNSIGNED; SELECT id INTO locked_ticket FROM tickets WHERE id=NEW.ticket_id FOR SHARE; END");
        $admin->exec("CREATE TRIGGER ww_note_ticket_update AFTER INSERT ON messages FOR EACH ROW PRECEDES trg_westy_message_insert_takeover
            UPDATE tickets SET auto_close_eligible=0 WHERE id=NEW.ticket_id AND auto_close_eligible=1");
        foreach (['note first','close first'] as $i=>$order) {
            [$id,$close,$grantKey] = ww_after_second_handoff($runtime,$login,$settings,$base,$v2status,66400+20*$i,false);
            $grant = westy_workflow_row($runtime,'SELECT id FROM westy_workflow_grants WHERE tenant_id=? AND ticket_id=? AND grant_key=?
                AND consumed_at IS NOT NULL AND pending_workflow_id IS NULL',[1,$id,$grantKey]);
            ww_check($grant!==null,'race holds a consumed earlier grant on the same ticket');
            $hold = (int)$grant['id'];
            $job = ['kind'=>'close','raw'=>json_encode($close,JSON_THROW_ON_ERROR)];
            $note = ['kind'=>'note','hold_grant'=>$hold,'ticket_id'=>$id,'body'=>'Concurrent technician note: '.$order];
            if ($order==='note first') {
                [$written,$reply] = ww_race($admin,$login,$settings,[$note,$job],holdGrant:$hold);
                ww_check($reply===['conflict'=>'ticket_touched'],'a close waiting on the note returns ticket_touched');
            } else {
                [$reply,$written] = ww_race($admin,$login,$settings,[$job,$note],holdGrant:$hold);
                ww_check(($reply['result']['ok']??false) && $reply['result']['receipt_id']===$close['event_key']
                    && $reply['result']['state']==='closed_self_recovered' && $reply['result']['version']===5 && !$reply['result']['replayed'],
                    'a close holding the ticket commits before the note');
            }
            $saved = westy_workflow_row($runtime,'SELECT m.kind,m.body FROM messages m JOIN tickets t ON t.id=m.ticket_id
                WHERE t.tenant_id=? AND t.id=? AND m.id=?',[1,$id,$written['result']['message_id']]);
            $run = westy_workflow_ticket($runtime,1,$id);
            $ticket = westy_workflow_row($runtime,'SELECT status,assignee_id FROM tickets WHERE tenant_id=? AND id=?',[1,$id]);
            $receipts = $runtime->prepare("SELECT event_key FROM westy_workflow_receipts WHERE tenant_id=? AND workflow_id=? AND action='close_no_action'");
            $receipts->execute([1,$run['id']]);
            $won = $order==='close first';
            ww_check($saved===['kind'=>'note','body'=>$note['body']] && $receipts->fetchAll(PDO::FETCH_COLUMN)===($won ? [$close['event_key']] : [])
                && $run['state']===($won ? 'closed_self_recovered' : 'human_owned') && (int)$run['version']===5
                && $ticket['status']===($won ? 'resolved' : 'open') && (int)$ticket['assignee_id']===1,'note saved with exactly the legal outcome: '.$order);
        }
    } finally {
        $admin->exec('DROP TRIGGER IF EXISTS ww_note_ticket_update');
        $admin->exec('DROP TRIGGER IF EXISTS ww_note_ticket_share');
    }
}

function ww_self_guards(PDO $pdo, array $settings, array $base, array $run): void {
    foreach ([
        ['INSERT INTO time_entries(tenant_id,ticket_id) VALUES(?,?)',[1,$run['ticket_id']],'No time for a no-action closure'],
        ['UPDATE time_entries SET ticket_id=? WHERE tenant_id=? AND id=9900',[$run['ticket_id'],1],'No time for a no-action closure'],
        ['INSERT INTO westy_billing_outbox(tenant_id,workflow_id,event_key) VALUES(?,?,?)',[1,$run['id'],'self-fee'],'No billing for a no-action closure'],
        ["UPDATE westy_workflows SET job_id=92 WHERE tenant_id=? AND id=?",[1,$run['id']],'Westy no-action closure is final'],
    ] as [$sql,$args,$reason]) {
        try { $pdo->prepare($sql)->execute($args); throw new RuntimeException('Accepted '.$reason); }
        catch (PDOException $e) { ww_check($e->getCode()==='45000' && str_contains($e->getMessage(),$reason),$reason); }
    }
    [$claim,$id] = ww_self_claim($pdo,$settings,$base,42100);
    try {
        $pdo->prepare("UPDATE westy_workflows SET state='closed_self_recovered',version=2,evidence_sha256=?,job_id=92,
            alert_resolved_at=UTC_TIMESTAMP()-INTERVAL 15 MINUTE,closed_at=UTC_TIMESTAMP() WHERE tenant_id=? AND ticket_id=?")
            ->execute([str_repeat('b',64),1,$id]);
        throw new RuntimeException('A job qualified as self-recovery');
    } catch (PDOException $e) {
        ww_check((int)$e->errorInfo[1]===3819 && str_contains($e->getMessage(),'ck_westy_self_recovered_evidence'),'042 evidence check refuses a job during transition');
    }
    $pdo->exec("INSERT INTO tickets(tenant_id,client_id,status,external_key) VALUES(1,1,'resolved','alert:42110')");
    $id = (int)$pdo->lastInsertId();
    try {
        $pdo->prepare("INSERT INTO westy_workflows(tenant_id,client_id,customer_id,ticket_id,workflow_key,alert_key,state,version,summary,
            evidence_sha256,alert_resolved_at,closed_at,started_at,updated_at)
            VALUES(1,1,?,?,?,'alert:42110','closed_self_recovered',1,'Alert cleared',?,UTC_TIMESTAMP()-INTERVAL 15 MINUTE,UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())")
            ->execute([$claim['customer_id'],$id,ww_key(42111),str_repeat('b',64)]);
        throw new RuntimeException('A workflow started self-recovered');
    } catch (PDOException $e) {
        ww_check($e->getCode()==='45000' && str_contains($e->getMessage(),'requires an existing workflow'),'042 requires a transition on an existing run');
    }
}

$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
$runtimeName = 'westy_rt_' . bin2hex(random_bytes(5));
$runtimeCreated = false;
$extraAccounts = [];
try {
    $server->exec("USE `$database`"); $pdo=$server;
    if ($pdo->query('SELECT DATABASE()')->fetchColumn()!==$database) throw new RuntimeException('Wrong database');
    $pdo->exec("SET time_zone = '+00:00'");
    foreach ([
        'CREATE TABLE tenants(id INT UNSIGNED PRIMARY KEY,slug VARCHAR(64) UNIQUE)',
        'CREATE TABLE clients(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,UNIQUE(tenant_id,id))',
        'CREATE TABLE svc_identities(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,service VARCHAR(64),is_active INT)',
        'CREATE TABLE suite_customer_sync_bindings(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,tenant_id INT UNSIGNED,client_id INT UNSIGNED,customer_id CHAR(36),status VARCHAR(16),source_version INT NOT NULL DEFAULT 1,last_event_id VARCHAR(64) NOT NULL DEFAULT \'fixture-active\')',
        'CREATE TABLE suite_customer_sync_events(tenant_id INT UNSIGNED,binding_id INT UNSIGNED,status VARCHAR(16))',
        'CREATE TABLE managed_customer_lifecycle_restore_receipts(tenant_id INT UNSIGNED,source_binding_id INT UNSIGNED,client_id INT UNSIGNED,customer_id CHAR(36),source_version INT,source_event_id VARCHAR(64))',
        'CREATE TABLE suite_managed_providers(tenant_id INT UNSIGNED)',
        "CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,is_active INT,role VARCHAR(16) DEFAULT 'tech')",
        "CREATE TABLE tickets(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,tenant_id INT UNSIGNED,client_id INT UNSIGNED,subject VARCHAR(190),priority VARCHAR(16),status VARCHAR(16) DEFAULT 'open',assignee_id INT UNSIGNED NULL,merged_into_id INT UNSIGNED NULL,channel VARCHAR(16),external_key VARCHAR(128),auto_close_eligible INT,sla_due_at DATETIME,service_goal_target_id BIGINT UNSIGNED NULL,created_at DATETIME,updated_at DATETIME,resolved_at DATETIME NULL,UNIQUE(tenant_id,id),UNIQUE(tenant_id,external_key))",
        'CREATE TABLE messages(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,ticket_id INT UNSIGNED,author_name VARCHAR(128),kind VARCHAR(16),body TEXT,created_at DATETIME)',
        'CREATE TABLE time_entries(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,tenant_id INT UNSIGNED,ticket_id INT UNSIGNED)',
    ] as $sql) $pdo->exec($sql.' ENGINE=InnoDB');
    // This reduced table models the tenant derivation of the full 011 validator.
    // Migration 041 orders its guard before that validator on both schemas.
    $pdo->exec('CREATE TRIGGER trg_time_entries_before_insert BEFORE INSERT ON time_entries FOR EACH ROW
        SET NEW.tenant_id = COALESCE(NEW.tenant_id, (SELECT tenant_id FROM tickets WHERE id=NEW.ticket_id))');
    $migration=__DIR__.'/../db/migrations/025_westy_workflow.sql';
    ww_sql($pdo,$migration);
    ww_sql($pdo,__DIR__.'/../db/migrations/039_westy_work_log.sql');
    require __DIR__.'/westy_workflow_test.php';
    require __DIR__.'/westy_device_ownership_scenarios.php';
    $receiptCount=(int)$pdo->query('SELECT COUNT(*) FROM westy_workflow_receipts')->fetchColumn();
    ww_sql($pdo,$migration);
    westy_workflow_schema_ready($pdo);
    $runtimePassword = bin2hex(random_bytes(24));
    // The disposable CI service sees the loopback client through its Docker bridge.
    // This random short-lived account has rights only on the random test database.
    $pdo->exec("CREATE USER '$runtimeName'@'%' IDENTIFIED BY '$runtimePassword'");
    $runtimeCreated = true;
    $pdo->exec("GRANT SELECT,INSERT,UPDATE,DELETE ON `$database`.* TO '$runtimeName'@'%'");
    $runtime = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",$runtimeName,$runtimePassword,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    ww_refuses(fn()=>westy_workflow_schema_ready($runtime),'runtime requires only explicit health-function execution');
    $pdo->exec("GRANT EXECUTE ON FUNCTION `$database`.westy_workflow_schema_health TO '$runtimeName'@'%'");
    westy_workflow_schema_ready($runtime);
    ww_check((int)$runtime->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE()")->fetchColumn()===0,'runtime has no trigger metadata privilege');
    ww_check(ww_send($runtime,$settings,array_replace($p,['action'=>'status','event_key'=>ww_key(9900)]))['state']==='resolved','DML-only runtime reads guarded status through definer health function');
    ww_refuses(fn()=> $runtime->exec('CREATE TABLE privilege_probe(id INT)'),'runtime still cannot create tables');
    ww_refuses(fn()=> $pdo->exec("UPDATE westy_billing_outbox SET event_key='changed'"),'billing identity is immutable');
    ww_refuses(fn()=> $pdo->exec('DELETE FROM westy_billing_outbox'),'billing history cannot be deleted');
    require_once __DIR__.'/../lib/westy_billing.php';
    $pdo->exec("ALTER TABLE time_entries ADD client_id INT UNSIGNED NULL, ADD approval_status VARCHAR(16) NOT NULL DEFAULT 'pending', ADD billable INT NOT NULL DEFAULT 0");
    $pdo->exec('CREATE TABLE time_entry_approval_adjustments(tenant_id INT UNSIGNED,time_entry_id INT UNSIGNED,version_no INT UNSIGNED)');
    $pdo->exec('CREATE TABLE coastmark_time_export_claims(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,time_entry_id INT UNSIGNED,source_version INT UNSIGNED,event_key VARCHAR(64),payload_json LONGTEXT,payload_sha256 CHAR(64))');
    $pdo->exec('CREATE TABLE coastmark_time_export_receipts(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,claim_id INT UNSIGNED,outcome VARCHAR(32),invoice_id INT UNSIGNED)');
    $pdo->prepare('INSERT INTO time_entries(id,tenant_id,ticket_id,client_id,approval_status,billable) VALUES(9900,1,?,1,?,1)')->execute([$ticketId,'approved']);
    $closed=$pdo->query('SELECT closed_at FROM westy_workflows WHERE id=1')->fetchColumn();
    $timeEvent='safeharbor-time:'.str_repeat('f',32);
    $timeBody=json_encode(['version'=>3,'tenant_key'=>'8west','client_key'=>'milepost-customer:'.$customer,'ticket_id'=>$ticketId,'entry_id'=>9900,'source_version'=>0,'approval_status'=>'approved','event_key'=>$timeEvent,'worked_at'=>str_replace(' ','T',$closed).'Z']);
    $pdo->prepare('INSERT INTO coastmark_time_export_claims VALUES(1,1,9900,0,?,?,?)')->execute([$timeEvent,$timeBody,hash('sha256',$timeBody)]);
    $pdo->exec("INSERT INTO coastmark_time_export_receipts VALUES(1,1,1,'accepted',9)");
    $billingEvent=$pdo->query('SELECT event_key FROM westy_billing_outbox WHERE id=1')->fetchColumn();
    $billingConfig=['enabled'=>true,'endpoint'=>WESTY_BILLING_ENDPOINT,'service'=>'safeharbor-billing','secret'=>str_repeat('test-only-',6),'tenant_slugs'=>['8west'],'customer_ids'=>[$customer]];
    // Model a pre-gate waiting row. Its approved staff time still dispatches under the original DML grants.
    $pdo->exec("UPDATE westy_billing_outbox SET state='waiting_for_time',detail_code='approved_time_required' WHERE id=1 AND state='qa_pending'");
    $delivered=westy_billing_dispatch($runtime,1,$billingConfig,static fn()=>['status'=>201,'body'=>json_encode(['ok'=>true,'action'=>'created','handoff'=>['id'=>1,'event_key'=>$billingEvent,'state'=>'review_required'],'invoices'=>[['invoice_id'=>9,'review_url'=>'https://coastmark.8westit.com/invoices/9','status'=>'draft']]])]);
    ww_check($delivered==='accepted','DML-only worker freezes approved-time payload and records injected Coastmark review receipt');
    ww_refuses(fn()=> $runtime->exec("UPDATE westy_billing_outbox SET payload_json='{}' WHERE id=1"),'frozen handoff body cannot change');
    ww_refuses(fn()=> $runtime->exec("UPDATE westy_billing_outbox SET state='uncertain' WHERE id=1"),'accepted handoff cannot be retried');
    ww_check((int)$pdo->query('SELECT COUNT(*) FROM westy_workflow_receipts')->fetchColumn()===$receiptCount,'migration replay retains receipts');
    westy_workflow_resume_schema_ready($runtime);
    [$dmlGrant,$dmlResume,$dmlStatus]=ww_human_case($pdo,$settings,$p,6000);
    $dmlCreated=westy_workflow_grant_action($runtime,1,1,$dmlGrant);
    $dmlBefore=ww_snapshot($pdo);
    ww_check(ww_send($runtime,$settings,$dmlStatus)['pending_grant']['grant_key']===$dmlGrant['grant_key'] && ww_snapshot($pdo)===$dmlBefore,'ordinary DML runtime discovers v2 intent without any writes');
    $dmlReceipt=ww_send($runtime,$settings,$dmlResume);
    ww_check($dmlReceipt['version']===3 && ww_same(ww_send($runtime,$settings,$dmlStatus)['accepted_continuation']['original_receipt'],$dmlReceipt),'ordinary DML runtime consumes grant and reads original receipt without new privilege');
    $beforeReplay=ww_snapshot($pdo);
    ww_sql($pdo,__DIR__.'/../db/migrations/036_westy_workflow_resume.sql');
    westy_workflow_resume_schema_ready($runtime);
    ww_check(ww_snapshot($pdo)===$beforeReplay,'036 replay retains pending/cancelled/consumed grants and immutable receipts byte for byte');
    $pdo->exec('ALTER TABLE westy_workflow_grants DROP INDEX uq_westy_grant_continuation');
    ww_error(fn()=>westy_workflow_resume_schema_ready($runtime),'workflow_v2_schema_unavailable','missing one-use continuation index refuses v2 under normal privileges');
    ww_error(fn()=>ww_send($runtime,$settings,$dmlStatus),'workflow_v2_schema_unavailable','partial v2 never emits a partial status');
    ww_check(ww_send($runtime,$settings,array_replace($p,['action'=>'status','event_key'=>ww_key(6999)]))['ok'],'v1 remains compatible with partial v2 artifacts');
    $pdo->exec('ALTER TABLE westy_workflow_grants ADD UNIQUE KEY uq_westy_grant_continuation(tenant_id,continuation_key)');
    $pdo->exec('ALTER TABLE westy_workflow_grants MODIFY create_response JSON NULL');
    ww_error(fn()=>westy_workflow_resume_schema_ready($runtime),'workflow_v2_schema_unavailable','partial frozen-result persistence refuses v2');
    $pdo->exec('ALTER TABLE westy_workflow_grants MODIFY create_response JSON NOT NULL');
    westy_workflow_resume_schema_ready($runtime);
    ww_check(ww_snapshot($pdo)===$beforeReplay,'partial-schema qualification preserves all business rows');
    $login=['dsn'=>"mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",'user'=>$runtimeName,'pass'=>$runtimePassword];
    ww_takeback_mysql($pdo,$runtime,$login,$settings,$p);
    [$raceGrant,$raceResume,$raceStatus]=ww_human_case($pdo,$settings,$p,7000);
    $competing=array_replace($raceGrant,['grant_key'=>ww_key(7010)]);
    $race=ww_race($pdo,$login,$settings,[['kind'=>'grant','p'=>$raceGrant],['kind'=>'grant','p'=>$competing]]);
    $wins=array_values(array_filter($race,fn($r)=>isset($r['result'])));
    $loses=array_values(array_filter($race,fn($r)=>isset($r['conflict'])));
    ww_check(count($wins)===1 && count($loses)===1 && $loses[0]['conflict']==='pending_grant_exists','two simultaneous creates serialize to one pending intent');
    $raceResume['grant_key']=$wins[0]['result']['grant_key']; $raw=json_encode($raceResume,JSON_THROW_ON_ERROR);
    $before=ww_snapshot($pdo);
    $race=ww_race($pdo,$login,$settings,[['kind'=>'resume','raw'=>$raw],['kind'=>'resume','raw'=>$raw]]);
    ww_check(isset($race[0]['result'],$race[1]['result']) && $race[0]['result']['replayed']!==$race[1]['result']['replayed'],'simultaneous exact resume produces one original and one frozen replay');
    $after=ww_snapshot($pdo);
    ww_check(count($after['westy_workflow_receipts'])===count($before['westy_workflow_receipts'])+1 && count($after['messages'])===count($before['messages'])+1,'concurrent replay appends one receipt/history only');
    [$cancelGrant,$cancelResume,$cancelStatus]=ww_human_case($pdo,$settings,$p,7100);
    westy_workflow_grant_action($runtime,1,1,$cancelGrant);
    $race=ww_race($pdo,$login,$settings,[['kind'=>'grant','p'=>array_replace($cancelGrant,['action'=>'cancel'])],['kind'=>'resume','raw'=>json_encode($cancelResume)]]);
    ww_check(count(array_filter($race,fn($r)=>isset($r['result'])))===1 && count(array_filter($race,fn($r)=>in_array($r['conflict']??'',['grant_conflict','grant_not_cancellable'],true)))===1,'cancel versus consume commits one terminal result');
    [$humanGrant,$humanResume,$humanStatus]=ww_human_case($pdo,$settings,$p,7200);
    westy_workflow_grant_action($runtime,1,1,$humanGrant);
    $race=ww_race($pdo,$login,$settings,[['kind'=>'resume','raw'=>json_encode($humanResume)]],$humanGrant['ticket_id']);
    ww_check($race===[['conflict'=>'version_conflict']] && ww_send($runtime,$settings,$humanStatus)['state']==='human_owned','uncommitted human edit wins before waiting resume rechecks version');
    $httpConfig=require __DIR__.'/../config/config.sample.php';
    $httpConfig['app_env']='dev'; $httpConfig['force_https']=false;
    $httpConfig['db']=['host'=>$host,'port'=>(int)$port,'name'=>$database,'charset'=>'utf8mb4','user'=>$runtimeName,'pass'=>$runtimePassword];
    $httpConfig['westy_workflow']=$settings;
    $noActionMigration=__DIR__.'/../db/migrations/041_westy_close_no_action.sql';
    // An unrelated approved-time claim and accepted draft receipt already exist in this fixture.
    $exportHistory = static fn():array => [
        $pdo->query('SELECT * FROM coastmark_time_export_claims ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM coastmark_time_export_receipts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
    ];
    $priorExports = $exportHistory();
    $installCloseNoAction = static function() use($pdo,$runtime,$noActionMigration):void {
        ww_sql($pdo,$noActionMigration);
        westy_workflow_schema_ready($pdo,'close_no_action');
        ww_error(fn()=>westy_workflow_schema_ready($runtime,'close_no_action'),'invalid_action','DML without the dedicated health grant refuses the new action');
    };
    $grantCloseNoAction = static function() use($pdo,$runtime,$database,$runtimeName):void {
        $pdo->exec("GRANT EXECUTE ON FUNCTION `$database`.westy_close_no_action_schema_health TO '$runtimeName'@'%'");
        westy_workflow_schema_ready($runtime,'close_no_action');
        westy_workflow_resume_schema_ready($runtime);
    };
    ww_http($pdo,$httpConfig,$p,$installCloseNoAction,$grantCloseNoAction);
    $noAction = ww_no_action_cases($pdo,$settings,$p);
    $closedTicket = (int)$noAction['ticket_id'];
    $closedRun = (int)$noAction['id'];
    $before041 = ww_snapshot($pdo);
    ww_sql($pdo,$noActionMigration);
    $grantCloseNoAction();
    ww_check(ww_snapshot($pdo)===$before041,'041 replay preserves all rows including the new receipt and earlier handbacks');
    [$newGrant,$newResume] = ww_human_case($pdo,$settings,$p,8220);
    westy_workflow_grant_action($runtime,1,1,$newGrant);
    ww_check(ww_send($runtime,$settings,$newResume)['state']==='working','existing v2 resume still writes with the extended receipt enum');

    $pdo->exec("UPDATE tickets SET priority='urgent' WHERE tenant_id=1 AND id=$closedTicket");
    $pdo->exec("INSERT INTO messages(ticket_id,author_name,kind,body) VALUES($closedTicket,'Technician','note','Checked history')");
    $noteId = (int)$pdo->lastInsertId();
    $pdo->exec("UPDATE messages SET body='Updated history note' WHERE id=$noteId");
    $pdo->exec("DELETE FROM messages WHERE id=$noteId");
    $pdo->prepare("INSERT INTO ticket_work_log(tenant_id,ticket_id,source,source_event_key,kind,actor_type,actor_key,summary,cause_code,customer_visible,occurred_at,created_at)
        VALUES(1,?,'staff',?,'note','user','safeharbor-user:1','Read the original findings.','unknown',0,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
        ->execute([$closedTicket,ww_key(8230)]);
    ww_check(westy_workflow_ticket($pdo,1,$closedTicket)===$noAction,'later ticket edits, message insert/update/delete and staff log preserve terminal proof and version');
    foreach ([
        ["INSERT INTO westy_billing_outbox(tenant_id,workflow_id,event_key) VALUES(1,$closedRun,'unexpected-close-fee')",'No billing for a no-action closure'],
        ["INSERT INTO time_entries(tenant_id,ticket_id) VALUES(1,$closedTicket)",'No time for a no-action closure'],
        ["UPDATE time_entries SET ticket_id=$closedTicket WHERE id=9900",'No time for a no-action closure'],
        ["UPDATE westy_workflows SET state='working' WHERE tenant_id=1 AND id=$closedRun",'Westy no-action closure is final'],
    ] as [$statement,$reason]) {
        try { $runtime->exec($statement); throw new RuntimeException('unguarded write: '.$reason); }
        catch (PDOException $error) { ww_check($error->getCode()==='45000' && str_contains($error->getMessage(),$reason),$reason); }
    }
    ww_check(westy_workflow_ticket($pdo,1,$closedTicket)===$noAction,'refused billing and time writes leave the terminal workflow intact');
    // The regular 025 fixtures have actual time and approved billing on ticket 1.
    // A stale sender cannot conceal those facts by relabelling the workflow.
    try {
        $pdo->exec("UPDATE westy_workflows SET state='closed_no_action',alert_resolved_at=NULL WHERE tenant_id=1 AND id=1");
        throw new RuntimeException('existing charged work was relabelled');
    } catch (PDOException $error) {
        ww_check($error->getCode()==='45000' && str_contains($error->getMessage(),'without billing or time'),
            'a run with a billing handoff cannot become closed_no_action');
    }
    $pdo->exec("INSERT INTO tickets(tenant_id,client_id,status,external_key) VALUES(1,1,'resolved','alert:8250')");
    $priorTimeTicket=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO time_entries(tenant_id,ticket_id) VALUES(1,?)')->execute([$priorTimeTicket]);
    try {
        $pdo->prepare("INSERT INTO westy_workflows(tenant_id,client_id,customer_id,ticket_id,workflow_key,alert_key,state,version,summary,
            evidence_sha256,job_id,job_completed_at,closed_at,started_at,updated_at)
            VALUES(1,1,?,?,?,'alert:8250','closed_no_action',1,'Check',?,92,UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())")
            ->execute([$customer,$priorTimeTicket,ww_key(8250),str_repeat('b',64)]);
        throw new RuntimeException('a closed run was inserted over existing time');
    } catch (PDOException $error) {
        ww_check($error->getCode()==='45000' && str_contains($error->getMessage(),'requires an existing workflow'),
            'a no-action closure can only be a transition of the claimed workflow');
    }
    $pdo->prepare("INSERT INTO westy_workflows(tenant_id,client_id,customer_id,ticket_id,workflow_key,alert_key,state,version,summary,started_at,updated_at)
        VALUES(1,1,?,?,?,'alert:8250','working',1,'Check',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute([$customer,$priorTimeTicket,ww_key(8250)]);
    try {
        $pdo->prepare("UPDATE westy_workflows SET state='closed_no_action',version=2,evidence_sha256=?,job_id=92,
            job_completed_at=UTC_TIMESTAMP(),closed_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND ticket_id=?")->execute([str_repeat('b',64),$priorTimeTicket]);
        throw new RuntimeException('a run with time alone was relabelled');
    } catch (PDOException $error) {
        ww_check($error->getCode()==='45000' && str_contains($error->getMessage(),'without billing or time'),
            'existing time alone prevents a no-action closure before any outbox or export exists');
    }
    ww_no_action_workers($pdo,$noAction);
    ww_check($exportHistory()===$priorExports,'read-only closures, attempted time writes and later billing workers leave every export claim and draft receipt unchanged');
    $raceClaim=array_replace($p,['event_key'=>ww_key(8240),'workflow_key'=>ww_key(8241),'alert_key'=>'alert:8242']);
    $raceTicket=ww_send($pdo,$settings,$raceClaim)['ticket_id'];
    $closeRaw=json_encode(ww_close_request($raceClaim,8243,time()),JSON_THROW_ON_ERROR);
    $race=ww_race($pdo,$login,$settings,[['kind'=>'close','raw'=>$closeRaw]],$raceTicket);
    ww_check($race===[['conflict'=>'version_conflict']] && westy_workflow_ticket($pdo,1,$raceTicket)['state']==='human_owned',
        'a concurrent human edit wins before a waiting read-only close');
    $raceClaim=array_replace($p,['event_key'=>ww_key(8260),'workflow_key'=>ww_key(8261),'alert_key'=>'alert:8262']);
    $raceTicket=ww_send($pdo,$settings,$raceClaim)['ticket_id'];
    $duplicate=['kind'=>'close','raw'=>json_encode(ww_close_request($raceClaim,8263,time()),JSON_THROW_ON_ERROR)];
    $race=ww_race($pdo,$login,$settings,[$duplicate,$duplicate]);
    $replays=array_column(array_column($race,'result'),'replayed');
    sort($replays);
    $raceRun=westy_workflow_ticket($pdo,1,$raceTicket);
    ww_check($replays===[false,true] && $raceRun['state']==='closed_no_action' && (int)$raceRun['version']===2 && $raceRun['billing_state']===null
        && (int)$pdo->query("SELECT COUNT(*) FROM messages WHERE ticket_id=$raceTicket")->fetchColumn()===2,
        'two competing copies commit one close and one history line without billing');
    $staleClaim = array_replace($p,['event_key'=>ww_key(8300),'workflow_key'=>ww_key(8301),'alert_key'=>'alert:8302']);
    $staleTicket = (int)ww_send($pdo,$settings,$staleClaim)['ticket_id'];
    $runtime->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $runtime->beginTransaction();
    try {
        $oldRun = westy_workflow_ticket($runtime,1,$staleTicket);
        ww_check($oldRun['state']==='working','a delayed worker first sees an open workflow');
        $closed = ww_send($pdo,$settings,ww_close_request($staleClaim,8303,time()));
        ww_check($closed['state']==='closed_no_action' && westy_workflow_ticket($runtime,1,$staleTicket)['state']==='working',
            'the receiver committed while the delayed worker still reads its old snapshot');
        foreach ([
            ['INSERT INTO westy_billing_outbox(tenant_id,workflow_id,event_key) VALUES(1,?,?)',[$oldRun['id'],'delayed-fee'],'No billing for a no-action closure'],
            ['INSERT INTO time_entries(tenant_id,ticket_id) VALUES(1,?)',[$staleTicket],'No time for a no-action closure'],
        ] as [$statement,$args,$reason]) {
            try { $runtime->prepare($statement)->execute($args); throw new RuntimeException('stale worker write succeeded: '.$reason); }
            catch (PDOException $error) { ww_check($error->getCode()==='45000' && str_contains($error->getMessage(),$reason),'stale worker refused: '.$reason); }
        }
    } finally {
        $runtime->rollBack();
    }
    // Exercise the real 041 runtime grants before 042 replaces either function.
    ww_self_envelope($p,$v2status);
    ww_self_unavailable($runtime,$settings,$p);
    westy_workflow_schema_ready($runtime,'close_no_action');
    $selfMigration = __DIR__.'/../db/migrations/042_westy_close_self_recovered.sql';
    // The pinned legacy resolve uses the separate 039 QA capability.
    $pdo->exec("GRANT EXECUTE ON FUNCTION `$database`.westy_work_log_schema_health TO '$runtimeName'@'%'");
    $createAccount = static function(string $user, string $host, string $pass) use ($pdo,&$extraAccounts): string {
        $account = $pdo->quote($user).'@'.$pdo->quote($host);
        $pdo->exec('CREATE USER '.$account.' IDENTIFIED BY '.$pdo->quote($pass));
        $extraAccounts[] = $account;
        return $account;
    };
    $connect = static fn(string $user,string $password): PDO => new PDO($login['dsn'],$user,$password,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $adminSession = static fn(): PDO => $connect(getenv('SAFEHARBOR_WESTY_TEST_USER')?:'root',getenv('SAFEHARBOR_WESTY_TEST_PASS')?:'');
    $peerHost = $runtime->query("SELECT SUBSTRING_INDEX(USER(),'@',-1)")->fetchColumn();
    ww_check(is_string($peerHost) && $peerHost!=='' && strpbrk($peerHost,'_%')===false,'second runtime host is an exact host as seen by MySQL');
    $quotedUser = 'westy`rt_'.bin2hex(random_bytes(5));
    $quotedPass = bin2hex(random_bytes(24));
    $quotedAccount = $createAccount($quotedUser,$peerHost,$quotedPass);
    $createAccount($quotedUser,'%',bin2hex(random_bytes(24))); // Same name, separate ungranted account.
    $pdo->exec("GRANT SELECT ON `$database`.tenants TO $quotedAccount");
    $anonymousHost = 'westy-'.bin2hex(random_bytes(5)).'.invalid';
    $anonymous = $createAccount('',$anonymousHost,bin2hex(random_bytes(24)));
    $pdo->exec("GRANT EXECUTE, ALTER ROUTINE ON FUNCTION `$database`.westy_close_no_action_schema_health TO $quotedAccount WITH GRANT OPTION");
    $pdo->exec("GRANT EXECUTE ON FUNCTION `$database`.westy_close_no_action_schema_health TO $anonymous");
    $quotedRuntime = $connect($quotedUser,$quotedPass);
    ww_check($quotedRuntime->query('SELECT CURRENT_USER()')->fetchColumn()===$quotedUser.'@'.$peerHost,'second connection uses the exact quoted account and host');
    $grantees = static function(string $routine) use ($pdo,$database): array {
        $query = $pdo->prepare("SELECT User,Host FROM mysql.procs_priv WHERE Db=? AND Routine_type='FUNCTION'
            AND Routine_name=? AND FIND_IN_SET('Execute',Proc_priv)>0 ORDER BY BINARY User,Host");
        $query->execute([$database,$routine]);
        return $query->fetchAll(PDO::FETCH_NUM);
    };
    $accounts = static function() use ($pdo,$quotedUser,$anonymousHost): array {
        $query = $pdo->prepare("SELECT User,Host FROM mysql.user WHERE User=? OR (User='' AND Host=?) ORDER BY BINARY User,Host");
        $query->execute([$quotedUser,$anonymousHost]);
        return $query->fetchAll(PDO::FETCH_NUM);
    };
    $originalAccounts = $accounts();
    $ddlUser = 'westy_ddl_'.bin2hex(random_bytes(5));
    $ddlPass = bin2hex(random_bytes(24));
    $ddlAccount = $createAccount($ddlUser,'%',$ddlPass);
    $pdo->exec("GRANT ALL PRIVILEGES ON `$database`.* TO $ddlAccount");
    $pdo->exec("GRANT SELECT ON mysql.procs_priv TO $ddlAccount");
    $denied = static function(string ...$preflightStatements) use ($connect,$ddlUser,$ddlPass,$selfMigration,$pdo,$database,$grantees): void {
        $routines = $pdo->prepare("SELECT routine_name,routine_definition FROM information_schema.routines WHERE routine_schema=?
            AND routine_name IN ('westy_close_no_action_schema_health','westy_close_self_recovered_schema_health') ORDER BY routine_name");
        $routines->execute([$database]);
        $before = $routines->fetchAll();
        $beforeOld = $grantees('westy_close_no_action_schema_health');
        $beforeSelf = $grantees('westy_close_self_recovered_schema_health');
        try {
            ww_sql($connect($ddlUser,$ddlPass),$selfMigration,null,$statement);
            throw new RuntimeException('042 accepted a migration account without GRANT OPTION');
        } catch (PDOException $e) {
            ww_check(in_array($statement,$preflightStatements,true) && in_array((int)$e->errorInfo[1],[1044,1142,1227,1370],true),
                'expected grant preflight refused the account: '.$e->getMessage());
        }
        $routines->execute([$database]);
        ww_check($routines->fetchAll()===$before && $grantees('westy_close_no_action_schema_health')===$beforeOld
            && $grantees('westy_close_self_recovered_schema_health')===$beforeSelf,'grant refusal preserves both installed functions and their grants');
    };
    $denied('CALL westy_042_restore_execute(FALSE)');
    // A grant option on the old function alone will disappear with that function.
    $pdo->exec("GRANT EXECUTE ON FUNCTION `$database`.westy_close_no_action_schema_health TO $ddlAccount WITH GRANT OPTION");
    // A protected original grantee may already require additional authority on the old routine.
    $denied('CALL westy_042_restore_execute(FALSE)','EXECUTE westy_042_stmt');
    $originalGrantees = $grantees('westy_close_no_action_schema_health');
    westy_workflow_schema_ready($runtime,'close_no_action');
    $beforeInterrupt = ww_snapshot($pdo);
    $interrupted = $adminSession();
    $interruptedId = (int)$interrupted->query('SELECT CONNECTION_ID()')->fetchColumn();
    ww_sql($interrupted,$selfMigration,'DROP FUNCTION IF EXISTS westy_close_no_action_schema_health');
    $interrupted = null; // Lose this session and every temporary table it owned.
    $saved = $pdo->query('SELECT grantee_user,grantee_host FROM westy_042_execute_grantees ORDER BY BINARY grantee_user,grantee_host')->fetchAll(PDO::FETCH_NUM);
    ww_check($grantees('westy_close_no_action_schema_health')===[] && $saved===$originalGrantees && ww_snapshot($pdo)===$beforeInterrupt,
        'fresh connection sees all original grantees in durable storage after the grants were dropped');
    foreach (['apply','replay'] as $phase) {
        $before042 = ww_snapshot($pdo);
        if ($phase==='replay') {
            $late = $adminSession();
            ww_sql($late,$selfMigration,'CALL westy_042_restore_execute(TRUE)');
            $late = null;
            $saved = $pdo->query('SELECT grantee_user,grantee_host FROM westy_042_execute_grantees ORDER BY BINARY grantee_user,grantee_host')->fetchAll(PDO::FETCH_NUM);
            ww_check($saved===$originalGrantees,'disconnect after re-grant retains the entire capture until final cleanup');
        }
        $session = $adminSession();
        ww_check((int)$session->query('SELECT CONNECTION_ID()')->fetchColumn()!==$interruptedId,"042 $phase gets a fresh session");
        ww_sql($session,$selfMigration);
        $session = null;
        foreach ([$runtime,$quotedRuntime] as $account) {
            $health = $account->query('SELECT westy_close_no_action_schema_health(),westy_close_self_recovered_schema_health()')->fetch(PDO::FETCH_NUM);
            ww_check(array_map('intval',$health)===[1,1],"042 $phase runtime account can execute both health functions");
        }
        ww_check(ww_snapshot($pdo)===$before042 && $accounts()===$originalAccounts,"042 $phase preserves application rows and account identities");
        foreach (['westy_close_no_action_schema_health','westy_close_self_recovered_schema_health'] as $routine) {
            ww_check($grantees($routine)===$originalGrantees,"042 $phase carries precisely the original grantees to $routine");
            $privs = $pdo->prepare("SELECT Proc_priv FROM mysql.procs_priv WHERE Db=? AND Routine_type='FUNCTION' AND Routine_name=? AND User=? AND Host=?");
            $privs->execute([$database,$routine,$quotedUser,$peerHost]);
            ww_check($privs->fetchColumn()==='Execute',"042 $phase carries only EXECUTE to the quoted account on $routine");
        }
        ww_check((int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='westy_042_execute_grantees'")->fetchColumn()===0
            && (int)$pdo->query("SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema=DATABASE() AND routine_name='westy_042_restore_execute'")->fetchColumn()===0,
            "042 $phase removes the durable capture and helper");
        $enum = $runtime->query("SELECT column_type FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='westy_workflow_receipts' AND column_name='action'")->fetchColumn();
        ww_check($enum==="enum('claim','progress','escalate','resolve','resume','close_no_action')","042 $phase preserves the rollback receipt enum");
        westy_workflow_resume_schema_ready($runtime);
        if ($phase==='apply') {
            ww_prior_replies($runtime,$settings,$p,$v2status,$login);
            $recovered = ww_self_cases($runtime,$settings,$p,$v2status);
            $denied('CALL westy_042_restore_execute(FALSE)'); // Both health functions already exist on this attempt.
        } else {
            [$legacy] = ww_self_claim($runtime,$settings,$p,42200);
            ww_check(ww_send($runtime,$settings,ww_close_request($legacy,42202,time()))['state']==='closed_no_action','041 closure still accepted as runtime after replay');
            [$again] = ww_self_claim($runtime,$settings,$p,42210);
            ww_check(ww_self_send($runtime,$settings,ww_self_request($again,42212,time()))['state']==='closed_self_recovered','042 closure still accepted as runtime after replay');
        }
    }
    ww_self_conflicts($pdo,$settings,$p,$v2status);
    ww_self_guards($runtime,$settings,$p,$recovered);
    ww_self_http($pdo,$httpConfig,$p);
    ww_after_envelope($p);
    $afterHandoff = ww_after_cases($runtime,$settings,$p,$v2status);
    ww_after_touches($runtime,$settings,$p,$v2status);
    ww_after_states($runtime,$settings,$p,$v2status);
    ww_after_bindings($runtime,$settings,$p);
    ww_after_second_handoff($runtime,$login,$settings,$p,$v2status,66200,true);
    ww_after_mysql_guards($runtime,$afterHandoff);
    ww_after_http($pdo,$httpConfig,$p,$v2status);
    ww_after_note_races($pdo,$runtime,$login,$settings,$p,$v2status);
    [$duplicateClaim,$duplicateTicket] = ww_self_claim($runtime,$settings,$p,42300);
    $duplicate = ['kind'=>'close','raw'=>json_encode(ww_self_request($duplicateClaim,42302,time()),JSON_THROW_ON_ERROR)];
    $beforeRace = ww_snapshot($pdo);
    $race = ww_race($pdo,$login,$settings,[$duplicate,$duplicate]);
    $afterRace = ww_snapshot($pdo);
    $replays = array_column(array_column($race,'result'),'replayed'); sort($replays);
    ww_check($replays===[false,true] && count($afterRace['westy_workflow_receipts'])===count($beforeRace['westy_workflow_receipts'])+1
        && count($afterRace['messages'])===count($beforeRace['messages'])+1 && $afterRace['westy_billing_outbox']===$beforeRace['westy_billing_outbox']
        && (int)westy_workflow_ticket($runtime,1,$duplicateTicket)['version']===2,'two concurrent self-recovery deliveries commit exactly one receipt');
    $pdo->exec("REVOKE EXECUTE ON FUNCTION `$database`.westy_close_self_recovered_schema_health FROM '$runtimeName'@'%'");
    ww_self_unavailable($runtime,$settings,$p);
    westy_workflow_schema_ready($runtime,'close_no_action');
    ww_refuses(fn()=> $pdo->exec('UPDATE westy_workflows SET tenant_id=2 WHERE id=1'),'identity cannot be moved to another tenant');
    ww_refuses(fn()=> $pdo->exec('DELETE FROM westy_workflows WHERE id=1'),'workflow history cannot be deleted');
    // Restore a disposable work state directly to exercise each database guard.
    foreach (['message-update','message-delete','time-update','time-delete'] as $kind) {
        $pdo->exec("UPDATE westy_workflows SET state='working' WHERE id=1");
        if ($kind==='message-update') $pdo->exec("UPDATE messages SET kind='note' WHERE ticket_id=$ticketId LIMIT 1");
        if ($kind==='message-delete') $pdo->exec("DELETE FROM messages WHERE ticket_id=$ticketId AND kind='note' LIMIT 1");
        if ($kind==='time-update') {
            $pdo->exec("INSERT INTO time_entries(tenant_id,ticket_id) VALUES (1,$ticketId)");
            $pdo->exec("UPDATE westy_workflows SET state='working' WHERE id=1");
            $pdo->exec("UPDATE time_entries SET ticket_id=$ticketId WHERE tenant_id=1 AND ticket_id=$ticketId");
        }
        if ($kind==='time-delete') $pdo->exec("DELETE FROM time_entries WHERE tenant_id=1 AND ticket_id=$ticketId");
        ww_check($pdo->query('SELECT state FROM westy_workflows WHERE id=1')->fetchColumn()==='human_owned',$kind.' takes ownership');
    }
    $pdo->exec('DROP TRIGGER trg_westy_ticket_takeover');
    ww_refuses(fn()=>westy_workflow_schema_ready($pdo),'partial migration fails closed');
    ww_refuses(fn()=>westy_workflow_schema_ready($runtime),'DML-only runtime sees missing guard through health function');
    ww_sql($pdo,$migration);
    $pdo->exec('DROP TRIGGER trg_westy_work_log_insert_takeover');
    ww_error(fn()=>westy_workflow_schema_ready($pdo,'close_no_action'),'invalid_action','installed staff work log must still transfer active ownership');
    ww_sql($pdo,__DIR__.'/../db/migrations/039_westy_work_log.sql');
    westy_workflow_schema_ready($pdo,'close_no_action');
    $pdo->exec('DROP TRIGGER trg_westy_no_action_outbox_insert');
    ww_error(fn()=>westy_workflow_schema_ready($runtime,'close_no_action'),'invalid_action','partial 041 with a missing billing guard refuses the new action');
    westy_workflow_schema_ready($pdo);
    $pdo->exec('ALTER TABLE westy_workflows ALTER CHECK ck_westy_workflow_resolution NOT ENFORCED');
    ww_refuses(fn()=>westy_workflow_schema_ready($pdo),'unenforced resolution check fails closed');
    echo "PASS $checks total MySQL workflow and migration checks.\n";
} finally {
    if ($server->inTransaction()) $server->rollBack();
    if ($server->query('SELECT DATABASE()')->fetchColumn()!==$database) throw new RuntimeException('Cleanup scope changed');
    $server->exec("DROP DATABASE `$database`");
    foreach ($extraAccounts as $account) $server->exec('DROP USER '.$account);
    if ($runtimeCreated) $server->exec("DROP USER '$runtimeName'@'%'");
}
