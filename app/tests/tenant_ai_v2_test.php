<?php
/** Version 2 answers in the host: four labs, API key or subscription, the runner settings, receipts and the
 * portal's bounds. Signed 8 West ID replies, lab replies and the runner are in-process fixtures. No network,
 * no database server and no paid request. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
$lib=sys_get_temp_dir().'/safeharbor-ai-v2-'.bin2hex(random_bytes(8));
mkdir($lib.'/tenant_ai',0700,true);
$files=['ai.php','westy_credentials.php','tenant_ai.php','portal_westy_tenant_ai.php','portal_westy_cua.php',
    'tenant_ai/tenant_ai_contract.php','tenant_ai/tenant_ai_client.php',
    'tenant_ai/tenant_ai_provider.php','tenant_ai/tenant_ai_runner.php','tenant_ai/tenant_ai_engine.php','tenant_ai/tenant_ai_stream.php'];
register_shutdown_function(static function()use($lib,$files):void{
    foreach([...$files,'bootstrap.php'] as $file)if(is_file($lib.'/'.$file))unlink($lib.'/'.$file);
    rmdir($lib.'/tenant_ai');rmdir($lib);
});
foreach($files as $file)copy(__DIR__.'/../lib/'.$file,$lib.'/'.$file);
file_put_contents($lib.'/bootstrap.php','<?php');
// Only the three network boundaries are replaced in the private copy: 8 West ID, the lab and the runner.
foreach(['client'=>["'westy_tenant_ai_http'","'v2_id_http'"],'provider'=>["'westy_tenant_ai_provider_http'","'v2_lab_http'"],
    'runner'=>[':westy_tenant_ai_runner_http($config,$request)',':v2_runner_http($config,$request)']] as $file=>[$old,$new]){
    $path=$lib.'/tenant_ai/tenant_ai_'.$file.'.php';
    $source=str_replace($old,$new,file_get_contents($path),$count);
    if($count!==1)throw new LogicException('Missing synthetic transport boundary in '.$file);
    file_put_contents($path,$source);
}
final class PortalWestyException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status = 409){ parent::__construct($reason); }
}
function cfg(string $key,mixed $default=null):mixed{return $GLOBALS['CONFIG'][$key]??$default;}
function current_user():array{return ['id'=>7,'tenant_id'=>17];}
function portal_westy_terminal_installed(PDO $pdo):bool{return true;}
function portal_westy_tools_enabled():bool{return true;}
const V2_TOOL_SCHEMA=['type'=>'object','properties'=>['process_id'=>['type'=>'string','pattern'=>'^[a-f0-9]{32}$'],
    'pattern'=>['type'=>'string','maxLength'=>40],'steps'=>['type'=>'array','items'=>['type'=>'string','pattern'=>'^[a-z]+$']]],
    'required'=>['process_id'],'additionalProperties'=>false];
function portal_westy_tool_definitions():array{return [['name'=>'list_computers','description'=>'Synthetic list','parameters'=>V2_TOOL_SCHEMA]];}
function portal_westy_terminal_definitions():array{return [];}
function portal_westy_shell_definitions():array{return [];}
function portal_westy_recovery_definitions():array{return [];}
function portal_westy_scope(PDO $pdo,array $context):array{return ['tenant'=>17];}
function portal_westy_config():array{return ['api_key'=>''];}
require $lib.'/ai.php';require $lib.'/portal_westy_tenant_ai.php';
// These two files reach no network boundary, so the real copies are loaded.
require_once __DIR__.'/../lib/portal_westy_stream.php';
// The portal writes one content-free line per round to the error log; keep it out of the test output.
$log=tempnam(sys_get_temp_dir(),'safeharbor-ai-v2-log-');ini_set('error_log',$log);
register_shutdown_function(static function()use($log):void{if(is_file($log))unlink($log);});
$checks=0;
function check(bool $ok,string $label):void{global $checks;++$checks;if(!$ok)throw new RuntimeException('FAIL '.$label);}

const V2_RATES=['input'=>2000000,'cached_input'=>500000,'cache_write'=>0,'cache_write_1h'=>0,'output'=>6000000];
const V2_CONNECTION='c_'.'synthetic-runner-connection-reference-000001';
const V2_RUNNER=['url'=>'unix:/run/8west-subscription-runner/runner.sock','app'=>'safeharbor','secret'=>
    'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'];
function v2_info(array $over=[]):array
{
    return $over+['label'=>'Synthetic model','efforts'=>['low','high'],'default_effort'=>'low','max_input_tokens'=>200000,
        'max_output_tokens'=>16000,'capabilities'=>['text','structured','tools','stream','image'],'rates'=>V2_RATES,'rates_basis'=>'provider'];
}
function v2_answers():array
{
    $subscription=['rates'=>null,'rates_basis'=>'subscription','capabilities'=>['text','structured','tools','image']];
    return [
        'v1'=>['version'=>1,'provider'=>'openai','model'=>'gpt-6-luna','effort'=>'low','catalog'=>WESTY_TENANT_AI_CATALOG],
        'xai'=>['version'=>2,'provider'=>'xai','auth'=>'api_key','model'=>'grok-4-7','effort'=>'high',
            'model_info'=>v2_info(['label'=>'Grok 4.7']),'key'=>'xai-'.str_repeat('synthetic',4)],
        'google'=>['version'=>2,'provider'=>'google','auth'=>'api_key','model'=>'gemini-3-pro','effort'=>'low',
            'model_info'=>v2_info(['label'=>'Gemini 3 Pro','efforts'=>['low','minimal'],'max_input_tokens'=>32000,'max_output_tokens'=>4000]),
            'key'=>'AIza'.str_repeat('Synthetic',4)],
        'text_only'=>['version'=>2,'provider'=>'xai','auth'=>'api_key','model'=>'grok-text','effort'=>'',
            'model_info'=>v2_info(['efforts'=>[''],'default_effort'=>'','capabilities'=>['text','structured']]),'key'=>'xai-'.str_repeat('synthetic',4)],
        'no_images'=>['version'=>2,'provider'=>'xai','auth'=>'api_key','model'=>'grok-tools','effort'=>'low',
            'model_info'=>v2_info(['capabilities'=>['text','structured','tools']]),'key'=>'xai-'.str_repeat('synthetic',4)],
        'long_id'=>['version'=>2,'provider'=>'openai','auth'=>'api_key','model'=>'gpt-'.str_repeat('x',70),'effort'=>'low',
            'model_info'=>v2_info(),'key'=>'sk-'.str_repeat('synthetic',4)],
        'subscription'=>['version'=>2,'provider'=>'openai','auth'=>'subscription','model'=>'gpt-6.2-sol','effort'=>'low',
            'model_info'=>v2_info($subscription),'runner'=>['connection'=>V2_CONNECTION]],
        'claude_plan'=>['version'=>2,'provider'=>'anthropic','auth'=>'subscription','model'=>'claude-opus-5-5','effort'=>'low',
            'model_info'=>v2_info($subscription),'runner'=>['connection'=>V2_CONNECTION]],
    ];
}
function v2_use(string $answer,?array $runner=null):void
{
    $GLOBALS['v2']=['answer'=>$answer,'revision'=>($GLOBALS['v2']['revision']??10)+1,'lab'=>[],'runner'=>[],'usage'=>true];
    $GLOBALS['CONFIG']=['tenant_ai'=>['enabled'=>true,'service_secret'=>str_repeat('a',64)]+($runner===null?[]:['runner'=>$runner]),
        'ai'=>['enabled'=>true,'max_tokens'=>8000]];
}
function v2_id_http(array $headers,string $body):array
{
    $f=&$GLOBALS['v2'];
    $request=json_decode($body,true,16,JSON_THROW_ON_ERROR);
    $headers=array_column(array_map(static fn($h)=>explode(': ',$h,2),$headers),1,0);
    $stamp=$headers['X-8W-AI-Timestamp'];$nonce=$headers['X-8W-AI-Nonce'];$secret=str_repeat('a',64);
    if(!westy_tenant_ai_valid_signature($headers['X-8W-AI-Signature'],'request',$stamp,$nonce,$body,$secret))throw new LogicException('Invalid fixture request');
    // The request is the same for both answer versions.
    if($request['version']!==1 || isset($request['role']))throw new LogicException('The request format must not change');
    $answer=v2_answers()[$f['answer']];$key=$answer['key']??null;$runner=$answer['runner']??null;unset($answer['key'],$answer['runner']);
    $reply=['version'=>$answer['version'],'app'=>'safeharbor','tenant_id'=>41,'tenant_slug'=>'synthetic','local_tenant_key'=>$request['local_tenant_key'],
        'status'=>'active','revision'=>$f['revision'],'credential_version'=>1]+$answer;
    if($request['action']==='resolve'){
        if($runner!==null)$reply['runner']=$runner;
        else $reply['api_key']=$key??'sk-'.str_repeat('synthetic',4);
    }
    $raw=json_encode($reply,JSON_THROW_ON_ERROR);
    return ['status'=>200,'body'=>$raw,'signature'=>westy_tenant_ai_signature('response',$stamp,$nonce,$raw,$secret,200)];
}
function v2_lab_http(array $selection,array $body,bool $countOnly=false):array
{
    $f=&$GLOBALS['v2'];
    [$url,$headers]=westy_tenant_ai_endpoint(westy_tenant_ai_route($selection),$selection['api_key']??null);
    $f['lab'][]=['provider'=>$selection['provider'],'url'=>$url,'auth_header'=>explode(':',$headers[1])[0],'body'=>$body];
    $text=json_encode(['reply'=>'Synthetic answer'],JSON_THROW_ON_ERROR);
    if($selection['provider']==='google'){
        $reply=['modelVersion'=>$selection['model'],'candidates'=>[['finishReason'=>'STOP','content'=>['role'=>'model','parts'=>[['text'=>$text]]]]],
            'usageMetadata'=>['promptTokenCount'=>100,'candidatesTokenCount'=>10,'totalTokenCount'=>110]];
    }else{
        $reply=['model'=>$selection['model'],'status'=>'completed','output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>$text]]]],
            'usage'=>['input_tokens'=>100,'output_tokens'=>10,'total_tokens'=>110,'input_tokens_details'=>['cached_tokens'=>0,'cache_write_tokens'=>0]]];
    }
    return ['status'=>200,'body'=>json_encode($reply,JSON_THROW_ON_ERROR)];
}
function v2_runner_http(array $config,array $request):array
{
    $f=&$GLOBALS['v2'];
    $f['runner'][]=['config'=>$config,'request'=>$request];
    return ['status'=>200,'body'=>json_encode(['ok'=>true,'model'=>$request['model'],'text'=>json_encode(['reply'=>'Synthetic answer']),
        'tool_calls'=>[],'usage'=>$f['usage']?['input'=>5200,'cached_input'=>0,'output'=>40]:null],JSON_THROW_ON_ERROR)];
}

$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE portal_westy_ai_attempts(id INTEGER PRIMARY KEY,turn_id INT,sequence INT,tenant_id INT,client_id INT,scope_key TEXT,provider TEXT,
    model_name TEXT,catalog_version TEXT NOT NULL,ai_revision INT,credential_version INT,desktop_task_id TEXT,request_fingerprint TEXT,state TEXT,
    reserve_microusd INT,charged_microusd INT,created_at TEXT)');
$schema=['type'=>'object','properties'=>['reply'=>['type'=>'string']],'required'=>['reply'],'additionalProperties'=>false];
$operation=str_repeat('d',32);$usageOf=['input'=>100,'cached_input'=>0,'cache_write'=>0,'cache_write_1h'=>0,'output'=>10];
$f=&$GLOBALS['v2'];
$status=static fn():array=>safeharbor_tenant_ai_resolve(17,'status');
$staff=static fn():array=>ai_provider_complete('Synthetic system','Synthetic question',$schema);
/** One portal turn. $provider null uses the real streaming entry point, which is only safe here for a route
 * that does not stream (it then makes one ordinary call through the fixtures above). */
$portal=static function(?callable $provider=null,int $maxOutput=PORTAL_WESTY_AI_MAX_OUTPUT)use($pdo,$operation,&$deltas):array{
    $partial=['reply'=>'','sources'=>[],'tools'=>[]];$deltas=[];$noop=static function(...$args):void{};
    $output=static function(string $kind,array $data)use(&$deltas):void{if($kind==='delta')$deltas[]=$data['text'];};
    return portal_westy_ai_run($pdo,[],safeharbor_tenant_ai_resolve(17,'status'),[['role'=>'user','content'=>[['type'=>'text','text'=>'Synthetic question']]]],
        $operation,$partial,$noop,$output,$noop,$provider,null,null,null,$maxOutput);
};
$attempt=static function(array $selection,int $reserve)use($pdo):array{
    $pdo->beginTransaction();
    $id=portal_westy_ai_attempt($pdo,1,['tenant'=>17,'client'=>3,'key'=>str_repeat('a',64)],$selection,$reserve,null,str_repeat('f',64));
    $pdo->commit();
    return $pdo->query('SELECT * FROM portal_westy_ai_attempts WHERE id='.$id)->fetch();
};

// ── Version 1 is unchanged ──
v2_use('v1');
$v1=$status();
$v1Keys=array_keys($v1);sort($v1Keys);
check($v1Keys===['app','catalog','credential_version','effort','local_tenant_key','model','provider','revision','status','tenant_id','tenant_slug','version'],
    'a version 1 status answer has exactly the fields it always had');
check(safeharbor_tenant_ai_ready($v1) && ai_enabled() && portal_westy_ai_runnable($v1),'a version 1 selection is ready with no runner configured');
check(portal_westy_ai_display($v1)===['model'=>'GPT-6 Luna','effort'=>'Low'],'the portal names a version 1 model from the frozen catalog');
check(portal_westy_ai_bounds($v1)===['input'=>66048,'output'=>8000],'the portal bounds are unchanged for a frozen-catalog model');
check(westy_tenant_ai_reserve($v1,66048,8000,5)===61280 && portal_westy_ai_output_allowance($v1,61280)===8000
    && portal_westy_ai_output_allowance($v1,61279)===4000 && portal_westy_ai_output_allowance($v1,0)===null,'version 1 holds and allowances are the same numbers');
$tools=portal_westy_ai_tools($pdo,[],$v1,$reason,$referenceOnly);
check(array_column($tools,'name')===['list_computers'] && $reason==='adapter_unavailable' && $referenceOnly===false,'version 1 tool offer is unchanged');
$r=$staff();
check($r===['ok'=>true,'data'=>['reply'=>'Synthetic answer'],'usage'=>$usageOf,'cost_micro_usd'=>15,'provider'=>'openai','model'=>'gpt-6-luna',
    'ai_revision'=>$f['revision']],'a version 1 staff call returns the same result and receipt, with no auth field');
check(count($f['lab'])===1 && $f['lab'][0]['url']==='https://api.openai.com/v1/responses' && $f['runner']===[],'it went to the OpenAI Responses route');
$seen=null;
$r=$portal(static function(array $selection,string $system,array $messages,array $options)use(&$seen,$usageOf):array{
    $seen=[$selection,$options];return ['ok'=>true,'tool_calls'=>[],'usage'=>$usageOf];});
check($r['ok'] && $r['cost_micro_usd']===15 && array_keys($seen[1])===['max_output_tokens','max_input_tokens','tools']
    && $seen[1]['max_output_tokens']===8000 && $seen[1]['max_input_tokens']===66048 && !array_key_exists('auth',$seen[0]),
    'a version 1 portal round passes the same options and no runner settings');
$row=$attempt($v1+['api_key'=>'unused'],61280);
check($row['catalog_version']==='2026-10-04.1' && $row['provider']==='openai' && $row['model_name']==='gpt-6-luna','a version 1 attempt records its catalog as before');

// ── Version 2, API key: xAI ──
v2_use('xai');
$xai=$status();
check($xai['status']==='active' && $xai['version']===2 && $xai['provider']==='xai' && $xai['auth']==='api_key' && !isset($xai['api_key'])
    && !isset($xai['catalog']),'a version 2 xAI answer is accepted, with no key in a status answer');
check(ai_enabled() && portal_westy_ai_runnable($xai) && portal_westy_ai_display($xai)===['model'=>'Grok 4.7','effort'=>'High'],
    'the portal names the model with the label from the signed answer');
$public=westy_tenant_ai_public_status($xai);ksort($public);
check($public===['auth'=>'api_key','credential_version'=>1,'effort'=>'high','model'=>'grok-4-7','model_label'=>'Grok 4.7','provider'=>'xai',
    'revision'=>$f['revision'],'status'=>'active'],'the public status adds only the auth mode and the label');
$r=$staff();
check($r['ok'] && $r['data']===['reply'=>'Synthetic answer'] && $r['provider']==='xai' && $r['auth']==='api_key' && $r['cost_micro_usd']===260,
    'the xAI staff call succeeds and is priced from the rates in the signed answer');
check(count($f['lab'])===1 && $f['lab'][0]['url']==='https://api.x.ai/v1/responses' && $f['lab'][0]['auth_header']==='Authorization'
    && $f['lab'][0]['body']['model']==='grok-4-7' && $f['lab'][0]['body']['reasoning']['effort']==='high' && $f['runner']===[],
    'it was dispatched to the xAI Responses route');
$tools=portal_westy_ai_tools($pdo,[],$xai,$reason,$referenceOnly);
check(array_column($tools,'name')===['list_computers'] && $reason==='adapter_unavailable','a version 2 model with tools and images is offered tools and computer assistance');
$hold=westy_tenant_ai_reservation($xai,66048,8000,5);
check($hold['estimate']===true && $hold['estimate_reasons']===['xai_reasoning'] && $hold['micro_usd']===westy_tenant_ai_reserve($xai,66048,8000,5),
    'the portal hold for an xAI model is an estimate, and the amount reserved is that hold');
$seen=null;
$r=$portal(static function(array $selection,string $system,array $messages,array $options)use(&$seen,$usageOf):array{
    $seen=[$selection,$options];return ['ok'=>true,'tool_calls'=>[],'usage'=>$usageOf];});
check($r['ok'] && $r['cost_micro_usd']===260 && $seen[0]['provider']==='xai' && str_starts_with($seen[0]['api_key'],'xai-')
    && !array_key_exists('runner',$seen[1]) && array_column($seen[1]['tools'],'name')===['list_computers']
    && $seen[1]['tools'][0]['input_schema']===V2_TOOL_SCHEMA,'a portal round on xAI resolves its key, sends the tool schemas unchanged and prices the reply');
$row=$attempt($xai,$hold['micro_usd']);
check($row['catalog_version']==='answer-v2' && $row['provider']==='xai' && $row['model_name']==='grok-4-7','a version 2 attempt is recorded without a catalog');
v2_use('text_only');
check(portal_westy_ai_tools($pdo,[],$status(),$reason,$referenceOnly)===[] && $reason==='unsupported_model' && $referenceOnly===true
    && portal_westy_ai_display($status())===['model'=>'Synthetic model','effort'=>null],'a model without tools is offered none and has no effort to show');
v2_use('no_images');
$tools=portal_westy_ai_tools($pdo,[],$status(),$reason,$referenceOnly);
check(array_column($tools,'name')===['list_computers'] && $reason==='unsupported_model','a model without images gets tools but no computer assistance');

// ── Version 2, API key: Gemini (not streamed: one ordinary call, delivered in one piece) ──
v2_use('google');
$google=$status();
check(portal_westy_ai_bounds($google)===['input'=>32000,'output'=>4000] && portal_westy_ai_output_allowance($google,PHP_INT_MAX)===4000
    && portal_westy_ai_display($google)===['model'=>'Gemini 3 Pro','effort'=>'Low'],'the portal bounds are cut to a smaller model');
$r=$staff();
check($r['ok'] && $r['provider']==='google' && $r['auth']==='api_key' && is_int($r['cost_micro_usd']),'the Gemini staff call succeeds');
check(count($f['lab'])===1 && $f['lab'][0]['url']==='https://generativelanguage.googleapis.com/v1beta/models/gemini-3-pro:generateContent'
    && $f['lab'][0]['auth_header']==='x-goog-api-key' && $f['lab'][0]['body']['generationConfig']['maxOutputTokens']===4000,
    'it was dispatched to generateContent, with the output allowance cut to the model limit');
$f['lab']=[];
$r=$portal(null,4000);
check($r['ok'] && is_int($r['cost_micro_usd']) && count($f['lab'])===1 && str_ends_with($f['lab'][0]['url'],'gemini-3-pro:generateContent')
    && implode('',$deltas)===json_encode(['reply'=>'Synthetic answer']),'a portal round on Gemini runs as one ordinary call and delivers its text');

// ── Subscription with no runner configured: needs setup, never a fallback ──
v2_use('subscription');
$plan=$status();
check($plan['auth']==='subscription' && !isset($plan['runner']) && $plan['model_info']['rates']===null,'a subscription answer is accepted, with no connection reference in a status answer');
check(!safeharbor_tenant_ai_ready($plan) && !ai_enabled() && !portal_westy_ai_runnable($plan),'with no runner configured a subscription selection is not ready');
$r=$staff();
check($r['ok']===false && !isset($r['data']) && $r['usage']===null && $r['cost_micro_usd']===null && $r['auth']==='subscription'
    && $f['lab']===[] && $f['runner']===[],'the staff call fails with nothing sent to a lab, a house key or a runner');
$r=$portal();
check($r['ok']===false && $r['reason']==='needs_setup' && $r['usage']===null && $r['cost_micro_usd']===null && $deltas===[]
    && $f['lab']===[] && $f['runner']===[],'the portal round reports needs_setup with nothing sent');
foreach([['url'=>'https://runner.example/turn']+V2_RUNNER,['secret'=>'short']+V2_RUNNER,array_diff_key(V2_RUNNER,['app'=>1]),[]] as $bad){
    v2_use('subscription',$bad);
    $r=$portal();
    check(!ai_enabled() && !portal_westy_ai_runnable($status()) && $r['ok']===false && $r['reason']==='needs_setup' && $f['runner']===[] && $f['lab']===[],
        'a malformed runner setting is the same as none');
}

// ── Subscription with this host's runner configured ──
v2_use('subscription',V2_RUNNER);
$plan=$status();
check(safeharbor_tenant_ai_ready($plan) && ai_enabled() && portal_westy_ai_runnable($plan),'with a runner configured the subscription selection is ready');
check(westy_tenant_ai_reserve($plan,66048,8000,5)===0 && portal_westy_ai_output_allowance($plan,0)===8000,'a subscription holds nothing');
$r=$staff();
check($r['ok'] && $r['data']===['reply'=>'Synthetic answer'] && $r['auth']==='subscription' && $r['cost_micro_usd']===0
    && $r['usage']===['input'=>5200,'cached_input'=>0,'cache_write'=>0,'cache_write_1h'=>0,'output'=>40],'a subscription staff turn costs 0 and records its tokens');
check(count($f['runner'])===1 && $f['lab']===[] && $f['runner'][0]['config']===V2_RUNNER && $f['runner'][0]['request']['connection']===V2_CONNECTION
    && $f['runner'][0]['request']['provider']==='openai' && $f['runner'][0]['request']['model']==='gpt-6.2-sol',
    'the turn went to the runner with this host’s own settings and the connection reference, not to a lab');
check(!str_contains(json_encode($r),V2_CONNECTION) && !str_contains(json_encode($r),V2_RUNNER['secret'])
    && !str_contains(json_encode(westy_tenant_ai_public_status($plan)),V2_CONNECTION),'neither the connection reference nor the runner secret is in a result or a public status');
$f['runner']=[];
$r=$portal();
check($r['ok'] && $r['cost_micro_usd']===0 && $r['usage']['input']===5200 && count($f['runner'])===1 && $f['lab']===[]
    && $f['runner'][0]['config']===V2_RUNNER && array_column($f['runner'][0]['request']['tools'],'name')===['list_computers']
    && implode('',$deltas)===json_encode(['reply'=>'Synthetic answer']),'a portal round on a subscription goes to the runner and costs 0');
$sent=$f['runner'][0]['request']['tools'][0]['input_schema']['properties'];
check($sent['process_id']===['type'=>'string'] && $sent['steps']['items']===['type'=>'string'] && $sent['pattern']===['type'=>'string','maxLength'=>40]
    && !str_contains(json_encode($f['runner'][0]['request']['tools']),'a-f0-9'),'the runner is sent tool schemas without the pattern keyword, and a property named pattern is kept');
$f['usage']=false;
$r=$portal();
check($r['ok'] && $r['usage']===null && $r['cost_micro_usd']===null,'a subscription turn with no reported usage stays unknown, never invented');
$row=$attempt($plan,0);
check($row['catalog_version']==='answer-v2' && (int)$row['reserve_microusd']===0,'a subscription attempt is recorded with a zero hold');
v2_use('claude_plan',V2_RUNNER);
$r=$staff();
check($r['ok'] && count($f['runner'])===1 && $f['lab']===[] && $f['runner'][0]['request']['provider']==='anthropic','a Claude plan is sent to the runner, never to the Messages API');

// ── The auth mode is part of the selection; an id the portal cannot record is refused ──
v2_use('xai');$key=$status();
v2_use('subscription',V2_RUNNER);$f['revision']=$key['revision'];
$changed=['auth'=>'subscription']+$key;
check(!portal_westy_ai_same_selection($key,$changed) && portal_westy_ai_same_selection($key,$key)
    && portal_westy_ai_same_selection($v1,$v1),'a change between API key and subscription is a changed selection');
v2_use('long_id');
$long=$status();$refused=null;
try{portal_westy_ai_selection($long,[]);}catch(PortalWestyException $e){$refused=$e->reason;}
check($long['status']==='active' && $refused==='ai_unavailable' && !portal_westy_ai_runnable($long) && portal_westy_ai_display($long)===null,
    'a model id longer than the portal can record is unavailable in the portal');
$logged=(string)file_get_contents($log);
check(!str_contains($logged,V2_CONNECTION) && !str_contains($logged,V2_RUNNER['secret']) && !str_contains($logged,'synthetic'.'synthetic'),
    'no key, connection reference or runner secret was written to the log');
echo "tenant_ai_v2_test: $checks checks passed\n";
