<?php
/** A saved sign-in requires a new handoff, native proof and two checks of the service's seat. */
declare(strict_types=1);
require_once __DIR__.'/utf8.php';

const PORTAL_DESKTOP_REMEMBERED_COOKIE='safeharbor_westy_pc';
const PORTAL_DESKTOP_REMEMBERED_MAX_SECONDS=15552000;
const PORTAL_DESKTOP_REMEMBERED_STEP_SECONDS=86400;

function portal_desktop_remembered_installed(PDO $pdo):bool
{
    static $installed;
    $installed??=new WeakMap();
    if(isset($installed[$pdo]))return $installed[$pdo];
    try{$pdo->query('SELECT token_hash FROM portal_desktop_remembered LIMIT 0');}
    catch(PDOException $error){
        if(($error->errorInfo[1]??0)===1146||($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
            &&str_contains($error->getMessage(),'no such table')))return $installed[$pdo]=false;
        throw $error;
    }
    return $installed[$pdo]=true;
}

function portal_desktop_remembered_enabled(PDO $pdo):bool
{
    if(!function_exists('cfg')||cfg('portal.desktop_remember_enabled',true)!==true)return false;
    try{return portal_desktop_remembered_installed($pdo);}
    catch(PDOException){return false;}
}

function portal_desktop_remembered_renews():bool
{return function_exists('cfg')&&cfg('portal.desktop_remember_renew_enabled',true)===true;}

function portal_desktop_remembered_staff_enabled():bool
{
    return function_exists('cfg')&&cfg('portal.desktop_remember_enabled',true)===true
        &&cfg('portal.desktop_remember_staff_enabled',true)===true;
}

/** Idle and maximum lifetime in seconds. */
function portal_desktop_remembered_limits(bool $staff):array
{
    if(!$staff)return [PORTAL_DESKTOP_AUTHORITY_SECONDS,PORTAL_DESKTOP_REMEMBERED_MAX_SECONDS];
    $idle=cfg('portal.desktop_remember_staff_idle_days');
    $max=cfg('portal.desktop_remember_staff_max_days');
    return [max(1,min(30,is_int($idle)?$idle:30))*86400,
        max(1,min(180,is_int($max)?$max:180))*86400];
}

function portal_desktop_remembered_limit(string $createdAt,bool $staff=false):int
{return strtotime($createdAt.' UTC')+portal_desktop_remembered_limits($staff)[1];}

function portal_desktop_remembered_staff_deadline(array $row):int
{
    [$idle,$max]=portal_desktop_remembered_limits(true);
    return min(strtotime($row['expires_at'].' UTC'),strtotime($row['created_at'].' UTC')+$max,
        strtotime(($row['last_used_at']??$row['created_at']).' UTC')+$idle);
}

function portal_desktop_remembered_can_move(int $expires,int $limit,bool $staff=false):bool
{return $staff?$limit>$expires:$limit-$expires>=PORTAL_DESKTOP_REMEMBERED_STEP_SECONDS;}

function portal_desktop_remembered_renewed(array $row,array $authority,int $now):?array
{
    if($authority['expires_at']<=$now)return null;
    $staff=isset($authority['customer_access']);
    [$idle,$max]=portal_desktop_remembered_limits($staff);
    $limit=portal_desktop_remembered_limit($row['created_at'],$staff);
    if($limit>$now+$max)return null;
    $expires=min($now+$idle,$limit);
    // Enforce a shorter staff limit even when extensions are disabled.
    $shorter=$staff&&$expires<$authority['expires_at'];
    if(!$shorter&&(!portal_desktop_remembered_renews()
        ||!portal_desktop_remembered_can_move($authority['expires_at'],$expires,$staff)))return null;
    $authority['issued_at']=$now;
    $authority['expires_at']=$expires;
    return $authority;
}

function portal_desktop_remembered_hex(mixed $value):bool
{return is_string($value)&&preg_match('/\A[a-f0-9]{64}\z/D',$value)===1;}

function portal_desktop_remembered_eligible(array $identity,bool $webOnly,?string $seat,bool $explicit=false):bool
{
    return !$webOnly&&portal_desktop_remembered_hex($seat)&&(!array_key_exists('customer_access',$identity)
        ||($explicit&&portal_desktop_remembered_staff_enabled()&&portal_access_shape($identity['customer_access'],$identity)));
}

function portal_desktop_remembered_days(int $expires,?int $now=null):int
{return max(1,(int)ceil(($expires-($now??time()))/86400));}

function portal_desktop_remembered_cookie(?string $token,int $expires):void
{
    setcookie(PORTAL_DESKTOP_REMEMBERED_COOKIE,$token??'',[
        'expires'=>$token===null?time()-42000:$expires,'path'=>'/portal/',
        'secure'=>session_get_cookie_params()['secure'],'httponly'=>true,'samesite'=>'Strict',
    ]);
}

function portal_desktop_remembered_log(string $event,string $reason,int $id,int $client):void
{
    $line="[safeharbor-portal] westy_remembered event=$event reason=$reason record=$id client=$client";
    error_log($line.($reason==='seat_mismatch'?' severity=warning':''));
}

/** Bind the form to the same saved cookie even after the short session has closed. */
function portal_desktop_remembered_logout_proof(string $csrf,string $cookie):string
{
    return hash_hmac('sha256',"desktop-logout-v1\n".$csrf,$cookie);
}

/** Called inside the handoff or sign-out transaction. */
function portal_desktop_remembered_forget(PDO $pdo,string $cookie):void
{
    $q=$pdo->prepare("SELECT id FROM portal_desktop_remembered WHERE token_hash=? AND state='active' FOR UPDATE");
    $q->execute([hash('sha256',$cookie)]);
    $id=$q->fetchColumn();
    if($id!==false)portal_desktop_remembered_end($pdo,(int)$id,'signed_out');
}

const PORTAL_DESKTOP_REMEMBERED_END_SQL="UPDATE portal_desktop_remembered SET state='ended',token_hash=NULL,
    authority_json=NULL,end_reason=?,ended_at=UTC_TIMESTAMP() WHERE id=? AND state='active'";

function portal_desktop_remembered_end(PDO $pdo,int $id,string $reason):bool
{
    $q=$pdo->prepare(PORTAL_DESKTOP_REMEMBERED_END_SQL);
    $q->execute([$reason,$id]);
    if(!$q->rowCount())return false;
    $q=$pdo->prepare('SELECT client_id FROM portal_desktop_remembered WHERE id=?');
    $q->execute([$id]);
    portal_desktop_remembered_log('ended',$reason,$id,(int)$q->fetchColumn());
    return true;
}

const PORTAL_DESKTOP_REMEMBERED_STAFF_SQL="JSON_CONTAINS_PATH(authority_json,'one','$.customer_access')";
const PORTAL_DESKTOP_REMEMBERED_PERSON_SQL='tenant_id=? AND client_id=? AND binding_id=? AND subject=? AND '
    .PORTAL_DESKTOP_REMEMBERED_STAFF_SQL.'=?';

/** Keep direct and provider staff sign-ins separate even for the same subject. */
function portal_desktop_remembered_person(array $context):?array
{
    $identity=$context['identity'];
    $staff=array_key_exists('customer_access',$identity);
    if($staff&&!portal_access_shape($identity['customer_access'],$identity))return null;
    return [$identity['tenant_id'],$identity['client_id'],$identity['binding_id'],$identity['subject'],(int)$staff];
}

function portal_desktop_remembered_other_count(PDO $pdo,array $context):int
{
    $identity=$context['identity'];
    if(!isset($identity['customer_access'])||portal_desktop_remembered_person($context)===null
        ||!portal_desktop_remembered_installed($pdo))return 0;
    $q=$pdo->prepare("SELECT COUNT(*) FROM portal_desktop_remembered WHERE tenant_id=? AND subject=? AND client_id<>?
        AND state='active' AND expires_at>UTC_TIMESTAMP() AND ".PORTAL_DESKTOP_REMEMBERED_STAFF_SQL."
        AND TIMESTAMPDIFF(SECOND,COALESCE(last_used_at,created_at),UTC_TIMESTAMP())<?
        AND TIMESTAMPDIFF(SECOND,created_at,UTC_TIMESTAMP())<?");
    $q->execute([$identity['tenant_id'],$identity['subject'],$identity['client_id'],...portal_desktop_remembered_limits(true)]);
    return (int)$q->fetchColumn();
}

function portal_desktop_remembered_reference(int $id):string
{
    return hash_hmac('sha256',(string)$id,portal_csrf_token());
}

function portal_desktop_remembered_list(PDO $pdo,array $context):array
{
    $person=portal_desktop_remembered_person($context);
    if($person===null||!portal_desktop_remembered_installed($pdo))return [];
    $q=$pdo->prepare('SELECT id,device_name,created_at,last_used_at,expires_at FROM portal_desktop_remembered WHERE '
        .PORTAL_DESKTOP_REMEMBERED_PERSON_SQL." AND state='active' AND expires_at>UTC_TIMESTAMP() ORDER BY created_at DESC,id DESC");
    $q->execute($person);
    $items=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        if(isset($context['identity']['customer_access'])){
            $deadline=portal_desktop_remembered_staff_deadline($row);
            if($deadline<=time())continue;
            $row['expires_at']=gmdate('Y-m-d H:i:s',$deadline);
        }
        $id=(int)$row['id'];
        $name=trim($row['device_name']);
        $items[]=['id'=>$id,'reference'=>portal_desktop_remembered_reference($id),'name'=>$name===''?'A Windows computer':$name,
            'current'=>($_SESSION['desktop_remembered']['id']??null)===$id,
            'created_at'=>$row['created_at'],'last_used_at'=>$row['last_used_at'],'expires_at'=>$row['expires_at']];
    }
    return $items;
}

/** @return array{name:string,connection_ended:bool}|null */
function portal_desktop_remembered_sign_out(PDO $pdo,array $context,string $reference,?callable $transport=null):?array
{
    if(!portal_desktop_remembered_hex($reference)||$pdo->inTransaction())return null;
    $person=portal_desktop_remembered_person($context);
    if($person===null)return null;
    $selected=null;
    foreach(portal_desktop_remembered_list($pdo,$context) as $item){
        if(!$item['current']&&hash_equals($item['reference'],$reference)){
            $selected=$item;
            break;
        }
    }
    if($selected===null)return null;
    $id=$selected['id'];
    $client=$context['identity']['client_id'];
    $scope=PORTAL_DESKTOP_REMEMBERED_PERSON_SQL.' AND expires_at>UTC_TIMESTAMP()';
    try{
        $pdo->beginTransaction();
        $q=$pdo->prepare("SELECT last_pairing_id FROM portal_desktop_remembered WHERE id=? AND state='active' AND "
            .$scope.' FOR UPDATE');
        $q->execute([$id,...$person]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row){$pdo->rollBack();return null;}
        $end=$pdo->prepare(PORTAL_DESKTOP_REMEMBERED_END_SQL.' AND '.$scope);
        $end->execute(['signed_out_remote',$id,...$person]);
        if($end->rowCount()!==1){$pdo->rollBack();return null;}
        $pdo->commit();
    }catch(Throwable){
        if($pdo->inTransaction())$pdo->rollBack();
        return null;
    }
    portal_desktop_remembered_log('ended','signed_out_remote',$id,$client);
    $confirmed=false;
    $pair=$row['last_pairing_id'];
    if(portal_desktop_id($pair)){
        try{
            $reply=portal_desktop_request($context,'sign_out',['session_id'=>$pair],$transport);
            $confirmed=in_array($reply['state']??null,['revoked','expired'],true);
        }catch(Throwable){
            // The saved sign-in has already ended.
        }
    }
    if(!$confirmed)portal_desktop_remembered_log('refused','remote_sign_out_unconfirmed',$id,$client);
    return ['name'=>$selected['name'],'connection_ended'=>$confirmed];
}

/** @return array{id:int,token:string,expires_at:int,limit:int} Only the consuming Companion receives the token. */
function portal_desktop_remembered_create(PDO $pdo,array $authority,string $seat,string $pairing,string $deviceName):array
{
    $staff=array_key_exists('customer_access',$authority);
    [$idle,$max]=portal_desktop_remembered_limits($staff);
    if(!$pdo->inTransaction()||!portal_desktop_remembered_enabled($pdo)
        ||!portal_desktop_remembered_eligible($authority,false,$seat,$staff)||!portal_desktop_id($pairing)
        ||!portal_identity_shape_valid($authority,time())||$authority['expires_at']>time()+min($idle,$max)
        ||$authority['expires_at']-$authority['issued_at']>PORTAL_SESSION_MAX_SECONDS+$idle)
        throw new PortalDesktopException('sign_in',401);
    $hash=hash('sha256',$seat);
    $q=$pdo->prepare("SELECT id,tenant_id,client_id,binding_id,subject,expires_at<=UTC_TIMESTAMP() AS expired,
        ".PORTAL_DESKTOP_REMEMBERED_STAFF_SQL." AS staff,
        JSON_UNQUOTE(JSON_EXTRACT(authority_json,'$.customer_access.access.reference')) AS access_reference
        FROM portal_desktop_remembered WHERE seat_hash=? AND state='active' ORDER BY created_at DESC,id DESC FOR UPDATE");
    $q->execute([$hash]);$kept=0;
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        if($row['expired'])portal_desktop_remembered_end($pdo,(int)$row['id'],'expired');
        elseif($row['subject']!==$authority['subject']||(int)$row['binding_id']!==$authority['binding_id']
            ||(bool)$row['staff']!==$staff||($staff&&$row['access_reference']!==$authority['customer_access']['access']['reference'])
            ||(int)$row['client_id']!==$authority['client_id']||(int)$row['tenant_id']!==$authority['tenant_id']||++$kept>2)
            portal_desktop_remembered_end($pdo,(int)$row['id'],'replaced');
    }
    $token=bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO portal_desktop_remembered
        (token_hash,seat_hash,tenant_id,client_id,binding_id,subject,session_version,authority_json,device_name,last_pairing_id,created_at,expires_at)
        VALUES(?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),?)')
        ->execute([hash('sha256',$token),$hash,$authority['tenant_id'],$authority['client_id'],$authority['binding_id'],
            $authority['subject'],$authority['session_version'],json_encode($authority,JSON_THROW_ON_ERROR),
            mb_substr(utf8_clean($deviceName),0,200),$pairing,gmdate('Y-m-d H:i:s',$authority['expires_at'])]);
    $id=(int)$pdo->lastInsertId();
    $q=$pdo->prepare('SELECT created_at FROM portal_desktop_remembered WHERE id=? AND tenant_id=?');
    $q->execute([$id,$authority['tenant_id']]);
    $limit=portal_desktop_remembered_limit($q->fetchColumn(),$staff);
    portal_desktop_remembered_log('created','approved',$id,$authority['client_id']);
    return ['id'=>$id,'token'=>$token,'expires_at'=>$authority['expires_at'],'limit'=>$limit];
}

function portal_desktop_remembered_session_live(PDO $pdo):bool
{
    if(!array_key_exists('desktop_remembered',$_SESSION))return true;
    $marker=$_SESSION['desktop_remembered'];$identity=$_SESSION[PORTAL_SESSION_KEY]??null;
    if(!is_array($marker)||!is_int($marker['id']??null)||!is_int($marker['expires_at']??null)
        ||$marker['expires_at']<=time()||!is_array($identity)
        ||!isset($_SESSION['desktop_companion_session'])||cfg('portal.desktop_remember_enabled',true)!==true)return false;
    $person=portal_desktop_remembered_person(['identity'=>$identity]);
    $staff=isset($identity['customer_access']);
    if($person===null||($staff&&!portal_desktop_remembered_staff_enabled()))return false;
    try{
        $fields=$staff?'created_at,last_used_at,expires_at,authority_json':'1';
        $q=$pdo->prepare("SELECT $fields FROM portal_desktop_remembered WHERE id=? AND ".PORTAL_DESKTOP_REMEMBERED_PERSON_SQL."
            AND session_version=? AND state='active' AND expires_at>=? AND expires_at>UTC_TIMESTAMP()");
        $q->execute([$marker['id'],...$person,$identity['session_version'],gmdate('Y-m-d H:i:s',$marker['expires_at'])]);
        if(!$staff)return (bool)$q->fetchColumn();
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||portal_desktop_remembered_staff_deadline($row)<=time())return false;
        $stored=json_decode($row['authority_json'],true,16)['customer_access']??null;
        return portal_access_shape($stored,$identity)&&portal_access_same($identity['customer_access'],$stored);
    }catch(PDOException){return false;}
}

function portal_desktop_remembered_prune(PDO $pdo):array
{
    if(!portal_desktop_remembered_installed($pdo))return [];
    $q=$pdo->prepare("SELECT id FROM portal_desktop_remembered WHERE state='active' AND
        (expires_at<=UTC_TIMESTAMP() OR (".PORTAL_DESKTOP_REMEMBERED_STAFF_SQL." AND
            (TIMESTAMPDIFF(SECOND,COALESCE(last_used_at,created_at),UTC_TIMESTAMP())>=?
            OR TIMESTAMPDIFF(SECOND,created_at,UTC_TIMESTAMP())>=?))) ORDER BY expires_at LIMIT 100");
    $q->execute(portal_desktop_remembered_limits(true));
    $ids=$q->fetchAll(PDO::FETCH_COLUMN);
    foreach($ids as $id)portal_desktop_remembered_end($pdo,(int)$id,'expired');
    $deleted=$pdo->exec("DELETE FROM portal_desktop_remembered WHERE state='ended' AND ended_at<UTC_TIMESTAMP()-INTERVAL 90 DAY
        ORDER BY ended_at LIMIT 100");
    return ['remembered_expired'=>count($ids),'remembered_deleted'=>$deleted];
}

/** Never install unverified JSON in the session, even temporarily. */
function portal_desktop_remembered_authority(array $row):?array
{
    $authority=json_decode($row['authority_json'],true,16);
    if(!is_array($authority)||!portal_identity_shape_valid($authority,time())
        ||$authority['issued_at']>time()||$authority['expires_at']!==strtotime($row['expires_at'].' UTC')
        ||$authority['expires_at']-$authority['issued_at']>PORTAL_SESSION_MAX_SECONDS+PORTAL_DESKTOP_AUTHORITY_SECONDS
        ||$authority['subject']!==$row['subject']||$authority['session_version']!==$row['session_version'])return null;
    foreach(['tenant_id','client_id','binding_id'] as $key)if($authority[$key]!==(int)$row[$key])return null;
    return $authority;
}

/** Leave the pending handoff available to ordinary browser approval. */
function portal_desktop_remembered_refuse(PDO $pdo,array $row,?bool &$kept,string $reason,bool $end=false,string $result='no'):string
{
    $ended=$end&&portal_desktop_remembered_end($pdo,(int)$row['id'],$reason);
    $pdo->commit();
    $kept=!$ended;
    if($end)portal_desktop_remembered_cookie(null,0);
    portal_desktop_remembered_log('refused',$reason,(int)$row['id'],(int)$row['client_id']);
    return $result;
}

function portal_desktop_remembered_extend(PDO $pdo,string $handoff,int $id,string $cookie):void
{
    $q=$pdo->prepare("UPDATE portal_desktop_handoffs SET expires_at=LEAST(created_at+INTERVAL 25 MINUTE,
        GREATEST(expires_at,UTC_TIMESTAMP()+INTERVAL 5 MINUTE))
        WHERE handoff_id=? AND browser_session_hash=? AND state='pending' AND expires_at>UTC_TIMESTAMP()
        AND EXISTS (SELECT 1 FROM portal_desktop_remembered WHERE id=? AND token_hash=?
            AND state='active' AND expires_at>UTC_TIMESTAMP())");
    $q->execute([$handoff,hash('sha256',session_id()),$id,hash('sha256',$cookie)]);
}

function portal_desktop_remembered_resume(PDO $pdo,string $handoff,mixed $proof,mixed $cookie,
    ?callable $revocationCheck=null,?callable $transport=null,?bool &$kept=null,?int &$wait=null):string
{
    $kept=null;$wait=null;
    if(!portal_desktop_remembered_hex($cookie)||!portal_desktop_id($handoff)
        ||($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')!=='same-origin'
        ||!portal_desktop_remembered_enabled($pdo)||session_status()!==PHP_SESSION_ACTIVE
        ||isset($_SESSION[PORTAL_SESSION_KEY])||$pdo->inTransaction()){
        return 'no';
    }

    $installed=false;$bound=false;$row=[];
    try{
        // The final binding recheck must see changes committed during the two service calls.
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        $q=$pdo->prepare("SELECT * FROM portal_desktop_handoffs WHERE handoff_id=? AND browser_session_hash=?
            AND state='pending' AND expires_at>UTC_TIMESTAMP() FOR UPDATE");
        $q->execute([$handoff,hash('sha256',session_id())]);$pending=$q->fetch(PDO::FETCH_ASSOC);
        if(!$pending||!portal_desktop_companion_proof_valid($pending['pairing_id'],$proof)){
            $pdo->rollBack();return 'no';
        }
        $pair=$pending['pairing_id'];
        $q=$pdo->prepare("SELECT *,expires_at<=UTC_TIMESTAMP() AS expired,".PORTAL_DESKTOP_REMEMBERED_STAFF_SQL." AS staff,
            attempt_window_at IS NULL OR attempt_window_at<=UTC_TIMESTAMP()-INTERVAL 1 HOUR AS new_window
            FROM portal_desktop_remembered WHERE token_hash=? AND state='active' FOR UPDATE");
        $q->execute([hash('sha256',$cookie)]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row){
            $pdo->rollBack();portal_desktop_remembered_cookie(null,0);
            $kept=false;
            portal_desktop_remembered_log('refused','unknown',0,0);return 'no';
        }
        $id=(int)$row['id'];
        $staff=(bool)$row['staff'];
        $deadline=$staff?portal_desktop_remembered_staff_deadline($row):strtotime($row['expires_at'].' UTC');
        if($row['expired']||$deadline<=time())
            return portal_desktop_remembered_refuse($pdo,$row,$kept,'expired',true);
        if($staff&&!portal_desktop_remembered_staff_enabled())
            return portal_desktop_remembered_refuse($pdo,$row,$kept,'disabled');
        if(!$row['new_window']&&(int)$row['attempt_count']>=12){
            portal_desktop_remembered_extend($pdo,$handoff,$id,$cookie);
            $result=portal_desktop_remembered_refuse($pdo,$row,$kept,'rate_limit');
            $wait=60;return $result;
        }
        $pdo->prepare($row['new_window']
            ?'UPDATE portal_desktop_remembered SET attempt_count=1,attempt_window_at=UTC_TIMESTAMP() WHERE id=?'
            :'UPDATE portal_desktop_remembered SET attempt_count=attempt_count+1 WHERE id=?')->execute([$id]);

        $authority=portal_desktop_remembered_authority($row);
        if($authority===null)return portal_desktop_remembered_refuse($pdo,$row,$kept,'invalid',true);
        $feed=$revocationCheck??[portal_oidc_client(),'isRevoked'];
        $check=static function(string $subject,string $version)use($feed,&$revoked):bool{
            $revoked=$feed($subject,$version);
            if(!is_bool($revoked))throw new PortalIdentityUnavailableException();
            return $revoked;
        };
        if($check($authority['subject'],$authority['session_version']))
            return portal_desktop_remembered_refuse($pdo,$row,$kept,'id_changed',true);
        if($staff){
            $access=portal_access_explicit_state($authority);
            if($access==='unknown')throw new PortalIdentityUnavailableException();
            if($access==='ended')return portal_desktop_remembered_refuse($pdo,$row,$kept,'access_ended',true);
            $binding=portal_access_selected_binding($pdo,$authority);
        }else $binding=portal_identity_binding($pdo,$authority);
        if($binding===null)return portal_desktop_remembered_refuse($pdo,$row,$kept,'access_ended',true);
        $context=['identity'=>$authority,'binding'=>$binding];
        try{
            foreach(['preview','bind'] as $action){
                $state=$action==='preview'?portal_desktop_request($context,'preview',['session_id'=>$pair],$transport)
                    :portal_desktop_bind($pdo,$context,$pair,$transport,$bound);
                if(($state['session_id']??null)!==$pair)throw new PortalDesktopException('invalid_response');
                if(!portal_desktop_remembered_hex($state['seat']??null)||!hash_equals($row['seat_hash'],hash('sha256',$state['seat']))){
                    $mismatch=portal_desktop_remembered_hex($state['seat']??null);
                    if($bound)$pdo->exec('ROLLBACK TO SAVEPOINT before_bind');
                    return portal_desktop_remembered_refuse($pdo,$row,$kept,$mismatch?'seat_mismatch':'no_seat',$mismatch,$bound?'reconnect':'no');
                }
                if(!$bound)$pdo->exec('SAVEPOINT before_bind');
                if($bound&&$state['expires_at']<=time())throw new PortalDesktopException('invalid_response');
            }
        }catch(PortalDesktopException $error){
            if($bound)throw $error;
            if($error->requestRejected&&$error->status>=400&&$error->status<500){
                if(($staff&&$error->reason==='customer_access_changed')
                    ||in_array($error->reason,['actor_unavailable','read_only','device_unavailable','device_reassigned','wrong_company','customer_unavailable'],true))
                    return portal_desktop_remembered_refuse($pdo,$row,$kept,$error->reason,true);
                if(in_array($error->reason,['session_unavailable','session_expired','pairing_already_used'],true)){
                    return portal_desktop_remembered_refuse($pdo,$row,$kept,$error->reason);
                }
            }
            throw $error;
        }

        if($staff&&$deadline<=time())throw new PortalDesktopException('sign_in');
        $renewed=portal_desktop_remembered_renewed($row,$authority,time());
        if($renewed!==null){
            $q=$pdo->prepare("UPDATE portal_desktop_remembered SET expires_at=?,authority_json=?
                WHERE id=? AND state='active' AND token_hash=? AND expires_at>UTC_TIMESTAMP()");
            $q->execute([gmdate('Y-m-d H:i:s',$renewed['expires_at']),json_encode($renewed,JSON_THROW_ON_ERROR),$id,$row['token_hash']]);
            if($q->rowCount()!==1)throw new PortalDesktopException('sign_in');
            $authority=$renewed;
        }
        $identity=$authority;$identity['expires_at']=min(time()+1800,$authority['expires_at']);
        $installed=true;
        $priorCsrf=portal_desktop_handoff_install($pair,$identity,$authority);
        $_SESSION['desktop_remembered']=['id'=>$id,'expires_at'=>$authority['expires_at'],
            'limit'=>portal_desktop_remembered_limit($row['created_at'],$staff)];
        $verified=portal_authenticated_context($pdo,$check,null,null,$accessState);
        if($staff&&$verified!==null)$accessState=portal_access_explicit_state($verified['identity']);
        if($verified===null||($staff&&($accessState!=='current'||$deadline<=time()))){
            portal_desktop_handoff_clear();$pdo->rollBack();
            if($staff&&($revoked||$accessState==='ended')){
                // The rollback also undid any renewal. End only this original saved sign-in.
                $pdo->beginTransaction();
                portal_desktop_remembered_end($pdo,$id,$revoked?'id_changed':'access_ended');
                $pdo->commit();
                portal_desktop_remembered_cookie(null,0);
            }
            portal_desktop_remembered_log('refused','sign_in',$id,(int)$row['client_id']);
            return 'reconnect';
        }
        $q=$pdo->prepare("UPDATE portal_desktop_remembered SET last_used_at=UTC_TIMESTAMP(),use_count=use_count+1,
            last_pairing_id=? WHERE id=? AND state='active' AND expires_at>UTC_TIMESTAMP()");
        $q->execute([$pair,$id]);
        if($q->rowCount()!==1)throw new PortalDesktopException('sign_in');
        $completed=portal_desktop_handoff_consume($pdo,$pending,$verified,$priorCsrf);
        $pdo->commit();
        $bound=false;
        $_SESSION['desktop_handoff_completed']=$completed;
        $_SESSION['desktop_remembered_notice']=true;
        portal_desktop_remembered_cookie($cookie,$authority['expires_at']);
        if($renewed!==null)portal_desktop_remembered_log('renewed','restored',$id,(int)$row['client_id']);
        portal_desktop_remembered_log('used','resumed',$id,(int)$row['client_id']);
        return 'done';
    }catch(Throwable){
        if($installed)portal_desktop_handoff_clear();
        portal_desktop_remembered_log('refused','unavailable',(int)($row['id']??0),(int)($row['client_id']??0));
        try{
            if($pdo->inTransaction())$pdo->rollBack();
            if($installed||$bound)return 'reconnect';
            if(isset($id))portal_desktop_remembered_extend($pdo,$handoff,$id,$cookie);
            $q=$pdo->prepare("SELECT 1 FROM portal_desktop_handoffs WHERE handoff_id=? AND browser_session_hash=?
                AND state='pending' AND expires_at>UTC_TIMESTAMP()");
            $q->execute([$handoff,hash('sha256',session_id())]);
            if(!$q->fetchColumn())return 'reconnect';
            $wait=15;return 'later';
        }catch(Throwable){return 'reconnect';}
    }finally{
        if($bound){
            try{portal_desktop_request($context,'sign_out',['session_id'=>$pair],$transport);}
            catch(Throwable){/* Never grant a session on an uncertain cleanup. */}
        }
    }
}
