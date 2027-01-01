// The store owner's screens in a real browser: admin.js STORE PORT [DIRECTORY FOR SCREENSHOTS]
// Needs playwright. Seeds the demo orders when the store has none, and then sees the first-day screen too.
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const assert = require('node:assert/strict');
const {chromium} = require('playwright');
const [store, port, shots] = process.argv.slice(2);
const base = `http://localhost:${port}/wp-admin/`;
const wp = (...args) => execFileSync(path.join(__dirname, '../bed/store.sh'), ['wp', store, '--', ...args], {encoding: 'utf8'});
const ours = 'admin.php?page=prosper202';
const problems = [];
const checks = [];
const check = (name, run) => checks.push([name, run]);
const number = text => parseFloat(text.replace(/[^0-9.-]/g, '')) || 0;

(async () => {
  const browser = await chromium.launch();
  const context = await browser.newContext({viewport: {width: 1280, height: 900}, permissions: ['clipboard-read', 'clipboard-write']});
  const page = await context.newPage();
  page.setDefaultTimeout(8000);
  page.on('pageerror', e => problems.push(`script error: ${e.message}`));
  page.on('response', r => { if (r.status() >= 500) problems.push(`${r.status()} ${r.url()}`); });
  const go = where => page.goto(base + where, {waitUntil: 'load'});
  const shot = async name => {
    for (const width of [1280, 400]) {
      await page.setViewportSize({width, height: 900});
      const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      if (over > 0) problems.push(`${name} is ${over}px too wide at ${width}px`);
      await page.evaluate(() => scrollTo(0, 0));
      if (shots) await page.screenshot({path: path.join(shots, `${name}-${width}.png`), fullPage: true});
    }
    await page.setViewportSize({width: 1280, height: 900});
  };
  const rows = () => page.$$eval('.p202-ads tr[data-path]', all => all.map(row => ({
    path: row.dataset.path, parent: row.dataset.parent || '', deep: +row.className.match(/p202-deep-(\d)/)[1],
    cells: [...row.cells].map(cell => cell.firstChild ? cell.innerText.split('\n')[0] : ''),
    link: (row.querySelector('td a') || {}).href || '', opens: !!row.querySelector('a.p202-open'),
  })));

  await page.goto(base.replace('wp-admin/', 'wp-login.php'));
  await page.fill('#user_login', 'admin');
  await page.fill('#user_pass', 'admin');
  await Promise.all([page.waitForURL('**/wp-admin/**'), page.click('#wp-submit')]);

  if (wp('eval', "echo get_option('prosper202_demo_seeded') ? 'yes' : 'no';").trim() === 'no') {
    await go(ours);
    assert.match(await page.innerText('.p202-headline'), /^Ready\./);
    await shot('day-one');
    execFileSync('docker', ['cp', '-q', path.join(__dirname, '../demo/seed-demo.php'), `p202bed-${store}:/tmp/seed-demo.php`]);
    console.log(wp('eval-file', '/tmp/seed-demo.php').trim());
  }

  check('the report opens rows in place, keeps them over a reload, and every level adds up', async () => {
    await go(`${ours}&range=90days`);
    await shot('ads');
    for (let level = 0; level < 3; level++) {
      for (const handle of await page.$$('.p202-ads a.p202-open[aria-expanded="false"]')) {
        await handle.click();
        await handle.evaluate(link => new Promise((done, failed) => {
          const until = Date.now() + 8000;
          (function look() {
            if (link.getAttribute('aria-expanded') === 'true') done();
            else if (Date.now() > until) failed(new Error(`did not open: ${link.textContent}`));
            else setTimeout(look, 20);
          }());
        }));
      }
    }
    const opened = await rows();
    assert(opened.length > 25, `only ${opened.length} rows`);
    for (const row of opened.filter(one => one.opens)) {
      const under = opened.filter(one => one.parent === row.path);
      assert(under.length, `nothing under ${row.path}`);
      for (let column = 1; column < 7; column++) {
        const sum = under.reduce((total, one) => total + number(one.cells[column]), 0);
        assert.equal(sum.toFixed(2), number(row.cells[column]).toFixed(2), `column ${column} under ${row.path}`);
      }
    }
    const all = opened.find(row => row.path === '~all');
    const parts = opened.filter(row => row.deep === 0 && row.path !== '~all');
    for (let column = 1; column < 7; column++) {
      assert.equal(parts.reduce((total, one) => total + number(one.cells[column]), 0).toFixed(2), number(all.cells[column]).toFixed(2), `column ${column} of the total`);
    }
    await shot('ads-open');
    await page.reload();
    assert.deepEqual(await rows(), opened, 'the reloaded page shows other rows');

    // Each count leads to a list of exactly that many orders.
    for (const row of opened.filter(one => one.link)) {
      const list = await (await context.request.get(row.link)).text();
      assert.equal(number(list.match(/<h2>([\d,]+) orders?<\/h2>/)[1]), number(row.cells[2]), `the list behind ${row.path}`);
    }
    await page.click('.p202-ads tr[data-path="google"] a.p202-open');
    assert.equal((await rows()).filter(row => row.path.startsWith('google/')).length, 0);
    assert(!decodeURIComponent(page.url()).includes('open[]=google'));
  });

  check('a campaign known by its number gets a name, in place', async () => {
    await go(`${ours}&range=90days&open[]=google`);
    const row = page.locator('.p202-ads tr', {hasText: '21345678901'});
    await row.locator('summary').click();
    await shot('ads-name');
    await row.locator('input[name="name"]').fill('Gifts "50%20 off" <b>');
    await Promise.all([page.waitForNavigation(), row.locator('button').click()]);
    assert.match(await page.innerText('.notice-success'), /Saved as "Gifts "50%20 off" <b>"/);
    assert.equal(await page.locator('.p202-ads .p202-leaf', {hasText: 'Gifts "50%20 off" <b>'}).count(), 1);
    const again = page.locator('.p202-ads tr', {hasText: 'Gifts "50'});
    await again.locator('summary').click();
    await again.locator('input[name="name"]').fill('');
    await Promise.all([page.waitForNavigation(), again.locator('button').click()]);
    assert.match(await page.innerText('.notice-success'), /Name removed/);
  });

  check('the CSV holds every order of the report once', async () => {
    await go(`${ours}&range=90days`);
    const total = (await rows()).find(row => row.path === '~all');
    const [download] = await Promise.all([page.waitForEvent('download'), page.click('.p202-sheet__head .button')]);
    const text = require('node:fs').readFileSync(await download.path(), 'utf8');
    const lines = text.trim().split(/\r?\n/).map(line => line.match(/("([^"]|"")*"|[^,]*)(,|$)/g).map(cell => cell.replace(/,$/, '').replace(/^"|"$/g, '')));
    const at = lines[0].findIndex(title => title === 'Orders');
    assert.equal(lines.slice(1).reduce((sum, line) => sum + Number(line[at]), 0), number(total.cells[2]));
    assert.equal(lines.slice(1).reduce((sum, line) => sum + Number(line[at + 4]), 0).toFixed(2), number(total.cells[6]).toFixed(2));
  });

  check('a bar says what it holds', async () => {
    await go(`${ours}&range=90days`);
    await page.locator('.p202-bar').last().hover();
    assert.match(await page.innerText('.p202-tip'), /From ads: \$[\d,.]+\s+No ad known: \$/);
    if (shots) await page.locator('.p202-chart').screenshot({path: path.join(shots, 'chart-tip.png')});
  });

  check('on a phone long amounts keep apart and whole, in the tables and beside the chart', async () => {
    await page.setViewportSize({width: 400, height: 900});
    for (const tab of ['ads', 'orders']) {
      await go(`${ours}&range=90days&tab=${tab}`);
      const faults = await page.evaluate(() => {
        const long = '1.672.404,00\u00a0F.CFA';
        document.querySelectorAll('.p202-table td .woocommerce-Price-amount').forEach(one => { one.textContent = long; });
        document.querySelectorAll('.p202-chart__plot span:not(.p202-bar__label)').forEach(one => { one.textContent = '2.500K F.CFA'; });
        const box = one => { const range = document.createRange(); range.selectNodeContents(one); return range.getBoundingClientRect(); };
        const meet = (a, b) => a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 1 && b.top < a.bottom - 1;
        const found = [];
        let seen = 0;
        for (const row of document.querySelectorAll('.p202-ads tr, .p202-orders tr')) {
          const cells = [...row.querySelectorAll('td.p202-num')].map(box).filter(one => one.width > 0);
          cells.forEach((one, i) => {
            seen += one.width > 90 ? 1 : 0;
            if (one.right > innerWidth - 16) found.push(`cut off at ${one.right}`);
            if (cells.slice(i + 1).some(other => meet(one, other))) found.push(`amounts run together: ${row.innerText.slice(0, 60)}`);
          });
        }
        if (seen < 10) found.push(`only ${seen} long amounts to look at`);
        const bars = document.querySelector('.p202-chart__bars');
        document.querySelectorAll('.p202-chart__grid span').forEach(one => {
          if (box(one).right > bars.getBoundingClientRect().left) found.push('the bars cover the axis');
        });
        return [...new Set(found)];
      });
      if (shots) await page.screenshot({path: path.join(shots, `${tab}-long-400.png`), fullPage: true});
      assert.deepEqual(faults, [], tab);
    }
    await page.setViewportSize({width: 1280, height: 900});
  });

  check('long amounts of the sum above the chart keep apart at every width', async () => {
    for (const width of [400, 790, 850, 961, 1100, 1280]) {
      await page.setViewportSize({width, height: 900});
      await go(`${ours}&range=90days`);
      const faults = await page.evaluate(() => {
        document.querySelectorAll('.p202-sum .woocommerce-Price-amount').forEach(one => { one.textContent = '101.672.404,00\u00a0F.CFA'; });
        const sheet = document.querySelector('.p202-story').getBoundingClientRect();
        const boxes = [...document.querySelectorAll('.p202-sum .woocommerce-Price-amount, .p202-sum__sign')].filter(one => one.textContent).map(one => one.getBoundingClientRect());
        return boxes.flatMap((a, i) => [
          ...(a.right > sheet.right || a.left < sheet.left ? [`${i} is outside`] : []),
          ...(boxes.slice(i + 1).some(b => a.left < b.right && b.left < a.right && a.top < b.bottom && b.top < a.bottom) ? [`${i} is under another`] : []),
        ]).concat(boxes.length === 7 ? [] : [`${boxes.length} parts`]);
      });
      if (shots) await page.locator('.p202-story').screenshot({path: path.join(shots, `sum-long-${width}.png`)});
      assert.deepEqual(faults, [], `${width}px wide`);
    }
    await page.setViewportSize({width: 1280, height: 900});
  });

  check('zeros, dashes and bars can be seen', async () => {
    await go(`${ours}&range=90days`);
    const contrast = await page.evaluate(() => {
      const light = color => color.match(/[\d.]+/g).slice(0, 3).map(part => part / 255).map(part => part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4).reduce((sum, part, i) => sum + part * [0.2126, 0.7152, 0.0722][i], 0);
      const onWhite = color => 1.05 / (light(color) + 0.05);
      return [onWhite(getComputedStyle(document.querySelector('.p202-nil')).color), onWhite(getComputedStyle(document.querySelector('.p202-bar i.is-other')).backgroundColor)];
    });
    assert(contrast[0] >= 4.5, `text ${contrast[0]}`);
    assert(contrast[1] >= 3, `bars ${contrast[1]}`);
  });

  check('impossible days are refused beside the field', async () => {
    await go(`${ours}&range=custom&from=2026-12-20&to=2026-12-01`);
    assert.match(await page.innerText('.p202-error'), /the first one earlier/);
    assert.equal(await page.inputValue('input[name="from"]'), '2026-12-20');
  });

  check('orders are found by number, by email and by name', async () => {
    await go(`${ours}&tab=orders`);
    await shot('orders');
    const first = (await page.innerText('.p202-orders tbody a')).replace('#', '');
    for (const words of [first, wp('wc', 'shop_order', 'get', first, '--user=admin', '--field=billing').match(/[\w.]+@example\.com/)[0]]) {
      await page.fill('input[type="search"]', words);
      await Promise.all([page.waitForNavigation(), page.click('.p202-choices .button')]);
      assert((await page.$$eval('.p202-orders tbody a', all => all.map(a => a.textContent))).includes(`#${first}`), `searching ${words}`);
    }
    await page.fill('input[type="search"]', 'nobody.at.all@example.com');
    await Promise.all([page.waitForNavigation(), page.click('.p202-choices .button')]);
    assert.match(await page.innerText('.p202-sheet'), /No order matches/);
  });

  check('set up: copying, and checking links', async () => {
    await go(`${ours}&tab=setup`);
    await page.locator('summary', {hasText: 'Meta'}).click();
    await shot('setup');
    await page.click('[data-p202-copy="p202-suffix-meta"]');
    await page.waitForFunction(() => document.querySelector('[data-p202-copy="p202-suffix-meta"]').textContent === 'Copied');
    assert.match(await page.evaluate(() => navigator.clipboard.readText()), /^utm_source=\{\{site_source_name\}\}&utm_medium=paid_social/);
    const ask = async link => {
      await page.fill('#p202-link', link);
      await Promise.all([page.waitForNavigation(), page.click('.p202-check .button')]);
      return page.innerText('.p202-answer');
    };
    assert.match(await ask(`http://localhost:${port}/?gclid=abc&utm_campaign=20987654321&utm_id=20987654321`), /An ad click would be recorded[\s\S]*Google Ads[\s\S]*Shelves and mugs, search \(20987654321\)/);
    await shot('setup-link');
    assert.match(await ask('https://shop.example/?color=blue'), /Nothing would be recorded[\s\S]*This address is on shop\.example/);
    assert.match(await ask('https://shop.example/x?utm_source=google&utm_medium=cpc&utm_campaign={campaignid}'), /blanks that the ad platform fills in/);
    assert.match(await ask('"><script>alert(1)</script>'), /Nothing would be recorded/);
  });

  check('the answer to a file of names, and to a link, is in sight', async () => {
    for (const width of [1280, 400]) {
      await page.setViewportSize({width, height: 700});
      await go(`${ours}&tab=setup`);
      for (const [text, says] of [['platform,level,id,name\nmeta,nonsense,1,x\n', /Nothing was saved[\s\S]*Line 2/], ['platform,level,id,name\nmeta,ad,1,\n', /No name was saved\. 1 line had no name/]]) {
        await page.setInputFiles('#p202-file', {name: 'names.csv', mimeType: 'text/csv', buffer: Buffer.from(text)});
        await Promise.all([page.waitForNavigation(), page.click('#name-file form button')]);
        assert.match(await page.innerText('.notice'), says);
        const at = await page.locator('.notice').boundingBox();
        assert(at.y >= 32 && at.y + at.height <= 700, `the answer is at ${at.y}, ${at.height} high, on a screen of 700 (${width}px wide)`);
        if (shots) await page.screenshot({path: path.join(shots, `names-answer-${width}.png`)});
      }
      await page.fill('#p202-link', `http://localhost:${port}/?gclid=abc`);
      await Promise.all([page.waitForNavigation(), page.click('#check-link .button')]);
      const at = await page.locator('.p202-answer strong').boundingBox();
      assert(at.y >= 32 && at.y <= 680, `the answer to a link is at ${at.y} (${width}px wide)`);
    }
    await page.setViewportSize({width: 1280, height: 900});
  });

  check('settings: a refused value stays in its field with the reason beside it', async () => {
    await go(`${ours}&tab=settings`);
    await shot('settings');
    const was = await page.inputValue('#p202-window_days');
    await page.fill('#p202-window_days', '9000');
    await page.check('input[name="respect_gpc"]');
    await Promise.all([page.waitForNavigation(), page.click('.p202-settings .button-primary')]);
    assert.equal(await page.inputValue('#p202-window_days'), '9000');
    assert(await page.isChecked('input[name="respect_gpc"]'));
    assert(await page.isVisible('#p202-window_days-error'));
    await shot('settings-refused');
    await go(`${ours}&tab=settings`);
    assert.equal(await page.inputValue('#p202-window_days'), was);
    await page.fill('#p202-window_days', '45');
    await Promise.all([page.waitForNavigation(), page.click('.p202-settings .button-primary')]);
    assert.match(await page.innerText('.notice-success'), /Settings saved/);
    assert.equal(await page.inputValue('#p202-window_days'), '45');
    await page.fill('#p202-window_days', was);
    await Promise.all([page.waitForNavigation(), page.click('.p202-settings .button-primary')]);
  });

  check('WooCommerce\'s own list has the ad and a filter, and each order has its box', async () => {
    const tables = wp('option', 'get', 'woocommerce_custom_orders_table_enabled').trim() === 'yes';
    await go(tables ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order');
    await page.selectOption('select[name="prosper202_ad"]', 'microsoft');
    await Promise.all([page.waitForNavigation(), page.click(tables ? '#order-query-submit' : '#post-query-submit')]);
    const ads = await page.$$eval('td.prosper202_ad', all => all.map(cell => cell.innerText));
    assert.equal(ads.length, 4);
    assert(ads.every(text => /Microsoft Ads \(Bing\)\s+Shelves, Bing/.test(text)), ads.join('|'));
    assert.match(await page.innerText('.displaying-num'), /^4 items/);
    await page.screenshot(shots ? {path: path.join(shots, `woo-list-${tables ? 'tables' : 'posts'}.png`)} : {});
    await page.click('a.order-view');
    await page.waitForSelector('#prosper202-ad .p202-box');
    assert.match(await page.innerText('#prosper202-ad'), /Microsoft Ads \(Bing\)[\s\S]*Campaign[\s\S]*Shelves, Bing[\s\S]*Clicked[\s\S]*Worth/);
    if (shots) await page.locator('#prosper202-ad').screenshot({path: path.join(shots, `woo-box-${tables ? 'tables' : 'posts'}.png`)});
  });

  check('every field has a name for a screen reader', async () => {
    for (const tab of ['ads', 'orders', 'setup', 'settings']) {
      await go(`${ours}&tab=${tab}`);
      const bare = await page.$$eval('.p202 :is(input:not([type="hidden"]), select, textarea)', all => all.filter(field => !field.labels.length && !field.getAttribute('aria-label')).map(field => field.name || field.id));
      assert.deepEqual(bare, [], `on ${tab}`);
    }
  });

  let failed = 0;
  for (const [name, run] of checks) {
    try {
      await run();
      console.log(`ok   ${name}`);
    } catch (e) {
      failed++;
      console.log(`FAIL ${name}\n     ${String(e.message).split('\n').slice(0, 6).join('\n     ')}`);
    }
  }
  problems.forEach(problem => console.log(`FAIL ${problem}`));
  await browser.close();
  process.exit(failed || problems.length ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
