// PixelYourSite and Pixel Manager behave the same with this plugin on and off: node capture-rivals.js STORE PORT
// The store needs both, each with a pixel set up. Every other host is answered here, and nothing reaches it.
const assert = require('node:assert/strict');
const {open, bed, php, sleep, touches, settings} = require('./capture-lib.js');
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
  settings(store, {consent: 'auto', respect_gpc: false});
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

    // Pixel Manager grants itself everything at every start, which is no visitor's yes.
    settings(store, {consent: 'always_ask'});
    await sleep(2200);
    const s = await shop.shopper();
    const unasked = `Riv_unasked${Date.now()}`;
    await s.context.route(url => url.hostname !== 'localhost', route => route.fulfill({status: 200, contentType: 'text/javascript', body: ''}));
    await s.page.goto(`/product/blue-mug/?gclid=${unasked}`);
    await s.page.waitForFunction(() => (window.dataLayer || []).some(entry => entry[0] === 'consent' && entry[1] === 'update' && entry[2].ad_storage === 'granted'), null, {timeout: 20000});
    await sleep(3000);
    assert.deepEqual([await s.cookies(), touches(store, unasked).length], [{}, 0], '"Always wait for a yes" waits for one');
    console.log('capture-rivals: with "Always wait for a yes" nothing is kept, although Pixel Manager grants itself everything');
  } finally {
    bed('wp', store, '--', 'plugin', 'activate', plugin);
    settings(store, {consent: 'auto'});
    await shop.browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
