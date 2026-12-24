<?php

declare(strict_types=1);

use Prosper202\Click\ClickRecord;
use Prosper202\Click\ClickRequest;
use Prosper202\Click\DynamicBid;

include_once(substr(__DIR__, 0, -19) . '/202-config/connect2.php');
include_once(substr(__DIR__, 0, -19) . '/202-config/class-dataengine-slim.php');
include_once(substr(__DIR__, 0, -19) . '/202-config/static-endpoint-helpers.php');

$locationRepo = \Prosper202\Repository\LookupRepositoryFactory::location($db);
$trackingRepo = \Prosper202\Repository\LookupRepositoryFactory::tracking($db);

$_GET += [
    't202id' => '',
    't202b' => '',
    't202kw' => '',
    't202ref' => '',
    'OVKEY' => '',
    'OVRAW' => '',
    'target_passthrough' => '',
    'keyword' => '',
    'gclid' => '',
    'gbraid' => '',
    'wbraid' => '',
    'ttclid' => '',
    'msclkid' => '',
    'fbclid' => '',
    'oppref' => '',
    'c1' => '',
    'c2' => '',
    'c3' => '',
    'c4' => '',
    'utm_source' => '',
    'utm_medium' => '',
    'utm_campaign' => '',
    'utm_term' => '',
    'utm_content' => '',
    'referer' => '',
    'ua' => $_SERVER['HTTP_USER_AGENT'] ?? '',
];

// The landing page and its campaign, when the campaign is the page's account's.
$landing_page_id_public = ClickRequest::string($_GET, 'lpip');
$rsLandingPageId = \Prosper202\Click\PublicId::parse($landing_page_id_public);
$rsReads = \Prosper202\Repository\LookupRepositoryFactory::reads($db);
$tracker_row = null;
if ($rsLandingPageId !== null) {
    try {
        $tracker_row = $rsReads->landingPageOffer($rsLandingPageId);
    } catch (\Throwable $rsReadError) {
        record_mysql_error($db, 'reading landing page ' . $rsLandingPageId, $rsReadError->getMessage());
    }
}

if ($tracker_row === null) {
	die();
}

// The privacy setting in force for this visitor: the stricter of the
// install's and this landing page's account's (p202ApplyOwnerPrivacy()), before
// the address is stored or a cookie set.
p202ApplyOwnerPrivacy($tracker_row['user_id'] ?? null);

//set the timezone to the users timezone
$mysql['user_id'] = $db->real_escape_string((string) ($tracker_row['user_id'] ?? '0'));
$user_sql = "SELECT 		user_timezone,
							user_keyword_searched_or_bidded,
                            user_pref_referer_data,
                            user_pref_dynamic_bid,
							maxmind_isp,
                            user_public_publisher_id
			   FROM 		202_users
				   LEFT JOIN	202_users_pref USING (user_id)
				   WHERE 		202_users.user_id='" . $mysql['user_id'] . "'";
$user_row = memcache_mysql_fetch_assoc($db, $user_sql);
$mysql['user_pref_dynamic_bid'] = $db->real_escape_string((string) ($user_row['user_pref_dynamic_bid'] ?? '0'));
AUTH::set_timezone((string) ($user_row['user_timezone'] ?? 'UTC'));

// The tracker the visit names, when it is the landing page's account's: its
// text ad, traffic source and cost were copied into this account's click.
$rsTrackerId = \Prosper202\Click\PublicId::parse(ClickRequest::string($_GET, 't202id'));
if ($rsTrackerId !== null) {
    try {
        $tracker_row2 = $rsReads->accountTracker((int) $tracker_row['user_id'], $rsTrackerId);
    } catch (\Throwable $rsReadError) {
        record_mysql_error($db, 'reading tracker ' . $rsTrackerId, $rsReadError->getMessage());
    }

    if ($tracker_row2 !== null) {
        $tracker_row = array_merge($tracker_row, array_intersect_key($tracker_row2, array_flip([
            'text_ad_id', 'ppc_account_id', 'own_ppc_network_id', 'click_cpc', 'click_cloaking', 'ppc_variable_ids',
            'parameters',
        ])));
	}
}


//INSERT THIS CLICK BELOW, if this click doesn't already exisit

//get mysql variables 
$mysql['user_id'] = $db->real_escape_string((string) ($tracker_row['user_id'] ?? '0'));
// A publisher link credits a publisher the account granted; any other id is ignored.
$rsPublisher = p202ClickPublisher($db, (int) ($tracker_row['user_id'] ?? 0), $_GET);
$mysql['publisher_user_id'] = (string) ($rsPublisher['user_id'] ?? 0);
$mysql['publisher_tracker_id_public'] = $rsPublisher !== null && ($tracker_row2 ?? null) !== null ? (string) $rsTrackerId : '0';
$mysql['aff_campaign_id'] = $db->real_escape_string((string) ($tracker_row['aff_campaign_id'] ?? '0'));
$mysql['ppc_account_id'] = $db->real_escape_string((string) ($tracker_row['ppc_account_id'] ?? '0'));

// The bid the link names when the account takes dynamic bids, else the tracker's CPC.
$bid = $mysql['user_pref_dynamic_bid'] == '1' ? DynamicBid::fromRequest($_GET['t202b'] ?? null) : null;
$mysql['click_cpc'] = $bid ?? $db->real_escape_string((string) ($tracker_row['click_cpc'] ?? '0'));
$mysql['click_payout'] = $db->real_escape_string((string) ($tracker_row['aff_campaign_payout'] ?? '0'));
$mysql['click_time'] = time();
$mysql['landing_page_id'] = $db->real_escape_string((string) ($tracker_row['landing_page_id'] ?? '0'));
$mysql['text_ad_id'] = $db->real_escape_string((string) ($tracker_row['text_ad_id'] ?? '0'));

// The referring page's query: its q is a searched keyword (ClickRequest::keyword()), its url the referer.
$referer_url_parsed = @parse_url(ClickRequest::string($_GET, 'referer'));
$referer_url_query = $referer_url_parsed['query'] ?? '';

@parse_str($referer_url_query, $referer_query);

$keyword = ClickRequest::keyword($_GET, $referer_query, $user_row['user_keyword_searched_or_bidded'] ?? null);
$keyword_id = $trackingRepo->findOrCreateKeyword($keyword);
$mysql['keyword_id'] = $db->real_escape_string((string) $keyword_id);

// The ad platforms' click ids (ClickRecord::AD_CLICK_IDS). Raw: the
// writer binds them, so an escaped value was stored with its backslashes.
$adClickIds = ClickRequest::adClickIds($_GET);
foreach ($adClickIds as $adClickIdName => $adClickId) {
    $mysql[$adClickIdName] = $adClickId;
}

$c1 = ClickRequest::text($_GET, 'c1');
$c1 = str_replace('%20', ' ', $c1);
$c1_id = $trackingRepo->findOrCreateC1($c1);
$mysql['c1_id'] = $db->real_escape_string((string) $c1_id);

$c2 = ClickRequest::text($_GET, 'c2');
$c2 = str_replace('%20', ' ', $c2);
$c2_id = $trackingRepo->findOrCreateC2($c2);
$mysql['c2_id'] = $db->real_escape_string((string) $c2_id);

$c3 = ClickRequest::text($_GET, 'c3');
$c3 = str_replace('%20', ' ', $c3);
$c3_id = $trackingRepo->findOrCreateC3($c3);
$mysql['c3_id'] = $db->real_escape_string((string) $c3_id);

$c4 = ClickRequest::text($_GET, 'c4');
$c4 = str_replace('%20', ' ', $c4);
$c4_id = $trackingRepo->findOrCreateC4($c4);
$mysql['c4_id'] = $db->real_escape_string((string) $c4_id);

$custom_var_ids = [];

// The traffic source's variables; none for a click with no tracker (no
// t202id, or one that names none), as for a source that has none.
foreach (\Prosper202\Click\TrackerVariables::pairs($tracker_row) as [$value, $ppcVariableId]) {
	$variable = ClickRequest::text($_GET, $value);

	if (isset($variable) && $variable != '') {
		$variable = str_replace('%20', ' ', $variable);
		$variable_id = $trackingRepo->findOrCreateVariable($variable, $ppcVariableId);
		$custom_var_ids[] = $variable_id;
	}
}

// Said in the log when the click's traffic source account names another
// user's source and the click came with a value of its variables.
\Prosper202\Repository\LookupRepositoryFactory::noteUnrecordedVariables(
    $db,
    (int) ($tracker_row['user_id'] ?? 0),
    (int) ($tracker_row['ppc_account_id'] ?? 0),
    (int) ($tracker_row['own_ppc_network_id'] ?? 0) > 0,
    $_GET
);

//utm_source
$utm_source = ClickRequest::text($_GET, 'utm_source');
if (isset($utm_source) && $utm_source != '') {
	$utm_source = str_replace('%20', ' ', $utm_source);
	$utm_source_id = $trackingRepo->findOrCreateUtm($utm_source, 'utm_source');
} else {
	$utm_source_id = 0;
}
$mysql['utm_source_id'] = $db->real_escape_string((string) $utm_source_id);

//utm_medium
$utm_medium = ClickRequest::text($_GET, 'utm_medium');
if (isset($utm_medium) && $utm_medium != '') {
	$utm_medium = str_replace('%20', ' ', $utm_medium);
	$utm_medium_id = $trackingRepo->findOrCreateUtm($utm_medium, 'utm_medium');
} else {
	$utm_medium_id = 0;
}
$mysql['utm_medium_id'] = $db->real_escape_string((string) $utm_medium_id);

//utm_campaign
$utm_campaign = ClickRequest::text($_GET, 'utm_campaign');
if (isset($utm_campaign) && $utm_campaign != '') {
	$utm_campaign = str_replace('%20', ' ', $utm_campaign);
	$utm_campaign_id = $trackingRepo->findOrCreateUtm($utm_campaign, 'utm_campaign');
} else {
	$utm_campaign_id = 0;
}
$mysql['utm_campaign_id'] = $db->real_escape_string((string) $utm_campaign_id);

//utm_term
$utm_term = ClickRequest::text($_GET, 'utm_term');
if (isset($utm_term) && $utm_term != '') {
	$utm_term = str_replace('%20', ' ', $utm_term);
	$utm_term_id = $trackingRepo->findOrCreateUtm($utm_term, 'utm_term');
} else {
	$utm_term_id = 0;
}
$mysql['utm_term_id'] = $db->real_escape_string((string) $utm_term_id);

//utm_content
$utm_content = ClickRequest::text($_GET, 'utm_content');
if (isset($utm_content) && $utm_content != '') {
	$utm_content = str_replace('%20', ' ', $utm_content);
	$utm_content_id = $trackingRepo->findOrCreateUtm($utm_content, 'utm_content');
} else {
	$utm_content_id = 0;
}
$mysql['utm_content_id'] = $db->real_escape_string((string) $utm_content_id);

$ip = \Prosper202\Http\VisitorIp::fromServer($_SERVER);
// Stored masked under the owner's privacy setting (p202StoredVisitorIp).
$ip_id = $locationRepo->findOrCreateIp(p202StoredVisitorIp());
$mysql['ip_id'] = $db->real_escape_string((string) $ip_id);

$detect = new DeviceDetect();
$device_id = PLATFORMS::get_device_info($db, $detect, ClickRequest::text($_GET, 'ua'));
$mysql['platform_id'] = $db->real_escape_string((string) $device_id['platform']);
$mysql['browser_id'] = $db->real_escape_string((string) $device_id['browser']);
$mysql['device_id'] = $db->real_escape_string((string) $device_id['device']);

// Bots are recorded like anyone else; only the flags differ.
$clickIsBot = \Prosper202\Click\ClickBotDetector::isBot($detect->getUserAgent(), $device_id);
$mysql['click_bot'] = $clickIsBot ? '1' : '0';

$mysql['click_in'] = 1;
$mysql['click_out'] = 0;

//now lets get variables for clicks site



// if user wants to use t202ref from url variable use that first if it's not set try and get it from the ref url
$_referer_site_url = '';
if (($user_row['user_pref_referer_data'] ?? '') == 't202ref') {
	if (is_string($_GET['t202ref'] ?? null) && $_GET['t202ref'] !== '') { //check for t202ref value
		$mysql['t202ref'] = $db->real_escape_string((string)$_GET['t202ref']);
		$_referer_site_url = (string) $_GET['t202ref'];
	} else { //if not found revert to what we usually do
		if (is_string($referer_query['url'] ?? null) && $referer_query['url'] !== '') {
			$_referer_site_url = (string) $referer_query['url'];
		} else {
			$_referer_site_url = ClickRequest::string($_GET, 'referer');
		}
	}
} else { //user wants the real referer first

	// now lets get variables for clicks site
	// so this is going to check the REFERER URL, for a ?url=, which is the ACUTAL URL, instead of the google content, pagead2.google....
	if (is_string($referer_query['url'] ?? null) && $referer_query['url'] !== '') {
		$_referer_site_url = (string) $referer_query['url'];
	} else {
		$_referer_site_url = ClickRequest::string($_GET, 'referer');
	}
}
$click_referer_site_url_id = $locationRepo->findOrCreateClickSiteUrl($_referer_site_url);

$mysql['click_referer_site_url_id'] = $db->real_escape_string((string) $click_referer_site_url_id);


//see if this click should be filtered
$ip_address = $ip;
$user_id = $tracker_row['user_id'];

//GEO Lookup
$GeoData = getGeoData($ip_address);

$countryName = $GeoData['country'] ?? '';
$countryCode = $GeoData['country_code'] ?? '';
$country_id = $locationRepo->findOrCreateCountry($countryName, $countryCode);
$mysql['country_id'] = $db->real_escape_string((string) $country_id);

$regionName = $GeoData['region'] ?? '';
$region_id = $locationRepo->findOrCreateRegion($regionName, $country_id);
$mysql['region_id'] = $db->real_escape_string((string) $region_id);

$cityName = $GeoData['city'] ?? '';
$city_id = $locationRepo->findOrCreateCity($cityName, $country_id);
$mysql['city_id'] = $db->real_escape_string((string) $city_id);


if ($user_row['maxmind_isp'] == '1') {
	// Recorded as a redirector's ISP rule reads it (Criterion::visitorIsp()).
	$IspData = \Prosper202\Rotator\Criterion::visitorIsp((string) getIspData($ip_address));
	$isp_id = $locationRepo->findOrCreateIsp($IspData);
	$mysql['isp_id'] = $db->real_escape_string((string) $isp_id);
} else {
	$mysql['isp_id'] = '0';
}

if ($clickIsBot) {
	$mysql['click_filtered'] = '1';
} else {
	// Why it is filtered goes with the click (202_clicks_filter_reason).
	$clickFilter = FILTER::verdict($db, $ip_id, $user_id);
	$mysql['click_filtered'] = (string) $clickFilter->flag();
	$mysql['click_filter_reason'] = (string) $clickFilter->reason;
	$mysql['click_filter_entry_id'] = $clickFilter->filtered ? (string) ($clickFilter->entryId ?? 0) : '0';
}



// Pre-allocate click_id so we can compute click_id_public and site URLs
$conn = \Prosper202\Repository\LookupRepositoryFactory::connection($db);
$clickRepo = new \Prosper202\Click\MysqlClickRepository($conn);
// One gclid's template hit and page view record one at a time (released below).
$rsParallelLock = \Prosper202\Click\ParallelTrackingClick::hold(
    $conn,
    (int) $mysql['user_id'],
    (int) $mysql['landing_page_id'],
    $adClickIds['gclid'] ?? ''
);
// A Google Ads click the tracking template (pt.php) recorded for this page is this visit's click.
$rsParallelClick = \Prosper202\Click\ParallelTrackingClick::find(
    $conn,
    (int) $mysql['user_id'],
    (int) $mysql['landing_page_id'],
    $adClickIds['gclid'] ?? '',
    (int) $ip_id,
    time()
);
if ($rsParallelClick !== null) {
    $click_id = $rsParallelClick->clickId;
    $click_id_public = $rsParallelClick->clickIdPublic;
    $rsTemplateCampaign = $mysql['aff_campaign_id'];
    $mysql['aff_campaign_id'] = $rsParallelClick->affCampaignId;
} else {
    $click_id = $clickRepo->allocateClickId();
    // Not the click id with a digit either side, which named its neighbours (PublicClickId).
    $click_id_public = \Prosper202\Click\PublicClickIdKey::forNewClick($db, (int) $click_id);
}
$mysql['click_id'] = (string) $click_id;
$mysql['click_id_public'] = (string) $click_id_public;

//because this is a simple landing page, set click_alp (which stands for click advanced landing page, equal to 0)
$mysql['click_alp'] = 0;

// Compute variable_set_id
$total_vars = count($custom_var_ids);
if ($total_vars > 0) {
	$variables = implode(",", $custom_var_ids);
	$variable_set_id = $trackingRepo->findOrCreateVariableSet($variables);
	$mysql['variable_set_id'] = (string) $variable_set_id;
} else {
	$mysql['variable_set_id'] = '0';
}

// Determine cloaking: the tracker's setting, or the campaign's when there is
// no tracker or it leaves the decision to the campaign (ClickCloaking).
if (\Prosper202\Click\ClickCloaking::isOn($tracker_row)) {
	$cloaking_on = true;
	$mysql['click_cloaking'] = 1;
} else {
	$cloaking_on = false;
	$mysql['click_cloaking'] = 0;
}

// Compute site URLs (depend on click_id_public)
$landing_site_url = $_SERVER['HTTP_REFERER'] ?? ClickRequest::string($_GET, 'referer');
$click_landing_site_url_id = $locationRepo->findOrCreateClickSiteUrl($landing_site_url);
$mysql['click_landing_site_url_id'] = (string) $click_landing_site_url_id;

$outbound_site_url = \Prosper202\Click\TrackingBaseUrl::forRequest($_SERVER) . 'tracking202/redirect/pci.php?pci=' . $click_id_public;
$click_outbound_site_url_id = $locationRepo->findOrCreateClickSiteUrl($outbound_site_url);
$mysql['click_outbound_site_url_id'] = (string) $click_outbound_site_url_id;
$mysql['click_cloaking_site_url_id'] = '0';

if ($cloaking_on === true) {
	$cloaking_site_url = \Prosper202\Click\TrackingBaseUrl::forRequest($_SERVER) . 'tracking202/redirect/cl.php?pci=' . $click_id_public;
	$click_cloaking_site_url_id = $locationRepo->findOrCreateClickSiteUrl($cloaking_site_url);
	$mysql['click_cloaking_site_url_id'] = (string) $click_cloaking_site_url_id;
}

// A taken click has its offer URL already; rotating again would skip an offer.
$redirect_site_url = $rsParallelClick === null ? rotateTrackerUrl($db, $tracker_row) : '';
// The click's rows are written below, so its URL's tokens come from the values
// in hand: read back, they are not there yet.
// The referral token, committed to the values the click is recorded with.
$rsReferral = \Prosper202\Referral\LinkTokens::forNewClick(
    $conn,
    (string) $redirect_site_url,
    (int) $mysql['user_id'],
    (int) $click_id,
    static fn (): \Prosper202\Referral\ClickCommitment => \Prosper202\Referral\ClickCommitment::click(
        (int) $click_id,
        (int) $mysql['user_id'],
        (int) $mysql['click_time'],
        (int) $mysql['aff_campaign_id'],
        (int) $mysql['ppc_account_id'],
        (int) $mysql['landing_page_id'],
        number_format((float) $mysql['click_cpc'], 5, '.', ''),
        number_format((float) $mysql['click_payout'], 5, '.', ''),
        $clickIsBot,
        $mysql['click_filtered'] === '1'
    )
);
$redirect_site_url = replaceClickPlaceholders($rsReferral['url'], (string) $click_id, [
    'keyword' => \Prosper202\Repository\Mysql\MysqlTrackingRepository::storedKeyword($keyword),
    't202pubid' => $rsPublisher['public_id'] ?? $user_row['user_public_publisher_id'] ?? '',
    // As stored: a value past the columns' 350 bytes is sent as cut.
    'c1' => \Prosper202\Repository\Mysql\MysqlTrackingRepository::storedValue($c1),
    'c2' => \Prosper202\Repository\Mysql\MysqlTrackingRepository::storedValue($c2),
    'c3' => \Prosper202\Repository\Mysql\MysqlTrackingRepository::storedValue($c3),
    'c4' => \Prosper202\Repository\Mysql\MysqlTrackingRepository::storedValue($c4),
    ...ClickRecord::storedAdClickIds($adClickIds),
    'utm_source' => \Prosper202\Repository\Mysql\MysqlTrackingRepository::storedValue($utm_source),
    'utm_medium' => \Prosper202\Repository\Mysql\MysqlTrackingRepository::storedValue($utm_medium),
    'utm_campaign' => \Prosper202\Repository\Mysql\MysqlTrackingRepository::storedValue($utm_campaign),
    'utm_term' => \Prosper202\Repository\Mysql\MysqlTrackingRepository::storedValue($utm_term),
    'utm_content' => \Prosper202\Repository\Mysql\MysqlTrackingRepository::storedValue($utm_content),
    'country' => $countryName,
    'country_code' => $countryCode,
    'region' => $regionName,
    'city' => $cityName,
    // As stored: a tracker with no CPC stores 0.00000.
    'cpc' => number_format((float) $mysql['click_cpc'], 5, '.', ''),
    'payout' => $tracker_row['aff_campaign_payout'] ?? '',
    'ppc_account_id' => $tracker_row['ppc_account_id'] ?? '',
]);
$click_redirect_site_url_id = $locationRepo->findOrCreateClickSiteUrl($redirect_site_url);
$mysql['click_redirect_site_url_id'] = (string) $click_redirect_site_url_id;

// Identity signals (plan §6.2): the tracking domain's p202vid cookie, the
// p202lpid the landing page's script sends, a signed customer id — linked
// after the click is stored; nothing when consent is withheld or the
// campaign's identity capture is off.
$clickIdentity = p202ClickIdentity(
	$_GET,
	\Prosper202\Identity\RequestSignals::campaignAllows(array_key_exists('identity_signals', $tracker_row) ? $tracker_row['identity_signals'] : null),
	// Minted only when the landing page is on the tracker's own site; a
	// cross-site script request links by the page's p202lpid instead.
	(string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') !== 'cross-site'
);
// Every row in one transaction (MysqlClickRepository), its cache writes held
// until it commits; a failure is the error page, as rtr.php's is.
// Built outside the try: a record the builder refuses is a bug, not a
// database failure, and the uncaught handler logs it as one.
if ($rsParallelClick !== null) {
    // The page's identity signals go to the click it took; a page that
    // withheld consent holds the click back for good, and takes back
    // the marks the template's hit left.
    $clickIdentity->withdrawIfWithheld($conn, (int) $mysql['user_id'], $click_id, $rsParallelClick->clickTime);
    $clickIdentity->attach($conn, (int) $mysql['user_id'], $click_id, $rsParallelClick->clickTime);
    // The template's hit (pt.php) that finds the page's click brings what
    // the page's URL did not carry (fillFromTemplate()).
    if (($ptTemplateHit ?? false) === true) {
        try {
            $clickRepo->fillFromTemplate(
                \Prosper202\Click\ClickRecordBuilder::fromLegacyArray(
                    ['aff_campaign_id' => $rsTemplateCampaign] + $mysql,
                    $click_id,
                    $clickIdentity
                ),
                $bid !== null
            );
        } catch (\Throwable $rsFillError) {
            error_log('Prosper202 parallel tracking: the template\'s values for click ' . $click_id
                . ' could not be written: ' . $rsFillError->getMessage());
        }
    }
} else {
    $rsClick = \Prosper202\Click\ClickRecordBuilder::fromLegacyArray(
        $mysql,
        $click_id,
        $clickIdentity,
        \Prosper202\Click\RequestHeaderFlags::forRequest(
            ($ptTemplateHit ?? false) === true
                ? \Prosper202\Click\RequestHeaderFlags::ENTRY_PARALLEL_TEMPLATE
                : \Prosper202\Click\RequestHeaderFlags::ENTRY_LANDING_SIMPLE
        ),
        \Prosper202\Click\ClickAgent::forRequest($db, $detect->getUserAgent(), $device_id)
    );
    try {
        p202WithHeldCacheWrites(static fn () => $clickRepo->recordClick($rsClick));
    } catch (\Throwable $rsWriteError) {
        record_mysql_error($db, 'recording click ' . $click_id, $rsWriteError->getMessage());
    }
    \Prosper202\Referral\LinkTokens::store($conn, (int) $mysql['user_id'], (int) $click_id, $rsReferral['made']);
}
\Prosper202\Click\ParallelTrackingClick::release($conn, $rsParallelLock);
// A refusal the click's other hit stored holds for everything answered below.
if ($rsParallelClick !== null && p202VisitorRefused($click_id, $_GET)) {
    $_GET['p202_consent'] = '0';
}

//update the click summary table if this is a 'real click'
#if ($click_filtered == 0) {

$now = time();

$today_day = (int) date('j', time());
$today_month = (int) date('n', time());
$today_year = (int) date('Y', time());

//the click_time is recorded in the middle of the day
$click_time = mktime(12, 0, 0, $today_month, $today_day, $today_year);
$mysql['click_time'] = $db->real_escape_string((string) $click_time);

// The legacy 202_summary_overview roll-up was removed: that table is created by
// no installer, so the upsert failed and record_mysql_error() (`: never`) killed
// click recording on a fresh install. The DataEngine setDirtyHour() call below
// performs the live aggregation, so the dead write is dropped.

//we had the add the triple \\\, because of the regex expression, to include the ? mark.
//$old_lp_site_url = 'http://'.$_SERVER['SERVER_NAME'].'/tracking202/redirect/lp.php\\\?lpip='.$landing_page_id_public;  

//set the cookie
setClickIdCookie($mysql['click_id'], $mysql['aff_campaign_id']);
$clickIdentity->sendCookie($_SERVER);
//set outbound cookie
// It names its page: the visitor may see another before leaving this one.
$outbound_cookie_url = $outbound_site_url . '&lpip=' . $rsLandingPageId;
setOutboundCookie($outbound_cookie_url);

//set dirty hour
$de = new DataEngine();
$data = ($de->setDirtyHour($mysql['click_id']));

header('Content-Type: application/javascript; charset=UTF-8');
// Bot202 Facebook Pixel Assistant: the page's Meta Pixel events, for a visitor that may be tracked in full.
echo \Prosper202\Click\FacebookPixelAssistantScript::forClick(
	$conn, (int) $mysql['user_id'], (int) $mysql['landing_page_id'], (int) $mysql['ppc_account_id'], (int) $click_id,
	\Prosper202\Click\FacebookPixelAssistantScript::mayTrack(p202MayRecogniseVisitor($_GET, true), $_GET, array_key_exists('identity_signals', $tracker_row) ? $tracker_row['identity_signals'] : null),
	\Prosper202\Click\FacebookPixelAssistantScript::bootstrapCache()
);
// The ChatGPT Ads pixel, on the same terms, with the proof its browser reference is posted with.
echo \Prosper202\Click\OpenAiPixelScript::forClick(
	$conn, (int) $mysql['user_id'], (int) $mysql['landing_page_id'], (int) $mysql['ppc_account_id'], (int) $click_id,
	\Prosper202\Click\FacebookPixelAssistantScript::mayTrack(p202MayRecogniseVisitor($_GET, true), $_GET, array_key_exists('identity_signals', $tracker_row) ? $tracker_row['identity_signals'] : null),
	static fn (): ?string => \Api\V3\Apps\Android\InstallTokenKey::load($db)
);
?>

<?php if (!empty($tracker_row['leave_behind_page_url'])) { ?>
	var lb_url =<?php echo json_encode($tracker_row['leave_behind_page_url']); ?>;
	function leavebehind202() {
	this.target="_blank";
	setTimeout('window.location.href =lb_url', 200);
	return true;
	}

	var el = document.getElementById("202_lb");
	if(el)
	el.addEventListener("click", leavebehind202);
<?php }
?>
(function () {

var subid =<?php echo json_encode((string) $click_id); ?>;
var outbound = <?php echo json_encode((string) $outbound_site_url); ?>;

<?php
// The click cookies on the landing page's own site: none for a visitor the
// privacy setting holds back (p202ClickCookieJs()). The variables above are
// what the script has always answered with (the live passes read the click
// id from them); they set nothing.
// The click's signed traffic source for the Landing Page Optimizer, beside
// its subid: a visit straight to the page has no rotator link to carry it.
echo p202ClickContextCookieJs($db, $_GET, (int) $mysql['user_id'], (string) $click_id, [
    'acc' => (int) $mysql['ppc_account_id'],
    'cmp' => (int) $mysql['aff_campaign_id'],
    'lp' => (int) $mysql['landing_page_id'],
    'kw' => (string) $keyword,
    'c1' => (string) $c1, 'c2' => (string) $c2, 'c3' => (string) $c3, 'c4' => (string) $c4,
    'cc' => (string) $countryCode,
]);
echo p202ClickCookieJs([
    'tracking202subid' => (string) $click_id,
    'tracking202outbound' => $outbound_cookie_url,
], $_GET);
echo p202MintPersonalizationCookieJs($db, (int) $mysql['user_id'], $_GET, (int) $click_id, p202MayRecogniseVisitor($_GET, true));
echo p202DcsClickJs(
    $_GET,
    (int) $click_id,
    (int) $mysql['landing_page_id'],
    (int) $mysql['user_id'],
    $db,
    (int) $mysql['ppc_account_id']
);
echo \Prosper202\Click\PurLinkPageview::forDatabase($_GET, p202MayRecogniseVisitor($_GET, true), (int) $click_id, (int) $mysql['landing_page_id'], (int) $mysql['user_id'], $db);
// The proof a consent choice made after this pageview is sent with (ConsentIntake).
echo \Prosper202\Consent\ConsentProof::forDatabase(
    (int) $click_id,
    (int) $mysql['landing_page_id'],
    (int) $mysql['user_id'],
    $db
);
?>

}());
