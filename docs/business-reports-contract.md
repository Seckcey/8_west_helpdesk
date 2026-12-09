# Safeharbor business-report contract

**Current status, rechecked 2026-09-05 UTC:** the Lifestyle v3 managed schedule
is active for Wednesday 9 AM Pacific. The guarded five-minute runner is
installed, and generation/delivery are enabled with exact Lifestyle allowlists
and `canary_only=true`. Archive 4 has recorded inbox confirmation; recurring
archive 5 was generated September 2 at `16:00:02Z` and submitted to Graph at
`16:00:03Z`. Inbox receipt for archive 5 is not independently verified. Earlier
canary schedules and terminal attempts stay closed. See
[current status](where-things-stand.md) and
[customer journey operations](customer-journey-operations.md).

## Historical pre-aggregate checkpoint

The following dated evidence predates the completed aggregate release.
Statements that definitions v2/v3 are source-only, the dedicated sender canary
is unfinished, or no scheduler is installed are historical and are superseded
by the current status above. They are not instructions to disable the active
Lifestyle schedule or repeat a sent report.

Status: Phase 6's base and tenant-scoped 8 West IT evidence remain live through
the earlier releases described below. The client-scoped lane is now also live
through Safeharbor PR #68 / exact merge
`7bf63edb9bc0583cf865124b45f002d0717dcab9`; exact-main Validate run
`33226867525` passed before that commit was deployed. Migration 019 was applied
and replayed from exact Git bytes whose SHA-256 is
`5dceec1c10a8e79515da9a3296e5ce0388fcc1e5e2206759e7ac1cadf77efbfe`.
Production has all three migration-019 tables, twelve protected permanent
guards, and zero temporary swap guards. The root-only rollback record is
`/srv/8west/backups/safeharbor/20260829T015329Z-pre-client-report-contact-019`;
its release-receipt SHA-256 is
`a044d06c949c473f1fec13fe76b0fd27d4c37486dd2c365de874d83932923a97`
and its final evidence-manifest SHA-256 is
`24a07bcb4ea347eb65831348df1ac309e7c662d61cf717c27b5729ba5b6b4f6f`.

The controlled 8 West Lifestyle customer lane binds Safeharbor client 14 to
the exact 8 West ID tenant key and has one immutable client-contact snapshot.
The contact lookup endpoints were turned back off after preparation. The only
recipient value recorded here is its SHA-256 digest,
`4f57f85e0af372af6b3b09bf48be8961a23fa0fc371f36a9b2d3a54ee4998ef8`.
Three controlled Lifestyle canaries now exist, and the latest version of each
schedule is disabled. Archive 1, for key
`8west-lifestyle-weekly-canary-v1`, has SHA-256
`93bbdab3ac0d42e1da95fa93f8c393123749d7d1548f4a2afa62e95317a8b0ce`.
Its attempt ended terminal `uncertain` with outcome `graph_not_trustworthy`
and no provider HTTP status. Archive 2, for key
`8west-lifestyle-weekly-canary-v2`, has SHA-256
`10ed1d4cca108204705cdd9584d9a5bc824c1dbfcfbcfab26fceb2a6cb8562ae`.
Its attempt ended terminal `uncertain` after Microsoft Graph returned HTTP 404
with outcome `graph_send_rejected`. Neither uncertain attempt may be retried.

Archive 3, for key `8west-lifestyle-weekly-canary-v3`, has SHA-256
`d404de18f59d1546f77fd38ec0ff5071b3194124184f8c903c3d8f989381a909`.
Its one attempt returned Microsoft Graph HTTP 202 with outcome
`graph_accepted` and is recorded as `submitted`. Frankie separately confirmed
the report reached the recipient inbox on 2026-08-29. The received content was
for 8 West Lifestyle, covered `2026-08-17T07:00:00Z` through
`2026-08-24T07:00:00Z` (end exclusive), and was generated at
`2026-08-29T03:27:01Z`. That closes recipient confirmation for archive 3; it
does not authorize another send, reopen the disabled schedule, or prove which
mailbox submitted it.

Those archive-3 timestamps were not stale. In Pacific Time they mean Monday,
August 17 through Sunday, August 23, and the report was prepared Friday,
August 28 at 8:27 PM. That was the last fully completed Monday-through-Sunday
week at generation time. Definition v1's database-style UTC-only heading made
the correct window look old and unclear.

The dedicated `reports@8westit.com` mailbox now exists and has no human
members. Human membership is not required for Safeharbor's app-only Microsoft
Graph submission, but this new sender still needs its own controlled canary:
archive 3 receipt does not by itself prove that `reports@8westit.com` was the
sender. Report generation and delivery remain off, `canary_only` remains true,
and no cron or systemd report scheduler is installed. The reviewed scheduler
bundle described below is source-only and default-off.

Definition versions 2 and 3 are source-only. Version 2 adds a reviewed,
distinct contract for append-only approved-time adjustments; it has not been
published, scheduled, generated, delivered, merged, migrated, configured, or
deployed in production. Version 3 keeps those correction-aware facts and adds
a distinct plain-language presentation contract. It also has not been
published, scheduled, generated, delivered, merged, migrated, configured, or
deployed in production. Existing definition-v1 rows, schedules, archives, and
delivery evidence remain immutable.

Root-only Lifestyle canary evidence is at
`/srv/8west/backups/safeharbor/20260829T020451Z-pre-lifestyle-report-canary`.
The canary receipt SHA-256 is
`86fd9852e7defbe1b809895a6bc2529e9fae9f9acea3f1b274b347fa4b524492`.

## Ownership and boundary

Safeharbor owns report definitions, schedule versions, metric computation,
immutable report archives, delivery leases, and delivery-attempt evidence.
Milepost is not queried. 8 West ID owns the tenant's current weekly-report
admin contact and exposes one private, read-only, versioned snapshot to
Safeharbor during explicit operator onboarding. Safeharbor owns the pinned
address and contact-version evidence used by its schedule. A customer schedule
prepared through the new-customer lane uses an explicit
`milepost-customer:<uuid>` mapping to an ID tenant key. Safeharbor derives that
key from its exact active Milepost customer binding; the historical
`safeharbor-client:<id>` lane is refresh-only legacy compatibility: it requires
an existing client-scoped schedule history and cannot create a new logical
schedule.
Names, domains, local database ids, and email addresses are never new-customer
mapping inputs. Coastmark is not queried and no report action creates, changes,
approves, posts, sends, or pays an invoice.

The ID lookup is not part of cron, generation, or delivery. Only four explicit
operator commands load the client: no-write `plan-customer-from-id`,
`prepare-from-id`, historical `prepare-client-from-id`, and new-customer
`prepare-customer-from-id`. The client sends an exact
HMAC-authenticated POST to
`https://id.8westit.com/api/svc/report-contact.php`, refuses redirects and
alternate hosts/paths/ports, bounds the response, verifies the response HMAC,
and checks the request nonce, stable `ewid-t<id>` tenant key, exact tenant slug,
contact version, normalized address, and UTC generation time. Secrets, raw
response bodies, and addresses are never logged or printed by the CLI.

`prepare-client-from-id` first proves the active owner/admin, provider tenant,
exact client, and report-definition reach in Safeharbor. It then resolves only
the exact protected `safeharbor-client:<id> -> ewid-t<id>` entry. The returned
ID tenant slug is authenticated output; Safeharbor does not guess it from its
local tenant or client.

`plan-customer-from-id` proves the active owner/admin, exact report target,
active permanent Milepost customer UUID, protected customer-to-ID mapping,
authenticated current contact, existing immutable contact scope/history, and
next disabled schedule version using database reads only. It prints the
customer and recipient SHA-256 digests, never either raw address or report
body. It performs no Graph request and cannot create a definition, binding,
contact snapshot, schedule, archive, delivery, or attempt. Because planning
deliberately takes no write lock, `prepare-customer-from-id` must still lock
and recheck every fact before committing immutable evidence.

`prepare-customer-from-id` performs the same target proof, then requires one
exact active `suite_customer_sync_bindings` row for that provider tenant and
client. It derives `milepost-customer:<uuid>` from that row and resolves only
the corresponding protected mapping to `ewid-t<id>`. An inactive, missing,
malformed, cross-tenant, or unconfigured customer is refused before any ID
request. This is the required lane for new MSP customer onboarding because the
Milepost UUID survives Safeharbor database replacement while a local client id
does not. Milepost customer `4ebaeefa-b101-47f8-ac76-e49ab309d272` is the
reserved 8 West IT master record and is refused in this customer lane; the MSP's
own weekly report continues through tenant-scoped `prepare-from-id`. After the
network lookup, schedule preparation locks and rechecks the same active UUID in
its database transaction with shared read locks in the same tenant-then-binding
order as customer sync. An inactivation cannot race a newly pinned contact,
opposite lock order cannot deadlock the two workflows, and report preparation
receives no update authority over Milepost-owned context.

The operator command resolves the active UUID once, passes that exact value to
the ID contact client, and passes the same value into the transaction recheck;
the contact client never performs a second binding lookup. After preparation,
an inactive Milepost binding does not change the immutable customer identity,
contact evidence, or Safeharbor schedule status. It never automatically disables
an existing report schedule. Safeharbor owns that operational switch: a human
owner/admin must inspect the workflow and append an explicit disabled schedule
version when appropriate.

Migration 017 adds a one-to-one immutable Safeharbor tenant → 8 West ID tenant
binding and append-only contact snapshots. The disabled schedule and its
snapshot are committed in one transaction. A repeat of the same current
contact version and exact schedule is a no-op; a version rollback, binding
change, or same-version/different-address response conflicts. The old manual
`prepare --recipient-email=...` command remains for compatibility, but new MSP
tenant onboarding uses `prepare-from-id`; customer onboarding uses
`prepare-customer-from-id`. Existing local-id schedules retain their immutable
historical evidence and do not migrate implicitly; the legacy local-id command
technically refuses a new schedule history. Once a client has a Milepost
managed-customer binding, neither the manual nor tenant-contact lane can create
a new non-master schedule for it; only the stable-customer command can. The
reserved 8 West IT master record remains on the tenant-contact lane.

Migration 019 adds separate client-binding and client-contact-snapshot tables
plus one immutable `(tenant_id, schedule_key)` contact-scope registry. The
registry is pinned as `MANUAL`, `TENANT`, or `CLIENT` before schedule version
1 and every enable, disable, and reconfiguration version inherits it. Migration
backfills existing histories and refuses missing, orphaned, or mixed scope. It
also refuses a latest active tenant- or client-scoped schedule unless its
recipient matches the newest evidence-bearing version; client scope must match
the evidence client too. Future activation is enforced by both the application
and database trigger, and active/due runtime reads fail closed on any mismatch.
The client binding is immutable and one-to-one; symmetric locking guards stop
an ID tenant key from being claimed in both tenant and client lanes, including
concurrent reverse-order inserts. The disabled schedule and client snapshot
commit atomically. Exact replay is a no-op; a client or ID-tenant rebind,
contact-scope change, contact-version rollback, or same-version/different-
address response conflicts. Migration 017's tables, rows, commands, and
internal 8 West IT canary remain unchanged; migration 019 strengthens the
shared tenant-binding and tenant-snapshot insert guards without converting it.

The weekly report contains aggregate operational facts only. It does not read
or render ticket subjects, message bodies, contacts, attachments, technician
notes, review notes, rates, taxes, cents, invoice state, endpoint controls, or
AI output.

## Definition version 1

`weekly-client-service-summary` is an immutable report definition. A schedule
pins one exact definition version and one Safeharbor tenant/client pair. A
logical schedule key can never be reassigned to another client or definition,
or moved to another reporting timezone; use a new key instead.

The window is a local-calendar Monday 00:00 through the following Monday
00:00, converted to UTC and stored start-inclusive/end-exclusive. The runner
generates the oldest missing due period for each active schedule, one period
per invocation, so an outage does not silently skip a week. A later active
version uses its creation time as the due-time catch-up floor: periods whose
scheduled delivery time already passed while the schedule was disabled are not
backfilled. Enabling before a period's scheduled due time may still generate
that previous complete Monday-Sunday window when it becomes due.

Version 1 reports:

- tickets opened and resolved in the window, excluding merged source stubs;
- first technician response for tickets opened in the window, decided only
  from messages at or before `generated_at` and excluding both sides of merged
  histories;
- first-response service-goal attainment from each ticket's immutable
  `service_goal_target_id`/`sla_due_at` snapshot, with the versioned eligible
  denominator, undecided count, and legacy-unversioned exclusions explicit;
- approved, billable technician minutes worked in the window and reviewed by
  `generated_at`, classified as operational approval evidence rather than a
  statement of export or invoice status; and
- CSAT surveys created in the window, with only responses received by
  `generated_at` included in response count and average. A response keeps
  its first answer time; a customer may change its score for 7 days after
  that, and a report uses the score held when it is generated.

Definition v1 predates append-only approved-time adjustments and must not
silently change its meaning. New generation therefore fails closed when the
tenant/client window contains an adjustment created by `generated_at` for an
otherwise applicable approved entry. Tenant, client, period, review-time, and
generated-time cutoffs are all exact. Existing archives remain byte-frozen.
A copied v1 contract stored under a later definition ordinal is unsupported
and is refused during both schedule preparation and active reads. Definition v2
below supplies distinct reviewed bytes; only a schedule pinned to that exact v2
row may count effective adjusted facts.

Persisted generation locks the exact tenant row before any schedule row or
metric read. Adjustment creation uses that same tenant-first serialization
point. If an adjustment wins, definition v1 waits, sees it, and refuses the
archive; if generation wins, the adjustment waits until the immutable archive
commits. Only after obtaining that lock does persisted generation read the
database UTC clock and establish `generated_at`. A supplied integration-test
clock may move that cutoff forward for deterministic future windows, never
backward before the lock. The no-write dry run intentionally takes no such
lock: it is a best-effort read-only preview and is not proof of what a later
archive will contain while operators are changing approved time.

Every query binds the exact Safeharbor tenant and client. Metrics JSON is
encoded once, stored as exact `LONGTEXT` bytes under `JSON_VALID`, and hashed
together with the exact text report. MySQL triggers verify the hash, report
scope, definition, client snapshot, period, schedule timezone, and generated
timestamp before an archive can be inserted. Reload additionally requires a
version-3 period to be local Monday midnight through the next local Monday
midnight, including 167- and 169-hour daylight-saving weeks, regenerates the
canonical report text, and requires a byte-for-byte match before idempotent
generation or delivery may use it. Delivery and customer-portal reads rebind
the archived timezone to the immutable schedule. A caller cannot bless private
or financial text by merely recomputing the unkeyed content checksum.
Definitions, schedules, and archives are insert-only.

## Definition version 2

Version 2 retains every version-1 ticket, first-response, service-goal, CSAT,
window, isolation, archive, and delivery rule. It changes only the approved
billable operational-time interpretation:

- applicable entries are still limited to the exact tenant/client, worked-at
  window, `approval_status='approved'`, and `reviewed_at <= generated_at`;
- immediately after taking the tenant serialization lock, persisted generation
  captures the greatest committed adjustment id for that tenant. This
  monotonic `adjustment_id_cutoff` is archived inside the approved-time summary;
- for each applicable entry, the report selects the highest append-only
  adjustment version whose id is at or below that captured tenant cutoff and
  whose `created_at <= generated_at`; when none exists it uses the immutable
  approved parent facts;
- each approved entry contributes at most once. Older slips remain evidence but
  never add their minutes to the total;
- the effective billable total is accompanied by original approved billable
  minutes, the signed net billable-minute change, the number of entries whose
  adjusted interpretation was used, and the number of applicable slips; and
- adjustment reasons, actor identity, notes, rates, tax, invoice/export state,
  ticket content, and other private detail are not selected or rendered.

The archived adjustment-id cutoff makes the serialization winner durable even
when a report and a waiting adjustment receive the same second-precision
timestamp. If the report wins, the later slip has an id above its cutoff; if the
adjustment wins, the report waits and captures an inclusive cutoff. Combining
that monotonic prefix with `generated_at` makes the correction interpretation
reproducible after later slips exist. Persisted generation retains the same
tenant-first lock shared with adjustment creation, so the two operations cannot
pass each other invisibly.
The archive envelope remains schema version 1, which preserves migration 013's
existing database guard. Definition version 2 binds the additive correction
summary arithmetic and exact definition hash
(`012b07fa3c82832044c0aaf23e4e4cd62e99b09e31d85288e3e0959741cc3d70`).
Definition-v1 contract JSON and rendered text bytes remain unchanged. Every
valid v1 archive remains supported; the canonical reload check also protects it
from a self-hashed replacement body.

Definitions must be published in order. Re-publishing the exact same version is
idempotent; skipping v1, copying v1 bytes into ordinal 2, or using an unknown
ordinal fails closed. Existing v1 logical schedule keys cannot change their
definition, so every new correction-aware schedule uses a new key pinned
explicitly to v2.

## Definition version 3

Version 3 retains every version-2 metric, lock, adjustment cutoff, archive,
privacy, and delivery rule. It changes only the canonical customer-facing text
under a new immutable contract. Its exact contract SHA-256 is
`e561c7674d01bfc21890bce8dbb7d59795610a02d1234fce235b68bbb3847f92`.

The version-3 report:

- translates the archived UTC boundaries into full human dates in the
  schedule's reporting timezone; `America/Los_Angeles` is labeled `Pacific
  Time`;
- says plainly that the normal report is the last fully completed
  Monday-through-Sunday week, so a partial current week is never mixed into
  the totals;
- labels an older oldest-missing period as a `catch-up report` instead of
  pretending that historical period is current;
- shows the prepared date and time in the same local timezone rather than an
  ISO-only `Generated:` value;
- leads with new tickets, fixed tickets, average first reply, response-goal
  result, approved technician time, and survey score;
- identifies missed or still-undecided first-response results for 8 West IT to
  review, or says explicitly when no response-goal follow-up is needed; and
- keeps older unversioned tickets, merged histories, approved-time adjustments,
  no-invoice truth, and provider-versus-inbox delivery truth visible in plain
  language.

The underlying metrics JSON remains the exact canonical schema-1 envelope.
Version 3 does not add ticket text, notes, contacts, rates, prices, taxes,
invoice state, endpoint controls, or AI output. It needs no schema migration.
Definitions still publish in exact ordinal order, and a version-3 schedule must
use a new logical key explicitly pinned to published v3 bytes. Existing v1 and
v2 canonical report text remains byte-for-byte unchanged and reloadable.

Normal scheduled computation does not lag: it selects the oldest missing due
complete week. With uninterrupted runs, that is the immediately preceding
Monday-through-Sunday week. After an outage, the one-period-per-invocation
catch-up rule intentionally repairs the gap without silently skipping history;
the new label makes that exceptional older period obvious.

## Delivery truth and state machine

Each archive creates one `pending` delivery and permits one attempt only.
Delivery is separate from the existing retrying `mail_queue`.

```text
pending -> sending -> submitted
                   \-> uncertain
```

The `sending` transition and attempt row are the irreversible send boundary.
Only the exact tuple `submitted`, HTTP `202`, and `graph_accepted` may become
`submitted`. That means Microsoft Graph accepted the submission; it is not
proof that the recipient received or read it. A timeout, exception, malformed
result, non-202 response, or expired send lease becomes terminal `uncertain`.
Safeharbor never retries an uncertain attempt automatically.

The Graph adapter returns a deliberately small evidence tuple. That tuple
never contains a response body, recipient/sender address, access token, client
credential, or exception text:

- `graph_accepted` carries HTTP `202` and is the only submitted outcome;
- `graph_send_rejected` carries the definite non-202 `sendMail` status;
- `graph_token_rejected` carries the definite non-200 token-endpoint status;
- `graph_token_invalid_response` carries HTTP `200` when the token response is
  structurally unusable; and
- `graph_send_transport_error`, `graph_send_unknown_response`,
  `graph_token_transport_error`, `graph_token_unknown_response`, and
  `graph_payload_invalid` carry HTTP `NULL`.

The report finalizer independently allowlists those exact combinations before
writing immutable evidence. Any malformed or unapproved result becomes
`invalid_transport_outcome` with HTTP `NULL`. The ordinary retrying
`mail_queue` keeps its existing boolean success/failure contract; when Graph
fails, its diagnostic is now the same sanitized category and optional known
HTTP status rather than provider-body text.

Revoked `pending` rows are omitted from scheduled delivery. An expired
`sending` row is different because the send boundary was already crossed: its
archive hash and tenant/client scope are reverified, then it is row-locked and
terminalized as `uncertain` without a network request even if current
allowlists or the schedule version were removed afterward.

Before acquiring a lease, delivery re-verifies the exact archive hash, requires
the exact canonical text regenerated from archived metrics, and verifies that
the archived schedule version is still the latest active version. Appending a
disable or reconfiguration therefore revokes any old pending delivery. The
email subject uses the archived client name, and the report text in the body
comes from the verified archive.

## Default-off gates

Fresh and production configuration must begin with:

```php
'id_report_contacts' => [
    'enabled' => false,
    'endpoint' => 'https://id.8westit.com/api/svc/report-contact.php',
    'hmac_secret' => '',
    'tenant_bindings' => [],
    'client_bindings' => [],
    'customer_bindings' => [],
    'timeout_seconds' => 10,
],

'business_reports' => [
    'generation_enabled' => false,
    'delivery_enabled' => false,
    'canary_only' => true,
    'graph_sender' => '',
    'schedule_keys' => [],
    'tenant_slugs' => [],
    'client_keys' => [],
    'recipient_emails' => [],
    'lease_seconds' => 120,
],
```

A hand-listed canary requires all of the following.

1. migration 013 with its fifteen triggers, plus migration 017 with its two
   tenant evidence tables and six separate triggers; customer schedules also
   require migration 019's two client evidence tables, one immutable scope
   registry, and its twelve protected trigger replacements;
2. an immutable definition published by an active owner/admin;
3. a disabled schedule prepared from the authenticated 8 West ID tenant
   contact for one exact tenant, client, timezone, weekday, local time, and
   canary flag;
4. the exact `milepost-customer:<uuid> -> ewid-t<id>` contact mapping for new
   customers (or the historical local-id contact mapping for an existing
   schedule), plus the exact schedule key, tenant slug, local schedule client,
   and normalized recipient in the separate execution allowlists;
5. an explicit appended `active` schedule version;
6. `generation_enabled=true` before archive generation; and
7. a normalized, lowercase `business_reports.graph_sender` for a dedicated
   report mailbox plus existing protected Microsoft Graph credentials; and
8. `delivery_enabled=true` before any send boundary.

Report delivery reuses the protected Graph credentials in memory but replaces
the sender with `business_reports.graph_sender`. It never falls back to
`mail.graph.sender`, so configuring report delivery does not change the
ordinary help-desk sender used by ticket mail and inbound Graph polling. A
missing or malformed report sender is refused before a delivery lease or
attempt row is created.

`canary_only=true` refuses every non-canary schedule even if all other values
are allowlisted. The exact schedule-key allowlist prevents another canary for
the same tenant, client, and recipient from being picked up merely because it
shares those three broader routing values.

The present 8 West IT canary is deliberately beyond the fresh-install state:
its exact schedule, tenant, client, and recipient allowlists are installed,
while `generation_enabled=false` and `delivery_enabled=false` still prevent
archive creation and email submission. The contact lookup gates were turned
off after the one redacted onboarding fetch; cron does not need or use them.

## All managed clients mode

`managed_clients_enabled` and `managed_clients_enrollment_enabled` default to
false. `managed_clients_actors` defaults to an empty map and accepts up to 25
tenant slugs, each paired with a positive owner or admin user ID.

With `managed_clients_enabled=true` and `canary_only=false`, a schedule with
`canary=0` can qualify through its database records. Its tenant ID must match
the configured slug. The UUID in `managed-weekly-v3:<uuid>` must identify the
single active Milepost binding for that tenant and client and must differ from
the master customer ID. The latest CLIENT contact evidence must match the
client, its bound 8 West ID tenant key and the exact pinned recipient. At
delivery the pin comes from the delivery row. Another schedule key whose
latest version is active for the same tenant and client blocks this path.
Generation and delivery still require their respective switches.

While `managed_clients_enabled=true`, every report email, including a
hand-listed canary, ends with a line telling the recipient whom to contact to
turn reports off. Delivery adds this footer before claiming its lease. The
portal displays the original report text, and the content hash covers the
archived metrics and text.

### Staff controls and report status

On a linked client’s page, the **Weekly report** card appears below Contacts
when the tenant is in `managed_clients_actors` or the client has report schedule
history. The master customer has no card. **Not set up** means the managed key
has no schedule yet. **Off** and **On** reflect its latest version. The card
shows the pinned recipient, the reason, time and staff name for the last change,
and the most recent report period and delivery status when available.

An active owner or admin can turn on the prepared schedule at the version shown
on the form. A newer version requires a fresh look at the recipient. Removed or
conflicting address evidence and another active key also block the change.
**Turn off** disables every active report schedule for that tenant and client,
including older keys, even if the reporting switches are off or the settings
are invalid. Each transition records the signed-in staff user and reason.
Turning reports back on leaves pending deliveries from an earlier version
ineligible. Technicians can read the card.

Owners and admins of a tenant in `managed_clients_actors` also see **Weekly
client reports** on Reports. It counts clients in each state and lists clients
without a prepared schedule first. The last report comes from the client’s
most recent archived period across its schedules. **Submitted** records that
the mail provider accepted the message. If settings are missing or invalid,
the list is hidden and clients with report history keep their card and stop
control for any active schedule.

### Hourly contact checks

The worker never turns a report on. Only staff can enable a prepared schedule.
With `managed_clients_enrollment_enabled=true`, the worker checks the tenants
in `managed_clients_actors`. Each tenant needs an active owner or admin and a
supported version 3 of `weekly-client-service-summary`. A tenant enrolled in
the automatic provider lane is skipped. Each of these refusals counts as
`tenant_refused`. Only active, operational non-master Milepost bindings are
eligible. The binding supplies the customer UUID and the schedule key.

Each run rotates the list in customer UUID order, starting at the UTC epoch
hour modulo the number of eligible clients. The run has a budget of 60 probes
and 240 seconds. It probes active non-canaries first. When that group alone
fills the budget, the rotated window also gives waiting clients a turn.
Before writing any removal, it finishes probing the window's active group.
Once it probes three or more active non-canaries, at least one must return a
verified `ok` in that run. Otherwise the run reports `suspicious` and writes
nothing, including when ID returns a mix of `no_contact` and `unavailable`.
For a group of one or two, a confirmed absence can still disable that client.
An incomplete group defers removals. A smaller all-absent sample also defers
removals when other active clients remain outside the window. If listing
clients exhausts the time budget, the summary records one `deferred` count
without a client line.

| Schedule and ID response | Outcome | Schedule change |
| --- | --- | --- |
| Hand-listed canary | `hand_listed` | Keep the existing canary. |
| Missing schedule, verified address | `prepared` | Prepare a disabled non-canary with a CLIENT contact snapshot. |
| Unlisted canary, verified address, CLIENT scope | `adopted` | Disable if active, then prepare a disabled non-canary with the verified snapshot. |
| Unlisted canary, verified address, other or missing scope | `scope_refused` | Keep the current version and its state. |
| Non-canary last disabled as REMOVED, same address returns at an equal or higher version | `prepared` | Append a fresh disabled version and snapshot. |
| Non-canary last disabled as CONFLICT, verified address matches the pin at an equal or higher version | `prepared` | Append a fresh disabled version and snapshot. Staff can turn it on again. |
| Other non-canary, same address and equal or higher contact version | `unchanged` | Preserve the staff decision, including OFF. |
| Non-canary, different address and higher version | `changed` | Disable if active, then prepare a disabled version with the new pin. |
| Non-canary, lower version or same version with a different address | `conflict` | Disable if active. Keep the previous snapshot. |
| Active non-canary, exact absence response, safety check passed | `removed` | Disable. |
| Other schedule or no schedule, exact absence response | `no_address` | No write. |
| Timeout, invalid signature, malformed reply, or any other unverified response | `unavailable` | No write. |
| Evidence or current binding does not match the probed customer, source version or event | `mismatch` | No write. |
| Removal safety check incomplete or time budget exhausted | `deferred` | Leave the schedule for another run. |
| One client's database operation or transition fails | `error` | Continue with the next client. A committed disable stays OFF and the next run retries preparation. |

`no_contact` requires HTTP 409 with exactly the two JSON members
`{"ok":false,"error":"contact unavailable"}`. Verified contacts use the signed
schema-2 response from 8 West ID. A disable and its following prepare have
separate transactions. Enrollment writes schedule and contact records only.
It creates no archives, deliveries, portal access or activation receipts.

The CLI prints a JSON summary with outcome counts, the suspicious flag and
counts by hashed exception class. Each following JSON line contains only the
SHA-256 of the customer UUID and its outcome. A disabled or busy runner exits
0, as does a clean run. A suspicious run, a refused tenant, a client error or
a runner exception exits 1. The hourly cron logs under
`safeharbor-managed-weekly-reports`. It sends TERM after 300 seconds and allows
five more seconds before KILL. It logs a timeout at `user.err` and returns its
status (124 or 137).

### Release and rollback

Run the PHP commands below from the deployed application directory.

1. Merge and deploy each part with `bash deploy/deploy.sh`. These releases need
   no migration. With default settings, check the usual `php cron/business_reports.php`
   output and the existing Reports and client pages.
2. Before changing settings, count latest-active schedules with `canary=0`
   (expect zero). Count managed keys whose latest version is a canary outside
   `schedule_keys`. Review their contact scopes and the planned moves to OFF.
3. Confirm with Frank that Safeharbor should read weekly report contacts for
   all of 8 West's managed customers and that `id_report_contacts.enabled` is
   true in Safeharbor. Immediately before step 4's first manual run, change
   8 West ID from `allowlist` to `report_contacts.managed_customer_scope = 'projected'`.
4. Configure `managed_clients_actors` with `8west` and its active owner user
   ID. Set `managed_clients_enrollment_enabled=true` and run
   `php cron/managed_weekly_reports.php` once. Expect `prepared` for new
   contacts and `no_address` for clients without one. Check that every new
   schedule version is disabled, archive and delivery counts are unchanged,
   and the Reports list shows clients awaiting an address.
5. Have root install the hourly cron file as
   `/etc/cron.d/safeharbor-managed-weekly-reports`, owned by root, mode 0644.
6. Set `managed_clients_enabled=true` and `canary_only=false`. Run
   `php cron/business_reports.php` by hand and read its output. Invalid report
   settings can stop all reports.
7. An owner or admin turns clients on individually. Preview one using
   `php db/run_business_report.php --tenant-slug=8west --schedule-key=<key> --dry-run`.
   On Wednesday, check `GENERATED=`, `SUBMITTED=` and `UNCERTAIN=` in the
   `safeharbor-business-reports` log and check the last report on the Reports page.
8. To roll back sending, set `managed_clients_enabled=false`. Hand-listed
   canaries keep their existing rules. To pause contact checks as well, set
   `managed_clients_enrollment_enabled=false`. If sending was off across a
   Wednesday, turn each affected client OFF while the sending gate is closed.
   Restore the sending gate, then turn desired clients ON individually to start
   a fresh schedule period. Leaving the old active versions in place allows
   one catch-up report per missed week.

## Operator workflow

Run migrations only through the trigger-capable operator after a protected,
verified backup:

```bash
sudo mysql safeharbor < app/db/migrations/013_business_reports.sql
sudo mysql safeharbor < app/db/migrations/017_id_report_contact_evidence.sql
sudo mysql safeharbor < app/db/migrations/019_client_report_contact_evidence.sql
sudo mysql safeharbor < app/db/migrations/023_business_report_archive_scope.sql
```

Migration 017 validates the exact candidate column/default, visible-index,
foreign-key, and enforced-check shape on every replay. It installs six
temporary fail-closed guards before replacing any permanent 017 trigger, so an
interrupted run blocks insert/update/delete on both evidence tables until an
exact replay restores the permanent guards and removes the swaps. The snapshot
insert trigger locks the immutable tenant-binding row before reading contact
history; direct concurrent writers therefore cannot commit one contact version
with different recipients.

Migration 019 applies the same replay discipline across the scope registry,
schedule insert boundary, both tenant evidence insert boundaries, and the two
client-scoped tables. Twelve temporary swap guards remain in place while its
twelve permanent scope, actor, reach, version, and immutability guards are
replaced. Their exact names, tables, events, timing, and fail-closed signal are
verified before replacement. An interrupted run stays fail-closed until an
exact replay.

Migration 023 leaves the already-applied migration-013 bytes unchanged. It
installs and verifies one temporary fail-closed archive-insert blocker before
replacing the permanent archive trigger, proves that the replacement binds
`metrics.period.schedule_timezone` to the immutable schedule timezone, and
removes the blocker only after exact postflight. An interrupted run continues
to reject archive inserts until replay completes.

The report subsystem needs `SELECT` on source and report tables; `INSERT` on
definition, schedule, archive, ID tenant-binding, and ID contact-snapshot
tables; `UPDATE` on the schedule, ID tenant-binding, and ID contact-snapshot
tables only for
MySQL locking reads while database triggers still reject row mutation; and
`INSERT,UPDATE` on delivery/attempt tables. It needs no report-table `DELETE`,
`ALTER`, `DROP`, or `TRIGGER` authority. Production currently shares one
web/cron identity, so its unrelated
operational deletes are limited to the eight tables inventoried in
`deploy/README.md`; it receives no `DELETE` on any report or history table.
Migration tests exercise the report lifecycle through a narrower temporary
identity with exactly the report-table mutation boundary.
Client-scoped onboarding additionally needs `SELECT`, `INSERT`, and locking-
read `UPDATE` on the two client evidence tables and the contact-scope registry;
their permanent triggers still reject row updates and deletes.

Plan and prepare without sending:

```bash
php app/db/manage_business_reports.php publish-definition \
  --tenant-slug=TENANT --definition-version=1 \
  --actor-user-id=USER --reason='Publish reviewed v1'

php app/db/manage_business_reports.php publish-definition \
  --tenant-slug=TENANT --definition-version=2 \
  --actor-user-id=USER --reason='Publish correction-aware reviewed v2'

php app/db/manage_business_reports.php prepare-from-id \
  --tenant-slug=TENANT --schedule-key=KEY --client-id=CLIENT \
  --definition-id=DEFINITION \
  --timezone=America/Los_Angeles --delivery-weekday=3 \
  --delivery-local-time=09:00:00 --canary=1 \
  --actor-user-id=USER --reason='Prepare controlled canary'

php app/db/manage_business_reports.php plan-customer-from-id \
  --tenant-slug=PROVIDER --schedule-key=KEY --client-id=CLIENT \
  --definition-id=DEFINITION \
  --timezone=America/Los_Angeles --delivery-weekday=3 \
  --delivery-local-time=09:00:00 --canary=1 \
  --actor-user-id=USER --reason='Plan exact customer canary'

php app/db/manage_business_reports.php prepare-customer-from-id \
  --tenant-slug=PROVIDER --schedule-key=KEY --client-id=CLIENT \
  --definition-id=DEFINITION \
  --timezone=America/Los_Angeles --delivery-weekday=3 \
  --delivery-local-time=09:00:00 --canary=1 \
  --actor-user-id=USER --reason='Prepare exact customer canary'
```

After protected allowlists contain only the exact schedule key, tenant,
client, and recipient, append the active version and perform a
no-write/no-network dry run. This preview is deliberately unlocked and
best-effort; persisted generation rechecks under the tenant serialization lock:

```bash
php app/db/manage_business_reports.php enable \
  --tenant-slug=TENANT --schedule-key=KEY --expected-version=1 \
  --actor-user-id=USER --reason='Enable controlled canary'

php app/db/run_business_report.php --tenant-slug=TENANT \
  --schedule-key=KEY --dry-run
```

Generation writes the immutable archive but performs no network request:

```bash
php app/db/run_business_report.php --tenant-slug=TENANT \
  --schedule-key=KEY --generate
```

Delivery additionally pins the operator-observed archive id and content hash:

```bash
php app/db/run_business_report.php --tenant-slug=TENANT \
  --schedule-key=KEY --archive-id=ARCHIVE_ID \
  --content-sha256=ARCHIVE_SHA256 --deliver
```

The canonical commands obtain the address from an exact protected
`id_report_contacts.tenant_bindings`, historical `client_bindings`, or stable
`customer_bindings` entry; an operator never passes or copies the address on
the command line. The CLI never echoes the recipient address, secret, or
report body. `submitted` must be
reported to operators as provider acceptance only. Recipient confirmation is a
separate acceptance fact.

## Scheduler

`app/cron/business_reports.php` is bounded and protected by a MySQL advisory lock. Enumeration
skips every active schedule whose exact schedule key, tenant, client, recipient or canary flag is
outside protected configuration. Generation and delivery are independent, so an archive created
while delivery is off can be handled after the delivery gate changes.

The schedule is one cron file, `deploy/safeharbor-business-reports.cron`, installed on the server
as `/etc/cron.d/safeharbor-business-reports` (root:root 0644). Every five minutes it runs
`app/cron/run_business_reports.sh` as `eightwest-safeharbor`; the PHP schedule decides whether a
weekly period is due.

- The wrapper refuses any other user, checks the deployed tree's owners and modes
  (`ubuntu:eightwest-safeharbor`, folders 2750, files 0640) and takes the shared side of
  `/var/lib/safeharbor-report-scheduler/business-reports-deploy.lock` (root:eightwest-safeharbor;
  folder 0750, file 0640) before it reads runner code. While a deploy holds that lock it skips the
  run with status 75. It keeps PHP's exit status even when logging fails, and logs under
  `safeharbor-business-reports`. `app/tests/business_report_wrapper_linux_test.sh` proves each of
  these.
- `deploy/deploy.sh` takes the exclusive side of the same lock, waiting up to ten minutes for a
  running report, and pauses the cron file while it changes files.
- To pause reports, rename the cron file:
  `sudo mv /etc/cron.d/safeharbor-business-reports /etc/cron.d/safeharbor-business-reports.disabled`
  (cron ignores names with a dot); move it back to resume. Turning both report gates off in
  protected configuration stops generation and delivery even while cron runs.

Before a first send, or any change to the sender, recipient, customer or schedule, a canary must
prove that `reports@8westit.com` itself got Graph acceptance and that the recipient confirmed the
exact archive. Rollout order:

1. deploy the code with both gates false and empty allowlists;
2. verify zero definitions, schedules, archives, deliveries and attempts;
3. choose one real tenant and client, verify its 8 West ID tenant contact and protected stable-key
   binding, and record the approval outside Git;
4. publish, run the no-write customer plan, prepare from ID, inspect the pinned
   key/version/digest, allowlist that exact schedule/tenant/client/recipient tuple, enable, and
   dry-run;
5. enable generation only, create one archive, inspect its exact hash, adjustment-id cutoff and
   aggregate content, then leave delivery off;
6. enable delivery for that exact canary, run one pinned delivery, record the provider submission,
   and get separate recipient confirmation;
7. disable the schedule immediately on any mismatch or uncertainty; and
8. only after the canary is accepted, install the cron file and watch at least one scheduled period
   before widening an allowlist.

8 West Lifestyle canary attempts 1 and 2 are terminal `uncertain` and must never be retried.
Archive 3 is terminal `submitted`; its inbox confirmation is acceptance evidence, not permission to
resubmit it.

## Rollback and retention

The fastest stop is protected configuration with both gates false, followed by
an appended disabled schedule version. Do not delete or rewrite report history.
An earlier code release safely ignores migration 017's two additive tables,
migration 019's three additive tables, and migration 013's five additive tables,
so schema rollback is
disaster-recovery-only. Retain the pre-migration database/application backup
and migration evidence; dropping these tables destroys contact, approval, and
delivery history and is not a routine rollback.

The protected production rollback record is
`/srv/8west/backups/safeharbor/20260827T003557Z-pre-phase6-business-reports`.
The application and trigger-inclusive database archives were verified before
migration and remain root-only. Code-first rollback must deploy a prior exact
merged release through the normal config-excluding mechanism while the gates
remain false. Never unpack the application archive wholesale over `current`:
it contains the protected config and four potentially credential-bearing backup
files later quarantined from the live tree without reading them. Any
disaster-recovery extraction requires an exact code allowlist that excludes
`config/config.php` and every
`config.php.bak*`. Database restoration is disaster recovery only because later
Safeharbor writes must not be discarded casually.

For the schedule-key release, use the newer verified rollback record at
`/srv/8west/backups/safeharbor/20260827T143419Z-pre-report-schedule-key-gate`.
Its application archive excludes the protected config, its trigger-inclusive
database dump passed a scratch restore, and its root-only receipt records the
exact config/code/vhost hashes. Roll code and protected config back together
only while generation and delivery remain false; do not restore its database
over later help-desk writes except for disaster recovery.
