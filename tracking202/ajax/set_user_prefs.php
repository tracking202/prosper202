<?php
declare(strict_types=1);
include_once(substr(__DIR__, 0,-17) . '/202-config/connect.php');
require_once(substr(__DIR__, 0,-17) . '/202-config/functions-report-prefs.php');

AUTH::require_user();

// This writes which report every page opens with. Like its siblings
// (charts.php, clear_subids.php), it takes the session token or nothing:
// without it, any page the user visits could post here and rewrite the
// filters their reports are drawn under. The classic calendar's form
// carries the token (display_calendar()).
if (!AUTH::check_csrf_token()) {
	http_response_code(403);
	die('Invalid token');
}

//set the timezone for the user, for entering their dates.
AUTH::set_timezone($_SESSION['user_timezone']);

// Initialize error array
$error = [];
$clean = [];
$prefs = [];

if ($_SERVER['REQUEST_METHOD'] == 'POST') { 
    
	//start - update user user_preferences
		$prefs['user_pref_adv'] = isset($_POST['user_pref_adv']) ? (string)$_POST['user_pref_adv'] : '';
		$prefs['user_pref_ppc_network_id'] = isset($_POST['ppc_network_id']) ? (string)$_POST['ppc_network_id'] : '';
		$prefs['user_pref_ppc_account_id'] = isset($_POST['ppc_account_id']) ? (string)$_POST['ppc_account_id'] : '';  
		$prefs['user_pref_aff_network_id'] = isset($_POST['aff_network_id']) ? (string)$_POST['aff_network_id'] : '';  
		$prefs['user_pref_aff_campaign_id'] = isset($_POST['aff_campaign_id']) ? (string)$_POST['aff_campaign_id'] : '';     
		$prefs['user_pref_text_ad_id'] = isset($_POST['text_ad_id']) ? (string)$_POST['text_ad_id'] : '';  
		$prefs['user_pref_method_of_promotion'] = isset($_POST['method_of_promotion']) ? (string)$_POST['method_of_promotion'] : '';  
		$prefs['user_pref_landing_page_id'] = isset($_POST['landing_page_id']) ? (string)$_POST['landing_page_id'] : '';  
		$prefs['user_pref_country_id'] = isset($_POST['country_id']) ? (string)$_POST['country_id'] : '';
		$prefs['user_pref_region_id'] = isset($_POST['region_id']) ? (string)$_POST['region_id'] : '';
		$prefs['user_pref_isp_id'] = isset($_POST['isp_id']) ? (string)$_POST['isp_id'] : '';    
		$prefs['user_pref_ip'] = isset($_POST['ip']) ? (string)$_POST['ip'] : '';
		// One whole address, as every report reads the filter (TextFilterSql)
		// and as the v2 pages' readers refuse anything else.
		$postedIp = trim(isset($_POST['ip']) ? (string)$_POST['ip'] : '');
		if ($postedIp !== '' && filter_var($postedIp, FILTER_VALIDATE_IP) === false) {
			$error['ip'] = '<div class="error">That is not an IP address. Give one whole address, IPv4 or IPv6.</div>';
		}  
		$prefs['user_pref_ref'] = isset($_POST['referer']) ? (string)$_POST['referer'] : '';  
		$prefs['user_pref_keyword'] = isset($_POST['keyword']) ? (string)$_POST['keyword'] : '';  
		$prefs['user_pref_limit'] = isset($_POST['user_pref_limit']) ? (string)$_POST['user_pref_limit'] : '';
		$prefs['user_pref_breakdown'] = isset($_POST['user_pref_breakdown']) ? (string)$_POST['user_pref_breakdown'] : '';
		$prefs['user_cpc_or_cpv'] = isset($_POST['user_cpc_or_cpv']) ? (string)$_POST['user_cpc_or_cpv'] : '';
		$prefs['user_pref_show'] = isset($_POST['user_pref_show']) ? (string)$_POST['user_pref_show'] : '';
		$prefs['user_pref_device_id'] = isset($_POST['device_id']) ? (string)$_POST['device_id'] : '';
		$prefs['user_pref_browser_id'] = isset($_POST['browser_id']) ? (string)$_POST['browser_id'] : '';
		$prefs['user_pref_platform_id'] = isset($_POST['platform_id']) ? (string)$_POST['platform_id'] : '';  
		if(isset($_POST['details']) && is_array($_POST['details'])) {
			foreach($_POST['details'] AS $key=>$value) {
				if (!is_string($value)) {
					throw new \TypeError('details holds something other than text');
				}
				$prefs['user_pref_group_'.($key+1)] = $value;
			}
		}
}

//predefined timelimit set, set the options
if (isset($_POST['user_pref_time_predefined']) && $_POST['user_pref_time_predefined'] != '') {
	switch($_POST['user_pref_time_predefined']) {
		case 'today':
		case 'yesterday':
		case 'last7':
        	case 'last14':
		case 'last30':
		case 'thismonth':
		case 'lastmonth':
        	case 'thisyear':
		case 'lastyear':
		case 'alltime':
		$clean['user_pref_time_predefined'] = $_POST['user_pref_time_predefined'];
		break;               
    }
    
	if (!isset($clean['user_pref_time_predefined'])) { $error['user_pref_time_predefined'] = '<div class="error">You choose an incorrect time user_preference</div>'; }
    
} else { 
	
	// Either shape a report submits: the classic calendar's mm/dd/yyyy (or
	// the mm/dd/yy its preset buttons wrote) and the ISO YYYY-MM-DD of the v2
	// pages' <input type="date">. One parser, shared with those pages
	// (tests/Report/ReportFilterInputTest pins both shapes), so the two cannot
	// disagree about what a date is. An empty field is left unset, as before;
	// one that is not a date is refused rather than guessed at.
	$dateError = '<div class="error">That is not a date. Use mm/dd/yyyy or yyyy-mm-dd.</div>';
	$fromRaw = trim((string) ($_POST['from'] ?? ''));
	if ($fromRaw !== '') {
		$fromDate = \Tracking202\Report\ReportFilterInput::parseDate($fromRaw);
		if ($fromDate === null) {
			$error['date'] = $dateError;
		} else {
			$clean['user_pref_time_from'] = mktime(0, 0, 0, $fromDate[1], $fromDate[2], $fromDate[0]);
		}
	}

	$toRaw = trim((string) ($_POST['to'] ?? ''));
	if ($toRaw !== '') {
		$toDate = \Tracking202\Report\ReportFilterInput::parseDate($toRaw);
		if ($toDate === null) {
			$error['date'] = $dateError;
		} else {
			$clean['user_pref_time_to'] = mktime(23, 59, 59, $toDate[1], $toDate[2], $toDate[0]);
		}
	}
}

echo ($error['date'] ?? '') . ($error['user_pref_time_predefined'] ?? '') .  ($error['user_pref_limit'] ?? '') . ($error['user_pref_show'] ?? '') . ($error['ip'] ?? '');    


if (empty($error) && $_SERVER['REQUEST_METHOD'] == 'POST') {
    
	$noSource = !isset($_POST['ppc_network_id']) || $_POST['ppc_network_id'] == '';
	(new \Prosper202\Database\PageQueries($db))->write(
		'UPDATE 202_users_pref
		SET user_pref_adv = ?,
			user_pref_ppc_network_id = ?,
			user_pref_ppc_account_id = ?,
			user_pref_aff_network_id = ?,
			user_pref_aff_campaign_id = ?,
			user_pref_text_ad_id = ?,
			user_pref_method_of_promotion = ?,
			user_pref_landing_page_id = ?,
			user_pref_country_id = ?,
			user_pref_region_id = ?,
			user_pref_isp_id = ?,
			user_pref_ip = ?,
			user_pref_referer = ?,
			user_pref_keyword = ?,
			user_pref_limit = ?,
			user_pref_show = ?,
			user_pref_breakdown = ?,
			user_cpc_or_cpv = ?,
			user_pref_time_predefined = ?,
			user_pref_time_from = ?,
			user_pref_time_to = ?,
			user_pref_group_1 = ?,
			user_pref_group_2 = ?,
			user_pref_group_3 = ?,
			user_pref_group_4 = ?,
			user_pref_device_id = ?,
			user_pref_browser_id = ?,
			user_pref_platform_id = ?
		WHERE user_id = ?',
		str_repeat('s', 28) . 'i',
		[
			$prefs['user_pref_adv'],
			$noSource ? null : $prefs['user_pref_ppc_network_id'],
			$prefs['user_pref_ppc_account_id'],
			$prefs['user_pref_aff_network_id'],
			$prefs['user_pref_aff_campaign_id'],
			$prefs['user_pref_text_ad_id'],
			$prefs['user_pref_method_of_promotion'],
			$prefs['user_pref_landing_page_id'],
			$prefs['user_pref_country_id'],
			$prefs['user_pref_region_id'],
			$prefs['user_pref_isp_id'],
			$prefs['user_pref_ip'],
			$prefs['user_pref_ref'],
			$prefs['user_pref_keyword'],
			$prefs['user_pref_limit'],
			$prefs['user_pref_show'],
			$prefs['user_pref_breakdown'],
			$prefs['user_cpc_or_cpv'],
			(string) ($clean['user_pref_time_predefined'] ?? ''),
			(string) ($clean['user_pref_time_from'] ?? ''),
			(string) ($clean['user_pref_time_to'] ?? ''),
			$prefs['user_pref_group_1'] ?? '',
			$prefs['user_pref_group_2'] ?? '',
			$prefs['user_pref_group_3'] ?? '',
			$prefs['user_pref_group_4'] ?? '',
			$prefs['user_pref_device_id'],
			$prefs['user_pref_browser_id'],
			$prefs['user_pref_platform_id'],
			(int) $_SESSION['user_id'],
		]
	);
}
