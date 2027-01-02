// Shared by the capture*.js browser tests: shoppers, the store's rows, and running cases side by side.
const {execFileSync} = require('node:child_process');
const http = require('node:http');
const path = require('node:path');
const {chromium} = require('playwright');

const AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
const bed = (...args) => execFileSync(path.join(__dirname, '../bed/store.sh'), args, {encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe']});
/** A store is its name, or for one shop of a network [name, address]. */
const php = (store, code) => { const [name, url] = [].concat(store); return bed('wp', name, '--', 'eval', code, ...(url ? [`--url=${url}`] : [])); };
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));

/** Opens a page as a browser without scripts does. Node's own fetch() says it is a script, which the plugin does not count. */
const ask = (url, headers = {}) => new Promise((resolve, reject) => {
  http.get(url, {agent: false, headers: {'user-agent': AGENT, 'sec-fetch-dest': 'document', 'sec-fetch-mode': 'navigate', ...headers}}, answer => {
    let text = '';
    answer.setEncoding('utf8').on('data', part => { text += part; }).on('end', () => resolve({status: answer.statusCode, headers: answer.headers, set: answer.headers['set-cookie'] || [], text})).on('error', reject);
  }).on('error', reject);
});

/** Every stored touch whose click id or campaign holds the run's own word, oldest first. */
function touches(store, word) {
  const out = php(store, `global $wpdb; echo "ROWS" . json_encode($wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}prosper202_touches WHERE click_id LIKE %s OR campaign LIKE %s ORDER BY touched_gmt, touch_id", "%${word}%", "%${word}%"), ARRAY_A));`);
  return JSON.parse(out.slice(out.indexOf('ROWS') + 4));
}

/** One call: {consent: 'auto'}. */
function settings(store, values) {
  const out = php(store, `echo json_encode(Prosper202\\OrderAttribution\\Settings::save(json_decode('${JSON.stringify(values)}', true)));`);
  if (!out.trim().endsWith('[]')) throw new Error(`settings refused: ${out}`);
}

// For a browser with these cookies: cap_gtm, Google Tag Manager's own snippet with a harmless file in place of its own;
// cap_after, a banner as a tag adds one, so many milliseconds after the page, speaking only Google's consent mode.
const TAGS = `<?php
add_action('wp_head', static function () {
    if (isset($_COOKIE['cap_gtm'])) {
        echo "<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s);j.async=true;j.src='/wp-includes/js/wp-embed.min.js?'+i;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','GTM-TEST');</script>";
    }
    if (!isset($_COOKIE['cap_after'])) { return; }
    echo '<script>window.dataLayer = window.dataLayer || []; setTimeout(function () {
      var tell = function () { window.dataLayer.push(arguments); };
      var choice = (/cap_choice=(\\\\w+)/.exec(document.cookie) || [])[1];
      tell("consent", "default", {ad_storage: "denied"});
      if (choice) { tell("consent", "update", {ad_storage: choice}); return; }
      tell("consent", "update", {ad_storage: "denied"});
      var add = function () {
        document.body.insertAdjacentHTML("beforeend", "<div id=banner style=\\"position:fixed;bottom:0;right:0;z-index:99999;background:#fff\\"><button id=yes>Yes</button> <button id=no>No</button></div>");
        [["yes", "granted"], ["no", "denied"]].forEach(function (pair) { document.getElementById(pair[0]).addEventListener("click", function () {
          document.cookie = "cap_choice=" + pair[1] + "; path=/"; document.getElementById("banner").remove(); tell("consent", "update", {ad_storage: pair[1]});
        }); });
      };
      if (document.body) { add(); } else { document.addEventListener("DOMContentLoaded", add); }
    }, ' . (int) $_COOKIE['cap_after'] . ');</script>';
}, 0);
`;
const addTags = store => php(store, `file_put_contents(WPMU_PLUGIN_DIR . '/cap-tags.php', base64_decode('${Buffer.from(TAGS).toString('base64')}'));`);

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

const visits = page => page.waitForResponse(/wc-ajax=prosper202_visit/, {timeout: 30000});

/**
 * The script as the store's page carries it (`source`), in a page of stand-ins, ready and loaded, with these cookies and this address.
 * `window` adds to the window. Returns what it posted for a click, what it asked the browser to keep,
 * and `look`, which has it look at the page again.
 */
function inScript({source, search = '?gclid=x', cookies = '', referrer = '', scripts = [], config = {}, window: more = {}}) {
  const posted = [];
  const held = [];
  let later = () => {};
  const document = {
    readyState: 'complete', referrer, scripts: scripts.map(text => ({outerHTML: text})), querySelector: () => null, addEventListener() {},
    get cookie() { return cookies; }, set cookie(value) { held.push(value); if (/; max-age=0;/.test(value)) { cookies = cookies.split('; ').filter(one => !one.startsWith(value.split('=')[0] + '=')).join('; '); } },
  };
  const window = {
    location: {search, hash: '', pathname: '/', host: 'shop.example', protocol: 'https:', href: `https://shop.example/${search}`}, history: {}, navigator: {}, crypto: globalThis.crypto,
    addEventListener() {}, setTimeout(work) { later = work; }, clearTimeout() {}, ...more, fetch: (url, options) => { posted.push(options.body); return new Promise(() => {}); },
  };
  const settings = {url: '/?wc-ajax=%%endpoint%%', names: {gclid: 1}, forms: ['.+', '[0-9]+', 'null'], mode: 'auto', gpc: false, banner: '', cookies: {}, pay: false, root: '/', suffix: '', path: '/', domain: '', ...config};
  window.top = more.top || window;
  new Function('window', 'document', 'config', `${source}(window, document, config)`)(window, document, settings);
  return {posted, held, look: () => later()};
}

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

module.exports = {AGENT, ask, bed, php, sleep, touches, settings, addTags, open, visits, inScript, run};
