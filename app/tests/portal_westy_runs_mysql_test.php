<?php
/** Real scoped ledger with synthetic provider and endpoint transport; no customer device calls. */
declare(strict_types=1);
require __DIR__.'/portal_devices_mysql_test.php';
require __DIR__.'/portal_westy_replay_test.php';
function db():PDO{global $pdo;return $pdo;}
check(portal_westy_runs_installed($pdo),'canonical schema includes durable tool runs');
// Exercise the historical v1 surface explicitly; canonical fresh installs now include v2.
if(portal_westy_terminal_installed($pdo))$pdo->exec('ALTER TABLE portal_westy_tool_runs DROP COLUMN processes_json');
$settings['portal_westy']=['enabled'=>true,'ai_enabled'=>true,'tools_enabled'=>true,'hourly_limit'=>100,'daily_limit'=>500,'monthly_microusd'=>20000000];
$settings['desktop_companion']=['endpoint'=>PORTAL_DESKTOP_ENDPOINT,'service_secret'=>str_repeat('e',64)];
// These are actual readiness receipts, confined to this explicitly disposable container.
if(!function_exists('posix_geteuid')||!function_exists('posix_getegid')||posix_geteuid()!==33||posix_getegid()!==33)
    throw new RuntimeException('Readiness fixture requires explicit legacy runtime UID/GID33');
$readinessSelection=desktop_cleanup_selected('/etc/8west/php/runtime-identities.json');
if($readinessSelection===null||$readinessSelection['safeharbor']['mode']!=='legacy')
    throw new RuntimeException('Readiness fixture requires the protected explicit legacy selector');
$readinessFiles=[];
register_shutdown_function(static function()use(&$readinessFiles):void{foreach($readinessFiles as $file)unlink($file);});
foreach(['milepost','safeharbor'] as $job){
    $dir='/run/8west-desktop-cleanup/'.$job;clearstatcache(true,$dir);$dirStat=lstat($dir);
    if(!$dirStat||realpath($dir)!==$dir||($dirStat['mode']&0170000)!==0040000
        ||($dirStat['mode']&07777)!==0700||$dirStat['uid']!==33||$dirStat['gid']!==33
        ||!desktop_cleanup_acl_exact(desktop_cleanup_acl($dir),['user:'=>'rwx','group:'=>'---','other:'=>'---']))
        throw new RuntimeException('Readiness fixture directory was not explicitly provisioned');
    $file=$dir.'/status.json';
    if(file_exists($file)||is_link($file))throw new RuntimeException('Refusing to replace existing cleanup authority');
    $fd=fopen($file,'x');if($fd===false)throw new RuntimeException('Could not create fixture receipt');
    $readinessFiles[]=$file;
    try{
        if(!chmod($file,0600))throw new RuntimeException('Could not protect fixture receipt');
        $wire=json_encode(['schema'=>1,'job'=>$job,'boot_id'=>trim(file_get_contents('/proc/sys/kernel/random/boot_id')),
            'started_at'=>time()-1,'completed_at'=>time(),'exit_code'=>0,'successful_runs'=>2,'healthy'=>true],JSON_THROW_ON_ERROR);
        if(fwrite($fd,$wire)!==strlen($wire))throw new RuntimeException('Incomplete fixture receipt');
    }finally{fclose($fd);}
}
check(desktop_cleanup_available(),'real isolated readiness receipts validate');
$providerSelection=['version'=>1,'app'=>'safeharbor','local_tenant_key'=>'1','tenant_id'=>100,'tenant_slug'=>'provider-1',
    'status'=>'active','revision'=>1,'credential_version'=>1,'api_key'=>'synthetic-no-network']+westy_tenant_ai_selection('openai','gpt-6-luna','low');
$resolver=static fn()=> $providerSelection;
$legacyNames=array_column(portal_westy_ai_tools($pdo,$a+['tool_run'=>['sequence'=>0]],$providerSelection),'name');
check(!in_array('exec_command',$legacyNames,true)&&!in_array('desktop_open',$legacyNames,true),'pre-v2 schema does not advertise general execution or desktop activation');
check(!str_contains(portal_westy_ai_instructions(array_map(static fn($name)=>['name'=>$name],$legacyNames)),'Use exec_command'),'pre-v2 instructions match the offered historical tools');
$request=['action'=>'message','operation'=>'f1'.sprintf('%08x',time()).bin2hex(random_bytes(11)),
    'message'=>'Find the reason for this synthetic computer memory problem.','conversation'=>portal_westy_state($pdo,$a,aiResolver:$resolver)['conversation']];
$providerCalls=0;$queued=0;$receiptState='running';$cancelled=0;$seenMessages=[];
$provider=static function($selection,$system,$messages,$options,$emit,$alive)use(&$providerCalls,&$seenMessages):array{
    $providerCalls++;$seenMessages=$messages;
    check(in_array('inspect_computer',array_column($options['tools'],'name'),true),'general tools available on every resumed round');
    if($providerCalls<=2){
        if($providerCalls===2)check(str_contains(json_encode(end($messages)),'synthetic process evidence'),'second model step uses actual previous output');
        $args=['device_reference'=>'1:'.str_repeat('a',64),'pipeline'=>[['command'=>$providerCalls===1?'Get-Process':'Get-Service','parameters'=>[]]],'effect'=>'Inspect synthetic computer state'];
        $id='call_'.$providerCalls;$call=['id'=>$id,'name'=>'inspect_computer','arguments'=>$args];
        $output=[['type'=>'function_call','call_id'=>$id,'name'=>'inspect_computer','arguments'=>json_encode($args)]];
        $replay=['role'=>'provider','output'=>$output];foreach(['provider','model','effort','revision','credential_version'] as $field)$replay[$field]=$selection[$field]??null;
        $emit('Checking the synthetic computer.');
        return ['ok'=>true,'tool_calls'=>[$call],'continuation'=>$replay,'usage'=>['input'=>100,'cached_input'=>0,'cache_write'=>0,'cache_write_1h'=>0,'output'=>30]];
    }
    check(str_contains(json_encode($messages),'synthetic service evidence'),'final answer sees second real result');
    $emit('The two completed checks support this diagnosis.');
    return ['ok'=>true,'tool_calls'=>[],'usage'=>['input'=>200,'cached_input'=>0,'cache_write'=>0,'cache_write_1h'=>0,'output'=>30]];
};
$endpoint=static function(string $body,array $headers)use(&$queued,&$receiptState,&$cancelled):array{
    $wire=json_decode($body,true);$action=$wire['action'];
    check($wire['scope']['subject']==='t9u11'&&$wire['scope']['customer_id']===sprintf('00000000-0000-4000-8000-%012d',11),'shell request derives actual customer scope');
    if($action==='shell_queue'){$queued++;$state='queued';}
    elseif($action==='shell_cancel'){$cancelled++;$state='cancelled';}
    else{$state=$receiptState;}
    $receipt=['action_id'=>str_repeat((string)$queued,32),'state'=>$state,'result'=>$state==='completed'?['stdout'=>$queued===1?'synthetic process evidence':'synthetic service evidence','stderr'=>'','exit_code'=>0]:null,'retry_allowed'=>false];
    return ['status'=>200,'body'=>json_encode(['ok'=>true,'contract'=>PORTAL_DESKTOP_CONTEXT,'result'=>$receipt])];
};
$runMessage=static function(array $r)use($pdo,$a,$provider,$resolver,$endpoint):void{portal_westy_message($pdo,$a,$r,$provider,static fn()=>$a,transport:$endpoint,aiResolver:$resolver);};
$runMessage($request);$scope=portal_westy_scope($pdo,$a);$run=portal_westy_run_find($pdo,$scope,$request['operation']);
$request['conversation']=$run['conversation_id'];
check($providerCalls===1&&$queued===1&&$run['state']==='waiting'&&(int)$run['sequence']===1,'first asynchronous command suspends without invented result');
$resume=['action'=>'run_resume','operation'=>$request['operation'],'conversation'=>$run['conversation_id'],'sequence'=>1];
$runMessage($resume);check($providerCalls===1&&$queued===1,'running command causes no provider or endpoint replay');
$_SESSION['desktop_companion_session']=str_repeat('f',32);
try{$runMessage($resume);check(false,'foreign origin resumed');}catch(PortalWestyException $e){check($e->reason==='run_unavailable','companion cannot resume portal-origin run');}
unset($_SESSION['desktop_companion_session']);
$other=portal_westy_scope($pdo,$b);check(portal_westy_run_find($pdo,$other,$request['operation'])===null,'different customer cannot load saved continuation');
$receiptState='completed';$runMessage($resume);
check($providerCalls===2&&$queued===2,'actual result causes next useful model-selected command');
$runMessage($resume);check($providerCalls===2&&$queued===2,'old resume sequence cannot consume next receipt');
$resume['sequence']=2;$runMessage($resume);
check($providerCalls===3&&$queued===2&&portal_westy_run_find($pdo,$scope,$request['operation'])['state']==='complete','final result completes multi-step investigation');
$runMessage($resume);$runMessage($request);check($providerCalls===3&&$queued===2,'reconnect cannot replay completed model or commands');
$q=$pdo->prepare('SELECT reply_json FROM portal_westy_turns WHERE scope_key=? AND operation_key=?');$q->execute([$scope['key'],$request['operation']]);
check(str_contains($q->fetchColumn(),'two completed checks'),'final grounded answer is saved in original conversation');
// Provider replay preserves empty JSON argument objects and removes transient images/UIA.
$replay=[['role'=>'provider','provider'=>'anthropic','model'=>'fixture','effort'=>'','revision'=>1,'credential_version'=>1,
    'output'=>[(object)['type'=>'tool_use','id'=>'inspect','name'=>'list_computers','input'=>(object)[]]]],
    ['role'=>'tool','call_id'=>'inspect','content'=>[['type'=>'image','data'=>'PRIVATE_PIXELS'],['type'=>'text','text'=>'{"untrusted_observation":"PRIVATE_UIA"}']]]];
$saved=portal_westy_run_replay($replay);$restored=portal_westy_run_restore($saved);
check(!str_contains($saved,'PRIVATE_')&&is_object($restored[0]['output'][0]->input),'private replay preserves provider objects and excludes images/UIA');
// Stop a second real run. It suppresses both paid inference continuation and re-queue.
$providerCalls=0;$queued=0;$receiptState='running';$request['operation']='f1'.sprintf('%08x',time()).bin2hex(random_bytes(11));$runMessage($request);
portal_westy_run_stop($pdo,$a,$scope,$request['operation'],$endpoint);
$resume['operation']=$request['operation'];$resume['sequence']=1;$receiptState='completed';$runMessage($resume);
check($cancelled===1&&$providerCalls===1&&$queued===1,'Stop cancels pending command and prevents late-result continuation');
check(portal_westy_run_find($pdo,$scope,$request['operation'])['replay_json']===null,'Stop erases resumable provider context');

// Existing background health checks also resume from actual receipts, without a native companion.
$settings['portal_devices']['enabled']=true;$settings['portal_devices']['diagnostics_enabled']=true;
$healthCalls=0;$healthQueues=0;$healthReady=false;$device='1:'.str_repeat('a',64);
$healthOperation=['reference'=>str_repeat('e',32),'recipe'=>'health','title'=>'Computer health check','impact'=>'Read-only system status.',
    'device_reference'=>$device,'state'=>'queued','created_at'=>gmdate('Y-m-d\TH:i:s\Z'),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+600),
    'can_approve'=>false,'approval_fingerprint'=>null,'result'=>null,'basis_reference'=>null,'preview'=>null,'can_cancel'=>true];
$healthTransport=static function($url,$body,$headers)use(&$healthQueues,&$healthReady,$healthOperation):array{
    $request=json_decode($body,true);$receipt=$healthOperation;
    if($healthReady){$receipt['state']='completed';$receipt['can_cancel']=false;$receipt['result']=['version'=>2,'observed_at'=>gmdate('Y-m-d\TH:i:s\Z'),
        'memory_used_percent'=>42.1,'memory_total_bytes'=>17179869184,'memory_available_bytes'=>8589934592,'system_disk_free_percent'=>55.5,'spooler'=>'running'];}
    if($request['action']==='health_start'){$healthQueues++;$result=$receipt;}
    elseif($request['action']==='operations')$result=['available'=>true,'eligibility'=>['can_check'=>false,'can_propose_repair'=>false,'reason'=>'in_progress'],'items'=>[$receipt]];
    else throw new RuntimeException('Unexpected health request');
    return ['status'=>200,'body'=>json_encode(['contract'=>PORTAL_DEVICES_CONTEXT,'ok'=>true,'result'=>$result])];
};
$healthProvider=static function($selection,$system,$messages,$options,$emit,$alive)use(&$healthCalls,$device):array{
    $healthCalls++;
    if($healthCalls===1){
        $args=['device_reference'=>$device];$id='actual_health';
        $replay=['role'=>'provider','output'=>[['type'=>'function_call','call_id'=>$id,'name'=>'start_health_check','arguments'=>json_encode($args)]]];
        foreach(['provider','model','effort','revision','credential_version'] as $field)$replay[$field]=$selection[$field]??null;
        return ['ok'=>true,'tool_calls'=>[['id'=>$id,'name'=>'start_health_check','arguments'=>$args]],'continuation'=>$replay,'usage'=>['input'=>100,'cached_input'=>0,'cache_write'=>0,'cache_write_1h'=>0,'output'=>30]];
    }
    check(str_contains(json_encode($messages),'17179869184')&&str_contains(json_encode($messages),'42.1'),'background health model continuation receives actual RAM and usage');
    $emit('The completed check measured 16 GB RAM and 42.1 percent used.');
    return ['ok'=>true,'tool_calls'=>[],'usage'=>['input'=>150,'cached_input'=>0,'cache_write'=>0,'cache_write_1h'=>0,'output'=>30]];
};
$healthMessage=static function(array $r)use($pdo,$a,$healthProvider,$resolver,$healthTransport):void{portal_westy_message($pdo,$a,$r,$healthProvider,static fn()=>$a,transport:$healthTransport,aiResolver:$resolver);};
$request['operation']='f1'.sprintf('%08x',time()).bin2hex(random_bytes(11));$request['message']='Check this computer memory.';
$healthMessage($request);$run=portal_westy_run_find($pdo,$scope,$request['operation']);
check($healthCalls===1&&$healthQueues===1&&$run['state']==='waiting','background health waits for result without a premature queued explanation');
$resume=['action'=>'run_resume','operation'=>$request['operation'],'conversation'=>$run['conversation_id'],'sequence'=>1];
$healthMessage($resume);check($healthCalls===1&&$healthQueues===1,'pending background health does not consume another model turn');
$healthReady=true;$healthMessage($resume);$healthMessage($resume);
check($healthCalls===2&&$healthQueues===1&&portal_westy_run_find($pdo,$scope,$request['operation'])['state']==='complete','completed background health resumes once without requeue');

// The production failure shape, with synthetic arguments: four sources were
// accidentally chained before two transformations. None of that plan may queue.
$sixStages=[
    ['command'=>'Get-CimInstance','parameters'=>[['name'=>'ClassName','values'=>['Win32_OperatingSystem']],['name'=>'Property','values'=>['FreePhysicalMemory','TotalVisibleMemorySize']]]],
    ['command'=>'Get-CimInstance','parameters'=>[['name'=>'ClassName','values'=>['Win32_PerfFormattedData_PerfOS_Processor']],['name'=>'Filter','values'=>["Name='_Total'"]],['name'=>'Property','values'=>['PercentProcessorTime']]]],
    ['command'=>'Get-Volume','parameters'=>[['name'=>'DriveLetter','values'=>['C']]]],
    ['command'=>'Get-Process','parameters'=>[['name'=>'Name','values'=>['*']]]],
    ['command'=>'Sort-Object','parameters'=>[['name'=>'Property','values'=>['WorkingSet64']],['name'=>'Descending','values'=>[]]]],
    ['command'=>'Select-Object','parameters'=>[['name'=>'Property','values'=>['Name','Id','WorkingSet64']],['name'=>'First','values'=>['5']]]],
];
$plans=[[$sixStages[0]],[$sixStages[1]],[$sixStages[2]],array_slice($sixStages,3)];
$fixtureCall=static function(array $selection,string $id,array $plan)use($device):array{
    $args=['device_reference'=>$device,'pipeline'=>$plan,'effect'=>'Read synthetic diagnostic evidence'];
    $replay=['role'=>'provider','output'=>[['type'=>'function_call','call_id'=>$id,'name'=>'inspect_computer','arguments'=>json_encode($args)]]];
    foreach(['provider','model','effort','revision','credential_version'] as $field)$replay[$field]=$selection[$field]??null;
    return ['ok'=>true,'tool_calls'=>[['id'=>$id,'name'=>'inspect_computer','arguments'=>$args]],'continuation'=>$replay,
        'usage'=>['input'=>100,'cached_input'=>0,'cache_write'=>0,'cache_write_1h'=>0,'output'=>30]];
};
$fixtureDone=static fn():array=>['ok'=>true,'tool_calls'=>[],'usage'=>['input'=>100,'cached_input'=>0,'cache_write'=>0,'cache_write_1h'=>0,'output'=>30]];
$newRequest=static fn():array=>array_replace($request,['operation'=>'f1'.sprintf('%08x',time()).bin2hex(random_bytes(11)),'message'=>'Inspect synthetic memory, processor, disk and process state.']);
$splitCalls=0;$splitQueues=0;$splitKeys=[];
$splitProvider=static function($selection,$system,$messages,$options,$emit,$alive)use(&$splitCalls,&$splitQueues,$sixStages,$plans,$fixtureCall,$fixtureDone):array{
    $splitCalls++;
    if($splitCalls===1)return $fixtureCall($selection,'bad_composition',$sixStages);
    if($splitCalls===2){
        $feedback=json_decode(end($messages)['content'][0]['text'],true);
        check($splitQueues===0&&$feedback['executed']===false&&$feedback['correction_allowed']===true&&$feedback['retry_allowed']===false,'malformed composition reaches inference as safe feedback with zero dispatches');
        check($feedback['validation']['code']==='transformation_required'&&!str_contains(json_encode($feedback),'_Total'),'feedback explains the structural error without copying submitted arguments');
    }else check(str_contains(json_encode(end($messages)),'synthetic observation '.($splitCalls-2)),'each split source waits for its actual receipt');
    if($splitCalls<=5)return $fixtureCall($selection,'corrected_'.$splitCalls,$plans[$splitCalls-2]);
    $emit('The four completed synthetic observations are available.');return $fixtureDone();
};
$splitEndpoint=static function($body,$headers)use(&$splitQueues,&$splitKeys,$plans):array{
    $wire=json_decode($body,true);
    if($wire['action']==='shell_queue'){
        check($wire['input']['plan']===$plans[$splitQueues],'only one source plus its intended transformations reaches the queue');
        $splitKeys[]=$wire['input']['request_key'];$splitQueues++;$state='queued';
    }else{$state='completed';}
    return ['status'=>200,'body'=>json_encode(['ok'=>true,'contract'=>PORTAL_DESKTOP_CONTEXT,'result'=>['state'=>$state,'result'=>['stdout'=>'synthetic observation '.$splitQueues],'retry_allowed'=>false]])];
};
$splitMessage=static fn(array $r)=>portal_westy_message($pdo,$a,$r,$splitProvider,static fn()=>$a,transport:$splitEndpoint,aiResolver:$resolver);
$splitRequest=$newRequest();$splitMessage($splitRequest);
for($sequence=1;$sequence<=4;$sequence++){
    $splitRun=portal_westy_run_find($pdo,$scope,$splitRequest['operation']);
    check($splitRun['state']==='waiting'&&(int)$splitRun['sequence']===$sequence,'rejection does not consume an asynchronous wait sequence');
    $splitResume=['action'=>'run_resume','operation'=>$splitRequest['operation'],'conversation'=>$splitRun['conversation_id'],'sequence'=>$sequence];
    $splitMessage($splitResume);$splitMessage($splitResume);
}
check($splitCalls===6&&$splitQueues===4&&count(array_unique($splitKeys))===4,'four independent checks finish once with distinct new intents');
$q=$pdo->prepare('SELECT reply_json FROM portal_westy_turns WHERE operation_key=?');$q->execute([$splitRequest['operation']]);$splitReply=json_decode($q->fetchColumn(),true);
check($splitReply['tools'][0]['name']==='inspect_computer'&&$splitReply['tools'][0]['state']==='rejected'&&count($splitReply['tools'])===5,'saved transcript has a named rejected tool, never a blank unavailable row');

// A saved endpoint validation refusal is also safe to correct after reconnect.
// Unknown queue responses and post-dispatch receipts never acquire that permission.
foreach(['refused','unknown','dispatched'] as $scenario){
    $calls=0;$queues=0;$reads=0;
    $fixtureProvider=static function($selection,$system,$messages,$options,$emit,$alive)use(&$calls,$scenario,$fixtureCall,$fixtureDone,$plans):array{
        $calls++;
        if($calls===1)return $fixtureCall($selection,'first_intent',$plans[0]);
        $receipt=json_decode(end($messages)['content'][0]['text'],true)['untrusted_result'];
        if($scenario==='refused'&&$calls===2){
            check($receipt['executed']===false&&$receipt['correction_allowed']===true&&$receipt['retry_allowed']===false,'durable pre-execution refusal resumes with correction feedback');
            return $fixtureCall($selection,'new_corrected_intent',$plans[1]);
        }
        check(!isset($receipt['correction_allowed'])&&!isset($receipt['executed']),'unknown and dispatched receipts never become pre-execution rejections');
        return $fixtureDone();
    };
    $fixtureEndpoint=static function($body,$headers)use(&$queues,&$reads,$scenario):array{
        $wire=json_decode($body,true);
        if($wire['action']==='shell_queue'){
            $queues++;
            if($queues===1&&$scenario==='refused')return ['status'=>400,'body'=>'{"ok":false,"reason":"invalid_pipeline"}'];
            if($scenario==='unknown')return ['status'=>503,'body'=>'{"ok":false,"reason":"invalid_pipeline"}'];
            $receipt=['state'=>'queued'];
        }else{$reads++;$receipt=$scenario==='refused'?['state'=>'completed']:['state'=>'unknown','reason'=>'invalid_pipeline'];}
        return ['status'=>200,'body'=>json_encode(['ok'=>true,'contract'=>PORTAL_DESKTOP_CONTEXT,'result'=>$receipt+['retry_allowed'=>false]])];
    };
    $fixtureMessage=static fn(array $r)=>portal_westy_message($pdo,$a,$r,$fixtureProvider,static fn()=>$a,transport:$fixtureEndpoint,aiResolver:$resolver);
    $fixtureRequest=$newRequest();$fixtureMessage($fixtureRequest);$fixtureRun=portal_westy_run_find($pdo,$scope,$fixtureRequest['operation']);
    if($scenario==='refused'){
        // Also exercise a pre-fix waiting record, without a new schema or replay.
        $pending=json_decode($fixtureRun['pending_json'],true);$pending['terminal']=['state'=>'unavailable','reason'=>'invalid_pipeline','retry_allowed'=>false];
        $pdo->prepare('UPDATE portal_westy_tool_runs SET pending_json=? WHERE turn_id=?')->execute([json_encode($pending),$fixtureRun['turn_id']]);
    }
    $fixtureResume=['action'=>'run_resume','operation'=>$fixtureRequest['operation'],'conversation'=>$fixtureRun['conversation_id'],'sequence'=>1];
    $fixtureMessage($fixtureResume);$fixtureMessage($fixtureResume);
    if($scenario==='refused'){$fixtureResume['sequence']=2;$fixtureMessage($fixtureResume);$fixtureMessage($fixtureResume);}
    check($queues===($scenario==='refused'?2:1)&&$calls===($scenario==='refused'?3:2),'reconnect consumes receipt once and never resends an existing intent');
    check($reads===1,'recorded refusal requires no endpoint retry; real/unknown result is fetched once');
}

// Repeated malformed model output remains inside the original paid-round bound.
$badCalls=0;$badQueues=0;
$badProvider=static function($selection)use(&$badCalls,$sixStages,$fixtureCall):array{return $fixtureCall($selection,'bad_'.++$badCalls,$sixStages);};
$badTransport=static function()use(&$badQueues):array{$badQueues++;throw new RuntimeException('Invalid plan reached transport');};
$badRequest=$newRequest();portal_westy_message($pdo,$a,$badRequest,$badProvider,static fn()=>$a,transport:$badTransport,aiResolver:$resolver);
check($badCalls===5&&$badQueues===0&&portal_westy_run_find($pdo,$scope,$badRequest['operation'])['state']==='stopped','repeated validation failures stop at the bounded limit without endpoint work');


// Version 2 answers: a tool that waits ends its attempt, and the reply continues from it once the receipt is in.
// Three ordinary outcomes have no known cost within the hold: a subscription turn with no reported usage, an xAI
// turn above its estimated hold, and an API-key model with no known rates. Each is settled and continues.
// (A completed receipt cannot be edited here: the schema's trigger makes it immutable. The refusal of an attempt
// that was not settled is exercised against the same admission code in portal_westy_desktop_continuation_test.php.)
$settings['tenant_ai']['runner']=['url'=>'unix:/run/8west-subscription-runner/runner.sock','app'=>'safeharbor','secret'=>str_repeat('b',64)];
$v2Info=static fn(array $over):array=>$over+['label'=>'Synthetic model','efforts'=>['low'],'default_effort'=>'low','max_input_tokens'=>2048,
    'max_output_tokens'=>1000,'capabilities'=>['text','structured','tools'],'rates'=>null,'rates_basis'=>'subscription'];
$v2Answer=static fn(string $lab,string $auth,array $info):array=>['version'=>2,'app'=>'safeharbor','local_tenant_key'=>'1','tenant_id'=>100,
    'tenant_slug'=>'provider-1','status'=>'active','revision'=>1,'credential_version'=>1]
    +westy_tenant_ai_selection_v2($lab,$auth,'synthetic-model','low',$info)
    +($auth==='subscription'?['runner'=>['connection'=>'c_'.str_repeat('s',43)]]:['api_key'=>'synthetic-no-network']);
$v2Small=['input'=>100,'cached_input'=>0,'cache_write'=>0,'cache_write_1h'=>0,'output'=>30];
$v2Heavy=['input'=>1000,'cached_input'=>0,'cache_write'=>0,'cache_write_1h'=>0,'output'=>400000];
$v2Priced=['rates'=>['input'=>2000000,'cached_input'=>500000,'cache_write'=>0,'cache_write_1h'=>0,'output'=>6000000],'rates_basis'=>'provider'];
$v2Attempts=static function(string $operation)use($pdo):array{
    $q=$pdo->prepare('SELECT a.* FROM portal_westy_ai_attempts a JOIN portal_westy_turns t ON t.id=a.turn_id WHERE t.operation_key=? ORDER BY a.sequence');
    $q->execute([$operation]);return $q->fetchAll(PDO::FETCH_ASSOC);
};
$v2Turn=static function(string $operation)use($pdo):array{
    $q=$pdo->prepare('SELECT state,reason_code,reply_json,charged_microusd FROM portal_westy_turns WHERE operation_key=?');
    $q->execute([$operation]);return $q->fetch(PDO::FETCH_ASSOC);
};
$v2Budget=static function()use($pdo,$scope):int{
    $q=$pdo->prepare('SELECT charged_microusd FROM portal_westy_budgets WHERE tenant_id=? AND client_id=? AND month_key=?');
    $q->execute([$scope['tenant'],$scope['client'],gmdate('Y-m')]);return (int)$q->fetchColumn();
};
foreach([
    'a subscription turn with no reported usage'=>[$v2Answer('openai','subscription',$v2Info([])),null,null,'subscription'],
    'an xAI turn above its estimated hold'=>[$v2Answer('xai','api_key',$v2Info($v2Priced)),$v2Heavy,$v2Small,'estimate_exceeded'],
    'an API-key model with no known rates'=>[$v2Answer('openai','api_key',$v2Info(['rates'=>null,'rates_basis'=>'unknown'])),$v2Small,$v2Small,'reservation'],
] as $v2Label=>[$v2Selected,$v2FirstUsage,$v2NextUsage,$v2SettledAs]){
    $v2Calls=0;$v2Queues=0;$v2Lost=false;
    $v2Provider=static function($selection,$system,$messages,$options,$emit,$alive)use(&$v2Calls,&$v2Lost,$plans,$device,$v2FirstUsage,$v2NextUsage):array{
        $v2Calls++;
        $last=end($messages);
        if(($last['role']??null)==='tool'&&($last['call_id']??null)==='v2_wait'){
            // The continuation: it has the real receipt, and its reply is lost when the fixture says so.
            check(str_contains(json_encode($last),'synthetic version 2 evidence'),'the continued model step is given the actual tool output');
            if($v2Lost)return ['ok'=>false,'reason'=>'provider_unavailable','usage'=>null];
            $emit('The completed check is in.');
            return ['ok'=>true,'tool_calls'=>[],'usage'=>$v2NextUsage];
        }
        $args=['device_reference'=>$device,'pipeline'=>$plans[0],'effect'=>'Read synthetic diagnostic evidence'];
        // The saved continuation has the shape the route's own adapter produces.
        $replay=['role'=>'provider','output'=>[westy_tenant_ai_auth($selection)==='subscription'
            ?['type'=>'tool_call','id'=>'v2_wait','name'=>'inspect_computer','arguments'=>(object)$args]
            :['type'=>'function_call','call_id'=>'v2_wait','name'=>'inspect_computer','arguments'=>json_encode($args)]],'auth'=>$selection['auth']];
        foreach(['provider','model','effort','revision','credential_version'] as $field)$replay[$field]=$selection[$field]??null;
        return ['ok'=>true,'tool_calls'=>[['id'=>'v2_wait','name'=>'inspect_computer','arguments'=>$args]],'continuation'=>$replay,'usage'=>$v2FirstUsage];
    };
    $v2Endpoint=static function($body,$headers)use(&$v2Queues):array{
        $wire=json_decode($body,true);
        if($wire['action']==='shell_queue'){$v2Queues++;$receipt=['state'=>'queued','result'=>null];}
        else $receipt=['state'=>'completed','result'=>['stdout'=>'synthetic version 2 evidence','stderr'=>'','exit_code'=>0]];
        return ['status'=>200,'body'=>json_encode(['ok'=>true,'contract'=>PORTAL_DESKTOP_CONTEXT,'result'=>['action_id'=>str_repeat('7',32)]+$receipt+['retry_allowed'=>false]])];
    };
    $v2Message=static fn(array $r)=>portal_westy_message($pdo,$a,$r,$v2Provider,static fn()=>$a,transport:$v2Endpoint,aiResolver:static fn()=>$v2Selected);
    $v2Waiting=static function()use($pdo,$scope,$newRequest,$v2Message,$v2Attempts,&$v2Calls,&$v2Queues):array{
        $v2Calls=0;$v2Queues=0;$started=$newRequest();$v2Message($started);
        $waiting=portal_westy_run_find($pdo,$scope,$started['operation']);$first=$v2Attempts($started['operation']);
        return [$started,$waiting,$first,['action'=>'run_resume','operation'=>$started['operation'],'conversation'=>$waiting['conversation_id'],'sequence'=>1]];
    };

    $v2Before=$v2Budget();
    [$v2Started,$v2Run,$v2First,$v2Resume]=$v2Waiting();$v2Receipt=json_decode($v2First[0]['usage_json'],true);
    // The attempt and the turn are recorded at the hold; a computed cost above it is charged to the month's budget.
    check($v2Budget()-$v2Before===(int)$v2First[0]['charged_microusd']+($v2Receipt['under_recorded_microusd']??0),
        'the month’s budget is charged the attempt and any computed cost above its hold: '.$v2Label);
    check($v2Calls===1&&$v2Queues===1&&$v2Run['state']==='waiting'&&count($v2First)===1&&$v2First[0]['state']==='complete'&&$v2First[0]['catalog_version']==='answer-v2',
        'the tool is queued once and its completed attempt waits for the receipt: '.$v2Label);
    check($v2Receipt['known']===false&&($v2Receipt['settled']??null)===$v2SettledAs&&(int)$v2First[0]['charged_microusd']===(int)$v2First[0]['reserve_microusd']
        &&($v2SettledAs==='subscription'?(int)$v2First[0]['reserve_microusd']===0:(int)$v2First[0]['reserve_microusd']>0)
        &&(($v2Receipt['under_recorded_microusd']??0)>0)===($v2SettledAs==='estimate_exceeded'),
        'that attempt is settled at its hold, flagged only when the hold was an estimate that was exceeded: '.$v2Label);
    $v2Message($v2Resume);$v2Message($v2Resume);
    $v2All=$v2Attempts($v2Started['operation']);$v2Saved=$v2Turn($v2Started['operation']);
    check($v2Calls===2&&$v2Queues===1&&count($v2All)===2&&$v2All[1]['state']==='complete'&&portal_westy_run_find($pdo,$scope,$v2Started['operation'])['state']==='complete',
        'the reply continues once, with nothing queued again: '.$v2Label);
    check($v2Saved['state']==='complete'&&str_contains($v2Saved['reply_json'],'The completed check is in.')
        &&(int)$v2Saved['charged_microusd']===(int)$v2All[0]['charged_microusd']+(int)$v2All[1]['charged_microusd'],
        'the continued answer is saved and the turn is charged for both attempts: '.$v2Label);

    // A continuation whose reply is lost did not complete: it is not settled and nothing continues from it.
    [$v2Started,$v2Run,$v2First,$v2Resume]=$v2Waiting();$v2Lost=true;
    $v2Message($v2Resume);$v2Lost=false;
    $v2All=$v2Attempts($v2Started['operation']);$v2Saved=$v2Turn($v2Started['operation']);
    check($v2Calls===2&&count($v2All)===2&&$v2All[1]['state']==='unavailable'&&!array_key_exists('settled',json_decode($v2All[1]['usage_json'],true))
        &&(int)$v2All[1]['charged_microusd']===(int)$v2All[1]['reserve_microusd']&&$v2Saved['state']==='unavailable'&&$v2Saved['reason_code']==='provider_unavailable',
        'a lost reply keeps its whole hold and is not settled: '.$v2Label);
    foreach([1,2] as $v2Sequence){
        try{$v2Message(['sequence'=>$v2Sequence]+$v2Resume);}catch(PortalWestyException){}
    }
    check($v2Calls===2&&$v2Queues===1&&count($v2Attempts($v2Started['operation']))===2,'nothing continues after a lost reply: '.$v2Label);
}
unset($settings['tenant_ai']['runner']);
echo 'PASS general tool continuation MySQL: '.$checks." checks\n";
