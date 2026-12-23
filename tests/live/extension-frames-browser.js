'use strict';

/*
 * The browser half of extension-survives-upgrade.sh, which runs it: signs in
 * and opens each place an extension's page appears, with the page itself
 * running on another origin.
 */

const path = require('path');
const { load } = require(path.join(__dirname, '..', 'browser', 'lib', 'config.js'));

const { P202_BASE: BASE, P202_USER: USER, P202_PASS: PASS, P202_CAMPAIGN: CAMPAIGN, P202_EXPECT: EXPECT,
  P202_EXTENSION: ID, P202_SERVICE: SERVICE, P202_SPKI: SPKI, P202_SHOTS: SHOTS } = process.env;

const say = (good, text) => console.log((good ? '  PASS ' : '  FAIL ') + text);

(async () => {
  const config = load();
  const browser = await config.browser.playwright.chromium.launch({
    executablePath: config.browser.chromium,
    // The pass's own certificate, by its key; every other one is checked.
    args: ['--no-sandbox', '--disable-dev-shm-usage', '--ignore-certificate-errors-spki-list=' + SPKI],
  });
  const page = await (await browser.newContext({ viewport: { width: 1280, height: 1000 } })).newPage();
  const violations = [];
  page.on('console', (message) => {
    if (/Content Security Policy|postMessage/.test(message.text())) violations.push(message.text());
  });
  await page.goto(BASE + '/202-login.php');
  await page.fill('input[name=user_name]', USER);
  await page.fill('input[name=user_pass]', PASS);
  await Promise.all([page.waitForNavigation(), page.press('input[name=user_pass]', 'Enter')]);

  const campaign = CAMPAIGN;
  const places = [
    ['Home', '/202-account/', EXPECT],
    ['the campaign', '/tracking202/setup/aff_campaigns.php?edit_aff_campaign_id=' + campaign, EXPECT + ' for campaign ' + campaign],
    ['its own page', '/202-account/extension.php?extension=' + ID, EXPECT],
    ['its report', '/tracking202/analyze/extension.php?extension=' + ID, EXPECT],
    ['its settings', '/202-account/extensions.php?extension=' + ID, EXPECT],
  ];
  for (const [name, url, want] of places) {
    await page.goto(BASE + url, { waitUntil: 'domcontentloaded' });
    const outer = page.locator('iframe.p202-extension-frame').first();
    try {
      await outer.scrollIntoViewIfNeeded({ timeout: 10000 });
      const text = page.frameLocator('iframe.p202-extension-frame').first().frameLocator('#p202-extension').locator('#out');
      await text.filter({ hasText: want }).waitFor({ timeout: 15000 });
      say((await text.innerText()).trim() === want, name + ' shows "' + want + '"');
      const height = Number(await outer.getAttribute('height'));
      say(height === 80, name + ': the frame took the height asked for (' + height + ')');
    } catch (error) {
      say(false, name + ': ' + String(error.message).split('\n')[0]);
    }
    await page.screenshot({ path: path.join(SHOTS, name.replace(/ /g, '-') + '.png'), fullPage: true });
  }
  const menu = await page.locator('a[href*="extension.php?extension=' + ID + '"]').count();
  say(menu > 0, 'the menu names it');

  // The extension's page cannot read this install's: its cookies, or the page around it.
  await page.goto(BASE + '/202-account/extension.php?extension=' + ID);
  await page.frameLocator('iframe.p202-extension-frame').frameLocator('#p202-extension').locator('#out').filter({ hasText: EXPECT }).waitFor();
  const inner = page.frames().find((frame) => frame.url().startsWith(SERVICE));
  const reach = await inner.evaluate(() => {
    const tried = {};
    try { tried.parent = window.parent.document.title; } catch (error) { tried.parent = error.name; }
    try { window.top.location.href = 'https://elsewhere.example/'; tried.top = 'went'; } catch (error) { tried.top = error.name; }
    tried.cookies = document.cookie;
    return tried;
  });
  say(reach.parent === 'SecurityError' && reach.top === 'SecurityError' && reach.cookies === '', 'its page reads neither this install\'s pages nor its cookies, and moves neither');
  const outerFrame = page.frames().find((frame) => frame.url().includes('extension-frame.php'));
  const theme = page.frameLocator('iframe.p202-extension-frame').frameLocator('#p202-extension').locator('body.dark');
  await page.evaluate(() => document.documentElement.setAttribute('data-bs-theme', 'dark'));
  await theme.waitFor({ timeout: 5000 }).then(() => say(true, 'it follows the page into the dark theme'), () => say(false, 'it does not follow the dark theme'));
  const other = await outerFrame.evaluate(async () => {
    const frame = document.createElement('iframe');
    frame.src = 'https://my.tracking202.com/';
    const refused = new Promise((resolve) => document.addEventListener('securitypolicyviolation', (event) => resolve(event.violatedDirective)));
    document.body.append(frame);
    return Promise.race([refused, new Promise((resolve) => setTimeout(() => resolve('framed'), 5000))]);
  });
  say(other === 'frame-src', 'the policy refuses a frame of another origin');
  const unexpected = violations.filter((text) => !/https:\/\/(my|ads)\.tracking202\.com/.test(text));
  say(unexpected.length === 0, 'the pages kept to their policies' + (unexpected.length ? ': ' + unexpected[0] : ''));
  await browser.close();
})().catch((error) => {
  console.log('  FAIL ' + String(error.message || error).split('\n')[0]);
  process.exit(1);
});
