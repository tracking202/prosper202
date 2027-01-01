// Waiting for a yes, in a real browser: node capture-consent.js STORE PORT [part of a case's name]
// The store needs the WP Consent API plugin. The banners here are stand-ins; capture-banners.js uses the real ones.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {open, visits, touches, settings, php, sleep, run, inScript, ask} = require('./capture-lib.js');
const [store, port, only] = process.argv.slice(2);
const word = `ask${Date.now().toString(36)}`;
const id = name => `${word}_${name}`;
const PAGE = '/product/blue-mug/';

(async () => {
  // What a banner plugin does in PHP: says that this store asks first.
  php(store, `file_put_contents(WPMU_PLUGIN_DIR . '/cap-consent-type.php', '<?php add_filter("wp_get_consent_type", static function ($type) { return get_option("cap_consent_type", "") ?: $type; });');`);
  const {browser, base, shopper} = await open(port);
  const mine = (rows, name) => rows.filter(row => row.click_id === id(name));
  const one = (rows, name) => { const found = mine(rows, name); assert.equal(found.length, 1, `${found.length} rows for ${name}`); return found[0]; };
  const say = (page, value) => page.evaluate(v => window.wp_set_consent('marketing', v), value);
  const follow = (page, address) => Promise.all([page.waitForURL(url => url.pathname === address), page.evaluate(a => document.querySelector(`a[href$="${a}"]`).click(), address)]);
  /** A shopper whose browser sends nothing of ours, and holds nothing of ours, until `allowed` is set. */
  const quiet = async options => {
    const s = await shopper(options);
    s.early = [];
    s.context.on('request', request => { if (/prosper202/.test(request.url() + (request.postData() || '')) && !/prosper202_banner=/.test(request.postData() || '')) s.early.push(request.url()); });
    return s;
  };

  const asking = {
    async 'asked late: a yes on page 3 records the click of page 1, with its time'() {
      const s = await quiet();
      await s.page.goto(`${PAGE}?gclid=${id('late')}&utm_campaign=Caf%C3%A9+%26+co`, {referer: 'https://www.google.com/'});
      const landed = Date.now() / 1000;
      await s.page.evaluate(() => { window.seen = []; document.addEventListener('click', event => window.seen.push(event.target.closest('a').getAttribute('href'))); });
      const carried = s.page.waitForEvent('framenavigated');
      await s.page.locator('a[href$="/shop/"]').first().click();
      await carried;
      await s.page.waitForURL(base + '/shop/');
      assert.equal(await s.page.evaluate(() => location.hash), '', 'gone from the address on arrival');
      await sleep(1500);
      await follow(s.page, '/spring-sale/');
      assert.deepEqual([s.early, await s.cookies()], [[], {}], 'nothing sent and nothing kept before the answer');
      assert.equal(touches(store, id('late')).length, 0);
      await Promise.all([visits(s.page), say(s.page, 'allow')]);
      assert.deepEqual(s.errors, []);
      return rows => {
        const row = one(rows, 'late');
        assert.deepEqual([row.landing_path, row.referrer_host, row.campaign, row.seen_by], [PAGE, 'www.google.com', 'Café & co', 'script']);
        assert.ok(Math.abs(Date.parse(row.touched_gmt + 'Z') / 1000 - landed) <= 3, `${row.touched_gmt} is not when the click was`);
      };
    },

    async 'a yes on the page itself'() {
      const s = await quiet();
      await s.page.goto(`${PAGE}?gclid=${id('here')}`);
      await sleep(600);
      assert.deepEqual(s.early, []);
      await Promise.all([visits(s.page), say(s.page, 'allow')]);
      const cookies = await s.cookies();
      assert.equal(cookies.prosper202_known.value, 'yes');
      return rows => assert.equal(one(rows, 'here').visitor, cookies.prosper202_visitor.value);
    },

    async 'refused: dropped for good'() {
      const s = await quiet();
      await s.page.goto(`${PAGE}?gclid=${id('refused')}`);
      await say(s.page, 'deny');
      await sleep(700);
      const moved = s.page.waitForURL('**/shop/**');
      await s.page.evaluate(() => document.querySelector('a[href$="/shop/"]').click());
      await moved;
      assert.ok(!s.page.url().includes('#'), 'a refused click is not carried');
      await say(s.page, 'allow');
      await sleep(1200);
      assert.deepEqual([s.early, await s.cookies()], [[], {}]);
      return rows => assert.equal(mine(rows, 'refused').length, 0);
    },

    async 'withdrawn: cookies and rows are gone'() {
      const s = await quiet();
      await s.page.goto(`${PAGE}?gclid=${id('withdrawn')}`);
      await Promise.all([visits(s.page), say(s.page, 'allow')]);
      await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=yes'));
      assert.equal(mine(touches(store, id('withdrawn')), 'withdrawn').length, 1);
      await follow(s.page, '/spring-sale/');
      await say(s.page, 'deny');
      const forgotten = s.page.waitForResponse(/prosper202_forget/);
      await s.page.mouse.click(5, 5);
      assert.equal((await forgotten).status(), 200);
      assert.deepEqual(await s.cookies(), {});
      return rows => assert.equal(mine(rows, 'withdrawn').length, 0);
    },

    async 'withdrawn with the script blocked: the next page forgets'() {
      const s = await quiet();
      await s.page.goto(`${PAGE}?gclid=${id('withdrawn2')}`);
      await Promise.all([visits(s.page), say(s.page, 'allow')]);
      await s.context.addCookies([{name: 'wp_consent_marketing', value: 'deny', url: base}]);
      await ask(`${base}/shop/`, {cookie: (await s.context.cookies()).map(c => `${c.name}=${c.value}`).join('; ')});
      return rows => assert.equal(mine(rows, 'withdrawn2').length, 0);
    },

    async 'links that are not ours to change'() {
      const s = await quiet();
      await s.page.goto(`${PAGE}?gclid=${id('links')}`);
      const hrefs = await s.page.evaluate(async () => {
        const out = {};
        const press = async (name, html, prevent) => {
          document.body.insertAdjacentHTML('beforeend', html);
          const link = document.body.lastElementChild;
          const before = link.getAttribute('href');
          // The last listener of all: what the browser would open, then keep the page where it is.
          const last = event => { out[name] = [before, link.getAttribute('href')]; event.preventDefault(); };
          if (prevent) { link.addEventListener('click', event => event.preventDefault()); }
          window.addEventListener('click', last, {once: true});
          link.click();
          await new Promise(resolve => setTimeout(resolve, 20));
          out[name].push(link.getAttribute('href'));
        };
        await press('plain', '<a href="/shop/">x</a>');
        await press('nested', '<a href="/shop/?a=b">x</a>');
        await press('fragment', '<a href="/shop/#sale">x</a>');
        await press('elsewhere', '<a href="https://example.com/">x</a>');
        await press('mail', '<a href="mailto:a@example.com">x</a>');
        await press('download', '<a href="/file.pdf" download>x</a>');
        await press('script', '<a href="javascript:void(0)">x</a>');
        await press('handled', '<a href="/cart/">x</a>', true);
        return out;
      });
      for (const [name, [before, during, after]] of Object.entries(hrefs)) {
        assert.equal(after, before, `${name} is as it was`);
        if (name === 'plain' || name === 'nested') assert.ok(during.startsWith(`${before}#prosper202-`), during); else assert.equal(during, before, name);
      }
      assert.match(hrefs.plain[1], /^[^#]+#[\w-]+$/, 'a fragment themes can pass to a selector');
    },

    async 'a new tab and the middle button carry it too'() {
      for (const options of [{modifiers: ['Control']}, {button: 'middle'}]) {
        const s = await quiet();
        const name = options.button || 'control';
        await s.page.goto(`${PAGE}?gclid=${id(name)}`);
        const [tab] = await Promise.all([s.context.waitForEvent('page'), s.page.locator('a[href$="/shop/"]').first().click(options)]);
        await tab.waitForURL(base + '/shop/');
        await Promise.all([visits(tab), say(tab, 'allow')]);
      }
      return rows => { one(rows, 'control'); one(rows, 'middle'); };
    },

    async 'forms carry it: add to cart by post, search by get'() {
      const s = await quiet();
      await s.page.goto(`${PAGE}?gclid=${id('form')}`);
      const action = await s.page.evaluate(() => document.querySelector('form.cart').getAttribute('action'));
      await Promise.all([s.page.waitForNavigation(), s.page.locator('.single_add_to_cart_button').click()]);
      assert.equal(s.page.url(), action);
      await s.page.evaluate(() => { document.body.insertAdjacentHTML('beforeend', '<form id="find" method="get" action="/"><input name="s" value="mug"><button>Go</button></form>'); });
      await Promise.all([s.page.waitForURL('**/?s=mug**'), s.page.locator('#find button').click()]);
      await Promise.all([visits(s.page), say(s.page, 'allow')]);
      return rows => one(rows, 'form');
    },

    async 'a newer ad replaces the one being carried'() {
      const s = await quiet();
      await s.page.goto(`${PAGE}?gclid=${id('older')}`);
      const fragment = await s.page.evaluate(() => new Promise(resolve => {
        const link = document.querySelector('a[href$="/shop/"]');
        window.addEventListener('click', event => { event.preventDefault(); resolve(link.getAttribute('href').split('#')[1]); }, {once: true});
        link.click();
      }));
      await s.page.goto(`/spring-sale/?gclid=${id('newest')}#${fragment}`);
      await Promise.all([visits(s.page), say(s.page, 'allow')]);
      return rows => { one(rows, 'newest'); assert.equal(mine(rows, 'older').length, 0); };
    },

    async 'a click too old is not brought back by an old link'() {
      const s = await quiet();
      const packet = `prosper202_at=${Math.floor(Date.now() / 1000) - 8 * 86400}&prosper202_path=%2F&prosper202_ref=&gclid=${id('old')}`;
      await s.page.goto(`/shop/#prosper202-${Buffer.from(packet).toString('base64url')}`);
      assert.equal(s.page.url(), `${base}/shop/`);
      await say(s.page, 'allow');
      await sleep(800);
      assert.deepEqual(s.early, []);
    },
  };

  const optOut = {
    async 'a region where a yes is assumed: recorded at once, and a no still forgets'() {
      const s = await shopper();
      await Promise.all([s.page.goto(`${PAGE}?gclid=${id('implied')}`), visits(s.page)]);
      assert.equal((await s.cookies()).prosper202_known.value, 'set', 'assumed is not answered');
      await s.page.waitForFunction(() => window.wp_set_consent);
      await say(s.page, 'deny');
      const forgotten = s.page.waitForResponse(/prosper202_forget/);
      await s.page.mouse.click(5, 5);
      await forgotten;
      assert.deepEqual(await s.cookies(), {});
    },
  };

  const gpc = {
    async 'the privacy signal taken as a no'() {
      const s = await quiet();
      await s.context.addInitScript(() => Object.defineProperty(Navigator.prototype, 'globalPrivacyControl', {get: () => true}));
      await s.context.setExtraHTTPHeaders({'sec-gpc': '1'});
      await s.page.goto(`${PAGE}?gclid=${id('gpcno')}`);
      await sleep(900);
      assert.deepEqual([s.early, await s.cookies()], [[], {}]);
    },
  };

  // Each: what the page looks like before an answer, then the yes, then the no. PHP knows of none of them.
  const banners = {
    CookieYes: [() => { window.ad = false; window.done = false; window.getCkyConsent = () => ({activeLaw: 'gdpr', categories: {necessary: true, advertisement: window.ad}, isUserActionCompleted: window.done}); }],
    Cookiebot: [() => { window.Cookiebot = {hasResponse: false, consent: {marketing: false}, regulations: {gdprApplies: true}}; }, () => { window.Cookiebot.hasResponse = true; window.Cookiebot.consent.marketing = window.ad; }],
    OneTrust: [() => { window.OnetrustActiveGroups = ',C0001,'; document.cookie = 'OptanonConsent=interactionCount%3D0%26groups%3DC0001%3A1%2CC0004%3A0; path=/'; }, () => { document.cookie = `OptanonConsent=interactionCount=1&groups=C0001%3A1%2CC0004%3A${window.ad ? 1 : 0}; path=/`; document.cookie = 'OptanonAlertBoxClosed=2026-01-01T00:00:00.000Z; path=/'; }],
    Termly: [() => { window.Termly = {getConsentState: () => ({essential: true, advertising: !!window.ad})}; }],
    'Google consent mode': [() => { window.dataLayer = window.dataLayer || []; window.tell = function () { window.dataLayer.push(arguments); }; window.tell('consent', 'default', {ad_storage: 'denied', wait_for_update: 500}); }, () => { window.tell('consent', 'update', {ad_storage: window.ad ? 'granted' : 'denied'}); }],
    'IAB consent': [() => { window.tcf = {eventStatus: 'cmpuishown', gdprApplies: true, listenerId: 1, purpose: {consents: {}}}; window.__tcfapi = (name, version, back) => back(window.tcf, true); }, () => { window.tcf.eventStatus = 'useractioncomplete'; window.tcf.purpose.consents = {1: window.ad, 7: window.ad}; }],
  };
  const tagged = {};
  for (const [name, [before, decide]] of Object.entries(banners)) {
    tagged[`a banner added by a tag: ${name}`] = async () => {
      const key = name.replace(/\W/g, '');
      const s = await quiet();
      const noted = s.context.waitForEvent('request', {predicate: r => (r.postData() || '') === `prosper202_banner=${encodeURIComponent(name)}`, timeout: 30000});
      await s.context.addInitScript(before);
      if (decide) await s.context.addInitScript(`window.decide = ${decide}`);
      // PHP has heard of this banner already; the page is as a cache would have kept it from before.
      await s.context.route(u => u.search.includes('gclid'), async route => { const answer = await route.fetch(); await route.fulfill({response: answer, body: (await answer.text()).replace(/"banner":"[^"]*"/, '"banner":""')}); });
      await s.page.goto(`${PAGE}?gclid=${id(key)}`);
      await noted;
      await sleep(900);
      assert.deepEqual([s.early, await s.cookies()], [[], {}], 'waiting');
      const answer = ad => s.page.evaluate(yes => { window.ad = yes; window.done = true; if (window.decide) window.decide(); }, ad);
      await Promise.all([visits(s.page), answer(true)]);
      await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=yes'));
      await answer(false);
      const forgotten = s.page.waitForResponse(/prosper202_forget/);
      await s.page.mouse.click(5, 5);
      await forgotten;
      assert.deepEqual(await s.cookies(), {});
      assert.deepEqual(s.errors, []);
      return rows => assert.equal(mine(rows, key).length, 0);
    };
  }

  const shipped = async () => {
    const page = (await ask(`${base}/shop/`)).text;
    const [, source, config] = /prosper202-visit-js-after"[^>]*>\s*(\(function[\s\S]*?\}\))\(window, document, (\{.*\})\);/.exec(page);
    return {source, config: JSON.parse(config)};
  };
  const patterns = {
    async 'the script takes and leaves the same links as PHP, and PHP reads what it sends as it reads the link'() {
      const links = JSON.parse(fs.readFileSync(path.join(__dirname, '../unit/capture-links.json'), 'utf8')).map(row => row[0]);
      const {source, config} = await shipped();
      const packets = links.map(search => inScript({source, search: `?${search}`, config: {names: config.names, forms: config.forms}}).posted[0] || null);
      // What the script sent, read by PHP, beside the address itself read by PHP.
      const out = php(store, `$read = static function ($text) { return Prosper202\\OrderAttribution\\Capture\\ClickParams::read(Prosper202\\OrderAttribution\\Capture\\ClickParams::parse($text), '', '/', ''); };
        echo 'J' . json_encode(array_map(static function ($pair) use ($read) { return [$read($pair[0]), $pair[1] === null ? null : $read($pair[1])]; }, json_decode(base64_decode('${Buffer.from(JSON.stringify(links.map((link, i) => [link, packets[i]]))).toString('base64')}'), true)));`);
      const read = JSON.parse(out.slice(out.indexOf('J') + 1));
      assert.equal(read.length, links.length);
      links.forEach((link, i) => {
        assert.deepEqual(read[i][1], read[i][0], link);
        assert.equal(packets[i] === null, read[i][0] === null, `${link}: sent only when there is something in it`);
      });
      assert.ok(read.filter(pair => pair[0]).length > 30);
    },

    async 'the script reads every sample cookie as PHP does'() {
      const samples = JSON.parse(fs.readFileSync(path.join(__dirname, '../unit/capture-cookies.json'), 'utf8'));
      const rules = JSON.parse(php(store, 'echo "J" . json_encode(Prosper202\\OrderAttribution\\Capture\\Consent::COOKIES);').split('J{').slice(1).map(text => `{${text}`).join('J{'));
      const {source} = await shipped();
      for (const [banner, cookies, expected] of samples) {
        const {posted} = inScript({
          source,
          cookies: cookies.replace(/^; |;$/g, '').split('; ').map(c => { const at = c.indexOf('='); return c.slice(0, at + 1) + encodeURIComponent(c.slice(at + 1)); }).join('; '),
          config: {banner: 'x', cookies: [rules[banner]]},
        });
        const said = posted.length ? /prosper202_consent=(\w*)/.exec(posted[0])[1] : 'none';
        assert.equal(said, expected === 'yes' || expected === 'implied' ? expected : 'none', `${banner}: ${cookies}`);
      }
    },
  };

  let ok = true;
  const group = async (name, options, type, cases) => {
    if (only && !Object.keys(cases).some(key => key.includes(only))) return;
    settings(store, {consent: 'auto', respect_gpc: false, ...options});
    php(store, `update_option('cap_consent_type', '${type}');${name === 'banners' ? "update_option('prosper202_oa_banner_seen', ['banner' => 'CookieScript', 'at' => time()]);" : ''}`);
    await sleep(2200);
    ok = await run(name, cases, () => touches(store, word), only) && ok;
  };
  await group('asked first', {}, 'optin', asking);
  await group('assumed yes', {}, 'optout', optOut);
  await group('privacy signal', {respect_gpc: true}, 'optout', gpc);
  await group('banners', {}, '', tagged);
  await group('patterns', {}, '', patterns);
  php(store, "delete_option('cap_consent_type'); update_option('prosper202_oa_banner_seen', ['none' => time()]); unlink(WPMU_PLUGIN_DIR . '/cap-consent-type.php');");
  await browser.close();
  process.exit(ok ? 0 : 1);
})().catch(error => { console.error(error); process.exit(1); });
