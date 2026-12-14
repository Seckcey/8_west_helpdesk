<?php
/**
 * Separate customer-portal OIDC session and fail-closed request middleware.
 *
 * This module intentionally does not include lib/auth.php: the technician
 * suite-cookie session and this client-facing OIDC session are different
 * security surfaces with different roles, cookies, and provisioning rules.
 */
declare(strict_types=1);

require_once __DIR__ . '/eightwestid/eightwestid.php';
require_once __DIR__ . '/portal_data.php';
require_once __DIR__ . '/portal_access.php';
require_once __DIR__ . '/portal_preferences.php';
require_once __DIR__ . '/session_cookie_policy.php';

use EightWest\Id\Client as EightWestIdClient;
use EightWest\Id\ConfigurationException as EightWestIdConfigurationException;
use EightWest\Id\EightWestIdException;
use EightWest\Id\Identity as EightWestIdentity;
use EightWest\Id\PhpSessionAttemptStore;
use EightWest\Id\PolicyException as EightWestIdPolicyException;
use EightWest\Id\RevocationUnavailableException;

const PORTAL_SESSION_NAME = 'safeharbor_portal';
const PORTAL_SESSION_KEY = '_safeharbor_portal_identity';
const PORTAL_CSRF_KEY = '_safeharbor_portal_csrf';
const PORTAL_ACTION_NONCES_KEY = '_safeharbor_portal_action_nonces';
const PORTAL_SESSION_MAX_SECONDS = 28800;
// A Westy Companion pairing lasts at most 30 days from approval or a renewed restore.
// The browser sign-in it was approved from still ends after PORTAL_SESSION_MAX_SECONDS.
const PORTAL_DESKTOP_AUTHORITY_SECONDS = 2592000;
const PORTAL_ACTION_NONCE_MAX_AGE_SECONDS = 3600;
const PORTAL_ACTION_NONCE_MAX_PER_PURPOSE = 8;
const PORTAL_REVOCATION_REFRESH_SECONDS = 60;
const PORTAL_REVOCATION_MAXIMUM_STALE_SECONDS = 300;
const PORTAL_REQUIRED_PRODUCT = 'safeharbor';
const PORTAL_REQUIRED_ISSUER = 'https://id.8westit.com';
const PORTAL_LOGIN_RETURN_KEY = '_safeharbor_portal_login_return';
const PORTAL_LOGIN_GUARD_COOKIE = 'safeharbor_portal_login_pending';

/** Only customer GET pages can be sign-in destinations; never auth or API routes. */
function portal_safe_return_path(mixed $value): string
{
    if (! is_string($value) || strlen($value) > 2048) return '/portal/';
    $candidate = $value;
    for ($i = 0; $i < 4; $i++) {
        if (str_contains($candidate, '\\') || preg_match('/[\x00-\x20\x7f]/', $candidate) === 1) return '/portal/';
        $parts = parse_url($candidate);
        if (! is_array($parts) || isset($parts['scheme']) || isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', [
                '/portal/', '/portal/index.php', '/portal/requests.php', '/portal/ticket.php', '/portal/new.php',
                '/portal/reports.php', '/portal/devices.php', '/portal/device_help.php',
                '/portal/mobile.php', '/portal/security.php', '/portal/guide.php',
                '/portal/desktop_authorize.php', '/portal/clients.php',
            ], true)) {
            return '/portal/';
        }
        $decoded = rawurldecode($candidate);
        if ($decoded === $candidate) return $value;
        $candidate = $decoded;
    }
    return '/portal/';
}

function portal_login_guard_options(int $expires): array
{
    return [
        'expires' => $expires,
        'path' => '/portal',
        'secure' => portal_oidc_config()['cookie_secure'],
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

/** This cookie can only suppress a redirect. It never grants authentication. */
function portal_login_can_start_automatically(string $method, array $cookies): bool
{
    return $method === 'GET' && ! isset($cookies[PORTAL_LOGIN_GUARD_COOKIE]);
}

function portal_prepare_login(EightWestIdClient $client, mixed $returnPath): EightWest\Id\AuthorizationRequest
{
    portal_session_start();
    $request = $client->begin();
    // The kit's host-only state cookie admits only the latest transaction.
    $_SESSION[PORTAL_LOGIN_RETURN_KEY] = [
        'state' => $request->state,
        'expires_at' => $request->expiresAt,
        'path' => portal_safe_return_path($returnPath),
    ];
    return $request;
}

/** Call only after handleCallback validates the state, issuer, code and identity. */
function portal_take_login_return(string $state, ?int $now = null): string
{
    $stored = $_SESSION[PORTAL_LOGIN_RETURN_KEY] ?? null;
    unset($_SESSION[PORTAL_LOGIN_RETURN_KEY]);
    if (! is_array($stored) || ! is_string($stored['state'] ?? null)
        || ! hash_equals($stored['state'], $state)
        || ! is_int($stored['expires_at'] ?? null)
        || $stored['expires_at'] <= ($now ?? time())) {
        return '/portal/';
    }
    return portal_safe_return_path($stored['path'] ?? null);
}

function portal_redirect_to_identity(mixed $returnPath): never
{
    $request = portal_prepare_login(portal_oidc_client(), $returnPath);
    if (! setcookie($request->cookieName, $request->state, $request->cookieOptions())
        || ! setcookie(PORTAL_LOGIN_GUARD_COOKIE, '1', portal_login_guard_options($request->expiresAt))) {
        throw new PortalAuthException('The customer sign-in cookies could not be set.');
    }
    header('Cache-Control: no-store, private');
    header('Referrer-Policy: no-referrer');
    header('Location: ' . $request->url, true, 302);
    exit;
}

class PortalAuthException extends RuntimeException
{
}

final class PortalAuthConfigurationException extends PortalAuthException
{
}

final class PortalIdentityUnavailableException extends PortalAuthException
{
}

final class PortalAuthenticationRejectedException extends PortalAuthException
{
    public function __construct(string $message, public readonly string $reason = 'local_policy_rejected')
    {
        parent::__construct($message);
    }
}

function portal_enabled(): bool
{
    return function_exists('cfg') && cfg('portal.enabled', false) === true;
}

function portal_configured_issuer(): string
{
    if (! function_exists('cfg')) {
        throw new PortalAuthConfigurationException('Portal configuration is unavailable.');
    }
    $issuer = cfg('portal.issuer', PORTAL_REQUIRED_ISSUER);
    if (! is_string($issuer)) {
        throw new PortalAuthConfigurationException('The portal issuer is invalid.');
    }
    $issuer = rtrim(trim($issuer), '/');
    $parts = parse_url($issuer);
    if (! is_array($parts)
        || ($parts['scheme'] ?? '') !== 'https'
        || empty($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])) {
        throw new PortalAuthConfigurationException('The portal issuer is invalid.');
    }
    if (cfg('app_env', 'production') !== 'dev'
        && ! hash_equals(PORTAL_REQUIRED_ISSUER, $issuer)) {
        throw new PortalAuthConfigurationException('Production customer sign-in requires the exact 8 West ID issuer.');
    }
    return $issuer;
}

/** @return array<string,mixed> */
function portal_oidc_config(): array
{
    if (! function_exists('cfg')) {
        throw new PortalAuthConfigurationException('Portal configuration is unavailable.');
    }

    $sessionLifetime = cfg('portal.session_lifetime_seconds', PORTAL_SESSION_MAX_SECONDS);
    if (! is_int($sessionLifetime) || $sessionLifetime < 300 || $sessionLifetime > PORTAL_SESSION_MAX_SECONDS) {
        throw new PortalAuthConfigurationException('Portal session lifetime must be between 300 seconds and 8 hours.');
    }
    $requiredProduct = cfg('portal.required_product', PORTAL_REQUIRED_PRODUCT);
    if ($requiredProduct !== PORTAL_REQUIRED_PRODUCT) {
        throw new PortalAuthConfigurationException('The customer portal requires the exact safeharbor entitlement.');
    }
    $cookieSecure = cfg('portal.cookie_secure', true);
    if (! is_bool($cookieSecure)
        || (cfg('app_env', 'production') !== 'dev' && $cookieSecure !== true)) {
        throw new PortalAuthConfigurationException('The production portal session cookie must be Secure.');
    }
    $cacheDirectory = cfg('portal.revocation_cache_dir', '');
    if (! is_string($cacheDirectory) || trim($cacheDirectory) === '' || str_contains($cacheDirectory, "\0")) {
        throw new PortalAuthConfigurationException('A private revocation cache directory is required.');
    }

    return [
        'issuer' => portal_configured_issuer(),
        'client_id' => cfg('portal.client_id', ''),
        'client_secret' => cfg('portal.client_secret', ''),
        'redirect_uri' => cfg('portal.redirect_uri', ''),
        'required_product' => PORTAL_REQUIRED_PRODUCT,
        'mfa_policy_mode' => cfg('portal.mfa_policy_mode', 'report'),
        'mfa_max_age_seconds' => cfg('portal.mfa_max_age_seconds', 2592000),
        'revocation_refresh_seconds' => PORTAL_REVOCATION_REFRESH_SECONDS,
        'revocation_maximum_stale_seconds' => PORTAL_REVOCATION_MAXIMUM_STALE_SECONDS,
        'revocation_cache_dir' => trim($cacheDirectory),
        'session_lifetime_seconds' => $sessionLifetime,
        'cookie_secure' => $cookieSecure,
    ];
}

function portal_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        if (session_name() !== PORTAL_SESSION_NAME) {
            throw new PortalAuthConfigurationException('The customer portal cannot share the technician session.');
        }
        return;
    }
    if (headers_sent()) {
        throw new PortalAuthException('The portal session must start before output.');
    }

    $cookieSecure = function_exists('cfg') ? cfg('portal.cookie_secure', true) : true;
    if (! is_bool($cookieSecure)
        || (function_exists('cfg') && cfg('app_env', 'production') !== 'dev' && $cookieSecure !== true)) {
        throw new PortalAuthConfigurationException('Portal cookie configuration is invalid.');
    }
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    session_name(PORTAL_SESSION_NAME);
    // PHP warns about these once cookies are off, and they stay off if this session starts again in the same request.
    if (ini_get('session.use_cookies')) {
        session_set_cookie_params([
            'path' => '/portal',
            'secure' => $cookieSecure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    session_withhold_cookie_from_cross_site_post();
    if (! session_start()) {
        throw new PortalAuthException('The customer portal session could not be started.');
    }
}

function portal_oidc_client(): EightWestIdClient
{
    $config = portal_oidc_config();
    try {
        return new EightWestIdClient([
            'issuer' => $config['issuer'],
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'redirect_uri' => $config['redirect_uri'],
            'required_product' => $config['required_product'],
            'mfa_policy_mode' => $config['mfa_policy_mode'],
            'mfa_max_age_seconds' => $config['mfa_max_age_seconds'],
            'revocation_refresh_seconds' => $config['revocation_refresh_seconds'],
            'revocation_maximum_stale_seconds' => $config['revocation_maximum_stale_seconds'],
            'revocation_cache_dir' => $config['revocation_cache_dir'],
            'mfa_reporter' => static fn(string $reason): bool => error_log(
                '[safeharbor-portal] oidc_mfa_report reason=' . $reason
            ),
        ], new PhpSessionAttemptStore('_safeharbor_portal_oidc_attempts'));
    } catch (EightWestIdConfigurationException $error) {
        throw new PortalAuthConfigurationException('The customer portal OIDC client is not configured.', 0, $error);
    }
}

function portal_role_allowed(string $role): bool
{
    return in_array($role, PORTAL_CLIENT_ROLES, true);
}

/** @return array<string,mixed> */
function portal_establish_identity(PDO $pdo, EightWestIdentity $identity, ?int $now = null, string $destination='/portal/', ?callable $accessTransport=null): array
{
    if (! in_array(PORTAL_REQUIRED_PRODUCT, $identity->products, true)) {
        throw new PortalAuthenticationRejectedException('The Safeharbor entitlement is required.', 'entitlement_missing');
    }
    if (!portal_role_allowed($identity->role)) {
        if(!array_key_exists($identity->role,EightWest\Id\KNOWN_ROLES))throw new PortalAuthenticationRejectedException('Identity role is unavailable.', 'role_unavailable');
        portal_session_start();
        $issuedAt=$now??time();
        $principal=['subject'=>$identity->subject,'session_version'=>$identity->sessionVersion,
            'identity_tenant_slug'=>$identity->tenant,'role'=>$identity->role,...portal_requester_profile($identity),
            'theme'=>$identity->theme,'preferences'=>$identity->preferences,
            'issued_at'=>$issuedAt,'expires_at'=>$issuedAt+(int)portal_oidc_config()['session_lifetime_seconds']];
        $choices=portal_access_choices($pdo,$principal,$accessTransport);
        if(!$choices)throw new PortalAuthenticationRejectedException('No customer access has been assigned to this account.', 'no_customer_access');
        if(count($choices)===1){
            $selected=portal_access_select($pdo,$principal,$choices[0]['access']['access']['reference'],$choices[0]['access']['access']['generation'],$accessTransport);
            unset($_SESSION['desktop_remembered'],$_SESSION['desktop_remembered_notice']);
            return $selected;
        }
        if(!session_regenerate_id(true))throw new PortalAuthException('The customer session could not be rotated.');
        unset($_SESSION[PORTAL_SESSION_KEY],$_SESSION['desktop_companion_session'],$_SESSION['desktop_remembered'],$_SESSION['desktop_remembered_notice']);
        $_SESSION[PORTAL_CSRF_KEY]=bin2hex(random_bytes(32));
        $_SESSION[PORTAL_ACCESS_PENDING_KEY]=['principal'=>$principal,'destination'=>portal_safe_return_path($destination),'expires_at'=>$issuedAt+600];
        return [];
    }
    $slug = portal_identity_tenant_slug($identity->tenant);
    $binding = portal_active_binding_by_identity($pdo, $slug);
    if ($binding === null) {
        throw new PortalAuthenticationRejectedException('No active customer portal binding exists for this identity tenant.', 'no_binding');
    }

    $binding = portal_active_binding_recheck(
        $pdo,
        (int)$binding['id'],
        $slug,
        (int)$binding['tenant_id'],
        (int)$binding['client_id'],
    );
    if ($binding === null) {
        throw new PortalAuthenticationRejectedException('The customer portal binding changed during sign-in.', 'binding_changed');
    }

    portal_session_start();
    if (! session_regenerate_id(true)) {
        throw new PortalAuthException('The customer portal session could not be rotated.');
    }
    $issuedAt = $now ?? time();
    $lifetime = (int)portal_oidc_config()['session_lifetime_seconds'];
    $_SESSION[PORTAL_SESSION_KEY] = [
        'subject' => $identity->subject,
        'session_version' => $identity->sessionVersion,
        'identity_tenant_slug' => $slug,
        'role' => $identity->role,
        ...portal_requester_profile($identity),
        'theme' => $identity->theme,
        'preferences' => $identity->preferences,
        'binding_id' => (int)$binding['id'],
        'tenant_id' => (int)$binding['tenant_id'],
        'client_id' => (int)$binding['client_id'],
        'issued_at' => $issuedAt,
        'expires_at' => $issuedAt + $lifetime,
    ];
    $_SESSION[PORTAL_CSRF_KEY] = bin2hex(random_bytes(32));
    unset($_SESSION[PORTAL_ACCESS_PENDING_KEY],$_SESSION['desktop_remembered'],$_SESSION['desktop_remembered_notice']);
    return $_SESSION[PORTAL_SESSION_KEY];
}

/**
 * Only a Westy Companion session may hold an identity older than the 8 h web sign-in: this exact
 * PHP session must carry the approved Companion authority for its own pairing, and the identity
 * must equal that authority except for a lease that ends no later than the authority's fixed
 * deadline. The authority itself spans at most the web sign-in plus 30 days.
 */
function portal_desktop_identity_covered(array $identity): bool
{
    $proof = $_SESSION['desktop_renewal'] ?? null;
    if (! is_array($proof) || ($proof['version'] ?? null) !== 1 || ! is_array($proof['identity'] ?? null)
        || ! is_string($proof['session_hash'] ?? null) || session_id() === ''
        || ! hash_equals(hash('sha256', session_id()), $proof['session_hash'])
        || ! is_string($proof['pairing_id'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/D', $proof['pairing_id']) !== 1
        || $proof['pairing_id'] !== ($_SESSION['desktop_companion_session'] ?? null)) {
        return false;
    }
    $authority = $proof['identity'];
    return is_int($authority['issued_at'] ?? null) && is_int($authority['expires_at'] ?? null)
        && is_int($identity['expires_at'] ?? null)
        && $authority['expires_at'] - $authority['issued_at'] <= PORTAL_SESSION_MAX_SECONDS + PORTAL_DESKTOP_AUTHORITY_SECONDS
        && $identity['expires_at'] <= $authority['expires_at']
        && array_replace($identity, ['expires_at' => $authority['expires_at']]) === $authority;
}

/** @return array<string,mixed>|null */
function portal_local_identity(?int $now = null): ?array
{
    $identity = $_SESSION[PORTAL_SESSION_KEY] ?? null;
    if (! is_array($identity)) return null;
    $now ??= time();
    if (!portal_identity_shape_valid($identity, $now)
        || ($identity['expires_at'] - $identity['issued_at'] > PORTAL_SESSION_MAX_SECONDS
            && !portal_desktop_identity_covered($identity))) return null;
    return $identity;
}

/** Shape only. The caller must also prove the permitted lifetime and current access. */
function portal_identity_shape_valid(array $identity, int $now): bool
{
    $stringKeys = [
        'subject', 'session_version', 'identity_tenant_slug', 'role', 'display_name',
    ];
    foreach ($stringKeys as $key) {
        if (! is_string($identity[$key] ?? null) || $identity[$key] === '') return false;
    }
    foreach (['binding_id', 'tenant_id', 'client_id', 'issued_at', 'expires_at'] as $key) {
        if (! is_int($identity[$key] ?? null) || $identity[$key] < 1) return false;
    }
    $membership=array_key_exists('customer_access',$identity);
    if ((!$membership && !portal_role_allowed($identity['role']))
        || ($membership && (!array_key_exists($identity['role'],EightWest\Id\KNOWN_ROLES) || !portal_access_shape($identity['customer_access'],$identity)))
        || strlen($identity['display_name']) > 190
        || preg_match('/[\x00-\x1f\x7f]/', $identity['display_name']) === 1
        || ! EightWest\Id\valid_revocation_subject($identity['subject'])
        || ! EightWest\Id\valid_session_version($identity['session_version'])
        || $identity['issued_at'] > $now + 120
        || $identity['expires_at'] <= $now
        || $identity['expires_at'] <= $identity['issued_at']) {
        return false;
    }
    try {
        if ($membership ? preg_match('/\A[a-z0-9][a-z0-9-]{0,62}\z/D',$identity['identity_tenant_slug'])!==1
            : portal_identity_tenant_slug($identity['identity_tenant_slug']) !== $identity['identity_tenant_slug']) {
            return false;
        }
    } catch (PortalDataValidationException) {
        return false;
    }
    return true;
}

/** Saved provider staff sessions require a direct answer, without the customer list fallback. */
function portal_session_binding(PDO $pdo,array $identity,?callable $transport=null,?string &$accessState=null):?array
{
    if(!array_key_exists('desktop_remembered',$_SESSION)||!isset($identity['customer_access']))
        return portal_identity_binding($pdo,$identity,$transport);
    require_once __DIR__.'/portal_desktop_remembered.php';
    if(!portal_desktop_remembered_staff_enabled())return null;
    $accessState=portal_access_explicit_state($identity,$transport);
    if($accessState==='unknown')throw new PortalIdentityUnavailableException('Customer access validation is temporarily unavailable.');
    return $accessState==='current'?portal_access_selected_binding($pdo,$identity):null;
}

/**
 * @param callable(string,string):bool|null $revocationCheck
 * @return array{identity:array<string,mixed>,binding:array<string,mixed>}|null
 */
function portal_authenticated_context(
    PDO $pdo,
    ?callable $revocationCheck = null,
    ?int $now = null,
    ?callable $accessTransport = null,
    ?string &$accessState = null,
): ?array {
    portal_session_start();
    $identity = portal_local_identity($now);
    if ($identity === null) {
        portal_destroy_session();
        return null;
    }

    try {
        $revoked = $revocationCheck !== null
            ? $revocationCheck($identity['subject'], $identity['session_version'])
            : portal_oidc_client()->isRevoked($identity['subject'], $identity['session_version']);
    } catch (RevocationUnavailableException $error) {
        throw new PortalIdentityUnavailableException(
            'Identity validation is temporarily unavailable. Try again shortly.',
            0,
            $error,
        );
    } catch (EightWestIdException $error) {
        throw new PortalIdentityUnavailableException(
            'Identity validation is temporarily unavailable. Try again shortly.',
            0,
            $error,
        );
    }

    if ($revoked) {
        portal_destroy_session();
        return null;
    }
    $binding = portal_session_binding($pdo,$identity,$accessTransport,$accessState);
    if ($binding === null) {
        portal_destroy_session();
        return null;
    }
    if (array_key_exists('desktop_remembered', $_SESSION)) {
        require_once __DIR__.'/portal_desktop_remembered.php';
        if (!portal_desktop_remembered_session_live($pdo)) {
            portal_destroy_session();
            return null;
        }
    }
    // Clear only after the destination accepts BOTH revocation and binding.
    // A freshly rejected session instead keeps the guard and renders a retry.
    if (isset($_COOKIE[PORTAL_LOGIN_GUARD_COOKIE])) {
        setcookie(PORTAL_LOGIN_GUARD_COOKIE, '', portal_login_guard_options(time() - 42000));
        unset($_COOKIE[PORTAL_LOGIN_GUARD_COOKIE]);
    }
    return ['identity' => $identity, 'binding' => $binding];
}

/** Reopen the original session read-only after SSE headers, without holding its lock.
 * Strict mode plus the original ID check detects local logout/destruction. The
 * ordinary fail-closed issuer and active-binding checks still run before output.
 */
function portal_stream_authenticated_context(PDO $pdo,string $originalSession): ?array
{
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if(session_id()!==$originalSession)return null;
    if(!headers_sent()){ini_set('session.use_cookies','0');session_cache_limiter('');}
    if(ini_get('session.use_cookies')||session_cache_limiter()!=='')return null;
    // read_and_close is handled directly by PHP. Passing INI options here tries
    // to set them again after headers and emits warnings on supported PHP builds.
    if(!session_start(['read_and_close'=>true]))return null;
    if(session_id()!==$originalSession)return null;
    $identity=portal_local_identity();
    if($identity===null)return null;
    try {
        if(portal_oidc_client()->isRevoked($identity['subject'],$identity['session_version']))return null;
    }catch(EightWestIdException $e){throw new PortalIdentityUnavailableException('Identity validation unavailable.',0,$e);}
    $binding=portal_session_binding($pdo,$identity);
    if($binding!==null&&array_key_exists('desktop_remembered',$_SESSION)){
        require_once __DIR__.'/portal_desktop_remembered.php';
        if(!portal_desktop_remembered_session_live($pdo)){
            // read_and_close released the lock. Never destroy a replacement session.
            $marker=$_SESSION['desktop_remembered'];
            if(session_start()){
                if(session_id()===$originalSession&&($_SESSION['desktop_remembered']??null)===$marker)portal_destroy_session();
                else session_write_close();
            }
            return null;
        }
    }
    return $binding===null?null:['identity'=>$identity,'binding'=>$binding];
}

function portal_csrf_token(): string
{
    portal_session_start();
    $token = $_SESSION[PORTAL_CSRF_KEY] ?? '';
    if (! is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
        $token = bin2hex(random_bytes(32));
        $_SESSION[PORTAL_CSRF_KEY] = $token;
    }
    return $token;
}

function portal_csrf_valid(mixed $sent): bool
{
    $expected = $_SESSION[PORTAL_CSRF_KEY] ?? '';
    return is_string($sent)
        && is_string($expected)
        && $expected !== ''
        && hash_equals($expected, $sent);
}

function portal_action_purpose(string $purpose): string
{
    if (preg_match('/\A[a-z][a-z0-9:_-]{0,95}\z/D', $purpose) !== 1) {
        throw new PortalAuthException('The portal action purpose is invalid.');
    }
    return $purpose;
}

/**
 * Issue a short-lived, one-use action nonce in addition to the session CSRF
 * token. Keeping a small set per purpose lets two legitimate browser tabs
 * coexist while still making reload/replay unable to duplicate a mutation.
 */
function portal_action_nonce(string $purpose, ?int $now = null): string
{
    portal_session_start();
    $purpose = portal_action_purpose($purpose);
    $now ??= time();
    $all = $_SESSION[PORTAL_ACTION_NONCES_KEY] ?? [];
    if (! is_array($all)) $all = [];
    $tokens = is_array($all[$purpose] ?? null) ? $all[$purpose] : [];
    foreach ($tokens as $candidate => $issuedAt) {
        if (! is_string($candidate)
            || preg_match('/\A[a-f0-9]{64}\z/D', $candidate) !== 1
            || ! is_int($issuedAt)
            || $issuedAt < $now - PORTAL_ACTION_NONCE_MAX_AGE_SECONDS
            || $issuedAt > $now + 120) {
            unset($tokens[$candidate]);
        }
    }
    while (count($tokens) >= PORTAL_ACTION_NONCE_MAX_PER_PURPOSE) {
        array_shift($tokens);
    }
    $token = bin2hex(random_bytes(32));
    $tokens[$token] = $now;
    $all[$purpose] = $tokens;
    $_SESSION[PORTAL_ACTION_NONCES_KEY] = $all;
    return $token;
}

function portal_action_nonce_consume(string $purpose, mixed $sent, ?int $now = null): bool
{
    portal_session_start();
    $purpose = portal_action_purpose($purpose);
    $now ??= time();
    if (! is_string($sent) || preg_match('/\A[a-f0-9]{64}\z/D', $sent) !== 1) {
        return false;
    }
    $all = $_SESSION[PORTAL_ACTION_NONCES_KEY] ?? [];
    if (! is_array($all)) $all = [];
    $tokens = is_array($all[$purpose] ?? null) ? $all[$purpose] : [];
    $matched = null;
    foreach ($tokens as $candidate => $issuedAt) {
        if (is_string($candidate) && hash_equals($candidate, $sent)) {
            $matched = $candidate;
            break;
        }
    }
    if ($matched === null) return false;
    $issuedAt = $tokens[$matched] ?? null;
    unset($tokens[$matched]);
    $all[$purpose] = $tokens;
    $_SESSION[PORTAL_ACTION_NONCES_KEY] = $all;
    return is_int($issuedAt)
        && $issuedAt >= $now - PORTAL_ACTION_NONCE_MAX_AGE_SECONDS
        && $issuedAt <= $now + 120;
}

function portal_destroy_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) return;
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => '/portal',
            'domain' => '',
            'secure' => (bool)$params['secure'],
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    session_destroy();
}

function portal_central_logout_url(): string
{
    return portal_configured_issuer() . '/logout.php';
}

/** A callback with no state, or not the state this browser's own sign-in is waiting for, did not come from that sign-in. */
function portal_callback_is_foreign(Throwable $error): bool
{
    return $error instanceof EightWestIdPolicyException && $error->reason() === 'state_mismatch';
}

/**
 * Whether the portal session this request's cookie names is still signed in: a live identity, or a sign-in still
 * choosing its customer. Read without keeping a session of its own: no cookie is sent and no session data is saved,
 * whatever the cookie holds. For a page that must never set a cookie.
 */
function portal_peek_signed_in(): bool
{
    $id = $_COOKIE[PORTAL_SESSION_NAME] ?? null;
    if (! is_string($id) || preg_match('/\A[A-Za-z0-9,-]{22,256}\z/D', $id) !== 1
        || session_status() !== PHP_SESSION_NONE || headers_sent()) {
        return false;
    }
    ini_set('session.use_cookies', '0');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    session_name(PORTAL_SESSION_NAME);
    session_id($id);
    if (! session_start(['read_and_close' => true, 'cache_limiter' => ''])) return false;
    $pending = $_SESSION[PORTAL_ACCESS_PENDING_KEY] ?? null;
    $signedIn = portal_local_identity() !== null
        || (is_array($pending) && is_int($pending['expires_at'] ?? null) && $pending['expires_at'] > time());
    $_SESSION = [];
    return $signedIn;
}

function portal_callback_failure_reason(Throwable $error): string
{
    if ($error instanceof EightWestIdPolicyException) return $error->reason();
    if ($error instanceof PortalAuthenticationRejectedException) {
        return preg_match('/\A[a-z_]{1,40}\z/', $error->reason) === 1 ? $error->reason : 'local_policy_rejected';
    }
    if ($error instanceof EightWestIdException) return 'oidc_protocol_rejected';
    if ($error instanceof PortalDataException) return 'binding_rejected';
    return 'unexpected_callback_failure';
}
