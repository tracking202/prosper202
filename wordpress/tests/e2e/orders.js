// Real checkouts in a real browser, each from its own ad: orders.js STORE PORT
// Classic, block, off-site payment returned from and closed, an unpaid order placed again, a second device, a payment
// link on both checkouts, staff who order for a customer, a shared computer, express buttons,
// and orders nobody checked out.
const {base, php, ad, mail, arrive, fill, pay, launch} = require('./orders-steps.js')(...process.argv.slice(2));
const [mug, tin] = php(`echo json_encode(array_map(function ($s) { return get_page_by_path($s, OBJECT, 'product')->ID; }, array('blue-mug', 'tea-tin')));`);
// WooCommerce makes the checkout page with the block from 8.3 on.
const block = php(`echo json_encode(has_block('woocommerce/checkout', wc_get_page_id('checkout')));`) ? 'block' : 'classic';
if (block === 'classic') console.log('note the checkout page here is the classic one: no block checkout was tried');

// WooCommerce 8.2 pays an order at no address of the Store API.
const route = php(`echo json_encode((bool) preg_grep('#^/wc/store/v1/checkout/.*id#', array_keys(rest_get_server()->get_routes())));`);

// want: what the order's row must say. go: makes the order and answers its id.
const scenarios = {
  'classic checkout, cash on delivery': {name: 'classic', want: {evidence: 'browser', status: 'processing'}, async go(open) {
    const page = await open(); await arrive(page, 'classic'); await fill(page, 'classic', mail('classic'), mug); return pay(page, 'classic', 'cod');
  }},
  'block checkout, cash on delivery': {name: 'block', want: {evidence: 'browser', status: 'processing'}, async go(open) {
    const page = await open(); await arrive(page, 'block'); await fill(page, block, mail('block'), mug); return pay(page, block, 'cod');
  }},
  'classic checkout, paid off-site and the tab closed': {name: 'closed', want: {evidence: 'browser', status: 'processing'}, async go(open) {
    const page = await open(); await arrive(page, 'closed'); await fill(page, 'classic', mail('closed'), mug); return pay(page, 'classic', 'bed_offsite', 'close');
  }},
  'block checkout, paid off-site and returned': {name: 'returned', want: {evidence: 'browser', status: 'processing'}, async go(open) {
    const page = await open(); await arrive(page, 'returned'); await fill(page, block, mail('returned'), mug); return pay(page, block, 'bed_offsite', 'return');
  }},
  'left at the payment page': {name: 'left', want: {evidence: 'browser', status: 'pending', net: '0'}, async go(open) {
    const page = await open(); await arrive(page, 'left'); await fill(page, 'classic', mail('left'), mug); return pay(page, 'classic', 'bed_offsite', 'leave');
  }},
  'ad on the phone, a first order there, the next on a laptop': {name: 'phone', want: {evidence: 'email', status: 'processing'}, async go(open) {
    const phone = await open(); await arrive(phone, 'phone'); await fill(phone, 'classic', mail('phone'), mug); await pay(phone, 'classic', 'cod');
    const laptop = await open(); await fill(laptop, block, mail('phone'), mug); return pay(laptop, block, 'cod');
  }},
  'an invoice made by staff, paid by the customer through its link': {name: 'invoice', want: {evidence: 'browser', status: 'processing'}, async go(open) {
    const page = await open(); await arrive(page, 'invoice');
    const order = php(`$o = wc_create_order(array('status' => 'pending')); $o->add_product(wc_get_product(${tin})); $o->set_address(array('first_name' => 'Ada', 'last_name' => 'Byron', 'email' => '${mail('invoice')}', 'country' => 'US', 'state' => 'CA', 'postcode' => '93650', 'address_1' => '1 Main St', 'city' => 'Fresno')); $o->calculate_totals(); $o->save(); echo json_encode(array($o->get_id(), $o->get_checkout_payment_url()));`);
    await page.goto(order[1]);
    const confirm = page.locator('input[name="email"]');
    if (await confirm.count()) { await confirm.fill(mail('invoice')); await page.click('button[name="verify"], form button[type="submit"]'); }
    await page.click('label[for="payment_method_bacs"]').catch(() => {});
    await page.click('label[for="payment_method_cod"]').catch(() => {});
    await page.click('#place_order'); await page.waitForURL(/order-received/); return order[0];
  }},
  'an order typed in by staff for a known customer': {name: 'phone2', want: {evidence: 'email', status: 'processing'}, async go(open) {
    const page = await open(); await arrive(page, 'phone2'); await fill(page, 'classic', mail('phone2'), mug); await pay(page, 'classic', 'cod');
    return php(`$o = wc_create_order(array('status' => 'pending')); $o->add_product(wc_get_product(${tin})); $o->set_billing_email('${mail('phone2')}'); $o->calculate_totals(); $o->set_status('processing'); $o->save(); echo json_encode($o->get_id());`);
  }},
  'left unpaid on the classic checkout, then another ad and the same order placed again': {name: 'again', want: {evidence: 'browser', status: 'processing'}, async go(open) {
    return again(await open(), 'classic', 'again');
  }},
  'left unpaid on the block checkout, then another ad and the same order placed again': {name: 'again2', want: {evidence: 'browser', status: 'processing'}, async go(open) {
    return again(await open(), block, 'again2');
  }},
  'left unpaid, then another ad and paid through its link': {name: 'link', want: {evidence: 'browser', status: 'processing'}, async go(open) {
    const page = await open(); const id = await left(page, 'classic', 'link'); await arrive(page, 'link-later');
    await page.goto(php(`echo json_encode(wc_get_order(${id})->get_checkout_payment_url());`));
    await page.click('label[for="payment_method_cod"]'); await page.click('#place_order'); await page.waitForURL(/order-received/); return id;
  }},
  'left unpaid, then another ad and paid through the address the block payment page calls': {name: 'route', want: {evidence: 'browser', status: 'processing'}, async go(open) {
    const page = await open(); const id = await left(page, block, 'route'); await arrive(page, 'route-later');
    const key = php(`echo json_encode(wc_get_order(${id})->get_order_key());`);
    const said = await page.evaluate(async ([id, key, email]) => {
      const nonce = (await fetch('/wp-json/wc/store/v1/cart')).headers.get('Nonce');
      const address = {first_name: 'Ada', last_name: 'Byron', address_1: '1 Main St', city: 'Fresno', state: 'CA', postcode: '93650', country: 'US', phone: '5555550100'};
      const answer = await fetch(`/wp-json/wc/store/v1/checkout/${id}`, {method: 'POST', headers: {'Content-Type': 'application/json', Nonce: nonce}, body: JSON.stringify({key, billing_email: email, billing_address: {...address, email}, shipping_address: address, payment_method: 'cod'})});
      return [answer.status, (await answer.text()).slice(0, 300)];
    }, [id, key, mail('route')]);
    if (said[0] !== 200) throw new Error(said.join(' '));
    return id;
  }},
  'staff who came by an ad order for a customer in the shop': {name: '', want: {evidence: 'staff', status: 'processing', ad_touch_id: '0', visitor: ''}, async go(open) {
    const page = await open(); await arrive(page, 'staff');
    await page.goto(`${base}/wp-login.php`); await page.request.post(`${base}/wp-login.php`, {form: {log: 'admin', pwd: 'admin', testcookie: '1'}});
    if (!(await page.context().cookies()).some(c => c.name.startsWith('wordpress_logged_in_'))) throw new Error('admin could not sign in');
    await fill(page, 'classic', mail('staffs-customer'), tin); return pay(page, 'classic', 'cod');
  }},
  'the next order on her phone, after her husband came by an ad on the computer they share': {name: 'anna', want: {evidence: 'email', status: 'processing'}, async go(open) {
    const shared = await open(); await arrive(shared, 'anna'); await signIn(shared, 'anna'); await shared.context().clearCookies({name: /^wordpress_/});
    await signIn(shared, 'ben'); await arrive(shared, 'ben');
    const phone = await open(); await fill(phone, 'classic', mail('anna'), mug); return pay(phone, 'classic', 'cod');
  }},
  "a guest's order on his own phone, after another guest clicked an ad and bought on the computer they share": {name: '', want: {evidence: 'none', status: 'processing', ad_touch_id: '0'}, async go(open) {
    const shared = await open(); await arrive(shared, 'shared');
    for (const who of ['cora', 'dan']) { await fill(shared, 'classic', mail(who), mug); await pay(shared, 'classic', 'cod'); }
    const phone = await open(); await fill(phone, 'classic', mail('dan'), mug); return pay(phone, 'classic', 'cod');
  }},
  'an express button, where the payment service tells the store before the page is done': {name: 'express', want: {evidence: 'browser', status: 'processing'}, go(open) {
    return express(open, 'express', '/?wc-ajax=bed_express');
  }},
  "an express button that calls a payment plugin's own address": {name: 'express-rest', want: {evidence: 'browser', status: 'processing'}, go(open) {
    return express(open, 'express-rest', '/wp-json/bed/v1/express');
  }},
  'an order that background work makes with the cookies of whoever is there': {name: '', want: {evidence: 'none', status: 'processing', ad_touch_id: '0', visitor: ''}, go(open) {
    return express(open, 'queue', '/?wc-ajax=bed_queue');
  }},
  'placed with no ad, then paid through its link by somebody who had come from one': {name: '', want: {evidence: 'none', status: 'processing', ad_touch_id: '0'}, async go(open) {
    const payer = await open(); await arrive(payer, 'payer');
    const page = await open(); await fill(page, 'classic', mail('organic'), mug); const id = await pay(page, 'classic', 'bed_offsite', 'leave');
    const number = async p => (await p.context().cookies()).find(c => c.name === 'prosper202_visitor')?.value;
    this.want.visitor = await number(page);
    if (!this.want.visitor || this.want.visitor === await number(payer)) throw new Error(`the buyer's browser has the number ${this.want.visitor}`);
    await payer.goto(php(`echo json_encode(wc_get_order(${id})->get_checkout_payment_url());`));
    const confirm = payer.locator('input[name="email"]');
    if (await confirm.count()) { await confirm.fill(mail('organic')); await payer.click('button[name="verify"], form button[type="submit"]'); }
    await payer.click('label[for="payment_method_cod"]'); await payer.click('#place_order'); await payer.waitForURL(/order-received/); return id;
  }},
  'no ad at all': {name: '', want: {evidence: 'none', status: 'processing', ad_touch_id: '0'}, async go(open) {
    const page = await open(); await fill(page, block, mail('direct'), mug); return pay(page, block, 'cod');
  }},
};

/** As a customer, whose account is made first. */
async function signIn(page, name) {
  php(`echo json_encode(wp_insert_user(array('user_login' => '${mail(name)}', 'user_pass' => 'a-tin-of-tea', 'user_email' => '${mail(name)}', 'role' => 'customer')));`);
  await page.goto(`${base}/wp-login.php`); await page.request.post(`${base}/wp-login.php`, {form: {log: mail(name), pwd: 'a-tin-of-tea', testcookie: '1'}});
  if (!(await page.context().cookies()).some(c => c.name.startsWith('wordpress_logged_in_'))) throw new Error(`${name} could not sign in`);
}
if (!route) {
  console.log('note no address of the Store API pays an order here: that one was not tried');
  delete scenarios['left unpaid, then another ad and paid through the address the block payment page calls'];
}

async function express(open, name, address) {
  const page = await open(); await arrive(page, name); await page.goto(`${base}/?add-to-cart=${mug}`);
  const answer = await page.request.post(base + address, {form: {email: mail(name)}});
  const made = await answer.json();
  if (!made.id || made.told !== 200) throw new Error(`the button answered ${answer.status()} ${JSON.stringify(made)}`);
  return made.id;
}
async function left(page, kind, name) {
  await arrive(page, name); await fill(page, kind, mail(name), mug);
  const id = await pay(page, kind, 'bed_offsite', 'leave');
  await page.waitForTimeout(1100); // Times are kept to the second, and the next ad is clicked after the order.
  return id;
}
/** WooCommerce goes on with the order that was left, and its date: only the ad between the two can be the second one's. */
async function again(page, kind, name) {
  await arrive(page, `${name}-first`); await fill(page, kind, mail(name), mug);
  const first = await pay(page, kind, 'bed_offsite', 'leave');
  await arrive(page, name); await page.goto(kind === 'classic' ? `${base}/classic-checkout/` : `${base}/checkout/`);
  await page.waitForFunction(() => !document.querySelector('.blockUI.blockOverlay'));
  const second = await pay(page, kind, 'cod');
  if (second !== first) throw new Error(`WooCommerce made order ${second} instead of going on with ${first}`);
  return second;
}

(async () => {
  const browser = await launch();
  const open = async () => (await browser.newContext({locale: 'en-US'})).newPage();
  const queue = Object.entries(scenarios);
  const results = [];
  const only = process.env.ONLY;
  await Promise.all(Array.from({length: 4}, async () => {
    for (let next; (next = queue.shift());) {
      const [title, s] = next;
      if (only && !new RegExp(only).test(title)) continue;
      const pages = [];
      try { results.push({title, s, id: await s.go(async () => { const p = await open(); p.setDefaultTimeout(40000); pages.push(p); return p; })}); }
      catch (error) { results.push({title, s, error: `${error.message.split('\n')[0]} at ${pages.at(-1)?.url()}`}); if (process.env.SHOTS) await pages.at(-1)?.screenshot({path: `${process.env.SHOTS}/${title.replace(/\W+/g, '-')}.png`, fullPage: true}).catch(() => {}); }
      await Promise.all(pages.map(p => p.context().close()));
    }
  }));
  await browser.close();

  const ids = results.filter(r => r.id).map(r => r.id);
  const rows = ids.length ? php(`global $wpdb; echo json_encode(array_column($wpdb->get_results("SELECT o.*, t.click_id, t.campaign_id FROM {$wpdb->prefix}prosper202_orders o LEFT JOIN {$wpdb->prefix}prosper202_touches t ON t.touch_id = o.ad_touch_id WHERE o.order_id IN (${ids.join(',')})", ARRAY_A), null, 'order_id'));`) : {};
  const totals = ids.length ? php(`$out = array(); foreach (array(${ids.join(',')}) as $id) { $o = wc_get_order($id); $out[$id] = array((string) round($o->get_total() * 100), $o->get_status()); } echo json_encode($out);`) : {};
  let bad = 0;
  for (const {title, s, id, error} of results) {
    const row = rows[id];
    const wrong = error ? [error] : !row ? [`order ${id} has no row`] : [
      ...Object.entries(s.want).filter(([k, v]) => row[k] !== v).map(([k, v]) => `${k} is ${row[k]}, not ${v}`),
      ...(s.name && row.click_id !== ad(s.name) ? [`its ad is ${row.click_id}, not ${ad(s.name)}`] : []),
      ...(s.name && row.campaign_id !== '20000000001' ? [`its campaign id is ${row.campaign_id}`] : []),
      ...(row.gross !== totals[id][0] || row.status !== totals[id][1] ? [`its row says ${row.gross} ${row.status}, WooCommerce ${totals[id]}`] : []),
    ];
    bad += wrong.length ? 1 : 0;
    console.log(`${wrong.length ? 'FAIL' : 'ok  '} ${title}${id ? ` (order ${id})` : ''}${wrong.length ? ': ' + wrong.join('; ') : ''}`);
  }
  process.exit(bad ? 1 : 0);
})().catch(error => { console.error(error.stack); process.exit(2); });
