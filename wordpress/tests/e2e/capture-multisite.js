// Two shops of one network, whose browsers send both shops the same cookies: node capture-multisite.js STORE PORT folder|subdomain
// The store comes from tests/bed/multisite.sh.
const assert = require('node:assert/strict');
const {open, visits, touches, settings, php, sleep, run} = require('./capture-lib.js');
const [store, port, kind] = process.argv.slice(2);
const first = kind === 'subdomain' ? `http://shop.localhost:${port}` : `http://localhost:${port}`;
const second = kind === 'subdomain' ? `http://second.shop.localhost:${port}` : `${first}/second`;
const word = `net${Date.now().toString(36)}`;
const id = name => `${word}_${name}`;
const PAGE = '/product/blue-mug/';

(async () => {
  const {browser, shopper} = await open(port);
  const steps = require('./orders-steps.js')(store, port, second);
  const names = async s => Object.keys(await s.cookies()).sort();
  const at = (shop, name) => touches([store, shop], id(name)).length;
  const both = values => [first, second].forEach(shop => settings([store, shop], values));

  const nobodyAsks = {
    async 'each shop keeps its own visitor, credits its own order and forgets for itself'() {
      const s = await shopper();
      for (const shop of [first, second]) {
        await Promise.all([s.page.goto(`${shop}${PAGE}?gclid=${id(shop === first ? 'one' : 'two')}`), visits(s.page)]);
        await sleep(300);
      }
      const cookies = await s.cookies();
      assert.deepEqual(Object.keys(cookies).sort(), ['prosper202_known_1', 'prosper202_known_2', 'prosper202_mark_1', 'prosper202_mark_2', 'prosper202_visitor_1', 'prosper202_visitor_2']);
      if (kind === 'subdomain') assert.equal(cookies.prosper202_visitor_1.domain, '.shop.localhost', 'the browser does send both shops both');
      assert.notEqual(cookies.prosper202_visitor_1.value, cookies.prosper202_visitor_2.value);
      assert.deepEqual([at(first, 'one'), at(first, 'two'), at(second, 'one'), at(second, 'two')], [1, 0, 0, 1]);

      const product = Number(php([store, second], "echo get_page_by_path('blue-mug', OBJECT, 'product')->ID;").trim());
      await steps.fill(s.page, 'classic', steps.mail('net'), product);
      const order = await steps.pay(s.page, 'classic', 'cod');
      const out = php([store, second], `$r = Prosper202\\OrderAttribution\\OrderRows::get(${order}); echo 'J' . json_encode([$r['evidence'], Prosper202\\OrderAttribution\\Touches::get((int) $r['ad_touch_id'])['click_id'] ?? null]);`);
      assert.deepEqual(JSON.parse(out.slice(out.indexOf('J') + 1)), ['browser', id('two')]);

      await s.page.goto(first + PAGE);
      await s.page.evaluate(() => { window.prosper202_consent = 'no'; });
      await Promise.all([s.page.waitForResponse(/prosper202_forget/), s.page.mouse.click(5, 5)]);
      assert.deepEqual(await names(s), ['prosper202_known_2', 'prosper202_mark_2', 'prosper202_visitor_2']);
      assert.deepEqual([at(first, 'one'), at(second, 'two')], [0, 1]);
      assert.deepEqual(s.errors, []);
    },
  };

  const asked = {
    async 'a yes to one shop is no yes to the other'() {
      const s = await shopper();
      await s.page.goto(`${first}${PAGE}?gclid=${id('yes')}`);
      await Promise.all([visits(s.page), s.page.evaluate(() => { window.prosper202_consent = 'yes'; })]);
      assert.equal((await s.cookies()).prosper202_known_1.value, 'yes');
      await s.page.goto(`${second}${PAGE}?gclid=${id('unasked')}`);
      await sleep(2500);
      assert.deepEqual([await names(s), at(second, 'unasked')], [['prosper202_known_1', 'prosper202_mark_1', 'prosper202_visitor_1'], 0]);
      await Promise.all([visits(s.page), s.page.evaluate(() => { window.prosper202_consent = 'yes'; })]);
      assert.equal(at(second, 'unasked'), 1);
      assert.deepEqual(s.errors, []);
    },
  };

  both({consent: 'auto', respect_gpc: false});
  let ok = await run(`${kind}, nobody asks`, nobodyAsks, () => []);
  both({consent: 'always_ask'});
  ok = await run(`${kind}, asked first`, asked, () => []) && ok;
  both({consent: 'auto'});
  await browser.close();
  process.exit(ok ? 0 : 1);
})().catch(error => { console.error(error); process.exit(1); });
