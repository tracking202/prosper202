// Orders from before the plugin was there, by what this store's WooCommerce really kept of the visit: orders-before.js STORE PORT
// Switches the plugin off while the buyers order.
// WooCommerce keeps the visit from 8.5 on.
const {base, wp, php, mail, fill, pay, launch} = require('./orders-steps.js')(...process.argv.slice(2));
if (!php(`echo json_encode(version_compare(WC_VERSION, '8.5', '>='));`)) {
  console.log('skipped: this WooCommerce keeps nothing of the visit');
  process.exit(0);
}
const mug = php(`echo json_encode(get_page_by_path('blue-mug', OBJECT, 'product')->ID);`);

const visits = {
  'a Google click without tags': {query: 'gclid=Before_1', want: 'google||2'},
  'an ad with tags': {query: 'utm_source=facebook&utm_medium=paid_social&utm_campaign=Mugs%2C%20blue&fbclid=Before_2', want: 'meta|Mugs, blue|2'},
  'an address tagged twice': {query: 'utm_source=old&utm_medium=email&utm_campaign=Old&utm_source=google&utm_medium=cpc&utm_campaign=New&gclid=Before_3', want: 'google|New|2'},
  'a newsletter': {query: 'utm_source=news&utm_medium=email&utm_campaign=May', want: null},
};

(async () => {
  const browser = await launch();
  const made = [];
  wp('plugin', 'deactivate', 'prosper202-order-attribution', '--quiet');
  try {
    await Promise.all(Object.entries(visits).map(async ([title, visit], i) => {
      const page = await (await browser.newContext({locale: 'en-US'})).newPage();
      await page.goto(`${base}/shop/?${visit.query}`);
      await page.waitForFunction(() => document.cookie.includes('sbjs_current'));
      await fill(page, 'classic', mail(`before${i}`), mug);
      made.push({title, visit, id: await pay(page, 'classic', 'cod')});
    }));
  } finally {
    wp('plugin', 'activate', 'prosper202-order-attribution', '--quiet');
    await browser.close();
  }
  const rows = php(`Prosper202\\OrderAttribution\\Background::run(20); global $wpdb; $out = array(); foreach (array(${made.map(m => m.id).join(',')}) as $id) { $out[$id] = $wpdb->get_row("SELECT o.evidence, CONCAT_WS('|', t.platform, t.campaign, t.is_ad) AS ad, t.click_id FROM {$wpdb->prefix}prosper202_orders o LEFT JOIN {$wpdb->prefix}prosper202_touches t ON t.touch_id = o.ad_touch_id WHERE o.order_id = $id"); $out[$id]->entry = wc_get_order($id)->get_meta('_wc_order_attribution_session_entry'); } echo json_encode($out);`);
  let bad = 0;
  for (const {title, visit, id} of made) {
    const row = rows[id];
    const ok = visit.want === null ? row.evidence === 'none' : row.evidence === 'woocommerce' && row.ad === visit.want;
    bad += ok ? 0 : 1;
    console.log(`${ok ? 'ok  ' : 'FAIL'} ${title} (order ${id}): ${row.evidence} ${row.ad || ''} ${row.click_id || ''}; WooCommerce kept ${row.entry}`);
  }
  process.exit(bad ? 1 : 0);
})().catch(error => { console.error(error.stack); process.exit(2); });
