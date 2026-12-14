<?php
declare(strict_types=1);
require __DIR__.'/desktop_remembered_fixture.php';
require_once $runtime.'/lib/portal_render.php';
remembered_copy(__DIR__.'/../public/assets',$runtime.'/public/assets');
foreach(['desktop.php','desktop_authorize.php','logout.php','signed-out.php','clients.php','westy-computers.php'] as $route)
    copy(__DIR__.'/../public/portal/'.$route,$runtime.'/public/portal/'.$route);
file_put_contents($runtime.'/config/config.php','<?php return '.var_export($config,true).';');
$browser=bin2hex(random_bytes(16));$csrf=bin2hex(random_bytes(32));
file_put_contents($runtime.'/sessions/sess_'.$browser,PORTAL_SESSION_KEY.'|'.serialize($identity).PORTAL_CSRF_KEY.'|'.serialize($csrf));
$socket=stream_socket_server('tcp://localhost:0',$errno,$errstr);
$address=stream_socket_get_name($socket,false);fclose($socket);
$process=proc_open([PHP_BINARY,'-d','opcache.enable_cli=0','-d','session.save_path='.$runtime.'/sessions','-S',$address,'-t',$runtime.'/public'],
    [0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']],$pipes);
try{
    for($n=0;$n<100;$n++){
        $socket=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1);
        if($socket){fclose($socket);break;}
        usleep(20000);
    }
    $http=static function(string $route,string $cookie='',?string $post=null,array $headers=[])use($address):array{
        $curl=curl_init('http://'.$address.$route);
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_HEADER=>true,
            CURLOPT_COOKIE=>$cookie,CURLOPT_HTTPHEADER=>$headers,CURLOPT_NOPROXY=>'*']);
        if($post!==null)curl_setopt($curl,CURLOPT_POSTFIELDS,$post);
        $response=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        $length=curl_getinfo($curl,CURLINFO_HEADER_SIZE);curl_close($curl);
        return [$status,substr($response,$length),substr($response,0,$length)];
    };
    $start=static function(string $cookie='')use($http):array{
        $pair=bin2hex(random_bytes(16));
        [$status,$body,$headers]=$http('/portal/desktop.php?pair='.$pair,$cookie);
        remembered_check($status===200&&preg_match('/data-handoff="([a-f0-9]{32})" data-csrf="([a-f0-9]{64})"/',$body,$m)
            &&preg_match('/Set-Cookie: (safeharbor_portal=(?!deleted;)[^;]+)/i',$headers,$s),'T19 GET only starts handoff');
        remembered_check(preg_match('/data-expires-in="([0-9]+)"/',$body,$remaining)
            &&(int)$remaining[1]>0&&(int)$remaining[1]<=300,'initial handoff time');
        return [$pair,$m[1],$m[2],$s[1],$body];
    };
    $pending=static function(string $body,array $expected):bool{
        $reply=json_decode($body,true);$seconds=$reply['expires_in']??null;
        return is_int($seconds)&&$seconds>0&&$seconds<=300&&$reply===$expected+['expires_in'=>$seconds];
    };
    foreach([[false,true],[true,false],[true,true]] as [$withProof,$checked]){
        [$pair,$handoff,$token,$session,$page]=$start();
        remembered_check(!str_contains($page,'data-resume')&&!str_contains($page,'data-wait')&&!str_contains($page,'desktop-handoff-escape')
            &&str_contains($page,'Waiting for sign-in.')&&str_contains($page,'Continue in your browser'),'ordinary browser sign-in');
        [$status,$body]=$http('/portal/desktop.php',$session,json_encode(['handoff'=>$handoff]),['X-Portal-CSRF: '.$token]);
        remembered_check($status===200&&$pending($body,['ok'=>true,'ready'=>false]),'pending browser handoff time');
        $pdo->prepare('UPDATE portal_desktop_handoffs SET expires_at=UTC_TIMESTAMP()+INTERVAL 2 MINUTE WHERE handoff_id=?')->execute([$handoff]);
        [$status,$page]=$http('/portal/desktop.php?pair='.$pair,$session);
        remembered_check($status===200&&preg_match('/data-expires-in="([0-9]+)"/',$page,$remaining)
            &&(int)$remaining[1]>0&&(int)$remaining[1]<=120,'reopened handoff uses its remaining time');
        $route='/portal/desktop_authorize.php?handoff='.$handoff;
        [$status,$body]=$http($route,PORTAL_SESSION_NAME.'='.$browser);
        remembered_check($status===200&&str_contains($body,'name="remember"')&&!str_contains($body,cfg('fixture_seat')),'T20 eligible checkbox without seat');
        [$status]=$http($route,PORTAL_SESSION_NAME.'='.$browser,http_build_query(['csrf'=>$csrf]+($checked?['remember'=>'1']:[])));
        remembered_check($status===200,'T1 browser approval');
        $input=['handoff'=>$handoff];if($withProof)$input['companion_proof']=remembered_proof($pair);
        [$status,$body,$headers]=$http('/portal/desktop.php',$session,json_encode($input),['X-Portal-CSRF: '.$token]);
        remembered_check($status===200&&json_decode($body,true)===['ok'=>true,'ready'=>true,'expires_in'=>0],'T1/T2 approved handoff');
        if(!$withProof||!$checked)remembered_check(!str_contains($headers,'safeharbor_westy_pc='),'T2 no persistent cookie without proof and consent');
    }
    remembered_check(preg_match('/Set-Cookie: (safeharbor_westy_pc=([a-f0-9]{64}));([^\r\n]+)/i',$headers,$m)===1,'T1 cookie set');
    $cookie=$m[1];$options=strtolower($m[3]);
    $row=$pdo->query('SELECT * FROM portal_desktop_remembered')->fetch();
    remembered_check($row['token_hash']===hash('sha256',$m[2])&&$row['device_name']===$config['fixture_label']
        &&preg_match('~(?:^|;\s*)path=/portal/;~',trim($options))===1
        &&str_contains($options,'secure')&&str_contains($options,'httponly')&&str_contains($options,'samesite=strict')
        &&!str_contains($options,'domain=')&&preg_match('/expires=([^;]+)/',$options,$expires)
        &&strtotime($expires[1])===strtotime($row['expires_at'].' UTC'),'T1 host, scope, security, deadline');
    remembered_check(preg_match('/Set-Cookie: safeharbor_portal=([^;]+)/i',$headers,$initial)===1,'initial session');
    $file=$runtime.'/sessions/sess_'.$initial[1];
    $contents=file_get_contents($file);
    remembered_check(str_contains($contents,'desktop_remembered|'),'T3 marker before sleep');
    $contents=preg_replace('/s:10:"expires_at";i:\d+;/','s:10:"expires_at";i:'.(time()-1).';',$contents,1,$changed);
    remembered_check($changed===1,'T3 lapsed lease');
    file_put_contents($file,$contents);
    [$pair,$handoff,$token,$session,$page]=$start($cookie.'; '.PORTAL_SESSION_NAME.'='.$initial[1]);
    remembered_check(str_contains($page,'data-resume="1"')&&!str_contains($page,$cookie)&&!str_contains($page,'portal-chat-root'),'T19 GET never signs in');
    remembered_check(str_contains($page,'<div id="desktop-handoff-signin" data-wait>')
        &&str_contains($page,'role="status">Signing you in…')&&substr_count($page,'role="status"')===2
        &&substr_count($page,'href="/portal/desktop_authorize.php?handoff='.$handoff.'"')===2
        &&str_contains($page,'Sign in with your browser instead'),'checking with the same browser approval');
    $input=json_encode(['handoff'=>$handoff,'companion_proof'=>remembered_proof($pair),'resume'=>true]);
    $cookies=$session.'; '.$cookie;
    [$status,$body]=$http('/portal/desktop.php',$cookies,$input);
    remembered_check($status===403&&json_decode($body,true)['expires_in']===0,'T19 CSRF required');
    [$status,$body]=$http('/portal/desktop.php',$cookies,$input,['X-Portal-CSRF: '.$token,'Sec-Fetch-Site: cross-site']);
    remembered_check($status===200&&$pending($body,['ok'=>true,'ready'=>false,'resume'=>'no'])
        &&(int)$pdo->query('SELECT attempt_count FROM portal_desktop_remembered')->fetchColumn()===0,'T19 cross-site denied before attempts');
    $pdo->exec('UPDATE portal_desktop_remembered SET attempt_count=12,attempt_window_at=UTC_TIMESTAMP()');
    [$status,$body,$headers]=$http('/portal/desktop.php',$cookies,$input,['X-Portal-CSRF: '.$token,'Sec-Fetch-Site: same-origin']);
    remembered_check($status===200&&$pending($body,['ok'=>true,'ready'=>false,'resume'=>'no','kept'=>true,'wait'=>60])
        &&!str_contains($headers,'safeharbor_westy_pc='),'T16 hourly limit keeps saved sign-in');
    $pdo->exec('UPDATE portal_desktop_remembered SET attempt_window_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR');
    [$status,$body,$headers]=$http('/portal/desktop.php',$cookies,$input,['X-Portal-CSRF: '.$token,'Sec-Fetch-Site: same-origin']);
    $restored=static function(int $status,string $body,string $headers,string $deadline)use($cookie):string{
        remembered_check($status===200&&json_decode($body,true)['resume']==='done'&&preg_match('/Set-Cookie: (safeharbor_portal=[^;]+)/i',$headers,$s)
            &&substr_count($headers,'safeharbor_westy_pc=')===1
            &&preg_match('/Set-Cookie: (safeharbor_westy_pc=[^;]+);[^\r\n]*?expires=([^;]+)/i',$headers,$m)
            &&$m[1]===$cookie&&strtotime($m[2])===strtotime($deadline.' UTC'),'T3 same token and saved deadline');
        return $s[1];
    };
    $restored($status,$body,$headers,$row['expires_at']);
    $authority=json_decode($row['authority_json'],true,16,JSON_THROW_ON_ERROR);
    $authority['issued_at']-=2*86400;
    $authority['expires_at']-=2*86400;
    $pdo->prepare('UPDATE portal_desktop_remembered SET created_at=created_at-INTERVAL 2 DAY,expires_at=?,authority_json=? WHERE id=?')
        ->execute([gmdate('Y-m-d H:i:s',$authority['expires_at']),json_encode($authority,JSON_THROW_ON_ERROR),$row['id']]);
    [$pair,$handoff,$token,$session]=$start($cookie);
    $input=json_encode(['handoff'=>$handoff,'companion_proof'=>remembered_proof($pair),'resume'=>true]);
    [$status,$body,$headers]=$http('/portal/desktop.php',$session.'; '.$cookie,$input,['X-Portal-CSRF: '.$token]);
    $deadline=$pdo->query('SELECT expires_at FROM portal_desktop_remembered')->fetchColumn();
    remembered_check(strtotime($deadline.' UTC')>$authority['expires_at'],'later saved deadline');
    $session=$restored($status,$body,$headers,$deadline);
    [$status,$body]=$http('/portal/desktop.php?pair='.$pair,$session.'; '.$cookie);
    remembered_check($status===200&&str_contains($body,'Signed in as ')&&preg_match('/name="csrf" value="([a-f0-9]{64})"/',$body,$field),'T20 resume notice');
    [$status,,$headers]=$http('/portal/logout.php',$session.'; '.$cookie,http_build_query(['csrf'=>$field[1],'window'=>'companion']));
    $ended=$pdo->query('SELECT * FROM portal_desktop_remembered')->fetch();
    remembered_check($status===302&&str_contains($headers,'safeharbor_westy_pc=deleted')&&str_contains($headers,'path=/portal/;')
        &&$ended['end_reason']==='signed_out'&&$ended['authority_json']===null&&$ended['token_hash']===null
        &&substr_count(file_get_contents($runtime.'/actions'),"sign_out\n")===1,'T15 sign out once and clear cookie');
    foreach([false,true] as $unconfirmed){
        [$pair,$handoff,$token,$session]=$start();
        $route='/portal/desktop_authorize.php?handoff='.$handoff;
        $http($route,PORTAL_SESSION_NAME.'='.$browser);
        $http($route,PORTAL_SESSION_NAME.'='.$browser,http_build_query(['csrf'=>$csrf,'remember'=>'1']));
        [$status,,$headers]=$http('/portal/desktop.php',$session,json_encode(['handoff'=>$handoff,'companion_proof'=>remembered_proof($pair)]),['X-Portal-CSRF: '.$token]);
        remembered_check($status===200&&preg_match('/Set-Cookie: (safeharbor_portal=([^;]+))/i',$headers,$s)
            &&preg_match('/Set-Cookie: (safeharbor_westy_pc=([a-f0-9]{64}))/i',$headers,$m),'T15 approved session');
        $cookies=$s[1].'; '.$m[1];
        [$status,$body]=$http('/portal/desktop.php?pair='.$pair,$cookies);
        remembered_check($status===200&&preg_match('/name="csrf" value="([a-f0-9]{64})"/',$body,$field)
            &&preg_match('/name="saved_logout" value="([a-f0-9]{64})"/',$body,$proof),'T15 sign-out form');
        $form=['window'=>'companion','csrf'=>$field[1],'saved_logout'=>$proof[1]];
        remembered_check($http('/portal/logout.php',$cookies,http_build_query(array_replace($form,['csrf'=>''])))[0]===403,'live CSRF required');
        unlink($runtime.'/sessions/sess_'.$s[2]);
        foreach([['window'=>'companion'],array_replace($form,['saved_logout'=>bin2hex(random_bytes(32))])] as $bad){
            [$status,,$headers]=$http('/portal/logout.php',$cookies,http_build_query($bad));
            remembered_check($status===403&&!str_contains($headers,'safeharbor_westy_pc=deleted'),'T15 saved sign-out needs its form');
        }
        remembered_check($http('/portal/logout.php',$cookies,http_build_query($form),['Sec-Fetch-Site: cross-site'])[0]===403,'T15 same origin');
        remembered_check($http('/portal/logout.php',$cookies,http_build_query($form),['Origin: https://other.example.test'])[0]===403,'T15 origin without fetch metadata');
        $q=$pdo->prepare('SELECT id FROM portal_desktop_remembered WHERE token_hash=?');
        $q->execute([hash('sha256',$m[2])]);$record=(int)$q->fetchColumn();
        remembered_check($record>0,'T15 saved until submission');
        if($unconfirmed)$pdo->exec("CREATE TRIGGER test_end BEFORE UPDATE ON portal_desktop_remembered FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
        [$status,,$headers]=$http('/portal/logout.php',$cookies,http_build_query($form),['Sec-Fetch-Site: same-origin']);
        if($unconfirmed)$pdo->exec('DROP TRIGGER test_end');
        remembered_check($status===302&&str_contains($headers,'safeharbor_westy_pc=deleted')&&str_contains($headers,'path=/portal/;')
            &&preg_match('~Location: (/portal/signed-out\.php[^\r\n]*)~i',$headers,$next),'T15 saved sign-out after session closure');
        [$status,$page]=$http($next[1]);
        if($unconfirmed){
            remembered_check($status===200&&str_contains($page,'Sign-out not confirmed')&&!str_contains($page,'will ask you to sign in next time')
                &&str_contains($page,'We couldn’t confirm that you’re signed out of Westy on this computer. Contact support before anyone else uses this computer.')
                &&!str_contains($page,'You’re signed out of Westy'),'T15 states only confirmed outcomes');
        }else{
            $q=$pdo->prepare('SELECT * FROM portal_desktop_remembered WHERE id=?');$q->execute([$record]);$ended=$q->fetch();
            remembered_check($ended['end_reason']==='signed_out'&&$ended['token_hash']===null&&$ended['authority_json']===null
                &&str_contains($page,'will ask you to sign in next time'),'T15 record ended without session');
            [$status,,$headers]=$http('/portal/logout.php','',http_build_query($form),['Sec-Fetch-Site: same-origin']);
            remembered_check($status===302&&str_contains($headers,"Location: /portal/signed-out.php?connection=open\r\n")
                &&!str_contains($headers,'safeharbor_westy_pc='),'T15 second submission without cookies');
            [$status,$page]=$http('/portal/signed-out.php?connection=open');
            remembered_check($status===200&&!str_contains($page,'Sign-out not confirmed')&&!str_contains($page,'will ask you to sign in next time')
                &&!str_contains($page,'Contact support before anyone else uses this computer.'),'T15 second submission makes no saved sign-in claim');
        }
    }
    $pdo->prepare('UPDATE portal_desktop_remembered SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE id=?')->execute([$record]);
    [$pair,$handoff,$token,$session]=$start($m[1]);
    $input=json_encode(['handoff'=>$handoff,'companion_proof'=>remembered_proof($pair),'resume'=>true]);
    [$status,$body]=$http('/portal/desktop.php',$session.'; '.$m[1],$input,['X-Portal-CSRF: '.$token]);
    $q=$pdo->prepare('SELECT state FROM portal_desktop_remembered WHERE id=?');$q->execute([$record]);
    remembered_check($status===200&&$pending($body,['ok'=>true,'ready'=>false,'resume'=>'no','kept'=>false])
        &&$q->fetchColumn()==='ended','T4 explicit end notice');
    $staff=remembered_staff($context);
    $target=remembered_staff($otherContext);
    $config['portal_devices']=['enabled'=>true,'endpoint'=>PORTAL_DEVICES_ENDPOINT,'secret'=>bin2hex(random_bytes(32))];
    $config['fixture_access']=$staff['customer_access'];
    $config['fixture_seat']=bin2hex(random_bytes(32));
    $pdo->prepare("INSERT INTO suite_customer_sync_bindings(tenant_id,customer_id,client_id,source_version,display_name,status,last_event_id,last_occurred_at,last_request_sha256)
        VALUES(?,?,?,1,?,'active',?,UTC_TIMESTAMP(),?)")->execute([$target['tenant_id'],$target['customer_access']['customer_id'],
        $target['client_id'],$otherContext['binding']['client_name'],sprintf('00000000-0000-4000-8000-%012d',100+$target['client_id']),bin2hex(random_bytes(32))]);
    $settings=static function()use(&$config,$runtime){
        file_put_contents($runtime.'/config/config.php','<?php return '.var_export($config,true).';');
    };
    $staffBrowser=static function()use($runtime,$staff,$csrf){
        $id=bin2hex(random_bytes(16));
        file_put_contents($runtime.'/sessions/sess_'.$id,PORTAL_SESSION_KEY.'|'.serialize($staff).PORTAL_CSRF_KEY.'|'.serialize($csrf));
        return PORTAL_SESSION_NAME.'='.$id;
    };
    foreach(['automatic','disabled','unchecked','changed','seat','now_automatic','explicit'] as $case){
        $config['fixture_pairing']=$target['customer_access'];
        $config['fixture_automatic']=$case==='automatic';
        $config['portal']['desktop_remember_staff_enabled']=$case!=='disabled';
        $settings();
        $browser=$staffBrowser();
        if($case==='unchecked'){
            remembered_check($http('/portal/desktop.php?pair='.bin2hex(random_bytes(16)),$browser)[0]===200,'browser attaches a pairing');
            [$status,$body]=$http('/portal/clients.php',$browser);
            remembered_check($status===200&&str_contains($body,'Continue with this client'),'pairing alone allows client selection');
        }
        [$pair,$handoff,$token,$session]=$start();
        $route='/portal/desktop_authorize.php?handoff='.$handoff;
        [$status,$body]=$http($route,$browser);
        $offered=!in_array($case,['automatic','disabled'],true);
        remembered_check($status===200&&str_contains($body,'name="remember"')===$offered
            &&(!$offered||(preg_match('/<input[^>]+name="remember"[^>]*checked/',$body)===0
                &&str_contains($body,'as you for '.portal_h($otherContext['binding']['client_name']).' without asking')))
            &&!str_contains($body,$target['customer_access']['access']['reference']),'staff_switch_preview and box '.$case);
        if($case==='changed')$config['fixture_pairing']['access']['generation']++;
        if($case==='seat')$config['fixture_seat']=bin2hex(random_bytes(32));
        if($case==='now_automatic')$config['fixture_automatic']=true;
        $settings();
        [$status]=$http($route,$browser,http_build_query(['csrf'=>$csrf]+($case==='unchecked'?[]:['remember'=>'1'])));
        remembered_check($status===200,'ordinary staff approval '.$case);
        [$status,$body,$headers]=$http('/portal/desktop.php',$session,json_encode(['handoff'=>$handoff,'companion_proof'=>remembered_proof($pair)]),
            ['X-Portal-CSRF: '.$token]);
        remembered_check($status===200&&json_decode($body,true)['ready']===true,'staff handoff completes '.$case);
        if($case!=='explicit')remembered_check(!str_contains($headers,'safeharbor_westy_pc=')
            &&!(int)$pdo->query("SELECT COUNT(*) FROM portal_desktop_remembered WHERE state='active'")->fetchColumn(),
            'staff automatic or unmatched consent cannot save '.$case);
    }
    remembered_check(preg_match('/Set-Cookie: (safeharbor_westy_pc=([a-f0-9]{64}))/i',$headers,$m)
        &&preg_match('/Set-Cookie: (safeharbor_portal=[^;]+)/i',$headers,$s),'staff explicit cookie');
    $cookie=$m[1];$session=$s[1];
    $q=$pdo->prepare('SELECT * FROM portal_desktop_remembered WHERE token_hash=?');
    $q->execute([hash('sha256',$m[2])]);$saved=$q->fetch();
    remembered_check((int)$saved['client_id']===$target['client_id']&&json_decode($saved['authority_json'],true)['customer_access']==$target['customer_access']
        &&$saved['seat_hash']===hash('sha256',$config['fixture_seat']),'staff_explicit_saves_and_restores for previewed client only');
    $browser=$staffBrowser();
    [$status,$body]=$http('/portal/westy-computers.php',$browser);
    remembered_check($status===200&&str_contains($body,'You also stay signed in on 1 computer for other clients. Switch client to see them.')
        &&!str_contains($body,$saved['device_name']),'staff other client count without computer name');
    remembered_check(str_contains($body,"Westy isn't staying signed in on any computer for this client.")
        &&!str_contains($body,'Westy stays signed in as you for'),'empty staff list has no sign-out instructions');
    remembered_check($http('/portal/desktop.php?pair='.bin2hex(random_bytes(16)),$browser)[0]===200,'attach without saving');
    [$status,$body]=$http('/portal/westy-computers.php',$browser);
    remembered_check($status===200&&str_contains($body,'You also stay signed in on 1 computer for other clients. Open the portal in your browser and switch client to see them.')
        &&!str_contains($body,$saved['device_name']),'Companion directs staff to switch in a browser');
    [,$pendingId]=$start();
    $route='/portal/desktop_authorize.php?handoff='.$pendingId;
    [$status,$body]=$http($route,$session);
    remembered_check($status===200&&preg_match('/name="csrf" value="([a-f0-9]{64})"/',$body,$field),'saved staff approval form');
    $form=http_build_query(['csrf'=>$field[1]]);
    remembered_check($http($route,$session,$form)[0]===403,'saved staff session cannot approve another handoff');
    remembered_check($http($route,$browser,http_build_query(['csrf'=>$csrf]))[0]===200,'pairing alone allows the same Connect');
    foreach(['staff_restart','staff_shutdown_start'] as $restart){
        $oldPair=$pair;
        $cookies=$cookie;
        if($restart==='staff_restart'){
            $file=$runtime.'/sessions/sess_'.explode('=',$session,2)[1];
            $contents=preg_replace('/s:10:"expires_at";i:\d+;/','s:10:"expires_at";i:'.(time()-1).';',file_get_contents($file),1,$changed);
            remembered_check($changed===1,'staff session lease elapsed');file_put_contents($file,$contents);
            $cookies.='; '.$session;
        }else{
            $config['portal']['desktop_remember_staff_idle_days']=3;
            $settings();
        }
        [$pair,$handoff,$token,$session]=$start($cookies);
        $input=json_encode(['handoff'=>$handoff,'companion_proof'=>remembered_proof($pair),'resume'=>true]);
        [$status,$body,$headers]=$http('/portal/desktop.php',$session.'; '.$cookie,$input,['X-Portal-CSRF: '.$token]);
        remembered_check($status===200&&$pair!==$oldPair&&json_decode($body,true)['resume']==='done'
            &&str_contains($headers,$cookie)&&preg_match('/Set-Cookie: (safeharbor_portal=[^;]+)/i',$headers,$s),$restart);
        $session=$s[1];
        if($restart==='staff_shutdown_start'){
            $q->execute([hash('sha256',$m[2])]);$row=$q->fetch();
            remembered_check($row['id']===$saved['id']&&$row['expires_at']<$saved['expires_at']
                &&preg_match('/Set-Cookie: safeharbor_westy_pc=[^;]+;[^\r\n]*?expires=([^;]+)/i',$headers,$expiry)
                &&strtotime($expiry[1])===strtotime($row['expires_at'].' UTC')
                &&json_decode($row['authority_json'],true)['expires_at']===strtotime($expiry[1]),'staff cookie follows shorter deadline');
        }
        foreach([null,'generation=1'] as $post){
            [$status,$body]=$http('/portal/clients.php',$session,$post);
            remembered_check($status===403&&str_contains($body,'Open the portal in your browser to switch clients.'),
                'staff_no_carry_over in Companion');
        }
        [$status,$body]=$http('/portal/westy-computers.php',$session);
        remembered_check($status===200&&str_contains($body,'Westy stays signed in as you for '.portal_h($otherContext['binding']['client_name']))
            &&str_contains($body,"Sign out of any computer that isn't your own.")
            &&str_contains($body,$saved['device_name'])&&str_contains($body,'This computer')&&!str_contains($body,'href="/portal/clients.php"')
            &&str_contains($body,'href="/portal/westy-computers.php"'),'staff list after refused switch');
    }
    unset($config['fixture_pairing']);
    $config['fixture_seat']=bin2hex(random_bytes(32));
    foreach([true,false] as $automatic){
        $config['fixture_automatic']=$automatic;
        $settings();
        [$pair,$handoff,$token,$session]=$start();
        $browser=$staffBrowser();
        $route='/portal/desktop_authorize.php?handoff='.$handoff;
        [$status,$body]=$http($route,$browser);
        remembered_check($status===200&&str_contains($body,'name="remember"')===(!$automatic),'fallback checks current explicit access');
        remembered_check($http($route,$browser,http_build_query(['csrf'=>$csrf,'remember'=>'1']))[0]===200,'fallback connects');
        [$status,$body,$headers]=$http('/portal/desktop.php',$session,json_encode(['handoff'=>$handoff,'companion_proof'=>remembered_proof($pair)]),
            ['X-Portal-CSRF: '.$token]);
        remembered_check($status===200&&json_decode($body,true)['ready']===true
            &&str_contains($headers,'safeharbor_westy_pc=')===(!$automatic),'only explicit fallback can save');
    }
    [$status,$body]=$http('/portal/westy-computers.php',$staffBrowser());
    remembered_check($status===200&&str_contains($body,"Sign out of any computer that isn't your own.")
        &&str_contains($body,'You also stay signed in on 1 computer for other clients. Switch client to see them.'),
        'populated staff list retains other client count');
    echo "PASS remembered desktop HTTP\n";
}finally{proc_terminate($process);proc_close($process);}
