// Starts a test's browser so that it reaches the stores on this machine and nobody else, and fails where it would not.
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const playwright = (() => {
  try { return require(process.env.P202_PLAYWRIGHT || 'playwright'); } catch { return require(path.join(execFileSync('npm', ['root', '-g'], {encoding: 'utf8'}).trim(), 'playwright')); }
})();

// A proxy that is not there, for every other address. --no-proxy-server is not enough: with a resolver rule that lets
// 127.0.0.1 through, Chromium still takes the proxy the environment names when that is on this machine.
const NOWHERE = {server: 'http://127.0.0.1:9', bypass: 'localhost,127.0.0.1,*.localhost,partner.example'};
const RULES = '--host-resolver-rules=MAP partner.example 127.0.0.1, MAP *.localhost 127.0.0.1, MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1';
let isProven = false;

/** P202_BROWSER_SERVER: where a Playwright server of the same version has the browser (tests/bed/browsers.sh). */
async function start(name = 'chromium', options = {}) {
  const how = {...options, proxy: NOWHERE, ...(name === 'chromium' ? {args: [...(options.args || []), RULES]} : {})};
  const browser = process.env.P202_BROWSER_SERVER
    ? await playwright[name].connect(process.env.P202_BROWSER_SERVER, {headers: {'x-playwright-launch-options': JSON.stringify(how)}})
    : await playwright[name].launch(how);
  if (!isProven) {
    const page = await browser.newPage();
    const answer = await page.goto('https://example.com/', {timeout: 15000}).then(() => true, () => false);
    await page.close();
    if (answer) {
      await browser.close();
      throw new Error('This browser reaches the internet, which no test may.');
    }
    isProven = true;
  }
  return browser;
}

module.exports = {start, NOWHERE};
