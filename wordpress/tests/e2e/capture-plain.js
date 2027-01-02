// Recording on a store without a page cache or banner plugin, and what happens when a tag adds a banner:
// node capture-plain.js STORE PORT [part of a case's name]
const assert = require('node:assert/strict');
const {open, visits, touches, settings, addTags, php, sleep, run, ask} = require('./capture-lib.js');
const [store, port, only] = process.argv.slice(2);
const steps = require('./orders-steps.js')(store, port);
const word = `pln${Date.now().toString(36)}`;
const id = name => `${word}_${name}`;
const PAGE = '/product/blue-mug/';

(async () => {
  addTags(store);
  php(store, `update_option('woocommerce_cart_redirect_after_add', 'yes');`);
  settings(store, {consent: 'auto', respect_gpc: false});
  const product = Number(php(store, "echo get_page_by_path('blue-mug', OBJECT, 'product')->ID;").trim());
  await sleep(2200);
  const {browser, base, shopper: person} = await open(port, {args: ['--disable-features=LocalNetworkAccessChecks']});
  const mine = (rows, name) => rows.filter(row => row.click_id === id(name) || row.campaign === id(name));
  const one = (rows, name) => { const found = mine(rows, name); assert.equal(found.length, 1, `${found.length} rows for ${name}`); return found[0]; };
  const count = name => mine(touches(store, id(name)), name).length;
  const known = async s => ((await s.cookies()).prosper202_known || {}).value;
  const has = (s, tags) => s.context.addCookies(Object.entries(tags).map(([name, value]) => ({name: `cap_${name}`, value: String(value), url: base})));

  /** A shopper, and everything this plugin's script sends for them, in order. */
  const shopper = async options => {
    const s = await person(options);
    s.sent = [];
    s.context.on('request', r => { const what = /wc-ajax=prosper202_(\w+)/.exec(r.url()); if (what) s.sent.push(what[1]); });
    return s;
  };
  /** One whose clock can be moved on: a tag manager is given ten seconds, which nobody here has to sit through. */
  const patient = async (tags, options) => {
    const s = await shopper(options);
    await has(s, tags);
    await s.context.clock.install();
    return Object.assign(s, {wait: async secs => { await s.page.waitForLoadState('load'); await sleep(500); for (let i = 0; i < secs; i++) await s.page.clock.runFor(1000); await sleep(500); }});
  };
  const follow = (page, address) => Promise.all([page.waitForURL(url => url.pathname === address), page.evaluate(a => document.querySelector(`a[href$="${a}"]`).click(), address)]);

  const alone = {
    async 'nothing could add a banner: recorded at once, by the script, once'() {
      const s = await shopper();
      const [, report] = await Promise.all([s.page.goto(`${PAGE}?gclid=${id('once')}`, {referer: 'https://www.google.com/'}), visits(s.page)]);
      const sent = new URLSearchParams(report.request().postData());
      assert.ok(sent.get('prosper202_now') - sent.get('prosper202_at') < 9, 'without ten seconds to wait');
      await s.page.waitForFunction(() => !document.cookie.includes('prosper202_click'));
      await follow(s.page, '/shop/');
      await sleep(1500);
      assert.deepEqual([s.sent, await known(s), s.errors], [['visit'], 'set', []], 'the next page has nothing to add');
      const visitor = (await s.cookies()).prosper202_visitor.value;
      return rows => { const row = one(rows, 'once'); assert.deepEqual([row.seen_by, row.visitor, row.referrer_host, row.landing_path], ['script', visitor, 'www.google.com', PAGE]); };
    },

    async 'an ad that lands on a page without this script: recorded on the next, also for a browser we know'() {
      php(store, `file_put_contents(ABSPATH . 'cap-landing.html', '<!doctype html><title>Landing</title><a id="go" href="/shop/">Shop now</a>');`);
      const s = await shopper();
      await Promise.all([s.page.goto(`/spring-sale/?gclid=${id('oldad')}`), visits(s.page)]);
      await s.page.waitForFunction(() => !document.cookie.includes('prosper202_click'));
      const go = async () => { await Promise.all([s.page.waitForURL('**/shop/'), s.page.click('#go')]); await sleep(1500); };
      await s.page.goto(`/cap-landing.html?utm_campaign=x&gclid=${id('bare')}`);
      await go();
      assert.deepEqual(s.sent, ['visit', 'visit'], 'the store did not know that click');
      await s.page.goto(`/cap-landing.html?gclid=${id('bare')}`);
      await go();
      assert.deepEqual(s.sent, ['visit', 'visit'], 'now it does');
      const visitor = (await s.cookies()).prosper202_visitor.value;
      return rows => { assert.deepEqual([one(rows, 'bare').visitor, one(rows, 'bare').landing_path, one(rows, 'bare').campaign], [visitor, '/cap-landing.html', 'x']); one(rows, 'oldad'); };
    },

    async 'the next page opened before the store has answered: one click, and nothing sent for it twice after that'() {
      const s = await shopper();
      await s.context.route(/wc-ajax=prosper202_visit/, async route => { await sleep(900); await route.continue().catch(() => {}); });
      await s.page.goto(`${PAGE}?gclid=${id('quick')}`);
      await s.page.waitForFunction(() => document.cookie.includes('prosper202_click'));
      await follow(s.page, '/shop/');
      await sleep(3000);
      await follow(s.page, '/spring-sale/');
      await sleep(1200);
      assert.ok(s.sent.length <= 2, `${s.sent}`);
      assert.equal(await known(s), 'set');
      return rows => one(rows, 'quick');
    },

    async 'a page that stands open is searched for banners again only when it has more scripts'() {
      const s = await shopper();
      await s.page.addInitScript(() => {
        window.searches = [];
        const plain = Document.prototype.querySelector;
        Document.prototype.querySelector = function (selector) { if (/cookieyes/.test(selector)) window.searches.push(document.scripts.length); return plain.call(this, selector); };
      });
      await s.page.goto(`${PAGE}?gclid=${id('open')}`);
      await sleep(3000);
      await s.page.evaluate(() => { document.head.appendChild(document.createElement('script')); });
      await sleep(1500);
      const searches = await s.page.evaluate(() => window.searches);
      assert.ok(searches.length > 1);
      assert.deepEqual(searches, [...new Set(searches)], 'in about twenty looks');
    },

    async 'without scripts nobody can tell whether a tag asks, so nothing is recorded'() {
      const s = await shopper({javaScriptEnabled: false});
      await s.page.goto(`/shop/?gclid=${id('noscript')}`);
      assert.deepEqual(await s.cookies(), {});
      return rows => assert.equal(mine(rows, 'noscript').length, 0);
    },

    async 'an ad that puts a product in the cart and goes there'() {
      const s = await shopper();
      await Promise.all([s.page.goto(`/?add-to-cart=${product}&gclid=${id('cart')}`, {referer: 'https://www.google.com/'}), visits(s.page)]);
      assert.equal(s.page.url(), `${base}/cart/`);
      return rows => { const row = one(rows, 'cart'); assert.deepEqual([row.seen_by, row.landing_path, row.referrer_host], ['script', '/', 'www.google.com']); };
    },

    async 'www to the store\'s own name: one visitor, one click'() {
      const s = await shopper();
      await Promise.all([s.page.goto(`http://www.localhost:${port}${PAGE}?gclid=${id('www')}`), visits(s.page)]);
      assert.equal(new URL(s.page.url()).host, `localhost:${port}`);
      const visitors = (await s.context.cookies([base, `http://www.localhost:${port}`])).filter(c => c.name === 'prosper202_visitor').map(c => c.value);
      assert.equal(visitors.length, 1);
      return rows => assert.equal(one(rows, 'www').visitor, visitors[0]);
    },

    async 'an old tab loaded again is no newer than the ad after it'() {
      const s = await shopper();
      await Promise.all([s.page.goto(`/spring-sale/?utm_source=facebook&utm_medium=paid_social&utm_campaign=${id('oldtab')}`), visits(s.page)]);
      const visitor = (await s.cookies()).prosper202_visitor.value;
      // Two hours go by.
      php(store, `global $wpdb; $t = $wpdb->prefix . 'prosper202_touches'; $r = $wpdb->get_row("SELECT * FROM $t WHERE campaign = '${id('oldtab')}'", ARRAY_A); $wpdb->delete($t, ['touch_id' => $r['touch_id']]); Prosper202\\OrderAttribution\\Touches::store($r['visitor'], $r, time() - 7200);`);
      const tab = await s.context.newPage();
      await Promise.all([tab.goto(`/spring-sale/?utm_source=tiktok&utm_medium=paid_social&utm_campaign=${id('newtab')}`), visits(tab)]);
      await s.page.reload();
      await sleep(1500);
      return rows => assert.deepEqual(rows.filter(row => row.visitor === visitor).map(row => row.campaign), [id('oldtab'), id('newtab')], 'the newer ad is still the last');
    },

    async 'a tag manager and no banner: recorded once one page has been open ten seconds'() {
      const s = await patient({gtm: 1});
      await s.page.goto(`/spring-sale/?utm_source=google&utm_medium=cpc&utm_campaign=${id('tenth')}`, {referer: 'https://www.google.com/'});
      await s.wait(7);
      assert.deepEqual([s.sent, await s.cookies()], [['seal'], {}], 'a banner may still come');
      await follow(s.page, '/shop/');
      assert.equal(s.page.url(), `${base}/shop/`, 'the click came along and is out of the address');
      await s.wait(5);
      assert.deepEqual([s.sent, await s.cookies()], [['seal'], {}], 'and here too: the seconds on the page before say nothing of this one');
      await s.wait(6);
      // On a slow store the first page may send it too, as it closes. The store keeps one, which is checked below.
      assert.deepEqual([[...new Set(s.sent)], await known(s)], [['seal', 'visit'], 'set']);
      return rows => { const row = one(rows, 'tenth'); assert.deepEqual([row.landing_path, row.referrer_host], ['/spring-sale/', 'www.google.com']); };
    },

    async 'a banner that a tag adds, and the back button: time on another page is nobody\'s yes'() {
      for (const press of ['#no', null]) {
        const s = await patient({gtm: 1, after: 3000});
        await s.page.goto(`/shop/?gclid=${id(`back${press ? 'no' : 'mute'}`)}`);
        await s.wait(1);
        await follow(s.page, PAGE);
        await s.wait(4);
        await s.page.waitForSelector('#no');
        if (press) await s.page.click(press);
        await s.wait(12);
        await s.page.evaluate(() => history.back());
        await s.page.waitForURL(/gclid=/);
        await s.wait(2);
        assert.deepEqual([s.sent.filter(what => what !== 'seal' && what !== 'forget'), await s.cookies()], [[], {}], `after ${press}: before that page's own banner is there`);
        await s.wait(12);
        assert.deepEqual([s.sent.filter(what => what !== 'seal' && what !== 'forget'), await s.cookies()], [[], {}], `after ${press}`);
      }
      return rows => assert.equal(mine(rows, 'backno').length + mine(rows, 'backmute').length, 0);
    },

    async 'sealing fails at first: asked again, and the click goes with the shopper after all'() {
      const s = await patient({gtm: 1, after: 300});
      const asked = []; // when, by the page's own clock
      await s.context.route(/prosper202_seal/, route => {
        asked.push(+new URLSearchParams(route.request().postData()).get('prosper202_now'));
        return asked.length === 1 ? route.abort() : asked.length === 2 ? route.fulfill({status: 503, json: {prosper202: 'retry'}}) : route.continue();
      });
      await s.page.goto(`/spring-sale/?utm_source=google&utm_medium=cpc&utm_campaign=${id('sealagain')}`);
      await s.wait(26);
      assert.equal(asked.length, 3);
      assert.ok(asked[1] - asked[0] >= 4 && asked[2] - asked[1] >= 16, `each time later: ${asked}`);
      await s.wait(20);
      assert.equal(asked.length, 3, 'and then no more');
      await follow(s.page, '/shop/');
      await s.wait(2);
      await Promise.all([visits(s.page), s.page.click('#yes')]);
      return rows => assert.equal(one(rows, 'sealagain').landing_path, '/spring-sale/');
    },

    async 'while a click waits its pages are not fetched ahead, and each is asked for once'() {
      const s = await shopper();
      await has(s, {gtm: 1, after: 300});
      const got = [];
      s.context.on('request', r => { if (new URL(r.url()).pathname === '/shop/') got.push(r.headers()['sec-purpose'] || 'page'); });
      const isMarked = () => s.page.evaluate(() => document.documentElement.classList.contains('no-prefetch'));
      await Promise.all([s.page.waitForResponse(/prosper202_seal/), s.page.goto(`/spring-sale/?utm_source=google&utm_medium=cpc&utm_campaign=${id('ahead')}`)]);
      await sleep(1000);
      const link = s.page.locator('a[href$="/shop/"]').filter({visible: true}).first();
      await link.hover();
      await s.page.mouse.down();
      await sleep(300);
      await Promise.all([s.page.waitForURL(`${base}/shop/`), s.page.mouse.up()]);
      assert.deepEqual(got, ['page']);
      await s.page.waitForSelector('#yes');
      await Promise.all([visits(s.page), s.page.click('#yes')]);
      assert.equal(await isMarked(), false, 'nothing waits any more');
      return rows => one(rows, 'ahead');
    },

    async 'a tag manager, and a click recorded on the page it came to: no later page sends anything'() {
      const s = await patient({gtm: 1});
      await s.page.goto(`${PAGE}?gclid=${id('stays')}`);
      await s.wait(12);
      assert.deepEqual(s.sent, ['seal', 'visit']);
      for (const to of ['/shop/', '/spring-sale/']) { await follow(s.page, to); await s.wait(3); }
      assert.deepEqual(s.sent, ['seal', 'visit']);
      return rows => one(rows, 'stays');
    },

    async 'Safari, a week later: an old tagged page opened from the history is no new click'() {
      const s = await shopper();
      await s.context.addInitScript(() => window.addEventListener('unload', () => {}));
      for (const query of [`utm_source=google&utm_medium=cpc&utm_campaign=${id('week')}`, `gclid=${id('weeknew')}`]) { await Promise.all([visits(s.page), s.page.goto(`${PAGE}?${query}`)]); await sleep(500); }
      // The cookie a script wrote is gone as the page opens; it writes it anew right after.
      await s.page.goto('/wp-includes/css/buttons.css');
      await s.context.clearCookies({name: 'prosper202_known'});
      await Promise.all([s.page.waitForURL(/utm_campaign/), s.page.evaluate(() => { setTimeout(() => history.go(-2), 50); })]);
      await sleep(1500);
      assert.equal(await known(s), 'set');
      assert.deepEqual(s.sent, ['visit', 'visit']);
      return rows => { one(rows, 'week'); one(rows, 'weeknew'); };
    },

    async 'a tag manager, and a shopper moved on by a script before the ten seconds are over'() {
      const s = await patient({gtm: 1});
      await s.page.goto(`${PAGE}?gclid=${id('moved')}&utm_campaign=x`);
      await s.wait(3);
      await Promise.all([s.page.waitForURL('**/shop/'), s.page.evaluate(() => { location.href = '/shop/'; })]);
      assert.deepEqual([s.sent.filter(what => what !== 'seal'), await s.cookies()], [[], {}]);
      await Promise.all([visits(s.page), s.wait(12)]);
      return rows => { const row = one(rows, 'moved'); assert.deepEqual([row.landing_path, row.campaign], [PAGE, 'x']); };
    },

    async 'a visitor from no ad is never asked about, and keeps nothing'() {
      const s = await patient({gtm: 1, after: 300});
      await s.page.goto('/shop/');
      await s.wait(12);
      assert.deepEqual([s.sent, await s.cookies()], [[], {}]);
    },

    async 'a banner that a tag adds late: nothing is kept before the answer, and a yes on the next page is enough'() {
      const s = await shopper();
      await has(s, {gtm: 1, after: 3500});
      await s.page.goto(`${PAGE}?gclid=${id('first')}`);
      await s.page.waitForSelector('#yes', {timeout: 15000});
      await sleep(3000);
      // Once for the click and once for the banner, or both in one where the page was slow.
      assert.deepEqual([[...new Set(s.sent)], await s.cookies(), count('first')], [['seal'], {}, 0], 'a browser without our cookie is given none');
      // Here the banner takes its time again.
      await follow(s.page, '/shop/');
      await s.page.waitForSelector('#yes', {timeout: 15000});
      await sleep(600);
      assert.deepEqual([[...new Set(s.sent)], await s.cookies()], [['seal'], {}], 'nor on the next page, where that banner comes late again');
      await Promise.all([visits(s.page), s.page.click('#yes')]);
      await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=yes'));
      const answer = await ask(`${base}/shop/?gclid=${id('again')}`, {cookie: (await s.context.cookies()).map(c => `${c.name}=${c.value}`).join('; ')});
      assert.equal(answer.status, 200);
      assert.deepEqual(s.errors, []);
      return rows => {
        assert.equal(one(rows, 'first').landing_path, PAGE);
        assert.equal(one(rows, 'again').seen_by, 'page', 'of one who said yes PHP itself records the next');
      };
    },

    async 'Google\'s tag puts the click id into the store\'s own links: a yes on the second page keeps campaign and ad all the same'() {
      for (const isSealed of [true, false]) {
        const key = isSealed ? 'passed' : 'passedfast';
        const s = await shopper();
        await has(s, {gtm: 1, after: 300});
        await s.context.addInitScript(gclid => document.addEventListener('click', event => {
          const link = event.target.closest && event.target.closest('a[href]');
          if (!link || link.host !== location.host) return;
          const address = new URL(link.href);
          address.searchParams.set('_gl', '1*1x2y3z*_up*MQ..');
          address.searchParams.set('gclid', gclid);
          link.href = address.href;
        }, true), id(key));
        if (!isSealed) await s.context.route(/prosper202_seal/, route => route.abort());
        await s.page.goto(`${PAGE}?utm_source=google&utm_medium=cpc&utm_campaign=Summer+sale&utm_content=ad-7&gclid=${id(key)}`, {referer: 'https://www.google.com/'});
        await s.page.waitForSelector('#yes');
        await sleep(1000);
        await follow(s.page, '/shop/');
        assert.match(s.page.url(), /gclid=/, 'the stand-in did its part');
        await s.page.waitForSelector('#yes');
        await Promise.all([visits(s.page), s.page.click('#yes')]);
      }
      return rows => {
        for (const key of ['passed', 'passedfast']) { const row = one(rows, key); assert.deepEqual([row.campaign, row.landing_path], ['Summer sale', PAGE], key); }
        assert.equal(one(rows, 'passed').referrer_host, 'www.google.com');
      };
    },

    async 'a page that a cache kept from before the store had a banner plugin: its click goes on to the banner'() {
      const s = await shopper();
      // The page is made without the plugin, and by the time it reports the store has it.
      await s.context.addInitScript(() => { document.cookie = 'cap_plugin=1; path=/'; });
      await Promise.all([s.page.waitForResponse(/prosper202_seal/), s.page.goto(`${PAGE}?utm_source=google&utm_medium=cpc&utm_campaign=${id('cached')}`)]);
      await sleep(500);
      assert.deepEqual([s.sent, await s.cookies(), count('cached')], [['visit', 'seal'], {}, 0], 'not recorded, and not thrown away');
      await follow(s.page, '/shop/');
      await sleep(1000);
      assert.deepEqual([s.sent, await s.cookies()], [['visit', 'seal'], {}]);
      await Promise.all([visits(s.page), s.page.evaluate(() => { document.cookie = 'cookieyes-consent=action:yes%2Cadvertisement:yes; path=/'; })]);
      return rows => assert.equal(one(rows, 'cached').landing_path, PAGE);
    },

    async 'an ad that redirects to the cart while the banner waits'() {
      const s = await shopper();
      await has(s, {gtm: 1, after: 300});
      await s.page.goto(`/?add-to-cart=${product}&gclid=${id('waitcart')}`, {referer: 'https://www.google.com/'});
      await s.page.waitForSelector('#yes');
      await sleep(600);
      assert.deepEqual(await s.cookies(), {});
      await Promise.all([visits(s.page), s.page.click('#yes')]);
      return rows => { const row = one(rows, 'waitcart'); assert.deepEqual([row.landing_path, row.referrer_host, row.seen_by], ['/', 'www.google.com', 'script']); };
    },

    async 'a shopper who sorts the shop while the banner waits'() {
      const s = await shopper();
      await has(s, {gtm: 1, after: 300});
      await Promise.all([s.page.waitForResponse(/prosper202_seal/), s.page.goto(`/shop/?utm_source=google&utm_medium=cpc&utm_campaign=${id('sort')}`)]);
      // As WooCommerce's own sort box does in a classic theme. In a block theme the page stays and only its list changes.
      await s.page.evaluate(() => document.body.insertAdjacentHTML('beforeend', '<form method="get" action="/shop/"><select id="sorts" name="orderby" onchange="this.form.submit()"><option>date</option><option>price</option></select></form>'));
      await Promise.all([s.page.waitForURL('**orderby=price**'), s.page.selectOption('#sorts', 'price')]);
      assert.equal(new URL(s.page.url()).hash, '');
      await s.page.waitForSelector('#yes');
      await Promise.all([visits(s.page), s.page.click('#yes')]);
      return rows => one(rows, 'sort');
    },

    async 'of the forms on a page only those that lead into the store take the click along'() {
      const s = await shopper();
      await has(s, {gtm: 1, after: 300});
      await Promise.all([s.page.waitForResponse(/prosper202_seal/), s.page.goto(`/shop/?utm_source=google&utm_medium=cpc&utm_campaign=${id('forms')}`)]);
      await sleep(300);
      const changed = await s.page.evaluate(() => ['/shop/', '', 'https://other.example/', '//other.example/', 'javascript:void(0)', 'mailto:a@example.test', '/shop/#list'].filter(action => {
        document.body.insertAdjacentHTML('beforeend', `<form method="get" action="${action}"><button>Go</button></form>`);
        const form = document.body.lastElementChild;
        let sent;
        window.addEventListener('submit', event => { sent = form.getAttribute('action'); event.preventDefault(); }, {once: true});
        form.querySelector('button').click();
        return sent !== action;
      }));
      assert.deepEqual(changed, ['/shop/', '']);
    },

    async 'a form that pays is never changed'() {
      const s = await shopper();
      await has(s, {gtm: 1, after: 300});
      await s.page.goto(`/?add-to-cart=${product}`);
      await Promise.all([s.page.waitForResponse(/prosper202_seal/), s.page.goto(`/classic-checkout/?utm_source=google&utm_medium=cpc&utm_campaign=${id('pay')}`)]);
      await sleep(300);
      const acts = await s.page.evaluate(() => {
        const out = [];
        for (const action of ['https://bank.example/pay', '/?pay=1']) {
          document.body.insertAdjacentHTML('beforeend', `<form method="post" action="${action}"><button>Pay</button></form>`);
          const form = document.body.lastElementChild;
          window.addEventListener('submit', event => { out.push(form.getAttribute('action')); event.preventDefault(); }, {once: true});
          form.querySelector('button').click();
        }
        return [...out, /native code/.test(String(HTMLFormElement.prototype.submit))];
      });
      assert.deepEqual(acts, ['https://bank.example/pay', '/?pay=1', true]);
    },

    async 'recorded while nobody asked, then a banner comes: a new click waits, and a press on No forgets everything'() {
      for (const press of ['#no', '#yes', null]) {
        const key = press ? press.slice(1) : 'other';
        const s = await shopper();
        await Promise.all([s.page.goto(`${PAGE}?gclid=${id(`before${key}`)}`), visits(s.page)]);
        await s.page.waitForFunction(() => !document.cookie.includes('prosper202_click'));
        assert.equal(await known(s), 'set');
        await has(s, {gtm: 1, after: 300});
        s.sent.length = 0;
        await s.page.goto(`${PAGE}?gclid=${id(`after${key}`)}`);
        await s.page.waitForSelector('#no');
        await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=asked'), null, {timeout: 20000});
        assert.deepEqual([[...new Set(s.sent)], count(`after${key}`), count(`before${key}`)], [['seal'], 0, 1], 'a banner that says "denied" before anybody answered is waiting');
        s.sent.length = 0;
        if (press === '#no') {
          await Promise.all([s.page.waitForResponse(/prosper202_forget/), s.page.click('#no')]);
          assert.deepEqual([s.sent, await s.cookies(), count(`before${key}`)], [['forget'], {}, 0]);
          await follow(s.page, '/shop/');
          await sleep(1500);
          assert.deepEqual([s.sent.includes('visit'), await s.cookies(), count(`after${key}`)], [false, {}, 0], 'and the next page keeps nothing either');
        } else if (press === '#yes') {
          await Promise.all([visits(s.page), s.page.click('#yes')]);
          await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=yes'));
          assert.equal(count(`after${key}`), 1);
        } else {
          await s.page.mouse.click(400, 5);
          await sleep(2000);
          assert.deepEqual([s.sent, await known(s)], [[], 'asked'], 'a press on something else is no answer');
          await has(s, {after: 2500});
          await s.page.goto('/spring-sale/');
          await s.page.mouse.click(400, 5);
          await s.page.waitForSelector('#no');
          await s.page.mouse.click(400, 5);
          await sleep(4000);
          assert.deepEqual([s.sent, await known(s)], [[], 'asked'], 'nor is one before the banner has started');
          // The banner is gone again, for this visitor or for good.
          await s.context.clearCookies({name: 'cap_after'});
          await s.context.clearCookies({name: 'cap_gtm'});
          await s.page.goto('/spring-sale/');
          await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=set'));
        }
        assert.deepEqual(s.errors, []);
      }
    },

    async 'a shop whose consent mode allows until refused: the refusal counts, in the page or in a frame'() {
      for (const where of ['page', 'frame']) {
        const s = await shopper();
        // Granted, then whatever the visitor says; the No button is the banner's own.
        await s.context.addInitScript(where => {
          if (window.top !== window) { return; }
          window.dataLayer = window.dataLayer || [];
          window.tell = function () { window.dataLayer.push(arguments); };
          window.tell('consent', 'default', {ad_storage: 'granted'});
          document.addEventListener('DOMContentLoaded', () => {
            const no = '<button id="no" onclick="(window.parent || window).tell(\'consent\', \'update\', {ad_storage: \'denied\'})">No</button>';
            const box = document.createElement('div');
            box.style.cssText = 'position:fixed;bottom:0;right:0;z-index:99999;background:#fff';
            box.innerHTML = where === 'page' ? no : '<iframe id="cmp" width="200" height="60"></iframe>';
            document.body.append(box);
            if (where === 'frame') box.firstChild.srcdoc = no;
          });
        }, where);
        await Promise.all([s.page.goto(`${PAGE}?gclid=${id(`granted${where}`)}`), visits(s.page)]);
        await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=set'));
        assert.equal(count(`granted${where}`), 1);
        await Promise.all([s.page.waitForResponse(/prosper202_forget/), (where === 'page' ? s.page : s.page.frameLocator('#cmp')).locator('#no').click()]);
        assert.deepEqual([await s.cookies(), count(`granted${where}`)], [{}, 0], where);
        assert.deepEqual(s.errors, []);
      }
    },

    async 'a page that presses its own buttons, as the checkout does, is not a visitor saying No'() {
      const s = await shopper();
      await Promise.all([s.page.goto(`${PAGE}?gclid=${id('itself')}`), visits(s.page)]);
      await s.page.waitForFunction(() => !document.cookie.includes('prosper202_click'));
      await s.context.addInitScript(() => {
        window.dataLayer = window.dataLayer || [];
        const tell = function () { window.dataLayer.push(arguments); };
        tell('consent', 'default', {ad_storage: 'denied'});
        window.addEventListener('load', () => { setTimeout(() => document.body.click(), 500); setTimeout(() => tell('consent', 'update', {ad_storage: 'denied'}), 1000); });
      });
      await s.page.goto('/classic-checkout/');
      await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=asked'));
      assert.deepEqual([s.sent, count('itself'), s.errors], [['visit', 'seal'], 1, []], 'only that there is a banner');
    },

    async 'a plugin that grants itself everything, late, beside a banner nobody has answered'() {
      const s = await shopper();
      await s.context.addInitScript(() => {
        window.dataLayer = window.dataLayer || [];
        window.tell = function (what, value) { window.dataLayer.push(['consent', what, {ad_storage: value}]); };
        window.tell('default', 'denied');
      });
      await s.page.goto(`${PAGE}?gclid=${id('selfmade')}`);
      await s.page.locator('body').click({position: {x: 3, y: 3}});
      await sleep(600);
      await s.page.evaluate(() => { window.tell('default', 'granted'); window.tell('update', 'granted'); });
      await sleep(2000);
      assert.deepEqual([await s.cookies(), count('selfmade')], [{}, 0]);
    },

    async 'a banner in a frame that starts with "denied": its No is heard too'() {
      const s = await shopper();
      await Promise.all([s.page.goto(`${PAGE}?gclid=${id('inframe')}`), visits(s.page)]);
      await s.page.waitForFunction(() => !document.cookie.includes('prosper202_click'));
      await s.context.addInitScript(() => {
        if (window.top !== window) { return; }
        window.dataLayer = window.dataLayer || [];
        window.tell = function () { window.dataLayer.push(arguments); };
        window.tell('consent', 'default', {ad_storage: 'denied'});
        document.addEventListener('DOMContentLoaded', () => {
          const box = document.createElement('div');
          box.style.cssText = 'position:fixed;bottom:0;right:0;z-index:99999;background:#fff';
          box.innerHTML = '<iframe id="cmp" width="200" height="60"></iframe>';
          document.body.append(box);
          box.firstChild.srcdoc = '<button id="no" onclick="setTimeout(() => parent.tell(\'consent\', \'update\', {ad_storage: \'denied\'}), 100)">No</button>';
        });
      });
      await s.page.goto('/shop/');
      const no = s.page.frameLocator('#cmp').locator('#no');
      await no.waitFor();
      await sleep(1000);
      assert.equal(count('inframe'), 1);
      await Promise.all([s.page.waitForResponse(/prosper202_forget/), no.click()]);
      assert.deepEqual([await s.cookies(), count('inframe')], [{}, 0]);
    },

    async 'a browser full of other cookies'() {
      const s = await shopper();
      await s.context.addCookies(['a', 'b', 'c'].map(name => ({name: `other_${name}`, value: 'x'.repeat(1900), url: base})));
      const long = `gclid=${id('full')}${'G'.repeat(300)}&utm_campaign=${'c'.repeat(300)}&utm_content=${'%C3%A9'.repeat(200)}&utm_term=${'t'.repeat(900)}`;
      await s.context.route(/wc-ajax=prosper202_visit/, route => route.abort());
      for (const address of [`${PAGE}?${long}`, '/shop/', '/spring-sale/']) assert.equal((await s.page.goto(address)).status(), 200);
      assert.deepEqual(await s.cookies(), {}, 'nothing is added to what servers already find long');
      await s.context.clearCookies();
      await s.page.goto(`${PAGE}?${long}`);
      await s.page.waitForFunction(() => document.cookie.includes('prosper202_click='));
      const {value} = (await s.cookies()).prosper202_click;
      assert.ok(value.length < 1100 && value.includes(id('full')), `${value.length} bytes`);
      assert.equal((await s.page.goto('/shop/')).status(), 200);
      return rows => { const [row] = rows.filter(row => row.click_id.startsWith(id('full'))); assert.deepEqual([row.seen_by, row.click_id.length], ['cookie', id('full').length + 300]); };
    },

    async 'a page inside another site\'s page is no visit'() {
      const s = await shopper();
      await s.context.route('http://partner.example/**', route => route.fulfill({contentType: 'text/html', body: `<iframe src="${base}${PAGE}?gclid=${id('framed')}" style="display:none"></iframe>`}));
      await s.page.goto('http://partner.example/', {waitUntil: 'load'});
      await sleep(1500);
      assert.ok(s.page.frames().some(frame => frame.url().includes(id('framed'))), 'it did load');
      assert.deepEqual([s.sent, await s.cookies()], [[], {}]);
      return rows => assert.equal(mine(rows, 'framed').length, 0);
    },

    async 'a link with a click in it, copied or typed: it is taken out of the address every time'() {
      const s = await shopper();
      await s.page.goto('/shop/');
      for (const hash of ['#prosper202-0-abc', `#prosper202-5-${'A'.repeat(200)}`, '#prosper202-%%%', '#prosper202-']) {
        await s.page.evaluate(hash => { location.hash = hash; }, hash);
        await s.page.waitForFunction(() => location.hash === '');
        await s.page.goto(`/spring-sale/?a=1${hash}`);
        assert.equal(s.page.url(), `${base}/spring-sale/?a=1`);
        await s.page.goto('/shop/');
      }
      assert.deepEqual(s.errors, []);
    },

    async 'a signed-in owner is not a shopper, and their pages carry no script'() {
      const s = await shopper();
      await s.page.goto('/wp-login.php');
      await s.page.fill('#user_login', 'admin');
      await s.page.fill('#user_pass', 'admin');
      await Promise.all([s.page.waitForURL(/wp-admin/), s.page.click('#wp-submit')]);
      const answer = await s.page.goto(`/shop/?gclid=${id('owner')}`);
      assert.ok(!(await answer.text()).includes('prosper202-visit'));
      await sleep(800);
      assert.deepEqual([s.sent, await s.cookies()], [[], {}]);
      return rows => assert.equal(mine(rows, 'owner').length, 0);
    },

    async 'an order of a browser that is being asked keeps the ad it came by before'() {
      const s = await shopper();
      await Promise.all([s.page.goto(`${PAGE}?gclid=${id('order')}`), visits(s.page)]);
      await s.page.waitForFunction(() => !document.cookie.includes('prosper202_click'));
      await has(s, {gtm: 1, after: 300});
      await s.page.goto(`${PAGE}?gclid=${id('unanswered')}`);
      await s.page.waitForFunction(() => document.cookie.includes('prosper202_known=asked'), null, {timeout: 20000});
      await steps.fill(s.page, 'classic', steps.mail('asked'), product);
      const order = await steps.pay(s.page, 'classic', 'cod');
      const out = php(store, `$r = Prosper202\\OrderAttribution\\OrderRows::get(${order}); echo 'J' . json_encode([$r['evidence'], Prosper202\\OrderAttribution\\Touches::get((int) $r['ad_touch_id'])['click_id'] ?? null]);`);
      assert.deepEqual(JSON.parse(out.slice(out.indexOf('J') + 1)), ['browser', id('order')]);
      return rows => assert.equal(mine(rows, 'unanswered').length, 0);
    },
  };

  // What browsers told the store of its tag manager. One after another, since what one is shown is there for all.
  /** So many shoppers of New York stayed for ten seconds and were shown no banner, on so many days before today. */
  const learned = (shoppers, days) => php(store, `delete_option('prosper202_oa_banner_in_page'); update_option('prosper202_oa_no_banner', ['since' => time() - 9 * DAY_IN_SECONDS, 'at' => time(), 'zones' => ['America/New_York' => ['from' => array_map(static function ($i) { return "x$i"; }, range(1, ${shoppers})), 'days' => array_map(static function ($i) { return intdiv(time(), DAY_IN_SECONDS) - $i; }, range(1, ${days}))]]], false);`);
  const NEW_YORK = {timezoneId: 'America/New_York'};
  const campaign = name => `/spring-sale/?utm_source=google&utm_medium=cpc&utm_campaign=${id(name)}`;
  /** Four seconds on a page, and on to the next. */
  const brisk = async (name, options) => {
    const s = await patient({gtm: 1}, options);
    await s.page.goto(campaign(name), {referer: 'https://www.google.com/'});
    await s.wait(4);
    for (const to of ['/shop/', PAGE]) { await follow(s.page, to); await s.wait(4); }
    await s.context.close();
    return s.sent.filter(what => what !== 'seal');
  };
  const learning = {
    async 'a tag manager that never brings a banner: once the store has learned it, short pages and a brisk purchase count'() {
      learned(19, 2);
      assert.deepEqual(await brisk('before', NEW_YORK), [], 'not learned yet');
      // The twentieth.
      const long = await patient({gtm: 1}, NEW_YORK);
      await long.context.setExtraHTTPHeaders({'X-Forwarded-For': '81.2.69.142'});
      await long.page.goto(campaign('long'));
      await long.wait(12);
      assert.deepEqual(long.sent, ['seal', 'visit']);
      assert.deepEqual([await brisk('after', NEW_YORK), await brisk('elsewhere', {timezoneId: 'Europe/Berlin'})], [['visit'], []], 'a banner may be for Europe only');
      // One second on the first page, and the word that none is to be expected goes along to the next.
      const hasty = await shopper(NEW_YORK);
      await has(hasty, {gtm: 1});
      await Promise.all([hasty.page.waitForResponse(/prosper202_seal/), hasty.page.goto(campaign('hasty'))]);
      await follow(hasty.page, '/shop/');
      await sleep(600);
      assert.deepEqual([hasty.sent, await hasty.cookies()], [['seal'], {}], 'a banner still has two seconds');
      await sleep(3000);
      assert.deepEqual(hasty.sent, ['seal', 'visit']);
      const buyer = await shopper(NEW_YORK);
      await has(buyer, {gtm: 1});
      await buyer.page.goto(`/?add-to-cart=${product}&gclid=${id('buys')}`);
      await buyer.page.waitForURL('**/cart/');
      await sleep(3000);
      await steps.fill(buyer.page, 'classic', steps.mail('brisk'), product);
      const order = await steps.pay(buyer.page, 'classic', 'cod');
      const out = php(store, `$r = Prosper202\\OrderAttribution\\OrderRows::get(${order}); echo 'J' . json_encode([$r['evidence'], Prosper202\\OrderAttribution\\Touches::get((int) $r['ad_touch_id'])['click_id'] ?? null]);`);
      assert.deepEqual(JSON.parse(out.slice(out.indexOf('J') + 1)), ['browser', id('buys')]);
      return rows => {
        for (const name of ['long', 'after', 'hasty']) assert.deepEqual([one(rows, name).landing_path, name === 'after' ? one(rows, name).referrer_host : 'www.google.com'], ['/spring-sale/', 'www.google.com'], name);
        assert.equal(mine(rows, 'before').length + mine(rows, 'elsewhere').length, 0);
      };
    },

    async 'a store that has learned it, and then a banner: seen by one shopper, it is waited for by all'() {
      learned(20, 3);
      // It comes within two seconds: this shopper loses nothing.
      const soon = await patient({gtm: 1, after: 1500}, NEW_YORK);
      await soon.page.goto(campaign('soon'));
      await soon.wait(8);
      assert.deepEqual([soon.sent, await soon.cookies()], [['seal', 'seal'], {}], 'its click, and that a banner is here');
      assert.deepEqual(await brisk('next', NEW_YORK), []);
      // Later than that, the first shopper is recorded before it. Nobody after them.
      learned(20, 3);
      const late = await patient({gtm: 1, after: 6000}, NEW_YORK);
      await late.page.goto(campaign('late'));
      await late.wait(3);
      assert.deepEqual(late.sent, ['seal', 'visit']);
      await late.wait(5);
      assert.deepEqual(late.sent, ['seal', 'visit', 'seal']);
      assert.deepEqual(await brisk('nobody', NEW_YORK), []);
      // And what was learned stays gone, also with that banner answered or away again.
      const long = await patient({gtm: 1}, NEW_YORK);
      await long.context.setExtraHTTPHeaders({'X-Forwarded-For': '81.2.69.142'});
      await long.page.goto(campaign('longer'));
      await long.wait(12);
      assert.deepEqual(long.sent, ['seal', 'visit']);
      assert.deepEqual(await brisk('still', NEW_YORK), []);
      return rows => { one(rows, 'late'); one(rows, 'longer'); for (const name of ['soon', 'next', 'nobody', 'still']) assert.equal(mine(rows, name).length, 0, name); };
    },
  };

  // A store that needs to ask nobody: PHP records by itself.
  const unasked = {
    async 'nobody to ask: PHP records in the page request, with scripts or without'() {
      const s = await shopper({javaScriptEnabled: false});
      await s.page.goto(`/shop/?gclid=${id('php')}`);
      const cookies = await s.cookies();
      const other = await shopper();
      await Promise.all([other.page.goto(`${PAGE}?gclid=${id('twice')}`), visits(other.page)]);
      const cart = await shopper();
      await cart.page.goto(`/?add-to-cart=${product}&gclid=${id('phpcart')}`);
      assert.equal(cart.page.url(), `${base}/cart/`);
      return rows => {
        assert.deepEqual([one(rows, 'php').seen_by, one(rows, 'php').visitor], ['page', cookies.prosper202_visitor.value]);
        assert.equal(one(rows, 'twice').seen_by, 'page', 'seen by page and script is one click');
        assert.equal(one(rows, 'phpcart').seen_by, 'page');
      };
    },
  };

  let ok = true;
  const group = async (name, mode, cases) => {
    if (only && !Object.keys(cases).some(key => key.includes(only))) return;
    settings(store, {consent: mode});
    await sleep(500);
    ok = await run(name, cases, () => touches(store, word), only) && ok;
  };
  try {
    await group('the script decides', 'auto', alone);
    for (const [name, work] of Object.entries(learning)) await group('what the store learns', 'auto', {[name]: work});
    await group('nobody to ask', 'not_needed', unasked);
  } finally {
    settings(store, {consent: 'auto'});
    php(store, "delete_option('prosper202_oa_no_banner'); delete_option('prosper202_oa_banner_in_page'); unlink(WPMU_PLUGIN_DIR . '/cap-tags.php'); @unlink(ABSPATH . 'cap-landing.html'); update_option('woocommerce_cart_redirect_after_add', 'no');");
  }
  await browser.close();
  process.exit(ok ? 0 : 1);
})().catch(error => { console.error(error); process.exit(1); });
