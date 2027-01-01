// A subscription bought and renewed through the real subscription plugin in the store: orders-renewals.js STORE PORT
// With bed-subscriptions-core (WooCommerce Subscriptions' library) or Subscriptions for WooCommerce (WP Swings) active.
const {php, wp, ad, mail, arrive, fill, pay, launch, base} = require('./orders-steps.js')(...process.argv.slice(2));
const failures = [];
const check = (what, got, want) => {
  const ok = JSON.stringify(got) === JSON.stringify(want);
  if (!ok) failures.push(what);
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${what}${ok ? '' : `: ${JSON.stringify(got)}, not ${JSON.stringify(want)}`}`);
};
// Kind, first order and the ad the reports give an order: the one on the order it belongs to.
const row = id => php(`global $wpdb; $r = $wpdb->get_row("SELECT o.kind, o.root_order_id, t.click_id FROM {$wpdb->prefix}prosper202_orders o LEFT JOIN {$wpdb->prefix}prosper202_orders r ON r.order_id = o.root_order_id LEFT JOIN {$wpdb->prefix}prosper202_touches t ON t.touch_id = r.ad_touch_id WHERE o.order_id = ${id}", ARRAY_A); echo json_encode($r ? array($r['kind'], (int) $r['root_order_id'], $r['click_id']) : null);`);

async function wooSubscriptions(open) {
  const product = php(`update_option('woocommerce_subscriptions_accept_manual_renewals', 'yes'); $p = new WC_Product_Subscription(); $p->set_name('Tea club'); $p->set_status('publish'); $p->set_regular_price('12.00'); $p->set_virtual(true); foreach (array('_subscription_price' => '12.00', '_subscription_period' => 'month', '_subscription_period_interval' => '1', '_subscription_length' => '0') as $k => $v) { $p->update_meta_data($k, $v); } echo json_encode($p->save());`);
  const page = await open();
  await arrive(page, 'club');
  await fill(page, 'classic', mail('club'), product);
  const first = await pay(page, 'classic', 'bed_offsite', 'return');
  check('the order that begins a subscription is an order from its ad', row(first), ['order', first, ad('club')]);
  const sub = php(`$s = wcs_get_subscriptions_for_order(${first}); echo json_encode(key($s));`);

  // Paid by itself, as a card on file is.
  const renew = php(`$s = wcs_get_subscription(${sub}); $s->set_requires_manual_renewal(false); $s->save(); do_action('woocommerce_scheduled_subscription_payment', ${sub}); $ids = wcs_get_subscription(${sub})->get_related_orders('ids', 'renewal'); $o = wc_get_order(max($ids)); $o->payment_complete(); echo json_encode(array($o->get_id(), $o->get_status()));`);
  check('a renewal paid by itself shares it', [row(renew[0]), renew[1]], [['renewal', first, ad('club')], 'processing']);

  // Left for the customer, who comes back from another ad to pay it through the checkout.
  const due = php(`$s = wcs_get_subscription(${sub}); $s->set_requires_manual_renewal(true); $s->update_status('active'); $s->save(); do_action('woocommerce_scheduled_subscription_payment', ${sub}); $ids = wcs_get_subscription(${sub})->get_related_orders('ids', 'renewal'); $o = wc_get_order(max($ids)); echo json_encode(array($o->get_id(), $o->get_checkout_payment_url()));`);
  await arrive(page, 'second');
  await page.goto(due[1]);
  await page.waitForSelector('#email, #billing_email');
  const block = await page.locator('#email').count() > 0;
  const paid = await pay(page, block ? 'block' : 'classic', 'cod');
  check('a renewal the customer pays in the checkout, after another ad, is the same order', paid, due[0]);
  check('and still shares the first order\'s ad', row(paid), ['renewal', first, ad('club')]);

  // One order for two subscriptions belongs to the one that began first, though that one's order has the higher id.
  const both = php(`$who = wcs_get_subscription(${sub})->get_customer_id(); $old = wc_create_order(array('status' => 'completed', 'customer_id' => $who)); $old->set_date_created(time() - 10 * DAY_IN_SECONDS); $old->save(); $s = wcs_create_subscription(array('order_id' => $old->get_id(), 'customer_id' => $who, 'billing_period' => 'month', 'billing_interval' => 1)); $out = array($old->get_id()); foreach (array(array($s, wcs_get_subscription(${sub})), array(wcs_get_subscription(${sub}), $s)) as $two) { $o = wcs_create_renewal_order($two[0]); WCS_Related_Order_Store::instance()->add_relation($o, $two[1], 'renewal'); $o = wc_get_order($o->get_id()); $o->payment_complete(); $out[] = $o->get_id(); } echo json_encode($out);`);
  check('an order that renews two subscriptions belongs to the first order that is older', both.slice(1).map(id => row(id).slice(0, 2)), [['renewal', both[0]], ['renewal', both[0]]]);

  // Cancelled, then taken up again from My account: the customer's own new order, from the ad that brought them back.
  php(`$s = wcs_get_subscription(${sub}); $s->update_status('cancelled'); echo 1;`);
  await page.goto(`${base}/my-account/view-subscription/${sub}/`);
  await page.click('a.resubscribe, a[href*="resubscribe="]');
  await page.goto(`${base}/classic-checkout/`);
  await page.waitForSelector('#billing_email');
  const again = await pay(page, 'classic', 'bed_offsite', 'return');
  check('a resubscribe is a new order from the later ad', row(again), ['order', again, ad('second')]);
  const next = php(`$sub = key(wcs_get_subscriptions_for_order(${again})); do_action('woocommerce_scheduled_subscription_payment', $sub); echo json_encode(max(wcs_get_subscription($sub)->get_related_orders('ids', 'renewal')));`);
  check('and its renewals follow it', row(next), ['renewal', again, ad('second')]);

  // WooCommerce Subscriptions deletes the subscription with its first order.
  php(`wc_get_order(${first})->delete(true); echo 1;`);
  check('with the first order deleted, the oldest renewal stands for it and keeps the ad', row(renew[0]), ['order', renew[0], ad('club')]);
  check('and the next one follows that', row(paid), ['renewal', renew[0], ad('club')]);
  return [renew[0], paid, again, next, ...both];
}

async function wpSwings(open) {
  const product = php(`update_option('wps_sfw_enable_plugin', 'on'); $p = new WC_Product_Simple(); $p->set_name('Coffee club'); $p->set_status('publish'); $p->set_regular_price('9.50'); $p->set_virtual(true); foreach (array('_wps_sfw_product' => 'yes', 'wps_sfw_subscription_number' => '1', 'wps_sfw_subscription_interval' => 'month') as $k => $v) { $p->update_meta_data($k, $v); } echo json_encode($p->save());`);
  const page = await open();
  await arrive(page, 'coffee');
  await fill(page, 'classic', mail('coffee'), product);
  const first = await pay(page, 'classic', 'bed_offsite', 'return');
  check('the order that begins a subscription is an order from its ad', row(first), ['order', first, ad('coffee')]);
  const renew = () => php(`global $wpdb; $s = (int) wc_get_order(${first})->get_meta('wps_subscription_id'); wps_sfw_update_meta_data($s, 'wps_next_payment_date', current_time('timestamp') - 60); do_action('wps_sfw_create_renewal_order_schedule'); $ids = wc_get_orders(array('limit' => 1, 'return' => 'ids', 'type' => 'shop_order', 'orderby' => 'ID', 'order' => 'DESC')); echo json_encode(array($ids[0], wc_get_order($ids[0])->get_meta('wps_sfw_renewal_order')));`);
  const one = renew();
  check('the plugin made a renewal', [one[0] > first, one[1]], [true, 'yes']);
  check('it shares the first order\'s ad', row(one[0]), ['renewal', first, ad('coffee')]);
  const two = renew();
  check('and so does the one after', [two[0] > one[0], row(two[0])], [true, ['renewal', first, ad('coffee')]]);
  return [first, one[0], two[0]];
}

(async () => {
  const plugin = php(`echo json_encode(class_exists('WC_Subscriptions_Core_Plugin') ? 'wcs' : (function_exists('wps_sfw_check_product_is_subscription') ? 'wps' : ''));`);
  if (!plugin) throw new Error('no subscription plugin is active in this store');
  const browser = await launch();
  const page = await (await browser.newContext({locale: 'en-US'})).newPage();
  page.setDefaultTimeout(25000);
  let ids;
  try { ids = await (plugin === 'wcs' ? wooSubscriptions : wpSwings)(async () => page); }
  catch (error) { if (process.env.SHOTS) await page.screenshot({path: `${process.env.SHOTS}/renewals.png`, fullPage: true}).catch(() => {}); throw new Error(`${error.message} at ${page.url()}`); }
  finally { await browser.close(); }

  wp('prosper202', 'export', 'money', '--file=/tmp/orders-money.csv');
  const money = php(`echo json_encode(array_values(array_map(function ($l) { return str_getcsv($l, ',', '"', ''); }, preg_grep('/^(${ids.join('|')}),/', file('/tmp/orders-money.csv', FILE_IGNORE_NEW_LINES)))));`);
  const lines = Object.fromEntries(money.map(l => [l[0], l]));
  for (const id of ids) check(`order ${id} in the money export`, [lines[id]?.[1], lines[id]?.[2]], (([kind, root]) => [kind, kind === 'renewal' ? String(root) : ''])(row(id)));
  process.exit(failures.length ? 1 : 0);
})().catch(error => { console.error(error.stack); process.exit(2); });
