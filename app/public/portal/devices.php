<?php
declare(strict_types=1);
require_once __DIR__ . '/../../lib/bootstrap.php';
require_once __DIR__ . '/../../lib/portal_auth.php';
require_once __DIR__ . '/../../lib/portal_devices_render.php';
enforce_https();
if (!portal_enabled()) { http_response_code(404); exit('Not found.'); }
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET','POST'], true)) { header('Allow: GET, POST'); portal_render_error(405, 'Method not allowed', 'Open Your devices from the portal.'); exit; }
// The waiting step's question, "which computers are there now?": JSON, one kind of device-service read
// (the list, every page), never the setup links. It starts no sign-in and answers 401 when there is none.
$watch = $method === 'GET' && ($_GET['watch'] ?? null) === '1';
$watchAnswer = static function (int $status, array $answer): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($answer, JSON_THROW_ON_ERROR);
};
try {
    $context = portal_authenticated_context(db());
    $wfhContext = portal_frontera_wfh_choice_context($context);
    portal_frontera_wfh_clear_stale_choices($wfhContext, time());
    if ($watch) {
        if ($context === null) { $watchAnswer(401, ['ok' => false]); exit; }
        if (!portal_devices_can_manage($context)) { $watchAnswer(403, ['ok' => false]); exit; }
        try {
            $all = portal_devices_all(static fn(int $after): array => portal_devices_request(db(), $context, 'devices', ['after' => $after]));
        } catch (PortalDevicesException) {
            $watchAnswer(503, ['ok' => false]); exit;
        }
        // Same rule as the page: nothing leaves after a revocation or binding change during the read.
        $fresh = portal_authenticated_context(db());
        portal_frontera_wfh_clear_stale_choices(portal_frontera_wfh_choice_context($fresh), time());
        if ($fresh === null || $fresh['identity'] !== $context['identity']) { $watchAnswer(401, ['ok' => false]); exit; }
        $watchAnswer(200, ['ok' => true] + $all);
        exit;
    }
    if ($context === null) { portal_require_sign_in(); exit; }
    $error = null; $download = null; $notice = null; $devices = null; $enrollments = []; $choices = null;
    $wfh = null;
    $wfhSignIn = false;
    // One Family and one employee protection request per session: each keeps its original key and inputs for an
    // explicit same-facts retry or status check. They belong to this exact principal. A GET only shows earlier answers.
    $principal = [$context['identity']['subject'], $context['identity']['session_version'], $context['identity']['binding_id']];
    foreach (['portal_protection_request','portal_employee_protection_request'] as $slot) {
        if (($_SESSION[$slot]['principal'] ?? null) !== $principal) unset($_SESSION[$slot]);
    }
    $protection = $_SESSION['portal_protection_request'] ?? null;
    $employee = $_SESSION['portal_employee_protection_request'] ?? null;
    try {
        if ($method === 'POST' && ($_POST['action'] ?? null) === 'wfh_check' && $wfhContext !== null) {
            $wfh = ['check' => null];
            try {
                $wfh['check'] = portal_frontera_wfh_submit(db(), $context, $_POST);
            } catch (Throwable $failure) {
                $wfhSignIn = $failure instanceof PortalDevicesException && $failure->reason === 'sign_in' && $failure->status === 401;
                if ($failure instanceof PortalDevicesException && $failure->status === 403) http_response_code(403);
            }
        } elseif ($method === 'POST') {
            if (!portal_csrf_valid($_POST['csrf'] ?? null)) throw new PortalDevicesException('sign_in', 403);
            $action = $_POST['action'] ?? '';
            if (!is_string($action) || !in_array($action, ['enrollment_create','enrollment_download','enrollment_revoke','protection_request','protection_retry',
                'employee_choices','employee_request','employee_status','employee_retry'], true)) throw new PortalDevicesException('invalid_request', 400);
            if ($action === 'employee_choices') {
                $choiceError = 'employee_choice';
                if (!portal_devices_keys($_POST, ['csrf','action','device_reference','cursor'])) throw new PortalDevicesException('employee_choice', 400);
                // A first page sends a JSON null cursor; "More employees" sends ID's original cursor back unchanged.
                $input = ['device_reference'=>$_POST['device_reference'], 'cursor'=>$_POST['cursor'] === '' ? null : $_POST['cursor']];
                $choices = ['device_reference'=>$input['device_reference']] + portal_devices_request(db(), $context, 'employee_protection_choices', $input);
            } elseif (in_array($action, ['protection_request','protection_retry','employee_request','employee_status','employee_retry'], true)) {
                $family = str_starts_with($action, 'protection_');
                $slot = $family ? 'portal_protection_request' : 'portal_employee_protection_request';
                $stored = $family ? $protection : $employee;
                $choiceError = $family ? 'protection_choice' : 'employee_choice';
                if (in_array($action, ['protection_retry','employee_status','employee_retry'], true)) {
                    // Only the stored request, with its original key and facts; the browser sends none. Never a new key.
                    // Family: retry while unconfirmed. Employee: check status while unconfirmed or absent; resend only after a proven absence.
                    $state = $stored === null ? null : ($stored['result']['state'] ?? 'unknown');
                    if ($state === null || ($action === 'protection_retry' && $state !== 'unknown')
                        || ($action === 'employee_status' && !in_array($state, ['unknown','absent'], true))
                        || ($action === 'employee_retry' && $state !== 'absent')) throw new PortalDevicesException('protection_retry_unavailable', 409);
                    $input = $stored['input'];
                } else {
                    $fields = ['device_reference','request_key','computer','same_as_device_reference'];
                    if (!$family) $fields[] = 'employee_reference';
                    if (!portal_devices_keys($_POST, array_merge(['csrf','action'], $fields))) throw new PortalDevicesException($choiceError, 400);
                    $input = [];
                    foreach ($fields as $field) $input[$field] = $_POST[$field];
                    // The form's empty earlier-record choice is the wire's JSON null.
                    if ($input['same_as_device_reference'] === '') $input['same_as_device_reference'] = null;
                    // A key never carries different choices; a new intent comes with its own new key.
                    if ($stored !== null && $stored['input']['request_key'] === $input['request_key'] && $stored['input'] !== $input) throw new PortalDevicesException('owner_request_changed', 409);
                }
                $record = ['principal'=>$principal, 'input'=>$input, 'result'=>null];
                if ($action === 'employee_status') {
                    // A readback of the same five facts changes nothing: the stored request stays as it was until an answer arrives.
                    $record['result'] = portal_devices_request(db(), $context, 'employee_protection_status', $input);
                } else {
                    // Kept as the transport starts, after every local check: an unknown outcome keeps this key and these facts.
                    $record['result'] = portal_devices_request(db(), $context, $family ? 'protection_request' : 'employee_protection_request', $input,
                        static function (string $url, string $body, array $headers) use ($record, $slot): array {
                            $_SESSION[$slot] = $record;
                            return portal_devices_transport($url, $body, $headers);
                        });
                }
                $_SESSION[$slot] = $record;
            } elseif ($action === 'enrollment_create') {
                if (($_POST['consent'] ?? '') !== 'yes') throw new PortalDevicesException('consent_required', 400);
                $result = portal_devices_request(db(), $context, $action, ['request_key'=>$_POST['request_key'] ?? '', 'platform'=>'windows']);
                if (($result['state'] ?? '') === 'ready') $download = portal_devices_request(db(), $context, 'enrollment_download', ['reference'=>$result['reference']]);
                else $notice = 'You already created a setup link with this request. It is listed under Setup links you created.';
            } else {
                $result = portal_devices_request(db(), $context, $action, ['reference'=>$_POST['reference'] ?? '']);
                if ($action === 'enrollment_download') $download = $result;
                else $notice = 'That setup link no longer works. A computer that was already added stays added.';
            }
        }
    } catch (PortalDevicesException $e) { $error = portal_devices_error(isset($choiceError) && $e->reason === 'invalid_request' ? $choiceError : $e->reason); }
    $protection = $_SESSION['portal_protection_request'] ?? null;
    $employee = $_SESSION['portal_employee_protection_request'] ?? null;
    $after = 0;
    if (!$wfhSignIn) {
        try {
            $after = filter_var($_GET['after'] ?? 0, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
            if ($after === false) $after = 0;
            $devices = portal_devices_request(db(), $context, 'devices', ['after'=>$after]);
            if (portal_devices_can_manage($context)) $enrollments = portal_devices_request(db(), $context, 'enrollments', [])['items'] ?? [];
        } catch (PortalDevicesException $e) { $error ??= portal_devices_error($e->reason); }
    }
    $wfhListed = null;
    if ($method === 'GET' && $wfhContext !== null) {
        unset($_SESSION[PORTAL_FRONTERA_WFH_CHOICES]);
        try {
            $wfhListed = portal_devices_request(db(), $context, 'wfh_devices', []);
        } catch (Throwable $failure) {
            $wfhSignIn = $failure instanceof PortalDevicesException && $failure->reason === 'sign_in' && $failure->status === 401;
        }
    }
    // No response leaves this page after a revocation or binding change during a service request.
    $fresh = portal_authenticated_context(db());
    $freshWfhContext = portal_frontera_wfh_choice_context($fresh);
    portal_frontera_wfh_clear_stale_choices($freshWfhContext, time());
    if ($fresh === null || $fresh['identity'] !== $context['identity'] || $wfhSignIn || $freshWfhContext !== $wfhContext) {
        unset($_SESSION[PORTAL_FRONTERA_WFH_CHOICES]);
        portal_require_sign_in('Please sign in again.');
        exit;
    }
    if ($method === 'GET' && $wfhContext !== null) {
        $connect = portal_frontera_wfh_sessions_enabled();
        if (!$connect || $wfhListed === null) {
            unset($_SESSION[PORTAL_FRONTERA_WFH_CONNECT_CHOICES]);
        }
        $wfh = ['connect' => $connect,
            'choices' => $wfhListed === null ? null : portal_frontera_wfh_offer_choices($wfhContext, $wfhListed, time(), $connect)];
    }
    portal_render_devices($fresh, $devices, $enrollments, $error, $download, $notice, $protection, $employee, $choices, $after, $wfh);
} catch (Throwable $e) {
    error_log('[safeharbor-portal-devices] request_failed type=' . $e::class);
    if ($watch) { $watchAnswer(503, ['ok' => false]); exit; }
    portal_render_error(503, 'Device services unavailable', 'Try again shortly. You can still contact the support team from the portal.');
}
