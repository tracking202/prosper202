'use strict';

/*
 * Account › Key activity: what the page draws of a key the API was used
 * with, and its Revoke, on a desktop and a phone. Who may see which key, and
 * what a request alone may revoke, is tests/User/KeyActivityIntegrationTest.
 */

const crypto = require('crypto');
const path = require('path');
const checks = require('../lib/checks');

const PAGE = '/202-account/key-activity.php';
const KEY = crypto.randomBytes(32).toString('hex');
const KEPT = crypto.randomBytes(32).toString('hex');
const PREFIX = 'KA Browser ';
const LABEL = 'AI: ' + PREFIX + '<b>Helper</b>';
const LONG = PREFIX + 'x'.repeat(50 - PREFIX.length);

// As long as a connection's own list is.
const SCOPE = ['campaigns', 'aff-networks', 'ppc-networks', 'ppc-accounts', 'trackers', 'landing-pages', 'text-ads', 'reports', 'clicks']
  .map((area) => area + ':read').concat('aff-networks:write', 'aff-networks:stage').join(',');

const hash = (key) => crypto.createHash('sha256').update(key).digest('hex');
const panel = (key) => '[data-key-activity="' + hash(key).slice(0, 16) + '"]';

function drop(db) {
  db.write("DELETE FROM 202_aff_networks WHERE aff_network_name LIKE '" + PREFIX + "%'");
  db.write("DELETE FROM 202_api_keys WHERE label IN ('" + LABEL + "', '" + PREFIX + "script')");
  db.write("DELETE FROM 202_api_key_revocations WHERE label = '" + LABEL + "'");
}

function key(db, value, label, scope) {
  db.write('INSERT INTO 202_api_keys (user_id, api_key, key_hash, key_prefix, scope, label, created_at)'
    + " VALUES (1, LEFT(UUID(), 32), '" + hash(value) + "', '" + value.slice(0, 8) + "', '" + scope + "', '" + label + "', UNIX_TIMESTAMP())");
}

async function api({ app, page }, method, route, status, body) {
  const response = await page.request.fetch(app.url('/api/v3' + route), {
    method, data: body, headers: { Authorization: 'Bearer ' + KEY },
  });
  if (response.status() !== status) {
    throw new Error(method + ' ' + route + ' answered ' + response.status() + ': ' + await response.text());
  }
}

async function baseline(ctx, name) {
  await checks.accountPageBaseline(ctx, { name, path: PAGE });
  await checks.baseline(ctx);
  await checks.componentClassesAreStyled(ctx, []);
  await checks.flexContainersKeepTheirSpaces(ctx);
  await checks.tablesScrollThemselves(ctx);
}

module.exports = {
  name: 'key-activity',
  title: 'Account › Key activity',

  async reset(db) {
    drop(db);
  },

  async setup(ctx) {
    drop(ctx.db);
    key(ctx.db, KEY, LABEL, SCOPE);
    key(ctx.db, KEPT, PREFIX + 'script', '*');
    await ctx.app.login();
    await api(ctx, 'GET', '/campaigns', 200);
    await api(ctx, 'POST', '/aff-networks', 201, { aff_network_name: LONG });
    await api(ctx, 'POST', '/aff-networks?staged=1', 202, { aff_network_name: PREFIX + 'Asked' });
  },

  scenarios: [
    {
      name: 'A key shows what it read, changed and proposed',
      async run(ctx) {
        const { ui, app, expect, shot } = ctx;
        await app.goto('/202-account/');
        expect.ok(await ui.exists('a[href$="key-activity.php"]'), 'the account menu lists the page');
        await app.goto(PAGE);
        expect.eq(await ui.text(panel(KEY) + ' .p202-panel__title'), LABEL, 'its name is text');
        const read = await ui.texts(panel(KEY) + ' [data-area="campaigns"] td');
        expect.match(read.join(' | '), /^Campaigns \| \w{3} \d+, \d{4} \d\d:\d\d \| not recorded \| not recorded \| /, 'a read');
        const wrote = await ui.texts(panel(KEY) + ' [data-area="aff-networks"] td');
        expect.match(wrote.join(' | '), /^Categories \| not recorded \| \w{3} .+ \| \w{3} .+ \| \w{3} /, 'a change and a proposal');
        await baseline(ctx, 'Key activity');
        await shot('closed');
        await ui.page.click(panel(KEY) + ' [data-key-changes] > summary');
        await ui.page.click(panel(KEY) + ' [data-key-proposals] > summary');
        expect.eq((await ui.text(panel(KEY) + ' [data-key-changes] li bdi')), LONG, 'the change is named');
        expect.match((await ui.text(panel(KEY) + ' [data-key-changes] li')).replace(/\s+/g, ' '), / · Created in Categories: .+ #\d+$/, 'and said');
        expect.match(await ui.text(panel(KEY) + ' [data-key-proposals] li'), /Create or run aff-networks Waiting$/, 'the proposal is listed');
        expect.match(await ui.text(panel(KEPT)), /Nothing recorded by area yet\./, 'an unused key says so');
        await shot('open');
      },
    },
    {
      name: 'On a phone and in the dark, the page holds together',
      async run({ config, expect, withSession }) {
        await withSession({ viewport: { width: 390, height: 844 }, colorScheme: 'dark' }, async (phone) => {
          await phone.app.goto(PAGE);
          for (const part of ['[data-key-changes]', '[data-key-proposals]']) {
            await phone.ui.page.click(panel(KEY) + ' ' + part + ' > summary');
          }
          await baseline(phone, 'Key activity, phone');
          for (const part of ['[data-key-changes]', '[data-key-proposals]']) {
            if (!(await phone.ui.page.evaluate((s) => document.querySelector(s).open, panel(KEY) + ' ' + part))) {
              await phone.ui.page.click(panel(KEY) + ' ' + part + ' > summary');
            }
          }
          await checks.baseline(phone);
          expect.eq(await phone.ui.page.evaluate(() => [...document.querySelectorAll('.p202-panel, .p202-disclosure__body, .p202-panel li')]
            .filter((node) => node.scrollWidth > node.clientWidth + 1).length), 0, 'open, nothing runs out of its box');
          const box = await phone.ui.box(panel(KEY) + ' button:text-is("Revoke…")');
          expect.ok(box !== null && box.x >= 0 && box.x + box.width <= 390, 'Revoke is on the screen', JSON.stringify(box));
          await phone.page.screenshot({ path: path.join(config.shots, 'key-activity-phone.png'), fullPage: true });
        });
      },
    },
    {
      name: 'Revoke asks, then ends that key only',
      async run(ctx) {
        const { app, ui, db, expect, shot } = ctx;
        const revoke = panel(KEY) + ' button:text-is("Revoke…")';
        await app.goto(PAGE);
        const said = await app.confirmAnd('dismiss', revoke);
        expect.match(String(said), /^Revoke this AI connection\?/, 'it asks');
        expect.eq(db.count('202_api_keys', "key_hash = '" + hash(KEY) + "'"), 1, 'no is no');
        await app.confirmAnd('accept', revoke);
        expect.match(await app.messages(), /API key revoked\./, 'it says so');
        expect.match(await app.messages(), /1 of its proposals still waits for an answer\. Open Proposed changes/, 'and what is left to answer');
        const gone = '[data-revoked-key]';
        expect.eq(await ui.text(gone + ' .p202-panel__title'), LABEL, 'the revoked key stays listed');
        expect.match((await ui.text(gone + ' .p202-panel__body > p')).replace(/\s+/g, ' '),
          new RegExp('^AI connection ' + KEY.slice(0, 4) + '… · Revoked \\w{3} .+ by .+ · Shown until \\w{3} '), 'by whom, and for how long');
        expect.eq(await ui.exists(gone + ' button'), false, 'with nothing left to revoke');
        await baseline(ctx, 'Key activity, revoked');
        await shot('revoked');
        expect.eq(db.count('202_api_keys', "key_hash = '" + hash(KEY) + "'"), 0, 'it is gone');
        expect.eq(db.count('202_api_keys', "key_hash = '" + hash(KEPT) + "'"), 1, 'the other is not');
        await api(ctx, 'GET', '/campaigns', 401);
        await ctx.withSession({ viewport: { width: 390, height: 844 } }, async (phone) => {
          await phone.app.goto(PAGE);
          await baseline(phone, 'Key activity, revoked, phone');
          await phone.page.screenshot({ path: path.join(ctx.config.shots, 'key-activity-revoked-phone.png'), fullPage: true });
        });
      },
    },
  ],
};
