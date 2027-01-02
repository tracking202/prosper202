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
    var isAgain = opened && /^(back_forward|reload)$/.test(opened.type) && (cookie(KNOWN) !== '' || cookie(MARK) !== '');
    var parts = known(win.location.search, isAgain || host === win.location.host);
    return parts && { parts: parts, at: seconds(), path: win.location.pathname, ref: host };
  }

  // The page before this one, where its address had a click id. Tags alone do not say that somebody arrived there by them:
  // the store's own pages link to each other with tags too.
  function fromReferrer() {
    if (!cfg.before || doc.referrer.indexOf(win.location.protocol + '//' + win.location.host + cfg.before) !== 0 || nav.cookieEnabled === false) { return null; }
    var address = doc.referrer.split('#')[0].split('?');
    var parts = known(address.slice(1).join('?'), true);
    return parts && { parts: parts, at: seconds(), path: address[0].replace(/^https?:\/\/[^\/]+/, ''), ref: '', isSecond: true };
  }

  // Not through the page's own function, which a tag manager may have replaced to count page views.
  function rewrite(state, address) {
    win.History.prototype.replaceState.call(win.history, state, '', address || win.location.href);
  }

  // What the store and this visit know of a banner that a tag manager may bring: nothing yet, '0' that there is one, and
  // the store has been told, or '00' that it has never brought one in this time zone.
  var word = '';

  // Carried here by a page further back, with the seconds since the visitor arrived and that word in front of them, where
  // an older page reads it as nothing. A lone 0 is the store's own, from a page that led on by itself and could not ask.
  // Taken out of the address at once. An 'a' behind is of an older version, whose pages a cache may still have.
  function fromFragment() {
    var hash = win.location.hash;
    if (hash.indexOf('#prosper202-') !== 0) { return null; }
    rewrite(win.history.state, win.location.href.split('#')[0]);
    var found = /^#prosper202-(0{0,2})(\d{1,5})a?-([\w-]{50,1400})$/.exec(hash);
    return found && { sealed: found[3], at: seconds() - found[2], word: found[1], isNew: !found[1] && found[2] === '0' };
  }

  // A reload and the back button begin a page anew, and its address may not have the click, or tags that say nothing by
  // then. So while the page is left the sealed click is in its own entry of the tab's history, which neither the address
  // bar nor another site shows. What the shop keeps in that entry stays there.
  function inEntry(put) {
    var old = win.history.state;
    var found = old && old.prosper202;
    if (!put && !found || old && Object.prototype.toString.call(old) !== '[object Object]') { return null; }
    var state = {};
    for (var name in old) { if (name !== 'prosper202') { state[name] = old[name]; } }
    if (put) { state.prosper202 = { sealed: put.sealed, at: put.at, isAlone: !old || !!found && found.isAlone }; }
    rewrite(!put && found.isAlone ? null : state);
    return found && { sealed: found.sealed, at: found.at, isNew: true };
  }

  function keep() {
    if (click && click.sealed && said !== 'no') { inEntry(click); }
  }

  // An iPhone does not tell of beforeunload. As its browser hides a page to go back, it has the other page's entry
  // already, and what is put there now takes all of that away. So only where the entry is still as this page knew it.
  var entry;
  function keepLate() {
    if (win.history.state === entry) { keep(); }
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
  function send(text, sent) {
    var held = cookie(CLICK);
    post('prosper202_visit', text + '&prosper202_now=' + seconds(), function (answer) {
      if (answer && answer.prosper202 && answer.prosper202 !== 'retry' && cookie(CLICK) === held) { setCookie(CLICK, '', 0); }
      // This page was kept from before the store had a banner, so the click goes on to one that shows it.
      if (sent && answer && answer.prosper202 === 'asked') {
        click = click || sent;
        named = cfg.banner = answer.banner;
        isLate = true;
        check();
      }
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
    // For the owner: a yes the browser brought along does not say that the banner still shows.
    var more = (hasWaited || hasPressed ? '' : '&prosper202_kept=1') + (!said && hasLoader && awake > 1e4 ? zoneField() : '');
    // Servers refuse every page to a browser whose cookies are too long together.
    if (doc.cookie.length < 4000) { setCookie(CLICK, escaped(pack(held, 900, true) + fields), HELD); }
    send(pack(held, 9000) + fields + more, held);
  }

  // The store encrypts the click and keeps nothing of it, for links further than the next page. Asked again, each time
  // later, until it answers. It hears of a banner that is here already, and else says whether one is to be expected.
  function seal() {
    var held = click;
    held.wait = (held.wait || 1) * 4;
    held.next = seconds() + held.wait;
    if (said === 'waiting') { word = '0'; }
    post('prosper202_seal', pack(held, 9000) + '&prosper202_now=' + seconds() + (said === 'waiting' ? bannerField() : hasLoader ? zoneField() : ''), function (answer) {
      held.sealed = answer.click || held.sealed;
      held.isNew = !answer.click;
      if (answer.free && !word) { word = '00'; }
      if (click === held && held.sealed) { arm(); }
    });
  }

  function bannerField() {
    return '&prosper202_banner=' + encodeURIComponent(named || 'other');
  }

  function zoneField() {
    return '&prosper202_zone=' + encodeURIComponent(zone());
  }

  // --- Consent -------------------------------------------------------------------------------------------------

  var patterns = {};
  // The banner in this page: a plugin's, or the one found here last. From then on only its own cookie counts.
  var named = cfg.banner;
  // Whether the visitor pressed something while that banner was there.
  var isPressed = false;
  // Or anything at all, since the store granted by itself.
  var hasPressed = false;
  // Whether this page's click came from a page that waited.
  var hasWaited = false;
  // Whether the store has a banner that this page, kept from before, does not know.
  var isLate = false;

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
    if (named && named !== GOOGLE && named !== SHARED) { return kept === 'yes' || kept === 'no' || kept && live === 'yes' ? kept : live || kept || 'waiting'; }
    said = live || fromShared(text);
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
    // Both keep nothing before an answer. What is kept goes first.
    if (win.wpconsent) { return win.wp_consent_type === 'optout' ? 'implied' : 'waiting'; }
    if (win.surecookieManager) { return win.surecookieManager.isAllowed('marketing') ? 'implied' : 'waiting'; }
    if ((state = doc.querySelector('.cc-window[class*="cc-type-"]'))) {
      seen('Cookie Consent');
      // Another plugin may have this banner and keep its answers another way, which nobody can read.
      return /cc-type-(info|opt-out)/.test(state.className) && cfg.cookies[named] ? 'implied' : 'waiting';
    }
    if (win.borlabsCookieConfig || win.moove_frontend_gdpr_scripts) { return 'waiting'; }
    if (win._iub && win._iub.csConfiguration) { seen('iubenda'); return 'waiting'; }
    if (win.__tcfapi) { seen('IAB consent'); return fromTcf(); }
    // Not started yet, or known only by its cookie once it is answered.
    for (state in SOURCES) {
      if (tag(SOURCES[state]) || state === SHARED && told) { seen(state); return state === SHARED ? fromUsercentrics() : 'waiting'; }
    }
  }
  // Has no cookie that says anything. It tells an event of its own, and where set up so WordPress's consent API and
  // Google's consent mode.
  var SHARED = 'Usercentrics';
  var told;
  function fromUsercentrics() {
    if (!told || !told.categories) { return ''; }
    var isUS = ((told.consent || {}).setting || {}).type === 'US';
    var given = told.categories.marketing;
    if (given ? given.state !== 'ALL_DENIED' : isUS) { return isUS ? 'implied' : 'yes'; }
    return isUS || isTakenBack() ? 'no' : 'waiting';
  }
  var SOURCES = {
    Usercentrics: 'script[src*="usercentrics.eu/"]',
    CookieYes: 'script[src*="cookieyes.com/client_data"]',
    CookieScript: 'script[src*="cookie-script.com/s/"]',
    CookieFirst: 'script[src*="consent.cookiefirst.com"]',
    iubenda: 'script[src*="iubenda.com/cs/"], script[src*="cs.iubenda.com"]',
    Termly: 'script[src*="termly.io/resource-blocker"], script[data-name="termly-embed-banner"]',
    // What these two are told nobody can read here.
    tarteaucitron: 'script[src*="tarteaucitron"]',
    TermsFeed: 'script[src*="termsfeed.com/public/cookie-consent"]'
  };

  // Which of its services stand for advertising only PHP knows: here they have no more than names of the store's own.
  function fromRealCookieBanner() {
    var given = (win.rcbConsentManager.getUserDecision(true) || {}).consent;
    if (!given || !cfg.ads) { return 'waiting'; }
    for (var group in given) {
      for (var i = 0; i < given[group].length; i++) { if (cfg.ads.indexOf(+given[group][i]) >= 0) { return 'yes'; } }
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

  // The two interfaces that banners share. Most speak one of them, and some set WordPress's type and say the rest through
  // Google's. Where WordPress's own script is here it has the answer, and a yes of Google's may be one that another plugin
  // made of its "allowed until refused".
  function fromShared(text) {
    var ours = safe(fromConsentApi)(text);
    var google = safe(fromConsentMode)();
    if (ours === 'yes' || ours === 'no') { return ours; }
    return google === 'no' || !win.wp_has_consent && (google === 'yes' || google === 'waiting') ? google : ours || google;
  }

  function fromConsentApi(text) {
    var type = win.wp_consent_type || !win.waitfor_consent_hook && win.wp_fallback_consent_type || '';
    // It may know of a no from before this shop of a network had a cookie of its own.
    var isFree = type.indexOf('optout') >= 0 && (!win.wp_has_consent || win.wp_has_consent('marketing'));
    var unasked = type || win.waitfor_consent_hook ? (isFree ? 'implied' : 'waiting') : '';
    var said = new RegExp('; ' + ((win.consent_api || {}).cookie_prefix || '\\w*wp_consent') + '_marketing=(allow|deny)').exec(text);
    if (!said) { return unasked; }
    // Usercentrics writes there what its banner starts with, too.
    if (named === SHARED) { return said[1] === 'deny' ? (isTakenBack() ? 'no' : 'waiting') : unasked === 'implied' ? unasked : 'yes'; }
    return said[1] === 'allow' ? 'yes' : 'no';
  }

  // Google's consent mode, which most other banners speak: gtag('consent', 'default' or 'update', {ad_storage: ...}).
  var GOOGLE = 'Google consent mode';
  // A default that names regions goes before one that does not. 0: none that counts here.
  var mode = { denied: 0, granted: 0 };
  function weigh(regions) {
    return !regions || !regions.length ? 1 : inRegion(String(regions).split(',')) ? 2 : 0;
  }

  // Pixel Manager says in the page whether the store asks. Where it does not, it grants everything at every start, and then
  // grants it again. Where it does, it denies by default, but only once its own file has loaded.
  function pixelManager() {
    var data = win.pmwDataLayer || win.wpmDataLayer;
    return data ? (data.general || {}).consent_management || {} : null;
  }

  function isOwnGrant() {
    var manager = mode.hasGrant && pixelManager();
    return !!manager && !manager.explicit_consent;
  }

  function isAskedHere() {
    return mode.denied > 0 && (mode.denied >= mode.granted || isOwnGrant());
  }

  function fromConsentMode() {
    var layer = win.dataLayer || [];
    var manager = pixelManager() || {};
    if (manager.explicit_consent) { mode.denied = Math.max(mode.denied, weigh(manager.restricted_regions)); }
    // Only what came since: what an entry means depends on when it came.
    for (var i = layer.lastIndexOf(mode.last) + 1; i < layer.length; i++) {
      var entry = mode.last = layer[i];
      hasLoader = hasLoader || !!entry && !!entry['g' + 'tm.start'];
      if (!entry || entry[0] !== 'consent' || !entry[2] || !entry[2].ad_storage) { continue; }
      var isGranted = entry[2].ad_storage === 'granted';
      var weight = weigh(entry[2].region);
      if (entry[1] === 'update' && isGranted) {
        // A grant that nobody pressed for is an earlier yes, which a banner tells of at every start, only where nothing is
        // granted here before an answer. Else it is nobody's, and takes back no other banner's question. Pixel Manager, where
        // it asks, tells so of who has answered.
        if (hasPressed || cookie(KNOWN) === 'yes' || (entry[2].source === 'pmw' ? manager.explicit_consent : mode.denied > mode.granted && !isOwnGrant())) { mode.said = 'yes'; } else { mode.isOwn = true; }
      } else if (entry[1] === 'update') {
        // Taking back what was granted is a no. Where it was not, banners also send 'denied' at every start, so it is a no
        // only after an earlier yes, or after a press.
        mode.said = (mode.hasGrant || mode.isOwn) && !isAskedHere() || isTakenBack() ? 'no' : 'waiting';
      } else if (isGranted) {
        mode.hasGrant = true;
        mode.granted = Math.max(mode.granted, weight);
        hasPressed = false;
      } else {
        mode.denied = Math.max(mode.denied, weight);
      }
    }
    if (isAskedHere() && !named) { seen(GOOGLE); }
    return mode.said || (isAskedHere() ? 'waiting' : mode.granted && !mode.isOwn ? 'implied' : '');
  }

  // A default for some countries only. It counts unless the time zone surely puts the visitor elsewhere: outside Europe
  // for a European country, in Europe for another. France has shops overseas, and Russia and Turkey are in both.
  var EUROPE = /^\s*(A[DLTX]|B[AEGY]|C[HYZ]|D[EK]|E[ELS]|F[IOR]|G[BGIR]|H[RU]|I[EMST]|JE|L[ITUV]|M[CDEKT]|N[LO]|P[LT]|R[OSU]|S[EIJKM]|TR|U[AK]|VA|XK)\b/i;
  var AWAY = /^(Africa|America|Antarctica|Asia|Australia|Indian|Pacific)\/(?!Ceuta|Nicosia|Famagusta|Guadeloupe|Martinique|Cayenne|Miquelon|Marigot|St_Barth|Reunion|Mayotte)/;
  function zone() {
    return safe(function () { return win.Intl.DateTimeFormat().resolvedOptions().timeZone; })() || '';
  }

  function inRegion(regions) {
    for (var i = 0; i < regions.length; i++) {
      var isOut = EUROPE.test(regions[i]) ? AWAY.test(zone()) && !/^\s*(RU|TR)/i.test(regions[i]) : /^Europe\//.test(zone());
      if (!isOut) { return true; }
    }
    return false;
  }

  // --- Deciding ------------------------------------------------------------------------------------------------

  // What loads other scripts into a page, a banner among them. Nothing here matches this script's own source, and the
  // best-known name is not in it whole: optimisers look for that in a script to hold it back.
  var LOADERS = /g[t]m\.start['"]?\s*:|\/g[t]m\.js|[?&]id=G[T]M-|stg\.start|piwik\.pro|\/container_\w+\.js|\/utag\b[\w.]*\.js|tiqcdn\.com|adobedtm\.com|cdn\.segment\.com|ensighten\.com|\/cdn-cgi\/zaraz|tagcommander\.com|commander1\.com|btstatic\.com/;
  var hasLoader = false;
  var counted = 0;
  // For how long this page has been awake since it had loaded, in thousandths of a second. A phone that slept, or a
  // browser that kept the page for its back button, loads nothing.
  var awake = 0;
  var last;

  // Whether a banner would be here by now. One that is in the page is there when the page is. One that a tag manager adds
  // comes later, so it gets ten seconds on each page: time on another page says nothing of this one. Two, where the store
  // knows that it has never brought one in this time zone.
  function isSettled() {
    if (doc.readyState === 'loading') { return false; }
    if (!hasLoader && doc.scripts.length !== counted) {
      counted = doc.scripts.length;
      for (var i = 0; !hasLoader && i < counted; i++) { hasLoader = LOADERS.test(doc.scripts[i].outerHTML); }
    }
    return !hasLoader || awake > (word === '00' ? 2e3 : 1e4);
  }

  // 'yes', 'implied' or '' when a click may be recorded, 'no', 'waiting' for a banner's answer, or 'unsure' whether one comes.
  function verdict() {
    if (cfg.gpc && nav.globalPrivacyControl === true) { return 'no'; }
    if (cfg.mode === 'not_needed') { return ''; }
    var said = answer();
    if (said === 'yes' || said === 'no' || said === 'waiting' || isLate) { return said === 'yes' || said === 'no' ? said : 'waiting'; }
    return cfg.mode === 'auto' && (said || isSettled()) ? said : 'unsure';
  }

  var said = '';
  // A click an earlier page recorded, which the store has not confirmed.
  var held = '';
  var askedAt = 0;
  var isForgetting = false;

  function check() {
    var isLoaded = doc.readyState === 'complete';
    lookIntoFrames();
    said = verdict();
    askedAt = said === 'waiting' && isLoaded ? askedAt || seconds() : 0;
    // A banner that came after the store was asked about one. It is told, for those who come by next.
    if (word !== '0' && !cfg.banner && (said === 'waiting' || said === 'no' && named) && (click && click.sealed || cookie(KNOWN) === 'set')) {
      word = '0';
      post('prosper202_seal', bannerField(), function () {});
    }
    // The page before this one has mostly recorded it. Not where that is a page without this script, or a yes came here.
    if (click && click.isSecond && isStored(click)) { click = null; }
    if (said === 'no') {
      unnote();
      // Some banners say no until they have read their own cookie.
      if (isLoaded) { refused(); }
    } else if (said === 'waiting' || said === 'unsure') {
      unnote();
      if (seconds() - askedAt > 2 && askedAt) { mark('asked'); }
      // Also one whose id is in this page's address: the page may change that, and not every page tells the next one.
      if (click && (!click.sealed || click.isNew) && !(seconds() < click.next) && doc.readyState !== 'loading') { seal(); }
    } else {
      mark(said === 'yes' ? said : 'set');
      if (held) {
        send(decode(held));
        held = '';
      }
      if (click) { record(said); } else if (cfg.pay === 2) { note(); }
    }
    if (!click && disarm) { disarm(); }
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
    var now = new Date().getTime();
    awake += now > last && doc.readyState === 'complete' ? Math.min(now - last, 2e3) : 0;
    last = now;
    entry = win.history.state;
    check();
  }

  // A banner in a frame of its own keeps its presses to itself, but has the focus then. Firefox says so only later.
  var isInFrame = false;
  function lookIntoFrames() {
    var was = isInFrame;
    isInFrame = !!doc.activeElement && doc.activeElement.nodeName === 'IFRAME';
    if (isInFrame && !was) { pressed(); }
  }

  function pressed(event) {
    // WooCommerce's checkout presses its own buttons when it starts.
    if (event && event.isTrusted === false) { return; }
    // One in a frame may be noticed after what it did: a no counts then, a yes does not.
    if (!event) { isPressed = isPressed || !!named; }
    answer();
    isPressed = isPressed || !!named;
    hasPressed = true;
    isForgetting = false;
    tries = 0;
    win.clearTimeout(timer);
    timer = win.setTimeout(safe(watch), 250);
  }

  // --- Carrying a waiting click past the next page ----------------------------------------------------------------

  function canCarry() {
    return click && click.sealed && said !== 'no';
  }

  // Answers what puts the address back, for once the browser has read it.
  function carry(element, attribute, address) {
    var old = element.getAttribute(attribute);
    var age = Math.max(1, seconds() - click.at);
    element.setAttribute(attribute, address + '#prosper202-' + (age < 1e3 ? word : '') + age + '-' + click.sealed);
    return function () { if (old === null) { element.removeAttribute(attribute); } else { element.setAttribute(attribute, old); } };
  }

  // An address as the browser reads it. What follows it would else make the space at its end part of it.
  function trimmed(address) {
    return (address || '').replace(/^[\x00-\x20]+|[\x00-\x20]+$/g, '');
  }

  // A link marked as an advertiser's mostly leads to another site, also where its address is the store's own. WooCommerce
  // marks two kinds of its own links so too: the button of a product, and a filter, which leads to this page or to the
  // first of its pages.
  function isAway(link) {
    return /\bsponsored\b/i.test(link.rel) || /\bnofollow\b/i.test(link.rel) && !/add_to_cart_button|product_type_(?!external)/.test(link.className) && win.location.pathname.indexOf(link.pathname) !== 0;
  }

  // Not the right button, which copies links; not a link to this very page, which would no longer load it; and not out of
  // the store's own folder.
  function onPress(event) {
    var link = event.target;
    while (link && link.nodeName !== 'A') { link = link.parentNode; }
    if (!canCarry() || event.defaultPrevented || event.button > 1 || !link || !link.getAttribute) { return; }
    var address = trimmed(link.getAttribute('href'));
    if (address && address.indexOf('#') < 0 && link.host === win.location.host && link.protocol === win.location.protocol && (link.pathname + '/').indexOf(cfg.root) === 0
      && link.href !== win.location.href.split('#')[0] && !link.hasAttribute('download') && !isAway(link)) {
      win.setTimeout(carry(link, 'href', address), 0);
    }
  }

  // A form that pays goes to others.
  var sentAt = 0;
  function carryForm(form) {
    var address = trimmed(form.getAttribute('action')) || win.location.pathname + win.location.search;
    if (!canCarry() || address.indexOf('#') >= 0 || /^[\w+.-]+:|\/\//.test(address) && address.indexOf(win.location.protocol + '//' + win.location.host + '/') !== 0) { return null; }
    sentAt = seconds();
    return carry(form, 'action', address);
  }

  function onSubmit(event) {
    var form = event.target;
    if (cfg.pay || event.defaultPrevented || !form || !form.getAttribute || event.submitter && event.submitter.hasAttribute('formaction')) { return; }
    var back = carryForm(form);
    if (back) { win.setTimeout(back, 0); }
  }

  // While a sealed click waits in this page, and not a moment longer.
  var disarm = null;
  function arm() {
    if (disarm) { return; }
    // Only what is there at the first of these outlives a reload. The page may also stay, as with a download. A banner that
    // opens the page anew with a yes has the next one ask without our short cookie, unless it is set by now: then PHP and
    // this script would make two visitors of one click.
    var leaving = safe(function () { check(); keep(); win.setTimeout(safe(inEntry), 9999); });
    win.addEventListener('beforeunload', leaving);
    // A choice that sends its form at once, as WooCommerce's sort box does, calls its submit(), which tells nobody. Who
    // only reads the form's address finds it as it was.
    var forms = win.HTMLFormElement.prototype;
    var own = forms.submit;
    var ours = function () {
      var back = safe(carryForm)(this);
      try { return own.apply(this, arguments); } finally { if (back) { back(); } }
    };
    if (!cfg.pay) { forms.submit = ours; }
    // WordPress has Chrome fetch a link's page as the button goes down, without what carry() adds as it comes up. Then the
    // page would be asked for twice, so for now WordPress's own word for "not these links" stands above them all.
    var classes = (doc.documentElement || {}).classList;
    if (classes && classes.contains('no-prefetch')) { classes = null; }
    if (classes) { classes.add('no-prefetch'); }
    disarm = function () {
      disarm = null;
      if (classes) { classes.remove('no-prefetch'); }
      win.removeEventListener('beforeunload', leaving);
      if (forms.submit === ours) { forms.submit = own; }
    };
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
    var carried = safe(fromFragment)();
    // A search for the very same again differs from this page in the fragment alone, and the browser stays where it is.
    on('hashchange', function () { if (fromFragment() && seconds() - sentAt < 3) { win.location.reload(); } });
    if (isFramed()) { return; }
    unnote();
    var here = safe(fromAddress)();
    // This very page's own, from before it was left, has its first time. The store opens it for a day. An id in the address
    // is a new click's, but not on the way from one page of the store to the next: there Google's tag puts it into links.
    click = left && seconds() - left.at < 86000 ? left : here && here.ref !== win.location.host && (here.parts.hasId || !carried) ? here : carried || safe(fromReferrer)() || here;
    hasWaited = !!click && !!click.sealed;
    word = click && click.word || '';
    if (!click && !hasOurs() && cfg.pay !== 2) { return; }
    held = cookie(CLICK);

    // It reaches the window too.
    on('DOMContentLoaded', check);
    on('load', check);
    on('pagehide', check);
    on('click', pressed, true);
    on('blur', lookIntoFrames);
    // On window and not before: every other script has had the click first, and sees the link as it was.
    on('click', onPress);
    on('auxclick', onPress);
    on('submit', onSubmit);
    on('pagehide', keepLate);
    on('pageshow', function (event) {
      if (event.persisted) { awake = 0; }
      inEntry();
    });
    on('UC_CONSENT', function (event) { told = event.detail; });
    if (click && click.sealed) { arm(); }
    last = new Date().getTime();
    safe(watch)();
  }

  // A page opened ahead of time is not a visit until it is shown.
  if (doc.prerendering) {
    doc.addEventListener('prerenderingchange', safe(start), { once: true });
  } else {
    safe(start)();
  }
})
