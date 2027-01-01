// Recording on a store without a page cache or banner plugin, and what happens when a tag adds a banner:
// node capture-plain.js STORE PORT [part of a case's name]
const assert = require('node:assert/strict');
const {open, visits, touches, settings, php, sleep, run, AGENT} = require('./capture-lib.js');
const [store, port, only] = process.argv.slice(2);
const steps = require('./orders-steps.js')(store, port);
const word = `pln${Date.now().toString(36)}`;
const id = name => `${word}_${name}`;
const PAGE = '/product/blue-mug/';
const SEEN = 'prosper202_oa_banner_seen';

// A banner as Google Tag Manager adds one: some time after the page, speaking only Google's consent mode.
const BANNER = `<?php
add_action('wp_head', static function () {
    $b = get_option('cap_banner');
    if (!$b) { return; }
    if (!empty($b['gtm'])) { echo '<script async src="/wp-includes/js/wp-embed.min.js?gtm.js"></script>'; }
    if (!isset($b['after'])) { return; }
    echo '<script>window.dataLayer = window.dataLayer || []; setTimeout(function () {
      var tell = function () { window.dataLayer.push(arguments); };
      var choice = (/cap_choice=(\\\\w+)/.exec(document.cookie) || [])[1];
      tell("consent", "default", {ad_storage: "denied"});
      if (choice) { tell("consent", "update", {ad_storage: choice}); return; }
      tell("consent", "update", {ad_storage: "denied"});
      var add = function () {
        document.body.insertAdjacentHTML("beforeend", "<div id=banner style=\\"position:fixed;bottom:0;right:0;z-index:99999;background:#fff\\"><button id=yes>Yes</button> <button id=no>No</button></div>");
        [["yes", "granted"], ["no", "denied"]].forEach(function (pair) { document.getElementById(pair[0]).addEventListener("click", function () {
          document.cookie = "cap_choice=" + pair[1] + "; path=/"; document.getElementById("banner").remove(); tell("consent", "update", {ad_storage: pair[1]});
        }); });
      };
      if (document.body) { add(); } else { document.addEventListener("DOMContentLoaded", add); }
    }, ' . (int) $b['after'] . ');</script>';
}, 0);
`;

(async () => {
  php(store, `file_put_contents(WPMU_PLUGIN_DIR . '/cap-banner.php', base64_decode('${Buffer.from(BANNER).toString('base64')}'));`);
  settings(store, {consent: 'auto', respect_gpc: false});
  const product = Number(php(store, "echo get_page_by_path('blue-mug', OBJECT, 'product')->ID;").trim());
  const {browser, base, shopper} = await open(port, {args: ['--host-resolver-rules=MAP www.localhost 127.0.0.1']});
  const mine = (rows, name) => rows.filter(row => row.click_id === id(name) || row.campaign === id(name));
  const one = (rows, name) => { const found = mine(rows, name); assert.equal(found.length, 1, `${found.length} rows for ${name}`); return found[0]; };
  const set = (values) => php(store, `foreach (json_decode('${JSON.stringify(values)}', true) as $name => $value) { null === $value ? delete_option($name) : update_option($name, $value); }`);
  const seen = () => { const out = php(store, `echo 'J' . json_encode(get_option('${SEEN}'));`); return JSON.parse(out.slice(out.indexOf('J') + 1)); };
  /** Everything this plugin's script sent, in order. */
  const sent = s => { const list = []; s.context.on('request', r => { if (/wc-ajax=prosper202/.test(r.url())) list.push(/forget/.test(r.url()) ? 'forget' : /^prosper202_banner=(.*)/.exec(r.postData() || '') ? decodeURIComponent(r.postData().slice(18)) : 'visit'); }); return list; };
  const follow = (page, address) => Promise.all([page.waitForURL(url => url.pathname === address), page.evaluate(a => document.querySelector(`a[href$="${a}"]`).click(), address)]);

  /** A shopper whose clock can be moved on: a banner is given ten seconds, which nobody here has to sit through. */
  const patient = async options => {
    const s = await shopper(options);
    await s.context.clock.install();
    return Object.assign(s, {later: async () => { await s.page.waitForLoadState('load'); await sleep(700); for (let i = 0; i < 11; i++) await s.page.clock.runFor(1000); await sleep(500); }});
  };

  const quiet = {
    async 'scripts blocked: PHP records it in the page request'() {
      const s = await shopper({javaScriptEnabled: false});
      await s.page.goto(`/shop/?gclid=${id('noscript')}`);
      const cookies = await s.cookies();
      return rows => assert.deepEqual([one(rows, 'noscript').seen_by, one(rows, 'noscript').visitor], ['page', cookies.prosper202_visitor.value]);
    },

    async 'seen by page and script is one click'() {
      const s = await shopper();
      await Promise.all([s.page.goto(`${PAGE}?gclid=${id('twice')}`), visits(s.page)]);
      const cookies = await s.cookies();
      return rows => assert.deepEqual([one(rows, 'twice').seen_by, one(rows, 'twice').visitor], ['page', cookies.prosper202_visitor.value]);
    },

    async 'an ad that puts a product in the cart and goes there'() {
      const s = await shopper();
      await s.page.goto(`/?add-to-cart=${product}&gclid=${id('cart')}`);
      assert.equal(new URL(s.page.url()).pathname, '/cart/');
      return rows => assert.equal(one(rows, 'cart').seen_by, 'page');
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
      const old = `/spring-sale/?utm_source=facebook&utm_medium=paid_social&utm_campaign=${id('oldtab')}`;
      await Promise.all([s.page.goto(old), visits(s.page)]);
      const visitor = (await s.cookies()).prosper202_visitor.value;
      // Two hours go by.
      php(store, `global $wpdb; $t = $wpdb->prefix . 'prosper202_touches'; $r = $wpdb->get_row("SELECT * FROM $t WHERE campaign = '${id('oldtab')}'", ARRAY_A); $wpdb->delete($t, ['touch_id' => $r['touch_id']]); Prosper202\\OrderAttribution\\Touches::store($r['visitor'], $r, time() - 7200);`);
      const tab = await s.context.newPage();
      await Promise.all([tab.goto(`/spring-sale/?utm_source=tiktok&utm_medium=paid_social&utm_campaign=${id('newtab')}`), visits(tab)]);
      await s.page.reload();
      await sleep(1500);
      return rows => {
        assert.deepEqual(rows.filter(row => row.visitor === visitor).map(row => row.campaign), [id('oldtab'), id('newtab')], 'the newer ad is still the last');
      };
    },
  };

  const alone = {
    async 'the first ad visitor of a store whose banner a tag adds late is not recorded before the answer'() {
      set({[SEEN]: [], cap_banner: {gtm: true, after: 3500}});
      const s = await shopper();
      const list = sent(s);
      await s.page.goto(`${PAGE}?gclid=${id('first')}`);
      await s.page.waitForSelector('#yes', {timeout: 15000});
      await sleep(1500);
      assert.deepEqual([list, await s.cookies(), touches(store, id('first')).length], [['Google consent mode'], {}, 0]);
      assert.equal(seen().banner, 'Google consent mode');
      await follow(s.page, '/shop/');
      await s.page.waitForSelector('#yes', {timeout: 15000});
      await Promise.all([visits(s.page), s.page.click('#yes')]);
      assert.equal((await s.cookies()).prosper202_known.value, 'yes');
      assert.equal(one(touches(store, id('first')), 'first').landing_path, PAGE);
      // Now PHP knows of the banner, and of this browser's yes.
      const next = await shopper({javaScriptEnabled: false});
      await next.page.goto(`/shop/?gclid=${id('second')}`);
      assert.deepEqual(await next.cookies(), {}, 'PHP waits for the next visitor too');
      await s.page.goto(`/shop/?gclid=${id('again')}`);
      assert.equal(one(touches(store, id('again')), 'again').seen_by, 'page', 'and not for one who said yes');
      assert.deepEqual(s.errors, []);
    },

    async 'before any browser has looked only the script records, and its look is told once'() {
      set({[SEEN]: [], cap_banner: null});
      const blind = await shopper({javaScriptEnabled: false});
      await blind.page.goto(`/shop/?gclid=${id('blind')}`);
      assert.deepEqual(await blind.cookies(), {});
      const s = await patient();
      const list = sent(s);
      await s.page.goto(`${PAGE}?gclid=${id('look')}`);
      await sleep(1500);
      assert.deepEqual(list, [], 'a banner may still come');
      await follow(s.page, '/shop/');
      await Promise.all([visits(s.page), s.later()]);
      await sleep(1500);
      assert.deepEqual([...list].sort(), ['none', 'visit']);
      assert.equal(one(touches(store, id('look')), 'look').landing_path, PAGE);
      assert.ok(seen().none > Date.now() / 1000 - 60);
      const other = await patient();
      const more = sent(other);
      await other.page.goto('/shop/');
      await other.later();
      assert.deepEqual([more, await other.cookies()], [[], {}], 'nobody else is asked');
      await blind.page.goto(`/shop/?gclid=${id('blind2')}`);
      assert.equal(one(touches(store, id('blind2')), 'blind2').seen_by, 'page');
    },

    async 'a visitor from no ad looks too, and keeps nothing'() {
      set({[SEEN]: []});
      const s = await patient();
      const list = sent(s);
      await s.page.goto('/shop/');
      await s.later();
      assert.deepEqual([list, await s.cookies()], [['none'], {}]);
    },

    async 'a signed-in owner who looks says only what banner is there'() {
      set({[SEEN]: [], cap_banner: null});
      const s = await patient();
      const list = sent(s);
      await s.page.goto('/wp-login.php');
      await s.page.fill('#user_login', 'admin');
      await s.page.fill('#user_pass', 'admin');
      await Promise.all([s.page.waitForURL(/wp-admin/), s.page.click('#wp-submit')]);
      await s.page.goto(`/shop/?gclid=${id('owner')}`);
      await s.later();
      assert.deepEqual([list, await s.cookies()], [[], {}]);
      set({cap_banner: {after: 500}});
      await s.page.goto('/shop/');
      await sleep(2000);
      assert.deepEqual([list, await s.cookies(), seen().banner], [['Google consent mode'], {}, 'Google consent mode']);
      assert.equal(touches(store, id('owner')).length, 0);
    },

    async 'a forged banner report delays the script and costs no order its ad'() {
      set({[SEEN]: {none: Math.floor(Date.now() / 1000)}, cap_banner: null});
      await fetch(`${base}/?wc-ajax=prosper202_visit`, {method: 'POST', body: 'prosper202_banner=OneTrust', headers: {'user-agent': AGENT, 'content-type': 'application/x-www-form-urlencoded', connection: 'close'}});
      assert.equal(seen().banner, 'OneTrust');
      const s = await patient();
      await s.page.goto(`${PAGE}?gclid=${id('forged')}`);
      await sleep(1000);
      assert.deepEqual(await s.cookies(), {});
      await follow(s.page, '/shop/');
      await Promise.all([visits(s.page), s.later()]);
      assert.equal(one(touches(store, id('forged')), 'forged').landing_path, PAGE);
      await steps.fill(s.page, 'classic', steps.mail('forged'), product);
      const order = await steps.pay(s.page, 'classic', 'cod');
      const out = php(store, `$r = Prosper202\\OrderAttribution\\OrderRows::get(${order}); echo 'J' . json_encode([$r['evidence'], Prosper202\\OrderAttribution\\Touches::get((int) $r['ad_touch_id'])['click_id'] ?? null]);`);
      assert.deepEqual(JSON.parse(out.slice(out.indexOf('J') + 1)), ['browser', id('forged')]);
    },

    async 'recorded while nobody asked, then a banner comes: a new click waits, and a press on No forgets everything'() {
      for (const press of ['#no', '#yes', null]) {
        set({[SEEN]: {none: Math.floor(Date.now() / 1000)}, cap_banner: null});
        const key = `${press ? press.slice(1) : 'other'}`;
        const s = await shopper();
        await Promise.all([s.page.goto(`${PAGE}?gclid=${id(`before${key}`)}`), visits(s.page)]);
        assert.equal((await s.cookies()).prosper202_known.value, 'set');
        set({[SEEN]: {banner: 'Google consent mode', at: Math.floor(Date.now() / 1000)}, cap_banner: {after: 300}});
        const list = sent(s);
        await s.page.goto(`${PAGE}?gclid=${id(`after${key}`)}`);
        await s.page.waitForSelector('#no');
        await sleep(1200);
        assert.equal(touches(store, id(`after${key}`)).length, 0, 'a banner that says "denied" before anybody answered is waiting');
        assert.equal(touches(store, id(`before${key}`)).length, 1);
        if (press === '#no') {
          await Promise.all([s.page.waitForResponse(/prosper202_forget/), s.page.click('#no')]);
          assert.deepEqual([list, await s.cookies()], [['forget'], {}]);
          assert.equal(touches(store, id(`before${key}`)).length, 0);
          await follow(s.page, '/shop/');
          assert.ok(!s.page.url().includes('#'), 'the click held is dropped');
        } else if (press === '#yes') {
          await Promise.all([visits(s.page), s.page.click('#yes')]);
          assert.equal((await s.cookies()).prosper202_known.value, 'yes');
          assert.equal(touches(store, id(`after${key}`)).length, 1);
        } else {
          await s.page.mouse.click(400, 5);
          await sleep(2000);
          assert.deepEqual([list, (await s.cookies()).prosper202_known.value], [[], 'set'], 'a press on something else is no answer');
          set({cap_banner: {after: 2500}});
          await s.page.goto('/shop/');
          await s.page.mouse.click(400, 5);
          await s.page.waitForSelector('#no');
          await s.page.mouse.click(400, 5);
          await sleep(2000);
          assert.deepEqual([list, (await s.cookies()).prosper202_known.value], [[], 'set'], 'nor is one before the banner has started');
        }
        assert.deepEqual(s.errors, []);
      }
    },

    async 'an ad that redirects to the cart while the banner waits'() {
      set({[SEEN]: {banner: 'Google consent mode', at: Math.floor(Date.now() / 1000)}, cap_banner: {after: 300}});
      const s = await shopper();
      await s.page.goto(`/?add-to-cart=${product}&gclid=${id('waitcart')}`, {referer: 'https://www.google.com/'});
      assert.equal(s.page.url(), `${base}/cart/`, 'the click came along and is out of the address');
      await s.page.waitForSelector('#yes');
      assert.deepEqual(await s.cookies(), {});
      await Promise.all([visits(s.page), s.page.click('#yes')]);
      const row = one(touches(store, id('waitcart')), 'waitcart');
      assert.deepEqual([row.landing_path, row.referrer_host, row.seen_by], ['/', 'www.google.com', 'script']);
    },
  };

  const group = async (name, cases) => {
    if (only && !Object.keys(cases).some(key => key.includes(only))) return true;
    return run(name, cases, () => touches(store, word), only);
  };
  let ok = true;
  try {
    set({woocommerce_cart_redirect_after_add: 'yes'});
    ok = await group('no banner', quiet) && ok;
    for (const [name, work] of Object.entries(alone)) ok = await group('one at a time', {[name]: work}) && ok;
  } finally {
    set({woocommerce_cart_redirect_after_add: 'no', cap_banner: null, [SEEN]: {none: Math.floor(Date.now() / 1000)}});
    php(store, "unlink(WPMU_PLUGIN_DIR . '/cap-banner.php');");
  }
  await browser.close();
  process.exit(ok ? 0 : 1);
})().catch(error => { console.error(error); process.exit(1); });
