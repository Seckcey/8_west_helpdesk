<?php
/** Isolated app copy and disposable database for the remembered desktop tests. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('SAFEHARBOR_WESTY_TEST_DISPOSABLE_SERVER')!=='1')exit(2);
ob_start();
$host=getenv('SAFEHARBOR_WESTY_TEST_HOST')?:exit(2);
$port=(int)(getenv('SAFEHARBOR_WESTY_TEST_PORT')?:3306);
$user=getenv('SAFEHARBOR_WESTY_TEST_USER')?:'root';
$pass=getenv('SAFEHARBOR_WESTY_TEST_PASS')?:'';
$schema='safeharbor_westy_test_remember_'.bin2hex(random_bytes(6));
$runtime=sys_get_temp_dir().'/'.$schema;
if(!mkdir($runtime,0700))throw new RuntimeException('Fixture directory unavailable');
$connect=static fn()=>new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$pass,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$pdo=$connect();
$pdo->exec('CREATE DATABASE '.$schema);
register_shutdown_function(static function()use($pdo,$schema,$runtime){
    if($pdo->inTransaction())$pdo->rollBack();
    $pdo->exec('DROP DATABASE '.$schema);
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($runtime,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file)
        $file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());
    rmdir($runtime);
});
$pdo->exec('USE '.$schema);
foreach(['tests','config','cache','sessions','public/portal'] as $part)mkdir($runtime.'/'.$part,0700,true);
function remembered_copy(string $source,string $target):void
{
    mkdir($target,0700);
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST) as $file){
        $to=$target.'/'.substr($file->getPathname(),strlen($source)+1);
        $file->isDir()?mkdir($to,0700):copy($file->getPathname(),$to);
    }
}
remembered_copy(__DIR__.'/../lib',$runtime.'/lib');
copy(__DIR__.'/portal_westy_fixture.php',$runtime.'/tests/portal_westy_fixture.php');
// Only the disposable copy simulates healthy cleanup and a local service peer.
file_put_contents($runtime.'/lib/desktop_cleanup_readiness.php','<?php function desktop_cleanup_available():bool{return true;}');
$adapter=$runtime.'/lib/portal_westy_desktop.php';
$copy=str_replace('function portal_desktop_transport(','function unused_desktop_transport(',file_get_contents($adapter),$n);
if($n!==1)throw new RuntimeException('Transport fixture unavailable');
file_put_contents($adapter,$copy.<<<'PHP'

function portal_desktop_transport(string $body,array $headers):array
{
    $request=json_decode($body,true,16,JSON_THROW_ON_ERROR);
    $action=$request['action'];
    if(!in_array($action,['preview','bind','sign_out'],true))throw new RuntimeException('Unexpected request');
    file_put_contents(__DIR__.'/../actions',$action."\n",FILE_APPEND);
    if($action==='sign_out'&&cfg('fixture_sign_out_status')===503)return ['status'=>503,'body'=>'{"ok":false}'];
    $result=['session_id'=>$request['input']['session_id'],'expires_at'=>time()+1800,'state'=>$action==='sign_out'?'revoked':'paired'];
    if($action==='preview')$result['device_name']=cfg('fixture_label');
    $seat=cfg('fixture_seat');
    if($seat!==null)$result['seat']=$seat;
    return ['status'=>200,'body'=>json_encode(['contract'=>PORTAL_DESKTOP_CONTEXT,'ok'=>true,'result'=>$result])];
}
PHP);
$devices=$runtime.'/lib/portal_devices.php';
$copy=str_replace('function portal_devices_transport(','function unused_devices_transport(',file_get_contents($devices),$n);
if($n!==1)throw new RuntimeException('Access fixture unavailable');
file_put_contents($devices,$copy.<<<'PHP'

function portal_devices_transport(string $endpoint,string $body,array $headers):array
{
    $request=json_decode($body,true);
    $item=cfg('fixture_access');
    if($request['action']==='access_list'&&($_SERVER['SCRIPT_NAME']??'')==='/portal/clients.php')
        return ['status'=>200,'body'=>json_encode(['contract'=>PORTAL_DEVICES_CONTEXT,
        'ok'=>true,'result'=>['items'=>[$item]]])];
    if($request['action']==='staff_pairing_scope'){
        $item=cfg('fixture_pairing');
        if(!$item)return ['status'=>403,'body'=>json_encode(['ok'=>false,'reason'=>'customer_access_unavailable'])];
    }elseif($request['action']==='access_resolve'){
        if(isset($GLOBALS['fixture_resolve']))return $GLOBALS['fixture_resolve']($request);
        if($request['input']['customer_id']!==$item['customer_id'])$item=cfg('fixture_pairing');
        if(!$item||$request['input']['customer_id']!==$item['customer_id'])throw new RuntimeException('Unexpected client');
    }else throw new RuntimeException('Unexpected access request');
    return ['status'=>200,'body'=>json_encode(['contract'=>PORTAL_DEVICES_CONTEXT,'ok'=>true,
        'result'=>['item'=>$item,'automatic'=>cfg('fixture_automatic',false)]])];
}
PHP);
require $runtime.'/tests/portal_westy_fixture.php';
require_once $runtime.'/lib/portal_desktop_sessions.php';
portal_westy_fixture_sql($pdo,__DIR__.'/../db/schema.sql');
[$context,$otherContext]=portal_westy_fixture_seed($pdo);
$identity=$context['identity'];
$pdo->prepare("INSERT INTO suite_customer_sync_bindings(tenant_id,customer_id,client_id,source_version,display_name,status,last_event_id,last_occurred_at,last_request_sha256)
    VALUES(?,?,?,1,?,'active',?,UTC_TIMESTAMP(),?)")->execute([$identity['tenant_id'],sprintf('00000000-0000-4000-8000-%012d',$identity['client_id']),
    $identity['client_id'],$context['binding']['client_name'],sprintf('00000000-0000-4000-8000-%012d',100+$identity['client_id']),bin2hex(random_bytes(32))]);
$config=['app_env'=>'dev','force_https'=>false,'fixture_seat'=>bin2hex(random_bytes(32)),'fixture_label'=>bin2hex(random_bytes(8)),
    'desktop_companion'=>['endpoint'=>PORTAL_DESKTOP_ENDPOINT,'service_secret'=>bin2hex(random_bytes(32))],
    'db'=>['host'=>$host,'port'=>$port,'user'=>$user,'pass'=>$pass,'name'=>$schema,'charset'=>'utf8mb4'],
    'portal'=>['enabled'=>true,'issuer'=>'https://id.example.test','client_id'=>'fixture','client_secret'=>bin2hex(random_bytes(32)),
        'redirect_uri'=>'https://example.test/portal/callback.php','cookie_secure'=>true,'revocation_cache_dir'=>$runtime.'/cache']];
function db():PDO{global $pdo;return $pdo;}
function cfg(string $key,mixed $default=null):mixed{
    global $config;$v=$config;
    foreach(explode('.',$key) as $k){if(!is_array($v)||!array_key_exists($k,$v))return $default;$v=$v[$k];}
    return $v;
}
function remembered_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL '.$label);}
function remembered_proof(string $pair):string{return hash_hmac('sha256','westy-companion-portal-proof-v1:'.$pair,cfg('desktop_companion.service_secret'));}
function remembered_feed(array $authorized,array $revoked=[]):void{
    global $runtime;
    (new EightWest\Id\FileRevocationCache($runtime.'/cache'))->save("https://id.example.test/oauth/revocations.php\0fixture",
        ['fetched_at'=>time(),'generated_at'=>time(),'count'=>count($revoked),'authorization_count'=>count($authorized),
         'revoked'=>$revoked,'authorizations'=>$authorized]);
}
remembered_feed([$identity['subject']=>$identity['session_version']]);

function remembered_staff(array $client):array{
    global $identity;
    $person=$identity;
    $person['role']='owner';
    $person['identity_tenant_slug']='fixture';
    $person['binding_id']=$client['identity']['binding_id'];
    $person['client_id']=$client['identity']['client_id'];
    $person['customer_access']=['provider_slug'=>$client['binding']['provider_tenant_slug'],
        'customer_id'=>sprintf('00000000-0000-4000-8000-%012d',$person['client_id']),
        'identity_tenant_slug'=>$client['identity']['identity_tenant_slug'],'role'=>'client_owner',
        'access'=>['reference'=>bin2hex(random_bytes(16)),'generation'=>1,'identity_tenant_slug'=>'fixture','identity_role'=>'owner']];
    return $person;
}
