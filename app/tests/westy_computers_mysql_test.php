<?php
declare(strict_types=1);
require __DIR__.'/desktop_remembered_fixture.php';
session_save_path($runtime.'/sessions');
portal_session_start();
$_SESSION[PORTAL_SESSION_KEY]=$identity;

$save=static function(array $changes=[],?string $seat=null)use($pdo,$identity):array{
    $person=array_replace($identity,$changes);
    $pair=bin2hex(random_bytes(16));
    $name=bin2hex(random_bytes(8));
    $pdo->beginTransaction();
    $saved=portal_desktop_remembered_create($pdo,$person,$seat??bin2hex(random_bytes(32)),$pair,$name);
    $pdo->commit();
    return $saved+['name'=>$name,'pair'=>$pair,'scope'=>[$person['tenant_id'],$person['client_id'],$person['binding_id'],$person['subject']]];
};
$where='id=? AND tenant_id=? AND client_id=? AND binding_id=? AND subject=?';
$read=static function(array $saved)use($pdo,$where):array{
    $q=$pdo->prepare("SELECT state,end_reason,ended_at,token_hash,authority_json,last_pairing_id FROM portal_desktop_remembered WHERE $where");
    $q->execute([$saved['id'],...$saved['scope']]);
    return $q->fetch();
};
$own=$save();
$other=[];
foreach(['tenant_id','client_id','binding_id','subject'] as $field){
    $other[]=$save([$field=>$field==='subject'?$identity['subject'].'1':$identity[$field]+1]);
}
$expired=$save();
$pdo->prepare("UPDATE portal_desktop_remembered SET expires_at=UTC_TIMESTAMP() WHERE $where")
    ->execute([$expired['id'],...$expired['scope']]);
$ended=$save();
portal_desktop_remembered_end($pdo,$ended['id'],'signed_out');
$list=portal_desktop_remembered_list($pdo,$context);
remembered_check(array_column($list,'name')===[$own['name']],'L1 personal active sign-ins');
$delegated=$context;
$delegated['identity']['customer_access']=[];
remembered_check(portal_desktop_remembered_list($pdo,$delegated)===[],'L1 customer access');
require_once $runtime.'/lib/portal_render.php';
ob_start();
portal_shell_start($delegated);
$menu=ob_get_clean();
remembered_check(!str_contains($menu,'/portal/westy-computers.php'),'L1 customer access menu');

$calls=[];
$transport=static function(string $body,array $headers)use(&$calls,$pdo):array{
    $request=json_decode($body,true,16,JSON_THROW_ON_ERROR);
    $calls[]=[$request['action'],$request['input']['session_id'],$pdo->inTransaction()];
    return portal_desktop_transport($body,$headers);
};
$reference=portal_desktop_remembered_reference($own['id']);
remembered_check(hash_equals(hash_hmac('sha256',(string)$own['id'],portal_csrf_token()),$reference),'L3 session reference');
portal_destroy_session();
portal_session_start();
$_SESSION[PORTAL_SESSION_KEY]=$identity;
remembered_check(portal_desktop_remembered_sign_out($pdo,$context,$reference,$transport)===null
    &&$read($own)['state']==='active','L3 new session');
foreach([...$other,$expired,$ended] as $row){
    $before=$read($row);
    remembered_check(portal_desktop_remembered_sign_out($pdo,$context,portal_desktop_remembered_reference($row['id']),$transport)===null
        &&$read($row)===$before,'L3 personal selection');
}
$reference=portal_desktop_remembered_reference($own['id']);
remembered_check(portal_desktop_remembered_sign_out($pdo,$delegated,$reference,$transport)===null
    &&$calls===[]&&$read($own)['state']==='active','L3 direct sign-in only');
$result=portal_desktop_remembered_sign_out($pdo,$context,$reference,$transport);
$row=$read($own);
remembered_check($result===['name'=>$own['name'],'connection_ended'=>true]
    &&$row['state']==='ended'&&$row['end_reason']==='signed_out_remote'&&$row['ended_at']!==null
    &&$row['token_hash']===null&&$row['authority_json']===null
    &&$calls===[['sign_out',$own['pair'],false]],'L2 end then sign out');
remembered_check(portal_desktop_remembered_sign_out($pdo,$context,$reference,$transport)===null
    &&count($calls)===1&&$read($own)===$row,'L5 repeated selection');
$_SESSION['desktop_companion_session']=$own['pair'];
$_SESSION['desktop_remembered']=['id'=>$own['id'],'expires_at'=>$own['expires_at']];
remembered_check(portal_authenticated_context($pdo)===null,'L2 marked session ends');

portal_session_start();
$_SESSION[PORTAL_SESSION_KEY]=$identity;
$next=$save();
$newPair=bin2hex(random_bytes(16));
portal_desktop_attach($pdo,$context,bin2hex(random_bytes(16)));
remembered_check($read($next)['last_pairing_id']===$next['pair'],'L6 ordinary attach');
foreach($other as $foreign){
    $before=$read($foreign);
    $_SESSION['desktop_remembered']=['id'=>$foreign['id'],'expires_at'=>$foreign['expires_at']];
    portal_desktop_attach($pdo,$context,bin2hex(random_bytes(16)));
    remembered_check($read($foreign)===$before&&$read($next)['last_pairing_id']===$next['pair'],'L6 marker belongs to another person');
}
$_SESSION['desktop_remembered']=['id'=>$next['id'],'expires_at'=>$next['expires_at']];
remembered_check(portal_authenticated_context($pdo)!==null,'L6 live marker');
$pdo->exec("CREATE TRIGGER test_attach BEFORE UPDATE ON portal_desktop_remembered FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
$logPath=$runtime.'/attach.log';
$previousLog=ini_set('error_log',$logPath);
try{$attached=portal_desktop_attach($pdo,$context,$newPair);}
finally{ini_set('error_log',$previousLog);}
$pdo->exec('DROP TRIGGER test_attach');
remembered_check(is_file($logPath)&&count(file($logPath))===1
    &&preg_match('/westy_remembered .*reason=pairing_write_failed record=0 client=0$/',file_get_contents($logPath))===1,
    'L6 one anonymous pairing write event');
remembered_check($attached['session_id']===$newPair&&$_SESSION['desktop_companion_session']===$newPair
    &&$read($next)['last_pairing_id']===$next['pair'],'L6 attach independent of saved sign-in write');
portal_desktop_attach($pdo,$context,$newPair);
unset($_SESSION['desktop_remembered'],$_SESSION['desktop_companion_session']);
$config['portal']['desktop_remember_enabled']=false;
remembered_check(array_column(portal_desktop_remembered_list($pdo,$context),'name')===[$next['name']],'L8 list with saving off');
$result=portal_desktop_remembered_sign_out($pdo,$context,portal_desktop_remembered_reference($next['id']),$transport);
remembered_check($result===['name'=>$next['name'],'connection_ended'=>true]&&$read($next)['end_reason']==='signed_out_remote'
    &&$calls===[['sign_out',$own['pair'],false],['sign_out',$newPair,false]],'L6/L8 latest pairing with saving off');

$config['portal']['desktop_remember_enabled']=true;
$saved=$save([],cfg('fixture_seat'));
portal_destroy_session();
$restoredPair=bin2hex(random_bytes(16));
$handoff=portal_desktop_handoff_create($pdo,$restoredPair);
remembered_check(portal_desktop_remembered_resume($pdo,$handoff,remembered_proof($restoredPair),$saved['token'])==='done',
    'L6 restore sign-in');
$before=$read($saved);
remembered_check(portal_desktop_remembered_sign_out($pdo,$context,portal_desktop_remembered_reference($saved['id']),$transport)===null
    &&$read($saved)===$before&&count($calls)===2,'L3 current computer uses local sign-out');
portal_destroy_session();
portal_session_start();
$_SESSION[PORTAL_SESSION_KEY]=$identity;
$result=portal_desktop_remembered_sign_out($pdo,$context,portal_desktop_remembered_reference($saved['id']),$transport);
remembered_check($result===['name'=>$saved['name'],'connection_ended'=>true]&&count($calls)===3
    &&$calls[2]===['sign_out',$restoredPair,false],'L6 restored pairing');
echo "PASS Westy computers MySQL\n";
