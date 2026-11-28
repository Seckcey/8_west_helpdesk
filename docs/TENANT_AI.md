# MSP-owned Westy AI in Safeharbor

Safeharbor resolves AI configuration from the customer's provider MSP in 8 West ID. The MSP connects its own API key or its own subscription, chooses provider/model/effort and pays usage. The provider can be OpenAI, Anthropic (Claude), xAI (Grok) or Google (Gemini). Managed customers do not configure a separate AI account. Normal ticket forms, manual support and existing device diagnostics/repair remain available without AI or a connected desktop companion.

`tenant_ai.enabled` ships false, with an empty `service_secret` and null internal binding IDs. Configure the exact reviewed app-local/canonical MSP binding and dedicated HMAC secret only through the accepted release plan. `internal_tenant_id` and `internal_local_tenant_key` must both match before the explicitly preserved internal legacy path is eligible. Unknown tenants, missing bindings and revoked access never use a shared fallback key.

## Chat, usage and replay

Portal requests enter `portal_westy_message()` and `portal_westy_ai_run()`, which
dispatches through `westy_tenant_ai_stream()` in `lib/tenant_ai/tenant_ai_stream.php`.
The unused direct HTTP transports, legacy closed JSON guidance builder/parser,
workspace body builder and old SSE parser have been removed. `portal_westy.php` includes `portal_guide.php` directly in the
same position, before `portal_westy_stream.php`, which retains the active
`PortalWestyTextBuffer` and shared device-instruction include. Current provider
request building and SSE parsing remain in the tenant-AI dispatcher.

Stored conversations do not contain provider response envelopes requiring that
parser. `portal_westy_state()` decodes `portal_westy_turns.reply_json` directly;
message history and resumed turns read the same persisted reply fields. The
browser renders saved source IDs against the Guide labels and offers saved
`draft_subject`/`draft_body` as editable suggestions. Historical Guide IDs remain.
Saved drafts and sent receipts are read from `portal_westy_drafts`; saving and
sending use its subject/body/priority, revision and ticket ID under the existing
scope and review checks. Exact turn replay returns the saved state, while tool
continuation uses `portal_westy_run_restore()` for its separate replay structure.
None of these paths calls the retired provider parser or changes old records.

This cleanup changes no provider selection, tools, permissions, usage accounting
or cancellation behavior and requires no configuration or schema change.

The portal checks current customer identity and provider binding before a turn, before each provider/tool round, before saving/emitting streamed output and again at final delivery. Provider/model/effort, catalog, AI revision and credential version must remain consistent. Once an attempt observes an AI connection change or authority outage, it suppresses further output even if the connection returns. Text already delivered with valid authority remains available. Final accounting retains known usage or the unknown reservation; it does not retry the request.

Each turn reserves a bounded amount before network I/O. `portal_westy_ai_attempts` records the attempt sequence, selected provider/model/catalog/revisions, usage receipts and reserved/charged microdollars. There are at most five rounds. Raw desktop images, accessibility text, credentials and provider continuation payloads stay out of durable chat/receipt storage. A paused computer task's saved continuation (not chat or receipts) keeps one text summary of its newest Cua screen reading, at most 8,000 bytes and never a screenshot, and the pid, window_id, target_id and tab_id each Cua call addressed (never its text, tokens or refs), until the run resumes, ends, stops or expires. Tool operations retain their existing identity, device, approval and idempotency boundaries.

Each customer has a monthly budget, `portal_westy.monthly_microusd` (default $5, at most $20), checked against that reservation. When the MSP ticks **No limit** in 8 West ID's Westy AI settings, the signed status carries `spend_limit: "none"` and Safeharbor skips the monthly budget for that MSP's customers. Reservations and charges are still recorded, and the hourly and daily message limits still apply. If the MSP later turns No limit off, this month's recorded charges count against the budget again.

New operation IDs use `f1` + an eight-character hexadecimal Unix timestamp + 22 random hexadecimal characters. They remain 32 characters long. A new ID may be at most 60 seconds in the future and must be less than 90 days old. This timestamp grants no identity or action authority. Exact existing retries are reconciled; changed requests and expired IDs cannot become new billable turns after metadata removal.

Ordinary chat does not load a desktop session or require companion configuration. A separate `desktop_resume` must bind the same customer, conversation, operation and authorized native task. Missing native files/schema/configuration or a disconnected/unavailable capability yields a typed unavailable result without a provider retry. Publishing new native packages and accepting the Windows UI remain separate release gates.

## Retention and database permissions

`portal_westy_maintenance.php` clears expired content under the existing exact-scope/advisory-lock rules. A pending AI attempt is retained while live; after 180 seconds, an erased/expired parent can finalize it as unavailable with unknown usage while preserving the full reservation. Completed attempt metadata can be deleted only after its parent is expired, content-free and older than **90 days plus 60 seconds**. Deletion is bounded to 1,000 attempt rows per pass, before parent cleanup. Immutable ticket handoff receipts remain protected.

The reviewed runtime posture keeps schema-wide SELECT/INSERT/UPDATE and the existing table-specific DELETE grants. The only additional DELETE target for this feature is `portal_westy_ai_attempts`. The complete tested DELETE allowlist is the list that `app/tests/business_reports_test.php` asserts (it is the source of truth; bulk ticket delete added `attachments` and `csat`):

`attachments`, `canned_responses`, `clients`, `contacts`, `csat`, `email_threads`, `messages`, `portal_desktop_bindings`, `portal_desktop_handoffs`, `portal_guide_votes`, `portal_westy_accounts`, `portal_westy_ai_attempts`, `portal_westy_budgets`, `portal_westy_drafts`, `portal_westy_reply_feedback`, `portal_westy_tool_runs`, `portal_westy_turns`, `svc_rate_buckets`, `svc_support_rate`, `tickets`.

Do not grant schema-wide DELETE. The restricted-account fixture verifies real denial for `time_entries`, `business_report_archives`, `customer_portal_bindings` and `tenants`, and verifies the new receipt trigger's boundary at 90 days +59/+60/+61 seconds. Runtime grant changes require the release owner's exact reviewed plan; the release helper itself never changes grants.

## Onboarding and release

The workspace receipt adds the v1 app-local AI binding key. The privileged ID receiver verifies the current manifest and registers that immutable mapping. Failure to enroll AI does not undo the normal Safeharbor workspace.

Safeharbor vendors the PHP SDK from `Seckcey/8_west_westy` commit `59ceac181a7f2bdfdc12c9587e6b6d9df6c0a107`, which adds answer version 2 (see "Four labs, API key or subscription" below) and a sixth file, `tenant_ai_runner.php`, that the provider file requires. Catalog review `2026-11-20.1` includes `gpt-6.1-sol` and the corrected Sonnet 5.5 cached-input estimate. Credentials still use catalog `2026-10-04.1`. Safeharbor sends no `role` on status or resolve requests and uses the MSP's base selection. The upstream client handles `spend_limit`. The sole local patch is the provider input-count fallback, `westy-input-count-2026-10-11.1`, re-applied to the new provider file because upstream still refuses text over the byte bound without counting it. It is two changed lines and a comment: text whose byte bound is over the effective input limit is counted by the lab's own counting endpoint (OpenAI, Claude, Gemini) instead of being refused; xAI and subscription turns have no such endpoint and are refused as upstream does. The vendor manifest records the upstream and installed SHA-256 hashes of all six files using canonical LF bytes.

The existing `westy_ai_failure` log line now also carries `http`, `transport` (the curl error number), `provider_type`, `provider_code` and `provider_param`. `http` is an integer (0 or 100-599) and `transport` an integer (0-99); out-of-range values are omitted. The three provider fields come from closed lists, checked in the SDK and again in `portal_westy_ai_failure_provider`; any other value is written as `unclassified`, and no provider message or body is logged. The line is bounded to 1024 bytes and falls back to the original fields if it would be longer. A streamed non-200 response is classified as HTTP 401/403 `credentials_refused`, 404 `model_unavailable`, 429 `quota_unavailable`, and any other status (for example 400) as the existing generic `provider_unavailable`. A stream parser failure is `provider_invalid`, `provider_limit` or `provider_unavailable`. This adds source visibility and classification only; it does not fix the cause of the original first-call failure. Diagnostic visibility was protected-released at `dc074fb7667e1d9835765d09e9f8f653f0ce4078`; a subsequent normal signed-in synthetic greeting still failed with HTTP 0 and cURL 28. Successful administrative provider and stream checks do not establish normal portal restoration or General acceptance.

The idle heartbeat interval in the hosted Westy delivery guard now starts after the full checks succeed, so a slow check no longer makes the next progress callback repeat it at once. The forced checks (round start, after the result, output, tool and final delivery) still run every time. PR #221 was protected-released as `ceb14beda8e21fcedc5b8ec1589d6103174a4ad4` on October 12. A new ordinary signed-in greeting completed at 22:49:47 UTC: attempt 168 / turn 78, OpenAI `gpt-6.1-sol`, AI revision 6 / credential version 3, one provider round, known usage and zero tools. The persisted and visibly rendered reply was `hi`; chat controls became ready again. This establishes restoration of that normal chat path. Historical failures remain cause unknown, and Companion, browser/Notepad, Agent2 and physical/customer acceptance remain separate. Earlier unavailable attempts and unknown usage were retained without replay or receipt edits.

For that release, PR Validate `38316887302` and exact-main Validate `38317375398` passed the selected changes, PHP and protected CLI jobs; browser-contracts was skipped by the existing path selection. The owner reproduced the repeated-check regression on the old code, then passed 84 device and 326 delivery checks on the fixed app tree. Current deployed artifact `bc4c48449dbd4a07f6c4a3110f80c937a44a26aa0e87f2263db821809b8502b0` matches the immutable/current release record. Reporting is active with protected configuration, cron bytes, delivery scope and original provider/recipient/approval/archive clocks preserved. The compatible source inverse is `dc074fb7` with that same configuration. A documentation-only closeout does not move the runtime.

`20261004_tenant_ai.sql` is applied in production. The one-off release kit that applied it has been retired; a later schema change ships with `bash deploy/deploy.sh --migrate <file.sql>` (see `deploy/README.md`).

Validation includes the pure receipt fixture, restricted-runtime portal MySQL tests, suite SSO tests and exact-schema recovery fixtures. Tests use synthetic provider adapters and isolated databases; no paid calls, production grants, production schema or native packages are changed by this work. The coordinator owns final aggregate-source validation, merge, deployment and live acceptance.

## Four labs, API key or subscription (answer version 2)

The signed request Safeharbor sends is unchanged. 8 West ID still answers in version 1 for an OpenAI or Anthropic API key on one of the six frozen catalog models, and Safeharbor handles that answer exactly as before. Any other selection arrives as a version 2 answer, which Safeharbor now accepts:

| Provider id | Lab | With an API key | With a subscription |
| --- | --- | --- | --- |
| `openai` | OpenAI | Responses API | ChatGPT plan, through the runner |
| `anthropic` | Anthropic (Claude) | Messages API | Claude plan, through the runner |
| `xai` | xAI (Grok) | Responses API at `api.x.ai` | SuperGrok or X Premium plan, through the runner |
| `google` | Google (Gemini) | Gemini Developer API `generateContent` | Google AI plan, through the runner |

A version 2 answer names its auth mode (`api_key` or `subscription`) and carries the model's own description (`model_info`: label, efforts, limits, capabilities and rates), so the model can be any one the lab lists. A version 1 answer is still checked against the frozen catalog.

**Subscriptions and the runner.** A subscription turn is not sent to a lab. It goes to the internal subscription runner, which drives the lab's own command-line client for that MSP's signed-in plan. 8 West ID gives Safeharbor only an opaque connection reference, which is a credential: it is resolved just before each round, sent only to the runner, and never logged, shown or stored. The runner's address and Safeharbor's runner secret come only from Safeharbor's own protected configuration:

```php
'tenant_ai' => [
    // ...
    'runner' => ['url'=>'unix:/run/8west-subscription-runner/runner.sock', 'app'=>'safeharbor', 'secret'=>'<64 hex>'],
],
```

`tenant_ai.runner` is absent by default. Without it (or with a malformed one) a subscription selection **needs setup**: staff `ai_enabled()` is false, the portal reports AI as not available, a portal message is refused with `needs_setup` before anything is reserved, and a round that still reaches the dispatcher returns `needs_setup` with nothing sent. Safeharbor never falls back to another provider, to an API key or to the house credential. Tenants on an API key are not affected by whether a runner is configured.

**What the host changed.**

- `safeharbor_tenant_ai_runner()` reads the runner settings and `safeharbor_tenant_ai_ready()` says whether an active selection can be dispatched here. Staff AI passes the runner settings as the third argument of `westy_tenant_ai_engine_config()`; the portal passes them as the `runner` option of `westy_tenant_ai_stream()` for a subscription selection only, so the options of an API-key round are unchanged.
- The portal names the model with the label from the signed answer, and decides which tools to offer from the model's capabilities on its route: tools need `tools`, and computer assistance (typed functions plus screenshots) also needs `image`. A version 1 model gives the same answers as before.
- A Grok or Gemini **subscription** is never offered computer assistance, even when its signed model description lists `image`: those two lab clients take no image (Runner API R9). `portal_westy_ai_takes_images()` decides this. The other tools are still offered. OpenAI and Claude subscriptions, every API-key route and every version 1 selection are decided by capabilities alone.
- **What a customer's browser is sent.** `portal_westy_state()` sends `ai_status` through `portal_westy_ai_public_status()`, which keeps exactly the fields sent before version 2 existed: `status`, `provider`, `model`, `effort`, `revision` and `credential_version`. The shared SDK's `westy_tenant_ai_public_status()` also returns `auth` and `model_label` for a version 2 answer; neither reaches a customer. Whether an MSP uses a subscription or an API key is the MSP's own business, and nothing in the state sent to a customer says which. The model's name reaches the page through `ai_model` only, as before. No staff page reads `auth`.
- **Only a subscription is free.** `safeharbor_tenant_ai_resolve()` is the one place staff and portal code read an 8 West ID answer. It passes every answer through `safeharbor_tenant_ai_priceable()`: an API-key answer whose signed `input` or `output` rate is zero is handled exactly like an answer with no rates (`rates: null`, `rates_basis: "unknown"`). Its hold is at the SDK's ceiling rates, the cost of a call is unknown, never 0, and the charge is the hold. A negative or missing rate never gets that far: the shared client refuses the whole answer. Only a signed `auth` of `subscription` has no per-token charge.
- `auth` joins the fields that must not change during a reply, so a switch between API key and subscription ends an in-flight reply the same way a model change does.
- The portal's per-round bounds (66,048 input and 8,000 output tokens) are cut to a version 2 model's own limits.
- `portal_westy_ai_attempts.catalog_version` is `answer-v2` for a version 2 selection, which has no catalog. The portal's turn and attempt records hold a model id of at most 64 characters, so a longer id is not available in the portal (staff AI is not affected). No schema change.

**Cost and budgets.** With an API key, cost is computed from the rates in the signed answer. When 8 West ID sends no rates, the cost of a round is unknown and the whole reservation is kept, priced at the highest reviewed rate of any provider. The reservation for an xAI model that may reason includes an allowance of up to 64,000 output tokens per round, because xAI can bill reasoning beyond its output limit; that reservation is an estimate, not a bound, and it is large enough that a small monthly budget can refuse an xAI turn with `cost_limit`. As before, a turn is never charged more than its reservation (the database also refuses a charge above the hold). **On xAI, a cost above an estimated hold is recorded at the hold.** The customer's budget and the turn are charged the hold, not the higher computed cost, so the recorded spend for that attempt is lower than what xAI bills the MSP. The attempt's stored receipt says so: `settled: "estimate_exceeded"` and `under_recorded_microusd`, the computed cost minus the hold; each round's own computed cost stays in the receipt's `rounds`. A subscription has no per-token charge: its reservation is 0, the monthly amount does not apply to it, a round with reported usage costs 0 with its tokens recorded, and a round with no reported usage stays unknown. The daily and hourly message limits still apply to every selection.

**Continuing a reply after a tool that waits.** A tool that waits (a command, a health check, a cleanup job, opening computer control) ends its attempt, and the reply continues in a new attempt when the receipt is in (`run_resume`, `desktop_resume`). The reply continues only from an attempt whose accounting is final: while what the last attempt cost is uncertain, nothing more is reserved or sent for that turn, and the request is refused with `conversation_changed`.

- For a version 1 selection and the internal legacy path the rule is unchanged: the last attempt is `complete` and its receipt has `known: true`, a cost computed from reported usage and within the hold. Nothing else continues a version 1 turn.
- For a version 2 selection there are three ordinary outcomes that can never be `known`, so the tool ran and the reply could not continue. An attempt of these kinds that **completed** is now **settled**, which is as final as known. Completed means the run returned a result and every model round in it has a reply the adapter accepted. A lost reply, a timeout, an interruption, a refusal or a changed connection is not a completed attempt and is never settled.

| Signed selection | Settled when the attempt completed and | Charge | Receipt |
| --- | --- | --- | --- |
| `auth: subscription` | no usage was reported (the runner may send `usage: null`) | 0; the hold is 0 | `settled: "subscription"` |
| API key, no usable rates (`rates: null`, or a zero `input` or `output` rate) | no cost could be computed | the hold, at the SDK's ceiling rates | `settled: "reservation"` |
| xAI API key with rates, hold includes the reasoning allowance | the computed cost is above the hold | the hold | `settled: "estimate_exceeded"`, `under_recorded_microusd` |

`portal_westy_ai_settlement()` decides which row applies, once, at admission, from the signed selection the hold was computed from; it is null for version 1 and for a version 2 API-key model whose hold is a true bound, which keep the original rule. `portal_westy_ai_finish()` writes the mark with the receipt and does not change the charge. `portal_westy_ai_resumable()` then lets the turn continue only when the attempt is `complete`, was charged exactly its hold, is recorded as a version 2 attempt, and the current selection still settles the same way. A completed receipt cannot be edited afterwards (`portal_ai_attempt_immutable`). An xAI attempt that completed without usage, or any attempt that did not complete, keeps its hold and does not continue. A settled attempt adds no token counts to its turn: `input_tokens` and `output_tokens` stay empty for that turn, as for any attempt that is not `known`.

**Limits to know.** A subscription turn and a Gemini turn are not streamed: the reply arrives in one piece. A subscription turn takes no PDF, and xAI and subscription turns count each screenshot as a fixed 8,192 tokens. The runner refuses a tool schema that uses `pattern` and some other keywords it cannot enforce. Two portal tool schemas use `pattern` for a process or observation id, so `portal_westy_ai_runner_schema()` leaves that keyword out of the copy sent on a subscription turn; those ids are checked again by the host or the device service before use. The portal's full tool list has not yet been run against the real runner, so another refused keyword would show up there as a failed round, not as a wrong action. Gemini models before 3 refuse an image in a tool result. The xAI and Gemini adapters follow the labs' published shapes and have not been run against a real key from Safeharbor.

Run `php app/tests/tenant_ai_v2_test.php` for the version 2 host checks: an xAI and a Gemini API-key answer accepted and sent to the right route, a subscription answer with no runner (or a malformed one) reporting `needs_setup` with nothing sent, a subscription turn sent to the runner with Safeharbor's own settings, zero-cost and unknown-usage receipts, estimate reservations, tool offers by capability, and a version 1 answer, call, receipt, reservation and options unchanged. It also runs the real `portal_westy_state()` for a version 1, a version 2 API-key and a version 2 subscription answer and asserts the exact fields a customer is sent; zero, negative and missing rates; computer assistance per subscription lab; and each settlement through the real run and final accounting, including attempts that did not complete. It replaces only the three network boundaries (8 West ID, the lab, the runner) in a private copy of the library.

`php app/tests/portal_westy_desktop_continuation_test.php` runs the actual `run_resume` admission against SQLite for each of the three settled cases, for attempts that did not complete and for version 1. `portal_westy_runs_mysql_test.php` (GitHub CI) runs each case end to end on MySQL: the tool is queued, the attempt is settled, the reply continues once, and a lost reply on the continuation is not settled and continues nothing.

## Reviewed catalog and MSP administration

Provider/model/effort selection and account-model refresh belong to the MSP owner or administrator in 8 West ID's AI settings. Safeharbor consumes the signed active selection; it does not discover account models, offer customers a model selector, or silently change the current model. A provider's model-list response is account-availability evidence, not permission to enable an unreviewed identifier or invent its capabilities. Provider failures retain ID's bounded last-known discovery fallback and leave the saved selection intact.

The October 8 review uses the documented [GPT-6.1 Sol API identifier and capabilities](https://developers.openai.com/api/docs/models/gpt-6.1-sol): Responses API tools, images, structured output and streaming, with API effort values `low`, `medium`, `high`, `xhigh` and `max`. Codex display labels such as Ultra are not substituted for API effort values. The existing adapter remains bounded to 200,000 input and 16,000 output tokens and uses typed functions with images; this catalog addition does not enable a provider-native computer-control API. Standard Sol estimates per million tokens are $2 input, $0.10 cached input, $2.50 cache writes and $10 output. The [Anthropic pricing reference](https://platform.claude.com/docs/en/about-claude/pricing) sets Sonnet 5.5 cache reads to $0.10 per million; other existing rates and defaults are retained. These are estimates, not invoices or proof that a particular account can use a model.

Deploy compatible reviewed contracts to every enabled consumer before ID exposes a new model for activation. Existing Luna selections, signed revision-4 configuration, approval decisions and historical attempt model/cost receipts are unchanged by this patch. Changing a selection still uses ID's existing staged test and explicit activation workflow; no production selection, provider key, approval or database row is changed by vendoring this catalog.

Run `php app/tests/tenant_ai_catalog_test.php` for offline exact-ID, signed resolver, Responses/streaming, cost and vendor-provenance checks. The existing `portal_westy_ai_receipt_test.php` separately exercises stored known/unknown costs and late-delivery boundaries. Neither fixture calls a provider.
