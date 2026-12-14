<?php
declare(strict_types=1);
require __DIR__.'/desktop_remembered_fixture.php';
require_once $runtime.'/lib/portal_render.php';
remembered_copy(__DIR__.'/../public/assets',$runtime.'/public/assets');
$path='/portal/westy-computers.php';
copy(__DIR__.'/../public'.$path,$runtime.'/public'.$path);
$pdo->exec('ALTER TABLE portal_desktop_remembered AUTO_INCREMENT=81002003004005');
$name='<'.bin2hex(random_bytes(6)).' & "">';
$pair=bin2hex(random_bytes(16));
$pdo->beginTransaction();
$saved=portal_desktop_remembered_create($pdo,$identity,cfg('fixture_seat'),$pair,$name);
$blank=portal_desktop_remembered_create($pdo,$identity,bin2hex(random_bytes(32)),bin2hex(random_bytes(16)),'  ');
$pdo->commit();
$scope=[$identity['tenant_id'],$identity['client_id'],$identity['binding_id'],$identity['subject']];
$where='id=? AND tenant_id=? AND client_id=? AND binding_id=? AND subject=?';
$pdo->prepare("UPDATE portal_desktop_remembered SET last_used_at=UTC_TIMESTAMP() WHERE $where")->execute([$saved['id'],...$scope]);
$pdo->prepare("UPDATE portal_desktop_remembered SET created_at=expires_at-INTERVAL 180 DAY WHERE $where")->execute([$blank['id'],...$scope]);
$q=$pdo->prepare("SELECT created_at+INTERVAL 180 DAY FROM portal_desktop_remembered WHERE $where");
$q->execute([$saved['id'],...$scope]);
$limit=portal_format_utc($q->fetchColumn());
$state=static function(array $record)use($pdo,$scope,$where):array{
    $q=$pdo->prepare("SELECT state,end_reason FROM portal_desktop_remembered WHERE $where");
    $q->execute([$record['id'],...$scope]);
    return $q->fetch();
};
$session=static function(array $extra=[])use($runtime,$identity):array{
    $id=bin2hex(random_bytes(16));
    $csrf=bin2hex(random_bytes(32));
    $contents='';
    foreach([PORTAL_SESSION_KEY=>$identity,PORTAL_CSRF_KEY=>$csrf]+$extra as $key=>$value)$contents.=$key.'|'.serialize($value);
    file_put_contents($runtime.'/sessions/sess_'.$id,$contents);
    return [PORTAL_SESSION_NAME.'='.$id,$csrf];
};
[$browser,$csrf]=$session();
[$window]=$session(['desktop_companion_session'=>$pair,'desktop_remembered'=>['id'=>$saved['id'],'expires_at'=>$saved['expires_at']]]);
$window.='; '.PORTAL_DESKTOP_REMEMBERED_COOKIE.'='.$saved['token'];
$configure=static function(bool $enabled,int $status,bool $renew=true)use($config,$runtime):void{
    $config['portal']['desktop_remember_enabled']=$enabled;
    $config['portal']['desktop_remember_renew_enabled']=$renew;
    $config['fixture_sign_out_status']=$status;
    file_put_contents($runtime.'/config/config.php','<?php return '.var_export($config,true).';');
};
$configure(true,200);
$socket=stream_socket_server('tcp://localhost:0',$errno,$errstr);
$address=stream_socket_get_name($socket,false);
fclose($socket);
$process=proc_open([PHP_BINARY,'-d','opcache.enable_cli=0','-d','session.save_path='.$runtime.'/sessions','-S',$address,'-t',$runtime.'/public'],
    [0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']],$pipes);
try{
    for($n=0;$n<100;$n++){
        $socket=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1);
        if($socket){fclose($socket);break;}
        usleep(20000);
    }
    $http=static function(string $cookie,?array $post=null,array $headers=[])use($address,$path,$saved,$blank,$pair):array{
        $curl=curl_init('http://'.$address.$path);
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_COOKIE=>$cookie,
            CURLOPT_HTTPHEADER=>$headers,CURLOPT_NOPROXY=>'*']);
        if($post!==null)curl_setopt($curl,CURLOPT_POSTFIELDS,http_build_query($post));
        $body=curl_exec($curl);
        $status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        foreach([$saved,$blank] as $item){
            foreach([(string)$item['id'],$item['token'],hash('sha256',$item['token']),cfg('fixture_seat'),$pair] as $private)
                remembered_check(!str_contains($body,$private),'L7 opaque form');
        }
        $doc=new DOMDocument();
        @$doc->loadHTML($body);
        return [$status,new DOMXPath($doc)];
    };
    [$status,$page]=$http($browser);
    $link='//aside//a[@href="'.$path.'"]';
    remembered_check($status===200&&$page->evaluate("string($link)")==='Where Westy is signed in'
        &&$page->evaluate('string(//main//h1)')==='Where Westy is signed in','L9 account and heading');
    $text=$page->evaluate('string(//main)');
    $intro="Westy stays signed in on these computers. Sign out any you don't use or don't recognize.";
    $note="Macs, and computers where you didn't choose to stay signed in, aren't listed.";
    $password="If you don't recognize a computer, also change your password in My settings.";
    foreach([$intro,$note,$password,
        'Signed in ','Last opened ','Not opened since','Stays signed in until '] as $line)
        remembered_check(str_contains($text,$line),'L9 page wording');
    $forms=[];
    foreach($page->query('//main//article') as $article){
        $label=$page->evaluate('string(.//strong)',$article);
        $line=$label===$name?'Each time Westy starts there, this moves later, up to '.$limit.'.':'Westy will ask for a sign-in then.';
        remembered_check($page->evaluate('string(.//div[starts-with(.,"Stays signed in until ")]/following-sibling::div[1])',$article)===$line,
            'L9 deadline and limit');
        $button=$page->query('.//button',$article)->item(0);
        remembered_check($button->textContent==='Sign out'&&$button->getAttribute('aria-label')==='Sign out of Westy on '.$label,
            'L9 accessible sign-out');
        $form=$page->query('.//form[@method="post" and @action="'.$path.'"]',$article)->item(0);
        remembered_check($form!==null,'L9 row form');
        foreach($page->query('.//input',$form) as $field)$forms[$label][$field->getAttribute('name')]=$field->getAttribute('value');
        remembered_check($forms[$label]['csrf']===$csrf&&portal_desktop_remembered_hex($forms[$label]['reference']),'L7 session form');
    }
    $fallback='A Windows computer';
    remembered_check(count($forms)===2&&isset($forms[$name],$forms[$fallback]),'L9 displayed names');
    foreach([1,86399,86400] as $gap){
        $created=$blank['expires_at']-180*86400+$gap;
        $pdo->prepare("UPDATE portal_desktop_remembered SET created_at=? WHERE $where")
            ->execute([gmdate('Y-m-d H:i:s',$created),$blank['id'],...$scope]);
        [$status,$near]=$http($browser);
        $line=$gap===86400?'Each time Westy starts there, this moves later, up to '
            .portal_format_utc(gmdate('Y-m-d H:i:s',$blank['expires_at']+$gap)).'.':'Westy will ask for a sign-in then.';
        remembered_check($status===200&&$near->evaluate('string(//main//article[.//strong="A Windows computer"]'
            .'//div[starts-with(.,"Stays signed in until ")]/following-sibling::div[1])')===$line,'L9 daily step');
    }
    $configure(true,200,false);
    [$status,$fixed]=$http($browser);
    $text=$fixed->evaluate('string(//main)');
    remembered_check($status===200&&substr_count($text,'Stays signed in until ')===2
        &&!str_contains($text,'Each time Westy starts there')&&!str_contains($text,'Westy will ask for a sign-in then.'),'L9 fixed deadlines');
    $configure(true,200);
    [$status,$local]=$http($window);
    remembered_check($status===200&&$local->query('//main//article[contains(.,"This computer")]//button[@form="portal-account-logout"]')->length===1
        &&$local->evaluate('string(//main//button[@form="portal-account-logout"]/@aria-label)')==='Sign out of Westy on '.$name
        &&$local->query('//main//article//form')->length===1&&$local->query('//form[@id="portal-account-logout"]//input[@name="saved_logout"]')->length===1,
        'L9 current computer uses account sign-out');
    $form=$forms[$name];
    remembered_check($http($browser,['reference'=>$form['reference']])[0]===403
        &&$http($browser,$form,['Sec-Fetch-Site: cross-site'])[0]===403
        &&$http($browser,$form,['Origin: null'])[0]===403
        &&$state($saved)['state']==='active'&&!is_file($runtime.'/actions'),'L7 same-origin and CSRF');
    $pdo->exec("CREATE TRIGGER test_end BEFORE UPDATE ON portal_desktop_remembered FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
    [,$failure]=$http($browser,$form);
    $pdo->exec('DROP TRIGGER test_end');
    remembered_check($failure->evaluate('string(//main//*[@role="alert"])')==="Westy could not sign out on $name. Try again."
        &&$state($saved)['state']==='active'&&!is_file($runtime.'/actions'),'L9 sign-out alert');
    $configure(true,503);
    [$status,$page]=$http($browser,$form);
    remembered_check($status===200&&$state($saved)===['state'=>'ended','end_reason'=>'signed_out_remote']
        &&$page->query('//main//*[@role="status" and contains(@class,"portal-device-notice") and not(contains(@class,"is-success"))]')->length===1
        &&$page->evaluate('string(//main//*[@role="status"])')==="Westy is signed out on $name. If it's open there now, the chat closes right away and its connection to the computer ends within 30 minutes.",
        'L4 connection timing');
    $alreadyOut=static function(array $form)use($http,$browser):void{
        [$status,$page]=$http($browser,$form);
        remembered_check($status===200&&$page->evaluate('string(//main//*[@role="status"])')==='That computer is already signed out.'
            &&$page->query('//main//*[@role="alert"]')->length===0,'L5 already signed out');
    };
    $alreadyOut($form);
    remembered_check(file_get_contents($runtime.'/actions')==="sign_out\n",'L5 repeat post');
    $configure(false,200);
    [$status,$page]=$http($browser);
    remembered_check($status===200&&$page->query($link)->length===1&&str_contains($page->evaluate('string(//main)'),$fallback),'L8 saving off');
    [$status,$page]=$http($browser,$forms[$fallback]);
    $empty=static function(DOMXPath $page)use($intro,$note,$password):bool{
        $text=$page->evaluate('string(//main)');
        return str_contains($text,"Westy isn't staying signed in on any computer.")&&str_contains($text,$note)
            &&!str_contains($text,$intro)&&!str_contains($text,$password)&&$page->query('//main//article')->length===0;
    };
    remembered_check($status===200&&$state($blank)['end_reason']==='signed_out_remote'
        &&$page->query('//main//*[@role="status" and contains(@class,"is-success")]')->length===1
        &&$page->evaluate('string(//main//*[@role="status"])')==="Westy is signed out on $fallback. It will ask for a sign-in next time."
        &&$empty($page),'L8/L9 sign out and empty list');
    $configure(true,200);
    $pdo->beginTransaction();
    $expiring=portal_desktop_remembered_create($pdo,$identity,cfg('fixture_seat'),bin2hex(random_bytes(16)),'');
    $pdo->commit();
    [,$page]=$http($browser);
    $reference=$page->evaluate('string(//main//input[@name="reference"]/@value)');
    remembered_check(portal_desktop_remembered_hex($reference),'L5 form before expiry');
    $pdo->prepare("UPDATE portal_desktop_remembered SET expires_at=UTC_TIMESTAMP() WHERE $where")->execute([$expiring['id'],...$scope]);
    $alreadyOut(['csrf'=>$csrf,'reference'=>$reference]);
    remembered_check(file_get_contents($runtime.'/actions')==="sign_out\nsign_out\n",'L5 expired selection');
    $pdo->exec('DROP TABLE portal_desktop_remembered');
    [$status,$page]=$http($browser);
    remembered_check($status===200&&$page->query($link)->length===1&&$empty($page),'L8 table absent');
    echo "PASS Westy computers HTTP\n";
}finally{proc_terminate($process);proc_close($process);}
