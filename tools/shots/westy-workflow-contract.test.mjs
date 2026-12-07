import test from 'node:test';
import assert from 'node:assert/strict';
import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import { mkdir, readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const JS = await readFile(path.join(ROOT, 'app/public/assets/js/app.js'), 'utf8');
const CSS = await readFile(path.join(ROOT, 'app/public/assets/css/app.css'), 'utf8');
const card = execFileSync('php', ['-r', `require $argv[1]; echo westy_workflow_card(['ticket_id'=>42,'workflow_key'=>'22222222-2222-4222-8222-222222222222','state'=>'working','summary'=>'Waiting for a technician to approve the repair.']);`, path.join(ROOT, 'app/lib/westy_workflow.php')], { encoding: 'utf8' });
const closed = execFileSync('php', ['-r', `require $argv[1]; echo westy_workflow_card([
  'ticket_id'=>42,'workflow_key'=>'22222222-2222-4222-8222-222222222222','state'=>'closed_no_action',
  'closed_at'=>'2026-11-30 01:00:00','summary'=>'The check found the expected setting.']);`,
  path.join(ROOT, 'app/lib/westy_workflow.php')], { encoding: 'utf8' });
const PAGE = `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Safeharbor workflow contract</title><style>${CSS}</style></head>
<body data-active="ticket" data-tenant-id="1" data-user-id="1" data-csrf="fixture"><main style="width:100%;max-width:900px;padding:20px;margin:auto"><div id="toasts"></div><div id="thread" data-ticket-id="42">${card}<span data-assignee>Westy</span>
<div class="card reply"><form id="reply-form"><input type="hidden" id="composer-mode" value="reply"><div class="composer-tabs"><button type="button" class="composer-tab tab-on" data-mode="reply">Reply</button><button type="button" class="composer-tab" data-mode="note">Internal note</button></div><textarea id="reply-box" placeholder="Write a reply"></textarea><div class="reply-foot"><span id="composer-hint">No client contact is attached. Replies are saved on this ticket.</span><button id="composer-send" type="button">Send</button></div></form></div></div></main><script>${JS}</script></body></html>`;

for (const width of [1440, 390]) {
  test(`actual queue rows distinguish Westy, a technician and unassigned work at ${width}px`, async (t) => {
    const rows = execFileSync('php', [path.join(ROOT, 'app/tests/westy_queue_owner_test.php'), '--render'], { encoding: 'utf8' });
    const browser = await chromium.launch({ headless: true });
    t.after(() => browser.close());
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => route.abort());
    await page.setContent(`<!doctype html><html lang="en" data-theme="dark"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Queue owner check</title><style>${CSS}</style><body><main style="padding:16px;width:100%"><h1>Queue</h1>${rows}</main></body></html>`);
    await page.waitForFunction(() => [...document.querySelectorAll('.trow')].every(row => Number(getComputedStyle(row).opacity) > 0.99));
    assert.equal(await page.locator('[aria-label="Assigned to Westy"]').count(), 1);
    assert.deepEqual(await page.locator('.trow-tech').allTextContents(), ['W', 'FT', '—']);
    assert.equal(await page.locator('.trow-tech [title="Unassigned"]').count(), 1);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
    assert.deepEqual(errors, []);
    if (process.env.SAFEHARBOR_OWNER_SHOTS) {
      await mkdir(process.env.SAFEHARBOR_OWNER_SHOTS, { recursive: true });
      await page.screenshot({ path: path.join(process.env.SAFEHARBOR_OWNER_SHOTS, `safeharbor-owner-${width}.png`), fullPage: true });
    }
  });
}

async function fixture(t, { width = 1280, failure = false, html = PAGE, actionResult = {} } = {}) {
  const browser = await chromium.launch({ headless: true });
  t.after(() => browser.close());
  const page = await browser.newPage({ viewport: { width, height: 844 } });
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('http://safeharbor.test/**', async (route) => {
    if (route.request().url().includes('/api/ticket_action.php')) {
      const body = route.request().postDataJSON();
      assert.deepEqual(body, { id: '42', field: 'assignee', value: 'me' });
      await route.fulfill({ status: failure ? 409 : 200, contentType: 'application/json', body: JSON.stringify(failure ? { ok: false, error: 'conflict' } : { ok: true, toast: 'Assigned to you', chip: 'In Progress', pri: 'Normal', sla: 'On track', assignee_html: 'Fixture technician', ...actionResult }) });
    } else if (route.request().url().includes('/api/')) {
      await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true }) });
    } else await route.fulfill({ contentType: 'text/html', body: html });
  });
  await page.goto('http://safeharbor.test/');
  return { page, errors };
}

for (const width of [1440, 390]) {
  test(`staff see the review hold, its release, and Coastmark's AI service outcomes at ${width}px`, async (t) => {
    const browser = await chromium.launch({ headless: true });
    t.after(() => browser.close());
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', message => { if (message.type() === 'error') errors.push(message.text()); });
    let state = 'qa_pending', detail = 'qa_review_required';
    await page.route('http://safeharbor.test/ticket.php?id=42', route => {
      const resolved = execFileSync('php', ['-r', `require $argv[1]; echo westy_workflow_card([
        'ticket_id'=>42,'workflow_key'=>'22222222-2222-4222-8222-222222222222','state'=>'resolved','summary'=>'Recovery verified.',
        'billing_state'=>$argv[2],'billing_detail'=>$argv[3]]);`, path.join(ROOT, 'app/lib/westy_workflow.php'), state, detail], { encoding: 'utf8' });
      return route.fulfill({ contentType: 'text/html', body: PAGE.replace(card, resolved) });
    });
    await page.route('http://safeharbor.test/api/**', route => route.fulfill({ json: { ok: true } }));
    await page.goto('http://safeharbor.test/ticket.php?id=42');
    assert.equal(await page.title(), 'Safeharbor workflow contract');
    await page.getByRole('heading', { name: 'Recovery verified' }).waitFor();
    const pending = page.getByText('Waiting for the 24-hour review', { exact: true });
    const released = page.getByText('Released without a review (billed as staff time only)', { exact: true });
    await pending.waitFor();
    assert.equal(await released.count(), 0);
    state = 'waiting_for_time';
    detail = 'qa_not_received:approved_billable_time_required';
    await page.reload();
    await released.waitFor();
    assert.equal(await pending.count(), 0);
    assert.equal(await page.getByRole('link', { name: 'Review time & billing' }).getAttribute('href'), '/time.php');
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
    assert.deepEqual(errors, []);
    if (process.env.SAFEHARBOR_QA_SHOTS) {
      await mkdir(process.env.SAFEHARBOR_QA_SHOTS, { recursive: true });
      await page.screenshot({ path: path.join(process.env.SAFEHARBOR_QA_SHOTS, `safeharbor-qa-${width}.png`) });
    }
    detail = 'qa_review_required';
    await page.reload();
    await pending.waitFor();
    assert.equal(await released.count(), 0);
    state = 'accepted';
    for (const [outcome, message] of [
      ['priced', 'AI service recorded. Coastmark added the fee to a draft invoice for review.'],
      ['included', 'AI service recorded. Covered by the customer plan. No extra charge.'],
      ['unmapped', 'AI service recorded. Coastmark is holding it for a person to review. No charge yet.'],
      ['held', 'AI service recorded. Coastmark is holding it for a person to review. No charge yet.'],
      ['superseded_by_time', 'AI service recorded. Staff time is billed for this ticket instead.'],
    ]) {
      detail = `ai_service_${outcome}`;
      await page.reload();
      await page.getByText(message, { exact: true }).waitFor();
      assert.equal(await pending.count(), 0);
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
    }
    assert.deepEqual(errors, []);
  });
}

test('confirmed takeover preserves draft and makes human ownership visible', async (t) => {
  const { page, errors } = await fixture(t);
  await page.getByPlaceholder('Write a reply').fill('Keep this draft.');
  await page.getByRole('button', { name: 'Take over ticket', exact: true }).click();
  await page.getByRole('heading', { name: 'A technician owns this ticket' }).waitFor();
  assert.equal(await page.locator('#reply-box').inputValue(), 'Keep this draft.');
  assert.equal(await page.getByRole('button', { name: 'Take over ticket' }).count(), 0);
  assert.deepEqual(errors, []);
});

test('an alert that recovered by itself keeps its heading and time refusal after a staff edit', async (t) => {
  const recovered = execFileSync('php', ['-r', `require $argv[1]; echo westy_workflow_card([
    'ticket_id'=>42,'workflow_key'=>'22222222-2222-4222-8222-222222222222','state'=>'closed_self_recovered',
    'closed_at'=>'2026-11-30 01:00:00','alert_resolved_at'=>'2026-11-30 00:45:00','evidence_sha256'=>str_repeat('a',64),
    'job_id'=>null,'summary'=>'The alert cleared.']);`, path.join(ROOT, 'app/lib/westy_workflow.php')], { encoding: 'utf8' });
  const message = 'This ticket was closed without action and cannot receive time entries. Log the work on a new ticket.';
  const edit = '<button type="button" class="rail-btn" data-action="assignee" data-id="42">Assign to me</button>';
  const html = PAGE.replace(card, recovered + edit).replace('</textarea>', '</textarea><label id="timer-log-chip">Log time</label>');
  const { page, errors } = await fixture(t, { width: 390, html, actionResult: { time_entry_refusal: message } });
  const workflow = page.locator('.westy-workflow-card');
  assert.equal(await workflow.getByRole('heading', { name: 'Alert recovered by itself' }).count(), 1);
  await page.getByRole('button', { name: 'Assign to me' }).click();
  await page.getByText('Fixture technician', { exact: true }).waitFor();
  assert.equal(await workflow.getByRole('heading', { name: 'Alert recovered by itself' }).count(), 1);
  assert.equal(await workflow.getAttribute('data-workflow-state'), 'closed_self_recovered');
  await workflow.getByText('Self-recovery evidence').click();
  assert.equal(await workflow.getByText('Alert recovered 2026-11-30 00:45:00 UTC').isVisible(), true);
  assert.equal(await workflow.getByRole('link', { name: 'Review time & billing' }).count(), 0);
  assert.equal(await page.locator('#reply-form').getByText(message, { exact: true }).isVisible(), true);
  assert.equal(await page.locator('#timer-log-chip').isVisible(), false);
  assert.deepEqual(errors, []);
});

test('a staff edit keeps the read-only closure visible on the ticket', async (t) => {
  const edit = '<button type="button" class="rail-btn" data-action="assignee" data-id="42">Assign to me</button>';
  const { page, errors } = await fixture(t, { width: 390, html: PAGE.replace(card, closed + edit) });
  const workflow = page.locator('.westy-workflow-card');
  await workflow.getByText('No action was needed. A read-only check found this alert is normal for this computer.').waitFor();
  assert.equal(await workflow.getByRole('link', { name: 'Review time & billing' }).count(), 0);
  await page.getByRole('button', { name: 'Assign to me' }).click();
  await page.getByText('Fixture technician', { exact: true }).waitFor();
  assert.equal(await workflow.getAttribute('data-workflow-state'), 'closed_no_action');
  assert.equal(await workflow.getByRole('heading', { name: 'Closed without action' }).count(), 1);
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
  assert.deepEqual(errors, []);
});

test('a staff edit on a stale working card shows the recorded no-action closure and keeps the draft', async (t) => {
  const message = 'This ticket was closed without action and cannot receive time entries. Log the work on a new ticket.';
  const html = PAGE.replace('</textarea>', '</textarea><label id="timer-log-chip">Log time</label>')
    .replace('</main>', '<aside aria-label="Details"><button type="button" id="timer-btn" data-id="42">Start timer</button></aside></main>');
  const { page, errors } = await fixture(t, { html, actionResult: { status: 'resolved', closed_workflow_card: closed, time_entry_refusal: message } });
  await page.getByPlaceholder('Write a reply').fill('Keep my unfinished note.');
  await page.getByRole('button', { name: 'Take over ticket', exact: true }).click();
  await page.getByText('Fixture technician', { exact: true }).waitFor();
  const workflow = page.locator('.westy-workflow-card');
  assert.equal(await workflow.getAttribute('data-workflow-state'), 'closed_no_action');
  assert.equal(await workflow.getByText('The check found the expected setting.').count(), 1);
  assert.equal(await workflow.getByRole('link', { name: 'Review time & billing' }).count(), 0);
  assert.equal(await page.locator('#reply-box').inputValue(), 'Keep my unfinished note.');
  assert.equal(await page.locator('#timer-btn').isVisible(), false);
  assert.equal(await page.locator('#timer-log-chip').isVisible(), false);
  await page.locator('#thread').getByText(message, { exact: true }).waitFor({ timeout: 4000 });
  assert.equal(await page.locator('#reply-form').getByText(message, { exact: true }).isVisible(), true);
  assert.equal(await page.getByRole('complementary', { name: 'Details' }).getByText(message, { exact: true }).isVisible(), true);
  await page.keyboard.press('e');
  assert.equal(await page.evaluate(() => localStorage.getItem('safeharbor.timer.v2.1:1')), null);
  assert.deepEqual(errors, []);
});

test('a terminal timer refusal from another tab withdraws retry on a stale ticket page', async (t) => {
  const message = 'This ticket was closed without action and cannot receive time entries. Log the work on a new ticket.';
  const html = PAGE.replace('</textarea>', '</textarea><label id="timer-log-chip">Log time</label>')
    .replace('</main>', '<aside aria-label="Details"><button id="timer-btn" data-id="42">Start timer</button></aside></main>');
  const { page, errors } = await fixture(t, { html });
  await page.evaluate((refusal) => {
    const key = 'safeharbor.timer.v2.1:1';
    localStorage.setItem(key, JSON.stringify({ tenantId: 1, userId: 1, ticketId: 42, entryKey: 'timer:already-refused',
      state: 'stopped', startedAt: 1000, endedAt: 601000, timeRefusal: refusal }));
    window.dispatchEvent(new StorageEvent('storage', { key }));
  }, message);
  assert.equal(await page.locator('#timer-btn').isVisible(), false);
  assert.equal(await page.locator('#reply-form').getByText(message, { exact: true }).isVisible(), true);
  assert.deepEqual(errors, []);
});

test('failed takeover retains working state and offers a retry', async (t) => {
  const { page, errors } = await fixture(t, { failure: true });
  await page.getByRole('button', { name: 'Take over ticket', exact: true }).click();
  await page.getByText("Couldn't save — check your connection.", { exact: true }).waitFor();
  assert.equal(await page.locator('.westy-workflow-card').getAttribute('data-workflow-state'), 'working');
  assert.equal(await page.getByRole('button', { name: 'Take over ticket', exact: true }).isEnabled(), true);
  assert.deepEqual(errors, []);
});

test('phone workflow fits and Reply keeps the truthful no-contact explanation', async (t) => {
  const { page, errors } = await fixture(t, { width: 390 });
  await page.getByRole('button', { name: 'Internal note', exact: true }).click();
  await page.getByRole('button', { name: 'Reply', exact: true }).click();
  assert.equal(await page.locator('#composer-hint').innerText(), 'No client contact is attached. Replies are saved on this ticket.');
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
  const link = await page.getByRole('link', { name: 'Open troubleshooting' }).getAttribute('href');
  assert.equal(link, 'https://support.8westit.com/westy_diag.php?workflow=22222222-2222-4222-8222-222222222222');
  assert.deepEqual(errors, []);
});

const GRANT_KEY = '88888888-8888-4888-8888-888888888888';
function grantCard(control, state = 'needs_human', key = '') {
  return execFileSync('php', ['-r', `require $argv[1]; echo westy_workflow_card(['ticket_id'=>42,'workflow_key'=>'22222222-2222-4222-8222-222222222222','state'=>$argv[3],'summary'=>'Earlier commands were not dispatched.','grant_control'=>$argv[2],'grant_key'=>$argv[4],'grant_version'=>2]);`, path.join(ROOT, 'app/lib/westy_workflow.php'), control, state, key], { encoding: 'utf8' });
}
function grantPage(control, state, key) {
  return PAGE.replace(card, grantCard(control, state, key)).replace('<span data-assignee>Westy</span>', '<span data-assignee>Fixture technician</span>');
}
async function grantFixture(t, { width = 1280, lost = false, stale = false, conflict = false, accepted = false } = {}) {
  const browser = await chromium.launch({ headless: true });
  t.after(() => browser.close());
  const page = await browser.newPage({ viewport: { width, height: 900 } });
  const errors = [], requests = [], dialogs = [];
  let control = stale ? 'cancel' : 'create', state = stale ? 'human_owned' : 'needs_human', key = stale ? GRANT_KEY : '';
  page.on('pageerror', e => errors.push(e.message));
  page.on('dialog', async dialog => { dialogs.push(dialog.message()); await dialog.dismiss(); });
  await page.route('http://safeharbor.test/**', async route => {
    const req = route.request();
    if (req.url().includes('/api/westy_workflow_grant.php')) {
      const body = req.postDataJSON(); requests.push(body);
      assert.equal(req.headers()['x-csrf'], 'fixture');
      assert.equal(body.ticket_id, 42);
      assert.equal(body.workflow_key, '22222222-2222-4222-8222-222222222222');
      assert.equal(body.expected_version, 2);
      assert.match(body.grant_key, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
      if (conflict) return route.fulfill({ status: 409, contentType: 'application/json', body: JSON.stringify({ ok: false, error: 'version_conflict' }) });
      control = body.action === 'create' ? 'cancel' : (stale ? '' : 'create'); key = body.grant_key;
      if (accepted) { control = ''; state = 'working'; }
      if (lost && requests.length === 1) return route.abort('failed');
      return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, ...body, assignee_id: 1,
        grant_state: body.action === 'create' ? 'pending' : 'cancelled', created_at: '2026-11-03T00:00:00Z', cancelled_at: body.action === 'cancel' ? '2026-11-03T00:01:00Z' : null }) });
    }
    if (req.url().includes('/api/ticket_action.php')) {
      assert.equal(accepted, true, 'grant must not invoke ordinary ticket assignment');
      assert.deepEqual(req.postDataJSON(), { id: '42', field: 'assignee', value: 'me' });
      return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, toast: 'Assigned to you', chip: 'In Progress', pri: 'Normal', sla: 'On track', assignee_html: 'Fixture technician' }) });
    }
    if (req.url().includes('/api/')) return route.fulfill({ contentType: 'application/json', body: '{"ok":true}' });
    return route.fulfill({ contentType: 'text/html', body: grantPage(control, state, key) });
  });
  await page.goto('http://safeharbor.test/ticket.php?id=42');
  await page.getByPlaceholder('Write a reply').fill('Keep the technician draft.');
  return { page, requests, errors, dialogs };
}

for (const width of [1280, 390]) {
  test(`assignee grant and cancellation preserve ownership and draft at ${width}px`, async t => {
    const { page, requests, errors, dialogs } = await grantFixture(t, { width });
    await page.getByRole('button', { name: 'Return to Westy', exact: true }).click();
    await page.getByRole('button', { name: 'Cancel return request', exact: true }).waitFor();
    assert.equal(await page.locator('.westy-workflow-card').getAttribute('data-workflow-state'), 'needs_human');
    assert.equal(await page.locator('[data-assignee]').innerText(), 'Fixture technician');
    assert.equal(await page.locator('#reply-box').inputValue(), 'Keep the technician draft.');
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
    if (process.env.SAFEHARBOR_GRANT_SHOTS) {
      await mkdir(process.env.SAFEHARBOR_GRANT_SHOTS, { recursive: true });
      await page.screenshot({ path: path.join(process.env.SAFEHARBOR_GRANT_SHOTS, `safeharbor-grant-${width}.png`), fullPage: true });
    }
    await page.getByRole('button', { name: 'Cancel return request', exact: true }).click();
    await page.getByRole('button', { name: 'Return to Westy', exact: true }).waitFor();
    assert.equal(requests.length, 2);
    assert.equal(requests[0].grant_key, requests[1].grant_key);
    assert.equal(requests[1].action, 'cancel');
    assert.equal(await page.locator('#reply-box').inputValue(), 'Keep the technician draft.');
    assert.deepEqual(dialogs, []);
    assert.deepEqual(errors, []);
  });
}

test('lost create response retries exact intent then reads current card', async t => {
  const { page, requests, errors } = await grantFixture(t, { lost: true });
  await page.getByRole('button', { name: 'Return to Westy', exact: true }).click();
  await page.getByText('The request could not be confirmed. Retry to check the same request. Your draft is unchanged.', { exact: true }).waitFor();
  await page.getByRole('button', { name: 'Return to Westy', exact: true }).click();
  await page.getByRole('button', { name: 'Cancel return request', exact: true }).waitFor();
  assert.deepEqual(requests[0], requests[1]);
  assert.equal(await page.locator('#reply-box').inputValue(), 'Keep the technician draft.');
  assert.deepEqual(errors, []);
});

test('original creator cancels stale grant using original version', async t => {
  const { page, requests, errors } = await grantFixture(t, { stale: true });
  await page.getByRole('button', { name: 'Cancel return request', exact: true }).click();
  await page.waitForFunction(() => !document.querySelector('[data-workflow-grant]'));
  assert.equal(requests[0].grant_key, GRANT_KEY);
  assert.equal(requests[0].expected_version, 2);
  assert.equal(await page.locator('.westy-workflow-card').getAttribute('data-workflow-state'), 'human_owned');
  assert.equal(await page.locator('#reply-box').inputValue(), 'Keep the technician draft.');
  assert.deepEqual(errors, []);
});

test('conflict never paints grant intent as ownership transfer', async t => {
  const { page, errors } = await grantFixture(t, { conflict: true });
  await page.getByRole('button', { name: 'Return to Westy', exact: true }).click();
  await page.getByText('The request no longer matches this workflow. Refresh the ticket to review its current state.', { exact: true }).waitFor();
  assert.equal(await page.locator('.westy-workflow-card').getAttribute('data-workflow-state'), 'needs_human');
  assert.equal(await page.locator('[data-assignee]').innerText(), 'Fixture technician');
  assert.deepEqual(errors, []);
});

test('fresh accepted card keeps ordinary takeover working without reloading the draft', async t => {
  const { page, requests, errors } = await grantFixture(t, { accepted: true });
  await page.getByRole('button', { name: 'Return to Westy', exact: true }).click();
  await page.getByRole('button', { name: 'Take over ticket', exact: true }).waitFor();
  await page.getByRole('button', { name: 'Take over ticket', exact: true }).click();
  await page.getByRole('heading', { name: 'A technician owns this ticket' }).waitFor();
  assert.equal(requests.length, 1);
  assert.equal(await page.locator('#reply-box').inputValue(), 'Keep the technician draft.');
  assert.deepEqual(errors, []);
});
