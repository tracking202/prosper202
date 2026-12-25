'use strict';

/*
 * Signing an app in (202-account/connect-app.php), and signing its device out
 * on Account › API keys.
 *
 * tests/Connect/AppSignInServedIntegrationTest holds what the page and the
 * API answer, refusals included. What is here is what only a browser does:
 * the page read at a desktop and a phone width with names as long as they may
 * be, nothing chosen for the person, the browser's own refusal of Allow
 * without a choice, and the trip through a signed-out sign-in to an app
 * waiting on this computer (tests/fixtures/app-sign-in/stand-in-app.php, in
 * its own process: PHP must be on PATH). The app Tracking202 hosts is not
 * reached: the browser finds no such host (lib/offline.js), and what it was
 * sent is read from the request.
 */

const crypto = require('crypto');
const path = require('path');
const readline = require('readline');
const { spawn } = require('child_process');
const checks = require('../lib/checks');

const APP = path.join(__dirname, '..', '..', 'fixtures', 'app-sign-in', 'stand-in-app.php');
const PAGE = '/202-account/connect-app.php';
const HEADING = 'Sign in an app';
// The longest names a link may give, each one unbroken word.
const LONG_CLIENT = 'Prosper202DesktopForWorkstations';
const LONG_DEVICE = 'DansExtraordinarilyLongComputerNameWithoutOneSpaceInIt1234567890';

/** The app, started for this instance: the link it opens, and how it ends. */
async function startApp(base, client, device) {
  const child = spawn('php', [APP, base, client, device], { stdio: ['ignore', 'pipe', 'inherit'] });
  const lines = readline.createInterface({ input: child.stdout })[Symbol.asyncIterator]();
  const next = async () => {
    const line = await lines.next();
    if (line.done) { throw new Error('the stand-in app ended without a word'); }
    return JSON.parse(line.value);
  };
  const first = await next();
  if (!first.open) { throw new Error('the stand-in app did not start: ' + JSON.stringify(first)); }
  return { link: first.open.slice(base.replace(/\/$/, '').length), ended: next, stop: () => child.kill() };
}

function link(base, changes) {
  return PAGE + '?' + new URLSearchParams(Object.assign({
    redirect_uri: 'http://127.0.0.1:49152/callback',
    state: 's'.repeat(43),
    code_challenge: 'c'.repeat(43),
    code_challenge_method: 'S256',
    client_name: 'Prosper202 Desktop',
    device_name: 'Test computer',
    install: base + '/',
  }, changes));
}

const HOSTED = 'https://app.tracking202.com/callback';
const HOSTED_DEVICE = 'ChromeOnAnExtraordinarilyNamedComputer40';

/** A sign-in to the app Tracking202 hosts, which is given the install's https address. */
function hostedLink(base, changes) {
  return link(base, Object.assign({
    redirect_uri: HOSTED,
    client_name: 'Prosper202',
    device_name: 'Chrome on a Mac',
    install: base.replace(/^http:/, 'https:') + '/',
  }, changes));
}

const visibleText = (ui) => ui.page.evaluate(() => document.body.innerText.replace(/\s+/g, ' '));
const devices = (db, owner) => db.value('SELECT COUNT(*) FROM 202_api_keys WHERE device_name IS NOT NULL AND user_id=' + owner);

module.exports = {
  name: 'app-sign-in',
  title: 'Account › Sign in an app',

  async reset(db) {
    db.write('DELETE FROM 202_api_keys WHERE device_name IS NOT NULL');
  },

  async setup(ctx) {
    const { db, state, config } = ctx;
    state.owner = db.value("SELECT user_id FROM 202_users WHERE user_name='" + config.user + "'");
  },

  scenarios: [
    {
      name: 'A signed-out person goes from the app\'s link, through signing in, to a signed-in app',
      async run(ctx) {
        const { app, ui, db, config, expect, state, shot } = ctx;
        const standIn = await startApp(config.base, 'Prosper202 Desktop', "Dan's MacBook");
        try {
          await app.goto(standIn.link);
          expect.ok(await ui.exists('input[type="password"]'), 'signed out, the link asks for a sign-in first');
          await ui.fill({ 'input[name="user_name"]': config.user, 'input[type="password"]': config.pass });
          await ui.clickThrough('button[type="submit"]');
          expect.eq(new URL(ui.page.url()).pathname, PAGE, 'and comes back to the approval');
          const text = await visibleText(ui);
          expect.ok(text.includes('calls itself \u201cProsper202 Desktop\u201d'), 'the app is named as its own claim', text);
          expect.ok(text.includes("a device it calls \u201cDan's MacBook\u201d"), 'and the device');
          expect.ok(text.includes(config.base + '/'), 'the install is named');
          expect.ok(text.includes('this page cannot check them'), 'and the page vouches for neither name');
          expect.eq(devices(db, state.owner), '0', 'opening the page made no key');

          expect.eq(await ui.page.$$eval('input[name="access"]', (r) => r.map((i) => i.value + ':' + i.checked).join(' ')),
            'read:false full:false', 'neither access is chosen for the person');
          await ui.page.click('button[value="allow"]');
          expect.eq(new URL(ui.page.url()).pathname, PAGE, 'Allow without a choice goes nowhere');
          expect.ok(await ui.page.$eval('input[name="access"]', (i) => i.validity.valueMissing), 'the browser asks for the choice');

          // By its label, as a person clicks it.
          await ui.page.click('label[for="access-full"]');
          await shot('chosen');
          await ui.clickThrough('button[value="allow"]');
          const landed = new URL(ui.page.url());
          expect.eq(landed.hostname + landed.pathname, '127.0.0.1/callback', 'the browser lands on the app');
          expect.ok((await visibleText(ui)).includes('Signed in.'), 'which says it is signed in');
          const ended = await standIn.ended();
          expect.eq((ended.signed_in || {}).access, 'full', 'with the access chosen', JSON.stringify(Object.keys(ended)));
          state.key = (ended.signed_in || {}).api_key;
          expect.eq(devices(db, state.owner), '1', 'one key, the device\'s');
        } finally {
          standIn.stop();
        }
      },
    },

    {
      name: 'Account › API keys: the device is signed out only when confirmed, and its key stops',
      async run(ctx) {
        const { app, ui, db, config, expect, state, shot } = ctx;
        const me = async () => (await fetch(config.base + '/api/v3/me', { headers: { Authorization: 'Bearer ' + state.key } })).status;
        await app.goto('/202-account/account.php#api-keys');
        const row = '#api-keys [data-api-key-row]:has([data-api-key-device])';
        expect.ok((await ui.text(row)).includes("Prosper202 Desktop on Dan's MacBook"), 'the row names the app and the device');
        expect.notOk(await ui.exists(row + ' button:has-text("Replace")'), 'a device\'s key is not replaced here');
        const button = row + ' button:has-text("Sign out this device")';
        await checks.atWidths(ctx, [1280, 390], async (width) => {
          expect.ok(await ui.visible(button), 'the button is there at ' + width + 'px');
          await shot('keys-' + width);
        });
        expect.eq(await me(), 200, 'the key works');
        const said = await app.confirmAnd('dismiss', button);
        expect.match(said, /^Sign out Dan's MacBook\?/, 'signing out asks first, naming the device', said || '(no dialog)');
        expect.eq(await me(), 200, 'saying no keeps it');
        await app.confirmAnd('accept', button);
        expect.eq(devices(db, state.owner), '0', 'saying yes removes its key');
        expect.eq(await me(), 401, 'and the app is refused from the next request');
      },
    },

    {
      name: 'Cancel tells the app, without a choice of access',
      async run(ctx) {
        const { app, ui, db, config, expect, state } = ctx;
        const standIn = await startApp(config.base, 'Prosper202 Desktop', 'Test computer');
        try {
          await app.goto(standIn.link);
          await ui.clickThrough('button[value="deny"]');
          expect.ok((await visibleText(ui)).includes('Not signed in.'), 'the app says it was not signed in');
          expect.eq(JSON.stringify(await standIn.ended()), '{"refused":"access_denied"}', 'and knows why');
          expect.eq(devices(db, state.owner), '0', 'no key was made');
        } finally {
          standIn.stop();
        }
      },
    },

    {
      name: 'The approval page at 1280px and 390px, light and dark, with the longest names',
      async run(ctx) {
        const { app, ui, page, config, expect, shot } = ctx;
        const entry = { path: link(config.base, { client_name: LONG_CLIENT, device_name: LONG_DEVICE }), heading: HEADING };
        for (const dark of [false, true]) {
          await page.emulateMedia({ colorScheme: dark ? 'dark' : 'light' });
          for (const width of [1280, 390]) {
            await ui.setViewport(width, 900);
            await checks.standalonePageBaseline(ctx, entry, { dark });
            for (const button of ['allow', 'deny']) {
              const box = await (await ui.page.$('button[value="' + button + '"]')).boundingBox();
              expect.ok(box && box.x >= 0 && box.x + box.width <= width, button + ' is within the page at ' + width + 'px');
            }
            expect.ok((await visibleText(ui)).includes(LONG_DEVICE), 'the whole device name is shown');
            await shot('approval-' + width + (dark ? '-dark' : '-light'));
          }
        }
        await page.emulateMedia({ colorScheme: 'light' });
        await ui.setViewport(390, 900);
        await checks.standalonePageBaseline(ctx, {
          path: link(config.base, { redirect_uri: 'https://elsewhere.example/callback' }), heading: 'This link cannot be used',
        });
        expect.notOk(await ui.exists('form'), 'a link to anywhere else offers nothing');
        await shot('refused-390');
        await ui.setViewport(1280, 1000);
      },
    },

    {
      name: 'The hosted app: the page says whose servers get the key, and Allow sends the code to its one address',
      async run(ctx) {
        const { app, ui, page, db, config, expect, state, shot } = ctx;
        const verifier = 'v'.repeat(50);
        const challenge = crypto.createHash('sha256').update(verifier).digest('base64url');
        // As a TLS proxy on this machine sends it; an install that does not trust one here shows its http address.
        await page.setExtraHTTPHeaders({ 'X-Forwarded-Proto': 'https' });
        try {
          for (const dark of [false, true]) {
            await page.emulateMedia({ colorScheme: dark ? 'dark' : 'light' });
            for (const width of [1280, 390]) {
              await ui.setViewport(width, 900);
              await checks.standalonePageBaseline(ctx, {
                path: hostedLink(config.base, { client_name: LONG_CLIENT, device_name: HOSTED_DEVICE }), heading: HEADING,
              }, { dark });
              for (const button of ['allow', 'deny']) {
                const box = await (await ui.page.$('button[value="' + button + '"]')).boundingBox();
                expect.ok(box && box.x >= 0 && box.x + box.width <= width, button + ' is within the page at ' + width + 'px');
              }
              await app.goto(hostedLink(config.base, {}));
              await shot('hosted-' + width + (dark ? '-dark' : '-light'));
            }
          }
          await page.emulateMedia({ colorScheme: 'light' });
          await ui.setViewport(1280, 1000);
          await app.goto(hostedLink(config.base, { code_challenge: challenge }));
          const text = await visibleText(ui);
          expect.ok(text.includes('gives access to the Prosper202 app that Tracking202 hosts at app.tracking202.com, not to an app on this computer'),
            'the page says where the access goes', text);
          expect.ok(text.includes("Tracking202's servers will hold the API key"), 'and who holds the key');
          expect.notOk(text.includes('from that app on this computer'), 'and nothing of an app on this computer asking');
          expect.eq(await ui.page.locator('input[name="access"]:checked').count(), 0, 'neither access is chosen for the person');

          await ui.page.click('label[for="access-read"]');
          const [sent] = await Promise.all([
            page.waitForRequest((r) => new URL(r.url()).hostname === 'app.tracking202.com'),
            ui.page.click('button[value="allow"]'),
          ]);
          const landed = new URL(sent.url());
          expect.eq(landed.origin + landed.pathname, HOSTED, 'the browser is sent to the one address');
          expect.eq([...landed.searchParams.keys()].join(' '), 'code state iss', 'with the code, the state and this install');
          expect.eq((await sent.allHeaders()).referer, undefined, 'and no referrer');
          const answer = await (await fetch(config.base + '/api/v3/connect/app/token', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ code: landed.searchParams.get('code'), code_verifier: verifier, redirect_uri: HOSTED }),
          })).json();
          expect.eq((answer.data || {}).scope, 'read', 'the code is worth a read-only key', JSON.stringify(Object.keys(answer)));
          expect.eq(devices(db, state.owner), '1', 'one key was made');
        } finally {
          await page.setExtraHTTPHeaders({});
        }
        await app.goto('/202-account/account.php#api-keys');
        const row = '#api-keys [data-api-key-row]:has([data-api-key-device])';
        await checks.atWidths(ctx, [1280, 390], async (width) => {
          expect.ok((await ui.text(row)).includes('Prosper202 on Chrome on a Mac via app.tracking202.com'), 'the key names the host that holds it');
          await shot('hosted-key-' + width);
        });
        await app.confirmAnd('accept', row + ' button:has-text("Sign out this device")');
        expect.eq(devices(db, state.owner), '0', 'and is ended here');

        await ui.setViewport(390, 900);
        await checks.standalonePageBaseline(ctx, {
          path: hostedLink(config.base, { install: config.base.replace(/^https:/, 'http:') + '/' }), heading: 'This link cannot be used',
        });
        expect.ok((await visibleText(ui)).includes('can sign in only to an https address'), 'an http address is refused, and says why');
        await shot('hosted-http-390');
        await ui.setViewport(1280, 1000);
      },
    },

    {
      name: 'A name that would reorder the sentence is written out, and markup in it is text',
      async run(ctx) {
        const { app, ui, config, expect } = ctx;
        await app.goto(link(config.base, { device_name: '<img src=x onerror=alert(1)>\u202e\u200bcaM' }));
        const text = await visibleText(ui);
        expect.ok(text.includes('\u201c<img src=x onerror=alert(1)>[U+202E][U+200B]caM\u201d'), 'the name is what was sent', text);
        expect.eq(await ui.page.$$eval('.p202-standalone__card img', (i) => i.length), 0, 'and makes no element');
      },
    },

    {
      name: 'Nothing broke along the way',
      async run(ctx) {
        const { session, expect } = ctx;
        expect.ok(session.unexpectedDialogs.length === 0, 'no unexpected dialog', session.unexpectedDialogs.join(' | '));
        expect.ok(session.errors.length === 0, 'no JavaScript errors during the whole pass', session.errors.slice(0, 3).join(' | '));
      },
    },
  ],
};
