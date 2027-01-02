// The consent plugins of WordPress.org with 10,000 stores or more, each alone and without the WP Consent API plugin:
// node capture-banners.js STORE PORT [a name, or several with commas]
// Four shoppers at each: one who says nothing, one who accepts, one who refuses, and one who takes a yes back. Then the
// same where the plugin allows until somebody refuses, if it can, and one shopper with the banner off in its settings. A plugin has to be in the store's plugins folder,
// switched off; what is not there is named as not tried. Prints the table that is in tests/README.md.
const assert = require('node:assert/strict');
const {open, php, sleep, touches, settings, visits} = require('./capture-lib.js');
const [store, port, only] = process.argv.slice(2);
const word = `ban${Date.now().toString(36)}`;

// By the plugin's file, with a word behind a # where it comes more than once.
// yes, no, back: what to press or to untick, one after another, to accept, to refuse and to take a yes back.
// setup: what an owner does before the banner shows, as PHP. It finds in $out whether to allow until somebody refuses.
// out: it can do that, and what is pressed otherwise then. off: what switches the banner off. theme: the one it needs.
// calls: what PHP calls it, where that is not its name. speaks: how Prosper202 reads it.
// kind, NOTICE: it only informs, and clicks are recorded as if it were not there. UNREAD: nothing tells its answers, so
// nothing is recorded. OUTSIDE: its banner comes from its maker's server, which no test asks, so only that the click
// waits for it can be seen; its id is made up.
const NOTICE = 'notice';
const UNREAD = 'unread';
const OUTSIDE = 'outside';
const option = (name, values) => `$o = get_option('${name}'); $o = is_array($o) ? $o : []; foreach (${values} as $k => $v) { $o[$k] = $v; } update_option('${name}', $o);`;
const inHead = code => `file_put_contents(WPMU_PLUGIN_DIR . '/cap-banner.php', '<?php ${code.replace(/'/g, '"')}');`;
/** Real Cookie Banner with one service for ads, in a group of this name, or one for statistics, and maybe this plugin itself. */
const services = ({ads = '', statistics = false, own = false}) => `${inHead(`add_action('wp_body_open', static function () { echo do_shortcode('[rcb-consent type=revoke tag=a text=Undo]'); });`)}
  wp_set_current_user(1); update_option('rcb-banner-active', true); DevOwl\\RealCookieBanner\\settings\\CookieGroup::getInstance()->ensureEssentialGroupCreated();
  $groups = []; foreach (get_terms(['taxonomy' => 'rcb-cookie-group', 'hide_empty' => false, 'orderby' => 'term_id']) as $term) { $groups[] = $term; }
  $group = static function ($slugs) use ($groups) { foreach ($groups as $term) { if (in_array($term->slug, $slugs, true)) { return $term; } } };
  $for_ads = $group(['marketing', 'markedsfoering', 'markedsforing']);
  ${ads ? `wp_update_term($for_ads->term_id, 'rcb-cookie-group', ['name' => '${ads}', 'slug' => sanitize_title('${ads}')]);` : ''}
  foreach (get_posts(['post_type' => 'rcb-cookie', 'numberposts' => -1]) as $old) { if (preg_match('/^(Test|Prosper202)/', $old->post_title)) { wp_delete_post($old->ID, true); } }
  foreach ([${ads ? "'Test Ads' => $for_ads, " : ''}${statistics ? "'Test Statistics' => $group(['statistics']), " : ''}${own ? "'Prosper202' => $for_ads" : ''}] as $title => $term) { $id = wp_insert_post(['post_type' => 'rcb-cookie', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => 'x', 'meta_input' => ['provider' => 'Test', 'uniqueName' => sanitize_title($title), 'legalBasis' => 'consent']]); wp_set_object_terms($id, [$term->term_id], 'rcb-cookie-group'); }
  do_action('rest_api_init'); $q = new WP_REST_Request('PUT', '/real-cookie-banner/v1/revision/current'); $q->set_param('needs_retrigger', true); rest_do_request($q);`;
const BANNERS = {
  'complianz-gdpr/complianz-gpdr.php': {name: 'Complianz', speaks: 'own cookie', yes: ['.cmplz-accept'], no: ['.cmplz-deny'], back: ['.cmplz-manage-consent', '.cmplz-deny'], out: {no: ['#cap-deny'], back: ['#cap-deny']},
    setup: `update_option('cmplz_wizard_completed_once', true); ${option('cmplz_options', `['regions' => [$out ? 'us' : 'eu']]`)} ${inHead(`add_filter('cmplz_site_needs_cookiewarning', '__return_true'); add_action('wp_body_open', static function () { echo '<button id=cap-deny class=cmplz-deny style=display:block!important>Do not sell my data</button>'; });`)}`},
  'cookie-law-info/cookie-law-info.php': {name: 'CookieYes', speaks: 'own cookie, its script', yes: ['.cky-btn-accept'], no: ['.cky-btn-reject'], back: ['.cky-btn-revisit', '.cky-modal .cky-btn-reject, .cky-btn-reject'],
    setup: `global $wpdb; $wpdb->query("UPDATE {$wpdb->prefix}cky_banners SET status = (slug LIKE '" . ($out ? 'ccpa' : 'gdpr') . "%'), banner_default = status"); $wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE '%cky%transient%' OR option_name LIKE '%transient%cky%' OR option_name = 'cky_banner_template'");`,
    out: {yes: null, no: ['.cky-btn-do-not-sell', '#ckyCCPAOptOut', '.cky-btn-confirm'], back: null}},
  'cookie-notice/cookie-notice.php': {name: 'Cookie Notice', speaks: 'own cookie', yes: ['#cn-accept-cookie'], no: ['#cn-refuse-cookie'], back: ['.cn-revoke-cookie', '#cn-refuse-cookie'],
    setup: option('cookie_notice_options', `['refuse_opt' => true, 'revoke_cookies' => true, 'revoke_cookies_opt' => 'automatic']`)},
  'cookieadmin/cookieadmin.php': {name: 'CookieAdmin', speaks: 'own cookie', yes: ['#cookieadmin_accept_button'], no: ['#cookieadmin_reject_button']},
  'gdpr-cookie-compliance/moove-gdpr.php': {name: 'GDPR Cookie Compliance', speaks: 'own cookie', yes: ['.moove-gdpr-infobar-allow-all'], no: ['.moove-gdpr-infobar-reject-btn'], back: ['#moove_gdpr_save_popup_settings_button', '.moove-gdpr-modal-reject-all'],
    setup: option('moove_gdpr_plugin_settings', `['moove_gdpr_reject_button_enable' => 1, 'moove_gdpr_floating_button_enable' => 1, 'moove_gdpr_reject_all_button_enable' => 1]`)},
  'wpconsent-cookies-banner-privacy-suite/wpconsent.php': {name: 'WPConsent', speaks: 'own cookie', yes: ['#wpconsent-accept-all'], no: ['#wpconsent-cancel-all'], back: ['#wpconsent-consent-floating', 'untick #cookie-category-marketing', '.wpconsent-save-preferences'], out: true,
    setup: `$c = wpconsent()->cookies; if (!get_posts(['post_type' => 'wpconsent_cookie', 'title' => 'Test Ads'])) { $c->add_cookie('test_ads', 'Test Ads', 'Ads', $c->get_categories()['marketing']['id']); $c->clear_cookies_cache(); } wpconsent()->settings->bulk_update_options(['enable_consent_banner' => 1, 'enable_consent_floating' => 1, 'default_allow' => $out ? 1 : 0]);`, off: `wpconsent()->settings->bulk_update_options(['enable_consent_banner' => 0, 'default_allow' => 0]);`},
  'real-cookie-banner/index.php': {name: 'Real Cookie Banner', speaks: 'its script', yes: ['a:has-text("Accept all")'], no: ['a:has-text("Continue without consent")'], back: ['#rcb-sc-link-revoke'],
    setup: services({ads: 'Marketing'}), off: `update_option('rcb-banner-active', false);`},
  'real-cookie-banner/index.php#danish': {name: 'Real Cookie Banner, set up in Danish', calls: 'Real Cookie Banner', speaks: 'its script', yes: ['a:has-text("Accept all")'], no: ['a:has-text("Continue without consent")'], back: ['#rcb-sc-link-revoke'],
    setup: services({ads: 'Markedsføring'})},
  'real-cookie-banner/index.php#statistics': {name: 'Real Cookie Banner, nothing for ads in it', calls: 'Real Cookie Banner', speaks: 'its script', kind: UNREAD, yes: ['a:has-text("Accept all")'], no: ['a:has-text("Continue without consent")'],
    setup: services({statistics: true})},
  'real-cookie-banner/index.php#own': {name: 'Real Cookie Banner, Prosper202 as a service', calls: 'Real Cookie Banner', speaks: 'its script', yes: ['a:has-text("Accept all")'], no: ['a:has-text("Continue without consent")'], back: ['#rcb-sc-link-revoke'],
    setup: services({statistics: true, own: true})},
  'surecookie/surecookie.php': {name: 'SureCookie', speaks: 'own cookie, its script', yes: ['.surecookie-accept-all-btn'], no: ['.surecookie-decline-btn'], back: ['#cap-cc', '.surecookie-btn-outline-secondary'], out: {yes: null, back: null},
    setup: `${inHead(`add_action('wp_body_open', static function () { echo '<button id=cap-cc>Cookies</button>'; });`)} ${option('surecookie_settings', `['consent_model' => $out ? 'opt-out' : 'opt-in', 'reconsent_custom_selectors' => '#cap-cc']`)}`},
  'beautiful-and-responsive-cookie-consent/nsc_bar-cookie-consent.php': {name: 'Cookie Consent', speaks: 'own cookie', yes: ['.cc-allow'], no: ['.cc-deny'], back: ['.cc-revoke', '.cc-deny'], out: true,
    setup: `update_option('nsc_bar_activate_banner', '1'); $o = json_decode(get_option('nsc_bar_bannersettings_json') ?: '{}', true); $o['type'] = $out ? 'opt-out' : 'opt-in'; update_option('nsc_bar_bannersettings_json', wp_json_encode($o));`, off: `update_option('nsc_bar_activate_banner', '0');`},
  'beautiful-and-responsive-cookie-consent/nsc_bar-cookie-consent.php#purposes': {name: 'Cookie Consent, by purpose', calls: 'Cookie Consent', speaks: 'own cookie', yes: ['.cc-allowall'], no: ['.cc-savesettings'], back: ['.cc-revoke', 'label:has(#nsc_bar_input_switchmarketing)', '.cc-savesettings'],
    setup: `update_option('nsc_bar_activate_banner', '1'); $o = json_decode(get_option('nsc_bar_bannersettings_json') ?: '{}', true); $o['type'] = 'detailedRev'; $o['cookietypes'] = [['label' => 'Technical', 'checked' => 'checked', 'disabled' => 'disabled', 'cookie_suffix' => 'tech'], ['label' => 'Marketing', 'checked' => '', 'disabled' => '', 'cookie_suffix' => 'marketing']]; update_option('nsc_bar_bannersettings_json', wp_json_encode($o));`},
  'blocksy-companion/blocksy-companion.php': {name: 'Blocksy', theme: 'blocksy', speaks: 'own cookie', yes: ['.ct-cookies-accept-button'], no: ['.ct-cookies-decline-button'],
    setup: `update_option('blocksy_active_extensions', ['cookies-consent']);`},
  'asesor-cookies-para-la-ley-en-espana/plugin.php': {name: 'Asesor de Cookies', speaks: 'own cookie', yes: ['[data-cdp-cookies-accept-all]'], no: ['[data-cdp-cookies-reject]'], back: ['[data-cdp-cookies-open-preferences]', '[data-cdp-cookies-reject]']},
  'pressidium-cookie-consent/pressidium-cookie-consent.php': {name: 'Pressidium', speaks: 'own cookie', yes: ['#c-p-bn'], no: ['#c-s-bn'], back: ['#cap-cc', '#s-rall-bn'],
    setup: inHead(`add_action('wp_body_open', static function () { echo '<button id=cap-cc data-cc=c-settings>Cookies</button>'; });`)},
  'cookies-and-content-security-policy/cookies-and-content-security-policy.php': {name: 'Cookies and Content Security Policy', speaks: 'own cookie', yes: ['.modal-cacsp-btn-accept'], no: ['.modal-cacsp-btn-settings', '.modal-cacsp-btn-save'], back: ['#cap-cc', '.modal-cacsp-toggle-switch-active:has-text("Marketing")', '.modal-cacsp-btn-save'],
    setup: `${inHead(`add_action('wp_body_open', static function () { echo '<a id=cap-cc href=#cookiesAndContentPolicySettings>Cookies</a>'; });`)} update_option('cacsp_option_actived', 'true');`, off: `update_option('cacsp_option_actived', '');`},
  'gdpr-cookie-consent/gdpr-cookie-consent.php': {name: 'WP Cookie Consent', speaks: 'own cookie', yes: ['#cookie_action_accept_all'], no: ['#cookie_action_reject'], back: ['#gdpr-cookie-consent-show-again', '#cookie_action_reject'],
    setup: option('GDPRCookieConsent-9.0', `['cookie_usage_for' => 'gdpr', 'is_on' => true]`), off: option('GDPRCookieConsent-9.0', `['is_on' => false]`)},
  'adapta-rgpd/adapta-rgpd.php': {name: 'Adapta RGPD', speaks: 'own cookie', yes: ['#cookies-eu-accept'], no: ['#cookies-eu-reject'], back: ['#cookies-eu-banner-closed', '#cookies-eu-reject'],
    setup: `foreach (['option-cookies', 'cookies-sticky-button'] as $name) { adaptargpd()->argpd_settings->update_setting($name, 1); }`, off: `adaptargpd()->argpd_settings->update_setting('option-cookies', 0);`},
  'eu-cookies-bar/eu-cookies-bar.php': {name: 'EU Cookies Bar', speaks: 'own cookie', yes: ['.eu-cookies-bar-cookies-bar-button-accept'], no: ['.eu-cookies-bar-cookies-bar-button-decline'],
    setup: option('eu_cookies_bar_params', `['enable' => 1, 'cookies_bar_show_button_decline' => 1]`), off: option('eu_cookies_bar_params', `['enable' => '']`)},
  'wp-seopress/seopress.php': {name: 'SEOPress', speaks: 'own cookie', yes: ['#seopress-user-consent-accept'], no: ['#seopress-user-consent-close'], back: ['#seopress-user-consent-edit', '#seopress-user-consent-close'],
    setup: `${option('seopress_toggle', `['toggle-google-analytics' => '1']`)} ${option('seopress_google_analytics_option_name', `['seopress_google_analytics_disable' => '1', 'seopress_google_analytics_enable' => '1', 'seopress_google_analytics_ga4' => 'G-XXXXXXXXXX', 'seopress_google_analytics_opt_out_edit_choice' => '1']`)}`, off: option('seopress_google_analytics_option_name', `['seopress_google_analytics_disable' => '']`)},
  'wp-slimstat/wp-slimstat.php': {name: 'SlimStat', speaks: 'own cookie', yes: ['.slimstat-gdpr-accept'], no: ['.slimstat-gdpr-deny'],
    setup: option('slimstat_options', `['gdpr_enabled' => 'on', 'use_slimstat_banner' => 'on', 'consent_integration' => 'slimstat_banner']`), off: option('slimstat_options', `['gdpr_enabled' => 'off']`)},
  // Without the WP Consent API its own banner stands in, and its settings still say that it has none.
  'wp-slimstat/wp-slimstat.php#instead': {name: 'SlimStat, set to follow the WP Consent API', calls: 'SlimStat', speaks: 'own cookie', yes: ['.slimstat-gdpr-accept'], no: ['.slimstat-gdpr-deny'],
    setup: option('slimstat_options', `['gdpr_enabled' => 'on', 'use_slimstat_banner' => 'off', 'consent_integration' => 'wp_consent_api']`)},
  'king-addons/king-addons.php': {name: 'King Addons', speaks: 'own cookie', yes: ['.king-addons-cookie-consent__btn--primary'], no: ['.king-addons-cookie-consent__btn--secondary'],
    setup: `${inHead(`require_once WP_PLUGIN_DIR . '/elementor/elementor.php';`)} ${option('king_addons_cookie_consent_options', `['enabled' => true]`)}`, off: option('king_addons_cookie_consent_options', `['enabled' => false]`)},
  'gdpr-framework/gdpr-framework.php': {name: 'GDPR Framework', kind: UNREAD, yes: ['.cc-allow'], no: ['.cc-deny'], setup: `update_option('gdpr_enable_popup', '1');`, off: `update_option('gdpr_enable_popup', '');`},
  'gdpr/gdpr.php': {name: 'GDPR', kind: UNREAD, yes: ['.gdpr-agreement'], off: `update_option('gdpr_enable_privacy_bar', '');`, setup: `update_option('gdpr_enable_privacy_bar', '1');`},
  'shapepress-dsgvo/sp-dsgvo.php': {name: 'WP DSGVO Tools', kind: UNREAD, yes: ['.sp-dsgvo-privacy-btn-accept-all'], setup: `SPDSGVOSettings::set('cookie_notice_display', 'policy_popup'); SPDSGVOSettings::set('force_cookie_info', '1');`, off: `SPDSGVOSettings::set('cookie_notice_display', 'none');`},
  'cookie-bar/cookie-bar.php': {name: 'Cookie Bar', kind: NOTICE, yes: ['#euCookieAcceptWP']},
  'wf-cookie-consent/wf-cookie-consent.php': {name: 'WF Cookie Consent', kind: NOTICE, yes: ['#cookieChoiceDismiss']},
  'jetpack/jetpack.php': {name: 'Jetpack', kind: NOTICE, yes: ['#eu-cookie-law .accept'],
    setup: `${inHead(`add_filter('jetpack_offline_mode', '__return_true'); add_action('wp_footer', static function () { the_widget('Jetpack_EU_Cookie_Law_Widget'); }, 5);`)} update_option('jetpack_active_modules', ['widgets']);`},
  'themeisle-companion/themeisle-companion.php': {name: 'Orbit Fox', kind: NOTICE, yes: ['#obfx-accept-cookie-policy'],
    setup: `update_option('obfx_data', ['module_status' => ['policy-notice' => ['active' => 1]], 'module_settings' => ['policy-notice' => ['enable_policy_notice' => '1']]]);`},
  'branda-white-labeling/ultimate-branding.php': {name: 'Branda', kind: NOTICE, yes: ['.ub-cn-set-cookie'],
    setup: `update_option('ultimatebranding_activated_modules', ['front-end/cookie-notice.php' => 'yes']);`},
  'tag-manager-header-body-footer/index.php': {name: 'Infinity23', kind: NOTICE, yes: ['.infinity23-privacy-bar-btn'],
    setup: `infinity23_update_option('include_exclude_plugins', '{"privacy_policy":1}'); infinity23_update_option('privacy_policy_activate_code', 1);`},
  'cookiebot/cookiebot.php': {name: 'Cookiebot', kind: OUTSIDE, setup: `update_option('cookiebot-cbid', '00000000-1111-2222-3333-4444aaaabbbb');`},
  'iubenda-cookie-law-solution/iubenda_cookie_solution.php': {name: 'iubenda', kind: OUTSIDE},
  'uk-cookie-consent/uk-cookie-consent.php': {name: 'Termly', kind: OUTSIDE},
  'cookiez/cookiez.php': {name: 'Cookiez', kind: OUTSIDE},
  'cookie-script-com/index.php': {name: 'CookieScript', calls: '', kind: OUTSIDE, setup: `update_option('cookie_script_item_src', 'https://cdn.cookie-script.com/s/0123456789abcdef0123456789abcdef.js'); update_option('cookie_script_with_plan_script_added', 1);`},
  'auto-terms-of-service-and-privacy-policy/auto-terms-of-service-privacy-policy.php': {name: 'TermsFeed', kind: OUTSIDE, setup: `update_option('wpautoterms_cc_enabled', '1');`, off: `update_option('wpautoterms_cc_enabled', '');`},
  'tarteaucitronjs/tarteaucitron.php': {name: 'tarteaucitron', kind: OUTSIDE, setup: `update_option('tarteaucitronUUID', '0123456789abcdef0123456789abcdef01234567'); update_option('tarteaucitronToken', '0123456789abcdef0123456789abcdef01234567');`, off: `update_option('tarteaucitronUUID', '');`},
  'legalblink-for-aruba/legalblink-for-aruba.php': {name: 'LegalBlink', kind: OUTSIDE, setup: `update_option('lbfa_cookie_banner_enabled', true);`, off: `update_option('lbfa_cookie_banner_enabled', false);`},
};

// What the plugin's own PHP would do with each browser: [the banner it sees, whether an order may use the click].
const TELL = `<?php add_action('wp_loaded', static function () { if (isset($_GET['cap_state'])) { $c = 'Prosper202\\\\OrderAttribution\\\\Capture\\\\Consent'; wp_send_json(array($c::banner(), $c::allowed())); } });`;

const plugins = code => php(store, `require_once ABSPATH . 'wp-admin/includes/plugin.php'; ${code}`);
/** One banner at a time: two would each be waited for. */
const onlyThis = file => plugins(`if (file_exists(WPMU_PLUGIN_DIR . '/cap-banner.php')) { unlink(WPMU_PLUGIN_DIR . '/cap-banner.php'); } update_option('active_plugins', array_values(array_diff(get_option('active_plugins'), ${JSON.stringify(Object.keys(BANNERS).map(key => key.split('#')[0]))}, ['wp-consent-api/wp-consent-api.php']))); ${file ? `if (!file_exists(WP_PLUGIN_DIR . '/${file}')) { echo 'MISSING'; } else { $r = activate_plugin('${file}'); echo is_wp_error($r) ? $r->get_error_message() : 'ON ' . get_plugin_data(WP_PLUGIN_DIR . '/${file}', false, false)['Version']; }` : ''}`);

/** Its banner is off in its own settings: nobody is shown one, and nobody is waited for. */
async function silent(base, banner) {
  const s = await base.shopper();
  const id = `${word}x${banner.name.replace(/\W/g, '')}xoffx`;
  await Promise.all([visits(s.page), s.page.goto(`/spring-sale/?gclid=${id}`)]);
  await sleep(1500);
  const buttons = [...banner.yes || [], ...banner.no || []];
  if (buttons.length) assert.equal(await s.page.locator(buttons.join(', ')).filter({visible: true}).count(), 0, 'no banner to see');
  const [asks, mayUse] = await (await s.context.request.get('/spring-sale/?cap_state=1')).json();
  assert.deepEqual([asks, mayUse, touches(store, id).length, s.errors], ['', true, 1, []]);
  await s.context.close();
  return 'recorded';
}

/** One shopper at one banner. Answers what became of the click, in a word for the table. */
async function shop(base, banner, mode, who) {
  const s = await base.shopper();
  const id = `${word}x${banner.name.replace(/\W/g, '')}x${mode}x${who}x`;
  const sent = [];
  s.context.on('request', request => { const act = /wc-ajax=prosper202_(\w+)/.exec(request.url()); if (act) sent.push(act[1]); });
  const press = async selectors => {
    for (const step of selectors) {
      const selector = step.replace(/^untick /, '');
      if (selector !== step) { await s.page.locator(selector).uncheck({force: true}); continue; }
      const button = s.page.locator(selector).filter({visible: true}).first();
      await button.waitFor({state: 'visible', timeout: 15000});
      await sleep(800);
      await button.click();
    }
  };
  const state = async () => (await s.context.request.get('/spring-sale/?cap_state=1')).json();
  const isFree = mode === 'out' || banner.kind === NOTICE;
  await s.page.goto(`/spring-sale/?gclid=${id}`);
  const first = (who === 'no' ? banner.no : banner.yes || banner.no || [])[0];
  if (first) await s.page.locator(first).filter({visible: true}).first().waitFor({state: 'visible', timeout: 15000});
  await sleep(2500);
  const kept = async () => [touches(store, id).length, Object.keys(await s.cookies()).length > 0, (await state())[1]];
  // Some open the page anew after a no, which hides the answer to what this one asked for.
  const untilGone = async () => { for (let i = 0; i < 10 && (await kept())[1]; i++) await sleep(1000); };
  assert.equal((await state())[0], banner.kind === NOTICE ? '' : 'calls' in banner ? banner.calls : banner.name, 'what Prosper202 calls it');
  const before = await kept();
  assert.deepEqual(before, isFree ? [1, true, true] : [0, false, false], `${who}: before an answer`);
  if (who === 'none') {
    await s.page.goto('/shop/');
    await sleep(2500);
    assert.deepEqual(await kept(), before, 'none: on the next page');
    return isFree ? 'recorded' : 'waits';
  }
  const isYes = who !== 'no' && banner.kind !== UNREAD;
  const report = isYes && !isFree ? visits(s.page) : sleep(3000);
  await press(who === 'no' ? banner.no : banner.yes);
  await report;
  await sleep(600);
  if (who === 'no') await untilGone();
  assert.deepEqual(await kept(), isYes ? [1, true, true] : [0, false, false], who === 'no' ? 'after a no' : 'after a yes');
  if (isYes && banner.kind !== NOTICE) assert.equal((await s.cookies()).prosper202_known.value, 'yes');
  if (!isYes && !isFree) assert.deepEqual([...new Set(sent)], ['seal'], `${who}: nothing but the sealing`);
  if (who === 'back') {
    // Another day, its own cookies long kept. On the same page, since on localhost some banners keep their cookies for the
    // first part of the path only.
    await sleep(1500);
    await s.page.goto('/spring-sale/');
    await press(banner.back);
    await untilGone();
    assert.deepEqual(await kept(), [0, false, false], 'after a yes was taken back');
  }
  assert.deepEqual(s.errors, []);
  await s.context.close();
  return who === 'back' ? 'deleted' : isYes ? 'recorded' : isFree ? 'deleted' : banner.kind === UNREAD && who === 'yes' ? 'never recorded' : 'not recorded';
}

(async () => {
  settings(store, {consent: 'auto', respect_gpc: false});
  // Another test that was cut short may have left its made-up settings.
  assert.equal(php(store, `echo implode(' ', array_map('basename', preg_grep('/cap-(tell|banner)/', glob(WPMU_PLUGIN_DIR . '/cap-*.php'), PREG_GREP_INVERT)));`).trim(), '', 'left in mu-plugins');
  php(store, `file_put_contents(WPMU_PLUGIN_DIR . '/cap-tell.php', base64_decode('${Buffer.from(TELL).toString('base64')}'));`);
  const base = await open(port);
  const theme = php(store, 'echo get_stylesheet();').trim().split('\n').pop();
  const wear = name => php(store, `if (get_stylesheet() !== '${name}') { switch_theme('${name}'); }`);
  const table = [];
  let failed = 0;
  for (const [key, entry] of Object.entries(BANNERS)) {
    let banner = entry;
    if (only && !only.split(',').some(name => banner.name.startsWith(name))) continue;
    wear(banner.theme || theme);
    const made = onlyThis(key.split('#')[0]);
    if (made.includes('MISSING')) { console.log(`not tried ${banner.name}: not in this store`); continue; }
    const version = (/ON (\S+)/.exec(made) || [])[1];
    if (!version) { failed++; console.log(`FAIL ${banner.name}: not switched on: ${made}`); continue; }
    for (const mode of banner.out ? ['in', 'out'] : ['in']) {
      banner = mode === 'out' ? {...entry, ...entry.out} : entry;
      if (banner.setup) php(store, `$out = ${mode === 'out'}; ${banner.setup}`);
      await sleep(2200);
      const shoppers = banner.kind === OUTSIDE ? ['none'] : ['none', 'yes', 'no', 'back'].filter(who => who === 'none' || banner[who]);
      const got = await Promise.all(shoppers.map(who => shop(base, banner, mode, who).then(said => [who, said], error => {
        failed++;
        console.log(`FAIL ${banner.name}, ${mode}, ${who}: ${String(error.stack || error).split('\n').slice(0, 14).join('\n     ')}`);
        return [who, 'FAILED'];
      })));
      const said = Object.fromEntries(got);
      const row = [banner.name, version, mode === 'out' ? 'allows until refused' : banner.kind === NOTICE ? 'only informs' : 'asks first', banner.kind === UNREAD ? 'not read' : banner.speaks || '-', said.none, said.yes || '-', said.no || '-', said.back || '-'];
      table.push(row);
      console.log(row.join(' | '));
    }
    if (entry.off) {
      php(store, entry.off);
      await sleep(2200);
      const said = await silent(base, entry).catch(error => { failed++; console.log(`FAIL ${entry.name}, off: ${String(error.stack || error).split('\n').slice(0, 14).join('\n     ')}`); return 'FAILED'; });
      table.push([entry.name, version, 'off in its own settings', '-', said, '-', '-', '-']);
      console.log(table[table.length - 1].join(' | '));
    }
  }
  onlyThis('');
  wear(theme);
  php(store, `foreach (['cap-tell.php', 'cap-banner.php'] as $f) { if (file_exists(WPMU_PLUGIN_DIR . '/' . $f)) { unlink(WPMU_PLUGIN_DIR . '/' . $f); } }`);
  await base.browser.close();
  console.log(`\n| Plugin | Version | It | Read by | Says nothing | Accepts | Refuses | Takes a yes back |\n|---|---|---|---|---|---|---|---|\n${table.map(row => `| ${row.join(' | ')} |`).join('\n')}`);
  process.exit(failed ? 1 : 0);
})().catch(error => { console.error(error); process.exit(1); });
