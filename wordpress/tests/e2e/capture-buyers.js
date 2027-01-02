// Who buys on one device without an ad, comes by one there later, and then buys on another device:
// node capture-buyers.js STORE PORT [part of a case's name]
// On a store with a page cache the cases with a banner are left out: a cached page has no tags for one visitor alone.
const assert = require('node:assert/strict');
const {BROWSER, open, visits, touches, settings, addTags, php, sleep, run} = require('./capture-lib.js');
const [store, port, only] = process.argv.slice(2);
const steps = require('./orders-steps.js')(store, port);
const word = `buy${Date.now().toString(36)}`;
const id = name => `${word}_${name}`;
const mail = name => `${name}.${word}@example.test`;
const PAGE = '/product/blue-mug/';
const P202 = 'Prosper202\\OrderAttribution';
/** The value of a PHP list. */
const ask = code => { const out = php(store, `global $wpdb; echo 'J' . json_encode(${code});`); return JSON.parse(out.slice(out.lastIndexOf('J[') + 1)); };
/** How an order was matched, its click, and the browser that placed it. */
const order = number => ask(`(static function () { $r = ${P202}\\OrderRows::get(${number}); return [$r['evidence'], ${P202}\\Touches::get((int) $r['ad_touch_id'])['click_id'] ?? '', $r['visitor']]; })()`);
const browsersOf = email => ask(`${P202}\\Identities::visitors('email', ${P202}\\Identities::hash('email', '${email}'))`);

(async () => {
  addTags(store);
  settings(store, {consent: 'auto', respect_gpc: false});
  const [product, block, cached] = ask(`[get_page_by_path('blue-mug', OBJECT, 'product')->ID, has_block('woocommerce/checkout', wc_get_page_id('checkout')), ${P202}\\Capture\\PageCache::isActive()]`);
  await sleep(2200);
  const {browser, base, shopper: person} = await open(port);
  const kinds = block ? ['classic', 'block'] : ['classic'];
  const shopper = async (tags = {}) => {
    const s = await person();
    s.sent = [];
    s.context.on('request', r => { const what = /wc-ajax=prosper202_(\w+)/.exec(r.url()); if (what) s.sent.push(what[1]); });
    await has(s, tags);
    return s;
  };
  const has = (s, tags) => s.context.addCookies(Object.entries(tags).map(([name, value]) => ({name: `cap_${name}`, value: String(value), url: base})));
  const note = async s => ((await s.cookies()).prosper202_click || {value: null}).value;
  const noted = s => s.page.waitForFunction(() => document.cookie.includes('prosper202_click=prosper202_consent='), null, {timeout: 20000});
  const buy = async (s, kind, email, before = async () => {}) => { await steps.fill(s.page, kind, email, product); await before(); return steps.pay(s.page, kind, 'cod'); };
  const click = (s, name) => Promise.all([s.page.goto(`${PAGE}?gclid=${id(name)}`), visits(s.page)]);

  const cases = {};
  for (const kind of kinds) {
    Object.assign(cases, {
      async [`${kind}: no ad, later an ad on that device, then an order on another`]() {
        const a = await shopper();
        const first = await buy(a, kind, mail(kind), () => noted(a));
        const {prosper202_visitor: number, prosper202_known: known, prosper202_mark: mark, ...rest} = await a.cookies();
        assert.ok(number.httpOnly && number.expires > Date.now() / 1000 + (BROWSER === 'webkit' ? 360 : 390) * 86400, 'the store itself set it');
        assert.deepEqual([known.value, mark.value, rest, a.sent], ['set', '0', {}, []], 'the note is used up, and nothing was sent for it');
        assert.deepEqual([order(first), browsersOf(mail(kind))], [['none', '', number.value], [number.value]]);
        assert.equal(ask(`[$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}prosper202_touches WHERE visitor = '${number.value}'")]`)[0], '0');

        await a.page.goto('/shop/');
        await click(a, kind);
        assert.equal((await a.cookies()).prosper202_visitor.value, number.value);
        const b = await shopper();
        const second = await buy(b, kind, mail(kind), () => noted(b));
        const other = (await b.cookies()).prosper202_visitor.value;
        assert.notEqual(other, number.value);
        assert.deepEqual([order(second), order(first).slice(0, 2)], [['email', id(kind), other], ['none', '']], 'the ad came after the first order');
        assert.deepEqual([a.errors, b.errors], [[], []]);
        return rows => assert.deepEqual(rows.filter(row => row.click_id === id(kind)).map(row => row.visitor), [number.value]);
      },

      async [`${kind}: with this script blocked the order goes through, and the browser gets no number`]() {
        const s = await shopper();
        await s.context.route(/checkout/, async route => {
          if (route.request().resourceType() !== 'document') return route.fallback();
          const answer = await route.fetch();
          return route.fulfill({response: answer, body: (await answer.text()).replace(/<script[^>]*id="prosper202-visit-js-after"[\s\S]*?<\/script>/, '')});
        });
        const number = await buy(s, kind, mail(`${kind}-off`));
        assert.deepEqual([order(number), await s.cookies()], [['none', '', ''], {}]);
      },
    });
    if (cached) continue;
    Object.assign(cases, {
      async [`${kind}: a no at the checkout, then an ad: nothing is kept`]() {
        const a = await shopper({gtm: 1, after: 300});
        const first = await buy(a, kind, mail(`${kind}-no`), () => a.page.click('#no'));
        assert.deepEqual([await a.cookies(), order(first), browsersOf(mail(`${kind}-no`))], [{}, ['none', '', ''], []]);
        await a.page.goto(`${PAGE}?gclid=${id(`${kind}no`)}`);
        await sleep(3000);
        assert.deepEqual([await a.cookies(), a.sent.filter(what => what !== 'seal' && what !== 'forget')], [{}, []]);
        const b = await shopper();
        assert.equal(order(await buy(b, kind, mail(`${kind}-no`)))[0], 'none');
        return rows => assert.equal(rows.filter(row => row.click_id === id(`${kind}no`)).length, 0);
      },

      async [`${kind}: a banner nobody answers: nothing is kept`]() {
        const a = await shopper({gtm: 1, after: 300});
        const first = await buy(a, kind, mail(`${kind}-mute`), async () => { await a.page.waitForSelector('#no'); await sleep(2500); });
        assert.deepEqual([await a.cookies(), order(first), browsersOf(mail(`${kind}-mute`))], [{}, ['none', '', ''], []]);
      },

      async [`${kind}: a yes at the checkout`]() {
        const a = await shopper({gtm: 1, after: 300});
        const first = await buy(a, kind, mail(`${kind}-yes`), async () => { await a.page.click('#yes'); await noted(a); });
        const {prosper202_visitor: number, prosper202_known: known} = await a.cookies();
        assert.deepEqual([known.value, order(first)], ['yes', ['none', '', number.value]]);
      },
    });
  }

  if (!cached) Object.assign(cases, {
    async 'a tag manager: the checkout itself gets its ten seconds, and a banner that comes then takes the note away'() {
      const s = await shopper({gtm: 1, after: 14000});
      await s.page.goto(`/?add-to-cart=${product}`);
      await s.page.goto('/classic-checkout/');
      await sleep(6000);
      assert.equal(await note(s), null, 'a banner may still come');
      await noted(s);
      await s.page.waitForSelector('#no');
      await s.page.waitForFunction(() => !document.cookie.includes('prosper202_'));
      assert.deepEqual([s.sent, s.errors], [[], []]);
    },

    async 'a tag manager, no banner, and a quick buyer: the order has its ad once one page was open ten seconds, the checkout too'() {
      const got = {};
      for (const [name, secs] of [['slow', 12], ['quick', 0]]) {
        const s = await shopper({gtm: 1});
        await s.page.goto(`${PAGE}?gclid=${id(`hurry${name}`)}`);
        await sleep(3000);
        // As a shopper goes on: by links, which take the click along.
        s.page.goto = address => Promise.all([s.page.waitForEvent('load'), s.page.evaluate(to => { document.body.insertAdjacentHTML('beforeend', `<a id="way" href="${to}">x</a>`); document.querySelector('#way').click(); }, address)]);
        const number = await buy(s, 'classic', mail(`hurry${name}`), () => sleep(secs * 1000));
        got[name] = order(number);
        assert.deepEqual(s.errors, []);
      }
      assert.deepEqual([got.slow.slice(0, 2), got.quick[1]], [['browser', id('hurryslow')], ''], JSON.stringify(got));
    },

    async 'a no after the note: nothing to tell the store'() {
      const s = await shopper();
      await s.page.goto(`/?add-to-cart=${product}`);
      await s.page.goto('/classic-checkout/');
      await noted(s);
      await s.page.evaluate(() => { window.prosper202_consent = 'no'; });
      await s.page.waitForFunction(() => !document.cookie.includes('prosper202_'));
      assert.deepEqual(s.sent, []);
    },
  });

  Object.assign(cases, {
    async 'one who looks around, or leaves the checkout again, keeps nothing'() {
      const s = await shopper();
      for (const address of ['/shop/', PAGE, `/?add-to-cart=${product}`, '/cart/']) {
        await s.page.goto(address);
        await sleep(700);
        assert.deepEqual(await s.cookies(), {}, address);
      }
      // Paying for an order that is there already places none.
      await s.page.goto(ask(`(static function () { $o = wc_create_order(['status' => 'pending']); $o->add_product(wc_get_product(${product})); $o->calculate_totals(); $o->save(); return [$o->get_checkout_payment_url()]; })()`)[0]);
      await sleep(1500);
      assert.deepEqual(await s.cookies(), {}, 'an invoice');
      await s.page.goto('/checkout/');
      await noted(s);
      assert.ok((await s.cookies()).prosper202_click.expires < Date.now() / 1000 + 3700, 'for an hour at most');
      await s.page.goto('/shop/');
      await sleep(700);
      assert.deepEqual([await s.cookies(), s.sent, s.errors], [{}, [], []]);
    },

    async 'an order that is read when its answer is out already: no number that the browser would never hear of'() {
      const s = await shopper();
      await s.page.goto(`/?add-to-cart=${product}`);
      await s.page.goto('/classic-checkout/');
      await noted(s);
      const made = await s.page.evaluate(async email => (await fetch('/?wc-ajax=bed_express', {method: 'POST', body: new URLSearchParams({email})})).json(), mail('express'));
      assert.deepEqual([order(made.id), browsersOf(mail('express'))], [['none', '', ''], []]);
    },
  });

  // PHP knows by itself that it may.
  const unasked = {};
  for (const kind of kinds) {
    unasked[`${kind}: the number comes with the order, and the script leaves no note`] = async () => {
      const a = await shopper();
      const first = await buy(a, kind, mail(`${kind}-free`), async () => { await sleep(1500); assert.deepEqual(await a.cookies(), {}); });
      const number = (await a.cookies()).prosper202_visitor.value;
      assert.deepEqual([order(first), browsersOf(mail(`${kind}-free`))], [['none', '', number], [number]]);
    };
  }

  let ok = true;
  try {
    ok = await run('the script decides', cases, () => touches(store, word), only);
    settings(store, {consent: 'not_needed'});
    await sleep(500);
    if (!only || Object.keys(unasked).some(key => key.includes(only))) ok = await run('nobody to ask', unasked, () => [], only) && ok;
  } finally {
    settings(store, {consent: 'auto'});
    php(store, "unlink(WPMU_PLUGIN_DIR . '/cap-tags.php');");
    await browser.close();
  }
  process.exitCode = ok ? 0 : 1;
})();
