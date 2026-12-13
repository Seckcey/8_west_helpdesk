<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/bootstrap.php';
require_once __DIR__.'/../../lib/portal_desktop_sessions.php';
require_once __DIR__.'/../../lib/portal_render.php';
enforce_https();
if(!portal_enabled()){http_response_code(404);exit;}
try{
    portal_session_start();
    $remaining=static function(string $handoff):int{
        $q=db()->prepare("SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),expires_at) FROM portal_desktop_handoffs
            WHERE handoff_id=? AND browser_session_hash=? AND state IN ('pending','approved')");
        $q->execute([$handoff,hash('sha256',session_id())]);
        return max(0,(int)$q->fetchColumn());
    };
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
        $body=file_get_contents('php://input',false,null,0,2049);
        if(!is_string($body)||strlen($body)>2048)throw new PortalDesktopException('invalid_request',400);
        $input=json_decode($body,true,8,JSON_THROW_ON_ERROR);
        // The Windows Companion also sends the proof from its portal URL fragment; only then does the
        // handoff carry the 30-day Companion sign-in (portal_desktop_handoff_grant).
        $resume=is_array($input)&&portal_devices_keys($input,['handoff','companion_proof','resume'])&&$input['resume']===true;
        if(!is_array($input)||!portal_desktop_id($input['handoff']??null)
            ||(!$resume&&!portal_devices_keys($input,['handoff'])&&!portal_devices_keys($input,['handoff','companion_proof'])))
            throw new PortalDesktopException('invalid_request',400);
        // A lost consume response can leave this same browser with its new
        // cookie but the old page/CSRF. Only its exact completed receipt may
        // acknowledge readiness; it cannot mint or repeat any authority.
        $csrf=$_SERVER['HTTP_X_PORTAL_CSRF']??null;
        header('Cache-Control: no-store, private');
        if($resume){
            if(!portal_csrf_valid($csrf))json_out(['ok'=>false,'reason'=>'sign_in','expires_in'=>0],403);
            $result=portal_desktop_remembered_resume(db(),$input['handoff'],$input['companion_proof'],$_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]??null,null,null,$kept,$wait);
            json_out(['ok'=>true,'ready'=>$result==='done','resume'=>$result]+($result==='no'&&$kept!==null?['kept'=>$kept]:[])
                +($wait!==null?['wait'=>$wait]:[])+['expires_in'=>$result==='done'?0:$remaining($input['handoff'])]);
        }
        $completed=is_string($csrf)&&portal_desktop_handoff_completed(db(),$input['handoff'],$csrf);
        if(!$completed&&!portal_csrf_valid($csrf))throw new PortalDesktopException('sign_in',403);
        $ready=$completed||portal_desktop_handoff_take(db(),$input['handoff'],null,null,$input['companion_proof']??null);
        json_out(['ok'=>true,'ready'=>$ready,'expires_in'=>$ready?0:$remaining($input['handoff'])]);exit;
    }
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')throw new PortalDesktopException('method',405);
    $pair=$_GET['pair']??null;
    if(!portal_desktop_id($pair))throw new PortalDesktopException('invalid_request',400);
    $context=isset($_SESSION[PORTAL_SESSION_KEY])?portal_authenticated_context(db()):null;
    if($context!==null){
        portal_desktop_attach(db(),$context,$pair);
        portal_render_workspace($context);exit;
    }
    $handoff=portal_desktop_handoff_create(db(),$pair);
    $expiresIn=$remaining($handoff);
    $resume=portal_desktop_remembered_hex($_COOKIE[PORTAL_DESKTOP_REMEMBERED_COOKIE]??null)&&portal_desktop_remembered_enabled(db());
    portal_page_start('Connect Westy');
    ?>
<main class="page page-narrow" id="desktop-handoff" data-handoff="<?=portal_h($handoff)?>" data-csrf="<?=portal_h(portal_csrf_token())?>" data-expires-in="<?=portal_h($expiresIn)?>"<?=$resume?' data-resume="1"':''?>>
<h1>Connect Westy</h1>
<p id="desktop-handoff-notice" role="status" hidden></p>
<?php if($resume): ?>
<p id="desktop-handoff-status" role="status">Signing you in…</p>
<a id="desktop-handoff-escape" class="btn-link" hidden target="_blank" rel="noopener noreferrer" href="/portal/desktop_authorize.php?handoff=<?=portal_h($handoff)?>">Sign in with your browser instead</a>
<div id="desktop-handoff-signin" data-wait>
<?php endif; ?>
<p>Sign in with 8 West ID in your browser to connect this Westy window. Your saved computer tool permissions apply to the work you request.</p>
<?php if(!$resume): ?>
<p id="desktop-handoff-status" role="status">Waiting for sign-in.</p>
<?php endif; ?>
<a class="btn-primary" target="_blank" rel="noopener noreferrer" href="/portal/desktop_authorize.php?handoff=<?=portal_h($handoff)?>">Continue in your browser</a>
<?php if($resume): ?></div><?php endif; ?>
</main><script src="/assets/js/desktop-handoff.js?v=<?=portal_asset_version(__DIR__.'/../assets/js/desktop-handoff.js')?>" defer></script>
<?php portal_page_end();
}catch(Throwable $error){
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST')json_out(['ok'=>false,'reason'=>'connection_unavailable','expires_in'=>0],503);
    portal_render_error(503,'Westy could not connect','Reconnect from the Westy icon (the system tray on Windows, the menu bar on a Mac) and try again.');
}
