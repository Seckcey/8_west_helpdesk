<?php
/** App-local provider MSP keys only; a managed customer's ID is never the billing tenant. */
declare(strict_types=1);
require_once __DIR__.'/tenant_ai/tenant_ai_engine.php';

function safeharbor_tenant_ai_resolve(int $tenantId,string $action='status',?int $revision=null,?callable $transport=null):array
{
    if($tenantId<1)return ['status'=>'unavailable'];
    $config=cfg('tenant_ai',[]);
    $resolved=westy_tenant_ai_resolve(is_array($config)?$config:[],'safeharbor',(string)$tenantId,$action,$revision,$transport);
    // Safeharbor uses the base model. Keep other roles out of portal status and staff refresh comparisons.
    unset($resolved['role_overrides']);
    return $resolved;
}

/** This host's own subscription runner settings (`tenant_ai.runner` in the protected configuration, absent by
 * default). The address and secret never come from an 8 West ID answer. The shared client checks the shape. */
function safeharbor_tenant_ai_runner():?array
{
    $config=cfg('tenant_ai',[]);
    $runner=is_array($config)?($config['runner']??null):null;
    return is_array($runner)?$runner:null;
}

/** An active selection this host can dispatch. A subscription runs only through the runner configured here;
 * without one it needs setup, and nothing falls back to another provider or a house key. */
function safeharbor_tenant_ai_ready(array $resolved):bool
{
    if(($resolved['status']??'')!=='active')return false;
    return westy_tenant_ai_auth($resolved)!=='subscription' || westy_tenant_ai_runner_config(safeharbor_tenant_ai_runner());
}

function safeharbor_staff_ai_context(?int $expectedUser=null,string $action='status',?int $revision=null):array
{
    try {
        $actor=function_exists('current_user')?current_user():null;
        if(!is_array($actor) || (int)($actor['id']??0)<1 || (int)($actor['tenant_id']??0)<1
            || ($expectedUser!==null && (int)$actor['id']!==$expectedUser))return ['status'=>'unavailable'];
        return safeharbor_tenant_ai_resolve((int)$actor['tenant_id'],$action,$revision);
    }catch(Throwable){return ['status'=>'unavailable'];}
}
