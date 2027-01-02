// Steps shared by orders.js and orders-renewals.js: a buyer arriving from an ad, filling a checkout, and paying.
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium} = require(process.env.P202_PLAYWRIGHT || path.join(execFileSync('npm', ['root', '-g'], {encoding: 'utf8'}).trim(), 'playwright'));

module.exports = (store, port, base = `http://localhost:${port}`) => {
  const run = Date.now().toString(36);
  const wp = (...args) => execFileSync(path.join(__dirname, '../bed/store.sh'), ['wp', store, '--', ...args], {encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe']});
  const php = code => JSON.parse(wp('eval', code).trim().split('\n').pop());
  const ad = name => `Ord-${run}_${name}`;
  const mail = name => `${name}.${run}@example.test`;

  async function arrive(page, name) {
    await page.goto(`${base}/?gclid=${ad(name)}&utm_source=google&utm_medium=cpc&utm_campaign=${name}&gad_campaignid=20000000001`);
  }
  // The checkout's own start may empty a field that was filled before it.
  async function write(page, before, fields) {
    for (let round = 0; round < 3; round++) {
      for (const [id, value] of Object.entries(fields)) if (await page.inputValue(before + id) !== value) await page.fill(before + id, value);
      await page.waitForTimeout(300);
    }
  }
  async function fill(page, kind, email, product) {
    await page.goto(`${base}/?add-to-cart=${product}`);
    if (kind === 'classic') {
      await page.goto(`${base}/classic-checkout/`);
      await write(page, '#billing_', {first_name: 'Ada', last_name: 'Byron', address_1: '1 Main St', city: 'Fresno', postcode: '93650', phone: '5555550100', email});
      await page.selectOption('#billing_state', 'CA', {force: true});
      await page.waitForFunction(() => !document.querySelector('.blockUI.blockOverlay'));
      return;
    }
    await page.goto(`${base}/checkout/`);
    await page.fill('#email', email);
    await write(page, '#shipping-', {first_name: 'Ada', last_name: 'Byron', address_1: '1 Main St', city: 'Fresno', postcode: '93650'});
    await page.selectOption('#shipping-state', 'CA');
  }
  async function pay(page, kind, method, then) {
    if (kind === 'classic') {
      await page.click(`label[for="payment_method_${method}"]`);
      await page.click('#place_order');
    } else {
      await page.click(`label[for="radio-control-wc-payment-method-options-${method}"]`);
      const button = page.locator('.wc-block-components-checkout-place-order-button');
      await button.waitFor();
      await page.waitForFunction(() => !document.querySelector('.wc-block-components-checkout-place-order-button')?.disabled);
      await button.click();
    }
    if (method === 'bed_offsite') {
      await page.waitForSelector('#bed-pay-return', {timeout: 30000});
      const id = Number(new URL(page.url()).searchParams.get('bed_pay'));
      if (then === 'leave') return id;
      await page.click(then === 'close' ? '#bed-pay-close' : '#bed-pay-return');
      if (then === 'close') { await page.waitForSelector('#bed-paid'); return id; }
    }
    await page.waitForURL(/order-received/, {timeout: 30000});
    return Number(page.url().match(/order-received\/(\d+)/)[1]);
  }

  const launch = () => chromium.launch({executablePath: process.env.P202_CHROMIUM || undefined});
  return {base, wp, php, ad, mail, arrive, fill, pay, launch};
};
