'use strict';

/*
 * The Account family on the v2 shell (U6), driven the way a person drives it.
 *
 * tests/live/account-pages.sh proves the forms over HTTP, refusals included.
 * What is here is what only a browser can answer: every page's baseline at a
 * desktop and a phone width and in both themes (lib/checks.js ACCOUNT_PAGES),
 * native validation letting through what the server then refuses in its own
 * words, the Advanced disclosures that remember, the ad click id parameters
 * refused and shown back, a new API key shown once with Copy,
 * and every confirmation — saying no must change nothing, saying yes must do
 * what the dialog said.
 *
 * Everything that claims a write reads the database.
 */

const { spawn } = require('child_process');
const checks = require('../lib/checks');

const PROBE_USER = 'u6_browser_user';
const PROBE_EMAIL = 'u6-browser@example.test';

function dropProbeUser(db) {
  const ids = db.value("SELECT IFNULL(GROUP_CONCAT(user_id), '') FROM 202_users WHERE user_name='" + PROBE_USER + "'");
  if (ids) {
    db.write('DELETE FROM 202_user_role WHERE user_id IN (' + ids + ')');
    db.write('DELETE FROM 202_users_pref WHERE user_id IN (' + ids + ')');
    db.write('DELETE FROM 202_users WHERE user_id IN (' + ids + ')');
  }
}

module.exports = {
  name: 'account-pages',
  title: 'Account (U6)',

  async reset(db) {
    dropProbeUser(db);
    db.write("DELETE FROM 202_dni_networks WHERE networkId='u6browser'");
  },

  async setup(ctx) {
    await ctx.app.login();
    ctx.state.owner = ctx.db.value("SELECT user_id FROM 202_users WHERE user_name='" + ctx.config.user + "'");
    ctx.state.keys = ctx.db.value('SELECT COUNT(*) FROM 202_api_keys WHERE user_id=' + ctx.state.owner);
  },

  scenarios: [
    {
      name: 'Reaching Personal settings the way a user does',
      async run(ctx) {
        const { app, ui, expect } = ctx;
        await app.goto('/202-account/');
        await ui.click('#account-dropdown summary');
        await ui.clickThrough('#PersonalSettingsPage');
        expect.eq(new URL(ui.page.url()).pathname, '/202-account/account.php', 'the account menu leads to the page');
        await checks.baseline(ctx);
      },
    },

    {
      name: 'Every Account page at 1280px, light',
      async run(ctx) {
        for (const page of checks.ACCOUNT_PAGES) {
          await checks.accountPageBaseline(ctx, page);
        }
      },
    },

    {
      name: 'Every Account page at 390px, light',
      async run(ctx) {
        const { withSession, expect, config } = ctx;
        await withSession({ viewport: { width: 390, height: 844 } }, async (phone) => {
          for (const page of checks.ACCOUNT_PAGES) {
            await checks.accountPageBaseline({ ...ctx, ...phone }, page);
          }
          await phone.app.goto('/202-account/account.php');
          await phone.page.screenshot({ path: require('path').join(config.shots, 'account-pages-phone-settings.png'), fullPage: true });
          expect.ok(true, 'phone screenshots written');
        });
      },
    },

    {
      name: 'Every Account page in the dark theme, at 1280px and 390px',
      async run(ctx) {
        const { withSession, config } = ctx;
        for (const width of [1280, 390]) {
          await withSession({ colorScheme: 'dark', viewport: { width, height: 900 } }, async (dark) => {
            for (const page of checks.ACCOUNT_PAGES) {
              const sub = { ...ctx, ...dark };
              await checks.accountPageBaseline(sub, page);
              await checks.darkThemeApplies(sub);
            }
            await dark.app.goto('/202-account/api-integrations.php');
            await dark.page.screenshot({ path: require('path').join(config.shots, 'account-pages-dark-' + width + '-integrations.png'), fullPage: true });
          });
        }
      },
    },

    {
      name: 'Personal settings: Advanced is closed by default and remembers being opened',
      async run(ctx) {
        const { app, ui, expect } = ctx;
        await app.goto('/202-account/account.php');
        const advanced = 'details[data-p202-remember="account-profile-advanced"]';
        expect.eq(await app.disclosureOpen(advanced), false, 'Advanced starts closed');
        expect.notOk(await ui.visible('#user_keyword_searched_or_bidded'), 'its fields are hidden until opened');
        await app.openDisclosure(advanced);
        expect.ok(await ui.visible('#user_keyword_searched_or_bidded'), 'opening it reveals the keyword preference');
        await ui.page.reload({ waitUntil: 'load' });
        await ui.ready();
        expect.eq(await app.disclosureOpen(advanced), true, 'and it is still open after a reload');
        // Put it back for the scenarios after this one.
        await ui.page.evaluate(() => { try { localStorage.clear(); } catch (e) { /* ignore */ } });
      },
    },

    {
      name: 'Personal settings: the browser lets through what the server refuses, and the server says so',
      async run(ctx) {
        const { app, ui, db, expect, state } = ctx;
        const before = db.value('SELECT user_email FROM 202_users WHERE user_id=' + state.owner);
        await app.goto('/202-account/account.php');
        // A valid address to the browser, not to PHP's filter: the server's
        // sentence has to reach the page under the field.
        await ui.fill({ '#user_email': 'a@b' });
        expect.ok((await ui.validity('#user_email')).valid, 'the browser accepts a@b');
        await app.submit('#profile button[type="submit"]');
        expect.eq(await ui.text('#profile .invalid-feedback'), 'Please enter a valid email address.', 'the server refuses it under the field');
        expect.eq(await ui.value('#user_email'), 'a@b', 'what was typed is kept');
        expect.eq(db.value('SELECT user_email FROM 202_users WHERE user_id=' + state.owner), before, 'and nothing was saved');

        await ui.fill({ '#user_email': '' });
        expect.notOk((await ui.validity('#user_email')).valid, 'an empty email is stopped by the browser first');
      },
    },

    {
      name: 'Personal settings: saving the profile',
      async run(ctx) {
        const { app, ui, db, expect, state } = ctx;
        const before = db.value('SELECT user_daily_email FROM 202_users_pref WHERE user_id=' + state.owner);
        db.write("UPDATE 202_users_pref SET user_daily_email='05' WHERE user_id=" + state.owner);
        await app.goto('/202-account/account.php');
        // The hosted daily email was switched off on 2026-10-29.
        expect.notOk(await ui.exists('#user_daily_email'), 'there is no daily email report setting');
        await app.submit('#profile button[type="submit"]');
        expect.match(await app.messages(), /Your settings are saved\./, 'it says it saved');
        expect.eq(db.value('SELECT user_daily_email FROM 202_users_pref WHERE user_id=' + state.owner), '05', 'and leaves the stored daily email hour as it was');
        db.write("UPDATE 202_users_pref SET user_daily_email='" + before + "' WHERE user_id=" + state.owner);
      },
    },

    {
      name: 'Personal settings: Match conversions by ad click id is under Advanced, says why it refuses a macro where the page lands, and shows what it saved',
      async run(ctx) {
        const { withSession, db, expect, state, config } = ctx;
        const field = '#user_pref_click_id_params';
        const advanced = 'details[data-p202-remember="account-profile-advanced"]';
        const stored = () => db.value('SELECT user_pref_click_id_params FROM 202_users_pref WHERE user_id=' + state.owner);
        const before = stored();
        // A desktop that scrolls and a phone: where the refusal shows has to be measured where it could be missed.
        for (const viewport of [{ width: 1280, height: 800 }, { width: 390, height: 844 }]) {
          await withSession({ viewport }, async (at) => {
            const { app, ui } = at;
            const size = viewport.width + 'px';
            db.write("UPDATE 202_users_pref SET user_pref_click_id_params='' WHERE user_id=" + state.owner);
            await app.goto('/202-account/account.php');
            await ui.page.evaluate(() => { try { localStorage.clear(); } catch (e) { /* ignore */ } });
            await ui.page.reload({ waitUntil: 'load' });
            await ui.ready();
            expect.eq(await app.disclosureOpen(advanced), false, size + ': Advanced starts closed');
            expect.notOk(await ui.visible(field), size + ': the field is hidden until Advanced is opened');
            await checks.baseline({ ...ctx, ...at });

            await app.openDisclosure(advanced);
            expect.ok(await ui.visible(field), size + ': opening Advanced shows it');
            expect.eq(await ui.text('label[for="user_pref_click_id_params"]'), 'Match conversions by ad click id', size + ': its label');
            expect.eq(await ui.horizontalOverflow(), 0, size + ': nothing overflows with Advanced open');
            const box = await ui.box(field);
            expect.ok(box.width >= 200 && box.x >= 0 && box.x + box.width <= viewport.width, size + ': the field fits the page (' + Math.round(box.width) + 'px wide)');
            await checks.baseline({ ...ctx, ...at });
            await at.page.screenshot({ path: require('path').join(config.shots, 'account-pages-click-id-params-' + viewport.width + '.png'), fullPage: true });

            // The network's macro, braces and all: what someone pasting from a postback URL types.
            await ui.fill({ [field]: '{aff_sub3}' });
            await app.submit('#profile button[type="submit"]');
            expect.eq(await app.disclosureOpen(advanced), true, size + ': a refusal inside Advanced opens it');
            const refusal = field + ' ~ .invalid-feedback';
            expect.match(await ui.text(refusal), /is not a parameter name/, size + ': the server says why under the field');
            expect.eq(await ui.value(field), '{aff_sub3}', size + ': what was typed is kept');
            expect.eq(stored(), '', size + ': and nothing was saved');
            // The box is far below the fold, so the reason is also in the message the page lands on.
            const landed = await ui.page.evaluate(() => {
              const flash = document.querySelector('[data-p202-flashes] .p202-flash__body');
              const r = flash ? flash.getBoundingClientRect() : null;
              return { text: flash ? flash.textContent : '', seen: !!r && r.height > 0 && r.top >= 0 && r.bottom <= window.innerHeight };
            });
            expect.match(landed.text, /Match conversions by ad click id, under Advanced: .*is not a parameter name/, size + ': the message at the top names the field and why');
            expect.ok(landed.seen, size + ': and it is on screen where the page lands');
            await at.page.screenshot({ path: require('path').join(config.shots, 'account-pages-click-id-params-refused-' + viewport.width + '.png') });

            await ui.fill({ [field]: ' Aff_Sub3, sub5 ' });
            await app.submit('#profile button[type="submit"]');
            expect.match(await app.messages(), /Your settings are saved\./, size + ': it says it saved');
            expect.eq(stored(), 'aff_sub3,sub5', size + ': the names are stored as a postback\'s are read');
            if (!(await app.disclosureOpen(advanced))) {
              await app.openDisclosure(advanced);
            }
            expect.eq(await ui.value(field), 'aff_sub3,sub5', size + ': and shown back');
          });
        }
        db.write("UPDATE 202_users_pref SET user_pref_click_id_params='" + before + "' WHERE user_id=" + state.owner);
      },
    },

    {
      name: 'API keys: generate, shown once, copy, and revoke only when confirmed',
      async run(ctx) {
        const { app, ui, db, expect, state } = ctx;
        await app.goto('/202-account/account.php');
        await app.submit('#api-keys button:has-text("Generate")');
        expect.match(await app.messages(), /API key created/, 'generating says so');
        const key = (await ui.text('#api-keys [data-new-api-key] pre')).trim();
        expect.match(key, /^[0-9a-f]{64}$/, 'the new 64-hex key is shown once');
        expect.eq(db.value('SELECT COUNT(*) FROM 202_api_keys WHERE user_id=' + state.owner
          + " AND key_hash=SHA2('" + key + "', 256) AND api_key LIKE '!%' AND CHAR_LENGTH(api_key)=65 AND api_key<>'" + key + "'"),
          '1', 'only its hash is stored, the key column holds a placeholder');
        await ui.page.context().grantPermissions(['clipboard-read', 'clipboard-write']).catch(() => {});
        const copied = await app.copy('#api-keys [data-new-api-key] .p202-copy');
        expect.eq(copied, key, 'Copy puts the whole key on the clipboard');

        const ref = db.value("SELECT SHA2('" + key + "', 256)");
        const row = '#api-keys [data-api-key-row]:has(input[name="api_key_ref"][value="' + ref + '"])';
        const masked = await ui.text(row + ' pre');
        expect.ok(masked.startsWith(key.slice(0, 8)), 'the list shows its first 8 characters', masked);
        expect.notOk(masked.includes(key), 'and masks the rest', masked);
        await app.goto('/202-account/account.php');
        expect.notOk((await ui.page.content()).includes(key), 'a reload shows the key nowhere');

        const said = await app.confirmAnd('dismiss', row + ' button:has-text("Revoke")');
        expect.match(said, /Revoke this API key\?/, 'revoking asks first', said || '(no dialog)');
        expect.eq(db.value("SELECT COUNT(*) FROM 202_api_keys WHERE key_hash='" + ref + "'"), '1', 'saying no keeps the key');
        await app.confirmAnd('accept', row + ' button:has-text("Revoke")');
        expect.eq(db.value("SELECT COUNT(*) FROM 202_api_keys WHERE key_hash='" + ref + "'"), '0', 'saying yes revokes it');
        expect.match(await app.messages(), /API key revoked/, 'and says so');
        expect.eq(db.value('SELECT COUNT(*) FROM 202_api_keys WHERE user_id=' + state.owner), state.keys, 'back to the keys it had');
      },
    },

    {
      name: 'Password: a wrong current password is refused under its field',
      async run(ctx) {
        const { app, ui, db, expect, state } = ctx;
        const hash = db.value('SELECT user_pass FROM 202_users WHERE user_id=' + state.owner);
        await app.goto('/202-account/account.php#password');
        await ui.fill({ '#user_pass': 'not-the-password', '#new_user_pass': 'Browser-Pass-1', '#retype_new_user_pass': 'Browser-Pass-1' });
        await app.submit('#password button[type="submit"]');
        expect.eq(await ui.text('#password .invalid-feedback'), 'Your old password was typed incorrectly.', 'the sentence is under the current password');
        expect.eq(await ui.value('#user_pass'), '', 'no password is put back into a field');
        expect.eq(db.value('SELECT user_pass FROM 202_users WHERE user_id=' + state.owner), hash, 'and the password is unchanged');
      },
    },

    {
      name: 'Users: add, a server refusal, edit the role, remove only when confirmed',
      async run(ctx) {
        const { app, ui, db, expect } = ctx;
        await app.goto('/202-account/user-management.php');
        expect.ok(await ui.visible('.p202-empty__title'), 'an empty list says so and offers the first step');
        await ui.fill({
          '#user_fname': 'Browser', '#user_lname': 'Probe', '#user_email': PROBE_EMAIL,
          '#user_name': PROBE_USER, '#user_password': 'Browser-Pass-1', '#user_password2': 'Browser-Pass-1',
        });
        await ui.select('#user_role', '4');
        await app.submit('#user-form button[type="submit"]');
        expect.match(await app.messages(), /is added as Campaign optimizer/, 'adding says who and as what');
        const id = db.value("SELECT user_id FROM 202_users WHERE user_name='" + PROBE_USER + "' AND user_deleted=0");
        expect.ok(id !== '', 'the user row exists');
        expect.eq(db.value('SELECT role_id FROM 202_user_role WHERE user_id=' + (id || 0)), '4', 'with role 4');

        // Same username again: the browser has nothing to object to; the server does.
        await ui.fill({
          '#user_fname': 'Second', '#user_lname': 'Probe', '#user_email': 'u6-second@example.test',
          '#user_name': PROBE_USER, '#user_password': 'Browser-Pass-1', '#user_password2': 'Browser-Pass-1',
        });
        await app.submit('#user-form button[type="submit"]');
        expect.match(await app.fieldErrors().then((e) => e.join(' | ')), /The username you entered already exists\./, 'a taken username is refused under the field');

        await app.goto('/202-account/user-management.php');
        await ui.clickThrough('[data-user-id="' + id + '"] a:has-text("edit")');
        expect.eq(await ui.value('#user_email'), PROBE_EMAIL, 'the edit form opens with the user');
        await ui.select('#user_role', '3');
        await app.submit('#user-form button:has-text("Save changes")');
        expect.eq(db.value('SELECT role_id FROM 202_user_role WHERE user_id=' + id), '3', 'the role changed to Campaign manager');

        const remove = '[data-user-id="' + id + '"] button:has-text("remove")';
        const said = await app.confirmAnd('dismiss', remove);
        expect.match(said, /Remove Browser Probe\?/, 'removing asks first, by name', said || '(no dialog)');
        expect.eq(db.value('SELECT user_deleted FROM 202_users WHERE user_id=' + id), '0', 'saying no keeps the user');
        await app.confirmAnd('accept', remove);
        expect.eq(db.value('SELECT user_deleted FROM 202_users WHERE user_id=' + id), '1', 'saying yes removes them');
        dropProbeUser(db);
      },
    },

    {
      name: 'API integrations: a PayKickstart IPN key is added from its disclosure, never shown back, and removed only when confirmed',
      async run(ctx) {
        const { app, ui, db, expect, state } = ctx;
        const stored = () => db.value("SELECT IFNULL(paykickstart_ipn_secret_keys, '') FROM 202_users_pref WHERE user_id=" + state.owner);
        const before = stored();
        db.write('UPDATE 202_users_pref SET paykickstart_ipn_secret_keys=NULL WHERE user_id=' + state.owner);
        try {
          await app.goto('/202-account/api-integrations.php');
          expect.ok(!(await ui.page.$eval('#paykickstart details.p202-disclosure', (d) => d.open)), 'the key form starts closed');
          await ui.click('#paykickstart summary');
          await ui.fill({ '#paykickstart_ipn_secret_key': 'u6-browser-pk-KEY1' });
          await app.submit('#paykickstart .p202-disclosure button[type="submit"]');
          expect.match(await app.messages(), /PayKickstart IPN secret key was saved; 1 key is stored/, 'saving says so');
          expect.eq(stored(), 'u6-browser-pk-KEY1', 'and stores it');
          expect.ok(!(await ui.page.content()).includes('u6-browser-pk-KEY1'), 'the page never shows the key back');
          expect.match(await ui.page.textContent('#paykickstart'), /Key ending …KEY1/, 'it lists the key by its last characters');

          const remove = '#paykickstart button:has-text("remove")';
          const said = await app.confirmAnd('dismiss', remove);
          expect.match(said, /Remove this key\?/, 'removing asks first', said || '(no dialog)');
          expect.eq(stored(), 'u6-browser-pk-KEY1', 'saying no keeps it');
          await app.confirmAnd('accept', remove);
          expect.eq(stored(), '', 'saying yes removes it');
        } finally {
          db.write('UPDATE 202_users_pref SET paykickstart_ipn_secret_keys=' + (before === '' ? 'NULL' : "'" + before.replace(/'/g, "''") + "'")
            + ' WHERE user_id=' + state.owner);
        }
      },
    },

    {
      name: 'API integrations: JVZoo shows an affiliate URL and a vendor URL, and saves its key trimmed from its disclosure',
      async run(ctx) {
        const { app, ui, db, expect, state } = ctx;
        const stored = () => db.value("SELECT IFNULL(jvzoo_ipn_secret_key, '') FROM 202_users_pref WHERE user_id=" + state.owner);
        const before = stored();
        db.write('UPDATE 202_users_pref SET jvzoo_ipn_secret_key=NULL WHERE user_id=' + state.owner);
        try {
          await app.goto('/202-account/api-integrations.php');
          const copies = await ui.page.$$eval('#jvzoo [data-p202-copy]', (els) => els.map((el) => el.getAttribute('data-p202-copy')));
          expect.eq(copies.length, 2, 'two URLs to copy');
          expect.match(copies[0] || '', /\/tracking202\/static\/jvzoo\.php\?role=affiliate$/, 'the affiliate\'s first');
          expect.match(copies[1] || '', /\/tracking202\/static\/jvzoo\.php\?role=vendor$/, 'the vendor\'s second');
          expect.match(await ui.page.textContent('#jvzoo .p202-pill'), /Not connected/, 'no key, not connected');
          expect.ok(!(await ui.page.$eval('#jvzoo details.p202-disclosure', (d) => d.open)), 'the key form starts closed');
          await ui.click('#jvzoo summary');
          await ui.fill({ '#jvzoo_ipn_secret_key': '  u6-browser-JVZIPN-key  ' });
          await app.submit('#jvzoo .p202-disclosure button[type="submit"]');
          expect.match(await app.messages(), /Your JVZoo secret key was saved/, 'saving says so');
          expect.eq(stored(), 'u6-browser-JVZIPN-key', 'and stores it trimmed, as the endpoint signs with it');
          expect.match(await ui.page.textContent('#jvzoo .p202-pill'), /Connected/, 'connected once a key is stored');
        } finally {
          db.write('UPDATE 202_users_pref SET jvzoo_ipn_secret_key=' + (before === '' ? 'NULL' : "'" + before.replace(/'/g, "''") + "'")
            + ' WHERE user_id=' + state.owner);
        }
      },
    },

    {
      name: 'API integrations: a key saves from its disclosure; a DNI network is removed only when confirmed',
      async run(ctx) {
        const { app, ui, db, expect, state } = ctx;
        const before = db.value("SELECT IFNULL(ipqs_api_key, '') FROM 202_users_pref WHERE user_id=" + state.owner);
        await app.goto('/202-account/api-integrations.php');
        await ui.click('#ipqs summary');
        await ui.fill({ '#ipqs_api_key': 'u6-browser-ipqs' });
        await app.submit('#ipqs button[type="submit"]');
        expect.match(await app.messages(), /IPQualityScore API key was saved/, 'saving says so');
        expect.eq(db.value('SELECT ipqs_api_key FROM 202_users_pref WHERE user_id=' + state.owner), 'u6-browser-ipqs', 'and stores it');
        db.write("UPDATE 202_users_pref SET ipqs_api_key='" + before + "' WHERE user_id=" + state.owner);

        db.write("INSERT INTO 202_dni_networks (user_id, networkId, name, type, apiKey, affiliateId, time, processed, shortDescription, favIcon) VALUES (1, 'u6browser', 'U6 Browser Network', 'HasOffers', 'u6-browser-dni-key', NULL, UNIX_TIMESTAMP(), 1, '', '')");
        await app.goto('/202-account/api-integrations.php');
        const remove = '#dni tr:has-text("U6 Browser Network") button:has-text("Remove")';
        const said = await app.confirmAnd('dismiss', remove);
        expect.match(said, /Remove U6 Browser Network\?/, 'removing asks first, by name', said || '(no dialog)');
        expect.eq(db.value("SELECT COUNT(*) FROM 202_dni_networks WHERE networkId='u6browser'"), '1', 'saying no keeps it');
        await app.confirmAnd('accept', remove);
        expect.eq(db.value("SELECT COUNT(*) FROM 202_dni_networks WHERE networkId='u6browser'"), '0', 'saying yes removes it');

        if (await ui.exists('#dni_network option[data-type="Cake"]')) {
          const cake = await ui.page.$eval('#dni_network option[data-type="Cake"]', (o) => o.value);
          await ui.select('#dni_network', cake);
          expect.ok(await ui.visible('#dni_network_affiliate_id'), 'a Cake network asks for the affiliate ID');
          expect.eq(await ui.value('#dni_network_type'), 'Cake', 'and sends its type');
        } else {
          expect.skip('a Cake network asks for the affiliate ID', 'no Cake network in the DNI list this instance received');
        }
      },
    },

    {
      // The footer pings the cron as every page loads. That run was recorded
      // as a cron job's, so turning AutoCron on from Settings was refused as
      // unneeded by the page's own ping; and the refusal rendered at the top
      // of the page while the redirect scrolled to #autocron, out of view.
      name: "Settings: AutoCron after the page's own cron ping, said where the switch is",
      async run(ctx) {
        const { db, expect, state, withSession } = ctx;
        const unneeded = /A cron job ran on this install in the last five minutes, so AutoCron may not be needed/;
        const original = db.value('SELECT auto_cron FROM 202_users_pref WHERE user_id=' + state.owner);
        // Viewports where the page is longer than the screen, so landing on
        // #autocron scrolls past the top of the page (at 1280x1000 it does not).
        for (const viewport of [{ width: 1280, height: 800 }, { width: 390, height: 844 }]) {
          const at = viewport.width + 'px: ';
          await withSession({ viewport }, async ({ app, ui }) => {
            // Where the person is looking once the redirect lands on #autocron
            // (the shell scrolls smoothly, so it is waited for, not read at load).
            const inView = async (what) => {
              let landed = true;
              await ui.untilInPage(() => {
                const y = document.getElementById('autocron').getBoundingClientRect().y;
                return y >= 0 && y < 120;
              }, undefined, { describe: 'the redirect to land on #autocron', timeout: 5000 }).catch(() => { landed = false; });
              const seen = await ui.page.evaluate(() => {
                const flashes = document.querySelector('[data-p202-flashes]');
                const r = flashes ? flashes.getBoundingClientRect() : null;
                return {
                  scrollY: Math.round(window.scrollY),
                  panel: Math.round(document.getElementById('autocron').getBoundingClientRect().y),
                  flash: r ? { y: Math.round(r.y), height: Math.round(r.height) } : null,
                  inPanel: flashes !== null && flashes.closest('#autocron') !== null,
                };
              });
              expect.ok(landed && seen.scrollY > 0, at + 'the redirect lands on the AutoCron panel', JSON.stringify(seen));
              expect.ok(seen.flash !== null && seen.flash.y >= 0 && seen.flash.y + seen.flash.height <= viewport.height, at + what + ' is in view', JSON.stringify(seen));
              expect.ok(seen.inPanel, at + what + ' is in the AutoCron panel', JSON.stringify(seen));
            };
            db.write("UPDATE 202_users_pref SET auto_cron='0' WHERE user_id=" + state.owner);
            db.write('DELETE FROM 202_cronjob_logs');
            db.write("DELETE FROM 202_cronjobs WHERE cronjob_type='secon'");

            const pinging = ui.page.waitForRequest((r) => r.url().includes('/202-cronjobs/'), { timeout: 20000 });
            await app.goto('/202-account/administration.php');
            const ping = await pinging;
            await ping.response();
            expect.match(ping.url(), /\/202-cronjobs\/\?page_ping=1$/, at + 'the page pings the cron as it loads');
            await ui.until(() => db.value("SELECT COUNT(*) FROM 202_cronjobs WHERE cronjob_type='secon'") !== '0', { describe: "the ping's run" });
            expect.eq(db.value('SELECT COUNT(*) FROM 202_cronjob_logs'), '0', at + 'the ping runs the cron and is not recorded as a cron job');

            await ui.check('#autocron_on');
            await app.submit('#autocron button[type="submit"]');
            const said = await app.messages();
            expect.notMatch(said, unneeded, at + 'turning AutoCron on is not refused by that ping');
            expect.ok(said !== '', at + 'the switch says what the service answered', said);
            await inView('what it says');

            // A scheduler's run is still the reason to leave AutoCron off.
            db.write('REPLACE INTO 202_cronjob_logs (id, last_execution_time) VALUES (1, UNIX_TIMESTAMP())');
            await app.goto('/202-account/administration.php');
            await ui.check('#autocron_on');
            await app.submit('#autocron button[type="submit"]');
            expect.match(await app.messages(), unneeded, at + 'a cron job that ran leaves AutoCron off, and says so');
            await inView('the refusal');

            // Anyone can open the cron's address, so the record is no proof:
            // the owner may say the run was not their cron job's.
            const anyway = '#autocron_no_own_job_form button[type="submit"]';
            expect.ok(await ui.visible(anyway), at + 'and offers to turn it on anyway');
            await app.submit(anyway);
            const answered = await app.messages();
            expect.notMatch(answered, unneeded, at + "the owner's word is taken");
            expect.ok(answered !== '', at + 'the switch says what the service answered', answered);
          });
        }
        db.write("UPDATE 202_users_pref SET auto_cron='" + original + "' WHERE user_id=" + state.owner);
      },
    },

    {
      name: 'Settings: deleting click data asks first, and saying no schedules nothing',
      async run(ctx) {
        const { app, ui, db, expect, state } = ctx;
        const marker = () => db.value("SELECT IFNULL(user_delete_data_clickid, 'NULL') FROM 202_users_pref WHERE user_id=" + state.owner);
        const before = marker();
        await app.goto('/202-account/administration.php');
        await ui.click('#database summary');
        await ui.fill({ '#erase_clicks_date': '2020-01-01' });
        const said = await app.confirmAnd('dismiss', '#erase_clicks_form button[type="submit"]');
        expect.match(said, /delete all your click data from before this date/, 'it asks first', said || '(no dialog)');
        expect.eq(marker(), before, 'saying no schedules nothing');

        await ui.fill({ '#auto_erase_clicks_date': '45' });
        await app.submit('#database button:has-text("Save")');
        expect.match(await app.messages(), /older than 45 days/, 'retention saves');
        expect.eq(db.value('SELECT user_auto_database_optimization_days FROM 202_users_pref WHERE user_id=' + state.owner), '45', 'and is stored');
        db.write('UPDATE 202_users_pref SET user_auto_database_optimization_days=0 WHERE user_id=' + state.owner);
      },
    },

    {
      name: 'Settings: the GeoIP database panel gives the file\'s age, never sends a stored key back, and Remove asks first',
      async run(ctx) {
        const { app, ui, db, expect } = ctx;
        const key = 'browserPass_0123456789abcdef_mmk';
        db.write('DELETE FROM 202_geoip_refresh');
        await app.goto('/202-account/administration.php');
        const panel = await ui.page.evaluate(() => {
          const p = document.querySelector('#geoip');
          return p ? p.innerText : null;
        });
        expect.ok(panel !== null, 'the GeoIP database panel is on Settings');
        expect.match(panel || '', /Built\s+[A-Z][a-z]{2} \d{1,2}, \d{4} · [\d,]+ days ago/, 'it gives the build date and the age', panel);
        expect.ok(await ui.page.evaluate(() => document.querySelector('#geoip details.p202-disclosure').open),
          'with no account stored, the set-up form is open');

        await ui.fill({ '#geoip_account_id': '424242', '#geoip_license_key': key });
        await app.submit('#geoip button[type="submit"]:has-text("Save")');
        expect.match(await app.messages(), /Saved\. The cron job refreshes the GeoIP database/, 'saving says so');
        expect.eq(db.value('SELECT account_id FROM 202_geoip_refresh WHERE refresh_id=1'), '424242', 'and stores the account ID');
        // The shell scrolls to #geoip smoothly: waited for, not read at load.
        await ui.untilInPage(() => {
          const y = document.getElementById('geoip').getBoundingClientRect().y;
          return y >= 0 && y < 120;
        }, undefined, { describe: 'the redirect to land on #geoip', timeout: 5000 }).catch(() => {});
        const seen = await ui.page.evaluate(() => {
          const f = document.querySelector('[data-p202-flashes]');
          const r = f ? f.getBoundingClientRect() : null;
          return { inPanel: !!(f && f.closest('#geoip')), inView: !!r && r.y >= 0 && r.y + r.height <= window.innerHeight };
        });
        expect.ok(seen.inPanel && seen.inView, 'the message is in the GeoIP panel, in view', JSON.stringify(seen));
        expect.eq(await ui.page.inputValue('#geoip_license_key'), '', 'the licence key box is empty: a stored key is never sent back');
        expect.ok(!(await ui.page.content()).includes(key), 'and the page carries the key nowhere');

        const asked = await app.confirmAnd('dismiss', '#geoip button:has-text("Remove the account")');
        expect.match(asked || '', /Remove the MaxMind account ID and licence key\?/, 'Remove the account asks first', asked || '(no dialog)');
        expect.eq(db.value('SELECT license_key FROM 202_geoip_refresh WHERE refresh_id=1'), key, 'saying no keeps the key');
        await app.confirmAnd('accept', '#geoip button:has-text("Remove the account")');
        expect.match(await app.messages(), /were removed, so the GeoIP database is no longer refreshed/, 'saying yes removes it, and says so');
        expect.eq(db.value("SELECT CONCAT(account_id, license_key) FROM 202_geoip_refresh WHERE refresh_id=1"), '', 'both are cleared');
      },
    },

    {
      name: 'Home: the getting started card can be dismissed, per browser',
      async run(ctx) {
        const { app, ui, expect } = ctx;
        await app.goto('/202-account/');
        if (!(await ui.exists('#p202-getting-started'))) {
          expect.skip('the card can be dismissed', 'every step is done on this instance, so there is no card');
          return;
        }
        expect.ok(await ui.visible('#p202-getting-started'), 'the card shows until dismissed');
        await ui.click('#p202-gs-dismiss');
        expect.notOk(await ui.visible('#p202-getting-started'), 'dismissing hides it');
        await ui.page.reload({ waitUntil: 'load' });
        await ui.ready();
        expect.notOk(await ui.visible('#p202-getting-started'), 'and it stays hidden');
        await ui.page.evaluate(() => { try { localStorage.removeItem('p202_getting_started_dismissed'); } catch (e) { /* ignore */ } });
      },
    },

    {
      name: 'Home: a getting started step ticks while the page is open',
      async run(ctx) {
        const { app, ui, db, expect } = ctx;
        await app.goto('/202-account/');
        if (!(await ui.exists('#p202-getting-started')) || !/Get a first click/.test(await ui.text('#p202-gs-body'))) {
          expect.skip('a step ticks while the page is open', 'this instance already has a click');
          return;
        }
        await checks.baseline(ctx);
        const id = 1900000000;
        db.write("INSERT INTO 202_clicks SET click_id=" + id + ", user_id=" + ctx.state.owner + ", click_time=UNIX_TIMESTAMP(), click_payout=0, click_cpc=0, click_lead=0, click_filtered=0, click_bot=0, click_alp=0, aff_campaign_id=0, landing_page_id=0, ppc_account_id=0, rotator_id=0, rule_id=0");
        try {
          await ui.until(async () => /First click recorded/.test(await ui.text('#p202-gs-body')), { describe: 'the click step to tick on its own', timeout: 20000 });
          expect.ok(true, 'the first click ticks its step with no reload');
        } finally {
          db.write('DELETE FROM 202_clicks WHERE click_id=' + id + ' AND user_id=' + ctx.state.owner);
        }
      },
    },

    {
      name: 'AI connect: the approval page shows what the link says as the link\'s words, and vouches for none of it',
      async run(ctx) {
        const { app, ui, expect } = ctx;
        const query = new URLSearchParams({
          state: 'a'.repeat(43) + '.' + 'B'.repeat(43),
          code_challenge: 'c'.repeat(43),
          code_challenge_method: 'S256',
          client_name: 'Claude',
          client_domain: 'claude.ai',
          redirect_host: 'claude.ai',
          install: ctx.config.base + '/',
          redirect_uri: 'https://mcp.tracking202.com/callback',
        });
        await app.goto('/202-account/connect-ai.php?' + query);
        // What a person reads: rendered and visible, not the source.
        const text = await ui.page.evaluate(() => document.body.innerText.replace(/\s+/g, ' '));
        expect.ok(text.includes('calls itself \u201cClaude\u201d (claude.ai)'), 'the name and site are the link\'s');
        expect.ok(text.includes("The app's name and site are what the link says; this page cannot check them."),
          'and the page says it cannot check them');
        expect.ok(text.includes('Whoever started the connection gets the access you choose'), 'and who gets the access');
        expect.notOk(/verif/i.test(text), 'nothing on the page says verified');
        expect.ok(await ui.page.isVisible('form[method="post"] button[type="submit"]'), 'the approval form is offered');
        expect.ok(await ui.page.isChecked('#access-read'), 'read only is selected when the link asks for nothing');
        expect.notOk(await ui.page.isVisible('#customer-records'), 'and the customer records stay under Advanced');

        // The MCP server's reconnect link: what a refused request lacked.
        query.set('ask_access', 'write');
        query.set('ask_customer_records', '1');
        await app.goto('/202-account/connect-ai.php?' + query);
        const asked = await ui.page.evaluate(() => document.body.innerText.replace(/\s+/g, ' '));
        expect.ok(asked.includes('The link asks for Read and change, which is not selected for you'), 'the page says who asked');
        expect.ok(asked.includes('Read and change (what the link asks for)'), 'and marks it');
        expect.eq(await ui.page.locator('input[name="access"]:checked').count(), 0, 'nothing is selected for the person');
        expect.notOk(await ui.page.evaluate(() => document.querySelector('form').checkValidity()), 'so Allow alone sends nothing');
        expect.ok(await ui.page.isVisible('#customer-records'), 'the customer records are shown');
        expect.notOk(await ui.page.isChecked('#customer-records'), 'and left for the person to tick');
      },
    },

    {
      name: 'Help answers whether tracking works, and runs a test that stays out of the reports',
      async run(ctx) {
        const { app, ui, db, expect } = ctx;
        const count = (table, owner) => db.value('SELECT COUNT(*) FROM ' + table + ' WHERE user_id=' + owner);
        const mine = [count('202_clicks', ctx.state.owner), count('202_conversion_logs', ctx.state.owner)].join();
        const testAccount = 8000000 + Number(ctx.state.owner);
        const before = Number(count('202_conversion_logs', testAccount));
        const conversionLeft = async () => {
          await app.goto('/202-account/');
          return (await ui.exists('#p202-gs-body')) && /To do:\s*Send a test conversion/.test(await ui.page.locator('#p202-gs-body').textContent());
        };
        const wasLeft = await conversionLeft();
        await app.goto('/202-account/help.php');
        expect.ok(await ui.page.isVisible('#tracking h2'), 'the panel is the first thing on Help');
        expect.notOk(await ui.page.isVisible('#tracking .list-group'), 'what was checked is folded away');
        await ui.page.click('#tracking summary');
        expect.eq(await ui.page.locator('#tracking details li').count(), 7, 'one line for each thing checked');
        await checks.baseline(ctx);
        await ui.page.click('#tracking button[type="submit"]');
        await ui.page.waitForSelector('#tracking-check-result li', { timeout: 30000 });
        const said = await ui.page.innerText('#tracking-check-result');
        expect.ok(said.includes('Your tracking works'), 'the answer says it works', said);
        expect.eq(await ui.page.locator('#tracking-check-result .p202-pill--good').count(), 4, 'every step passed');
        expect.eq(Number(count('202_conversion_logs', testAccount)), before + 1, 'the conversion is in the ledger, under the test account');
        expect.eq([count('202_clicks', ctx.state.owner), count('202_conversion_logs', ctx.state.owner)].join(), mine, 'and none of it is the account\'s');
        await app.goto('/202-account/help.php');
        expect.ok((await ui.page.innerText('#tracking')).length > 0 && await ui.page.isVisible('#tracking .alert, #tracking [role="status"], #tracking [class*="flash"]'), 'the page says so afterwards');
        if (wasLeft) {
          expect.ok(await conversionLeft(), 'and Get started still asks for a test conversion: this one never tried the network\'s URL');
        } else {
          expect.skip('Help\'s test leaves the conversion step of Get started open', 'this instance already has a conversion');
        }
      },
    },

    {
      name: 'Help does not call an old, an indirect or a waiting tracking check a pass',
      async run(ctx) {
        const { app, ui, db, expect } = ctx;
        const me = ' WHERE user_id=' + ctx.state.owner;
        const run = async () => {
          await app.goto('/202-account/help.php');
          await ui.page.click('#tracking button[type="submit"]');
          await ui.page.waitForSelector('#tracking-check-result :is(li, .alert, [role="alert"], [role="status"])', { timeout: 30000 });
          return ui.page.innerText('#tracking-check-result');
        };
        const checked = () => db.value('SELECT COUNT(*) FROM 202_setup_checks' + me);

        // Another check holds the install's turn: CheckTurn::name()'s lock, held by a session of our own.
        const holder = spawn('mysql', db.args(['-e', "SELECT GET_LOCK(CONCAT('p202tc_', SHA1(DATABASE())), 5); SELECT SLEEP(60)"]), { stdio: 'ignore' });
        const held = () => db.value("SELECT IS_USED_LOCK(CONCAT('p202tc_', SHA1(DATABASE()))) IS NOT NULL") === '1';
        const before = checked();
        try {
          await ui.until(async () => held(), { describe: 'the other check to hold its turn' });
          expect.match(await run(), /they run one at a time/, 'a second check at once is told to wait');
          expect.eq(checked(), before, 'and stores no result');
        } finally {
          // The server sleeps on after its client goes, so its session is ended first.
          const session = db.value("SELECT IFNULL(IS_USED_LOCK(CONCAT('p202tc_', SHA1(DATABASE()))), '')");
          if (session !== '') { db.write('KILL ' + session); }
          holder.kill();
        }

        const domain = db.value('SELECT user_tracking_domain FROM 202_users_pref' + me);
        db.temporarily("UPDATE 202_users_pref SET user_tracking_domain='tracking.invalid'" + me,
          "UPDATE 202_users_pref SET user_tracking_domain='" + domain + "'" + me);
        const indirect = await run();
        expect.match(indirect, /the test did not go through your tracking domain/, 'a pass that went round the tracking domain says so');
        expect.notOk(indirect.includes('Your tracking works'), 'and is not called working', indirect);
        db.restore();

        const testRow = async () => {
          await app.goto('/202-account/help.php');
          return ui.page.locator('#tracking details li', { hasText: 'Tracking check' }).textContent();
        };
        expect.match(await testRow(), /Your tracking domain changed after the latest tracking check/, 'a check of another tracking domain is no answer about this one');

        expect.match(await run(), /Your tracking works/, 'a check of this one is');
        db.write("UPDATE 202_setup_checks SET finished_at=finished_at-31*86400, check_result=JSON_SET(check_result, '$.finished_at', finished_at)" + me);
        expect.match(await testRow(), /more than 30 days old/, 'and after 30 days it is not');
        db.write('DELETE FROM 202_setup_checks' + me);
      },
    },

    {
      name: 'The primary action is reachable from the keyboard',
      async run(ctx) {
        const { app, ui, expect } = ctx;
        await app.goto('/202-account/account.php');
        let reached = false;
        for (let i = 0; i < 80 && !reached; i++) {
          await ui.page.keyboard.press('Tab');
          reached = await ui.page.evaluate(() => (document.activeElement ? document.activeElement.textContent.trim() : '') === 'Save settings');
        }
        expect.ok(reached, 'Tab reaches "Save settings"');
      },
    },

    {
      name: 'Nothing broke along the way',
      async run(ctx) {
        const { session, expect } = ctx;
        expect.ok(session.unexpectedDialogs.length === 0,
          'no confirm appeared where none was expected', session.unexpectedDialogs.join(' | '));
        expect.ok(session.errors.length === 0,
          'no JavaScript errors during the whole pass', session.errors.slice(0, 3).join(' | '));
      },
    },
  ],
};
