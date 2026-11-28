<?php
/** Actual replay serializer; synthetic data only, no bootstrap, database or transport. */
declare(strict_types=1);
require_once __DIR__.'/../lib/portal_westy_runs.php';

$replayChecks=0;
$assertReplay=static function(bool $ok,string $message)use(&$replayChecks):void{
    $replayChecks++;if(!$ok)throw new RuntimeException($message);
};
$receipts=[
    ['state'=>'executed','action_id'=>str_repeat('a',32),'reason'=>'application_started_discover_window'],
    ['state'=>'executed','action_id'=>str_repeat('b',32),'reason'=>'observation_unavailable'],
    ['state'=>'executed','reason'=>'observation_unavailable','action_id'=>str_repeat('d',32),'action_reason'=>'text_not_confirmed'],
    ['state'=>'executed','observation'=>['observation_id'=>str_repeat('e',32),'available'=>true,'reason'=>null],
        'action_id'=>str_repeat('f',32),'action_reason'=>'text_mismatch'],
    ['state'=>'refused','action_id'=>null,'reason'=>'controller_surface'],
    ['state'=>'executed','action_id'=>str_repeat('1',32),'action_reason'=>'post_observation_unavailable',
        'observation_reason'=>'controller_surface','observation'=>['available'=>false,'reason'=>'controller_surface'],
        'recovery'=>'choose_another_window_or_launch_requested_url'],
    ['state'=>'unknown','action_id'=>str_repeat('c',32),'reason'=>'connection_unknown','retry_allowed'=>false],
];
foreach($receipts as $receipt)foreach([null,['elements'=>[['name'=>'PRIVATE_UIA']], 'browser_url'=>'PRIVATE_URL']] as $observation){
    $messages=[['role'=>'tool','call_id'=>'receipt','content'=>[
        ['type'=>'text','text'=>json_encode(['result'=>$receipt,'untrusted_observation'=>$observation],JSON_THROW_ON_ERROR)],
        ['type'=>'image','media_type'=>'image/png','data'=>'PRIVATE_PIXELS'],
    ]]];
    $wire=portal_westy_run_replay($messages);$restored=portal_westy_run_restore($wire);
    $saved=json_decode($restored[0]['content'][0]['text'],true);
    $assertReplay(($saved['result']??null)===$receipt,'replay retains the exact durable action receipt: '.$receipt['state']);
    $assertReplay(!str_contains($wire,'PRIVATE_')&&!array_key_exists('untrusted_observation',$saved),'replay removes transient evidence, including a null envelope');
    $assertReplay(($saved['observation_status']??null)==='expired'&&is_string($saved['guidance']??null),'replay asks for fresh evidence without changing action state');
    $assertReplay(portal_westy_run_replay($restored)===$wire,'replay redaction is stable across repeated waits');
}
foreach(['{"untrusted_observation":"PRIVATE_UIA"}', '{"result":{},"untrusted_observation":"PRIVATE_UIA",',
    '{"result":"PRIVATE_UIA","untrusted_observation":null}'] as $invalid){
    $wire=portal_westy_run_replay([['role'=>'tool','content'=>[['type'=>'text','text'=>$invalid]]]]);
    $assertReplay(!str_contains($wire,'PRIVATE_')&&str_contains($wire,'expired'),'malformed observation envelope cannot retain private contents');
}
$ordinary=[['role'=>'tool','call_id'=>'plain','content'=>[['type'=>'text','text'=>'{"state":"completed","stdout":"synthetic output"}']]]];
$assertReplay(portal_westy_run_restore(portal_westy_run_replay($ordinary))===$ordinary,'ordinary shell receipt remains unchanged');
$provider=[['role'=>'provider','output'=>[(object)['type'=>'tool_use','input'=>(object)[]]]]];
$restored=portal_westy_run_restore(portal_westy_run_replay($provider));
$assertReplay(is_object($restored[0]['output'][0]->input),'provider empty argument objects retain their JSON type');

// ── What a waiting run stores for a computer-tool call, on every route ──
// Each continuation below is the one the shared SDK's own parser makes from a synthetic lab or runner reply, so
// its shape is the route's real one: OpenAI and xAI `function_call`, Anthropic `tool_use`, the subscription
// runner `tool_call`, and a Gemini `functionCall` part with and without an id from Gemini.
(static function()use($assertReplay):void{
    $secret='PRIVATE_TYPED_PASSWORD';$target='bt-0a1b2c3d-0a1b-0a1b-0a1b-0a1b2c3d4e5f';
    $window=['pid'=>4120,'window_id'=>77];$typed=$window+['target_id'=>$target,'text'=>$secret,'submit'=>true];
    $command=['command'=>'Get-Process','note'=>'KEPT_ARGUMENT'];
    $tools=[];
    foreach(['exec_command','cua_window_state','cua_type_text'] as $name)
        $tools[]=['name'=>$name,'description'=>'Synthetic tool','input_schema'=>['type'=>'object','properties'=>new stdClass()]];
    $info=static fn(array $over=[]):array=>$over+['label'=>'Synthetic model','efforts'=>['low'],'default_effort'=>'low','max_input_tokens'=>200000,
        'max_output_tokens'=>16000,'capabilities'=>['text','structured','tools','image'],
        'rates'=>['input'=>2000000,'cached_input'=>500000,'cache_write'=>0,'cache_write_1h'=>0,'output'=>6000000],'rates_basis'=>'provider'];
    $active=['status'=>'active','revision'=>4,'credential_version'=>1];
    $routes=[
        // Version 1: the frozen catalog, an API key, no `auth` field.
        'openai'=>[$active+['api_key'=>'sk-'.str_repeat('synthetic',4)]+westy_tenant_ai_selection('openai','gpt-6-luna','low'),true],
        'anthropic'=>[$active+['api_key'=>'sk-ant-api'.str_repeat('synthetic',4)]+westy_tenant_ai_selection('anthropic','claude-sonnet-5-5','low'),true],
        'xai'=>[$active+['api_key'=>'xai-'.str_repeat('synthetic',4)]+westy_tenant_ai_selection_v2('xai','api_key','grok-4-7','low',$info()),true],
        'runner'=>[$active+['runner'=>['connection'=>'c_'.str_repeat('s',43)]]
            +westy_tenant_ai_selection_v2('openai','subscription','gpt-6.2-sol','low',$info(['rates'=>null,'rates_basis'=>'subscription'])),true],
        'gemini'=>[$active+['api_key'=>'AIza'.str_repeat('Synthetic',4)]+westy_tenant_ai_selection_v2('google','api_key','gemini-3-pro','low',$info()),true],
        'gemini without ids'=>[$active+['api_key'=>'AIza'.str_repeat('Synthetic',4)]+westy_tenant_ai_selection_v2('google','api_key','gemini-2.5-pro','low',$info()),false],
    ];
    /** One model round that asks for one tool, through the SDK's real request builder and reply parser. */
    $ask=static function(array $selection,array &$messages,string $name,array $arguments,?string $id)use($tools,$assertReplay):string{
        $wire=westy_tenant_ai_route($selection)['wire'];
        $reply=match($wire){
            'responses'=>['model'=>$selection['model'],'status'=>'completed','output'=>[
                    ['type'=>'reasoning','id'=>'rs_'.$id,'encrypted_content'=>'OPAQUE_REASONING','summary'=>[]],
                    ['type'=>'function_call','id'=>'fc_'.$id,'call_id'=>$id,'name'=>$name,'arguments'=>json_encode((object)$arguments,JSON_THROW_ON_ERROR)]],
                'usage'=>['input_tokens'=>100,'output_tokens'=>10,'total_tokens'=>110,'input_tokens_details'=>['cached_tokens'=>0,'cache_write_tokens'=>0]]],
            'messages'=>['model'=>$selection['model'],'stop_reason'=>'tool_use','content'=>[
                    ['type'=>'thinking','thinking'=>'','signature'=>'OPAQUE_SIGNATURE'],
                    ['type'=>'tool_use','id'=>$id,'name'=>$name,'input'=>(object)$arguments]],
                'usage'=>['input_tokens'=>100,'output_tokens'=>10]],
            'gemini'=>['modelVersion'=>$selection['model'],'candidates'=>[['finishReason'=>'STOP','content'=>['role'=>'model','parts'=>[
                    ['functionCall'=>($id===null?[]:['id'=>$id])+['name'=>$name,'args'=>(object)$arguments],'thoughtSignature'=>'T1BBUVVFX1NJR05BVFVSRQ==']]]]],
                'usageMetadata'=>['promptTokenCount'=>100,'candidatesTokenCount'=>10,'totalTokenCount'=>110]],
            'runner'=>['ok'=>true,'model'=>$selection['model'],'text'=>'','tool_calls'=>[['id'=>$id,'name'=>$name,'arguments'=>(object)$arguments]],
                'usage'=>['input'=>100,'cached_input'=>0,'output'=>10]],
        };
        $result=westy_tenant_ai_complete($selection,'Synthetic system',$messages,['tools'=>$tools],
            static fn():array=>['status'=>200,'body'=>json_encode($reply,JSON_THROW_ON_ERROR)]);
        $assertReplay(($result['ok']??false)===true&&($result['tool_calls'][0]['arguments']??null)==$arguments&&is_array($result['continuation']??null),
            'the SDK accepts the synthetic reply and returns its continuation: '.$wire.' '.$name);
        $messages[]=$result['continuation'];
        return $result['tool_calls'][0]['id'];
    };
    $receipt=static fn(string $id,array $data):array=>['role'=>'tool','call_id'=>$id,'content'=>[['type'=>'text','text'=>json_encode($data,JSON_THROW_ON_ERROR)]]];
    /** The arguments of the one call a stored provider record holds, whatever its route. */
    $stored=static function(array $record):array{
        foreach($record['output'] as $item){
            $item=json_decode(json_encode($item,JSON_THROW_ON_ERROR),true,32,JSON_THROW_ON_ERROR);
            if(isset($item['functionCall']))return $item['functionCall']['args'];
            if(($item['type']??null)==='function_call')return json_decode($item['arguments'],true,32,JSON_THROW_ON_ERROR);
            if(($item['type']??null)==='tool_use')return $item['input'];
            if(($item['type']??null)==='tool_call')return $item['arguments'];
        }
        throw new RuntimeException('No call in the stored record');
    };
    // SHA-256 of what the serializer stored for these same conversations before it knew the runner and Gemini
    // shapes (computed with the function as it is on main): the `function_call` and `tool_use` output is unchanged.
    $unchanged=['openai'=>'fd3b3335882d0a10850fa5bbef615fc3e9e893c1c922ab5ced11ed82e6dbc142',
        'anthropic'=>'e8b152a76e6368fd599746d13d1beb307676e4a1aad1af18e4d9affe3f389ef9',
        'xai'=>'8fbfca39ca465d74c566efbe25abbe4cabe7f2292dc94206052746ceb9c4f6fc'];
    $log=tempnam(sys_get_temp_dir(),'safeharbor-replay-log-');$oldLog=ini_get('error_log');ini_set('error_log',$log);
    try{
        foreach($routes as $route=>[$selection,$ids]){
            $messages=[['role'=>'user','content'=>[['type'=>'text','text'=>'Sign in to the synthetic application.']]]];
            // A call that is not a computer tool, an observation, then typed text.
            $ran=$ask($selection,$messages,'exec_command',$command,$ids?'call_run':null);
            $messages[]=$receipt($ran,['untrusted_result'=>['state'=>'completed','exit_code'=>0]]);
            if($ids){
                $seen=$ask($selection,$messages,'cua_window_state',$window,'call_see');
                $messages[]=$receipt($seen,['result'=>['state'=>'executed','action_id'=>str_repeat('a',32)],
                    'untrusted_observation'=>['elements'=>[['name'=>'SCREEN_PASSWORD_FIELD']]]]);
            }
            $safe=$messages;
            $typedId=$ask($selection,$messages,'cua_type_text',$typed,$ids?'call_type':null);
            $messages[]=$receipt($typedId,['result'=>['state'=>'executed','action_id'=>str_repeat('b',32)],'untrusted_observation'=>null]);
            $assertReplay(str_contains(json_encode($messages,JSON_THROW_ON_ERROR),$secret),'the live conversation holds the typed text: '.$route);
            if(!$ids){
                // Gemini sent no id, so the SDK derived the call's id from its arguments: they cannot be removed
                // and still match the stored result. The continuation is not saved at all.
                $refused=null;
                try{portal_westy_run_replay($messages);}catch(PortalWestyException $error){$refused=$error->reason;}
                $assertReplay($refused==='run_unavailable','a Gemini computer-tool call with no id is never stored: the wait is refused');
                $logged=(string)file_get_contents($log);
                $assertReplay(str_contains($logged,'"why":"gemini_call_without_id"')&&!str_contains($logged,$secret)&&!str_contains($logged,'KEPT_ARGUMENT'),
                    'the refusal is named in the log without any content');
                // A call that is not a computer tool keeps its arguments, so it is stored and continues as before.
                $wire=portal_westy_run_replay($safe);$restored=portal_westy_run_restore($wire);
                $assertReplay($stored($restored[1])===$command&&str_starts_with($ran,'call_')&&$restored[2]['call_id']===$ran,
                    'a Gemini call with no id that is not a computer tool is stored unchanged');
                $body=json_encode(westy_tenant_ai_body($selection,'Synthetic system',$restored,['tools'=>$tools]),JSON_THROW_ON_ERROR);
                $assertReplay(str_contains($body,'KEPT_ARGUMENT')&&str_contains($body,'functionResponse'),'and its stored result still finds its call');
                continue;
            }
            $wire=portal_westy_run_replay($messages);$restored=portal_westy_run_restore($wire);
            $assertReplay(!str_contains($wire,$secret)&&!str_contains($wire,'submit'),'typed text is absent from what a waiting run stores: '.$route);
            $assertReplay($stored($restored[5])===$window+['target_id'=>$target],'the stored call keeps only the window and tab it addressed: '.$route);
            $assertReplay(json_encode($restored[1],JSON_THROW_ON_ERROR)===json_encode($messages[1],JSON_THROW_ON_ERROR)&&$stored($restored[1])===$command,
                'a call that is not a computer tool keeps its arguments: '.$route);
            $screen=json_decode($restored[4]['content'][0]['text'],true);
            $assertReplay(($screen['observation_status']??null)==='summarized'&&str_contains((string)($screen['last_screen']??''),'SCREEN_PASSWORD_FIELD'),
                'the newest screen reading is kept as a summary: '.$route);
            $assertReplay(portal_westy_run_replay($restored)===$wire,'the stored continuation is stable across repeated waits: '.$route);
            // The stored continuation still makes a request: every tool result finds its call, with its id.
            $body=json_encode(westy_tenant_ai_body($selection,'Synthetic system',$restored,['tools'=>$tools]),JSON_THROW_ON_ERROR);
            $assertReplay(!str_contains($body,$secret)&&str_contains($body,'call_type')&&str_contains($body,'KEPT_ARGUMENT')&&str_contains($body,$target),
                'the continued request has each call and its result, without the typed text: '.$route);
            if(isset($unchanged[$route]))$assertReplay(hash('sha256',$wire)===$unchanged[$route],'the stored bytes are what they were before this change: '.$route);
            if($route==='openai')$assertReplay(str_contains($wire,'{"type":"function_call","id":"fc_call_type","call_id":"call_type","name":"cua_type_text","arguments":"{\"pid\":4120,\"window_id\":77,\"target_id\":\"'.$target.'\"}"}')
                &&str_contains($wire,'OPAQUE_REASONING'),'an OpenAI call is stored in its own shape, beside its reasoning record');
            if($route==='anthropic')$assertReplay(str_contains($wire,'{"type":"tool_use","id":"call_type","name":"cua_type_text","input":{"pid":4120,"window_id":77,"target_id":"'.$target.'"}}')
                &&str_contains($wire,'OPAQUE_SIGNATURE'),'an Anthropic call is stored in its own shape, beside its thinking record');
            if($route==='runner')$assertReplay(str_contains($wire,'{"type":"tool_call","id":"call_type","name":"cua_type_text","arguments":{"pid":4120,"window_id":77,"target_id":"'.$target.'"}}'),
                'a runner call keeps its shape, with its arguments still an object');
            if($route==='gemini'){
                $part=json_decode(json_encode($restored[5]['output'][0],JSON_THROW_ON_ERROR),true);$before=$messages[5]['output'][0];
                $before=json_decode(json_encode($before,JSON_THROW_ON_ERROR),true);
                $assertReplay(array_keys($part)===array_keys($before)&&$part['thoughtSignature']===$before['thoughtSignature']
                    &&array_diff_key($part['functionCall'],['args'=>1])===array_diff_key($before['functionCall'],['args'=>1])
                    &&array_keys($part['functionCall'])===['id','name','args'],
                    'only the arguments of a Gemini call change: its id, name and thought signature are untouched');
                // Whether Gemini accepts a call whose arguments were removed is not proven here. If it refuses,
                // the continued round fails like any other refused request: no reply, nothing retried.
                $failed=westy_tenant_ai_complete($selection,'Synthetic system',$restored,['tools'=>$tools],
                    static fn():array=>['status'=>400,'body'=>'{"error":{"code":400,"status":"INVALID_ARGUMENT","message":"SYNTHETIC_REFUSAL"}}']);
                $assertReplay($failed['ok']===false&&$failed['reason']==='provider_unavailable'&&$failed['usage']===null
                    &&!str_contains(json_encode($failed),'SYNTHETIC_REFUSAL'),'a continued Gemini round the lab refuses fails cleanly');
            }
        }
        // A computer-tool call in a shape no route makes is refused rather than stored with its arguments.
        $refused=null;
        try{portal_westy_run_replay([['role'=>'provider','output'=>[['type'=>'custom_tool_call','call_id'=>'x','name'=>'cua_type_text','input'=>$secret]]]]);}
        catch(PortalWestyException $error){$refused=$error->reason;}
        $assertReplay($refused==='run_unavailable'&&!str_contains((string)file_get_contents($log),$secret),'a computer-tool call in an unknown shape is never stored');
    }finally{ini_set('error_log',(string)$oldLog);unlink($log);}
})();
echo "PASS replay: $replayChecks assertions\n";
