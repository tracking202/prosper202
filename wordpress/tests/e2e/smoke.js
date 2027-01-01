// One real ad click and one real order over HTTP, with no browser, and the owner's screens: smoke.js STORE PORT
// Used by matrix.sh, so it is quick and needs only node 18.
const {execFileSync} = require('node:child_process');
const http = require('node:http');
const path = require('node:path');
const [store, port] = process.argv.slice(2);
const base = `http://localhost:${port}`;
const jar = new Map();
const AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36';

/** A page opened as a browser does. Node's own fetch() says it is a script, and the plugin does not count what a script opens. */
const visit = url => new Promise((resolve, reject) => {
  http.get(base + url, {agent: false, headers: {'user-agent': AGENT, 'sec-fetch-dest': 'document', 'sec-fetch-mode': 'navigate'}}, answer => {
    let text = '';
    answer.setEncoding('utf8').on('data', part => { text += part; }).on('error', reject).on('end', () => {
      for (const line of answer.headers['set-cookie'] || []) jar.set(...line.split(';')[0].split(/=(.*)/s));
      resolve({status: answer.statusCode, text});
    });
  }).on('error', reject);
});

// No connection is kept: a wp() call blocks this process for longer than Apache holds one open.
async function request(url, options = {}) {
  const headers = {connection: 'close', cookie: [...jar].map(([k, v]) => `${k}=${v}`).join('; '), 'user-agent': AGENT, ...options.headers};
  const response = await fetch(url.startsWith('http') ? url : base + url, {redirect: 'manual', ...options, headers});
  for (const line of response.headers.getSetCookie()) {
    const [pair] = line.split(';');
    const at = pair.indexOf('=');
    if (/max-age=0|expires=Thu, 01[ -]Jan[ -]1970/i.test(line)) jar.delete(pair.slice(0, at)); else jar.set(pair.slice(0, at), pair.slice(at + 1));
  }
  return response;
}
const wp = (...args) => execFileSync(path.join(__dirname, '../bed/store.sh'), ['wp', store, '--', ...args], {encoding: 'utf8'});
const fail = message => { console.error(message); process.exit(1); };

(async () => {
  const gclid = `Smoke_${Date.now()}-aB`;
  const ad = `gclid=${gclid}&utm_source=google&utm_medium=cpc&utm_campaign=123456`;
  const landing = await visit(`/product/tea-tin/?${ad}`);
  if (landing.status !== 200) fail(`landing page answered ${landing.status}`);
  if (!landing.text.includes('prosper202-visit-js-after')) fail('the landing page does not carry our script');
  // What that script sends from a page with no cookie banner in it.
  const now = Math.floor(Date.now() / 1000);
  const report = await request('/?wc-ajax=prosper202_visit', {method: 'POST', headers: {'content-type': 'application/x-www-form-urlencoded'}, body: `prosper202_at=${now}&prosper202_path=%2Fproduct%2Ftea-tin%2F&prosper202_ref=&${ad}&prosper202_consent=&prosper202_now=${now}`});
  if (!report.ok || !jar.has('prosper202_visitor')) fail(`the ad click set no visitor cookie: ${report.status} ${await report.text()}`);

  const product = landing.text.match(/name="add-to-cart" value="(\d+)"/);
  if (!product) fail('no add-to-cart button on the product page');
  const cart = await request('/?wc-ajax=add_to_cart', {method: 'POST', body: new URLSearchParams({product_id: product[1], quantity: '1'})});
  if (!cart.ok) fail(`add to cart answered ${cart.status}`);

  const page = await (await request('/classic-checkout/')).text();
  const nonce = page.match(/name="woocommerce-process-checkout-nonce" value="([^"]+)"/);
  if (!nonce) fail('no checkout form');
  const buyer = {billing_first_name: 'Ada', billing_last_name: 'Smoke', billing_country: 'US', billing_address_1: '1 Main St', billing_city: 'Fresno', billing_state: 'CA', billing_postcode: '93650', billing_phone: '5555550100', billing_email: `ada.${Date.now()}@example.test`};
  const placed = await request('/?wc-ajax=checkout', {method: 'POST', body: new URLSearchParams({...buyer, payment_method: 'cod', 'woocommerce-process-checkout-nonce': nonce[1], _wp_http_referer: '/classic-checkout/', shipping_method: ''})});
  const answer = await placed.json();
  if (answer.result !== 'success') fail(`checkout refused: ${JSON.stringify(answer).slice(0, 300)}`);

  wp('prosper202', 'export', 'answers', '--file=/tmp/smoke-answers.csv');
  const csv = execFileSync('docker', ['exec', `p202bed-${store}`, 'cat', '/tmp/smoke-answers.csv'], {encoding: 'utf8'});
  const row = csv.split('\n').find(line => line.startsWith(`${answer.order_id},`));
  if (!row) fail(`order ${answer.order_id} is not in the answers export`);
  if (!row.includes(gclid) || !row.includes('123456')) fail(`order ${answer.order_id} has the wrong ad: ${row}`);

  // The owner's screens. The order's row is taken away first: opening a screen must put it back, with or without cron.
  wp('eval', `global $wpdb; $wpdb->delete($wpdb->prefix . 'prosper202_orders', array('order_id' => ${answer.order_id})); delete_option('prosper202_oa_background');`);
  jar.clear();
  await request('/wp-login.php');
  const signedIn = await request('/wp-login.php', {method: 'POST', body: new URLSearchParams({log: 'admin', pwd: 'admin', testcookie: '1'})});
  if (signedIn.status !== 302) fail(`signing in answered ${signedIn.status}`);
  const screen = async (url, ...texts) => {
    const response = await request(url);
    const html = await response.text();
    if (response.status !== 200 || !html.includes('</html>')) fail(`${url} answered ${response.status}, ${html.length} bytes`);
    for (const text of texts) if (!html.includes(text)) fail(`${url} does not say ${text}`);
    return html;
  };
  const tabs = [...(await screen('/wp-admin/admin.php?page=prosper202')).matchAll(/class="nav-tab[^"]*" href="([^"]+)"/g)].map(found => found[1].replaceAll('&#038;', '&'));
  if (tabs.length < 4) fail(`${tabs.length} tabs on our screen`);
  for (const tab of tabs) await screen(tab, ...(tab.includes('tab=orders') ? [`#${answer.order_id}`, '123456'] : tab.includes('tab=ads') ? ['Google'] : []));
  await screen(wp('eval', `echo wc_get_order(${answer.order_id})->get_edit_order_url();`).trim(), 'Google', '123456');
  await screen(wp('eval', `echo Automattic\\WooCommerce\\Utilities\\OrderUtil::custom_orders_table_usage_is_enabled() ? '/wp-admin/admin.php?page=wc-orders' : '/wp-admin/edit.php?post_type=shop_order';`).trim(), 'prosper202_ad', '123456');
  console.log(`order ${answer.order_id} matched to ${gclid}; ${tabs.length + 2} admin screens open`);
})().catch(error => fail(`${error.message} ${error.cause || ''} ${error.stack}`.replaceAll('\n', ' ')));
