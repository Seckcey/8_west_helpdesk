import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(new URL('../../tools/shots/package.json', import.meta.url));
const { chromium } = require(process.env.SAFEHARBOR_TEST_PLAYWRIGHT || 'playwright');
const fixture = fileURLToPath(new URL('./portal_frontera_preview.php', import.meta.url));
const assets = fileURLToPath(new URL('../public/assets/', import.meta.url));
const origin = 'http://127.0.0.1:18746';
const endpoint = '/portal/frontera.php';
const handle = '4c'.repeat(16);
const session = 'A'.repeat(21) + 'Q';
const viewerKey = 'A'.repeat(42) + 'E';
const loadFailure = 'The remote viewer couldn’t load. Return to Your devices to try again.';
const preConnectCancel = 'Connection cancelled. Return to Your devices to try again.';
const stopUnconfirmed = 'This browser closed the connection. We couldn’t confirm that it ended on the computer.';
const moduleFailures = new Map([
  ['missing module', { status: 404, body: '' }],
  ['HTML module', { contentType: 'text/html', body: '<p>Viewer unavailable</p>' }],
  ['broken module', { contentType: 'text/javascript', body: 'export function {' }],
  ['invalid export', { contentType: 'text/javascript', body: 'export const startManagedViewer = null;' }],
  ['unused cleanup failure', { contentType: 'text/javascript', body: 'export const unrelated = true;' }],
]);
const heldImports = ['module timeout', 'cancel during import', 'pagehide during import'];
const types = { '.css': 'text/css', '.js': 'text/javascript', '.svg': 'image/svg+xml', '.ico': 'image/x-icon',
  '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2' };
const csp = "default-src 'none'; style-src 'self'; img-src 'self'; script-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'";

// The installed viewer owns the overlay. This fixture reproduces its mount, local teardown and previous-page restore.
const managedViewer = [
  'window.fixtureViewerImports = (window.fixtureViewerImports ?? 0) + 1;',
  'export function startManagedViewer(credentials, name, onStop) {',
  '  if (Object.keys(credentials).sort().join(",") !== "session,viewer_key"',
  '    || credentials.session !== "' + session + '" || credentials.viewer_key !== "' + viewerKey + '"',
  '    || name !== "Project room workstation") throw new Error("Unexpected viewer contract.");',
  '  const main = document.querySelector("main");',
  '  main.hidden = true;',
  '  main.inert = true;',
  '  const dialog = document.createElement("section");',
  '  dialog.id = "frontera-managed";',
  '  dialog.setAttribute("role", "dialog");',
  '  dialog.setAttribute("aria-label", "Remote viewer");',
  '  dialog.innerHTML = "<p role=\\"status\\">Picture ready</p><button>Fit</button><button>Full screen</button><button>Stop session</button>";',
  '  document.body.prepend(dialog);',
  '  window.fixtureViewerMounts = (window.fixtureViewerMounts ?? 0) + 1;',
  '  function stop() {',
  '    if (dialog.getAttribute("role") !== "dialog") return;',
  '    window.fixtureViewerStops = (window.fixtureViewerStops ?? 0) + 1;',
  '    dialog.setAttribute("role", "region");',
  '    dialog.textContent = "Viewer transport closed.";',
  '    main.hidden = false;',
  '    main.inert = false;',
  '    onStop();',
  '  }',
  '  dialog.querySelector("button:last-child").addEventListener("click", stop);',
  '  return { stop };',
  '}',
].join('\n');

async function until(condition) {
  for (let i = 0; i < 200; i++) {
    if (condition()) return;
    await new Promise(resolve => setTimeout(resolve, 15));
  }
  assert.fail('The expected request did not arrive.');
}

test('Employee remote viewer polls, tears down locally, and reports remote receipts', async t => {
  const browser = await chromium.launch({ headless: true, args: ['--disable-background-networking'] });
  try {
    const preConnectCases = [...moduleFailures.keys(), ...heldImports];
    for (const scenario of [
      'confirmation', 'pagehide', 'revocation', 'expiry', 'late viewer', 'bad viewer', 'late connect', ...preConnectCases,
    ]) {
      await t.test(scenario, { timeout: 20000 }, async () => {
        const beforeConnect = preConnectCases.includes(scenario);
        const moduleHeld = ['confirmation', 'late connect', ...heldImports].includes(scenario);
        const mobile = scenario === 'confirmation';
        const page = await browser.newPage({ viewport: { width: mobile ? 390 : 1440, height: 900 } });
        const posts = [];
        const forms = [];
        const errors = [];
        const viewerCookies = [];
        const order = [];
        const { promise: moduleAllowed, resolve: allowModule } = Promise.withResolvers();
        const { promise: lateStopAllowed, resolve: allowLateStop } = Promise.withResolvers();
        let allowLateReply;
        const replyAllowed = new Promise(resolve => { allowLateReply = resolve; });
        const replied = [];
        const actionCount = action => posts.filter(receipt => receipt.body.action === action).length;
        page.on('pageerror', error => errors.push(error.name));
        try {
          await page.context().addCookies([{ name: 'safeharbor_portal', value: 'disposable-session', domain: '127.0.0.1',
            path: '/portal', sameSite: 'Lax', httpOnly: true, secure: false }]);
          await page.clock.install();
          await page.route('**/*', async route => {
            const request = route.request();
            const url = new URL(request.url());
            if (url.origin !== origin) return route.abort();
            const html = scene => execFileSync('php', [fixture, scene, mobile ? 'dark' : 'light'], { encoding: 'utf8' });
            if (request.method() === 'GET' && url.pathname === '/portal/devices.php') {
              return route.fulfill({ contentType: 'text/html', headers: { 'Content-Security-Policy': csp },
                body: html(url.searchParams.get('fixture') || 'connect') });
            }
            if (url.pathname === '/frontera/managed.js') {
              order.push(request.method() === 'GET' && url.search === '' ? 'module' : 'unexpected module request');
              viewerCookies.push((await request.allHeaders()).cookie ?? '');
              if (moduleHeld) await moduleAllowed;
              return route.fulfill(moduleFailures.get(scenario) ?? { contentType: 'text/javascript', body: managedViewer });
            }
            if (request.method() === 'POST' && url.pathname === endpoint) {
              const headers = await request.allHeaders();
              const onPortal = (headers.cookie ?? '').includes('safeharbor_portal=disposable-session');
              if (headers['content-type'] === 'application/x-www-form-urlencoded') {
                order.push('form');
                forms.push({ body: Object.fromEntries(new URLSearchParams(request.postData())), onPortal, query: url.search });
                return route.fulfill({ contentType: 'text/html', headers: { 'Content-Security-Policy': csp }, body: html('launch') });
              }
              const body = request.postDataJSON();
              posts.push({ body, csrf: headers['x-portal-csrf'], type: headers['content-type'], onPortal, query: url.search });
              order.push(body.action);
              const json = result => route.fulfill({ json: { ok: true, result } });
              if (body.action === 'wfh_connect') {
                if (scenario === 'late connect') await replyAllowed;
                await json({ state: 'pending' }).catch(() => {});
                replied.push('connect');
                return;
              }
              if (body.action === 'wfh_progress') {
                if (actionCount('wfh_progress') === 1) return json({ state: 'authorized' });
                if (scenario === 'revocation') return route.fulfill({ status: 401, json: { ok: false } });
                if (scenario === 'expiry') await replyAllowed;
                await json({ state: 'authorized' }).catch(() => {});
                replied.push('progress');
                return;
              }
              if (body.action === 'wfh_viewer') {
                if (scenario === 'late viewer') await replyAllowed;
                const key = scenario === 'bad viewer' ? viewerKey + '=' : viewerKey;
                await json({ state: 'authorized', session, viewer_key: key }).catch(() => {});
                replied.push('viewer');
                return;
              }
              if (body.action === 'wfh_stop') {
                if (beforeConnect) {
                  if (scenario === 'unused cleanup failure') await route.fulfill({ status: 503, json: { ok: false } });
                  else await json({ state: 'cancelled' });
                  replied.push('unused cleanup');
                  return;
                }
                if (scenario === 'late connect') {
                  await lateStopAllowed;
                  await json({ state: 'stop_unconfirmed' });
                  replied.push('uncertain stop');
                  return;
                }
                if (scenario === 'confirmation') await replyAllowed;
                if (scenario === 'expiry') return route.fulfill({ status: 503, json: { ok: false } });
                return json({ state: { 'late viewer': 'stopped', revocation: 'stop_unconfirmed' }[scenario] ?? 'stop_confirmed' });
              }
            }
            const local = path.resolve(assets, '.' + url.pathname.replace('/assets/', '/'));
            const type = types[path.extname(local)];
            if (request.method() === 'GET' && url.pathname.startsWith('/assets/') && local.startsWith(path.resolve(assets) + path.sep) && type) {
              return route.fulfill({ contentType: type, body: await readFile(local) });
            }
            return route.fulfill({ status: 404, body: '' });
          });
          if (mobile) {
            await page.goto(origin + '/portal/devices.php?fixture=connect-duplicate');
            assert.equal(await page.getByRole('region', { name: 'Work from home' }).getByRole('button', { name: 'Connect' }).count(), 0);
          }
          await page.goto(origin + '/portal/devices.php?fixture=connect');
          const device = page.getByRole('listitem').filter({ hasText: 'Project room workstation' });
          const button = device.getByRole('button', { name: 'Connect', exact: true });
          assert.equal(await button.getAttribute('aria-describedby'), await device.locator('span').getAttribute('id'));
          assert.deepEqual(order, [], 'Visiting Your devices starts neither the module nor a connection.');
          await button.focus();
          await page.keyboard.press('Enter');
          const localStatus = page.locator('[data-frontera-status]');
          const cancel = page.getByRole('button', { name: 'Cancel connection' });
          const viewer = page.getByRole('dialog', { name: 'Remote viewer' });
          const resume = () => page.evaluate(() => {
            window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }));
            window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
          });

          if (moduleHeld) {
            await until(() => viewerCookies.length === 1);
            assert.deepEqual(order, ['form', 'module'], 'Connect waits for the import to finish.');
            await localStatus.getByText('Loading the remote viewer.').waitFor();
            assert.ok(await cancel.isVisible());
          }

          if (beforeConnect) {
            if (scenario === 'module timeout') {
              await page.clock.runFor(4100);
            } else if (scenario === 'cancel during import') {
              await cancel.click();
            } else if (scenario === 'pagehide during import') {
              await resume();
            }
            const message = ['cancel during import', 'pagehide during import'].includes(scenario) ? preConnectCancel : loadFailure;
            await localStatus.getByText(message, { exact: true }).waitFor();
            assert.equal(await page.getByRole('link', { name: 'Your devices' }).getAttribute('href'), '/portal/devices.php');
            await until(() => replied.includes('unused cleanup'));
            if (moduleHeld) {
              allowModule();
              await page.waitForFunction(() => window.fixtureViewerImports === 1);
            }
            await page.clock.runFor(8100);
            assert.equal(await localStatus.textContent(), message, 'Unused-handle cleanup cannot create a remote Stop warning.');
            assert.deepEqual(order, ['form', 'module', 'wfh_stop'], 'An unused handle is cleared once without attempting remote access.');
          } else if (scenario === 'late connect') {
            await page.clock.runFor(3000);
            assert.deepEqual(order, ['form', 'module'], 'The viewer is still loading within its own deadline.');
            allowModule();
            await until(() => actionCount('wfh_connect') === 1);
            await page.clock.runFor(5500);
            assert.equal(actionCount('wfh_stop'), 0, 'Connect gets a fresh deadline after a valid import.');
            await cancel.click();
            await localStatus.getByText('Closing the connection.').waitFor();
            await until(() => actionCount('wfh_stop') === 1);
            await resume();
            await localStatus.getByText(stopUnconfirmed, { exact: true }).waitFor();
            allowLateReply();
            await until(() => replied.includes('connect'));
            allowLateStop();
            await until(() => replied.includes('uncertain stop'));
            await page.clock.runFor(8100);
            assert.equal(await localStatus.textContent(), stopUnconfirmed);
            assert.deepEqual(order, ['form', 'module', 'wfh_connect', 'wfh_stop']);
          } else {
            if (moduleHeld) allowModule();
            await localStatus.getByText('Waiting for the computer.').waitFor();
            assert.equal(await page.evaluate(() => window.fixtureViewerImports), 1, 'The viewer module ran before Connect.');
            await page.clock.runFor(2100);
            await until(() => actionCount('wfh_viewer') === 1);
            if (scenario === 'late viewer') {
              await page.getByRole('button', { name: 'Cancel connection' }).click();
              await localStatus.getByText('Connection cancelled.').waitFor();
              allowLateReply();
              await until(() => replied.includes('viewer'));
            } else if (scenario === 'bad viewer') {
              await localStatus.getByText('The session ended after a connection check failed.').waitFor();
            } else {
              await viewer.waitFor();
              assert.ok(await viewer.getByRole('button', { name: 'Fit' }).isVisible());
              assert.ok(await viewer.getByRole('button', { name: 'Full screen' }).isVisible());
              assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
              if (scenario === 'confirmation') {
                await viewer.getByRole('button', { name: 'Stop session' }).click();
                await localStatus.getByText('Closing the connection.').waitFor();
                assert.equal(await viewer.count(), 0);
                allowLateReply();
              } else if (scenario === 'pagehide') {
                await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pagehide')));
              } else {
                await page.clock.runFor(2100);
                await until(() => actionCount('wfh_progress') === 2);
                if (scenario === 'expiry') {
                  assert.equal(await viewer.count(), 1);
                  await page.clock.runFor(8100);
                }
              }
              await localStatus.getByText(['revocation', 'expiry'].includes(scenario)
                ? stopUnconfirmed
                : 'Session ended.').waitFor();
              assert.equal(await page.evaluate(() => window.fixtureViewerStops), 1);
              if (scenario === 'expiry') {
                allowLateReply();
                await until(() => replied.includes('progress'));
              }
            }
          }

          await page.clock.runFor(2100);
          const reachedGrant = !beforeConnect && scenario !== 'late connect';
          assert.equal(await viewer.count(), 0);
          assert.equal(await page.evaluate(() => window.fixtureViewerMounts ?? 0),
            reachedGrant && !['late viewer', 'bad viewer'].includes(scenario) ? 1 : 0);
          assert.equal(actionCount('wfh_connect'), beforeConnect ? 0 : 1);
          assert.equal(actionCount('wfh_viewer'), reachedGrant ? 1 : 0);
          assert.equal(actionCount('wfh_stop'), 1);
          if (!reachedGrant) assert.equal(actionCount('wfh_progress'), 0);
          if (!beforeConnect) assert.deepEqual(order.slice(0, 3), ['form', 'module', 'wfh_connect']);
          assert.equal(forms.length, 1);
          assert.ok(forms[0].onPortal && forms[0].query === '' && forms[0].body.csrf === 'synthetic-csrf'
            && /^[a-f0-9]{32}$/.test(forms[0].body.choice) && forms[0].body.action === 'wfh_connect');
          assert.ok(posts.every(receipt => receipt.onPortal && receipt.csrf === 'synthetic-csrf' && receipt.type === 'application/json'
            && receipt.query === '' && receipt.body.handle === handle && Object.keys(receipt.body).length === 2));
          assert.deepEqual(viewerCookies, ['']);
          assert.equal(page.url(), origin + endpoint);
          assert.ok(!(await page.content()).includes(viewerKey) && !(await page.content()).includes(session));
          assert.ok(!JSON.stringify(await page.evaluate(() => [{ ...localStorage }, { ...sessionStorage }])).includes(viewerKey));
          assert.deepEqual(errors, []);
        } finally {
          allowModule();
          allowLateStop();
          allowLateReply();
          await page.close();
        }
      });
    }
  } finally {
    await browser.close();
  }
});
