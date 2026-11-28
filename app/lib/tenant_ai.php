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
    return safeharbor_tenant_ai_priceable($resolved);
}

/** Only a signed `auth` of `subscription` is ever without a per-token charge. An API-key answer whose signed
 * `input` or `output` rate is not a positive whole number cannot be priced, so it is handled exactly like an answer
 * with no rates: every hold is at the SDK's ceiling rates, the cost of a call is unknown (never 0) and the charge is
 * the hold. Every staff and portal read of an 8 West ID answer passes through here. A version 1 answer has no
 * model_info and is returned as it came. */
function safeharbor_tenant_ai_priceable(array $resolved):array
{
    $info=$resolved['model_info']??null;
    if(!is_array($info) || !is_array($info['rates']??null) || westy_tenant_ai_auth($resolved)!=='api_key')return $resolved;
    foreach(['input','output'] as $kind){
        if(is_int($info['rates'][$kind]??null) && $info['rates'][$kind]>0)continue;
        $info['rates']=null;$info['rates_basis']='unknown';$resolved['model_info']=$info;
        break;
    }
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
