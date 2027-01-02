// Records the ad click that brought this visitor: works on cached pages, waits for consent, never breaks the page.
// Printed in the page's head by Capture\Script, which strips these comments. ES5, no dependencies.
(function (win, doc, cfg) {
  'use strict';
  var HELD = 7 * 86400;
  var CLICK = 'prosper202_click' + cfg.suffix;
  var KNOWN = 'prosper202_known' + cfg.suffix;
  // Only PHP writes it, so that Safari keeps it: there is something to forget, and which click the store took last.
  var MARK = 'prosper202_mark' + cfg.suffix;
  var nav = win.navigator || {};
  // The click this page is holding: its parts as the address had them, its time, path and referring host, or only the
  // text the store sealed it in, which no script can read.
  var click = null;
  var began = seconds();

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

  var jar = {};
  function cookies() {
    var raw = doc.cookie || '';
    if (jar.raw === raw) { return jar.text; }
    var all = raw.split('; ');
    for (var i = 0; i < all.length; i++) {
      var at = all[i].indexOf('=');
      // A value may hold words of a link, as WooCommerce's do. Nothing in it may pass for the next cookie, or for its end.
      all[i] = at < 0 ? all[i] + '=' : all[i].slice(0, at + 1) + decode(all[i].slice(at + 1)).replace(/[;\r\n\u2028\u2029]/g, ' ');
    }
    jar = { raw: raw, text: '; ' + all.join('; ') + ';' };
    return jar.text;
  }

  function cookie(name) {
    var found = ('; ' + doc.cookie).split('; ' + name + '=');
    return found.length > 1 ? found[1].split(';')[0] : '';
  }

  function setCookie(name, value, keep) {
    doc.cookie = name + '=' + value + '; max-age=' + keep + '; path=' + cfg.path + (cfg.domain ? '; domain=' + cfg.domain : '') + '; samesite=lax' + (win.location.protocol === 'https:' ? '; secure' : '');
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
  // ClickParams::parse() does: the last usable value of each name. Null when nothing in it is worth recording.
  function known(query, needsId) {
    var ids = [];
    var rest = [];
    var counts = false;
    var got = {};
    var parts = query.replace(/^\?/, '').split(/&(?:amp;)*|[?](?=[a-z_]+=)/i);
    for (var i = parts.length; i--;) {
      var at = parts[i].indexOf('=');
      var name = at > 0 ? decode(parts[i].slice(0, at)).toLowerCase() : '';
      var kind = cfg.names[name];
      if (typeof kind !== 'number' || got['=' + name] || !isUsable(kind, parts[i].slice(at + 1))) { continue; }
      got['=' + name] = 1;
      (kind === 1 ? ids : rest).unshift(parts[i]);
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
    return text !== '' && text.length <= (isId ? 1000 : 2000) && !form(cfg.forms[2], 'i').test(text) && (!isId || form(cfg.forms[0]).test(text)) && (kind !== 3 && kind !== -3 || form(cfg.forms[1]).test(text));
  }

  function fromAddress() {
    var host = (/^https?:\/\/([^\/?#]+)/.exec(doc.referrer) || [])[1] || '';
    // A tagged link between the store's own pages is not an arrival, nor is going back to or reloading a tagged page.
    var opened = win.performance && win.performance.getEntriesByType && win.performance.getEntriesByType('navigation')[0];
    var isAgain = opened && /^(back_forward|reload)$/.test(opened.type) && cookie(KNOWN) !== '';
    var parts = known(win.location.search, isAgain || host === win.location.host);
    return parts && { parts: parts, at: seconds(), path: win.location.pathname, ref: host };
  }

  // The page before this one, where its address had a click id. Tags alone do not say that somebody arrived there by them:
  // the store's own pages link to each other with tags too.
  function fromReferrer() {
    var root = win.location.protocol + '//' + win.location.host + cfg.root;
    if (!cfg.root || doc.referrer.indexOf(root) !== 0 || nav.cookieEnabled === false) { return null; }
    var address = doc.referrer.split('#')[0].split('?');
    var parts = known(address.slice(1).join('?'), true);
    return parts && { parts: parts, at: seconds(), path: address[0].replace(/^https?:\/\/[^\/]+/, ''), ref: '', isSecond: true };
  }

  // Not through the page's own function, which a tag manager may have replaced to count page views.
  function rewrite(state, address) {
    win.History.prototype.replaceState.call(win.history, state, '', address || win.location.href);
  }

  // Carried here by a page further back, with the seconds since the visitor arrived. Taken out of the address at once.
  function fromFragment() {
    var hash = win.location.hash;
    if (hash.indexOf('#prosper202-') !== 0) { return null; }
    rewrite(win.history.state, win.location.href.split('#')[0]);
    var found = /^#prosper202-(\d{1,5})-([\w-]{50,1400})$/.exec(hash);
    return found && { sealed: found[2], at: seconds() - found[1] };
  }

  // What was carried here is out of the address, so a reload or the back button would lose it. While the page is left it
  // is in this page's own entry of the tab's history, which neither the address bar nor another site shows. What the
  // shop keeps in that entry stays there.
  function inEntry(put) {
    var old = win.history.state;
    var found = old && old.prosper202;
    if (!put && !found || old && Object.prototype.toString.call(old) !== '[object Object]') { return null; }
    var state = {};
    for (var name in old) { if (name !== 'prosper202') { state[name] = old[name]; } }
    if (put) { state.prosper202 = { sealed: put.sealed, at: put.at, isAlone: !old || !!found && found.isAlone }; }
    rewrite(!put && found.isAlone ? null : state);
    return found && { sealed: found.sealed, at: found.at };
  }

  function keep() {
    if (click && !click.parts && said !== 'no') { inEntry(click); }
  }

  // The click ids first, and as much of the rest as fits whole.
  function pack(held, max, isCookie) {
    if (!held.parts) { return 'prosper202_sealed=' + held.sealed; }
    var text = 'prosper202_at=' + held.at;
    var fields = held.parts.concat('prosper202_path=' + encodeURIComponent(held.path), 'prosper202_ref=' + encodeURIComponent(held.ref));
    for (var i = 0; i < fields.length; i++) {
      var longer = text + '&' + fields[i];
      if ((isCookie ? escaped(longer) : longer).length < max) { text = longer; }
    }
    return text;
  }

  // A cookie's value is unescaped once on its way to PHP.
  function escaped(text) {
    return text.replace(/[^\w.~&=*-]/g, encodeURIComponent);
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
      if (answer && answer.prosper202 && answer.prosper202 !== 'retry' && cookie(CLICK) === held) { setCookie(CLICK, '', 0); }
      // A no meanwhile may have reached the store before the click did.
      if (said === 'no') {
        isForgetting = false;
        check();
      }
    });
  }

  // A number made of a click id, as PHP's Visitor::mark() makes it.
  function sum(text) {
    for (var all = 7, i = 0; i < text.length; i++) { all = (all * 31 + text.charCodeAt(i)) % 4294967296; }
    return String(all);
  }

  // Whether the store has this click already, or is being told of it from the short cookie.
  function isStored(found) {
    for (var i = 0; i < found.parts.length; i++) {
      if (sum(decode(found.parts[i].replace(/^[^=]*=/, '').replace(/\+/g, '%2B'))) === cookie(MARK)) { return true; }
    }
    return ('&' + decode(cookie(CLICK)) + '&').indexOf('&' + found.parts[0] + '&') >= 0;
  }

  function record(said) {
    var held = click;
    click = null;
    var tab = /&prosper202_tab=(\w{32})/.exec(cookie(CLICK));
    var fields = '&prosper202_tab=' + (tab ? tab[1] : random()) + '&prosper202_consent=' + said + (nav.globalPrivacyControl === true ? '&prosper202_gpc=1' : '');
    // Servers refuse every page to a browser whose cookies are too long together.
    if (doc.cookie.length < 4000) { setCookie(CLICK, escaped(pack(held, 900, true) + fields), HELD); }
    send(pack(held, 9000) + fields);
  }

  // The store encrypts the click and keeps nothing of it, for links further than the next page.
  function seal() {
    var held = click;
    held.isSealing = true;
    post('prosper202_seal', pack(held, 9000) + '&prosper202_now=' + seconds(), function (answer) { held.sealed = answer.click; });
  }

  // --- Consent -------------------------------------------------------------------------------------------------

  var patterns = {};
  // The banner in this page: a plugin's, or the one found here last. From then on only its own cookie counts.
  var named = cfg.banner;
  // Whether the visitor pressed something while that banner was there.
  var isPressed = false;
  // Or anything at all, since the store granted by itself.
  var hasPressed = false;

  function hasOurs() {
    return cookie(KNOWN) !== '' || cookie(MARK) !== '' || cookie(CLICK) !== '';
  }

  // Some banners say 'denied' both at every start and for a real no.
  function isTakenBack() {
    return cookie(KNOWN) === 'yes' || isPressed && hasOurs();
  }

  // 'yes', 'no', 'implied' (allowed until refused), 'waiting', or '' when nobody asks. Same order as PHP's Consent.
  function answer() {
    var said = win.prosper202_consent;
    if (said === 'yes' || said === 'no') { return said; }
    var live = safe(fromBanner)();
    var text = cookies();
    var kept = fromCookies(text);
    // Some banners tell the two shared interfaces 'denied' before anybody has answered, so a banner known by name is
    // never read through them.
    if (named && named !== GOOGLE && named !== SHARED) { return kept === 'yes' || kept === 'no' ? kept : live || kept || 'waiting'; }
    said = live || safe(fromConsentApi)(text) || safe(fromConsentMode)();
    if (said && said !== 'implied' || named) { return said || 'waiting'; }
    // Nobody asks in this page, so a cookie may be of a banner long gone. A no still counts. A yes does only where the
    // owner says that somebody asks, which must then be a banner not seen here.
    if (kept === 'no' || kept === 'yes' && cfg.mode === 'always_ask') { return isSettled() ? kept : ''; }
    return said;
  }

  function fromCookies(text) {
    var found = {};
    for (var name in cfg.cookies) {
      for (var i = 0; i < 4 && (!named || name === named); i++) {
        var pattern = cfg.cookies[name][i];
        if (pattern && (patterns[pattern] = patterns[pattern] || new RegExp(pattern)).test(text)) {
          found[i] = 1;
          break;
        }
      }
    }
    return found[0] ? 'no' : found[2] ? 'yes' : found[1] ? 'implied' : found[3] ? 'waiting' : '';
  }

  function seen(banner) {
    named = cfg.banner || banner;
  }

  // Asked many times of a page that may be long, so looked for again only when it has more scripts than before.
  var tags = {};
  function tag(selector) {
    if (tags.count !== doc.scripts.length) { tags = { count: doc.scripts.length }; }
    if (!(selector in tags)) { tags[selector] = doc.querySelector(selector); }
    return tags[selector];
  }

  // Banners whose own script knows more than their cookie, or that have no cookie before an answer.
  function fromBanner() {
    var state;
    if (win.getCkyConsent && (state = win.getCkyConsent()) && state.categories) {
      seen('CookieYes');
      return state.categories.advertisement ? (state.isUserActionCompleted ? 'yes' : 'implied') : (state.isUserActionCompleted ? 'no' : 'waiting');
    }
    if (win.Cookiebot || tag('#Cookiebot, script[data-cbid]')) {
      seen('Cookiebot');
      state = win.Cookiebot || {};
      if (state.hasResponse) { return state.consent && state.consent.marketing ? 'yes' : 'no'; }
      state = state.regulations;
      return state && state.gdprApplies === false && !state.lgpdApplies ? 'implied' : 'waiting';
    }
    if (win.OneTrust || win.OnetrustActiveGroups || tag('script[src*="otSDKStub"], script[data-domain-script]')) {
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
      return state && state.advertising ? 'yes' : isTakenBack() ? 'no' : 'waiting';
    }
    if (win.rcbConsentManager) { return fromRealCookieBanner(); }
    if (win.borlabsCookieConfig || win.moove_frontend_gdpr_scripts) { return 'waiting'; }
    if (win._iub && win._iub.csConfiguration) { seen('iubenda'); return 'waiting'; }
    if (win.__tcfapi) { seen('IAB consent'); return fromTcf(); }
    // Not started yet, or known only by its cookie once it is answered.
    for (state in SOURCES) {
      if (tag(SOURCES[state])) { seen(state); return state === SHARED ? '' : 'waiting'; }
    }
  }
  // Has no cookie that says anything, and tells WordPress's consent API and Google's consent mode.
  var SHARED = 'Usercentrics';
  var SOURCES = {
    Usercentrics: 'script[src*="usercentrics.eu/"]',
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

  // The advertising industry's interface: purpose 1 is keeping something on the device, 7 measuring ads. It calls back at
  // every change, so it is asked once, and again when the banner puts its real one in the place of its first.
  var tcf = {};
  function fromTcf() {
    if (tcf.api === win.__tcfapi) { return tcf.said; }
    var mine = tcf = { api: win.__tcfapi, said: 'waiting' };
    mine.api('addEventListener', 2, safe(function (data, isOk) {
      if (!isOk || !data) { return; }
      var given = (data.purpose || {}).consents || {};
      var isAnswer = data.eventStatus === 'useractioncomplete';
      // Whom the law does not concern is asked nothing, so a consent that is missing is no refusal. One given all the
      // same is an answer, and has a text of its own.
      var isFree = data.gdprApplies === false && !isAnswer && !(data.tcString && (given[1] === false || given[7] === false));
      if (isFree || isAnswer || data.eventStatus === 'tcloaded') { mine.said = given[1] && given[7] ? 'yes' : isFree ? 'implied' : 'no'; }
    }));
    return mine.said;
  }

  function fromConsentApi(text) {
    var type = win.wp_consent_type || win.wp_fallback_consent_type || '';
    var unasked = type ? (type.indexOf('optout') < 0 ? 'waiting' : 'implied') : '';
    var said = /; \w*wp_consent_marketing=(allow|deny)/.exec(text);
    if (!said) { return unasked; }
    // Usercentrics writes there what its banner starts with, too.
    if (named === SHARED) { return said[1] === 'deny' ? (isTakenBack() ? 'no' : 'waiting') : unasked === 'implied' ? unasked : 'yes'; }
    return said[1] === 'allow' ? 'yes' : 'no';
  }

  // Google's consent mode, which most other banners speak: gtag('consent', 'default' or 'update', {ad_storage: ...}).
  var GOOGLE = 'Google consent mode';
  var mode = {};
  function fromConsentMode() {
    var layer = win.dataLayer || [];
    // Only what came since: what an entry means depends on when it came.
    for (var i = layer.lastIndexOf(mode.last) + 1; i < layer.length; i++) {
      var entry = mode.last = layer[i];
      hasLoader = hasLoader || !!entry && !!entry['gtm.start'];
      if (!entry || entry[0] !== 'consent' || !entry[2] || !entry[2].ad_storage) { continue; }
      var isGranted = entry[2].ad_storage === 'granted';
      mode.hasRegions = mode.hasRegions || !!entry[2].region;
      if (entry[1] === 'update' && isGranted) {
        // Pixel Manager grants everything at every start, and then grants it again. Nobody was asked, so that is nobody's
        // yes, and it takes back no other banner's question.
        if (mode.isGranted && !mode.hasRegions && !hasPressed && cookie(KNOWN) !== 'yes') { mode.isOwn = true; } else { mode.said = 'yes'; }
      } else if (entry[1] === 'update') {
        // Taking back what was granted is a no. Where it was not, banners also send 'denied' at every start, so it is a no
        // only after an earlier yes, or after a press.
        mode.said = mode.isGranted && !mode.isDenied || isTakenBack() ? 'no' : 'waiting';
      } else if (isGranted) {
        mode.isGranted = true;
        hasPressed = false;
      } else if (!entry[2].region || inRegion(String(entry[2].region).split(','))) {
        mode.isDenied = true;
      }
    }
    if (mode.isDenied && !named) { seen(GOOGLE); }
    return mode.said || (mode.isDenied ? 'waiting' : mode.isGranted && !mode.isOwn ? 'implied' : '');
  }

  // A default for some countries only. It counts unless the time zone surely puts the visitor elsewhere: outside Europe
  // for a European country, in Europe for another. France has shops overseas, and Russia and Turkey are in both.
  var EUROPE = /^\s*(A[DLTX]|B[AEGY]|C[HYZ]|D[EK]|E[ELS]|F[IOR]|G[BGIR]|H[RU]|I[EMST]|JE|L[ITUV]|M[CDEKT]|N[LO]|P[LT]|R[OSU]|S[EIJKM]|TR|U[AK]|VA|XK)\b/i;
  var AWAY = /^(Africa|America|Antarctica|Asia|Australia|Indian|Pacific)\/(?!Ceuta|Nicosia|Famagusta|Guadeloupe|Martinique|Cayenne|Miquelon|Marigot|St_Barth|Reunion|Mayotte)/;
  function inRegion(regions) {
    var zone = safe(function () { return win.Intl.DateTimeFormat().resolvedOptions().timeZone; })() || '';
    for (var i = 0; i < regions.length; i++) {
      var isOut = EUROPE.test(regions[i]) ? AWAY.test(zone) && !/^\s*(RU|TR)/i.test(regions[i]) : /^Europe\//.test(zone);
      if (!isOut) { return true; }
    }
    return false;
  }

  // --- Deciding ------------------------------------------------------------------------------------------------

  // What loads other scripts into a page, a banner among them. Nothing here matches this script's own source.
  var LOADERS = /gtm\.start['"]?\s*:|\/gtm\.js|[?&]id=GTM-|stg\.start|piwik\.pro|\/container_\w+\.js|\/utag\b[\w.]*\.js|tiqcdn\.com|adobedtm\.com|cdn\.segment\.com|ensighten\.com|\/cdn-cgi\/zaraz|tagcommander\.com|commander1\.com|btstatic\.com/;
  var hasLoader = false;
  var counted = 0;

  // Whether a banner would be here by now. One that is in the page is there when the page is. One that a tag manager adds
  // comes later, so that gets ten seconds from the visitor's arrival, however many pages those take.
  function isSettled() {
    if (doc.readyState === 'loading') { return false; }
    if (!hasLoader && doc.scripts.length !== counted) {
      counted = doc.scripts.length;
      for (var i = 0; !hasLoader && i < counted; i++) { hasLoader = LOADERS.test(doc.scripts[i].outerHTML); }
    }
    return !hasLoader || doc.readyState === 'complete' && seconds() - (click ? click.at : began) > 10;
  }

  // 'yes', 'implied' or '' when a click may be recorded, 'no', 'waiting' for a banner's answer, or 'unsure' whether one comes.
  function verdict() {
    if (cfg.gpc && nav.globalPrivacyControl === true) { return 'no'; }
    if (cfg.mode === 'not_needed') { return ''; }
    var said = answer();
    if (said === 'yes' || said === 'no' || said === 'waiting') { return said; }
    return cfg.mode === 'auto' && (said || isSettled()) ? said : 'unsure';
  }

  var said = '';
  // A click an earlier page recorded, which the store has not confirmed.
  var held = '';
  var askedAt = 0;
  var isForgetting = false;

  function check() {
    var isLoaded = doc.readyState === 'complete';
    said = verdict();
    askedAt = said === 'waiting' && isLoaded ? askedAt || seconds() : 0;
    if (said === 'no') {
      unnote();
      // Some banners say no until they have read their own cookie.
      if (isLoaded) { refused(); }
    } else if (said === 'waiting' || said === 'unsure') {
      unnote();
      if (seconds() - askedAt > 2 && askedAt) { mark('asked'); }
      if (click && doc.readyState !== 'loading') {
        // A click id in this page's own address the next page finds by itself.
        if (!click.isSealing && click.parts && (click.isSecond || !click.parts.hasId || !cfg.root)) { seal(); }
      }
    } else {
      mark(said === 'yes' ? said : 'set');
      if (held) {
        send(decode(held));
        held = '';
      }
      // The page before this one has mostly recorded it. Not where that is a page without this script, or a yes came here.
      if (click && click.isSecond && isStored(click)) { click = null; }
      if (click) { record(said); } else if (cfg.pay === 2) { note(); }
    }
  }

  // Who buys without an ad may come by one later, and then buy on another device. So PHP gives a browser its number with
  // the order. Where only this script can tell whether it may, the short cookie says so at the checkout, without a click.
  // Nothing is sent. It goes with the order, on the next page, after an hour, or once somebody asks. A click's text never
  // begins as this one does.
  function note() {
    if (!hasOurs() && doc.cookie.length < 4000) { setCookie(CLICK, 'prosper202_consent=' + said + '&prosper202_at=' + seconds(), 3600); }
  }

  function unnote() {
    if (cookie(CLICK).indexOf('prosper202_consent=') === 0) { setCookie(CLICK, '', 0); }
  }

  // A yes that is taken back, or a no before anything was recorded.
  function refused() {
    click = null;
    held = '';
    if (hasOurs() && !isForgetting) {
      isForgetting = true;
      setCookie(CLICK, '', 0);
      post('prosper202_forget', '', function () {});
    }
  }

  // Says in our own cookie, where there is one, how this browser's banner stands. 'set' only takes back 'asked'. Safari
  // drops in a week what a script wrote, and then it is written anew.
  function mark(state) {
    var known = cookie(KNOWN);
    if (known ? known !== state && (state !== 'set' || known === 'asked') : cookie(MARK)) { setCookie(KNOWN, state, 400 * 86400); }
  }

  // Quick at first and after each press, then slowly for as long as the page is open. Where people pay not so quick: the
  // script is there for everybody, and a press is followed at once all the same.
  var tries = 0;
  var timer = 0;
  function watch() {
    win.clearTimeout(timer);
    timer = win.setTimeout(safe(watch), ++tries < 40 ? (cfg.pay ? 1000 : 250) : 2000);
    check();
  }

  function pressed(event) {
    // WooCommerce's checkout presses its own buttons when it starts.
    if (event && event.isTrusted === false) { return; }
    answer();
    isPressed = isPressed || !!named;
    hasPressed = true;
    isForgetting = false;
    tries = 0;
    win.clearTimeout(timer);
    timer = win.setTimeout(safe(watch), 250);
  }

  // --- Carrying a waiting click past the next page ----------------------------------------------------------------

  function canCarry(event) {
    return click && click.sealed && said !== 'no' && !event.defaultPrevented;
  }

  // Lets go of the address once `use` has read it, or the browser has on its own.
  function carry(element, attribute, address, use) {
    var old = element.getAttribute(attribute);
    var back = function () { if (old === null) { element.removeAttribute(attribute); } else { element.setAttribute(attribute, old); } };
    element.setAttribute(attribute, address + '#prosper202-' + Math.max(0, seconds() - click.at) + '-' + click.sealed);
    if (use) { use(); back(); } else { win.setTimeout(back, 0); }
  }

  // An address as the browser reads it. What follows it would else make the space at its end part of it.
  function trimmed(address) {
    return (address || '').replace(/^[\x00-\x20]+|[\x00-\x20]+$/g, '');
  }

  // Not the right button, which copies links; not a link to this very page, which would no longer load it; not out of the
  // store's own folder; and not a link marked as an advertiser's, which mostly leads to another site.
  function onPress(event) {
    var link = event.target;
    while (link && link.nodeName !== 'A') { link = link.parentNode; }
    if (!canCarry(event) || event.button > 1 || !link || !link.getAttribute) { return; }
    var address = trimmed(link.getAttribute('href'));
    if (address && address.indexOf('#') < 0 && link.host === win.location.host && link.protocol === win.location.protocol && (link.pathname + '/').indexOf(cfg.root) === 0
      && link.href !== win.location.href.split('#')[0] && !link.hasAttribute('download') && !/\b(nofollow|sponsored)\b/i.test(link.rel)) {
      carry(link, 'href', address);
    }
  }

  // A form that pays goes to others.
  var sentAt = 0;
  function carryForm(form, use) {
    var address = trimmed(form.getAttribute('action')) || win.location.pathname + win.location.search;
    if (address.indexOf('#') >= 0 || address.indexOf('//') >= 0 && address.indexOf(win.location.protocol + '//' + win.location.host + '/') !== 0) { return false; }
    sentAt = seconds();
    carry(form, 'action', address, use);
    return true;
  }

  function onSubmit(event) {
    var form = event.target;
    if (canCarry(event) && !cfg.pay && form && form.getAttribute && !(event.submitter && event.submitter.hasAttribute('formaction'))) { carryForm(form); }
  }

  // A choice that sends its form at once, as WooCommerce's sort box does, sends no submit event. So for as long as the
  // choice is being handled the form's own submit() is ours. The address stays as it is for who only reads it.
  function onChange(event) {
    var form = event.target.form;
    if (!canCarry(event) || cfg.pay || !form || typeof form.submit !== 'function' || Object.prototype.hasOwnProperty.call(form, 'submit')) { return; }
    var go = function () { win.HTMLFormElement.prototype.submit.call(form); };
    form.submit = function () { if (!carryForm(form, go)) { go(); } };
    win.setTimeout(function () { delete form.submit; }, 0);
  }

  // --- Start ---------------------------------------------------------------------------------------------------

  function on(what, work, isFirst) {
    win.addEventListener(what, safe(work), isFirst);
  }

  // A page shown inside another site's is not a visit anybody made.
  function isFramed() {
    try { return win.top.location.host !== win.location.host; } catch (e) { return true; }
  }

  function start() {
    var left = safe(inEntry)();
    var carried = safe(fromFragment)() || left;
    // A search for the very same again differs from this page in the fragment alone, and the browser stays where it is.
    on('hashchange', function () { if (fromFragment() && seconds() - sentAt < 3) { win.location.reload(); } });
    if (isFramed()) { return; }
    unnote();
    var here = safe(fromAddress)();
    click = here && (here.parts.hasId || !carried) ? here : carried || safe(fromReferrer)();
    if (!click && !hasOurs() && cfg.pay !== 2) { return; }
    held = cookie(CLICK);

    // It reaches the window too.
    on('DOMContentLoaded', check);
    on('load', check);
    on('pagehide', check);
    on('click', pressed, true);
    // A banner in a frame of its own keeps its presses to itself.
    on('blur', function () { if (doc.activeElement && doc.activeElement.nodeName === 'IFRAME') { pressed(); } });
    // On window and not before: every other script has had the click first, and sees the link as it was.
    on('click', onPress);
    on('auxclick', onPress);
    on('submit', onSubmit);
    on('change', onChange, true);
    if (click && !click.parts) {
      // Only what is there at the first of these outlives a reload. The page may also stay, as with a download.
      on('beforeunload', function () { keep(); win.setTimeout(safe(inEntry), 9999); });
      on('pagehide', keep);
      on('pageshow', function () { inEntry(); });
    }
    safe(watch)();
  }

  // A page opened ahead of time is not a visit until it is shown.
  if (doc.prerendering) {
    doc.addEventListener('prerenderingchange', safe(start), { once: true });
  } else {
    safe(start)();
  }
})
