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
  // What a banner plugin does in PHP: says that this store asks first. And a link that leads on to another site.
  php(store, `file_put_contents(WPMU_PLUGIN_DIR . '/cap-consent-type.php', '<?php add_filter("wp_get_consent_type", static function ($type) { return get_option("cap_consent_type", "") ?: $type; }); add_action("send_headers", static function () { if (isset($_COOKIE["cap_policy"])) { header("Referrer-Policy: " . $_COOKIE["cap_policy"]); } }); if (isset($_COOKIE["cap_slow"]) && ($_SERVER["HTTP_SEC_FETCH_DEST"] ?? "") === "document") { usleep(1200000); } if (strpos($_SERVER["REQUEST_URI"] ?? "", "/go/partner/") === 0) { header("Location: http://partner.example:${port}/wp-includes/css/buttons.css", true, 302); exit; }');`);
  const {browser, base, shopper} = await open(port);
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
      await Promise.all([sealed(s.page), s.page.goto(`${PAGE}?gclid=${id('late')}&utm_campaign=Caf%C3%A9+%26+co`, {referer: 'https://www.google.com/'})]);
      const landed = Date.now() / 1000;
      await sleep(300);
      await follow(s.page, '/shop/');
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
        assert.deepEqual([row.landing_path, row.campaign, row.seen_by, row.referrer_host], [PAGE, 'Café & co', 'script', 'www.google.com']);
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

    async 'a banner that opens the page anew with a yes: PHP and the script make one visitor of it'() {
      const s = await quiet();
      await Promise.all([sealed(s.page), s.page.goto(`${PAGE}?gclid=${id('anew')}`)]);
      await sleep(600);
      // Long enough for this page's script to see the yes too before the next one is there.
      await s.context.addCookies([{name: 'cap_slow', value: '1', url: base}]);
      await Promise.all([s.page.waitForEvent('domcontentloaded'), s.page.evaluate(() => { window.wp_set_consent('marketing', 'allow'); location.reload(); })]);
      await sleep(2000);
      const number = (await s.cookies()).prosper202_visitor.value;
      return rows => assert.equal(one(rows, 'anew').visitor, number);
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

    async 'the page where the ad landed tells the next one nothing: another address by then, a link that says so, or a store that does'() {
      // As a product list that turns its page, or a filter, without a new load.
      const ways = {
        changed: async s => { await s.page.evaluate(() => history.pushState({}, '', '/shop/?filter_color=red')); await follow(s.page, '/spring-sale/'); },
        noref: async s => { await s.page.evaluate(() => { document.querySelector('a[href$="/shop/"]').rel = 'noreferrer noopener'; }); await follow(s.page, '/shop/'); },
      };
      for (const policy of ['no-referrer', 'origin', 'strict-origin']) ways[policy] = async s => { await follow(s.page, '/shop/'); assert.ok(!(await s.page.evaluate(() => document.referrer)).includes('gclid')); };
      for (const [way, go] of Object.entries(ways)) {
        const s = await quiet();
        if (way.includes('origin') || way === 'no-referrer') await s.context.addCookies([{name: 'cap_policy', value: way, url: base}]);
        await s.page.goto(`${PAGE}?gclid=${id(`way${way.replace(/-/g, '')}`)}`, {referer: 'https://www.google.com/'});
        await sleep(1200);
        await go(s);
        await s.page.waitForFunction(() => window.wp_set_consent);
        assert.deepEqual([s.early, await s.cookies()], [[], {}]);
        await Promise.all([visits(s.page), say(s.page, 'allow')]);
      }
      return rows => { for (const way of Object.keys(ways)) { const row = one(rows, `way${way.replace(/-/g, '')}`); assert.deepEqual([row.landing_path, row.referrer_host], [PAGE, 'www.google.com'], way); } };
    },

    async 'of a browser the store knows: a tagged ad whose page is loaded again before the answer'() {
      for (const act of ['reload', 'back']) {
        const s = await quiet();
        await s.page.goto(`${PAGE}?gclid=${id(`was${act}`)}`);
        await Promise.all([visits(s.page), say(s.page, 'allow')]);
        await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=yes'));
        await s.context.clearCookies({name: 'wp_consent_marketing'});
        if (act === 'back') await s.context.addInitScript(() => window.addEventListener('unload', () => {}));
        await arrive(s, `again${act}`);
        if (act === 'reload') { await s.page.reload(); } else { await follow(s.page, '/shop/'); await sleep(500); await s.page.goBack(); }
        await s.page.waitForFunction(() => window.wp_set_consent);
        await sleep(500);
        await Promise.all([visits(s.page), say(s.page, 'allow')]);
      }
      return rows => { for (const act of ['reload', 'back']) { one(rows, `was${act}`); campaign(rows, `again${act}`); } };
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
        // WooCommerce's own: a product's button, a filter, which leads to this page or one above it, and a link to another site's shop.
        await press('cart button', '<a href="/shop/?add-to-cart=5" class="button product_type_simple add_to_cart_button" rel="nofollow">x</a>');
        await press('product button', '<a href="/product/hoodie/" class="button product_type_variable" rel="nofollow">x</a>');
        await press('filter', `<a href="${location.pathname}?filter_color=blue" rel="nofollow">x</a>`);
        await press('filter above', '<a href="/product/?filter_color=blue" rel="nofollow">x</a>');
        await press('external product', '<a href="/go/shoes/" class="button product_type_external" rel="nofollow">x</a>');
        await press('sponsored filter', `<a href="${location.pathname}?a=b" rel="nofollow sponsored">x</a>`);
        await press('copied', '<a href="/shop/">x</a>', false, {type: 'auxclick', button: 2});
        await press('this page', `<a href="${location.pathname + location.search}">x</a>`);
        await press('middle', '<a href="/shop/">x</a>', false, {type: 'auxclick', button: 1});
        return out;
      });
      for (const [name, [before, during, after]] of Object.entries(hrefs)) {
        assert.equal(after, before, `${name} is as it was`);
        if (['plain', 'nested', 'middle', 'cart button', 'product button', 'filter', 'filter above'].includes(name)) assert.ok(during.startsWith(`${before}#prosper202-`), during); else assert.equal(during, before, name);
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
      await Promise.all([s.page.waitForURL(action), s.page.locator('.single_add_to_cart_button').click()]);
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
      const times = {};
      for (const [name, query, pages, act] of [
        ['id1', `gclid=${id('id1')}`, 0, 'reload'], ['id3', `gclid=${id('id3')}`, 2, 'reload'], ['tags2', tags('tags2'), 1, 'reload'], ['tagsjs', tags('tagsjs'), 1, 'script'], ['id4', `gclid=${id('id4')}`, 3, 'back'], ['tags3', tags('tags3'), 2, 'back'],
      ]) {
        const s = await quiet();
        const landed = Date.now() / 1000;
        // Two of them without the copy of the page a browser may keep.
        if (act === 'back') await s.context.addInitScript(() => window.addEventListener('unload', () => {}));
        // An iPhone's browser does not always tell of beforeunload.
        if (name === 'tags3') await s.context.addInitScript(() => window.addEventListener('beforeunload', event => event.stopImmediatePropagation()));
        await Promise.all([sealed(s.page), s.page.goto(`${PAGE}?${query}`)]);
        await sleep(name === 'id1' ? 5000 : 600);
        times[name] = landed;
        const mark = () => s.page.evaluate(() => history.replaceState({...history.state, shop: 1}, ''));
        for (const to of ['/shop/', '/spring-sale/', '/cart/'].slice(0, pages)) {
          if (act === 'back') { await mark(); await sleep(2200); }
          await follow(s.page, to); await s.page.waitForFunction(() => window.wp_set_consent); await sleep(700);
        }
        const entry = () => s.page.evaluate(() => { const {shop, prosper202} = history.state || {}; return [shop, prosper202]; });
        assert.deepEqual(await entry(), [undefined, undefined], 'nothing is there while the page is open');
        await mark();
        if (act === 'back') { await s.page.goBack(); } else if (act === 'reload') { await s.page.reload(); } else { await Promise.all([s.page.waitForEvent('load'), s.page.evaluate(() => location.reload())]); }
        await s.page.waitForFunction(() => window.wp_set_consent);
        await sleep(300);
        assert.deepEqual(await entry(), [1, undefined], `${name}: as the shop left it`);
        assert.ok(!s.page.url().includes('#'));
        assert.deepEqual([s.early, await s.cookies()], [[], {}]);
        await Promise.all([visits(s.page), say(s.page, 'allow')]);
      }
      return rows => { one(rows, 'id3'); one(rows, 'id4'); assert.ok(Date.parse(one(rows, 'id1').touched_gmt + 'Z') / 1000 - times.id1 < 4, 'when it was clicked, not when the page was loaded again'); for (const name of ['tags2', 'tagsjs', 'tags3']) assert.equal(campaign(rows, name).landing_path, PAGE); };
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
      // By the function itself, as scripts do for a form that has a field of that name.
      const late = await s.page.evaluate(async () => {
        document.body.insertAdjacentHTML('beforeend', '<form id="later" method="get" action="/shop/" target="elsewhere"><input name="submit" value="x"></form>');
        const form = document.querySelector('#later');
        const loaded = new Promise(resolve => document.querySelector('iframe[name=elsewhere]').addEventListener('load', resolve, {once: true}));
        HTMLFormElement.prototype.submit.call(form);
        const action = form.getAttribute('action');
        await loaded;
        return [action, document.querySelector('iframe[name=elsewhere]').contentWindow.location.search];
      });
      assert.deepEqual(late, ['/shop/', '?submit=x']);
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

    async 'a box drawn by a script, which tells only jQuery of a choice, and a filter that sends its form a moment later'() {
      for (const way of ['box', 'later']) {
        const s = await quiet();
        await arrive(s, `choice${way}`);
        await follow(s.page, '/spring-sale/');
        await s.page.waitForFunction(() => window.wp_set_consent);
        await sleep(500);
        await s.page.addScriptTag({url: '/wp-includes/js/jquery/jquery.min.js'});
        await s.page.addScriptTag({url: '/wp-content/plugins/woocommerce/assets/js/selectWoo/selectWoo.full.min.js'});
        await s.page.evaluate(way => {
          document.body.insertAdjacentHTML('afterbegin', '<form id="drawn" method="get" action="/shop/"><select name="orderby" style="width:200px"><option value="date">date</option><option value="price">price</option></select></form>');
          jQuery('#drawn').on('change', 'select', function () { const form = jQuery(this).closest('form'); if (way === 'box') { form.trigger('submit'); } else { setTimeout(() => form[0].submit(), 300); } });
          if (way === 'box') jQuery('#drawn select').selectWoo({minimumResultsForSearch: -1});
        }, way);
        const choose = way === 'box'
          ? async () => { await s.page.click('#drawn .select2-selection'); await s.page.click('.select2-results__option:has-text("price")'); }
          : () => s.page.selectOption('#drawn select', 'price');
        await Promise.all([s.page.waitForURL('**orderby=price**'), choose()]);
        await s.page.waitForFunction(() => window.wp_set_consent);
        assert.equal(new URL(s.page.url()).hash, '');
        await sleep(300);
        await Promise.all([visits(s.page), say(s.page, 'allow')]);
        // The page has its own function back once nothing waits in it any more.
        assert.ok(await s.page.evaluate(() => /native code/.test(String(HTMLFormElement.prototype.submit))));
      }
      return rows => { campaign(rows, 'choicebox'); campaign(rows, 'choicelater'); };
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

    async 'a tag manager gets its ten seconds on each page, awake, and anew after the browser\'s page cache'() {
      const {source} = await shipped();
      const real = Date.now;
      let now = real();
      const page = () => {
        const one = inScript({source, scripts: ['<script src="https://www.googletagmanager.com/gtm.js?id=GTM-ABC"></script>']});
        // Looks as often as the script's own clock has it, so many seconds long.
        one.open = (secs, step = 1) => { for (let i = 0; i < secs; i += step) { now += step * 1000; one.look(); } return one.posted.length; };
        return one;
      };
      class Clock extends Date { constructor(...given) { super(...(given.length ? given : [now])); } }
      const Own = global.Date;
      global.Date = Clock;
      try {
        assert.deepEqual([page().open(9), page().open(12)], [0, 1]);
        const asleep = page();
        assert.deepEqual([asleep.open(3600, 3600), asleep.open(6), asleep.open(5)], [0, 0, 1], 'an hour in a pocket is not one in which a banner could come');
        const kept = page();
        assert.equal(kept.open(7), 0);
        kept.tell('pageshow', {persisted: true});
        assert.deepEqual([kept.open(8), kept.open(4)], [0, 1]);
        const shown = page();
        assert.equal(shown.open(7), 0);
        shown.tell('pageshow', {persisted: false});
        assert.equal(shown.open(5), 1, 'every page is shown once as it opens');
        const slow = page();
        slow.document.readyState = 'interactive';
        assert.equal(slow.open(30), 0);
        slow.document.readyState = 'complete';
        assert.deepEqual([slow.open(8), slow.open(4)], [0, 1], 'a tag that came with the last of the page has its ten seconds too');
      } finally {
        global.Date = Own;
      }
    },

    async 'the two interfaces that banners share: a clear answer goes before "waiting", and WordPress\'s before Google\'s'() {
      const {source} = await shipped();
      const said = (window, {cookies = '', config = {}} = {}) => { const {posted} = inScript({source, cookies, window, config}); return posted.length ? (/prosper202_consent=(\w*)/.exec(posted[0]) || ['', 'forget'])[1] : 'none'; };
      const mode = (...entries) => ({dataLayer: entries.map(([kind, value]) => ['consent', kind, {ad_storage: value}])});
      const has = answer => ({wp_has_consent: () => answer});
      const [optin, optout] = ['optin', 'optout'].map(type => ({wp_consent_type: type}));
      const waiting = mode(['default', 'denied']);
      const agreed = mode(['default', 'denied'], ['update', 'granted']);
      // As WPConsent does: WordPress's cookie has the answer, and Google is told "denied" as every page starts.
      for (const [cookie, expected] of [['allow', 'yes'], ['deny', 'none']]) assert.equal(said({...waiting, ...optin, ...has(cookie === 'allow')}, {cookies: `wp_consent_marketing=${cookie}`}), expected, cookie);
      assert.equal(said({...agreed, ...optin, ...has(false)}), 'none', 'WordPress\'s own script says that nobody has answered');
      assert.equal(said({...agreed, ...optin}), 'yes', 'without it the type is all there is, and the answer is with Google');
      assert.equal(said({...waiting, ...optout}), 'none', 'somebody is asked after all');
      assert.equal(said({...waiting, ...optout, ...has(true)}), 'implied', 'allowed until refused');
      assert.equal(said({...optout, ...has(false)}), 'none', 'an older no that no cookie here tells of');
      assert.equal(said({...mode(['default', 'denied'], ['update', 'denied']), ...optin, ...has(true)}, {cookies: 'prosper202_known=yes; wp_consent_marketing=allow'}), 'yes');
      // A banner that tells its type late.
      assert.equal(said({waitfor_consent_hook: true}), 'none');
      assert.equal(said({waitfor_consent_hook: true, wp_fallback_consent_type: 'optout'}), 'none', 'what holds only if nobody tells');
      assert.equal(said({waitfor_consent_hook: true, ...optout, ...has(true)}), 'implied');
      // In a network whose shops are folders each has its own cookie, and the browser sends them all.
      const shop = {...optin, ...has(false), consent_api: {cookie_prefix: 'wp_consent_7'}};
      assert.equal(said(shop, {cookies: 'wp_consent_marketing=allow'}), 'none', 'another shop\'s yes');
      assert.equal(said(shop, {cookies: 'wp_consent_marketing=deny; wp_consent_7_marketing=allow'}), 'yes');
    },

    async 'banners that allow until somebody refuses: never a yes where the owner waits for one'() {
      const {source} = await shipped();
      const rules = JSON.parse(php(store, 'echo "J" . json_encode(Prosper202\\OrderAttribution\\Capture\\Consent::COOKIES);').split('J{').slice(1).map(text => `{${text}`).join('J{'));
      const both = (banner, window, cookies = '') => ['auto', 'always_ask'].map(mode => {
        const {posted} = inScript({source, cookies, window, config: {banner, mode, cookies: {[banner]: rules[banner]}}});
        return posted.length ? (/prosper202_consent=(\w*)/.exec(posted[0]) || ['', 'forget'])[1] : 'none';
      });
      const wpconsent = type => ({wpconsent: {}, wp_consent_type: type});
      const surecookie = allowed => ({surecookieManager: {isAllowed: purpose => purpose === 'marketing' && allowed}});
      for (const [banner, free, asks, yes, no] of [
        ['WPConsent', wpconsent('optout'), wpconsent('optin'), 'wpconsent_preferences={"marketing":true}', 'wpconsent_preferences={"marketing":false}'],
        ['SureCookie', surecookie(true), surecookie(false), 'surecookie_user_consent_a={"marketing":true}', 'surecookie_user_consent_a={"marketing":false}'],
      ]) {
        assert.deepEqual([both(banner, free), both(banner, asks), both(banner, {})], [['implied', 'none'], ['none', 'none'], ['none', 'none']], banner);
        for (const state of [free, asks]) assert.deepEqual([both(banner, state, yes), both(banner, state, `prosper202_known=set; ${no}`)], [['yes', 'yes'], ['forget', 'forget']], `${banner}, answered`);
      }
      // Cookiebot says "has answered" and "marketing" also of a visitor it never asked. Its cookie says which.
      const answered = {Cookiebot: {hasResponse: true, consent: {marketing: true}}};
      const cookie = method => `CookieConsent=${encodeURIComponent(`{stamp:'x',necessary:true,marketing:true,method:'${method}',ver:1}`)}`;
      assert.deepEqual([both('Cookiebot', answered, cookie('implied')), both('Cookiebot', answered, cookie('explicit'))], [['implied', 'none'], ['yes', 'yes']]);
    },

    async 'a press in a frame, noticed only after what it did: its No counts, its Yes does not'() {
      const {source} = await shipped();
      const after = (layer, answer) => {
        const page = inScript({source, search: answer === 'denied' ? '' : '?gclid=x', cookies: 'prosper202_mark=5; prosper202_known=set', window: {dataLayer: layer.map(value => ['consent', 'default', {ad_storage: value}])}});
        page.look();
        assert.deepEqual(page.posted, []);
        page.document.activeElement = {nodeName: 'IFRAME'};
        page.window.dataLayer.push(['consent', 'update', {ad_storage: answer}]);
        page.look();
        return page.posted;
      };
      assert.deepEqual(after(['denied'], 'denied'), [''], 'forgotten');
      assert.deepEqual(after(['denied', 'granted'], 'granted'), [], 'what a plugin grants itself');
    },

    async 'Osano\'s free banner, which many things bring along: what its box says of itself'() {
      const box = type => `<div class="cc-window cc-banner cc-type-${type} cc-theme-classic">We use cookies</div>`;
      for (const [type, seals] of [['opt-in', true], ['detailed', true], ['info', false], ['opt-out', false]]) {
        const key = `osano${type.replace('-', '')}`;
        const t = await quiet();
        await t.context.route(url => url.pathname === PAGE, async route => { const answer = await route.fetch(); await route.fulfill({response: answer, body: (await answer.text()).replace(/<body[^>]*>/, all => all + box(type))}); });
        await t.page.goto(`${PAGE}?gclid=${id(key)}`);
        await sleep(2000);
        assert.deepEqual([t.seals > 0, mine(touches(store, id(key)), key).length], seals ? [true, 0] : [false, 1], type);
        if (!seals) continue;
        await Promise.all([visits(t.page), t.page.evaluate(() => { document.cookie = 'cookieconsent_status=allow; path=/'; })]);
        assert.equal((await t.cookies()).prosper202_known.value, 'yes', type);
      }
    },

    async 'what is waited for is told with the click that is sealed, and only then'() {
      const {source} = await shipped();
      const told = window => inScript({source, window}).sealed.map(text => /prosper202_banner=([^&]*)/.exec(text)).map(found => found && decodeURIComponent(found[1]));
      assert.deepEqual(told({dataLayer: [['consent', 'default', {ad_storage: 'denied'}]]}), ['Google consent mode']);
      assert.deepEqual(told({OnetrustActiveGroups: ',C0001,'}), ['OneTrust']);
      assert.deepEqual(told({wp_consent_type: 'optin'}), ['other']);
      assert.deepEqual(told({}), [], 'nobody asks: recorded');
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
      assert.equal(said(yes, {scripts: gtm, config: {mode: 'always_ask'}}), 'none', 'and may be one this script does see');
      assert.deepEqual([said(yes, {config: {mode: 'always_ask'}}), said('', {config: {mode: 'always_ask'}})], ['yes', 'none'], 'the owner says there is one that this script cannot see');
    },

    async 'a grant that nobody pressed for is nobody\'s yes, whatever regions the store names'() {
      const {source} = await shipped();
      const zones = {Berlin: 'Europe/Berlin', California: 'America/Los_Angeles'};
      // Each: [kind, state, region]. What is said where nothing but the store's code is in the page, in both modes.
      const said = (where, entries, {cookies = '', press = false, pixelManager = null} = {}) => ['auto', 'always_ask'].map(mode => {
        const entry = ([kind, ad_storage, region, source]) => ['consent', kind, {ad_storage, ...(region ? {region} : {}), ...(source ? {source} : {})}];
        const dataLayer = (press ? entries.slice(0, -1) : entries).map(entry);
        const page = inScript({source, cookies, config: {mode}, window: {dataLayer, ...(pixelManager ? {pmwDataLayer: {general: {consent_management: pixelManager}}} : {}), Intl: {DateTimeFormat: () => ({resolvedOptions: () => ({timeZone: zones[where]})})}}});
        if (press) { page.tell('click', {isTrusted: true}); dataLayer.push(entry(entries[entries.length - 1])); page.look(); }
        const report = page.posted.find(text => /prosper202_consent=/.test(text));
        // A no has the store forget, with nothing said.
        return report ? /prosper202_consent=(\w*)/.exec(report)[1] : page.posted.includes('') ? 'no' : 'none';
      });
      const KNOWN = {cookies: 'prosper202_known=set'};
      const EU = ['DE', 'FR', 'IT'];
      const US = ['US'];
      const again = ['update', 'granted'];
      const free = {explicit_consent: false};
      const itself = ['update', 'granted', undefined, 'pmw'];
      for (const where of ['Berlin', 'California']) {
        for (const region of [undefined, EU]) {
          const own = [['default', 'granted', region], again];
          assert.deepEqual(said(where, own, {pixelManager: free}), ['', 'none'], `Pixel Manager, regions ${region}, ${where}`);
          assert.deepEqual(said(where, own), ['', 'none'], `something like it, regions ${region}, ${where}`);
          assert.deepEqual(said(where, own, {press: true}), [region && where === 'California' ? '' : 'implied', 'yes'], `a press, regions ${region}, ${where}`);
          assert.deepEqual(said(where, own, {cookies: 'prosper202_known=yes'}), ['yes', 'yes'], `one who said yes before, regions ${region}, ${where}`);
          // Beside a banner that waits, in either order.
          assert.deepEqual(said(where, [['default', 'denied'], ...own], {pixelManager: free}), ['none', 'none'], `beside a banner, regions ${region}, ${where}`);
          assert.deepEqual(said(where, [['default', 'granted', region], ['default', 'denied'], again], {pixelManager: free}), ['none', 'none'], `and the other way round, regions ${region}, ${where}`);
        }
        assert.deepEqual(said(where, [['default', 'denied'], again]), ['yes', 'yes'], `a banner that tells of an earlier yes, ${where}`);
        assert.deepEqual(said(where, [again]), ['', 'none'], `a grant out of nowhere, ${where}`);
        for (const first of [[['default', 'granted', EU]], [['default', 'granted', EU], again], [again]]) assert.deepEqual(said(where, [...first, ['update', 'denied']], KNOWN), ['no', 'no'], `taken back, ${where}: ${JSON.stringify(first)}`);
      }
      // Pixel Manager that asks: before its own file has loaded, after, and of somebody who said yes to it earlier.
      for (const where of ['Berlin', 'California']) for (const regions of [undefined, EU]) {
        const asks = {explicit_consent: true, ...(regions ? {restricted_regions: regions} : {})};
        const isAsked = where === 'Berlin' || !regions;
        for (const entries of [[], [['default', 'denied', regions]]]) assert.deepEqual(said(where, entries, {pixelManager: asks}), isAsked ? ['none', 'none'] : ['', 'none'], `it asks in ${regions}, ${where}, ${entries.length}`);
        assert.deepEqual(said(where, [['default', 'denied', regions], itself], {pixelManager: asks}), ['yes', 'yes'], `answered, ${regions}, ${where}`);
        assert.deepEqual(said(where, [['default', 'granted', regions], itself], {pixelManager: asks}), ['yes', 'yes'], `answered earlier, ${regions}, ${where}`);
        assert.deepEqual(said(where, [['default', 'denied'], itself], {pixelManager: free}), ['none', 'none'], `beside a banner that waits, ${where}`);
      }
      // A store with rules by country. An earlier yes counts where one has to be asked; elsewhere nobody was.
      for (const rules of [[['default', 'denied', EU], ['default', 'granted']], [['default', 'granted'], ['default', 'denied', EU]], [['default', 'denied'], ['default', 'granted', US]], [['default', 'granted', US], ['default', 'denied']]]) {
        assert.deepEqual(said('Berlin', rules), ['none', 'none'], `waiting: ${JSON.stringify(rules)}`);
        assert.deepEqual(said('Berlin', [...rules, again]), ['yes', 'yes'], `an earlier yes: ${JSON.stringify(rules)}`);
        assert.deepEqual(said('California', rules), ['implied', 'none'], `allowed until refused: ${JSON.stringify(rules)}`);
        assert.deepEqual(said('California', [...rules, again])[1], 'none', `never more than that: ${JSON.stringify(rules)}`);
        assert.deepEqual(said('California', [...rules, ['update', 'denied']], KNOWN), ['no', 'no'], `a no: ${JSON.stringify(rules)}`);
        assert.deepEqual(said('Berlin', [...rules, ['update', 'denied']], KNOWN), ['none', 'none'], `only what it starts with: ${JSON.stringify(rules)}`);
      }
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
      // A store in a folder: the landing page beside it counts too, and another shop's page in a network does not.
      const beside = before => inScript({source, search: '', referrer: 'https://shop.example/landing/?gclid=abc', config: {names: config.names, forms: config.forms, root: '/store/', before}}).posted.length;
      assert.deepEqual([beside('/'), beside('/store/'), beside('')], [1, 0, 0]);
      // While somebody has to answer first, one the store has is not even sealed.
      const wait = mark => { const page = inScript({source, search: '', referrer: 'https://shop.example/landing/?gclid=abc', cookies: `prosper202_known=set; prosper202_mark=${mark}`, scripts: ['<script>gtm.start:</script>'], config: {names: config.names, forms: config.forms}}); return [page.posted.length, page.sealed.length]; };
      assert.deepEqual([wait(marks[0]), wait(marks[1])], [[0, 0], [0, 1]]);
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
      // By its own event alone, as its maker's plugin for WordPress reads it. Denied may be the start, before any answer.
      const told = (type, state, cookies = '') => {
        const page = inScript({source, cookies, config: {banner: 'Usercentrics'}, scripts: ['<script src="https://web.cmp.usercentrics.eu/ui/loader.js">']});
        page.tell('UC_CONSENT', {detail: {consent: {setting: {type}}, categories: {marketing: {state}}}});
        page.look();
        return page.posted.length ? (/prosper202_consent=(\w*)/.exec(page.posted[0]) || ['', 'forget'])[1] : 'none';
      };
      assert.deepEqual([told('GDPR', 'ALL_DENIED'), told('GDPR', 'ALL_ACCEPTED'), told('GDPR', 'ALL_DENIED', 'prosper202_known=yes'), told('GDPR', 'ALL_DENIED', 'prosper202_known=set')], ['none', 'yes', 'forget', 'none']);
      assert.deepEqual([told('US', 'ALL_ACCEPTED'), told('US', 'ALL_DENIED', 'prosper202_known=set')], ['implied', 'forget']);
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
