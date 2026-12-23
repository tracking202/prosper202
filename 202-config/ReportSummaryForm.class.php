<?php

declare(strict_types=1);
/**
 * ReportSummaryForm contains methods to work with the report summaries.
 *  
 * @author Ben Rotz
 * @since 2008-11-04 11:43 MST
 */

// Include dependencies.
@set_time_limit(0);
require_once __DIR__ . "/ReportBasicForm.class.php";

class ReportSummaryForm extends ReportBasicForm
{

	// +-----------------------------------------------------------------------+
	// | CONSTANTS                                                             |
	// +-----------------------------------------------------------------------+
	const DEBUG = 'MO_DEBUG';

	private static $DISPLAY_LEVEL_ARRAY = [ReportBasicForm::DISPLAY_LEVEL_TITLE, ReportBasicForm::DISPLAY_LEVEL_CLICK_COUNT, ReportBasicForm::DISPLAY_LEVEL_LEAD_COUNT, ReportBasicForm::DISPLAY_LEVEL_SU, ReportBasicForm::DISPLAY_LEVEL_PAYOUT, ReportBasicForm::DISPLAY_LEVEL_EPC, ReportBasicForm::DISPLAY_LEVEL_CPC, ReportBasicForm::DISPLAY_LEVEL_INCOME, ReportBasicForm::DISPLAY_LEVEL_COST, ReportBasicForm::DISPLAY_LEVEL_NET, ReportBasicForm::DISPLAY_LEVEL_ROI];
	private static $DETAIL_LEVEL_ARRAY = [ReportBasicForm::DETAIL_LEVEL_PPC_NETWORK, ReportBasicForm::DETAIL_LEVEL_PPC_ACCOUNT, ReportBasicForm::DETAIL_LEVEL_AFFILIATE_NETWORK, ReportBasicForm::DETAIL_LEVEL_CAMPAIGN, ReportBasicForm::DETAIL_LEVEL_LANDING_PAGE, ReportBasicForm::DETAIL_LEVEL_KEYWORD, ReportBasicForm::DETAIL_LEVEL_TEXT_AD, ReportBasicForm::DETAIL_LEVEL_REFERER, ReportBasicForm::DETAIL_LEVEL_COUNTRY, ReportBasicForm::DETAIL_LEVEL_REGION, ReportBasicForm::DETAIL_LEVEL_CITY, ReportBasicForm::DETAIL_LEVEL_ISP, ReportBasicForm::DETAIL_LEVEL_DEVICE_NAME, ReportBasicForm::DETAIL_LEVEL_DEVICE_TYPE, ReportBasicForm::DETAIL_LEVEL_BROWSER, ReportBasicForm::DETAIL_LEVEL_PLATFORM, ReportBasicForm::DETAIL_LEVEL_IP, ReportBasicForm::DETAIL_LEVEL_UTM_CAMPAIGN, ReportBasicForm::DETAIL_LEVEL_UTM_CONTENT, ReportBasicForm::DETAIL_LEVEL_UTM_MEDIUM, ReportBasicForm::DETAIL_LEVEL_UTM_SOURCE, ReportBasicForm::DETAIL_LEVEL_UTM_TERM, ReportBasicForm::DETAIL_LEVEL_C1, ReportBasicForm::DETAIL_LEVEL_C2, ReportBasicForm::DETAIL_LEVEL_C3, ReportBasicForm::DETAIL_LEVEL_C4,/*ReportBasicForm::DETAIL_LEVEL_CUSTOM_VAR_PARAMETER,ReportBasicForm::DETAIL_LEVEL_CUSTOM_VAR_VALUE*/ ReportBasicForm::DETAIL_LEVEL_ROTATOR, ReportBasicForm::DETAIL_LEVEL_ROTATOR_RULE, ReportBasicForm::DETAIL_LEVEL_ROTATOR_RULE_REDIRECT, ReportBasicForm::DETAIL_LEVEL_TRANSACTIONS, ReportBasicForm::DETAIL_LEVEL_GOAL_SOURCE, ReportBasicForm::DETAIL_LEVEL_MATCH_METHOD, ReportBasicForm::DETAIL_LEVEL_PUBLISHERS];
	private static $SORT_LEVEL_ARRAY = [ReportBasicForm::SORT_NAME, ReportBasicForm::SORT_CLICK, ReportBasicForm::SORT_LEAD, ReportBasicForm::SORT_SU, ReportBasicForm::SORT_PAYOUT, ReportBasicForm::SORT_EPC, ReportBasicForm::SORT_CPC, ReportBasicForm::SORT_INCOME, ReportBasicForm::SORT_COST, ReportBasicForm::SORT_NET, ReportBasicForm::SORT_ROI];

	// +-----------------------------------------------------------------------+
	// | PRIVATE VARIABLES                                                     |
	// +-----------------------------------------------------------------------+

	/* These are used to store the report data */
	protected $report_data;
	/**
	 * Used to throw tabindexes on elements
	 * @var array<int, int>
	 */
	private $tabIndexArray = [];
	protected $start_time;
	protected $end_time;
    /** The spend ledger's part in the last query built (getQuery()), null for none. */
    private ?\Prosper202\DataEngine\LedgerClicks $spendLedger = null;

	// Missing properties used throughout the class
	protected $currency = 'USD';
	protected $total_income = 0;
	protected $total_cost = 0;
	protected $total_clicks = 0;
	protected $total_click_out = 0;
	protected $total_leads = 0;
	protected $country_id;
	protected $country_name;
	protected $region_id;
	protected $region_name;
	protected $city_id;
	protected $city_name;
	protected $isp_id;
	protected $isp_name;
	protected $device_id;
	protected $device_name;
	protected $type_name;
	protected $type_id;
	protected $browser_id;
	protected $browser_name;
	protected $platform_id;
	protected $platform_name;
	protected $custom_variable_name;
	protected $custom_variable_value;
	protected $rotator_id;
	protected $rotator_name;
	protected $rule_id;
	protected $rule_name;
	protected $rule_redirect_id;
	protected $rule_redirect_name;
	protected $publisher_id;

	// +-----------------------------------------------------------------------+
	// | PUBLIC METHODS                                                        |
	// +-----------------------------------------------------------------------+

	/**
	 * Returns the start time used for report filtering
	 * @return int
	 */
	#[\Override]
    function getStartTime()
	{
		if (is_null($this->start_time)) {
			$this->start_time = strtotime($this->getStartDate() . " " . $this->getStartHour() . ":" . $this->getStartMinute() . ":00");
		}
		return $this->start_time;
	}

	/**
	 * Returns the end time used for report filtering
	 * @return int
	 */
	#[\Override]
    function getEndTime()
	{
		if (is_null($this->end_time)) {
			$this->end_time = strtotime($this->getEndDate() . " " . $this->getEndHour() . ":" . $this->getEndMinute() . ":59");
		}
		return $this->end_time;
	}

	/**
	 * Returns the start hour for report filtering
	 * @return string
	 */
	function getStartHour()
	{
		return $this->start_time ? date('H', $this->start_time) : '00';
	}

	/**
	 * Returns the start minute for report filtering
	 * @return string
	 */
	function getStartMinute()
	{
		return $this->start_time ? date('i', $this->start_time) : '00';
	}

	/**
	 * Returns the end hour for report filtering
	 * @return string
	 */
	function getEndHour()
	{
		return $this->end_time ? date('H', $this->end_time) : '23';
	}

	/**
	 * Returns the end minute for report filtering
	 * @return string
	 */
	function getEndMinute()
	{
		return $this->end_time ? date('i', $this->end_time) : '59';
	}

	/**
	 * Returns advertiser revenue
	 * @return float
	 */
	function getAdvertiserRevenue()
	{
		return $this->total_income;
	}

	/**
	 * Returns publisher revenue
	 * @return float
	 */
	function getPublisherRevenue()
	{
		return $this->total_cost;
	}

	/**
	 * Returns publisher action count
	 * @return int
	 */
	function getPublisherActionCount()
	{
		return $this->total_leads;
	}

	/**
	 * Magic setter method for dynamic properties
	 * @param string $name
	 * @param mixed $value
	 */
	function __set($name, $value)
	{
		$this->$name = $value;
	}

	/**
	 * Returns the DISPLAY_LEVEL_ARRAY
	 * @return array
	 */
	#[\Override]
    function getDisplayArray()
	{
		$tmp_array = [];
		foreach ($this->getDisplay() as $display_item_key) {
			$tmp_array[] = $display_item_key;
		}
		foreach (self::$DISPLAY_LEVEL_ARRAY as $additional_item) {
			if (!in_array($additional_item, $tmp_array)) {
				$tmp_array[] = $additional_item;
			}
		}
		return $tmp_array;
	}

	/**
	 * Returns the DETAIL_LEVEL_ARRAY
	 * @return array
	 */
	#[\Override]
    static function getDetailArray()
	{
		return self::$DETAIL_LEVEL_ARRAY;
	}

	/**
	 * Returns the SORT_LEVEL_ARRAY
	 * @return array
	 */
	#[\Override]
    static function getSortArray()
	{
		return self::$SORT_LEVEL_ARRAY;
	}

	/**
	 * Returns the display (overloaded from ReportBasicForm)
	 * @return array
	 */
	#[\Override]
    function getDisplay()
	{
		if (is_null($this->display)) {
			$this->display = [ReportBasicForm::DISPLAY_LEVEL_TITLE, ReportBasicForm::DISPLAY_LEVEL_CLICK_COUNT, ReportBasicForm::DISPLAY_LEVEL_CLICK_OUT_COUNT, ReportBasicForm::DISPLAY_LEVEL_CTR, ReportBasicForm::DISPLAY_LEVEL_LEAD_COUNT, ReportBasicForm::DISPLAY_LEVEL_SU, ReportBasicForm::DISPLAY_LEVEL_PAYOUT, ReportBasicForm::DISPLAY_LEVEL_EPC, ReportBasicForm::DISPLAY_LEVEL_CPC, ReportBasicForm::DISPLAY_LEVEL_INCOME, ReportBasicForm::DISPLAY_LEVEL_COST, ReportBasicForm::DISPLAY_LEVEL_NET, ReportBasicForm::DISPLAY_LEVEL_ROI];
		}
		return $this->display;
	}

	/**
	 * Returns the report_data
	 * @return ReportSummaryGroupForm
	 */
	#[\Override]
    function getReportData()
	{
		if (is_null($this->report_data)) {
			$this->report_data = new ReportSummaryGroupForm();
			$this->report_data->setDetailId(0);
			$this->report_data->setParentClass($this);
		}
		return $this->report_data;
	}

	/**
	 * Sets the report_data
	 */
	function setReportData($arg0)
	{

		$this->report_data = $arg0;
	}

	/**
	 * Adds report_data
	 * @param $arg0
	 */
	function addReportData($arg0)
	{
		$this->getReportData()->populate($arg0);
	}

	/**
	 * Translates the detail level into a key
	 * @return string
	 */
	static function translateDetailKeyById($arg0)
	{
		if ($arg0 == ReportBasicForm::DETAIL_LEVEL_NONE) {
			return "";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_PPC_NETWORK) {
			return "ppc_network_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_PPC_ACCOUNT) {
			return "ppc_account_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_AFFILIATE_NETWORK) {
			return "affiliate_network_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_CAMPAIGN) {
			return "affiliate_campaign_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_LANDING_PAGE) {
			return "landing_page_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_KEYWORD) {
			return "keyword_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_TEXT_AD) {
			return "text_ad_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_REFERER) {
			return "referer_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_REDIRECT) {
			return "redirect_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_COUNTRY) {
			return "country_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_REGION) {
			return "region_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_CITY) {
			return "city_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_ISP) {
			return "isp_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_DEVICE_NAME) {
			return "device_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_DEVICE_TYPE) {
			return "type_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_BROWSER) {
			return "browser_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_PLATFORM) {
			return "platform_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_IP) {
			return "ip_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_UTM_CAMPAIGN) {
			return "utm_campaign_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_UTM_CONTENT) {
			return "utm_content_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_UTM_MEDIUM) {
			return "utm_medium_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_UTM_SOURCE) {
			return "utm_source_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_UTM_TERM) {
			return "utm_term_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_C1) {
			return "c1";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_C2) {
			return "c2";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_C3) {
			return 'c3';
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_C4) {
			return "c4";
		} /*else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_CUSTOM_VAR_PARAMETER) {
			return "ppc_variable_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_CUSTOM_VAR_VALUE) {
			return "custom_variable_id";
		}*/ else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_ROTATOR) {
			return "rotator_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_ROTATOR_RULE) {
			return "rule_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_ROTATOR_RULE_REDIRECT) {
			return "rule_redirect_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_TRANSACTIONS) {
			return "transaction_key";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_GOAL_SOURCE) {
			return "goal_source_key";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_MATCH_METHOD) {
			return "match_method_key";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_PUBLISHERS) {
			return "publisher_id";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_INTERVAL) {
			return "interval_id";
		} else {
			return "";
		}
	}

	/**
	 * Translates the detail level into a function
	 * @return string
	 */
	static function translateDetailFunctionById($arg0)
	{
		if ($arg0 == ReportBasicForm::DETAIL_LEVEL_NONE) {
			return "";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_PPC_NETWORK) {
			return "ReportSummaryPpcNetworkForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_PPC_ACCOUNT) {
			return "ReportSummaryPpcAccountForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_AFFILIATE_NETWORK) {
			return "ReportSummaryAffiliateNetworkForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_CAMPAIGN) {
			return "ReportSummaryCampaignForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_LANDING_PAGE) {
			return "ReportSummaryLandingPageForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_KEYWORD) {
			return "ReportSummaryKeywordForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_TEXT_AD) {
			return "ReportSummaryTextAdForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_REFERER) {
			return "ReportSummaryRefererForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_REDIRECT) {
			return "ReportSummaryRedirectForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_COUNTRY) {
			return "ReportSummaryCountryForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_REGION) {
			return "ReportSummaryRegionForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_CITY) {
			return "ReportSummaryCityForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_ISP) {
			return "ReportSummaryIspForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_DEVICE_NAME) {
			return "ReportSummaryDeviceNameForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_DEVICE_TYPE) {
			return "ReportSummaryDeviceTypeForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_BROWSER) {
			return "ReportSummaryBrowserForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_PLATFORM) {
			return "ReportSummaryPlatformForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_IP) {
			return "ReportSummaryIpForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_UTM_CAMPAIGN) {
			return "ReportSummaryUtmCampaignForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_UTM_CONTENT) {
			return "ReportSummaryUtmContentForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_UTM_MEDIUM) {
			return "ReportSummaryUtmMediumForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_UTM_SOURCE) {
			return "ReportSummaryUtmSourceForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_UTM_TERM) {
			return "ReportSummaryUtmTermForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_C1) {
			return "ReportSummaryC1Form";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_C2) {
			return "ReportSummaryC2Form";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_C3) {
			return 'ReportSummaryC3Form';
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_C4) {
			return "ReportSummaryC4Form";
		}/* else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_CUSTOM_VAR_PARAMETER) {
			return "ReportSummaryCustomVarParameterForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_CUSTOM_VAR_VALUE) {
			return "ReportSummaryCustomVarValueForm";
		}*/ else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_ROTATOR) {
			return "ReportSummaryRotatorForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_ROTATOR_RULE) {
			return "ReportSummaryRotatorRuleForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_ROTATOR_RULE_REDIRECT) {
			return "ReportSummaryRotatorRuleRedirectForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_TRANSACTIONS) {
			return "ReportSummaryTransactionsForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_GOAL_SOURCE) {
			return "ReportSummaryGoalSourceForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_MATCH_METHOD) {
			return "ReportSummaryMatchMethodForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_PUBLISHERS) {
			return "ReportSummaryPublishersForm";
		} else if ($arg0 == ReportBasicForm::DETAIL_LEVEL_INTERVAL) {
			return "ReportSummaryIntervalForm";
		} else {
			return "";
		}
	}

	// +-----------------------------------------------------------------------+
	// | RELATION METHODS                                                      |
	// +-----------------------------------------------------------------------+

	// +-----------------------------------------------------------------------+
	// | HELPER METHODS                                                        |
	// +-----------------------------------------------------------------------+

	/**
	 * Returns details in a group by string
	 * @param $arg0
	 * @return String
	 */
	function getGroupBy()
	{
		$details = $this->getDetails();
		$detail_key_array = [];
		foreach ($details as $detail_id) {
			$key = self::translateDetailKeyById($detail_id);
			if (strlen($key) > 0) {
				$detail_key_array[] = self::translateDetailKeyById($detail_id);
			}
		}
		$detail_list = '';
		if (count($detail_key_array) > 0) {
			$detail_key_array_wrapped = array_map($this->wrapGroupBy(...), $detail_key_array);
			$detail_list = 'GROUP BY ' . implode(',', $detail_key_array_wrapped);
		}

		return $detail_list;
	}

	function wrapGroupBy($gb)
	{
		// The ledger levels' keys are built never empty and never null
		// (ledgerLevelKeys()); folding '' or '0' into one group would merge a
		// transaction id "0" with rows that carry none.
		if ($gb === 'transaction_key' || $gb === 'goal_source_key' || $gb === 'match_method_key') {
			return $gb;
		}
		// c1-c4 group by the value itself, which is text: a value of "0" is
		// a value. The fold below (NULL or '0' read as none) is for ids,
		// where 0 means none; applied to a c1 it put every click with c1=0
		// under "[No c1]" with the clicks that carried no c1 at all. Only
		// NULL (no tracking row) joins '' (an empty c1) as none, as the
		// SELECT shows them.
		if (in_array($gb, ['c1', 'c2', 'c3', 'c4'], true)) {
			return "IFNULL(2t" . $gb . "." . $gb . ", '')";
		}
		switch ($gb) {
			case 'ppc_network_id':
				$gb = '2pn.' . $gb;
				break;
			case 'ppc_account_id':
			case 'landing_page_id':
			case 'keyword_id':
			case 'text_ad_id':
			case 'country_id':
			case 'region_id':
			case 'city_id':
			case 'isp_id':
			case 'device_id':
			case 'browser_id':
			case 'platform_id':
			case 'ip_id':
				$gb = '2c.' . $gb;
				$groupby_null = '0';
				break;
			case 'utm_campaign_id':
			case 'utm_content_id':
			case 'utm_medium_id':
			case 'utm_source_id':
			case 'utm_term_id':
			case 'utm_campaign_id': {
					$gb = '2u' . substr((string) $gb, 4, 3) . "." . $gb;
					$groupby_null = '0';
					break;
				}
			case 'transaction_id':
				$groupby_null = '';
				break;
			// A redirector, rule and redirect group by the joined row, the id
			// the SELECT names them by. Grouped by the click's own id (the
			// bare name resolves to 2c's column), a click naming another
			// account's redirector, or one removed since, made a second group
			// whose selected id was as empty as the none group's, and one of
			// the two replaced the other in the tree: its clicks vanished from
			// the report. Now both are the none group, counted (CLAUDE.md #27).
			case 'rotator_id':
				$gb = '2rt.id';
				$groupby_null = '0';
				break;
			case 'rule_id':
				$gb = '2rr.id';
				$groupby_null = '0';
				break;
			case 'rule_redirect_id':
				$gb = '2rrr.id';
				$groupby_null = '0';
				break;
			default:
				$groupby_null = '0';
				break;
		}
		// return "IFNULL(".$gb.", '".$groupby_null."')";
		return "IF(" . $gb . " is null or " . $gb . " = '0', '', " . $gb . ")";
	}

	/**
	 * The group keys of the two ledger levels, over a part aliased lcp joined
	 * to its report row 2c. A key is never empty and never shared by two
	 * different things (CLAUDE.md #17): a fixed one-letter prefix names the
	 * kind, and a transaction id is carried as HEX of its bytes, so neither
	 * the column's case-insensitive collation nor trailing-space padding can
	 * fold two ids into one group. ReportSummaryTransactionsForm and
	 * ReportSummaryGoalSourceForm read them back.
	 *
	 *   transaction_key  n (a click with no counted row), b (a counted row
	 *                    with no transaction id, or a pre-ledger lead whose
	 *                    value is its cache), t:<hex of the id>
	 *   goal_source_key  n, g:<goal id>, s:<source>; a pre-ledger lead's
	 *                    cached value is s:legacy_baseline, the row its next
	 *                    conversion carries it in as
	 *   match_method_key n, m:<match method>; a pre-ledger lead's cached
	 *                    value is m:unknown, as its legacy_baseline row will be
	 *
	 * @return array{transaction_key: string, goal_source_key: string, match_method_key: string}
	 */
	static function ledgerLevelKeys(): array
	{
		return [
			'transaction_key' => "CASE WHEN lcp.conv_id IS NULL THEN IF(2c.leads > 0, 'b', 'n')"
				. " WHEN lcp.transaction_id IS NULL OR lcp.transaction_id = '' THEN 'b'"
				. " ELSE CONCAT('t:', HEX(lcp.transaction_id)) END",
			'goal_source_key' => "CASE WHEN lcp.conv_id IS NULL THEN IF(2c.leads > 0, 's:legacy_baseline', 'n')"
				. " WHEN lcp.goal_id > 0 THEN CONCAT('g:', lcp.goal_id)"
				. " ELSE CONCAT('s:', lcp.source) END",
			'match_method_key' => "CASE WHEN lcp.conv_id IS NULL THEN IF(2c.leads > 0, 'm:"
				. \Prosper202\Conversion\Ledger\MatchMethod::UNKNOWN->value . "', 'n')"
				. " ELSE CONCAT('m:', lcp.match_method) END",
		];
	}

    /**
     * What the page says beside figures the last getQuery() costed from the
     * spend ledger (LedgerCost::meta(), in the page's zone); null for none.
     *
     * @return array<string, mixed>|null
     */
    public function getSpendLedger(): ?array
    {
        return $this->spendLedger?->meta(date_default_timezone_get());
    }

    /** What the last query built read in place of 202_dataengine; null when that table itself. */
    public function getSpendLedgerClicks(): ?\Prosper202\DataEngine\LedgerClicks
    {
        return $this->spendLedger;
    }

	/**
	 * getQuery()'s rows, read at the moment getQuery() read which currencies
	 * the clicks hold: income in one it did not see would be added as the
	 * account's money. A failed query ends the request on the error page.
	 *
	 * @param int|string $user_id
	 * @param array<string, mixed> $user_row
	 */
	public function runQuery($user_id, $user_row): mysqli_result
	{
		$db = DB::getInstance()->getConnection();

		return (new \Prosper202\Database\Connection($db))->atOneMoment(function () use ($db, $user_id, $user_row): mysqli_result {
			$sql = $this->getQuery($user_id, $user_row);
			$result = $db->query($sql);
			if (!$result instanceof mysqli_result) {
				record_mysql_error($sql);
			}

			return $result;
		});
	}

	/**
	 * Returns query in a string
	 * @return String
	 */
	function getQuery($user_id, $user_row)
	{

		$database = DB::getInstance();
		$db = $database->getConnection();

		// Whose clicks: the rule every report page reads (DataScope).
		$dataUserId = \Prosper202\DataEngine\DataScope::userId();
		$user_id_query = $dataUserId === null ? " != '0' " : " = '" . $dataUserId . "' ";
        // The clicks costed from the spend ledger, as the REST reports cost
        // them; 202_dataengine itself when the ledger has nothing here.
        $this->spendLedger = \Prosper202\DataEngine\LedgerClicks::forPage(
            $db,
            $dataUserId,
            (int) $this->getStartTime(),
            (int) $this->getEndTime()
        );
        $clicks = \Prosper202\DataEngine\LedgerClicks::table($this->spendLedger);
        $currencies = $this->spendLedger?->currencies;

		$info_sql = '';
		//select regular setup
		$info_sql .= "
			SELECT SQL_CALC_FOUND_ROWS
		";
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PPC_NETWORK)) {
			$info_sql .= "
				2pn.ppc_network_id as ppc_network_id,
				2pn.ppc_network_name,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PPC_ACCOUNT)) {
			$info_sql .= "
				2c.ppc_account_id,
				2pa.ppc_account_name,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_AFFILIATE_NETWORK)) {
			$info_sql .= "
				2ac.aff_network_id AS affiliate_network_id,
				2an.aff_network_name AS affiliate_network_name,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_CAMPAIGN)) {
			$info_sql .= "
				2c.aff_campaign_id AS affiliate_campaign_id,
				2ac.aff_campaign_name AS affiliate_campaign_name,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_LANDING_PAGE)) {
			$info_sql .= "
				2c.landing_page_id,
				2lp.landing_page_nickname AS landing_page_name,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_KEYWORD)) {
			$info_sql .= "
				2c.keyword_id,
				2k.keyword AS keyword_name,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_TEXT_AD)) {
			$info_sql .= "
				2c.text_ad_id,
				2ta.text_ad_name,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_REFERER)) {
			$info_sql .= "
				2c.click_referer_site_url_id AS referer_id,
				2suf.site_url_address AS referer_name,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_COUNTRY)) {
			$info_sql .= "
				2c.country_id,
				2cy.country_name AS country_name,
			";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_REGION)) {
			$info_sql .= "
				2c.region_id,
				2rg.region_name AS region_name,
			";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_CITY)) {
			$info_sql .= "
				2c.city_id,
				2ci.city_name AS city_name,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ISP)) {
			$info_sql .= "
				2c.isp_id,
				2is.isp_name AS isp_name,
			";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_DEVICE_NAME)) {
			$info_sql .= "
				2c.device_id,
				2d.device_name AS device_name,
			";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_DEVICE_TYPE)) {
			$info_sql .= "
				2dt.type_id AS type_id,
				2dt.type_name AS type_name,
			";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_BROWSER)) {
			$info_sql .= "
				2c.browser_id,
				2b.browser_name AS browser_name,
			";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PLATFORM)) {
			$info_sql .= "
				2c.platform_id,
				2p.platform_name AS platform_name,
			";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_IP)) {

			if (isset($_SESSION['ipv6'])) {
				$inet6_ntoa = 'inet6_ntoa'; //decodes for display etc
				$inet6_aton = 'inet6_aton'; //encodes for db
			} else {
				$inet6_ntoa = '';
				$inet6_aton = '';
			}

			$info_sql .= "
				2c.ip_id,
				IFNULL(" . $inet6_ntoa . "(2i6.ip_address),2i.ip_address) AS ip_name,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_REDIRECT)) {
			$info_sql .= "
				2cs.click_redirect_site_url_id AS redirect_id,
				2sur.site_url_address AS redirect_name,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_CAMPAIGN)) {
			$info_sql .= "
			IF(2c.utm_campaign_id is null or 2c.utm_campaign_id = '0', '', 2c.utm_campaign_id) AS utm_campaign_id,
				2ucam.utm_campaign,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_CONTENT)) {
			$info_sql .= "
			IF(2c.utm_content_id is null or 2c.utm_content_id = '0', '', 2c.utm_content_id) AS utm_content_id,
				2ucon.utm_content,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_MEDIUM)) {
			$info_sql .= "
			IF(2c.utm_medium_id is null or 2c.utm_medium_id = '0', '', 2c.utm_medium_id) AS utm_medium_id,
				2umed.utm_medium,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_SOURCE)) {
			$info_sql .= "
			IF(2c.utm_source_id is null or 2c.utm_source_id = '0', '', 2c.utm_source_id) AS utm_source_id,
				2usou.utm_source,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_TERM)) {
			$info_sql .= "
			IF(2c.utm_term_id is null or 2c.utm_term_id = '0', '', 2c.utm_term_id) AS utm_term_id,
				2uter.utm_term,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C1)) {
			$info_sql .= "
			IF(2tc1.c1 is null, '', 2tc1.c1) AS c1,
			IF(2c.c1_id is null or 2c.c1_id= '0', '', 2c.c1_id) AS c1_id,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C2)) {
			$info_sql .= "
            IF(2tc2.c2 is null, '', 2tc2.c2) AS c2,
			IF(2c.c2_id is null or 2c.c2_id= '0', '', 2c.c2_id) AS c2_id,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C3)) {
			$info_sql .= "
			IF(2tc3.c3 is null, '', 2tc3.c3) AS c3,
			IF(2c.c3_id is null or 2c.c3_id= '0', '', 2c.c3_id) AS c3_id,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C4)) {
			$info_sql .= "
			IF(2tc4.c4 is null, '', 2tc4.c4) AS c4,
			IF(2c.c4_id is null or 2c.c4_id= '0', '', 2c.c4_id) AS c4_id,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ROTATOR)) {
			$info_sql .= "
				2rt.id as rotator_id,
				2rt.name as rotator_name,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ROTATOR_RULE)) {
			$info_sql .= "
				2rr.id as rule_id,
				2rr.rule_name,
			";
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ROTATOR_RULE_REDIRECT)) {
			$info_sql .= "
				2rrr.id as rule_redirect_id,
				2rrr.name as rule_redirect_name,
			";
		}
		$ledgerLevel = $this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_TRANSACTIONS)
			|| $this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_GOAL_SOURCE)
			|| $this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_MATCH_METHOD);
		if ($ledgerLevel) {
			$keys = self::ledgerLevelKeys();
			if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_TRANSACTIONS)) {
				$info_sql .= $keys['transaction_key'] . " AS transaction_key,\n";
			}
			if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_GOAL_SOURCE)) {
				$info_sql .= $keys['goal_source_key'] . " AS goal_source_key,\n";
				$info_sql .= "MAX(lcp.goal_name) AS goal_name,\n";
			}
			if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_MATCH_METHOD)) {
				$info_sql .= $keys['match_method_key'] . " AS match_method_key,\n";
			}
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PUBLISHERS)) {
			$info_sql .= "
		        2u.user_id as publisher_id,
				CONCAT('(',CONCAT_WS(' ', coalesce(2u.user_fname, 'Admin'), coalesce(2u.user_lname, 'User')) ,') - ', 2u.user_name) AS publisher_name,
			";
		}

		if ($ledgerLevel) {
			// One row per counted ledger row (a part) of each click: income is
			// the part's own amount, and the click's clicks, click-throughs,
			// leads and cost sit on exactly one part of it, so every group
			// adds up to its parent and to the report without the ledger
			// levels (LedgerReportSql). A click with no counted row is one
			// part with none, carrying its report row whole.
			$whole = "(lcp.conv_id IS NULL OR lcp.primary_part = 1)";
			// An amount in another currency than the account's is a column of
			// its own (ClickCurrencies), here from the part's own currency.
			$partBinds = [];
			$partIncome = $currencies?->partIncomeSql('lcp', $partBinds) ?? 'lcp.amount';
			$partOthers = $currencies?->partColumns('lcp', '2c', $partBinds) ?? '';
			if ($partBinds !== []) {
				$inlined = \Prosper202\DataEngine\LedgerClicks::inline($db, $partIncome . "\n" . $partOthers, str_repeat('s', count($partBinds)), $partBinds);
				[$partIncome, $partOthers] = explode("\n", $inlined, 2);
			}
			$info_sql .= "
				SUM(IF($whole, 2c.clicks, 0)) AS clicks,
				SUM(IF($whole, 2c.click_out, 0)) AS click_out,
				SUM(IF($whole, 2c.leads, 0)) AS leads,
				SUM(IF(lcp.conv_id IS NULL, 2c.income, $partIncome)) AS income,
				SUM(IF($whole, 2c.cost, 0)) AS cost$partOthers
			";
		} else {
			$info_sql .= "
				SUM(2c.clicks) AS clicks,
				SUM(2c.click_out) AS click_out,
				SUM(2c.leads) AS leads,
				SUM(2c.income) AS income,
				SUM(2c.cost) AS cost" . ($currencies?->columns(static fn (string $c): string => "SUM(2c.$c)") ?? '') . "
			";
		}

		$info_sql .= "
			FROM
				" . $clicks . " AS 2c";

		// Every account-owned record is named only within the click's own
		// account (CLAUDE.md #27): a click naming another account's campaign,
		// source, landing page, text ad or redirector is still counted, in the
		// unnamed group, as ReportsController::dimensionJoin() reads it. A rule
		// and its redirect have no user_id; they are the account's through
		// their redirector.
		$info_sql .= "
			LEFT OUTER JOIN 202_aff_campaigns AS 2ac ON (2c.aff_campaign_id = 2ac.aff_campaign_id AND 2ac.user_id = 2c.user_id)
		";

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PPC_NETWORK) || $this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PPC_ACCOUNT) || $user_row['user_pref_ppc_network_id']) {
			$info_sql .= "LEFT OUTER JOIN 202_ppc_accounts AS 2pa ON (2c.ppc_account_id = 2pa.ppc_account_id AND 2pa.user_id = 2c.user_id)";

			if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PPC_NETWORK) || $user_row['user_pref_ppc_network_id']) {
				$info_sql .= "LEFT OUTER JOIN 202_ppc_networks AS 2pn ON (2pa.ppc_network_id = 2pn.ppc_network_id AND 2pn.user_id = 2c.user_id)";
			}
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_AFFILIATE_NETWORK) || $user_row['user_pref_aff_network_id']) {
			$info_sql .= "LEFT OUTER JOIN 202_aff_networks AS 2an ON (2ac.aff_network_id = 2an.aff_network_id AND 2an.user_id = 2c.user_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_LANDING_PAGE)) {
			$info_sql .= "LEFT OUTER JOIN 202_landing_pages AS 2lp ON (2c.landing_page_id = 2lp.landing_page_id AND 2lp.user_id = 2c.user_id)";
		}

		// The keyword, referer and IP filters are WHERE terms (TextFilterSql,
		// below), not joins.
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_KEYWORD)) {
			$info_sql .= "LEFT OUTER JOIN 202_keywords AS 2k ON (2c.keyword_id = 2k.keyword_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_TEXT_AD)) {
			$info_sql .= "LEFT OUTER JOIN 202_text_ads AS 2ta ON (2c.text_ad_id = 2ta.text_ad_id AND 2ta.user_id = 2c.user_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_REFERER) || $this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_REDIRECT)) {
			if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_REFERER)) {
				$info_sql .= "LEFT OUTER JOIN 202_site_urls AS 2suf ON (2c.click_referer_site_url_id = 2suf.site_url_id)";
			}
			if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_REDIRECT)) {
				$info_sql .= "LEFT OUTER JOIN 202_site_urls AS 2sur ON (2c.click_redirect_site_url_id = 2sur.site_url_id)";
			}
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_COUNTRY) || $user_row['user_pref_country_id']) {
			$info_sql .= "LEFT OUTER JOIN 202_locations_country AS 2cy ON (2c.country_id = 2cy.country_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_REGION) || $user_row['user_pref_region_id']) {
			$info_sql .= "LEFT OUTER JOIN 202_locations_region AS 2rg ON (2c.region_id = 2rg.region_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_CITY)) {
			$info_sql .= "LEFT OUTER JOIN 202_locations_city AS 2ci ON (2c.city_id = 2ci.city_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ISP) || $user_row['user_pref_isp_id']) {
			$info_sql .= "LEFT OUTER JOIN 202_locations_isp AS 2is ON (2c.isp_id = 2is.isp_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_DEVICE_NAME) || $this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_DEVICE_TYPE) || $user_row['user_pref_device_id']) {
			$info_sql .= "LEFT OUTER JOIN 202_device_models AS 2d ON (2c.device_id = 2d.device_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_DEVICE_TYPE) || $user_row['user_pref_device_id']) {
			$info_sql .= "LEFT OUTER JOIN 202_device_types AS 2dt ON (2d.device_type = 2dt.type_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_BROWSER) || $user_row['user_pref_browser_id']) {
			$info_sql .= "LEFT OUTER JOIN 202_browsers AS 2b ON (2c.browser_id = 2b.browser_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PLATFORM) || $user_row['user_pref_platform_id']) {
			$info_sql .= "LEFT OUTER JOIN 202_platforms AS 2p ON (2c.platform_id = 2p.platform_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_IP)) {
			$info_sql .= "LEFT OUTER JOIN 202_ips AS 2i ON (2c.ip_id = 2i.ip_id)";
			$info_sql .= \Prosper202\DataEngine\IpAddressSql::join('2i', '2i6');
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_CAMPAIGN)) {
			$info_sql .= "LEFT OUTER JOIN 202_utm_campaign AS 2ucam ON (2c.utm_campaign_id = 2ucam.utm_campaign_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_CONTENT)) {
			$info_sql .= "LEFT OUTER JOIN 202_utm_content AS 2ucon ON (2c.utm_content_id = 2ucon.utm_content_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_MEDIUM)) {
			$info_sql .= "LEFT OUTER JOIN 202_utm_medium AS 2umed ON (2c.utm_medium_id = 2umed.utm_medium_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_SOURCE)) {
			$info_sql .= "LEFT OUTER JOIN 202_utm_source AS 2usou ON (2c.utm_source_id = 2usou.utm_source_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_TERM)) {
			$info_sql .= "LEFT OUTER JOIN 202_utm_term AS 2uter ON (2c.utm_term_id = 2uter.utm_term_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C1)) {
			$info_sql .= "LEFT OUTER JOIN 202_tracking_c1 AS 2tc1 ON (2c.c1_id = 2tc1.c1_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C2)) {
			$info_sql .= "LEFT OUTER JOIN 202_tracking_c2 AS 2tc2 ON (2c.c2_id = 2tc2.c2_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C3)) {
			$info_sql .= "LEFT OUTER JOIN 202_tracking_c3 AS 2tc3 ON (2c.c3_id = 2tc3.c3_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C4)) {
			$info_sql .= "LEFT OUTER JOIN 202_tracking_c4 AS 2tc4 ON (2c.c4_id = 2tc4.c4_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ROTATOR)) {
			$info_sql .= "LEFT OUTER JOIN 202_rotators AS 2rt ON (2c.rotator_id = 2rt.id AND 2rt.user_id = 2c.user_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ROTATOR_RULE)) {
			$info_sql .= "LEFT OUTER JOIN 202_rotator_rules AS 2rr ON (2c.rule_id = 2rr.id AND 2rr.rotator_id IN (SELECT own_ro.id FROM 202_rotators AS own_ro WHERE own_ro.user_id = 2c.user_id))";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ROTATOR_RULE_REDIRECT)) {
			$info_sql .= "LEFT OUTER JOIN 202_rotator_rules_redirects AS 2rrr ON (2c.rule_redirect_id = 2rrr.id AND 2rrr.rule_id IN (SELECT own_rr.id FROM 202_rotator_rules AS own_rr INNER JOIN 202_rotators AS own_rro ON (own_rro.id = own_rr.rotator_id) WHERE own_rro.user_id = 2c.user_id))";
		}

		if ($ledgerLevel) {
			// The parts are read for exactly the clicks this report reads: the
			// same owner condition and window, both built from integers above.
			$clickScope = "s.user_id" . $user_id_query
				. " AND s.click_time >= " . (int) $this->getStartTime()
				. " AND s.click_time <= " . (int) $this->getEndTime();
			$info_sql .= "LEFT OUTER JOIN " . \Prosper202\Conversion\Ledger\LedgerReportSql::partsTable($clickScope, $currencies !== null) . " AS lcp ON (2c.click_id = lcp.click_id)";
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PUBLISHERS)) {
			$info_sql .= "LEFT OUTER JOIN 202_users AS 2u ON (2c.user_id = 2u.user_id)";
		}

		$info_sql .= "
			WHERE
				2c.user_id" . $user_id_query . "
				AND 2c.click_time >= " . $this->getStartTime() . "
				AND 2c.click_time <= " . $this->getEndTime() . " ";;

		if ($user_row['user_pref_subid']) {
			$mysql['user_pref_subid'] = $db->real_escape_string($user_row['user_pref_subid']);
			$info_sql .= "
				AND 2c.click_id='" . $mysql['user_pref_subid'] . "'
			";
		}

		$info_sql .= \Prosper202\DataEngine\UserPrefFilters::showFilter((string)($user_row['user_pref_show'] ?? ''), '2c.');
		// Referer, keyword and IP, as every report and the API read them.
		// This report matched the keyword as a LIKE pattern, the referer only
		// when it was the whole URL and through a join that paired each click
		// with every click sharing its referer, and the address through its
		// first 202_ips row and an inner join to 202_ips_v6 that no IPv4
		// address has: an IPv4 filter showed nothing.
		$info_sql .= \Prosper202\DataEngine\TextFilterSql::where(
			$user_row,
			'2c',
			static fn (string $text): string => $db->real_escape_string($text)
		);
		if ($user_row['user_pref_country_id']) {
			$mysql['user_pref_country_id'] = $db->real_escape_string($user_row['user_pref_country_id']);
			$info_sql .= "
				AND 2c.country_id='" . $mysql['user_pref_country_id'] . "'
			";
		}

		if ($user_row['user_pref_region_id']) {
			$mysql['user_pref_region_id'] = $db->real_escape_string($user_row['user_pref_region_id']);
			$info_sql .= "
				AND 2c.region_id='" . $mysql['user_pref_region_id'] . "'
			";
		}

		if ($user_row['user_pref_browser_id']) {
			$mysql['user_pref_browser_id'] = $db->real_escape_string($user_row['user_pref_browser_id']);
			$info_sql .= "
				AND 2b.browser_id='" . $mysql['user_pref_browser_id'] . "'
			";
		}

		if ($user_row['user_pref_device_id']) {
			$mysql['user_pref_device_id'] = $db->real_escape_string($user_row['user_pref_device_id']);
			$info_sql .= "
				AND 2dt.type_id='" . $mysql['user_pref_device_id'] . "'
			";
		}

		if ($user_row['user_pref_platform_id']) {
			$mysql['user_pref_platform_id'] = $db->real_escape_string($user_row['user_pref_platform_id']);
			$info_sql .= "
				AND 2c.platform_id='" . $mysql['user_pref_platform_id'] . "'
			";
		}


		if ($user_row['user_pref_text_ad_id']) {
			$mysql['user_pref_text_ad_id'] = $db->real_escape_string($user_row['user_pref_text_ad_id']);
			$info_sql .= "
				AND 2c.text_ad_id='" . $mysql['user_pref_text_ad_id'] . "'
			";
		}

		if ($user_row['user_pref_landing_page_id']) {
			$mysql['user_pref_landing_page_id'] = $db->real_escape_string($user_row['user_pref_landing_page_id']);
			$info_sql .= "
				AND 2c.landing_page_id='" . $mysql['user_pref_landing_page_id'] . "'
			";
		}

        // The Publisher filter, over the clicks themselves: the grouped source
        // below applies it before it groups (UserPrefFilters), and drops this copy.
        $publisherFilter = '';
        if (!empty($user_row['user_pref_publisher_id'])) {
            $publisherFilter = ' AND ' . \Prosper202\Click\PublisherCredit::creditedClicksCondition(
                '2c.click_id',
                (int) $user_row['user_pref_publisher_id']
            ) . ' ';
            $info_sql .= $publisherFilter;
        }

		if ($user_row['user_pref_isp_id']) {
			$mysql['user_pref_isp_id'] = $db->real_escape_string($user_row['user_pref_isp_id']);
			$info_sql .= "
				AND 2c.isp_id='" . $mysql['user_pref_isp_id'] . "'
			";
		}

		if ($user_row['user_pref_aff_campaign_id']) {
			$mysql['user_pref_aff_campaign_id'] = $db->real_escape_string($user_row['user_pref_aff_campaign_id']);
			$info_sql .= "
				AND 2c.aff_campaign_id='" . $mysql['user_pref_aff_campaign_id'] . "'
			";
		} else if ($user_row['user_pref_aff_network_id']) {
			$mysql['user_pref_aff_network_id'] = $db->real_escape_string($user_row['user_pref_aff_network_id']);
			$info_sql .= "
				AND 2c.aff_network_id='" . $mysql['user_pref_aff_network_id'] . "'
			";
		}

		if ($user_row['user_pref_aff_campaign_id']) {
			$mysql['user_pref_aff_campaign_id'] = $db->real_escape_string($user_row['user_pref_aff_campaign_id']);
			$info_sql .= "
				AND 2c.aff_campaign_id='" . $mysql['user_pref_aff_campaign_id'] . "'
			";
		}

		if ($user_row['user_pref_ppc_account_id']) {
			$mysql['user_pref_ppc_account_id'] = $db->real_escape_string($user_row['user_pref_ppc_account_id']);
			$info_sql .= "
				AND 2c.ppc_account_id='" . $mysql['user_pref_ppc_account_id'] . "'
			";
		} else if ($user_row['user_pref_ppc_network_id'] == '16777215') {
			$info_sql .= ' AND ' . \Prosper202\DataEngine\NoTrafficSource::condition('2c.ppc_network_id') . ' ';
		} else if ($user_row['user_pref_ppc_network_id'] != '0' && !empty($user_row['user_pref_ppc_network_id'])) {
			$info_sql .= " AND 2pn.ppc_network_id=" . $user_row['user_pref_ppc_network_id'] . " ";
			$info_sql .= " AND 2pn.ppc_network_deleted = 0 ";
		} else if ($user_row['user_pref_ppc_network_id'] == '0') {
			//$info_sql.= " AND COALESCE(2pn.ppc_network_deleted,0) = 0 ";
		}

		$info_sql .= $this->getGroupBy();
        // Keep click-specific ledger parts and potentially unique dimensions
        // on their raw path; grouping those IDs first can add a second huge sort.
        $rawLevels = [
            ReportBasicForm::DETAIL_LEVEL_TRANSACTIONS, ReportBasicForm::DETAIL_LEVEL_GOAL_SOURCE,
            ReportBasicForm::DETAIL_LEVEL_IP, ReportBasicForm::DETAIL_LEVEL_KEYWORD,
            ReportBasicForm::DETAIL_LEVEL_REFERER, ReportBasicForm::DETAIL_LEVEL_REDIRECT,
            ReportBasicForm::DETAIL_LEVEL_C1, ReportBasicForm::DETAIL_LEVEL_C2,
            ReportBasicForm::DETAIL_LEVEL_C3, ReportBasicForm::DETAIL_LEVEL_C4,
            ReportBasicForm::DETAIL_LEVEL_UTM_CAMPAIGN, ReportBasicForm::DETAIL_LEVEL_UTM_CONTENT,
            ReportBasicForm::DETAIL_LEVEL_UTM_MEDIUM, ReportBasicForm::DETAIL_LEVEL_UTM_SOURCE,
            ReportBasicForm::DETAIL_LEVEL_UTM_TERM,
        ];
        if (array_intersect($this->getDetails(), $rawLevels) === []) {
            $rawPrefs = $user_row;
            // Group Overview resolves a source through its joined account;
            // campaign and account selections override their parent filters.
            if (
                !empty($rawPrefs['user_pref_ppc_account_id'])
                || ($rawPrefs['user_pref_ppc_network_id'] ?? '') != '16777215'
            ) {
                unset($rawPrefs['user_pref_ppc_network_id']);
            }
            if (!empty($rawPrefs['user_pref_aff_campaign_id'])) {
                unset($rawPrefs['user_pref_aff_network_id']);
            }
            unset($rawPrefs['user_pref_method_of_promotion'], $rawPrefs['user_pref_subid']);
            $early = \Prosper202\DataEngine\UserPrefFilters::build(
                $rawPrefs,
                0,
                true,
                static fn (string $text): string => $db->real_escape_string($text)
            );
            $where = ' WHERE 2st.user_id' . $user_id_query
                . ' AND 2st.click_time >= ' . (int) $this->getStartTime()
                . ' AND 2st.click_time <= ' . (int) $this->getEndTime() . $early['filter'];
            if (!empty($user_row['user_pref_subid'])) {
                $where .= " AND 2st.click_id='" . $db->real_escape_string($user_row['user_pref_subid']) . "'";
            }
            $metrics = ['clicks', 'click_out', 'leads', 'income', 'cost'];
            $others = \Prosper202\DataEngine\LedgerClicks::otherColumns($this->spendLedger);
            if ($publisherFilter !== '') {
                // Grouping by click id would be no grouping at all.
                $info_sql = str_replace($publisherFilter, '', $info_sql);
            }
            preg_match_all('/\b2c\.([a-z_][a-z0-9_]*)\b/', $info_sql, $references);
            $dimensions = array_values(array_diff(array_unique($references[1]), [...$metrics, ...$others, 'click_time']));
            $source = \Prosper202\DataEngine\ReportAggregation::byDimensions(
                '2st',
                $dimensions,
                $where,
                $metrics,
                '2c',
                $clicks,
                $others
            );
            $info_sql = str_replace("FROM\n\t\t\t\t" . $clicks . " AS 2c", ltrim($source), $info_sql);
        }
		return $info_sql;
	}

	/**
	 * Returns the html for an entire row header
	 * @return String
	 */
	#[\Override]
    function getRowHeaderHtml($tr_class = "")
	{

		$html_val = "";

		$html_val .= "<tr class=\"" . $tr_class . "\" style=\"background-color: #f2fbfa;\">";

		if ($this->getRollupSubTables()) {
			$html_val .= "<th></th>";
		}
		foreach ($this->getDisplay() as $display_item_key) {
			if (ReportBasicForm::DISPLAY_LEVEL_TITLE == $display_item_key) {
				$html_val .= "<th class=\"result_main_column_level_0\"></th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_CLICK_COUNT == $display_item_key) {
				$html_val .= "<th>Clicks</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_CLICK_OUT_COUNT == $display_item_key) {
				$html_val .= "<th>Click Throughs</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_CTR == $display_item_key) {
				$html_val .= "<th>LP CTR</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_LEAD_COUNT == $display_item_key) {
				$html_val .= "<th>Leads</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_SU == $display_item_key) {
				$html_val .= "<th>S/U</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_PAYOUT == $display_item_key) {
				$html_val .= "<th>Payout</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_EPC == $display_item_key) {
				$html_val .= "<th>EPC</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_CPC == $display_item_key) {
				$html_val .= "<th>CPC</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_INCOME == $display_item_key) {
				$html_val .= "<th>Income</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_COST == $display_item_key) {
				$html_val .= "<th>Cost</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_NET == $display_item_key) {
				$html_val .= "<th>Net</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_ROI == $display_item_key) {
				$html_val .= "<th>ROI</th>";
			}
		}

		$html_val .= "</tr>";
		return $html_val;
	}

	/**
	 * Returns the html for an entire row header
	 * @return String
	 */
	#[\Override]
    function getPrintRowHeaderHtml($tr_class = "")
	{
		$html_val = "";

		$html_val .= "<tr class=\"" . $tr_class . "\">";

		foreach ($this->getDisplay() as $display_item_key) {
			if (ReportBasicForm::DISPLAY_LEVEL_TITLE == $display_item_key) {
				$html_val .= "<th class=\"result_main_column_level_0\"></th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_CLICK_COUNT == $display_item_key) {
				$html_val .= "<th>Clicks</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_CLICK_OUT_COUNT == $display_item_key) {
				$html_val .= "<th>Click Throughs</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_CTR == $display_item_key) {
				$html_val .= "<th>LP CTR</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_LEAD_COUNT == $display_item_key) {
				$html_val .= "<th>Leads</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_SU == $display_item_key) {
				$html_val .= "<th>S/U</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_PAYOUT == $display_item_key) {
				$html_val .= "<th>Payout</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_EPC == $display_item_key) {
				$html_val .= "<th>EPC</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_CPC == $display_item_key) {
				$html_val .= "<th>CPC</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_INCOME == $display_item_key) {
				$html_val .= "<th>Income</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_COST == $display_item_key) {
				$html_val .= "<th>Cost</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_NET == $display_item_key) {
				$html_val .= "<th>Net</th>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_ROI == $display_item_key) {
				$html_val .= "<th>ROI</th>";
			}
		}

		$html_val .= "</tr>";
		return $html_val;
	}

	/**
	 * Returns the export csv for an entire row
	 * @return void
	 */
	function getExportRowHeaderHtml()
	{
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_INTERVAL)) {
			ReportBasicForm::echoCell("Interval Id");
			ReportBasicForm::echoCell("Interval Range");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PPC_NETWORK)) {
			ReportBasicForm::echoCell("Traffic Source Id");
			ReportBasicForm::echoCell("Traffic Source Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PPC_ACCOUNT)) {
			ReportBasicForm::echoCell("Traffic Source Account Id");
			ReportBasicForm::echoCell("Traffic Source Account Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_AFFILIATE_NETWORK)) {
			ReportBasicForm::echoCell("Category Id");
			ReportBasicForm::echoCell("Category Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_CAMPAIGN)) {
			ReportBasicForm::echoCell("Campaign Id");
			ReportBasicForm::echoCell("Campaign Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_LANDING_PAGE)) {
			ReportBasicForm::echoCell("Landing Page Id");
			ReportBasicForm::echoCell("Landing Page Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_KEYWORD)) {
			ReportBasicForm::echoCell("Keyword Id");
			ReportBasicForm::echoCell("Keyword Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_TEXT_AD)) {
			ReportBasicForm::echoCell("Text Id");
			ReportBasicForm::echoCell("Text Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_REFERER)) {
			ReportBasicForm::echoCell("Referer Id");
			ReportBasicForm::echoCell("Referer Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_COUNTRY)) {
			ReportBasicForm::echoCell("Country Id");
			ReportBasicForm::echoCell("Country Name");
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_REGION)) {
			ReportBasicForm::echoCell("Region Id");
			ReportBasicForm::echoCell("Region Name");
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_CITY)) {
			ReportBasicForm::echoCell("City Id");
			ReportBasicForm::echoCell("City Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ISP)) {
			ReportBasicForm::echoCell("ISP/Carrier Id");
			ReportBasicForm::echoCell("ISP/Carrier Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_DEVICE_NAME)) {
			ReportBasicForm::echoCell("Device Id");
			ReportBasicForm::echoCell("Device Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_DEVICE_TYPE)) {
			ReportBasicForm::echoCell("Type Id");
			ReportBasicForm::echoCell("Type Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_BROWSER)) {
			ReportBasicForm::echoCell("Browser Id");
			ReportBasicForm::echoCell("Browser Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PLATFORM)) {
			ReportBasicForm::echoCell("Platform Id");
			ReportBasicForm::echoCell("Platform Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_IP)) {
			ReportBasicForm::echoCell("IP Id");
			ReportBasicForm::echoCell("IP Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C1)) {
			ReportBasicForm::echoCell("c1 Id");
			ReportBasicForm::echoCell("c1");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_CAMPAIGN)) {
			ReportBasicForm::echoCell("Utm_campaign");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_CONTENT)) {
			ReportBasicForm::echoCell("Utm_content");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_MEDIUM)) {
			ReportBasicForm::echoCell("Utm_medium");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_SOURCE)) {
			ReportBasicForm::echoCell("Utm_source");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_TERM)) {
			ReportBasicForm::echoCell("Utm_term");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C2)) {
			ReportBasicForm::echoCell("c2");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C3)) {
			ReportBasicForm::echoCell("c3");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C4)) {
			ReportBasicForm::echoCell("c4");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ROTATOR)) {
			ReportBasicForm::echoCell("Rotator");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ROTATOR_RULE)) {
			ReportBasicForm::echoCell("Rotator Rule");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ROTATOR_RULE_REDIRECT)) {
			ReportBasicForm::echoCell("Rotator Rule Redirect");
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_TRANSACTIONS)) {
			ReportBasicForm::echoCell("Transaction ID");
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_GOAL_SOURCE)) {
			ReportBasicForm::echoCell("Goal / source");
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_MATCH_METHOD)) {
			ReportBasicForm::echoCell("Match method");
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PUBLISHERS)) {
			ReportBasicForm::echoCell("Publisher/User");
		}
		/*if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_CUSTOM_VAR_PARAMETER)) {
			ReportBasicForm::echoCell("Custom Variable Name");
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_CUSTOM_VAR_VALUE)) {
			ReportBasicForm::echoCell("Custom Variable Value");
		}*/
		foreach ($this->getDisplay() as $display_item_key) {
			if (ReportBasicForm::DISPLAY_LEVEL_CLICK_COUNT == $display_item_key) {
				ReportBasicForm::echoCell("Clicks");
			} else if (ReportBasicForm::DISPLAY_LEVEL_CLICK_OUT_COUNT == $display_item_key) {
				ReportBasicForm::echoCell("Click Throughs");
			} else if (ReportBasicForm::DISPLAY_LEVEL_CTR == $display_item_key) {
				ReportBasicForm::echoCell("LP CTR");
			} else if (ReportBasicForm::DISPLAY_LEVEL_LEAD_COUNT == $display_item_key) {
				ReportBasicForm::echoCell("Leads");
			} else if (ReportBasicForm::DISPLAY_LEVEL_SU == $display_item_key) {
				ReportBasicForm::echoCell("S/U");
			} else if (ReportBasicForm::DISPLAY_LEVEL_PAYOUT == $display_item_key) {
				ReportBasicForm::echoCell("Payout");
			} else if (ReportBasicForm::DISPLAY_LEVEL_EPC == $display_item_key) {
				ReportBasicForm::echoCell("EPC");
			} else if (ReportBasicForm::DISPLAY_LEVEL_CPC == $display_item_key) {
				ReportBasicForm::echoCell("CPC");
			} else if (ReportBasicForm::DISPLAY_LEVEL_INCOME == $display_item_key) {
				ReportBasicForm::echoCell("Income");
			} else if (ReportBasicForm::DISPLAY_LEVEL_COST == $display_item_key) {
				ReportBasicForm::echoCell("Cost");
			} else if (ReportBasicForm::DISPLAY_LEVEL_NET == $display_item_key) {
				ReportBasicForm::echoCell("Net");
			} else if (ReportBasicForm::DISPLAY_LEVEL_ROI == $display_item_key) {
				ReportBasicForm::echoCell("ROI");
			}
		}
		if ($this->spendLedger?->currencies !== null) {
			ReportBasicForm::echoCell("Currency");
		}

		ReportBasicForm::echoRow();
	}

	/**
	 * Returns the html for an entire row
	 * @return String
	 */
	#[\Override]
    function getRowHtml($row, $tr_class = "")
	{
		// Same decision as every other report surface (and empty() rather than
		// a bare !$_SESSION['publisher'], which raised an undefined-index notice
		// on every non-publisher render).
		$hideDate = \Prosper202\Report\CampaignDataMask::hidden();

		$html_val = "";
		if ($this->getRollupSubTables() && ($row->getDetailId() > 1)) {
			$html_val .= "<tr class=\"" . $tr_class . "\" style=\"display:none;\">";
		} else {
			$html_val .= "<tr class=\"" . $tr_class . "\">";
		}

		$current_detail = $this->getCurrentDetailByKey($row->getDetailId());

		if ($this->getRollupSubTables()) {
			if ($row->getDetailId() != 0 && $row->getDetailId() < count($this->getDetails())) {
				$html_val .= '<td>';
				$html_val .= '<a href="javascript:void(0);" class="rollup_sub_anchor" rel="' . $row->getDetailId() . '_' . $row->getId() . '">
					<img class="icon16" src="/202-img/btnExpand.gif" title="view additional information" />
				</a>';
				$html_val .= '</td>';
			} else {
				$html_val .= '<td></td>';
			}
		}
		foreach ($this->getDisplay() as $display_item_key) {
			if (ReportBasicForm::DISPLAY_LEVEL_TITLE == $display_item_key) {
				$html_val .= "<td class=\"result_main_column_level_" . $row->getDetailId() . "\">";
				$html_val .= $row->getTitle();
				$html_val .= "</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_CLICK_COUNT == $display_item_key) {

				if ($hideDate) {
					$html_val .= "<td>?</td>";
				} else {
					$html_val .= "<td>" . $row->getClicks() . "</td>";
				}
			} else if (ReportBasicForm::DISPLAY_LEVEL_CLICK_OUT_COUNT == $display_item_key) {

				if ($hideDate) {
					$html_val .= "<td>?</td>";
				} else {
					$html_val .= "<td>" . $row->getClickOut() . "</td>";
				}
			} else if (ReportBasicForm::DISPLAY_LEVEL_CTR == $display_item_key) {

				$html_val .= "<td>" . $row->getCtr() . "%</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_LEAD_COUNT == $display_item_key) {

				if ($hideDate) {
					$html_val .= "<td>?</td>";
				} else {
					$html_val .= "<td>" . $row->getLeads() . "</td>";
				}
			} else if (ReportBasicForm::DISPLAY_LEVEL_SU == $display_item_key) {

				$html_val .= "<td>" . round($row->getSu() * 100, 2) . '%' . "</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_PAYOUT == $display_item_key) {

				$html_val .= "<td>" . dollar_format($row->getPayout(), $this->currency) . "</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_EPC == $display_item_key) {
				$html_val .= "<td>"
					. dollar_format($row->getEpc(), $this->currency) .
					"</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_CPC == $display_item_key) {

				$html_val .= "<td>" . dollar_format($row->getCpc(), $this->currency) . "</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_INCOME == $display_item_key) {

				if ($hideDate) {
					$html_val .= '<td class="m-row4">?</td>';
				} else {
					$html_val .= '<td class="m-row4">' . dollar_format($row->getIncome(), $this->currency) . "</td>";
				}
			} else if (ReportBasicForm::DISPLAY_LEVEL_COST == $display_item_key) {

				if ($hideDate) {
					$html_val .= '<td class="m-row4">?</td>';
				} else {
					$html_val .= '<td class="m-row4">' . dollar_format($row->getCost(), $this->currency) . "</td>";
				}
			} else if (ReportBasicForm::DISPLAY_LEVEL_NET == $display_item_key) {

				if ($hideDate) {
					$html_val .= '<td class="m-row_zero">?</td>';
				} else {
					if ($row->getNet() < 0) {
						$html_val .= '<td class="m-row_neg">';
					} else if ($row->getNet() > 0) {
						$html_val .= '<td class="m-row_pos">';
					} else {
						$html_val .= '<td class="m-row_zero">';
					}
					$html_val .= dollar_format($row->getNet(), $this->currency) . '</td>';
				}
			} else if (ReportBasicForm::DISPLAY_LEVEL_ROI == $display_item_key) {

				if ($row->getRoi() < 0) {
					$html_val .= '<td><span class="badge text-bg-danger">';
				} else if ($row->getRoi() > 0) {
					$html_val .= '<td><span class="badge text-bg-success">';
				} else {
					$html_val .= '<td><span class="badge text-bg-secondary">';
				}
				$html_val .= $row->getRoi() . "%</span></td>";
			}
		}

		$html_val .= "</tr>";

		return $html_val;
	}

	/**
	 * Returns the print html for an entire row
	 * @return String
	 */
	#[\Override]
    function getPrintRowHtml($row, $tr_class = "")
	{

		$html_val = "";

		$html_val .= "<tr class=\"" . $tr_class . "\">";
		$current_detail = $this->getCurrentDetailByKey($row->getDetailId());

		foreach ($this->getDisplay() as $display_item_key) {
			if (ReportBasicForm::DISPLAY_LEVEL_TITLE == $display_item_key) {
				$html_val .= "<td class=\"result_main_column_level_" . $row->getDetailId() . "\">";
				$html_val .= $row->getTitle();
				$html_val .= "</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_CLICK_COUNT == $display_item_key) {
				$html_val .= "<td>"
					. $row->getClicks() .
					"</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_CLICK_OUT_COUNT == $display_item_key) {
				$html_val .= "<td>"
					. $row->getClickOut() .
					"</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_CTR == $display_item_key) {
				$html_val .= "<td>"
					. $row->getCtr() .
					"%</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_LEAD_COUNT == $display_item_key) {
				$html_val .= "<td>"
					. $row->getLeads() .
					"</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_SU == $display_item_key) {
				$html_val .= "<td>"
					. round($row->getSu() * 100, 2) . '%' .
					"</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_PAYOUT == $display_item_key) {
				$html_val .= "<td>$"
					. number_format((float)$row->getPayout(), 2) .
					"</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_EPC == $display_item_key) {
				$html_val .= "<td>$"
					. number_format((float)$row->getEpc(), 2) .
					"</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_CPC == $display_item_key) {
				$html_val .= "<td>$"
					. number_format((float)$row->getCpc() * 100, 2) .
					"</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_INCOME == $display_item_key) {
				$html_val .= "<td>$"
					. number_format((float)$row->getIncome(), 2) .
					"</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_COST == $display_item_key) {
				$html_val .= "<td>$"
					. number_format((float)$row->getCost(), 2) .
					"</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_NET == $display_item_key) {
				$html_val .= "<td>$"
					. number_format((float)$row->getNet(), 2) .
					"</td>";
			} else if (ReportBasicForm::DISPLAY_LEVEL_ROI == $display_item_key) {
				$html_val .= "<td>"
					. $row->getRoi() .
					"</td>";
			}
		}

		$html_val .= "</tr>";
		return $html_val;
	}

	/**
	 * Writes the export line for an entire row, and one under it for each
	 * other currency the row earned in ($other), with that income alone.
	 *
	 * @param array{currency: ?string, conversions: int, amount: string}|null $other
	 * @return void
	 */
	function getExportRowHtml($row, ?array $other = null)
	{
		// The account's own symbol; a file in dollars alone keeps the form it always had.
		$split = $this->spendLedger?->currencies !== null;
		$currency = $this->currency;
		$money = static fn (mixed $v): string => match (true) {
			$split && $v === null => '',
			$split || $currency !== 'USD' => (string) dollar_format((float) $v, $currency),
			default => '$' . number_format((float) $v, 2),
		};

		// Same decision as every other report surface (and empty() rather than
		// a bare !$_SESSION['publisher'], which raised an undefined-index notice
		// on every non-publisher render).
		$hideDate = \Prosper202\Report\CampaignDataMask::hidden();

		$current_detail = $this->getCurrentDetailByKey($row->getDetailId());

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_INTERVAL)) {
			ReportBasicForm::echoCell($row->getIntervalId());
			ReportBasicForm::echoCell($row->getFormattedIntervalName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PPC_NETWORK)) {
			ReportBasicForm::echoCell($row->getPpcNetworkId());
			ReportBasicForm::echoCell($row->getPpcNetworkName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PPC_ACCOUNT)) {
			ReportBasicForm::echoCell($row->getPpcAccountId());
			ReportBasicForm::echoCell($row->getPpcAccountName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_AFFILIATE_NETWORK)) {
			ReportBasicForm::echoCell($row->getAffiliateNetworkId());
			ReportBasicForm::echoCell($row->getAffiliateNetworkName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_CAMPAIGN)) {
			ReportBasicForm::echoCell($row->getAffiliateCampaignId());
			ReportBasicForm::echoCell($row->getAffiliateCampaignName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_LANDING_PAGE)) {
			ReportBasicForm::echoCell($row->getLandingPageId());
			ReportBasicForm::echoCell($row->getLandingPageName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_KEYWORD)) {
			ReportBasicForm::echoCell($row->getKeywordId());
			ReportBasicForm::echoCell($row->getKeywordName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_TEXT_AD)) {
			ReportBasicForm::echoCell($row->getTextAdId());
			ReportBasicForm::echoCell($row->getTextAdName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_REFERER)) {
			ReportBasicForm::echoCell($row->getRefererId());
			ReportBasicForm::echoCell($row->getRefererName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_COUNTRY)) {
			ReportBasicForm::echoCell($row->getCountryId());
			ReportBasicForm::echoCell($row->getCountryName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_REGION)) {
			ReportBasicForm::echoCell($row->getRegionId());
			ReportBasicForm::echoCell($row->getRegionName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_CITY)) {
			ReportBasicForm::echoCell($row->getCityId());
			ReportBasicForm::echoCell($row->getCityName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ISP)) {
			ReportBasicForm::echoCell($row->getIspId());
			ReportBasicForm::echoCell($row->getIspName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_DEVICE_NAME)) {
			ReportBasicForm::echoCell($row->getDeviceId());
			ReportBasicForm::echoCell($row->getDeviceName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_DEVICE_TYPE)) {
			ReportBasicForm::echoCell($row->getDeviceId());
			ReportBasicForm::echoCell($row->getTypeName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_BROWSER)) {
			ReportBasicForm::echoCell($row->getBrowserId());
			ReportBasicForm::echoCell($row->getBrowserName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PLATFORM)) {
			ReportBasicForm::echoCell($row->getPlatformId());
			ReportBasicForm::echoCell($row->getPlatformName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_IP)) {
			ReportBasicForm::echoCell($row->getIpId());
			ReportBasicForm::echoCell($row->getIpName());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_CAMPAIGN)) {
			ReportBasicForm::echoCell($row->getUtmCampaign());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_CONTENT)) {
			ReportBasicForm::echoCell($row->getUtmContent());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_MEDIUM)) {
			ReportBasicForm::echoCell($row->getUtmMedium());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_SOURCE)) {
			ReportBasicForm::echoCell($row->getUtmSource());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_UTM_TERM)) {
			ReportBasicForm::echoCell($row->getUtmTerm());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C1)) {
			ReportBasicForm::echoCell($row->getC1Id());
			ReportBasicForm::echoCell($row->getC1());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C2)) {
			ReportBasicForm::echoCell($row->getC2());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C3)) {
			ReportBasicForm::echoCell($row->getC3());
		}
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_C4)) {
			ReportBasicForm::echoCell($row->getC4());
		}
		/*if($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_CUSTOM_VAR_PARAMETER)) {
			ReportBasicForm::echoCell($row->getCustomVariableName());
		}
		if($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_CUSTOM_VAR_VALUE)) {
			ReportBasicForm::echoCell($row->getCustomVariableValue());
		}*/

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ROTATOR)) {
			ReportBasicForm::echoCell($row->getRotatorName());
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ROTATOR_RULE)) {
			ReportBasicForm::echoCell($row->getRuleName());
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_ROTATOR_RULE)) {
			ReportBasicForm::echoCell($row->getRuleRedirectName());
		}

		// The ledger levels select their group keys, not transaction_id or
		// a goal's name column (ReportSummaryForm::ledgerLevelKeys()).
		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_TRANSACTIONS)) {
			ReportBasicForm::echoCell($row->getTransactionKeyLabel());
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_GOAL_SOURCE)) {
			ReportBasicForm::echoCell($row->getGoalSourceKeyLabel());
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_MATCH_METHOD)) {
			ReportBasicForm::echoCell($row->getMatchMethodKeyLabel());
		}

		if ($this->isDetailIdSelected(ReportBasicForm::DETAIL_LEVEL_PUBLISHERS)) {
			ReportBasicForm::echoCell($row->getPublisherIDName());
		}
		foreach ($this->getDisplay() as $display_item_key) {
			if ($other !== null) {
				if ($display_item_key != ReportBasicForm::DISPLAY_LEVEL_TITLE) {
					ReportBasicForm::echoCell($display_item_key == ReportBasicForm::DISPLAY_LEVEL_INCOME ? \Prosper202\Report\AnalyzeDownload::amount($other) : '');
				}
			} else if (ReportBasicForm::DISPLAY_LEVEL_CLICK_COUNT == $display_item_key) {
				if ($hideDate) {
					ReportBasicForm::echoCell('?');
				} else {
					ReportBasicForm::echoCell($row->getClicks());
				}
			} else if (ReportBasicForm::DISPLAY_LEVEL_CLICK_OUT_COUNT == $display_item_key) {
				if ($hideDate) {
					ReportBasicForm::echoCell('?');
				} else {
					ReportBasicForm::echoCell($row->getClickOut());
				}
			} else if (ReportBasicForm::DISPLAY_LEVEL_CTR == $display_item_key) {
				ReportBasicForm::echoCell($row->getCtr());
			} else if (ReportBasicForm::DISPLAY_LEVEL_LEAD_COUNT == $display_item_key) {
				if ($hideDate) {
					ReportBasicForm::echoCell('?');
				} else {
					ReportBasicForm::echoCell($row->getLeads());
				}
			} else if (ReportBasicForm::DISPLAY_LEVEL_SU == $display_item_key) {
				ReportBasicForm::echoCell(round($row->getSu() * 100, 2) . '%');
			} else if (ReportBasicForm::DISPLAY_LEVEL_PAYOUT == $display_item_key) {
				ReportBasicForm::echoCell($money($row->getPayout()));
			} else if (ReportBasicForm::DISPLAY_LEVEL_EPC == $display_item_key) {
				ReportBasicForm::echoCell($money($row->getEpc()));
			} else if (ReportBasicForm::DISPLAY_LEVEL_CPC == $display_item_key) {
				ReportBasicForm::echoCell($money((float)$row->getCpc() * 100));
			} else if (ReportBasicForm::DISPLAY_LEVEL_INCOME == $display_item_key) {
				if ($hideDate) {
					ReportBasicForm::echoCell('?');
				} else {
					ReportBasicForm::echoCell($money($row->getIncome()));
				}
			} else if (ReportBasicForm::DISPLAY_LEVEL_COST == $display_item_key) {
				if ($hideDate) {
					ReportBasicForm::echoCell('?');
				} else {
					ReportBasicForm::echoCell($money($row->getCost()));
				}
			} else if (ReportBasicForm::DISPLAY_LEVEL_NET == $display_item_key) {
				if ($hideDate) {
					ReportBasicForm::echoCell('?');
				} else {
					ReportBasicForm::echoCell($money($row->getNet()));
				}
			} else if (ReportBasicForm::DISPLAY_LEVEL_ROI == $display_item_key) {
				ReportBasicForm::echoCell($row->getRoi());
			}
		}
		if ($split) {
			ReportBasicForm::echoCell($other === null ? $currency : ($other['currency'] ?? 'not recorded'));
		}
		ReportBasicForm::echoRow();
		foreach ($other === null && $split && !$hideDate ? $row->getOtherCurrencies() : [] as $line) {
			$this->getExportRowHtml($row, $line);
		}
	}
}

/**
 * ReportSummaryGroupForm contains methods to total tracking events by advertiser
 * @author Ben Rotz
 */
class ReportSummaryGroupForm extends ReportSummaryTotalForm {}

/**
 * ReportSummaryPpcNetworkForm contains methods to total tracking events by advertiser
 * @author Ben Rotz
 */
class ReportSummaryPpcNetworkForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getPpcNetworkId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getPpcNetworkId();
	}

	/**
	 * Alias for getPpcNetworkName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getPpcNetworkName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Traffic Source]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Traffic Source]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryPpcAccountForm contains methods to total tracking events by advertiser
 * @author Ben Rotz
 */
class ReportSummaryPpcAccountForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getPpcAccountId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getPpcAccountId();
	}

	/**
	 * Alias for getPpcAccountName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getPpcAccountName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Traffic Source Account]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Traffic Source Account]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryAffiliateNetworkForm contains methods to total tracking events by advertiser
 * @author Ben Rotz
 */
class ReportSummaryAffiliateNetworkForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getAffiliateNetworkId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getAffiliateNetworkId();
	}

	/**
	 * Alias for getAffiliateNetworkName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getAffiliateNetworkName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Category]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Category]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryLandingPageForm contains methods to total tracking events by publisher
 * @author Ben Rotz
 */
class ReportSummaryLandingPageForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getLandingPageId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getLandingPageId();
	}

	/**
	 * Alias for getLandingPageName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getLandingPageName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Landing Page]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Landing Page]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryKeywordForm contains methods to total tracking events by publisher
 * @author Ben Rotz
 */
class ReportSummaryKeywordForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getKeywordId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getKeywordId();
	}

	/**
	 * Alias for getKeywordName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getKeywordName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Keyword]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Keyword]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryTextAdForm contains methods to total tracking events by publisher
 * @author Ben Rotz
 */
class ReportSummaryTextAdForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getTextAdId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getTextAdId();
	}

	/**
	 * Alias for getTextAdName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getTextAdName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Text Ad]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Text Ad]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryRefererForm contains methods to total tracking events by publisher
 * @author Ben Rotz
 */
class ReportSummaryRefererForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getRefererId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getRefererId();
	}

	/**
	 * Alias for getRefererName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getRefererName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Referer]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Referer]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryRedirectForm contains methods to total tracking events by publisher
 * @author Ben Rotz
 */
class ReportSummaryRedirectForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getRedirectId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getRedirectId();
	}

	/**
	 * Alias for getRedirectName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getRedirectName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Redirect]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Redirect]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryIpForm contains methods to total tracking events by publisher
 * @author Ben Rotz
 */
class ReportSummaryCountryForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getCountryId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getCountryId();
	}

	/**
	 * Alias for getCountryName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getCountryName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Country]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Country]';
		}
		return $this->getName();
	}
}


/**
 * ReportSummaryIpForm contains methods to total tracking events by publisher
 * @author Ben Rotz
 */
class ReportSummaryRegionForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getCountryId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getRegionId();
	}

	/**
	 * Alias for getCountryName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getRegionName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Region]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Region]';
		}
		return $this->getName();
	}
}


/**
 * ReportSummaryIpForm contains methods to total tracking events by publisher
 * @author Ben Rotz
 */
class ReportSummaryCityForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getCityId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getCityId();
	}

	/**
	 * Alias for getCityName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getCityName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No City]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No City]';
		}
		return $this->getName();
	}
}


/**
 * ReportSummaryIpForm contains methods to total tracking events by publisher
 * @author Ben Rotz
 */
class ReportSummaryIspForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getIspId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getIspId();
	}

	/**
	 * Alias for getIspName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getIspName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Isp]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Isp]';
		}
		return $this->getName();
	}
}


/**
 * ReportSummaryIpForm contains methods to total tracking events by publisher
 * @author Ben Rotz
 */
class ReportSummaryDeviceNameForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getIspId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getDeviceId();
	}

	/**
	 * Alias for getIspName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getDeviceName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Device]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Device]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryIpForm contains methods to total tracking events by publisher
 * @author Ben Rotz
 */
class ReportSummaryDeviceTypeForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getIspId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getTypeId();
	}

	/**
	 * Alias for getIspName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getTypeName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Device Type]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Device Type]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryIpForm contains methods to total tracking events by publisher
 * @author Ben Rotz
 */
class ReportSummaryBrowserForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getIspId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getBrowserId();
	}

	/**
	 * Alias for getIspName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getBrowserName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Browser]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Browser]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryIpForm contains methods to total tracking events by publisher
 * @author Ben Rotz
 */
class ReportSummaryPlatformForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getIspId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getPlatformId();
	}

	/**
	 * Alias for getIspName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getPlatformName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Platform]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Platform]';
		}
		return $this->getName();
	}
}


/**
 * ReportSummaryIpForm contains methods to total tracking events by publisher
 * @author Ben Rotz
 */
class ReportSummaryIpForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getIpId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getIpId();
	}

	/**
	 * Alias for getIpName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getIpName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No IP]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No IP]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryCampaignForm contains methods to get the tracking events for an offer on the payment report form
 * @author Ben Rotz
 */
class ReportSummaryCampaignForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getAffiliateCampaignId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getAffiliateCampaignId();
	}

	/**
	 * Alias for getAffiliateCampaignName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getAffiliateCampaignName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[Advanced Landing Page/Smart Redirector Campaign]';
		}
		return $this->getName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[Landing Page/Smart Redirector Campaign]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryC1Form contains methods to total tracking events by publisher_url_affiliate
 * @author Ben Rotz
 */
class ReportSummaryUtmCampaignForm extends ReportSummaryTotalForm
{
	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getUtmCampaign();
	}

	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getUtmCampaign();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No utm_campaign]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No utm_campaign]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryC1Form contains methods to total tracking events by publisher_url_affiliate
 * @author Ben Rotz
 */
class ReportSummaryUtmContentForm extends ReportSummaryTotalForm
{
	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getUtmContent();
	}

	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getUtmContent();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No utm_content]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No utm_content]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryC1Form contains methods to total tracking events by publisher_url_affiliate
 * @author Ben Rotz
 */
class ReportSummaryUtmMediumForm extends ReportSummaryTotalForm
{
	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getUtmMedium();
	}

	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getUtmMedium();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No utm_medium]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No utm_medium]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryC1Form contains methods to total tracking events by publisher_url_affiliate
 * @author Ben Rotz
 */
class ReportSummaryUtmSourceForm extends ReportSummaryTotalForm
{
	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getUtmSource();
	}

	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getUtmSource();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No utm_source]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No utm_source]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryC1Form contains methods to total tracking events by publisher_url_affiliate
 * @author Ben Rotz
 */
class ReportSummaryUtmTermForm extends ReportSummaryTotalForm
{
	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getUtmTerm();
	}

	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getUtmTerm();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No utm_term]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No utm_term]';
		}
		return $this->getName();
	}
}

class ReportSummaryCustomVarParameterForm extends ReportSummaryTotalForm
{
	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getCustomVariableName();
	}

	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getCustomVariableName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Variable Name]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Variable Name]';
		}
		return $this->getName();
	}
}

class ReportSummaryCustomVarValueForm extends ReportSummaryTotalForm
{
	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getCustomVariableValue();
	}

	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getCustomVariableValue();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Variable]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Variable]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryC1Form contains methods to total tracking events by publisher_url_affiliate
 * @author Ben Rotz
 */
class ReportSummaryC1Form extends ReportSummaryTotalForm
{
	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getC1();
	}

	/**
	 * Alias for getC1
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getC1();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No c1]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No c1]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryC2Form contains methods to get the tracking events for an offer on the payment report form
 * @author Ben Rotz
 */
class ReportSummaryC2Form extends ReportSummaryTotalForm
{
	/**
	 * Alias for getC2
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getC2();
	}

	/**
	 * Alias for getC2
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getC2();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No c2]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No c2]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryC3Form contains methods to group the pay changes
 * @author Ben Rotz
 */
class ReportSummaryC3Form extends ReportSummaryTotalForm
{
	/**
	 * Alias for getC3
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getC3();
	}

	/**
	 * Alias for getC3
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getC3();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No c3]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No c3]';
		}
		return $this->getName();
	}
}

/**
 * ReportSummaryC4Form contains methods to get the tracking events for an account rep on the payment report form
 * @author Ben Rotz
 */
class ReportSummaryC4Form extends ReportSummaryTotalForm
{
	/**
	 * Alias for getC4
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getC4();
	}

	/**
	 * Alias for getC4
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getC4();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No c4]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No c4]';
		}
		return $this->getName();
	}
}

class ReportSummaryRotatorForm extends ReportSummaryTotalForm
{
	/**
	 * Alias for getC4
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getRotatorId();
	}

	/**
	 * Alias for getC4
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getRotatorName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No rotator]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No rotator]';
		}
		return $this->getName();
	}
}

class ReportSummaryRotatorRuleForm extends ReportSummaryTotalForm
{
	/**
	 * Alias for getC4
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getRuleId();
	}

	/**
	 * Alias for getC4
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getRuleName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No rule]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No rotator]';
		}
		return $this->getName();
	}
}

class ReportSummaryRotatorRuleRedirectForm extends ReportSummaryTotalForm
{
	/**
	 * Alias for getC4
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getRuleRedirectId();
	}

	/**
	 * Alias for getC4
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getRuleRedirectName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			//return '[Default redirect1]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[Default redirect2]';
		}
		return $this->getName();
	}
}

class ReportSummaryTransactionsForm extends ReportSummaryTotalForm
{
	/**
	 * The group's key (ReportSummaryForm::ledgerLevelKeys()), which is
	 * what the report's rows are grouped on.
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getTransactionKey();
	}

	/**
	 * The transaction id the key carries, or a bracketed label for the
	 * two groups that have none. Plain text: every renderer escapes it.
	 * @return string
	 */
	#[\Override]
    function getName()
	{
		return $this->getTransactionKeyLabel();
	}

	#[\Override]
    function getTitle()
	{
		return $this->getName();
	}

	#[\Override]
    function getPrintTitle()
	{
		return $this->getName();
	}
}

/**
 * Group Overview's Goal / source level: income by what generated it — each
 * goal (every version of it) or each conversion source — from the ledger's
 * counted rows, as the Transaction ID level is.
 */
class ReportSummaryGoalSourceForm extends ReportSummaryTotalForm
{
	#[\Override]
    function getId()
	{
		return $this->getGoalSourceKey();
	}

	#[\Override]
    function getName()
	{
		return $this->getGoalSourceKeyLabel();
	}

	#[\Override]
    function getTitle()
	{
		return $this->getName();
	}

	#[\Override]
    function getPrintTitle()
	{
		return $this->getName();
	}
}

/**
 * Group Overview's Match method level: income by how each conversion's
 * click was found (Prosper202\Conversion\Ledger\MatchMethod) — a click id
 * the request named, a cookie, the landing page's visitor id, or the
 * visitor's address — from the ledger's counted rows, as the Goal / source
 * level is.
 */
class ReportSummaryMatchMethodForm extends ReportSummaryTotalForm
{
	#[\Override]
    function getId()
	{
		return $this->getMatchMethodKey();
	}

	#[\Override]
    function getName()
	{
		return $this->getMatchMethodKeyLabel();
	}

	#[\Override]
    function getTitle()
	{
		return $this->getName();
	}

	#[\Override]
    function getPrintTitle()
	{
		return $this->getName();
	}
}

class ReportSummaryPublishersForm extends ReportSummaryTotalForm
{
	/**
	 * Alias for getPublisherId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getPublisherId();
	}

	/**
	 * Alias for getPublisherIDName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getPublisherIDName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		if ($this->getName() == '') {
			return '[No Publisher/User]';
		}
		return $this->getName();
	}

	/**
	 * Alias for getName()
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		if ($this->getName() == '') {
			return '[No Publisher/User]';
		}
		return $this->getName();
	}
}



/**
 * ReportSummaryIntervalForm contains methods to total tracking events by interval_id
 * @author Ben Rotz
 */
class ReportSummaryIntervalForm extends ReportSummaryTotalForm
{

	/**
	 * Alias for getIntervalId
	 * @return mixed
	 */
	#[\Override]
    function getId()
	{
		return $this->getIntervalId();
	}

	/**
	 * Alias for getIntervalName
	 * @return mixed
	 */
	#[\Override]
    function getName()
	{
		return $this->getFormattedIntervalName();
	}

	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getTitle()
	{
		return $this->getName();
	}


	/**
	 * Alias
	 * @return mixed
	 */
	#[\Override]
    function getPrintTitle()
	{
		$html = $this->getName();
		return $html;
	}
}

/**
 * ReportSummaryTotalForm contains methods to store the totals for tracking events.  Every daily report form extends this form
 * @author Ben Rotz
 */
class ReportSummaryTotalForm
{
	private $child_array;
	private $ppc_network_id;
	private $ppc_network_name;
	private $ppc_account_id;
	private $ppc_account_name;
	private $affiliate_network_id;
	private $affiliate_network_name;
	private $affiliate_campaign_id;
	private $affiliate_campaign_name;
	private $landing_page_id;
	private $landing_page_name;
	private $keyword_id;
	private $keyword_name;
	private $text_ad_id;
	private $text_ad_name;
	private $referer_id;
	private $referer_name;
	private $redirect_id;
	private $redirect_name;
	private $ip_id;
	private $ip_name;
	private $c1_id;
	private $c1;
	private $c2_id;
	private $c2;
	private $c3_id;
	private $c3;
	private $c4_id;
	private $c4;
	private $utm_campaign;
	private $utm_content;
	private $utm_medium;
	private $utm_source;
	private $utm_term;
	private $interval_id;
	private $interval_name;
	private $formatted_interval_name;
	private $clicks;
	private $leads;
	private $su;
	private $payout;
	private $epc;
	private $cpc;
	private $income;
	private $cost;
	private $net;
	private $roi;
	private $click_out;
	private $sub_id;
	private $conv_id;
	private $transaction_id;
	private $transaction_key;
	private $goal_source_key;
	private $match_method_key;
	private $goal_name;
	private $publisher_name;

	// Missing properties for geographic and device tracking
	private $country_id;
	private $country_name;
	private $region_id;
	private $region_name;
	private $city_id;
	private $city_name;
	private $isp_id;
	private $isp_name;
	private $device_id;
	private $device_name;
	private $type_name;
	private $type_id;
	private $browser_id;
	private $browser_name;
	private $platform_id;
	private $platform_name;
	private $custom_variable_name;
	private $custom_variable_value;
	private $rotator_id;
	private $rotator_name;
	private $rule_id;
	private $rule_name;
	private $rule_redirect_id;
	private $rule_redirect_name;
	private $publisher_id;
	private $total_income;
	private $total_cost;
	private $total_clicks;
	private $total_click_out;
	private $total_leads;

	private $detail_id;
	private $parent_class;

	/** @var array<string, string|int> what this group's rows earned in other currencies, by ClickCurrencies' columns */
	private array $others = [];

	/**
	 * What the group earned in currencies other than the account's, which
	 * its income leaves out.
	 *
	 * @return list<array{currency: ?string, conversions: int, amount: string}>
	 */
	function getOtherCurrencies(): array
	{
		return \Prosper202\DataEngine\ClickCurrencies::others($this->others);
	}

	/** Whether some of the income is in another currency, so that no payout, EPC, net or ROI is known: nothing converts it. */
	private function mixed(): bool
	{
		return \Prosper202\DataEngine\ClickCurrencies::hasMoney($this->getOtherCurrencies());
	}

	/**
	 * Returns the su
	 * @return number
	 */
	function getSu()
	{
		if ($this->getClicks() != 0) {
			return ($this->getLeads() / $this->getClicks());
		} else {
			return 0;
		}
	}

	/**
	 * The payout: income per lead, from this group's own sums, as the Analyze
	 * reports compute it. The query selected one campaign's payout outside
	 * its GROUP BY, which is whichever row the server read first, and a
	 * parent group kept whatever its last child row set.
	 *
	 * @return float|int|null null as in getNet()
	 */
	function getPayout()
	{
		if ($this->mixed()) {
			return null;
		}
		$leads = (float) $this->getLeads();
		if ($leads != 0) {
			return (float) $this->getIncome() / $leads;
		}
		return 0;
	}

	/**
	 * Sets the payout
	 */
	function setPayout($arg0)
	{
		$this->payout = $arg0;
	}

	/**
	 * Income per click.
	 * @return number|null null as in getNet()
	 */
	function getEpc()
	{
		if ($this->mixed()) {
			return null;
		}
		if ($this->getClicks() != 0) {
			return ($this->getIncome() / $this->getClicks());
		} else {
			return 0;
		}
	}

	/**
	 * Returns the su
	 * @return number
	 */
	function getCpc()
	{
		if ($this->getClicks() != 0) {
			return ($this->getCost() / $this->getClicks());
		} else {
			return 0;
		}
	}

	/**
	 * Returns the income 
	 * @return integer
	 */
	function getIncome()
	{
		$counter = 1;
		if (count($this->getChildArray()) > 0) {
			$ret_val = 0;
			foreach ($this->getChildArray() as $child_item) {
				/*if ($counter == 1) {
					$ret_val = $this->total_income;
				} else {
					$ret_val = $child_item->getIncome();
				}

				$counter++;
				*/

				$ret_val += $child_item->getIncome();
			}
			return $ret_val;
		} else {
			return $this->income;
		}
	}

	/**
	 * Sets the income
	 */
	function setIncome($arg0)
	{
		$this->income += $arg0;
	}

	function setTotalIncome($arg0)
	{
		$this->total_income = $arg0;
	}

	/**
	 * Returns the cost 
	 * @return integer
	 */
	function getCost()
	{
		$counter = 1;
		if (count($this->getChildArray()) > 0) {
			$ret_val = 0;
			foreach ($this->getChildArray() as $child_item) {
				/*if ($counter == 1) {
					$ret_val = $this->total_cost;
				} else {
					$ret_val = $child_item->getCost();
				}

				$counter++;
				*/
				$ret_val += $child_item->getCost();
			}
			return $ret_val;
		} else {
			return $this->cost;
		}
	}

	/**
	 * Sets the cost
	 */
	function setCost($arg0)
	{
		$this->cost += $arg0;
	}

	function setTotalCost($arg0)
	{
		$this->total_cost = $arg0;
	}

	/**
	 * Income less cost.
	 * @return number|null null when some of the income is in another currency
	 */
	function getNet()
	{
		if ($this->mixed()) {
			return null;
		}
		return ($this->getIncome() - $this->getCost());
	}

	/**
	 * Net per cost, in percent.
	 * @return number|null null as in getNet()
	 */
	function getRoi()
	{
		if ($this->mixed()) {
			return null;
		}
		$cost = (float) $this->getCost();
		if ($cost != 0.0) {
			return round((float) $this->getNet() / $cost * 100);
		} else {
			return 0;
		}
	}

	/**
	 * Returns the ppc_network_id
	 * @return integer
	 */
	function getPpcNetworkId()
	{
		if (is_null($this->ppc_network_id)) {
			$this->ppc_network_id = 0;
		}
		return $this->ppc_network_id;
	}

	/**
	 * Sets the ppc_network_id
	 */
	function setPpcNetworkId($arg0)
	{
		$this->ppc_network_id = $arg0;
	}

	/**
	 * Returns the ppc_network_name
	 * @return string
	 */
	function getPpcNetworkName()
	{
		if (is_null($this->ppc_network_name)) {
			$this->ppc_network_name = "";
		}
		return $this->ppc_network_name;
	}

	/**
	 * Sets the ppc_network_name
	 */
	function setPpcNetworkName($arg0)
	{
		$this->ppc_network_name = $arg0;
	}

	/**
	 * Returns the ppc_account_id
	 * @return integer
	 */
	function getPpcAccountId()
	{
		if (is_null($this->ppc_account_id)) {
			$this->ppc_account_id = 0;
		}
		return $this->ppc_account_id;
	}

	/**
	 * Sets the ppc_account_id
	 */
	function setPpcAccountId($arg0)
	{
		$this->ppc_account_id = $arg0;
	}

	/**
	 * Returns the ppc_account_name
	 * @return string
	 */
	function getPpcAccountName()
	{
		if (is_null($this->ppc_account_name)) {
			$this->ppc_account_name = "";
		}
		return $this->ppc_account_name;
	}

	/**
	 * Sets the ppc_account_name
	 */
	function setPpcAccountName($arg0)
	{
		$this->ppc_account_name = $arg0;
	}

	/**
	 * Returns the affiliate_network_id
	 * @return integer
	 */
	function getAffiliateNetworkId()
	{
		if (is_null($this->affiliate_network_id)) {
			$this->affiliate_network_id = 0;
		}
		return $this->affiliate_network_id;
	}

	/**
	 * Sets the affiliate_network_id
	 */
	function setAffiliateNetworkId($arg0)
	{
		$this->affiliate_network_id = $arg0;
	}

	/**
	 * Returns the affiliate_network_name
	 * @return string
	 */
	function getAffiliateNetworkName()
	{
		if (is_null($this->affiliate_network_name)) {
			$this->affiliate_network_name = "";
		}
		return $this->affiliate_network_name;
	}

	/**
	 * Sets the affiliate_network_name
	 */
	function setAffiliateNetworkName($arg0)
	{
		$this->affiliate_network_name = $arg0;
	}

	/**
	 * Returns the landing_page_id
	 * @return integer
	 */
	function getLandingPageId()
	{
		if (is_null($this->landing_page_id)) {
			$this->landing_page_id = 0;
		}
		return $this->landing_page_id;
	}

	/**
	 * Sets the landing_page_id
	 */
	function setLandingPageId($arg0)
	{
		$this->landing_page_id = $arg0;
	}

	/**
	 * Returns the landing_page_name
	 * @return string
	 */
	function getLandingPageName()
	{
		if (is_null($this->landing_page_name)) {
			$this->landing_page_name = "";
		}
		return $this->landing_page_name;
	}

	/**
	 * Sets the landing_page_name
	 */
	function setLandingPageName($arg0)
	{
		$this->landing_page_name = $arg0;
	}

	/**
	 * Returns the keyword_id
	 * @return integer
	 */
	function getKeywordId()
	{
		if (is_null($this->keyword_id)) {
			$this->keyword_id = 0;
		}
		return $this->keyword_id;
	}

	/**
	 * Sets the keyword_id
	 */
	function setKeywordId($arg0)
	{
		$this->keyword_id = $arg0;
	}

	/**
	 * Returns the keyword_name
	 * @return string
	 */
	function getKeywordName()
	{
		if (is_null($this->keyword_name)) {
			$this->keyword_name = "";
		}
		return $this->keyword_name;
	}

	/**
	 * Sets the keyword_name
	 */
	function setKeywordName($arg0)
	{
		$this->keyword_name = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	/**
	 * Returns the text_ad_id
	 * @return integer
	 */
	function getTextAdId()
	{
		if (is_null($this->text_ad_id)) {
			$this->text_ad_id = 0;
		}
		return $this->text_ad_id;
	}

	/**
	 * Sets the text_ad_id
	 */
	function setTextAdId($arg0)
	{
		$this->text_ad_id = $arg0;
	}

	/**
	 * Returns the text_ad_name
	 * @return string
	 */
	function getTextAdName()
	{
		if (is_null($this->text_ad_name)) {
			$this->text_ad_name = "";
		}
		return $this->text_ad_name;
	}

	/**
	 * Sets the text_ad_name
	 */
	function setTextAdName($arg0)
	{
		$this->text_ad_name = $arg0;
	}

	/**
	 * Returns the referer_id
	 * @return integer
	 */
	function getRefererId()
	{
		if (is_null($this->referer_id)) {
			$this->referer_id = 0;
		}
		return $this->referer_id;
	}

	/**
	 * Sets the referer_id
	 */
	function setRefererId($arg0)
	{
		$this->referer_id = $arg0;
	}

	/**
	 * Returns the referer_name
	 * @return string
	 */
	function getRefererName()
	{
		if (is_null($this->referer_name)) {
			$this->referer_name = "";
		}
		return $this->referer_name;
	}

	/**
	 * Sets the referer_name
	 */
	function setRefererName($arg0)
	{
		$this->referer_name = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	/**
	 * Returns the redirect_id
	 * @return integer
	 */
	function getRedirectId()
	{
		if (is_null($this->redirect_id)) {
			$this->redirect_id = 0;
		}
		return $this->redirect_id;
	}

	/**
	 * Sets the redirect_id
	 */
	function setRedirectId($arg0)
	{
		$this->redirect_id = $arg0;
	}

	/**
	 * Returns the redirect_name
	 * @return string
	 */
	function getRedirectName()
	{
		if (is_null($this->redirect_name)) {
			$this->redirect_name = "";
		}
		return $this->redirect_name;
	}

	/**
	 * Sets the redirect_name
	 */
	function setRedirectName($arg0)
	{
		$this->redirect_name = $arg0;
	}

	/**
	 * Returns the country_id
	 * @return integer
	 */
	function getCountryId()
	{
		if (is_null($this->country_id)) {
			$this->country_id = 0;
		}
		return $this->country_id;
	}

	/**
	 * Sets the country_id
	 */
	function setCountryId($arg0)
	{
		$this->country_id = $arg0;
	}

	/**
	 * Returns the country_name
	 * @return string
	 */
	function getCountryName()
	{
		if (is_null($this->country_name)) {
			$this->country_name = "";
		}
		return $this->country_name;
	}

	/**
	 * Sets the country_name
	 */
	function setCountryName($arg0)
	{
		$this->country_name = $arg0;
	}

	/**
	 * Returns the country_id
	 * @return integer
	 */
	function getRegionId()
	{
		if (is_null($this->region_id)) {
			$this->region_id = 0;
		}
		return $this->region_id;
	}

	/**
	 * Sets the country_id
	 */
	function setRegionId($arg0)
	{
		$this->region_id = $arg0;
	}

	/**
	 * Returns the country_name
	 * @return string
	 */
	function getRegionName()
	{
		if (is_null($this->region_name)) {
			$this->region_name = "";
		}
		return $this->region_name;
	}

	/**
	 * Sets the country_name
	 */
	function setRegionName($arg0)
	{
		$this->region_name = $arg0;
	}


	/**
	 * Returns the city_id
	 * @return integer
	 */
	function getCityId()
	{
		if (is_null($this->city_id)) {
			$this->city_id = 0;
		}
		return $this->city_id;
	}

	/**
	 * Sets the city_id
	 */
	function setCityId($arg0)
	{
		$this->city_id = $arg0;
	}

	/**
	 * Returns the city_name
	 * @return string
	 */
	function getCityName()
	{
		if (is_null($this->city_name)) {
			$this->city_name = "";
		}
		return $this->city_name;
	}

	/**
	 * Sets the country_name
	 */
	function setCityName($arg0)
	{
		$this->city_name = $arg0;
	}


	/**
	 * Returns the isp_id
	 * @return integer
	 */
	function getIspId()
	{
		if (is_null($this->isp_id)) {
			$this->isp_id = 0;
		}
		return $this->isp_id;
	}

	/**
	 * Sets the city_id
	 */
	function setIspId($arg0)
	{
		$this->isp_id = $arg0;
	}

	/**
	 * Returns the city_name
	 * @return string
	 */
	function getIspName()
	{
		if (is_null($this->isp_name)) {
			$this->isp_name = "";
		}
		return $this->isp_name;
	}

	/**
	 * Sets the country_name
	 */
	function setIspName($arg0)
	{
		$this->isp_name = $arg0;
	}


	/**
	 * Returns the isp_id
	 * @return integer
	 */
	function getDeviceId()
	{
		if (is_null($this->device_id)) {
			$this->device_id = 0;
		}
		return $this->device_id;
	}

	/**
	 * Sets the city_id
	 */
	function setDeviceId($arg0)
	{
		$this->device_id = $arg0;
	}

	/**
	 * Returns the city_name
	 * @return string
	 */
	function getDeviceName()
	{
		if (is_null($this->device_name)) {
			$this->device_name = "";
		}
		return $this->device_name;
	}

	/**
	 * Sets the country_name
	 */
	function setDeviceName($arg0)
	{
		$this->device_name = $arg0;
	}

	/**
	 * Returns the city_name
	 * @return string
	 */
	function getTypeName()
	{
		if (is_null($this->type_name)) {
			$this->type_name = "";
		}
		return $this->type_name;
	}

	/**
	 * Sets the country_name
	 */
	function setTypeName($arg0)
	{
		$this->type_name = $arg0;
	}

	function getTypeId()
	{
		if (is_null($this->type_id)) {
			$this->type_id = 0;
		}
		return $this->type_id;
	}

	/**
	 * Sets the city_id
	 */
	function setTypeId($arg0)
	{
		$this->type_id = $arg0;
	}

	/**
	 * Returns the isp_id
	 * @return integer
	 */
	function getBrowserId()
	{
		if (is_null($this->browser_id)) {
			$this->browser_id = 0;
		}
		return $this->browser_id;
	}

	/**
	 * Sets the city_id
	 */
	function setBrowserId($arg0)
	{
		$this->browser_id = $arg0;
	}

	/**
	 * Returns the city_name
	 * @return string
	 */
	function getBrowserName()
	{
		if (is_null($this->browser_name)) {
			$this->browser_name = "";
		}
		return $this->browser_name;
	}

	/**
	 * Sets the country_name
	 */
	function setBrowserName($arg0)
	{
		$this->browser_name = $arg0;
	}



	/**
	 * Returns the platform_id
	 * @return integer
	 */
	function getPlatformId()
	{
		if (is_null($this->platform_id)) {
			$this->platform_id = 0;
		}
		return $this->platform_id;
	}

	/**
	 * Sets the platform_id
	 */
	function setPlatformId($arg0)
	{
		$this->platform_id = $arg0;
	}

	/**
	 * Returns the city_name
	 * @return string
	 */
	function getPlatformName()
	{
		if (is_null($this->platform_name)) {
			$this->platform_name = "";
		}
		return $this->platform_name;
	}

	/**
	 * Sets the country_name
	 */
	function setPlatformName($arg0)
	{
		$this->platform_name = $arg0;
	}



	/**
	 * Returns the ip_id
	 * @return integer
	 */
	function getIpId()
	{
		if (is_null($this->ip_id)) {
			$this->ip_id = 0;
		}
		return $this->ip_id;
	}

	/**
	 * Sets the ip_id
	 */
	function setIpId($arg0)
	{
		$this->ip_id = $arg0;
	}

	/**
	 * Returns the ip_name
	 * @return string
	 */
	function getIpName()
	{
		if (is_null($this->ip_name)) {
			$this->ip_name = "";
		}
		return $this->ip_name;
	}

	/**
	 * Sets the ip_name
	 */
	function setIpName($arg0)
	{
		$this->ip_name = $arg0;
	}

	/**
	 * Returns the affiliate_campaign_id
	 * @return integer
	 */
	function getAffiliateCampaignId()
	{
		if (is_null($this->affiliate_campaign_id)) {
			$this->affiliate_campaign_id = 0;
		}
		return $this->affiliate_campaign_id;
	}

	/**
	 * Sets the affiliate_campaign_id
	 */
	function setAffiliateCampaignId($arg0)
	{
		$this->affiliate_campaign_id = $arg0;
	}

	/**
	 * Returns the affiliate_campaign_name
	 * @return string
	 */
	function getAffiliateCampaignName()
	{
		if (is_null($this->affiliate_campaign_name)) {
			$this->affiliate_campaign_name = "";
		}
		return $this->affiliate_campaign_name;
	}

	/**
	 * Sets the affiliate_campaign_name
	 */
	function setAffiliateCampaignName($arg0)
	{
		$this->affiliate_campaign_name = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	/**
	 * Returns the c1
	 * @return string
	 */
	function getUtmCampaign()
	{
		if (is_null($this->utm_campaign)) {
			$this->utm_campaign = "";
		}
		return $this->utm_campaign;
	}

	/**
	 * Sets the c1
	 */
	function setUtmCampaign($arg0)
	{
		$this->utm_campaign = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	/**
	 * Returns the c1
	 * @return string
	 */
	function getUtmContent()
	{
		if (is_null($this->utm_content)) {
			$this->utm_content = "";
		}
		return $this->utm_content;
	}

	/**
	 * Sets the c1
	 */
	function setUtmContent($arg0)
	{
		$this->utm_content = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	/**
	 * Returns the c1
	 * @return string
	 */
	function getUtmMedium()
	{
		if (is_null($this->utm_medium)) {
			$this->utm_medium = "";
		}
		return $this->utm_medium;
	}

	/**
	 * Sets the c1
	 */
	function setUtmMedium($arg0)
	{
		$this->utm_medium = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	/**
	 * Returns the c1
	 * @return string
	 */
	function getUtmSource()
	{
		if (is_null($this->utm_source)) {
			$this->utm_source = "";
		}
		return $this->utm_source;
	}

	/**
	 * Sets the c1
	 */
	function setUtmSource($arg0)
	{
		$this->utm_source = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	/**
	 * Returns the c1
	 * @return string
	 */
	function getUtmTerm()
	{
		if (is_null($this->utm_term)) {
			$this->utm_term = "";
		}
		return $this->utm_term;
	}

	/**
	 * Sets the c1
	 */
	function setUtmTerm($arg0)
	{
		$this->utm_term = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	function getCustomVariableName()
	{
		if (is_null($this->custom_variable_name)) {
			$this->custom_variable_name = "";
		}
		return $this->custom_variable_name;
	}


	function setCustomVariableName($arg0)
	{
		$this->custom_variable_name = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	function getCustomVariableValue()
	{
		if (is_null($this->custom_variable_value)) {
			$this->custom_variable_value = "";
		}
		return $this->custom_variable_value;
	}


	function setCustomVariableValue($arg0)
	{
		$this->custom_variable_value = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}



	/**
	 * Returns the c1_id
	 * @return integer
	 */
	function getC1Id()
	{
		if (is_null($this->c1_id)) {
			$this->c1_id = 0;
		}
		return $this->c1_id;
	}

	/**
	 * Sets the c1_id
	 */
	function setC1Id($arg0)
	{
		$this->c1_id = $arg0;
	}

	/**
	 * Returns the c1
	 * @return string
	 */
	function getC1()
	{
		if (is_null($this->c1)) {
			$this->c1 = '';
		}
		return $this->c1;
	}

	/**
	 * Sets the c1
	 */
	function setC1($arg0)
	{
		$this->c1 = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	/**
	 * Returns the c2_id
	 * @return integer
	 */
	function getC2Id()
	{
		if (is_null($this->c2_id) || $this->c2_id == '') {
			$this->c2_id = 0;
		}
		return $this->c2_id;
	}

	/**
	 * Sets the c2_id
	 */
	function setC2Id($arg0)
	{
		$this->c2_id = $arg0;
	}

	/**
	 * Returns the c2
	 * @return string
	 */
	function getC2()
	{
		if (is_null($this->c2) || $this->c2 == '') {
			$this->c2 = '';
		}
		return $this->c2;
	}

	/**
	 * Sets the c2
	 */
	function setC2($arg0)
	{
		$this->c2 = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	/**
	 * Returns the c3_id
	 * @return integer
	 */
	function getC3Id()
	{
		if (is_null($this->c3_id) || $this->c3_id == '') {
			$this->c3_id = 0;
		}
		return $this->c3_id;
	}

	/**
	 * Sets the c3_id
	 */
	function setC3Id($arg0)
	{
		$this->c3_id = $arg0;
	}

	/**
	 * Returns the c4_id
	 * @return integer
	 */
	function getC4Id()
	{
		if (is_null($this->c4_id) || $this->c4_id == '') {
			$this->c4_id = 0;
		}
		return $this->c4_id;
	}

	/**
	 * Sets the c4_id
	 */
	function setC4Id($arg0)
	{
		$this->c4_id = $arg0;
	}

	/**
	 * Returns the c3
	 * @return string
	 */
	function getC3()
	{
		if (is_null($this->c3)) {
			$this->c3 = '';
		}
		return $this->c3;
	}

	/**
	 * Sets the c3
	 */
	function setC3($arg0)
	{
		$this->c3 = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	/**
	 * Returns the c4
	 * @return string
	 */
	function getC4()
	{
		if (is_null($this->c4)) {
			$this->c4 = '';
		}
		return $this->c4;
	}

	/**
	 * Sets the c4
	 */
	function setC4($arg0)
	{
		$this->c4 = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	/**
	 * Sets the c4
	 */
	function setRotatorId($arg0)
	{
		$this->rotator_id = $arg0;
	}

	function setRotatorName($arg0)
	{
		$this->rotator_name = $arg0;
	}

	/**
	 * Returns the c4
	 * @return string
	 */
	function getRotatorName()
	{
		if (is_null($this->rotator_name)) {
			$this->rotator_name = '';
		}
		return $this->rotator_name;
	}

	function getRotatorId()
	{
		if (is_null($this->rotator_id)) {
			$this->rotator_id = '';
		}
		return $this->rotator_id;
	}

	/**
	 * Sets the c4
	 */
	function setRuleId($arg0)
	{
		$this->rule_id = $arg0;
	}

	function setRuleName($arg0)
	{
		$this->rule_name = $arg0;
	}

	/**
	 * Returns the c4
	 * @return string
	 */
	function getRuleName()
	{
		if (is_null($this->rule_name)) {
			$this->rule_name = '';
		}
		return $this->rule_name;
	}

	function getRuleId()
	{
		if (is_null($this->rule_id)) {
			$this->rule_id = '';
		}
		return $this->rule_id;
	}


	/**
	 * Returns the Rule redirect ID
	 */
	function setRuleRedirectId($arg0)
	{
		$this->rule_redirect_id = $arg0;
	}

	function setRuleRedirectName($arg0)
	{
		$this->rule_redirect_name = $arg0;
	}

	/**
	 * Returns the Rule Redirect Name
	 * @return string
	 */
	function getRuleRedirectName()
	{
		if (($this->rule_redirect_name == '')) {
			//$this->rule_redirect_name = '[Default redirect]';
		}
		return $this->rule_redirect_name;
	}

	function getRuleRedirectId()
	{
		if (is_null($this->rule_redirect_id)) {
			$this->rule_redirect_id = '';
		}
		return $this->rule_redirect_id;
	}

	/**
	 * Returns the Transaction ID Name
	 * @return string
	 */
	function getTransactionIDName()
	{
		if (is_null($this->transaction_id)) {
			$this->transaction_id = '[No Transaction ID]';
		}
		return $this->transaction_id;
	}

	function setPublisherName($arg0)
	{
		//ump($arg0);
		return $this->publisher_name = $arg0;
	}

	function getPublisherIDName()
	{
		if (is_null($this->publisher_name)) {
			$this->publisher_name = '[No Publisher/User]';
		}
		return $this->publisher_name;
	}

	function setPublisherId($arg0)
	{
		$this->publisher_id = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	function getConvId()
	{
		return $this->conv_id;
	}

	function setConvId($arg0)
	{
		$this->conv_id = $arg0;
	}

	function getSubId()
	{
		return $this->sub_id;
	}

	function setSubId($arg0)
	{
		$this->sub_id = $arg0;
	}

	function getTransactionKey()
	{
		return $this->transaction_key;
	}

	function setTransactionKey($arg0)
	{
		$this->transaction_key = (string) $arg0;
	}

	function getGoalSourceKey()
	{
		return $this->goal_source_key;
	}

	function setGoalSourceKey($arg0)
	{
		$this->goal_source_key = (string) $arg0;
	}

	function getMatchMethodKey()
	{
		return $this->match_method_key;
	}

	function setMatchMethodKey($arg0)
	{
		$this->match_method_key = (string) $arg0;
	}

	function getGoalName()
	{
		return $this->goal_name;
	}

	/**
	 * The Transaction ID level's label for this row's key
	 * (ReportSummaryForm::ledgerLevelKeys()): the transaction id it carries,
	 * or a bracketed label for the two groups that have none. Read by the
	 * level's own form and by the download, which labels every leaf row.
	 * Plain text: every renderer escapes it.
	 */
	function getTransactionKeyLabel(): string
	{
		$key = (string) $this->getTransactionKey();
		if (str_starts_with($key, 't:')) {
			$id = hex2bin(substr($key, 2));
			return $id === false ? '[Unreadable transaction ID]' : $id;
		}
		if ($key === 'n') {
			return '[Not converted]';
		}
		return '[No transaction ID]';
	}

	/**
	 * The Goal / source level's label for this row's key: the goal's name,
	 * or the conversion source's. Read as getTransactionKeyLabel() is.
	 */
	function getGoalSourceKeyLabel(): string
	{
		$key = (string) $this->getGoalSourceKey();
		if (str_starts_with($key, 'g:')) {
			$name = (string) $this->getGoalName();
			return 'Goal: ' . ($name !== '' ? $name : '#' . substr($key, 2) . ' (not found)');
		}
		if (str_starts_with($key, 's:')) {
			$source = \Prosper202\Conversion\Ledger\ConversionSource::tryFrom(substr($key, 2));
			return $source !== null ? $source->label() : substr($key, 2);
		}
		return '[Not converted]';
	}

	/**
	 * The Match method level's label for this row's key: how the click of
	 * the conversions in it was found. Read as getTransactionKeyLabel() is.
	 */
	function getMatchMethodKeyLabel(): string
	{
		$key = (string) $this->getMatchMethodKey();
		if (str_starts_with($key, 'm:')) {
			$method = \Prosper202\Conversion\Ledger\MatchMethod::tryFrom(substr($key, 2));
			return $method !== null ? $method->label() : substr($key, 2);
		}
		return '[Not converted]';
	}

	function setGoalName($arg0)
	{
		$this->goal_name = $arg0 === null ? null : (string) $arg0;
	}

	function getTransactionId()
	{
		if (is_null($this->transaction_id)) {
			$this->transaction_id = 0;
		}
		return $this->transaction_id;
	}

	function setTransactionId($arg0)
	{
		$this->transaction_id = htmlspecialchars((string) $arg0, ENT_QUOTES);
	}

	function getPublisherId()
	{
		return $this->publisher_id;
	}



	/**
	 * Returns the interval_id
	 * @return integer
	 */
	function getIntervalId()
	{
		if (is_null($this->interval_id)) {
			$this->interval_id = 0;
		}
		return $this->interval_id;
	}

	/**
	 * Sets the interval_id
	 */
	function setIntervalId($arg0)
	{
		$this->interval_id = $arg0;
	}


	/**
	 * Returns the formatted interval_name
	 * @return string
	 */
	function getFormattedIntervalName()
	{
		if (is_null($this->formatted_interval_name)) {
			$this->formatted_interval_name = '';
			$reportParams = $this->getReportParameters();
			$detailInterval = is_object($reportParams) ? $reportParams->getDetailInterval() : 0;

			if ((int)$detailInterval == (int)ReportBasicForm::DETAIL_INTERVAL_DAY) {
				$this->formatted_interval_name .= date("m/d/Y", strtotime($this->getIntervalName()));
			} else if ((int)$detailInterval == (int)ReportBasicForm::DETAIL_INTERVAL_WEEK) {
				$interval_timestamp = strtotime($this->getIntervalName());
				if ($interval_timestamp === false) {
					$interval_timestamp = time(); // Fallback to current time if conversion fails
				}
				$start_of_week = ReportBasicForm::getWeekStart($interval_timestamp);
				$end_of_week = ReportBasicForm::getWeekEnd($interval_timestamp);

				$startDate = $reportParams->getStartDate();
				$start_date_timestamp = strtotime((string)$startDate);
				if ($start_date_timestamp !== false && $start_of_week < $start_date_timestamp) {
					$start_of_week = $start_date_timestamp;
				}

				$endDate = $reportParams->getEndDate();
				$end_date_timestamp = strtotime((string)$endDate);
				if ($end_date_timestamp !== false && $end_of_week > $end_date_timestamp) {
					$end_of_week = $end_date_timestamp;
				}
				$this->formatted_interval_name .= date("m/d/Y", $start_of_week) . '-' . date("m/d/Y", $end_of_week);
			} else if ((int)$detailInterval == (int)ReportBasicForm::DETAIL_INTERVAL_MONTH) {
				$interval_name = $this->getIntervalName();
				$interval_time = strtotime((string)$interval_name);
				if ($interval_time === false) {
					$interval_time = time(); // Fallback to current time if conversion fails
				}

				$start_of_month = ReportBasicForm::getMonthStart($interval_time);
				$end_of_month = ReportBasicForm::getMonthEnd($interval_time);

				$startDate = $reportParams->getStartDate();
				$start_date_timestamp = strtotime((string)$startDate);
				if ($start_date_timestamp !== false && $start_of_month < $start_date_timestamp) {
					$start_of_month = $start_date_timestamp;
				}

				$endDate = $reportParams->getEndDate();
				$end_date_timestamp = strtotime((string)$endDate);
				if ($end_date_timestamp !== false && $end_of_month > $end_date_timestamp) {
					$end_of_month = $end_date_timestamp;
				}
				$this->formatted_interval_name .= date("m/d/Y", $start_of_month) . '-' . date("m/d/Y", $end_of_month);
			}
		}
		return $this->formatted_interval_name;
	}

	/**
	 * Returns the interval_name
	 * @return string
	 */
	function getIntervalName()
	{
		if (is_null($this->interval_name)) {
			$this->interval_name = "";
		}
		return $this->interval_name;
	}

	/**
	 * Sets the interval_name
	 */
	function setIntervalName($arg0)
	{
		$this->interval_name = $arg0;
	}

	/**
	 * Returns the detail_id
	 * @return integer
	 */
	function getDetailId()
	{
		if (is_null($this->detail_id)) {
			$this->detail_id = 0;
		}
		return $this->detail_id;
	}

	/**
	 * Sets the detail_id
	 */
	function setDetailId($arg0)
	{
		$this->detail_id = $arg0;
	}

	/**
	 * Returns the child_array
	 * @return array
	 */
	function getChildArrayBySort()
	{
		$reportParams = $this->getReportParameters();
		$child_sort = is_object($reportParams) ? $reportParams->getDetailsSortByKey($this->getDetailId()) : 0;
		if (is_null($this->child_array)) {
			$this->child_array = [];
		}

		if ($child_sort == ReportBasicForm::SORT_ROI) {
			usort($this->child_array, $this->roiSort(...));
		} else if ($child_sort == ReportBasicForm::SORT_NET) {
			usort($this->child_array, $this->netSort(...));
		} else if ($child_sort == ReportBasicForm::SORT_COST) {
			usort($this->child_array, $this->costSort(...));
		} else if ($child_sort == ReportBasicForm::SORT_INCOME) {
			usort($this->child_array, $this->incomeSort(...));
		} else if ($child_sort == ReportBasicForm::SORT_CPC) {
			usort($this->child_array, $this->cpcSort(...));
		} else if ($child_sort == ReportBasicForm::SORT_EPC) {
			usort($this->child_array, $this->epcSort(...));
		} else if ($child_sort == ReportBasicForm::SORT_PAYOUT) {
			usort($this->child_array, $this->payoutSort(...));
		} else if ($child_sort == ReportBasicForm::SORT_SU) {
			usort($this->child_array, $this->suSort(...));
		} else if ($child_sort == ReportBasicForm::SORT_LEAD) {
			usort($this->child_array, $this->leadSort(...));
		} else if ($child_sort == ReportBasicForm::SORT_CLICK) {
			usort($this->child_array, $this->clickSort(...));
		} else {
			usort($this->child_array, $this->nameSort(...));
		}
		return $this->child_array;
	}

	static function nameSort($a, $b)
	{
		$aRev = $a->getName();
		$bRev = $b->getName();
		return (strcasecmp((string) $aRev, (string) $bRev));
	}

	static function roiSort($a, $b)
	{
		$aRev = $a->getRoi();
		$bRev = $b->getRoi();
        return $bRev <=> $aRev;
	}

	static function netSort($a, $b)
	{
		$aRev = $a->getNet();
		$bRev = $b->getNet();
        return $bRev <=> $aRev;
	}

	static function costSort($a, $b)
	{
		$aRev = $a->getCost();
		$bRev = $b->getCost();
        return $bRev <=> $aRev;
	}

	static function incomeSort($a, $b)
	{
		$aRev = $a->getIncome();
		$bRev = $b->getIncome();
        return $bRev <=> $aRev;
	}

	static function cpcSort($a, $b)
	{
		$aRev = $a->getCpc();
		$bRev = $b->getCpc();
        return $bRev <=> $aRev;
	}

	static function epcSort($a, $b)
	{
		$aRev = $a->getEpc();
		$bRev = $b->getEpc();
        return $bRev <=> $aRev;
	}

	static function payoutSort($a, $b)
	{
		$aRev = $a->getPayout();
		$bRev = $b->getPayout();
        return $bRev <=> $aRev;
	}

	static function suSort($a, $b)
	{
		$aRev = $a->getSu();
		$bRev = $b->getSu();
        return $bRev <=> $aRev;
	}

	static function leadSort($a, $b)
	{
		$aRev = $a->getLeads();
		$bRev = $b->getLeads();
        return $bRev <=> $aRev;
	}

	static function clickSort($a, $b)
	{
		$aClick = $a->getClicks();
		$bClick = $b->getClicks();
        return $bClick <=> $aClick;
	}

	/**
	 * Returns the child_array
	 * @return array
	 */
	function getChildArray()
	{
		if (is_null($this->child_array)) {
			$this->child_array = [];
		}
		return $this->child_array;
	}

	/**
	 * Sets the child_array
	 */
	function setChildArray($arg0)
	{
		$this->child_array = $arg0;
	}

	/**
	 * Populates this form
	 * @param $arg0
	 */
	function populate($arg0)
	{
		if (is_array($arg0)) {
			$this->others = \Prosper202\DataEngine\ClickCurrencies::add($this->others, $arg0);

			// Attempt to populate the form
			foreach (\Prosper202\DataEngine\ClickCurrencies::withoutColumns($arg0) as $key => $value) {
				if (is_array($value)) {
					$entry = preg_replace_callback("/_([a-zA-Z0-9])/", fn($m) => strtoupper((string) $m[1]), (string) $key);
					if (is_callable([$this, 'add' . ucfirst((string) $entry)])) {

						foreach ($value as $key2 => $value1) {
							if (is_string($value1)) {
								$this->{'add' . ucfirst((string) $entry)}(trim($value1), $key2);
							} else {
								$this->{'add' . ucfirst((string) $entry)}($value1, $key2);
							}
						}
					} else {
						$entry = preg_replace_callback("/_([a-zA-Z0-9])/", fn($m) => strtoupper((string) $m[1]), (string) $key);
							if (is_callable([$this, 'set' . ucfirst((string) $entry)])) {
								$this->{'set' . ucfirst((string) $entry)}($value);
							}
					}
				} else {

					$entry = preg_replace_callback("/_([a-zA-Z0-9])/", fn($m) => strtoupper((string) $m[1]), (string) $key);
					if (is_callable([$this, 'set' . ucfirst((string) $entry)])) {

						if (is_string($value)) {
							$this->{'set' . ucfirst((string) $entry)}(trim($value));
						} else {
							$this->{'set' . ucfirst((string) $entry)}($value);
						}
						} else {
							if (is_string($value)) {
								$this->__set($entry, trim($value));
							} else {
								$this->__set($entry, $value);
							}
					}
				}
			}
		} // End is_array($arg0)

		if ($this->getChildKey() != "") {

			//   return;
			if (array_key_exists($this->getChildKey(), $arg0)) {

				$tmp_array = $this->getChildArray();

				$index = (!is_null($arg0[$this->getChildKey()])) ? $arg0[$this->getChildKey()] : 0;
				if (array_key_exists($index, $tmp_array)) {
					$child_tracking_form = $tmp_array[$index];
				} else {
					$child_tracking_form = $this->getChildForm();
				}
				$child_tracking_form->populate($arg0);
				$tmp_array[$child_tracking_form->getId()] = $child_tracking_form;
				$this->setChildArray($tmp_array);
			}
		}
	}

	/**
	 * Returns the clicks 
	 * @return integer
	 */
	function getClicks()
	{
		$counter = 1;

		if (count($this->getChildArray()) > 0 && $this->clicks == '') {
			$ret_val = 0;
			foreach ($this->getChildArray() as $child_item) {
				/*
				if ($counter == 1) {
					$ret_val = $this->total_clicks;
				} else {
					$ret_val = $child_item->getClicks();
				}

				$counter++;
				*/
				$ret_val += $child_item->getClicks();
			}
			return $ret_val;
		} else {
			return $this->clicks;
		}
	}

	/**
	 * Sets the clicks
	 */
	function setClicks($arg0)
	{

		$this->clicks += $arg0;
	}

	function setTotalClicks($arg0)
	{
		$this->total_clicks = $arg0;
	}

	/**
	 * Returns the click_out 
	 * @return integer
	 */
	function getClickOut()
	{
		$counter = 1;
		if (count($this->getChildArray()) > 0) {
			$ret_val = 0;
			foreach ($this->getChildArray() as $child_item) {
				/*if ($counter == 1) {
					$ret_val = $this->total_click_out;
				} else {
					$ret_val = $child_item->getClickOut();
				}

				$counter++;*/

				$ret_val += $child_item->getClickOut();
			}
			return $ret_val;
		} else {
			return $this->click_out;
		}
	}

	/**
	 * Sets the click_out
	 */
	function setClickOut($arg0)
	{
		$this->click_out += $arg0;
	}

	function setTotalClickOut($arg0)
	{
		$this->total_click_out = $arg0;
	}

	/**
	 * Returns the ctr
	 * @return number
	 */
	function getCtr()
	{
		if ($this->getClicks() != 0) {
			return @round(($this->getClickOut() / $this->getClicks()) * 100);
		} else {
			return 0;
		}
	}

	/**
	 * Returns the leads 
	 * @return integer
	 */
	function getLeads()
	{
		$counter = 1;
		if (count($this->getChildArray()) > 0) {
			$ret_val = 0;
			foreach ($this->getChildArray() as $child_item) {
				/*if ($counter == 1) {
					$ret_val = $this->total_leads;
				} else {
					$ret_val = $child_item->getLeads();
				}

				$counter++;*/
				$ret_val += $child_item->getLeads();
			}
			return $ret_val;
		} else {
			return $this->leads;
		}
	}

	/**
	 * Sets the leads
	 */
	function setLeads($arg0)
	{
		$this->leads += $arg0;
	}

	function setTotalLeads($arg0)
	{
		$this->total_leads = $arg0;
	}

	/**
	 * Returns the top parameters
	 * @return mixed
	 */
	function getReportParameters()
	{
		$top_class = $this;
		for ($loop_counter = 0; $loop_counter <= $this->getDetailId(); $loop_counter++) {
			$parent = $top_class->getParentClass();
			// Stop if getParentClass returns a non-object (like 0 or null)
			if (!is_object($parent)) {
				break;
			}
			$top_class = $parent;
		}
		return $top_class;
	}

	/**
	 * Returns the profit 
	 * @return float
	 */
	function getProfit()
	{
		return ($this->getAdvertiserRevenue() - $this->getPublisherRevenue());
	}

	/**
	 * Returns the margin
	 * @return float
	 */
	function getMargin()
	{
		if ($this->getAdvertiserRevenue() > 0) {
			return ($this->getProfit() / $this->getAdvertiserRevenue());
		} else {
			return 0;
		}
	}

	/**
	 * Returns the conversion
	 * @return float
	 */
	function getConversion()
	{
		if ($this->getClicks() > 0) {
			return ($this->getPublisherActionCount() / $this->getClicks());
		} else {
			return 0;
		}
	}

	/**
	 * Returns the parent_class
	 * @return mixed
	 */
	function getParentClass()
	{
		if (is_null($this->parent_class)) {
			$this->parent_class = 0;
		}
		return $this->parent_class;
	}

	/**
	 * Sets the parent_class
	 */
	function setParentClass($arg0)
	{
		$this->parent_class = $arg0;
	}

	/**
	 * Returns the key to use for populating children
	 * @return string
	 */
	function getChildKey()
	{
		$reportParams = $this->getReportParameters();
		$detailId = $this->getDetailId();
		$detailsByKey = is_object($reportParams) ? $reportParams->getDetailsByKey($detailId) : '';
		return ReportSummaryForm::translateDetailKeyById($detailsByKey);
	}

	/**
	 * Returns a new child form
	 * @return Form
	 */
	function getChildForm()
	{
		$reportParams = $this->getReportParameters();
		$detailId = $this->getDetailId();
		$detailsByKey = is_object($reportParams) ? $reportParams->getDetailsByKey($detailId) : '';
		$classname = ReportSummaryForm::translateDetailFunctionById($detailsByKey);
		if (empty($classname)) {
			$classname = 'ReportSummaryTotalForm'; // Fallback if no class found
		}
		$child_class = new $classname();
		$next_id = $this->getDetailId() + 1;
		$child_class->setDetailId($next_id);
		$child_class->setParentClass($this);
		return $child_class;
	}

	/**
	 * abstract placeholder
	 * @return mixed
	 */
	function getId()
	{
		return 0;
	}

	/**
	 * abstract placeholder
	 * @return mixed
	 */
	function getName()
	{
		return 'a';
	}


	/**
	 * Alias
	 * @return string
	 */
	function getTitle()
	{
		return 'Page Total';
	}

	/**
	 * Alias
	 * @return string
	 */
	function getPrintTitle()
	{
		return 'Page Total';
	}

	/**
	 * Returns advertiser revenue
	 * @return float
	 */
	function getAdvertiserRevenue()
	{
		return $this->total_income ?? 0;
	}

	/**
	 * Returns publisher revenue
	 * @return float
	 */
	function getPublisherRevenue()
	{
		return $this->total_cost ?? 0;
	}

	/**
	 * Returns publisher action count
	 * @return int
	 */
	function getPublisherActionCount()
	{
		return $this->total_leads ?? 0;
	}

	/**
	 * Magic setter method for dynamic properties
	 * @param string $name
	 * @param mixed $value
	 */
	function __set($name, $value)
	{
		$this->$name = $value;
	}
}
