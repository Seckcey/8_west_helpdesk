<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
function portal_csrf_token():string{return bin2hex(random_bytes(32));}
function portal_safe_return_path(mixed $value):string{return '/portal/';}
function cfg(string $key,mixed $default=null):mixed{
    global $settings;
    return array_key_exists($key,$settings)?$settings[$key]:$default;
}
$settings=[];
require_once __DIR__.'/../lib/portal_render.php';
require_once __DIR__.'/../lib/portal_desktop_remembered.php';
function words_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
$_SERVER['REQUEST_URI']='/portal/desktop.php';
$_SESSION=['desktop_companion_session'=>bin2hex(random_bytes(16))];
$context=['identity'=>['role'=>'client_owner','display_name'=>'<test>'],'binding'=>[]];
words_check(portal_desktop_remembered_renews(),'renewal defaults on');
words_check(portal_desktop_remembered_staff_enabled(),'provider staff default on');
foreach(['portal.desktop_remember_enabled','portal.desktop_remember_staff_enabled'] as $key){
    foreach([true,false,0,1,'true',null] as $value){
        $settings=[$key=>$value];
        words_check(portal_desktop_remembered_staff_enabled()===($value===true),'only true enables provider staff');
    }
}
$settings=[];
words_check(portal_desktop_remembered_limits(true)===[30*86400,180*86400],'staff limits');
foreach([null,false,true,'4','invalid',2.5,[]] as $invalid){
    $settings=['portal.desktop_remember_staff_idle_days'=>$invalid,'portal.desktop_remember_staff_max_days'=>$invalid];
    words_check(portal_desktop_remembered_limits(true)===[30*86400,180*86400],'non-integer staff limits use defaults');
}
$settings=['portal.desktop_remember_staff_idle_days'=>0,'portal.desktop_remember_staff_max_days'=>181];
words_check(portal_desktop_remembered_limits(true)===[86400,180*86400],'staff limits bounded');
$settings=['portal.desktop_remember_staff_idle_days'=>5,'portal.desktop_remember_staff_max_days'=>20];
ob_start();portal_render_desktop_remember_checkbox('<client>');$box=ob_get_clean();
words_check(!str_contains($box,'checked')&&str_contains($box,'name="remember" value="1" aria-describedby="remember-warning"')
    &&str_contains($box,'Keep Westy signed in on this computer</label>')
    &&str_contains($box,"Only check this on your own computer, never on a client's. Westy will open here as you for &lt;client&gt; without asking you to sign in. "
        ."It stays signed in for 5 days after each use, 20 days at most, and ends when your access to &lt;client&gt; changes. "
        ."Anyone who can use this Windows account on this computer can then use Westy as you."),'staff_box_unchecked_by_default');
foreach([true,false,0,'false',null,1] as $setting){
    $settings=['portal.desktop_remember_renew_enabled'=>$setting];
    $renew=$setting===true;
    words_check(portal_desktop_remembered_renews()===$renew,'renewal setting');
    ob_start();
    portal_render_desktop_remember_checkbox();
    $box=ob_get_clean();
    $label=$renew?'Keep Westy signed in on this computer':'Keep Westy signed in on this computer for 30 days';
    $warning='Westy will open without asking you to sign in. '
        .($renew?'Each time Westy starts or reconnects on this computer, it stays signed in for another 30 days. After 180 days it asks you to sign in again. ':'')
        .'Anyone who can use this Windows account on this computer can then use Westy as you. Uncheck this if you share this Windows login.';
    words_check(preg_match('/<input[^>]*type="checkbox"[^>]*name="remember"[^>]*value="1"[^>]* checked/',$box)===1
        &&str_contains($box,$label.'</label>')&&str_contains($box,'aria-describedby="remember-warning"')
        &&str_contains($box,'<p id="remember-warning">'.$warning.'</p>'),'T20 checked option and warning');
}
foreach([
    [true,30,null,true],[false,1,null,false],[false,2,null,false],
    [true,1,0,false],[true,2,1,false],[true,2,86399,false],
    [true,2,86400,true],[true,30,120*86400,true],[false,2,120*86400,false],
] as [$renew,$days,$gap,$plain]){
    $settings=['portal.desktop_remember_renew_enabled'=>$renew];
    $_SESSION['desktop_remembered']=['id'=>1,'expires_at'=>time()+$days*86400-10];
    if($gap!==null)$_SESSION['desktop_remembered']['limit']=$_SESSION['desktop_remembered']['expires_at']+$gap;
    $_SESSION['desktop_remembered_notice']=true;
    ob_start();portal_render_workspace($context);$html=ob_get_clean();
    $line=$plain?'Westy stays signed in on this computer.':'This computer stays signed in for '.$days.' more '.($days===1?'day':'days').'.';
    words_check(str_contains($html,'Signed in as &lt;test&gt;. '.$line)&&substr_count($html,$line)===2
        &&substr_count($html,'Sign out of this computer')===2&&!str_contains($html,'Signed in as <test>'),'T20 notice and sidebar');
    words_check(preg_match('/<span id="desktop-remembered-status" role="status"[^>]*><\/span>/',$html)===1,'announcement starts empty');
    ob_start();portal_render_workspace($context);$again=ob_get_clean();
    words_check(substr_count($again,$line)===1&&!str_contains($again,'Signed in as '),'notice appears once');
}
unset($_SESSION['desktop_remembered']);
ob_start();portal_render_workspace($context);$ordinary=ob_get_clean();
words_check(!str_contains($ordinary,'Sign out of this computer')&&str_contains($ordinary,'>Sign out</button>'),'ordinary session unchanged');
$_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]=bin2hex(random_bytes(32));
ob_start();portal_render_workspace($context);$ordinary=ob_get_clean();
words_check(str_contains($ordinary,'name="saved_logout"')&&!str_contains($ordinary,$_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]),'Companion form covers the presented cookie');
unset($_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]);
ob_start();portal_render_signed_out(false);$out=ob_get_clean();
words_check(str_contains($out,'This computer will ask you to sign in next time.'),'T20 signed out');
ob_start();portal_render_signed_out(true,true);$pending=ob_get_clean();
words_check(!str_contains($pending,'will ask you to sign in next time')&&!str_contains($pending,'You’re signed out of Westy')
    &&str_contains($pending,'>Sign-out not confirmed</h2>')
    &&str_contains($pending,'We couldn’t confirm that you’re signed out of Westy on this computer. Contact support before anyone else uses this computer.'),'unconfirmed saved sign-out');
echo "PASS remembered desktop wording\n";
