import {test} from 'node:test';
import assert from 'node:assert/strict';
import {randomBytes} from 'node:crypto';
import {readFile} from 'node:fs/promises';
import {runInNewContext} from 'node:vm';

const source = await readFile(new URL('../../app/public/assets/js/desktop-handoff.js', import.meta.url), 'utf8');
async function page(reply, hasProof = true, hasCookie = true, kept) {
  const proof = randomBytes(32).toString('hex');
  const root = {dataset: {handoff: 'h', csrf: 'c', resume: hasCookie ? '1' : undefined}};
  const status = {}, notice = {hidden: true, set textContent(value) {
    this.visibleAtUpdate = !this.hidden;
    this.text = value;
  }, get textContent() { return this.text; }}, calls = [], timers = [];
  const state = {calls, status, notice, reloads: 0};
  let now = 0;
  runInNewContext(source, {
    document: {getElementById: id => ({'desktop-handoff': root, 'desktop-handoff-status': status, 'desktop-handoff-notice': notice})[id]},
    window: {addEventListener() {}}, Date: {now: () => now}, AbortSignal,
    history: {replaceState() {}}, location: {hash: hasProof ? '#companion=' + proof : '', reload() { state.reloads++; }},
    setTimeout(fn, ms) { timers.push({fn, at: now + ms}); },
    async fetch(url, options) {
      const input = JSON.parse(options.body);
      calls.push({input, now, csrf: options.headers['X-Portal-CSRF']});
      return {ok: true, json: async () => input.resume ? {ok: true, ready: reply === 'done', resume: reply, kept} : {ok: true, ready: false}};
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
  }
});
test('a refusal preserves ordinary polling and reconnect stops it', async () => {
  const p = await page('no', true, true, false);
  await p.advance(3000);
  assert.equal(p.notice.hidden, false);
  assert.equal(p.notice.visibleAtUpdate, true);
  assert.equal(p.notice.textContent, "This computer's saved sign-in has ended. Sign in again to continue.");
  assert.equal(p.calls.filter(c => c.input.resume).length, 1);
  assert.ok(p.calls.some(c => !c.input.resume));
  const reconnect = await page('reconnect');
  await reconnect.advance(30000);
  assert.equal(reconnect.calls.length, 1);
  assert.equal(reconnect.status.textContent, 'Westy needs to reconnect. Choose Reconnect Westy.');
});
test('a refusal without a record outcome continues ordinary sign-in silently', async () => {
  const p = await page('no');
  await p.advance(3000);
  assert.equal(p.notice.hidden, true);
  assert.equal(p.notice.textContent, undefined);
  assert.ok(p.calls.some(c => !c.input.resume));
});
test('a retained sign-in offers browser approval without an end notice', async () => {
  const p = await page('no', true, true, true);
  await p.advance(3000);
  assert.equal(p.notice.hidden, true);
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
test('temporary failure keeps ordinary approval working and retries every 15 seconds for four minutes only', async () => {
  const p = await page('later');
  assert.equal(p.status.textContent, "Westy can't check your sign-in right now. Trying again.");
  await p.advance(300000);
  assert.deepEqual(p.calls.filter(c => c.input.resume).map(c => c.now), Array.from({length: 16}, (_, i) => i * 15000));
  assert.ok(p.calls.some(c => !c.input.resume && c.now < 15000));
  assert.ok(p.calls.some(c => !c.input.resume && c.now > 240000));
});
