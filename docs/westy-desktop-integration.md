# Westy desktop integration candidate

**October 7 correction:** the previous paired backend release installed this
integration at `8a4d78a3ade58ce308862a7666421e8c7a57a568`. The owner installed
private Full 1.26.7 and reported connection, control and presentation failures.
The renewal and receipt correction that followed was deployed on October 7; laptop acceptance is separate. The October 4 candidate status below records the
earlier source checkpoint; it is not current production status.

The combined source has passed its portal, device, desktop and AI checks. It is
not deployed or accepted on a Windows endpoint. It includes the Milepost desktop
service, ordinary-user companion, portal shell integration and selected-provider
adapter.

## Customer flow

Open Westy from the Windows tray and choose Connect Westy. Its embedded portal
opens the existing 8 West ID sign-in in the system browser. Explicitly approving
the connection permits a one-use server-side identity handoff to that exact
embedded browser session. Passwords, OIDC tokens, provider credentials, agent
credentials, and browser cookies are never copied into the native executor.

### Staying signed in on Windows

For a direct customer account, **Keep Westy signed in on this computer**
starts checked when the desktop service confirms a Windows seat. Uncheck this
if you share this Windows login. Anyone who can use that account on that computer can
use the saved sign-in. Macs and older services without a seat keep the ordinary handoff.

For provider staff with explicit access, the box starts **unchecked**. Check
it only on your own computer, never on a client's. Review the computer and
client shown before choosing Connect. The saved sign-in covers only that
client and Windows account on that computer. Changing clients requires the
browser. Automatic access keeps the web deadline and cannot be saved.
If the client, access reference, generation or seat changes during approval,
the original choice to save does not carry over.

By default, browser approval starts a 30-day sign-in. When Westy starts or reconnects and
successfully restores the saved sign-in, the new deadline is 30 days from
that restore, up to 180 days from the original approval. Direct customer
deadlines move only when that adds at least one day. Provider staff deadlines
follow each successful restore. At the deadline, sign in again.
A window that stays open continuously keeps its own deadline.

Only the Companion that proves the
pairing receives the persistent, host-only, HttpOnly, SameSite=Strict cookie
scoped to `/portal/` for desktop sign-in and sign-out. Its Secure setting follows the portal session.
The saved sign-in record stores hashes of the random token and seat. The handoff
row holds the seat value until the window takes the approval or the five-minute
handoff expires and cleanup removes it. The service derives
the seat from the tenant, customer, agent, installation identifier and Windows
account. Only the service's preview and bind replies supply it. Neither the seat
nor the token is exposed to page scripts.

Each restore requires the cookie, a fresh pending handoff in the same session,
its fragment proof and CSRF token, current identity and binding checks, and
matching seats at both preview and bind. The session and CSRF token change on
success. The lease lasts at most 30 minutes and never extends the current
pairing's deadline. Westy checks for up to 15 minutes, retrying temporary failures every
15 seconds and the hourly limit every 60 seconds. After 20 seconds, choose
**Sign in with your browser instead** to switch to browser approval. If the
script does not run, the browser button appears after 30 seconds. An unrecognized
service refusal, including a service authentication error, preserves the record.

For provider staff, Westy checks explicit access before preview and again
after binding, before completing sign-in. An account revocation, a change to
the selected access or a confirmed withdrawal ends the saved sign-in at
restore. If a provider's service is suspended, saved sign-ins for its staff
end at the next restore and staff must sign in again when service resumes.
A timeout, an unavailable identity service or a malformed reply
preserves the record without granting access. If the final check fails,
Westy discards the new session and tries to disconnect the pairing. Open
windows recheck identity and explicit access on each request.

The chat identifies the restored account. **Sign out of this computer** ends
that saved sign-in and clears the cookie, including after the session expires.
Each new Companion approval ends the saved sign-in presented by that window.
Checking the box saves a new sign-in when available. Browser sign-out is independent.
If the saved sign-out cannot be confirmed, the heading is **Sign-out not confirmed**
and the message reads “We couldn’t confirm that you’re signed out of Westy on this computer. Contact support before anyone else uses this computer.”
Windows session numbers can use separate profiles, so a new profile can
require another approval. Up to three records for one person can share a seat.
Saving another person's sign-in on the seat replaces the previous person's
records. A mismatched seat ends the record and produces a warning. Reinstalling
the agent can cause this if its identifier changes.

Under **Account**, **Where Westy is signed in** lists your active saved sign-ins
for the selected client. Direct customers can still open the list when
saving is off. Provider staff see the link while staff saving is enabled.
Their list shows only their own provider staff sign-ins for this client,
plus a count for other clients of the same provider. Switch clients in the
browser to see those computers.
Westy stays signed in on these computers. Sign out any you don't use or don't recognize.
Macs, and computers where you didn't choose to stay signed in, aren't listed.
If you don't recognize a computer, also change your password in My settings.

Choose **Sign out** beside a computer. **This computer** uses the usual sign-out
form. If the saved sign-in already ended, the page says “That computer is already signed out.”
If Westy cannot confirm that the connection ended, the page says
“Westy is signed out on {name}. If it's open there now, the chat closes right away and its connection to the computer ends within 30 minutes.”

Write the request in the portal or companion chat. After the response completes,
Computer control can continue that same request on a connected computer. Choose
the computer and allowed HTTPS website origins, then approve a target window in
the native consent dialog. Progress remains in the originating conversation.
Stop in the portal, local Stop, Ctrl+Alt+F12, or ordinary human input ends control.
Passwords, MFA, UAC and elevated applications require the person.

## Integration interfaces

* Include `app/lib/portal_desktop_controls.php` in the existing portal shell and
  render `portal_desktop_controls()` outside the chat composer form.
* Emit `westy-conversation` with the current conversation and latest completed
  original operation. The controls pin that operation when starting a task.
* The controls emit `westy-desktop-resume` once after local consent. The existing
  stream renderer posts `action=desktop_resume`, `operation`, and `conversation`
  to `/portal/westy.php` with the portal CSRF header. It must not submit a new
  message, model, tenant, native task, or automatically retry an interrupted call.
* Use `portal_desktop_context($pdo,$context,$conversation,$operation)` for resume
  and Stop. The lookup requires the private actor scope, current portal-session
  hash, origin, conversation, and original operation; ambiguous matches return
  no desktop authority. Browser fields never select native task identity.
* Expose `portal_westy_desktop_definitions()` only after the selected provider's
  catalog confirms typed function calls with image input. Dispatch through
  `portal_westy_desktop_dispatch()`. Its `public_result` can be logged; its
  `private_observation` and `image_png` are transient provider input and must not
  be persisted, emitted to the browser, or given to a generic tool logger.
* The AI worker owns original-prompt loading, one paid continuation per native
  task, usage reconciliation, stream rendering, and exact original-operation
  Stop. Desktop execution receipts do not prove completion of the user's goal.

## Configuration and migrations

Protected migration integration and canonical schema updates are reviewed and
included in the combined source; production application remains gated by the
documented recovery procedure. The additive migration is
`app/db/migrations/desktop_portal_sessions_v1.sql`; it creates only
`portal_desktop_handoffs` and `portal_desktop_bindings`. Do not silently apply it
on request startup or use a production database for the test fixture.

The server-only `desktop_companion` configuration requires `endpoint` equal to
`https://support.8westit.com/api/svc/desktop_sessions.php` and an independently
provisioned 64-character hexadecimal `service_secret` shared with that dedicated
Milepost service. Provision credentials through the existing protected procedure;
never put values in source, browser JavaScript, native configuration or logs.
This contract cannot reuse generic service authorization.

Westy's saved sign-ins do not depend on any secret. `desktop_companion.service_secret` is a different secret, shared with Safeharbor. Changing it (both servers together) ends no saved sign-in: Westy windows opened in the previous 30 minutes need one Reconnect, and no warning is logged.

Release the service's seat support first. Apply
`app/db/migrations/043_portal_desktop_remembered.sql` through the established
migration procedure. The application account needs SELECT, INSERT, UPDATE and
DELETE on `portal_desktop_remembered`. The feature defaults on with the table
present. Set `portal.desktop_remember_enabled` to `false` to disable saving
and restoring sign-ins. This also signs out every session using a saved sign-in
on its next request, including sessions just approved with the box checked.
The switch leaves saved records intact. Turning it back on before they expire
makes them usable again if the cookie, seat and access checks still pass.

Provider staff use the same table and need no further migration.
`portal.desktop_remember_staff_enabled` defaults to `true`. If set, only
boolean `true` enables it, and the main switch must also be on. Turning it
off stops staff saves and restores and closes saved staff sessions on the
next request. Records remain until expiry. Configure two-step sign-in for
provider staff in the identity service.

`portal.desktop_remember_staff_idle_days` defaults to 30 (range 1–30).
`portal.desktop_remember_staff_max_days` defaults to 180 (range 1–180).
These limits apply only to saved staff sign-ins. Non-integer settings use
the defaults, and integers are clamped to those ranges. The earlier deadline applies, measured
from the last successful restore or approval for idle time and from the
original approval for the maximum. Shorter limits apply to existing staff
records on restore, at the next request in an open window and during cleanup.
Direct customer limits stay unchanged.

Renewal defaults on. Set `portal.desktop_remember_renew_enabled` to `false`
to keep each saved deadline in place without signing anyone out. Restores
still work until that deadline, subject to any shortened staff limits.
The direct customer checkbox then reads **Keep Westy signed
in on this computer for 30 days**.

To end one person's saved sign-in, ask them to choose **Sign out of this computer**
in the Westy window, or remove their portal access. Westy ends the record the
next time it checks that access during restore. A new browser-approved sign-in
in the same Westy window also ends the saved sign-in that window presents.

Missing storage or a missing seat leaves ordinary
sign-in available. Rolling the application back leaves the additive table in
place and older code ignores the cookie.

The minute cleanup ends up to 100 expired records and deletes up to 100
records ended more than 90 days ago, even while the switch is off. Ending a
record immediately clears its token hash and identity JSON. The remaining
audit fields include the subject, device label, times, use count and reason.
The `westy_remembered` journal events contain the event, reason, record
number, client number and an optional warning level. The counter allows 12 attempts per hour starting
with the first counted attempt. A temporary response (`later`) does not count.
Reaching the limit leaves browser approval
available and preserves the saved record.

Run `app/cron/desktop_sessions_prune.php` every minute as the application user to
erase expired handoff identities and private session bindings. Handoffs expire
after five minutes by default. For a pending handoff with valid proof and an
active saved sign-in, each retryable response keeps at least five minutes
available, capped at 25 minutes from creation. Consumed identity JSON is erased immediately. The native web
session is rotated before use and passes the current revocation and customer
binding checks. A valid cached login alone cannot bypass those checks.

The deployment-owned wrapper in Milepost's
[cleanup runbook](https://github.com/Seckcey/8westit_webapp/blob/main/docs/WESTY_DESKTOP_CLEANUP_OPERATIONS.md)
runs this command as `www-data` with an independent one-minute systemd timer.
It continues when Milepost's transient mount fails. Direct cron execution alone
does not supply the required readiness receipt. Both apps read the same fixed
`/run/8west-desktop-cleanup` location on the shared host and require both jobs to
have two consecutive successful completions, with receipts no older than 90
seconds from this boot. Missing, stale, malformed, incomplete, failed or
full-batch cleanup returns `cleanup_unavailable` before new desktop requests can
reach the transport. Stop/state/result and the proposed connection-only renewal
retain normal authorization and transport checks but bypass this health gate.
Renewal requires the original approved handoff provenance and fresh native
presence; it grants no new task or repair authority. Ordinary chat, human
takeover/write holds,
session lifetimes and tenant boundaries are unchanged. Recovery requires real
successful cleanup; there is no manual health override or new external alerting.
The wrapper/units and matching application readers require the separately
authorized backend release; these source changes do not install or enable them.

## Verification and remaining gates

`app/tests/desktop_return_path_test.php` exercises the narrow OIDC return path.
`app/tests/desktop_handoff_mysql_test.php` uses the real portal authentication,
revocation cache and private binding helpers against a disposable MySQL schema.
It refuses to run unless `MILEPOST_TEST_DB_NAME` is a `milepost_*test*` name and
`MILEPOST_TEST_DB_ALLOW_DROP=YES`; all identities and feed entries are synthetic.
The established `app/tests/portal_login_test.php` remains part of the regression
checks. Container execution belongs on the isolated Coastline test host.

`portal_desktop_context` ambiguity is an explicit `desktop_unavailable` error: Stop
must never report success after choosing no task from multiple exact matches.
The private screenshot's width/height are its original physical window pixels;
provider resizing must map coordinates back to that source size.

`app/tests/desktop_migration_mysql_test.php` exercises the protected migration,
original backup/intent/receipt checks, partial/drift/replay refusal, selected
database identity and the full canonical fresh schema. See the desktop section
of `deploy/README.md` for the release and restricted cleanup grants.

Combined AI/device/desktop source checks have passed at the exact integrated
candidate documented above. Remaining acceptance includes genuine
browser-to-companion sign-in, normal approval delay,
selected Windows app and browser behavior, session lock/multiuser/UAC, signed
installer upgrade/repair/rollback/uninstall/reboot, and a production mount and
rollback plan. No live install, migration, paid call, or endpoint control is
authorized by this document.
