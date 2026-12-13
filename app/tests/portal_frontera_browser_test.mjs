import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdir, readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(new URL('../../tools/shots/package.json', import.meta.url));
const { chromium } = require(process.env.SAFEHARBOR_TEST_PLAYWRIGHT || 'playwright');
const fixture = fileURLToPath(new URL('./portal_frontera_preview.php', import.meta.url));
const assets = fileURLToPath(new URL('../public/assets/', import.meta.url));
const origin = 'http://127.0.0.1:18746';
const shots = process.env.SAFEHARBOR_FRONTERA_BROWSER_OUT;
const types = { '.css': 'text/css', '.js': 'text/javascript', '.svg': 'image/svg+xml', '.ico': 'image/x-icon',
  '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2' };

test('Your devices keeps WFH assignments separate and usable on desktop and phone', async () => {
  const browser = await chromium.launch({ headless: true, args: ['--disable-background-networking'] });
  try {
    for (const [width, theme] of [[1440, 'light'], [390, 'dark']]) {
      const page = await browser.newPage({ viewport: { width, height: 1000 }, colorScheme: theme });
      try {
        const errors = [];
        const posts = [];
        let expectedChoice;
        page.on('pageerror', error => errors.push(error.name));
        await page.route('**/*', async route => {
          const request = route.request();
          const url = new URL(request.url());
          if (url.origin !== origin) return route.abort();
          if (request.method() === 'POST' && url.pathname === '/portal/devices.php' && url.search === '') {
            const form = Object.fromEntries(new URLSearchParams(request.postData()));
            posts.push(form);
            const verified = form.action === 'wfh_check' && form.csrf === 'synthetic-csrf' && form.choice === expectedChoice;
            const html = execFileSync('php', [fixture, verified ? 'verified' : 'declined', theme], { encoding: 'utf8' });
            return route.fulfill({ contentType: 'text/html', body: html });
          }
          if (request.method() !== 'GET') {
            posts.push(request.method());
            return route.abort();
          }
          if (url.pathname === '/portal/devices.php') {
            const scene = url.searchParams.get('fixture') || 'assigned';
            const html = execFileSync('php', [fixture, scene, theme], { encoding: 'utf8' });
            return route.fulfill({ contentType: 'text/html', body: html });
          }
          const local = path.resolve(assets, '.' + url.pathname.replace('/assets/', '/'));
          const type = types[path.extname(local)];
          if (url.pathname.startsWith('/assets/') && local.startsWith(path.resolve(assets) + path.sep) && type) {
            return route.fulfill({ contentType: type, body: await readFile(local) });
          }
          return route.fulfill({ status: 404, body: '' });
        });
        const main = page.locator('main');
        const wfh = main.getByRole('region', { name: 'Work from home' });
        const open = async scene => {
          await page.goto(origin + '/portal/devices.php?fixture=' + scene);
          await page.evaluate(() => document.fonts.ready);
          assert.ok(await main.getByRole('heading', { name: 'Connected computers' }).isVisible());
          assert.ok(await main.getByRole('heading', { name: 'Front desk computer' }).isVisible());
          assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
        };
        const save = async scene => {
          if (!shots) return;
          await mkdir(shots, { recursive: true });
          await page.screenshot({ path: path.join(shots, `wfh-${scene}-${width}.png`), fullPage: true });
        };
        await open('hidden');
        assert.equal(await wfh.count(), 0);
        await open('assigned');
        assert.ok(await wfh.getByRole('heading', { name: 'Assigned computers' }).isVisible());
        assert.deepEqual(await wfh.locator('li > span').allTextContents(), ['Engineering office computer', 'Project room workstation']);
        assert.equal(await main.locator('.portal-device-list').getByText('Engineering office computer').count(), 0);
        assert.equal(await wfh.getByRole('button', { name: 'Check access', exact: true }).count(), 2);
        const support = wfh.getByRole('link', { name: 'contact support' });
        assert.equal(await support.getAttribute('href'), '/portal/new.php');
        await support.focus();
        assert.ok(await support.evaluate(link => link === document.activeElement));
        assert.ok(!(await page.content()).includes('8e'.repeat(32)) && !(await page.content()).includes('f9'.repeat(32)));
        await save('assigned');
        const selected = wfh.getByRole('listitem').filter({ hasText: 'Project room workstation' });
        expectedChoice = await selected.locator('input[name="choice"]').getAttribute('value');
        assert.match(expectedChoice, /^[a-f0-9]{32}$/);
        const checkAccess = selected.getByRole('button', { name: 'Check access', exact: true });
        assert.equal(await checkAccess.getAttribute('aria-describedby'), await selected.locator('span').getAttribute('id'));
        await checkAccess.focus();
        assert.ok(await checkAccess.evaluate(button => button === document.activeElement));
        await page.keyboard.press('Enter');
        await wfh.getByRole('status').waitFor();
        assert.equal((await wfh.getByRole('status').textContent()).trim(), 'Project room workstation is currently assigned to you and online.');
        assert.ok(await wfh.getByText('No remote session was started by this check.', { exact: true }).isVisible());
        assert.ok(await main.getByRole('heading', { name: 'Front desk computer' }).isVisible());
        assert.deepEqual(posts, [{ csrf: 'synthetic-csrf', action: 'wfh_check', choice: expectedChoice }]);
        assert.equal(page.url(), origin + '/portal/devices.php');
        await save('verified');
        await open('declined');
        assert.ok(await wfh.getByRole('alert').getByText('We couldn’t verify that the selected computer is assigned to you and online.').isVisible());
        assert.ok(await wfh.getByText('No remote session was started by this check.', { exact: true }).isVisible());
        await open('duplicate');
        assert.equal(await wfh.getByRole('listitem').count(), 1);
        assert.equal(await wfh.getByRole('button', { name: 'Check access', exact: true }).count(), 0);
        assert.ok(await wfh.getByText('More than one assigned computer uses this name. Contact support for help.').isVisible());
        await page.goto(origin + '/portal/devices.php?action=wfh_check&choice=' + expectedChoice);
        assert.ok(await wfh.getByRole('heading', { name: 'Assigned computers' }).isVisible());
        assert.equal(await wfh.getByRole('heading', { name: 'Access check' }).count(), 0);
        await open('empty');
        assert.ok(await wfh.getByText('No assigned computers are available right now.').isVisible());
        assert.equal(await wfh.getByText('Engineering office computer').count(), 0);
        await open('unavailable');
        assert.ok(await wfh.getByText('We couldn’t check your assigned computers. Try Refresh status.').isVisible());
        assert.equal(await wfh.getByRole('listitem').count(), 0);
        await save('unavailable');
        await open('wrap');
        const item = wfh.getByRole('listitem').locator('span');
        assert.equal(await item.textContent(), 'W'.repeat(128));
        assert.ok(await item.evaluate(el => {
          const range = document.createRange();
          range.selectNodeContents(el);
          const lines = [...range.getClientRects()];
          return lines.length > 1 && lines.every(rect => rect.left >= 0 && rect.right <= innerWidth);
        }));
        assert.equal(posts.length, 1);
        assert.deepEqual(errors, []);
      } finally {
        await page.close();
      }
    }
  } finally {
    await browser.close();
  }
});
