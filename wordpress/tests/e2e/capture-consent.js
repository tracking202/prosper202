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
  const {browser, base, shopper} = await open(port, {args: ['--host-resolver-rules=MAP partner.example 127.0.0.1']});
  const mine = (rows, name) => rows.filter(row => row.click_id === id(name));
  const one = (rows, name) => { const found = mine(rows, name); assert.equal(found.length, 1, `${found.length} rows for ${name}`); return found[0]; };
  const say = (page, value) => page.evaluate(v => window.wp_set_consent('marketing', v), value);
  const follow = (page, address) => Promise.all([page.waitForURL(url => url.pathname === address), page.evaluate(a => document.querySelector(`a[href$="${a}"]`).click(), address)]);
  /** A shopper, and what their browser sent of ours. The store seals a click for the way and keeps nothing of it. */
  const quiet = async options => {
    const s = await shopper(options);
    s.early = [];
    s.seals = 0;
    s.context.on('request', request => { if (/prosper202_seal/.test(request.url())) s.seals++; else if (/prosper202/.test(request.url() + (request.postData() || ''))) s.early.push(request.url()); });
    return s;
  };
  const sealed = page => page.waitForResponse(/prosper202_seal/, {timeout: 30000});
  /** An arrival whose click is sealed on its first page: by a tagged link, which the next page could not tell from the store's own. */
  const tags = name => `utm_source=google&utm_medium=cpc&utm_campaign=${id(name)}`;
  const arrive = async (s, name) => { await Promise.all([sealed(s.page), s.page.goto(`${PAGE}?${tags(name)}`)]); await sleep(300); };
  const campaign = (rows, name) => { const found = rows.filter(row => row.campaign === id(name)); assert.equal(found.length, 1, `${found.length} rows for ${name}`); return found[0]; };

  const asking = {
    async 'asked late: a yes on page 3 records the click of page 1, with its time'() {
      const s = await quiet();
      await s.page.goto(`${PAGE}?gclid=${id('late')}&utm_campaign=Caf%C3%A9+%26+co`, {referer: 'https://www.google.com/'});
      const landed = Date.now() / 1000;
      // The next page reads where it came from; from there on the click travels in the links.
      await Promise.all([sealed(s.page), s.page.locator('a[href$="/shop/"]').first().click()]);
      assert.equal(s.page.url(), `${base}/shop/`);
      await sleep(1200);
      const framed = s.page.waitForEvent('framenavigated');
      await follow(s.page, '/spring-sale/');
      await framed;
      assert.equal(await s.page.evaluate(() => location.hash + Object.keys({...sessionStorage, ...localStorage}).filter(key => /prosper/.test(key))), '', 'gone from the address on arrival, and nothing stored');
      await follow(s.page, '/shop/');
      assert.deepEqual([s.early, await s.cookies(), s.seals], [[], {}, 1], 'nothing recorded and nothing kept before the answer, and sealed once');
      assert.equal(touches(store, id('late')).length, 0);
      await Promise.all([visits(s.page), say(s.page, 'allow')]);
      assert.deepEqual(s.errors, []);
      return rows => {
        const row = one(rows, 'late');
        assert.deepEqual([row.landing_path, row.campaign, row.seen_by], [PAGE, 'Café & co', 'script']);
        assert.ok(Math.abs(Date.parse(row.touched_gmt + 'Z') / 1000 - landed) <= 4, `${row.touched_gmt} is not when the click was`);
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

    async 'by a tagged link: sealed at once, with where the visitor came from'() {
      const s = await quiet();
      await Promise.all([sealed(s.page), s.page.goto(`${PAGE}?${tags('tagged')}`, {referer: 'https://www.google.com/'})]);
      await sleep(300);
      await follow(s.page, '/shop/');
      await follow(s.page, '/spring-sale/');
      assert.deepEqual([s.early, await s.cookies(), s.seals], [[], {}, 1]);
      await Promise.all([visits(s.page), say(s.page, 'allow')]);
      return rows => { const row = campaign(rows, 'tagged'); assert.deepEqual([row.landing_path, row.referrer_host, row.medium], [PAGE, 'www.google.com', 'cpc']); };
    },

    async 'a shopper moved on by a script'() {
      const s = await quiet();
      await s.page.goto(`${PAGE}?gclid=${id('script')}`);
      await Promise.all([s.page.waitForURL('**/shop/'), s.page.evaluate(() => { location.href = '/shop/'; })]);
      await s.page.waitForFunction(() => window.wp_set_consent);
      await Promise.all([visits(s.page), say(s.page, 'allow')]);
      return rows => assert.equal(one(rows, 'script').landing_path, PAGE);
    },

    async 'a link that leads on to a partner\'s site gives that site nothing to read'() {
      const s = await quiet();
      await s.context.route('**/go/partner/**', route => route.fulfill({status: 302, headers: {location: `http://partner.example:${port}/wp-includes/css/buttons.css`}}));
      await arrive(s, 'partner');
      await s.page.evaluate(() => document.body.insertAdjacentHTML('beforeend', '<a id="go" href="/go/partner/">x</a>'));
      await Promise.all([s.page.waitForURL(/partner\.example/), s.page.evaluate(() => document.querySelector('#go').click())]);
      const seen = new URL(s.page.url()).hash;
      assert.match(seen, /^#prosper202-\d+-[\w-]{100,900}$/);
      const text = Buffer.from(seen.split('-').slice(2).join('-'), 'base64url').toString('latin1');
      assert.ok(!text.includes(word) && !text.includes('google') && !text.includes('utm_'), 'it cannot be read');
      assert.ok(seen.length < 1000);
    },

    async 'an old yes, of a banner that asks again'() {
      const s = await quiet();
      await s.page.goto(`${PAGE}?gclid=${id('oldyes')}`);
      await Promise.all([visits(s.page), say(s.page, 'allow')]);
      await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=yes'));
      await s.context.clearCookies({name: 'wp_consent_marketing'});
      s.early.length = 0;
      await s.page.goto(`${PAGE}?gclid=${id('newasked')}`);
      await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=asked'), null, {timeout: 20000});
      assert.deepEqual([s.early, touches(store, id('newasked')).length], [[], 0]);
      return rows => one(rows, 'oldyes');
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
      await arrive(s, 'links');
      const hrefs = await s.page.evaluate(async () => {
        const out = {};
        const press = async (name, html, prevent, options = {}) => {
          document.body.insertAdjacentHTML('beforeend', html);
          const link = document.body.lastElementChild;
          const before = link.getAttribute('href');
          // The last listener of all: what the browser would open, then keep the page where it is.
          const last = event => { out[name] = [before, link.getAttribute('href')]; event.preventDefault(); };
          if (prevent) { link.addEventListener('click', event => event.preventDefault()); }
          window.addEventListener(options.type || 'click', last, {once: true});
          link.dispatchEvent(new MouseEvent(options.type || 'click', {bubbles: true, cancelable: true, ...options}));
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
        await press('sponsored', '<a href="/go/shoes/" rel="noopener sponsored">x</a>');
        await press('nofollow', '<a href="/go/shoes/" rel="nofollow">x</a>');
        await press('copied', '<a href="/shop/">x</a>', false, {type: 'auxclick', button: 2});
        await press('this page', `<a href="${location.pathname + location.search}">x</a>`);
        await press('middle', '<a href="/shop/">x</a>', false, {type: 'auxclick', button: 1});
        return out;
      });
      for (const [name, [before, during, after]] of Object.entries(hrefs)) {
        assert.equal(after, before, `${name} is as it was`);
        if (['plain', 'nested', 'middle'].includes(name)) assert.ok(during.startsWith(`${before}#prosper202-`), during); else assert.equal(during, before, name);
      }
      assert.match(hrefs.plain[1], /^[^#]+#[\w-]+$/, 'a fragment themes can pass to a selector');
    },

    async 'a new tab and the middle button carry it too'() {
      for (const options of [{modifiers: ['Control']}, {button: 'middle'}]) {
        const s = await quiet();
        const name = options.button || 'control';
        await arrive(s, name);
        const [tab] = await Promise.all([s.context.waitForEvent('page'), s.page.locator('a[href$="/shop/"]').first().click(options)]);
        await tab.waitForURL(base + '/shop/');
        await tab.waitForFunction(() => window.wp_set_consent);
        await Promise.all([visits(tab), say(tab, 'allow')]);
      }
      return rows => { campaign(rows, 'control'); campaign(rows, 'middle'); };
    },

    async 'forms carry it: add to cart by post, search by get'() {
      const s = await quiet();
      await arrive(s, 'form');
      const action = await s.page.evaluate(() => document.querySelector('form.cart').getAttribute('action'));
      await Promise.all([s.page.waitForNavigation(), s.page.locator('.single_add_to_cart_button').click()]);
      assert.equal(s.page.url(), action);
      await s.page.evaluate(() => { document.body.insertAdjacentHTML('beforeend', '<form id="find" method="get" action="/"><input name="s" value="mug"><button>Go</button></form>'); });
      await Promise.all([s.page.waitForURL('**/?s=mug**'), s.page.locator('#find button').click()]);
      await Promise.all([visits(s.page), say(s.page, 'allow')]);
      return rows => campaign(rows, 'form');
    },

    async 'a newer ad replaces the one being carried'() {
      const s = await quiet();
      await arrive(s, 'older');
      const fragment = await s.page.evaluate(() => new Promise(resolve => {
        const link = document.querySelector('a[href$="/shop/"]');
        window.addEventListener('click', event => { event.preventDefault(); resolve(link.getAttribute('href').split('#')[1]); }, {once: true});
        link.click();
      }));
      await s.page.goto(`/spring-sale/?gclid=${id('newest')}#${fragment}`);
      await Promise.all([visits(s.page), say(s.page, 'allow')]);
      return rows => { one(rows, 'newest'); assert.equal(rows.filter(row => row.campaign === id('older')).length, 0); };
    },

    async 'reloaded, or opened again with the back button: the click is still there, and what the shop keeps in the entry too'() {
      for (const [name, query, pages, act] of [
        ['id3', `gclid=${id('id3')}`, 2, 'reload'], ['tags2', tags('tags2'), 1, 'reload'], ['tagsjs', tags('tagsjs'), 1, 'script'], ['id4', `gclid=${id('id4')}`, 3, 'back'], ['tags3', tags('tags3'), 2, 'back'],
      ]) {
        const s = await quiet();
        // Two of them without the copy of the page a browser may keep.
        if (act === 'back') await s.context.addInitScript(() => window.addEventListener('unload', () => {}));
        // An iPhone's browser does not always tell of beforeunload.
        if (name === 'tags3') await s.context.addInitScript(() => window.addEventListener('beforeunload', event => event.stopImmediatePropagation()));
        await Promise.all([query.startsWith('utm') ? sealed(s.page) : null, s.page.goto(`${PAGE}?${query}`)]);
        await sleep(600);
        for (const to of ['/shop/', '/spring-sale/', '/cart/'].slice(0, pages)) { await follow(s.page, to); await s.page.waitForFunction(() => window.wp_set_consent); await sleep(700); }
        const entry = () => s.page.evaluate(() => { const {shop, prosper202} = history.state || {}; return [shop, prosper202]; });
        assert.deepEqual(await entry(), [undefined, undefined], 'nothing is there while the page is open');
        await s.page.evaluate(() => history.replaceState({...history.state, shop: 1}, ''));
        if (act === 'back') { await s.page.goBack(); } else if (act === 'reload') { await s.page.reload(); } else { await Promise.all([s.page.waitForNavigation(), s.page.evaluate(() => location.reload())]); }
        await s.page.waitForFunction(() => window.wp_set_consent);
        await sleep(300);
        assert.deepEqual(await entry(), [act === 'back' ? undefined : 1, undefined], `${name}: as the shop left it`);
        assert.ok(!s.page.url().includes('#'));
        assert.deepEqual([s.early, await s.cookies()], [[], {}]);
        await Promise.all([visits(s.page), say(s.page, 'allow')]);
      }
      return rows => { one(rows, 'id3'); one(rows, 'id4'); for (const name of ['tags2', 'tagsjs', 'tags3']) assert.equal(campaign(rows, name).landing_path, PAGE); };
    },

    async 'a filter that reads its form\'s address and fetches: it stays as the shop made it'() {
      const s = await quiet();
      await arrive(s, 'filter');
      const seen = await s.page.evaluate(async () => {
        document.body.insertAdjacentHTML('beforeend', '<form id="sorter" method="get" action="/shop/"><select name="orderby"><option>date</option><option>price</option></select><button>Go</button></form>');
        const form = document.querySelector('#sorter');
        const out = [];
        form.querySelector('select').addEventListener('change', () => { out.push(form.action, form.getAttribute('action')); });
        form.addEventListener('submit', event => { event.preventDefault(); setTimeout(() => out.push(form.action), 0); });
        form.querySelector('select').value = 'price';
        form.querySelector('select').dispatchEvent(new Event('change', {bubbles: true}));
        form.querySelector('button').click();
        await new Promise(resolve => setTimeout(resolve, 50));
        return [...out, Object.prototype.hasOwnProperty.call(form, 'submit')];
      });
      assert.deepEqual(seen, [`${base}/shop/`, '/shop/', `${base}/shop/`, false]);
      // Sent into a frame, so this page stays: the address is the shop's again, whichever way it was sent.
      const sent = await s.page.evaluate(async () => {
        document.body.insertAdjacentHTML('beforeend', '<iframe name="elsewhere"></iframe><form id="framed" method="get" action="/shop/" target="elsewhere"><select name="orderby" onchange="this.form.submit()"><option>date</option><option>price</option></select><button>Go</button></form>');
        const form = document.querySelector('#framed');
        const out = [];
        for (const send of [() => { form.querySelector('select').value = 'price'; form.querySelector('select').dispatchEvent(new Event('change', {bubbles: true})); }, () => { form.querySelector('select').value = 'date'; form.querySelector('button').click(); }]) {
          const loaded = new Promise(resolve => document.querySelector('iframe[name=elsewhere]').addEventListener('load', resolve, {once: true}));
          send();
          await loaded;
          out.push(form.getAttribute('action'));
        }
        return out;
      });
      assert.deepEqual(sent, ['/shop/', '/shop/']);
      // WooCommerce's own box: jQuery sends the form, without a submit event.
      await s.page.addScriptTag({url: '/wp-includes/js/jquery/jquery.min.js'});
      await s.page.evaluate(() => {
        document.querySelector('#sorter').outerHTML = '<form id="sorter" method="get" action="/shop/"><select name="orderby"><option>date</option><option>price</option></select></form>';
        jQuery('#sorter').on('change', 'select', function () { jQuery(this).closest('form').trigger('submit'); });
      });
      await Promise.all([s.page.waitForURL('**orderby=price**'), s.page.selectOption('#sorter select', 'price')]);
      await s.page.waitForFunction(() => window.wp_set_consent);
      await Promise.all([visits(s.page), say(s.page, 'allow')]);
      return rows => campaign(rows, 'filter');
    },

    async 'a link with a space after it, one out of the store\'s folder, and the same search again'() {
      const s = await quiet();
      await arrive(s, 'again');
      const went = [];
      s.page.on('response', response => { if (response.request().isNavigationRequest()) went.push([response.status(), new URL(response.url()).pathname]); });
      await s.page.evaluate(() => document.body.insertAdjacentHTML('beforeend', '<a id="space" href=" /shop/ ">x</a>'));
      await Promise.all([s.page.waitForURL(`${base}/shop/`), s.page.evaluate(() => document.querySelector('#space').click())]);
      assert.deepEqual(went, [[200, '/shop/']]);
      const search = () => s.page.evaluate(() => { document.body.insertAdjacentHTML('beforeend', '<form id="find" method="get" action="/"><input name="s" value="mug"><button>Go</button></form>'); document.querySelector('#find button').click(); });
      await Promise.all([s.page.waitForURL('**/?s=mug'), search()]);
      await s.page.waitForLoadState('load');
      await sleep(700);
      await s.page.evaluate(() => { window.isOld = true; });
      await search();
      await s.page.waitForFunction(() => !window.isOld && window.wp_set_consent);
      assert.equal(s.page.url(), `${base}/?s=mug`);
      await sleep(300);
      await Promise.all([visits(s.page), say(s.page, 'allow')]);
      return rows => campaign(rows, 'again');
    },

    async 'a no while the report is under way'() {
      const s = await quiet();
      let hold;
      await s.context.route(/wc-ajax=prosper202_visit/, async route => { await new Promise(resolve => { hold = resolve; }); await route.continue(); });
      await s.page.goto(`${PAGE}?gclid=${id('underway')}`);
      await sleep(600);
      await Promise.all([s.page.waitForRequest(/wc-ajax=prosper202_visit/), say(s.page, 'allow')]);
      await say(s.page, 'deny');
      await Promise.all([s.page.waitForResponse(/prosper202_forget/), s.page.mouse.click(5, 5)]);
      const again = s.page.waitForResponse(/prosper202_forget/);
      hold();
      await again;
      assert.deepEqual(await s.cookies(), {});
      return rows => assert.equal(mine(rows, 'underway').length, 0);
    },

    async 'Safari, a week later: what a script wrote is gone, and a no still forgets'() {
      for (const way of ['no', 'yes']) {
        const s = await quiet();
        await s.page.goto(`${PAGE}?gclid=${id(`safari${way}`)}`);
        await Promise.all([visits(s.page), say(s.page, 'allow')]);
        await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=yes'));
        for (const name of ['wp_consent_marketing', 'prosper202_known']) await s.context.clearCookies({name});
        await s.page.goto('/shop/');
        await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=asked'), null, {timeout: 20000});
        await say(s.page, way === 'no' ? 'deny' : 'allow');
        if (way === 'no') {
          await Promise.all([s.page.waitForResponse(/prosper202_forget/), s.page.mouse.click(5, 5)]);
          assert.deepEqual([await s.cookies(), touches(store, id('safarino')).length], [{}, 0]);
        } else {
          await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=yes'), null, {timeout: 20000});
        }
      }
      return rows => one(rows, 'safariyes');
    },

    async 'a click too old, or not sealed here, is not brought back by a link'() {
      const old = php(store, `echo 'S' . Prosper202\\OrderAttribution\\Capture\\Visitor::seal(['gclid' => '${id('old')}'], '/', '', time() - 90000);`).split('S').slice(1).join('S').trim();
      for (const text of [old, 'A'.repeat(300)]) {
        const s = await quiet();
        await s.page.goto(`/shop/#prosper202-60-${text}`);
        assert.equal(s.page.url(), `${base}/shop/`);
        const [answer] = await Promise.all([visits(s.page), say(s.page, 'allow')]);
        assert.deepEqual([answer.status(), await answer.json()], [422, {prosper202: 'not a visit'}]);
        await s.page.waitForFunction(() => !document.cookie.includes('prosper202_click'));
      }
      return rows => assert.equal(mine(rows, 'old').length, 0);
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

  // Each: what the page looks like before an answer, then the yes, then the no. PHP knows of none of them, and another
  // banner this store once had left its yes behind.
  const banners = {
    CookieYes: [() => { window.ad = false; window.done = false; window.getCkyConsent = () => ({activeLaw: 'gdpr', categories: {necessary: true, advertisement: window.ad}, isUserActionCompleted: window.done}); }],
    Cookiebot: [() => { window.Cookiebot = {hasResponse: false, consent: {marketing: false}, regulations: {gdprApplies: true}}; }, () => { window.Cookiebot.hasResponse = true; window.Cookiebot.consent.marketing = window.ad; }],
    OneTrust: [() => { window.OnetrustActiveGroups = ',C0001,'; document.cookie = 'OptanonConsent=interactionCount%3D0%26groups%3DC0001%3A1%2CC0004%3A0; path=/'; }, () => { document.cookie = `OptanonConsent=interactionCount=1&groups=C0001%3A1%2CC0004%3A${window.ad ? 1 : 0}; path=/`; document.cookie = 'OptanonAlertBoxClosed=2026-01-01T00:00:00.000Z; path=/'; }],
    Termly: [() => { window.Termly = {getConsentState: () => ({essential: true, advertising: !!window.ad})}; }],
    'Google consent mode': [() => { window.dataLayer = window.dataLayer || []; window.tell = function () { window.dataLayer.push(arguments); }; window.tell('consent', 'default', {ad_storage: 'denied', wait_for_update: 500}); }, () => { window.tell('consent', 'update', {ad_storage: window.ad ? 'granted' : 'denied'}); }],
    'IAB consent': [() => { window.tcf = {eventStatus: 'cmpuishown', gdprApplies: true, listenerId: 1, purpose: {consents: {}}}; window.asked = []; window.__tcfapi = (name, version, back) => { window.asked.push(back); back(window.tcf, true); }; }, () => { window.tcf.eventStatus = 'useractioncomplete'; window.tcf.purpose.consents = {1: window.ad, 7: window.ad}; window.asked.forEach(back => back(window.tcf, true)); }],
    Usercentrics: [() => { window.wp_consent_type = 'optin'; document.cookie = 'wp_consent_marketing=deny; path=/'; document.addEventListener('DOMContentLoaded', () => document.head.insertAdjacentHTML('beforeend', '<script type="text/plain" src="https://web.cmp.usercentrics.eu/ui/loader.js"></script>')); }, () => { document.cookie = `wp_consent_marketing=${window.ad ? 'allow' : 'deny'}; path=/`; }],
  };
  const tagged = {};
  for (const [name, [before, decide]] of Object.entries(banners)) {
    tagged[`a banner added by a tag: ${name}`] = async () => {
      const key = name.replace(/\W/g, '');
      const s = await quiet();
      await s.context.addCookies([{name: 'CookieScriptConsent', value: encodeURIComponent('{"action":"accept","categories":"[\\"targeting\\"]"}'), url: base}]);
      await s.context.addInitScript(before);
      if (decide) await s.context.addInitScript(`window.decide = ${decide}`);
      await s.page.goto(`${PAGE}?gclid=${id(key)}`);
      await s.page.waitForLoadState('load');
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

    async 'of a repeated name the click ids still come first where a cookie is short of room'() {
      const {source, config} = await shipped();
      const long = 'a'.repeat(700);
      const {posted, held} = inScript({source, search: `?gclid=old&utm_term=${long}&utm_campaign=Old&msclkid=m1&utm_campaign=New&gclid=new`, config: {names: config.names, forms: config.forms}});
      assert.match(posted[0], new RegExp(`^prosper202_at=\\d+&msclkid=m1&gclid=new&utm_term=${long}&utm_campaign=New&`));
      assert.match(held[0], /^prosper202_click=prosper202_at=\d+&msclkid=m1&gclid=new&/);
      assert.ok(!/old/i.test(posted[0] + held[0]));
    },

    async 'what a tag manager looks like, and that this script does not look like one'() {
      const {source} = await shipped();
      const waits = (...scripts) => inScript({source, scripts}).posted.length === 0;
      assert.equal(waits(`<script>${source}</script>`), false, 'its own source');
      for (const src of [
        'https://www.googletagmanager.com/gtm.js?id=GTM-ABC123', 'https://load.shop.example/abcd.js?id=GTM-ABC123', 'https://tags.tiqcdn.com/utag/acme/main/prod/utag.js', 'https://assets.adobedtm.com/a/b/launch-c.min.js',
        'https://cdn.matomo.cloud/acme.matomo.cloud/container_AbC.js', 'https://acme.containers.piwik.pro/x.js', 'https://cdn.segment.com/analytics.js/v1/x/analytics.min.js', '//nexus.ensighten.com/acme/Bootstrap.js', '/cdn-cgi/zaraz/i.js',
      ]) assert.equal(waits(`<script async src="${src}"></script>`), true, src);
      assert.equal(waits(`<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':\nnew Date().getTime(),event:'gtm.js'});})(window,document,'script','dataLayer','GTM-X');</script>`), true);
      for (const src of ['https://www.googletagmanager.com/gtag/js?id=G-ABC', 'https://www.googletagmanager.com/gtag/js?id=AW-123', 'https://connect.facebook.net/en_US/fbevents.js', '/wp-includes/js/jquery/jquery.min.js', '/wp-content/plugins/woocommerce/assets/js/sourcebuster/sourcebuster.min.js']) assert.equal(waits(`<script src="${src}"></script>`), false, src);
    },

    async 'a consent mode for some countries only'() {
      const {source} = await shipped();
      const zones = {'America/New_York': ['US', 'US-CA', 'BR'], 'Europe/Berlin': ['DE', 'GB', 'DE-BY'], 'America/Martinique': ['FR', 'US'], 'Asia/Istanbul': ['TR'], 'Asia/Yekaterinburg': ['RU'], 'Atlantic/Canary': ['ES', 'US'], '': ['US', 'DE'], 'Asia/Tokyo': ['JP', 'US']};
      const elsewhere = {'America/New_York': ['DE', 'GB', 'FR'], 'Europe/Berlin': ['US', 'US-CA', 'JP'], 'Asia/Tokyo': ['DE', 'ES']};
      const asked = (zone, region) => inScript({source, window: {Intl: {DateTimeFormat: () => ({resolvedOptions: () => ({timeZone: zone})})}, dataLayer: [['consent', 'default', {ad_storage: 'granted'}], ['consent', 'default', {ad_storage: 'denied', region: [region]}]]}}).posted.length === 0;
      for (const [zone, regions] of Object.entries(zones)) for (const region of regions) assert.equal(asked(zone, region), true, `${region} may be ${zone}`);
      for (const [zone, regions] of Object.entries(elsewhere)) for (const region of regions) assert.equal(asked(zone, region), false, `${region} is not ${zone}`);
    },

    async 'without a banner in the page, old answers say nothing but a clear no'() {
      const {source, config} = await shipped();
      const [yes, no, open] = ['{"action":"accept","categories":"[\\"targeting\\"]"}', '{"action":"reject"}', '{"action":"x"}'].map(text => `CookieScriptConsent=${encodeURIComponent(text)}`);
      const said = (cookies, more = {}) => { const {posted} = inScript({source, cookies, scripts: more.scripts, window: more.window, config: {cookies: config.cookies, ...more.config}}); return posted.length ? /prosper202_consent=(\w*)/.exec(posted[0])[1] : 'none'; };
      const gtm = ['<script src="https://www.googletagmanager.com/gtm.js?id=GTM-ABC"></script>'];
      const mode = (...entries) => ({dataLayer: entries.map(([kind, value]) => ['consent', kind, {ad_storage: value}])});
      assert.equal(said(no), 'none');
      assert.equal(said(open), '', 'an unanswered banner that is not there asks nobody');
      assert.equal(said(yes), '', 'recorded since nobody asks, and not as somebody who said yes');
      assert.equal(said(yes, {scripts: gtm}), 'none', 'another banner may still come');
      assert.equal(said(yes, {window: mode(['default', 'denied'])}), 'none', 'another banner asks');
      assert.equal(said(no, {window: mode(['default', 'granted'])}), 'none');
      assert.equal(said(no, {window: mode(['default', 'denied'], ['update', 'granted'])}), 'yes', 'another banner has its yes');
      // Pixel Manager, as it comes: the store grants, and grants again, at every start.
      const own = mode(['default', 'granted'], ['update', 'granted']);
      assert.equal(said('', {window: own}), '', 'nobody asks');
      assert.equal(said('', {window: own, scripts: gtm}), 'none', 'a banner may still come');
      assert.equal(said('', {window: own, config: {mode: 'always_ask'}}), 'none', 'that is nobody\'s yes');
      assert.equal(said(yes, {window: own, config: {mode: 'always_ask'}}), 'yes', 'and hides none');
      assert.equal(said('prosper202_known=yes', {window: own, config: {mode: 'always_ask'}}), 'yes', 'one who said so before');
      assert.equal(said('', {window: mode(['default', 'granted'], ['update', 'granted'], ['default', 'denied'])}), 'none', 'a banner that starts after it');
      assert.equal(said('', {window: mode(['default', 'denied'], ['update', 'denied'], ['default', 'granted'], ['update', 'granted'])}), 'none', 'and one that starts before it');
      assert.equal(said('', {window: mode(['default', 'granted'], ['update', 'granted'], ['update', 'denied'])}), 'none', 'a no');
      const regions = {dataLayer: [['consent', 'default', {ad_storage: 'denied', region: ['DE']}], ['consent', 'default', {ad_storage: 'granted'}], ['consent', 'update', {ad_storage: 'granted'}]]};
      assert.equal(said('', {window: {...regions, Intl: {DateTimeFormat: () => ({resolvedOptions: () => ({timeZone: 'Europe/Berlin'})})}}}), 'yes', 'a store with rules by country, whose banner tells of an earlier yes');
      assert.equal(said('', {window: mode(['update', 'granted']), config: {mode: 'always_ask'}}), 'yes', 'a banner whose start was not seen');
      assert.equal(said(yes, {scripts: gtm, config: {mode: 'always_ask'}}), 'none', 'and may be one this script does see');
      assert.deepEqual([said(yes, {config: {mode: 'always_ask'}}), said('', {config: {mode: 'always_ask'}})], ['yes', 'none'], 'the owner says there is one that this script cannot see');
    },

    async 'at the checkout: a note for the buyer without a click, only where a click could be recorded'() {
      const {source, config} = await shipped();
      const left = (more = {}) => {
        const {posted, held} = inScript({source, search: more.search || '', cookies: more.cookies, scripts: more.scripts, window: more.window, config: {cookies: config.cookies, pay: 2, ...more.config}});
        return [posted.length, ...held.map(cookie => cookie.replace(/=\d{9,}/, '=NOW'))];
      };
      const note = said => [0, `prosper202_click=prosper202_consent=${said}&prosper202_at=NOW; max-age=3600; path=/; samesite=lax; secure`];
      const mode = (...entries) => ({dataLayer: entries.map(([kind, value]) => ['consent', kind, {ad_storage: value}])});
      const gone = 'prosper202_click=; max-age=0; path=/; samesite=lax; secure';
      const old = 'prosper202_click=prosper202_consent=&prosper202_at=1798800000';
      assert.deepEqual(left(), note(''), 'nobody asks');
      assert.deepEqual(left({window: mode(['default', 'granted'])}), note('implied'));
      assert.deepEqual(left({window: mode(['default', 'denied'], ['update', 'granted'])}), note('yes'));
      assert.deepEqual(left({window: {prosper202_consent: 'yes'}, config: {mode: 'always_ask'}}), note('yes'));
      for (const pay of [0, 1, false]) assert.deepEqual(left({config: {pay}}), [0], 'no page where an order is placed, or PHP knows');
      for (const [why, more] of Object.entries({
        'a banner waits': {window: mode(['default', 'denied'])},
        'a no': {window: {prosper202_consent: 'no'}},
        'the privacy signal': {config: {gpc: true}, window: {navigator: {globalPrivacyControl: true}}},
        'the owner says somebody asks': {config: {mode: 'always_ask'}},
        'a tag manager that came just now': {scripts: ['<script src="https://www.googletagmanager.com/gtm.js?id=GTM-ABC"></script>']},
        'another site\'s frame': {window: {top: {location: {host: 'evil.example'}}}},
      })) {
        assert.deepEqual(left(more), [0], why);
        if (why !== 'another site\'s frame') assert.equal(left({...more, cookies: old})[1], gone, `${why}: one from before goes, and nobody is told`);
      }
      for (const [why, cookies] of [['a browser we know', 'prosper202_known=set'], ['one that is asked', 'prosper202_known=asked'], ['full', `a=${'x'.repeat(4000)}`]]) {
        assert.deepEqual(left({cookies}).filter(what => /consent=/.test(what)), [], why);
      }
      const click = 'prosper202_click=prosper202_at=1798800000&gclid=Held&prosper202_consent=';
      const [posts, ...kept] = left({cookies: click});
      assert.deepEqual([posts, kept], [1, []], 'a click that waits there is sent, and not replaced');
      assert.match(left({search: '?gclid=x', cookies: old}).slice(1).join(), /gclid=x/, 'and takes the place of a note');
      assert.deepEqual(left({cookies: old, config: {pay: 0}}), [0, gone], 'on any other page it goes');
    },

    async 'the click of the page before: reported unless the store has it, by the number PHP makes of its id'() {
      const {source, config} = await shipped();
      const ids = ['abc', 'Cj0KCQiA-_wcB', 'EAIaIQob+ChMI/==', `IwAR${'x9_'.repeat(300)}`];
      const out = php(store, `echo 'J' . json_encode(array_map('Prosper202\\OrderAttribution\\Capture\\Visitor::mark', json_decode(base64_decode('${Buffer.from(JSON.stringify(ids)).toString('base64')}'), true)));`);
      const marks = JSON.parse(out.slice(out.indexOf('J') + 1));
      const reports = (query, cookies) => inScript({source, search: '', referrer: `https://shop.example/landing/?${query}`, cookies, config: {names: config.names, forms: config.forms}}).posted.length;
      ids.forEach((one, i) => {
        for (const query of [`gclid=${one}`, `a=1&utm_source=x&GCLID=${encodeURIComponent(one)}&utm_term=${one}`]) {
          assert.equal(reports(query, `prosper202_known=set; prosper202_mark=${marks[i]}`), 0, query);
          assert.equal(reports(query, `prosper202_known=set; prosper202_mark=${marks[(i + 1) % 4]}`), 1, query);
          assert.equal(reports(query, 'prosper202_known=yes'), 1, 'a browser from before there was such a number');
          assert.equal(reports(query, ''), 1);
        }
      });
      // Not confirmed yet: what the short cookie holds is sent again, and the page before adds nothing to it.
      const held = id => `prosper202_known=set; prosper202_mark=5; prosper202_click=prosper202_at=1798800000&gclid=${id}&prosper202_tab=${'a'.repeat(32)}&prosper202_consent=`;
      assert.equal(reports('gclid=abc', held('abc')), 1);
      assert.equal(reports('gclid=abc', held('abcd')), 2);
    },

    async 'the industry\'s interface, where the law it is for does not apply'() {
      const {source} = await shipped();
      const said = (data, {cookies = '', wait} = {}) => {
        const calls = [];
        const {posted, look} = inScript({source, cookies, window: {__tcfapi: (command, version, back) => { calls.push(command); if (wait) return; back({listenerId: 1, ...data}, true); }, ...(wait ? {} : {})}});
        look();
        look();
        assert.deepEqual(calls, ['addEventListener'], 'asked once');
        return posted.length ? /prosper202_consent=(\w*)|^$/.exec(posted[0])[1] : 'none';
      };
      const free = {gdprApplies: false, eventStatus: 'tcloaded', tcString: ''};
      assert.equal(said({...free, purpose: {consents: {}}}), 'implied');
      assert.equal(said(free), 'implied');
      assert.equal(said({...free, purpose: {consents: {1: false, 7: false}}}), 'implied', 'the banner\'s own start, without a text of an answer');
      assert.equal(said({...free, tcString: 'CPx', purpose: {consents: {1: true, 7: false}}}), 'none', 'one who was asked all the same, and said no');
      assert.equal(said({...free, eventStatus: 'useractioncomplete', purpose: {consents: {}}}), 'none');
      assert.equal(said({...free, tcString: 'CPx', purpose: {consents: {1: true, 7: true}}}), 'yes');
      const asked = {gdprApplies: true, tcString: 'CPx'};
      assert.equal(said({...asked, eventStatus: 'tcloaded', purpose: {consents: {1: true, 7: true}}}), 'yes');
      assert.equal(said({...asked, eventStatus: 'tcloaded', purpose: {consents: {}}}, {cookies: 'prosper202_known=yes'}), undefined, 'a no, and what there is goes');
      assert.equal(said({...asked, eventStatus: 'cmpuishown', purpose: {consents: {}}}, {cookies: 'prosper202_known=yes'}), 'none');
      assert.equal(said({}, {wait: true}), 'none', 'one that answers later');
    },

    async 'Usercentrics: what it starts with is no answer'() {
      const {source} = await shipped();
      const said = (cookies, more = {}) => { const {posted} = inScript({source, cookies, window: more, config: {banner: 'Usercentrics'}}); return posted.length ? (/prosper202_consent=(\w*)/.exec(posted[0]) || ['', 'forget'])[1] : 'none'; };
      const api = type => ({wp_consent_type: type});
      const mode = (...entries) => ({dataLayer: entries.map(([kind, value]) => ['consent', kind, {ad_storage: value}])});
      assert.equal(said(''), 'none', 'a banner that is not there yet');
      assert.equal(said('wp_consent_marketing=deny', api('optin')), 'none');
      assert.equal(said('prosper202_known=set; wp_consent_marketing=deny', api('optin')), 'none');
      assert.equal(said('prosper202_known=yes; wp_consent_marketing=deny', api('optin')), 'forget', 'a yes that is taken back');
      assert.equal(said('wp_consent_marketing=allow', api('optin')), 'yes');
      assert.equal(said('wp_consent_marketing=allow', api('optout')), 'implied');
      assert.equal(said('', mode(['default', 'denied'], ['update', 'denied'])), 'none');
      assert.equal(said('', mode(['default', 'denied'], ['update', 'granted'])), 'yes');
    },

    async 'a link\'s words in another cookie are no banner\'s answer, for the script or for PHP'() {
      const samples = JSON.parse(fs.readFileSync(path.join(__dirname, '../unit/capture-cookies.json'), 'utf8'));
      const rules = JSON.parse(php(store, 'echo "J" . json_encode(Prosper202\\OrderAttribution\\Capture\\Consent::COOKIES);').split('J{').slice(1).map(text => `{${text}`).join('J{'));
      const {source} = await shipped();
      const tricks = samples.flatMap(([banner, text]) => [['', ''], ['x', ''], ['\r\n', '\n'], ['\u2028', '\u2029']].map(([before, after]) => [banner, `typ=utm|||src=${before}${text}${after}|||mdm=cpc`]));
      const out = php(store, `echo 'J' . json_encode(array_map(static function ($trick) { $_COOKIE = ['sbjs_current' => wp_slash($trick[1]), 'a' => '1']; $own = Prosper202\\OrderAttribution\\Capture\\Consent::COOKIES; return Prosper202\\OrderAttribution\\Capture\\Consent::readCookies(Prosper202\\OrderAttribution\\Capture\\Consent::cookies(), [$own[$trick[0]]]); }, json_decode(base64_decode('${Buffer.from(JSON.stringify(tricks)).toString('base64')}'), true)));`);
      assert.deepEqual([...new Set(JSON.parse(out.slice(out.indexOf('J') + 1)))], ['']);
      for (const [banner, text] of tricks) {
        // A false yes would send the click, and a false no would ask the store to forget.
        for (const known of ['', 'prosper202_known=set; ']) assert.deepEqual(inScript({source, cookies: `${known}sbjs_current=${encodeURIComponent(text)}; a=1`, config: {banner, cookies: rules}}).posted, [], `${banner}: ${text}`);
      }
      assert.ok(tricks.length > 100);
      // A line end stops a pattern that reads on to another cookie, and would hide this no.
      const split = `prosper202_known=set; cmplz_marketing=deny; sbjs_current=${encodeURIComponent('a\nb\u2028c\rd')}; cmplz_banner-status=dismissed`;
      assert.deepEqual(inScript({source, cookies: split, config: {banner: 'Complianz', cookies: rules}}).posted.length, 1);
      // And a real one is read through what a link says elsewhere.
      const real = `sbjs_current=${encodeURIComponent('src=; cookieyes-consent=consent:no,action:yes,advertisement:no')}; cookieyes-consent=${encodeURIComponent('consent:yes,action:yes,advertisement:yes')}`;
      assert.match(inScript({source, cookies: real, config: {banner: 'CookieYes', cookies: rules}}).posted[0], /prosper202_consent=yes/);
    },

    async 'the script reads every sample cookie as PHP does'() {
      const samples = JSON.parse(fs.readFileSync(path.join(__dirname, '../unit/capture-cookies.json'), 'utf8'));
      const rules = JSON.parse(php(store, 'echo "J" . json_encode(Prosper202\\OrderAttribution\\Capture\\Consent::COOKIES);').split('J{').slice(1).map(text => `{${text}`).join('J{'));
      const {source} = await shipped();
      for (const [banner, cookies, expected] of samples) {
        const {posted} = inScript({
          source,
          cookies: cookies.replace(/^; |;$/g, '').split('; ').map(c => { const at = c.indexOf('='); return c.slice(0, at + 1) + encodeURIComponent(c.slice(at + 1)); }).join('; '),
          config: {banner, cookies: {...rules}},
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
    php(store, `update_option('cap_consent_type', '${type}');`);
    await sleep(2200);
    ok = await run(name, cases, () => touches(store, word), only) && ok;
  };
  await group('asked first', {}, 'optin', asking);
  await group('assumed yes', {}, 'optout', optOut);
  await group('privacy signal', {respect_gpc: true}, 'optout', gpc);
  await group('banners', {}, '', tagged);
  await group('patterns', {}, '', patterns);
  php(store, "delete_option('cap_consent_type'); unlink(WPMU_PLUGIN_DIR . '/cap-consent-type.php');");
  await browser.close();
  process.exit(ok ? 0 : 1);
})().catch(error => { console.error(error); process.exit(1); });
