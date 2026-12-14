<?php
declare(strict_types=1);
require_once __DIR__.'/portal_auth.php';
require_once __DIR__.'/portal_westy.php';
require_once __DIR__.'/portal_westy_desktop.php';
require_once __DIR__.'/portal_desktop_remembered.php';

/** Temporary handoff/continuation authority only; no private chat or legacy rows. */
function portal_desktop_prune(PDO $pdo):array
{
    $handoffs=$pdo->exec('DELETE FROM portal_desktop_handoffs WHERE expires_at<=UTC_TIMESTAMP() ORDER BY expires_at LIMIT 100');
    $bindings=$pdo->exec('DELETE FROM portal_desktop_bindings WHERE expires_at<=UTC_TIMESTAMP() ORDER BY expires_at LIMIT 100');
    $counts=['handoffs'=>$handoffs,'bindings'=>$bindings];
    try{return $counts+portal_desktop_remembered_prune($pdo);}
    catch(Throwable){
        portal_desktop_remembered_log('refused','cleanup_unavailable',0,0);
        return $counts;
    }
}

function portal_desktop_origin():string
{return portal_desktop_id($_SESSION['desktop_companion_session']??null)?'companion':'portal';}

/** Server-only provenance from an explicitly approved, consumed handoff. The
 * companion marker alone can also be set by an ordinary browser and proves nothing. */
function portal_desktop_renewal_proof(array $identity):?array
{
    $proof=$_SESSION['desktop_renewal']??null;
    if(!is_array($proof)||($proof['version']??null)!==1||!is_array($proof['identity']??null)
        ||!is_string($proof['session_hash']??null)||!hash_equals(hash('sha256',session_id()),$proof['session_hash'])
        ||!portal_desktop_id($proof['pairing_id']??null)||($proof['pairing_id']!==($_SESSION['desktop_companion_session']??null)))return null;
    $original=$proof['identity'];$issued=$original['issued_at']??null;$expires=$original['expires_at']??null;
    if(!is_int($issued)||!is_int($expires)||$issued<=0||$issued>time()||$expires<=time()||$expires-$issued>PORTAL_SESSION_MAX_SECONDS+PORTAL_DESKTOP_AUTHORITY_SECONDS
        ||!is_int($identity['expires_at']??null)||$identity['expires_at']<=$issued||$identity['expires_at']>$expires
        ||array_replace($identity,['expires_at'=>$expires])!==$original)return null;
    return $proof;
}

/** In-flight work may observe a renewed lease, but every identity field other
 * than that lease must still match the same original approved server identity. */
function portal_desktop_capture_context(array $context):array
{
    $context['desktop_renewal_proof']=portal_desktop_renewal_proof($context['identity']);
    $context['desktop_companion_pair']=$_SESSION['desktop_companion_session']??null;
    return $context;
}

/** A presentation default requires the actual owned pair and current device list. */
function portal_desktop_default_device(PDO $pdo,array $context,array $devices,?callable $transport=null):array
{
    $pair=$context['desktop_companion_pair']??null;
    $result=['default_device_reference'=>null,'local_device_state'=>$pair===null?'not_companion':'unavailable'];
    if($pair===null||!portal_desktop_id($pair))return $result;
    try {
        portal_desktop_binding($pdo,$context,$pair);
        $state=portal_desktop_request($context,'state',['session_id'=>$pair],$transport);
        if(($state['session_id']??null)!==$pair||!is_int($state['expires_at']??null))return $result;
        if($state['expires_at']<=time()||($state['state']??null)==='expired'){
            $result['local_device_state']='expired';return $result;
        }
        $reference=$state['device_reference']??null;
        if(!is_string($reference)||preg_match('/\A[1-9][0-9]{0,9}:[a-f0-9]{64}\z/D',$reference)!==1
            ||!in_array($state['state']??null,['paired','active','stopped'],true)||!is_bool($state['connected']??null))return $result;
        $matches=array_values(array_filter($devices,static fn(array $device):bool=>($device['reference']??null)===$reference));
        if(count($matches)!==1)return $result;
        if(!$state['connected']||($matches[0]['connection']??null)!=='reporting'){
            $result['local_device_state']='offline';return $result;
        }
        return ['default_device_reference'=>$reference,'local_device_state'=>'ready'];
    } catch(PortalDesktopException|PortalDevicesException|PortalWestyException) {
        return $result;
    }
}
function portal_desktop_same_context(array $before,array $after):bool
{
    $proof=$before['desktop_renewal_proof']??null;
    if(!is_array($proof))return $before['identity']===$after['identity'];
    return is_array($proof)&&portal_desktop_renewal_proof($after['identity'])===$proof
        &&portal_desktop_renewal_proof($before['identity'])===$proof
        &&$after['identity']['expires_at']>time()&&$after['identity']['expires_at']>=$before['identity']['expires_at'];
}

function portal_desktop_renew(PDO $pdo,array $context,?callable $transport=null):array
{
    $identity=$context['identity'];$proof=portal_desktop_renewal_proof($identity);
    if($proof===null||$identity['expires_at']<=time())throw new PortalDesktopException('renewal_unavailable',403);
    $fresh=portal_authenticated_context($pdo);
    if($fresh===null||!portal_desktop_same_context($context,$fresh))throw new PortalDesktopException('sign_in',401);
    $binding=portal_desktop_binding($pdo,$context,$proof['pairing_id']);
    $original=$proof['identity'];
    $authorityKey=hash('sha256',json_encode($proof,JSON_THROW_ON_ERROR));
    if(($_SESSION['desktop_renewal_registered']??null)===$authorityKey
        &&($identity['expires_at']>time()+600||$identity['expires_at']===$original['expires_at']))
        return ['renewed'=>false,'expires_at'=>$identity['expires_at']];
    $state=portal_desktop_request($context,'renew',['session_id'=>$proof['pairing_id'],'issued_at'=>$original['issued_at'],
        'authority_expires_at'=>$original['expires_at'],'authority_key'=>$authorityKey],$transport);
    if(!portal_devices_keys($state,['version','session_id','expires_at','authority_expires_at','server_unix'])
        ||$state['version']!==1||$state['session_id']!==$proof['pairing_id']||$state['authority_expires_at']!==$original['expires_at']
        ||!is_int($state['server_unix'])||abs(time()-$state['server_unix'])>30||!is_int($state['expires_at'])
        ||$state['expires_at']<=time()||$state['expires_at']>$state['server_unix']+1800||$state['expires_at']>$original['expires_at'])
        throw new PortalDesktopException('invalid_response');
    // A slow reply cannot revive an expired PHP identity or a changed pairing.
    $fresh=portal_authenticated_context($pdo);
    if($identity['expires_at']<=time()||($_SESSION[PORTAL_SESSION_KEY]??null)!==$identity
        ||portal_desktop_renewal_proof($identity)!==$proof||$fresh===null||!portal_desktop_same_context($context,$fresh))throw new PortalDesktopException('sign_in',401);
    $q=$pdo->prepare('UPDATE portal_desktop_bindings SET expires_at=? WHERE session_id=? AND scope_key=? AND expires_at>UTC_TIMESTAMP()');
    $q->execute([gmdate('Y-m-d H:i:s',$state['expires_at']),$binding['session_id'],$binding['scope_key']]);
    if($q->rowCount()!==1&&strtotime(portal_desktop_binding($pdo,$context,$proof['pairing_id'])['expires_at'].' UTC')!==$state['expires_at'])throw new PortalDesktopException('desktop_unavailable');
    $_SESSION[PORTAL_SESSION_KEY]['expires_at']=$state['expires_at'];
    $_SESSION['desktop_renewal_registered']=$authorityKey;
    return ['renewed'=>true,'expires_at'=>$state['expires_at']];
}
function portal_desktop_context(PDO $pdo,array $context,string $conversation,?string $operation=null):array
{
    unset($context['desktop']);
    if($operation!==null&&!portal_desktop_id($operation))throw new PortalDesktopException('invalid_request',400);
    $scope=portal_westy_scope($pdo,$context);
    $q=$pdo->prepare('SELECT session_id,task_id,conversation_id,operation_key,origin_channel FROM portal_desktop_bindings WHERE tenant_id=? AND client_id=? AND scope_key=? AND conversation_id=? AND origin_channel=? AND origin_session_hash=? AND expires_at>UTC_TIMESTAMP() AND task_id IS NOT NULL'.($operation===null?'':' AND operation_key=?').' LIMIT 2');
    $parameters=[$scope['tenant'],$scope['client'],$scope['key'],$conversation,portal_desktop_origin(),hash('sha256',session_id())];
    if($operation!==null)$parameters[]=$operation;
    $q->execute($parameters);$tasks=$q->fetchAll(PDO::FETCH_ASSOC);
    // Multiple matches are ambiguous; never choose a computer arbitrarily.
    if(count($tasks)>1)throw new PortalDesktopException('desktop_unavailable',409);
    if(count($tasks)===1)$context['desktop']=$tasks[0];
    return $context;
}
function portal_desktop_bind(PDO $pdo,array $context,string $pair,?callable $transport=null,?bool &$bound=null):array
{
    if(!portal_desktop_id($pair))throw new PortalDesktopException('invalid_request',400);
    $state=portal_desktop_request($context,'bind',['session_id'=>$pair],$transport,$bound);
    $scope=portal_westy_scope($pdo,$context);
    if(($state['session_id']??null)!==$pair||!is_int($state['expires_at']??null))throw new PortalDesktopException('invalid_response');
    $q=$pdo->prepare('SELECT scope_key FROM portal_desktop_bindings WHERE session_id=?');$q->execute([$pair]);$existing=$q->fetchColumn();
    if($existing!==false&&$existing!==$scope['key'])throw new PortalDesktopException('pairing_used',403);
    if($existing===false)$pdo->prepare('INSERT INTO portal_desktop_bindings(session_id,tenant_id,client_id,subject,scope_key,expires_at) VALUES(?,?,?,?,?,?)')
        ->execute([$pair,$scope['tenant'],$scope['client'],$context['identity']['subject'],$scope['key'],gmdate('Y-m-d H:i:s',$state['expires_at'])]);
    return $state;
}
/** A new native pair may retain this browser's already verified original
 * handoff authority, never a later deadline or another actor's provenance. */
function portal_desktop_attach(PDO $pdo,array $context,string $pair,?callable $bind=null):array
{
    $proof=portal_desktop_renewal_proof($context['identity']);
    $state=($bind??'portal_desktop_bind')($pdo,$context,$pair);
    $_SESSION['desktop_companion_session']=$pair;
    if($proof!==null&&$proof['pairing_id']!==$pair){
        $proof['pairing_id']=$pair;$_SESSION['desktop_renewal']=$proof;
        unset($_SESSION['desktop_renewal_registered'],$_SESSION['desktop_handoff_completed']);
    }
    if(portal_desktop_renewal_proof($context['identity'])===null)unset($_SESSION['desktop_renewal'],$_SESSION['desktop_renewal_registered']);
    $record=$_SESSION['desktop_remembered']['id']??null;
    if(is_int($record)){
        try{
            $person=portal_desktop_remembered_person($context);
            if($person!==null){
                $pdo->prepare('UPDATE portal_desktop_remembered SET last_pairing_id=? WHERE id=? AND '
                    .PORTAL_DESKTOP_REMEMBERED_PERSON_SQL." AND state='active' AND expires_at>UTC_TIMESTAMP()")
                    ->execute([$pair,$record,...$person]);
            }
        }catch(Throwable){
            portal_desktop_remembered_log('refused','pairing_write_failed',0,0);
        }
    }
    return $state;
}
/** Signing out of a Companion window ends its computer connection too, while this session can still name the pairing.
 * Sent once and never fatal: the person is signed out either way, and only the session ending now could renew the lease. */
function portal_desktop_sign_out(?callable $transport=null):bool
{
    try{
        $pair=$_SESSION['desktop_companion_session']??null;$identity=portal_local_identity();
        if(!portal_desktop_id($pair)||$identity===null)return false;
        // Milepost rechecks the person itself, so a slow issuer feed cannot hold up signing out.
        $state=portal_desktop_request(['identity'=>$identity],'sign_out',['session_id'=>$pair],$transport);
        return in_array($state['state']??null,['revoked','expired'],true);
    }catch(Throwable $error){
        error_log('[safeharbor-portal] companion_sign_out_unconfirmed reason='.($error instanceof PortalDesktopException?$error->reason:$error::class));
        return false;
    }
}
function portal_desktop_list(PDO $pdo,array $context):array
{
    $scope=portal_westy_scope($pdo,$context);
    $q=$pdo->prepare('SELECT session_id FROM portal_desktop_bindings WHERE tenant_id=? AND client_id=? AND scope_key=? AND expires_at>UTC_TIMESTAMP() ORDER BY expires_at DESC LIMIT 10');
    $q->execute([$scope['tenant'],$scope['client'],$scope['key']]);$items=[];
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id){
        try{$items[]=portal_desktop_request($context,'state',['session_id'=>$id]);}catch(PortalDesktopException){}
    }
    return ['items'=>$items,'renewal_available'=>portal_desktop_renewal_proof($context['identity'])!==null];
}
function portal_desktop_binding(PDO $pdo,array $context,string $id):array
{
    if(!portal_desktop_id($id))throw new PortalDesktopException('invalid_request',400);
    $scope=portal_westy_scope($pdo,$context);
    $q=$pdo->prepare('SELECT * FROM portal_desktop_bindings WHERE session_id=? AND tenant_id=? AND client_id=? AND scope_key=? AND expires_at>UTC_TIMESTAMP()');
    $q->execute([$id,$scope['tenant'],$scope['client'],$scope['key']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new PortalDesktopException('desktop_unavailable');return $row;
}
function portal_desktop_start(PDO $pdo,array $context,array $input):array
{
    if(!portal_devices_keys($input,['session_id','conversation_id','operation_key','request_key','allowed_origins'])
        ||!portal_desktop_id($input['operation_key'])||!portal_desktop_id($input['conversation_id'])||!portal_desktop_id($input['request_key']))throw new PortalDesktopException('invalid_request',400);
    $binding=portal_desktop_binding($pdo,$context,(string)$input['session_id']);
    $scope=portal_westy_scope($pdo,$context);$account=portal_westy_account($pdo,$scope);
    portal_westy_require_conversation($account,$input['conversation_id']);
    $operation=$input['operation_key'];unset($input['operation_key']);
    $latest=$pdo->prepare("SELECT input_text FROM portal_westy_turns WHERE scope_key=? AND conversation_key=? AND operation_key=? AND state='complete' AND input_text IS NOT NULL AND expires_at>UTC_TIMESTAMP()");
    $latest->execute([$scope['key'],$input['conversation_id'],$operation]);$intent=$latest->fetchColumn();
    if(!is_string($intent)||trim($intent)==='')throw new PortalDesktopException('conversation_required',409);
    $origin=portal_desktop_origin();
    if($origin==='companion'&&$_SESSION['desktop_companion_session']!==$binding['session_id'])throw new PortalDesktopException('desktop_unavailable');
    $state=portal_desktop_request($context,'start',$input+['intent'=>$intent,'display_name'=>$context['identity']['display_name'],'origin_channel'=>$origin]);
    if(!portal_desktop_id($state['task_id']??null)||($state['conversation_id']??null)!==$input['conversation_id'])throw new PortalDesktopException('invalid_response');
    $pdo->prepare('UPDATE portal_desktop_bindings SET task_id=?,conversation_id=?,operation_key=?,origin_channel=?,origin_session_hash=? WHERE session_id=? AND scope_key=?')
        ->execute([$state['task_id'],$input['conversation_id'],$operation,$origin,hash('sha256',session_id()),$binding['session_id'],$scope['key']]);
    return $state;
}
function portal_desktop_handoff_create(PDO $pdo,string $pair):string
{
    if(!portal_desktop_id($pair))throw new PortalDesktopException('invalid_request',400);
    portal_session_start();$hash=hash('sha256',session_id());
    $q=$pdo->prepare('SELECT * FROM portal_desktop_handoffs WHERE pairing_id=?');$q->execute([$pair]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if($row){
        if(!hash_equals($row['browser_session_hash'],$hash)||strtotime($row['expires_at'].' UTC')<=time())throw new PortalDesktopException('pairing_used');
        return $row['handoff_id'];
    }
    // Bound unauthenticated session allocation. Pairing id itself is not native authority.
    $q=$pdo->prepare('SELECT COUNT(*) FROM portal_desktop_handoffs WHERE browser_session_hash=? AND created_at>UTC_TIMESTAMP()-INTERVAL 1 HOUR');
    $q->execute([$hash]);if((int)$q->fetchColumn()>=3)throw new PortalDesktopException('pairing_limit',429);
    $id=bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO portal_desktop_handoffs(handoff_id,pairing_id,browser_session_hash,state,created_at,expires_at) VALUES(?,?,?,'pending',UTC_TIMESTAMP(),?)")
        ->execute([$id,$pair,$hash,gmdate('Y-m-d H:i:s',time()+300)]);
    return $id;
}
function portal_desktop_handoff_remaining(PDO $pdo,string $handoff):int
{
    $q=$pdo->prepare("SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),expires_at) FROM portal_desktop_handoffs
        WHERE handoff_id=? AND browser_session_hash=? AND state IN ('pending','approved')");
    $q->execute([$handoff,hash('sha256',session_id())]);
    return max(0,(int)$q->fetchColumn());
}
/** Only the selected client's explicit access can match a provider staff preview. */
function portal_desktop_preview_access(array $identity):array
{
    $access=$identity['customer_access']['access'];
    return ['reference'=>$access['reference'],'generation'=>$access['generation'],'client_id'=>$identity['client_id']];
}

function portal_desktop_handoff_approve(PDO $pdo,array $context,string $id,bool $webOnly=false,bool $remember=false,bool $explicit=false):void
{
    if(!portal_desktop_id($id))throw new PortalDesktopException('invalid_request',400);
    $q=$pdo->prepare("SELECT * FROM portal_desktop_handoffs WHERE handoff_id=? AND state='pending' AND expires_at>UTC_TIMESTAMP()");$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new PortalDesktopException('pairing_used');
    $state=portal_desktop_bind($pdo,$context,$row['pairing_id']);
    $identity=$context['identity'];
    $staff=array_key_exists('customer_access',$identity);
    $now=time();
    $envelope=portal_desktop_handoff_envelope($identity,$now,$webOnly);
    $seat=$state['seat']??null;
    $preview=$_SESSION['desktop_remember_preview']??null;
    if(($preview['handoff']??null)===$id)unset($_SESSION['desktop_remember_preview']);
    if($remember&&is_string($seat)&&portal_desktop_remembered_eligible($identity,$webOnly,$seat,$explicit)
        &&((!$staff&&$preview===null)||(($preview['handoff']??null)===$id&&($preview['seat_hash']??null)===hash('sha256',$seat)
            &&(!$staff||($preview['access']??null)===portal_desktop_preview_access($identity))))
        &&portal_desktop_remembered_enabled($pdo)){
        $envelope['remember']=true;$envelope['seat']=$seat;
        if($staff)$envelope['saved_expires_at']=$now+min(portal_desktop_remembered_limits(true));
        $envelope['device_name']=is_string($state['device_name']??null)?utf8_clean($state['device_name']):($preview['name']??'');
    }
    $pdo->prepare("UPDATE portal_desktop_handoffs SET state='approved',identity_json=? WHERE handoff_id=? AND state='pending' AND expires_at>UTC_TIMESTAMP()")
        ->execute([json_encode($envelope,JSON_THROW_ON_ERROR),$id]);
}
function portal_desktop_handoff_envelope(array $original,int $now,bool $webOnly=false):array
{
    // MSP staff through automatic access keep the web sign-in's own deadline even in the real
    // Companion: they often sign in on a client's shared PC (coordinator ruling, 2026-11-16).
    if($webOnly){
        $identity=$original;$identity['expires_at']=min($original['expires_at'],$now+1800);
        return ['version'=>1,'identity'=>$identity,'authority'=>$original,'web_authority'=>$original];
    }
    // This approval gives the Companion up to 30 days. A later restore can extend a saved sign-in for a
    // new pairing. The current pairing keeps its deadline and rechecks revocation on each 30-minute lease.
    // Only the Companion window that holds this pairing's proof receives it (portal_desktop_handoff_take);
    // a browser that merely knows the pairing id keeps the web sign-in's own deadline, web_authority.
    $authority=$original;$authority['expires_at']=$now+PORTAL_DESKTOP_AUTHORITY_SECONDS;
    $identity=$authority;$identity['expires_at']=$now+1800;
    return ['version'=>1,'identity'=>$identity,'authority'=>$authority,'web_authority'=>$original];
}
/** The proof Milepost puts in the Windows Companion's portal URL fragment, never sent by a browser
 * that only learned the pairing id. Both sides derive it from the shared signed-service secret. */
function portal_desktop_companion_proof_valid(string $pair,mixed $proof):bool
{
    $config=cfg('desktop_companion',[]);
    if(!portal_desktop_id($pair)||!is_string($proof)||preg_match('/\A[a-f0-9]{64}\z/D',$proof)!==1||!is_array($config)
        ||!is_string($config['service_secret']??null)||preg_match('/\A[a-f0-9]{64}\z/D',$config['service_secret'])!==1)return false;
    return hash_equals(hash_hmac('sha256','westy-companion-portal-proof-v1:'.$pair,$config['service_secret']),$proof);
}
/**
 * The envelope a take may install. With the Companion's proof: the 30-day authority. Without it:
 * the same identity, but no later than the web sign-in it was approved from (at most 8 h).
 */
function portal_desktop_handoff_grant(array $envelope,bool $companion):array
{
    if($companion)return $envelope;
    $authority=$envelope['authority'];
    $webEnd=is_int($envelope['web_authority']['expires_at']??null)?$envelope['web_authority']['expires_at']
        :(int)($authority['issued_at']??0)+PORTAL_SESSION_MAX_SECONDS;
    $authority['expires_at']=min((int)$authority['expires_at'],$webEnd);
    $identity=$envelope['identity'];$identity['expires_at']=min((int)$identity['expires_at'],$authority['expires_at']);
    return ['version'=>1,'identity'=>$identity,'authority'=>$authority];
}
/** The pairing a still-pending handoff is for, so the sign-in page can show which computer it is. */
function portal_desktop_handoff_pairing(PDO $pdo,string $id):string
{
    if(!portal_desktop_id($id))throw new PortalDesktopException('invalid_request',400);
    $q=$pdo->prepare("SELECT pairing_id FROM portal_desktop_handoffs WHERE handoff_id=? AND state='pending' AND expires_at>UTC_TIMESTAMP()");
    $q->execute([$id]);$pair=$q->fetchColumn();
    if(!is_string($pair)||!portal_desktop_id($pair))throw new PortalDesktopException('pairing_used');
    return $pair;
}
/** The computer's name, from Milepost, or null when Milepost cannot say (an older release or an
 * outage): the page then still works without it. A clear refusal is shown at once instead. */
function portal_desktop_preview(array $context,string $pair,?callable $transport=null,?string &$seat=null):?string
{
    $seat=null;
    try{$state=portal_desktop_request($context,'preview',['session_id'=>$pair],$transport);}
    catch(PortalDesktopException $error){
        if($error->requestRejected&&!in_array($error->reason,['desktop_unavailable','cleanup_unavailable'],true))throw $error;
        return null;
    }
    if(($state['session_id']??null)===$pair&&portal_desktop_remembered_hex($state['seat']??null))$seat=$state['seat'];
    $name=$state['device_name']??null;
    return ($state['session_id']??null)===$pair&&is_string($name)&&trim($name)!==''&&strlen($name)<=200?trim($name):null;
}
/**
 * What the person sees when connecting a Westy window fails, in plain words. Never names the
 * company that owns the computer; names only the company the person signed in for.
 *
 * @return array{status:int,title:string,message:string}
 */
function portal_desktop_refusal(string $reason,?string $signedInFor):array
{
    $again='Click Connect again in your Westy window.';
    $company=is_string($signedInFor)&&trim($signedInFor)!==''?trim($signedInFor):'your company';
    return match($reason){
        'wrong_company'=>['status'=>403,'title'=>'This computer belongs to another company',
            'message'=>'This computer belongs to a different company than '.$company.', the one you\'re signed in for. Sign in with that company\'s account.'],
        'session_unavailable','session_expired','pairing_used','pairing_already_used','invalid_request'=>['status'=>410,'title'=>'This sign-in link expired',
            'message'=>'This sign-in link expired or was already used. '.$again],
        'actor_unavailable','read_only'=>['status'=>403,'title'=>'Your account can\'t connect Westy',
            'message'=>'Your account was turned off or changed, or it isn\'t allowed to use Westy for '.$company.'. Sign in again, or ask your administrator.'],
        'device_unavailable','device_reassigned'=>['status'=>403,'title'=>'This computer isn\'t available',
            'message'=>'This computer isn\'t available to Westy right now. It may have been moved to another company, archived or isolated. Ask your IT provider.'],
        'sign_in'=>['status'=>403,'title'=>'Your sign-in changed',
            'message'=>'Your sign-in changed while connecting. '.$again],
        'pairing_limit','rate_limit'=>['status'=>429,'title'=>'Too many tries',
            'message'=>'Too many connection attempts. Wait a few minutes, then click Connect again in your Westy window.'],
        default=>['status'=>503,'title'=>'Connection not completed',
            'message'=>'Westy couldn\'t finish connecting right now. Try again in a few minutes. '.$again],
    };
}
function portal_desktop_handoff_completed(PDO $pdo,mixed $id,?string $csrf=null,?callable $revocationCheck=null,?callable $accessTransport=null):bool
{
    $receipt=$_SESSION['desktop_handoff_completed']??null;
    if(!portal_desktop_id($id)||!is_array($receipt)||($receipt['handoff_id']??null)!==$id
        ||($receipt['pairing_id']??null)!==($_SESSION['desktop_companion_session']??null)
        ||($receipt['expires_at']??0)<=time()||($receipt['session_hash']??null)!==hash('sha256',session_id())
        ||($csrf!==null&&!hash_equals($receipt['csrf_hash'],hash('sha256',$csrf))))return false;
    $context=portal_authenticated_context($pdo,$revocationCheck,null,$accessTransport);
    return $context!==null&&hash_equals($receipt['identity_hash'],hash('sha256',json_encode($context['identity'],JSON_THROW_ON_ERROR)));
}
function portal_desktop_handoff_clear():void
{
    unset($_SESSION[PORTAL_SESSION_KEY],$_SESSION['desktop_companion_session'],$_SESSION['desktop_renewal'],
        $_SESSION['desktop_renewal_registered'],$_SESSION['desktop_handoff_completed'],
        $_SESSION['desktop_remembered'],$_SESSION['desktop_remembered_notice']);
}

/** Both approval and restore rotate the session and bind renewal to that exact session and pair. */
function portal_desktop_handoff_install(string $pair,array $identity,?array $authority):string
{
    $priorCsrf=portal_csrf_token();
    if(!session_regenerate_id(true))throw new PortalDesktopException('sign_in');
    portal_desktop_handoff_clear();
    $_SESSION[PORTAL_SESSION_KEY]=$identity;$_SESSION[PORTAL_CSRF_KEY]=bin2hex(random_bytes(32));
    $_SESSION['desktop_companion_session']=$pair;
    if($authority!==null){
        $_SESSION['desktop_renewal']=['version'=>1,'pairing_id'=>$pair,'session_hash'=>hash('sha256',session_id()),'identity'=>$authority];
        if(portal_desktop_renewal_proof($identity)===null)throw new PortalDesktopException('sign_in',401);
    }
    return $priorCsrf;
}

function portal_desktop_handoff_consume(PDO $pdo,array $row,array $context,string $priorCsrf):array
{
    $completed=['handoff_id'=>$row['handoff_id'],'pairing_id'=>$row['pairing_id'],
        'session_hash'=>hash('sha256',session_id()),'csrf_hash'=>hash('sha256',$priorCsrf),
        'identity_hash'=>hash('sha256',json_encode($context['identity'],JSON_THROW_ON_ERROR)),
        'expires_at'=>strtotime($row['expires_at'].' UTC')];
    $q=$pdo->prepare("UPDATE portal_desktop_handoffs SET state='consumed',identity_json=NULL WHERE handoff_id=? AND expires_at>UTC_TIMESTAMP()");
    $q->execute([$row['handoff_id']]);
    if($q->rowCount()!==1)throw new PortalDesktopException('pairing_used');
    return $completed;
}

function portal_desktop_handoff_take(PDO $pdo,string $id,?callable $revocationCheck=null,?callable $accessTransport=null,mixed $companionProof=null):bool
{
    if(!portal_desktop_id($id))throw new PortalDesktopException('invalid_request',400);
    if(portal_desktop_handoff_completed($pdo,$id,null,$revocationCheck,$accessTransport))return true;
    portal_session_start();$pdo->beginTransaction();
    try{
        $q=$pdo->prepare('SELECT * FROM portal_desktop_handoffs WHERE handoff_id=? AND browser_session_hash=? AND expires_at>UTC_TIMESTAMP() FOR UPDATE');
        $q->execute([$id,hash('sha256',session_id())]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new PortalDesktopException('pairing_used');
        if($row['state']==='pending'){$pdo->commit();return false;}
        if($row['state']!=='approved')throw new PortalDesktopException('pairing_used');
        $envelope=json_decode($row['identity_json'],true,16,JSON_THROW_ON_ERROR);
        $renewable=($envelope['version']??null)===1&&is_array($envelope['identity']??null)&&is_array($envelope['authority']??null);
        $companion=$renewable&&portal_desktop_companion_proof_valid($row['pairing_id'],$companionProof);
        if($renewable)$envelope=portal_desktop_handoff_grant($envelope,$companion);
        $identity=$renewable?$envelope['identity']:$envelope;
        // Mint a new server session from the explicitly approved server identity.
        // No browser cookie, OIDC token or secret is copied into the native process.
        $priorCsrf=portal_desktop_handoff_install($row['pairing_id'],$identity,$renewable?$envelope['authority']:null);
        $context=portal_authenticated_context($pdo,$revocationCheck,null,$accessTransport);
        if($context===null)throw new PortalDesktopException('sign_in',401);
        $completed=portal_desktop_handoff_consume($pdo,$row,$context,$priorCsrf);
        $saved=null;
        $cookie=$_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]??null;
        $forget=$companion&&portal_desktop_remembered_hex($cookie);
        $remember=$companion&&($envelope['remember']??null)===true&&portal_desktop_remembered_hex($envelope['seat']??null)
            &&(!array_key_exists('customer_access',$identity)||(portal_desktop_remembered_staff_enabled()
                &&portal_access_explicit_state($identity,$accessTransport)==='current'));
        // Retire the presented record before applying the seat limit. Retry retirement alone
        // after a rollback, then keep ordinary consumption independent of optional storage.
        $attempts=$forget?2:($remember?1:0);
        for($attempt=0;$attempt<$attempts;$attempt++){
            try{
                if($forget&&portal_desktop_remembered_installed($pdo)){
                    portal_desktop_remembered_forget($pdo,$cookie);
                }
                if($attempt===0&&$remember&&portal_desktop_remembered_enabled($pdo)){
                    $authority=$envelope['authority'];
                    if(isset($identity['customer_access'],$envelope['saved_expires_at']))
                        $authority['expires_at']=min($authority['expires_at'],$envelope['saved_expires_at']);
                    $saved=portal_desktop_remembered_create($pdo,$authority,$envelope['seat'],$row['pairing_id'],$envelope['device_name']??'');
                }
                if(!$pdo->inTransaction())throw new PortalDesktopException('storage');
                break;
            }catch(Throwable){
                // Recheck the exact original approval under a new lock.
                if($pdo->inTransaction())$pdo->rollBack();
                $saved=null;
                portal_desktop_remembered_log('refused','storage',0,$identity['client_id']);
                $pdo->beginTransaction();
                $q->execute([$id,$row['browser_session_hash']]);
                if($q->fetch(PDO::FETCH_ASSOC)!==$row)throw new PortalDesktopException('pairing_used');
                $context=portal_authenticated_context($pdo,$revocationCheck,null,$accessTransport);
                if($context===null||$context['identity']!==$identity)throw new PortalDesktopException('sign_in',401);
                $completed=portal_desktop_handoff_consume($pdo,$row,$context,$priorCsrf);
            }
        }
        $pdo->commit();
        $_SESSION['desktop_handoff_completed']=$completed;
        if($saved!==null){
            // A declined or failed save keeps the ordinary explicit access deadline.
            if(isset($identity['customer_access']))$_SESSION['desktop_renewal']['identity']['expires_at']=$saved['expires_at'];
            $_SESSION['desktop_remembered']=['id'=>$saved['id'],'expires_at'=>$saved['expires_at'],'limit'=>$saved['limit']];
            portal_desktop_remembered_cookie($saved['token'],$saved['expires_at']);
        }elseif($companion&&$cookie!==null){
            portal_desktop_remembered_cookie(null,0);
        }
        return true;
    }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();portal_desktop_handoff_clear();throw $error;}
}
