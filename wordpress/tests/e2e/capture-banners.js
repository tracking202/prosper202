// The real banner plugins, pressed as a shopper would: node capture-banners.js STORE PORT [banner]
// Each one named in the list below and present in the store's plugins folder is tried; the rest are named as not tried.
const assert = require('node:assert/strict');
const {open, php, sleep, touches, settings, visits} = require('./capture-lib.js');
const [store, port, only] = process.argv.slice(2);
const word = `ban${Date.now().toString(36)}`;

// yes and no: what to press. back: what to press to take a yes back. setup: what an owner does before the banner shows.
const BANNERS = {
  'cookie-law-info/cookie-law-info.php': {name: 'CookieYes', yes: '.cky-btn-accept', no: '.cky-btn-reject', back: ['.cky-btn-revisit', '.cky-modal .cky-btn-reject, .cky-btn-reject']},
  'cookie-notice/cookie-notice.php': {name: 'Cookie Notice', yes: '#cn-accept-cookie', no: '#cn-refuse-cookie', back: ['.cn-revoke-cookie', '#cn-refuse-cookie'], setup: `$o = get_option('cookie_notice_options') ?: []; $o['refuse_opt'] = true; $o['revoke_cookies'] = true; $o['revoke_cookies_opt'] = 'automatic'; update_option('cookie_notice_options', $o);`},
  'gdpr-cookie-compliance/moove-gdpr.php': {name: 'GDPR Cookie Compliance', yes: '.moove-gdpr-infobar-allow-all', no: null},
  'complianz-gdpr/complianz-gpdr.php': {name: 'Complianz', yes: '.cmplz-accept', no: '.cmplz-deny', back: ['.cmplz-manage-consent', '.cmplz-deny'], setup: `update_option('cmplz_wizard_completed_once', true); $o = (array) get_option('cmplz_options', []); $o['regions'] = ['eu']; update_option('cmplz_options', $o); file_put_contents(WPMU_PLUGIN_DIR . '/cap-cmplz.php', '<?php add_filter("cmplz_site_needs_cookiewarning", "__return_true");');`},
  'pressidium-cookie-consent/pressidium-cookie-consent.php': {name: 'Pressidium', yes: '#c-p-bn', no: '#c-s-bn', back: ['#cap-cc', '#s-rall-bn'], setup: `file_put_contents(WPMU_PLUGIN_DIR . '/cap-cc.php', '<?php add_action("wp_body_open", static function () { echo "<button id=cap-cc data-cc=c-settings>Cookies</button>"; });');`},
  'real-cookie-banner/index.php': {name: 'Real Cookie Banner', yes: 'a:has-text("Accept all")', no: 'a:has-text("Continue without consent")', setup: `wp_set_current_user(1); update_option('rcb-banner-active', true); DevOwl\\RealCookieBanner\\settings\\CookieGroup::getInstance()->ensureEssentialGroupCreated(); if (!get_posts(['post_type' => 'rcb-cookie', 'title' => 'Test Ads'])) { $id = wp_insert_post(['post_type' => 'rcb-cookie', 'post_status' => 'publish', 'post_title' => 'Test Ads', 'post_content' => 'Ads', 'meta_input' => ['provider' => 'Test', 'uniqueName' => 'test-ads', 'legalBasis' => 'consent']]); wp_set_object_terms($id, [(int) get_term_by('slug', 'marketing', 'rcb-cookie-group')->term_id], 'rcb-cookie-group'); } do_action('rest_api_init'); $q = new WP_REST_Request('PUT', '/real-cookie-banner/v1/revision/current'); $q->set_param('needs_retrigger', true); rest_do_request($q);`},
  'beautiful-and-responsive-cookie-consent/nsc_bar-cookie-consent.php': {name: 'Cookie Consent', yes: '.cc-allow', no: '.cc-deny', back: ['.cc-revoke', '.cc-deny'], setup: `update_option('nsc_bar_activate_banner', '1'); $o = json_decode(get_option('nsc_bar_bannersettings_json') ?: '{}', true); $o['type'] = 'opt-in'; update_option('nsc_bar_bannersettings_json', wp_json_encode($o));`},
};

(async () => {
  settings(store, {consent: 'auto', respect_gpc: false});
  const {browser, shopper} = await open(port);
  let failed = 0;
  let last = '';
  // One banner at a time: two would each be waited for.
  php(store, `update_option('active_plugins', array_values(array_diff(get_option('active_plugins'), ${JSON.stringify(Object.keys(BANNERS))})));`);
  for (const [file, banner] of Object.entries(BANNERS)) {
    if (only && !banner.name.includes(only)) continue;
    try {
      const made = php(store, `require_once ABSPATH . 'wp-admin/includes/plugin.php'; ${last ? `update_option('active_plugins', array_values(array_diff(get_option('active_plugins'), ['${last}'])));` : ''} if (!file_exists(WP_PLUGIN_DIR . '/${file}')) { echo 'MISSING'; } else { $r = activate_plugin('${file}'); echo is_wp_error($r) ? $r->get_error_message() : 'ON'; }`);
      if (made.includes('MISSING')) { console.log(`not tried ${banner.name}: not in this store`); continue; }
      last = file;
      if (banner.setup) php(store, banner.setup);
      await sleep(2200);
      for (const press of ['yes', 'no']) {
        if (!banner[press]) continue;
        const s = await shopper();
        const id = `${word}_${banner.name.replace(/\W/g, '')}_${press}`;
        const early = [];
        s.context.on('request', request => { const act = /wc-ajax=prosper202_(\w+)/.exec(request.url()); if (act) early.push(act[1]); });
        await s.page.goto(`/spring-sale/?gclid=${id}`);
        const button = s.page.locator(banner[press]).filter({visible: true}).first();
        await button.waitFor({state: 'visible', timeout: 10000});
        await sleep(1200);
        assert.deepEqual([early, await s.cookies()], [['seal'], {}], `${banner.name}: nothing kept before the answer`);
        const report = press === 'yes' ? visits(s.page) : sleep(2500);
        await button.click();
        await report;
        const rows = touches(store, id);
        assert.equal(rows.length, press === 'yes' ? 1 : 0, `${banner.name}: ${press}`);
        if (press === 'yes') assert.equal((await s.cookies()).prosper202_known.value, 'yes');
        else assert.deepEqual([early, await s.cookies()], [['seal'], {}]);
        if (press === 'yes' && banner.back) {
          // Another day, its own cookies long kept: the banner is opened again and refused. On the same page, since on
          // localhost Cookie Notice and Complianz keep their cookies for the first part of the path only.
          await sleep(1500);
          await s.page.goto('/spring-sale/');
          const forgotten = s.page.waitForResponse(/prosper202_forget/, {timeout: 15000});
          forgotten.catch(() => {});
          for (const selector of banner.back) {
            const next = s.page.locator(selector).filter({visible: true}).first();
            await next.waitFor({state: 'visible', timeout: 10000});
            await sleep(600);
            await next.click();
          }
          assert.equal((await forgotten).status(), 200, `${banner.name}: a yes taken back`);
          assert.deepEqual([await s.cookies(), touches(store, id).length], [{}, 0]);
        }
        assert.deepEqual(s.errors, []);
        await s.context.close();
      }
      console.log(`ok   ${banner.name}: waits, records on yes${banner.no ? ', drops on no' : ''}${banner.back ? ', forgets on a yes taken back' : ''}`);
    } catch (error) {
      failed++;
      console.log(`FAIL ${banner.name}: ${String(error.stack || error).split('\n').slice(0, 14).join('\n     ')}`);
    }
  }
  if (last) php(store, `require_once ABSPATH . 'wp-admin/includes/plugin.php'; update_option('active_plugins', array_values(array_diff(get_option('active_plugins'), ['${last}'])));`);
  await browser.close();
  process.exit(failed ? 1 : 0);
})().catch(error => { console.error(error); process.exit(1); });
