// Records the ad click that brought this visitor: works on cached pages, waits for consent, never breaks the page.
// Printed in the page's head by Capture\Script, which strips these comments. ES5, no dependencies.
(function (win, doc, cfg) {
  'use strict';
  var HELD = 7 * 86400;
  var CLICK = 'prosper202_click' + cfg.suffix;
  var KNOWN = 'prosper202_known' + cfg.suffix;
  var FRAGMENT = /^#prosper202-([\w-]{20,4000})$/;
  var nav = win.navigator || {};
  // The click this page is holding: the page's own query, its time, path and referring host.
  var click = null;
  // True once this page will not hold or record anything more.
  var isDone = false;
  var tries = 0;

  // A shop's page matters more than a click: whatever fails here fails silently.
  function safe(work) {
    return function () {
      try { return work.apply(this, arguments); } catch (e) {}
    };
  }

  function decode(text) {
    try { return decodeURIComponent(text.replace(/\+/g, ' ')); } catch (e) { return text; }
  }

  function form(pattern, flags) {
    return new RegExp('^(' + pattern + ')$', flags);
  }

  function seconds() {
    return Math.floor(new Date().getTime() / 1000);
  }

  function cookies() {
    var all = (doc.cookie || '').split('; ');
    for (var i = 0; i < all.length; i++) {
      var at = all[i].indexOf('=');
      all[i] = at < 0 ? all[i] + '=' : all[i].slice(0, at + 1) + decode(all[i].slice(at + 1));
    }
    return ('; ' + all.join('; ') + ';').replace(/[\r\n]/g, ' ');
  }

  function cookie(name) {
    var found = ('; ' + doc.cookie).split('; ' + name + '=');
    return found.length > 1 ? found[1].split(';')[0] : '';
  }

  function setCookie(value, keep) {
    doc.cookie = CLICK + '=' + value + '; max-age=' + keep + '; path=' + cfg.path + (cfg.domain ? '; domain=' + cfg.domain : '') + '; samesite=lax' + (win.location.protocol === 'https:' ? '; secure' : '');
  }

  function random() {
    var bytes = new Uint8Array(16);
    var text = '';
    win.crypto.getRandomValues(bytes);
    for (var i = 0; i < 16; i++) { text += (bytes[i] + 256).toString(16).slice(1); }
    return text;
  }

  // --- The click -----------------------------------------------------------------------------------------------

  // The known parts of a query string, as they came, click ids first so that a length limit cuts the rest. Reads as PHP's
  // ClickParams::parse() does: the first usable value of each name. Null when nothing in it is worth recording.
  function known(query, needsId) {
    var ids = [];
    var rest = [];
    var counts = false;
    var got = {};
    var parts = query.replace(/^\?/, '').split(/&(?:amp;)*|[?](?=[a-z_]+=)/i);
    for (var i = 0; i < parts.length; i++) {
      var at = parts[i].indexOf('=');
      var name = at > 0 ? decode(parts[i].slice(0, at)).toLowerCase() : '';
      var kind = cfg.names[name];
      if (typeof kind !== 'number' || got['=' + name] || !isUsable(kind, parts[i].slice(at + 1))) { continue; }
      got['=' + name] = 1;
      (kind === 1 ? ids : rest).push(parts[i]);
      counts = counts || kind === 1 || kind > 1 && !needsId;
    }
    rest = ids.concat(rest);
    rest.hasId = ids.length > 0;
    return counts ? rest : null;
  }

  function isUsable(kind, text) {
    var isId = kind === 1 || kind === 4;
    try { text = decodeURIComponent(isId ? text : text.replace(/\+/g, ' ')); } catch (e) { if (isId) { return false; } }
    text = text.replace(/[\x00-\x1f\x7f]+/g, ' ').replace(/^\s+|\s+$/g, '');
    return text !== '' && text.length <= (isId ? 1000 : 2000) && !form(cfg.forms[2], 'i').test(text) && (!isId || form(cfg.forms[0]).test(text)) && (kind !== 3 || form(cfg.forms[1]).test(text));
  }

  function fromAddress() {
    var host = (/^https?:\/\/([^\/?#]+)/.exec(doc.referrer) || [])[1] || '';
    // A tagged link between the store's own pages is not an arrival, nor is going back to or reloading a tagged page.
    var opened = win.performance && win.performance.getEntriesByType && win.performance.getEntriesByType('navigation')[0];
    var isAgain = opened && /^(back_forward|reload)$/.test(opened.type) && cookie(KNOWN) !== '';
    var parts = known(win.location.search, isAgain || host === win.location.host);
    return parts && { parts: parts, at: seconds(), path: win.location.pathname, ref: host };
  }

  // Carried here by the previous page while it waited for an answer. Taken out of the address at once.
  function fromFragment() {
    var found = FRAGMENT.exec(win.location.hash);
    if (!found) { return null; }
    win.history.replaceState(win.history.state, '', win.location.pathname + win.location.search);
    var text = unarmour(found[1]);
    var at = /(?:^|&)prosper202_at=(\d{9,11})(?:&|$)/.exec(text);
    var path = /(?:^|&)prosper202_path=([^&]*)/.exec(text);
    var ref = /(?:^|&)prosper202_ref=([^&]*)/.exec(text);
    var parts = known(text);
    return at && parts && seconds() - at[1] < HELD ? { parts: parts, at: +at[1], path: decode(path ? path[1] : ''), ref: decode(ref ? ref[1] : '') } : null;
  }

  function pack(held, max) {
    var text = 'prosper202_at=' + held.at + '&prosper202_path=' + encodeURIComponent(held.path.slice(0, 300)) + '&prosper202_ref=' + encodeURIComponent(held.ref);
    for (var i = 0; i < held.parts.length; i++) {
      if (text.length + held.parts[i].length < max) { text += '&' + held.parts[i]; }
    }
    return text;
  }

  function armour(text) {
    return win.btoa(text).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }

  function unarmour(value) {
    return win.atob(value.replace(/-/g, '+').replace(/_/g, '/'));
  }

  // --- Telling the store ---------------------------------------------------------------------------------------

  function post(action, body, then) {
    var url = cfg.url.replace('%%endpoint%%', action);
    var type = 'application/x-www-form-urlencoded';
    if (win.fetch) {
      win.fetch(url, { method: 'POST', body: body, headers: { 'Content-Type': type }, credentials: 'same-origin', keepalive: true, cache: 'no-store' })
        .then(function (answer) { return answer.json(); })
        .then(safe(then), function () {});
      return;
    }
    var request = new XMLHttpRequest();
    request.open('POST', url);
    request.setRequestHeader('Content-Type', type);
    request.onload = safe(function () { then(JSON.parse(request.responseText)); });
    request.send(body);
  }

  // The short cookie holds the click until the store itself says it has it. With the report blocked, the next page
  // the store makes reads it there.
  function send(text) {
    var held = cookie(CLICK);
    post('prosper202_visit', text + '&prosper202_now=' + seconds(), function (answer) {
      if (answer && answer.prosper202 && answer.prosper202 !== 'retry' && cookie(CLICK) === held) { setCookie('', 0); }
    });
  }

  function record(said) {
    var old = cookie(CLICK);
    var tab = old && /prosper202_tab=(\w{32})/.exec(safe(unarmour)(old) || '');
    var fields = '&prosper202_tab=' + (tab ? tab[1] : random()) + '&prosper202_consent=' + said + (nav.globalPrivacyControl === true ? '&prosper202_gpc=1' : '');
    var held = click;
    click = null;
    isDone = true;
    safe(function () { setCookie(armour(pack(held, 2700) + fields), HELD); })();
    send(pack(held, 9000) + fields);
  }

  // --- Consent -------------------------------------------------------------------------------------------------

  var patterns = {};
  // The banner this page is known to have: a plugin's, or one this script found.
  var named = cfg.banner;
  // How long Google's list of consent entries was when the visitor first pressed something with a banner there, or -1.
  var pressed = -1;

  function hasOurs() {
    return cookie(KNOWN) !== '' || cookie(CLICK) !== '';
  }

  // 'yes', 'no', 'implied' (allowed until refused), 'waiting', or '' when nobody asks. Same order as PHP's Consent.
  function answer() {
    if (win.prosper202_consent === 'yes' || win.prosper202_consent === 'no') { return win.prosper202_consent; }
    var text = cookies();
    var found = {};
    for (var i = 0; i < cfg.cookies.length; i++) {
      for (var j = 0; j < 4; j++) {
        var pattern = cfg.cookies[i][j];
        if (pattern && (patterns[pattern] = patterns[pattern] || new RegExp(pattern)).test(text)) {
          found[['no', 'implied', 'yes', 'waiting'][j]] = 1;
          break;
        }
      }
    }
    if (found.no) { return 'no'; }
    if (found.yes) { return 'yes'; }
    var banner = safe(fromBanner)();
    if (banner) { return banner; }
    if (found.implied) { return 'implied'; }
    // Some banners tell the two shared interfaces 'denied' before anybody has answered, so a banner known by name is
    // never read through them.
    if (found.waiting || named && named !== 'Google consent mode') { return 'waiting'; }
    return safe(fromConsentApi)(text) || safe(fromConsentMode)() || (named ? 'waiting' : '');
  }

  // Banners whose own script knows more than their cookie, or that have no cookie before an answer.
  function fromBanner() {
    var state;
    if (win.getCkyConsent && (state = win.getCkyConsent()) && state.categories) {
      seen('CookieYes');
      return state.categories.advertisement ? (state.isUserActionCompleted ? 'yes' : 'implied') : (state.isUserActionCompleted ? 'no' : 'waiting');
    }
    if (win.Cookiebot || doc.querySelector('#Cookiebot, script[data-cbid]')) {
      seen('Cookiebot');
      state = win.Cookiebot || {};
      if (state.hasResponse) { return state.consent && state.consent.marketing ? 'yes' : 'no'; }
      state = state.regulations;
      return state && state.gdprApplies === false && !state.lgpdApplies ? 'implied' : 'waiting';
    }
    if (win.OneTrust || win.OnetrustActiveGroups || doc.querySelector('script[src*="otSDKStub"], script[data-domain-script]')) {
      seen('OneTrust');
      return /,(C000)?4,/.test(win.OnetrustActiveGroups || '') ? 'implied' : 'waiting';
    }
    if (win.complianz && win.cmplz_has_consent) {
      state = win.wp_consent_type || (+win.complianz.geoip === 1 ? '' : win.complianz.consenttype);
      return state && state.indexOf('optin') < 0 && win.cmplz_has_consent('marketing') ? 'implied' : 'waiting';
    }
    if (win.Termly && win.Termly.getConsentState) {
      seen('Termly');
      state = win.Termly.getConsentState();
      // It does not say whether the visitor has answered: taken for a no after an earlier yes, or after a press.
      return state && state.advertising ? 'yes' : cookie(KNOWN) === 'yes' || pressed >= 0 && hasOurs() ? 'no' : 'waiting';
    }
    if (win.rcbConsentManager) { return fromRealCookieBanner(); }
    if (win.borlabsCookieConfig || win.moove_frontend_gdpr_scripts) { return 'waiting'; }
    if (win._iub && win._iub.csConfiguration) { seen('iubenda'); return 'waiting'; }
    if (win.__tcfapi) { seen('IAB consent'); return fromTcf(); }
    // Not started yet, or known only by its cookie once it is answered.
    for (state in SOURCES) {
      if (doc.querySelector(SOURCES[state])) { seen(state); return 'waiting'; }
    }
  }
  var SOURCES = {
    CookieYes: 'script[src*="cookieyes.com/client_data"]',
    CookieScript: 'script[src*="cookie-script.com/s/"]',
    CookieFirst: 'script[src*="consent.cookiefirst.com"]',
    iubenda: 'script[src*="iubenda.com/cs/"], script[src*="cs.iubenda.com"]',
    Termly: 'script[src*="termly.io/resource-blocker"], script[data-name="termly-embed-banner"]'
  };

  function fromRealCookieBanner() {
    var decision = win.rcbConsentManager.getUserDecision(true);
    var groups = win.realCookieBanner.others.frontend.groups;
    if (!decision || !decision.consent) { return 'waiting'; }
    for (var i = 0; i < groups.length; i++) {
      if (!groups[i].isEssential && /market|werb|advert/i.test(groups[i].slug + ' ' + groups[i].name) && (decision.consent[groups[i].id] || []).length) { return 'yes'; }
    }
    return 'no';
  }

  // The advertising industry's interface: purpose 1 is keeping something on the device, 7 measuring ads.
  function fromTcf() {
    var said = 'waiting';
    win.__tcfapi('addEventListener', 2, function (data, isOk) {
      if (!isOk || !data) { return; }
      if (data.gdprApplies === false) { said = 'implied'; }
      if (data.eventStatus === 'tcloaded' || data.eventStatus === 'useractioncomplete') {
        said = data.purpose.consents[1] && data.purpose.consents[7] ? 'yes' : 'no';
      }
      win.__tcfapi('removeEventListener', 2, function () {}, data.listenerId);
    });
    return said;
  }

  function fromConsentApi(text) {
    var type = win.wp_consent_type || win.wp_fallback_consent_type || '';
    var said = /; \w*wp_consent_marketing=(allow|deny)/.exec(text);
    if (said) { return said[1] === 'allow' ? 'yes' : 'no'; }
    return type ? (type.indexOf('optout') < 0 ? 'waiting' : 'implied') : '';
  }

  // Google's consent mode, which most other banners speak: gtag('consent', 'default' or 'update', {ad_storage: ...}).
  function fromConsentMode() {
    var layer = win.dataLayer || [];
    var said = '';
    var asks = false;
    for (var i = 0; i < layer.length; i++) {
      var entry = layer[i];
      if (!entry || entry[0] !== 'consent' || !entry[2] || !entry[2].ad_storage) { continue; }
      var isGranted = entry[2].ad_storage === 'granted';
      asks = asks || !isGranted;
      if (entry[1] === 'update') {
        // Banners also send 'denied' at every start, so it is a no only after an earlier yes, or after a press.
        said = isGranted ? 'yes' : cookie(KNOWN) === 'yes' || pressed >= 0 && i >= pressed && hasOurs() ? 'no' : 'waiting';
      } else if (isGranted) {
        said = said || 'implied';
      } else if (!entry[2].region || inRegion(entry[2].region)) {
        said = 'waiting';
      }
    }
    if (asks) { seen('Google consent mode'); }
    return said;
  }

  // A default for some countries only. The time zone says whether this visitor may be in Europe; for others, assume it applies.
  function inRegion(regions) {
    var zone = safe(function () { return win.Intl.DateTimeFormat().resolvedOptions().timeZone; })() || 'Europe/';
    return /^(Europe|Atlantic|Asia\/(Nicosia|Famagusta))/.test(zone) || /US|CA|BR/.test(regions.join ? regions.join() : regions);
  }

  // PHP cannot see a banner a tag adds. Told its name, it stops recording before that banner is answered.
  function seen(banner) {
    if (named) { return; }
    named = banner;
    if (cfg.seen !== banner || isLookDue()) { tell(banner); }
  }

  function tell(banner) {
    post('prosper202_visit', 'prosper202_banner=' + encodeURIComponent(banner), function () {});
  }

  // Asked of one browser a week. A cached page goes on asking, so only its first hour counts.
  function isLookDue() {
    return cfg.look > 0 && seconds() - cfg.look < 3600;
  }

  // Goes on reading for as long as a banner may take to appear. PHP records by itself only where a browser found none.
  function look() {
    var said = answer();
    if (named) { return; }
    if (sinceLoad() < SLOW) { win.setTimeout(safe(look), 500); return; }
    if (!said && !cfg.staff && isLookDue()) { tell('none'); }
  }

  // --- Deciding ------------------------------------------------------------------------------------------------

  // Records the click, drops it, or leaves it waiting for an answer.
  function decide() {
    if (isGpc()) { return refused(); }
    if (cfg.mode === 'not_needed') { record(''); return; }
    var said = answer();
    if (said === 'no') { return refused(); }
    if (said === 'yes' || cfg.mode === 'auto' && (said === 'implied' || said === '' && isSettled())) { record(said); }
  }

  function isGpc() {
    return cfg.gpc && nav.globalPrivacyControl === true;
  }

  function refused() {
    click = null;
    isDone = true;
  }

  // Milliseconds since this script first saw the page loaded, or -1.
  function sinceLoad() {
    if (doc.readyState !== 'complete') { return -1; }
    loaded = loaded || new Date().getTime();
    return new Date().getTime() - loaded;
  }
  var loaded = 0;
  var SLOW = 10000;

  // A banner in the page is there when the page is. One added by a tag starts later: how late is known only where
  // browsers have looked and found none.
  function isSettled() {
    var wait = cfg.seen || cfg.first && isLookDue() ? SLOW : doc.querySelector('script[src*="gtm.js"], script[src*="id=GTM-"]') ? 1500 : 0;
    return wait ? sinceLoad() > wait : doc.readyState !== 'loading';
  }

  function watch() {
    if (isDone) { return; }
    sinceLoad();
    decide();
    // Quick at first, then slowly for as long as the page is open.
    if (!isDone) { win.setTimeout(safe(watch), ++tries < 40 ? 250 : 2000); }
  }

  // A yes that is taken back. Looked for when a page opens and after each press, which is how a banner is answered.
  function withdrawn() {
    if (hasOurs() && (isGpc() || cfg.mode !== 'not_needed' && answer() === 'no')) {
      refused();
      setCookie('', 0);
      post('prosper202_forget', '', function () {});
    }
  }

  // --- Carrying a waiting click to the next page -----------------------------------------------------------------

  function carry(element, attribute, address) {
    var old = element.getAttribute(attribute);
    element.setAttribute(attribute, address + '#prosper202-' + armour(pack(click, 2700)));
    // Once the browser has read it, the link is as it was.
    win.setTimeout(function () {
      if (old === null) { element.removeAttribute(attribute); } else { element.setAttribute(attribute, old); }
    }, 0);
  }

  function onPress(event) {
    var link = event.target;
    while (link && link.nodeName !== 'A') { link = link.parentNode; }
    if (!click || event.defaultPrevented || !link || !link.getAttribute) { return; }
    var address = link.getAttribute('href');
    if (address && address.indexOf('#') < 0 && link.host === win.location.host && link.protocol === win.location.protocol && !link.hasAttribute('download')) {
      carry(link, 'href', address);
    }
  }

  function onSubmit(event) {
    var form = event.target;
    if (!click || event.defaultPrevented || !form || !form.getAttribute || event.submitter && event.submitter.hasAttribute('formaction')) { return; }
    var address = form.getAttribute('action') || win.location.pathname + win.location.search;
    if (address.indexOf('#') < 0 && (address.indexOf('//') < 0 || address.indexOf(win.location.protocol + '//' + win.location.host + '/') === 0)) {
      carry(form, 'action', address);
    }
  }

  // --- Start ---------------------------------------------------------------------------------------------------

  function start() {
    var carried = safe(fromFragment)();
    var here = safe(fromAddress)();
    click = cfg.staff ? null : here && (here.parts.hasId || !carried || !carried.parts.hasId) ? here : carried;
    var waiting = cookie(CLICK);
    if (!cfg.banner && cfg.mode !== 'not_needed' && (click || isLookDue())) { safe(look)(); }
    if (cfg.staff || !click && !hasOurs()) { return; }
    // Before the banner has started, a press is no answer to it.
    win.addEventListener('click', safe(function () {
      if (pressed >= 0) { return; }
      answer();
      if (named) { pressed = (win.dataLayer || []).length; }
    }), true);

    if (waiting) {
      if (cfg.mode !== 'not_needed' && answer() === 'no') { setCookie('', 0); } else { safe(function () { send(unarmour(waiting)); })(); }
    }
    if (click) {
      watch();
      doc.addEventListener('DOMContentLoaded', safe(function () { if (!isDone) { decide(); } }));
      // On window and not before: every other script has had the click first, and sees the link as it was.
      win.addEventListener('click', safe(onPress));
      win.addEventListener('auxclick', safe(onPress));
      win.addEventListener('submit', safe(onSubmit));
      win.addEventListener('pagehide', safe(function () { if (!isDone) { decide(); } }));
    }
    var check = safe(withdrawn);
    win.addEventListener('click', function () { win.setTimeout(check, 300); win.setTimeout(check, 1500); });
    if (doc.readyState === 'complete') { check(); } else { win.addEventListener('load', check); }
  }

  // A page opened ahead of time is not a visit until it is shown.
  if (doc.prerendering) {
    doc.addEventListener('prerenderingchange', safe(start), { once: true });
  } else {
    safe(start)();
  }
})
