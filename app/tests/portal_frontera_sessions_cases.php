<?php
/** Synthetic Frontera HTTP cases within portal_devices_mysql_test.php. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/portal_frontera_sessions.php';

$frEndpoint = PORTAL_FRONTERA_WFH_SESSION_PATH;
$frHttp = static function (?string $body = null, string $type = 'application/json', ?string $csrf = null,
    ?string $sid = null, string $query = '') use ($pcFeed, $pcAddress, $pcId, $frEndpoint): array {
    $pcFeed();
    $headers = [];
    $curl = curl_init('http://' . $pcAddress . $frEndpoint . $query);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_COOKIEFILE => '',
        CURLOPT_COOKIELIST => "127.0.0.1\tFALSE\t/portal\tFALSE\t0\t" . PORTAL_SESSION_NAME . "\t" . ($sid ?? $pcId),
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
            if (str_contains($line, ':')) {
                [$key, $value] = explode(':', $line, 2);
                $headers[strtolower($key)] = trim($value);
            }
            return strlen($line);
        },
    ]);
    if ($body !== null) {
        $send = ['Content-Type: ' . $type];
        if ($csrf !== null) {
            $send[] = 'X-Portal-CSRF: ' . $csrf;
        }
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $send]);
    }
    $answer = (string)curl_exec($curl);
    $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return [$code, $answer, $headers, json_decode($answer, true)];
};
$frForm = static fn(array $form, ?string $sid = null): array =>
    $frHttp(http_build_query($form), 'application/x-www-form-urlencoded', sid: $sid);
$frAction = static fn(string $action, string $handle, ?string $sid = null): array =>
    $frHttp(json_encode(['action' => $action, 'handle' => $handle], JSON_THROW_ON_ERROR), csrf: $pcCsrf, sid: $sid);
$frOffer = static function (?string $sid = null) use ($pcFetch, $pcCsrf, $frEndpoint): array {
    $page = $pcFetch(sessionId: $sid)['html'];
    check(str_contains($page, 'action="' . $frEndpoint . '"') && str_contains($page, 'name="action" value="wfh_connect"')
        && preg_match('/name="choice" value="([a-f0-9]{32})"/', $page, $match) === 1,
        'The signed devices page offers Connect within the existing portal cookie path');
    return ['action' => 'wfh_connect', 'csrf' => $pcCsrf, 'choice' => $match[1]];
};
$frHandle = static function (array $response): string {
    check($response[0] === 200 && preg_match('/data-frontera-handle="([a-f0-9]{32})"/', $response[1], $match) === 1
        && !preg_match('/\sstyle\s*=|<style|<script(?![^>]*\ssrc=)|\son[a-z]+\s*=/i', $response[1]),
        'The launch page has a local handle and an external script');
    return $match[1];
};
$frOk = static fn(array $result): array => ['ok' => true, 'result' => $result];
$frBroker = static fn(array $result): array => ['status' => 200, 'result' => $result];
$frAttempt = str_repeat('7d', 16);
$frViewer = ['state' => 'authorized', 'session' => str_repeat('A', 21) . 'Q', 'viewer_key' => str_repeat('A', 42) . 'E'];
$frFixtures = $pcReplies + [
    'wfh_devices' => $wfhRow,
    'wfh_connect' => $frBroker(['state' => 'pending', 'attempt' => $frAttempt]),
    'wfh_progress' => $frBroker(['state' => 'authorized']),
    'wfh_viewer' => $frBroker($frViewer),
    'wfh_stop' => $frBroker(['state' => 'stop_confirmed']),
];
$pcReply($frFixtures);
$before = count($pcSent());
check($frHttp()[0] === 405 && $frHttp()[2]['allow'] === 'POST'
    && $frHttp('{}', 'text/plain', $pcCsrf)[0] === 415 && $frHttp('{}', csrf: $pcCsrf, query: '?action=connect')[0] === 400
    && $frHttp('{}', csrf: $pcCsrf)[0] === 404 && count($pcSent()) === $before,
    'The POST-only endpoint rejects queries, unsupported media types, and sessions while the option is off');
check(file_put_contents($pcRuntime . '/frontera-sessions.enabled', "1\n") !== false, 'The disposable connection flag is enabled');
$firstOffer = $frOffer();
$secondOffer = $frOffer();
$before = count($pcSent());
check($frForm(array_replace($firstOffer, ['csrf' => str_repeat('0', 64)]))[0] === 403
    && $frForm($firstOffer + ['reference' => $wfhRef])[0] === 400 && count($pcSent()) === $before,
    'Launch rejects missing authority and incoming service references before the assignment lookup');
$first = $frForm($firstOffer);
$firstHandle = $frHandle($first);
$secondHandle = $frHandle($frForm($secondOffer));
check($firstHandle !== $secondHandle && $frForm($firstOffer)[0] === 404
    && array_column(array_slice($pcSent(), $before), 'action') === ['wfh_devices', 'wfh_devices'],
    'Two tabs retain independent one-use offers and consume them before contacting the broker');
check($first[2]['cache-control'] === 'no-store, private' && $first[2]['referrer-policy'] === 'no-referrer'
    && str_contains($first[2]['content-security-policy'], "script-src 'self'")
    && str_contains($first[2]['content-security-policy'], "connect-src 'self'") && str_contains($first[2]['content-security-policy'], "frame-ancestors 'none'"),
    'The launch document is uncached and has same-origin code and connection policy');

$oldClient = $pcSession();
$otherSid = bin2hex(random_bytes(16));
$pcSession([PORTAL_SESSION_KEY => $a['identity'], PORTAL_CSRF_KEY => $pcCsrf], $pcRuntime . '/sessions/sess_' . $otherSid);
$before = count($pcSent());
$ambiguous = '{"action":"wfh_stop","act\u0069on":"wfh_connect","handle":"' . $firstHandle . '"}';
foreach ([
    'A different signed-in PHP session' => [404, $frAction('wfh_connect', $firstHandle, $otherSid)[0]],
    'Duplicate action keys' => [400, $frHttp($ambiguous, csrf: $pcCsrf)[0]],
    'An incoming raw attempt' => [400, $frHttp(json_encode(['action' => 'wfh_connect', 'handle' => $firstHandle, 'attempt' => $frAttempt]), csrf: $pcCsrf)[0]],
    'Missing JSON CSRF' => [403, $frHttp(json_encode(['action' => 'wfh_connect', 'handle' => $firstHandle]))[0]],
] as $case => [$expected, $actual]) {
    check($actual === $expected, "$case cannot operate a handle (expected HTTP $expected, got $actual)");
}
check(count($pcSent()) === $before, 'Invalid lifecycle submissions send nothing to Milepost');

$start = $frAction('wfh_connect', $firstHandle);
$startState = $pcSession()[PORTAL_FRONTERA_WFH_SESSIONS][$firstHandle];
check($start[3] === $frOk(['state' => 'pending'])
    && str_starts_with($start[2]['content-type'], 'application/json') && str_contains($start[2]['cache-control'], 'no-store')
    && $start[2]['referrer-policy'] === 'no-referrer' && $startState['expires_at'] <= time() + 1800
    && $startState['attempt'] === $frAttempt && !str_contains(serialize($pcSession()), $wfhRef)
    && $frAction('wfh_connect', $firstHandle)[0] === 404 && $frAction('wfh_viewer', $firstHandle)[0] === 404,
    'The broker attempt stays in the server, with bounded expiry and no replay or early viewer claim');
$wfhProof = ['reference' => hash('sha256', $wfhRef), 'attempt' => hash('sha256', $frAttempt)];
check($pcLast() === ['action' => 'wfh_connect', 'scope' => $scope, 'input' => ['reference' => $wfhProof['reference']]]
    && $frAction('wfh_progress', $firstHandle)[3] === $frOk(['state' => 'authorized']) && $pcLast()['input'] === $wfhProof
    && $frAction('wfh_viewer', $firstHandle)[3] === $frOk($frViewer) && $pcLast()['input'] === $wfhProof
    && $frAction('wfh_viewer', $firstHandle)[0] === 404 && $frAction('wfh_progress', $firstHandle)[3] === $frOk(['state' => 'authorized']),
    'Signed lookup and progress identify only the verified assignment and issue the viewer grant once');
check(!str_contains($first[1], $frViewer['viewer_key']) && !str_contains(serialize($pcSession()), $frViewer['viewer_key'])
    && !str_contains((string)file_get_contents($pcRuntime . '/mp-requests.log'), $frAttempt),
    'Viewer credentials stay out of HTML, the portal session and test request receipts');
check($frAction('wfh_stop', $secondHandle)[3] === $frOk(['state' => 'cancelled'])
    && $frAction('wfh_stop', $firstHandle)[3] === $frOk(['state' => 'stop_confirmed']) && $pcLast()['input'] === $wfhProof,
    'Cancelling the unstarted tab leaves the other attempt available for its own confirmed stop');
$before = count($pcSent());
check($frAction('wfh_progress', $firstHandle)[0] === 404 && $frAction('wfh_viewer', $firstHandle)[0] === 404
    && $frAction('wfh_stop', $firstHandle)[0] === 404 && count($pcSent()) === $before,
    'A stopped handle cannot refresh, reissue a grant, or repeat finalization');

$unused = $frHandle($frForm($frOffer()));
$idle = $frHandle($frForm($frOffer()));
$frAction('wfh_connect', $idle);
$clientState = $pcSession();
$clientState[PORTAL_FRONTERA_WFH_SESSIONS][$unused]['start_before'] = time() - 1;
$clientState[PORTAL_FRONTERA_WFH_SESSIONS][$idle]['last_seen'] = time() - PORTAL_FRONTERA_WFH_IDLE_SECONDS;
$pcSession($clientState);
$before = count($pcSent());
check($frAction('wfh_connect', $unused)[0] === 404 && $frAction('wfh_progress', $idle)[0] === 404
    && ($pcSession()[PORTAL_FRONTERA_WFH_SESSIONS] ?? null) === [] && count($pcSent()) === $before,
    'Unused launches and abandoned attempts expire without a new signed request');

$removedHandle = $frHandle($frForm($frOffer()));
$frAction('wfh_connect', $removedHandle);
$pcReply(array_replace($frFixtures, ['wfh_devices' => $frBroker(['items' => []])]));
$before = count($pcSent());
check($frAction('wfh_progress', $removedHandle)[0] === 404 && $frAction('wfh_stop', $removedHandle)[0] === 404
    && array_column(array_slice($pcSent(), $before), 'action') === ['wfh_devices', 'wfh_devices'],
    'A revoked assignment stops progress without forwarding the stale reference to the broker');
$pcReply($frFixtures);

$stopHandle = $frHandle($frForm($frOffer()));
$frAction('wfh_connect', $stopHandle);
$rawStop = '{"contract":"safeharbor-customer-devices-v1","ok":true,"result":{"state":"stop_unconfirmed","st\u0061te":"stop_confirmed"}}';
$pcReply(array_replace($frFixtures, ['wfh_stop' => ['status' => 200, 'raw_body' => $rawStop]]));
check($frAction('wfh_stop', $stopHandle)[0] === 503 && $frAction('wfh_stop', $stopHandle)[0] === 404,
    'An escaped duplicate Stop state cannot turn an unconfirmed stop into a confirmed one');

$pcReply($frFixtures);
$revokeHandle = $frHandle($frForm($frOffer($otherSid), $otherSid));
$frAction('wfh_connect', $revokeHandle, $otherSid);
$frAction('wfh_progress', $revokeHandle, $otherSid);
$pcReply(array_replace($frFixtures, ['wfh_viewer' => $frBroker($frViewer) + ['revoke_identity' => true]]));
$revoked = $frAction('wfh_viewer', $revokeHandle, $otherSid);
check($revoked[0] === 401 && !str_contains($revoked[1], $frViewer['viewer_key']) && !str_contains($revoked[1], $frViewer['session']),
    'Revocation during the signed viewer call suppresses the credential');
$pcSession($oldClient);
