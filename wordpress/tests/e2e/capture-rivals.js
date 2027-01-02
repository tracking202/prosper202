// PixelYourSite and Pixel Manager behave the same with this plugin on and off: node capture-rivals.js STORE PORT
// The store needs both, each with a pixel set up. Every other host is answered here, and nothing reaches it.
const assert = require('node:assert/strict');
const {AGENT, open, bed, php, sleep, touches, settings} = require('./capture-lib.js');
const [store, port] = process.argv.slice(2);

/** One shopper: an ad landing, a tagged second visit, a product, the cart. Returns what the others' plugins did. */
async function journey({shopper}) {
  const s = await shopper();
  const requests = [];
  await s.context.route(url => url.hostname !== 'localhost', route => route.fulfill({status: 200, contentType: 'text/javascript', body: ''}));
  s.context.on('request', request => {
    const url = new URL(request.url());
    // The store's own pictures and styles load in whatever order the page is drawn.
    if (/prosper202/.test(url.href) || url.hostname === 'localhost' && ['image', 'font', 'stylesheet'].includes(request.resourceType())) return;
    const names = [...url.searchParams.keys()].sort().join();
    const posted = request.method() === 'POST' ? (request.postData() || '').replace(/-*WebKitFormBoundary\w+/g, '').replace(/"eventID":"[^"]*"/g, '"eventID":""').replace(/[^&=,":{}a-z_]+/gi, '').slice(0, 400) : '';
    requests.push(`${request.method()} ${url.hostname}${url.pathname} ${names} ${posted}`);
  });
  const layer = [];
  const pagesWithOurs = [];
  const readLayer = async () => layer.push(...await s.page.evaluate(() => (window.dataLayer || []).map(entry => JSON.stringify(entry).replace(/\d+/g, '0').slice(0, 300))));
  for (const [address, referer] of [['/product/blue-mug/?gclid=Riv_1&fbclid=IwRiv&utm_source=google&utm_medium=cpc&utm_campaign=Spring', 'https://www.google.com/'], ['/shop/?utm_source=news&utm_medium=email'], ['/product/tea-tin/']]) {
    await s.page.goto(address, {referer, waitUntil: 'load'});
    await sleep(1500);
    await readLayer();
    pagesWithOurs.push('prosper202_visitor' in await s.cookies());
  }
  await s.page.locator('.single_add_to_cart_button').click();
  await sleep(1500);
  await readLayer();
  const others = await s.page.evaluate(() => ({
    queues: [typeof window.fbq, typeof window.gtag, typeof window.pysOptions, typeof window.wpmDataLayer],
    woo: document.querySelectorAll('input[name^="wc_order_attribution_"]').length,
  }));
  // Values that carry a time, a random number or a session are compared by form only.
  const form = value => decodeURIComponent(value).replace(/[0-9a-f]{16,}/gi, 'H').replace(/\d+/g, '0');
  const cookies = Object.fromEntries((await s.context.cookies()).filter(c => !/^(prosper202_|wp_woocommerce_session)/.test(c.name)).map(c => [c.name, `${form(c.value)}|${c.path}|${c.httpOnly}|${Math.round((c.expires - Date.now() / 1000) / 3600)}`]));
  const local = await s.page.evaluate(() => Object.keys(localStorage).concat(Object.keys(sessionStorage)).filter(key => !/prosper202/.test(key)).sort());
  return [{requests: requests.sort(), cookies, local, layer, ...others, errors: s.errors}, pagesWithOurs];
}

(async () => {
  const shop = await open(port);
  const pixelManager = (explicit, regions) => php(store, `$o = get_option('wgact_plugin_options'); $o['shop']['cookie_consent_mgmt']['explicit_consent'] = ${explicit}; $o['google']['consent_mode']['regions'] = ${regions ? "array('EU')" : 'array()'}; update_option('wgact_plugin_options', $o);`);
  settings(store, {consent: 'auto', respect_gpc: false});
  pixelManager(false, false);
  const plugin = 'prosper202-order-attribution';
  try {
    bed('wp', store, '--', 'plugin', 'deactivate', plugin);
    await journey(shop); // A new store's first visitor makes Pixel Manager ask for one file more.
    const [without] = await journey(shop);
    bed('wp', store, '--', 'plugin', 'activate', plugin);
    await sleep(2200);
    const before = touches(store, 'Riv_1').length;
    const [withOurs, pages] = await journey(shop);
    assert.deepEqual(pages, [true, true, true], 'recorded on the landing page: neither of them is taken for a banner or a tag manager');
    assert.equal(touches(store, 'Riv_1').length, before + 1, 'ours recorded the click');
    assert.ok(Object.keys(without.cookies).some(name => /^(pys|_pmw)/i.test(name)), `the others' plugins are at work: ${Object.keys(without.cookies)}`);
    assert.ok(without.requests.some(line => /facebook|google/.test(line)), 'and ask their platforms');
    assert.ok(without.requests.some(line => /pmw_get_cart_items/.test(line)), 'Pixel Manager is at work');
    for (const part of Object.keys(without)) assert.deepEqual(withOurs[part], without[part], part);
    console.log(`capture-rivals: the same ${without.requests.length} requests, ${Object.keys(without.cookies).length} cookies (${Object.keys(without.cookies).join(', ')}) and ${without.layer.length} dataLayer entries with ours on and off`);

    // PixelYourSite opens its session for the store's requests, which ours would otherwise be the first of behind a page cache.
    const given = async (method, address, body) => (await fetch(`${shop.base}${address}`, {method, body, headers: {'user-agent': AGENT, 'content-type': 'application/x-www-form-urlencoded'}})).headers.getSetCookie().map(one => one.split('=')[0]);
    assert.ok((await given('GET', '/shop/')).includes('PHPSESSID'), 'PixelYourSite uses a session');
    const first = await given('POST', '/?wc-ajax=prosper202_visit', `gclid=Riv_first${Date.now()}&prosper202_at=${Math.floor(Date.now() / 1000)}&prosper202_path=/&prosper202_tab=${'a'.repeat(32)}`);
    assert.deepEqual([first.includes('prosper202_visitor'), first.includes('PHPSESSID')], [true, false], `ours opens none: ${first}`);
    console.log('capture-rivals: our requests open no session for PixelYourSite');

    // Pixel Manager grants itself everything at every start, in all countries or in those it is set to. That is no visitor's yes.
    const layerOf = page => page.evaluate(() => (window.dataLayer || []).filter(entry => entry[0] === 'consent').map(entry => `${entry[1]} ${entry[2].ad_storage}${entry[2].region ? ' for regions' : ''}`));
    const arrive = async (s, word) => {
      await s.page.goto(`/product/blue-mug/?gclid=${word}`, {waitUntil: 'load'});
      await s.page.waitForFunction(() => window.pmw && window.pmw.consent && window.pmw.consent.api && (window.dataLayer || []).some(entry => entry[0] === 'consent' && entry[2].ad_storage), null, {timeout: 20000});
      await sleep(3000);
      return layerOf(s.page);
    };
    const kept = async s => Object.fromEntries(Object.entries(await s.cookies()).filter(([name]) => /known|visitor/.test(name)).map(([name, one]) => [name, name === 'prosper202_known' ? one.value : 'a number']));
    const visitor = async (zone) => {
      const s = await shop.shopper({timezoneId: zone});
      await s.context.route(url => url.hostname !== 'localhost', route => route.fulfill({status: 200, contentType: 'text/javascript', body: ''}));
      return s;
    };
    // [explicit consent, regions named, zone, what it says at the start]
    for (const [explicit, regions, zone, says] of [
      [false, false, 'America/Los_Angeles', ['default granted', 'update granted']],
      [false, true, 'America/Los_Angeles', ['default granted for regions', 'update granted']],
      [false, true, 'Europe/Berlin', ['default granted for regions', 'update granted']],
      [true, false, 'America/Los_Angeles', ['default denied']],
      [true, true, 'Europe/Berlin', ['default denied for regions']],
    ]) {
      const what = `explicit consent ${explicit}, regions ${regions}, ${zone}`;
      const word = `Riv_${Date.now()}`;
      pixelManager(explicit, regions);
      settings(store, {consent: 'always_ask'});
      await sleep(2200);
      const s = await visitor(zone);
      assert.deepEqual(await arrive(s, `${word}a`), says, what);
      assert.deepEqual([await s.cookies(), touches(store, `${word}a`).length], [{}, 0], `"Always wait for a yes" waits for one: ${what}`);
      // The store's own banner, which tells Pixel Manager as its documentation says.
      await s.page.evaluate(() => { const own = document.createElement('button'); own.id = 'own'; own.style = 'position:fixed;top:0;left:0;z-index:99999'; own.textContent = 'Yes'; own.onclick = () => window.pmw.consent.api.acceptAll(); document.body.appendChild(own); });
      await s.page.click('#own');
      await sleep(3000);
      assert.deepEqual([(await kept(s)).prosper202_known, touches(store, `${word}a`).length], ['yes', 1], `and takes it: ${what}`);
      // The same person in a browser that lost our cookies: the banner's own memory is all there is.
      await s.context.clearCookies({name: /^prosper202_/});
      const again = await arrive(s, `${word}b`);
      assert.deepEqual([(await kept(s)).prosper202_known, touches(store, `${word}b`).length], explicit ? ['yes', 1] : [undefined, 0], `an earlier yes, told as ${again}: ${what}`);

      settings(store, {consent: 'auto'});
      await sleep(2200);
      const other = await visitor(zone);
      await arrive(other, `${word}c`);
      assert.deepEqual([(await kept(other)).prosper202_known, touches(store, `${word}c`).length], explicit ? [undefined, 0] : ['set', 1], `and by itself: ${what}`);
      await s.context.close();
      await other.context.close();
    }
    console.log('capture-rivals: what Pixel Manager grants itself is never a yes, with regions named and without, in California and in Berlin; a press is one');
  } finally {
    bed('wp', store, '--', 'plugin', 'activate', plugin);
    pixelManager(false, false);
    settings(store, {consent: 'auto'});
    await shop.browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
