// Shared by the capture*.js browser tests: shoppers, the store's rows, and running cases side by side.
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium} = require('playwright');

const AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
const bed = (...args) => execFileSync(path.join(__dirname, '../bed/store.sh'), args, {encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe']});
const php = (store, code) => bed('wp', store, '--', 'eval', code);
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));

/** Every stored touch whose click id or campaign holds the run's own word, oldest first. */
function touches(store, word) {
  const out = php(store, `global $wpdb; echo "ROWS" . json_encode($wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}prosper202_touches WHERE click_id LIKE %s OR campaign LIKE %s ORDER BY touched_gmt, touch_id", "%${word}%", "%${word}%"), ARRAY_A));`);
  return JSON.parse(out.slice(out.indexOf('ROWS') + 4));
}

/** Settings and options, one call: {consent: 'auto'}. */
function settings(store, values) {
  const out = php(store, `echo json_encode(Prosper202\\OrderAttribution\\Settings::save(json_decode('${JSON.stringify(values)}', true))); delete_option('prosper202_oa_banner_seen');`);
  if (!out.trim().endsWith('[]')) throw new Error(`settings refused: ${out}`);
}

async function open(port, options = {}) {
  const browser = await chromium.launch(options);
  const base = `http://localhost:${port}`;
  return {
    browser, base,
    /** A new person: their own cookies. Whatever the page throws is a failure of the case. */
    async shopper(options = {}) {
      const context = await browser.newContext({userAgent: AGENT, baseURL: base, ...options});
      await context.addInitScript(() => Object.defineProperty(Navigator.prototype, 'webdriver', {get: () => false}));
      const errors = [];
      context.on('page', page => page.on('pageerror', error => errors.push(error.message)));
      const cookies = async () => Object.fromEntries((await context.cookies()).filter(c => c.name.startsWith('prosper202_')).map(c => [c.name, c]));
      return {context, errors, cookies, page: await context.newPage()};
    },
  };
}

const visits = page => page.waitForResponse(r => r.url().includes('wc-ajax=prosper202_visit') && !(r.request().postData() || '').startsWith('prosper202_banner'), {timeout: 30000});

/** Runs the cases side by side, then checks what each left in the store. A case returns its check, or nothing. */
async function run(name, cases, rowsOf, only) {
  const failures = [];
  const started = Date.now();
  const names = Object.keys(cases).filter(key => !only || key.includes(only));
  const checks = [];
  const queue = [...names];
  const attempt = async (key, work) => {
    try { return await work(); } catch (error) { failures.push(key); console.error(`FAIL ${key}\n     ${String(error.stack || error).split('\n').slice(0, 12).join('\n     ')}`); }
  };
  await Promise.all(Array.from({length: 5}, async () => {
    for (let key; (key = queue.shift());) {
      const check = await attempt(key, cases[key]);
      if (typeof check === 'function') checks.push([key, check]);
    }
  }));
  const rows = checks.length ? rowsOf() : [];
  for (const [key, check] of checks) await attempt(key, () => check(rows));
  console.log(`${name}: ${names.length - new Set(failures).size} of ${names.length} cases pass in ${Math.round((Date.now() - started) / 1000)} s`);
  return failures.length === 0;
}

module.exports = {AGENT, bed, php, sleep, touches, settings, open, visits, run};
