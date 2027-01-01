'use strict';

/*
 * Tests\Support\OfflineRun for the browser passes: the programs a pass starts
 * reach no host by name, and Chromium, which has its own resolver, is told to
 * find none but the instance's and this machine's.
 */

const PROXIES = ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy'];

/** Call before anything is started: children inherit it. */
function goOffline(env = process.env) {
  env.RES_OPTIONS = ((env.RES_OPTIONS || '') + ' attempts:0').trim();
  env.SYSTEMD_NSS_RESOLVE_NETWORK = env.SYSTEMD_NSS_RESOLVE_CACHE = '0';
  for (const name of PROXIES) {
    delete env[name];
    delete env[name.toUpperCase()];
  }
}

/** Chromium's arguments. @param {string} base the instance's URL */
function chromiumArgs(base) {
  const hosts = ['localhost', '127.0.0.1', '[::1]', new URL(base).hostname];
  return ['--no-proxy-server', '--host-resolver-rules=MAP * ~NOTFOUND , ' + hosts.map((host) => 'EXCLUDE ' + host).join(' , ')];
}

module.exports = { goOffline, chromiumArgs };
