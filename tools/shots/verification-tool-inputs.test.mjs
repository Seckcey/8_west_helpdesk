import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { existsSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { verificationTarget } from './verification-target.mjs';

const password = 'fixture-password-for-output-check';
// Fail at the import boundary even if CI has Playwright and Chromium installed.
const blockPlaywright = 'data:text/javascript,' + encodeURIComponent(`
  import { registerHooks } from 'node:module';
  registerHooks({
    resolve(specifier, context, nextResolve) {
      if (specifier === 'playwright') {
        console.error('Unexpected Playwright import');
        process.exit(1);
      }
      return nextResolve(specifier, context);
    }
  });
`);

function refused(script, targetVariable, overrides) {
  const shots = join(tmpdir(), `safeharbor-shots-${randomUUID()}`);
  const child = spawnSync(process.execPath, ['--import', blockPlaywright, script], {
    encoding: 'utf8',
    env: {
      [targetVariable]: 'http://localhost:8080',
      SH_EMAIL: 'operator@example.test',
      SH_PASSWORD: password,
      SHOTS: shots,
      ...overrides,
    },
  });
  if (child.error) throw child.error;
  for (const output of [child.stdout, child.stderr]) {
    assert.ok(!output.includes(password), 'Tool output included the sign-in password');
    assert.ok(!/\bpw\b/.test(output), 'Tool output included the password from the URL');
  }
  assert.equal(existsSync(shots), false, 'Refused input created the screenshot directory');
  assert.equal(child.status, 2, child.stderr);
  return child.stderr;
}

const productionTargets = [
  'https://safeharbor.8westit.com',
  'https://id.8westit.com',
  'https://8westit.com',
  'HTTPS://SAFEHARBOR.8WESTIT.COM',
  'https://safeharbor.8westit.com:443',
  'https://safeharbor.8westit.com.',
  'http://qa.safeharbor.8westit.com:8080',
  'https://safeharbor%2E8westit.com',
  'https://safeharbor。8westit.com',
  'http://safeharbor.8westit.com:8080',
  'https://safeharbor.8westit.com..',
];
const invalidTargets = [
  'not a url', 'ftp://localhost', 'http://localhost:8080/login.php',
  'http://user:pw@localhost:8080', 'http://localhost:8080/',
  'http://localhost?name=value', 'http://localhost#section',
  'http://localhost?', 'http://localhost#', 'http://@localhost',
  'http:localhost', 'http://localhost:99999', 'http://localhost\\path', 'http://localhost\u001f',
];

for (const [file, targetVariable] of [['walkthrough.mjs', 'BASE'], ['westy-check.mjs', 'SH_BASE']]) {
  const script = fileURLToPath(new URL(file, import.meta.url));

  test(`${file} names each missing, empty or blank required input`, () => {
    for (const variable of [targetVariable, 'SH_EMAIL', 'SH_PASSWORD']) {
      for (const value of [undefined, '', ' \t ']) {
        const stderr = refused(script, targetVariable, { [variable]: value });
        assert.match(stderr, new RegExp(`missing required input ${variable}\\.`));
      }
    }
  });

  for (const [kind, values] of [['production', productionTargets], ['malformed', invalidTargets]]) {
    test(`${file} refuses ${kind} targets before loading Playwright`, () => {
      for (const value of values) {
        const stderr = refused(script, targetVariable, { [targetVariable]: value });
        assert.match(stderr, new RegExp(`\\b${targetVariable}\\b`));
        assert.match(stderr, /production sites are refused/i);
        assert.match(stderr, /use a local or disposable test copy/i);
      }
    });
  }

  test(`${file} contains no target or sign-in defaults or literal credentials`, () => {
    const source = readFileSync(script, 'utf8');
    const nonemptyFallback = /\b(?:SH_)?(?:BASE|EMAIL|PASSWORD)\s*(?:\?\?|\|\|)\s*(['"`])(?!\1)/i;
    const passwordAssignment = /\b[\w$]*password[\w$]*['"]?\s*[:=]\s*(['"`])(?!\1)/i;
    const commandPassword = /\bSH_PASSWORD=[^<\s$%'"`]\S*\s+node\b/;
    const passwordFill = /\.fill\(\s*[^,\n]*password[^,\n]*,\s*(['"`])(?!\1)/i;
    assert.ok(!nonemptyFallback.test(source), 'A required input has a nonempty fallback');
    assert.ok(!/[\w.+%-]+@[\w.-]+/i.test(source), 'Literal sign-in email');
    assert.ok(!passwordAssignment.test(source), 'Literal password assignment');
    assert.ok(!commandPassword.test(source), 'Literal password in a command example');
    assert.ok(!passwordFill.test(source), 'Literal password in the sign-in form');
  });
}

test('the shared target check returns the normalized origin for test copies', () => {
  for (const origin of [
    'http://localhost:8080', 'http://127.0.0.1:8080', 'http://[::1]:8080', 'https://safeharbor.test',
    'https://not8westit.com', 'https://8westit.com.example',
  ]) {
    assert.deepEqual(verificationTarget('BASE', origin), { origin });
  }
  assert.deepEqual(verificationTarget('SH_BASE', 'HTTPS://SAFEHARBOR.TEST:443'), { origin: 'https://safeharbor.test' });
});
