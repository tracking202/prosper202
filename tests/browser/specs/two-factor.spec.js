'use strict';

/*
 * Two-factor sign-in, as a person does it: set up from Personal settings,
 * sign out, sign in with a code, with a recovery code, required at sign-in,
 * and off again. What a request alone may do is
 * tests/User/TwoFactor/TwoFactorSignInServedIntegrationTest.
 */

const crypto = require('crypto');
const checks = require('../lib/checks');

const PAGE = '/202-account/two-factor.php';
const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function drop(db) {
  for (const table of ['202_user_two_factor', '202_user_recovery_codes', '202_two_factor_policy']) {
    db.write('DELETE FROM ' + table);
  }
  db.write("DELETE FROM 202_integration_secrets WHERE secret_name='two_factor_secret'");
}

/** The code an app holding the key shows; RFC 6238 worked out here, not asked of the server. */
function totp(key, step) {
  let bits = '';
  for (const c of key.replace(/\s/g, '')) {
    bits += ALPHABET.indexOf(c).toString(2).padStart(5, '0');
  }
  const secret = Buffer.from((bits.match(/.{8}/g) || []).map((b) => parseInt(b, 2)));
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(step));
  const mac = crypto.createHmac('sha1', secret).update(counter).digest();
  const at = mac[19] & 15;
  return String((mac.readUInt32BE(at) & 0x7fffffff) % 1000000).padStart(6, '0');
}

/** A code no earlier call used: the step after the last one, once the server takes it. */
async function nextCode(state) {
  const now = () => Math.floor(Date.now() / 30000);
  const step = Math.max(now(), (state.step || 0) + 1);
  while (now() < step - 1) {
    await new Promise((done) => setTimeout(done, 500));
  }
  state.step = step;
  return totp(state.key, step);
}

/** The page is left first: a request it still has under way would answer with a new session's cookie. */
async function signedOut(page) {
  await page.goto('about:blank');
  await page.context().clearCookies();
}

async function password({ app, ui, config }) {
  await app.goto('/202-login.php');
  await ui.fill({ '#user_name': config.user, '#user_pass': config.pass });
  await app.submit('#login-form button[type="submit"]');
}

async function bothThemes({ page, ui, shot }, name) {
  for (const [width, scheme] of [[1280, 'light'], [390, 'dark']]) {
    await page.emulateMedia({ colorScheme: scheme });
    await ui.setViewport(width, 900);
    await shot(name + '-' + width + '-' + scheme);
  }
  await page.emulateMedia({ colorScheme: 'light' });
  await ui.setViewport(1280, 900);
}

module.exports = {
  name: 'two-factor',
  title: 'Two-factor sign-in',

  async reset(db) {
    drop(db);
  },

  async setup(ctx) {
    drop(ctx.db);
    ctx.state.step = 0;
    await ctx.app.login();
  },

  scenarios: [
    {
      name: 'Set it up from Personal settings: the QR code, the key, the code, the recovery codes',
      async run(ctx) {
        const { app, ui, page, expect, config, state } = ctx;
        await app.goto('/202-account/account.php');
        await ui.clickThrough('a[href$="202-account/two-factor.php"]');
        await checks.accountPageBaseline(ctx, { name: 'Two-factor sign-in', path: PAGE });
        await ui.fill({ '#password_setup': config.pass });
        await app.submit('#two-factor-setup button[type="submit"]');
        const box = await ui.box('#two-factor-qr svg');
        expect.ok(box.width >= 200 && Math.abs(box.width - box.height) < 1, 'the QR code is a square a phone can read');
        await ctx.page.emulateMedia({ colorScheme: 'dark' });
        expect.eq(await page.$eval('#two-factor-qr svg rect', (r) => getComputedStyle(r).fill), 'rgb(255, 255, 255)', 'white behind it in the dark theme too');
        await ctx.page.emulateMedia({ colorScheme: 'light' });
        state.key = await ui.text('#two-factor-key');
        await bothThemes(ctx, 'two-factor-scan');
        await checks.baseline(ctx);
        await ui.fill({ '#code': '000000' });
        await app.submit('#two-factor-confirm button[type="submit"]');
        expect.ok(await ui.exists('#code.is-invalid'), 'a wrong code is said at its field');
        expect.eq(await ui.text('#two-factor-key'), state.key, 'and the key scanned stays');
        await ui.fill({ '#code': await nextCode(state) });
        await app.submit('#two-factor-confirm button[type="submit"]');
        state.codes = (await ui.text('#recovery-codes')).trim().split(/\s+/);
        expect.eq(state.codes.length, 10, 'ten recovery codes');
        await bothThemes(ctx, 'two-factor-codes');
        await app.submit('#two-factor-saved button[type="submit"]');
        expect.notOk(await ui.exists('#recovery-codes'), 'which are not shown again');
        expect.eq(await ui.text('#codes-left'), '10', 'all ten are left');
        await bothThemes(ctx, 'two-factor-on');
        await checks.baseline(ctx);
      },
    },

    {
      name: 'Sign in: the password alone opens nothing, a wrong code is refused, the code opens the page asked for',
      async run(ctx) {
        const { app, ui, page, expect, state } = ctx;
        await signedOut(page);
        await password(ctx);
        expect.match(page.url(), /202-two-factor\.php/, 'the code is asked for');
        expect.eq(await page.evaluate(() => document.activeElement.id), 'code', 'and the cursor is in its field');
        await bothThemes(ctx, 'two-factor-code');
        await ui.fill({ '#code': '12' });
        await app.submit('#two-factor-form button[type="submit"]');
        expect.eq((await app.flashes()).length, 1, 'what is not a code is refused in words');
        await app.goto('/202-account/');
        expect.match(page.url(), /202-login\.php/, 'the password alone opens no page');
        await password(ctx);
        await ui.fill({ '#code': await nextCode(state) });
        await app.submit('#two-factor-form button[type="submit"]');
        expect.match(new URL(page.url()).pathname, /\/202-account\/?$/, 'signed in');
      },
    },

    {
      name: 'A lost phone: a recovery code signs in once and lands on the page that sets up another',
      async run(ctx) {
        const { app, ui, page, expect, state } = ctx;
        await signedOut(page);
        await password(ctx);
        await app.openDisclosure('.p202-disclosure');
        await bothThemes(ctx, 'two-factor-recovery');
        await ui.fill({ '#recovery_code': state.codes[0].toLowerCase() });
        await app.submit('#recovery-form button[type="submit"]');
        expect.match(page.url(), /202-account\/two-factor\.php/, 'the page that sets up another phone');
        expect.eq(await ui.text('#codes-left'), '9', 'nine codes are left');
      },
    },

    {
      name: 'Turn it off',
      async run(ctx) {
        const { app, ui, expect, config, state } = ctx;
        await app.goto(PAGE);
        await ui.page.evaluate(() => { document.querySelector('#two-factor-off').closest('details').open = true; });
        await ui.fill({ '#password_off': config.pass, '#code_off': state.codes[1] });
        await app.submit('#two-factor-off button[type="submit"]');
        expect.ok(await ui.exists('#two-factor-setup'), 'the page offers to set it up again');
      },
    },

    {
      name: 'Required: it is set up while signing in',
      async run(ctx) {
        const { app, ui, page, db, expect, state } = ctx;
        try {
          db.write('INSERT INTO 202_two_factor_policy (policy_id, required, updated_at) VALUES (1, 1, 0) ON DUPLICATE KEY UPDATE required = 1');
          await signedOut(page);
          await password(ctx);
          expect.ok(await ui.exists('#two-factor-qr svg'), 'the sign-in page shows the QR code');
          await bothThemes(ctx, 'two-factor-required');
          state.key = await ui.text('#two-factor-key');
          await ui.fill({ '#code': await nextCode(state) });
          await app.submit('#two-factor-form button[type="submit"]');
          expect.ok(await ui.exists('#recovery-codes'), 'signed in, with the recovery codes to save');
        } finally {
          // The specs after this one sign in with the password alone.
          drop(db);
        }
      },
    },
  ],
};
