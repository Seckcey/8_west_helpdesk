<?php
declare(strict_types=1);
require __DIR__.'/desktop_remembered_fixture.php';
remembered_copy(__DIR__.'/../public/assets',$runtime.'/public/assets');
foreach(['desktop.php','desktop_authorize.php','logout.php','signed-out.php'] as $route)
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
            &&preg_match('/Set-Cookie: (safeharbor_portal=[^;]+)/i',$headers,$s),'T19 GET only starts handoff');
        return [$pair,$m[1],$m[2],$s[1],$body];
    };
    foreach([[false,true],[true,false],[true,true]] as [$withProof,$checked]){
        [$pair,$handoff,$token,$session]=$start();
        $route='/portal/desktop_authorize.php?handoff='.$handoff;
        [$status,$body]=$http($route,PORTAL_SESSION_NAME.'='.$browser);
        remembered_check($status===200&&str_contains($body,'name="remember"')&&!str_contains($body,cfg('fixture_seat')),'T20 eligible checkbox without seat');
        [$status]=$http($route,PORTAL_SESSION_NAME.'='.$browser,http_build_query(['csrf'=>$csrf]+($checked?['remember'=>'1']:[])));
        remembered_check($status===200,'T1 browser approval');
        $input=['handoff'=>$handoff];if($withProof)$input['companion_proof']=remembered_proof($pair);
        [$status,$body,$headers]=$http('/portal/desktop.php',$session,json_encode($input),['X-Portal-CSRF: '.$token]);
        remembered_check($status===200&&json_decode($body,true)['ready']===true,'T1/T2 approved handoff');
        if(!$withProof||!$checked)remembered_check(!str_contains($headers,'safeharbor_westy_pc='),'T2 no persistent cookie without proof and consent');
    }
    remembered_check(preg_match('/Set-Cookie: (safeharbor_westy_pc=([a-f0-9]{64}));([^\r\n]+)/i',$headers,$m)===1,'T1 cookie set');
    $cookie=$m[1];$options=strtolower($m[3]);
    $row=$pdo->query('SELECT * FROM portal_desktop_remembered')->fetch();
    remembered_check($row['token_hash']===hash('sha256',$m[2])&&$row['device_name']===$config['fixture_label']
        &&str_contains($options,'path=/portal/desktop.php')
        &&str_contains($options,'secure')&&str_contains($options,'httponly')&&str_contains($options,'samesite=strict')
        &&!str_contains($options,'domain=')&&preg_match('/expires=([^;]+)/',$options,$expires)
        &&strtotime($expires[1])===strtotime($row['expires_at'].' UTC'),'T1 host, scope, security, deadline');
    [$pair,$handoff,$token,$session,$page]=$start($cookie);
    remembered_check(str_contains($page,'data-resume="1"')&&!str_contains($page,$cookie)&&!str_contains($page,'portal-chat-root'),'T19 GET never signs in');
    $input=json_encode(['handoff'=>$handoff,'companion_proof'=>remembered_proof($pair),'resume'=>true]);
    $cookies=$session.'; '.$cookie;
    remembered_check($http('/portal/desktop.php',$cookies,$input)[0]===403,'T19 CSRF required');
    [$status,$body]=$http('/portal/desktop.php',$cookies,$input,['X-Portal-CSRF: '.$token,'Sec-Fetch-Site: cross-site']);
    remembered_check($status===200&&json_decode($body,true)===['ok'=>true,'ready'=>false,'resume'=>'no']
        &&(int)$pdo->query('SELECT attempt_count FROM portal_desktop_remembered')->fetchColumn()===0,'T19 cross-site denied before attempts');
    [$status,$body,$headers]=$http('/portal/desktop.php',$cookies,$input,['X-Portal-CSRF: '.$token,'Sec-Fetch-Site: same-origin']);
    remembered_check($status===200&&json_decode($body,true)['resume']==='done'&&preg_match('/Set-Cookie: (safeharbor_portal=[^;]+)/i',$headers,$s)
        &&!str_contains($headers,'safeharbor_westy_pc='),'T3 no token rotation');
    [$status,$body]=$http('/portal/desktop.php?pair='.$pair,$s[1].'; '.$cookie);
    remembered_check($status===200&&str_contains($body,'Signed in as ')&&preg_match('/name="csrf" value="([a-f0-9]{64})"/',$body,$field),'T20 resume notice');
    [$status,,$headers]=$http('/portal/logout.php',$s[1],http_build_query(['csrf'=>$field[1],'window'=>'companion']));
    $ended=$pdo->query('SELECT * FROM portal_desktop_remembered')->fetch();
    remembered_check($status===302&&str_contains($headers,'safeharbor_westy_pc=deleted')&&str_contains($headers,'path=/portal/desktop.php')
        &&$ended['end_reason']==='signed_out'&&$ended['authority_json']===null&&$ended['token_hash']===null
        &&substr_count(file_get_contents($runtime.'/actions'),"sign_out\n")===1,'T15 sign out once and clear cookie');
    echo "PASS remembered desktop HTTP\n";
}finally{proc_terminate($process);proc_close($process);}
