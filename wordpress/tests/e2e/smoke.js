// One real ad click and one real order over HTTP, with no browser: smoke.js STORE PORT
// Used by matrix.sh, so it is quick and needs only node 18.
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const [store, port] = process.argv.slice(2);
const base = `http://localhost:${port}`;
const jar = new Map();

async function request(url, options = {}) {
  const headers = {cookie: [...jar].map(([k, v]) => `${k}=${v}`).join('; '), 'user-agent': 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36', ...options.headers};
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
  const landing = await request(`/product/tea-tin/?gclid=${gclid}&utm_source=google&utm_medium=cpc&utm_campaign=123456`);
  if (landing.status !== 200) fail(`landing page answered ${landing.status}`);
  if (!jar.has('prosper202_visitor')) fail('the ad click set no visitor cookie');

  const product = (await landing.text()).match(/name="add-to-cart" value="(\d+)"/);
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
  console.log(`order ${answer.order_id} matched to ${gclid}`);
})().catch(error => fail(error.stack));
