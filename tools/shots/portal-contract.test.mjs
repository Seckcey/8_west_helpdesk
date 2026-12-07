import test from 'node:test';
import assert from 'node:assert/strict';
import { chromium } from 'playwright';
import { copyFile, mkdtemp, readFile, rm, writeFile, mkdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { spawnSync } from 'node:child_process';
import { createServer } from 'node:http';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import { createHash } from 'node:crypto';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const APP_CSS = await readFile(path.join(ROOT, 'app/public/assets/css/app.css'), 'utf8');
const FAVICON = await readFile(path.join(ROOT, 'brand/svg/favicon.svg'), 'utf8');
const PORTAL_ASSETS = {
  '/assets/css/portal.css': ['text/css', await readFile(path.join(ROOT,'app/public/assets/css/portal.css'))],
  '/assets/css/portal-workspace.css': ['text/css', await readFile(path.join(ROOT,'app/public/assets/css/portal-workspace.css'))],
  '/assets/css/portal-devices.css': ['text/css', await readFile(path.join(ROOT,'app/public/assets/css/portal-devices.css'))],
  '/assets/css/portal-mobile.css': ['text/css', await readFile(path.join(ROOT,'app/public/assets/css/portal-mobile.css'))],
  '/assets/css/portal-security.css': ['text/css', await readFile(path.join(ROOT,'app/public/assets/css/portal-security.css'))],
  '/assets/css/portal-reports.css': ['text/css', await readFile(path.join(ROOT,'app/public/assets/css/portal-reports.css'))],
  '/assets/css/portal-guidance.css': ['text/css', await readFile(path.join(ROOT,'app/public/assets/css/portal-guidance.css'))],
  '/assets/js/portal-computer-time.js': ['text/javascript', await readFile(path.join(ROOT,'app/public/assets/js/portal-computer-time.js'))],
  '/assets/js/portal-westy.js': ['text/javascript', await readFile(path.join(ROOT,'app/public/assets/js/portal-westy.js'))],
  '/assets/js/portal-desktop.js': ['text/javascript', await readFile(path.join(ROOT,'app/public/assets/js/portal-desktop.js'))],
  '/assets/js/portal-device-help.js': ['text/javascript', await readFile(path.join(ROOT,'app/public/assets/js/portal-device-help.js'))],
  '/assets/js/portal-devices.js': ['text/javascript', await readFile(path.join(ROOT,'app/public/assets/js/portal-devices.js'))],
  '/assets/img/westy-avatar.png': ['image/png', await readFile(path.join(ROOT,'app/public/assets/img/westy-avatar.png'))],
  '/assets/brand/8-west-it-westy.png': ['image/png', await readFile(path.join(ROOT,'app/public/assets/brand/8-west-it-westy.png'))],
  '/assets/brand/safeharbor-logo-horizontal-transparent-20260909.png': ['image/png', await readFile(path.join(ROOT,'brand/png/safeharbor-logo-horizontal-transparent-20260909.png'))],
};
const ORIGIN = 'http://safeharbor.test';
// The two computers every device fixture lists, as the page's watch read returns them.
const FIXTURE_COMPUTERS = [{ reference: '1:' + 'a'.repeat(64), label: 'Front desk computer' }, { reference: '2:' + 'b'.repeat(64), label: 'Warehouse laptop' }];
const SERVE_MODE = process.argv.includes('--serve');
// Exported by Milepost's actual disposable MySQL/poll/result workflow. Never live data.
const WORKSPACE_RECEIPTS = JSON.parse(await readFile(path.join(ROOT,'app/tests/fixtures/customer_workspace/operations.json'),'utf8')).operations;

/**
 * The shared 8 West IT 365 suite chrome is vendored under app/public/assets/w365/ and served from
 * the app's own origin. The customer portal is a separate, stricter surface and deliberately does
 * NOT render the cluster, so nothing here should ask for these files — but this fixture stands in
 * for the whole origin, and a request it cannot answer becomes a 404 that the clean-console
 * assertion below would report as a mystery. Serving them from disk means the assertion keeps
 * measuring the portal's own behaviour, and an accidental import of the staff chrome into a portal
 * page shows up as a visible change rather than a broken asset.
 */
const W365_DIR = path.join(ROOT, 'app/public/assets/w365');
const W365_TYPES = {
  '.css': 'text/css; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.png': 'image/png',
};
async function w365Asset(pathname) {
  const relative = pathname.slice('/assets/w365/'.length);
  // Same-origin, inside the vendored directory only: no traversal, no absolute paths.
  if (!/^[a-z0-9][a-z0-9./-]*$/i.test(relative) || relative.includes('..')) return null;
  const file = path.join(W365_DIR, relative);
  if (!file.startsWith(W365_DIR + path.sep)) return null;
  const contentType = W365_TYPES[path.extname(file).toLowerCase()];
  if (!contentType) return null;
  try {
    return { contentType, body: await readFile(file) };
  } catch {
    return null;
  }
}

const FIXTURE_PHP = String.raw`<?php
declare(strict_types=1);
function portal_csrf_token(): string { return str_repeat('c', 64); }
function portal_safe_return_path(mixed $value): string { return '/portal/'; }
function cfg(string $key,mixed $default=null):mixed{
    global $argv;
    if($key==='portal_mobile')return ['enabled'=>in_array($argv[3],['devicesmobile','devicesmobileviewer','mobile','mobileviewer'],true)];
    return $key==='portal_devices'?['diagnostics_enabled'=>true,'security_orders_enabled'=>true]:$default;
}
function portal_action_nonce(string $purpose, ?int $now = null): string {
    return hash('sha256', $purpose . ':' . ($now ?? 1));
}
require $argv[1];
require dirname($argv[1]) . '/business_reports.php';
require $argv[2];
require dirname($argv[2]) . '/portal_devices_render.php';
require dirname($argv[2]) . '/portal_device_operations_render.php';
require dirname($argv[2]) . '/portal_mobile_render.php';
require dirname($argv[2]) . '/portal_security_orders_render.php';
$_SERVER['REQUEST_URI'] = str_starts_with($argv[3], 'help') ? '/portal/device_help.php' : (str_starts_with($argv[3], 'devices') ? '/portal/devices.php' : '/portal/');
if(str_starts_with($argv[3],'mobile'))$_SERVER['REQUEST_URI']='/portal/mobile.php';
if(str_starts_with($argv[3],'security'))$_SERVER['REQUEST_URI']='/portal/security.php';
$context = [
    'identity' => ['display_name' => 'Priya Anand', 'role' => 'client_admin'],
    'binding' => ['client_name' => '8 West Lifestyle'],
];
$tickets = [
    ['id' => 102, 'subject' => 'Front desk printer is offline', 'status' => 'waiting', 'priority' => 'high',
     'created_at' => '2026-08-29 09:00:00', 'updated_at' => gmdate('Y-m-d H:i:s', time() - 600), 'resolved_at' => null,
     'sla_due_at' => '2026-08-29 11:00:00', 'first_response_at' => '2026-08-29 09:22:00',
     'last_message_kind' => 'tech', 'last_message_at' => gmdate('Y-m-d H:i:s', time() - 600)],
    ['id' => 101, 'subject' => 'New employee cannot sign in', 'status' => 'in_progress', 'priority' => 'normal',
     'created_at' => '2026-08-29 08:00:00', 'updated_at' => gmdate('Y-m-d H:i:s', time() - 1200), 'resolved_at' => null,
     'sla_due_at' => '2026-08-29 16:00:00', 'first_response_at' => '2026-08-29 08:30:00',
     'last_message_kind' => 'client', 'last_message_at' => gmdate('Y-m-d H:i:s', time() - 1200)],
    ['id' => 103, 'subject' => 'Shared calendar is missing', 'status' => 'open', 'priority' => 'normal',
     'created_at' => gmdate('Y-m-d H:i:s', time() - 1800), 'updated_at' => gmdate('Y-m-d H:i:s', time() - 1800), 'resolved_at' => null,
     'sla_due_at' => gmdate('Y-m-d H:i:s', time() + 3 * 3600), 'first_response_at' => null,
     'last_message_kind' => 'client', 'last_message_at' => gmdate('Y-m-d H:i:s', time() - 1800)],
    ['id' => 99, 'subject' => 'Conference room display', 'status' => 'resolved', 'priority' => 'low',
     'created_at' => '2026-08-25 08:00:00', 'updated_at' => gmdate('Y-m-d H:i:s', time() - 86400),
     'resolved_at' => gmdate('Y-m-d H:i:s', time() - 86400),
     'sla_due_at' => '2026-08-25 16:00:00', 'first_response_at' => '2026-08-25 08:40:00',
     'last_message_kind' => 'tech', 'last_message_at' => gmdate('Y-m-d H:i:s', time() - 86400)],
];
$metrics = [
    'schema_version' => 1,
    'report_type' => BUSINESS_REPORT_TYPE,
    'definition' => ['key' => BUSINESS_REPORT_DEFINITION_KEY, 'version' => 1,
                     'sha256' => business_report_contract_sha256()],
    'source' => ['tenant_key' => '8west', 'client_key' => 'safeharbor-client:14',
                 'client_name' => '8 West Lifestyle'],
    'period' => ['start_utc' => '2026-08-17T07:00:00Z',
                 'end_utc_exclusive' => '2026-08-24T07:00:00Z',
                 'schedule_timezone' => 'America/Los_Angeles'],
    'generated_at' => '2026-08-29T03:27:01Z',
    'tickets' => ['opened' => 4, 'resolved' => 3, 'merged_histories_excluded_from_response_metrics' => 0],
    'first_response' => ['answered' => 4, 'average_minutes' => 37],
    'service_goal' => ['eligible_versioned' => 4, 'legacy_unversioned_excluded' => 0,
                       'decided' => 4, 'met' => 4, 'attainment_percent' => 100, 'undecided' => 0],
    'approved_billable_time' => ['minutes' => 145,
                                 'classification' => 'operational_approval_evidence_not_financial_status'],
    'csat' => ['surveys_sent' => 2, 'responses_received_by_generated_at' => 2,
               'average_score_out_of_3' => 3.0],
    'delivery_truth' => 'A provider acceptance is submission evidence, not inbox delivery proof.',
];
$reportText = business_report_text($metrics);
$archive = [
    'id' => 3, 'period_start' => '2026-08-17 07:00:00', 'period_end' => '2026-08-24 07:00:00',
    'generated_at' => '2026-08-29 03:27:01', 'definition_version' => 1,
    'content_sha256' => business_report_content_sha256($metrics, $reportText),
    'metrics' => $metrics, 'text' => $reportText,
];
switch ($argv[3]) {
    case 'login':
        portal_render_login();
        break;
    case 'mobile':
    case 'mobileviewer':
        if($argv[3]==='mobileviewer')$context['identity']['role']='client_viewer';
        portal_render_mobile($context,['providers'=>['android'=>'setup_required','intune'=>'setup_required'],'items'=>[],'next_offset'=>null],null,null,null);
        break;
    case 'help':
    case 'helpreview':
    case 'helpwaiting':
    case 'helpverified':
    case 'helpunknown':
    case 'helpviewer':
        $device=['reference'=>'1:'.str_repeat('a',64),'label'=>'Front desk computer','platform'=>'Windows 11','connection'=>'reporting','connection_label'=>'Connected and reporting'];
        $health=['reference'=>str_repeat('2',32),'recipe'=>'health','title'=>'Computer health check','impact'=>'Read-only system status.','device_reference'=>$device['reference'],
            'state'=>'completed','created_at'=>gmdate('Y-m-d\TH:i:s\Z'),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+600),'can_approve'=>false,'approval_fingerprint'=>null,
            'result'=>['version'=>2,'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-30),'memory_used_percent'=>42.1,'memory_total_bytes'=>17179869184,'memory_available_bytes'=>8589934592,'system_disk_free_percent'=>55.5,'spooler'=>'stopped']];
        $repair=$health;$repair['reference']=str_repeat('3',32);$repair['recipe']='spooler_restart';$repair['title']='Restart the Windows print service';
        $repair['impact']='Printing pauses while the service restarts. Pending print jobs are preserved. There is no automatic rollback. Two later health checks verify the service; you still need to confirm that printing works.';
        $repair['state']=match($argv[3]){'helpwaiting'=>'verifying','helpverified'=>'service_verified','helpunknown'=>'needs_help',default=>'awaiting_approval'};
        $repair['can_approve']=$repair['state']==='awaiting_approval';$repair['approval_fingerprint']=$repair['can_approve']?str_repeat('f',64):null;
        $repair['result']=$repair['state']==='service_verified'?array_replace($health['result'],['observed_at'=>gmdate('Y-m-d\TH:i:s\Z'),'spooler'=>'running']):null;
        if($argv[3]==='helpviewer')$context['identity']['role']='client_viewer';
        $eligibility=match($argv[3]){
            'helpunknown'=>['can_check'=>false,'can_propose_repair'=>false,'reason'=>'support_review'],
            'helpwaiting'=>['can_check'=>false,'can_propose_repair'=>false,'reason'=>'in_progress'],
            'helpverified'=>['can_check'=>true,'can_propose_repair'=>false,'reason'=>'repair_cooldown'],
            'helpviewer'=>['can_check'=>false,'can_propose_repair'=>false,'reason'=>'read_only'],
            default=>['can_check'=>true,'can_propose_repair'=>true,'reason'=>'ready']};
        portal_render_device_help($context,$device,['available'=>true,'eligibility'=>$eligibility,'items'=>$argv[3]==='help'?[$health]:[$repair,$health]]);
        break;
    case 'devices':
    case 'devicesmobile':
    case 'devicesmobileviewer':
    case 'devicesviewer':
    case 'devicesempty':
    case 'deviceserror':
    case 'devicesdownload':
    case 'devicesdownloadfailed':
    case 'devicesrevoked':
    case 'devicesprotection':
    case 'devicesprotectionunknown':
    case 'devicesemployees':
    case 'devicesemployeesnext':
    case 'devicesemployeeunknown':
    case 'devicesemployeeabsent':
    case 'devicesemployeesaved':
        if(in_array($argv[3],['devicesviewer','devicesmobileviewer'],true))$context['identity']['role']='client_viewer';
        // The session's one protection request: its original key and four inputs, and the answer if one arrived.
        $protection=str_starts_with($argv[3],'devicesprotection')?['principal'=>[],'input'=>['device_reference'=>'1:'.str_repeat('a',64),'request_key'=>str_repeat('d',32),
            'computer'=>'new_computer','same_as_device_reference'=>null],'result'=>$argv[3]==='devicesprotection'?['reference'=>str_repeat('9',32),'computer'=>'new_computer','state'=>'recorded']:null]:null;
        // SBE: one page of the producer's opaque employee references (20, then the 21st), and the stored five facts.
        $employeeRef=static fn(int $n):string=>'eyJlbXBsb3llZSI'.$n.'.cGF5bG9hZC0'.$n.'.c2lnbmF0dXJl_'.$n;
        $choices=in_array($argv[3],['devicesemployees','devicesemployeesnext'],true)?['device_reference'=>'1:'.str_repeat('a',64),
            'employees'=>array_map(static fn(int $n):array=>['display_name'=>'Employee '.$n,'employee_reference'=>$employeeRef($n)],$argv[3]==='devicesemployees'?range(1,20):[21]),
            'next_cursor'=>$argv[3]==='devicesemployees'?'eyJjdXJzb3Ii.cGFnZS0y.c2lnbmF0dXJl-2':null,'issued_at'=>time(),'expires_at'=>time()+300]:null;
        $employee=in_array($argv[3],['devicesemployeeunknown','devicesemployeeabsent','devicesemployeesaved'],true)?['principal'=>[],'input'=>['device_reference'=>'1:'.str_repeat('a',64),
            'request_key'=>str_repeat('5',32),'computer'=>'new_computer','same_as_device_reference'=>null,'employee_reference'=>$employeeRef(21)],
            'result'=>match($argv[3]){'devicesemployeeabsent'=>['reference'=>null,'computer'=>'new_computer','state'=>'absent'],
                'devicesemployeesaved'=>['reference'=>str_repeat('4',32),'computer'=>'new_computer','state'=>'recorded'],default=>null}]:null;
        $devices=['items'=>[['reference'=>'1:'.str_repeat('a',64),'label'=>'Front desk computer','platform'=>'Windows 11',
            'connection'=>'reporting','connection_label'=>'Connected and reporting','connection_help'=>'Fresh check-in and inventory received.',
            'last_seen_at'=>gmdate('Y-m-d\\TH:i:s\\Z',time()-60),'troubleshooting'=>'support_request','hardware'=>['ram_gb'=>15.8,'observed_at'=>'2026-10-04T09:57:35Z','source'=>'agent_inventory']],
            ['reference'=>'2:'.str_repeat('b',64),'label'=>'Warehouse laptop','platform'=>'Windows 11',
            'connection'=>'stale','connection_label'=>'Not checking in','connection_help'=>'Keep this computer online so support can help.',
            'last_seen_at'=>gmdate('Y-m-d\\TH:i:s\\Z',time()-86400),'troubleshooting'=>'support_request']], 'next_after'=>null];
        $grant=['reference'=>str_repeat('1',32),'state'=>$argv[3]==='devicesrevoked'?'revoked':'ready',
            'created_at'=>gmdate('Y-m-d\\TH:i:s\\Z'),'expires_at'=>gmdate('Y-m-d\\TH:i:s\\Z',time()+14400)];
        if($argv[3]==='devicesempty')$devices['items']=[];
        portal_render_devices($context,in_array($argv[3],['deviceserror','devicesdownloadfailed'],true)?null:$devices,[$grant],
            $argv[3]==='deviceserror'?portal_devices_error('service_unavailable'):null,
            str_starts_with($argv[3],'devicesdownload')?$grant+['download_url'=>'https://support.8westit.com/download.php?t='.str_repeat('d',64)]:null,
            $argv[3]==='devicesrevoked'?'The installation link is no longer available.':null,$protection,$employee,$choices);
        break;
    case 'security':
    case 'securityreview':
    case 'securityaccepted':
    case 'securityready':
    case 'securitywaiting':
    case 'securityinstalled':
    case 'securityunknown':
    case 'securityviewer':
    case 'securityexpired':
    case 'securityrecovery':
        $device=['reference'=>'1:'.str_repeat('a',64),'label'=>'Front desk computer','platform'=>'Windows 11'];
        $fixture=json_decode(file_get_contents(dirname($argv[1]).'/../tests/fixtures/security_orders/coastmark_secure_plus_v1.json'),true);
        $order=['reference'=>str_repeat('a',32),'state'=>'review','expired'=>false,'device_reference'=>$device['reference'],
            'offer'=>$fixture['quote']['offer'],'gateway_stage'=>null,'created_at'=>gmdate('Y-m-d\TH:i:s\Z'),
            'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+600),'can_approve'=>true,'can_install'=>false,
            'approval_fingerprint'=>str_repeat('b',64),'can_continue'=>false,'can_refresh'=>false,'error_code'=>'','installation'=>null,
            'existing_order'=>false,'superseded'=>false,'can_review_setup'=>false];
        if(!in_array($argv[3],['security','securityreview','securityrecovery'],true))$order=array_replace($order,[
            'state'=>'accepted','gateway_stage'=>'ready','can_approve'=>false,'can_install'=>true,'can_refresh'=>true]);
        if($argv[3]==='securityaccepted')$order=array_replace($order,['gateway_stage'=>'company_ready','can_install'=>false,'approval_fingerprint'=>null,'can_continue'=>true]);
        if(in_array($argv[3],['securitywaiting','securityinstalled','securityunknown'],true))$order=array_replace($order,[
            'can_install'=>false,'approval_fingerprint'=>null,'installation'=>[
                'state'=>$argv[3]==='securityinstalled'?'installed':($argv[3]==='securityunknown'?'unknown':'awaiting_verification'),
                'outcome'=>'ok','reboot_pending'=>false,'updated_at'=>gmdate('Y-m-d\TH:i:s\Z'),
                'protection'=>$argv[3]==='securityinstalled'?'current':'unknown','mdr'=>'unknown',
                'observed_at'=>$argv[3]==='securityinstalled'?gmdate('Y-m-d\TH:i:s\Z'):null]]);
        if($argv[3]==='securityviewer')$context['identity']['role']='client_viewer';
        if($argv[3]==='securityexpired')$order=array_replace($order,['expired'=>true,'can_install'=>false,'can_refresh'=>false,'approval_fingerprint'=>null,'can_review_setup'=>true]);
        if($argv[3]==='securityrecovery')$order['existing_order']=true;
        portal_render_security_orders($context,$device,$argv[3]==='security'?[]:[$order]);
        break;
    case 'workspace': portal_render_workspace($context); break;
    case 'workspaceemployee':
        $context['identity']=['display_name'=>'Synthetic Employee','role'=>'client_staff'];
        $context['binding']['client_name']='Example Company';
        portal_render_workspace($context);
        break;
    case 'home':
    case 'homemember':
    case 'homeviewer':
    case 'homeresolved':
    case 'homenone':
    case 'homereader':
        // Home receives only what the controller's requester-safe reads returned; null is "unavailable".
        if($argv[3]==='homemember'){
            $context['identity']['role']='tech';
            $context['identity']['customer_access']=['role'=>'client_staff'];
        }
        if(in_array($argv[3],['homeviewer','homereader'],true))$context['identity']['role']='client_viewer';
        $homeDevices=['items'=>[['reference'=>'1:'.str_repeat('a',64),'label'=>'Front desk computer','platform'=>'Windows 11',
            'connection'=>'reporting','connection_label'=>'Connected and reporting','connection_help'=>'Fresh check-in and inventory received.',
            'last_seen_at'=>gmdate('Y-m-d\\TH:i:s\\Z',time()-60),'troubleshooting'=>'support_request']],'next_after'=>null];
        $resolvedOnly=array_values(array_filter($tickets,static fn(array $ticket):bool=>$ticket['status']==='resolved'));
        portal_render_home($context,
            match(true){
                in_array($argv[3],['homeviewer','homenone'],true) => ['client'=>['name'=>'8 West Lifestyle'],'counts'=>['open'=>0,'in_progress'=>0,'waiting'=>0,'resolved'=>0],'tickets'=>[]],
                $argv[3]==='homeresolved' => ['client'=>['name'=>'8 West Lifestyle'],'counts'=>['open'=>0,'in_progress'=>0,'waiting'=>0,'resolved'=>1],'tickets'=>$resolvedOnly],
                default => ['client'=>['name'=>'8 West Lifestyle'],'counts'=>['open'=>1,'in_progress'=>1,'waiting'=>1,'resolved'=>1],'tickets'=>$tickets],
            },
            $argv[3]==='homemember' ? null : $homeDevices,
            $argv[3]==='home' ? [$archive] : null);
        break;
    case 'dashboard':
    case 'dashboardemployee':
    case 'dashboardviewer':
        $_SERVER['REQUEST_URI']='/portal/requests.php';
        if($argv[3]==='dashboardemployee')$context['identity']['role']='client_staff';
        if($argv[3]==='dashboardviewer')$context['identity']['role']='client_viewer';
        portal_render_dashboard($context, [
            'client' => ['name' => '8 West Lifestyle'],
            'counts' => ['open' => 1, 'in_progress' => 1, 'waiting' => 1, 'resolved' => 1],
            'tickets' => $tickets,
        ], [$archive]);
        break;
    case 'ticket':
        portal_render_ticket($context, [
            'ticket' => [
                'id' => 102, 'subject' => 'Front desk printer is offline', 'status' => 'waiting',
                'priority' => 'high', 'created_at' => '2026-08-29 09:00:00',
                'sla_due_at' => '2026-08-29 11:00:00', 'first_response_at' => '2026-08-29 09:22:00',
                'service_goal_policy_name' => 'Premium', 'service_goal_version_no' => 2,
                'service_goal_response_minutes' => 60,
            ],
            'messages' => [
                ['kind' => 'client', 'author_name' => 'Priya Anand', 'created_at' => '2026-08-29 09:00:00',
                 'body' => 'The front desk cannot print.'],
                ['kind' => 'tech', 'author_name' => '8 West IT support', 'created_at' => '2026-08-29 09:22:00',
                 'body' => 'Is the blue power light on?'],
            ],
        ]);
        break;
    case 'ticketopen':
    case 'ticketprogress':
    case 'ticketresolved':
    case 'ticketviewer':
        // The same request at its other steps. Times sit near now, so the page says "today" and "tomorrow".
        $at=static fn(int $minutes):string=>gmdate('Y-m-d H:i:s',time()+$minutes*60);
        $state=['ticketopen'=>'open','ticketprogress'=>'in_progress','ticketresolved'=>'resolved','ticketviewer'=>'waiting'][$argv[3]];
        if($argv[3]==='ticketviewer')$context['identity']['role']='client_viewer';
        $answered=$state!=='open';
        $messages=[['kind'=>'client','author_name'=>'Synthetic Employee','created_at'=>$at(-200),'body'=>'The front desk cannot print.']];
        if($answered)$messages[]=['kind'=>'tech','author_name'=>'8 West IT support','created_at'=>$at(-170),'body'=>'Is the blue power light on?'];
        portal_render_ticket($context,['ticket'=>[
            'id'=>102,'subject'=>'Front desk printer is offline','status'=>$state,'priority'=>'normal',
            'created_at'=>$at(-200),'sla_due_at'=>$at(280),'first_response_at'=>$answered?$at(-170):null,
            'resolved_at'=>$state==='resolved'?$at(-30):null,
            'service_goal_policy_name'=>'Premium','service_goal_version_no'=>2,'service_goal_response_minutes'=>480,
        ],'messages'=>$messages]);
        break;
    case 'new':
        portal_render_new_ticket($context);
        break;
    case 'reports':
        portal_render_reports($context, [$archive]);
        break;
    case 'report':
        portal_render_report($context, $archive);
        break;
    default:
        throw new RuntimeException('Unknown fixture page.');
}
`;

async function renderedFixtures() {
  const scratch = await mkdtemp(path.join(tmpdir(), 'safeharbor-portal-browser-'));
  const fixturePath = path.join(scratch, 'fixture.php');
  await writeFile(fixturePath, FIXTURE_PHP, 'utf8');
  const pages = {};
  for (const name of ['login','workspace','workspaceemployee','home','homemember','homeviewer','homeresolved','homenone','homereader','dashboard','dashboardemployee','dashboardviewer', 'ticket', 'ticketopen', 'ticketprogress', 'ticketresolved', 'ticketviewer', 'new', 'reports', 'report', 'devices', 'devicesmobile', 'devicesmobileviewer', 'mobile', 'mobileviewer', 'devicesviewer', 'devicesempty', 'deviceserror', 'devicesdownload', 'devicesdownloadfailed', 'devicesrevoked','devicesprotection','devicesprotectionunknown',
    'devicesemployees','devicesemployeesnext','devicesemployeeunknown','devicesemployeeabsent','devicesemployeesaved','help','helpreview','helpwaiting','helpverified','helpunknown','helpviewer',
    'security','securityreview','securityaccepted','securityready','securitywaiting','securityinstalled','securityunknown','securityviewer','securityexpired','securityrecovery']) {
    const result = spawnSync('php', [
      fixturePath,
      path.join(ROOT, 'app/lib/portal_data.php'),
      path.join(ROOT, 'app/lib/portal_render.php'),
      name,
    ], { encoding: 'utf8' });
    assert.equal(result.status, 0, `PHP fixture ${name} failed: ${result.stderr}`);
    pages[name] = result.stdout;
  }
  return { pages, scratch };
}

async function openPortalPage(browser, pages, viewport, apiHandler = null) {
  const context = await browser.newContext({ viewport });
  const page = await context.newPage();
  const consoleProblems = [];
  let recoveringSecurityOrder=false;
  page.on('pageerror', (error) => consoleProblems.push(error.message));
  page.on('console', (message) => {
    if (['error', 'warning'].includes(message.type())) consoleProblems.push(message.text());
  });
  await page.route('**/*', async (route) => {
    const url = new URL(route.request().url());
    if(url.searchParams.get('fixture')==='securityexpired')recoveringSecurityOrder=true;
    if (PORTAL_ASSETS[url.pathname]) {
      const [contentType,body]=PORTAL_ASSETS[url.pathname];return route.fulfill({contentType,body});
    }
    if(url.pathname==='/portal/westy.php'){
      if(apiHandler)return apiHandler(route);
      return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state:{enabled:false,ai_available:false,can_write:true,conversation:null,turns:[],draft:null}})});
    }
    if (url.pathname === '/portal/devices.php' && url.searchParams.get('watch') === '1') {
      assert.equal(route.request().method(), 'GET');
      const answer = pages.deviceWatch ? pages.deviceWatch() : { json: { ok: true, complete: true, computers: FIXTURE_COMPUTERS } };
      return route.fulfill({ status: answer.status ?? 200, contentType: 'application/json', body: JSON.stringify(answer.json ?? { ok: false }) });
    }
    if (url.pathname === '/portal/devices.php' && route.request().method() === 'POST') {
      const form = new URLSearchParams(route.request().postData());
      assert.equal(form.get('csrf'), 'c'.repeat(64));
      if (form.get('action') === 'enrollment_create') assert.equal(form.get('consent'), 'yes');
      // A first protection request answers with an unknown outcome; only its explicit retry is recorded.
      const body = form.get('action') === 'enrollment_revoke' ? pages.devicesrevoked
        : form.get('action') === 'protection_request' ? pages.devicesprotectionunknown
        : form.get('action') === 'protection_retry' ? pages.devicesprotection
        // Employee pages: the first list, then the 21st member; a request answers unknown, its status absent, the resend saved.
        : form.get('action') === 'employee_choices' ? (form.get('cursor') === '' ? pages.devicesemployees : pages.devicesemployeesnext)
        : form.get('action') === 'employee_request' ? pages.devicesemployeeunknown
        : form.get('action') === 'employee_status' ? pages.devicesemployeeabsent
        : form.get('action') === 'employee_retry' ? pages.devicesemployeesaved : pages.devicesdownload;
      return route.fulfill({contentType:'text/html',body});
    }
    if(url.pathname==='/portal/device_help.php'&&route.request().method()==='POST') {
      const form=new URLSearchParams(route.request().postData());
      assert.equal(form.get('csrf'),'c'.repeat(64));
      if(form.get('action')!=='repair_propose')assert.equal(form.get('consent'),'yes');
      if(form.get('action')==='repair_approve')assert.equal(form.get('approval_fingerprint'),'f'.repeat(64));
      return route.fulfill({contentType:'text/html',body:form.get('action')==='repair_propose'?pages.helpreview:pages.helpwaiting});
    }
    if(url.pathname==='/portal/security.php'&&route.request().method()==='POST') {
      const form=new URLSearchParams(route.request().postData());
      assert.equal(form.get('csrf'),'c'.repeat(64));
      const action=form.get('action');
      if(['security_accept','security_install'].includes(action)) {
        assert.equal(form.get('consent'),'yes');
        assert.equal(form.get('approval_fingerprint'),'b'.repeat(64));
      }
      const next={security_review:recoveringSecurityOrder?'securityrecovery':'securityreview',security_accept:'securityaccepted',security_continue:'securityready',
        security_install:'securitywaiting',security_refresh:'securityinstalled'}[action];
      assert.ok(next,'only closed customer security forms can submit');
      return route.fulfill({contentType:'text/html',body:pages[next]});
    }
    if (url.pathname === '/assets/css/app.css') {
      return route.fulfill({ contentType: 'text/css; charset=utf-8', body: APP_CSS });
    }
    if (url.pathname === '/assets/brand/favicon.svg') {
      return route.fulfill({ contentType: 'image/svg+xml', body: FAVICON });
    }
    if (url.pathname.startsWith('/assets/w365/')) {
      const asset = await w365Asset(url.pathname);
      return asset === null
        ? route.fulfill({ status: 404, body: '' })
        : route.fulfill({ contentType: asset.contentType, body: asset.body });
    }
    const body = url.pathname === '/portal/' ? pages[portalRootFixture(url)]
      : url.pathname === '/portal/requests.php' ? pages.dashboard
      : url.pathname === '/portal/devices.php' ? pages[url.searchParams.get('fixture') || 'devices']
      : url.pathname === '/portal/mobile.php' ? pages[url.searchParams.get('fixture') || 'mobile']
      : url.pathname === '/portal/security.php' ? pages[url.searchParams.get('fixture') || 'security']
      : url.pathname === '/portal/device_help.php' ? pages[url.searchParams.get('fixture') || 'help']
      : url.pathname === '/portal/new.php' ? pages.new
      : url.pathname === '/portal/ticket.php' ? pages[url.searchParams.get('fixture') || 'ticket']
      : url.pathname === '/portal/reports.php' && url.searchParams.has('id') ? pages.report
      : url.pathname === '/portal/reports.php' ? pages.reports
      : null;
    return body === null
      ? route.fulfill({ status: 404, body: '' })
      : route.fulfill({ contentType: 'text/html; charset=utf-8', body });
  });
  return { context, page, consoleProblems };
}

/** Existing fixtures keep serving the Westy workspace at /portal/; Home pages are opt-in. */
function portalRootFixture(url) {
  const fixture = url.searchParams.get('fixture');
  return fixture === 'login' || ['home', 'homemember', 'homeviewer', 'homeresolved', 'homenone', 'homereader'].includes(fixture) ? fixture : 'workspace';
}

function fixtureForUrl(pages, url) {
  return url.pathname === '/portal/' ? pages[portalRootFixture(url)]
    : url.pathname === '/portal/requests.php' ? pages.dashboard
    : url.pathname === '/portal/devices.php' ? pages[url.searchParams.get('fixture') || 'devices']
    : url.pathname === '/portal/mobile.php' ? pages[url.searchParams.get('fixture') || 'mobile']
    : url.pathname === '/portal/security.php' ? pages[url.searchParams.get('fixture') || 'security']
    : url.pathname === '/portal/device_help.php' ? pages[url.searchParams.get('fixture') || 'help']
    : url.pathname === '/portal/new.php' ? pages.new
    : url.pathname === '/portal/ticket.php' ? pages[url.searchParams.get('fixture') || 'ticket']
    : url.pathname === '/portal/reports.php' && url.searchParams.has('id') ? pages.report
    : url.pathname === '/portal/reports.php' ? pages.reports
    : null;
}

if (SERVE_MODE) {
  const { pages, scratch } = await renderedFixtures();
  const server = createServer((request, response) => {
    const url = new URL(request.url ?? '/', 'http://127.0.0.1:8898');
    if(PORTAL_ASSETS[url.pathname]){
      const [contentType,body]=PORTAL_ASSETS[url.pathname];response.writeHead(200,{'Content-Type':contentType});response.end(body);return;
    }
    if(url.pathname==='/portal/westy.php'){
      response.writeHead(200,{'Content-Type':'application/json'});response.end(JSON.stringify({ok:true,state:{enabled:false,ai_available:false,can_write:true,conversation:null,turns:[],draft:null}}));return;
    }
    if (url.pathname === '/assets/css/app.css') {
      response.writeHead(200, { 'Content-Type': 'text/css; charset=utf-8' });
      response.end(APP_CSS);
      return;
    }
    if (url.pathname === '/assets/brand/favicon.svg') {
      response.writeHead(200, { 'Content-Type': 'image/svg+xml' });
      response.end(FAVICON);
      return;
    }
    if (url.pathname.startsWith('/assets/w365/')) {
      w365Asset(url.pathname).then((asset) => {
        if (asset === null) {
          response.writeHead(404, { 'Content-Type': 'text/plain; charset=utf-8' });
          response.end('Not found.');
          return;
        }
        response.writeHead(200, { 'Content-Type': asset.contentType });
        response.end(asset.body);
      });
      return;
    }
    const body = fixtureForUrl(pages, url);
    response.writeHead(body === null ? 404 : 200, {
      'Content-Type': body === null ? 'text/plain; charset=utf-8' : 'text/html; charset=utf-8',
    });
    response.end(body ?? 'Not found.');
  });
  server.listen(8898, process.env.PORTAL_FIXTURE_HOST || '127.0.0.1', () => {
    console.log('Safeharbor portal fixture listening at http://127.0.0.1:8898/portal/');
  });
  const cleanup = async () => {
    server.close();
    await rm(scratch, { recursive: true, force: true });
    process.exit(0);
  };
  process.on('SIGINT', cleanup);
  process.on('SIGTERM', cleanup);
} else test('customer portal makes support work and verified weekly archives easy to use', async () => {
  const { pages, scratch } = await renderedFixtures();
  const browser = await chromium.launch();
  try {
    const desktop = await openPortalPage(browser, pages, { width: 1365, height: 850 });
    await desktop.page.goto(`${ORIGIN}/portal/requests.php`);
    assert.equal(await desktop.page.title(), 'Your support · Safeharbor');
    await desktop.page.getByRole('heading', { name: 'Support Requests',exact:true }).waitFor();
    await desktop.page.getByRole('heading', { name: 'Needs your attention' }).waitFor();
    assert.equal(await desktop.page.getByRole('link', { name: 'New support request', exact:true }).count(), 1);
    await desktop.page.getByRole('heading', { name: 'Service summaries' }).waitFor();
    assert.equal(await desktop.page.locator('img').evaluateAll(images=>images.every(image=>image.complete&&image.naturalWidth>0)),true);
    assert.equal(await desktop.page.locator('body').evaluate((body) => body.scrollWidth <= body.clientWidth), true);

    await desktop.page.getByRole('link', { name: /#102.*Front desk printer is offline/ }).first().click();
    await desktop.page.getByText('The support team is waiting for your reply.').waitFor();
    await desktop.page.getByLabel('Send the update the support team needs').waitFor();
    assert.equal(await desktop.page.getByText('INTERNAL SECRET', { exact: true }).count(), 0);

    // The request's way back: a drawn chevron and the words, not a typed arrow. (The rail has a
    // Support Requests link too, so this one is found by where it leads from the page head.)
    const back = desktop.page.locator('a.backlink[href="/portal/requests.php"]');
    assert.deepEqual(await back.evaluate(a=>({name:a.textContent.trim(),mark:a.querySelector('svg')?.getAttribute('aria-hidden')})),{name:'Support Requests',mark:'true'});
    await back.click();
    await desktop.page.getByRole('link', { name: /Latest weekly summary/ }).click();
    await desktop.page.getByRole('heading', { name: 'Aug 17 – Aug 23, 2026' }).waitFor();
    await desktop.page.getByText('145 minutes (2.42 hours)', { exact: true }).waitFor();
    await desktop.page.getByText('Read the exact archived summary').click();
    await desktop.page.getByText('Safeharbor weekly client service summary').waitFor();
    assert.deepEqual(desktop.consoleProblems, []);
    await desktop.context.close();

    const mobile = await openPortalPage(browser, pages, { width: 390, height: 844 });
    await mobile.page.goto(`${ORIGIN}/portal/requests.php`);
    await mobile.page.getByRole('link', { name: 'New support request', exact:true }).waitFor();
    await mobile.page.getByRole('heading', { name: 'Service summaries' }).waitFor();
    assert.equal(await mobile.page.locator('body').evaluate((body) => body.scrollWidth <= body.clientWidth), true);
    assert.deepEqual(mobile.consoleProblems, []);
    await mobile.context.close();

    for (const viewport of [{width:1365,height:850},{width:390,height:844}]) {
      const {page,context,consoleProblems} = await openPortalPage(browser,pages,viewport);
      for (const [view,url] of [['login','/portal/?fixture=login'],['customer','/portal/requests.php'],['workspace','/portal/']]) {
        await page.goto(ORIGIN+url);
        const logos=page.locator('img[src="/assets/brand/8-west-it-westy.png"]');
        const visible=logos.filter({visible:true});
        const compactWorkspace=view==='workspace'&&viewport.width===390;
        assert.equal(await visible.count()>0,!compactWorkspace,'existing compact workspace keeps artwork hidden');
        const logo=compactWorkspace?logos.first():visible.first();
        await logo.waitFor({state:compactWorkspace?'attached':'visible'});
        assert.equal(await logo.getAttribute('alt'),'8 West IT with Westy');
        assert.deepEqual(await logo.evaluate(img=>[img.naturalWidth,img.naturalHeight]),[2172,724]);
        if(!compactWorkspace){
          const box=await logo.boundingBox();assert.ok(box.width>0&&box.height>0);
          assert.ok(Math.abs(box.width/box.height-3)<0.02,'supplied artwork is not distorted');
        }
        assert.equal(await page.locator('body').evaluate(body=>body.scrollWidth<=body.clientWidth),true);
        if(process.env.PORTAL_BRANDING_EVIDENCE){
          await mkdir(process.env.PORTAL_BRANDING_EVIDENCE,{recursive:true});
          await page.screenshot({path:path.join(process.env.PORTAL_BRANDING_EVIDENCE,`${view}-${viewport.width}.png`)});
        }
      }
      assert.deepEqual(consoleProblems,[]);
      await context.close();
    }
  } finally {
    await browser.close();
    await rm(scratch, { recursive: true, force: true });
  }


});

if (!SERVE_MODE) test('Home leads with own requests, computers and clear actions; Westy keeps its workspace', async () => {
  const { pages, scratch } = await renderedFixtures();
  const browser = await chromium.launch();
  const evidence = process.env.PORTAL_HOME_EVIDENCE;
  if (evidence) await mkdir(evidence, { recursive: true });
  // Home's one Westy trigger is in normal flow, outside every card, so it cannot cover requests or help text.
  const westyInFlow = async page => {
    assert.equal(await page.locator('#portal-chat-bubble').count(), 1);
    assert.equal(await page.evaluate(() => {
      const bubble = document.getElementById('portal-chat-bubble'), b = bubble.getBoundingClientRect();
      return getComputedStyle(bubble).position === 'static' && [...document.querySelectorAll('.portal-overview-hero,.portal-overview-card')].every(e => {
        const r = e.getBoundingClientRect(); return r.right <= b.left || r.left >= b.right || r.bottom <= b.top || r.top >= b.bottom;
      });
    }), true, 'Westy trigger stays in the Home flow, outside every card');
  };
  try {
    for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
      const { page, context, consoleProblems } = await openPortalPage(browser, pages, viewport);
      // At 390px the customer navigation is behind the real menu toggle, as on a phone.
      const compact = viewport.width < 600;
      const menu = page.getByRole('button', { name: 'Toggle navigation' });
      await page.goto(`${ORIGIN}/portal/?fixture=home`);
      assert.equal(await page.title(), 'Home · Safeharbor');
      await page.getByRole('heading', { level: 1, name: 'Hello, Priya', exact: true }).waitFor();
      await page.getByText('How can we help 8 West Lifestyle today?', { exact: true }).waitFor();
      // One question, two buttons, and Ask Westy is the page's one filled button.
      const start = page.getByRole('navigation', { name: 'Start here' });
      assert.deepEqual(await start.getByRole('link').allInnerTexts(), ['Ask Westy', 'New support request']);
      assert.equal(await start.getByRole('link', { name: 'New support request', exact: true }).getAttribute('href'), '/portal/new.php');
      assert.equal(await page.locator('main .is-primary, main .btn-primary').count(), 1, 'one filled button on Home');
      assert.equal(await page.locator('.portal-overview-hero').evaluate(hero => /Client administrator|My settings/.test(hero.innerText)), false, 'role and settings are not in the hero');
      // Needs your reply comes first; its row says what happened and Reply lands on that request's reply box.
      await page.getByRole('heading', { name: 'Needs your reply', exact: true }).waitFor();
      assert.equal(await page.evaluate(() => document.getElementById('home-reply-heading').getBoundingClientRect().top < document.getElementById('home-recent-heading').getBoundingClientRect().top), true);
      await page.getByRole('link', { name: 'Front desk printer is offline', exact: true }).waitFor();
      assert.equal(await page.getByRole('link', { name: 'Reply to: Front desk printer is offline', exact: true }).getAttribute('href'), '/portal/ticket.php?id=102#portal-reply');
      await page.getByText('We replied 10 minutes ago and need your answer.', { exact: true }).waitFor();
      // Every other request: its subject, one sentence, one tag. No number, no counts strip, no ordering hint.
      await page.getByText(/^A technician is working on it\. Updated 20 minutes ago\.$/).waitFor();
      await page.getByText(/^We received this\. We aim to reply by (today|tomorrow) at \d{1,2}:\d{2} [AP]M\.$/).waitFor();
      await page.getByText('Resolved yesterday.', { exact: true }).waitFor();
      assert.deepEqual(await page.locator('main .portal-status').allInnerTexts(), ['Waiting for your reply', 'In progress', 'Received', 'Resolved']);
      const tagColours = await page.locator('main .portal-status').evaluateAll(tags => tags.map(tag => getComputedStyle(tag).backgroundColor));
      assert.equal(new Set(tagColours).size, 4, 'the four tags are four different colours, so waiting is the only amber');
      assert.equal(await page.locator('main').evaluate(main => /#10[123]|#99\b|Active requests come first|Client-wide view/.test(main.innerText)), false);
      assert.equal(await page.locator('.portal-counts').count(), 0);
      await page.getByText('You see every request for 8 West Lifestyle.', { exact: true }).waitFor();
      assert.equal(await page.getByRole('heading', { name: 'Service summaries', exact: true }).count(), 0);
      await page.getByRole('link', { name: 'Manage computer access', exact: true }).waitFor();
      await page.getByText('Front desk computer', { exact: true }).waitFor();
      if (compact) await menu.click();
      assert.equal(await page.getByRole('navigation', { name: 'Customer portal' }).getByRole('link', { name: 'Home', exact: true }).getAttribute('aria-current'), 'page');
      if (compact) {
        await menu.click();
        assert.equal(await menu.getAttribute('aria-expanded'), 'false', 'menu is closed again before the Home actions');
      }
      assert.equal(await page.locator('img').evaluateAll(images => images.every(image => image.complete && image.naturalWidth > 0)), true);
      assert.equal(await page.locator('body').evaluate(body => body.scrollWidth <= body.clientWidth), true);
      if (evidence) await page.screenshot({ path: path.join(evidence, `home-admin-${viewport.width}.png`), fullPage: true });
      await westyInFlow(page);
      const chat = page.locator('#portal-chat-bubble');
      await chat.click();
      await page.getByRole('region', { name: 'Private conversation with Westy' }).or(page.getByRole('dialog', { name: 'Private conversation with Westy' })).waitFor();
      await page.getByRole('button', { name: 'Close Westy', exact: true }).click();
      assert.equal(await chat.evaluate(e => e === document.activeElement), true);

      await page.getByRole('navigation', { name: 'Start here' }).getByRole('link', { name: /^Ask Westy/ }).click();
      await page.getByRole('textbox', { name: 'Ask Westy about your computer' }).waitFor();
      assert.equal(new URL(page.url()).search, '?view=westy');
      // The workspace header carries the same toggle; its drawer also hides the navigation at 390px.
      if (compact) await menu.click();
      assert.equal(await page.getByRole('navigation', { name: 'Customer portal' }).getByRole('link', { name: 'Westy', exact: true }).getAttribute('aria-current'), 'page');
      if (compact) {
        await menu.click();
        assert.equal(await menu.getAttribute('aria-expanded'), 'false');
      }

      for (const [fixture, writer] of [['homemember', true], ['homeviewer', false]]) {
        await page.goto(`${ORIGIN}/portal/?fixture=${fixture}`);
        await page.getByRole('heading', { level: 1, name: 'Hello, Priya', exact: true }).waitFor();
        assert.equal(await page.getByRole('heading', { name: 'Service summaries', exact: true }).count(), 0);
        assert.equal(await page.getByRole('link', { name: 'Manage computer access', exact: true }).count(), 0);
        assert.equal(await page.locator('a[href="https://id.8westit.com/customer-billing.php"]').count(), 0);
        // New support request is for exactly the people who may create a request; everyone else has Ask Westy alone.
        assert.deepEqual(await page.getByRole('navigation', { name: 'Start here' }).getByRole('link').allInnerTexts(), writer ? ['Ask Westy', 'New support request'] : ['Ask Westy']);
        assert.equal(await page.locator('main a[href="/portal/new.php"]').count(), writer ? 1 : 0);
        assert.equal(await page.locator('a[aria-label="Switch client"]').count(), writer ? 1 : 0);
        if (writer) await page.getByText('We can’t show your computers right now. Nothing about them has changed.').waitFor();
        else await page.getByText('No support requests yet.', { exact: true }).waitFor();
        assert.equal(await page.locator('body').evaluate(body => body.scrollWidth <= body.clientWidth), true);
        await westyInFlow(page);
        if (evidence) await page.screenshot({ path: path.join(evidence, `${fixture}-${viewport.width}.png`), fullPage: true });
      }
      // Only resolved requests: no reply section, and each row says when it was resolved.
      await page.goto(`${ORIGIN}/portal/?fixture=homeresolved`);
      await page.getByText('Resolved yesterday.', { exact: true }).waitFor();
      assert.equal(await page.getByRole('heading', { name: 'Needs your reply', exact: true }).count(), 0);
      assert.deepEqual(await page.locator('main .portal-status').allInnerTexts(), ['Resolved']);
      if (evidence) await page.screenshot({ path: path.join(evidence, `homeresolved-${viewport.width}.png`), fullPage: true });
      // No requests at all: one sentence, and the two ways to start.
      await page.goto(`${ORIGIN}/portal/?fixture=homenone`);
      await page.getByText('No support requests yet.', { exact: true }).waitFor();
      assert.equal(await page.getByRole('heading', { name: 'Needs your reply', exact: true }).count(), 0);
      assert.equal(await page.getByRole('link', { name: 'All requests', exact: true }).count(), 0);
      assert.deepEqual(await page.getByRole('navigation', { name: 'Start here' }).getByRole('link').allInnerTexts(), ['Ask Westy', 'New support request']);
      // A reader who cannot create or reply: the waiting request is shown, with no Reply and no New support request.
      await page.goto(`${ORIGIN}/portal/?fixture=homereader`);
      await page.getByRole('heading', { name: 'Waiting for a reply', exact: true }).waitFor();
      await page.getByText('We replied 10 minutes ago and are waiting for an answer.', { exact: true }).waitFor();
      assert.equal(await page.getByRole('link', { name: /^Reply/ }).count(), 0);
      assert.equal(await page.locator('main a[href="/portal/new.php"]').count(), 0);
      assert.deepEqual(await page.getByRole('navigation', { name: 'Start here' }).getByRole('link').allInnerTexts(), ['Ask Westy']);
      await page.getByText('You see the requests opened under your account.', { exact: true }).waitFor();
      assert.equal(await page.locator('body').evaluate(body => body.scrollWidth <= body.clientWidth), true);
      assert.deepEqual(consoleProblems, []);
      await context.close();
    }
  } finally {
    await browser.close();
    await rm(scratch, { recursive: true, force: true });
  }
});

if (!SERVE_MODE) test('direct employee Westy leads to one support action, with no viewer write action', async () => {
  const { pages, scratch } = await renderedFixtures();
  const browser = await chromium.launch();
  const evidence = process.env.PORTAL_HOME_EVIDENCE;
  if (evidence) await mkdir(evidence, { recursive: true });
  const workspaceApi = async route => {
    assert.equal(route.request().method(), 'GET');
    return route.fulfill({ json: { ok: true, state: {
      enabled: true, ai_available: true, can_write: true, conversation: null, turns: [], draft: null,
      devices: [{ reference: '1:' + 'a'.repeat(64), label: 'Front desk computer', connection: 'reporting' }],
    } } });
  };
  try {
    for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
      const { page, context, consoleProblems } = await openPortalPage(browser,
        { ...pages, workspace: pages.workspaceemployee, dashboard: pages.dashboardemployee }, viewport, workspaceApi);
      await page.goto(ORIGIN + '/portal/');
      await page.locator('#portal-chat-input:enabled').waitFor();
      await page.waitForFunction(() => document.getElementById('portal-chat-device').selectedIndex === 1);
      if (evidence) await page.screenshot({ path: path.join(evidence, `synthetic-after-employee-westy-${viewport.width}.png`) });
      if (viewport.width === 390) {
        await page.getByRole('button', { name: 'Toggle navigation' }).click();
        if (evidence) await page.screenshot({ path: path.join(evidence, 'synthetic-after-employee-menu-390.png') });
      }
      const nav = page.getByRole('navigation', { name: 'Customer portal' });
      assert.equal(await nav.getByRole('link', { name: 'Westy', exact: true }).getAttribute('aria-current'), 'page');
      assert.equal(await nav.getByRole('link', { name: 'Home', exact: true }).count(), 0);
      await nav.getByRole('link', { name: 'Your devices', exact: true }).waitFor();
      await page.getByRole('link', { name: 'My settings', exact: true }).waitFor();
      assert.equal(await page.getByRole('link', { name: 'Switch client', exact: true }).count(), 0);
      const support = nav.getByRole('link', { name: 'Support Requests', exact: true });
      assert.equal(await support.count(), 1);
      await support.click();
      const create = page.getByRole('link', { name: 'New support request', exact: true });
      await create.waitFor();
      assert.equal(await page.locator('a[href="/portal/new.php"]').count(), 1);
      assert.equal(await page.locator('main a[href="/portal/ticket.php?id=102"]').count(), 1);
      assert.equal(await page.getByRole('heading', { name: 'Service summaries', exact: true }).count(), 0);
      assert.equal(await page.locator('#portal-chat-bubble').evaluate(bubble => getComputedStyle(bubble).position), 'static');
      const contrast = await create.evaluate(link => {
        const luminance = rgb => rgb.match(/\d+/g).slice(0, 3).map(Number)
          .map(value => value / 255).map(value => value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4)
          .reduce((total, channel, index) => total + channel * [0.2126, 0.7152, 0.0722][index], 0);
        const style = getComputedStyle(link);
        const colors = [luminance(style.color), luminance(style.backgroundColor)];
        return (Math.max(...colors) + 0.05) / (Math.min(...colors) + 0.05);
      });
      assert.ok(contrast >= 4.5, `New support request contrast was ${contrast.toFixed(2)}:1`);
      if (evidence) await page.screenshot({ path: path.join(evidence, `synthetic-after-employee-requests-${viewport.width}.png`) });
      await create.click();
      await page.getByRole('heading', { name: 'What can we help with?' }).waitFor();
      await page.getByRole('link', { name: 'Cancel', exact: true }).click();
      await create.waitFor();
      assert.deepEqual(consoleProblems, []);
      await context.close();

      const viewer = await openPortalPage(browser, { ...pages, dashboard: pages.dashboardviewer }, viewport);
      await viewer.page.goto(ORIGIN + '/portal/requests.php');
      await viewer.page.getByRole('heading', { name: 'Support Requests', exact: true }).waitFor();
      assert.equal(await viewer.page.locator('a[href="/portal/new.php"]').count(), 0);
      assert.equal(await viewer.page.getByRole('heading', { name: 'Service summaries', exact: true }).count(), 0);
      assert.deepEqual(viewer.consoleProblems, []);
      await viewer.context.close();
    }
  } finally {
    await browser.close();
    await rm(scratch, { recursive: true, force: true });
  }
});

if (!SERVE_MODE) test('request page names its step, says what happens next and fits a desktop and a phone', async () => {
  const { pages, scratch } = await renderedFixtures();
  const browser = await chromium.launch();
  try {
    for (const viewport of [{ width: 1365, height: 900 }, { width: 390, height: 844 }]) {
      const phone = viewport.width < 700;
      const { page, context, consoleProblems } = await openPortalPage(browser, pages, viewport);
      for (const [fixture, step, lead] of [['ticketopen', 'Open', /^We have your request\.$/], ['ticketprogress', 'In progress', /^We replied (today|yesterday) at /],
        ['ticket', 'Waiting for your reply', /^It is your turn\.$/], ['ticketresolved', 'Resolved', /^Resolved (today|yesterday) at /]]) {
        await page.goto(`${ORIGIN}/portal/ticket.php?id=102&fixture=${fixture}`);
        await page.getByRole('heading', { name: 'What happens next' }).waitFor();
        await page.getByRole('heading', { name: 'Status', exact: true }).waitFor();
        const current = page.locator('.portal-progress-steps [aria-current="step"]');
        assert.equal(await current.count(), 1, `${fixture} marks one step`);
        assert.equal((await current.locator('.portal-progress-label').textContent()).replace(', done', ''), step);
        assert.match(await page.locator('.portal-next-lead').innerText(), lead);
        assert.equal(await page.locator('.portal-progress-summary').isVisible(), phone, 'the one-line step summary is the phone form');
        if (phone) {
          // The four marks stay; the words give way to "Step n of 4: ..." but remain for screen readers.
          assert.match(await page.locator('.portal-progress-summary').innerText(), new RegExp(`^Step [1-4] of 4: ${step}$`));
          assert.equal(await page.locator('.portal-progress-label').evaluateAll(labels => labels.every(label => label.getBoundingClientRect().width <= 1)), true);
          // What happens next is read before the conversation, not after the reply box.
          assert.equal(await page.evaluate(() => document.querySelector('.portal-next').getBoundingClientRect().top
            < document.querySelector('.thread').getBoundingClientRect().top), true);
        } else {
          assert.equal(await page.locator('.portal-progress-steps li').evaluateAll(steps => new Set(steps.map(item => Math.round(item.getBoundingClientRect().top))).size), 1,
            'the four steps sit on one line');
          assert.equal(await page.locator('.portal-progress-label').evaluateAll(labels => labels.every(label => label.getBoundingClientRect().height < 30)), true);
        }
        assert.equal(await page.locator('.portal-progress-mark').evaluateAll(marks => marks.every(mark => mark.getBoundingClientRect().width === 28)), true);
        assert.equal(await page.locator('main').evaluate(main => /Premium|elapsed minutes|never shown here|\bticket\b/i.test(main.innerText)), false);
        assert.equal(await page.locator('body').evaluate(body => body.scrollWidth <= innerWidth), true, `${fixture} fits ${viewport.width}px`);
        assert.equal(await page.getByRole('button', { name: 'Send reply' }).count(), fixture === 'ticketresolved' ? 0 : 1);
        // A step is drawn as done only when the record shows it happened: a resolved request never claims it waited for the customer.
        assert.deepEqual(await page.locator('.portal-progress-steps li').evaluateAll(steps => steps.map(item => item.className.replace('is-', ''))),
          { ticketopen: ['now', 'later', 'later', 'later'], ticketprogress: ['done', 'now', 'later', 'later'],
            ticket: ['done', 'done', 'now', 'later'], ticketresolved: ['done', 'done', 'skipped', 'done'] }[fixture]);
        if (fixture === 'ticketprogress') assert.match(await page.locator('.portal-next-body').innerText(), /You can answer below\./);
      }
      await page.goto(`${ORIGIN}/portal/ticket.php?id=102&fixture=ticketviewer`);
      await page.getByText('You can read this request but not reply to it.', { exact: true }).waitFor();
      assert.equal(await page.locator('main form, .portal-waiting-callout').count(), 0);
      assert.match(await page.locator('.portal-next-lead').innerText(), /^We are waiting for an answer from your business\.$/);
      assert.deepEqual(consoleProblems, []);
      await context.close();
    }
  } finally {
    await browser.close();
    await rm(scratch, { recursive: true, force: true });
  }
});

if (!SERVE_MODE) test('mobile discovery honors its gate and preserves device navigation for admins and viewers', async () => {
  const { pages, scratch } = await renderedFixtures();
  const browser = await chromium.launch();
  try {
    for (const viewport of [{ width: 1365, height: 900 }, { width: 390, height: 844 }]) {
      for (const viewer of [false, true]) {
        const enabledPages = { ...pages, devices: pages[viewer ? 'devicesmobileviewer' : 'devicesmobile'], mobile: pages[viewer ? 'mobileviewer' : 'mobile'], help: pages[viewer ? 'helpviewer' : 'help'] };
        const { page, context, consoleProblems } = await openPortalPage(browser, enabledPages, viewport);
        await page.goto(`${ORIGIN}/portal/devices.php`);
        await page.getByRole('heading', { name: 'Your devices', exact: true }).waitFor();
        assert.equal(await page.getByRole('link', { name: 'Computer checks', exact: true }).count(), 2);
        assert.equal(await page.getByRole('button', { name: 'Create Windows setup link', exact: true }).count(), viewer ? 0 : 1);
        const evidence = process.env.PORTAL_MOBILE_EVIDENCE;
        if (evidence && !viewer) await page.screenshot({ path: path.join(evidence, `mobile-entry-${viewport.width}.png`), fullPage: true });
        await page.getByRole('link', { name: 'Phones, tablets & Macs', exact: true }).click();
        await page.getByRole('heading', { name: 'Phones, tablets & Macs', exact: true }).waitFor();
        assert.equal(new URL(page.url()).pathname, '/portal/mobile.php');
        assert.equal(await page.getByRole('button', { name: 'Create Windows setup link', exact: true }).count(), 0);
        assert.equal(await page.locator('nav[aria-label="Customer portal"] a[aria-current="page"]').count(), 1);
        assert.equal(await page.locator('nav[aria-label="Customer portal"] a[aria-current="page"]').textContent(), 'Your devices');
        assert.equal(await page.locator('body').evaluate(body => body.scrollWidth <= body.clientWidth), true);
        if (evidence && !viewer) await page.screenshot({ path: path.join(evidence, `mobile-current-${viewport.width}.png`), fullPage: true });
        await page.getByRole('link', { name: 'Computer installation & support', exact: true }).click();
        await page.getByRole('heading', { name: 'Your devices', exact: true }).waitFor();
        await page.getByRole('link', { name: 'Computer checks', exact: true }).first().click();
        await page.getByRole('heading', { name: 'Front desk computer', exact: true }).waitFor();
        assert.equal(await page.locator('nav[aria-label="Customer portal"] a[aria-current="page"]').textContent(), 'Your devices');
        assert.deepEqual(consoleProblems, []);
        await context.close();

        const disabledPages = { ...pages, devices: pages[viewer ? 'devicesviewer' : 'devices'] };
        const disabled = await openPortalPage(browser, disabledPages, viewport);
        await disabled.page.goto(`${ORIGIN}/portal/devices.php`);
        assert.equal(await disabled.page.locator('a[href="/portal/mobile.php"]').count(), 0);
        assert.equal(await disabled.page.getByRole('link', { name: 'Computer checks', exact: true }).count(), 2);
        assert.equal(await disabled.page.locator('body').evaluate(body => body.scrollWidth <= body.clientWidth), true);
        if (evidence && !viewer) await disabled.page.screenshot({ path: path.join(evidence, `mobile-disabled-${viewport.width}.png`), fullPage: true });
        assert.deepEqual(disabled.consoleProblems, []);
        await disabled.context.close();
      }
    }
  } finally {
    await browser.close();
    await rm(scratch, { recursive: true, force: true });
  }
});

if (!SERVE_MODE) test('computer checks preserve explicit consent, exact repair review and honest outcomes on desktop and mobile',async()=>{
  const {pages,scratch}=await renderedFixtures();const browser=await chromium.launch();
  try {
    for(const viewport of [{width:1365,height:900},{width:390,height:844}]) {
      const {page,context,consoleProblems}=await openPortalPage(browser,pages,viewport);
      const posts=[];page.on('request',r=>{if(r.method()==='POST'&&r.url().includes('device_help.php'))posts.push(new URLSearchParams(r.postData()));});
      await page.goto(`${ORIGIN}/portal/device_help.php`);
      await page.getByRole('heading',{name:'Front desk computer'}).waitFor();
      await page.getByText(/Usable RAM: 16\.0 GB; 8\.0 GB available/).waitFor();
      await page.getByText('Run another health check',{exact:true}).click();
      await page.getByRole('button',{name:'Run health check',exact:true}).click();
      assert.equal(posts.length,0,'unchecked health consent sends nothing');
      await page.getByText('Run another health check',{exact:true}).click();
      await page.getByRole('button',{name:'Review print-service repair',exact:true}).click();
      await page.getByText('Ready for your review',{exact:true}).waitFor();
      assert.equal(posts.at(-1).get('action'),'repair_propose');
      await page.getByRole('button',{name:'Approve this repair',exact:true}).click();
      assert.equal(posts.length,1,'review alone and unchecked repair consent cannot approve');
      assert.equal(await page.locator('body').evaluate(e=>e.scrollWidth<=innerWidth),true);
      const evidence=process.env.PORTAL_DEVICE_EVIDENCE;
      await page.getByRole('heading',{name:'Front desk computer'}).click();await page.evaluate(()=>scrollTo(0,0));
      if(evidence)await page.screenshot({path:path.join(evidence,`repair-review-${viewport.width}.png`),fullPage:true});
      await page.getByRole('checkbox',{name:/I approve restarting/}).check();
      await page.getByRole('button',{name:'Approve this repair',exact:true}).click();
      await page.getByText('The repair reported completion. Waiting for two separate health checks.',{exact:true}).waitFor();
      assert.equal(posts.at(-1).get('action'),'repair_approve');
      assert.equal(posts.length,2);
      for(const fixture of ['helpverified','helpunknown','helpviewer']) {
        await page.goto(`${ORIGIN}/portal/device_help.php?fixture=${fixture}`);
        assert.deepEqual(await page.locator('main.portal-device-help > a[href="/portal/devices.php"]').evaluate(a=>({name:a.textContent.trim(),mark:a.querySelector('svg')?.getAttribute('aria-hidden')})),
          {name:'Your devices',mark:'true'},'the way back is a drawn chevron and the words, not a typed arrow');
        assert.equal(await page.getByRole('button',{name:'Approve this repair',exact:true}).count(),0);
        assert.equal(await page.locator('body').evaluate(e=>e.scrollWidth<=innerWidth),true);
        if(fixture==='helpverified'){
          await page.getByText('Try printing now.',{exact:false}).waitFor();
          await page.locator('.portal-health-service').getByText('Running',{exact:true}).waitFor();
          assert.equal(await page.getByText('Stopped',{exact:true}).count(),0);
          assert.equal(await page.getByRole('button',{name:'Review print-service repair',exact:true}).count(),0);
        }
        if(fixture==='helpunknown'){
          await page.getByText('Support review needed',{exact:true}).waitFor();
          assert.equal(await page.getByRole('button',{name:'Run health check',exact:true}).count(),0);
          assert.equal(await page.getByRole('button',{name:'Review print-service repair',exact:true}).count(),0);
        }
        if(fixture==='helpviewer')assert.equal(await page.getByRole('button',{name:'Run health check',exact:true}).count(),0);
        if(evidence)await page.screenshot({path:path.join(evidence,`${fixture}-${viewport.width}.png`),fullPage:true});
      }
      await page.goto(`${ORIGIN}/portal/device_help.php`);
      await page.getByText('Run another health check',{exact:true}).click();
      await page.getByRole('checkbox',{name:/I authorize this health check/}).check();
      await page.getByRole('button',{name:'Run health check',exact:true}).click();
      await page.getByText('The repair reported completion. Waiting for two separate health checks.',{exact:true}).waitFor();
      assert.equal(posts.at(-1).get('action'),'health_start');
      assert.deepEqual(consoleProblems,[]);
      await context.close();
    }
  }finally{await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('Westy source chips use the supplied Guide links and plain-text labels', async () => {
  const {pages, scratch} = await renderedFixtures();
  const browser = await chromium.launch();
  const workspace = pages.workspace;
  const idOrigin = 'https://accounts.example.test:8443';
  const withLabels = (origin, markupHref) => workspace
    .replace(/data-help-id-origin="[^"]*"/, `data-help-id-origin="${origin}"`)
    .replace(/data-help-labels="[^"]*"/, `data-help-labels='${JSON.stringify({
      'sh-requests': {label: 'Open a support request', href: '/portal/guide.php#requests'},
      'id-passkey-add': {label: 'Add a passkey', href: origin + '/help.php#passkey-add'},
      'id-passkey-use': {label: 'Use a passkey', href: origin + '/help.php'},
      'id-foreign': {label: 'Foreign source', href: 'https://evil.example/help.php#x'},
      'id-foreign-page': {label: 'Foreign help page', href: 'https://evil.example/help.php'},
      'id-query': {label: 'Unexpected query', href: origin + '/help.php?q=x'},
      'id-bad-anchor': {label: 'Invalid anchor', href: origin + '/help.php#Invalid'},
      'sh-x': {label: '<b>x</b>', href: markupHref},
    })}'`);
  const turn = (n, sources) => ({operation_key: String(n).repeat(32), state: 'complete', input_text: 'Question ' + n,
    reply: {reply: 'Answer ' + n, tools: [], sources}});
  const state = {enabled: true, ai_available: true, can_write: true, conversation: 'a'.repeat(32), conversations: [], draft: null,
    turns: [turn(1, ['sh-requests', 'id-passkey-add', 'id-passkey-use', 'id-foreign', 'sh-x']),
      turn(2, ['sh-x', 'sh-unknown', 'id-foreign-page', 'id-bad-anchor', 'id-query'])]};
  try {
    pages.workspace = withLabels(idOrigin, 'javascript:alert(1)');
    const {page, context} = await openPortalPage(browser, pages, {width: 390, height: 844},
      route => route.fulfill({json: {ok: true, state}}));
    await page.goto(`${ORIGIN}/portal/`);
    await page.getByText('Answer 2', {exact: true}).waitFor();
    const answers = page.getByRole('article', {name: 'Westy', exact: true});
    const sources = answers.first().getByRole('navigation', {name: 'Sources', exact: true});
    const links = sources.getByRole('link');
    assert.deepEqual(await links.allTextContents(), ['Open a support request', 'Add a passkey', 'Use a passkey']);
    assert.equal(await links.first().getAttribute('href'), '/portal/guide.php#requests');
    assert.equal(await links.first().getAttribute('target'), null);
    assert.equal(await links.first().getAttribute('rel'), null);
    for (const [name, href] of [['Add a passkey', idOrigin + '/help.php#passkey-add'], ['Use a passkey', idOrigin + '/help.php']]) {
      const link = sources.getByRole('link', {name, exact: true});
      assert.equal(await link.getAttribute('href'), href);
      assert.equal(await link.getAttribute('target'), '_blank');
      assert.equal(await link.getAttribute('rel'), 'noopener noreferrer');
    }
    assert.deepEqual(await sources.locator('span.portal-source-chip').allTextContents(), ['Foreign source', '<b>x</b>']);
    assert.equal(await answers.locator('a.portal-source-chip').count(), 3);
    assert.equal(await answers.locator('b').count(), 0);
    assert.equal(await answers.nth(1).locator('nav').count(), 0, 'a reply with only rejected sources has no source navigation');
    assert.deepEqual(await answers.nth(1).locator('span.portal-source-chip').allTextContents(),
      ['<b>x</b>', 'Foreign help page', 'Invalid anchor', 'Unexpected query']);

    pages.workspace = withLabels(idOrigin, '/portal/guide.php#x');
    await page.reload();
    await answers.nth(1).getByRole('link', {name: '<b>x</b>', exact: true}).waitFor();
    assert.equal(await answers.locator('b').count(), 0, 'even an accepted link displays its label as text');
    for (const invalidOrigin of ['http://accounts.example.test', idOrigin + '/path']) {
      pages.workspace = withLabels(invalidOrigin, idOrigin + '/help.php#Invalid');
      await page.reload();
      await page.getByText('Answer 2', {exact: true}).waitFor();
      assert.deepEqual(await links.allTextContents(), ['Open a support request'], 'only the portal link survives an invalid ID origin');
      assert.equal(await sources.getByText('Add a passkey', {exact: true}).count(), 1);
      assert.equal(await sources.getByText('Use a passkey', {exact: true}).count(), 1);
    }
    await context.close();
  } finally {
    await browser.close();
    await rm(scratch, {recursive: true, force: true});
  }
});

if (!SERVE_MODE) test('private composer preserves review, receipt recovery and mobile focus boundaries', async () => {
  const {pages,scratch}=await renderedFixtures();const browser=await chromium.launch();
  let saved=null,sends=0,deny=false,receiptRecovery=false;
  const state={enabled:true,ai_available:true,ai_model:{model:'GPT-6 Astra',effort:'Medium'},can_write:true,conversation:'a'.repeat(32),turns:[],draft:null};
  const handler=async route=>{
    if(deny)return route.fulfill({status:401,contentType:'application/json',body:JSON.stringify({ok:false,reason:'sign_in'})});
    if(route.request().method()==='POST'){
      assert.equal(route.request().headers()['x-portal-csrf'],'c'.repeat(64));
      const request=route.request().postDataJSON();
      if(request.action==='message'){
        state.turns.push({operation_key:request.operation,state:'complete',input_text:request.message,reply:{reply:'Guidance <img src=x onerror=alert(1)> is text.',sources:['sh-requests'],draft_subject:'Printer is offline',draft_body:'The printer is offline.'}});
        return route.fulfill({contentType:'text/event-stream',body:'event: done\ndata: '+JSON.stringify({state})+'\n\n'});
      }
      if(request.action==='save_draft'){
        saved=request;state.draft={...request,revision:1,state:'draft'};
      }
      if(request.action==='handoff'){
        assert.equal(request.reviewed,true);assert.equal(request.revision,1);sends++;
        state.draft={draft_key:state.draft.draft_key,revision:1,state:'sent',subject:null,body:null,ticket_id:102,ticket_url:'/portal/ticket.php?id=102'};
        // The server committed but the response was lost. UI must GET, not resend.
        receiptRecovery=true;return route.abort('failed');
      }
    }
    if(receiptRecovery){
      assert.equal(new URL(route.request().url()).searchParams.get('receipt'),state.draft.draft_key);
      receiptRecovery=false;
      return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state:{...state,receipt:state.draft}})});
    }
    return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state})});
  };
  try{
    const desktop=await openPortalPage(browser,pages,{width:1365,height:850},handler);
    await desktop.page.goto(`${ORIGIN}/portal/`);
    // The model and effort in use are shown read-only under the composer.
    await desktop.page.getByText('Model: GPT-6 Astra · Medium effort',{exact:true}).waitFor();
    const input=desktop.page.getByRole('textbox',{name:'Ask Westy about your computer'});
    await input.fill('Help me report the printer.');await desktop.page.getByRole('button',{name:'Send message',exact:true}).click();
    await desktop.page.getByText('Guidance <img src=x onerror=alert(1)> is text.',{exact:true}).waitFor();
    await desktop.page.getByRole('navigation',{name:'Sources'}).getByRole('link',{name:'Open a support request',exact:true}).waitFor();
    assert.equal(await desktop.page.locator('#portal-chat-messages img[src="x"]').count(),0);
    const box=await desktop.page.locator('#portal-chat-panel').boundingBox();
    assert.ok(box.width>500,'large composer remains in the page, unaffected by staff widget IDs');
    assert.equal(await desktop.page.locator('#portal-chat-bubble').count(),0);
    assert.equal(await desktop.page.getByRole('textbox',{name:'Ask Westy about your computer'}).count(),1);
    await desktop.page.getByRole('button',{name:'Edit suggested request'}).click();
    await desktop.page.getByLabel('What happened and who is affected?').fill('Exact reviewed text, with no private transcript.');
    await desktop.page.getByRole('button',{name:'Save & review request'}).click();
    await desktop.page.getByRole('heading',{name:'Review before sending'}).waitFor();
    assert.equal(await desktop.page.getByRole('button',{name:'Send request',exact:true}).isEnabled(),false);
    await desktop.page.getByRole('checkbox').check();await desktop.page.getByRole('button',{name:'Send request',exact:true}).click();
    await desktop.page.getByText('Request #102 received',{exact:true}).waitFor();
    assert.equal(sends,1);assert.equal(saved.body,'Exact reviewed text, with no private transcript.');
    await desktop.page.reload();await desktop.page.getByText('Request #102 received',{exact:true}).waitFor();
    await desktop.page.goto(`${ORIGIN}/portal/ticket.php?id=102`);
    await desktop.page.getByRole('button',{name:'Westy Continue chat'}).click();
    await desktop.page.getByText('Guidance <img src=x onerror=alert(1)> is text.',{exact:true}).waitFor();
    await desktop.context.close();
    const mobile=await openPortalPage(browser,pages,{width:390,height:844},handler);
    await mobile.page.goto(`${ORIGIN}/portal/ticket.php?id=102`);
    await mobile.page.getByRole('button',{name:'Westy',exact:true}).click();
    await mobile.page.getByRole('dialog',{name:'Private conversation with Westy'}).waitFor();
    assert.equal(await mobile.page.locator('.portal-content').evaluate(e=>e.inert),true);
    assert.equal(await mobile.page.locator('body').evaluate(e=>e.scrollWidth<=innerWidth),true);
    await mobile.page.getByRole('textbox',{name:'Ask Westy about your computer'}).press('Escape');
    assert.equal(await mobile.page.locator('#portal-chat-bubble').evaluate(e=>e===document.activeElement),true);
    deny=true;await mobile.page.reload();await mobile.page.getByRole('button',{name:'Westy',exact:true}).click();
    await mobile.page.getByText('Sign in again to continue.',{exact:true}).waitFor();
    // The fuller sentence stays as the tooltip; someone signed out is not offered a request they cannot open.
    assert.equal(await mobile.page.locator('#portal-chat-status').getAttribute('title'),'Your sign-in ended or access changed. Sign in again to continue.');
    assert.equal(await mobile.page.locator('#portal-chat-status + a').count(),0);
    assert.equal(await mobile.page.getByText('Request #102 received',{exact:true}).count(),0);
    await mobile.context.close();
  }finally{await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('Secure Plus requires separate order and installation consent and separates provider evidence', async () => {
  const {pages,scratch}=await renderedFixtures();
  const browser=await chromium.launch();
  try {
    for(const viewport of [{width:1365,height:900},{width:390,height:844}]) {
      const {page,context,consoleProblems}=await openPortalPage(browser,pages,viewport);
      page.setDefaultTimeout(10000);
      await page.goto(ORIGIN+'/portal/devices.php');
      await page.getByRole('link',{name:'Secure Plus'}).first().click();
      await page.getByRole('heading',{name:'No Secure Plus order for this computer'}).waitFor();
      await page.getByRole('button',{name:'Review Secure Plus',exact:true}).click();
      await page.getByRole('button',{name:'Accept $15/month order',exact:true}).waitFor();
      assert.equal(await page.locator('form:has(button:text-is("Accept $15/month order"))').evaluate(f=>f.checkValidity()),false);
      assert.equal(await page.evaluate(()=>{
        const b=document.getElementById('portal-chat-bubble').getBoundingClientRect();
        return [...document.querySelectorAll('.portal-device-card,.portal-device-setup')].every(e=>{
          const r=e.getBoundingClientRect();return r.right<=b.left||r.left>=b.right||r.bottom<=b.top||r.top>=b.bottom;
        });
      }),true,'Westy stays outside the complete order, terms and receipt text');
      if(process.env.PORTAL_SECURITY_EVIDENCE)await page.screenshot({path:path.join(process.env.PORTAL_SECURITY_EVIDENCE,'security-review-'+viewport.width+'.png'),fullPage:true});
      let writes=0;
      page.on('request',r=>{if(r.method()==='POST'&&new URL(r.url()).pathname==='/portal/security.php')writes++;});
      await page.getByRole('button',{name:'Accept $15/month order',exact:true}).click();
      assert.equal(writes,0,'unchecked commercial consent cannot submit');
      await page.getByRole('checkbox').check();
      await page.getByRole('button',{name:'Accept $15/month order',exact:true}).click();
      await page.getByRole('button',{name:'Continue setup',exact:true}).waitFor();
      assert.equal(await page.getByRole('button',{name:'Install on this computer',exact:true}).count(),0);
      await page.getByRole('button',{name:'Continue setup',exact:true}).click();
      await page.getByRole('button',{name:'Install on this computer',exact:true}).waitFor();
      const before=writes;
      await page.getByRole('button',{name:'Install on this computer',exact:true}).click();
      assert.equal(writes,before,'unchecked installation consent cannot submit');
      await page.getByRole('checkbox').check();
      await page.getByRole('button',{name:'Install on this computer',exact:true}).click();
      await page.getByText('Checking provider enrollment',{exact:true}).waitFor();
      assert.equal(await page.getByText('Not yet verified',{exact:true}).count(),2);
      await page.getByRole('button',{name:'Check setup status',exact:true}).click();
      await page.getByText('Provider confirmed',{exact:true}).waitFor();
      await page.getByText('Current',{exact:true}).waitFor();
      assert.equal(await page.getByText('Not yet verified',{exact:true}).count(),1,'MDR stays unknown until independently observed');
      assert.equal(await page.locator('body').evaluate(e=>e.scrollWidth<=innerWidth),true);
      assert.equal(await page.evaluate(()=>{
        const bubble=document.getElementById('portal-chat-bubble'),b=bubble.getBoundingClientRect();
        return [...document.querySelectorAll('.portal-device-card,.portal-device-setup')].every(e=>{
          const r=e.getBoundingClientRect();return !r.width||!r.height||r.right<=b.left||r.left>=b.right||r.bottom<=b.top||r.top>=b.bottom;
        });
      }),true,'Westy stays outside complete installation and receipt content');
      if(viewport.width<700)await page.getByRole('button',{name:'Toggle navigation'}).click();
      assert.equal(await page.getByRole('navigation',{name:'Customer portal'}).getByRole('link',{name:'Your devices',exact:true}).getAttribute('aria-current'),'page');
      assert.equal(await page.locator('#portal-nav a[href="/portal/devices.php"]').count(),1,'one primary devices link, without an Account duplicate');
      if(viewport.width<700)await page.getByRole('button',{name:'Toggle navigation'}).click();
      if(process.env.PORTAL_SECURITY_EVIDENCE)await page.screenshot({path:path.join(process.env.PORTAL_SECURITY_EVIDENCE,'security-installed-'+viewport.width+'.png'),fullPage:true});
      await page.goto(ORIGIN+'/portal/security.php?fixture=securityunknown');
      await page.getByText(/before trying another install/).waitFor();
      assert.equal(await page.getByRole('button',{name:'Install on this computer',exact:true}).count(),0);
      await page.goto(ORIGIN+'/portal/security.php?fixture=securityexpired');
      await page.getByRole('button',{name:'Review setup for existing order',exact:true}).click();
      await page.getByRole('button',{name:'Approve setup for existing order',exact:true}).waitFor();
      assert.equal(await page.getByRole('button',{name:'Accept $15/month order',exact:true}).count(),0);
      await page.getByText(/does not place another order or change its price or terms/).waitFor();
      const beforeRenew=writes;
      if(process.env.PORTAL_SECURITY_EVIDENCE)await page.screenshot({path:path.join(process.env.PORTAL_SECURITY_EVIDENCE,'security-recovery-'+viewport.width+'.png'),fullPage:true});
      await page.getByRole('button',{name:'Approve setup for existing order',exact:true}).click();
      assert.equal(writes,beforeRenew,'unchecked fresh setup consent cannot submit');
      await page.getByRole('checkbox').check();
      await page.getByRole('button',{name:'Approve setup for existing order',exact:true}).click();
      await page.getByRole('button',{name:'Continue setup',exact:true}).waitFor();
      assert.equal(await page.getByRole('button',{name:'Install on this computer',exact:true}).count(),0,'fresh setup consent still requires separate install');
      await page.goto(ORIGIN+'/portal/security.php?fixture=securityviewer');
      assert.equal(await page.locator('form[action^="/portal/security.php"]').count(),0);
      assert.deepEqual(consoleProblems,[]);
      await context.close();
    }
  }finally{await browser.close();await rm(scratch,{recursive:true,force:true});}
});


if (!SERVE_MODE) test('computer access accepts fragments and legacy links through the explicit CSRF form', async () => {
  const scratch = await mkdtemp(path.join(tmpdir(), 'safeharbor-computer-access-'));
  const lib = path.join(scratch, 'app/lib');
  const portal = path.join(scratch, 'app/public/portal');
  const assets = path.join(scratch, 'app/public/assets/js');
  const controller = '/portal/computer-access.php';
  const script = '/assets/js/portal-computer-access.js';
  const code = 'a'.repeat(64);
  const secondCode = 'b'.repeat(64);
  const csrf = 'c'.repeat(64);
  const reference = '1:' + 'd'.repeat(64);
  await Promise.all([lib, portal, assets].map(directory => mkdir(directory, { recursive: true })));
  await Promise.all([
    copyFile(path.join(ROOT, 'app/public', controller), path.join(portal, 'computer-access.php')),
    copyFile(path.join(ROOT, 'app/public', script), path.join(assets, 'portal-computer-access.js')),
    copyFile(path.join(ROOT, 'app/public/assets/js/portal-devices.js'), path.join(assets, 'portal-devices.js')),
    writeFile(path.join(lib, 'portal_auth.php'), '<?php'),
    writeFile(path.join(lib, 'portal_devices.php'), '<?php'),
    writeFile(path.join(lib, 'portal_render.php'), '<?php require $argv[1];'),
    writeFile(path.join(lib, 'bootstrap.php'), String.raw`<?php
$input = json_decode($argv[2], true, 8, JSON_THROW_ON_ERROR);
$_SERVER['REQUEST_METHOD'] = $input['method'];
$_SERVER['REQUEST_URI'] = $input['uri'];
parse_str(parse_url($input['uri'], PHP_URL_QUERY) ?? '', $_GET);
$_POST = $input['form'];
$calls = [];
register_shutdown_function(static function () use (&$calls): void {
    fwrite(STDERR, json_encode($calls, JSON_THROW_ON_ERROR));
});
function cfg(string $key, mixed $default = null): mixed { return $default; }
function enforce_https(): void {}
function db(): mixed { return null; }
function portal_enabled(): bool { return true; }
function portal_safe_return_path(mixed $value): string { return '/portal/'; }
function portal_csrf_token(): string { return str_repeat('c', 64); }
function portal_csrf_valid(mixed $value): bool { return $value === portal_csrf_token(); }
function portal_authenticated_context(mixed $pdo): ?array {
    global $input;
    return $input['role'] === '' ? null : [
        'identity' => ['role' => $input['role'], 'display_name' => 'Fixture member'],
        'binding' => ['client_name' => 'Fixture company'],
    ];
}
function portal_devices_can_manage(array $context): bool { return $context['identity']['role'] === 'client_owner'; }
class PortalDevicesException extends RuntimeException {
    public function __construct(public readonly string $reason, int $status) { parent::__construct($reason, $status); }
}
function portal_devices_error(string $reason): string { return 'Fixture refusal: ' . $reason; }
function portal_devices_request(mixed $pdo, array $context, string $action, array $values): array {
    global $calls;
    $calls[] = ['action' => $action, 'role' => $context['identity']['role'], 'values' => $values];
    return match ($action) {
        'device_access_create' => ['token' => str_repeat('a', 64)],
        'device_access_redeem' => ['state' => 'active'],
        'device_access_list' => ['items' => [], 'next_after' => null],
        default => throw new LogicException('Unexpected fixture service action'),
    };
}
`),
  ]);

  function render(role, uri = controller, method = 'GET', form = {}) {
    const result = spawnSync('php', [path.join(portal, 'computer-access.php'),
      path.join(ROOT, 'app/lib/portal_render.php'), JSON.stringify({ role, uri, method, form })], { encoding: 'utf8' });
    assert.equal(result.status, 0, result.stderr);
    return { html: result.stdout, calls: JSON.parse(result.stderr) };
  }

  let browser;
  try {
    for (const action of [undefined, 'unknown', 'device_access_redeem']) {
      const result = render('client_staff', controller, 'POST', { action, token: code, csrf: action === 'device_access_redeem' ? 'bad' : csrf });
      assert.deepEqual(result.calls, [], 'missing action, unknown action or stale CSRF cannot redeem');
      assert.match(result.html, /Fixture refusal: (role|sign_in)/);
    }
    const owner = render('client_owner', controller, 'POST', {
      action: 'device_access_create', csrf, device_reference: reference, request_key: 'e'.repeat(32),
    });
    assert.ok(owner.html.includes('https://safeharbor.8westit.com' + controller + '#token=' + code), 'new links carry the code in the fragment');

    browser = await chromium.launch();
    for (const javaScriptEnabled of [true, false]) {
      const context = await browser.newContext({ javaScriptEnabled });
      const page = await context.newPage();
      let role = javaScriptEnabled ? '' : 'client_viewer';
      const submissions = [];
      const serviceCalls = [];
      const network = [];
      await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        network.push({ path: url.pathname, query: url.search, method: request.method() });
        if (url.pathname === controller) {
          const form = Object.fromEntries(new URLSearchParams(request.postData() ?? ''));
          if (request.method() === 'POST') submissions.push({ query: url.search, form });
          const result = render(role, url.pathname + url.search, request.method(), form);
          serviceCalls.push(...result.calls);
          return route.fulfill({ contentType: 'text/html', body: result.html });
        }
        if (url.pathname === script) {
          return route.fulfill({ contentType: 'text/javascript', body: await readFile(path.join(assets, 'portal-computer-access.js')) });
        }
        if (url.pathname === '/portal/login.php') return route.fulfill({ contentType: 'text/html', body: 'Fixture sign-in' });
        if (url.pathname === '/assets/css/app.css') return route.fulfill({ contentType: 'text/css', body: APP_CSS });
        if (PORTAL_ASSETS[url.pathname]) {
          const [contentType, body] = PORTAL_ASSETS[url.pathname];
          return route.fulfill({ contentType, body });
        }
        return route.fulfill({ status: 204, body: '' });
      });
      try {
        const open = fragment => page.goto(ORIGIN + controller + '#token=' + fragment);
        if (javaScriptEnabled) {
          await open(code);
          const login = page.getByRole('link', { name: 'Continue with 8 West ID' });
          assert.equal(new URL(await login.getAttribute('href'), ORIGIN).searchParams.get('next'), '/portal/');
          // The sign-in page says what the portal is for and which account to use, and nothing about data boundaries.
          await page.getByText('Get help with your computers.', { exact: true }).waitFor();
          await page.getByText('Sign in with the account your organization gave you.', { exact: true }).waitFor();
          assert.equal(await page.locator('input[name="token"]').count(), 0);
          await login.click();
          role = 'client_staff';
          await open(code);
          await page.waitForFunction(() => location.hash === '');
          assert.equal(await page.locator('input[name="token"]').inputValue(), code);
          assert.equal(await page.getByLabel('Private access code').isVisible(), false);
          await page.evaluate(value => { location.hash = 'token=' + value + '&unexpected=1'; }, code);
          const manualCode = page.getByLabel('Private access code');
          await manualCode.waitFor();
          assert.equal(await manualCode.inputValue(), '', 'a malformed fragment clears the prior code');
          await page.evaluate(value => { location.hash = 'token=' + value; }, secondCode);
          await page.waitForFunction(value => !location.hash && document.querySelector('input[name="token"]').value === value, secondCode);
          assert.deepEqual(await page.evaluate(() => [localStorage.length, sessionStorage.length, document.cookie]), [0, 0, '']);
        } else {
          await open(code);
          await page.getByLabel('Private access code').fill(code);
        }
        assert.deepEqual(serviceCalls, [], 'opening or copying a link never redeems it');
        assert.ok(network.every(request => !request.query.includes(code) && !request.query.includes(secondCode)));
        const expected = javaScriptEnabled ? secondCode : code;
        await page.getByRole('button', { name: 'Use this computer' }).click();
        await page.getByRole('link', { name: 'Open Your devices' }).waitFor();
        assert.deepEqual(submissions, [{ query: '', form: { csrf, action: 'device_access_redeem', token: expected } }]);
        assert.deepEqual(serviceCalls, [{ action: 'device_access_redeem', role, values: { token: expected, display_name: 'Fixture member' } }]);

        await page.goto(ORIGIN + controller + '?token=' + code);
        assert.equal(await page.locator('input[name="token"]').inputValue(), code);
        assert.equal(serviceCalls.length, 1, 'legacy GET also requires confirmation');
        await page.getByRole('button', { name: 'Use this computer' }).click();
        await page.getByRole('link', { name: 'Open Your devices' }).waitFor();
        assert.deepEqual(submissions[1], { query: '', form: { csrf, action: 'device_access_redeem', token: code } });
        assert.equal(serviceCalls.length, 2);
      } finally {
        await context.close();
      }
    }
    // The owner's page: two numbered steps, and a new link that can be copied without leaving the page.
    {
      const context = await browser.newContext();
      const page = await context.newPage();
      const problems = [];
      page.on('pageerror', error => problems.push(error.message));
      await page.addInitScript(() => { window.copied = []; Object.defineProperty(navigator, 'clipboard', { value: { writeText: async text => { window.copied.push(text); } } }); });
      await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.pathname === controller) return route.fulfill({ contentType: 'text/html', body: owner.html });
        if (url.pathname === '/assets/css/app.css') return route.fulfill({ contentType: 'text/css', body: APP_CSS });
        if (PORTAL_ASSETS[url.pathname]) {
          const [contentType, body] = PORTAL_ASSETS[url.pathname];
          return route.fulfill({ contentType, body });
        }
        return route.fulfill({ status: 204, body: '' });
      });
      const newLink = 'https://safeharbor.8westit.com' + controller + '#token=' + code;
      for (const viewport of [{ width: 1365, height: 900 }, { width: 390, height: 844 }]) {
        await page.setViewportSize(viewport);
        await page.goto(ORIGIN + controller);
        assert.deepEqual(await page.locator('.portal-access-steps .setup-text > strong').allInnerTexts(), ['The person needs their own sign-in', 'Give them this computer']);
        assert.equal(await page.getByRole('link', { name: 'Invite a member in 8 West ID', exact: true }).getAttribute('href'), 'https://id.8westit.com/users.php#employee-invitations');
        assert.equal(await page.getByLabel('Private access link').inputValue(), newLink);
        await page.getByRole('button', { name: 'Copy', exact: true }).click();
        await page.getByText('Link copied. Send it to that person only.', { exact: true }).waitFor();
        assert.deepEqual(await page.evaluate(() => window.copied), [newLink]);
        assert.equal(await page.locator('main .btn-primary').count(), 0, 'once a link exists nothing filled competes with Copy');
        for (const target of await page.locator('.portal-access-steps a, .portal-access-steps button').all()) {
          assert.ok((await target.boundingBox()).height >= 44, 'controls are at least 44px tall');
        }
        assert.equal(await page.locator('body').evaluate(body => body.scrollWidth <= innerWidth), true);
      }
      assert.deepEqual(problems, []);
      await context.close();
    }
  } finally {
    await browser?.close();
    await rm(scratch, { recursive: true, force: true });
  }
});

if (!SERVE_MODE) test('customer device enrollment consent, link lifecycle and responsive states', async () => {
  const {pages,scratch}=await renderedFixtures();
  const browser=await chromium.launch();
  const evidence=process.env.PORTAL_DEVICE_EVIDENCE;
  const unobstructed=async page=>assert.equal(await page.evaluate(()=>{
    const bubble=document.getElementById('portal-chat-bubble'), b=bubble.getBoundingClientRect();
    return [...document.querySelectorAll('.portal-devices a,.portal-devices button,.portal-devices input')].filter(e=>e!==bubble).every(e=>{
      const r=e.getBoundingClientRect();return !r.width||!r.height||r.right<=b.left||r.left>=b.right||r.bottom<=b.top||r.top>=b.bottom;
    });
  }),true,'Westy trigger must not overlap device controls');
  const contrast=async locator=>assert.ok(await locator.evaluate(e=>{
    const luminance=c=>{const channels=c.match(/[\d.]+/g).slice(0,3).map(x=>Number(x)/255).map(x=>x<=0.04045?x/12.92:((x+0.055)/1.055)**2.4);return channels[0]*0.2126+channels[1]*0.7152+channels[2]*0.0722;};
    const s=getComputedStyle(e),a=luminance(s.color),b=luminance(s.backgroundColor);return(Math.max(a,b)+0.05)/(Math.min(a,b)+0.05);
  })>=4.5,'primary CTA text must meet normal-text contrast');
  try {
    for (const viewport of [{width:1365,height:900},{width:390,height:844}]) {
      const {page,context,consoleProblems}=await openPortalPage(browser,pages,viewport);
      page.setDefaultTimeout(10000);
      await page.goto(`${ORIGIN}/portal/devices.php`);
      assert.equal(await page.title(),'Your devices · Safeharbor');
      if(viewport.width<700)await page.getByRole('button',{name:'Toggle navigation'}).click();
      assert.equal(await page.getByRole('navigation',{name:'Customer portal'}).getByRole('link',{name:'Your devices',exact:true}).getAttribute('aria-current'),'page');
      if(viewport.width<700)await page.getByRole('button',{name:'Toggle navigation'}).click();
      await page.getByRole('heading',{name:'Connected computers'}).waitFor();
      // The device card's own heading: request forms also list this label as select options.
      await page.getByRole('heading',{name:'Front desk computer',exact:true}).waitFor();
      assert.deepEqual(await page.locator('.portal-device-card a').filter({hasText:'Computer access'}).evaluateAll(links=>links.map(link=>link.getAttribute('href'))),
        ['/portal/computer-access.php?device=1%3A'+'a'.repeat(64),'/portal/computer-access.php?device=2%3A'+'b'.repeat(64)]);
      assert.equal(await page.locator('body').evaluate(e=>e.scrollWidth<=innerWidth),true);
      assert.equal(await page.locator('img').evaluateAll(images=>images.every(i=>i.complete&&i.naturalWidth>0)),true);
      await unobstructed(page);
      const chat=page.locator('#portal-chat-bubble');await chat.click();
      await page.getByRole('region',{name:'Private conversation with Westy'}).or(page.getByRole('dialog',{name:'Private conversation with Westy'})).waitFor();
      await page.getByRole('button',{name:'Close Westy',exact:true}).click();
      assert.equal(await chat.evaluate(e=>e===document.activeElement),true);
      await contrast(page.getByRole('button',{name:'Create Windows setup link',exact:true}));
      if(evidence)await page.screenshot({path:path.join(evidence,`devices-${viewport.width}.png`),fullPage:true});
      await page.getByRole('button',{name:'Create Windows setup link',exact:true}).click();
      assert.equal(await page.getByRole('heading',{name:'Install on your Windows computer'}).count(),0);
      await page.getByRole('checkbox',{name:/I am authorized to add this computer/}).check();
      await page.getByRole('button',{name:'Create Windows setup link',exact:true}).click();
      await page.getByRole('heading',{name:'Install on your Windows computer'}).waitFor();
      assert.match(await page.getByRole('link',{name:'Download Milepost setup'}).getAttribute('href'),/^https:\/\/support\.8westit\.com\/download\.php\?t=/);
      const download=page.getByRole('link',{name:'Download Milepost setup'});
      await contrast(download);await download.hover();await contrast(download);await download.focus();await contrast(download);
      assert.notEqual(await download.evaluate(e=>getComputedStyle(e).outlineStyle),'none');
      await unobstructed(page);
      assert.equal(await page.locator('body').evaluate(e=>e.scrollWidth<=innerWidth),true);
      if(evidence&&viewport.width===1365)await page.screenshot({path:path.join(evidence,'devices-setup.png'),fullPage:true});
      await page.getByRole('button',{name:'Revoke',exact:true}).click();
      await page.getByText('Link revoked',{exact:true}).waitFor();
      assert.equal(await page.getByRole('button',{name:'Get setup link',exact:true}).count(),0);
      await page.goto(`${ORIGIN}/portal/devices.php?fixture=devicesviewer`);
      assert.equal(await page.locator('.portal-device-card a').filter({hasText:'Computer access'}).count(),0,'viewer has no per-device management action');
      assert.equal(await page.getByRole('button',{name:'Create Windows setup link',exact:true}).count(),0);
      assert.equal(await page.getByRole('button',{name:'Revoke',exact:true}).count(),0);
      await page.goto(`${ORIGIN}/portal/devices.php?fixture=devicesempty`);
      await page.getByRole('heading',{name:'No computers on this page yet'}).waitFor();
      await page.goto(`${ORIGIN}/portal/devices.php?fixture=deviceserror`);
      await page.getByRole('alert').getByText(/Device services are temporarily unavailable/).waitFor();
      assert.equal(await page.locator('body').evaluate(e=>e.scrollWidth<=innerWidth),true);
      assert.deepEqual(consoleProblems,[]);
      await context.close();
    }
  } finally {await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('adding a computer is three steps: confirm, install with a link to copy, then the new computer is announced', async () => {
  const {pages,scratch}=await renderedFixtures();
  const browser=await chromium.launch();
  const states=page=>page.locator('.portal-add-computer .setup-step').evaluateAll(steps=>steps.map(step=>step.className.replace('setup-step is-','')));
  const NEW={reference:'3:'+'c'.repeat(64),label:'Reception laptop'};
  const all=(...extra)=>({json:{ok:true,complete:true,computers:[...FIXTURE_COMPUTERS,...extra]}});
  const TICK=16000;
  // One page under a fake clock, with the watch read answered by `answers` in turn (the last one repeats).
  const waiting=async(viewport,fixture,answers,listAfter=pages.devices)=>{
    const reads=[];
    const opened=await openPortalPage(browser,{...pages,devices:listAfter,deviceWatch:()=>{reads.push(Date.now());return answers[Math.min(reads.length,answers.length)-1];}},viewport);
    opened.page.setDefaultTimeout(10000);
    await opened.page.clock.install();
    await opened.page.goto(`${ORIGIN}/portal/devices.php?fixture=${fixture}`);
    await opened.page.getByRole('heading',{name:'Install on your Windows computer'}).waitFor();
    return {...opened,reads};
  };
  const announced=page=>page.getByText(/ is connected\. It is under Connected computers\.$/).count();
  try {
    for (const viewport of [{width:1365,height:900},{width:390,height:844}]) {
      const {page,context,consoleProblems}=await openPortalPage(browser,pages,viewport);
      page.setDefaultTimeout(10000);
      await page.goto(`${ORIGIN}/portal/devices.php`);
      await page.getByRole('heading',{name:'Add a computer',exact:true}).waitFor();
      assert.deepEqual(await states(page),['current','later','later']);
      assert.equal(await page.locator('.portal-devices .btn-primary').count(),1,'one filled button');
      assert.equal(await page.getByRole('link',{name:'Add a computer',exact:true}).isVisible(),viewport.width<1100,'the jump link is for the one-column layout');
      assert.equal(await page.locator('main').evaluate(main=>/Bitdefender|Milepost|enroll|\bagent\b/i.test(main.innerText)),false);
      assert.deepEqual(consoleProblems,[]);
      await context.close();

      // A new computer appears: it is named, both remaining steps finish, and the list shows it.
      const arrived=await waiting(viewport,'devicesdownload',[all(),all(NEW)],pages.devices.replaceAll('Warehouse laptop','Reception laptop'));
      assert.deepEqual(await states(arrived.page),['done','current','later']);
      assert.equal(await arrived.page.locator('.portal-devices .btn-primary').count(),1,'the download is the one filled button');
      assert.equal(await arrived.page.evaluate(()=>document.querySelector('.portal-add-computer').getBoundingClientRect().top<document.getElementById('computers-heading').getBoundingClientRect().top),true,
        'while a setup file is waiting, the steps lead the page');
      await arrived.page.getByText('This page is checking for it and will show it here by itself.',{exact:false}).waitFor();
      assert.equal(arrived.reads.length,0,'the page already holds the whole list, so nothing is read before the first check');
      assert.equal(await arrived.page.locator('body').evaluate(body=>body.scrollWidth<=innerWidth),true);
      await arrived.page.clock.runFor(TICK);
      assert.equal(await announced(arrived.page),0,'the same two computers announce nothing');
      await arrived.page.clock.runFor(TICK);
      await arrived.page.getByText('Reception laptop is connected. It is under Connected computers.',{exact:true}).waitFor();
      await arrived.page.getByRole('heading',{name:'Reception laptop',exact:true}).waitFor();
      assert.deepEqual(await states(arrived.page),['done','done','done'],'install and wait are both finished once the computer is here');
      assert.equal(await arrived.page.locator('.portal-add-computer .setup-mark svg').count(),3);
      const after=arrived.reads.length;await arrived.page.clock.runFor(4*TICK);
      assert.equal(arrived.reads.length,after,'checking stops once the computer is found');
      assert.equal(after,2,'one small read per check');
      assert.deepEqual(arrived.consoleProblems,[]);
      await arrived.context.close();

      // The link is copied for a different computer.
      const copy=await openPortalPage(browser,pages,viewport);
      await copy.page.addInitScript(()=>{window.copied=[];Object.defineProperty(navigator,'clipboard',{value:{writeText:async text=>{window.copied.push(text);}}});});
      await copy.page.goto(`${ORIGIN}/portal/devices.php?fixture=devicesdownload`);
      const href=await copy.page.getByRole('link',{name:'Download Milepost setup'}).getAttribute('href');
      await copy.page.getByRole('button',{name:'Copy link',exact:true}).click();
      await copy.page.getByText('Link copied. Open it on the computer you want to add.',{exact:true}).waitFor();
      assert.deepEqual(await copy.page.evaluate(()=>window.copied),[href]);
      await copy.context.close();

      // The list could not be read when the page was made. The first good read is only the starting point:
      // the computers that were already there are not announced. A later one is.
      const blind=await waiting(viewport,'devicesdownloadfailed',[{status:503},all(),all(),all(NEW)]);
      await blind.page.clock.runFor(1000);
      assert.equal(blind.reads.length,1,'with no list to start from, the page reads once straight away');
      await blind.page.clock.runFor(TICK);await blind.page.clock.runFor(TICK);
      assert.equal(blind.reads.length,3);
      assert.equal(await announced(blind.page),0,'computers that were already there are never announced as new');
      assert.deepEqual(await states(blind.page),['done','current','later']);
      await blind.page.clock.runFor(TICK);
      await blind.page.getByText('Reception laptop is connected. It is under Connected computers.',{exact:true}).waitFor();
      await blind.context.close();

      // Reads that fail or cannot cover the whole list decide nothing; a list too long to read ends the watch with the plain sentence.
      const long=await waiting(viewport,'devicesdownload',[{status:503},{json:{ok:true,complete:false,computers:[NEW]}}]);
      await long.page.clock.runFor(TICK);
      assert.equal(await announced(long.page),0);
      await long.page.clock.runFor(TICK);
      await long.page.getByText('Choose Refresh status to check.',{exact:false}).waitFor();
      assert.equal(await announced(long.page),0,'a partial list never announces a computer');
      const stopped=long.reads.length;await long.page.clock.runFor(3*TICK);assert.equal(long.reads.length,stopped);
      await long.context.close();

      // The sign-in has ended: stop at once.
      const ended=await waiting(viewport,'devicesdownload',[{status:401}]);
      await ended.page.clock.runFor(TICK);
      await ended.page.getByText('Choose Refresh status to check.',{exact:false}).waitFor();
      await ended.page.clock.runFor(3*TICK);assert.equal(ended.reads.length,1);
      await ended.context.close();

      // Nothing new arrives: the page stops checking after five minutes and says what to do.
      const quiet=await waiting(viewport,'devicesdownload',[all()]);
      await quiet.page.clock.runFor(5*60*1000+TICK);
      await quiet.page.getByText('Not showing yet? Choose Refresh status, or ask Westy.',{exact:true}).waitFor();
      assert.deepEqual(await states(quiet.page),['done','current','later']);
      assert.ok(quiet.reads.length<=21,'at most one read every 15 seconds for five minutes');
      assert.deepEqual(quiet.consoleProblems,[]);
      await quiet.context.close();

      // A hidden tab checks nothing. Coming back to it brings the sentence up to date at once.
      const away=await waiting(viewport,'devicesdownload',[all()]);
      const hide=hidden=>away.page.evaluate(hidden=>{Object.defineProperty(document,'hidden',{configurable:true,get:()=>hidden});document.dispatchEvent(new Event('visibilitychange'));},hidden);
      await hide(true);
      await away.page.clock.runFor(5*60*1000+TICK);
      assert.equal(away.reads.length,0,'nothing is read while the tab is hidden');
      await away.page.getByText('This page is checking for it and will show it here by itself.',{exact:false}).waitFor();
      await hide(false);
      await away.page.getByText('Not showing yet? Choose Refresh status, or ask Westy.',{exact:true}).waitFor();
      assert.equal(away.reads.length,0,'past five minutes it stops without another read');
      await away.context.close();

      // Without the script, step 3 says only what is true: no promise of a page that updates by itself.
      const plain=await browser.newContext({viewport,javaScriptEnabled:false});
      const plainPage=await plain.newPage();
      await plainPage.setContent(pages.devicesdownload);
      const sentence=await plainPage.locator('#portal-device-wait').textContent();
      assert.match(sentence,/Choose Refresh status to check\.$/);assert.doesNotMatch(sentence,/by itself|is checking/);
      await plain.close();
    }
  } finally {await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('protection request submits four exact fields, retries only the same request and reloads without a POST or install', async () => {
  const {pages,scratch}=await renderedFixtures();
  const browser=await chromium.launch();
  try {
    for (const viewport of [{width:1365,height:900},{width:390,height:844}]) {
      const {page,context,consoleProblems}=await openPortalPage(browser,pages,viewport);
      page.setDefaultTimeout(10000);
      const posts=[];page.on('request',r=>{if(r.method()==='POST'&&new URL(r.url()).pathname==='/portal/devices.php')posts.push(new URLSearchParams(r.postData()));});
      await page.goto(`${ORIGIN}/portal/devices.php`);
      const request=page.locator('section[aria-labelledby="protection-heading"]');
      await request.getByRole('heading',{name:'Protection request',exact:true}).waitFor();
      assert.deepEqual(await request.locator('select[name="device_reference"] option').evaluateAll(o=>o.map(e=>[e.value,e.textContent])),
        [['','Choose a computer'],['1:'+'a'.repeat(64),'Front desk computer'],['2:'+'b'.repeat(64),'Warehouse laptop']]);
      await request.getByRole('button',{name:'Send protection request',exact:true}).click();
      assert.equal(posts.length,0,'an incomplete request sends nothing');
      await request.locator('select[name="device_reference"]').selectOption('1:'+'a'.repeat(64));
      await request.getByRole('radio',{name:'A new computer',exact:true}).check();
      await request.getByRole('button',{name:'Send protection request',exact:true}).click();
      await page.getByText(/has no confirmed result/).waitFor();
      const sent=posts.at(-1);
      assert.deepEqual([...sent.keys()].sort(),['action','computer','csrf','device_reference','request_key','same_as_device_reference']);
      assert.equal(sent.get('action'),'protection_request');assert.equal(sent.get('computer'),'new_computer');
      assert.equal(sent.get('device_reference'),'1:'+'a'.repeat(64));assert.match(sent.get('request_key'),/^[a-f0-9]{32}$/);
      assert.equal(sent.get('same_as_device_reference'),'','a new computer leaves the earlier record empty; the server sends JSON null');
      assert.equal(await page.getByText(/Earlier answer/).count(),0,'an unknown outcome is never shown as saved');
      await page.getByRole('button',{name:'Retry the same request',exact:true}).click();
      await page.getByText(/Earlier answer, not checked again: the protection request for Front desk computer was saved\./).waitFor();
      assert.deepEqual([...posts.at(-1).keys()].sort(),['action','csrf'],'the retry sends no browser key or inputs; the server reuses its original ones');
      assert.equal(posts.at(-1).get('action'),'protection_retry');
      assert.equal(await page.getByRole('button',{name:'Retry the same request',exact:true}).count(),0);
      assert.equal(await page.getByRole('heading',{name:'Install on your Windows computer'}).count(),0,'a recorded request shows no installation');
      assert.equal(await page.getByRole('link',{name:'Download Milepost setup'}).count(),0);
      // A distinct intent: the same computer as an earlier record, with its own new key.
      await request.locator('select[name="device_reference"]').selectOption('1:'+'a'.repeat(64));
      await request.getByRole('radio',{name:'The same computer as an earlier record',exact:true}).check();
      await request.locator('select[name="same_as_device_reference"]').selectOption('2:'+'b'.repeat(64));
      await request.getByRole('button',{name:'Send protection request',exact:true}).click();
      await page.getByText(/has no confirmed result/).waitFor();
      assert.equal(posts.at(-1).get('computer'),'same_computer');
      assert.equal(posts.at(-1).get('same_as_device_reference'),'2:'+'b'.repeat(64));
      assert.notEqual(posts.at(-1).get('request_key'),sent.get('request_key'),'a new intent carries a distinct key');
      assert.ok(posts.every(p=>['protection_request','protection_retry'].includes(p.get('action'))),'no enrollment, order or install form was submitted');
      const before=posts.length;
      await page.goto(`${ORIGIN}/portal/devices.php?fixture=devicesprotection`);
      await page.getByText(/the protection request for Front desk computer was saved/).waitFor();
      await page.reload();await page.getByText(/Earlier answer, not checked again/).waitFor();
      await request.getByText('Sending this request does not install protection or change your bill.',{exact:true}).waitFor();
      assert.equal(posts.length,before,'a GET reload never POSTs');
      assert.equal(await page.getByRole('heading',{name:'Install on your Windows computer'}).count(),0);
      assert.equal(await page.locator('body').evaluate(e=>e.scrollWidth<=innerWidth),true);
      if(process.env.PORTAL_DEVICE_EVIDENCE)await page.screenshot({path:path.join(process.env.PORTAL_DEVICE_EVIDENCE,`protection-request-${viewport.width}.png`),fullPage:true});
      await page.goto(`${ORIGIN}/portal/devices.php?fixture=devicesviewer`);
      assert.equal(await page.getByRole('heading',{name:'Protection request',exact:true}).count(),0,'viewers have no protection request form');
      assert.deepEqual(consoleProblems,[]);
      await context.close();
    }
  } finally {await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('employee protection picker starts blank, reaches members beyond 20, sends five exact fields and recovers only with the same facts', async () => {
  const {pages,scratch}=await renderedFixtures();
  const browser=await chromium.launch();
  const cursor='eyJjdXJzb3Ii.cGFnZS0y.c2lnbmF0dXJl-2', ref=n=>`eyJlbXBsb3llZSI${n}.cGF5bG9hZC0${n}.c2lnbmF0dXJl_${n}`;
  try {
    for (const viewport of [{width:1365,height:900},{width:390,height:844}]) {
      const {page,context,consoleProblems}=await openPortalPage(browser,pages,viewport);
      page.setDefaultTimeout(10000);
      const posts=[];page.on('request',r=>{if(r.method()==='POST'&&new URL(r.url()).pathname==='/portal/devices.php')posts.push(new URLSearchParams(r.postData()));});
      await page.goto(`${ORIGIN}/portal/devices.php`);
      const section=page.locator('section[aria-labelledby="employee-protection-heading"]');
      await section.getByRole('heading',{name:'Protection for an employee',exact:true}).waitFor();
      await section.getByText('Sending this request does not install protection or change your bill.',{exact:false}).waitFor();
      await section.getByRole('button',{name:'Show employees',exact:true}).click();
      assert.equal(posts.length,0,'no computer chosen sends nothing');
      await section.locator('select[name="device_reference"]').selectOption('1:'+'a'.repeat(64));
      await section.getByRole('button',{name:'Show employees',exact:true}).click();
      await section.locator('select[name="employee_reference"]').waitFor();
      assert.deepEqual([...posts.at(-1).keys()].sort(),['action','csrf','cursor','device_reference']);
      assert.equal(posts.at(-1).get('action'),'employee_choices');
      assert.equal(posts.at(-1).get('cursor'),'','the first page sends an empty cursor; the server sends JSON null');
      const options=await section.locator('select[name="employee_reference"] option').evaluateAll(o=>o.map(e=>[e.value,e.textContent]));
      assert.deepEqual(options[0],['','Choose an employee']);
      assert.deepEqual(options.slice(1),Array.from({length:20},(_,i)=>[ref(i+1),`Employee ${i+1}`]),'all 20 are listed in the producer order');
      assert.equal(await section.locator('select[name="employee_reference"]').inputValue(),'','nobody is preselected');
      await section.getByRole('radio',{name:'A new computer',exact:true}).check();
      await section.getByRole('button',{name:'Send request for this employee',exact:true}).click();
      assert.equal(posts.length,1,'a blank employee choice sends nothing');
      await section.getByRole('button',{name:'More employees',exact:true}).click();
      await section.locator('select[name="employee_reference"] option',{hasText:'Employee 21'}).waitFor({state:'attached'});
      assert.equal(posts.at(-1).get('cursor'),cursor,'the next page sends the original cursor unchanged');
      assert.equal(posts.at(-1).get('device_reference'),'1:'+'a'.repeat(64));
      assert.equal(await section.getByRole('button',{name:'More employees',exact:true}).count(),0);
      await section.locator('select[name="employee_reference"]').selectOption(ref(21));
      await section.getByRole('radio',{name:'A new computer',exact:true}).check();
      await section.getByRole('button',{name:'Send request for this employee',exact:true}).click();
      await section.getByText(/has no confirmed result/).waitFor();
      const sent=posts.at(-1);
      assert.deepEqual([...sent.keys()].sort(),['action','computer','csrf','device_reference','employee_reference','request_key','same_as_device_reference']);
      assert.equal(sent.get('action'),'employee_request');assert.equal(sent.get('employee_reference'),ref(21));
      assert.equal(sent.get('device_reference'),'1:'+'a'.repeat(64));assert.equal(sent.get('computer'),'new_computer');
      assert.equal(sent.get('same_as_device_reference'),'');assert.match(sent.get('request_key'),/^[a-f0-9]{32}$/);
      assert.equal(await section.getByRole('button',{name:'Send the same request again',exact:true}).count(),0,'an unknown outcome is checked before anything is sent again');
      await section.getByRole('button',{name:'Check request status',exact:true}).click();
      await section.getByText(/no request for an employee on Front desk computer was saved/).waitFor();
      assert.deepEqual([...posts.at(-1).keys()].sort(),['action','csrf'],'the status check sends no browser facts; the server reuses the original five');
      assert.equal(posts.at(-1).get('action'),'employee_status');
      await section.getByRole('button',{name:'Send the same request again',exact:true}).click();
      await section.getByText(/Earlier answer, not checked again: the request for an employee on Front desk computer was saved\./).waitFor();
      assert.deepEqual([...posts.at(-1).keys()].sort(),['action','csrf']);
      assert.equal(posts.at(-1).get('action'),'employee_retry');
      assert.equal(await page.getByRole('heading',{name:'Install on your Windows computer'}).count(),0,'a saved request shows no installation');
      assert.equal(await page.getByRole('link',{name:'Download Milepost setup'}).count(),0);
      assert.ok(posts.every(p=>p.get('action').startsWith('employee_')),'no enrollment, order or install form was submitted');
      const before=posts.length;
      await page.goto(`${ORIGIN}/portal/devices.php?fixture=devicesemployeeunknown`);
      await section.getByText(/has no confirmed result/).waitFor();
      await page.reload();await section.getByRole('button',{name:'Check request status',exact:true}).waitFor();
      assert.equal(posts.length,before,'a GET reload never POSTs a request or a status check');
      assert.equal(await page.locator('body').evaluate(e=>e.scrollWidth<=innerWidth),true);
      if(process.env.PORTAL_DEVICE_EVIDENCE)await page.screenshot({path:path.join(process.env.PORTAL_DEVICE_EVIDENCE,`employee-protection-${viewport.width}.png`),fullPage:true});
      await page.goto(`${ORIGIN}/portal/devices.php?fixture=devicesviewer`);
      assert.equal(await page.getByRole('heading',{name:'Protection for an employee',exact:true}).count(),0,'viewers have no employee picker');
      assert.deepEqual(consoleProblems,[]);
      await context.close();
    }
  } finally {await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('workspace renders incremental network events, keeps its composer visible and preserves history',async()=>{
  const {pages,scratch}=await renderedFixtures();const browser=await chromium.launch();
  const device=WORKSPACE_RECEIPTS.health_queued.device_reference;let state, messagePosts=0, stops=0;
  const reset=()=>{state={enabled:true,ai_available:true,can_write:true,tools_enabled:true,conversation:'a'.repeat(32),conversations:[],turns:[],draft:null,devices:[{reference:device,label:'Synthetic workstation'}]};};reset();
  const server=createServer(async(request,response)=>{
    const url=new URL(request.url,'http://localhost');
    if(url.pathname==='/portal/westy.php'){
      if(request.method==='POST'){
        let raw='';for await(const chunk of request)raw+=chunk;const payload=JSON.parse(raw);
        assert.equal(request.headers['x-portal-csrf'],'c'.repeat(64));
        if(payload.action==='message'){
          assert.match(payload.operation,/^f1[0-9a-f]{30}$/);
          assert.ok(Math.abs(parseInt(payload.operation.slice(2,10),16)-Math.floor(Date.now()/1000))<=60,'new paid turn uses a current bounded-lifetime operation');
          messagePosts++;const turn={operation_key:payload.operation,state:'pending',input_text:payload.message,reply:{reply:'',tools:[],sources:[]}};state.turns.push(turn);
          state.conversations=[{key:state.conversation,title:payload.message}];
          response.writeHead(200,{'Content-Type':'text/event-stream','Cache-Control':'no-store'});
          const emit=(event,data)=>response.write('event: '+event+'\ndata: '+JSON.stringify(data)+'\n\n');
          emit('accepted',{operation:payload.operation,conversation:state.conversation});
          turn.reply.reply='I’ll check the selected computer.';emit('delta',{operation:payload.operation,text:turn.reply.reply});
          const tool={key:'call_check',name:'start_health_check',state:'complete',device_reference:device,operation:structuredClone(WORKSPACE_RECEIPTS.health_queued)};
          turn.reply.tools.push(tool);emit('tool',{operation:payload.operation,tool});
          await new Promise(resolve=>setTimeout(resolve,1200));
          if(turn.state==='pending'){
            turn.reply.reply+=' The health check is queued.';emit('delta',{operation:payload.operation,text:' The health check is queued.'});
            turn.state='complete';
          }
          emit('done',{state});response.end();return;
        }
        if(payload.action==='stop'){stops++;const turn=state.turns.find(t=>t.operation_key===payload.operation);if(turn){turn.state='unavailable';turn.reason_code='stopped';}}
        if(payload.action==='new_chat'){state={...state,conversation:payload.next_conversation,turns:[]};}
      }
      response.writeHead(200,{'Content-Type':'application/json'});response.end(JSON.stringify({ok:true,state}));return;
    }
    let asset=PORTAL_ASSETS[url.pathname];
    if(url.pathname==='/assets/css/app.css')asset=['text/css',APP_CSS];
    if(url.pathname==='/assets/brand/favicon.svg')asset=['image/svg+xml',FAVICON];
    if(asset){response.writeHead(200,{'Content-Type':asset[0]});response.end(asset[1]);return;}
    response.writeHead(200,{'Content-Type':'text/html'});response.end(pages.workspace);
  });
  await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));const origin='http://127.0.0.1:'+server.address().port;
  try{
    for(const viewport of [{width:1440,height:900},{width:390,height:844}]){
      reset();const page=await browser.newPage({viewport});const problems=[];page.on('pageerror',e=>problems.push(e.message));
      await page.goto(origin+'/portal/');const input=page.getByRole('textbox',{name:'Ask Westy about your computer'});await input.fill('Check my computer.');
      const geometry=await page.locator('#portal-chat-form').boundingBox();assert.ok(geometry.y>=0&&geometry.y+geometry.height<=viewport.height,'composer is in the first viewport');
      assert.equal(await page.locator('body').evaluate(e=>e.scrollWidth<=innerWidth),true);assert.equal(await page.locator('#portal-chat-bubble').count(),0);
      const navigation=await page.evaluate(()=>performance.getEntriesByType('navigation').length);
      await input.press('Shift+Enter');assert.equal(await input.inputValue(),'Check my computer.\n');await input.press('Enter');
      await page.getByText('I’ll check the selected computer.',{exact:true}).waitFor();
      assert.equal(state.turns[0].state,'pending','visible text precedes provider completion');
      assert.equal(await page.getByRole('button',{name:'Stop reply'}).isVisible(),true);
      await page.getByText('I’ll check the selected computer. The health check is queued.',{exact:true}).waitFor();
      await page.waitForFunction(()=>document.getElementById('portal-chat-stop').hidden);
      assert.equal(await page.evaluate(()=>performance.getEntriesByType('navigation').length),navigation,'sending does not navigate or reload the page');
      await page.reload();await page.getByText('I’ll check the selected computer. The health check is queued.',{exact:true}).waitFor();
      await input.fill('Explain that.');await input.press('Enter');await page.getByRole('button',{name:'Stop reply'}).click();
      await page.waitForFunction(()=>document.getElementById('portal-chat-stop').hidden);
      assert.equal(state.turns.at(-1).state,'unavailable');
      await page.waitForFunction(()=>document.getElementById('portal-chat-input')===document.activeElement);
      assert.equal(await page.locator('#portal-chat-input').evaluate(e=>e===document.activeElement),true,'focus returns to composer');
      assert.equal(await page.getByText('Computer health check · Queued',{exact:true}).count(),2,'stopping a reply preserves both recorded queued operations');
      if(process.env.PORTAL_SCREENSHOT_DIR){
        const dir=process.env.PORTAL_SCREENSHOT_DIR;await mkdir(dir,{recursive:true});
        await page.screenshot({path:path.join(dir,`workspace-${viewport.width}.png`)});
      }
      if(viewport.width===390){
        await page.setViewportSize({width:390,height:450});
        const compact=await page.locator('#portal-chat-form').boundingBox();assert.ok(compact.y>=0&&compact.y+compact.height<=450,'composer stays visible in a keyboard-sized viewport');
        const menu=page.getByRole('button',{name:'Toggle navigation'});await menu.click();
        assert.equal(await page.locator('.portal-content').evaluate(e=>e.inert),true);
        await page.keyboard.press('Escape');assert.equal(await menu.evaluate(e=>e===document.activeElement),true,'drawer dismissal restores keyboard focus');
      }
      assert.deepEqual(problems,[]);await page.close();
    }
    assert.equal(messagePosts,4);assert.equal(stops,2);
  }finally{await browser.close();await new Promise(resolve=>server.close(resolve));await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('expired message operations preserve text and require refresh without replaying paid work',async()=>{
  const {pages,scratch}=await renderedFixtures();const browser=await chromium.launch();
  const state={enabled:true,ai_available:true,can_write:true,conversation:'a'.repeat(32),conversations:[],turns:[],draft:null};
  const posts=[];let reject=true;
  const handler=async route=>{
    if(route.request().method()==='GET')return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state})});
    const payload=route.request().postDataJSON();posts.push(payload);
    assert.equal(payload.action,'message');assert.match(payload.operation,/^f1[0-9a-f]{30}$/);
    if(reject)return route.fulfill({status:409,contentType:'application/json',body:JSON.stringify({ok:false,reason:'operation_expired'})});
    state.turns.push({operation_key:payload.operation,state:'complete',input_text:payload.message,reply:{reply:'Saved despite an interrupted connection.',tools:[],sources:[]}});
    return route.fulfill({contentType:'text/event-stream',body:'event: accepted\ndata: '+JSON.stringify({operation:payload.operation,conversation:state.conversation})+'\n\n'});
  };
  try{
    const {page,context,consoleProblems}=await openPortalPage(browser,pages,{width:390,height:844},handler);
    await page.goto(`${ORIGIN}/portal/`);
    const version=createHash('sha256').update(PORTAL_ASSETS['/assets/js/portal-westy.js'][1]).digest('hex').slice(0,20);
    assert.equal(await page.locator('script[src*="portal-westy.js"]').getAttribute('src'),'/assets/js/portal-westy.js?v='+version,'refresh loads the exact current message generator by content');
    const input=page.getByRole('textbox',{name:'Ask Westy about your computer'});
    await input.fill('Keep my original request.');await input.press('Enter');
    await page.getByText('Refresh this page before sending a new message. If this continues, check your computer clock.',{exact:true}).waitFor();
    assert.equal(await input.inputValue(),'Keep my original request.');assert.equal(posts.length,1);
    reject=false;await page.reload();await input.fill('Keep my original request.');await input.press('Enter');
    await page.getByText('Saved despite an interrupted connection.',{exact:true}).waitFor();
    await page.waitForFunction(()=>document.getElementById('portal-chat-stop').hidden);
    assert.equal(posts.length,2,'refresh and deliberate resubmission creates one new request, interrupted acceptance creates no retry');
    assert.notEqual(posts[0].operation,posts[1].operation);assert.equal(state.turns.length,1);
    await page.reload();await page.getByText('Saved despite an interrupted connection.',{exact:true}).waitFor();
    assert.equal(posts.length,2,'saved response recovery is read-only');
    assert.deepEqual(consoleProblems,['Failed to load resource: the server responded with a status of 409 (Conflict)'],'only the deliberately rejected expired request reports a browser error');
    await context.close();
  }finally{await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('a failed reply says what happened in one plain sentence, with the exact wording under Details',async()=>{
  const {pages,scratch}=await renderedFixtures();const browser=await chromium.launch();
  const turn=(n,reason_code,tools=[])=>({operation_key:String(n).repeat(32),input_text:'Question '+n,state:'unavailable',reason_code,reply:{reply:'',sources:[],tools},feedback:null});
  const tool={key:'t1',name:'device_health',state:'returned',label:'Device tool',result:null};
  const state={enabled:true,ai_available:true,can_write:true,conversation:'b'.repeat(32),conversations:[],draft:null,
    turns:[turn(1,'provider_model_mismatch'),turn(2,'provider_incomplete'),turn(3,'provider_incomplete',[tool]),turn(4,'hourly_limit'),turn(5,'context_limit'),turn(6,'stopped')]};
  const handler=route=>route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state})});
  try{
    for(const viewport of [{width:1365,height:900},{width:390,height:844}]){
      const {page,context,consoleProblems}=await openPortalPage(browser,pages,viewport,handler);
      await page.goto(`${ORIGIN}/portal/`);
      const answers=page.locator('.portal-chat-message-assistant');await answers.nth(5).waitFor();
      const lines=[
        'Westy can’t answer right now. Your support team can help.',
        'Westy stopped before finishing. Nothing was sent to your computer.',
        'Westy stopped before finishing. Check the computer work shown in this reply.',
        'You’ve reached this hour’s limit for Westy.',
        'This conversation is too long to continue. Start a new chat to continue the task.',
        'Reply stopped.'];
      for(const [i,line] of lines.entries())await answers.nth(i).getByText(line,{exact:true}).waitFor();
      // Nothing is lost: the exact sentence and the code open under Details, closed until asked for.
      const first=answers.nth(0).locator('details');
      assert.equal(await first.evaluate(d=>d.open),false);
      assert.equal(await answers.nth(0).getByText('Reason code: provider_model_mismatch').isVisible(),false);
      await first.locator('summary').click();
      await answers.nth(0).getByText('The AI provider answered with a different model, so the reply was not used. Contact support.',{exact:true}).waitFor();
      await answers.nth(0).getByText('Reason code: provider_model_mismatch',{exact:true}).waitFor();
      // A sentence that was already plain is not repeated under Details; its code still is.
      await answers.nth(4).locator('summary').click();
      assert.equal(await answers.nth(4).getByText('This conversation is too long to continue. Start a new chat to continue the task.',{exact:true}).count(),1);
      await answers.nth(4).getByText('Reason code: context_limit',{exact:true}).waitFor();
      // A reply the person stopped is not a failure: no Details and no offer of a person.
      assert.equal(await answers.nth(5).locator('details,a').count(),0);
      for(const i of [0,1,2,3,4]){
        const link=answers.nth(i).getByRole('link',{name:'New support request',exact:true});
        assert.equal(await link.getAttribute('href'),'/portal/new.php');
        assert.ok((await link.boundingBox()).height>=44,'the way to a person is a full-size control');
      }
      assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=document.documentElement.clientWidth),true,'no sideways scroll at '+viewport.width);
      assert.deepEqual(consoleProblems,[]);
      await context.close();
    }
  }finally{await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('a refused send keeps its reason on screen, restores the text and leaves the composer usable',async()=>{
  const {pages,scratch}=await renderedFixtures();const browser=await chromium.launch();
  const state={enabled:true,ai_available:true,can_write:true,conversation:'b'.repeat(32),conversations:[],turns:[],draft:null};
  const posts=[];
  const handler=async route=>{
    if(route.request().method()==='GET')return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state})});
    posts.push(route.request().postDataJSON());
    // The live refusal path: the stream opens with padding, then names its reason before any turn exists.
    return route.fulfill({contentType:'text/event-stream',body:': '+' '.repeat(2048)+'\n\nevent: error\ndata: '+JSON.stringify({reason:'cost_limit'})+'\n\n'});
  };
  try{
    const {page,context,consoleProblems}=await openPortalPage(browser,pages,{width:390,height:844},handler);
    await page.goto(`${ORIGIN}/portal/`);
    const input=page.getByRole('textbox',{name:'Ask Westy about your computer'});
    await input.fill('Check the vitals of this computer.');await input.press('Enter');
    await page.getByText('Your business has reached this month’s limit for Westy. Your message was not sent; it is back in the box.',{exact:true}).waitFor();
    // The exact sentence stays on the line as its tooltip, and someone who may write is offered a person.
    assert.equal(await page.locator('#portal-chat-status').getAttribute('title'),'Your business has reached its chat budget.');
    assert.equal(await page.locator('#portal-chat-status + a').getAttribute('href'),'/portal/new.php');
    assert.equal(await input.inputValue(),'Check the vitals of this computer.');assert.equal(posts.length,1);
    assert.equal(await page.getByText('Your message was not saved',{exact:false}).count(),0,'the refusal reason is not replaced by a generic line');
    assert.equal(await input.isDisabled(),false);
    await Promise.all([page.waitForRequest(r=>r.method()==='POST'&&r.url().includes('/portal/westy.php')),input.press('Enter')]);
    await page.getByText('Your business has reached this month’s limit for Westy. Your message was not sent; it is back in the box.',{exact:true}).waitFor();
    assert.equal(posts.length,2,'the composer stays usable after a refusal');assert.notEqual(posts[0].operation,posts[1].operation);
    assert.deepEqual(consoleProblems,[]);
    await context.close();
  }finally{await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('desktop continuation keeps the exact completed turn and never replays an uncertain resume',async()=>{
  const {pages,scratch}=await renderedFixtures();const browser=await chromium.launch();
  const conversation='a'.repeat(32),operation='b'.repeat(32),posts=[];
  const state={enabled:true,ai_available:true,can_write:true,conversation,conversations:[],turns:[{operation_key:operation,state:'complete',input_text:'Open my approved website.',reply:{reply:'Choose the window on your computer.',sources:[],tools:[]}}],draft:null};
  const handler=async route=>{
    if(route.request().method()==='GET')return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state})});
    const payload=route.request().postDataJSON();posts.push(payload);
    assert.deepEqual(payload,{action:'desktop_resume',operation,conversation});
    assert.equal(route.request().headers()['x-portal-csrf'],'c'.repeat(64));
    return route.fulfill({contentType:'text/event-stream',body:'event: accepted\ndata: '+JSON.stringify({operation,conversation})+'\n\nevent: delta\ndata: '+JSON.stringify({operation,text:'Window permission received.'})+'\n\n'});
  };
  try{
    const {page,context,consoleProblems}=await openPortalPage(browser,pages,{width:1440,height:900},handler);
    await page.goto(`${ORIGIN}/portal/`);await page.getByText('Choose the window on your computer.',{exact:true}).waitFor();
    const emit=detail=>page.evaluate(detail=>window.dispatchEvent(new CustomEvent('westy-desktop-resume',{detail})),detail);
    await emit({conversation:'c'.repeat(32),operation});await emit({conversation,operation:'d'.repeat(32)});
    assert.equal(posts.length,0,'different conversation or operation cannot resume');
    await emit({conversation,operation});
    await page.waitForFunction(()=>document.getElementById('portal-chat-stop').hidden);
    await page.getByText('Choose the window on your computer.',{exact:true}).waitFor();
    await emit({conversation,operation});
    assert.equal(posts.length,1,'interrupted stream is inspected but never replayed');
    assert.equal(posts.filter(p=>p.action==='message').length,0,'desktop continuation never synthesizes a new user message');
    assert.equal(await page.getByText('Open my approved website.',{exact:true}).count(),1,'original user turn remains singular');
    assert.deepEqual(consoleProblems,[]);await context.close();
  }finally{await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('workspace operation cards use recorded preview, completion and cancellation receipts',async()=>{
  const {pages,scratch}=await renderedFixtures();const browser=await chromium.launch();
  const geometryProof=[];
  try{
    for(const viewport of [{width:1440,height:900},{width:390,height:844}]){
      let phase='approval',posts=[];
      const getState=()=>{
        const op=structuredClone(WORKSPACE_RECEIPTS[phase==='offline'?'health_queued':phase]);
        const tool={key:'call_activity',name:op.recipe==='health'?'start_health_check':'prepare_temp_cleanup',state:phase==='offline'?'unavailable':'complete',device_reference:op.device_reference,operation:phase==='offline'?null:op,reason:phase==='offline'?'device_offline':null};
        return {enabled:true,ai_available:true,can_write:true,conversation:'a'.repeat(32),conversations:[],draft:null,devices:[{reference:op.device_reference,label:'Synthetic workstation'}],turns:[{operation_key:'b'.repeat(32),state:'complete',input_text:'Help with this computer.',reply:{reply:'The recorded computer activity is shown here.',tools:[tool],sources:[]}}]};
      };
      const apiHandler=async route=>{
        if(route.request().method()==='POST'){
          const payload=route.request().postDataJSON();posts.push(payload);
          assert.equal(payload.reference,WORKSPACE_RECEIPTS.approval.reference);
          assert.equal(payload.approval_fingerprint,WORKSPACE_RECEIPTS.approval.approval_fingerprint);
          assert.equal(payload.reviewed,true);assert.equal(payload.action,'approve_operation');phase='cleanup_queued';
        }
        await route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state:getState()})});
      };
      const {context,page,consoleProblems}=await openPortalPage(browser,pages,viewport,apiHandler);
      await page.goto(ORIGIN+'/portal/');
      const review=page.locator('.portal-tool-review');await page.getByRole('button',{name:'Approve cleanup'}).waitFor();
      assert.match(await review.innerText(),/Synthetic workstation/);assert.match(await review.innerText(),/2 eligible files · 2\.0 KB/);
      assert.match(await review.innerText(),/C:\\Windows\\Temp/);assert.match(await review.innerText(),/permanently deletes only files in the exact unchanged preview set/);
      if(process.env.PORTAL_SCREENSHOT_DIR)await page.screenshot({path:path.join(process.env.PORTAL_SCREENSHOT_DIR,`workspace-approval-${viewport.width}.png`)});
      assert.equal(posts.length,0,'rendering a preview cannot authorize deletion');
      await page.getByRole('button',{name:'Approve cleanup'}).click();await page.getByText('Waiting for your computer to report. You can leave this chat and return.',{exact:true}).waitFor();
      assert.equal(posts.length,1,'exact human approval posts once');
      for(const next of ['preview_queued','verifying','completed','cancel_delivered','unknown','offline']){
        phase=next;await page.reload();
        if(next==='offline')await page.getByText('The computer is not currently available.',{exact:true}).waitFor();
        else await review.waitFor();
        if(next==='completed'){assert.match(await review.innerText(),/2 files · 2\.0 KB/);assert.match(await review.innerText(),/55\.5% free/);}
        if(['cancel_delivered','unknown'].includes(next)){assert.match(await review.innerText(),/outcome is not confirmed/);assert.match(await review.innerText(),/Do not repeat this check/);assert.equal(await page.getByRole('button',{name:/Approve/}).count(),0);}
        const composer=await page.locator('#portal-chat-form').boundingBox(),footer=await page.locator('.portal-chat-foot').boundingBox();
        assert.ok(composer.y>=0&&composer.y+composer.height<=viewport.height,'usable composer remains in the viewport for '+next);
        assert.ok(footer.y>=0&&footer.y+footer.height<=viewport.height,'privacy/support footer remains in the viewport for '+next);
        const input=page.getByRole('textbox',{name:'Ask Westy about your computer'});assert.equal(await input.isEnabled(),true);await input.fill('');
        geometryProof.push({state:next,viewport,composer,footer,input_enabled:true});
        if(process.env.PORTAL_SCREENSHOT_DIR)await page.screenshot({path:path.join(process.env.PORTAL_SCREENSHOT_DIR,`workspace-${next}-${viewport.width}.png`)});
      }
      assert.equal(posts.length,1,'refresh, offline and unknown results never replay work');assert.deepEqual(consoleProblems,[]);await context.close();
    }
    if(process.env.PORTAL_SCREENSHOT_DIR)await writeFile(path.join(process.env.PORTAL_SCREENSHOT_DIR,'workspace-geometry.json'),JSON.stringify(geometryProof,null,2)+'\n');
  }finally{await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('expired cleanup approval refreshes without replay or a stale failure banner',async()=>{
  const {pages,scratch}=await renderedFixtures();const browser=await chromium.launch();
  try{for(const viewport of [{width:1440,height:900},{width:390,height:844}]){
    let expired=false,posts=0;
    const state=()=>{
      const operation=structuredClone(WORKSPACE_RECEIPTS.approval);
      if(expired){operation.state='expired';operation.can_approve=false;operation.can_cancel=false;}
      return {enabled:true,ai_available:true,can_write:true,conversation:'a'.repeat(32),conversations:[],draft:null,
        devices:[{reference:operation.device_reference,label:'Synthetic workstation'}],turns:[{operation_key:'b'.repeat(32),state:'complete',input_text:'Preview Windows system temp.',
          reply:{reply:'Review the recorded preview.',tools:[{key:'preview',name:'prepare_temp_cleanup',state:'complete',operation}]}}]};
    };
    const handler=async route=>{
      if(route.request().method()==='POST'){
        assert.equal(route.request().postDataJSON().action,'approve_operation');posts++;expired=true;
        return route.fulfill({status:409,contentType:'application/json',body:JSON.stringify({ok:false,reason:'approval_expired'})});
      }
      return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state:state()})});
    };
    const {page,context,consoleProblems}=await openPortalPage(browser,pages,viewport,handler);
    await page.route('**/portal/desktop_sessions.php',route=>route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,result:{items:[]}})}));
    try{
      await page.goto(ORIGIN+'/portal/');await page.getByRole('button',{name:'Approve cleanup'}).waitFor();
      expired=true;
      await page.getByText('This approval expired. It cannot authorize new work. Ask Westy for a fresh preview of the location you want to review.',{exact:true}).waitFor({timeout:10000});
      assert.equal(await page.getByRole('button',{name:'Approve cleanup'}).count(),0);assert.equal(posts,0,'polling never approves or replays');
      expired=false;await page.reload();await page.getByRole('button',{name:'Approve cleanup'}).click();
      await page.getByText('This approval expired. It cannot authorize new work. Ask Westy for a fresh preview of the location you want to review.',{exact:true}).waitFor();
      assert.match(await page.locator('#portal-chat-status').innerText(),/approval expired/i);
      assert.equal(posts,1,'failed approval is inspected once and never repeated');
      assert.equal(await page.getByRole('button',{name:'Approve cleanup'}).count(),0);
      if(process.env.WESTY_QA_OUTPUT){await mkdir(process.env.WESTY_QA_OUTPUT,{recursive:true});await page.screenshot({path:path.join(process.env.WESTY_QA_OUTPUT,`expired-cleanup-${viewport.width}.png`)});}
      assert.deepEqual(consoleProblems.filter(value=>!value.includes('409')),[]);
    }finally{await context.close();}
  }}finally{await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('late device responses cannot restore private names after logout',async()=>{
  const {pages,scratch}=await renderedFixtures();const browser=await chromium.launch();
  let release;const gate=new Promise(resolve=>release=resolve);
  const state={enabled:true,ai_available:true,can_write:true,conversation:'a'.repeat(32),conversations:[],draft:null,turns:[],devices:[{reference:WORKSPACE_RECEIPTS.health_queued.device_reference,label:'Synthetic private computer'}]};
  const {context,page}=await openPortalPage(browser,pages,{width:1000,height:800},async route=>{
    if(new URL(route.request().url()).searchParams.has('devices'))await gate;
    await route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state})});
  });
  try{
    await page.goto(ORIGIN+'/portal/');await page.waitForFunction(()=>!document.getElementById('portal-chat-input').disabled);
    await page.evaluate(()=>{const channel=new BroadcastChannel('safeharbor-portal-access');channel.postMessage('signed-out');channel.close();});
    await page.getByText('Sign in again to continue.',{exact:true}).waitFor();
    const response=page.waitForResponse(r=>r.url().includes('?devices=1'));release();await (await response).finished();
    // Allow the fetch continuation to run so the assertion observes the late result.
    await page.waitForTimeout(100);
    assert.equal(await page.locator('#portal-chat-device option').count(),1);assert.equal(await page.getByText('Synthetic private computer',{exact:true}).count(),0);
    assert.equal(await page.locator('#portal-chat-input').isDisabled(),true);
  }finally{release();await context.close();await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('an ended sign-in stops computer-control polling and says how to continue',async()=>{
  const {pages,scratch}=await renderedFixtures();const browser=await chromium.launch();
  const state={enabled:true,ai_available:true,can_write:true,conversation:'a'.repeat(32),conversations:[],draft:null,turns:[],devices:[]};
  const {context,page}=await openPortalPage(browser,pages,{width:1000,height:800},
    route=>route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state})}));
  let requests=0;
  await page.route('**/portal/desktop_sessions.php',route=>{requests++;
    return route.fulfill({status:401,contentType:'application/json',body:JSON.stringify({ok:false,reason:'sign_in'})});});
  try{
    await page.goto(ORIGIN+'/portal/');
    await page.waitForFunction(()=>document.getElementById('portal-desktop-status')?.textContent.includes('Sign in again'));
    // Focus and visibility changes, and the timers, must not start another request.
    for(let i=0;i<3;i++){
      await page.evaluate(()=>{window.dispatchEvent(new Event('focus'));document.dispatchEvent(new Event('visibilitychange'));});
      await page.waitForTimeout(400);
    }
    await page.waitForTimeout(1800);
    assert.equal(requests,1,'an ended sign-in is not retried automatically');
    assert.equal(await page.locator('#portal-desktop-status').textContent(),'Your sign-in ended or access changed. Sign in again to use computer control.');
  }finally{await context.close();await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('general checks wait for receipts, resume once and stop in desktop and mobile chat',async()=>{
  const {pages,scratch}=await renderedFixtures();const browser=await chromium.launch();
  try{for(const viewport of [{width:1440,height:900},{width:390,height:844}]){
    const conversation='a'.repeat(32),operation='b'.repeat(32);let resumes=0,stops=0,automatic=true;
    const state={enabled:true,ai_available:true,can_write:true,tools_enabled:true,conversation,conversations:[],draft:null,
      devices:[{reference:'1:'+ 'c'.repeat(64),label:'Synthetic computer'}],turns:[{operation_key:operation,state:'complete',
        input_text:'Investigate memory use.',reply:{reply:'Checking current process memory.',sources:[],tools:[
          {key:'invalid_0',name:'inspect_computer',state:'rejected',result:{state:'rejected',executed:false,correction_allowed:true,retry_allowed:false}},
          {key:'inspect_1',name:'inspect_computer',state:'complete',effect:'Read current process memory',result:{state:'running'}},
          {key:'cua_lost',name:'cua_click',state:'returned',result:{state:'returned',action_id:'d'.repeat(32),driver_error:false,retry_allowed:false,reason:'response_unavailable'}},
          {key:'cua_read',name:'cua_window_state',state:'returned',result:{state:'returned',action_id:'e'.repeat(32),driver_error:false,retry_allowed:false,reason:null}},
          {key:'cua_unsent',name:'cua_browser_state',state:'not_sent',result:{state:'not_sent',executed:false,reason:'step_time_limit',timing:{remaining_ms:20000,needed_ms:29000}}}]},
        run:{state:'waiting',ready:false,sequence:1}}]};
    const handler=async route=>{
      const payload=route.request().method()==='POST'?route.request().postDataJSON():null;
      if(payload?.action==='diagnostic_preference')automatic=payload.automatic_diagnostics;
      if(payload?.action==='stop'){stops++;state.turns[0].run=null;state.turns[0].reply.reply='Stopped. Waiting for cancellation confirmation.';}
      if(payload?.action==='run_resume'){
        assert.deepEqual(payload,{action:'run_resume',operation,conversation,sequence:1});resumes++;
        state.turns[0].run=null;state.turns[0].reply.reply='The completed memory result explains the slowdown.';
        state.turns[0].reply.tools[1].result={state:'completed',result:{stdout:'PRIVATE_RAW_OUTPUT',exit_code:0}};
        return route.fulfill({contentType:'text/event-stream',body:'event: done\ndata: '+JSON.stringify({state})+'\n\n'});
      }
      return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state:{...state,diagnostic_preference:{automatic_diagnostics:automatic}}})});
    };
    const {page,context,consoleProblems}=await openPortalPage(browser,pages,viewport,handler);
    await page.route('**/portal/desktop_sessions.php',route=>route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,result:{sessions:[]}})}));
    try{
      await page.goto(ORIGIN+'/portal/');await page.getByText('Computer investigation · Running',{exact:true}).waitFor();
      await page.getByText('Computer investigation · Not executed',{exact:true}).waitFor();
      await page.getByText('The plan was rejected before execution. Westy can use the validation feedback to correct it.',{exact:true}).waitFor();
      assert.equal(await page.getByText('Device tool',{exact:false}).count(),0);
      // A driver reply is a receipt; a lost reply is an unknown outcome, never Done.
      await page.getByText('Click · Result unavailable',{exact:true}).waitFor();
      await page.getByText('The computer acknowledged this step, but its result was lost, so whether it worked is unknown. Westy is asked to check the screen again; the step is not retried automatically.',{exact:true}).waitFor();
      await page.getByText('Read window · Driver replied',{exact:true}).waitFor();
      // A step refused for time stays in the record instead of disappearing.
      await page.getByText('Read web page · Not sent',{exact:true}).waitFor();
      await page.getByText('This step was not sent because the reply ran out of time. Nothing ran on the computer; Westy continues and can send it again.',{exact:true}).waitFor();
      assert.equal(await page.getByText(' · Done',{exact:false}).count(),0);
      if(process.env.SH_CUA_SHOT_DIR){
        await mkdir(process.env.SH_CUA_SHOT_DIR,{recursive:true});
        await page.screenshot({path:path.join(process.env.SH_CUA_SHOT_DIR,`cua-receipts-${viewport.width}.png`),fullPage:true});
      }
      assert.equal(await page.locator('#portal-chat-input').isDisabled(),true);assert.equal(await page.locator('#portal-chat-stop').isVisible(),true);
      await page.getByLabel('Ask me before each automatic computer check').check();assert.equal(automatic,false);
      state.turns[0].run.ready=true;await page.getByText('The completed memory result explains the slowdown.',{exact:true}).waitFor();
      assert.equal(resumes,1);assert.equal(await page.locator('#portal-chat-input').isDisabled(),false);
      assert.equal(await page.getByText('PRIVATE_RAW_OUTPUT',{exact:false}).count(),0);
      assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true);
      state.turns[0].run={state:'waiting',ready:false,sequence:2};await page.reload();await page.locator('#portal-chat-stop').click();
      await page.waitForFunction(()=>!document.getElementById('portal-chat-input').disabled);assert.equal(stops,1);assert.equal(resumes,1);
      await page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pagehide')));
      assert.equal(await page.getByLabel('Ask me before each automatic computer check').count(),0);
      await page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true})));
      await page.getByLabel('Ask me before each automatic computer check').waitFor();assert.deepEqual(consoleProblems,[]);
    }finally{await context.close();}
  }}finally{await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('startup metadata bypasses slow history, releases the session and reauthorizes before output',async()=>{
  const scratch=await mkdtemp(path.join(tmpdir(),'westy-metadata-'));
  try{
    await mkdir(path.join(scratch,'app/public/portal'),{recursive:true});await mkdir(path.join(scratch,'app/lib'),{recursive:true});
    for (const file of ['app/public/portal/westy.php', 'app/lib/portal_westy_refusal_log.php']) {
      await copyFile(path.join(ROOT, file), path.join(scratch, file));
    }
    await writeFile(path.join(scratch,'app/lib/portal_auth.php'),'<?php');await writeFile(path.join(scratch,'app/lib/portal_westy.php'),'<?php');
    await writeFile(path.join(scratch,'app/lib/bootstrap.php'),String.raw`<?php
      session_save_path(dirname(__DIR__,2));session_id('metadata-fixture');session_start();
      $_SERVER['REQUEST_METHOD']='GET';parse_str($argv[1],$_GET);$GLOBALS['calls']=[];
      function enforce_https(){} function portal_enabled(){return true;} function db(){return null;}
      function portal_authenticated_context($db){return ['identity'=>['subject'=>'fixture','binding_id'=>1]];}
      function portal_desktop_capture_context($c){return $c+['desktop_companion_pair'=>null];}
      function portal_desktop_same_context($a,$b){return $a['identity']===$b['identity'];}
      function portal_westy_state(...$args){throw new RuntimeException('history must not run for metadata');}
      function fixture_call($name){if(session_status()===PHP_SESSION_ACTIVE)throw new RuntimeException('session lock held');$GLOBALS['calls'][]=$name;}
      function portal_devices_request(...$args){fixture_call('devices');return ['items'=>[['reference'=>'fixture-device','label'=>'Synthetic computer']]];}
      function portal_desktop_default_device($db,$c,$devices){fixture_call('local_default');return ['default_device_reference'=>null,'local_device_state'=>'not_companion'];}
      function portal_westy_runs_installed($db){return true;} function portal_westy_terminal_installed($db){return true;}
      function portal_desktop_request($c,$op,$input){fixture_call($op);return $op==='shell_preferences'?['automatic_diagnostics'=>true]:['revision'=>0,'execution_guard'=>'allow','restrictions'=>['commands'=>true]];}
      function portal_stream_authenticated_context($db,$id){
        fixture_call('reauthorize');if($id!=='metadata-fixture')throw new RuntimeException('wrong session');
        if(($GLOBALS['argv'][2]??'')==='revoked')return null;
        $c=portal_authenticated_context($db);if(($GLOBALS['argv'][2]??'')==='rebound')$c['identity']['binding_id']=2;return $c;
      }
      function json_out($body,$status=200){echo json_encode(['status'=>$status,'body'=>$body,'calls'=>$GLOBALS['calls']]);exit;}
    `);
    const run=(query,mode='')=>{
      const result=spawnSync('php',[path.join(scratch,'app/public/portal/westy.php'),query,mode],{encoding:'utf8'});
      assert.equal(result.status,0,result.stderr);assert.equal(result.stderr,'');return JSON.parse(result.stdout);
    };
    const all=run('devices=1&diagnostic_preference=1&tool_preferences=1');
    assert.equal(all.status,200);assert.equal(all.body.ok,true);
    assert.deepEqual(Object.keys(all.body.state),['devices','default_device_reference','local_device_state','diagnostic_preference','tool_preferences']);
    assert.equal(all.body.state.devices[0].label,'Synthetic computer');assert.equal(all.body.state.tool_preferences.execution_guard,'allow');
    assert.deepEqual(all.calls,['devices','local_default','shell_preferences','terminal_preferences','reauthorize']);
    const devices=run('devices=1');assert.deepEqual(Object.keys(devices.body.state),['devices','default_device_reference','local_device_state']);
    for(const mode of ['revoked','rebound']){
      const denied=run('devices=1',mode);assert.equal(denied.status,401);assert.deepEqual(denied.body,{ok:false,reason:'sign_in'});
    }
  }finally{await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('startup availability recovers without replay, changing computers or retrying revoked access',async()=>{
  const {pages,scratch}=await renderedFixtures();const browser=await chromium.launch();
  const reference='1:'+'c'.repeat(64),other='1:'+'d'.repeat(64);let deviceCalls=0,historyCalls=0,failDevice=true,revoked=false,items=[{reference,label:'Synthetic computer'}];
  const handler=async route=>{
    assert.equal(route.request().method(),'GET','availability recovery never sends a command, message or approval');
    const url=new URL(route.request().url());let state={};
    if(url.searchParams.has('devices')){
      deviceCalls++;
      if(revoked)return route.fulfill({json:{ok:false,reason:'sign_in'}});
      if(failDevice){failDevice=false;return route.fulfill({json:{ok:false,reason:'unavailable'}});}
      state={devices:items};
    }else if(url.searchParams.has('diagnostic_preference'))state={diagnostic_preference:{automatic_diagnostics:true}};
    else if(url.searchParams.has('tool_preferences'))state={tool_preferences:{revision:0,restrictions:{commands:true},execution_guard:'allow'}};
    else{
      historyCalls++;if(historyCalls===1)return route.fulfill({json:{ok:false,reason:'unavailable'}});
      state={enabled:true,ai_available:true,can_write:true,conversation:null,conversations:[],turns:[],draft:null};
    }
    return route.fulfill({json:{ok:true,state}});
  };
  try{
    const {page,context,consoleProblems}=await openPortalPage(browser,pages,{width:1100,height:850},handler);
    try{
      await page.route('**/portal/desktop_sessions.php',route=>route.fulfill({json:{ok:true,result:{sessions:[]}}}));
      await page.clock.install();await page.goto(ORIGIN+'/portal/');assert.match(await page.title(),/Westy|Safeharbor/i);
      await page.waitForFunction(()=>document.querySelector('#portal-chat-device option').textContent.includes('checking again'));
      await page.clock.fastForward(5100);
      await page.waitForFunction(()=>!document.querySelector('#portal-chat-device').disabled&&!document.querySelector('#portal-chat-input').disabled);
      assert.equal(await page.locator('#portal-chat-device').inputValue(),reference);assert.ok(deviceCalls>=2&&historyCalls>=2);
      failDevice=true;
      await page.evaluate(()=>{document.querySelector('#portal-chat-device').disabled=true;window.dispatchEvent(new Event('online'));});
      await page.getByText('Computer tools are temporarily unavailable. Checking the connection again.',{exact:true}).waitFor();
      await page.clock.fastForward(5100);await page.waitForFunction(()=>!document.querySelector('#portal-chat-device').disabled);
      assert.equal(await page.locator('#portal-chat-device').inputValue(),reference,'same selected computer survives an outage');
      items=[{reference:other,label:'Different computer'}];
      await page.evaluate(()=>{document.querySelector('#portal-chat-device').disabled=true;window.dispatchEvent(new Event('westy-connection-ready'));});
      await page.waitForFunction(()=>!document.querySelector('#portal-chat-device').disabled);
      assert.equal(await page.locator('#portal-chat-device').inputValue(),'','recovery never substitutes another computer');
      revoked=true;
      await page.evaluate(()=>{document.querySelector('#portal-chat-device').disabled=true;window.dispatchEvent(new Event('online'));});
      await page.getByText('Sign in again to continue.',{exact:true}).waitFor();
      const stoppedAt=deviceCalls;await page.clock.fastForward(15000);assert.equal(deviceCalls,stoppedAt);
      assert.equal(await page.locator('#portal-chat-device').isDisabled(),true);assert.deepEqual(consoleProblems,[]);
    }finally{await context.close();}
    for(const localState of ['ready','offline','expired','unavailable','mismatch','not_companion']){
      let available=[{reference,label:'Local computer',connection:'reporting'}];
      const localHandler=route=>{
        const url=new URL(route.request().url());
        const local=localState==='mismatch'?'ready':localState;
        const next=url.searchParams.has('devices')?{devices:available,local_device_state:local,
          default_device_reference:localState==='ready'?reference:localState==='mismatch'?other:null}
          :{enabled:true,ai_available:true,can_write:true,conversation:null,conversations:[],turns:[],draft:null};
        return route.fulfill({json:{ok:true,state:next}});
      };
      const {page,context,consoleProblems}=await openPortalPage(browser,pages,{width:1100,height:850},localHandler);
      try{
        await page.route('**/portal/desktop_sessions.php',route=>route.fulfill({json:{ok:true,result:{sessions:[]}}}));
        await page.goto(ORIGIN+'/portal/');await page.waitForFunction(()=>!document.querySelector('#portal-chat-device').disabled);
        assert.equal(await page.locator('#portal-chat-device').inputValue(),['ready','not_companion'].includes(localState)?reference:'');
        if(localState==='ready'){
          const refresh=async()=>{
            await page.evaluate(()=>{document.querySelector('#portal-chat-device').disabled=true;window.dispatchEvent(new Event('westy-connection-ready'));});
            await page.waitForFunction(()=>!document.querySelector('#portal-chat-device').disabled);
          };
          await page.locator('#portal-chat-device').selectOption('');await refresh();
          assert.equal(await page.locator('#portal-chat-device').inputValue(),'','explicit blank survives local-default refresh');
          available.push({reference:other,label:'Another computer',connection:'reporting'});await refresh();
          await page.locator('#portal-chat-device').selectOption(other);await refresh();
          assert.equal(await page.locator('#portal-chat-device').inputValue(),other,'explicit other computer overrides the local default');
          available=available.filter(item=>item.reference!==other);await refresh();
          assert.equal(await page.locator('#portal-chat-device').inputValue(),'','removed explicit selection is not replaced by the local computer');
          available.push({reference:other,label:'Another computer',connection:'reporting'});await refresh();
          assert.equal(await page.locator('#portal-chat-device').inputValue(),'','a removed selection does not revive when its reference returns');
        }
        assert.deepEqual(consoleProblems,[]);
      }finally{await context.close();}
    }
  }finally{await browser.close();await rm(scratch,{recursive:true,force:true});}
});

if (!SERVE_MODE) test('browser handoff retries the same receipt after interruption and reloads once on success',async()=>{
  const script=await readFile(path.join(ROOT,'app/public/assets/js/desktop-handoff.js'),'utf8');
  const browser=await chromium.launch();const page=await browser.newPage();let loads=0,posts=0;const errors=[];
  page.on('pageerror',error=>errors.push(error.message));
  try{
    await page.clock.install();
    await page.route('**/*',route=>{
      const req=route.request();assert.equal(new URL(req.url()).origin,ORIGIN);
      if(req.method()==='POST'){
        posts++;assert.equal(req.headers()['x-portal-csrf'],'fixture-csrf');assert.deepEqual(req.postDataJSON(),{handoff:'a'.repeat(32)});
        return route.fulfill({json:posts===1?{ok:false,reason:'unavailable'}:{ok:true,ready:true}});
      }
      loads++;return route.fulfill({contentType:'text/html',body:loads===1
        ?`<!doctype html><title>Westy sign-in fixture</title><main id="desktop-handoff" data-csrf="fixture-csrf" data-handoff="${'a'.repeat(32)}"><p id="desktop-handoff-status">Waiting</p></main><script>${script}</script>`
        :'<title>Westy workspace fixture</title><main>Connected workspace</main>'});
    });
    await page.goto(ORIGIN+'/portal/desktop.php');await page.getByText('Connection interrupted.',{exact:false}).waitFor();
    assert.equal(loads,1);await page.clock.fastForward(1600);await page.getByText('Connected workspace',{exact:true}).waitFor();
    await page.clock.fastForward(5000);assert.equal(loads,2);assert.equal(posts,2);assert.deepEqual(errors,[]);
  }finally{await browser.close();}
});

if (!SERVE_MODE) test('the Companion window sends its fragment proof with the handoff, a plain page never invents one',async()=>{
  const script=await readFile(path.join(ROOT,'app/public/assets/js/desktop-handoff.js'),'utf8');
  const browser=await chromium.launch();const errors=[];
  try{
    for(const [hash,expected] of [['#companion='+'f'.repeat(64),{handoff:'a'.repeat(32),companion_proof:'f'.repeat(64)}],
      ['#companion='+'F'.repeat(64),{handoff:'a'.repeat(32)}],['#other=1',{handoff:'a'.repeat(32)}]]){
      const page=await browser.newPage();page.on('pageerror',error=>errors.push(error.message));let body=null;
      await page.route('**/*',route=>{
        const req=route.request();
        if(req.method()==='POST'){body=req.postDataJSON();return route.fulfill({json:{ok:true,ready:false}});}
        return route.fulfill({contentType:'text/html',body:`<!doctype html><title>Westy sign-in fixture</title><main id="desktop-handoff" data-csrf="fixture-csrf" data-handoff="${'a'.repeat(32)}"><p id="desktop-handoff-status">Waiting</p></main><script>${script}</script>`});
      });
      await page.goto(ORIGIN+'/portal/desktop.php'+hash);await page.getByText('Waiting for sign-in to finish.',{exact:true}).waitFor();
      assert.deepEqual(body,expected);
      assert.equal(new URL(page.url()).hash,hash.startsWith('#companion=')?'':hash,'the proof is dropped from the address and history once read');
      await page.close();
    }
    assert.deepEqual(errors,[]);
  }finally{await browser.close();}
});

if (!SERVE_MODE) test('general runtime shows exact approval, live output, Stop and personal restrictions on desktop and mobile',async()=>{
  const {pages,scratch}=await renderedFixtures();const browser=await chromium.launch();
  try{for(const viewport of [{width:1440,height:900},{width:390,height:844}]){
    const conversation='a'.repeat(32),operation='b'.repeat(32),fingerprint='e'.repeat(64);let approved=0,stopped=0,saved=0;
    const command={command:'Restart-Service -Name SyntheticService',working_directory:'C:\\Synthetic',execution_context:'system',timeout_seconds:120,effect:'Restart the synthetic service',tty:false};
    const settings={revision:0,restrictions:{commands:true,files:true,repairs:true,system:true,browser:true,desktop:true}};
    const state={enabled:true,ai_available:true,can_write:true,conversation,conversations:[],draft:null,
      devices:[{reference:'1:'+ 'c'.repeat(64),label:'Synthetic computer'}],turns:[{operation_key:operation,state:'complete',input_text:'Restart the synthetic service.',
        reply:{reply:'Review the exact service restart.',tools:[{key:'terminal_1',name:'exec_command',state:'awaiting_approval',awaiting_run:true,effect:command.effect}]},
        run:{state:'waiting',ready:false,sequence:1,receipt:{state:'awaiting_approval',execution_context:'system',process_id:'d'.repeat(32)},
          approval:{fingerprint,command,chars:null,reason:'This interrupts the service.'}}}]};
    const handler=async route=>{
      const payload=route.request().method()==='POST'?route.request().postDataJSON():null;
      if(payload?.action==='approve_terminal'){
        assert.deepEqual(payload,{action:'approve_terminal',operation,conversation,sequence:1,fingerprint,reviewed:true});approved++;
        const receipt={state:'running',execution_context:'system',process_id:'d'.repeat(32),progress:{sequence:1,exit_code:null,stdout:'Synthetic service is stopping…',stderr:'',truncated:false}};
        state.turns[0].reply.reply='The command is running on your computer.';
        state.turns[0].reply.tools[0].result=receipt;state.turns[0].reply.tools[0].awaiting_run=false;
        state.turns[0].run=null;state.turns[0].terminal_active=true;state.turns[0].terminal_processes={['d'.repeat(32)]:receipt};
      }else if(payload?.action==='stop'){
        assert.equal(payload.operation,operation);stopped++;state.turns[0].terminal_processes['d'.repeat(32)].state='unknown';state.turns[0].state='unavailable';
      }else if(payload?.action==='tool_preferences'){
        assert.equal(payload.revision,settings.revision);assert.equal(payload.restrictions.system,false);saved++;settings.revision++;settings.restrictions=payload.restrictions;
        assert.ok(['allow','deny'].includes(payload.execution_guard));settings.execution_guard=payload.execution_guard;
        // A page only sends YOLO after Milepost reported it.
        if('yolo' in settings){assert.equal(typeof payload.yolo,'boolean');settings.yolo=payload.yolo;}else assert.equal('yolo' in payload,false);
      }else if(payload)throw new Error('Unexpected action '+payload.action);
      return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,state:{...state,tool_preferences:settings}})});
    };
    const {page,context,consoleProblems}=await openPortalPage(browser,pages,viewport,handler);
    await page.route('**/portal/desktop_sessions.php',route=>route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,result:{sessions:[]}})}));
    try{
      await page.goto(ORIGIN+'/portal/');assert.equal(new URL(page.url()).pathname,'/portal/');assert.match(await page.title(),/Westy|Safeharbor/i);
      await page.getByText('Review this exact action',{exact:true}).waitFor();assert.equal(approved,0);
      assert.equal(await page.getByRole('button',{name:'Approve action',exact:true}).isDisabled(),true);
      await page.getByText(command.command,{exact:true}).waitFor();await page.getByText('This interrupts the service.',{exact:true}).waitFor();
      assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true);
      if(process.env.WESTY_QA_OUTPUT){await mkdir(process.env.WESTY_QA_OUTPUT,{recursive:true});await page.screenshot({path:path.join(process.env.WESTY_QA_OUTPUT,`approval-${viewport.width}.png`),fullPage:false});}
      await page.getByLabel('I reviewed and approve this exact action.').check();await page.getByRole('button',{name:'Approve action',exact:true}).click();
      await page.getByText('Computer command · Running',{exact:true}).waitFor();assert.equal(approved,1);
      await page.getByText('View command output',{exact:true}).click();await page.getByText('Synthetic service is stopping…',{exact:true}).waitFor();
      assert.equal(await page.getByText('Exit code:',{exact:false}).count(),0,'running output never invents an exit code');
      await page.reload();await page.getByText('Computer command · Running',{exact:true}).waitFor();
      assert.equal(await page.locator('#portal-chat-stop').isVisible(),true,'final reply retains the global original-task Stop on reload');
      state.turns[0].terminal_processes['d'.repeat(32)].progress.stdout='Fresh command output after the final reply';
      await page.getByText('Fresh command output after the final reply',{exact:true}).waitFor({state:'attached',timeout:10000});
      await page.getByText('View command output',{exact:true}).click();
      if(process.env.WESTY_QA_OUTPUT)await page.screenshot({path:path.join(process.env.WESTY_QA_OUTPUT,`output-${viewport.width}.png`),fullPage:false});
      await page.getByRole('button',{name:'Stop this task',exact:true}).click();await page.getByText('Computer command · Outcome unknown',{exact:true}).waitFor();assert.equal(stopped,1);
      for(let update=0;update<5;update++)state.turns[0].reply.tools.push({key:'read_'+update,name:'read_process',state:'unknown',result:{process_id:'d'.repeat(32),state:'unknown'}});
      await page.reload();await page.getByText('Computer command · Outcome unknown',{exact:true}).waitFor();
      assert.equal(await page.getByText('View command output',{exact:true}).count(),1,'same process reads restore one current output card');
      assert.equal(await page.getByRole('button',{name:'Stop this task',exact:true}).count(),1,'one unresolved command has one Stop action');
      assert.equal(approved,1,'restoration never dispatches the command again');
      assert.equal(await page.locator('#portal-chat-stop').isVisible(),true,'unconfirmed Stop retains unresolved controls');
      const completed=state.turns[0].terminal_processes['d'.repeat(32)];completed.state='completed';completed.progress.exit_code=0;state.turns[0].terminal_active=false;
      await page.reload();await page.getByText('Computer command · Finished',{exact:true}).waitFor();await page.getByText('Exit code: 0',{exact:true}).waitFor();
      assert.equal(await page.locator('#portal-chat-stop').isVisible(),false,'actual final receipt clears global Stop');
      completed.content_expired=true;completed.progress.stdout='';completed.progress.stderr='';
      await page.reload();await page.getByText('Temporary command output expired after one day. The execution result remains recorded.',{exact:true}).waitFor();
      assert.equal(await page.getByText('View command output',{exact:true}).count(),0,'expired temporary output does not reappear on reload');
      await page.getByText('Computer tool permissions',{exact:true}).click();await page.getByLabel('Windows SYSTEM tools',{exact:true}).uncheck();
      const guard=()=>page.getByLabel('New work when an earlier result is unknown',{exact:true});
      assert.equal(await guard().inputValue(),'allow','unset preference renders Allow');
      await guard().selectOption('deny');
      await page.getByRole('button',{name:'Save permissions',exact:true}).click();await page.getByText('Your computer tool permissions are saved.',{exact:true}).waitFor();assert.equal(saved,1);
      await page.getByText('Computer tool permissions',{exact:true}).click();assert.equal(await page.getByLabel('Windows SYSTEM tools',{exact:true}).isChecked(),false);
      assert.equal(await guard().inputValue(),'deny','saved Deny is restored after save');
      await page.reload();await page.getByText('Computer tool permissions',{exact:true}).click();
      assert.equal(await guard().inputValue(),'deny','saved Deny survives page/companion reload');
      if(process.env.WESTY_QA_OUTPUT){await mkdir(process.env.WESTY_QA_OUTPUT,{recursive:true});await page.screenshot({path:path.join(process.env.WESTY_QA_OUTPUT,`execution-guard-${viewport.width}.png`),fullPage:true});}
      await guard().selectOption('allow');await page.getByRole('button',{name:'Save permissions',exact:true}).click();
      await page.getByText('Your computer tool permissions are saved.',{exact:true}).waitFor();assert.equal(saved,2);
      await page.reload();await page.getByText('Computer tool permissions',{exact:true}).click();assert.equal(await guard().inputValue(),'allow');
      assert.equal(await page.getByLabel('Run commands without asking me (YOLO)',{exact:true}).count(),0,'YOLO stays hidden until Milepost reports it');
      settings.yolo=true;await page.reload();await page.getByText('Computer tool permissions',{exact:true}).click();
      const yolo=()=>page.getByLabel('Run commands without asking me (YOLO)',{exact:true});
      assert.equal(await yolo().isChecked(),true,'YOLO renders on by default');
      await yolo().uncheck();await page.getByRole('button',{name:'Save permissions',exact:true}).click();
      await page.getByText('Your computer tool permissions are saved.',{exact:true}).waitFor();assert.equal(saved,3);assert.equal(settings.yolo,false);
      await page.reload();await page.getByText('Computer tool permissions',{exact:true}).click();assert.equal(await yolo().isChecked(),false,'turning YOLO off survives reload');
      assert.deepEqual(consoleProblems,[]);assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true);
      await page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pagehide')));assert.equal(await page.getByText('Computer tool permissions',{exact:true}).count(),0);
    }finally{await context.close();}
  }}finally{await browser.close();await rm(scratch,{recursive:true,force:true});}
});
