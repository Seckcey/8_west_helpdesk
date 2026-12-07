# Westy alert-to-ticket workflow

This document defines the original v1 controller contract, the installed v2
assignee handback extension and the v2 automatic takeback contract. The
established application and migration procedure is in [the deployment runbook](../deploy/README.md).

The additive [hardware outcome receiver](westy-hardware-outcomes.md) and migration
037 are installed as `3f3b128a`. They record unresolved hardware advice and a durable
notice without changing the strict v1/v2 envelopes or granting continuation authority.
The [November 4 release record](westy-hardware-release-2026-11-04.md) records
receiver and producer publication, followed by the actual same-ticket upgrade
options and missing-contact notice. Positive-contact delivery and device repair
are separate acceptance boundaries.

**Migration 036 and the v2 receiver first shipped as `7be64ab4` and remain included.** See the
[November 3 release record](westy-workflow-resume-release-2026-11-03.md) for
source, schema and cleanup evidence. Installation does not establish a particular
ticket's handback or a successful repair. Existing alert
intake, support intake, reporting, portal and approved-time billing keep their
own contracts and gates.

Milepost owns alerts, agent jobs, device authorization and dangerous-command
approval. Safeharbor owns customer-bound tickets, assignment, human takeover,
workflow evidence and closure. Coastmark owns agreements, rates, draft invoices
and approved delivery. These services use their own databases.

## Existing v1 service contract

`POST /api/svc/westy_workflow.php` uses a separate exact registered service
`milepost-workflow`, active in the signed provider tenant. It requires
`westy_workflow.enabled=true` and a dedicated secret of at least 32 bytes.
The receiver admits the exact house slugs `8west` and `internal`. Other slugs
require enabled managed-provider admission and a current provider registration.
The signed customer UUID must have an active `suite_customer_sync_bindings` row
for an operational client in the same tenant.
There is no tenant-1, email, domain, or customer-name fallback.

Headers are `X-8W-Service`, `X-8W-Timestamp` (Unix seconds) and
`X-8W-Signature` (lowercase hex). The signature is HMAC-SHA256 of:

```text
safeharbor-westy-workflow-v1\n{timestamp}\n{exact raw JSON bytes}
```

The signature is valid for 300 seconds. Bodies are at most 16,384 bytes. JSON
is a flat object with exactly the 16 fields (including `schema_version`) in
[the fixture](contracts/westy-workflow-v1.json); duplicate members are rejected.
UUIDs are lowercase UUIDv4, timestamps exact `YYYY-MM-DDTHH:MM:SSZ` UTC.
`occurred_at` may be at most 24 hours old or 30 seconds ahead. Freeze the body
and event UUID before sending. A retry refreshes the transport timestamp and
signature only. Never reuse an event key for changed facts.

| Action | Expected version | Result |
|---|---|---|
| `claim` | 0 | Find or create one exact `alert:<numeric-id>` ticket for the active bound customer, put it In Progress, and give Westy workflow ownership. |
| `progress` | Current version | Append internal system evidence and advance one version. No command runs. |
| `escalate` | Current version | Stop automation, reopen for triage and optionally assign an exact active Safeharbor technician in the same tenant. |
| `resolve` | Current version | Close only a still-owned ticket after independent job and alert-recovery evidence passes. |
| `close_no_action` | Current version | Close a still-owned ticket after a reviewed read-only job finds that the alert is normal for this computer. The Milepost alert can remain open. Requires migration 041. |
| `close_self_recovered` | Current working version or the version on the latest `escalate` receipt | Close an untouched ticket when the original alert cleared before Westy ran a repair. The verification method selects the entry state. Both methods use migration 042. |
| `status` | Ignored | Return the current state without changing versions or writing a receipt. |

Every operation includes the stable workflow UUID, customer UUID, provider
tenant slug, original alert key, and unique event UUID. All nullable fields
remain present. `assignee_id` is allowed only on escalation. The five
verification fields are null on `claim`, `progress`, `escalate` and `status`. A repair resolution requires
`verification_method=agent_job_and_alert_recovery`, a positive job ID, a 64-hex
evidence digest, job completion at or after this workflow began, and recovery
of the original alert at or after that job completed. Recovery must be within
15 minutes before `occurred_at`.

For `close_no_action`, Milepost supplies its fixed nonempty summary and
`verification_method=agent_read_only_check`. The `evidence_sha256` is 64
lowercase hex characters covering the check's closed result line and job facts.
`job_id` is an integer of at least one. In UTC, `job_completed_at` is at or
after workflow start and between `occurred_at - 3600 seconds` and `occurred_at`,
inclusive. Both `alert_resolved_at` and `assignee_id` are present and null.

For `close_self_recovered`, send the same 16 v1 fields, with a positive integer
`expected_version`, a nonblank UTF-8 `summary` of up to 2,000 characters,
and a 64-character lowercase hexadecimal `evidence_sha256`. Set `verification_method`
to `alert_self_recovery` for a `working` run or `alert_self_recovery_after_handoff`
for a `needs_human` run. For the latter, `expected_version` is the version
returned by the escalation. Send `job_id`, `job_completed_at` and `assignee_id` as JSON null.
The original alert's `alert_resolved_at` must be between 900 and 86,400 seconds
before `occurred_at`, inclusive. Both timestamps are exact UTC seconds.

All three closure actions lock and check the same tenant, customer, original alert,
workflow and version. Repair resolution, read-only closure and working-state
self-recovery require a `working` workflow and an unassigned, unmerged
`in_progress` ticket. A successful read-only closure
increments the version once, stores the job and digest, sets the workflow's
`closed_at` and ticket's `resolved_at` to the same UTC second, sets ticket status
to `resolved` and clears `auto_close_eligible`. The transaction appends one
system message, `Westy close_no_action: <summary>`, and one `close_no_action`
receipt. Exact event/body replay returns that receipt with `replayed=true`.
Changed bytes for the event key conflict.

A ticket closed with `close_no_action` cannot receive time entries.
The workflow stays in its final `closed_no_action` state after staff edit the ticket or add notes.
This closure creates no QA requirement, billing outbox row or draft invoice line.
The billing worker excludes it from approved-time handoffs, included services,
AI fees and QA timeout release. Reports count it as a ticket closed by Westy.

Working-state self-recovery also requires an operational customer, an unresolved ticket and
the original claim receipt. Since Safeharbor received that claim, a staff or
customer message, a note, a human change of assignee or status, or a ticket
merged into this one prevents closure. Any existing time entry prevents it.
Westy's own escalation, system messages and a completed return to Westy preserve eligibility.

For `alert_self_recovery_after_handoff`, Safeharbor checks the following conditions
in order under the tenant, binding, ticket and workflow locks. The handoff time
is Safeharbor's receipt time for this version. This method requires no migration
beyond 042. It also checks the existing v2 grant schema before processing a new
event or replay. An unavailable grant schema returns HTTP 503.

| Order | Required condition | HTTP 409 error |
|---|---|---|
| 1 | An active binding for an operational customer matches the tenant-scoped workflow, original alert, ticket and client. | `binding_changed` |
| 2 | The run's state differs from `human_owned`. | `ticket_touched` |
| 3 | The run is `needs_human` with an `escalate` receipt at its current version. Its `closed_at`, `evidence_sha256` and `job_id` are null. It has no closure receipt or billing outbox row. | `not_needs_human` |
| 4 | The ticket is open, unresolved and unmerged. Since the handoff there has been no staff or customer activity, including notes, ticket edits or a ticket merged into this one. There is no time entry, cancelled grant for this version or pending assignee grant. Grant history is locked for this check. | `ticket_touched` |
| 5 | There is no pending system grant. An earlier consumed grant permits a new handoff to qualify. | `version_conflict` |
| 6 | The run version equals `expected_version`. | `version_conflict` |
| 7 | `alert_resolved_at` is at or after the handoff receipt's `received_at`, including the same UTC second. | `recovered_before_handoff` |

The handed-off ticket may have an assignee or be unassigned. The recovery
window above applies without an additional takeback waiting period or attempt limit.
A hardware outcome alone supplies no `escalate` receipt at that version.

The minute housekeeping job resurfaces waiting tickets. An untouched handoff is
already open. Graph, IMAP and scoped support-mail intake reopen waiting or
resolved tickets on a customer reply. The incoming customer message itself
transfers ownership, including a reply received by the Westy mailbox poller.
Safeharbor sets the SLA due date at ticket creation. Source-alert recovery
requires `auto_close_eligible=1`, which Westy's claim clears.

Both self-recovery methods resolve the ticket, preserve its assignee, clear `auto_close_eligible`,
record the alert time and digest, and append `Westy close_self_recovered: <summary>`
as one system message. The workflow advances one version to `closed_self_recovered`.
The closed ticket and workflow share a UTC closure time. Staff see **Alert
recovered by itself** and can open **Self-recovery evidence** to see the recovery time.
This outcome counts as closed by Westy and carries no repair charge, time entry or QA review.
The close creates no billing outbox row, customer mail or other outbound call.
Later staff notes or reopening preserve the workflow's final state and version.

**The signed controller is the evidence authority.** Milepost must construct
these facts by checking its own persisted successful job, endpoint and alert
lineage and later agent telemetry. A model sentence, zero exit code alone,
unrelated alert, stale reading, or approval request is insufficient. The
Safeharbor chat bubble cannot sign this service or grant a command approval.
The secret belongs only to the server controller, never a model tool argument,
browser, prompt, or agent endpoint.

The response includes `ok`, `action`, `ticket_id`, `workflow_key`, `version`,
`state`, `ticket_url`, `receipt_id`, `replayed`, plus echoed `event_key`,
`tenant_slug`, `customer_id`, and `alert_key`. Write receipt IDs are their stable
event UUID; status has a null receipt ID. States are `working`, `needs_human`,
`resolved`, `closed_no_action`, `closed_self_recovered`, and `human_owned`. A replay returns the original immutable result,
which is historical evidence. **Read fresh status before the next command**;
an old successful claim receipt does not mean the ticket is still owned.

404 means disabled, 401 unauthorized, 405 wrong method, 422 invalid facts,
409 conflicting ownership/version/event/scope, and 503 unavailable schema or
server. Stop on ownership conflict. Resolve an ambiguous response through a
fresh status request or exact frozen replay; never issue a second event key to
conceal an uncertain first result.

For `close_no_action` an older receiver, or one missing the 041 capability, returns
HTTP 422 with `error=invalid_action`. After a definite refusal Milepost drops
that pending event and sends its normal `escalate` once with its fixed summary.
It never retries `close_no_action` for that case. A lost response uses exact
replay. Milepost accepts `closed_no_action` as a terminal write receipt only for
`close_no_action` and attaches no repair QA, billable service or service reference.

For `close_self_recovered`, the accepted v1 receipt has the same field order, with
`receipt_id` equal to `event_key`. Here is the exact body for the synthetic ticket 4821.

```json
{"ok":true,"action":"close_self_recovered","ticket_id":4821,"workflow_key":"0000a033-aaaa-4aaa-8aaa-aaaaaaaaaaaa","version":2,"state":"closed_self_recovered","ticket_url":"https://safeharbor.8westit.com/ticket.php?id=4821","receipt_id":"0000a034-aaaa-4aaa-8aaa-aaaaaaaaaaaa","replayed":false,"event_key":"0000a034-aaaa-4aaa-8aaa-aaaaaaaaaaaa","tenant_slug":"8west","customer_id":"00000064-aaaa-4aaa-8aaa-aaaaaaaaaaaa","alert_key":"alert:41010"}
```

For the assigned after-handoff fixture, a version 2 escalation produces this HTTP 200 body.

```json
{"ok":true,"action":"close_self_recovered","ticket_id":50001,"workflow_key":"00010001-aaaa-4aaa-8aaa-aaaaaaaaaaaa","version":3,"state":"closed_self_recovered","ticket_url":"https://safeharbor.8westit.com/ticket.php?id=50001","receipt_id":"00010004-aaaa-4aaa-8aaa-aaaaaaaaaaaa","replayed":false,"event_key":"00010004-aaaa-4aaa-8aaa-aaaaaaaaaaaa","tenant_slug":"8west","customer_id":"00000064-aaaa-4aaa-8aaa-aaaaaaaaaaaa","alert_key":"alert:65538"}
```

An exact replay returns the stored facts with `replayed=true`. A new v1 or v2
`status` reports `closed_self_recovered`. The v2 reply has `pending_grant=null`.
The immutable receipt uses the existing `close_no_action` database action so
earlier receivers can recognize a final closure. Its response JSON records the wire action.

| HTTP | `error` | When |
|---|---|---|
| 422 | `invalid_action` | The receiver predates the extension or cannot use the 042 health function. This takes precedence over malformed closure fields. |
| 422 | `invalid_request` | A self-recovery field, method, exact member set or recovery window is invalid. A receiver with 042 that predates the after-handoff method gives this answer for that method. |
| 409 | `binding_changed` | The active customer binding, tenant-scoped workflow, alert or ticket no longer matches, or the customer is no longer operational. |
| 409 | `ticket_touched` | A person took ownership, the ticket is no longer eligible, or the untouched interval cannot be established. |
| 409 | `not_working` | The working-state method was sent for a handed-off or closed run. Human ownership takes precedence. |
| 409 | `not_needs_human` | The after-handoff method lacks a qualifying current escalation, including on a working or closed run. |
| 409 | `version_conflict` | The version differs, the after-handoff run has a pending system grant, or the same receipted event key has different bytes, even if only the method changed. |
| 409 | `recovered_before_handoff` | The original alert recovered before Safeharbor received the current handoff. |

These refusals have exactly two keys, `{"ok":false,"error":"<code>"}`.
On `version_conflict` Milepost reads status and decides again. For the working
method, other definite 4xx refusals use the existing handoff. A 5xx or timeout
calls for a retry of the same event and body.

For the after-handoff method, Milepost sends at most three distinct events per
handoff when reconciling a version conflict. HTTP 422 means unsupported and
starts a six-hour hold. Other definite 4xx refusals end the attempt for that
handoff. On a 5xx or timeout Milepost retries the same event and body up to
five times. A refusal leaves the ticket as it was.

<a id="prepared-v2-assignee-handback"></a>

## V2 assignee handback

The extension keeps one ticket and its original workflow identity, customer,
alert, start time and history. It supports only an unresolved, unmerged
`needs_human` case with a current active assignee and active customer binding.
It does not return a `human_owned` or previously closed workflow to automation.
The signed Milepost controller must establish that the prior commands covered
by a continuation were never dispatched; Safeharbor does not inspect the
producer's execution database or claim that evidence independently.

### The assignee's grant

The ticket card offers **Return to Westy** to the current assignee through the
normal signed-in, CSRF-protected application path. The action records an exact
one-use intent; it does not unassign the ticket, change its status or advance
the workflow version. It adds no confirmation dialog. It creates no command,
technician time, customer reply, financial record or mail.

`POST /api/westy_workflow_grant.php` accepts exactly `action`, `ticket_id`,
`workflow_key`, `expected_version` and `grant_key`. The action is `create` or
`cancel`; `ticket_id` and the original version are positive integers, and keys are
lowercase UUIDv4 values. For creation, `grant_key` is the local idempotency key.
The grant binds the authenticated actor and exact tenant, customer, client,
ticket, workflow, assignee and version. An exact retry returns the saved result;
changed facts under that key conflict.

Local create/cancel responses contain exactly `ok`, `action`, `ticket_id`,
`workflow_key`, `grant_key`, `expected_version`, `assignee_id`, `grant_state`,
`created_at` and `cancelled_at`. The grant state is `pending` or `cancelled`;
`cancelled_at` is null on the original create result. There is no local replay
marker. Retrying a create after consumption still returns its original
historical result; it never creates new permission. After success the UI
refreshes only the workflow card from current server state and preserves the
composer draft.

The original active grant creator can cancel their own pending intent in the
same tenant, including after assignment or workflow version has changed.
Cancellation compares the request with the grant's original version, not the
ticket's newer version. It changes only that grant. Identical cancellation
retries return the saved result; a consumed grant cannot be cancelled or used
again. The existing integration-enabled setting applies to creation;
cancellation remains available when that integration is off. At most one
pending grant belongs to an exact tenant/workflow. This rule
does not block other tickets, workflows, ordinary human work or unrelated jobs.

The existing takeover triggers invalidate the narrowed grant: a covered ticket,
non-system message or time-entry write starting in `needs_human` changes the
workflow to `human_owned` and advances its version. Changing a field back does
not restore the old state/version. A stale grant stays in history, can be
cancelled by its creator, is omitted from discovery and cannot be consumed.
No generic `human_owned` handback or broad revocation hooks are added.

### V2 service envelopes and discovery

V2 uses the same signed service endpoint, exact `milepost-workflow` identity,
HMAC context and raw-byte authentication described above. V1 requests and
responses retain their existing exact shapes and behavior. A missing or partial
v2 capability fails explicitly; a producer must not silently fall back to v1.
The assignee flow is covered by [the v2 machine fixture](contracts/westy-workflow-v2.json).

The v2 `status` and `resume` requests each have exactly 12 fields.

`schema_version`, `action`, `event_key`, `workflow_key`, `tenant_slug`,
`customer_id`, `alert_key`, `expected_version`, `grant_key`, `continuation_key`,
`summary`, `occurred_at`.

The schema version is integer `2`. Identity, UUID, UTF-8, duplicate-member,
body-size and timestamp rules remain strict. No job, recovery or caller-supplied
assignee fields belong in this envelope.

| Action | Fixed or version-bound values | Effect |
|---|---|---|
| `status` | `expected_version=0`, both grant/continuation keys `null`, summary empty | Read current binding, ticket, eligible pending grant and accepted continuation; no writes or consumption. |
| `resume` | Current grant-bound version, exact grant UUID, fresh continuation UUID, nonempty summary | Consume the pending grant and atomically return the same case to Westy. |

The exact v2 status response contains `schema_version`, `ok`, `action`,
`event_key`, `workflow_key`, `tenant_slug`, `customer_id`, `alert_key`,
`ticket_id`, `ticket_url`, `version`, `state`, `receipt_id`, `replayed`,
`binding`, `ticket`, `pending_grant` and `accepted_continuation`.
It has `schema_version=2`, `action=status`, `receipt_id=null` and
`replayed=false`. Its request event key is a read identity, not a write receipt.

| Status member | Exact contents |
|---|---|
| `binding` | `client_id`, `status=active` |
| `ticket` | `client_id`, `status`, nullable `assignee_id`, `merged_into_id`, `resolved_at` |
| `pending_grant` | `null`, or `grant_key`, `assignee_id`, `expected_version`, `created_at`. A system grant appends `issuer="system"` as its fifth field. |
| `accepted_continuation` | `null`, or `grant_key`, `continuation_key`, `event_key`, `version`, `accepted_at`, `request_sha256`, `original_receipt` |

The pending grant is exposed only while unconsumed, uncancelled and still
matching the current assignee, version, `needs_human` state, unresolved/unmerged
ticket and active binding. Status does not modify stale grants. Binding or
scope conflicts return an error rather than a partially populated success.

### V2 automatic takeback

Milepost sends an HMAC-signed `POST /api/svc/westy_workflow.php` to request a
one-use system grant for an untouched handoff. The request has exactly 13 keys.

| Key | Required value |
|---|---|
| `schema_version`, `action` | Integer `2` and string `"takeback"` |
| `event_key`, `workflow_key` | Request UUID and original workflow UUID |
| `tenant_slug`, `customer_id`, `alert_key` | Signed provider slug, bound customer UUID and original alert key |
| `expected_version` | Positive integer equal to the current `needs_human` version |
| `grant_key` | UUID minted by Milepost, distinct from `event_key` |
| `continuation_key`, `summary` | JSON `null` and the empty string `""` |
| `occurred_at` | UTC timestamp within the usual signed-request validity window |
| `attempt` | Integer `1` or `2` |

Safeharbor uses its own UTC clock. The first attempt becomes eligible six hours
after Safeharbor received the `escalate` receipt for the current version. The
second becomes eligible 24 hours after it created the first system grant, even
if the next handoff is recent. Each workflow can receive two system grants over
its lifetime. Pending, cancelled and consumed system grants all count.

**HTTP 200.** The 18 keys in the reply are `schema_version`,
`ok`, `action`, `event_key`, `workflow_key`, `tenant_slug`, `customer_id`,
`alert_key`, `ticket_id`, `ticket_url`, `version`, `state`, `receipt_id`,
`replayed`, `binding`, `ticket`, `pending_grant`, `accepted_continuation`.
It returns `ok=true`, `action="takeback"`, `state="needs_human"` and
`receipt_id=null`. The live `accepted_continuation` has the same value as in
status. `pending_grant` contains exactly five keys in order.

| Key | Value |
|---|---|
| `grant_key` | The request's grant UUID |
| `assignee_id` | Current ticket assignee |
| `expected_version` | The reply's `version` |
| `created_at` | UTC instant when Safeharbor created the grant |
| `issuer` | `"system"` |

The first grant returns `replayed=false`. To retry, Milepost resends identical
request bytes under a fresh transport signature. Safeharbor compares their
SHA-256 hash to the stored grant hash and rechecks the handoff. An eligible
pending grant returns the live reply with `replayed=true` and writes nothing.
A later `status` exposes the same five pending-grant keys. For assignee grants,
`pending_grant` has four keys, and both `status` and `resume` are byte-identical
to the original assignee flow.

**HTTP 409.** The entire refusal body is `{"ok":false,"error":"<code>"}`.

| Code | When Safeharbor returns it |
|---|---|
| `ticket_touched` | Human ownership, a changed ticket, non-system work since handoff, a ticket merged into this one since handoff, a cancellation at this version, or a pending assignee grant. A human touch takes precedence over a stale expected version. |
| `too_soon` | The applicable six-hour or 24-hour window is still open. |
| `limit_reached` | The workflow already has two system grants. |
| `not_needs_human` | Takeback requires a qualifying handoff, an active staff assignee and a run free of closure evidence. A hardware outcome alone supplies no escalation receipt. A takeback after an accepted self-recovery close returns this code. |
| `version_conflict` | The same grant key has different request bytes, another workflow or an assignee issuer. A receipted event key, stale version, mismatched attempt, or competing pending system grant also conflicts. |
| `binding_changed` | The tenant, customer, client, ticket and alert no longer identify the same operational binding and workflow. |

Malformed envelopes return HTTP 422. The existing service authentication and
provider admission checks return HTTP 401 on failure.

Granting writes one row in `westy_workflow_grants`. Its `create_response`
records the system issuer, attempt and UTC handoff and creation times. The
current assignee can cancel through the existing grant endpoint. Cancellation
blocks another automatic grant for that handoff. Grant creation preserves the
ticket, workflow version and history. An accepted `resume` returns the ticket
to Westy, records the usual resume receipt and adds this system message from
`Westy workflow`.

```text
Westy took this ticket back automatically (try N of 2, grant <grant_key>). Nobody had worked on it since the handoff. Milepost confirmed the prior commands were not dispatched. Westy resume: <summary>
```

Takeback uses the existing v2 schema and requires no migration. A v2 receiver
that predates takeback returns HTTP 422 `invalid_fields` for its 13-key request.

### Atomic resume and immutable acceptance

Before sending `resume`, Milepost durably freezes only a **non-executing**
continuation intent, its event/grant/continuation UUIDs, exact request bytes and
request hash. A fresh active diagnostic session must not exist yet: an ordinary
worker could otherwise discover and dispatch it before acceptance.

The receiver checks the exact grant, current assignee, active actor/binding,
scope, state and version under the shared lock order:
tenant, service identity when applicable, customer binding, ticket, workflow,
actor/assignee, grant. Creation, cancellation, discovery and consumption
serialize through the workflow row; historical grant reads use deterministic
ordering.

Consumption returns the same ticket to In Progress, clears its assignment as
explicitly requested, leaves legacy auto-close eligibility zero and makes the
same workflow `working` at exactly `expected_version + 1`. The transaction
accounts for its own ticket takeover trigger, consumes the grant once, binds
the continuation/event/request hash, appends attributed system history and
stores an immutable `resume` receipt. Existing triggers are not disabled.

The exact resume success response contains `schema_version`, `ok`, `action`,
`event_key`, `workflow_key`, `tenant_slug`, `customer_id`, `alert_key`,
`ticket_id`, `ticket_url`, `version`, `state`, `receipt_id`, `replayed`,
`grant_key`, `continuation_key`, `accepted_at` and `request_sha256`.
Its action/state are `resume`/`working`; `receipt_id` equals the event UUID.
The hash covers the exact frozen resume request bytes. The original complete
response is stored with `replayed=false`; an exact direct replay changes only
the returned replay marker to `true`, under the existing authentication and
request-validity rules. A changed body conflicts, and a consumed grant cannot
authorize a different event or continuation.

V2 status reads the latest consumed grant's original receipt and association
from immutable storage, without reconstructing acceptance from current state.
The embedded original receipt remains `replayed=false`. Its association fields
must match that receipt. Historical acceptance remains visible after later
human takeover or escalation, and never authorizes execution by itself.

### Lost responses, local finalization and Stop

Milepost validates the original/replayed receipt, or the authoritative original
receipt embedded in fresh v2 status, against its saved request hash, fixed
identifiers, complete scope, ticket and expected resulting version. A fresh
status can recover that proof after a lost response, local commit failure or
expiration of the original resume request. It does not extend replay validity,
alter the frozen body or mint replacement resume identifiers.

Only validated acceptance plus fresh ownership, Stop, policy, binding and
actual execution checks may create a fresh active session. In its own local
transaction Milepost preserves an attributed prior-binding hash and creates
the fresh session/current-pointer association with compare-and-swap. The old
closed session, probes, jobs, actions and queue items remain unchanged. A local
commit with an uncertain outcome is reconciled against the same continuation
identity before another creation is attempted.

Before new execution, fresh status must match the exact binding, ticket,
accepted grant/continuation/event and accepted version. The current version may
be newer, but the current workflow must still be `working`, with In Progress
status and no assignee, merge or resolution. The local current session must
still belong to that continuation. A later `needs_human` or `human_owned`
state stops this continuation even though historical acceptance is visible.

If Stop arrives after remote acceptance and before local dispatch, preserve
the accepted association and stopped local intent; create no active session
and dispatch nothing. If fresh status still shows Westy ownership, use the
existing exact-version v1 `escalate` action with truthful stopped-before-dispatch
evidence. If a human already took ownership, respect it. Preserve an uncertain
escalation's frozen request for reconciliation; do not replace its key or
advance a version to bypass conflict. Old jobs/generations and unknown results
are never replayed or reclassified to manufacture a fresh continuation.

### Migration and production boundary

Migration `036_westy_workflow_resume.sql` adds only required `resume`
receipt-enum support and dedicated one-use grant persistence/binding indexes.
The canonical fresh-install schema mirrors it. Migration 025 remains historical
and unchanged; there is no backfill, deletion of existing history or broad
takeover-trigger change.

Qualification must cover v1 compatibility, exact v2 fields/null shapes,
grant creation/cancellation/retry, human-write/version races, consumed-grant
reuse refusal, immutable receipt/hash readback, late recovery, and initial,
replayed and partial migration behavior using synthetic data and ordinary
runtime privileges. Container tests run on Coastline through its shared slot
and heavy-test mutex, one stack at a time. Required CI remains in force.

Production migration and matching receiver capability must precede v2 producer
publication. Rollback planning retains grant and receipt history; an old
application is not permission to remove a consumed grant, downgrade away a
stored `resume` receipt, replay old work or transfer a human assignment.
The November 3 release installed the compatible receiver and schema through the
approved unchanged publisher. Any case handback, recipe choice or endpoint
action requires its own applicable authorization and current ownership/execution
checks. Installation alone establishes none of those outcomes.

## Ownership and user experience

Existing alerts may be claimed only when still Open, exactly bound to the same
customer, never assigned, merged, touched, or worked, and still eligible for
the old one-use automatic closure. A mismatched historical catch-all ticket
requires human triage. Claiming consumes that old capability atomically, so the
legacy source-recovery emitter cannot close a Westy-owned ticket.

Human ticket writes, replies, internal notes, message edits/moves/deletes and
time changes revoke active automation at the database boundary. Changing a
field and changing it back does not restore ownership. A controller request
locks the tenant, binding, ticket, and run before it checks authority. Its own
ticket transition and receipt commit together; a later human change wins before
the next request. No session variable bypasses these guards.

The ticket card explains who owns the outcome, shows the latest findings, opens
Milepost's real troubleshooting/approval page and offers **Take over ticket**.
Takeover uses the existing authenticated and CSRF-protected assignment action;
the card updates only after that action succeeds and preserves the draft.
Evidence is internal system history, not a client reply, billable time, or an
invoice. The composer now says when no client contact exists and retains that
truth when switching between Reply and Internal note.

## V4 work log and QA (S5 source; runtime qualification pending)

Migration `039_westy_work_log.sql` adds an append-only ticket work log and v4
receipts. V4 uses the existing signed workflow endpoint, service identity,
HMAC context and 16 KB cap. The request's `occurred_at` uses the v1 UTC format
and may be up to 24 hours old or 30 seconds in the future. Each log entry uses
the same UTC format and 30-second future allowance. Entries of any age retain
their original timestamps when delivered in a current request.
V4 has its own canonical JSON parser. The fixed cross-application vectors and
pure assertions are in `app/tests/fixtures/westy_work_log_vectors.json` and
`app/tests/westy_work_log_test.php`.

`log` appends 1–20 consecutive steps, recomputes their hash chain, and optionally
records a forward checkpoint. `qa` requires a resolved workflow and its exact
stored log and recovery hashes. Mirrored events do not change ticket contents,
workflow state/version, assignment, or technician time. Seals and QA update
`westy_workflow_log_state` on the exact tenant and workflow. They preserve
email drafts, mail approvals and delegations, including after a handoff.
A remote human actor remains attributed as a user without taking over
the ticket. Unsafe source summaries are refused, never scrubbed or reworded
under an existing hash. No log text is supplied to an AI prompt.

On the staff ticket page, **Work log** appears when the ticket has recorded steps
or a seal. A staff-only log on a ticket without a workflow shows just the steps.
For a Westy workflow or mirrored Milepost steps, the card also shows whether the
log is sealed and the last sealed step. A recorded verdict appears with its
reason code in brackets. Staff see “our fault, no charge” for `fault_zero`.
**Log step**
lets a signed-in owner, admin or technician add a private note, finding, action
or verification. The ordinary session CSRF check and current tenant/role apply.
A locally logged step transfers the workflow to human ownership and consumes
legacy automatic alert closure eligibility. That human takeover revokes
the ticket's mail conversation and delegation through the existing workflow trigger.

### Customer work summaries (migration 040)

The staff Queue links to **Summaries awaiting approval**. A ticket with a passed QA verdict
and customer-visible steps has a **Customer summary** card. A technician, admin or owner of
the same tenant can review the original public steps, edit the draft and approve it.
The draft uses the steps in timeline order and the UTC date of the immutable QA receipt.
The 2,000-character limit preserves complete steps and the closing sentence. The card shows
all original public steps, including steps beyond the draft's text limit. The source digest
ties approval to the displayed evidence. Approval freezes the text, reviewer and time.

After the existing portal ticket authorization, `/portal/ticket.php?id=N#work-log`
shows the approved summary above the reviewed steps. Only step text and time are shown.
Revocation or a later void withdraws this approval. A previously submitted Westy advice
email independently releases the customer-visible timeline for its ticket and client.

On **Edit client**, owners and admins can choose hidden, portal (the default), or portal
and email. Hidden suppresses both portal paths. Email goes to the ticket's own contact on
approval and includes a portal link when that client's portal is available. An absent,
cross-client or automated contact receives no email. One committed claim per ticket
survives revocation and reapproval. The existing customer transport gets one attempt after
approval commits. Staff see the submission result. A lost response or interrupted request
consumes the claim. Provider acceptance does not confirm inbox delivery.

Apply `040_ticket_customer_summaries.sql` before the application change. After each apply,
grant the existing runtime role EXECUTE on `customer_summary_schema_health()`, SELECT,
INSERT and UPDATE on `ticket_customer_summaries`, and access to read and update
`clients.work_summary_delivery` where existing client table grants are column-specific.
Keep the additive schema and review history on source rollback. A failed readiness check
suppresses the new summary and email path. An existing submitted advice review can still
show its steps when the v4 work log is healthy and the client permits portal delivery.
Code predating 040 ignores the new delivery preference. A rollback to that code can expose
previously reviewed advice steps for clients who subsequently selected hidden.

### Work log deployment and QA

Apply additive migration 039 through `deploy.sh --migrate` in a quiet period.
The migration session waits up to 60 seconds for a metadata lock.
It requires no write freeze. The two identity triggers, the legacy health
function and its existing runtime EXECUTE grant stay in place throughout.
The original S5 code can run before, during and after migration 039.
The first seal creates a state row with no verdict. Its insert, update and delete
guards protect the seal and verdict history. A separate trigger restricts
billing rows held in `qa_pending`.

Rerun 039 to finish a partial apply. Retain the tables and history on source
rollback. The migration drops `westy_work_log_schema_health()` near the start
and creates it last. It requires healthy legacy guards, all ten v4 triggers,
all three new tables, their required columns, the billing state and its payload check.
After each apply, grant the runtime EXECUTE on this new function only. V4
writes and timeline reads require a positive result. A missing function,
denied grant or zero result makes v4 unavailable, and the endpoint returns
`workflow_v4_unavailable`.

With the Supervisor billing gate, a new v1 resolve explicitly inserts one
`qa_pending` row with detail `qa_review_required` in its closure transaction.
A new resolve requires healthy migration 039 and its runtime EXECUTE grant.
Failure rolls back the closure, and an exact replay returns the existing receipt.
Existing waiting rows stay in the outbox without a backfill. The SQL default remains `waiting_for_time`
for older writers and source rollback. A first QA verdict
applies the following rules to the workflow's billing rows. The only permitted
later verdict is `void` after `passed`, with the same rules as a first `void`.

| Verdict | Eligible billing states | Result | Detail code |
|---|---|---|---|
| `passed` | `qa_pending` | `waiting_for_time` | `approved_time_required` |
| `fault_zero` | Unfrozen `qa_pending`, `waiting_for_time`, `ready` | `blocked` | `qa_fault_zero` |
| `void` | Unfrozen `qa_pending`, `waiting_for_time`, `ready` | `blocked` | `qa_void` |

Before recording `fault_zero` or `void`, Safeharbor checks every billing row
for that workflow. A stored payload or payload hash, or a row in `sending`,
`uncertain` or `accepted`, returns HTTP 409 with `qa_charge_already_dispatched`.
The refusal preserves the previous verdict, all billing data and all receipts.
An already blocked row keeps its original detail code. Both the cron's dispatch
query and direct dispatch skip held and blocked rows. With no billing row, an
accepted verdict records only QA and its receipt.
Replaying an accepted event key with the original bytes returns its stored
response with `replayed: true`.

Qualification requires the new pure/MySQL/browser suites and the unchanged full
Validate workflow. No live migration, enablement, deployment, or customer
acceptance is established by this source change.

## Billing boundary

Existing approved-time v3 claim/send/status remains the supported billing
source. A verified repair (`resolve`) atomically creates one `westy_billing_outbox` row in
`qa_pending`. It creates neither time nor money and sends no mail.
The separate default-off `westy_billing_handoff` configuration controls the
actual CLI worker `app/cron/westy_billing_dispatch.php`.

After dispatching up to ten due handoffs, the same scheduled worker can release
up to ten expired QA holds in outbox ID order. The wait starts at the immutable
outbox creation time recorded by the resolve. `westy_billing_handoff.qa_release_hours`
defaults to 72 hours and accepts whole hours from 48 to 336. Integers outside
that range are clamped, and invalid settings use 72. Milepost normally reviews
at 24 hours and can retry delivery for another 23 hours.

For an enabled billing tenant and customer, the worker takes the same tenant
lock as the QA receiver and dispatcher. A hold whose deadline has passed can
move to `waiting_for_time` only if its payload is unfrozen, its workflow has
no verdict in `westy_workflow_log_state` and it has no v4 QA receipt. This
also covers a workflow with no sealed log. The worker records `qa_not_received`
in billing detail and leaves QA untouched. Later dispatch details and any
blocking QA reason retain the prefix `qa_not_received:`. A late `passed`
records the verdict and keeps the outbox row as it was. A late `fault_zero`
or `void` still uses the blocking and frozen-payload rules above.

Staff see “Waiting for the 24-hour review” on the ticket while a hold is
pending and “Released without a review (billed as staff time only)” after a
timeout, alongside the current billing status.

The approved-time handoff requires the exact still-closed ticket/customer, approved original billable time and
each entry's latest adjustment version with an accepted or replayed Coastmark
v3 import receipt. Pending time, missing exports and ambiguous deliveries wait
for review. Reopened tickets, changed customer lineage or source facts changed
after a payload was frozen become blocked exceptions. Post-closure time review
may transfer workflow ownership to a technician without erasing the original
closure evidence; billing still requires the ticket's exact unchanged closure
timestamp. Never invent duration, technician, agreement, rate or recipient.

The independent v3 time export can create or correct a Coastmark draft line
for approved staff time. The v1 billing handoff refers to those existing lines
for review. With zero time entries and matching coverage, v2
`safeharbor.ticket.service_completed` can record an included-service receipt
for zero additional cents and no invoice. These paths work for a timeout or a
legacy waiting row. Coastmark owns invoice approval, sending, posting and collection.

The worker freezes one payload under the existing `safeharbor-billing:<32hex>`
event key for that tenant/run before the first network request. All three versions post to
`https://coastmark.8westit.com/api/integrations/safeharbor/billing-handoffs`
using the dedicated `safeharbor-billing` identity/key and HMAC-SHA256 of
`timestamp + "\n" + exact_body`. This is not the time exporter secret. The
v1 body references current accepted `time_event_keys`, UUID `run_key`, closure
timestamps and verification digest, and contains no financial amounts or
client message text.

Timeouts, lost responses and server failures retain the exact body for replay
with bounded exponential backoff and an eight-attempt ceiling. A two-minute
lease contains overlapping/crashed workers. A new source version after a frozen
claim blocks delivery rather than replacing its body. Exact receiver replay
reconciles a lost acknowledgment. Accepted receipts cannot be changed or sent
again. The receiver returns HTTP 201 for creation and HTTP 200 for an exact replay.
An accepted v1 handoff means **Coastmark invoice review is ready**. The ticket card shows billing
state and links to the canonical invoice review after verified acknowledgment.

### Verified AI service (billing handoff v3)

`westy_billing_handoff.ai_service.enabled` defaults to `false`. When enabled,
a resolved workflow can send `safeharbor.ticket.ai_service_completed` for a
customer on both `customer_ids` lists. The usual tenant, binding and ticket
closure checks apply. The master MSP is excluded. Any time entry keeps the
ticket on its existing billing path.

With zero time entries, Safeharbor waits for the 24-hour review even if a
coverage policy exists. A `fault_zero` or `void` verdict blocks billing.
A release without review follows the existing path, even after a late pass.
A passed verdict needs exactly one passed QA receipt for that tenant and workflow.
Only sealed Milepost `verify` steps ending in `;service:<code>` in `milepost_ref`
supply service codes. Safeharbor sorts the distinct codes. An empty list uses
the existing coverage or approved-time rules. More than 20 codes blocks dispatch.

The event carries the outbox event key, tenant slug, `milepost-customer:<uuid>`,
ticket ID and workflow key. Its three UTC timestamps come from stored evidence.
`resolved_at` is the workflow's alert recovery time. `closed_at` is its closure
time and must be at or after recovery. `qa_checked_at` is the passed QA receipt's
arrival time and must be at least 24 hours after recovery. Times more than five
minutes in the future also block dispatch. `verification_sha256`
comes from the workflow evidence, `log_sha256` from the seal, and `qa_sha256`
from the receipt's request hash. The remaining facts are the passed verdict and
the service codes. Coastmark sets the price. Safeharbor supplies no amount,
duration or free text.

The first claim freezes the bytes. A changed seal blocks the retry. A v3 HTTP
404 keeps the receipt uncertain and schedules a retry within the existing
eight-attempt limit. Staff see Coastmark's recorded result on the Troubleshooting
card. It can report a draft fee, plan coverage, a hold for review, or staff time
billed for the ticket.

For rollout, enable Coastmark's receiver and set the customer's prices and caps.
Then release Milepost's service-code suffix. Enable Safeharbor for the intended
customers last. To roll back, turn `ai_service.enabled` off. Events already sent
stay with Coastmark.

## Migration and release gate

Deploy the Supervisor billing gate only after Milepost S6 is running and a
recent delivered `passed` event for the intended scope matches a committed
Safeharbor v4 QA receipt by event key, workflow and tenant. Verify both schema
health functions return 1 under the runtime grant and the billing cron is
running for that scope. The change uses the existing 039 schema.

For source rollback, the timer can drain existing holds before the revert.
The previous code leaves existing holds pending and still accepts v4 verdicts.
For a remaining hold with no verdict, the operator can run this one bound
statement during a Safeharbor-only pause of workflow and billing writers.
Bind the verified tenant, customer and outbox ID and the configured integer
timeout (72 if unset). Affected rows are zero before expiry, after a verdict
or on repeat, and one for an eligible release. Resume the workers after the
statement. The previous dispatcher can then handle the row on its normal schedule.

```sql
UPDATE westy_billing_outbox AS b
JOIN tenants AS t ON t.id = b.tenant_id
JOIN westy_workflows AS w ON w.tenant_id = b.tenant_id AND w.id = b.workflow_id
LEFT JOIN westy_workflow_log_state AS s ON s.tenant_id = b.tenant_id AND s.workflow_id = b.workflow_id
SET b.state = 'waiting_for_time', b.detail_code = 'qa_not_received', b.updated_at = UTC_TIMESTAMP()
WHERE b.tenant_id = :tenant_id AND t.slug = :tenant_slug AND b.id = :outbox_id
  AND w.state NOT IN ('closed_no_action','closed_self_recovered')
  AND w.customer_id = :customer_id AND w.customer_id <> '4ebaeefa-b101-47f8-ac76-e49ab309d272'
  AND b.state = 'qa_pending' AND b.payload_json IS NULL AND b.payload_sha256 IS NULL
  AND b.created_at <= TIMESTAMPADD(HOUR, -GREATEST(48, LEAST(336, COALESCE(:qa_release_hours, 72))), UTC_TIMESTAMP())
  AND s.qa_state IS NULL
  AND NOT EXISTS (SELECT 1 FROM westy_workflow_v4_receipts AS r
                  WHERE r.tenant_id = b.tenant_id AND r.workflow_id = b.workflow_id AND r.action = 'qa');
```

Migration **025 is migration-first** and adds three tables, thirteen guards
and a read-only definer health function.
It creates no user, service identity, ticket, customer, configuration or invoice.
The canonical schema includes the same SQL. Replay preserves rows and receipts.
Before activation, the receiver checks that the thirteen guards and enforced
resolution/version constraints are present; a partial migration fails closed.
The function exposes one readiness bit under the operator definer. The runtime
keeps its DML grants plus EXECUTE on this one function (not database-wide EXECUTE).
The operator must grant this specific permission after installing migration 025. Direct trigger metadata inspection would require
[MySQL TRIGGER privilege](https://dev.mysql.com/doc/mysql-infoschema-excerpt/8.0/en/information-schema-triggers-table.html).

Ship it with `bash deploy/deploy.sh --migrate app/db/migrations/025_westy_workflow.sql`.
The deploy script backs up the database first and applies the migration as the database
administrator while Safeharbor is stopped, never as the web runtime account. Then add the
EXECUTE grant above. Leave both producer and receiver disabled until the exact customer and
device canary is approved.

Before migration 041, rollback disables the producer and receiver first, preserves all three tables and
all receipts, and restores the prior application. Never re-enable legacy
auto-close eligibility for any ticket consumed by this workflow. No shared
Apache restart, source migration, mail send, invoice send, or production canary
is part of this source change.

### Migration 041 rollout

1. Deploy the Safeharbor code that accepts both receipt action enums before applying migration 041.
2. Apply `041_westy_close_no_action.sql` after migration 036 during a Safeharbor write freeze using the standard migration procedure.
3. After each apply or replay of 041, grant the runtime account `EXECUTE` on `westy_close_no_action_schema_health` and verify that `SELECT westy_close_no_action_schema_health()` returns `1` as that account.

The health routine checks both enums, the evidence constraint and the no-action guards. Existing actions keep their original readiness checks.

Migration 041 is an exception to the usual rule that the previous release works with the new schema.
After applying 041, roll forward and keep the schema and receipts.
Do not use `deploy.sh --rollback` to restore the pre-PR release.
That release expects the old receipt action enum, so v2 status, resume and the staff “Return to Westy” grant fail with `workflow_v2_unavailable`.
It can show HTTP 500 when staff try to log time on a no-action ticket.
The original v1 actions still work, and the old receiver answers `close_no_action` with HTTP 422 and `{"ok":false,"error":"invalid_action"}`.
The database still blocks time entries and billing outbox rows for a no-action closure.
Reapplying 036 alone would shrink the receipt action enum.

### Migration 042 rollout

1. Release Milepost s2c first. It must understand `closed_self_recovered` in status before Safeharbor can report it.
2. Apply `bash deploy/deploy.sh --migrate app/db/migrations/042_westy_close_self_recovered.sql` after 041 during the Safeharbor write freeze. The code and 042 can ship in the same deploy. Applying 042 first and deploying the new code afterward also works. The prior receiver can still use `close_no_action` and v2.
3. From the runtime account, run the following query after apply or replay. Both columns must return `1`.

```sql
SELECT westy_close_no_action_schema_health(), westy_close_self_recovered_schema_health();
```

Migration 042 saves each user and host with a routine-level `EXECUTE` grant on
`westy_close_no_action_schema_health` in the InnoDB table `westy_042_execute_grantees`.
It preserves exact hosts and anonymous accounts (an empty user name). Each
replay adds any current grantees to the saved list. The migration account needs
read access to `mysql.procs_priv`, the migration's DDL privileges, and authority
to grant `EXECUTE` on both functions in the Safeharbor database. Before either
function is dropped, 042 reissues the old function's grant for every saved account.
It also checks the migration account can grant itself `EXECUTE` on the newly
created helper. This catches a grant option scoped only to the old function,
which disappears when that function is dropped.
After recreating the functions it grants each account `EXECUTE` on both.
Only `EXECUTE` carries over. An operator who needs `ALTER ROUTINE` or
`WITH GRANT OPTION` on a recreated function must grant it separately.

On an intact 041 or 042 installation, a preflight access denial leaves the
installed health functions and their grants in place. A later interruption can leave either function missing
or returning zero, and the receiver can return `invalid_action`. Keep the write
freeze and leave `westy_042_execute_grantees` in place. Correct the reported error
(for example, grant authority or a metadata lock), then rerun the same 042
migration from the beginning in a fresh connection. If the old function is
missing, the replay creates a zero-health target for its grant preflight. On
success it removes the helper procedure and drops the saved table last. Verify
both health results as the runtime account before ending the freeze.

If the old function had no explicit grantees, the migration still completes.
For that case and for a fresh install, grant both functions to the existing
runtime user and host, substituting the actual account for the placeholders.

```sql
GRANT EXECUTE ON FUNCTION westy_close_no_action_schema_health TO 'runtime_user'@'runtime_host';
GRANT EXECUTE ON FUNCTION westy_close_self_recovered_schema_health TO 'runtime_user'@'runtime_host';
```

Use the existing fresh-install file sequence. `schema.sql` includes the 042
block. After 042, retain the schema and receipts and replay only 042 to restore
its guards. Replaying 041 or 036 would narrow an enum. If the receiver code
rolls back to the 041-compatible release, Milepost resumes its ordinary
handoff on `invalid_action`. Existing self-recoveries keep their state in status
and their time-entry guard. The older ticket card shows “Workflow status unavailable”.

Validation: `php app/tests/westy_workflow_test.php` and the disposable MySQL
`westy_workflow_mysql_test.php` cover contextual auth, malformed/duplicate JSON,
tenant/customer isolation, exact retries, version races, recovery boundaries,
human takeover including same-second revert, escalation, immutable history,
migration replay and missing guards. Existing full PHP/MySQL and browser
contracts remain required before release.

The MySQL ticket action suite (`php app/tests/ticket_action_http_test.php`) races time entry creation against workflow progress and claim, then tests logging time on a ticket the receiver closed without action.

`php app/tests/westy_billing_test.php` proves that pending/missing/ambiguous
time never leaves Safeharbor, an uncertain handoff retries identical bytes,
changed source versions become exceptions, reopened/inactive customers fail
closed, and only the exact Coastmark invoice review destination is accepted.
The MySQL suite also runs the actual sender under a DML identity with only
health-function EXECUTE added, using
an injected response and proves payload/accepted-receipt immutability.
