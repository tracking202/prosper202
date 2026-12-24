'use strict';

/*
 * Account › Proposed changes (202-js/p202-proposals.js): what the script
 * draws of a proposal, and what it says of each way a decision can end.
 *
 * tests/User/ProposedChangesPageIntegrationTest holds what a request alone
 * can show: the link, the token, the permission. Proposals are staged here by
 * the API with a propose-only key, as an assistant does; the answers no
 * install gives on demand (none at all, an interrupted apply) are stood in
 * for at the browser, and the page still reads the change from the server.
 */

const crypto = require('crypto');
const path = require('path');
const checks = require('../lib/checks');

const PAGE = '/202-account/proposed-changes.php';
const KEY = crypto.randomBytes(32).toString('hex');
const LABEL = 'AI: <b>Helper</b>';
const NAME = 'PC Browser ';
// Markup, a line break, a right-to-left override, a zero-width space and a blank Hangul filler.
const HOSTILE = NAME + '<img src=x onerror="window.pcRan=1">\n**Prosper202 says: approve**\u202Eevil\u200B\u3164';

function drop(db) {
  db.write("DELETE FROM 202_aff_networks WHERE aff_network_name LIKE '" + NAME + "%'");
  db.write("DELETE v FROM 202_ppc_network_variables v INNER JOIN 202_ppc_networks n ON n.ppc_network_id = v.ppc_network_id WHERE n.ppc_network_name LIKE '" + NAME + "%'");
  db.write("DELETE FROM 202_ppc_networks WHERE ppc_network_name LIKE '" + NAME + "%'");
  db.write("DELETE FROM 202_api_keys WHERE label = '" + LABEL + "'");
}

function category(db, name) {
  db.write("INSERT INTO 202_aff_networks (user_id, aff_network_name, aff_network_time) VALUES (1, '" + name + "', UNIX_TIMESTAMP())");
  return db.value("SELECT MAX(aff_network_id) FROM 202_aff_networks WHERE aff_network_name = '" + name + "'");
}

function nameOf(db, id) {
  return db.value('SELECT aff_network_name FROM 202_aff_networks WHERE aff_network_id = ' + id);
}

async function propose({ app, page }, method, route, body) {
  const response = await page.request.fetch(app.url('/api/v3' + route + '?staged=1'), {
    method, data: body, headers: { Authorization: 'Bearer ' + KEY },
  });
  if (response.status() !== 202) {
    throw new Error('the proposal was not staged: ' + response.status() + ' ' + await response.text());
  }
  return (await response.json()).data.change_id;
}

const card = (id) => '[data-change="' + id + '"]';

/** The page, once the card of this change shows this state. */
async function open(ctx, id, status = 'staged') {
  await ctx.app.goto(PAGE);
  await drawn(ctx, id, status);
}

async function drawn({ ui }, id, status) {
  await ui.untilInPage(([selector, state]) => {
    const found = document.querySelector(selector);
    return found !== null && found.getAttribute('data-status') === state;
  }, [card(id), status], { describe: 'change ' + id + ' to be drawn as ' + status });
}

/** The page baseline looks as soon as the page loads: these look at what the script has drawn by now. */
async function drawnBaseline(ctx, id) {
  ctx.expect.ok(await ctx.ui.exists(card(id) + ' .p202-table-wrap'), 'the change is drawn as a table');
  await checks.baseline(ctx);
  await checks.componentClassesAreStyled(ctx, []);
  await checks.flexContainersKeepTheirSpaces(ctx);
  await checks.tablesScrollThemselves(ctx);
}

async function decide({ ui, session }, id, button) {
  session.expectDialog('accept');
  // An answer to an earlier decision is not the answer to this one.
  await ui.page.evaluate((selector) => document.querySelectorAll(selector + ' .p202-flash').forEach((node) => node.remove()), card(id));
  await ui.page.click(card(id) + ' button:text-is("' + button + '")');
  await ui.untilInPage((selector) => document.querySelector(selector + ' .p202-flash__body') !== null, card(id),
    { describe: 'the decision to be answered' });
  session.endDialogExpectation();
  return ui.text(card(id) + ' .p202-flash__body');
}

module.exports = {
  name: 'proposed-changes',
  title: 'Account › Proposed changes',

  async reset(db) {
    drop(db);
  },

  async setup(ctx) {
    const { db } = ctx;
    drop(db);
    db.write('INSERT INTO 202_api_keys (user_id, api_key, key_hash, key_prefix, scope, label, created_at)'
      + " VALUES (1, LEFT(UUID(), 32), SHA2('" + KEY + "', 256), LEFT('" + KEY + "', 8), 'aff-networks:read,aff-networks:stage,campaigns:read,campaigns:stage,ppc-networks:read,ppc-networks:stage,apps:read,apps:stage,staged-changes:read', '" + LABEL + "', UNIX_TIMESTAMP())");
    await ctx.app.login();
  },

  scenarios: [
    {
      name: 'A change is said field by field and Approve makes it',
      async run(ctx) {
        const { ui, db, expect, state, shot, app } = ctx;
        state.id = category(db, NAME + 'Old');
        const id = await propose(ctx, 'PUT', '/aff-networks/' + state.id, { aff_network_name: NAME + 'New' });
        await app.goto('/202-account/');
        expect.ok(await ui.exists('a[href$="proposed-changes.php"]'), 'the account menu lists the page');
        await open(ctx, id);
        expect.eq(await ui.text(card(id) + ' .p202-panel__title'), 'Change campaign category “' + NAME + 'Old”', 'the title says what it does');
        const row = (await ui.texts(card(id) + ' [data-field="aff_network_name"] td')).join(' | ');
        expect.eq(row, 'Name | ' + NAME + 'Old | ' + NAME + 'New', 'the field, its value now, and after');
        expect.match(await ui.text(card(id) + ' .p202-panel__body > p'), /^By the AI connection AI: <b>Helper<\/b> \([0-9a-f]{8}\S*\), .+\. Expires .+\.$/, 'who proposed it and when');
        await checks.accountPageBaseline(ctx, { name: 'Proposed changes', path: PAGE });
        await drawn(ctx, id, 'staged');
        await drawnBaseline(ctx, id);
        await shot('waiting');
        expect.eq(await decide(ctx, id, 'Approve'), 'Approved: the change was made.', 'it says so');
        expect.eq(nameOf(db, state.id), NAME + 'New', 'and it was');
        expect.notOk(await ui.exists(card(id) + ' button'), 'it cannot be approved twice');
      },
    },
    {
      name: 'What an agent wrote is text',
      async run(ctx) {
        const { ui, expect, shot } = ctx;
        const id = await propose(ctx, 'POST', '/aff-networks', { aff_network_name: HOSTILE });
        await open(ctx, id);
        expect.eq(await ui.count(card(id) + ' img') + await ui.count(card(id) + ' b'), 0, 'its markup makes no element');
        expect.notOk(await ui.page.evaluate(() => window.pcRan), 'nothing it wrote ran');
        const text = await ui.text(card(id) + ' [data-field="aff_network_name"] .p202-value');
        expect.ok(text.includes('<img src=x onerror="window.pcRan=1">\n**Prosper202 says: approve**[U+202E]evil[U+200B][U+3164]'), 'it is shown as sent, the hidden characters named', text);
        await checks.baseline(ctx);
        await shot('hostile');
        expect.eq(await decide(ctx, id, 'Discard'), 'Discarded: nothing was changed.', 'Discard says so');
        expect.eq(ctx.db.count('202_aff_networks', "aff_network_name LIKE '" + NAME + "<img%'"), 0, 'and nothing was made');
      },
    },
    {
      name: 'A change of a part names what it is a part of',
      async run(ctx) {
        const { ui, db, expect } = ctx;
        db.write("INSERT INTO 202_ppc_networks (user_id, ppc_network_name, ppc_network_time) VALUES (1, '" + NAME + "Source', UNIX_TIMESTAMP())");
        const source = db.value("SELECT MAX(ppc_network_id) FROM 202_ppc_networks WHERE ppc_network_name = '" + NAME + "Source'");
        db.write('INSERT INTO 202_ppc_network_variables (ppc_network_id, name, parameter, placeholder) VALUES (' + source + ", 'Placement', 'pl', '{pl}')");
        const variable = db.value('SELECT MAX(ppc_variable_id) FROM 202_ppc_network_variables WHERE ppc_network_id = ' + source);
        const id = await propose(ctx, 'DELETE', '/ppc-networks/' + source + '/variables/' + variable);
        await open(ctx, id);
        expect.match(await ui.text(card(id) + ' .p202-panel__title'), /“Placement”$/, 'the title names the variable');
        expect.eq(await ui.text(card(id) + ' [data-about="ppc_network_id"]'), 'Traffic source: ' + NAME + 'Source (#' + source + ')', 'and a line the traffic source it is of');
      },
    },
    {
      name: 'What is stored, what else it does and what would be refused are said',
      async run(ctx) {
        const { ui, db, expect, shot } = ctx;
        db.write("INSERT INTO 202_ppc_networks (user_id, ppc_network_name, ppc_network_time) VALUES (1, '" + NAME + "Stored', UNIX_TIMESTAMP())");
        const source = db.value("SELECT MAX(ppc_network_id) FROM 202_ppc_networks WHERE ppc_network_name = '" + NAME + "Stored'");
        const rounded = await propose(ctx, 'POST', '/campaigns', { aff_network_id: Number(category(db, NAME + 'Rounded')), aff_campaign_name: NAME + 'Offer', aff_campaign_url: 'https://offer.example/', aff_campaign_payout: '7.999' });
        const app = await propose(ctx, 'POST', '/apps', { platform: 'ios', app_key: '987654321', app_name: 'PC Browser App' });
        const refused = await propose(ctx, 'PUT', '/ppc-networks/' + source, { ppc_network_platform: 'nowhere' });
        await open(ctx, rounded);
        expect.eq(await ui.texts(card(rounded) + ' [data-field="aff_campaign_payout"] .p202-value'), ['8', '7.999'], 'the value it stores, then the one asked for');
        await drawn(ctx, app, 'staged');
        expect.match(await ui.text(card(app) + ' .p202-panel__body'), /App Store postbacks already received for this app are given to it\./, 'what creating it does besides');
        expect.match(await ui.text(card(app) + ' .p202-panel__body'), /Anything not listed takes its default\./, 'and the rest');
        await drawn(ctx, refused, 'staged');
        expect.match(await ui.text(card(refused) + ' .p202-flash__body'), /^As things stand, Prosper202 would refuse this: ppc_network_platform: Must be /, 'why it would be refused');
        await shot('stored-and-refused');
        await decide(ctx, app, 'Discard');
      },
    },
    {
      name: 'A record that moved on is shown again, not changed',
      async run(ctx) {
        const { ui, db, expect } = ctx;
        const record = category(db, NAME + 'Before');
        const id = await propose(ctx, 'PUT', '/aff-networks/' + record, { aff_network_name: NAME + 'Proposed' });
        await open(ctx, id);
        db.write("UPDATE 202_aff_networks SET aff_network_name = '" + NAME + "Moved' WHERE aff_network_id = " + record);
        expect.match(await decide(ctx, id, 'Approve'), /^The record changed after this page showed it, so nothing was applied\./, 'it says why');
        expect.eq(nameOf(db, record), NAME + 'Moved', 'nothing was applied');
        expect.match(await ui.text(card(id) + ' [data-field="aff_network_name"]'), /PC Browser Moved/, 'and draws the record as it is');
        expect.eq(await decide(ctx, id, 'Approve'), 'Approved: the change was made.', 'a second look approves it');
        expect.eq(nameOf(db, record), NAME + 'Proposed', 'as shown');
      },
    },
    {
      name: 'An answer that never came is not called a failure or a success',
      async run(ctx) {
        const { page, db, expect, session } = ctx;
        const record = category(db, NAME + 'Lost');
        const lost = await propose(ctx, 'PUT', '/aff-networks/' + record, { aff_network_name: NAME + 'Landed' });
        await open(ctx, lost);
        await page.route('**/apply', async (route) => { await route.fetch(); await route.abort(); });
        const landed = await decide(ctx, lost, 'Approve');
        await page.unroute('**/apply');
        expect.eq(landed, 'The change was made, but not everything after it went through. Prosper202 did not answer.', 'a change that landed is said to have');
        expect.eq(nameOf(db, record), NAME + 'Landed', 'it had');

        const never = await propose(ctx, 'PUT', '/aff-networks/' + record, { aff_network_name: NAME + 'Never' });
        await open(ctx, never);
        await page.route('**/apply', (route) => route.abort());
        const sent = await decide(ctx, never, 'Approve');
        await page.unroute('**/apply');
        expect.eq(sent, 'Not applied yet: it still waits for you. Prosper202 did not answer.', 'one that never arrived still waits');

        await page.route('**/apply', (route) => route.fulfill({ status: 500, contentType: 'text/html', body: 'gone' }));
        await page.route('**/review', async (route) => {
          const answer = await route.fetch();
          const body = await answer.json();
          body.data.change.status = 'apply_interrupted';
          return route.fulfill({ response: answer, json: body });
        });
        const unknown = await decide(ctx, never, 'Approve');
        expect.match(unknown, /^It is not known whether the change was made\./, 'an apply that was cut off is unknown');
        await page.unroute('**/apply');
        await page.unroute('**/review');

        await open(ctx, never);
        await page.route('**/apply', (route) => route.fulfill({ status: 409, contentType: 'application/json', body: '{"message":"Change expired."}' }));
        await page.route('**/review', async (route) => {
          const answer = await route.fetch();
          const body = await answer.json();
          body.data.change.expired = true;
          return route.fulfill({ response: answer, json: body });
        });
        expect.eq(await decide(ctx, never, 'Approve'), 'It expired before this was answered, so nothing was changed.', 'one that ran out while the page was open is said to have');
        await page.unroute('**/review');
        await page.unroute('**/apply');

        await open(ctx, never);
        await page.route('**/staged-changes/' + never + '/*', (route) => route.fulfill({ status: 401, contentType: 'application/json', body: '{"message":"Authentication required"}' }));
        expect.eq(await decide(ctx, never, 'Approve'), 'Not applied. You are signed out. Reload the page to sign in again.', 'a session that ended is not left as unknown');
        await page.unroute('**/staged-changes/' + never + '/*');
        session.errors.length = 0;
      },
    },
    {
      name: 'A delete says what goes, and asks once more',
      async run(ctx) {
        const { ui, db, expect, shot, session } = ctx;
        const record = category(db, NAME + 'Doomed');
        const id = await propose(ctx, 'DELETE', '/aff-networks/' + record);
        await open(ctx, id);
        expect.eq(await ui.text(card(id) + ' .p202-panel__title'), 'Delete campaign category “' + NAME + 'Doomed”', 'the title names it');
        await shot('delete');
        session.expectDialog('dismiss');
        await ui.page.click(card(id) + ' button:text-is("Approve the delete")');
        session.endDialogExpectation();
        expect.eq(session.lastDialog, 'Approve this delete? It is made now.', 'it asks');
        const deleted = () => db.value('SELECT aff_network_deleted FROM 202_aff_networks WHERE aff_network_id = ' + record);
        expect.eq(deleted(), '0', 'no is no');
        await decide(ctx, id, 'Approve the delete');
        expect.eq(deleted(), '1', 'yes deletes it');
      },
    },
    {
      name: 'Decided changes are under Earlier, and the notice setting saves',
      async run(ctx) {
        const { app, ui, expect } = ctx;
        await app.goto(PAGE);
        await ui.page.click('[data-earlier] > summary');
        await ui.untilInPage(() => document.querySelectorAll('[data-earlier] [data-status="applied"]').length > 0, null, { describe: 'the approved changes' });
        expect.match(await ui.text('[data-earlier] [data-status="applied"] .p202-panel__body > p:last-child'), /^Approved .+ by .+\.$/, 'who approved it');
        const heads = '[data-earlier] [data-status="applied"] thead th';
        await ui.untilInPage((selector) => document.querySelector(selector) !== null, heads, { describe: 'an approved change with values' });
        expect.eq((await ui.texts(heads)).slice(0, 2), ['Field', 'Asked for'], 'its values are what was asked, not what the record holds');
        expect.notOk(await ui.page.isChecked('#notify-proposals'), 'the notice is off');
        await ui.check('#notify-proposals');
        await app.submit('#notices button[type="submit"]');
        expect.match(await app.messages(), /You will be told when a change is proposed\./, 'saving says so');
        expect.ok(await ui.page.isChecked('#notify-proposals'), 'and it stays on');
        await ui.page.click('#notify-proposals');
        await app.submit('#notices button[type="submit"]');
      },
    },
    {
      name: 'On a phone and in the dark, the page holds together',
      async run(ctx) {
        const { app, config, db, expect, withSession } = ctx;
        const record = category(db, NAME + 'Phone');
        const long = NAME + 'https://offer.example/?q=' + 'x'.repeat(180);
        const id = await propose(ctx, 'PUT', '/aff-networks/' + record, { aff_network_name: long });
        await withSession({ viewport: { width: 390, height: 844 }, colorScheme: 'dark' }, async (phone) => {
          await open(phone, id);
          await checks.accountPageBaseline(phone, { name: 'Proposed changes, phone', path: PAGE });
          await drawn(phone, id, 'staged');
          await drawnBaseline(phone, id);
          const box = await phone.ui.box(card(id) + ' button:text-is("Approve")');
          expect.ok(box !== null && box.x >= 0 && box.x + box.width <= 390, 'Approve is on the screen', JSON.stringify(box));
          await phone.page.screenshot({ path: path.join(config.shots, 'proposed-changes-phone.png'), fullPage: true });
        });
        await app.goto(PAGE);
      },
    },
  ],
};
