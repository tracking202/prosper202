<?php
declare(strict_types=1);
use Prosper202\Click\ClickRequest;
use Prosper202\Click\DynamicBid;
use UAParser\Parser;

#only allow numeric id, reject 0 as invalid. Every exit that has nowhere to
# send the visitor answers 404, as dl.php does for a tracker it cannot find,
# and uncacheable (p202NoStore(), loaded here for the exit before the bootstrap).
require_once substr(__DIR__, 0, -21) . '/202-config/functions-shared.php';
$tracker_id = $_GET['t202id'] ?? '';
if (!is_numeric($tracker_id) || (int)$tracker_id <= 0) {
    p202NoStore();
    http_response_code(404);
    die();
}

// No outage fallback: the URL a redirector sends to is built for one click
// (its subid), so there is none to keep for the next visitor, and without the
// database the bootstrap answers 503.
include_once(substr(__DIR__, 0,-21) . '/202-config/connect2.php'); 

// Speculative requests (browser prefetch/prerender, link-preview scanners, HEAD
// probes) must not record a click — otherwise the speculative hit plus the real
// navigation double-count the same visit (see p202IsSpeculativeRequest).
if (p202IsSpeculativeRequest()) {
	p202DeclineSpeculativeRequest();
}


include_once(substr(__DIR__, 0,-21) . '/202-config/class-dataengine-slim.php');

// The tracker, with its rotator and the rotator's defaults when each is the
// tracker's account's: a tracker naming another account's rotator sent the
// click through that account's rules, under this account.
$rtrTrackerId = \Prosper202\Click\PublicId::parse($tracker_id);
$rotator_row = null;
if ($rtrTrackerId !== null) {
    try {
        $rotator_row = \Prosper202\Repository\LookupRepositoryFactory::reads($db)->redirectorTracker($rtrTrackerId);
    } catch (\Throwable $rtrReadError) {
        record_mysql_error($db, 'reading tracker ' . $rtrTrackerId, $rtrReadError->getMessage());
    }
}

// Guard BEFORE dereferencing: an id that names no tracker has nowhere to
// send the visitor.
if (!$rotator_row) {
    p202NoStore();
    http_response_code(404);
    die();
}

// A tracker that names no redirector of its account (a direct link's, sent
// here by hand) has nowhere to send the visitor: no click, as for an
// unknown tracker.
if ((int) ($rotator_row['rotator_id'] ?? 0) <= 0) {
    p202NoStore();
    http_response_code(404);
    die();
}

$user_id = $db->real_escape_string((string)$rotator_row['user_id']);
// The privacy setting in force for this visitor: the stricter of the
// install's and this tracker's account's (p202ApplyOwnerPrivacy()), before
// the address is stored or a cookie set.
p202ApplyOwnerPrivacy($rotator_row['user_id'] ?? null);
$user_keyword_searched_or_bidded = $db->real_escape_string($rotator_row['user_keyword_searched_or_bidded']);

// The active rules, in the order they are tried (RuleOrder).
$rule_row = \Prosper202\Rotator\RuleOrder::activeRules($db, (int) $rotator_row['rotator_id']);

AUTH::set_timezone($rotator_row['user_timezone']);

$ip_address = \Prosper202\Http\VisitorIp::fromServer($_SERVER);

if ($rotator_row['maxmind_isp'] == '1') {
	$IspData = \Prosper202\Rotator\Criterion::visitorIsp((string) getIspData($ip_address));
} else {
	$IspData = null;
}

//GEO Lookup
$GeoData = getGeoData($ip_address);

//User-agent parser
$parser = Parser::create();

//Device type
$detect = new DeviceDetect();
$ua = $detect->getUserAgent();
$result = $parser->parse($ua);

// Tablet, Mobile, Bot or Desktop, as the click is recorded: what a device rule names.
$result->device->family = \Prosper202\Rotator\VisitorDevice::of(
	$detect->isTablet(),
	$detect->isMobile(),
	(string) $result->device->family
);

// The bid the link names when the account takes dynamic bids, else the tracker's CPC.
$bid = $rotator_row['user_pref_dynamic_bid'] == '1' ? DynamicBid::fromRequest($_GET['t202b'] ?? null) : null;
if ($bid !== null) {
	$rotator_row['click_cpc'] = $bid;
}

// When the rotator has no rules, the loop below never runs and would leave
// $default false, dropping the click with a blank response. Default to the
// rotator's default destination in that case; with rules present the loop
// decides (a non-matching rule sets $default = true).
$default = empty($rule_row);

// The click's filter verdict and device, decided once: a visitor rule asks
// for it before the click is written, and its repeat-visit check records the address.
$rtrClickClass = null;
$rtrClassify = static function () use ($db, $user_id, &$rtrClickClass): array {
	return $rtrClickClass ??= rtr_classify_click($db, $user_id);
};
$rtrVisitor = p202RotatorVisitor(
	$db,
	(int) $rotator_row['user_id'],
	$ip_address,
	$GeoData,
	$IspData,
	$result,
	$rotator_row['user_keyword_searched_or_bidded'] ?? null,
	$rotator_row['user_pref_referer_data'] ?? null,
	// A failed classification skips the rule (redirect_process() asks again, and fails as it did).
	static function () use ($rtrClassify): ?bool {
		try {
			$filtered = $rtrClassify()['mysql']['click_filtered'] ?? null;
		} catch (\Throwable $rtrClassifyError) {
			error_log('rtr.php: deciding whether the click is filtered failed (' . $rtrClassifyError->getMessage()
				. '); its visitor rules are skipped');

			return null;
		}

		return $filtered === null ? null : $filtered === '1';
	}
);

foreach ($rule_row as $rule) {
	$mysql['rule_id'] = $db->real_escape_string((string)$rule['rule_id']);
	$criteria_sql = "SELECT type, statement, value
				 FROM 202_rotator_rules_criteria
				 WHERE rule_id='".$mysql['rule_id']."'"; 
	$criteria_row = foreach_memcache_mysql_fetch_assoc($db, $criteria_sql);

	if (\Prosper202\Rotator\CriterionMatcher::rule($criteria_row, $rtrVisitor)) {
		$rule_redirects_sql = "SELECT rur.id,
					   rur.redirect_url,
					   rur.redirect_campaign,
					   rur.redirect_lp,
					   rur.auto_monetizer,
					   rur.weight,
					   ca.aff_campaign_id,
					   ca.aff_campaign_rotate,
					   ca.aff_campaign_url,
					   ca.aff_campaign_url_2,
					   ca.aff_campaign_url_3,
					   ca.aff_campaign_url_4,
					   ca.aff_campaign_url_5,
					   ca.aff_campaign_payout,
					   ca.aff_campaign_cloaking,
					   lp.landing_page_url,
		               lp.landing_page_id
				FROM 202_rotator_rules_redirects AS rur
				LEFT JOIN 202_aff_campaigns AS ca ON ca.aff_campaign_id = rur.redirect_campaign
                    AND ca.user_id = '" . $user_id . "'
				LEFT JOIN 202_landing_pages AS lp ON lp.landing_page_id = rur.redirect_lp
                    AND lp.user_id = '" . $user_id . "'
				WHERE rule_id='".$mysql['rule_id']."'"; 
		$rule_redirects_row = foreach_memcache_mysql_fetch_assoc($db, $rule_redirects_sql);
		$redirects = [];
		$redirect_values = [];

		foreach ($rule_redirects_row as $rule_redirect_row) {
            if (!p202RuleRedirectIsUsable($rule_redirect_row)) {
                continue;
            }
			
			if (!empty($rule_redirect_row['redirect_campaign'])) {
				$redirects[] = ['rule_id' => $mysql['rule_id'], 'redirect_id' => $rule_redirect_row['id'], 'type' => 'campaign', 'aff_campaign_rotate' => $rule_redirect_row['aff_campaign_rotate'], 'aff_campaign_url' => $rule_redirect_row['aff_campaign_url'], 'aff_campaign_url_2' => $rule_redirect_row['aff_campaign_url_2'], 'aff_campaign_url_3' => $rule_redirect_row['aff_campaign_url_3'], 'aff_campaign_url_4' => $rule_redirect_row['aff_campaign_url_4'], 'aff_campaign_url_5' => $rule_redirect_row['aff_campaign_url_5'], 'weight' => $rule_redirect_row['weight'], 'aff_campaign_id' => $rule_redirect_row['aff_campaign_id'], 'aff_campaign_payout' => $rule_redirect_row['aff_campaign_payout'], 'aff_campaign_cloaking' => $rule_redirect_row['aff_campaign_cloaking']];
			} else if(!empty($rule_redirect_row['redirect_url'])) {
				$redirects[] = ['rule_id' => $mysql['rule_id'], 'redirect_id' => $rule_redirect_row['id'], 'type' => 'url', 'redirect_url' => $rule_redirect_row['redirect_url'], 'weight' => $rule_redirect_row['weight'], 'aff_campaign_id' => $rule_redirect_row['aff_campaign_id'], 'aff_campaign_payout' => $rule_redirect_row['aff_campaign_payout'], 'aff_campaign_cloaking' => $rule_redirect_row['aff_campaign_cloaking']];
			} else if (!empty($rule_redirect_row['redirect_lp'])) {
				$redirects[] = ['rule_id' => $mysql['rule_id'], 'redirect_id' => $rule_redirect_row['id'], 'type' => 'lp', 'landing_page_id' => $rule_redirect_row['landing_page_id'],'landing_page_url' => $rule_redirect_row['landing_page_url'], 'weight' => $rule_redirect_row['weight'], 'aff_campaign_id' => $rule_redirect_row['aff_campaign_id'], 'aff_campaign_payout' => $rule_redirect_row['aff_campaign_payout'], 'aff_campaign_cloaking' => $rule_redirect_row['aff_campaign_cloaking']];
			} else if ($rule_redirect_row['auto_monetizer'] != null) {
				$redirects[] = ['rule_id' => $mysql['rule_id'], 'redirect_id' => $rule_redirect_row['id'], 'type' => 'monetizer', 'monetizer_url' => 'http://prosper202.com', 'weight' => $rule_redirect_row['weight'], 'aff_campaign_id' => $rule_redirect_row['aff_campaign_id'], 'aff_campaign_payout' => $rule_redirect_row['aff_campaign_payout'], 'aff_campaign_cloaking' => $rule_redirect_row['aff_campaign_cloaking']];
			}
		}

		if (count($redirects) > 1) {
			$redirect_array = $redirects[getSplitTestValue($redirects)];
		} elseif (!empty($redirects)) {
			$redirect_array = $redirects[0];
		} else {
			$redirect_array = null;
		}

        // A rule left with no redirect passes the click on, as one that did
        // not match does: to a later rule, or to the rotator's default.
        $default = $redirect_array === null;
		if ($redirect_array !== null) {
			$redirect = redirect_process($db, $redirect_array, $rotator_row['ppc_account_id'], $rotator_row['click_cpc'], $rotator_row['rotator_id'], $GeoData, $ip_address, $user_id, $IspData, $user_keyword_searched_or_bidded, $rtrClassify());
			p202NoStore();
			header('location: '.$redirect);
			die();
		}
	} else {
		$default = true;
	}
	
}

if ($default == true) {
	// The rotator default may be a campaign, a raw URL, or a landing page.
	// redirect_process() resolves a campaign via aff_campaign_id (set by the
	// default_campaign JOIN). For URL/LP defaults aff_campaign_id is null, and
	// without an explicit type its synthetic default (type='url', redirect_url='')
	// would resolve to an empty location and drop the click — so set the fields.
	if (empty($rotator_row['aff_campaign_id'])) {
		if ((string) ($rotator_row['default_url'] ?? '') !== '') {
			$rotator_row['type'] = 'url';
			$rotator_row['redirect_url'] = $rotator_row['default_url'];
		} elseif ((string) ($rotator_row['landing_page_url'] ?? '') !== '') {
			$rotator_row['type'] = 'lp';
			// landing_page_url comes from the default_lp JOIN, which is tied
			// to the tracker's account (as in offrtr.php): a default page of
			// another account reads as none. The click names the page, as
			// one a rule sends there does.
			$rotator_row['landing_page_id'] = $rotator_row['default_landing_page_id'] ?? 0;
		} else {
			// No default this account can send the visitor to (none set, or
			// a campaign or page of another account): no click, as for a
			// tracker with no redirector, rather than an empty Location. Logged,
			// so an operator whose default went missing can find why.
			error_log('rtr.php: redirector ' . (int) $rotator_row['rotator_id']
				. ' has no default this account can send a visitor to; no click recorded');
			p202NoStore();
			http_response_code(404);
			die();
		}
	}
	$default = redirect_process($db, $rotator_row, $rotator_row['ppc_account_id'], $rotator_row['click_cpc'], $rotator_row['rotator_id'], $GeoData, $ip_address, $user_id, $IspData, $user_keyword_searched_or_bidded, $rtrClassify());
	p202NoStore();
	header('location: '.$default);
	die();
}



/**
 * The click's device, bot and filter verdict, decided once per visit
 * (redirect_process() records them; a visitor rule asks before it does).
 *
 * @return array{device_id: array<string, mixed>, ip_id: int, mysql: array<string, string>}
 */
function rtr_classify_click($db, $user_id): array
{
$uaParam = ClickRequest::text($_GET, 'ua');
$detectInstance = new DeviceDetect();
if ($uaParam !== '') {
	$detectInstance->setUserAgent($uaParam);
}
$device_id = PLATFORMS::get_device_info($db, $detectInstance, $uaParam);
if (!is_array($device_id)) {
	$device_id = ['platform' => '', 'browser' => '', 'device' => '', 'type' => '1'];
}

$mysql = [];
// Bots are redirected like anyone else; only the recorded flags differ.
$clickIsBot = \Prosper202\Click\ClickBotDetector::isBot($detectInstance->getUserAgent(), $device_id);
$mysql['click_bot'] = $clickIsBot ? '1' : '0';

// Stored masked under the owner's privacy setting (p202StoredVisitorIp).
$ip_id = \Prosper202\Repository\LookupRepositoryFactory::location($db)->findOrCreateIp(p202StoredVisitorIp());

if ($clickIsBot) {
	$mysql['click_filtered'] = '1';
} else {
	// Why it is filtered goes with the click (202_clicks_filter_reason).
	$clickFilter = FILTER::verdict($db, $ip_id, $user_id);
	$mysql['click_filtered'] = (string) $clickFilter->flag();
	$mysql['click_filter_reason'] = (string) $clickFilter->reason;
	$mysql['click_filter_entry_id'] = $clickFilter->filtered ? (string) ($clickFilter->entryId ?? 0) : '0';
}

return ['device_id' => $device_id, 'ip_id' => (int) $ip_id, 'mysql' => $mysql];
}

//Redirect process function
function redirect_process($db, $rule, $ppc_account, $cpc, $rotator_id, $GeoData, $ip_address, $user_id, $IspData, $keyword_type, array $clickClass){
$ruleDefaults = [
	'aff_campaign_id' => 0,
	'aff_campaign_url' => '',
	'aff_campaign_url_2' => '',
	'aff_campaign_url_3' => '',
	'aff_campaign_url_4' => '',
	'aff_campaign_url_5' => '',
	'aff_campaign_payout' => '0',
	'aff_campaign_cloaking' => 0,
	'landing_page_id' => 0,
	'landing_page_url' => '',
	'text_ad_id' => 0,
	'weight' => 0,
	'redirect_url' => '',
	'default_url' => '',
	'default_lp' => null,
	'click_cpc' => $cpc,
	'rule_id' => 0,
	'redirect_id' => 0,
	'auto_monetizer' => null,
	'type' => 'url',
	'monetizer_url' => 'http://prosper202.com'
];

$rule = array_merge($ruleDefaults, is_array($rule) ? $rule : []);

$escape = static fn($value) => $db->real_escape_string((string)($value ?? ''));

$device_id = $clickClass['device_id'];
$mysql = $clickClass['mysql'];

$mysql['click_time'] = time();
$mysql['aff_campaign_id'] = $escape($rule['aff_campaign_id']);
$mysql['click_cpc'] = $escape($cpc);
$mysql['click_payout'] = $escape($rule['aff_campaign_payout']);
$mysql['rule_id'] = $escape($rule['rule_id']);
$mysql['rule_redirect_id'] = $escape($rule['redirect_id']);
$mysql['ppc_account_id'] = $escape($ppc_account);
$mysql['landing_page_id'] = $escape($rule['landing_page_id']);

// The referring page's query: its q is a searched keyword (ClickRequest::keyword()), its url the referer.
$referer_url_parsed = @parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''));
$referer_url_query = $referer_url_parsed['query'] ?? '';
$referer_query = [];
if ($referer_url_query !== '') {
    @parse_str($referer_url_query, $referer_query);
}

$keyword = ClickRequest::keyword($_GET, $referer_query, $keyword_type);

// Raw values: the repositories bind them as parameters, so a value escaped
// here would be stored with its backslashes.
$trackingRepo = \Prosper202\Repository\LookupRepositoryFactory::tracking($db);
$locationRepo = \Prosper202\Repository\LookupRepositoryFactory::location($db);

$keyword_id = $trackingRepo->findOrCreateKeyword($keyword);
$mysql['keyword_id'] = (string) $keyword_id;

$c1 = ClickRequest::text($_GET, 'c1');
$c1 = str_replace('%20',' ',$c1);  
$c1_id = $trackingRepo->findOrCreateC1($c1);
$mysql['c1_id'] = (string) $c1_id;

$c2 = ClickRequest::text($_GET, 'c2');
$c2 = str_replace('%20',' ',$c2);
$c2_id = $trackingRepo->findOrCreateC2($c2);
$mysql['c2_id'] = (string) $c2_id;

$c3 = ClickRequest::text($_GET, 'c3');
$c3 = str_replace('%20',' ',$c3);  
$c3_id = $trackingRepo->findOrCreateC3($c3);
$mysql['c3_id'] = (string) $c3_id;

$c4 = ClickRequest::text($_GET, 'c4');
$c4 = str_replace('%20',' ',$c4);
$c4_id = $trackingRepo->findOrCreateC4($c4);
$mysql['c4_id'] = (string) $c4_id;

$mysql['platform_id'] = $db->real_escape_string((string)($device_id['platform'] ?? ''));
$mysql['browser_id'] = $db->real_escape_string((string)($device_id['browser'] ?? ''));
$mysql['device_id'] = $db->real_escape_string((string)($device_id['device'] ?? ''));
$mysql['text_ad_id'] = $db->real_escape_string((string)($rule['text_ad_id'] ?? 0));
$mysql['isp_id'] = $db->real_escape_string('0');

$mysql['click_in'] = 1;
$mysql['click_out'] = 1; 

$ip_id = $clickClass['ip_id'];
$mysql['ip_id'] = (string) $ip_id;

$countryName = (string) ($GeoData['country'] ?? '');
$countryCode = (string) ($GeoData['country_code'] ?? '');
$country_id = $locationRepo->findOrCreateCountry($countryName, $countryCode);
$mysql['country_id'] = (string) $country_id;

$regionName = (string) ($GeoData['region'] ?? '');
$region_id = $locationRepo->findOrCreateRegion($regionName, $country_id);
$mysql['region_id'] = (string) $region_id;

$cityName = (string) ($GeoData['city'] ?? '');
$city_id = $locationRepo->findOrCreateCity($cityName, $country_id);
$mysql['city_id'] = (string) $city_id;

if ($IspData != null) {
	$isp_id = $locationRepo->findOrCreateIsp((string) $IspData);
	$mysql['isp_id'] = (string) $isp_id;
}


$clickRepo = new \Prosper202\Click\MysqlClickRepository(\Prosper202\Repository\LookupRepositoryFactory::connection($db));

// A re-click (?lpr=) rewrites the visitor's last click rather than recording
// a new one: that click by the address the click path stored
// (p202StoredVisitorIp), within the last 30 days as the pixels' fallback
// looks. With none, the visit is a new click.
$reClick = null;
if (ClickRequest::string($_GET, 'lpr') !== '') {
	$reClick = \Prosper202\Click\LastClickFromAddress::find(
		\Prosper202\Repository\LookupRepositoryFactory::connection($db),
		p202StoredVisitorIp(),
		(int) $user_id,
		time() - 2592000,
		!trackingEnabled()
	);
}
if ($reClick !== null) {
    // The click keeps its keyword, and the c1-c4 the re-click does not bring
    // (an id of 0); recordReClick() stores its first visit's traffic source,
    // cost and filtered and bot flags, not the link's or this visit's. Its id
    // belongs to an earlier click, so it is not noted for the redirect to
    // sign (RecordedClicks).
    $click_id = $reClick['click_id'];
    $keyword_id = $reClick['keyword_id'];
    $mysql['keyword_id'] = (string) $keyword_id;
    foreach (['c1' => $c1, 'c2' => $c2, 'c3' => $c3, 'c4' => $c4] as $rtrKey => $rtrValue) {
        if ($rtrValue === '') {
            $mysql[$rtrKey . '_id'] = '0';
        }
    }
} else {
	try {
		$click_id = $clickRepo->allocateClickId();
	} catch (\Throwable $rtrAllocateError) {
		record_mysql_error($db, 'allocating a rotator click id', $rtrAllocateError->getMessage());
	}
}
$mysql['click_id'] = (string) $click_id;
$mysql['click_alp'] = 0;

// A new click keeps the ad platforms' click ids, its UTM values and the
// traffic source's tracking variables, as a direct link's does (dl.php), so
// [[gclid]] and the UTM tokens fill and the reports group it. A re-click
// keeps its first visit's: recordReClick() writes none of these rows.
$rtrCampaignRows = $reClick === null;
if ($rtrCampaignRows) {
	foreach (ClickRequest::adClickIds($_GET) as $rtrAdClickIdName => $rtrAdClickId) {
		$mysql[$rtrAdClickIdName] = $rtrAdClickId;
	}
	foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'] as $rtrUtmName) {
		$rtrUtm = str_replace('%20', ' ', ClickRequest::text($_GET, $rtrUtmName));
		$mysql[$rtrUtmName . '_id'] = (string) ($rtrUtm !== '' ? $trackingRepo->findOrCreateUtm($rtrUtm, $rtrUtmName) : 0);
	}
	// The variables the click's traffic source defines (Setup › Traffic
	// Sources), read as ClickPathReads reads a tracker's: the account's own
	// traffic source account, its network's live variables.
	$rtrVariables = memcache_mysql_fetch_assoc(
		$db,
		"SELECT (SELECT GROUP_CONCAT(v.ppc_variable_id ORDER BY v.ppc_variable_id)
		           FROM 202_ppc_network_variables AS v
		          WHERE v.ppc_network_id = pn.ppc_network_id AND v.deleted = 0) AS ppc_variable_ids,
		        (SELECT GROUP_CONCAT(v.parameter ORDER BY v.ppc_variable_id)
		           FROM 202_ppc_network_variables AS v
		          WHERE v.ppc_network_id = pn.ppc_network_id AND v.deleted = 0) AS parameters,
		        IFNULL(pn.ppc_network_id, 0) AS own_ppc_network_id
		   FROM 202_ppc_accounts AS ppc
		   LEFT JOIN 202_ppc_networks AS pn ON pn.ppc_network_id = ppc.ppc_network_id AND pn.user_id = ppc.user_id
		  WHERE ppc.ppc_account_id = '" . $mysql['ppc_account_id'] . "'
		    AND ppc.user_id = '" . $db->real_escape_string((string) $user_id) . "'"
	);
	$rtrVariableIds = [];
            $rtrVariablePairs = \Prosper202\Click\TrackerVariables::pairs(
                is_array($rtrVariables) ? $rtrVariables : []
            );
            // Said in the log when the click's traffic source account names another
            // user's source and the click came with a value of its variables.
            \Prosper202\Repository\LookupRepositoryFactory::noteUnrecordedVariables(
                $db,
                (int) $user_id,
                (int) $mysql['ppc_account_id'],
                (int) ($rtrVariables['own_ppc_network_id'] ?? 0) > 0,
                $_GET
            );
	foreach ($rtrVariablePairs as [$rtrParameter, $rtrVariableId]) {
		$rtrValue = str_replace('%20', ' ', ClickRequest::text($_GET, $rtrParameter));
		if ($rtrValue !== '') {
			$rtrVariableIds[] = $trackingRepo->findOrCreateVariable($rtrValue, $rtrVariableId);
		}
	}
	$mysql['variable_set_id'] = (string) ($rtrVariableIds === []
		? 0
		: $trackingRepo->findOrCreateVariableSet(implode(',', $rtrVariableIds)));
}

$mysql['rotator_id'] = $db->real_escape_string((string)$rotator_id); 
$mysql['user_id'] = $db->real_escape_string((string)$user_id);
// A publisher link credits a publisher the account granted; any other id is
// ignored. A re-click keeps its first visit's credit.
$rtrPublisher = $reClick === null ? p202ClickPublisher($db, (int) $user_id, $_GET) : null;
$mysql['publisher_user_id'] = (string) ($rtrPublisher['user_id'] ?? 0);
$mysql['publisher_tracker_id_public'] = $rtrPublisher === null
	? '0'
	: (string) (\Prosper202\Click\PublicId::parse($_GET['t202id'] ?? '') ?? 0);

//lets determine if cloaking is on
$cloaking_on = false;
$mysql['click_id_public'] = '';
if ($rule['aff_campaign_cloaking'] == 1) {
	$cloaking_on = true;
	$mysql['click_cloaking'] = 1;
	//if cloaking is on, add in a click_id_public, because we will be forwarding them to a cloaked /cl/xxxx link.
	// A re-click keeps the one its cl.php and pci.php links were handed out with.
	$click_id_public = $reClick !== null && $reClick['click_id_public'] !== '' && $reClick['click_id_public'] !== '0'
		? $reClick['click_id_public']
		: random_int(1,9) . $click_id . random_int(1,9);
	$mysql['click_id_public'] = $click_id_public;
} else { 
	$mysql['click_cloaking'] = 0; 
}

//now lets get variables for clicks site
//so this is going to check the REFERER URL, for a ?url=, which is the ACUTAL URL, instead of the google content, pagead2.google.... 
if (is_string($referer_query['url'] ?? null) && $referer_query['url'] !== '') {
    $click_referer_site_url_id = $locationRepo->findOrCreateClickSiteUrl($referer_query['url']);
} else {
    $click_referer_site_url_id = $locationRepo->findOrCreateClickSiteUrl((string) ($_SERVER['HTTP_REFERER'] ?? ''));
}

$mysql['click_referer_site_url_id'] = (string) $click_referer_site_url_id;

$outbound_site_url = \Prosper202\Click\TrackingBaseUrl::requestUrl($_SERVER);
$click_outbound_site_url_id = $locationRepo->findOrCreateClickSiteUrl($outbound_site_url);
$mysql['click_outbound_site_url_id'] = (string) $click_outbound_site_url_id;

if ($cloaking_on == true) {
	// The request's own scheme, host and port, and the install directory.
	$cloaking_site_url = \Prosper202\Click\TrackingBaseUrl::forRequest($_SERVER) . 'tracking202/redirect/cl.php?pci=' . $click_id_public;
	// Where pci.php sends a cloaked click, as dl.php stores it: without it a
	// cloaked click's pci.php link led nowhere.
	$mysql['click_cloaking_site_url_id'] = (string) $locationRepo->findOrCreateClickSiteUrl($cloaking_site_url);
}
// Landing Page Optimizer: the t202ctx token is minted ONLY when the
// destination comes from the type='lp' branch below (p202-edge-sync §3.3) —
// never for campaign/url/auto_monetizer targets (offer URLs must not carry it).
$t202ctx_lp_destination = false;
// Whether the visitor goes to the operator's own landing page (a rule or the
// rotator's default pointing at one) rather than an offer: only then do the
// customer id and the consent flag ride along (see getPrePopVars()).
$rtrToOwnLandingPage = false;
if ($rule['aff_campaign_id'] != null) {
	//rotate the urls
	$redirect_site_url = rotateTrackerUrl($db, $rule);
} else {
	if ($rule['type'] == 'url') {
		$redirect_site_url = $rule['redirect_url'];
	} else if($rule['type'] == 'campaign') {
		$redirect_site_url = $rule['aff_campaign_url'];
	} else if ($rule['type'] == 'lp') {
		$redirect_site_url = $rule['landing_page_url'];
		$t202ctx_lp_destination = true;
		$rtrToOwnLandingPage = true;
	} else if ($rule['type'] == 'auto_monetizer') {
		$redirect_site_url = "http://prosper202.com";
	} else if ($rule['default_url'] != null) {
		$redirect_site_url = $rule['default_url'];
	} else if ($rule['default_lp'] != null) {
		$redirect_site_url = $rule['landing_page_url'];
		$rtrToOwnLandingPage = true;
	}
}

// Identity signals (plan §6.2): the p202vid cookie, the p202lpid a
// landing page sends, a signed customer id, linked once the click's rows
// are committed. A rule that points at a bare URL has no campaign and
// leaves capture on. dl.php and record_adv.php decide by the tracker's row
// (RequestSignals::trackerRowAllows()), where a campaign of another account
// reads as none; here the campaign id has already been through an
// account-tied join (a rule's redirect to another account's campaign is
// skipped as unusable, a default campaign of another account reads as no
// default), so it is always the account's own. The setting is still read for
// this account only, and a row this read cannot find captures nothing.
$rtrCampaignAllows = true;
if ((int) $rule['aff_campaign_id'] > 0) {
	$rtrCampaignRow = memcache_mysql_fetch_assoc(
		$db,
		"SELECT identity_signals FROM 202_aff_campaigns WHERE aff_campaign_id='" . $mysql['aff_campaign_id']
			. "' AND user_id='" . $db->real_escape_string((string) $user_id) . "'"
	);
	$rtrCampaignAllows = is_array($rtrCampaignRow)
		&& \Prosper202\Identity\RequestSignals::campaignAllows($rtrCampaignRow['identity_signals'] ?? '0');
}
$rtrIdentity = p202ClickIdentity($_GET, $rtrCampaignAllows);

// Inside the transaction: the placeholders are read back from the rows just
// written. The credit is written after them, so its public id is handed in.
// A plain closure: it hands the resolved URL out.
$rtrPublisherPublicId = $rtrPublisher !== null ? (string) $rtrPublisher['public_id'] : null;
$rtrResolveRedirect = function () use ($db, &$redirect_site_url, $click_id, $user_id, $locationRepo, $rtrPublisherPublicId): int {
	$redirect_site_url = replaceTrackerPlaceholders($db, $redirect_site_url, $click_id, (int) $user_id, $rtrPublisherPublicId);
	return $locationRepo->findOrCreateClickSiteUrl((string) $redirect_site_url);
};
// Built outside the try: a record the builder refuses is a bug, not a
// database failure, and the uncaught handler logs it as one.
$rtrClick = \Prosper202\Click\ClickRecordBuilder::forRedirector($mysql, (int) $click_id, $rtrIdentity, $rtrCampaignRows);
try {
    // The site URL lookup caches the ids of the rows it inserts: held until
    // the transaction commits, and dropped with a rollback.
    $rtrRedirectAsBuilt = $redirect_site_url;
    rtr_record_visit(
        static fn () => p202WithHeldCacheWrites(static fn () => $reClick !== null
            ? $clickRepo->recordReClick($rtrClick, $rtrResolveRedirect)
            : $clickRepo->recordClick($rtrClick, $rtrResolveRedirect)),
        $reClick !== null,
        static function () use (&$redirect_site_url, $rtrRedirectAsBuilt): void {
            $redirect_site_url = $rtrRedirectAsBuilt;
        }
    );
} catch (\Prosper202\Click\ReClickedClickIsGone $rtrGone) {
    // The visitor goes on: asked again, the click is not found and the visit
    // is a new click (CLAUDE.md #1).
    rtr_ask_again($rtrGone, $_SERVER);
} catch (\Throwable $rtrWriteError) {
    record_mysql_error($db, 'recording rotator click ' . $mysql['click_id'], $rtrWriteError->getMessage());
}

	if ($rule['aff_campaign_id'] != null) {
		//set the cookie
		setClickIdCookie($mysql['click_id'],$rule['aff_campaign_id']);
	}
	$rtrIdentity->sendCookie($_SERVER);

	//set dirty hour
	$de = new DataEngine();
	$data = $de->setDirtyHour($mysql['click_id']);

	$urlvars = getPrePopVars($_GET, $rtrToOwnLandingPage);
	// The ChatGPT Ads click id, to the user's own page whose pixel reads it.
	if ($rtrToOwnLandingPage) {
		$urlvars .= \Prosper202\Click\OpenAiPixelScript::opprefForLandingPage(
			new \Prosper202\Database\Connection($db),
			(int) $user_id,
			(int) ($rule['landing_page_id'] ?: ($rule['default_lp'] ?? 0)),
			$_GET
		);
	}

	// Landing Page Optimizer: on rotator→LP destinations only, append the
	// signed per-click context token (t202ctx, p202-edge-sync §3.2/§3.3) so
	// the paired edge can resolve traffic-source segments at assign time.
	// Gated on an active Landing Page Optimizer pairing whose derived key is already cached
	// in the lpo_bridge_config pref — installs paired before ctx_token
	// support skip minting until 202-cronjobs/bridge_config.php backfills
    // the key. A new click's payload claims are already in scope: zero extra
    // queries beyond the memcached pref row; a re-click's are read back from
    // the click. Failure-open: ANY problem in this block
	// (missing Landing Page Optimizer columns pre-upgrade, bad JSON, mint error) leaves the
	// redirect exactly as it was.
	$t202ctx_token = '';
	if ($t202ctx_lp_destination) {
		try {
			$t202ctx_pref = false;
			$t202ctx_sql = "SELECT lpo_status, lpo_bridge_config, lpo_ctx_kw FROM 202_users_pref WHERE user_id='".$mysql['user_id']."'";
			// key mirrored by lpo_ctx_pref_cache_bust() (202-account/
			// api-integrations.php) — keep the SELECT text in sync
			$t202ctx_cache_key = md5($t202ctx_sql . systemHash());
			if (!empty($GLOBALS['memcacheWorking'])) {
				$t202ctx_cached = $GLOBALS['memcache']->get($t202ctx_cache_key);
				if ($t202ctx_cached !== false) {
					$t202ctx_pref = unserialize((string)$t202ctx_cached, ['allowed_classes' => false]);
				}
			}
			if ($t202ctx_pref === false) {
                // Logged by _mysqli_query(): the token is optional, so a failed
                // read (a pre-upgrade schema without the Landing Page
                // Optimizer columns) leaves the redirect as it was.
                $t202ctx_result = _mysqli_query($db, $t202ctx_sql);
				if ($t202ctx_result instanceof mysqli_result) {
					$t202ctx_pref = $t202ctx_result->fetch_assoc();
					if (!empty($GLOBALS['memcacheWorking']) && is_array($t202ctx_pref)) {
						setCache($t202ctx_cache_key, serialize($t202ctx_pref), 60 * 3);
					}
				}
			}
			if (is_array($t202ctx_pref) && ($t202ctx_pref['lpo_status'] ?? '') === 'active') {
				$t202ctx_state = json_decode((string)($t202ctx_pref['lpo_bridge_config'] ?? ''), true);
				$t202ctx_key_hex = is_array($t202ctx_state) ? (string)($t202ctx_state['ctx_key'] ?? '') : '';
				if (preg_match('/^[0-9a-f]{64}$/', $t202ctx_key_hex) === 1) {
                    $t202ctx_click = [
                        'acc' => (int) $ppc_account, 'kw' => $keyword,
                        'c1' => $c1, 'c2' => $c2, 'c3' => $c3, 'c4' => $c4,
                    ];
                    if ($reClick !== null) {
                        // The claims are the click's as stored: its first
                        // visit's traffic source, its keyword, and the c1-c4
                        // the re-click did not bring.
                        $t202ctx_conn = \Prosper202\Repository\LookupRepositoryFactory::connection($db);
                        $t202ctx_read = $t202ctx_conn->prepareWrite(
                            'SELECT c.ppc_account_id, kw.keyword, t1.c1, t2.c2, t3.c3, t4.c4 FROM '
                                . \Prosper202\Click\LatestVisit::of('?') . ' AS c'
                                . ' LEFT JOIN 202_clicks_advance AS a ON a.click_id = c.click_id'
                                . ' LEFT JOIN 202_keywords AS kw ON kw.keyword_id = a.keyword_id'
                                . ' LEFT JOIN 202_clicks_tracking AS t ON t.click_id = c.click_id'
                                . ' LEFT JOIN 202_tracking_c1 AS t1 ON t1.c1_id = t.c1_id'
                                . ' LEFT JOIN 202_tracking_c2 AS t2 ON t2.c2_id = t.c2_id'
                                . ' LEFT JOIN 202_tracking_c3 AS t3 ON t3.c3_id = t.c3_id'
                                . ' LEFT JOIN 202_tracking_c4 AS t4 ON t4.c4_id = t.c4_id'
                                . ' WHERE c.user_id = ?'
                        );
                        $t202ctx_conn->bind($t202ctx_read, 'ii', [(int) $click_id, (int) $user_id]);
                        $t202ctx_row = $t202ctx_conn->fetchOne($t202ctx_read);
                        if ($t202ctx_row === null) {
                            throw new \RuntimeException('Re-clicked click ' . (int) $click_id . ' has no row');
                        }
                        $t202ctx_click = ['acc' => (int) $t202ctx_row['ppc_account_id']];
                        $t202ctx_columns = ['kw' => 'keyword', 'c1' => 'c1', 'c2' => 'c2', 'c3' => 'c3', 'c4' => 'c4'];
                        foreach ($t202ctx_columns as $t202ctx_ck => $t202ctx_col) {
                            $t202ctx_click[$t202ctx_ck] = (string) ($t202ctx_row[$t202ctx_col] ?? '');
                        }
                    }
					$t202ctx_claims = ['v' => 1, 't' => time(), 'sid' => (string)$mysql['click_id']];
                    if ($t202ctx_click['acc'] > 0) {
                        $t202ctx_claims['acc'] = $t202ctx_click['acc'];
                    }
					if ((int)$rule['aff_campaign_id'] > 0) {
						$t202ctx_claims['cmp'] = (int)$rule['aff_campaign_id'];
					}
					$t202ctx_lp_id = (int)($rule['landing_page_id'] ?: ($rule['default_lp'] ?? 0));
					if ($t202ctx_lp_id > 0) {
						$t202ctx_claims['lp'] = $t202ctx_lp_id;
					}
                    if ((string)($t202ctx_pref['lpo_ctx_kw'] ?? '1') !== '0' && $t202ctx_click['kw'] !== '') {
                        $t202ctx_claims['kw'] = $t202ctx_click['kw'];
                    }
                    foreach (['c1', 'c2', 'c3', 'c4'] as $t202ctx_ck) {
                        if ($t202ctx_click[$t202ctx_ck] !== '') {
                            $t202ctx_claims[$t202ctx_ck] = $t202ctx_click[$t202ctx_ck];
                        }
                    }
					if ((string)$countryCode !== '') {
						$t202ctx_claims['cc'] = (string)$countryCode;
					}
					$t202ctx_token = \Prosper202\Lpo\CtxToken::mint($t202ctx_claims, (string)hex2bin($t202ctx_key_hex));
				}
			}
		} catch (\Throwable $t202ctx_error) {
			// A mint failure must never break the redirect.
			$t202ctx_token = '';
		}
	}

	//now we've recorded, now lets redirect them
	if ($cloaking_on == true) {
		//if cloaked, redirect them to the cloaked site.
		// cl.php forwards only pci + 202vars to the landing page, so the token
		// must ride INSIDE the packed vars — appended to the cl.php URL itself
		// it would never reach the final destination (review finding).
		if ($t202ctx_token !== '') {
			$urlvars .= 't202ctx=' . $t202ctx_token . '&';
		}
		$t202ctx_final_url = setPrePopVars($urlvars,$cloaking_site_url,true);
	} else {
		$t202ctx_final_url = setPrePopVars($urlvars,$redirect_site_url,false);
		if ($t202ctx_token !== '') {
			// fragment-safe append: the token must join the query string BEFORE
			// any #fragment, or it stays client-side and never reaches the LP
			// server/loader (review finding).
			$t202ctx_final_url = \Prosper202\Lpo\CtxToken::appendToUrl((string)$t202ctx_final_url, $t202ctx_token);
		}
	}
	return $t202ctx_final_url;

}

/**
 * The visit's write, and a re-click's again when it loses a deadlock, up to
 * four tries in all, as two re-clicks of different clicks can on a
 * partitioned 202_clicks: each locks its click
 * (MysqlConversionLedger::clickTransaction()), which holds a gap in the current
 * week's partition, and then inserts its row into the other's gap. The
 * server rolls the loser back whole and $write's held cache writes are
 * dropped with it, so nothing of a lost try stands; $reset puts back the
 * redirect URL the try may have filled in, and $pause waits a jittered while
 * that grows with each try, so two that deadlocked do not meet again at
 * once. Measured with eight concurrent re-clickers of older clicks on 158
 * partitions (MariaDB 10.11): one immediate retry lost 19 and 24 visits of
 * 1,200 to another deadlock, four tries 3 and 2. The last failure is the
 * caller's.
 *
 * @param (callable(int): void)|null $pause given the try that failed; null sleeps 5 to 30 ms times it
 */
function rtr_record_visit(callable $write, bool $reClick, callable $reset, ?callable $pause = null): void
{
    for ($try = 1;; $try++) {
        try {
            $write();

            return;
        } catch (\Throwable $e) {
            if (
                !$reClick
                || $try >= 4
                || !\Prosper202\Database\Connection::isMysqlError($e, 1213, 'Deadlock found')
            ) {
                throw $e;
            }
            $reset();
            if ($pause === null) {
                usleep(random_int(5_000, 30_000) * $try);
            } else {
                $pause($try);
            }
        }
    }
}

/**
 * A re-click whose click automatic deletion removed between finding it and
 * locking it wrote nothing (ReClickedClickIsGone): the visitor is sent to
 * this same request, which finds no click to re-click and records a new
 * one, as a re-click that finds none does. Logged; nothing was recorded for
 * this request.
 *
 * @param array<string, mixed> $server
 * @param (callable(string): never)|null $send the 307 and the exit; a stand-in in tests
 */
function rtr_ask_again(\Prosper202\Click\ReClickedClickIsGone $gone, array $server, ?callable $send = null): void
{
    error_log('Prosper202 rtr.php: ' . $gone->getMessage() . '; the visit is asked again as a new click');
    // The script's own path, never a client's `//host` in REQUEST_URI.
    $path = '/' . ltrim((string) ($server['SCRIPT_NAME'] ?? '/tracking202/redirect/rtr.php'), '/');
    $query = is_string($server['QUERY_STRING'] ?? null) ? $server['QUERY_STRING'] : '';
    $location = $path . ($query === '' ? '' : '?' . $query);
    if ($send !== null) {
        $send($location);
        return;
    }
    p202NoStore();
    header('Location: ' . $location, true, 307);
    exit;
}
