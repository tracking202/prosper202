<?php
declare(strict_types=1);
use UAParser\Parser;
header('Content-type: application/javascript');
header('Cache-Control: no-cache, no-store, max-age=0, must-revalidate');
header('Expires: Sun, 03 Feb 2008 05:00:00 GMT'); // Date in the past
header("Pragma: no-cache");
include_once(substr(__DIR__, 0,-19) . '/202-config/connect2.php');
// The script calls this install back on the scheme the page loaded it over.
// HTTPS alone is unset behind a TLS-terminating proxy, and an http:// call
// from an https page is blocked as mixed content; p202_request_is_https()
// believes the proxy, as every other URL of this install's does.
require_once substr(__DIR__, 0, -19) . '/202-config/request-https.php';
$strProtocol = p202_request_is_https($_SERVER) ? 'https' : 'http';

// Process geo/UA data once (previously duplicated in both _.t202Data and t202Data)
$visitorIp = \Prosper202\Http\VisitorIp::fromServer($_SERVER);
$data = getGeoData($visitorIp);
if($data['country']==='Unknown country')
    $data['country']='';
if($data['country_code']==='non')
   $data['country_code']='';
if($data['region']==='Unknown region')
    $data['region']='';
if($data['city']==='Unknown city')
    $data['city']='';
if($data['postal_code']==='Unknown postal code')
    $data['postal_code']='';

$parser = Parser::create();
$detect = new DeviceDetect();
$ua = $detect->getUserAgent();
$result = $parser->parse($ua);

$IspData = getIspData($visitorIp);
if($IspData==="Unknown ISP/Carrier")
    $data['isp']='';
else
    $data['isp']=$IspData;

// Build the geo data object safely using json_encode to prevent XSS
$t202ServerData = [
    't202Country' => $data['country'],
    't202CountryCode' => $data['country_code'],
    't202Region' => $data['region'],
    't202City' => $data['city'],
    't202Postal' => $data['postal_code'],
    't202Browser' => $result->ua->family,
    't202OS' => $result->os->family,
    't202Device' => $result->device->family,
    't202ISP' => $data['isp'],
];

// Mapping of URL parameter names to their t202DataObj keys for client-side values.
// Server-side keys (geo/UA) are already in $t202ServerData above.
$t202ClientParamMap = [
    't202kw' => 't202kw',
    'c1' => 't202c1',
    'c2' => 't202c2',
    'c3' => 't202c3',
    'c4' => 't202c4',
    'utm_source' => 't202utm_source',
    'utm_medium' => 't202utm_medium',
    'utm_term' => 't202utm_term',
    'utm_content' => 't202utm_content',
    'utm_campaign' => 't202utm_campaign',
];

// Resolve custom variables server-side to eliminate an extra HTTP round-trip.
// Try t202id first; fall back to lpip → tracker lookup for pages without t202id.
$t202CustomVars = [];
// Named is any t202id sent, a list included, as record_adv.php reads it: a
// list names a tracker no id can be read from. Ids are read only from a
// string.
$t202Named = ($_GET['t202id'] ?? '') !== '';
$t202TrackerId = \Prosper202\Click\PublicId::parse(\Prosper202\Click\ClickRequest::string($_GET, 't202id'));
$t202LandingPageId = \Prosper202\Click\PublicId::parse(\Prosper202\Click\ClickRequest::string($_GET, 'lpip'));
try {
    $t202Reads = \Prosper202\Repository\LookupRepositoryFactory::liveReads($db);
    // The traffic source's variables: the named tracker's (on a named page,
    // only when it is the page's account's), or for a page reached without
    // one, a tracker of the page's campaign of the page's account. Each
    // source only when it is the tracker's account's.
    if ($t202Named) {
        if ($t202TrackerId === null) {
            $cv_row = null;
        } elseif ($t202LandingPageId !== null) {
            $cv_row = $t202Reads->landingPageVisitVariables($t202LandingPageId, $t202TrackerId);
        } else {
            $cv_row = $t202Reads->tracker($t202TrackerId);
        }
    } else {
        $cv_row = $t202LandingPageId === null ? null : $t202Reads->landingPageTrackerVariables($t202LandingPageId);
    }
    if ($cv_row !== null) {
        // The source's variable names (TrackerVariables: NULL or none is no
        // variables; a variable named "0" is one).
        $t202CustomVars = array_column(\Prosper202\Click\TrackerVariables::pairs($cv_row), 0);
    }
} catch (\Throwable $cvError) {
    // A failed read is not "no variables": served, the script would capture
    // none of the source's values on this view, with nothing said.
    error_log('landing.php: could not read the traffic source variables: ' . $cvError->getMessage());
    http_response_code(500);
    exit;
}

// Whether this page's campaign lets identity signals be captured: the same
// campaign record.php will use (a simple landing page's own campaign; an
// advanced page's tracker's campaign, when there is one). The script must not
// read, mint or send the page's visitor id for a campaign that has capture
// off: an id sent from here could still link the visitor through another
// campaign later. A setting that cannot be read turns capture off (CLAUDE.md
// #11); a page with no campaign at all leaves it on, as record.php does.
$p202CampaignCapture = false;
if ($t202LandingPageId !== null) {
    try {
        $identityRow = \Prosper202\Repository\LookupRepositoryFactory::liveReads($db)
            ->landingPageCapture($t202LandingPageId, $t202TrackerId);
        if ($identityRow !== null) {
            // A t202id that does not parse still named a tracker.
            $p202CampaignCapture = (int) $identityRow['landing_page_type'] === 1
                ? \Prosper202\Identity\RequestSignals::trackerAllows($t202Named, $identityRow)
                : \Prosper202\Identity\RequestSignals::campaignAllows($identityRow['lp_setting'] ?? '0');
        }
    } catch (\Throwable $identityError) {
        error_log('landing.php: could not read the campaign identity setting for lpip '
            . $t202LandingPageId . ': ' . $identityError->getMessage());
        $p202CampaignCapture = false;
    }
}

// 1.9.56's other segments. The visitor's IP only when the page's account's
// masking switch leaves this visitor's whole; dates in that account's zone.
$t202ServerData['t202IP'] = '';
$p202PageOwner = isset($identityRow) ? (int) ($identityRow['page_user_id'] ?? 0) : 0;
if ($p202PageOwner > 0) {
    p202ApplyOwnerPrivacy($p202PageOwner);
    if (!p202AddressMasked()) {
        $t202ServerData['t202IP'] = $visitorIp;
    }
}
$p202PageNow = new DateTimeImmutable('now', new DateTimeZone(
    \Prosper202\Report\AccountZone::normalize(isset($identityRow) ? ($identityRow['page_timezone'] ?? null) : null)
));
foreach ([
    't202DayOfWeek' => 'l', 't202DayOfWeekShort' => 'D', 't202MonthOfYear' => 'F', 't202MonthOfYearShort' => 'M',
    't202DayOfMonth' => 'j', 't202Year' => 'Y', 't202YearShort' => 'y',
] as $p202Segment => $p202Format) {
    $t202ServerData[$p202Segment] = $p202PageNow->format($p202Format);
}

// The page's split test (Prosper202\Setup\LandingPageSplitTest): null for
// none running, false when it could not be read. The visitor goes on: the
// script then shows and sends no variant, and keeps the one the visitor has.
$p202Split = null;
if ($t202LandingPageId !== null) {
    try {
        $p202Split = (new \Prosper202\Setup\LandingPageSplitTest(new \Prosper202\Database\Connection($db)))
            ->forPage($t202LandingPageId);
    } catch (\Throwable $splitError) {
        error_log('landing.php: could not read the split test for lpip ' . $t202LandingPageId . ': '
            . $splitError->getMessage());
        $p202Split = false;
    }
}

$baseUrl = $strProtocol . '://' . getTrackingDomain() . get_absolute_url();
// p202_beacon=0: a page that only reports events (a thank-you page on the
// same site as the landing page) loads the script without recording its own
// view as a click, so p202.track() ties its events to the visitor's landing
// page click rather than to a new one.
$p202SendsBeacon = (string) ($_GET['p202_beacon'] ?? '1') !== '0';

// Every value the script is given, encoded before any of it is sent. Text
// that is not UTF-8 (a query string, a User-Agent, a stored name) is
// substituted: a failed encode printed nothing, and `var lpip = ;` stopped
// the whole script. Any other failure throws here, a 500, not half a script.
$p202Js = static fn (mixed $value, bool $unescapedUnicode = false): string => json_encode(
    $value,
    ($unescapedUnicode ? JSON_UNESCAPED_UNICODE : 0) | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
);
$lpip_js = $p202Js(\Prosper202\Click\ClickRequest::string($_GET, 'lpip'));
$p202TrackerHostJs = $p202Js((string) parse_url($baseUrl, PHP_URL_HOST));
$p202CampaignCaptureJs = $p202Js($p202CampaignCapture);
$p202CustomVarsJs = $p202Js($t202CustomVars);
$p202BeaconFinishedJs = $p202Js(!$p202SendsBeacon);
// PurLinks are on for every landing page, as in 1.9.56; p202_purlink=0 opts a snippet out.
$p202PurLinkRequestedJs = $p202Js($p202SendsBeacon && isset($identityRow) && \Prosper202\Click\PurLinkPageview::requestedBy($_GET));
$p202PurLinkBaseJs = $p202Js($baseUrl);
$p202PurLinkAdvancedJs = $p202Js(isset($identityRow) && (int) $identityRow['landing_page_type'] === 1);
// The deferred pixel: p202_defpixel=1, or defpixel=1 from a 1.9.56 snippet.
$p202PurLinkDeferredJs = $p202Js(($_GET['p202_defpixel'] ?? $_GET['defpixel'] ?? null) === '1');
$p202ServerDataJs = $p202Js($t202ServerData, true);
$p202ClientParamMapJs = $p202Js($t202ClientParamMap);
$p202DcsUpdateUrlJs = $p202Js($baseUrl . 'tracking202/static/dcs-update.php');
$p202SplitJs = $p202Js($p202Split);
// What the page shows visitors from an AI ad (Prosper202\Setup\LandingPageAiStep):
// null for nothing, and when it cannot be read; the page then stays as it is.
$p202AiStep = null;
if ($t202LandingPageId !== null && $p202SendsBeacon) {
    try {
        $p202AiStep = (new \Prosper202\Setup\LandingPageAiStep(new \Prosper202\Database\Connection($db)))
            ->forPage($t202LandingPageId, $t202TrackerId, $_SERVER);
    } catch (\Throwable $aiStepError) {
        error_log('landing.php: could not read the AI ad step for lpip ' . $t202LandingPageId . ': '
            . $aiStepError->getMessage());
    }
}
$p202AiStepJs = $p202Js($p202AiStep, true);
$p202AiStepUrlJs = $p202Js($baseUrl . 'tracking202/static/ai-step.php');
// Consent (Prosper202\Consent\BannerSettings): whether the account's privacy
// setting holds this visitor back until they say yes, and the account's
// banner and consent tool settings. Settings that cannot be read show no
// banner and read the page's tool: the visitor stays unasked, so unlinked.
$p202ConsentRequired = $p202PageOwner > 0
    && p202PrivacySwitches()->holdsBack(\Prosper202\Http\PrivacyPurpose::Consent, p202VisitorMayBeInEu(...));
$p202Consent = \Prosper202\Consent\BannerSettings::defaults();
if ($p202PageOwner > 0) {
    try {
        $p202Consent = \Prosper202\Consent\BannerSettings::forAccount(
            new \Prosper202\Database\Connection($db),
            $p202PageOwner
        );
    } catch (\Throwable $consentError) {
        error_log('landing.php: could not read the consent settings of account ' . $p202PageOwner . ': '
            . $consentError->getMessage());
        $p202Consent = \Prosper202\Consent\BannerSettings::unreadable();
    }
}
$p202ConsentRequiredJs = $p202Js($p202ConsentRequired);
$p202ConsentSettingsJs = $p202Js($p202Consent->forScript(), true);
$p202ConsentUrlJs = $p202Js($p202SendsBeacon && isset($identityRow) ? $baseUrl . 'tracking202/static/consent.php' : '');
?>

(function() {
var _params = new URLSearchParams(window.location.search);

function t202GetVar(name) {
	var values = _params.getAll(name);
	return values.join(', ');
}

function t202Enc(e) {
	return encodeURIComponent(e);
}

function createCookie(name, value, days) {
	// A recording response can arrive after the visitor withdraws consent.
	var clickCookie = name === 'tracking202ctx' || name === 'tracking202subid'
        || name === 'tracking202subid-legacy' || name.indexOf('tracking202subid_a_') === 0
        || name.indexOf('_t202SubidOrig') === 0;
	if (clickCookie && value !== '') {
		if (p202PurLinkRevoked || !p202ConsentGiven()) { return; }
		if (window.p202 && typeof window.p202.clickContext === 'function') {
			var context = window.p202.clickContext();
			if (context.status !== 'ready') { return; }
            if (name === 'tracking202ctx' && context.t202ctx !== value) { return; }
            if (name === 'tracking202subid' && context.subid !== value) { return; }
		}
	}
	if ((name === 'tracking202p13n' || name === 'tracking202p13nh') && value !== '' && p202VisitorRefused()) { return; }
	var expires = "";
	if (days) {
		var date = new Date();
		date.setTime(date.getTime() + (days * 24 * 60 * 60 * 1000));
		expires = "; expires=" + date.toGMTString();
	}
	document.cookie = name + "=" + value + expires + "; path=/";
}

function readCookie(name) {
	var nameEQ = name + "=";
	var ca = document.cookie.split(';');
	for (var i = 0; i < ca.length; i++) {
		var c = ca[i];
		while (c.charAt(0) === ' ') c = c.substring(1, c.length);
		if (c.indexOf(nameEQ) === 0) return c.substring(nameEQ.length, c.length);
	}
	return null;
}

function eraseCookie(name) {
	createCookie(name, "", -1);
}

// Expose cookie/param functions globally for record_simple.php, record_adv.php,
// and outbound JS redirect snippets that depend on them
window.t202GetVar = t202GetVar;
window.t202Enc = t202Enc;
window.createCookie = createCookie;
window.readCookie = readCookie;
window.eraseCookie = eraseCookie;

// A recording pageview starts without signed attribution. Only its recorder
// may supply fresh context; on failure the optimizer uses its fallback.
if (!<?php echo $p202BeaconFinishedJs; ?> && !document.getElementById('recjs')) {
    p202ClickContextForget();
}

// Read URL params once — shared between tracking init and dynamic content
var t202kw = readCookie('t202forcedkw') || t202GetVar('t202kw');
var c1 = t202GetVar('c1');
var c2 = t202GetVar('c2');
var c3 = t202GetVar('c3');
var c4 = t202GetVar('c4');
var utm_source = t202GetVar('utm_source');
var utm_medium = t202GetVar('utm_medium');
var utm_term = t202GetVar('utm_term');
var utm_content = t202GetVar('utm_content');
var utm_campaign = t202GetVar('utm_campaign');

// 1.9.56's t202Settings: a key of dcs.t202DataObj given a value
// ({t202C1: 'home'}), and t202UrlVars naming the URL parameter a key is read
// from ({t202Kw: 'q'}), which wins when the URL has it. Applied before the
// pageview is sent, so the click is recorded with them.
var p202SettingParams = {t202kw: 't202kw', t202c1: 'c1', t202c2: 'c2', t202c3: 'c3', t202c4: 'c4',
    t202utm_source: 'utm_source', t202utm_medium: 'utm_medium', t202utm_term: 'utm_term',
    t202utm_content: 'utm_content', t202utm_campaign: 'utm_campaign', t202pubid: 't202pubid',
    t202gclid: 'gclid', t202gbraid: 'gbraid', t202wbraid: 'wbraid', t202ttclid: 'ttclid',
    t202msclkid: 'msclkid', t202fbclid: 'fbclid', t202oppref: 'oppref'};
// Settings of their own, and what only the tracker knows.
var p202SettingNotAValue = /^t202(urlvars|usesubidorig|expiresubidorig|subid|subidorig|sourceid|ip)$/i;
var p202SettingValues = {};
var p202SettingWarned = {};
// Once per message: the page's own settings, so its author is told what was not used.
function p202SettingWarn(message) {
    if (p202SettingWarned[message] || !window.console || !window.console.warn) { return; }
    p202SettingWarned[message] = true;
    window.console.warn('Prosper202: ' + message);
}
// One setting, or undefined; a getter that throws is said, never thrown on.
function p202Setting(name) {
    try {
        var s = window.t202Settings;
        return (s && typeof s === 'object') ? s[name] : undefined;
    } catch (e) {
        p202SettingWarn('t202Settings.' + name + ' could not be read, and is not used.');
        return undefined;
    }
}
var p202SettingsApplied = false;
var p202DcsSet = null;
// A value the pageview sends: the page's setting for it, else the URL's.
function p202Var(param) {
    var set = Object.prototype.hasOwnProperty.call(p202SettingValues, param);
    return set ? p202SettingValues[param] : t202GetVar(param);
}
function p202ApplySettings() {
    if (p202SettingsApplied) { return; }
    p202SettingsApplied = true;
    try {
        p202ApplyTheSettings();
    } catch (e) {
        p202SettingWarn('t202Settings could not be read, and is not used.');
    }
}
function p202ApplyTheSettings() {
    var s = window.t202Settings;
    if (!s || typeof s !== 'object') { return; }
    var own = Object.prototype.hasOwnProperty, data = {}, any = false, key, text, value;
    for (key in s) {
        if (!own.call(s, key)) { continue; }
        if (p202SettingNotAValue.test(key)) {
            if (/^t202(subid|subidorig|sourceid|ip)$/i.test(key)) {
                p202SettingWarn('t202Settings.' + key + ' cannot be set by the page, and is not used.');
            }
            continue;
        }
        value = p202Setting(key);
        if (value === undefined) { continue; }
        text = typeof value === 'number' && isFinite(value) ? String(value) : value;
        if (typeof text !== 'string') {
            p202SettingWarn('t202Settings.' + key + ' is not text or a number, and is not used.');
            continue;
        }
        if (text !== '') { data[key] = text; any = true; }
    }
    var map = p202Setting('t202UrlVars');
    if (map && typeof map === 'object') {
        for (key in map) {
            if (!own.call(map, key)) { continue; }
            try { value = map[key]; } catch (e) { value = null; }
            if (typeof value !== 'string' || value === '') {
                p202SettingWarn('t202Settings.t202UrlVars.' + key + ' does not name a URL parameter, and is not used.');
                continue;
            }
            if (p202SettingNotAValue.test(key)) {
                p202SettingWarn('t202Settings.t202UrlVars.' + key + ' cannot be set by the page, and is not used.');
                continue;
            }
            text = t202GetVar(value);
            if (text !== '') { data[key] = text; any = true; }
        }
    }
    if (!any) { return; }
    for (key in data) {
        if (own.call(data, key) && own.call(p202SettingParams, key.toLowerCase())) {
            p202SettingValues[p202SettingParams[key.toLowerCase()]] = data[key];
        }
    }
    t202kw = readCookie('t202forcedkw') || p202Var('t202kw');
    c1 = p202Var('c1'); c2 = p202Var('c2'); c3 = p202Var('c3'); c4 = p202VariantC4(p202Var('c4'));
    // What the page shows as C4 is what the click is sent with.
    for (key in data) {
        if (own.call(data, key) && key.toLowerCase() === 't202c4') { data[key] = c4; }
    }
    utm_source = p202Var('utm_source'); utm_medium = p202Var('utm_medium'); utm_term = p202Var('utm_term');
    utm_content = p202Var('utm_content'); utm_campaign = p202Var('utm_campaign');
    if (p202DcsSet) { p202DcsSet(data); }
    if (p202PurLinkEnabled && window.p202PurLink) { p202ConfigurePurLinks(p202PurLinkPending); }
}

// --- First-party identity (plan §6.2) ---
// The landing page's own visitor id (p202lpid): 128 random bits kept in this
// site's localStorage, sent with the pageview and added to links into the
// tracker, so clicks through this site's pages link to one visitor even when
// the tracking domain's cookie is blocked. It is never a fingerprint.
//
// Consent: a visitor the account's privacy setting holds back (in Europe
// under "eu", everyone under "all") is asked first. Until they say yes no id
// is kept or sent and nothing on the page is linked to them; having said
// nothing is not a refusal either, so the click is not held back for good.
// Anyone else is tracked unless they refuse. p202.consent(true|false) — or
// the built-in banner, or the page's IAB TCF or Google Consent Mode tool —
// gives the answer; ?p202_consent=0 on the URL refuses. A yes is kept for
// 13 months and then asked again; a refusal is kept. Global Privacy Control
// (navigator.globalPrivacyControl) refuses, and a yes does not override it.
var P202_LPID_KEY = 'p202lpid';
var P202_CONSENT_KEY = 'p202_consent';
var P202_CONSENT_AT_KEY = 'p202_consent_at';
var P202_CONSENT_LIFETIME = 395 * 86400000;
// What the page's Google Consent Mode tool said of ad_user_data beside the
// yes kept: '1' granted, '0' not. Gone with the yes.
var P202_CONSENT_ADS_KEY = 'p202_consent_ads';
var p202TrackerHost = <?php echo $p202TrackerHostJs; ?>;
// Off when this page's campaign has identity capture off: no id is read,
// minted or sent, and links into the tracker are left alone.
var p202CampaignCapture = <?php echo $p202CampaignCaptureJs; ?>;
// Whether this visitor must say yes first (the account's privacy setting).
var p202ConsentRequired = <?php echo $p202ConsentRequiredJs; ?>;
var p202Gpc = false;
try { p202Gpc = navigator.globalPrivacyControl === true; } catch (e) { /* no signal */ }
// The page's answer set before the snippet: `window.p202 = {consent: true|false}`.
var p202ConsentPreset = (window.p202 && typeof window.p202 === 'object') ? window.p202.consent : undefined;

function p202Store(op, key, value) {
	try {
		if (op === 'get') { return window.localStorage.getItem(key); }
		if (op === 'set') { window.localStorage.setItem(key, value); }
		if (op === 'del') { window.localStorage.removeItem(key); }
	} catch (e) { /* storage blocked: no id, nothing linked */ }
	return null;
}

// 'refused', 'granted' (a yes this visitor gave), 'implied' (no answer, and
// none is needed) or 'pending' (no answer, and one is needed).
function p202ConsentState() {
    if (p202Gpc) { return 'refused'; }
    var stored = p202Store('get', P202_CONSENT_KEY);
    if (stored === '0') { return 'refused'; }
    if (stored === '1') {
        var at = Number(p202Store('get', P202_CONSENT_AT_KEY));
        var age = Date.now() - at;
        if (at > 0 && isFinite(age) && age >= 0 && age < P202_CONSENT_LIFETIME) { return 'granted'; }
        p202Store('del', P202_CONSENT_KEY);
        p202Store('del', P202_CONSENT_AT_KEY);
    }
    return p202ConsentRequired ? 'pending' : 'implied';
}

// Whether the page may keep and send this visitor's id.
function p202ConsentGiven() {
    var state = p202ConsentState();
    return state === 'granted' || state === 'implied';
}

function p202Lpid() {
	if (!p202CampaignCapture || !p202ConsentGiven()) { return ''; }
	var id = p202Store('get', P202_LPID_KEY);
	if (id && /^[0-9a-f]{32}$/.test(id)) { return id; }
	try {
		var bytes = new Uint8Array(16);
		window.crypto.getRandomValues(bytes);
		id = '';
		for (var i = 0; i < bytes.length; i++) { id += ('0' + bytes[i].toString(16)).slice(-2); }
	} catch (e) { return ''; }
	p202Store('set', P202_LPID_KEY, id);
	return p202Store('get', P202_LPID_KEY) === id ? id : '';
}

// A query name as PHP's $_GET files it: cut at a NUL, leading spaces dropped,
// a space or a dot before the first [ made _, an unmatched [ made _, and a
// [...] making the value a list ({name, list}; null for a name PHP drops).
function p202PhpName(name) {
    var nul = name.indexOf('\0');
    var n = (nul < 0 ? name : name.slice(0, nul)).replace(/^ +/, '');
    var open = n.indexOf('[');
    if (open === 0) { return null; }
    var list = open > 0 && n.indexOf(']', open) > open;
    var head = open < 0 ? n : n.slice(0, open);
    var tail = open < 0 || list ? '' : '_' + n.slice(open + 1);
    return {name: head.replace(/[ .]/g, '_') + tail, list: list};
}
// The page URL's value for key as the tracker reads it
// (RequestSignals::consentGiven()): undefined when PHP sees none, null when
// it is a list, else the last spelling PHP folds onto the name
// (p202.consent, p202_consent[] ...).
function p202PhpParam(params, key) {
    var found;
    params.forEach(function(value, name) {
        var as = p202PhpName(name);
        if (as && as.name === key) { found = as.list ? null : value; }
    });
    return found;
}
// A refusal given before this script runs: ?p202_consent on the page URL as
// anything but 1, read as the tracker reads it (PHP's trim(), whose
// characters these are), or `window.p202 = {consent: false}` set by the
// page's consent tool ahead of the snippet. A 1 on the URL is not taken as
// a yes: a link anyone can copy is not this visitor's answer.
var p202ConsentParam = p202PhpParam(_params, P202_CONSENT_KEY);
var p202Refused = p202ConsentParam !== undefined
    && (p202ConsentParam === null || p202ConsentParam.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '') !== '1');
if (p202Refused || p202ConsentPreset === false) {
    var p202PurLinkInitialRefusal = true;
    p202Store('set', P202_CONSENT_KEY, '0');
    p202Store('del', P202_CONSENT_AT_KEY);
    p202Store('del', P202_CONSENT_ADS_KEY);
    p202Store('del', P202_LPID_KEY);
    p202SubidOrigForget();
    p202ClickContextForget(true);
}

window.p202 = (window.p202 && typeof window.p202 === 'object') ? window.p202 : {};
// Where the next answer came from, for its record: the built-in banner and
// the tool readers set it (p202Choose()); a page's own call is 'page'.
var p202NextSource = 'page';
window.p202.consent = function(given) {
    var source = p202NextSource;
    p202NextSource = 'page';
    var before = p202ConsentState();
	if (given === false) {
		p202Store('set', P202_CONSENT_KEY, '0');
        p202Store('del', P202_CONSENT_AT_KEY);
        p202Store('del', P202_CONSENT_ADS_KEY);
		p202Store('del', P202_LPID_KEY);
        p202Store('del', P202_VARIANT_KEY);
        p202PurLinkRevoked = true;
        p202PurLinkPending = null;
        p202SubidOrigForget();
        p202ClickContextForget(true);
        p202ConfigurePurLinks(null);
    } else if (given === true && !p202Gpc && before !== 'granted') {
        p202Store('set', P202_CONSENT_KEY, '1');
        p202Store('set', P202_CONSENT_AT_KEY, String(Date.now()));
        p202Store('del', P202_CONSENT_ADS_KEY);
        p202PurLinkRevoked = false;
	}
    var after = p202ConsentState();
    if (after !== before) { p202ConsentChanged(before, after, source); }
	return p202ConsentGiven();
};
window.p202.consentState = function() { return p202ConsentState(); };
window.p202.lpid = p202Lpid;
function p202Choose(given, source) {
    p202NextSource = source;
    try { return window.p202.consent(given); } finally { p202NextSource = 'page'; }
}

// A choice made on this page reaches the tracker with the proof this
// pageview's record request gave (ConsentIntake): a yes links this pageview's
// click, a refusal holds it back, and either is recorded. Sent in order.
var p202ConsentUrl = <?php echo $p202ConsentUrlJs; ?>;
var p202ConsentSettings = <?php echo $p202ConsentSettingsJs; ?>;
var p202ConsentProofValue = '';
var p202ConsentOutbox = [];
var p202ConsentChain = null;
// The state the pageview's record request carried: a yes it carried needs
// no second link.
var p202BeaconState = null;
function p202ConsentChanged(before, after, source) {
    var choice = '';
    if (after === 'granted') {
        choice = 'granted';
    } else if (after === 'refused') {
        choice = before === 'granted' ? 'withdrawn' : 'refused';
    }
    if (choice !== '') {
        var ads = source === 'consent_mode' && choice === 'granted';
        if (ads) { p202Store('set', P202_CONSENT_ADS_KEY, p202AdUserData === true ? '1' : '0'); }
        if (ads && p202AdUserData === true) { source = 'consent_mode_ads'; }
        p202ConsentOutbox.push({choice: choice, source: source});
        p202ConsentFlush();
        p202AdUserDataChanged();
    }
    try {
        var tool = source === 'consent_mode_ads' ? 'consent_mode' : source;
        document.dispatchEvent(new CustomEvent('p202:consent', {detail: {state: after, source: tool}}));
    } catch (e) { /* no CustomEvent: the page reads p202.consentState() */ }
}
// ad_user_data said beside a yes that stands, once per change: refused, it
// is recorded as consent_mode, which holds the click back from Google
// (RecordedYes); granted after that, as consent_mode_ads. Never a withdrawal.
var p202AdUserData;
function p202AdUserDataChanged() {
    if (typeof p202AdUserData !== 'boolean' || p202ConsentState() !== 'granted') { return; }
    var kept = p202Store('get', P202_CONSENT_ADS_KEY);
    if (p202AdUserData ? kept !== '0' : kept === '0') { return; }
    p202Store('set', P202_CONSENT_ADS_KEY, p202AdUserData ? '1' : '0');
    var source = p202AdUserData ? 'consent_mode_ads' : 'consent_mode';
    p202ConsentOutbox.push({choice: 'granted', source: source, again: true});
    p202ConsentFlush();
}
function p202ConsentPost(body, url) {
    url = url || p202ConsentUrl;
    try {
        if (window.fetch) {
            return window.fetch(url, {
                method: 'POST', body: body, keepalive: true, mode: 'cors', credentials: 'omit',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'}
            }).then(function() {}, function() {});
        }
        if (navigator.sendBeacon) {
            navigator.sendBeacon(url, new Blob([body], {type: 'application/x-www-form-urlencoded'}));
        }
    } catch (e) { /* the page goes on; the next pageview carries the answer */ }
    return null;
}
function p202ConsentBody(item) {
    var body = 'proof=' + t202Enc(p202ConsentProofValue) + '&choice=' + item.choice + '&source=' + item.source;
    if (item.source === 'banner' && p202ConsentSettings && p202ConsentSettings.notice) {
        body += '&notice=' + t202Enc(p202ConsentSettings.notice);
    }
    if (item.choice === 'granted' && !item.again && p202BeaconState !== 'granted') {
        var id = p202Lpid();
        if (id) { body += '&p202lpid=' + t202Enc(id); }
        var cust = t202GetVar('cust') || t202GetVar('customer_ref');
        if (cust && t202GetVar('cust_sig')) {
            body += '&cust=' + t202Enc(cust)
                + '&cust_type=' + t202Enc(t202GetVar('cust_type') || t202GetVar('customer_ref_type'))
                + '&cust_sig=' + t202Enc(t202GetVar('cust_sig'));
        }
    }
    return body;
}
function p202ConsentFlush() {
    if (!p202ConsentProofValue || !p202ConsentUrl) { return; }
    while (p202ConsentOutbox.length > 0) {
        var body = p202ConsentBody(p202ConsentOutbox.shift());
        if (p202ConsentChain && typeof p202ConsentChain.then === 'function') {
            p202ConsentChain = p202ConsentChain.then((function(b) {
                return function() { return p202ConsentPost(b); };
            })(body));
        } else {
            p202ConsentChain = p202ConsentPost(body);
        }
    }
}
window.p202ConsentProof = function(proof) {
    if (typeof proof !== 'string' || proof === '' || p202ConsentProofValue !== '') { return; }
    p202ConsentProofValue = proof;
    p202ConsentFlush();
};
// `window.p202 = {consent: true}` set ahead of the snippet: the page's own
// yes. `{consentTool: true}`: the page asks through a tool of its own and
// calls p202.consent() with the answer, so no banner is shown.
if (p202ConsentPreset === true && !p202Refused) { p202Choose(true, 'page'); }
var p202ConsentToolPreset = !!(window.p202 && window.p202.consentTool === true);

// --- The page's consent tool ---
// Read when the account's setting allows (Personal settings > Consent):
// - IAB TCF v2: a yes is consent to purposes 1 (store and access
//   information on a device) and 7 (measure ad performance), given to the
//   publisher or to purposes generally; any other decision is a refusal.
//   A TC string that says GDPR does not apply decides nothing.
// - Google Consent Mode: a gtag('consent', 'update', ...) with ad_storage
//   granted is a yes and denied a refusal; a 'default' decides nothing.
//   Google is told ad_user_data granted only when an update granted that too.
// Either tool's presence keeps the built-in banner away.
var p202ToolSeen = p202ConsentToolPreset;
function p202ToolAnswer(given, source) {
    p202ToolSeen = true;
    p202HideBanner();
    var state = p202ConsentState();
    if (given ? state !== 'granted' : state !== 'refused') { p202Choose(given, source); }
}
var p202TcfListening = false;
function p202ReadTcf() {
    if (p202TcfListening || typeof window.__tcfapi !== 'function') { return; }
    p202TcfListening = true;
    p202ToolSeen = true;
    p202HideBanner();
    var allowed = function(set, purpose) { return !!(set && set[purpose] === true); };
    try {
        window.__tcfapi('addEventListener', 2, function(tc, success) {
            if (!success || !tc) { return; }
            if (tc.eventStatus !== 'tcloaded' && tc.eventStatus !== 'useractioncomplete') { return; }
            if (tc.gdprApplies === false) { return; }
            var general = tc.purpose ? tc.purpose.consents : null;
            var publisher = tc.publisher ? tc.publisher.consents : null;
            var yes = (allowed(general, 1) || allowed(publisher, 1)) && (allowed(general, 7) || allowed(publisher, 7));
            p202ToolAnswer(yes, 'tcf');
        });
    } catch (e) { /* a CMP that throws decides nothing */ }
}
var p202ConsentModeRead = 0;
var p202ConsentModeList = null;
function p202ReadConsentMode() {
    var list = window.dataLayer;
    if (!list || typeof list.length !== 'number') { return; }
    if (list !== p202ConsentModeList) { p202ConsentModeList = list; p202ConsentModeRead = 0; }
    if (p202ConsentModeRead >= list.length) { return; }
    // The latest ad_user_data first, so a yes read below is recorded with it.
    for (var i = p202ConsentModeRead; i < list.length; i++) {
        try {
            if (list[i][0] !== 'consent' || list[i][1] !== 'update') { continue; }
            var data = list[i][2].ad_user_data;
            if (data !== undefined) { p202AdUserData = data === 'granted'; }
        } catch (e) { /* an entry we cannot read decides nothing */ }
    }
    for (; p202ConsentModeRead < list.length; p202ConsentModeRead++) {
        var entry = list[p202ConsentModeRead];
        try {
            if (!entry || entry[0] !== 'consent' || !entry[2] || typeof entry[2] !== 'object') { continue; }
            if (entry[1] === 'default' || entry[1] === 'update') { p202ToolSeen = true; p202HideBanner(); }
            if (entry[1] !== 'update') { continue; }
            var ad = entry[2].ad_storage;
            if (ad === 'granted' || ad === 'denied') { p202ToolAnswer(ad === 'granted', 'consent_mode'); }
        } catch (e) { /* an entry we cannot read decides nothing */ }
    }
    p202AdUserDataChanged();
}
function p202ReadTools() {
    if (!p202ConsentSettings || p202ConsentSettings.tools !== true) { return; }
    p202ReadTcf();
    p202ReadConsentMode();
}
if (p202ConsentSettings && p202ConsentSettings.tools === true) {
    // First once this script has set up (before the pageview is sent, which
    // then carries an answer the tool already had); then a tool loaded
    // later, or one that replaces dataLayer.push, is read on the next look:
    // a length check each second.
    setTimeout(p202ReadTools, 0);
    try { setInterval(p202ReadTools, 1000); } catch (e) { /* read once */ }
}

// --- The built-in banner ---
// Shown to a visitor who must be asked and has not answered, when the
// account has it on and the page has no consent tool. Accept and Reject are
// equal; the wording is the account's (shown as text, never as HTML). Once
// answered, the choice can be changed from any element marked
// data-p202-consent-settings, or else from a small button in the corner.
var p202BannerHost = null;
var p202ReopenHost = null;
function p202HideBanner() {
    if (p202BannerHost && p202BannerHost.parentNode) { p202BannerHost.parentNode.removeChild(p202BannerHost); }
    p202BannerHost = null;
    if (p202ToolSeen && p202ReopenHost && p202ReopenHost.parentNode) {
        p202ReopenHost.parentNode.removeChild(p202ReopenHost);
        p202ReopenHost = null;
    }
}
function p202BannerOn() {
    return !!(p202ConsentSettings && p202ConsentSettings.banner === true) && !p202ToolSeen && !p202Gpc;
}
function p202BannerPart(root, tag, cls, text) {
    var el = document.createElement(tag);
    if (cls) { el.className = cls; }
    if (text !== undefined) { el.textContent = text; }
    root.appendChild(el);
    return el;
}
var P202_BANNER_CSS = ':host{all:initial}'
    + '.box{position:fixed;left:16px;right:16px;bottom:16px;max-width:640px;margin:0 auto;z-index:2147483646;'
    + 'box-sizing:border-box;padding:20px;border-radius:12px;background:#fff;color:#1c1c1e;'
    + 'box-shadow:0 8px 32px rgba(0,0,0,.25);font:15px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}'
    + '.title{margin:0 0 6px;font-size:17px;font-weight:600}.text{margin:0 0 14px}'
    + '.policy{color:inherit;text-decoration:underline}'
    + '.actions{display:flex;flex-wrap:wrap;gap:10px}'
    + '.actions button{flex:1 1 140px;min-height:44px;padding:10px 16px;border:2px solid #1c1c1e;border-radius:8px;'
    + 'background:#1c1c1e;color:#fff;font:inherit;font-weight:600;cursor:pointer}'
    + 'button:focus-visible{outline:3px solid #0a84ff;outline-offset:2px}'
    + '.reopen{position:fixed;left:16px;bottom:16px;z-index:2147483646;padding:8px 12px;border:1px solid #8e8e93;'
    + 'border-radius:8px;background:#fff;color:#1c1c1e;'
    + 'font:13px/1.2 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;cursor:pointer}'
    + '@media (prefers-color-scheme:dark){.box,.reopen{background:#1c1c1e;color:#f2f2f7}'
    + '.actions button{background:#f2f2f7;border-color:#f2f2f7;color:#1c1c1e}}';
function p202ShadowHost(className) {
    if (!document.body || typeof document.body.attachShadow !== 'function') { return null; }
    var host = document.createElement('div');
    host.className = className;
    var root = host.attachShadow({mode: 'closed'});
    p202BannerPart(root, 'style', '', P202_BANNER_CSS);
    return {host: host, root: root};
}
function p202ShowBanner() {
    if (p202BannerHost || !p202BannerOn()) { return; }
    var made = p202ShadowHost('p202-consent');
    if (!made) { return; }
    if (p202ReopenHost && p202ReopenHost.parentNode) {
        p202ReopenHost.parentNode.removeChild(p202ReopenHost);
        p202ReopenHost = null;
    }
    var s = p202ConsentSettings;
    var box = p202BannerPart(made.root, 'div', 'box');
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'false');
    box.setAttribute('aria-labelledby', 'p202-consent-title');
    var title = p202BannerPart(box, 'p', 'title', s.title);
    title.id = 'p202-consent-title';
    var text = p202BannerPart(box, 'p', 'text', s.text);
    if (s.policyUrl) {
        text.appendChild(document.createTextNode(' '));
        var link = p202BannerPart(text, 'a', 'policy', s.link);
        link.href = s.policyUrl;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
    }
    var actions = p202BannerPart(box, 'div', 'actions');
    var reject = p202BannerPart(actions, 'button', '', s.reject);
    var accept = p202BannerPart(actions, 'button', '', s.accept);
    reject.type = 'button';
    accept.type = 'button';
    reject.addEventListener('click', function() { p202BannerAnswer(false); });
    accept.addEventListener('click', function() { p202BannerAnswer(true); });
    p202BannerHost = made.host;
    document.body.appendChild(made.host);
}
function p202BannerAnswer(given) {
    p202HideBanner();
    p202Choose(given, 'banner');
    p202ShowReopen();
}
function p202ShowReopen() {
    if (p202ReopenHost || !p202BannerOn() || p202ConsentState() === 'pending') { return; }
    var stored = p202Store('get', P202_CONSENT_KEY);
    if (stored !== '0' && stored !== '1') { return; }
    if (document.querySelector('[data-p202-consent-settings]')) { return; }
    var made = p202ShadowHost('p202-consent-reopen');
    if (!made) { return; }
    var button = p202BannerPart(made.root, 'button', 'reopen', p202ConsentSettings.title);
    button.type = 'button';
    button.addEventListener('click', function() { window.p202.consentSettings(); });
    p202ReopenHost = made.host;
    document.body.appendChild(made.host);
}
// Opens the banner again for a visitor to change their choice; false when
// there is no banner (it is off, the page has its own tool, or GPC is on).
window.p202.consentSettings = function() {
    if (!p202BannerOn()) { return false; }
    if (p202BannerHost && p202BannerHost.parentNode) { p202BannerHost.parentNode.removeChild(p202BannerHost); }
    p202BannerHost = null;
    p202ShowBanner();
    return p202BannerHost !== null;
};
function p202StartBanner() {
    p202ReadTools();
    try {
        var marked = document.querySelectorAll('[data-p202-consent-settings]');
        for (var i = 0; i < marked.length; i++) {
            marked[i].addEventListener('click', function(ev) {
                if (window.p202.consentSettings() && ev && ev.preventDefault) { ev.preventDefault(); }
            });
        }
    } catch (e) { /* no marked elements */ }
    if (p202ConsentState() === 'pending' && p202ConsentRequired) {
        p202ShowBanner();
    } else {
        p202ShowReopen();
    }
}
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', p202StartBanner);
} else {
    setTimeout(p202StartBanner, 0);
}

// --- Split test: one variant per visitor ---
// The page's split test (Setup > Landing Pages): a variant picked by weight
// and kept in this site's storage for the visitor's next views (only with
// consent; a refusal deletes it), shown to the page as window.t202Variant,
// p202.variant(), <html data-p202-variant>, a p202:variant event on the
// document and dcs.t202DataObj.t202Variant, and sent as the click's C4 when
// the visit has none, or over the one it has when the test says so.
// p202Split is null for no test and false for one that could not be read,
// which shows no variant and forgets none.
var p202Split = <?php echo $p202SplitJs; ?>;
var P202_VARIANT_KEY = 'p202variant_' + <?php echo $lpip_js; ?>;
function p202SplitWeight(name) {
    for (var i = 0; i < p202Split.variants.length; i++) {
        if (p202Split.variants[i].name === name) { return p202Split.variants[i].weight; }
    }
    return 0;
}
function p202SplitPick() {
    var list = p202Split.variants, total = 0, i, r;
    for (i = 0; i < list.length; i++) { total += list[i].weight; }
    try {
        var n = new Uint32Array(1);
        window.crypto.getRandomValues(n);
        r = n[0] / 4294967296;
    } catch (e) { r = Math.random(); }
    var at = r * total;
    for (i = 0; i < list.length; i++) {
        at -= list[i].weight;
        if (at < 0) { return list[i].name; }
    }
    return list[list.length - 1].name;
}
function p202SplitAssign() {
    if (p202Split === false) { return ''; }
    if (!p202Split || !p202ConsentGiven()) {
        p202Store('del', P202_VARIANT_KEY);
        return p202Split ? p202SplitPick() : '';
    }
    var kept = p202Store('get', P202_VARIANT_KEY);
    if (kept !== null && p202SplitWeight(kept) > 0) { return kept; }
    var picked = p202SplitPick();
    p202Store('set', P202_VARIANT_KEY, picked);
    return picked;
}
var p202Variant = p202SplitAssign();
// A C4 the click is sent with: the variant in place of none, or of any
// when the test replaces the visit's own.
function p202VariantC4(value) {
    if (!p202Variant) { return value; }
    return (value === '' || p202Split.overwriteC4 === true) ? p202Variant : value;
}
c4 = p202VariantC4(c4);
window.t202Variant = p202Variant;
window.p202.variant = function() { return p202Variant; };
if (p202Variant) {
    try { document.documentElement.setAttribute('data-p202-variant', p202Variant); } catch (e) { /* no root to mark */ }
    try {
        document.dispatchEvent(new CustomEvent('p202:variant', {detail: {variant: p202Variant}}));
    } catch (e) { /* no CustomEvent: the page reads p202.variant() */ }
}
// --- End of the split test ---

// The record response and browser module load independently. Keep the
// capability in this closure until both arrive, and fence it on revocation.
var p202PurLinkEnabled = <?php echo $p202PurLinkRequestedJs; ?>;
var p202PurLinkBase = <?php echo $p202PurLinkBaseJs; ?>;
var p202PurLinkAdvanced = <?php echo $p202PurLinkAdvancedJs; ?>;
var p202PurLinkPage = <?php echo $lpip_js; ?>;
var p202PurLinkPending = null;
var p202PurLinkReporter = null;
var p202PurLinkReporterProof = null;
var p202PurLinkDeferred = <?php echo $p202PurLinkDeferredJs; ?>;
var p202PurLinkPoller = null;
var p202PurLinkPollerProof = null;
// Revoked is refused; a visitor not yet asked is held back by p202ConsentGiven().
var p202PurLinkRevoked = !!p202PurLinkInitialRefusal || p202ConsentState() === 'refused';
if (p202PurLinkRevoked || !p202ConsentGiven()) {
    p202ClickContextForget(true);
}
var p202ClickContextRequest = '';
var p202ClickContextFinish = function() {};
var p202EventOnlyContext = <?php echo $p202BeaconFinishedJs; ?>;
if (typeof window.p202.clickContext === 'function' && typeof window.p202.clickContext.requestId === 'string'
    && (document.getElementById('recjs') || ((p202EventOnlyContext || window.p202.clickContext.requestId !== '')
        && window.p202.clickContext().status === 'pending'))) {
    p202ClickContextRequest = window.p202.clickContext.requestId;
} else {
    (function() {
        var eventOnly = p202EventOnlyContext;
        var ownsRecorder = !eventOnly && !document.getElementById('recjs');
        var requestId = ownsRecorder ? p202NewEventId().slice(3) : '';
        p202ClickContextRequest = /^[0-9a-f]{32}$/.test(requestId) ? requestId : '';
        var deadline = Date.now() + 10000;
        var value = {status: 'pending', subid: '', t202ctx: ''};
        function snapshot() {
            return {status: value.status, subid: value.subid, t202ctx: value.t202ctx};
        }
        function publish(status, subid, token) {
            value = {status: status, subid: subid || '', t202ctx: token || ''};
            try {
                document.dispatchEvent(new CustomEvent('p202:clickcontext', {detail: snapshot()}));
            } catch (e) {}
        }
        function consent() {
            if (!p202PurLinkRevoked && p202ConsentGiven()) {
                if (eventOnly && value.status === 'pending') { publish('event-only'); }
                return true;
            }
            // The event-only snippet has no recorder identity to revive after
            // a grant. A real recorder still withholds its initial identity.
            if (eventOnly && !p202PurLinkRevoked && p202ConsentState() === 'pending') { return false; }
            if (value.status !== 'denied') {
                p202ClickContextForget(true);
                publish('denied');
            }
            return false;
        }
        window.p202.clickContext = function() {
            if (consent() && value.status === 'pending' && Date.now() >= deadline) {
                publish('unavailable');
            }
            return snapshot();
        };
        window.p202.clickContext.requestId = p202ClickContextRequest;
        window.p202ClickContextReady = function(recorded, request) {
            if (!ownsRecorder || request !== p202ClickContextRequest || value.status !== 'pending' || !consent()) { return; }
            if (Date.now() >= deadline) { publish('unavailable'); return; }
            if (!recorded || typeof recorded.subid !== 'string' || typeof recorded.t202ctx !== 'string') {
                publish('unavailable');
                return;
            }
            if (recorded.subid === '' && recorded.t202ctx === '') {
                p202ClickContextForget(true);
                publish('denied');
                return;
            }
            if (!/^[1-9][0-9]{0,18}$/.test(recorded.subid)) { publish('unavailable'); return; }
            publish('ready', recorded.subid, recorded.t202ctx);
        };
        p202ClickContextFinish = function() {
            if (consent() && value.status === 'pending') { publish('unavailable'); }
        };
        document.addEventListener('p202:consent', consent);
        if (consent() && !eventOnly) {
            if (!ownsRecorder || p202ClickContextRequest === '') { publish('unavailable'); }
            else { setTimeout(p202ClickContextFinish, 10000); }
        }
    })();
}
// The redirect that stands in for a PurLink carries the link's own URL, so
// a link with a deep link of its own keeps it (PurLinkDestination).
function p202PurLinkFallback(offer, template) {
    var to = (typeof template === 'string' && /^https?:\/\//i.test(template) && template.length <= 1500)
        ? '&p202_to=' + t202Enc(template) : '';
    if (offer) { return p202PurLinkBase + 'tracking202/redirect/go.php?acip=' + t202Enc(offer) + to; }
    if (p202PurLinkAdvanced) { return null; }
    return p202PurLinkBase + 'tracking202/redirect/go.php?lpip=' + t202Enc(p202PurLinkPage) + to;
}
// 1.9.56's t202Settings.t202UseSubidOrig: PurLinks keep the subid of the
// visitor's first click for t202ExpireSubidOrig days (7 when unset), so a
// later visit's sale is credited to the click that first brought them.
// Kept only with consent and where the account's privacy setting allows
// full tracking (pageview.keepSubid), one cookie per offer or simple page.
var P202_SUBID_ORIG = '_t202SubidOrig';
function p202SubidOrigExpiry() {
    var given = p202Setting('t202ExpireSubidOrig');
    if (given === undefined) { return 7; }
    var days = (typeof given === 'number' || typeof given === 'string') ? Number(given) : NaN;
    if (given === '' || !isFinite(days) || days <= 0) {
        p202SettingWarn('t202Settings.t202ExpireSubidOrig is not a number of days; 7 days are used.');
        return 7;
    }
    if (days > 365) { p202SettingWarn('t202Settings.t202ExpireSubidOrig is more than 365 days; 365 are used.'); }
    return Math.min(days, 365);
}
function p202SubidOrigDays() {
    var use = p202Setting('t202UseSubidOrig');
    if (use === true || use === 1 || use === '1' || use === 'true') { return p202SubidOrigExpiry(); }
    if (use !== undefined && use !== false && use !== 0 && use !== '0' && use !== 'false') {
        p202SettingWarn('t202Settings.t202UseSubidOrig is not true or false (true, 1, "1" or "true" turn it on);'
            + ' the original SubID is not kept in PurLinks.');
    }
    return 0;
}
function p202SubidOrigName(offer) {
    return P202_SUBID_ORIG + (offer ? '_' + offer : '_p' + p202PurLinkPage);
}
function p202SubidOrigAllowed(pageview) {
    if (!pageview || pageview.keepSubid !== true || p202PurLinkRevoked) { return false; }
    return p202ConsentGiven() && p202SubidOrigDays() > 0;
}
function p202SubidOrigRead(offer, pageview) {
    if (!p202SubidOrigAllowed(pageview)) { return null; }
    var kept = readCookie(p202SubidOrigName(offer));
    return p202SubidOrigNames(kept, offer) ? kept : null;
}
// A signed subid, and on an advanced page one of this offer.
function p202SubidOrigNames(subid, offer) {
    if (typeof subid !== 'string' || !/^[1-9][0-9]{0,18}-[1-9][0-9]{0,18}-[0-9a-f]{12}$/.test(subid)) { return false; }
    return !offer || subid.split('-')[1] === String(offer);
}
function p202SubidOrigKeep(offer, pageview, subid) {
    if (!p202SubidOrigNames(subid, offer)) { return; }
    if (p202SubidOrigAllowed(pageview) && !p202SubidOrigRead(offer, pageview)) {
        createCookie(p202SubidOrigName(offer), subid, p202SubidOrigDays());
    }
}
function p202SubidOrigForget() {
    var all = document.cookie ? document.cookie.split(';') : [];
    for (var i = 0; i < all.length; i++) {
        var name = all[i].replace(/^ +/, '').split('=')[0];
        if (name.indexOf('_t202SubidOrig') === 0) { eraseCookie(name); }
    }
}
// Whether this visitor refused; one still to be asked has not.
function p202VisitorRefused() {
    return !!p202PurLinkRevoked || p202ConsentState() === 'refused';
}
// The known customer's token (tracking202p13n) and its digest: a refusal
// leaves none to send an event or fetch their fields with.
function p202CustomerForget() {
    eraseCookie('tracking202p13n');
    eraseCookie('tracking202p13nh');
}
// The click's signed context (tracking202ctx, set by record.php's answer for
// the Landing Page Optimizer): a refusal leaves none for the loader to send.
function p202ClickContextForget(identifiers) {
    eraseCookie('tracking202ctx');
    if (!identifiers) { return; }
    if (p202VisitorRefused()) { p202CustomerForget(); }
    p202SubidOrigForget();
    var all = document.cookie ? document.cookie.split(';') : [];
    for (var i = 0; i < all.length; i++) {
        var name = all[i].replace(/^ +/, '').split('=')[0];
        if (name === 'tracking202subid' || name === 'tracking202subid-legacy'
            || name.indexOf('tracking202subid_a_') === 0) {
            eraseCookie(name);
        }
    }
}
function p202ConfigurePurLinks(pageview) {
    if (!p202PurLinkEnabled || !window.p202PurLink) { return; }
    var currentProof = pageview && pageview.exitProof;
    if (p202PurLinkReporter && (!currentProof || currentProof !== p202PurLinkReporterProof || p202PurLinkRevoked)) {
        p202PurLinkReporter.cancel();
        p202PurLinkReporter = null;
        p202PurLinkReporterProof = null;
    }
    var currentPixelProof = pageview && pageview.pixelProof;
    if (p202PurLinkPoller && (!currentPixelProof || currentPixelProof !== p202PurLinkPollerProof || p202PurLinkRevoked)) {
        p202PurLinkPoller.cancel();
        p202PurLinkPoller = null;
        p202PurLinkPollerProof = null;
    }
    var config = {
        directEnabled: true,
        newTab: p202PurLinkDeferred,
        trackerBase: p202PurLinkBase,
        fallback: p202PurLinkFallback,
        tokens: {t202kw: t202kw, c1: c1, c2: c2, c3: c3, c4: c4,
            utm_source: utm_source, utm_medium: utm_medium, utm_campaign: utm_campaign,
            utm_term: utm_term, utm_content: utm_content, t202pubid: p202Var('t202pubid'),
            gclid: p202Var('gclid'), gbraid: p202Var('gbraid'), wbraid: p202Var('wbraid'),
            ttclid: p202Var('ttclid'), msclkid: p202Var('msclkid'), fbclid: p202Var('fbclid'),
            oppref: p202Var('oppref'),
            referer: document.referrer || null, referrer: document.referrer || null,
            random: String(Math.floor(Math.random() * 1000000000)),
            // Filled from dcs.t202DataObj.t202SourceId once the click is known.
            sourceid: ''}
    };
    if (pageview && pageview.exitProof && !p202PurLinkRevoked && p202ConsentGiven()) {
        try {
            var prepare = window.p202PurLink.createPreparer(p202PurLinkBase + 'tracking202/static/purlink-prepare.php', pageview.exitProof);
            if (!p202PurLinkReporter) {
                p202PurLinkReporter = window.p202PurLink.createReporter(
                    p202PurLinkBase + 'tracking202/static/purlink-exit.php', pageview.exitProof,
                    function () { return !p202PurLinkRevoked && p202ConsentGiven(); }
                );
                p202PurLinkReporterProof = pageview.exitProof;
            }
            config.report = p202PurLinkReporter;
            if (p202PurLinkDeferred && typeof pageview.pixelProof === 'string' && pageview.pixelProof) {
                if (!p202PurLinkPoller) {
                    p202PurLinkPoller = window.p202PurLink.createPixelPoller(
                        p202PurLinkBase + 'tracking202/static/purlink-pixels.php', pageview.pixelProof,
                        function () { return !p202PurLinkRevoked && p202ConsentGiven(); },
                        window.p202PurLink.renderPixels
                    );
                    p202PurLinkPollerProof = pageview.pixelProof;
                }
                config.afterExit = p202PurLinkPoller;
            }
            config.prepareOffer = function (offer) {
                if (p202PurLinkAdvanced && !offer) { return Promise.reject(new Error('Offer required')); }
                var kept = p202SubidOrigRead(offer, pageview);
                if (kept) { return Promise.resolve(kept); }
                return prepare(offer).then(function (subid) {
                    p202SubidOrigKeep(offer, pageview, subid);
                    return subid;
                });
            };
        } catch (e) { /* The normal redirect remains available. */ }
    }
    window.p202PurLink.init(config);
}
if (p202PurLinkEnabled) {
    window.p202PurLinkPageview = function (pageview) {
        if (p202PurLinkRevoked || !p202ConsentGiven() || !pageview || typeof pageview.exitProof !== 'string') { return; }
        p202PurLinkPending = pageview;
        p202ConfigurePurLinks(p202PurLinkPending);
    };
    if (window.p202PurLink) {
        p202ConfigurePurLinks(null);
    } else {
        var p202PurLinkScript = document.createElement('script');
        p202PurLinkScript.async = true;
        p202PurLinkScript.src = p202PurLinkBase + '202-js/p202-purlink.js';
        p202PurLinkScript.onload = function () { p202ConfigurePurLinks(p202PurLinkPending); };
        (document.head || document.getElementsByTagName('script')[0].parentNode).appendChild(p202PurLinkScript);
    }
}

// Links into the tracker carry the id (or the refusal) when they are
// followed, so a later click through this page joins the same visitor.
function p202DecorateLink(a) {
    try {
        if (!a || !a.href || a.hostname !== p202TrackerHost) { return; }
        var url = new URL(a.href);
        url.searchParams.delete('p202lpid');
        var spellings = [];
        url.searchParams.forEach(function(value, name) {
            var as = p202PhpName(name);
            if (as && as.name === P202_CONSENT_KEY) { spellings.push(name); }
        });
        spellings.forEach(function(name) { url.searchParams.delete(name); });
        var state = p202ConsentState();
        if (state === 'refused') {
            url.searchParams.set(P202_CONSENT_KEY, '0');
        } else if (state !== 'pending') {
            if (state === 'granted') { url.searchParams.set(P202_CONSENT_KEY, '1'); }
            if (p202CampaignCapture) {
                var id = p202Lpid();
                if (id) { url.searchParams.set('p202lpid', id); }
            }
        }
        a.href = url.toString();
    } catch (e) { /* a link we cannot parse is followed as it is */ }
}
function p202OnFollow(ev) {
	var el = ev.target;
	while (el && el.tagName !== 'A') { el = el.parentElement; }
	p202DecorateLink(el);
}
document.addEventListener('mousedown', p202OnFollow, true);
document.addEventListener('click', p202OnFollow, true);
document.addEventListener('keydown', function(ev) { if (ev.key === 'Enter') { p202OnFollow(ev); } }, true);

// --- ChatGPT Ads pixel ---
// record.php's answer calls this when the page's switch is on and the visitor
// may be tracked. OpenAI's base code with its consent first: the pixel sets
// its cookies only while p202 consent stands, and withdrawing consent here
// withdraws it there (which removes its cookies) and has the tracker drop
// the browser reference it kept for the click.
(function() {
	var settings = null, loaded = false, sent = '', poll = null;
	var refUrl = <?php echo $p202Js($baseUrl . 'tracking202/static/openai-ref.php'); ?>;
	function post(body) {
		try {
			if (window.fetch) {
				window.fetch(refUrl, {
					method: 'POST', body: body, keepalive: true, mode: 'cors', credentials: 'omit',
					headers: {'Content-Type': 'application/x-www-form-urlencoded'}
				}).then(function() {}, function() {});
			} else if (window.XMLHttpRequest) {
				var xhr = new window.XMLHttpRequest();
				xhr.open('POST', refUrl, true);
				xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
				xhr.send(body);
			}
		} catch (e) { /* the page goes on */ }
	}
	// The pixel's browser reference, as OpenAI's cookie holds it (OpenAiBrowserRef::isValue()).
	function browserRef() {
		var m = /(?:^|;\s*)__obref=([^;]*)/.exec(document.cookie || '');
		var ref = m ? m[1] : '';
		return /^[\x21\x23-\x2B\x2D-\x3A\x3C-\x5B\x5D-\x7E]{1,255}$/.test(ref) ? ref : '';
	}
	function sendRef() {
		if (!settings || !settings.refProof || !p202ConsentGiven()) { return true; }
		var ref = browserRef();
		if (ref === '' || ref === sent) { return ref !== ''; }
		sent = ref;
		post('proof=' + encodeURIComponent(settings.refProof) + '&obref=' + encodeURIComponent(ref));
		return true;
	}
	function watch() {
		if (poll !== null) { return; }
		var tries = 0;
		poll = window.setInterval(function() {
			if (sendRef() || ++tries >= 20) { window.clearInterval(poll); poll = null; }
		}, 500);
	}
	function load() {
		if (loaded || !settings || !p202ConsentGiven()) { return; }
		loaded = true;
		(function(w, d) {
			if (w.oaiq) { return; }
			var q = function() { q.q.push(arguments); };
			q.q = [];
			w.oaiq = q;
			var js = d.createElement('script');
			js.async = true;
			js.src = 'https://bzrcdn.openai.com/sdk/oaiq.min.js';
			var first = d.getElementsByTagName('script')[0];
			if (first && first.parentNode) { first.parentNode.insertBefore(js, first); } else { (d.head || d.documentElement).appendChild(js); }
		})(window, document);
		window.oaiq('consent', false);
		window.oaiq('init', {pixelId: settings.pixelId});
		window.oaiq('consent', true);
		watch();
	}
	window.p202OpenAiPixel = function(given) {
		if (!given || typeof given.pixelId !== 'string' || given.pixelId === '' || settings) { return; }
		settings = given;
		load();
	};
	var consent = window.p202.consent;
	window.p202.consent = function(given) {
		var answer = consent(given);
		if (given === false && settings) {
			if (loaded && typeof window.oaiq === 'function') { window.oaiq('consent', false); }
			if (settings.refProof) { post('proof=' + encodeURIComponent(settings.refProof) + '&p202_consent=0'); }
			sent = '';
		} else if (given === true && settings && answer) {
			if (loaded && typeof window.oaiq === 'function') { window.oaiq('consent', true); watch(); } else { load(); }
		}
		return answer;
	};
})();

// --- Bot202 Facebook Pixel Assistant ---
// record.php's answer calls this when the page's assistant is on and the
// visitor may be tracked; nothing loads or fires once consent is refused.
window.p202FbPixelAssistant = function(settings) {
	if (!settings || !p202ConsentGiven()) { return; }
	var start = function() { if (window.p202FbPixel) { window.p202FbPixel.start(settings, p202ConsentGiven, p202TrackerHost); } };
	if (window.p202FbPixel) { start(); return; }
	var s = document.createElement('script');
	s.async = true;
	s.src = <?php echo $p202Js($baseUrl . '202-js/p202-fb-pixel-assistant.js?v=' . rawurlencode(PROSPER202_VERSION)); ?>;
	s.onload = start;
	(document.head || document.getElementsByTagName('script')[0].parentNode).appendChild(s);
};

// --- Tracking beacon ---
// Sent once the page's own scripts have run, not while this one is still
// executing: a consent tool that calls p202.consent(false) in a script after
// this snippet must be able to stop the very first pageview's id, which is
// the one it exists to stop.
function p202SendBeacon() {
    p202ApplySettings();
	var lpip = <?php echo $lpip_js; ?>;
	var t202id = t202GetVar('t202id');
	var t202ref = t202GetVar('t202ref');
	var t202b = t202GetVar('t202b');
	var referer = document.referrer;
	var resolution = screen.width + 'x' + screen.height;
	var language = (navigator.language || '').substring(0, 2);

	// Custom variables resolved server-side — no extra HTTP request needed
	var customVarNames = <?php echo $p202CustomVarsJs; ?>;
	var customVarValues = [];
	for (var i = 0; i < customVarNames.length; i++) {
		customVarValues.push(t202GetVar(customVarNames[i]));
	}

	// Build tracking URL using array join (faster than 20+ string concatenations)
	var parts = [
		"<?php echo $baseUrl; ?>tracking202/static/record.php?lpip=" + t202Enc(lpip),
		"t202id=" + t202Enc(t202id),
		"t202kw=" + t202Enc(t202kw),
		"t202ref=" + t202Enc(t202ref),
		"OVRAW=" + t202Enc(t202GetVar('OVRAW')),
		"OVKEY=" + t202Enc(t202GetVar('OVKEY')),
		"OVMTC=" + t202Enc(t202GetVar('OVMTC')),
		"c1=" + t202Enc(c1),
		"c2=" + t202Enc(c2),
		"c3=" + t202Enc(c3),
		"c4=" + t202Enc(c4),
		"t202b=" + t202Enc(t202b),
		// A publisher link's id: record.php credits it only to a publisher the account granted.
        "t202pubid=" + t202Enc(p202Var('t202pubid')),
        "gclid=" + t202Enc(p202Var('gclid')),
        "gbraid=" + t202Enc(p202Var('gbraid')),
        "wbraid=" + t202Enc(p202Var('wbraid')),
        "ttclid=" + t202Enc(p202Var('ttclid')),
        "msclkid=" + t202Enc(p202Var('msclkid')),
        "fbclid=" + t202Enc(p202Var('fbclid')),
        "oppref=" + t202Enc(p202Var('oppref')),
		"target_passthrough=" + t202Enc(t202GetVar('target_passthrough')),
		"keyword=" + t202Enc(t202GetVar('keyword')),
		"utm_source=" + t202Enc(utm_source),
		"utm_medium=" + t202Enc(utm_medium),
		"utm_term=" + t202Enc(utm_term),
		"utm_content=" + t202Enc(utm_content),
		"utm_campaign=" + t202Enc(utm_campaign),
		"referer=" + t202Enc(referer),
		"resolution=" + t202Enc(resolution),
		"language=" + t202Enc(language),
		// Customer identity: an LP URL that names the visitor (email links
		// carrying ?cust=...) is the explicit signal the tracker needs to
		// stamp engagement and mint a personalization token on the very
		// first pageview — without this the ref never reaches record.php.
		"cust=" + t202Enc(t202GetVar('cust') || t202GetVar('customer_ref')),
		"cust_type=" + t202Enc(t202GetVar('cust_type') || t202GetVar('customer_ref_type')),
		// The operator's signature of that customer id: only a signed id
		// links clicks across devices (an unsigned one keeps its LTV role).
		"cust_sig=" + t202Enc(t202GetVar('cust_sig')),

		// Personalization: report the token's DIGEST cookie (h:sha256) so the
		// tracker can VALIDATE it — repeat pageviews within a visit reuse a
		// usable token, while a dead one (expired unredeemed / past replay)
		// gets replaced instead of blocking personalization until the cookie
		// drains. Never the raw token: this is a GET URL, and the bearer
		// capability must not land in web-server/proxy/CDN request logs.
		// Older cookies minted before the digest existed fall back to the
		// bare presence flag '1' (conservative: treated as usable).
		"p13n_have=" + t202Enc(readCookie('tracking202p13nh') || (readCookie('tracking202p13n') ? '1' : '0'))
	];
    if (<?php echo $p202PurLinkRequestedJs; ?>) { parts.push('p202_purlink=1'); }
	for (var i = 0; i < customVarNames.length; i++) {
		parts.push(customVarNames[i] + "=" + t202Enc(customVarValues[i]));
	}
    // First-party identity: the refusal; nothing while a visitor who must be
    // asked has not answered (no id, no customer id: the click links to no
    // one, and is not held back for good); else the yes this visitor gave and
    // this site's visitor id when the campaign captures identity.
    var p202State = p202PurLinkRevoked ? 'refused' : p202ConsentState();
    p202BeaconState = p202State;
    if (p202ClickContextRequest !== '') { parts.push('p202_context_request=' + t202Enc(p202ClickContextRequest)); }
    if (p202State === 'refused') {
		parts.push("p202_consent=0");
    } else if (p202State === 'pending') {
        parts = parts.filter(function(part) { return !/^cust(_type|_sig)?=/.test(part); });
	} else {
        if (p202State === 'granted') { parts.push("p202_consent=1"); }
		var p202Id = p202Lpid();
		if (p202Id) { parts.push("p202lpid=" + t202Enc(p202Id)); }
	}

	// Inject record.php as script — its response calls createCookie() to set tracking cookies
	// Guard prevents double-firing when landing.php is embedded more than once (SPA, duplicate snippet)
	if (!document.getElementById('recjs')) {
		var js202a = document.createElement("script");
		js202a.src = parts.join("&");
		js202a.async = true;
		js202a.id = "recjs";
		// The pageview's click exists once record.php has answered: events
		// tracked before then wait for it (p202.track below).
		js202a.onload = p202BeaconDone;
		js202a.onerror = p202BeaconDone;
		(document.head || document.getElementsByTagName("script")[0].parentNode).appendChild(js202a);
	} else {
		p202BeaconDone();
	}
}

// --- Events: p202.track(name, props, options) (plan §2.2) ---
// Reports what the visitor did — `p202.track('signup')`,
// `p202.track('purchase', {plan: 'pro'}, {revenue: 49})` — as an event on
// the visitor's click, which the campaign's goals then evaluate. The click
// is found by this site's visitor id (p202lpid), so nothing is sent without
// one: no consent, or a campaign with identity capture off, tracks nothing.
// Each call gets a random event id (or options.id), and a retry of the same
// call resends it, so an event is never counted twice. A revenue sent from a
// page is stored and reported, never paid. Returns a Promise of the event
// id ('' when nothing was sent); never throws.
var p202EventUrl = "<?php echo $baseUrl; ?>tracking202/static/event.php";
var p202BeaconFinished = <?php echo $p202BeaconFinishedJs; ?>;
var p202EventQueue = [];
function p202BeaconDone() {
	p202ClickContextFinish();
	if (p202BeaconFinished) { return; }
	p202BeaconFinished = true;
	var queued = p202EventQueue;
	p202EventQueue = [];
	for (var q = 0; q < queued.length; q++) { queued[q](); }
}
// A beacon that never answers must not hold events forever.
setTimeout(p202BeaconDone, 10000);

function p202NewEventId() {
	try {
		var bytes = new Uint8Array(16);
		window.crypto.getRandomValues(bytes);
		var hex = '';
		for (var i = 0; i < bytes.length; i++) { hex += ('0' + bytes[i].toString(16)).slice(-2); }
		return 'js-' + hex;
	} catch (e) {
		return 'js-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
	}
}

function p202SendEvent(body) {
	if (window.fetch) {
		return window.fetch(p202EventUrl, {
			method: 'POST', body: body, keepalive: true, mode: 'cors', credentials: 'omit',
			headers: {'Content-Type': 'application/x-www-form-urlencoded'}
		}).then(function(r) { return r.status === 202; }, function() { return false; });
	}
	if (navigator.sendBeacon) {
		return Promise.resolve(navigator.sendBeacon(p202EventUrl, new Blob([body], {type: 'application/x-www-form-urlencoded'})));
	}
	return Promise.resolve(false);
}

window.p202.track = function(name, props, options) {
	try {
		if (typeof name !== 'string' || name === '' || !p202ConsentGiven()) { return Promise.resolve(''); }
		options = options || {};
		var id = (typeof options.id === 'string' && options.id !== '') ? options.id : p202NewEventId();
		var send = function() {
			var lpid = p202Lpid();
			if (!lpid) { return Promise.resolve(''); }
			var body = 'lpip=' + t202Enc(<?php echo $lpip_js; ?>) + '&p202lpid=' + t202Enc(lpid)
				+ '&event_id=' + t202Enc(id) + '&name=' + t202Enc(name);
			if (props && typeof props === 'object') { body += '&props=' + t202Enc(JSON.stringify(props)); }
			if (typeof options.revenue === 'number' && isFinite(options.revenue)) { body += '&revenue=' + t202Enc(String(options.revenue)); }
			return p202SendEvent(body).then(function(sent) { return sent ? id : ''; });
		};
		if (p202BeaconFinished) { return send(); }
		return new Promise(function(resolve) {
			p202EventQueue.push(function() { send().then(resolve, function() { resolve(''); }); });
		});
	} catch (e) {
		return Promise.resolve('');
	}
};
// Calls made before this script loaded: `window.p202 = {q: [['track', 'signup']]}`.
if (Object.prototype.toString.call(window.p202.q) === '[object Array]') {
	var p202Early = window.p202.q;
	window.p202.q = [];
	for (var e = 0; e < p202Early.length; e++) {
		if (p202Early[e] && p202Early[e][0] === 'track') { window.p202.track(p202Early[e][1], p202Early[e][2], p202Early[e][3]); }
	}
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', p202ApplySettings);
} else {
    setTimeout(p202ApplySettings, 0);
}
<?php if ($p202SendsBeacon) { ?>
if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', p202SendBeacon);
} else {
	setTimeout(p202SendBeacon, 0);
}
<?php } ?>

// --- Dynamic content: 1.9.56's dcs.t202DataObj ---
// An element whose name contains a key, or whose t202attribute is a key,
// shows its value (else its t202Default): form fields as their value, other
// elements as text, never as HTML.
(function() {
	var serverData = <?php echo $p202ServerDataJs; ?>;
	var clientParamMap = <?php echo $p202ClientParamMapJs; ?>;
	var clientValues = {t202kw: t202kw, c1: c1, c2: c2, c3: c3, c4: c4, utm_source: utm_source, utm_medium: utm_medium, utm_term: utm_term, utm_content: utm_content, utm_campaign: utm_campaign};
	// updateDataObj() changes these on the recorded click too, as 1.9.56's
	// redirect/u.php did (PageUpdate::FIELDS), with record.php's proof.
	var updateUrl = <?php echo $p202DcsUpdateUrlJs; ?>;
	var sentKeys = /^t202(c[1-4]|kw)$/i;
	// u.php also changed these; the click keeps them now.
	var pageOnlyKeys = /^t202(referrer|id|utm_(source|medium|term|content|campaign))$/i;
	var updateProof = '';
	var pendingUpdate = null;
	var updating = false;
	var waitingForClick = false;
	var notText = {FORM: 1, SCRIPT: 1, STYLE: 1, META: 1, LINK: 1, IFRAME: 1, OBJECT: 1, HTML: 1, HEAD: 1, BODY: 1};
	// Inputs whose value is what they post or their label, not a field's text.
	var notValue = {radio: 1, checkbox: 1, submit: 1, button: 1, reset: 1, image: 1, file: 1};
	var warned = {};
	function own(obj, key) { return Object.prototype.hasOwnProperty.call(obj, key); }
	function consented() { return !p202PurLinkRevoked && p202ConsentGiven(); }

	function initialData() {
		var data = {}, key;
		for (key in serverData) { if (own(serverData, key)) { data[key] = serverData[key]; } }
		if (!consented()) { data.t202IP = ''; }
		for (key in clientParamMap) { if (own(clientParamMap, key)) { data[clientParamMap[key]] = clientValues[key]; } }
		data.t202Subid = '';
        // 1.9.56's: the visitor's first click here, and the click's traffic
        // source account, both from record.php's answer.
        data.t202SubidOrig = '';
        data.t202SourceId = '';
		data.t202Pci = t202GetVar('pci');
		data.t202Id = t202GetVar('t202id');
		data.t202Kw = t202kw;
		data.t202C1 = c1; data.t202C2 = c2; data.t202C3 = c3; data.t202C4 = c4;
        data.t202Variant = p202Variant;
		// 1.9.56's three ad click ids, and those 1.9.79 and 1.9.80 added.
		var adClickIds = {t202GCLID: 'gclid', t202GBRAID: 'gbraid', t202WBRAID: 'wbraid', t202TTCLID: 'ttclid', t202FBCLID: 'fbclid', t202MSCLKID: 'msclkid', t202OPPREF: 'oppref'};
        for (key in adClickIds) { if (own(adClickIds, key)) { data[key] = p202Var(adClickIds[key]); } }
		data.t202Utm_source = utm_source; data.t202Utm_medium = utm_medium; data.t202Utm_term = utm_term;
		data.t202Utm_content = utm_content; data.t202Utm_campaign = utm_campaign;
		data.t202Referrer = document.referrer;
		data.t202Random = Math.floor(Math.random() * 9000000) + 1000000;
		return data;
	}

	// The longest key the name contains: t202CountryCode, not t202Country.
	function keyInName(data, name, extra) {
		var best = null, keys = Object.keys(data).concat(extra || []);
		for (var i = 0; i < keys.length; i++) {
			if (name.indexOf(keys[i]) !== -1 && (best === null || keys[i].length >= best.length)) { best = keys[i]; }
		}
		return best;
	}

	// byName: a button matched only by a name that contains a key keeps its label.
	function write(el, data, key, byName) {
		var value = data[key] ? String(data[key]) : (el.getAttribute('t202Default') || '');
		var tag = el.tagName;
		try {
			if (tag === 'INPUT' && notValue[String(el.type || el.getAttribute('type') || '').toLowerCase()]) {
				return;
			} else if (tag === 'INPUT' || tag === 'TEXTAREA') {
				el.value = value;
			} else if (tag === 'SELECT') {
				for (var i = 0; i < el.options.length; i++) {
					if (el.options[i].value === value || el.options[i].text === value) { el.selectedIndex = i; break; }
				}
			} else if (!notText[tag] && !(byName && tag === 'BUTTON')) {
				el.textContent = value;
			}
		} catch (e) { /* a field that refuses the value (a file input) keeps its own */ }
	}

	// Every key, or only those listed (renderChanges()).
	function render(dcs, only) {
		var data = (dcs && dcs.t202DataObj && typeof dcs.t202DataObj === 'object') ? dcs.t202DataObj : {};
		var wanted = null;
		if (only) {
			wanted = {};
			for (var w = 0; w < only.length; w++) { wanted[only[w]] = true; }
		}
		var els = document.querySelectorAll('[name],[t202attribute]');
		for (var i = 0; i < els.length; i++) {
			var el = els[i];
			// PurLink's own form fields are p202-purlink.js's.
			if (el.hasAttribute('data-p202-purlink-input')) { continue; }
			var name = el.getAttribute('name');
			// t202p13n_ fields are the personalization block's.
			if (name && name.indexOf('t202p13n_') !== 0) {
				var key = keyInName(data, name, only);
				if (key !== null && (!wanted || wanted[key])) { write(el, data, key, true); }
			}
			var attr = el.getAttribute('t202attribute');
			if (attr && (wanted ? wanted[attr] : own(data, attr))) { write(el, data, attr, false); }
		}
	}

	function T202Data() {
		this.t202DataObj = initialData();
		render(this, null);
	}
	T202Data.prototype.renderChanges = function(changes) {
		if (Object.prototype.toString.call(changes) === '[object Array]') { render(this, changes); }
	};
	// Merges values in, new keys too; nothing is rendered.
	T202Data.prototype.addDataObj = function(mergeDataObj) {
		var next = {}, key;
		for (key in this.t202DataObj) { if (own(this.t202DataObj, key)) { next[key] = this.t202DataObj[key]; } }
		for (key in mergeDataObj) { if (own(mergeDataObj, key) && key !== '__proto__') { next[key] = mergeDataObj[key]; } }
		this.t202DataObj = next;
	};
	function warnOnce(why, message) {
		if (!warned[why] && window.console && console.warn) {
			warned[why] = true;
			console.warn('Prosper202: ' + message);
		}
	}
	// The click's value as stored (MysqlTrackingRepository): c1-c4 350
	// characters, the keyword 150, never half of a surrogate pair.
	function cut(value, max) {
		var i = 0;
		for (var n = 0; i < value.length && n < max; n++) {
			var c = value.charCodeAt(i);
			i += (c >= 0xD800 && c <= 0xDBFF && i + 1 < value.length) ? 2 : 1;
		}
		return value.slice(0, i);
	}
	// Calls done() once the request has an answer; false when none could start.
	// No sendBeacon: it never answers, so it cannot keep requests in order.
	function postUpdate(body, done) {
		try {
			if (window.fetch) {
				window.fetch(updateUrl, {
					method: 'POST', body: body, keepalive: true, mode: 'cors', credentials: 'omit',
					headers: {'Content-Type': 'application/x-www-form-urlencoded'}
				}).then(done, done);
				return true;
			}
			if (window.XMLHttpRequest) {
				var xhr = new window.XMLHttpRequest();
				xhr.open('POST', updateUrl, true);
				xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
				xhr.onreadystatechange = function() { if (xhr.readyState === 4) { done(); } };
				xhr.send(body);
				return true;
			}
		} catch (e) { /* the page goes on */ }
		return false;
	}
	// One request at a time, so a later value is never overtaken by an earlier one.
	function sendUpdate() {
		if (updating || !pendingUpdate || !updateProof || !consented() || window.dcs !== dcs) { return; }
		var values = pendingUpdate;
		var body = 'proof=' + encodeURIComponent(updateProof);
		for (var field in values) {
			if (own(values, field)) {
				try { body += '&' + field + '=' + encodeURIComponent(values[field]); } catch (e) { /* a lone surrogate */ }
			}
		}
		pendingUpdate = null;
		updating = true;
		var answered = false;
		var started = postUpdate(body, function() {
			if (answered) { return; }
			answered = true;
			updating = false;
			sendUpdate();
		});
		if (!started && !answered) {
			// Kept for the next change, whose newer values win.
			answered = true;
			updating = false;
			pendingUpdate = values;
			warnOnce('send', 'dcs.updateDataObj() could not be sent to update the recorded click; the next change tries again.');
		}
	}
	function noClick() {
		pendingUpdate = null;
		warnOnce('click', 'dcs.updateDataObj() changed the page only: this pageview has no recorded click to update (no consent, or the privacy setting holds this visitor back).');
	}
	function queueUpdate(key, value) {
		if (value === null || value === undefined || typeof value === 'object' || typeof value === 'function') { return; }
		value = String(value);
		// As 1.9.56: an empty value leaves the click's.
		if (value === '') { return; }
		pendingUpdate = pendingUpdate || {};
		var field = key.toLowerCase();
		pendingUpdate[field] = cut(value, field === 't202kw' ? 150 : 350);
	}

	// Changes keys the object already has and renders them; c1-c4 and the
	// keyword also on the click this pageview recorded.
	T202Data.prototype.updateDataObj = function(changes) {
		var changed = [];
		changes = changes || {};
		for (var key in changes) {
			if (own(changes, key) && own(this.t202DataObj, key)) {
				this.t202DataObj[key] = changes[key];
				changed.push(key);
			}
		}
		this.renderChanges(changed);
		if (this !== window.dcs) { return; }
		var queued = false;
		for (var i = 0; i < changed.length; i++) {
			if (sentKeys.test(changed[i])) {
				queueUpdate(changed[i], changes[changed[i]]);
				queued = true;
			} else if (pageOnlyKeys.test(changed[i])) {
				warnOnce(changed[i].toLowerCase(), 'dcs.updateDataObj() changes ' + changed[i] + ' on the page only; the recorded click keeps its value.');
			}
		}
		if (!queued) { return; }
		if (!consented()) {
			noClick();
		} else if (!pendingUpdate) {
			return;
		} else if (updateProof) {
			sendUpdate();
		} else if (p202BeaconFinished) {
			noClick();
		} else if (!waitingForClick) {
			waitingForClick = true;
			p202EventQueue.push(function() { if (!updateProof && pendingUpdate) { noClick(); } });
		}
	};

	var dcs = new T202Data();
	window.dcs = dcs;
    // t202Settings' values (p202ApplySettings()), under a key in any case.
    p202DcsSet = function(values) {
        if (window.dcs !== dcs) { return; }
        var changed = [], used = {};
        for (var key in dcs.t202DataObj) {
            if (!own(dcs.t202DataObj, key)) { continue; }
            for (var given in values) {
                if (own(values, given) && given.toLowerCase() === key.toLowerCase()) {
                    dcs.t202DataObj[key] = values[given];
                    changed.push(key);
                    used[given] = true;
                }
            }
        }
        for (var unused in values) {
            // A key the pageview carries (t202Pubid) is used though no element shows it.
            if (own(values, unused) && !used[unused] && !own(p202SettingParams, unused.toLowerCase())) {
                p202SettingWarn('t202Settings.' + unused + ' is not a key of dcs.t202DataObj, and is ignored;'
                    + ' add it with dcs.addDataObj().');
            }
        }
        render(dcs, changed);
    };
    // 1.9.56's globals: '' until record.php has answered.
    window.t202GetSubid = function() { return String(dcs.t202DataObj.t202Subid || ''); };
    window.t202GetSubidOrig = function() { return String(dcs.t202DataObj.t202SubidOrig || ''); };
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function() { if (window.dcs === dcs) { render(dcs, null); } });
	}
	// The click's id, from record.php's answer (p202DcsClickJs()).
	window.p202DcsClick = function(click) {
		if (!click || typeof click.t202Subid !== 'string' || !consented() || window.dcs !== dcs) { return; }
		dcs.t202DataObj.t202Subid = click.t202Subid;
        if (/^[1-9][0-9]{0,18}$/.test(click.t202Subid)) {
            // Kept t202ExpireSubidOrig days (7 when unset) by every page, as
            // 1.9.56 kept it: an entry page that shows nothing keeps it for
            // the order page that does.
            var orig = readCookie(P202_SUBID_ORIG);
            if (!/^[1-9][0-9]{0,18}$/.test(orig || '')) {
                orig = click.t202Subid;
                createCookie(P202_SUBID_ORIG, orig, p202SubidOrigExpiry());
            }
            dcs.t202DataObj.t202SubidOrig = orig;
        }
        if (typeof click.t202SourceId === 'string') { dcs.t202DataObj.t202SourceId = click.t202SourceId; }
        render(dcs, ['t202Subid', 't202SubidOrig', 't202SourceId']);
		if (typeof click.updateProof === 'string' && click.updateProof !== '') {
			updateProof = click.updateProof;
			sendUpdate();
		}
	};
	// A withdrawal clears what came from the visitor's request.
	var consent = window.p202.consent;
	window.p202.consent = function(given) {
		var answer = consent(given);
		if (given === false && window.dcs === dcs) {
			dcs.t202DataObj.t202IP = '';
			dcs.t202DataObj.t202Subid = '';
            dcs.t202DataObj.t202SubidOrig = '';
            dcs.t202DataObj.t202SourceId = '';
			updateProof = '';
			pendingUpdate = null;
            render(dcs, ['t202IP', 't202Subid', 't202SubidOrig', 't202SourceId']);
		} else if (given === true && window.dcs === dcs && consented()) {
			dcs.t202DataObj.t202IP = serverData.t202IP;
			render(dcs, ['t202IP']);
		}
		return answer;
	};
})();

// --- Manual ABM event instrumentation ---
// Pages call t202Track('pricing_viewed') — optionally with a numeric value,
// e.g. t202Track('video_viewed', 75) — to record an engagement event for the
// recognized customer. Authenticated by the personalization token cookie
// (a random bearer capability — no enumerable id is ever exposed); a visitor
// without a token, or who refused, is simply not tracked. Fire-and-forget: never throws,
// never blocks the page.
var t202EventUrl = "<?php echo $baseUrl; ?>tracking202/static/p13n_event.php";

function t202EventBody(eventName, value) {
	var body = 'token=' + t202Enc(readCookie('tracking202p13n') || '') + '&event=' + t202Enc(eventName);
	if (typeof value === 'number' && isFinite(value)) {
		body += '&value=' + t202Enc(String(Math.round(value * 1000) / 1000));
	}
	return body;
}

window.t202Track = function(eventName, value) {
	try {
		if (typeof eventName !== 'string' || eventName === '') { return; }
		if (p202VisitorRefused() || !readCookie('tracking202p13n')) { return; }
		var xhr = new XMLHttpRequest();
		xhr.open('POST', t202EventUrl, true);
		xhr.timeout = 3000;
		xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
		xhr.send(t202EventBody(eventName, value));
	} catch (e) { /* instrumentation is best-effort */ }
};

// Reliable delivery during page teardown (XHR is not): used by the
// time-on-page metric below.
function t202TrackBeacon(eventName, value) {
	try {
		if (p202VisitorRefused() || !readCookie('tracking202p13n')) { return; }
		var body = t202EventBody(eventName, value);
		if (navigator.sendBeacon) {
			navigator.sendBeacon(t202EventUrl, new Blob([body], { type: 'application/x-www-form-urlencoded' }));
		} else {
			var xhr = new XMLHttpRequest();
			xhr.open('POST', t202EventUrl, false); // sync as a last resort during unload
			xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
			xhr.send(body);
		}
	} catch (e) { /* best-effort */ }
}

// Track how much of a video element gets watched: fires video_viewed once
// per 25/50/75/95 percent threshold. Pages can call t202TrackVideo(el)
// explicitly; every <video> present at snippet load is wired automatically.
window.t202TrackVideo = function(videoEl) {
	try {
		if (!videoEl || typeof videoEl.addEventListener !== 'function') { return; }
		var fired = {};
		videoEl.addEventListener('timeupdate', function() {
			if (!videoEl.duration || !isFinite(videoEl.duration)) { return; }
			var pct = (videoEl.currentTime / videoEl.duration) * 100;
			var thresholds = [25, 50, 75, 95];
			for (var i = 0; i < thresholds.length; i++) {
				if (pct >= thresholds[i] && !fired[thresholds[i]]) {
					fired[thresholds[i]] = true;
					window.t202Track('video_viewed', thresholds[i]);
				}
			}
		});
	} catch (e) { /* best-effort */ }
};

// --- Automatic engagement depth metrics (recognized visitors only) ---
// Bounded by design: scroll depth fires at most 4 events per page, video
// progress at most 4 per video, time on page exactly 1. The senders no-op
// without the token cookie (which arrives asynchronously on the first
// pageview), so listeners attach unconditionally and check at fire time —
// unknown visitors cost a cookie read per threshold, no network.
(function() {
	// Scroll depth: 25/50/75/100 percent, each once.
	var scrollFired = {};
	function onScroll() {
		try {
			var doc = document.documentElement;
			var scrollable = (doc.scrollHeight - doc.clientHeight);
			var pct = scrollable > 0 ? ((window.pageYOffset || doc.scrollTop) / scrollable) * 100 : 100;
			var thresholds = [25, 50, 75, 100];
			for (var i = 0; i < thresholds.length; i++) {
				if (pct >= thresholds[i] && !scrollFired[thresholds[i]]) {
					scrollFired[thresholds[i]] = true;
					window.t202Track('scroll_depth', thresholds[i]);
				}
			}
		} catch (e) { /* best-effort */ }
	}
	window.addEventListener('scroll', onScroll, { passive: true });

	// Time on page: accumulate VISIBLE seconds, send once on teardown.
	var visibleSince = document.hidden ? null : Date.now();
	var visibleTotal = 0;
	var timeSent = false;
	document.addEventListener('visibilitychange', function() {
		if (document.hidden) {
			if (visibleSince !== null) { visibleTotal += Date.now() - visibleSince; visibleSince = null; }
		} else if (visibleSince === null) {
			visibleSince = Date.now();
		}
	});
	window.addEventListener('pagehide', function() {
		if (timeSent) { return; }
		timeSent = true;
		if (visibleSince !== null) { visibleTotal += Date.now() - visibleSince; }
		var seconds = Math.min(3600, Math.round(visibleTotal / 1000));
		if (seconds > 0) { t202TrackBeacon('time_on_page', seconds); }
	});

	// Auto-wire progress tracking for every video present at load.
	try {
		var videos = document.querySelectorAll('video');
		for (var v = 0; v < videos.length; v++) { window.t202TrackVideo(videos[v]); }
	} catch (e) { /* best-effort */ }
})();

// --- Customer personalization (privacy-preserving, graceful by design) ---
// Elements opt in with name="t202p13n_<field>": CRM fields use the bare name
// (e.g. t202p13n_first_name), custom fields use the cf_ namespace
// (t202p13n_cf_<field_key>, e.g. t202p13n_cf_loyalty_tier), and the next-offer
// recommendation uses t202p13n_next_offer_name / t202p13n_next_offer_url. An
// optional t202Default attribute holds fallback copy. Defaults render
// IMMEDIATELY; if the visitor carries a valid personalization token cookie
// (minted server-side at redirect for known customers only), the matching
// fields are overwritten once the payload arrives. Any failure — no cookie,
// expired token, network error, timeout — simply leaves the default copy in
// place. textContent only, never HTML.
(function() {
	window.t202Personalization = {};

	var els = document.querySelectorAll('[name^="t202p13n_"]');
	if (els.length === 0) { return; }

	// 1. Defaults first: the page is always complete, personalized or not.
	for (var i = 0; i < els.length; i++) {
		if (!els[i].textContent) {
			els[i].textContent = els[i].getAttribute('t202Default') || '';
		}
	}

	function applyPayload(payload) {
		window.t202Personalization = payload || {};
		for (var i = 0; i < els.length; i++) {
			var field = els[i].getAttribute('name').substring('t202p13n_'.length);
			var val = payload ? payload[field] : null;
			if (typeof val !== 'string' || val === '') { continue; }
			if (field === 'next_offer_url' && els[i].tagName === 'A') {
				// Offer links become real hrefs — but only for http(s) URLs,
				// so a payload value can never smuggle a javascript: scheme.
				if (/^https?:\/\//i.test(val)) { els[i].href = val; }
				continue;
			}
			els[i].textContent = val; // textContent: values can never run as HTML
		}
		try {
			document.dispatchEvent(new CustomEvent('t202personalization', { detail: window.t202Personalization }));
		} catch (e) { /* older browsers: the data object is still available */ }
	}

	function redeem(token) {
		try {
			var xhr = new XMLHttpRequest();
			xhr.open('POST', "<?php echo $baseUrl; ?>tracking202/static/p13n.php", true);
			xhr.timeout = 3000;
			xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
			xhr.onload = function() {
				if (xhr.status !== 200 || p202VisitorRefused()) { return; }
				try {
					var payload = JSON.parse(xhr.responseText);
					if (payload && typeof payload === 'object') { applyPayload(payload); }
				} catch (e) { /* malformed response: defaults stay */ }
			};
			xhr.send('token=' + t202Enc(token));
		} catch (e) { /* personalization is best-effort; defaults stay */ }
	}

	// On the very first pageview the token cookie arrives asynchronously via
	// the record.php beacon response, so poll briefly before giving up. The
	// defaults are already rendered — a late token only upgrades the copy.
	var attempts = 0;
	(function waitForToken() {
		if (p202VisitorRefused()) { return; }
		var token = readCookie('tracking202p13n');
		if (token) { redeem(token); return; }
		if (++attempts < 8) { setTimeout(waitForToken, 400); }
	})();
})();

// --- AI ad visitors ---
// The page's step for visitors from an AI ad (Setup > Landing Pages): the
// owner's wording for the theme the URL names, in elements marked
// data-p202-theme-text, and up to three questions in a card over the bottom
// of the page, each answer recorded in one of the click's C1-C4 (ai-step.php).
// Nothing is hidden or moved to wait for either, and every value is set as
// text. Nobody is asked without consent.
(function() {
    var step = <?php echo $p202AiStepJs; ?>;
    if (!step || window.p202.aiStep) { return; }
    window.p202.aiStep = true;
    var fromAiAd = step.known || t202GetVar('oppref') !== ''
        || (step.sources.indexOf(utm_source.trim().toLowerCase()) !== -1
            && new RegExp(step.paidMedium, 'i').test(utm_medium.trim()));
    if (!fromAiAd) { return; }

    function word() {
        var theme = t202GetVar(step.themeParam);
        var marked = document.querySelectorAll('[data-p202-theme-text]');
        for (var i = 0; i < marked.length; i++) {
            var part = marked[i].getAttribute('data-p202-theme-text');
            for (var j = 0; j < step.themes.length; j++) {
                var wording = step.themes[j];
                if (wording.theme === theme && wording.part === part && marked[i].textContent !== wording.text) {
                    marked[i].textContent = wording.text;
                }
            }
        }
    }

    // Asked once in a tab, which is kept only with consent.
    var askedKey = 'p202aistep_' + <?php echo $lpip_js; ?>;
    var asked = false;
    function tab(use) {
        try { return use(); } catch (e) { return null; /* storage blocked: once a view */ }
    }
    var card = null;
    var box = null;
    var hideTimer = null;
    var CSS = '.box{z-index:2147483645;max-height:60vh;overflow:auto}'
        + '.box.raised{bottom:64px}.title{margin-bottom:12px;padding-right:40px;overflow-wrap:anywhere}.title:focus{outline:none}'
        + '.actions button{overflow-wrap:anywhere}'
        + '.box .close{position:absolute;top:8px;right:8px;width:44px;height:44px;padding:0;border:0;border-radius:8px;'
        + 'background:none;color:inherit;font:24px/1 system-ui,sans-serif;cursor:pointer}'
        + '.said{position:fixed;top:0;left:0;margin:0;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}';
    function remove() {
        clearTimeout(hideTimer);
        if (card && card.parentNode) { card.parentNode.removeChild(card); }
        card = null;
    }
    function finish() {
        remove();
        asked = true;
        if (p202ConsentGiven()) { tab(function() { window.sessionStorage.setItem(askedKey, '1'); }); }
    }
    function send(variable, answer) {
        if (!p202ConsentProofValue || !p202ConsentGiven()) { return; }
        p202ConsentPost('proof=' + t202Enc(p202ConsentProofValue) + '&variable=' + variable + '&answer=' + t202Enc(answer)
            + (p202ConsentState() === 'granted' ? '&p202_consent=1' : ''), <?php echo $p202AiStepUrlJs; ?>);
    }
    function answered(question, answer, left) {
        // The click exists, and its proof is here, once record.php has answered.
        var go = function() { send(question.variable, answer); };
        if (p202BeaconFinished) { go(); } else { p202EventQueue.push(go); }
        if (left.length > 0) { ask(left, true); return; }
        if (step.thanks === '') { finish(); return; }
        fill(step.thanks, true);
        hideTimer = setTimeout(finish, 6000);
    }
    // The card's text, its answers added by the caller, and its Close last.
    function fill(text, focus, answers) {
        while (box.firstChild) { box.removeChild(box.firstChild); }
        var title = p202BannerPart(box, 'p', 'title', text);
        title.id = 'p202-ai-step-title';
        title.tabIndex = -1;
        if (answers) { answers(); }
        var close = p202BannerPart(box, 'button', 'close', '\u00d7');
        close.type = 'button';
        close.lang = 'en';
        close.setAttribute('aria-label', 'Close');
        close.addEventListener('click', finish);
        if (focus) { title.focus({preventScroll: true}); }
    }
    function ask(questions, focus) {
        var question = questions[0];
        fill(question.ask, focus, function() {
            var actions = p202BannerPart(box, 'div', 'actions');
            actions.setAttribute('role', 'group');
            actions.setAttribute('aria-labelledby', 'p202-ai-step-title');
            question.answers.forEach(function(answer) {
                var button = p202BannerPart(actions, 'button', '', answer);
                button.type = 'button';
                button.addEventListener('click', function() { answered(question, answer, questions.slice(1)); });
            });
        });
    }
    function show() {
        if (!p202ConsentGiven()) {
            remove();
            if (p202ConsentState() === 'refused') { tab(function() { window.sessionStorage.removeItem(askedKey); }); }
            return;
        }
        if (!card && !asked && tab(function() { return window.sessionStorage.getItem(askedKey); }) !== '1') {
            // A question whose variable the visit already fills is not asked.
            var has = {c1: c1, c2: c2, c3: c3, c4: c4};
            var questions = step.questions.filter(function(question) { return has[question.variable] === ''; });
            var made = questions.length > 0 ? p202ShadowHost('p202-ai-step') : null;
            if (!made) { return; }
            p202BannerPart(made.root, 'style', '', CSS);
            // Read out once: the card takes no focus until it is used.
            var said = p202BannerPart(made.root, 'p', 'said');
            said.setAttribute('role', 'status');
            setTimeout(function() { said.textContent = questions[0].ask; }, 200);
            setTimeout(function() { said.textContent = ''; }, 5000);
            box = p202BannerPart(made.root, 'div', 'box');
            box.setAttribute('role', 'region');
            box.setAttribute('aria-labelledby', 'p202-ai-step-title');
            box.addEventListener('keydown', function(ev) { if (ev.key === 'Escape') { finish(); } });
            ask(questions, false);
            card = made.host;
            document.body.appendChild(card);
        }
        // Above the button that reopens the consent choice.
        if (card) { box.className = p202ReopenHost ? 'box raised' : 'box'; }
    }
    function start() { word(); show(); }
    if (document.readyState === 'loading') {
        word();
        document.addEventListener('DOMContentLoaded', start);
    } else {
        setTimeout(start, 0);
    }
    document.addEventListener('p202:consent', function() { setTimeout(show, 0); });
})();

})();
