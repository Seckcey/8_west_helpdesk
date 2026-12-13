<?php
declare(strict_types=1);
require __DIR__.'/desktop_remembered_fixture.php';
session_save_path($runtime.'/sessions');
function remembered_pair():array{
    global $pdo;
    portal_destroy_session();portal_session_start();
    $pair=bin2hex(random_bytes(16));
    return [portal_desktop_handoff_create($pdo,$pair),remembered_proof($pair),$pair];
}
function remembered_approve(bool $remember=true,bool $webOnly=false,bool $proof=true):void{
    global $pdo,$context;
    [$handoff,$given]=remembered_pair();
    portal_desktop_handoff_approve($pdo,$context,$handoff,$webOnly,$remember);
    remembered_check(portal_desktop_handoff_take($pdo,$handoff,null,null,$proof?$given:null),'ordinary approval and take');
}
function remembered_new(?array $person=null):array{
    global $pdo,$identity;
    $authority=$person??$identity;
    $authority['expires_at']=time()+PORTAL_DESKTOP_AUTHORITY_SECONDS;
    $pdo->beginTransaction();
    $saved=portal_desktop_remembered_create($pdo,$authority,cfg('fixture_seat'),bin2hex(random_bytes(16)),'');
    $pdo->commit();
    return $saved;
}
function remembered_row(array $saved):array{
    global $pdo;
    $q=$pdo->prepare('SELECT * FROM portal_desktop_remembered WHERE id=?');
    $q->execute([$saved['id']]);return $q->fetch()?:[];
}
function remembered_dated(int $created,int $deadline):array{
    global $pdo;
    $saved=remembered_new();
    $authority=json_decode(remembered_row($saved)['authority_json'],true,16,JSON_THROW_ON_ERROR);
    $authority['issued_at']=$deadline-2592000;
    $authority['expires_at']=$saved['expires_at']=$deadline;
    $pdo->prepare('UPDATE portal_desktop_remembered SET created_at=?,expires_at=?,authority_json=? WHERE id=?')
        ->execute([gmdate('Y-m-d H:i:s',$created),gmdate('Y-m-d H:i:s',$deadline),json_encode($authority,JSON_THROW_ON_ERROR),$saved['id']]);
    return $saved;
}
function remembered_ended(array $saved,string $reason):bool{
    $row=remembered_row($saved);
    return $row['state']==='ended'&&$row['end_reason']===$reason&&$row['token_hash']===null
        &&$row['authority_json']===null&&$row['ended_at']!==null;
}
function remembered_try(array $saved,?callable $check=null,?callable $transport=null):string{
    global $pdo;
    [$handoff,$proof]=remembered_pair();
    return portal_desktop_remembered_resume($pdo,$handoff,$proof,$saved['token'],$check,$transport);
}
$pdo->exec('DROP TABLE portal_desktop_remembered');
remembered_check(!portal_desktop_remembered_enabled($pdo),'T17 no table');
remembered_approve();
remembered_check(!isset($_SESSION['desktop_remembered']),'T17 ordinary take without table');
$pdo->exec(file_get_contents(__DIR__.'/../db/migrations/043_portal_desktop_remembered.sql'));
$pdo=$connect();$pdo->exec('USE '.$schema);
$config['portal']['desktop_remember_enabled']=false;
remembered_check(!portal_desktop_remembered_enabled($pdo),'T17 disabled');
remembered_approve();
remembered_check(!isset($_SESSION['desktop_remembered']),'T17 ordinary take while disabled');
unset($config['portal']['desktop_remember_enabled']);
$seat=$config['fixture_seat'];
remembered_check(portal_desktop_remembered_enabled($pdo)&&portal_desktop_remembered_eligible($identity,false,$seat),'default on');
remembered_check(!portal_desktop_remembered_eligible($identity+['customer_access'=>null],false,$seat)
    &&!portal_desktop_remembered_eligible($identity+['customer_access'=>[]],false,$seat)
    &&!portal_desktop_remembered_eligible($identity,false,'bad'),'T2 delegated or invalid seat excluded');
remembered_approve(true,false,false);
remembered_approve(true,true);
remembered_approve(false);
$config['portal_devices']=['enabled'=>true,'endpoint'=>PORTAL_DEVICES_ENDPOINT,'secret'=>bin2hex(random_bytes(32))];
$config['fixture_access']=['provider_slug'=>$context['binding']['provider_tenant_slug'],
    'customer_id'=>sprintf('00000000-0000-4000-8000-%012d',$identity['client_id']),
    'identity_tenant_slug'=>$identity['identity_tenant_slug'],'role'=>'client_owner',
    'access'=>['reference'=>bin2hex(random_bytes(16)),'generation'=>1,'identity_tenant_slug'=>'fixture','identity_role'=>'owner']];
$context['identity']=array_replace($identity,['identity_tenant_slug'=>'fixture','role'=>'owner','customer_access'=>$config['fixture_access']]);
remembered_approve();
remembered_check(isset(portal_local_identity()['customer_access'])&&!isset($_SESSION['desktop_remembered']),'T2 delegated approval and take');
$context['identity']=$identity;
$config['fixture_seat']=null;remembered_approve();$config['fixture_seat']=$seat;
remembered_check((int)$pdo->query('SELECT COUNT(*) FROM portal_desktop_remembered')->fetchColumn()===0,'T2 proof, web, consent and seat');
$before=time();remembered_approve();
$marker=$_SESSION['desktop_remembered'];$row=remembered_row($marker);
remembered_check($marker['expires_at']>=$before+2592000&&$marker['expires_at']<=time()+2592000
    &&$marker['limit']===strtotime($row['created_at'].' UTC')+180*86400
    &&$row['expires_at']===gmdate('Y-m-d H:i:s',$marker['expires_at'])&&$row['seat_hash']===hash('sha256',$seat)
    &&(int)$pdo->query('SELECT COUNT(*) FROM portal_desktop_remembered')->fetchColumn()===1,'T1 approved deadline and hashed seat');

$saved=remembered_new();$original=remembered_row($saved);
[$id,$proof]=remembered_pair();
foreach([null,bin2hex(random_bytes(32))] as $bad)
    remembered_check(portal_desktop_remembered_resume($pdo,$id,$bad,$saved['token'],null,null,$kept)==='no'
        &&$kept===null&&remembered_row($saved)===$original,'T6 invalid proof');
remembered_pair();
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'],null,null,$kept)==='no'
    &&$kept===null&&remembered_row($saved)===$original,'T7 other session');
[$id,$proof]=remembered_pair();
portal_desktop_handoff_approve($pdo,$context,$id);
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'],null,null,$kept)==='no'
    &&$kept===null&&remembered_row($saved)===$original,'approved handoff keeps the saved record');
[$id,$proof,$pair]=remembered_pair();$prior=session_id();$csrf=portal_csrf_token();
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'])==='done'&&session_id()!==$prior
    &&portal_csrf_token()!==$csrf&&portal_desktop_handoff_completed($pdo,$id,$csrf)
    &&portal_desktop_renewal_proof(portal_local_identity())['identity']['expires_at']===$saved['expires_at']
    &&$_SESSION['desktop_remembered']['id']===$saved['id']&&portal_local_identity()['expires_at']<=time()+1800,'T3 rotated session, receipt, original authority');
$row=remembered_row($saved);
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'],null,null,$kept)==='no'
    &&$kept===null&&remembered_row($saved)===$row,'already signed in keeps the saved record');
remembered_check($row['expires_at']===$original['expires_at']&&(int)$row['use_count']===1&&$row['last_pairing_id']===$pair
    &&$row['token_hash']===hash('sha256',$saved['token'])&&$row['last_used_at']!==null,'T3 durable usage without rotation');
for($day=1;$day<=25;$day++){
    // Advance the database clock two uses per day. Give each new pending handoff its five minutes.
    $pdo->exec('SET timestamp='.(time()+$day*86400));
    for($i=0;$i<2;$i++){
        [$id,$proof]=remembered_pair();
        $pdo->prepare('UPDATE portal_desktop_handoffs SET expires_at=UTC_TIMESTAMP()+INTERVAL 5 MINUTE WHERE handoff_id=?')->execute([$id]);
        remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'])==='done'
            &&remembered_row($saved)['expires_at']===$original['expires_at'],'T4 deadline unchanged');
    }
}
$pdo->exec('SET timestamp='.($saved['expires_at']+1));
[$id,$proof]=remembered_pair();
$pdo->prepare('UPDATE portal_desktop_handoffs SET expires_at=UTC_TIMESTAMP()+INTERVAL 5 MINUTE WHERE handoff_id=?')->execute([$id]);
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'],null,null,$kept)==='no'
    &&$kept===false&&remembered_ended($saved,'expired'),'T4 one second past deadline');
$pdo->exec('SET timestamp=0');

$now=time();
$saved=remembered_dated($now-5*86400,$now+25*86400);
$original=remembered_row($saved);
foreach([false,0,'false',null,1] as $setting){
    $config['portal']['desktop_remember_renew_enabled']=$setting;
    remembered_check(remembered_try($saved)==='done'&&$_SESSION['desktop_remembered']['expires_at']===$saved['expires_at']
        &&$_SESSION['desktop_remembered']['limit']===$now+175*86400
        &&remembered_row($saved)['expires_at']===$original['expires_at']
        &&remembered_row($saved)['authority_json']===$original['authority_json'],'fixed deadline restore');
}
$older=session_id();session_write_close();session_id('');
unset($config['portal']['desktop_remember_renew_enabled']);
$before=time();
remembered_check(remembered_try($saved)==='done','restore with renewal');
$row=remembered_row($saved);
$authority=portal_desktop_renewal_proof(portal_local_identity())['identity'];
$deadline=$authority['expires_at'];
remembered_check($authority['issued_at']>=$before&&$authority['issued_at']<=time()&&$deadline===$authority['issued_at']+2592000
    &&$row['created_at']===$original['created_at']&&$row['expires_at']===gmdate('Y-m-d H:i:s',$deadline)
    &&$_SESSION['desktop_remembered']===['id'=>$saved['id'],'expires_at'=>$deadline,'limit'=>$now+175*86400]
    &&portal_local_identity()['expires_at']<=time()+1800,'restore deadline and lease');
remembered_check(portal_desktop_remembered_authority($row)===$authority,'stored authority round trip');
$reply=static function(string $body)use($authority):array{
    $request=json_decode($body,true,16,JSON_THROW_ON_ERROR);
    $input=$request['input'];
    remembered_check($request['action']==='renew'&&$input['issued_at']===$authority['issued_at']
        &&$input['authority_expires_at']===$authority['expires_at']
        &&$input['authority_expires_at']-$input['issued_at']<=2592000,'lease request span');
    return ['status'=>200,'body'=>json_encode(['contract'=>PORTAL_DESKTOP_CONTEXT,'ok'=>true,'result'=>[
        'version'=>1,'session_id'=>$input['session_id'],'expires_at'=>time()+1800,
        'authority_expires_at'=>$input['authority_expires_at'],'server_unix'=>time()]])];
};
remembered_check(portal_desktop_renew($pdo,portal_authenticated_context($pdo),$reply)['renewed'],'lease after restore');
portal_destroy_session();session_id($older);portal_session_start();
remembered_check(session_id()===$older&&$_SESSION['desktop_remembered']['expires_at']===$saved['expires_at']
    &&portal_authenticated_context($pdo)!==null,'earlier session remains live');
remembered_check(remembered_try($saved)==='done','second restore');
$next=remembered_row($saved);
$usage=array_flip(['use_count','attempt_count','last_used_at','last_pairing_id']);
remembered_check(array_diff_key($next,$usage)===array_diff_key($row,$usage)
    &&(int)$next['use_count']===(int)$row['use_count']+1&&(int)$next['attempt_count']===(int)$row['attempt_count']+1
    &&$next['last_pairing_id']===$_SESSION['desktop_companion_session'],'same-day authority and usage');
remembered_check(portal_desktop_remembered_renewed($row,$authority,$authority['issued_at']+86399)===null
    &&portal_desktop_remembered_renewed($row,$authority,$authority['issued_at']+86400)['expires_at']===$deadline+86400
    &&portal_desktop_remembered_renewed(['created_at'=>gmdate('Y-m-d H:i:s',$now+3*86400)],$authority,$now+2*86400)===null,
    'daily step and creation time');

$saved=remembered_dated($now-160*86400,$now+15*86400);
$original=remembered_row($saved);$checks=0;$written=false;
$finalCheck=static function()use(&$checks,&$written,$saved,$original):bool{
    if(++$checks===2){
        $written=remembered_row($saved)['expires_at']!==$original['expires_at'];
        throw new RuntimeException('fixture');
    }
    return false;
};
remembered_check(remembered_try($saved,$finalCheck)==='reconnect'&&$written&&remembered_row($saved)===$original
    &&portal_local_identity()===null,'restore transaction rollback');
$limit=$now+20*86400;
remembered_check(remembered_try($saved)==='done'&&$_SESSION['desktop_remembered']['expires_at']===$limit
    &&$_SESSION['desktop_remembered']['limit']===$limit
    &&portal_desktop_remembered_authority(remembered_row($saved))['expires_at']===$limit,'180 day limit');
$pdo->exec('SET timestamp='.$limit);
[$id,$proof]=remembered_pair();
$pdo->prepare('UPDATE portal_desktop_handoffs SET expires_at=UTC_TIMESTAMP()+INTERVAL 5 MINUTE WHERE handoff_id=?')->execute([$id]);
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'],null,null,$kept)==='no'
    &&$kept===false&&remembered_ended($saved,'expired')&&remembered_row($saved)['expires_at']===gmdate('Y-m-d H:i:s',$limit),
    'expiry at the limit');
$pdo->exec('SET timestamp=0');
$saved=remembered_dated($now-31*86400,$now-86400);
remembered_check(remembered_try($saved)==='no'&&remembered_ended($saved,'expired')
    &&remembered_row($saved)['expires_at']===gmdate('Y-m-d H:i:s',$saved['expires_at']),'elapsed deadline');
$saved=remembered_dated($now-5*86400,$now+25*86400);
[$id,$proof]=remembered_pair();
$signOut=$connect();$signOut->exec('USE '.$schema);
$signOut->beginTransaction();
portal_desktop_remembered_forget($signOut,$saved['token']);
$signOut->commit();
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'],null,null,$kept)==='no'
    &&$kept===false&&remembered_ended($saved,'signed_out'),'sign-out holds the row first');

$saved=remembered_new();$config['fixture_seat']=bin2hex(random_bytes(32));
remembered_check(remembered_try($saved)==='no'&&remembered_ended($saved,'seat_mismatch'),'T5 wrong seat ends record');
$config['fixture_seat']=$seat;
[$id,$proof]=remembered_pair();
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'],null,null,$kept)==='no'
    &&$kept===false,'T5 right seat cannot revive ended record and reports the ended sign-in');
$saved=remembered_new();
$changedBind=static function(string $body,array $headers):array{
    $reply=portal_desktop_transport($body,$headers);
    if(json_decode($body,true)['action']==='bind'){
        $data=json_decode($reply['body'],true);
        $data['result']['seat']=bin2hex(random_bytes(32));$reply['body']=json_encode($data);
    }
    return $reply;
};
remembered_check(remembered_try($saved,null,$changedBind)==='reconnect'&&remembered_ended($saved,'seat_mismatch')
    &&str_ends_with(file_get_contents($runtime.'/actions'),"bind\nsign_out\n")
    &&portal_local_identity()===null,'T5 bind checks the seat again');
$saved=remembered_new();
$config['fixture_seat']=null;
remembered_check(remembered_try($saved)==='no'&&remembered_row($saved)['state']==='active','missing seat keeps saved record');
$config['fixture_seat']=$seat;
[$id,$proof]=remembered_pair();
$_SESSION['desktop_remember_preview']=['handoff'=>$id,'seat_hash'=>hash('sha256',bin2hex(random_bytes(32))),'name'=>''];
portal_desktop_handoff_approve($pdo,$context,$id,false,true);
remembered_check(portal_desktop_handoff_take($pdo,$id,null,null,$proof)&&!isset($_SESSION['desktop_remembered']),'changed approval seat leaves ordinary take');
foreach(['customer_access'=>null,'tenant_id'=>999,'expires_at'=>time()+60,'session_version'=>'2.1'] as $key=>$value){
    $saved=remembered_new();
    $invalid=json_decode(remembered_row($saved)['authority_json'],true);
    $invalid[$key]=$value;
    $pdo->prepare('UPDATE portal_desktop_remembered SET authority_json=? WHERE id=?')->execute([json_encode($invalid),$saved['id']]);
    remembered_check(remembered_try($saved)==='no'&&remembered_ended($saved,'invalid'),'inconsistent authority '.$key);
}
$subject=$identity['subject'];
foreach([[[$subject=>'2.1'],[]],[[],[]],[[$subject=>'1.1'],[$subject=>'account_disabled']]] as [$authorized,$revoked]){
    $saved=remembered_new();remembered_feed($authorized,$revoked);
    remembered_check(remembered_try($saved)==='no'&&remembered_ended($saved,'id_changed'),'T8/T9 version, missing or revoked');
}
remembered_feed([$subject=>'1.1']);
$saved=remembered_new();[$id,$proof]=remembered_pair();
$offline=static function(){throw new RuntimeException('unavailable');};
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'],$offline)==='later'
    &&remembered_row($saved)['state']==='active'&&portal_local_identity()===null,'T10 unavailable feed');
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'])==='done','T10 same handoff recovers');
$uncertain=static fn()=>null;
remembered_check(remembered_try($saved,$uncertain)==='later'&&portal_local_identity()===null,'indeterminate feed cannot grant access');
$checks=0;
$lateFeed=static function()use(&$checks):bool{if(++$checks===2)throw new RuntimeException('fixture');return false;};
remembered_check(remembered_try($saved,$lateFeed)==='reconnect'&&portal_local_identity()===null
    &&str_ends_with(file_get_contents($runtime.'/actions'),"bind\nsign_out\n"),'final check reconnects after rotation');
$lateBind=static function(string $body,array $headers):array{
    $reply=portal_desktop_transport($body,$headers);
    if(json_decode($body,true)['action']==='bind'){
        $data=json_decode($reply['body'],true);
        $data['result']['expires_at']=time()-1;$reply['body']=json_encode($data);
    }
    return $reply;
};
remembered_check(remembered_try($saved,null,$lateBind)==='reconnect'&&portal_local_identity()===null
    &&str_ends_with(file_get_contents($runtime.'/actions'),"bind\nsign_out\n"),'completed bind followed by reconnect');
$incompleteBind=static function(string $body,array $headers):array{
    $reply=portal_desktop_transport($body,$headers);
    if(json_decode($body,true)['action']==='bind')$reply['body']=json_encode(['ok'=>true]);
    return $reply;
};
remembered_check(remembered_try($saved,null,$incompleteBind)==='reconnect'&&portal_local_identity()===null
    &&str_ends_with(file_get_contents($runtime.'/actions'),"bind\nsign_out\n"),'reconnect after incomplete bind confirmation');
$checks=0;
$changed=static function()use(&$checks):bool{return ++$checks>1;};
remembered_check(remembered_try($saved,$changed)==='reconnect'&&portal_local_identity()===null
    &&str_ends_with(file_get_contents($runtime.'/actions'),"bind\nsign_out\n"),'final context refusal releases the new pairing');
$pdo->prepare("UPDATE customer_portal_bindings SET status='disabled' WHERE id=?")->execute([$identity['binding_id']]);
remembered_check(remembered_try($saved)==='no'&&remembered_ended($saved,'access_ended'),'T11 binding ended');
$pdo->prepare("UPDATE customer_portal_bindings SET status='active' WHERE id=?")->execute([$identity['binding_id']]);
$refuse=static fn(int $status,string $reason)=>static fn()=>['status'=>$status,'body'=>json_encode(['ok'=>false,'reason'=>$reason])];
$lifetime=static function(string $id)use($pdo):int{
    $q=$pdo->prepare('SELECT TIMESTAMPDIFF(SECOND,created_at,expires_at) FROM portal_desktop_handoffs WHERE handoff_id=?');
    $q->execute([$id]);return (int)$q->fetchColumn();
};
$shorten=$pdo->prepare('UPDATE portal_desktop_handoffs SET created_at=UTC_TIMESTAMP()-INTERVAL 24 MINUTE,
    expires_at=UTC_TIMESTAMP()+INTERVAL 10 SECOND WHERE handoff_id=?');
$ended=$saved;
$saved=remembered_new();[$id,$proof]=remembered_pair();
$early=new class("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4",$user,$pass,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]) extends PDO {
    public function beginTransaction():bool{throw new PDOException('fixture');}
};
$shorten->execute([$id]);
remembered_check(portal_desktop_remembered_resume($early,$id,$proof,$saved['token'],null,null,$kept,$wait)==='later'
    &&$wait===15&&$kept===null&&$lifetime($id)===1450&&portal_local_identity()===null,'pending handoff retries without extension before record lookup');
$early=null;
$shorten->execute([$id]);
foreach([[bin2hex(random_bytes(32)),$saved['token']],[$proof,$ended['token']],[$proof,bin2hex(random_bytes(32))]] as [$given,$cookie]){
    remembered_check(portal_desktop_remembered_resume($pdo,$id,$given,$cookie,null,null,$kept,$wait)==='no'
        &&$wait===null&&$lifetime($id)===1450,'only a matching proof and active record extend checking');
}
$pdo->prepare('UPDATE portal_desktop_handoffs SET expires_at=created_at+INTERVAL 1 SECOND WHERE handoff_id=?')->execute([$id]);
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'],null,null,$kept,$wait)==='no'
    &&$wait===null&&$lifetime($id)===1,'expired handoff stays expired');
[$id,$proof]=remembered_pair();$shorten->execute([$id]);
$pdo->prepare('UPDATE portal_desktop_remembered SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE id=?')->execute([$saved['id']]);
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'],null,null,$kept,$wait)==='no'
    &&$wait===null&&$lifetime($id)===1450&&remembered_ended($saved,'expired'),'expired record leaves handoff unchanged');
$saved=remembered_new();
[$id,$proof]=remembered_pair();
$pdo->prepare('UPDATE portal_desktop_handoffs SET created_at=UTC_TIMESTAMP()-INTERVAL 4 MINUTE,
    expires_at=UTC_TIMESTAMP()+INTERVAL 1 MINUTE WHERE handoff_id=?')->execute([$id]);
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'],$offline,null,$kept,$wait)==='later'
    &&$wait===15&&$lifetime($id)>=540&&$lifetime($id)<550,'temporary answer grants five minutes from now');
[$id,$proof]=remembered_pair();$shorten->execute([$id]);
for($i=0;$i<16;$i++){
    remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'],null,$refuse(401,'service_authentication'),$kept,$wait)==='later'
        &&$wait===15&&$lifetime($id)===1500
        &&(int)remembered_row($saved)['attempt_count']===0&&remembered_row($saved)['attempt_window_at']===null,'T21 temporary answers preserve allowance');
}
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'])==='done'
    &&(int)remembered_row($saved)['attempt_count']===1,'T21 same handoff succeeds after sixteen retries');
$presented=remembered_new();$_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]=$presented['token'];
remembered_approve(false);
unset($_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]);
remembered_check(remembered_ended($presented,'signed_out')&&remembered_row($saved)['state']==='active'
    &&!isset($_SESSION['desktop_remembered']),'T2 unchecked ends only the presented record');
$presented=remembered_new();$_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]=$presented['token'];
remembered_approve();
unset($_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]);
remembered_check(remembered_ended($presented,'signed_out')&&remembered_row($saved)['state']==='active'
    &&$_SESSION['desktop_remembered']['id']!==$presented['id']
    &&remembered_row($_SESSION['desktop_remembered'])['state']==='active','checked approval replaces only the presented record');
foreach(['device_unavailable','device_reassigned','wrong_company','actor_unavailable','customer_unavailable','read_only'] as $reason){
    $saved=remembered_new();
    remembered_check(remembered_try($saved,null,$refuse(403,$reason))==='no'&&remembered_ended($saved,$reason),'T12 '.$reason);
}
foreach(['session_unavailable','session_expired','pairing_already_used'] as $reason){
    $saved=remembered_new();
    remembered_check(remembered_try($saved,null,$refuse(409,$reason))==='no'&&remembered_row($saved)['state']==='active','pair refusal '.$reason);
}
foreach([[503,'device_unavailable'],[401,'service_authentication'],[429,'rate_limit'],[403,'unknown']] as [$status,$reason]){
    $saved=remembered_new();[$id,$proof]=remembered_pair();
    remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'],null,$refuse($status,$reason))==='later'
        &&remembered_row($saved)['state']==='active'&&portal_local_identity()===null,'T12/T21 uncertain refusal');
    remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$saved['token'])==='done','T12/T21 retry succeeds');
}
$other=remembered_new(array_replace($identity,['subject'=>'t2u3']));
remembered_check(remembered_ended($saved,'replaced')&&portal_authenticated_context($pdo)===null,'T13 replacement invalidates running session');
$first=remembered_new();$second=remembered_new();$third=remembered_new();$fourth=remembered_new();
remembered_check(remembered_ended($first,'replaced')&&remembered_row($second)['state']==='active'
    &&remembered_row($third)['state']==='active'&&remembered_row($fourth)['state']==='active','T14 oldest displaced');
for($i=0;$i<12;$i++)remembered_check(remembered_try($fourth)==='done','T16 within limit');
remembered_check(remembered_try($fourth)==='no'&&remembered_row($fourth)['state']==='active'&&portal_local_identity()===null,'T16 thirteenth denied');
[$id,$proof]=remembered_pair();
$shorten->execute([$id]);$before=remembered_row($fourth);
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$fourth['token'],null,null,$kept,$wait)==='no'&&$kept
    &&$wait===60&&$lifetime($id)===1500&&remembered_row($fourth)===$before,'T16 limit retains sign-in and allowance');
$pdo->prepare('UPDATE portal_desktop_remembered SET attempt_window_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR WHERE id=?')->execute([$fourth['id']]);
remembered_check(portal_desktop_remembered_resume($pdo,$id,$proof,$fourth['token'])==='done'
    &&(int)remembered_row($fourth)['attempt_count']===1&&isset($_SESSION['desktop_remembered']),'T16 new hour');
$config['portal']['desktop_remember_enabled']=false;
remembered_check(portal_authenticated_context($pdo)===null&&portal_local_identity()===null,'T17 running saved session ends');
remembered_check(remembered_try($second)==='no','T17 switch prevents restore');
unset($config['portal']['desktop_remember_enabled']);
$pdo->prepare('UPDATE portal_desktop_remembered SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE id=?')->execute([$second['id']]);
$pdo->prepare('UPDATE portal_desktop_remembered SET ended_at=UTC_TIMESTAMP()-INTERVAL 91 DAY WHERE id=?')->execute([$first['id']]);
portal_desktop_prune($pdo);
remembered_check(remembered_row($first)===[]&&remembered_ended($second,'expired')&&remembered_ended($other,'replaced')
    &&remembered_row($third)['state']==='active','T18 expire and retain only recent audit');
$root=$pdo;
foreach([[true,false],[false,false],[true,true],[false,true]] as [$whole,$withCookie]){
    if($withCookie){
        $presented=remembered_new();
        $_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]=$presented['token'];
    }
    $pdo=new class("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4",$user,$pass,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]) extends PDO {
        public bool $whole;
        public int $inserts=0;
        public function prepare(string $query,array $options=[]):PDOStatement|false{
            if(str_starts_with($query,'INSERT INTO portal_desktop_remembered')){
                $this->inserts++;
                if($this->whole)$this->rollBack();
                throw new PDOException('fixture');
            }
            return parent::prepare($query,$options);
        }
    };
    $pdo->whole=$whole;
    remembered_approve();
    unset($_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]);
    if($withCookie)remembered_check(remembered_ended($presented,'signed_out'),'ordinary approval retires the presented record after storage rollback');
    $receipt=$_SESSION['desktop_handoff_completed'];
    $q=$pdo->prepare("SELECT COUNT(*) FROM portal_desktop_handoffs WHERE handoff_id=? AND state='consumed' AND identity_json IS NULL");
    $q->execute([$receipt['handoff_id']]);
    remembered_check($pdo->inserts===1&&(int)$q->fetchColumn()===1&&portal_authenticated_context($pdo)!==null
        &&!isset($_SESSION['desktop_remembered'])&&portal_desktop_handoff_completed($pdo,$receipt['handoff_id']),'ordinary approval with unavailable storage');
    $pdo=$root;
}
$runtimeUser='remember_'.bin2hex(random_bytes(5));$runtimePass=bin2hex(random_bytes(24));
$account=$root->quote($runtimeUser)."@'%'";
$root->exec('CREATE USER '.$account.' IDENTIFIED BY '.$root->quote($runtimePass));
try{
    $root->exec('GRANT SELECT,INSERT,UPDATE ON `'.$schema.'`.* TO '.$account);
    foreach(['portal_desktop_handoffs','portal_desktop_bindings'] as $table)
        $root->exec('GRANT DELETE ON `'.$schema.'`.`'.$table.'` TO '.$account);
    $pdo=new PDO("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4",$runtimeUser,$runtimePass,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    [$expired]=remembered_pair();
    $pdo->prepare('UPDATE portal_desktop_handoffs SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE handoff_id=?')->execute([$expired]);
    $root->prepare('UPDATE portal_desktop_remembered SET ended_at=UTC_TIMESTAMP()-INTERVAL 91 DAY WHERE id=?')->execute([$second['id']]);
    $counts=portal_desktop_prune($pdo);
    $q=$pdo->prepare('SELECT COUNT(*) FROM portal_desktop_handoffs WHERE handoff_id=?');$q->execute([$expired]);
    remembered_check($counts['handoffs']>=1&&(int)$q->fetchColumn()===0&&remembered_ended($second,'expired'),'restricted cleanup completes handoffs');
    remembered_approve(false);
    remembered_check(portal_local_identity()!==null&&remembered_try($third)==='done','ordinary and saved sign-ins with table-specific grants');
}finally{$pdo=$root;$root->exec('DROP USER '.$account);}
remembered_check(remembered_try($third)==='done','stream starts with live record');
$stream=session_id();
portal_desktop_remembered_end($pdo,$third['id'],'signed_out');
remembered_check(portal_stream_authenticated_context($pdo,$stream)===null&&portal_local_identity()===null,'stream drops ended record');
$presented=remembered_new();
$_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]=$presented['token'];
$pdo->exec("CREATE TRIGGER test_forget BEFORE UPDATE ON portal_desktop_remembered FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
try{
    remembered_approve();
    remembered_check(portal_authenticated_context($pdo)!==null&&!isset($_SESSION['desktop_remembered']),'ordinary sign-in remains available during maintenance');
}finally{
    unset($_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]);
    $pdo->exec('DROP TRIGGER test_forget');
}
portal_destroy_session();
echo "PASS remembered desktop MySQL\n";
