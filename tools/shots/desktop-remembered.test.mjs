import {test} from 'node:test';
import assert from 'node:assert/strict';
import {randomBytes} from 'node:crypto';
import {readFile} from 'node:fs/promises';
import {runInNewContext} from 'node:vm';
import {chromium} from 'playwright';

const source = await readFile(new URL('../../app/public/assets/js/desktop-handoff.js', import.meta.url), 'utf8');
async function page(reply, hasProof = true, hasCookie = true, kept, wait, expires = 1500, initial) {
  const proof = randomBytes(32).toString('hex');
  const root = {dataset: {handoff: 'h', csrf: 'c', resume: hasCookie ? '1' : undefined, expiresIn: initial},
    querySelectorAll: () => [signin]};
  const status = {}, notice = {hidden: true, set textContent(value) {
    this.visibleAtUpdate = !this.hidden;
    this.text = value;
  }, get textContent() { return this.text; }}, calls = [], timers = [];
  const signin = {hidden: false, removeAttribute(name) { this.removed = name; }};
  const escape = {hidden: true, addEventListener(type, fn) { this[type] = fn; }};
  const state = {calls, status, notice, signin, escape, reloads: 0};
  let now = 0;
  runInNewContext(source, {
    document: {getElementById: id => ({'desktop-handoff': root, 'desktop-handoff-status': status, 'desktop-handoff-notice': notice,
      'desktop-handoff-signin': hasCookie ? signin : null, 'desktop-handoff-escape': hasCookie ? escape : null})[id]},
    window: {addEventListener() {}}, Date: {now: () => now},
    AbortSignal: {timeout(ms) { state.timeout = ms; return AbortSignal.timeout(ms); }},
    history: {replaceState() {}}, location: {hash: hasProof ? '#companion=' + proof : '', reload() { state.reloads++; }},
    setTimeout(fn, ms) { timers.push({fn, at: now + ms}); timers.sort((a,b) => a.at - b.at); },
    async fetch(url, options) {
      const input = JSON.parse(options.body);
      calls.push({input, now, csrf: options.headers['X-Portal-CSRF']});
      if (typeof reply === 'function') return reply(input, now);
      return {status: 200, ok: true, json: async () => ({ok: true, ready: !!input.resume && reply === 'done',
        expires_in: expires === null ? null : Math.max(0, expires - Math.floor(now / 1000)),
        ...(input.resume ? {resume: reply, kept, wait} : {})})};
    }
  });
  state.advance = async ms => {
    const end = now + ms;
    while (timers.length && timers[0].at <= end) {
      const timer = timers.shift();
      now = timer.at;
      await timer.fn();
    }
    now = end;
  };
  await new Promise(resolve => setImmediate(resolve));
  return state;
}

const unavailable = () => { throw new TypeError('unavailable'); };
const retrying = "Westy can't check your sign-in right now. Trying again.";
const expiredMessage = 'Connection expired. Reconnect from the Westy icon in your system tray or menu bar.';
for (const [name, failure] of [
  ['rejected fetch', unavailable],
  ['timeout', () => { throw new DOMException('timeout', 'TimeoutError'); }],
  ['503', () => ({status: 503, ok: false, json: async () => ({ok: false, expires_in: 0})})],
  ['non-200 success status', () => ({status: 202, ok: true, json: async () => ({ok: true, resume: 'no'})})]
]) test(`${name} keeps checking and ordinary polls do not postpone the next restore`, async () => {
  const p = await page(failure);
  assert.ok(p.signin.hidden && p.escape.hidden && p.notice.hidden);
  assert.equal(p.status.textContent, retrying);
  await p.advance(15000);
  assert.deepEqual(p.calls.filter(c => c.input.resume).map(c => c.now), [0, 15000]);
  assert.deepEqual(p.calls.filter(c => !c.input.resume).map(c => c.now), Array.from({length: 9}, (_, i) => (i + 1) * 1500));
  assert.ok(p.signin.hidden && p.notice.hidden);
  assert.equal(p.status.textContent, retrying);
  await p.advance(5000);
  assert.equal(p.escape.hidden, false);
});
for (const checking of [true, false]) test(`initial handoff time bounds failed polls with checking ${checking}`, async () => {
  for (const [initial, seconds] of [['37', 37], ['0', 0], [undefined, 300], ['', 300], ['-1', 300], ['12x', 300], ['1.5', 300], ['1501', 300]]) {
    const p = await page(unavailable, checking, checking, undefined, undefined, undefined, initial);
    if (seconds) {
      await p.advance(seconds * 1000 - 1);
      assert.equal(p.signin.hidden, checking);
      assert.notEqual(p.status.textContent, expiredMessage);
      await p.advance(1);
    }
    assert.equal(p.status.textContent, expiredMessage);
    assert.ok(p.signin.hidden && p.escape.hidden);
    const count = p.calls.length;
    assert.equal(count, Math.ceil(seconds / 1.5));
    await p.advance(900000);
    assert.equal(p.calls.length, count);
    assert.ok(p.signin.hidden && p.escape.hidden);
  }
});
test('a pending request cannot outlast the remaining handoff time', async () => {
  for (const checking of [true, false]) {
    const p = await page(() => new Promise(() => {}), checking, checking, undefined, undefined, undefined, '3');
    assert.equal(p.timeout, 3000);
  }
});
test('replies without remaining time preserve checking and the last known deadline', async () => {
  const p = await page((input, now) => ({status: 200, ok: true, json: async () => ({
    ok: true, ready: false, ...(now === 0 ? {expires_in: 32} : {}),
    ...(input.resume ? {resume: 'later', wait: 15} : {})
  })}));
  await p.advance(31999);
  assert.ok(p.signin.hidden && !p.escape.hidden);
  assert.equal(p.status.textContent, retrying);
  assert.deepEqual(p.calls.filter(c => c.input.resume).map(c => c.now), [0, 15000, 30000]);
  await p.advance(1);
  assert.equal(p.status.textContent, expiredMessage);
});
test('only a cookie and fragment together start a resume, success reloads once', async () => {
  const p = await page('done');
  assert.equal(p.calls[0].input.resume, true);
  assert.match(p.calls[0].input.companion_proof, /^[a-f0-9]{64}$/);
  assert.equal(p.calls[0].csrf, 'c');
  assert.equal(p.reloads, 1);
  for (const args of [[false, true], [true, false]]) {
    const ordinary = await page('done', ...args);
    assert.equal(ordinary.calls[0].input.resume, undefined);
    assert.equal(ordinary.reloads, 0);
    assert.equal(ordinary.signin.hidden, false);
    assert.equal(ordinary.notice.hidden, true);
  }
});
test('a refusal preserves ordinary polling and reconnect stops it', async () => {
  const p = await page('no', true, true, false);
  await p.advance(3000);
  assert.equal(p.notice.hidden, false);
  assert.equal(p.notice.visibleAtUpdate, true);
  assert.equal(p.signin.hidden, false);
  assert.equal(p.notice.textContent, "This computer's saved sign-in has ended. Sign in again to continue.");
  assert.equal(p.calls.filter(c => c.input.resume).length, 1);
  assert.ok(p.calls.some(c => !c.input.resume));
  const reconnect = await page('reconnect');
  await reconnect.advance(30000);
  assert.equal(reconnect.calls.length, 1);
  assert.ok(reconnect.signin.hidden && reconnect.escape.hidden);
  assert.equal(reconnect.status.textContent, 'Westy needs to reconnect. Choose Reconnect Westy.');
});
test('a refusal without a record outcome continues ordinary sign-in silently', async () => {
  const p = await page('no');
  await p.advance(3000);
  assert.equal(p.notice.hidden, true);
  assert.equal(p.notice.textContent, undefined);
  assert.ok(p.calls.some(c => !c.input.resume));
});
test('incomplete retry instructions return to ordinary sign-in', async () => {
  for (const p of [await page('later'), await page('later', true, true, undefined, 15, null), await page('unknown')]) {
    await p.advance(61000);
    assert.ok(!p.signin.hidden && p.escape.hidden && p.notice.hidden);
    assert.equal(p.calls.filter(c => c.input.resume).length, 1);
  }
});
test('a retained sign-in offers browser approval without an end notice', async () => {
  const p = await page('no', true, true, true);
  await p.advance(3000);
  assert.equal(p.signin.hidden, false);
  assert.equal(p.notice.hidden, false);
  assert.equal(p.notice.textContent, "Westy couldn't use this computer's saved sign-in. Sign in to continue.");
  assert.ok(p.calls.some(c => !c.input.resume));
});
test('the restored account is announced and closing the notice focuses the workspace', () => {
  let close, removed = false, focused = false;
  const elements = {
    'desktop-remembered-notice': {remove() { removed = true; }},
    'desktop-remembered-status': {textContent: '', dataset: {message: 'Signed in.'}},
    'desktop-remembered-close': {addEventListener(type, fn) { close = fn; }},
    'portal-content': {focus() { focused = true; }}
  };
  runInNewContext(source, {document: {getElementById: id => elements[id]}, requestAnimationFrame: fn => fn()});
  assert.equal(elements['desktop-remembered-status'].textContent, 'Signed in.');
  close();
  assert.ok(removed && focused);
});
for (const [reply, wait] of [['later', 15], ['no', 60]]) test(`checking retries every ${wait} seconds for 15 minutes only`, async () => {
  const p = await page(reply, true, true, true, wait);
  assert.equal(p.signin.removed, 'data-wait');
  assert.ok(p.signin.hidden && p.notice.hidden);
  assert.equal(p.status.textContent, "Westy can't check your sign-in right now. Trying again.");
  await p.advance(19999);
  assert.ok(p.escape.hidden);
  await p.advance(1);
  assert.equal(p.escape.hidden, false);
  await p.advance(879999);
  assert.ok(p.signin.hidden && p.notice.hidden);
  await p.advance(3001);
  assert.ok(!p.signin.hidden && !p.notice.hidden && p.escape.hidden);
  assert.equal(p.notice.textContent, "Westy still can't check your saved sign-in. Sign in to continue.");
  assert.deepEqual(p.calls.filter(c => c.input.resume).map(c => c.now), Array.from({length: 900 / wait}, (_, i) => i * wait * 1000));
  assert.ok(p.calls.some(c => !c.input.resume && c.now < 15000));
  assert.ok(p.calls.some(c => !c.input.resume && c.now > 900000));
});
test('browser choice ends retries and expiry ends checking', async () => {
  const p = await page('later', true, true, undefined, 15);
  await p.advance(20000);
  p.escape.click();
  await p.advance(15000);
  assert.ok(!p.signin.hidden && p.escape.hidden && !p.calls.at(-1).input.resume);
  assert.equal(p.calls.filter(c => c.input.resume).length, 2);
  const expired = await page('later', true, true, undefined, 15, 3);
  await expired.advance(30000);
  assert.ok(expired.signin.hidden && expired.escape.hidden);
  assert.equal(expired.status.textContent, 'Connection expired. Reconnect from the Westy icon in your system tray or menu bar.');
});
test('without script the sign-in appears at 30 seconds and the notice has paragraph spacing', async () => {
  const browser = await chromium.launch();
  try {
    const tab = await browser.newPage({reducedMotion: 'reduce', viewport: {width: 760, height: 360}});
    await tab.setContent(`<!doctype html><html data-motion="system"><body><main id="desktop-handoff" class="page page-narrow">
      <h1>Connect Westy</h1>
      <p id="desktop-handoff-notice" role="status" hidden></p>
      <p id="desktop-handoff-status" role="status">Signing you in…</p>
      <a id="desktop-handoff-escape" class="btn-link" hidden href="#">Sign in with your browser instead</a>
      <div id="desktop-handoff-signin" data-wait>
        <p>Sign in with 8 West ID in your browser to connect this Westy window. Your saved computer tool permissions apply to the work you request.</p>
        <a class="btn-primary" href="#">Continue in your browser</a>
      </div></main></body></html>`);
    for (const file of ['app','portal','portal-devices','portal-workspace']) {
      await tab.addStyleTag({content: await readFile(new URL(`../../app/public/assets/css/${file}.css`, import.meta.url), 'utf8')});
    }
    const block = tab.locator('#desktop-handoff-signin');
    await block.evaluate(el => { const [animation] = el.getAnimations(); animation.pause(); animation.currentTime = 29999; });
    assert.equal(await block.isVisible(), false);
    await block.evaluate(el => { el.getAnimations()[0].currentTime = 30000; });
    assert.equal(await block.isVisible(), true);
    const escape = tab.locator('#desktop-handoff-escape');
    assert.equal(await escape.isVisible(), false);
    await escape.evaluate(el => { el.hidden = false; });
    assert.ok((await escape.boundingBox()).height >= 44);
    await escape.evaluate(el => { el.hidden = true; });
    await tab.locator('#desktop-handoff-notice').evaluate(el => {
      el.hidden = false;
      el.textContent = "This computer's saved sign-in has ended. Sign in again to continue.";
    });
    await tab.locator('#desktop-handoff-status').evaluate(el => { el.textContent = 'Waiting for sign-in to finish.'; });
    const gaps = await tab.locator('p').evaluateAll(nodes => nodes.map(el => parseFloat(getComputedStyle(el).marginBottom)));
    assert.ok(gaps[0] > 0 && gaps.every(gap => gap === gaps[0]));
    if (process.env.DESKTOP_HANDOFF_SHOT) await tab.screenshot({path: process.env.DESKTOP_HANDOFF_SHOT});
  } finally { await browser.close(); }
});
