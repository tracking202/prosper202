<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\BotClickAnswer;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\ClientReportOptions;
use Api\V3\Support\GoalFunnel;
use Api\V3\Support\HourByDayAnswer;
use Api\V3\Support\PageRows;
use Api\V3\Support\PreviousWindow;
use Api\V3\Support\QueryInt;
use Api\V3\Support\ReportDimension;
use Api\V3\Support\ReportFilter;
use Api\V3\Support\ResponseSanitizer;
use Api\V3\Support\VisitorEstimate;
use Api\V3\Support\StatementHelpers;
use Api\V3\Support\TimeBound;
use Prosper202\Click\AgentCatalog;
use Prosper202\Click\ChatGptVisit;
use Prosper202\Click\Filter\ClickFilterVerdict;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\Ledger\ExplicitZeroPayout;
use Prosper202\Conversion\Ledger\LedgerLevels;
use Prosper202\Conversion\Ledger\RevenueCurrencies;
use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\Database\Connection;
use Prosper202\GeoIp\CityDatabase;
use Prosper202\Http\UnlistedProxySighting;
use Prosper202\DataEngine\IpAddressSql;
use Prosper202\DataEngine\ShowRows;
use Prosper202\InboundLog\InboundLog;
use Prosper202\Report\ClientReport\ClientReport;
use Prosper202\Report\ClientReport\ClientReportHtml;
use Prosper202\Report\ClientReport\ClientReportText;
use Prosper202\Report\ClientReport\WindowArrival;
use Prosper202\Report\Geo\GeoConfidence;
use Prosper202\Report\Geo\GeoConfidenceException;
use Prosper202\Report\Geo\GeoExports;
use Prosper202\Report\Geo\GeoInputs;
use Prosper202\Report\LateSales\LagCurve;
use Prosper202\Report\LateSales\LateSalesEstimate;
use Prosper202\Report\Bots\BotClickModel;
use Prosper202\Report\Daypart\HourByDayCoverage;
use Prosper202\Report\LocalTime;
use Prosper202\Report\ReportMoney;
use Prosper202\Report\ReportSums;
use Prosper202\Report\Waste\WasteFixes;
use Prosper202\Report\Waste\WasteModel;
use Prosper202\Report\Waste\WasteModelException;
use Prosper202\Report\Waste\WasteScorer;
use Prosper202\Spend\LedgerCost;
use Prosper202\Rotator\RuleOrder;

class ReportsController
{
    use StatementHelpers;
    use AccountTimezone;

    /** Clicks GET /reports/bot-clicks scores at once; more is a 422 asking for a shorter window or a filter. */
    public const int BOT_CLICKS_MAX = 200000;

    /**
     * Breakdown dimension => how its rows are read. A plain entry joins
     * `table` as `ref` on de.<de_id> = ref.<id> and names the row
     * ref.<name>. An entry that needs more says so: `join` replaces the join
     * (it must still alias the table whose id the row carries as `ref`),
     * `name_sql` the name expression, `group` the GROUP BY list, and `extra`
     * adds columns (alias => expression, each also grouped on).
     *
     * Every dimension groups by its id, so a row is one stored value; the
     * clicks that have no value for it (no referer, no c1, not through a
     * rotator rule) are in /reports/summary and in no row here.
     *
     * The dimensions after text_ad are the ones the Analyze pages and the
     * group overview had and the API did not:
     *  - ip: Analyze › IPs. An IPv6 address is a 202_ips row whose
     *    ip_address holds its 202_ips_v6 row's id. Only an all-digit
     *    ip_address is a reference, compared as a number (IpAddressSql, as
     *    the pages join it), and a reference whose v6 row is gone is named
     *    null, not by its id.
     *  - referer: Analyze › Referers, the referring domain; referer_url: the
     *    group overview's Referer, the whole URL.
     *  - device_type: the group overview's Device Type (Desktop, Mobile,
     *    Tablet, Bot), through the click's device model.
     *  - c1..c4, utm_*: the group overview's levels.
     *  - rotator, rotator_rule: the group overview's levels, from the
     *    click's 202_clicks_rotator row (the rule that matched), as the
     *    Overview's Rotator Breakdown now reads it too (it used to count a
     *    rule from 202_clicks.rule_id, which rtr.php fills with the
     *    redirect's id, not the rule's). A rotator's default (no rule
     *    matched) is no rule and in no rotator_rule row; rotatorStats() has
     *    it.
     *  - rotator_rule_redirect: the group overview's level, the destination
     *    the matched rule sent the click to, the account's through its rule's
     *    redirector.
     *  - publisher: the publisher a publisher link credited the click to
     *    (202_clicks_publisher, Prosper202\Click\PublisherCredit), by user
     *    id, named as Get Links names it. The click is the link's account's,
     *    so its figures are that account's; a click credited to nobody is in
     *    no row.
     *  - publisher_link: the tracking link a publisher's click came on, by
     *    the link's public id (its t202id), which the click writer stores
     *    with the credit since 1.9.80. No join onto 202_trackers: the public
     *    id is not unique, and a link since removed still names its clicks.
     *    A credited click from before the id was stored is in no row.
     *  - agent, agent_kind, agent_proof: the AI agent a click came from
     *    (202_click_agents, Prosper202\Click\AgentCatalog): which one, whether
     *    it acts for a person (1), crawls (2) or is unknown (3), and whether
     *    only the request says so (1) or its address is one the operator
     *    publishes (2). A click from no agent is in no row.
     *  - chatgpt: a visit from ChatGPT by what brought it, an ad of the
     *    account's (1) or an ordinary answer (2), as ChatGptVisit tells
     *    them apart. A click from elsewhere is in no row.
     */
    private const array BREAKDOWNS = [
        'campaign'     => ['table' => '202_aff_campaigns',      'id' => 'aff_campaign_id',  'name' => 'aff_campaign_name',  'de_id' => 'aff_campaign_id'],
        'aff_network'  => ['table' => '202_aff_networks',       'id' => 'aff_network_id',   'name' => 'aff_network_name',   'de_id' => 'aff_network_id'],
        'ppc_account'  => ['table' => '202_ppc_accounts',       'id' => 'ppc_account_id',   'name' => 'ppc_account_name',   'de_id' => 'ppc_account_id'],
        'ppc_network'  => ['table' => '202_ppc_networks',       'id' => 'ppc_network_id',   'name' => 'ppc_network_name',   'de_id' => 'ppc_network_id'],
        'landing_page' => ['table' => '202_landing_pages',      'id' => 'landing_page_id',  'name' => 'landing_page_url',   'de_id' => 'landing_page_id'],
        'keyword'      => ['table' => '202_keywords',           'id' => 'keyword_id',       'name' => 'keyword',            'de_id' => 'keyword_id'],
        'country'      => ['table' => '202_locations_country',  'id' => 'country_id',       'name' => 'country_name',       'de_id' => 'country_id'],
        'city'         => ['table' => '202_locations_city',      'id' => 'city_id',          'name' => 'city_name',          'de_id' => 'city_id'],
        'region'       => ['table' => '202_locations_region',    'id' => 'region_id',        'name' => 'region_name',        'de_id' => 'region_id'],
        'browser'      => ['table' => '202_browsers',           'id' => 'browser_id',       'name' => 'browser_name',       'de_id' => 'browser_id'],
        'platform'     => ['table' => '202_platforms',           'id' => 'platform_id',      'name' => 'platform_name',      'de_id' => 'platform_id'],
        'device'       => ['table' => '202_device_models',       'id' => 'device_id',        'name' => 'device_name',        'de_id' => 'device_id'],
        'isp'          => ['table' => '202_locations_isp',       'id' => 'isp_id',           'name' => 'isp_name',           'de_id' => 'isp_id'],
        'text_ad'      => ['table' => '202_text_ads',            'id' => 'text_ad_id',       'name' => 'text_ad_name',       'de_id' => 'text_ad_id'],
        'ip' => [
            'table' => '202_ips', 'id' => 'ip_id', 'name' => 'ip_address', 'de_id' => 'ip_id',
            'join' => "INNER JOIN 202_ips ref ON de.ip_id = ref.ip_id\n"
                . "            LEFT JOIN 202_ips_v6 i6 ON (ref.ip_address REGEXP '^[0-9]+\$'"
                . ' AND i6.ip_id = CAST(ref.ip_address AS UNSIGNED))',
            'name_sql' => "CASE WHEN ref.ip_address REGEXP '^[0-9]+\$'"
                . ' THEN INET6_NTOA(i6.ip_address) ELSE ref.ip_address END',
            'group' => 'ref.ip_id, ref.ip_address, i6.ip_address',
        ],
        'referer' => [
            'table' => '202_site_domains', 'id' => 'site_domain_id',
            'name' => 'site_domain_host', 'de_id' => 'click_referer_site_url_id',
            'join' => "INNER JOIN 202_site_urls su ON de.click_referer_site_url_id = su.site_url_id\n"
                . '            INNER JOIN 202_site_domains ref ON ref.site_domain_id = su.site_domain_id',
        ],
        'referer_url' => [
            'table' => '202_site_urls', 'id' => 'site_url_id',
            'name' => 'site_url_address', 'de_id' => 'click_referer_site_url_id',
        ],
        'device_type' => [
            'table' => '202_device_types', 'id' => 'type_id', 'name' => 'type_name', 'de_id' => 'device_id',
            'join' => "INNER JOIN 202_device_models dm ON de.device_id = dm.device_id\n"
                . '            INNER JOIN 202_device_types ref ON ref.type_id = dm.device_type',
        ],
        'c1' => [
            'table' => '202_tracking_c1', 'id' => 'c1_id',
            'name' => 'c1', 'de_id' => 'c1_id',
        ],
        'c2' => [
            'table' => '202_tracking_c2', 'id' => 'c2_id',
            'name' => 'c2', 'de_id' => 'c2_id',
        ],
        'c3' => [
            'table' => '202_tracking_c3', 'id' => 'c3_id',
            'name' => 'c3', 'de_id' => 'c3_id',
        ],
        'c4' => [
            'table' => '202_tracking_c4', 'id' => 'c4_id',
            'name' => 'c4', 'de_id' => 'c4_id',
        ],
        'utm_source' => [
            'table' => '202_utm_source', 'id' => 'utm_source_id',
            'name' => 'utm_source', 'de_id' => 'utm_source_id',
        ],
        'utm_medium' => [
            'table' => '202_utm_medium', 'id' => 'utm_medium_id',
            'name' => 'utm_medium', 'de_id' => 'utm_medium_id',
        ],
        'utm_campaign' => [
            'table' => '202_utm_campaign', 'id' => 'utm_campaign_id',
            'name' => 'utm_campaign', 'de_id' => 'utm_campaign_id',
        ],
        'utm_term' => [
            'table' => '202_utm_term', 'id' => 'utm_term_id',
            'name' => 'utm_term', 'de_id' => 'utm_term_id',
        ],
        'utm_content' => [
            'table' => '202_utm_content', 'id' => 'utm_content_id',
            'name' => 'utm_content', 'de_id' => 'utm_content_id',
        ],
        'rotator' => [
            'table' => '202_rotators', 'id' => 'id',
            'name' => 'name', 'de_id' => 'rotator_id',
        ],
        'rotator_rule' => [
            'table' => '202_rotator_rules', 'id' => 'id', 'name' => 'rule_name', 'de_id' => 'rule_id',
            'extra' => ['rotator_id' => 'ref.rotator_id'],
        ],
        'rotator_rule_redirect' => [
            'table' => '202_rotator_rules_redirects', 'id' => 'id', 'name' => 'name', 'de_id' => 'rule_redirect_id',
            'extra' => ['rule_id' => 'ref.rule_id'],
        ],
        'publisher' => [
            'table' => '202_users', 'id' => 'user_id', 'name' => 'user_name', 'de_id' => 'click_id',
            'join' => "INNER JOIN 202_clicks_publisher cp ON cp.click_id = de.click_id\n"
                . '            INNER JOIN 202_users ref ON ref.user_id = cp.publisher_user_id',
            'name_sql' => "COALESCE(NULLIF(TRIM(CONCAT_WS(' ', ref.user_fname, ref.user_lname)), ''), ref.user_name)",
            'group' => 'ref.user_id, ref.user_fname, ref.user_lname, ref.user_name',
        ],
        'publisher_link' => [
            'table' => '202_clicks_publisher', 'id' => 'tracker_id_public', 'name' => 'tracker_id_public',
            'de_id' => 'click_id',
            'join' => 'INNER JOIN 202_clicks_publisher ref ON ref.click_id = de.click_id AND ref.tracker_id_public <> 0',
            'name_sql' => 'CAST(ref.tracker_id_public AS CHAR)',
        ],
        'agent' => [
            'table' => '202_click_agents', 'id' => 'agent_id', 'name' => 'agent_id', 'de_id' => 'click_id',
            'join' => self::AGENT_JOIN,
            'name_sql' => AgentCatalog::NAME_SQL,
        ],
        'agent_kind' => [
            'table' => '202_click_agents', 'id' => 'kind_id', 'name' => 'kind_id', 'de_id' => 'click_id',
            'join' => 'INNER JOIN (SELECT ref.click_id, ' . AgentCatalog::KIND_SQL . ' AS kind_id'
                . ' FROM 202_click_agents ref) ref ON ref.click_id = de.click_id',
            'name_sql' => "CASE ref.kind_id WHEN 1 THEN 'person' WHEN 2 THEN 'crawler' WHEN 3 THEN 'unknown' END",
        ],
        'agent_proof' => [
            'table' => '202_click_agents', 'id' => 'proof', 'name' => 'proof', 'de_id' => 'click_id',
            'join' => self::AGENT_JOIN,
            'name_sql' => "CASE ref.proof WHEN 1 THEN 'declared' WHEN 2 THEN 'verified' END",
        ],
        // Its join is ChatGptVisit's, not a table's (dimensionJoin()).
        'chatgpt' => ['id' => 'kind_id', 'name' => 'kind_name', 'de_id' => 'click_id'],
    ];

    private const string AGENT_JOIN = 'INNER JOIN 202_click_agents ref ON ref.click_id = de.click_id';

    /**
     * Breakdown dimensions whose `name` values are visitor-authored or
     * visitor-derived (keywords, c1-c4 and utm values from tracking-link
     * parameters, the referring URL from the visitor's browser, geo/ISP
     * names and the address from the visitor's IP, browser/platform/device
     * names from the user agent). These are sanitized on the way out — see
     * ResponseSanitizer. device_type is not: its names are the installer's
     * four (Desktop, Mobile, Tablet, Bot).
     */
    private const array VISITOR_AUTHORED_BREAKDOWNS = [
        'keyword', 'city', 'region', 'isp', 'browser', 'platform', 'device',
        'ip', 'referer', 'referer_url', 'c1', 'c2', 'c3', 'c4',
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
    ];

    /** A breakdown sorts by any metric its rows carry. */
    private const array ALLOWED_SORTS = self::METRIC_FIELDS;

    /**
     * What a breakdown takes besides the window and the filters. `goals`
     * adds each row's goal funnel (GoalFunnel).
     */
    private const array BREAKDOWN_PARAMS = ['breakdown', 'sort', 'sort_dir', 'limit', 'offset', 'goals'];

    /**
     * Dimensions whose rows belong to an account: a click names one of them
     * by id, and nothing stopped a tracker naming another account's (the
     * API checks it on write since 229df10; older rows remain). Joined only
     * within the click's own account, as GET /clicks joins its names, so a
     * report never shows another account's campaign, source or redirector.
     */
    private const array ACCOUNT_DIMENSIONS = [
        'campaign', 'aff_network', 'ppc_account', 'ppc_network', 'landing_page', 'text_ad', 'rotator',
    ];

    /** What a waste report takes besides the window and the filters. */
    private const array WASTE_PARAMS = ['breakdown', 'target_cpa', 'target_roas', 'payout', 'verdict', 'platform', 'limit', 'offset'];

    /**
     * The breakdown rows a waste report judges, the costliest first. Past
     * this the answer says `truncated` and judges these: the rows left out
     * spent the least.
     */
    public const int WASTE_MAX_ROWS = 5000;

    /**
     * The most rows of a cut search breakdown read for the names an exact
     * negative would also block (wasteVetoes()); past this no exact
     * negative is listed.
     */
    public const int WASTE_VETO_MAX_ROWS = 100000;

    /**
     * A waste report reads a click's sales as all in once it is this many
     * days old; a younger click's spend counts for the share of its sales
     * the account's delay curve says are in (wasteDelayCurve()).
     */
    public const int WASTE_HORIZON_DAYS = 30;

    /** The days of clicks older than the horizon the delay curve is measured on. */
    public const int WASTE_HISTORY_DAYS = 90;

    /** The delay assumed where too few sales were measured, as late-sales assumes it. */
    public const string WASTE_FALLBACK_CURVE = 'days';

    /** What a group report takes besides the window and the filters. */
    private const array GROUPS_PARAMS = ['by', 'sort', 'sort_dir'];

    /** The Group Overview page's depth. */
    public const int GROUPS_MAX_LEVELS = 4;

    /** Leaf groups one answer may carry; more is refused, never cut. */
    public const int GROUPS_MAX_ROWS = 5000;

    /** The aliases the BREAKDOWNS join snippets use, renamed per level. */
    private const array JOIN_ALIASES = ['ref', 'su', 'dm', 'i6', 'cp'];

    /** What GET /reports/geo takes besides the window and the filters. */
    private const array GEO_PARAMS = ['level', 'metric', 'target', 'max_increase', 'compare'];

    /** The location levels GET /reports/geo judges, each with its table and click column. */
    public const array GEO_LEVELS = [
        'country' => ['table' => '202_locations_country', 'id' => 'country_id', 'name' => 'country_name'],
        'region'  => ['table' => '202_locations_region',  'id' => 'region_id',  'name' => 'region_name'],
        'city'    => ['table' => '202_locations_city',    'id' => 'city_id',    'name' => 'city_name'],
    ];

    /** Locations with cost or sales one geo answer judges; more is refused, never cut. */
    public const int GEO_MAX_LOCATIONS = 5000;

    /** The names the click writer gives a visitor GeoIP could not place (getGeoData()). */
    private const array GEO_UNPLACED_NAMES = ['', 'Unknown country', 'Unknown region', 'Unknown city'];

    public const int BREAKDOWN_MAX_LIMIT = 500;
    private const array DAYPART_ALLOWED_SORTS = [
        'hour_of_day',
        'total_clicks',
        'total_click_throughs',
        'total_leads',
        'total_income',
        'total_cost',
        'total_net',
        'epc',
        'avg_cpc',
        'conv_rate',
        'roi',
        'cpa',
    ];
    private const array WEEKPART_ALLOWED_SORTS = [
        'day_of_week',
        'total_clicks',
        'total_click_throughs',
        'total_leads',
        'total_income',
        'total_cost',
        'total_net',
        'epc',
        'avg_cpc',
        'conv_rate',
        'roi',
        'cpa',
    ];
    /** Most buckets one timeseries response carries; more sets `truncated`. */
    public const int TIMESERIES_MAX_ROWS = 2000;
    /** The dimensions a timeseries splits by (group_by): a series for each of their values. */
    public const array TIMESERIES_GROUPS = [
        'campaign', 'aff_network', 'ppc_network', 'ppc_account', 'landing_page', 'country',
    ];

    /** What GET /reports/late-sales takes besides the filters. */
    private const array LATE_SALES_PARAMS = ['days', 'horizon', 'history', 'fallback_curve'];

    /** The recent days late-sales projects, at most. Days × traffic sources over TIMESERIES_MAX_ROWS is refused. */
    public const int LATE_SALES_MAX_DAYS = 60;

    /** The delay curve late sales and geo confidence read when not told: its horizon, history and fallback, in days. */
    public const int LATE_SALES_HORIZON = 30;
    public const int LATE_SALES_HISTORY = 90;
    public const string LATE_SALES_FALLBACK = 'days';

    private const array DAY_NAMES = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    private const array METRIC_FIELDS = [
        'total_clicks',
        'total_click_throughs',
        'total_leads',
        'total_income',
        'total_cost',
        'total_net',
        'epc',
        'avg_cpc',
        'conv_rate',
        'roi',
        'cpa',
    ];
    /** Null on a row that earned an amount in another currency than the account's: nothing here converts it. */
    private const array ONE_CURRENCY_METRIC_FIELDS = ['total_net', 'epc', 'roi'];
    private const array INTEGER_METRIC_FIELDS = [
        'total_clicks',
        'total_click_throughs',
        'total_leads',
    ];

    /**
     * @param (\Closure(?int, ?int): ?LedgerCost)|null $ledgerFor the spend ledger's part in a
     *     report over a window; LedgerCost::forReport() on this connection by default
     */
    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly ?\Closure $ledgerFor = null
    ) {
    }

    /** The account's currency as the report being answered read it (ledger()), which its rows state. */
    private ?string $rowCurrency = null;

    /**
     * The dimensions breakdown() and groups() accept: BREAKDOWNS in its
     * order, then ReportDimension::CONVERSIONS. /capabilities advertises this
     * list (features.report_breakdowns) so clients validate against the
     * server rather than a copy. Besides these, var:<parameter> names one of
     * the account's custom variables; the answers list them
     * (available_variables).
     *
     * @return list<string>
     */
    public static function breakdownDimensions(): array
    {
        return [...array_keys(self::BREAKDOWNS), ...array_keys(ReportDimension::CONVERSIONS)];
    }

    /**
     * The dimension $name names, as the report reads it. Anything else is a
     * 422 naming $field and what it takes.
     *
     * @param array<string, non-empty-list<int>> $variables customVariables()
     * @param bool $conversions whether the report can split a click by its conversions
     */
    private static function dimension(mixed $name, string $field, array $variables, bool $conversions = true): ReportDimension
    {
        if (is_string($name)) {
            if (isset(self::BREAKDOWNS[$name])) {
                return self::clickDimension($name);
            }
            if ($conversions && isset(ReportDimension::CONVERSIONS[$name])) {
                return ReportDimension::conversions($name);
            }
            if (isset($variables[$name])) {
                return ReportDimension::variable($name, $variables[$name]);
            }
            if (str_starts_with($name, ReportDimension::VARIABLE_PREFIX)) {
                throw new ValidationException('Invalid breakdown type', [
                    $field => "No traffic source of this account has a custom variable with the parameter \""
                        . substr($name, strlen(ReportDimension::VARIABLE_PREFIX)) . '" (compared exactly); '
                        . ($variables === [] ? 'it has none' : 'it has: ' . implode(', ', array_keys($variables))),
                ]);
            }
        }
        $valid = $conversions ? self::breakdownDimensions() : array_keys(self::BREAKDOWNS);
        throw new ValidationException('Invalid breakdown type', [
            $field => (is_string($name) && $field === 'by' ? "\"$name\" is not a dimension; valid: " : 'Valid values: ')
                . implode(', ', $valid) . ', or var:<parameter> for a traffic source\'s custom variable',
        ]);
    }

    /** @return list<string> groups()'s `by`, outermost first, as sent */
    private static function levels(array $params): array
    {
        $by = $params['by'] ?? '';

        return is_string($by) && $by !== '' ? array_map('trim', explode(',', $by)) : [];
    }

    /**
     * Whether a breakdown or groups request asks for a dimension read from
     * the conversions: its route then asks for their scope.
     *
     * @param array<string, mixed> $params
     */
    public static function readsConversions(array $params): bool
    {
        // A value that is not text is dimension()'s to refuse.
        $asked = array_filter([$params['breakdown'] ?? null, ...self::levels($params)], is_string(...));

        return array_intersect($asked, array_keys(ReportDimension::CONVERSIONS)) !== [];
    }

    /** A BREAKDOWNS entry as a report reads it. */
    private static function clickDimension(string $name): ReportDimension
    {
        $bd = self::BREAKDOWNS[$name];
        $extra = $bd['extra'] ?? [];

        return new ReportDimension(
            $name,
            self::dimensionJoin($name),
            "ref.{$bd['id']}",
            $bd['name_sql'] ?? "ref.{$bd['name']}",
            implode(', ', [$bd['group'] ?? "ref.{$bd['id']}, ref.{$bd['name']}", ...array_values($extra)]),
            $extra,
            in_array($name, self::VISITOR_AUTHORED_BREAKDOWNS, true)
        );
    }

    /**
     * The account's custom variables by the dimension that names them,
     * var:<parameter> => the ids of its variables with exactly that
     * parameter, removed ones included.
     *
     * @return array<string, non-empty-list<int>>
     */
    private function customVariables(): array
    {
        $stmt = $this->prepare('SELECT v.ppc_variable_id, v.parameter FROM 202_ppc_network_variables v'
            . ' JOIN 202_ppc_networks n ON n.ppc_network_id = v.ppc_network_id AND n.user_id = ?'
            . " WHERE v.parameter <> '' ORDER BY v.parameter, v.ppc_variable_id");
        $this->bind($stmt, 'i', $this->userId);
        $this->execute($stmt, 'Custom variables query failed');
        $variables = [];
        foreach ($this->fetchAll($stmt, 'Custom variables query failed') as $row) {
            $variables[ReportDimension::VARIABLE_PREFIX . $row['parameter']][] = (int) $row['ppc_variable_id'];
        }

        return $variables;
    }

    /**
     * The one join every conversion dimension of a report reads
     * (LedgerLevels), over the account's clicks in the report's window; ''
     * when no dimension splits by conversion.
     *
     * @param list<ReportDimension> $dimensions
     * @param array<string, mixed> $params already through rejectUnknown()
     * @param ShowRows $shown what the report reads as `de`
     * @param ?ReportMoney $ledger the report's, as sumsOf() takes it
     */
    private function conversionsJoin(array $dimensions, array $params, ShowRows $shown, ?ReportMoney $ledger): string
    {
        if (array_filter($dimensions, static fn (ReportDimension $d): bool => $d->splitsByConversion()) === []) {
            return '';
        }
        [$from, $to] = ReportFilter::bounds($params, fn (): string => $this->accountTimezone());

        return LedgerLevels::join('de', 's.user_id = ' . $this->userId
            . ($from === null ? '' : ' AND s.click_time >= ' . $from)
            . ($to === null ? '' : ' AND s.click_time <= ' . $to), $shown, $ledger?->currencies, $this->db);
    }

    /**
     * The sums over the parts conversionsJoin() joins (LedgerLevels), with
     * the cost and the currencies as $ledger reads them.
     *
     * @return array<string, string>
     */
    private function conversionSums(?ReportMoney $ledger): array
    {
        $currencies = $ledger?->currencies;

        return LedgerLevels::sums('de', $ledger?->costSql() ?? 'de.cost', $currencies, $this->db, $currencies === null
            ? null
            : static fn (string $column): string => $column === 'income' ? $currencies->incomeSql() : $currencies->columnSql($column));
    }

    /** metricsSelect()'s sums for a breakdown's rows: over a click's parts where $dimension splits it by conversion. */
    private function sumsOf(ReportDimension $dimension, ?ReportMoney $ledger): ?ReportSums
    {
        if (!$dimension->splitsByConversion()) {
            return self::summed($ledger);
        }
        $sums = $this->conversionSums($ledger);
        $of = static fn (string $column): string => $sums[$column];

        return new ReportSums($of, $ledger?->currencies, $of);
    }

    /**
     * The parameters each report endpoint takes: the window and the filters
     * (ReportFilter), and its own. /capabilities could advertise them; the
     * 422 for an unknown one lists them.
     *
     * @return list<string>
     */
    public static function reportParams(string $report): array
    {
        $own = match ($report) {
            'geo'        => self::GEO_PARAMS,
            'summary'    => ['compare'],
            'breakdown'  => self::BREAKDOWN_PARAMS,
            'timeseries' => ['interval', 'group_by'],
            'daypart', 'weekpart' => ['sort', 'sort_dir'],
            'hour_by_day' => HourByDayAnswer::PARAMS,
            'groups'     => self::GROUPS_PARAMS,
            'client'     => ClientReportOptions::PARAMS,
            'waste'      => self::WASTE_PARAMS,
            // Its window is its own (days, history): the filters only.
            'late-sales' => [...ReportFilter::filterNames(), ...self::LATE_SALES_PARAMS],
            'bot_clicks' => BotClickAnswer::PARAMS,
            default      => throw new \InvalidArgumentException("No report named $report"),
        };
        if ($report === 'late-sales') {
            return $own;
        }

        return [...ReportFilter::params(), ...$own];
    }

    public function summary(array $params): array
    {
        return $this->atOneMoment(fn (): array => $this->summaryNow($params));
    }

    private function summaryNow(array $params): array
    {
        ReportFilter::rejectUnknown($params, self::reportParams('summary'));
        $compare = $params['compare'] ?? '';
        unset($params['compare']);
        if ($compare !== '') {
            return $this->comparedSummary($params, $compare);
        }

        return $this->readSummary($params, includeDetails: true);
    }

    /** Read the shared report totals, with the public summary's extra figures when requested. */
    private function readSummary(array $params, bool $includeDetails): array
    {
        [$where, $binds, $types, $shown] = $this->filtered($params);
        $ledger = $this->ledger($params, $shown);
        $people = $includeDetails ? $this->visitorsAndRefunds($where, $binds, $types, $shown, $ledger?->currencies) : [];
        if ($ledger !== null) {
            $binds = [...$ledger->binds, ...$binds];
            $types = $ledger->types . $types;
        }

        $whereClause = 'WHERE ' . implode(' AND ', $where);

        $sql = "SELECT
                " . self::metricsSelect(self::readBack($ledger)) . "
            FROM " . self::summedClicks($ledger, $shown, $whereClause);

        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Summary query failed');
        $result = $stmt->get_result();
        if ($result === false) {
            // false is not "no rows": an aggregate always returns one, so
            // reading on would serve a null summary as the account's totals.
            $stmt->close();
            throw new DatabaseException('Summary query failed');
        }
        $row = $result->fetch_assoc();
        $stmt->close();

        // Beside data, not in it: data is what a client adds across servers.
        $data = self::typedMetrics($row ?? []) + $people + ['currency' => $this->rowCurrency];
        $others = $data['other_currencies'] ?? [];
        unset($data['other_currencies']);

        $answer = [
            'data' => $data,
            'other_currencies' => $others,
        ];
        if ($includeDetails) {
            $answer['unmatched_conversions'] = $this->unmatchedConversions($params);
        }

        return $answer + $this->ledgerMeta($ledger);
    }

    /**
     * The summary's people and refunds, over the clicks its WHERE selects:
     *
     *  - identified_visitors: the distinct people among the clicks that carry
     *    a visitor key, a person being a canonical visitor key of the
     *    identity graph (an alias is read as the key it was merged into).
     *  - unidentified_clicks: the clicks with no visitor key (consent refused
     *    or capture off), which nothing ties to a person.
     *  - unique_visitors: identified_visitors plus the people estimated among
     *    the unidentified clicks at the identified clicks' people per click
     *    (a ratio estimate, at least one when there are any); with no
     *    identified click to learn the ratio from, each unidentified click
     *    is one person, an upper bound. Counting every unidentified click
     *    as a person read clicks as people whenever capture was off.
     *  - total_conversions: the clicks' counted conversions (the ledger's
     *    counted rows that are not reversals, LedgerReportSql), goal
     *    outcomes included, and total_refunds the counted reversals among
     *    the same clicks, with total_refund_amount what they took back in
     *    the account's currency and other_refund_amounts what they took
     *    back in others, there only when they did.
     *  - refund_rate: the share of the clicks' sales (counted conversions
     *    that are not goal outcomes) with at least one counted reversal, so
     *    two partial refunds of one sale are one refunded sale and a goal
     *    outcome, which is never refunded, does not dilute it.
     *
     * Like every figure of a report they are the clicks' of the window, so a
     * refund this week of a sale last month is last month's.
     *
     * @param list<string> $where
     * @param list<int|string> $binds
     * @return array{unique_visitors: int, identified_visitors: int, unidentified_clicks: int,
     *     total_conversions: int, total_refunds: int, total_refund_amount: float, refund_rate: float,
     *     other_refund_amounts?: list<array{currency: ?string, amount: float}>}
     */
    private function visitorsAndRefunds(array $where, array $binds, string $types, ShowRows $shown, ?ClickCurrencies $currencies = null): array
    {
        $whereClause = 'WHERE ' . implode(' AND ', $where);
        // A repeat visit counted for its outcomes alone is no click.
        $clicked = $shown->isPlain() ? '' : 'de.clicks > 0 AND ';
        $stmt = $this->prepare(
            "SELECT
                COUNT(DISTINCT CASE WHEN {$clicked}cv.visitor_key IS NOT NULL THEN COALESCE(iv.alias_of, cv.visitor_key) END)
                    as identified_visitors,
                COALESCE(SUM({$clicked}cv.visitor_key IS NOT NULL), 0) as identified_clicks,
                COALESCE(SUM({$clicked}cv.visitor_key IS NULL), 0) as unidentified_clicks
            FROM {$shown->table()} de
            LEFT JOIN 202_clicks_visitor cv ON cv.click_id = de.click_id AND cv.user_id = de.user_id
            LEFT JOIN 202_identity_visitors iv ON iv.visitor_key = cv.visitor_key AND iv.user_id = de.user_id
            $whereClause"
        );
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Summary visitor count failed');
        $visitors = $this->resultOf($stmt, 'Summary visitor count failed')->fetch_assoc();
        $stmt->close();

        $refund = 'l.reverses_conv_id IS NOT NULL';
        $conversions = 'SUM(l.reverses_conv_id IS NULL)';
        $refunds = "SUM($refund)";
        // What was taken back in another currency is listed by currency, never added in.
        $refundInOwn = $refund;
        $otherRefunds = '';
        $refundBinds = [];
        if ($currencies !== null) {
            $refundInOwn .= ' AND NOT ' . $currencies->inAnySql('l', $refundBinds);
            foreach ($currencies->currencies as $name) {
                $otherRefunds .= ",\n                COALESCE(-SUM(CASE WHEN $refund AND " . $currencies->inSql($name, 'l', $refundBinds)
                    . " THEN l.click_payout ELSE 0 END), 0) as refund_in_$name";
            }
        }
        $goal = "'" . ConversionSource::GOAL->value . "'";
        $sales = "SUM(l.reverses_conv_id IS NULL AND l.source <> $goal)";
        $refundedSales = "COUNT(DISTINCT CASE WHEN $refund AND rt.source <> $goal THEN l.reverses_conv_id END)";
        $ledgerWhereClause = $whereClause . ' AND ' . $shown->counted('l');
        $stmt = $this->prepare(
            "SELECT
                COALESCE($conversions, 0) as total_conversions,
                COALESCE($refunds, 0) as total_refunds,
                COALESCE(-SUM(CASE WHEN $refundInOwn THEN l.click_payout ELSE 0 END), 0) as total_refund_amount,
                CASE WHEN $sales > 0 THEN $refundedSales / $sales * 100 ELSE 0 END as refund_rate$otherRefunds
            FROM {$shown->table()} de
            {$shown->logs('INNER', 'l')}
            LEFT JOIN 202_conversion_logs rt ON rt.conv_id = l.reverses_conv_id AND rt.click_id = l.click_id
                AND rt.user_id = l.user_id
            $ledgerWhereClause"
        );
        $this->bind($stmt, str_repeat('s', count($refundBinds)) . $types, ...$refundBinds, ...$binds);
        $this->execute($stmt, 'Summary refund count failed');
        $ledger = $this->resultOf($stmt, 'Summary refund count failed')->fetch_assoc();
        $stmt->close();
        if ($visitors === null || $ledger === null) {
            // An aggregate always returns one row: none is a failure, not zero.
            throw new DatabaseException('Summary visitor or refund count answered no row');
        }

        $out = [];
        foreach ([...$visitors, ...$ledger] as $field => $value) {
            if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
                throw new DatabaseException("Report metric $field is not a number");
            }
            $out[$field] = in_array($field, ['total_refund_amount', 'refund_rate'], true) || str_starts_with($field, 'refund_in_')
                ? (float) $value
                : (int) $value;
        }
        $identifiedClicks = $out['identified_clicks'];
        unset($out['identified_clicks']);
        $inOthers = [];
        foreach ($currencies->currencies ?? [] as $name) {
            if ($out['refund_in_' . $name] !== 0.0) {
                $inOthers[] = ['currency' => ClickCurrencies::code($name), 'amount' => $out['refund_in_' . $name]];
            }
            unset($out['refund_in_' . $name]);
        }

        return [
            'unique_visitors' => $out['identified_visitors']
                + VisitorEstimate::people($out['unidentified_clicks'], $out['identified_visitors'], $identifiedClicks),
        ] + $out + ($inOthers === [] ? [] : ['other_refund_amounts' => $inOthers]);
    }

    /**
     * First counted sales of the window's leads and their refunds, with
     * account-currency reconciliation of the reported click income.
     *
     * @param array<string, mixed> $params
     * @return array{gross: float, refunded: float, sales: int, verified: bool, explicit_zero: bool}
     */
    public function firstOrderAmounts(array $params, string $currency): array
    {
        [$where, $binds, $types, $shown] = $this->filtered($params);
        $whereClause = 'WHERE ' . implode(' AND ', $where);
        $counted = $shown->counted('l');
        $purchase = 'l.reverses_conv_id IS NULL AND l.click_payout >= 0';
        $explicitZero = ExplicitZeroPayout::columnPresent(new Connection($this->db))
            ? 'l.explicit_zero_payout' : '0';
        $stmt = $this->prepare(
            "WITH window_clicks AS (
                SELECT de.click_id, de.user_id, de.income, de.leads FROM {$shown->table()} de $whereClause
            ), parts AS (
                SELECT ld.income, ld.leads, l.conv_id, l.reverses_conv_id, l.click_payout, l.currency,
                    target.superseded_reason, $explicitZero AS explicit_zero,
                    FIRST_VALUE(CASE WHEN $purchase THEN l.conv_id END) OVER sale_order AS first_id,
                    FIRST_VALUE(l.source) OVER sale_order AS first_source,
                    COALESCE(SUM(l.click_payout) OVER (PARTITION BY ld.click_id, ld.user_id), 0) AS ledger_total
                FROM window_clicks ld
                {$shown->logs('LEFT', 'l', 'ld')} AND $counted
                LEFT JOIN 202_conversion_logs target ON target.conv_id = l.reverses_conv_id
                    AND target.click_id = l.click_id AND target.user_id = ld.user_id
                WINDOW sale_order AS (PARTITION BY ld.click_id, ld.user_id
                    ORDER BY ($purchase) DESC, l.conv_time, l.conv_id)
            )
            SELECT COALESCE(SUM(CASE WHEN leads > 0 AND conv_id = first_id THEN click_payout ELSE 0 END), 0) AS gross,
                COALESCE(-SUM(CASE WHEN leads > 0 AND (reverses_conv_id = first_id
                        OR (first_id IS NOT NULL AND superseded_reason = 'pre_ledger' AND first_source = 'legacy_baseline'))
                    THEN click_payout ELSE 0 END), 0) AS refunded,
                COALESCE(SUM(leads > 0 AND conv_id = first_id), 0) AS sales,
                COALESCE(MAX(leads > 0 AND conv_id = first_id AND click_payout = 0 AND explicit_zero = 1), 0)
                    AS first_explicit_zero,
                COALESCE(MAX(ledger_total <> COALESCE(income, 0)
                    OR (COALESCE(click_payout, 0) <> 0 AND COALESCE(currency, '') <> ?)), 0) AS unverified
            FROM parts"
        );
        $this->bind($stmt, $types . 's', ...[...$binds, $currency]);
        $this->execute($stmt, 'First-order amounts query failed');
        $row = $this->resultOf($stmt, 'First-order amounts query failed')->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            throw new DatabaseException('First-order amounts query answered no row');
        }

        return [
            'gross' => (float) $row['gross'], 'refunded' => (float) $row['refunded'],
            'sales' => (int) $row['sales'], 'verified' => (int) $row['unverified'] === 0,
            'explicit_zero' => (int) $row['first_explicit_zero'] === 1,
        ];
    }

    /**
     * Every traffic source's sales over the clicks the report filters
     * select, counted as the platforms count purchases: each counted ledger
     * row that is not a reversal (a click with three sales is three), and a
     * click that converted before the ledger, which has no counted row until
     * its next conversion carries it in (MysqlConversionLedger::ensureManaged()),
     * as the one sale its lead records. `refund_amount` is what the counted
     * reversals took back in the account's currency. Keyed by traffic source id, 0 for clicks with
     * none; sources with no clicks in the window are absent.
     *
     * @param array<string, mixed> $params window and report filters, already
     *   through rejectUnknown() by the caller's own report
     * @return array<int, array{conversions: int, refund_amount: float}>
     */
    public function salesBySource(array $params): array
    {
        return $this->atOneMoment(fn (): array => $this->salesBySourceNow($params));
    }

    private function salesBySourceNow(array $params): array
    {
        [$where, $binds, $types, $shown] = $this->filtered($params);
        $counted = $shown->counted('l');
        $counts = $shown->outcomeClick('l.click_id');
        $refund = 'l.reverses_conv_id IS NOT NULL';
        $refundBinds = [];
        $currencies = $this->currencies($params, $shown);
        if ($currencies !== null) {
            $refund .= ' AND NOT ' . $currencies->inAnySql('l', $refundBinds);
        }
        // Beside a repeat visit's rows, what the click's income has beyond them is its sale from before the ledger.
        [$beside, $old] = $shown->combinesClicks() ? [$shown->columnJoin('de'), ' + IF(de_rv.income <> lc.amount, 1, 0)'] : ['', ''];
        $stmt = $this->prepare(
            "SELECT COALESCE(de.ppc_network_id, 0) AS id,
                COALESCE(SUM(GREATEST(COALESCE(lc.sales$old, 0), IF(de.leads > 0, 1, 0))), 0) AS conversions,
                COALESCE(SUM(lc.refund_amount), 0) AS refund_amount
            FROM {$shown->table()} de $beside
            LEFT JOIN (
                SELECT $counts AS click_id, l.user_id,
                    SUM(l.reverses_conv_id IS NULL) AS sales, SUM(l.click_payout) AS amount,
                    -SUM(CASE WHEN $refund THEN l.click_payout ELSE 0 END) AS refund_amount
                FROM 202_conversion_logs l
                {$shown->outcomeJoin('l.click_id', 'l.user_id')}
                WHERE l.user_id = ? AND l.deleted = 0 AND $counted
                GROUP BY $counts, l.user_id
            ) lc ON lc.click_id = de.click_id AND lc.user_id = de.user_id
            WHERE " . implode(' AND ', $where) . '
            GROUP BY COALESCE(de.ppc_network_id, 0)'
        );
        $this->bind($stmt, str_repeat('s', count($refundBinds)) . 'i' . $types, ...$refundBinds, ...[$this->userId, ...$binds]);
        $this->execute($stmt, 'Sales by traffic source failed');
        $result = $this->resultOf($stmt, 'Sales by traffic source failed');
        $out = [];
        while ($row = $result->fetch_assoc()) {
            foreach (['id', 'conversions', 'refund_amount'] as $field) {
                if (!is_numeric($row[$field] ?? null)) {
                    $stmt->close();
                    throw new DatabaseException("Report metric $field is not a number");
                }
            }
            $out[(int) $row['id']] = ['conversions' => (int) $row['conversions'], 'refund_amount' => (float) $row['refund_amount']];
        }
        $stmt->close();

        return $out;
    }

    /**
     * The account's conversions the inbound log refused for naming no click
     * here (InboundLog::unmatched()), received in the summary's window:
     * `conversions`, and `complete`, false when the log's limits may have
     * dropped some, so the count is a floor. A refusal names no click, so it
     * has no traffic source or campaign to filter by: the figure is the
     * account's for the window, whatever else the summary filters by.
     *
     * @param array<string, mixed> $params already through rejectUnknown()
     * @return array{conversions: int, complete: bool}
     */
    private function unmatchedConversions(array $params): array
    {
        [$from, $to] = ReportFilter::bounds($params, fn (): string => $this->accountTimezone());
        try {
            return (new InboundLog($this->db))->unmatched($this->userId, $from, $to);
        } catch (\Throwable $e) {
            throw new DatabaseException('Summary unmatched conversion count failed', $e);
        }
    }

    /**
     * The summary of a window and of the one before it (PreviousWindow), each
     * answered as summary() answers it: `window` and `previous.time_from` /
     * `time_to` say which seconds each covers.
     *
     * @param array<string, mixed> $params without compare
     * @return array<string, mixed>
     */
    private function comparedSummary(array $params, mixed $compare): array
    {
        if ($compare !== 'previous') {
            throw new ValidationException('Invalid compare', ['compare' => 'Valid: previous']);
        }
        $windows = PreviousWindow::of($params, fn (): string => $this->accountTimezone());

        return $this->summary($windows['current'])
            + ['window' => $windows['window']]
            + ['previous' => $windows['previous_window'] + $this->summary($windows['previous'])];
    }

    /**
     * The currency the summary's money is in: the account's, as the report
     * pages print it (USD when unset). A client adding one server's amounts
     * to another's needs it (`p202 report summary --profiles` adds money
     * only across profiles that state one currency), and a currency that
     * could not be read is not USD, so a failed read throws.
     */
    public function accountCurrency(): string
    {
        $stmt = $this->prepare('SELECT user_account_currency FROM 202_users_pref WHERE user_id = ? LIMIT 1');
        $this->bind($stmt, 'i', $this->userId);
        $this->execute($stmt, 'Failed to read the account currency');
        $row = $this->resultOf($stmt, 'Failed to read the account currency')->fetch_assoc();
        $stmt->close();

        return UsersController::normalizeCurrency($row['user_account_currency'] ?? null);
    }

    /**
     * A campaign's default payout, which the losers, winners and break-even
     * rankings price a click with. GET /campaigns/{id} is Setup's, so a role
     * with campaign data but not Setup (Campaign optimizer) could not read
     * it; the reports can. One of the account's live campaigns, else 404.
     *
     * @param array<string, mixed> $params
     * @return array{data: array{aff_campaign_id: int, aff_campaign_name: string, aff_campaign_payout: float, aff_campaign_currency: string}}
     */
    public function payout(array $params): array
    {
        ReportFilter::rejectUnknown($params, ['aff_campaign_id']);
        $id = QueryInt::required($params, 'aff_campaign_id', 1, PHP_INT_MAX, "the campaign's internal id");

        $stmt = $this->prepare(
            'SELECT aff_campaign_id, aff_campaign_name, aff_campaign_payout, aff_campaign_currency FROM 202_aff_campaigns'
                . ' WHERE aff_campaign_id = ? AND user_id = ? AND aff_campaign_deleted = 0 LIMIT 1'
        );
        $this->bind($stmt, 'ii', $id, $this->userId);
        $this->execute($stmt, 'Campaign payout lookup failed');
        $row = $this->fetchAll($stmt, 'Campaign payout lookup failed')[0] ?? null;
        if ($row === null) {
            throw new NotFoundException('Campaign not found');
        }

        return ['data' => [
            'aff_campaign_id' => (int) $row['aff_campaign_id'],
            'aff_campaign_name' => (string) $row['aff_campaign_name'],
            'aff_campaign_payout' => (float) $row['aff_campaign_payout'],
            'aff_campaign_currency' => (string) $row['aff_campaign_currency'],
        ]];
    }

    /**
     * The account's revenue of a period in each other currency, whatever
     * else $params filters by, beside `currency`, the account's: for a
     * reader with figures of its own (price tests), not a report's, whose
     * list is its own clicks' (reportMoney()).
     *
     * @param array<string, mixed> $params
     * @param string|null $currency the account's, when the caller has read it
     * @return array{currency: string, other_currencies: list<array{currency: ?string, conversions: int, amount: float}>}
     */
    public function money(array $params, ?string $currency = null): array
    {
        return $this->atOneMoment(fn (): array => $this->moneyNow($params, $currency));
    }

    private function moneyNow(array $params, ?string $currency = null): array
    {
        $currency ??= $this->accountCurrency();
        $timezone = fn (): string => $this->accountTimezone();
        [$from, $to] = TimeBound::window($params, $timezone);
        if (($params['period'] ?? '') !== '') {
            [$periodFrom, $periodTo] = TimeBound::period($params['period'], $timezone);
            $from = $from === null ? $periodFrom : ($periodFrom === null ? $from : max($from, $periodFrom));
            $to = $to === null ? $periodTo : ($periodTo === null ? $to : min($to, $periodTo));
        }

        return [
            'currency' => $currency,
            'other_currencies' => RevenueCurrencies::forAnswer(RevenueCurrencies::others(
                new \Prosper202\Database\Connection($this->db),
                $this->userId,
                $currency,
                $from,
                $to
            )),
        ];
    }

    /**
     * What a report's money is in: `currency`, the account's, and
     * `other_currencies`, what the clicks the report covers earned in
     * another currency (or in none recorded), each with its conversions and
     * amount. No figure in `currency` holds any of it.
     *
     * @param array<string, mixed> $params
     * @param ?ReportMoney $ledger the report's ledger(), which read the account's currency
     * @return array{currency: string, other_currencies: list<array{currency: ?string, conversions: int, amount: float}>}
     */
    private function reportMoney(array $params, ?ReportMoney $ledger): array
    {
        $currencies = $ledger?->currencies;
        $others = [];
        if ($currencies !== null) {
            [$where, $binds, $types] = $this->filtered($params);
            $others = $currencies->totals(new Connection($this->db), $where, $binds, $types);
        }

        return [
            'currency' => $this->rowCurrency ??= $this->accountCurrency(),
            'other_currencies' => RevenueCurrencies::forAnswer($others),
        ];
    }

    /**
     * Up to $pages pages of breakdown() over the same parameters, and whether
     * rows were left after the last page read.
     *
     * @param array<string, string> $params a breakdown's, without limit or offset
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    public function breakdownPages(array $params, int $pages): array
    {
        return $this->atOneMoment(fn (): array => $this->breakdownPagesNow($params, $pages));
    }

    private function breakdownPagesNow(array $params, int $pages): array
    {
        if ($pages < 1 || array_key_exists('limit', $params) || array_key_exists('offset', $params)) {
            throw new \InvalidArgumentException('breakdownPages() sets limit and offset itself, over at least one page');
        }
        $rows = [];
        for ($page = 0; $page < $pages; $page++) {
            $answer = $this->breakdown($params + [
                'limit' => (string) self::BREAKDOWN_MAX_LIMIT,
                'offset' => (string) ($page * self::BREAKDOWN_MAX_LIMIT),
            ]);
            if (!is_array($answer['data'] ?? null) || !is_bool($answer['truncated'] ?? null)) {
                throw new DatabaseException('The ' . ($params['breakdown'] ?? '') . ' breakdown answered no rows list');
            }
            array_push($rows, ...$answer['data']);
            if (!$answer['truncated']) {
                return [$rows, false];
            }
        }

        return [$rows, true];
    }

    public function breakdown(array $params): array
    {
        return $this->atOneMoment(fn (): array => $this->breakdownNow($params));
    }

    private function breakdownNow(array $params): array
    {
        ReportFilter::rejectUnknown($params, self::reportParams('breakdown'));

        $breakdownType = $params['breakdown'] ?? '';
        if ($breakdownType === '') {
            $breakdownType = 'campaign';
        }
        $variables = $this->customVariables();
        $dimension = self::dimension($breakdownType, 'breakdown', $variables);

        $limit = self::wholeNumber($params, 'limit', 50, 1, self::BREAKDOWN_MAX_LIMIT, 'page with offset for more');
        $offset = self::wholeNumber($params, 'offset', 0, 0, PHP_INT_MAX, 'the number of rows to skip');
        $sortBy = self::sortField($params, 'total_clicks', self::ALLOWED_SORTS);
        $sortDir = self::sortDirection($params, 'DESC');
        $funnel = GoalFunnel::fromParam(new Connection($this->db), $this->userId, $params['goals'] ?? null);

        [$where, $binds, $types, $shown] = $this->filtered($params);
        $goalTotals = $funnel === null
            ? null
            : $this->goalTotals($funnel, 'WHERE ' . implode(' AND ', $where), $binds, $types, $shown);
        $ledger = $this->ledger($params, $shown);
        $rows = $this->dimensionRows(
            $dimension,
            $where,
            $binds,
            $types,
            $shown,
            $ledger,
            $sortBy,
            $sortDir,
            // One row past the page says whether rows remain (`truncated`).
            PageRows::fetchLimit($limit),
            $offset,
            $funnel,
            '',
            $this->conversionsJoin([$dimension], $params, $shown, $ledger)
        );

        [$rows, $truncated] = PageRows::cut($rows, $limit);

        $answer = [
            'data' => $rows,
            'breakdown' => $dimension->name,
            'available_breakdowns' => self::breakdownDimensions(),
            'available_variables' => array_keys($variables),
            'truncated' => $truncated,
            'limit' => $limit,
            'offset' => $offset,
        ];
        if ($funnel !== null) {
            $answer['goals'] = $funnel->steps();
            $answer['goal_totals'] = $goalTotals;
        }

        return $answer + $this->reportMoney($params, $ledger) + $this->ledgerMeta($ledger);
    }

    /**
     * GET /reports/waste: the odds that each row of a breakdown is losing
     * money, the money the sure ones waste, and lists of them to paste into
     * Google Ads, Meta, TikTok and Microsoft Advertising.
     *
     * Rows are judged on this install's own clicks, conversions and revenue
     * (late sales and repeat sales included: a click's income is all it has
     * earned so far), by Prosper202\Report\Waste\WasteScorer, against the
     * account's own totals over the same window and filters. The costliest
     * WASTE_MAX_ROWS rows are judged; `data` is `limit` of them from
     * `offset`, waste first, or only the verdicts `verdict` names. The totals and the
     * lists cover every row judged. A click younger than
     * WASTE_HORIZON_DAYS counts for the share of its sales the account's
     * measured delay says are in by $now (matured_cost, wasteDelayCurve()),
     * so a day still collecting sales is not read as a day without them.
     * Past the cut, the rows nobody judged are
     * still read for their names (wasteVetoes()): an exact negative that
     * would block one is not listed, and a cut search breakdown of more than
     * WASTE_VETO_MAX_ROWS rows lists no exact negatives and, as ever when
     * cut, no phrase negatives.
     *
     * Only real clicks are judged unless `show` says otherwise: a filtered
     * click (the owner's own, a listed address, a crawler, a repeat visit)
     * carries its tracker's CPC as cost, so the owner's test clicks on their
     * own brand term made it a negative keyword. A row that converted among
     * the clicks left out is never cut (wasteConverted()).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function waste(array $params, ?int $now = null): array
    {
        return $this->atOneMoment(fn (): array => $this->wasteNow($params, $now));
    }

    private function wasteNow(array $params, ?int $now = null): array
    {
        ReportFilter::rejectUnknown($params, self::reportParams('waste'));
        if (!array_key_exists('show', $params) || $params['show'] === '' || $params['show'] === null) {
            $params['show'] = 'real';
        }
        $show = $params['show'];

        $breakdownType = $params['breakdown'] ?? '';
        if ($breakdownType === '') {
            $breakdownType = 'keyword';
        }
        // Not by conversion: a goal's row is the clicks that reached it, so
        // none of them could be waste and the spend that was is in no row.
        $dimension = self::dimension($breakdownType, 'breakdown', $this->customVariables(), false);
        $limit = self::wholeNumber($params, 'limit', 50, 1, self::BREAKDOWN_MAX_LIMIT, 'the rows to list; the totals and fix lists cover every row judged');
        $offset = self::wholeNumber($params, 'offset', 0, 0, PHP_INT_MAX, 'the listed rows to skip');
        $targetCpa = self::positiveAmount($params, 'target_cpa', 'the most a conversion may cost');
        $targetRoas = self::positiveAmount($params, 'target_roas', 'revenue per unit of cost a row must earn; 1 is break-even');
        $payout = self::positiveAmount($params, 'payout', 'what one conversion is worth, in place of the recorded revenue');
        $verdicts = self::listParam($params, 'verdict', WasteScorer::VERDICTS);
        $platforms = self::listParam($params, 'platform', WasteFixes::PLATFORMS);
        if ($targetCpa !== null && ($targetRoas !== null || $payout !== null)) {
            throw new ValidationException('The rows cannot be judged as asked', [
                'target_cpa' => 'judges rows by cost per conversion alone, so it takes neither target_roas nor payout',
            ]);
        }

        [$where, $binds, $types, $shown] = $this->filtered($params);
        $ledger = $this->ledger($params, $shown);

        // The account's totals over the same clicks: the prior every row
        // starts from, and what a conversion is worth on average.
        $sum = self::summed($ledger);
        $totalSql = "SELECT
                " . self::metricsSelect($sum) . "
            FROM {$shown->table()} de
            {$ledger?->join}
            WHERE " . implode(' AND ', $where);
        $stmt = $this->prepare($totalSql);
        $this->bind($stmt, ($ledger?->types ?? '') . $types, ...[...($ledger?->binds ?? []), ...$binds]);
        $this->execute($stmt, 'Waste totals query failed');
        $account = self::typedMetrics($this->fetchAll($stmt, 'Waste totals query failed')[0] ?? []);

        $money = $this->reportMoney($params, $ledger);
        $model = null;
        $scorer = null;
        $delay = null;
        $rows = [];
        $truncated = false;
        $scored = [];
        $drains = [];
        $unchecked = false;
        $keptKeys = [];
        $keptGrams = [];
        $cutsUnchecked = false;
        $phraseLimit = false;
        $searchBreakdown = WasteFixes::kindOf($breakdownType) === 'search';
        // No spend in the window: nothing can be wasted, and there is no
        // model to settle, so the answer lists nothing.
        if ((float) $account['total_cost'] > 0.0) {
            // Revenue sets each row's target only when neither target_cpa
            // nor payout is given, and recorded revenue in several
            // currencies adds up to no amount in any of them.
            if ($targetCpa === null && $payout === null && ClickCurrencies::hasMoney($money['other_currencies'])) {
                throw new ValidationException('The rows cannot be judged as asked', [
                    'payout' => 'is needed: some of this period\'s revenue was recorded in another currency than '
                        . $money['currency'] . ' (other_currencies), so the recorded revenue cannot value a conversion. '
                        . 'Give payout (what a conversion is worth) or target_cpa (the most a conversion may cost)',
                ]);
            }
            try {
                $model = WasteModel::settle(
                    $targetCpa,
                    $targetRoas,
                    $payout,
                    (float) $account['total_cost'],
                    (float) $account['total_leads'],
                    // Refunds can take the net below 0, as they can a row's
                    // (WasteScorer::figure()): the clicks earned nothing.
                    max(0.0, (float) $account['total_income'])
                );
            } catch (WasteModelException $e) {
                throw new ValidationException('The rows cannot be judged as asked', [$e->field => $e->reason]);
            }

            $now ??= time();
            $delay = $this->wasteDelayCurve($params, $now);
            $rows = $this->dimensionRows(
                $dimension,
                $where,
                $binds,
                $types,
                $shown,
                $ledger,
                'total_cost',
                'DESC',
                PageRows::fetchLimit(self::WASTE_MAX_ROWS),
                0,
                moreSelect: $delay === null ? '' : self::maturedCostSql($ledger?->costSql() ?? 'de.cost', $delay['curve'], $now)
            );
            [$rows, $truncated] = PageRows::cut($rows, self::WASTE_MAX_ROWS);
            $candidates = $searchBreakdown && !$truncated ? WasteScorer::wordDrainCandidates($rows) : [];
            $phraseLimit = $candidates === null;
            // Every click is judged under show=all, so none converted elsewhere.
            $elsewhere = [];
            if ($show !== 'all') {
                [$elsewhere, $keptKeys, $keptGrams, $cutsUnchecked] = $this->wasteConverted(
                    $dimension,
                    $params,
                    $rows,
                    $candidates ?? [],
                );
            }
            foreach ($rows as $i => $row) {
                $all = $elsewhere[(string) $row['id']] ?? 0;
                $rows[$i]['converted_elsewhere'] = max(0, $all - (int) $row['total_leads']);
                if ($delay !== null) {
                    $matured = $row['matured_cost'] ?? null;
                    if (!is_numeric($matured)) {
                        throw new DatabaseException('Waste matured spend is not a number');
                    }
                    $rows[$i]['matured_cost'] = min((float) $row['total_cost'], max(0.0, (float) $matured));
                }
            }

            $scorer = WasteScorer::fitted($model, $rows);
            $scored = $scorer->score($rows);
            if ($searchBreakdown && !$truncated && !$cutsUnchecked && !$phraseLimit) {
                $drains = $scorer->wordDrains($rows, vetoGrams: $keptGrams, candidates: $candidates);
            }
            if ($truncated && $searchBreakdown) {
                $keys = WasteFixes::exactKeys($scored);
                [$pastTheCut, $unchecked] = $this->wasteVetoes($dimension, $where, $binds, $types, $shown, $rows, $keys);
                $keptKeys += $pastTheCut;
            }
        }
        $listed = $verdicts === null
            ? $scored
            : array_values(array_filter($scored, static fn (array $r): bool => in_array($r['verdict'], $verdicts, true)));

        $page = array_slice($listed, $offset, $limit);
        if ($scorer !== null) {
            $page = array_map($scorer->withSpendToBeSure(...), $page);
        }

        return [
            'data' => array_map(static function (array $row): array {
                $row['overspend'] = round($row['overspend'], 2);
                return $row;
            }, $page),
            'breakdown' => $breakdownType,
            'show' => $show,
            'totals' => WasteScorer::totals($scored),
            'account' => [
                'total_cost' => $account['total_cost'],
                'total_leads' => $account['total_leads'],
                'total_income' => $account['total_income'],
            ],
            'model' => $model?->describe($scorer?->describePrior() ?? []),
            'delay' => $delay === null ? null : $delay['describe'],
            'word_drains' => array_map(static function (array $drain): array {
                $drain['total_cost'] = round($drain['total_cost'], 2);
                $drain['total_income'] = round($drain['total_income'], 2);
                $drain['overspend'] = round($drain['overspend'], 2);
                return $drain;
            }, $drains),
            'word_drains_limited' => $phraseLimit,
            'fixes' => WasteFixes::forPlatforms(
                $breakdownType,
                $scored,
                $drains,
                $platforms,
                WasteScorer::unjudged($rows),
                $unchecked,
                $cutsUnchecked,
                $keptKeys
            ),
            'listed' => max(0, min($limit, count($listed) - $offset)),
            'matching' => count($listed),
            'limit' => $limit,
            'offset' => $offset,
            'truncated' => $truncated,
            'rows_judged' => count($scored),
        ] + $money + $this->ledgerMeta($ledger);
    }

    /**
     * The breakdown's conversions over every click the filters take, `show`
     * aside: a row the judged clicks show with no sale may have one among
     * the clicks `show` leaves out (a repeat visit that bought), and a cut
     * would block it. Answers the conversions of each row read, by id; of a
     * search breakdown's rows not read that converted, what a negative
     * reads of them: their exact keys and any words and pairs in the
     * candidate vocabulary, since only a row read is cut; and true when more than
     * WASTE_VETO_MAX_ROWS rows converted, which are not read: then no row
     * is cut. Read unbuffered, keeping no name: at that bound, with names
     * at their column's width, the rows held whole ran past the memory of a
     * request (WasteMemoryBoundIntegrationTest).
     *
     * @param array<string, mixed> $params
     * @param list<array<string, mixed>> $read the rows the breakdown read
     * @param array<string, true> $wantGrams the candidates from the rows read
     * @return array{0: array<string, int>, 1: array<string, true>, 2: array<string, true>, 3: bool}
     */
    private function wasteConverted(ReportDimension $dimension, array $params, array $read, array $wantGrams): array
    {
        $readIds = [];
        $wantKeys = [];
        $search = WasteFixes::kindOf($dimension->name) === 'search';
        foreach ($read as $r) {
            $readIds[(string) $r['id']] = true;
            $name = $r['name'] ?? null;
            // As WasteFixes::exactKey() and WasteScorer::wordDrains() read a row's name.
            if ($search && is_scalar($name)) {
                $wantKeys[WasteFixes::exactKeyOf((string) $name)] = true;
            }
        }

        [$where, $binds, $types, $shown] = $this->filtered(['show' => 'all'] + $params);
        $sql = "SELECT $dimension->idSql AS id, $dimension->nameSql AS converted_name, SUM(de.leads) AS converted
            FROM {$shown->table()} de
            $dimension->join
            WHERE " . implode(' AND ', $where) . "
            GROUP BY $dimension->groupSql
            HAVING SUM(de.leads) > 0
            LIMIT ?";
        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types . 'i', ...[...$binds, self::WASTE_VETO_MAX_ROWS + 1]);
        $this->execute($stmt, 'Waste conversion check failed');
        $id = $name = $count = null;
        if (!$stmt->bind_result($id, $name, $count)) {
            $stmt->close();
            throw new DatabaseException('Waste conversion check failed');
        }

        $sanitize = $dimension->visitorAuthored;
        $converted = [];
        $keys = [];
        $grams = [];
        $seen = 0;
        try {
            while (($fetched = $stmt->fetch()) !== null) {
                if ($fetched === false) {
                    throw new DatabaseException('Waste conversion check failed');
                }
                if (++$seen > self::WASTE_VETO_MAX_ROWS) {
                    return [[], [], [], true];
                }
                $key = (string) $id;
                if (isset($readIds[$key])) {
                    $converted[$key] = ($converted[$key] ?? 0) + (int) $count;
                    continue;
                }
                if (!$search || !is_string($name)) {
                    continue;
                }
                $clean = $sanitize ? (string) ResponseSanitizer::cleanVisitorString($name) : $name;
                $exact = WasteFixes::exactKeyOf($clean);
                if (isset($wantKeys[$exact])) {
                    $keys[$exact] = true;
                }
                if ($wantGrams !== []) {
                    $grams += array_intersect_key(WasteScorer::gramsOf($clean), $wantGrams);
                }
            }
        } finally {
            $stmt->free_result();
            $stmt->close();
        }

        return [$converted, $keys, $grams, false];
    }

    /**
     * How the account's sales arrive after the click, for a waste window
     * that reaches into the last WASTE_HORIZON_DAYS before $now; null when
     * every click in it is older, so all its sales are in. Measured as
     * GET /reports/late-sales measures it, on the converted clicks of the
     * WASTE_HISTORY_DAYS before the horizon under the same filters, one
     * curve for the account, leaning on the WASTE_FALLBACK_CURVE preset by
     * LateSalesEstimate::SHRINK sales' worth.
     *
     * @param array<string, mixed> $params already through rejectUnknown()
     * @return ?array{curve: LagCurve, describe: array<string, mixed>}
     */
    private function wasteDelayCurve(array $params, int $now): ?array
    {
        $horizon = self::WASTE_HORIZON_DAYS;
        [, $to] = ReportFilter::bounds($params, fn (): string => $this->accountTimezone());
        $cohortTo = $now - $horizon * 86400;
        if ($to !== null && $to < $cohortTo) {
            return null;
        }
        $filters = array_diff_key($params, array_flip([...ReportFilter::WINDOW, ...self::WASTE_PARAMS]));
        [$where, $binds, $types, $shown] = $this->filtered($filters);
        $where[] = 'de.click_time >= ?';
        $where[] = 'de.click_time < ?';
        $where[] = 'de.leads > 0';
        $where[] = $shown->counted('cl');
        array_push($binds, $cohortTo - self::WASTE_HISTORY_DAYS * 86400, $cohortTo);
        $types .= 'ii';
        $hourly = LagCurve::HOURLY_DAYS * 86400;
        $dailyFrom = LagCurve::HOURLY_DAYS * 24 - LagCurve::HOURLY_DAYS;
        // Each converted click's delay to its first counted sale, bucketed
        // as LagCurve::bucketOf() buckets it (-1 at or past the horizon) and
        // counted by bucket in SQL, so one row per bucket comes back.
        $stmt = $this->prepare("SELECT lag_bucket, COUNT(*) AS sales FROM (
                SELECT CASE
                    WHEN lag_seconds >= " . ($horizon * 86400) . " THEN -1
                    WHEN lag_seconds < $hourly THEN FLOOR(lag_seconds / 3600)
                    ELSE $dailyFrom + FLOOR(lag_seconds / 86400) END AS lag_bucket
                FROM (
                    SELECT GREATEST(MIN(CAST(cl.conv_time AS SIGNED)) - CAST(de.click_time AS SIGNED), 0) AS lag_seconds
                    FROM {$shown->table()} de
                    {$shown->logs('INNER', 'cl')} AND cl.reverses_conv_id IS NULL
                    WHERE " . implode(' AND ', $where) . '
                    GROUP BY de.click_id, de.click_time
                ) lags
            ) bucketed
            GROUP BY lag_bucket');
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Waste delay query failed');
        $lags = [];
        $after = 0;
        $count = LagCurve::bucketCount($horizon);
        foreach ($this->fetchAll($stmt, 'Waste delay query failed') as $row) {
            $bucket = filter_var($row['lag_bucket'] ?? null, FILTER_VALIDATE_INT);
            $sales = filter_var($row['sales'] ?? null, FILTER_VALIDATE_INT);
            if ($bucket === false || $sales === false || $sales < 0 || $bucket < -1 || $bucket >= $count) {
                throw new DatabaseException('Waste delay query failed');
            }
            if ($bucket === -1) {
                $after += $sales;
            } else {
                $lags[$bucket] = $sales;
            }
        }
        $preset = LagCurve::preset(self::WASTE_FALLBACK_CURVE, $horizon);
        $measured = array_sum($lags);
        [$curve, , $weight] = LateSalesEstimate::shrunk(
            LagCurve::measured($lags, $horizon),
            $measured,
            $preset,
            'preset'
        );

        return [
            'curve' => $curve,
            'describe' => [
                'horizon_days' => $horizon,
                'history_window' => ['from' => $cohortTo - self::WASTE_HISTORY_DAYS * 86400, 'to' => $cohortTo],
                'sales_measured' => $measured,
                'sales_after_horizon' => $after,
                'measured_weight' => round($weight, 4),
                'fallback_curve' => self::WASTE_FALLBACK_CURVE,
                'median_days' => $curve->daysTo(0.5),
                'days_to_90' => $curve->daysTo(0.9),
            ],
        ];
    }

    /**
     * SQL for a breakdown row's matured spend: each click's cost times the
     * share of its sales $curve says are in by $now, read at the middle of
     * the hour (first days) or day its age falls in; a click as old as the
     * horizon counts whole, and one stamped after $now counts nothing. The
     * shares are this code's numbers, written into the statement.
     */
    private static function maturedCostSql(string $cost, LagCurve $curve, int $now): string
    {
        $horizon = $curve->horizonDays();
        $shares = array_map(static fn (float $s): string => sprintf('%.8F', $s), $curve->atBucketMiddles());
        $hourly = array_slice($shares, 0, LagCurve::HOURLY_DAYS * 24);
        $daily = array_slice($shares, LagCurve::HOURLY_DAYS * 24);
        $age = "($now - CAST(de.click_time AS SIGNED))";
        $share = "CASE
                    WHEN $age >= " . ($horizon * 86400) . " THEN 1
                    WHEN $age < 0 THEN 0
                    WHEN $age < " . (LagCurve::HOURLY_DAYS * 86400) . "
                        THEN ELT(FLOOR($age / 3600) + 1, " . implode(', ', $hourly) . ")
                    ELSE ELT(FLOOR($age / 86400) - " . (LagCurve::HOURLY_DAYS - 1) . ', '
                        . implode(', ', $daily) . ') END';

        return ",\n                SUM($cost * ($share)) AS matured_cost";
    }

    /**
     * The rows of a cut search breakdown that the cut left out and that a
     * negative on the exact list would also block: they were never judged,
     * and a cheap converting twin of a costly waste row is what sorts last
     * by cost. Read by id and name over the same window, filters and
     * account as the breakdown, and folded as the breakdown's names are
     * (ResponseSanitizer, then WasteFixes::exactKeyOf()), since the folding
     * has no SQL spelling; answered as the exact keys they share, read
     * unbuffered (wasteConverted()). The second element is true when the
     * window holds more than WASTE_VETO_MAX_ROWS rows, which are not read:
     * no exact negative is then listed.
     *
     * @param list<string> $where
     * @param list<int|string> $binds
     * @param list<array<string, mixed>> $read the rows the breakdown read
     * @param array<string, true> $keys WasteFixes::exactKeys() of the rows judged
     * @return array{0: array<string, true>, 1: bool}
     */
    private function wasteVetoes(
        ReportDimension $dimension,
        array $where,
        array $binds,
        string $types,
        ShowRows $shown,
        array $read,
        array $keys
    ): array {
        if ($keys === []) {
            return [[], false];
        }
        $sql = "SELECT $dimension->idSql AS id, $dimension->nameSql AS veto_name
            FROM {$shown->table()} de
            $dimension->join
            WHERE " . implode(' AND ', $where) . "
            GROUP BY $dimension->groupSql
            LIMIT ?";
        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types . 'i', ...[...$binds, self::WASTE_VETO_MAX_ROWS + 1]);
        $this->execute($stmt, 'Waste exact negative check failed');
        $id = $name = null;
        if (!$stmt->bind_result($id, $name)) {
            $stmt->close();
            throw new DatabaseException('Waste exact negative check failed');
        }

        $readIds = [];
        foreach ($read as $r) {
            $readIds[(string) $r['id']] = true;
        }
        $sanitize = $dimension->visitorAuthored;
        $vetoes = [];
        $seen = 0;
        try {
            while (($fetched = $stmt->fetch()) !== null) {
                if ($fetched === false) {
                    throw new DatabaseException('Waste exact negative check failed');
                }
                if (++$seen > self::WASTE_VETO_MAX_ROWS) {
                    return [[], true];
                }
                if (isset($readIds[(string) $id]) || !is_string($name)) {
                    continue;
                }
                $exact = WasteFixes::exactKeyOf($sanitize ? (string) ResponseSanitizer::cleanVisitorString($name) : $name);
                if (isset($keys[$exact])) {
                    $vetoes[$exact] = true;
                }
            }
        } finally {
            $stmt->free_result();
            $stmt->close();
        }

        return [$vetoes, false];
    }

    /**
     * $name as an amount above 0, to six decimals; absent or '' is null.
     * Anything else is a 422 naming it: `target_cpa=abc` was never a target
     * of 0 (CLAUDE.md #4).
     *
     * @param array<string, mixed> $params
     */
    private static function positiveAmount(array $params, string $name, string $what): ?float
    {
        if (!array_key_exists($name, $params) || $params[$name] === '' || $params[$name] === null) {
            return null;
        }
        $text = is_string($params[$name]) ? trim($params[$name]) : (is_int($params[$name]) || is_float($params[$name]) ? (string) $params[$name] : '');
        if (preg_match('/^[0-9]{1,12}(\.[0-9]{1,6})?$/D', $text) !== 1 || (float) $text <= 0.0) {
            throw new ValidationException('Invalid ' . $name, [$name => "A number above 0, like 25 or 1.5: $what"]);
        }

        return (float) $text;
    }

    /**
     * $name as a comma-separated list from $allowed; absent or '' is null
     * (all of them). An unknown entry is a 422 naming the valid ones.
     *
     * @param array<string, mixed> $params
     * @param list<string> $allowed
     * @return list<string>|null
     */
    private static function listParam(array $params, string $name, array $allowed): ?array
    {
        if (!array_key_exists($name, $params) || $params[$name] === '' || $params[$name] === null) {
            return null;
        }
        $value = $params[$name];
        $entries = is_string($value) ? array_map('trim', explode(',', $value)) : [];
        $entries = array_values(array_unique($entries));
        if ($entries === [] || array_diff($entries, $allowed) !== []) {
            throw new ValidationException('Invalid ' . $name, [$name => 'One or more of ' . implode(', ', $allowed) . ', comma separated']);
        }

        return array_values(array_intersect($allowed, $entries));
    }

    /**
     * A breakdown's rows: one per stored value of the dimension, with
     * metricsSelect()'s figures, typed, and a visitor's text cleaned, with
     * each row's goal funnel when $funnel is given. The id breaks ties after
     * the sort (many rows share 0 clicks), so offset paging neither skips nor repeats a row between pages.
     *
     * A dimension that splits by conversion reads $conversions
     * (conversionsJoin()): its rows are over the parts of each click
     * (LedgerLevels), and the clicks with no conversion are in no row. A
     * click is in the funnel of the one row that counts it.
     *
     * @param list<string> $where
     * @param list<int|string> $binds
     * @return list<array<string, mixed>>
     */
    private function dimensionRows(
        ReportDimension $dimension,
        array $where,
        array $binds,
        string $types,
        ShowRows $shown,
        ?ReportMoney $ledger,
        string $sortBy,
        string $sortDir,
        int $fetch,
        int $offset,
        ?GoalFunnel $funnel = null,
        string $moreSelect = '',
        string $conversions = ''
    ): array {
        $sum = $this->sumsOf($dimension, $ledger);
        $split = $dimension->splitsByConversion();
        if ($split) {
            $where[] = LedgerLevels::converted('de');
        }
        $funnelJoin = '';
        $funnelSelect = '';
        if ($funnel !== null) {
            [$funnelTypes, $funnelBinds] = $funnel->joinBinds();
            $binds = [...$funnelBinds, ...$binds];
            $types = $funnelTypes . $types;
            $funnelJoin = $funnel->join($shown);
            $funnelSelect = ",\n                " . $funnel->select($split ? LedgerLevels::carriesTheClick() : null);
        }
        if ($ledger !== null) {
            $binds = [...$ledger->binds, ...$binds];
            $types = $ledger->types . $types;
        }

        $whereClause = 'WHERE ' . implode(' AND ', $where);

        $extraSelect = '';
        foreach ($dimension->extra as $alias => $expr) {
            $extraSelect .= "\n                $expr as $alias,";
        }

        $by = $split || $moreSelect !== '' ? null : self::BREAKDOWNS[$dimension->name]['de_id'] ?? null;
        if ($by === null || $by === 'click_id') {
            // Named by the click itself, or by its parts: there is no id to add the clicks up by.
            $straight = '';
            $tie = $split ? 'id' : $dimension->idSql;
            $metrics = self::metricsSelect($sum) . $funnelSelect . $moreSelect;
            $from = "{$shown->table()} de
            {$ledger?->join}
            $dimension->join
            $conversions
            $funnelJoin
            $whereClause
            GROUP BY {$dimension->groupBy('id')}";
        } else {
            // Added up by the id the click holds, then named: named first,
            // every click carried its name through the grouping. STRAIGHT_JOIN
            // reads the sums first, ordered by columns of their own ($tie), so
            // names are read only as far as the page goes. SQL_BIG_RESULT
            // groups by sorting: visitors' values are too many for a table.
            $straight = 'STRAIGHT_JOIN';
            // One id is one row, unless the name is a step further off: a
            // domain has many URLs, a device type many models.
            $many = isset(self::BREAKDOWNS[$dimension->name]['join']) && $dimension->name !== 'ip';
            $tie = $many ? $dimension->idSql : "de.$by";
            $sum = self::readBack($ledger, $many ? 'SUM(de.%s)' : 'de.%s');
            $metrics = self::metricsSelect($sum) . $funnel?->selectSummed($many);
            $columns = "SQL_BIG_RESULT de.user_id, de.$by," . ($funnel === null ? '' : $funnel->select() . ',');
            $from = self::summedClicks($ledger, $shown, "$funnelJoin $whereClause GROUP BY de.user_id, de.$by", $columns) . "
            $dimension->join" . ($many ? "\n            GROUP BY $dimension->groupSql" : '');
        }
        $orderBy = self::metricOrder($sum, $sortBy, $sortDir);
        $sql = "SELECT $straight
                $dimension->idSql as id,
                $dimension->nameSql as name,$extraSelect
                $metrics
            FROM $from
            ORDER BY $orderBy, $tie ASC
            LIMIT ? OFFSET ?";

        $binds[] = $fetch;
        $types .= 'i';
        $binds[] = $offset;
        $types .= 'i';

        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Breakdown query failed');
        $result = $stmt->get_result();
        if ($result === false) {
            // Read as an empty result set this was "no traffic", and a pager
            // stopped as though it had every row (CLAUDE.md #1).
            $stmt->close();
            throw new DatabaseException('Breakdown query failed');
        }

        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $row = $dimension->present($row['id'], $row['name'], array_intersect_key($row, $dimension->extra)) + $row;
            $metrics = $this->rowMetrics($row);
            if ($funnel !== null) {
                [$row, $steps] = $funnel->take($row, $metrics['total_clicks']);
                $metrics['goals'] = $steps;
            }
            $rows[] = array_merge(ClickCurrencies::withoutColumns($row), $metrics);
        }
        $stmt->close();

        return $rows;
    }

    /**
     * The figures of a report row, in the order it answers them.
     *
     * @return list<string>
     */
    public static function metricFields(): array
    {
        return self::METRIC_FIELDS;
    }

    /**
     * The campaign breakdown's figures as a derived table, for
     * CampaignsController::overview() to join its campaigns to: a row per
     * campaign with clicks in the window, its id as `figures_campaign_id`.
     * `others` are its columns of revenue in other currencies, and `row`
     * types a row's figures as the breakdown does. `answer` is what the
     * breakdown says beside its rows (the currency, the revenue in others,
     * the spend ledger's part). `ledger` is held until the SQL has run: the
     * rows it joins are deleted with the object. The SQL is for the same
     * moment: the caller reads it within its own atOneMoment().
     *
     * @param array<string, mixed> $params the window and `show`
     * @return array{sql: string, others: list<string>, binds: list<int|string>, types: string, answer: array<string, mixed>, row: \Closure(array<string, mixed>): array<string, mixed>, ledger: ?ReportMoney}
     */
    public function campaignFigures(array $params): array
    {
        return $this->atOneMoment(fn (): array => $this->campaignFiguresNow($params));
    }

    private function campaignFiguresNow(array $params): array
    {
        [$where, $binds, $types, $shown] = $this->filtered($params);
        $ledger = $this->ledger($params, $shown);

        return [
            'sql' => 'SELECT ref.aff_campaign_id AS figures_campaign_id, ' . self::metricsSelect(self::summed($ledger)) . "
                FROM {$shown->table()} de
                {$ledger?->join}
                " . self::dimensionJoin('campaign') . '
                WHERE ' . implode(' AND ', $where) . '
                GROUP BY ref.aff_campaign_id',
            'others' => $ledger?->currencies?->columnNames() ?? [],
            'binds' => [...($ledger->binds ?? []), ...$binds],
            'types' => ($ledger->types ?? '') . $types,
            'answer' => $this->reportMoney($params, $ledger) + $this->ledgerMeta($ledger),
            'row' => fn (array $row): array => $this->rowMetrics($row),
            'ledger' => $ledger,
        ];
    }

    /**
     * The funnel over every click the window and the filters select, as one
     * row: a breakdown's rows leave out the clicks with no value for their
     * dimension, so their steps need not sum to this.
     *
     * @param list<int|string> $binds the WHERE's
     * @return array{total_clicks: int, goals: list<array<string, int|float>>}
     */
    private function goalTotals(GoalFunnel $funnel, string $whereClause, array $binds, string $types, ShowRows $shown): array
    {
        [$funnelTypes, $funnelBinds] = $funnel->joinBinds();
        $sql = "SELECT COALESCE(SUM(de.clicks), 0) as total_clicks,
                " . $funnel->select() . "
            FROM {$shown->table()} de
            " . $funnel->join($shown) . "
            $whereClause";
        $stmt = $this->prepare($sql);
        $this->bind($stmt, $funnelTypes . $types, ...$funnelBinds, ...$binds);
        $this->execute($stmt, 'Goal funnel totals query failed');
        $row = $this->resultOf($stmt, 'Goal funnel totals query failed')->fetch_assoc();
        $stmt->close();
        if (!is_array($row)) {
            throw new DatabaseException('Goal funnel totals query returned no row');
        }
        $clicks = $row['total_clicks'];
        if (!is_int($clicks) && !(is_string($clicks) && preg_match('/^[0-9]+$/D', $clicks) === 1)) {
            throw new DatabaseException('Goal funnel total_clicks is not a count');
        }
        $clicks = (int) $clicks;
        [, $steps] = $funnel->take($row, $clicks);

        return ['total_clicks' => $clicks, 'goals' => $steps];
    }

    /**
     * The Overview's Group Overview: traffic grouped by up to four
     * breakdown dimensions, each group's rows under it, every group with
     * its totals (the page's ReportSummaryForm). `by` names the levels,
     * outermost first: `by=ppc_network,campaign,keyword`.
     *
     * Unlike a breakdown, a group keeps the clicks a level has no value for
     * (no keyword, a direct link's landing page): they are its `none` child
     * (id and name null), as the page's "[No keyword]" row, so a group's
     * totals are the sum of its children's. The levels that split a click by
     * its conversions keep that: the click's own figures sit on one of its
     * parts (LedgerLevels). Children are sorted by name, or
     * by `sort`; the `none` child comes last.
     *
     * Every group's metrics, and the totals, are metricsSelect() computed by
     * the database in the one query, from the sums of the group's rows: an
     * innermost group's own, an outer group's and the totals' summed over a
     * window of the innermost groups. So a group answers what a breakdown
     * and the summary answer for the same rows, to the digit and as the same
     * JSON number; divided in PHP's floats, one lead in three click-throughs
     * was a conv_rate of 33.33333333333333 here and 33.3333 there.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function groups(array $params): array
    {
        return $this->atOneMoment(fn (): array => $this->groupsNow($params));
    }

    private function groupsNow(array $params): array
    {
        ReportFilter::rejectUnknown($params, self::reportParams('groups'));
        $levels = self::levels($params);
        if ($levels === [] || count($levels) > self::GROUPS_MAX_LEVELS) {
            throw new ValidationException('Invalid by', ['by' => 'One to ' . self::GROUPS_MAX_LEVELS . ' dimensions, comma separated, outermost first, from: '
                . implode(', ', self::breakdownDimensions()) . ', or var:<parameter> for a traffic source\'s custom variable']);
        }
        $variables = $this->customVariables();
        $dimensions = array_map(static fn (string $level): ReportDimension => self::dimension($level, 'by', $variables), $levels);
        if (count(array_unique($levels)) !== count($levels)) {
            throw new ValidationException('Invalid by', ['by' => 'Each dimension once']);
        }
        $sortBy = self::sortField($params, 'name', ['name', ...self::METRIC_FIELDS]);
        $sortDir = self::sortDirection($params, $sortBy === 'name' ? 'ASC' : 'DESC');

        [$where, $binds, $types, $shown] = $this->filtered($params);
        $ledger = $this->ledger($params, $shown);
        $currencies = $ledger?->currencies;
        $cost = $ledger?->costSql() ?? 'de.cost';
        $income = $ledger?->incomeSql() ?? 'de.income';
        if ($ledger !== null) {
            $binds = [...$ledger->binds, ...$binds];
            $types = $ledger->types . $types;
        }
        $conversions = $this->conversionsJoin($dimensions, $params, $shown, $ledger);
        $sums = $conversions !== '' ? $this->conversionSums($ledger) : [
            'clicks' => 'SUM(de.clicks)', 'click_out' => 'SUM(de.click_out)', 'leads' => 'SUM(de.leads)',
            'income' => 'SUM(' . $income . ')', 'cost' => 'SUM(' . $cost . ')',
        ];
        $last = count($levels) - 1;
        // The metrics of a group, from its innermost groups' sums as $over names them.
        $of = static fn (callable $over, string $prefix = ''): string => self::metricsSelect(new ReportSums($over, $currencies, $over), $prefix);
        $select = [];
        $joins = [];
        $group = [];
        $metrics = [$of(static fn (string $column): string => "leaf.$column")];
        $windows = [];
        foreach ($dimensions as $n => $dimension) {
            $alias = static fn (string $sql): string => (string) preg_replace(
                '/\\b(' . implode('|', self::JOIN_ALIASES) . ')\\b/',
                '${1}' . $n,
                $sql
            );
            // Left joins: a click with no value at this level stays in its
            // parent's totals, as the page's "[No …]" row.
            $joins[] = str_replace('INNER JOIN', 'LEFT JOIN', $alias($dimension->join));
            $select[] = $alias($dimension->idSql) . " AS l{$n}_id";
            $select[] = $alias($dimension->nameSql) . " AS l{$n}_name";
            foreach ($dimension->extra as $key => $expr) {
                $select[] = $alias($expr) . " AS l{$n}_x_$key";
            }
            $group[] = $alias($dimension->groupBy("l{$n}_id"));
            if ($n < $last) {
                // An outer group is keyed by its id under its parent's, as
                // the tree below keys it; NULL ids partition together, as
                // `none`.
                $windows[] = "w$n AS (PARTITION BY "
                    . implode(', ', array_map(static fn (int $k): string => "leaf.l{$k}_id", range(0, $n))) . ')';
                $over = static fn (string $column): string => "SUM(leaf.$column) OVER w$n";
                $metrics[] = $of($over, "g{$n}_");
            }
        }
        $metrics[] = $of(static fn (string $column): string => "SUM(leaf.$column) OVER ()", 't_');

        // The clicks added up by the ids they hold, then named and grouped as
        // the levels name them: ids that name nothing are one `none`. A
        // publisher, a custom variable or a conversion is named by the click
        // itself, so there each click is read.
        $ids = array_unique(array_map(static fn (string $level): string => self::BREAKDOWNS[$level]['de_id'] ?? 'click_id', $levels));
        $whereClause = 'WHERE ' . implode(' AND ', $where);
        if (in_array('click_id', $ids, true)) {
            $clicks = $shown->table() . ' de';
            $others = $conversions === '' ? $currencies?->columns() ?? '' : '';
            $rest = $conversions . ' ' . $ledger?->join . ' ' . $whereClause;
        } else {
            $by = 'de.user_id, de.' . implode(', de.', $ids);
            $clicks = self::summedClicks($ledger, $shown, "$whereClause GROUP BY $by", "SQL_BIG_RESULT $by,");
            $added = static fn (string $column): string => "SUM(de.$column)";
            $sums = array_combine(array_keys($sums), array_map($added, array_keys($sums)));
            $others = $currencies?->columns($added) ?? '';
            $rest = '';
        }

        // The innermost groups' five sums, then every level's metrics from
        // them. The cut at one past the most that is served also bounds what
        // the windows read.
        $sql = 'SELECT leaf.*,
                ' . implode(",\n                ", $metrics) . '
            FROM (SELECT ' . implode(', ', $select) . ',
                    ' . implode(', ', array_map(static fn (string $sum, string $column): string => "$sum AS $column", $sums, array_keys($sums)))
                    . $others . '
                FROM ' . $clicks . '
                ' . implode("\n                ", $joins) . '
                ' . $rest . '
                GROUP BY ' . implode(', ', $group) . '
                LIMIT ?) leaf'
            . ($windows === [] ? '' : "\n            WINDOW " . implode(', ', $windows));
        $binds[] = self::GROUPS_MAX_ROWS + 1;
        $types .= 'i';

        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Group report query failed');
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            throw new DatabaseException('Group report query failed');
        }
        $leaves = $result->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        if (count($leaves) > self::GROUPS_MAX_ROWS) {
            throw new ValidationException('Too many groups', [
                'by' => 'More than ' . self::GROUPS_MAX_ROWS . ' groups at the innermost level: use fewer or coarser levels, a shorter period, or a filter',
            ]);
        }

        // No rows is the summary's answer for no rows: every metric 0.
        $total = $leaves === [] ? $this->rowMetrics([]) : $this->prefixedMetrics($leaves[0], 't_');
        $root = ['children' => []];
        foreach ($leaves as $leaf) {
            $node = &$root;
            foreach ($dimensions as $n => $dimension) {
                $extra = [];
                foreach (array_keys($dimension->extra) as $x) {
                    $extra[$x] = $leaf["l{$n}_x_$x"];
                }
                $group = $dimension->present($leaf["l{$n}_id"], $leaf["l{$n}_name"], $extra);
                $key = $group['id'] === null ? 'none' : 'id:' . $group['id'];
                if ($n === $last && isset($node['children'][$key])) {
                    // Two rows for one group would each hold part of its
                    // figures; keeping either is a silent drop of the other.
                    throw new DatabaseException("Group report read one $dimension->name group twice");
                }
                if (!isset($node['children'][$key])) {
                    $node['children'][$key] = ['breakdown' => $dimension->name] + $group
                        + $this->prefixedMetrics($leaf, $n === $last ? '' : "g{$n}_")
                        + ($n < $last ? ['children' => []] : []);
                }
                $node = &$node['children'][$key];
            }
            unset($node);
        }

        return [
            'data' => self::presentGroups($root['children'], $sortBy, $sortDir),
            'totals' => $total,
            'by' => $levels,
            'available_breakdowns' => self::breakdownDimensions(),
            'available_variables' => array_keys($variables),
        ] + $this->reportMoney($params, $ledger) + $this->ledgerMeta($ledger);
    }

    /**
     * A dimension's join onto 202_dataengine `de` as the alias `ref`: its own
     * `join` when it has one, else its table on its id, within the click's
     * account for ACCOUNT_DIMENSIONS (a rule, and a rule's redirect, through
     * its rotator, which is the account's).
     */
    private static function dimensionJoin(string $dimension): string
    {
        $bd = self::BREAKDOWNS[$dimension];
        if (isset($bd['join'])) {
            return $bd['join'];
        }
        if ($dimension === 'chatgpt') {
            return ChatGptVisit::dimensionJoin();
        }
        $on = "de.{$bd['de_id']} = ref.{$bd['id']}";
        if (in_array($dimension, self::ACCOUNT_DIMENSIONS, true)) {
            $on .= ' AND ref.user_id = de.user_id';
        } elseif ($dimension === 'rotator_rule') {
            $on .= ' AND ref.rotator_id IN (SELECT ro.id FROM 202_rotators ro WHERE ro.user_id = de.user_id)';
        } elseif ($dimension === 'rotator_rule_redirect') {
            $on .= ' AND ref.rule_id IN (SELECT rr.id FROM 202_rotator_rules rr'
                . ' JOIN 202_rotators ro ON ro.id = rr.rotator_id WHERE ro.user_id = de.user_id)';
        }

        return "INNER JOIN {$bd['table']} ref ON $on";
    }

    /**
     * A breakdown as another answer groups 202_dataengine `de` by it: the
     * join the breakdown report makes (dimensionJoin(), so its account
     * scope is the report's), the group's id and its name, both over the
     * alias `ref`. Null for a name the reports do not break down by.
     *
     * @return array{join: string, id: string, name: string}|null
     */
    public static function breakdownSql(string $dimension): ?array
    {
        if (!isset(self::BREAKDOWNS[$dimension])) {
            return null;
        }
        $bd = self::BREAKDOWNS[$dimension];

        return [
            'join' => self::dimensionJoin($dimension),
            'id' => "ref.{$bd['id']}",
            'name' => $bd['name_sql'] ?? "ref.{$bd['name']}",
        ];
    }

    /**
     * One group's metrics from a row that holds several groups': the
     * columns metricsSelect() named with $prefix, as rowMetrics() serves them. A
     * column the query did not select is an error, never a 0.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function prefixedMetrics(array $row, string $prefix): array
    {
        $metrics = ClickCurrencies::ownColumns($row, $prefix);
        foreach (self::METRIC_FIELDS as $field) {
            if (!array_key_exists($prefix . $field, $row)) {
                throw new DatabaseException("Report row has no {$prefix}{$field}");
            }
            $metrics[$field] = $row[$prefix . $field];
        }

        return $this->rowMetrics($metrics);
    }

    /**
     * The tree as served: each group's children sorted, the `none` child
     * last.
     *
     * @param array<string, array<string, mixed>> $children
     * @return list<array<string, mixed>>
     */
    private static function presentGroups(array $children, string $sortBy, string $sortDir): array
    {
        $out = [];
        $none = null;
        foreach ($children as $key => $node) {
            if (isset($node['children'])) {
                $node['children'] = self::presentGroups($node['children'], $sortBy, $sortDir);
            }
            if ($key === 'none') {
                $none = $node;
            } else {
                $out[] = $node;
            }
        }
        usort($out, static function (array $a, array $b) use ($sortBy, $sortDir): int {
            // A figure that is null (another currency's money) is last either way.
            $none = $sortBy === 'name' ? 0 : ($a[$sortBy] === null) <=> ($b[$sortBy] === null);
            if ($none !== 0) {
                return $none;
            }
            $cmp = $sortBy === 'name'
                ? strcasecmp((string) $a['name'], (string) $b['name'])
                : ((float) $a[$sortBy] <=> (float) $b[$sortBy]);
            if ($sortDir === 'DESC') {
                $cmp = -$cmp;
            }

            return $cmp !== 0 ? $cmp : ($a['id'] <=> $b['id']);
        });
        if ($none !== null) {
            $out[] = $none;
        }

        return $out;
    }

    public function timeseries(array $params): array
    {
        return $this->atOneMoment(fn (): array => $this->timeseriesNow($params));
    }

    private function timeseriesNow(array $params): array
    {
        return $this->readTimeseries($params);
    }

    /**
     * Pacing also needs to know if the period has observed revenue that nets to zero.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function pacingDays(array $params): array
    {
        return $this->atOneMoment(fn (): array => $this->pacingDaysNow($params));
    }

    private function pacingDaysNow(array $params): array
    {
        return $this->readTimeseries($params, includeRevenueEvidence: true);
    }

    /**
     * Channel Mix also needs the window's exact net income, whether it has
     * revenue evidence, and whether that evidence reconciles in the account currency.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function channelMixTotals(array $params): array
    {
        return $this->atOneMoment(fn (): array => $this->channelMixTotalsNow($params));
    }

    private function channelMixTotalsNow(array $params): array
    {
        return $this->readTimeseries($params, true);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function readTimeseries(
        array $params,
        bool $trackRevenue = false,
        bool $includeRevenueEvidence = false
    ): array {
        ReportFilter::rejectUnknown($params, self::reportParams('timeseries'));
        $validIntervals = ['hour', 'day', 'week', 'month'];
        $interval = $params['interval'] ?? '';
        if ($interval === '') {
            $interval = 'day';
        }
        if (!in_array($interval, $validIntervals, true)) {
            throw new ValidationException(
                'Invalid interval',
                ['interval' => 'Valid values: ' . implode(', ', $validIntervals)]
            );
        }
        $groupBy = $params['group_by'] ?? '';
        if ($groupBy !== '' && !in_array($groupBy, self::TIMESERIES_GROUPS, true)) {
            throw new ValidationException(
                'Invalid group_by',
                ['group_by' => 'Valid values: ' . implode(', ', self::TIMESERIES_GROUPS)]
            );
        }

        $timezone = $this->accountTimezone();
        [$where, $binds, $types, $shown] = $this->filtered($params, $timezone);
        $ledger = $this->ledger($params, $shown, $timezone);
        $sum = self::summed($ledger);
        if ($ledger !== null) {
            $binds = [...$ledger->binds, ...$binds];
            $types = $ledger->types . $types;
        }

        $whereClause = 'WHERE ' . implode(' AND ', $where);

        // Buckets are the account's hours, days, weeks and months, as its
        // periods are (LocalTime); FROM_UNIXTIME() bucketed in whatever zone
        // the database connection happened to be in.
        $local = LocalTime::datetimeSql('de.click_time', $timezone);
        $groupExpr = match ($interval) {
            'hour'  => "DATE_FORMAT($local, '%Y-%m-%d %H:00')",
            'day'   => "DATE_FORMAT($local, '%Y-%m-%d')",
            'week'  => "DATE_FORMAT($local, '%x-W%v')",
            'month' => "DATE_FORMAT($local, '%Y-%m')",
        };

        // A series per value of group_by: a left join, so the clicks with no
        // value (or one that is not the account's) are the null group, and
        // the series add up to the ungrouped one.
        $groupSelect = '';
        $groupJoin = '';
        $groupKey = '';
        $groupOrder = '';
        if ($groupBy !== '') {
            $bd = self::BREAKDOWNS[$groupBy];
            $groupSelect = "ref.{$bd['id']} as group_id, ref.{$bd['name']} as group_name,";
            $groupJoin = str_replace('INNER JOIN', 'LEFT JOIN', self::dimensionJoin($groupBy));
            $groupKey = ", ref.{$bd['id']}, ref.{$bd['name']}";
            $groupOrder = ", ref.{$bd['id']} IS NULL, ref.{$bd['id']} ASC";
        }

        $trackedRevenue = '';
        $currency = null;
        $clickLedger = '';
        if ($trackRevenue) {
            $clickLedger = $shown->logsOf('cl') . ' AND cl.click_payout <> 0 AND ' . $shown->counted('cl');
        }
        if ($includeRevenueEvidence) {
            // A committed ledger change can precede the dataengine refresh. Verify the
            // subtotal and currency per click before different rows can offset each other.
            $counted = $shown->counted('cl');
            $explicitZero = ExplicitZeroPayout::columnPresent(new Connection($this->db))
                ? ' OR cl.explicit_zero_payout = 1'
                : '';
            $currency = $this->accountCurrency();
            $trackedRevenue = "MAX(COALESCE((
                SELECT CASE WHEN SUM(cl.click_payout) = COALESCE(de.income, 0)
                    AND SUM(cl.click_payout <> 0 AND COALESCE(cl.currency, '') <> ?) = 0
                    THEN 1 ELSE 2 END
                {$shown->logsOf('cl')}
                  AND (cl.click_payout <> 0 $explicitZero) AND $counted
                GROUP BY cl.user_id
            ), CASE WHEN COALESCE(de.income, 0) = 0 THEN 0 ELSE 2 END)) AS revenue_status,";
            $binds = [$currency, ...$binds];
            $types = 's' . $types;
        }
        if ($trackRevenue) {
            $currency = $this->accountCurrency();
            $trackedRevenue .= "SUM(de.income) AS bucket_revenue,
               MAX(COALESCE(de.income, 0) <> 0 OR EXISTS (SELECT 1 $clickLedger)) AS bucket_has_revenue,
               MAX(COALESCE((SELECT CASE
                   WHEN SUM(cl.click_payout) = COALESCE(de.income, 0)
                    AND MIN(COALESCE(cl.currency, '')) = MAX(COALESCE(cl.currency, ''))
                    AND MIN(COALESCE(cl.currency, '')) = ? THEN 0 ELSE 1 END
                   $clickLedger GROUP BY cl.user_id), COALESCE(de.income, 0) <> 0))
                   AS bucket_unverified_revenue,";
            $binds = [$currency, ...$binds];
            $types = 's' . $types;
        }
        $sql = "SELECT
                $groupExpr as period,
                $groupSelect
                $trackedRevenue
                " . self::metricsSelect($sum) . "
            FROM {$shown->table()} de
            {$ledger?->join}
            $groupJoin
            $whereClause
            GROUP BY period$groupKey";
        if ($groupBy === '' && $trackedRevenue === '') {
            $sql = 'SELECT de.period, ' . self::metricsSelect(self::readBack($ledger)) . '
            FROM ' . self::summedClicks($ledger, $shown, "$whereClause GROUP BY period", "$groupExpr as period,");
        }
        if ($trackRevenue) {
            // The window's totals are taken over the finished buckets: MariaDB
            // 10.11 refuses a subquery under an OVER () in ONLY_FULL_GROUP_BY.
            $sql = "SELECT b.*, SUM(b.bucket_revenue) OVER () AS window_revenue,
                    MAX(b.bucket_has_revenue) OVER () AS window_has_revenue,
                    MAX(b.bucket_unverified_revenue) OVER () AS window_unverified_revenue
                FROM ($sql) b";
            $groupOrder = $groupBy === '' ? '' : ', group_id IS NULL, group_id ASC';
        }
        $sql .= " ORDER BY period ASC$groupOrder LIMIT " . (self::TIMESERIES_MAX_ROWS + 1);

        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Timeseries query failed');
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            throw new DatabaseException('Timeseries query failed');
        }

        $rows = [];
        while ($row = $result->fetch_assoc()) {
            if ($groupBy !== '') {
                $row['group_id'] = $row['group_id'] === null ? null : (int) $row['group_id'];
            }
            $rows[] = array_merge(ClickCurrencies::withoutColumns($row), $this->rowMetrics($row));
        }
        $stmt->close();

        // The extra row only says more buckets exist; buckets run oldest
        // first, so a truncated series is missing its most recent periods.
        $truncated = count($rows) > self::TIMESERIES_MAX_ROWS;
        if ($truncated) {
            $rows = array_slice($rows, 0, self::TIMESERIES_MAX_ROWS);
            if ($groupBy !== '') {
                // The cut can fall inside a period, which would serve some
                // groups' last bucket and not others': the period goes whole.
                $last = $rows[count($rows) - 1]['period'];
                $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['period'] !== $last));
                if ($rows === []) {
                    throw new ValidationException('Too many groups', ['group_by' => 'More than '
                        . self::TIMESERIES_MAX_ROWS . " $groupBy groups in one period: filter to fewer"]);
                }
            }
        }

        return [
            'data' => $rows,
            'interval' => $interval,
        ] + ($groupBy === '' ? [] : ['group_by' => $groupBy]) + [
            'timezone' => $timezone,
            'truncated' => $truncated,
            'limit' => self::TIMESERIES_MAX_ROWS,
        ] + $this->reportMoney($params, $ledger) + $this->ledgerMeta($ledger, $timezone);
    }

    /**
     * GET /reports/late-sales: the sales still to come for the last `days`
     * days, by traffic source, so a recent day's cost per sale and ROI read
     * as seen so far and as expected once its clicks have had `horizon`
     * days to convert (Prosper202\Report\LateSales\LateSalesEstimate).
     *
     * The delay curve is measured on the clicks of the `history` days
     * before the last `horizon` days (each old enough to have had the
     * horizon): the time from the click to its first counted sale. A day's
     * figures are timeseries()'s, so clicks, sales, income and cost are the
     * reports' own, the spend ledger's cost included.
     *
     * @param array<string, mixed> $params
     * @param ?int $now the moment the estimate is for; now by default
     * @return array<string, mixed>
     */
    public function lateSales(array $params, ?int $now = null): array
    {
        return $this->atOneMoment(fn (): array => $this->lateSalesNow($params, $now));
    }

    private function lateSalesNow(array $params, ?int $now = null): array
    {
        ReportFilter::rejectUnknown($params, self::reportParams('late-sales'));
        $days = QueryInt::param($params, 'days', 14, 1, self::LATE_SALES_MAX_DAYS, 'how many recent days, today included');
        $horizon = QueryInt::param($params, 'horizon', self::LATE_SALES_HORIZON, LagCurve::HOURLY_DAYS + 1, 120, 'the days a click has to convert to count as final');
        $history = QueryInt::param($params, 'history', self::LATE_SALES_HISTORY, 7, 365, 'the days of older clicks the delay curve is measured on');
        $fallback = $params['fallback_curve'] ?? '';
        if ($fallback === '') {
            $fallback = self::LATE_SALES_FALLBACK;
        }
        if (!is_string($fallback) || !isset(LagCurve::PRESETS[$fallback])) {
            throw new ValidationException('Invalid fallback_curve', ['fallback_curve' => 'Valid values: '
                . implode(', ', array_keys(LagCurve::PRESETS)) . ' (the delay assumed where too few sales were measured)']);
        }
        $filters = array_diff_key($params, array_flip(self::LATE_SALES_PARAMS));
        $now ??= time();
        $timezone = $this->accountTimezone();

        // Dates are counted on the calendar and the first one's midnight
        // taken in the account's zone (#26): a midnight that daylight saving
        // skips is that day's alone.
        $zone = new \DateTimeZone($timezone);
        $calendar = new \DateTimeImmutable((new \DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d'), new \DateTimeZone('UTC'));
        $dates = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $dates[] = $calendar->modify("-$i days")->format('Y-m-d');
        }
        $first = \DateTimeImmutable::createFromFormat('!Y-m-d', $dates[0], $zone);
        if ($first === false) {
            throw new \RuntimeException('Late sales could not read the first day ' . $dates[0] . ' in ' . $timezone);
        }
        $from = $first->getTimestamp();

        $series = $this->timeseries([
            'interval' => 'day',
            'group_by' => 'ppc_network',
            'time_from' => (string) $from,
            'time_to' => (string) $now,
        ] + $filters);
        if ($series['truncated']) {
            throw new ValidationException('Too many traffic sources', ['days' => 'Days × traffic sources is more than '
                . self::TIMESERIES_MAX_ROWS . ': ask for fewer days, or filter by ppc_network_id']);
        }

        $sources = [];
        $source = static function (?int $id, ?string $name) use (&$sources): string {
            $key = $id === null ? 'none' : (string) $id;
            $sources[$key] ??= ['id' => $id, 'name' => $name, 'days' => [], 'hours' => [], 'lags' => [], 'after_horizon' => 0,
                'history_clicks' => 0, 'history_sales' => 0, 'history_income' => 0.0];

            return $key;
        };
        foreach ($series['data'] as $row) {
            $key = $source($row['group_id'], $row['group_id'] === null ? null : (string) $row['group_name']);
            $sources[$key]['days'][(string) $row['period']] = [
                'clicks' => $row['total_clicks'],
                'cost' => $row['total_cost'],
                'income' => $row['total_income'],
                'sales' => $row['total_leads'],
                'other_currency' => $row['total_net'] === null,
            ];
        }
        foreach ($this->lateSalesHours($filters, $from, $now, $timezone) as $row) {
            $sources[$source($row['id'], $row['name'])]['hours'][$row['day']][] = [$row['hour'] * 3600, $row['clicks']];
        }
        $cohortTo = $now - $horizon * 86400;
        $cohortFrom = $cohortTo - $history * 86400;
        foreach ($this->lateSalesHistoryClicks($filters, $cohortFrom, $cohortTo) as $row) {
            $key = $source($row['id'], $row['name']);
            $sources[$key]['history_clicks'] = $row['clicks'];
            $sources[$key]['history_sales'] = $row['sales'];
            $sources[$key]['history_income'] = $row['income'];
        }
        foreach ($this->lateSalesLags($filters, $cohortFrom, $cohortTo, $horizon) as $row) {
            $key = $source($row['id'], $row['name']);
            if ($row['bucket'] < 0) {
                $sources[$key]['after_horizon'] += $row['sales'];
            } else {
                $sources[$key]['lags'][$row['bucket']] = $row['sales'];
            }
        }

        return [
            'data' => LateSalesEstimate::build($dates, $sources, $now, $horizon, $fallback),
            'as_of' => $now,
            'window_days' => $days,
            'horizon_days' => $horizon,
            'history_days' => $history,
            'history_window' => ['from' => $cohortFrom, 'to' => $cohortTo],
            'fallback_curve' => $fallback,
            'range' => ['low' => LateSalesEstimate::LOW, 'high' => LateSalesEstimate::HIGH],
            'timezone' => $timezone,
            'currency' => $series['currency'],
            'other_currencies' => $series['other_currencies'],
        ] + (isset($series['spend_ledger']) ? ['spend_ledger' => $series['spend_ledger']] : []);
    }

    /**
     * The account's delay from click to sale under the report filters, as
     * GET /reports/late-sales measures it: on the converted clicks of the
     * $history days before the last $horizon days, all traffic sources
     * together, leaning on the `days` preset by LateSalesEstimate::SHRINK
     * sales (none measured: the preset alone).
     *
     * @param array<string, mixed> $filters report filters, already checked
     */
    public function salesDelayCurve(array $filters, int $now, int $horizon, int $history): LagCurve
    {
        return $this->atOneMoment(fn (): LagCurve => $this->salesDelayCurveNow($filters, $now, $horizon, $history));
    }

    private function salesDelayCurveNow(array $filters, int $now, int $horizon, int $history): LagCurve
    {
        $to = $now - $horizon * 86400;
        $lags = [];
        foreach ($this->lateSalesLags($filters, $to - $history * 86400, $to, $horizon) as $row) {
            if ($row['bucket'] >= 0) {
                $lags[$row['bucket']] = ($lags[$row['bucket']] ?? 0) + $row['sales'];
            }
        }
        return LateSalesEstimate::accountCurve($lags, $horizon, 'days');
    }

    /**
     * The share of the sales of the clicks of [$from, $to] that the
     * filters' traffic source is expected to have in by $now, from its
     * click-to-sale delay as GET /reports/late-sales measures it (its own
     * lags leaning on the account's, which lean on the `days` preset): the
     * curve at each recent hour's clicks' age, weighted by the clicks, and
     * clicks older than the horizon all in. 1 for a window with no clicks.
     *
     * @param array<string, mixed> $filters report filters, without the window
     * @param int $clicks the window's clicks under the filters
     * @return array{share: float, basis: string, median_days: float, horizon_days: int}
     */
    public function salesArrived(array $filters, ?int $from, int $to, int $clicks, ?int $now = null): array
    {
        return $this->atOneMoment(fn (): array => $this->salesArrivedNow($filters, $from, $to, $clicks, $now));
    }

    private function salesArrivedNow(array $filters, ?int $from, int $to, int $clicks, ?int $now = null): array
    {
        ReportFilter::rejectUnknown($filters, ReportFilter::filterNames());
        $now ??= time();
        $horizon = 30;
        $cohortTo = $now - $horizon * 86400;
        $cohortFrom = $cohortTo - 90 * 86400;
        $own = [];
        foreach ($this->lateSalesLags($filters, $cohortFrom, $cohortTo, $horizon) as $row) {
            if ($row['bucket'] >= 0) {
                $own[$row['bucket']] = ($own[$row['bucket']] ?? 0) + $row['sales'];
            }
        }
        $all = [];
        foreach ($this->lateSalesLags(array_diff_key($filters, array_flip(['ppc_network_id', 'ppc_account_id'])), $cohortFrom, $cohortTo, $horizon) as $row) {
            if ($row['bucket'] >= 0) {
                $all[$row['bucket']] = ($all[$row['bucket']] ?? 0) + $row['sales'];
            }
        }
        [$curve, $basis] = LateSalesEstimate::curveFor($own, $all, $horizon, 'days');
        $describe = ['basis' => $basis, 'median_days' => $curve->daysTo(0.5), 'horizon_days' => $horizon];
        $to = min($to, $now);
        $recentFrom = max($from ?? 0, $now - $horizon * 86400);
        if ($clicks <= 0 || $recentFrom > $to) {
            return ['share' => 1.0] + $describe;
        }
        $hours = [];
        foreach ($this->lateSalesHours($filters, $recentFrom, $to, $this->accountTimezone()) as $row) {
            $hours[] = [$row['hour'] * 3600, $row['clicks']];
        }
        $older = max(0, $clicks - array_sum(array_column($hours, 1)));

        return ['share' => LateSalesEstimate::windowArrived($curve, $older, $hours, $now)] + $describe;
    }

    /**
     * The clicks of [$from, $to] by traffic source, account day and UTC
     * hour: when in each day they came, which is how much of their sales
     * can be in.
     *
     * @param array<string, mixed> $filters
     * @return list<array{id: ?int, name: ?string, day: string, hour: int, clicks: int}>
     */
    private function lateSalesHours(array $filters, int $from, int $to, string $timezone): array
    {
        [$where, $binds, $types, $shown] = $this->filtered($filters, $timezone);
        $where[] = 'de.click_time >= ?';
        $where[] = 'de.click_time <= ?';
        array_push($binds, $from, $to);
        $types .= 'ii';
        $local = LocalTime::datetimeSql('de.click_time', $timezone, $to);

        // dimensionJoin('ppc_network') as a LEFT JOIN, written out so the
        // account tie is read where it stands (AccountScopedJoinTest).
        $stmt = $this->prepare("SELECT ref.ppc_network_id AS source_id, ref.ppc_network_name AS source_name,
                DATE_FORMAT($local, '%Y-%m-%d') AS day, FLOOR(de.click_time / 3600) AS hour, SUM(de.clicks) AS clicks
            FROM {$shown->table()} de
            LEFT JOIN 202_ppc_networks ref ON de.ppc_network_id = ref.ppc_network_id AND ref.user_id = de.user_id
            WHERE " . implode(' AND ', $where) . '
            GROUP BY source_id, source_name, day, hour');
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Late sales clicks query failed');

        return array_map(static fn (array $r): array => [
            'id' => $r['source_id'] === null ? null : (int) $r['source_id'],
            'name' => $r['source_id'] === null ? null : (string) $r['source_name'],
            'day' => (string) $r['day'],
            'hour' => (int) $r['hour'],
            'clicks' => (int) $r['clicks'],
        ], $this->fetchAll($stmt, 'Late sales clicks query failed'));
    }

    /**
     * The clicks, sales and income of [$from, $to) by traffic source: what
     * the sales the delay curves are measured on came from, so a source's
     * sales per click and income per sale.
     *
     * @param array<string, mixed> $filters
     * @return list<array{id: ?int, name: ?string, clicks: int, sales: int, income: float}>
     */
    private function lateSalesHistoryClicks(array $filters, int $from, int $to): array
    {
        [$where, $binds, $types, $shown] = $this->filtered($filters);
        $where[] = 'de.click_time >= ?';
        $where[] = 'de.click_time < ?';
        array_push($binds, $from, $to);
        $types .= 'ii';

        $currencies = ClickCurrencies::forReport(new Connection($this->db), $this->userId, $this->accountCurrency(), $from, $to - 1, $shown);
        $income = $currencies?->incomeSql() ?? 'de.income';
        if ($currencies !== null) {
            $binds = [...$currencies->binds, ...$binds];
            $types = $currencies->types . $types;
        }

        $stmt = $this->prepare("SELECT ref.ppc_network_id AS source_id, ref.ppc_network_name AS source_name,
                SUM(de.clicks) AS clicks, SUM(de.leads) AS sales, SUM($income) AS income
            FROM {$shown->table()} de
            {$currencies?->join}
            LEFT JOIN 202_ppc_networks ref ON de.ppc_network_id = ref.ppc_network_id AND ref.user_id = de.user_id
            WHERE " . implode(' AND ', $where) . '
            GROUP BY source_id, source_name');
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Late sales history clicks query failed');

        return array_map(static fn (array $r): array => [
            'id' => $r['source_id'] === null ? null : (int) $r['source_id'],
            'name' => $r['source_id'] === null ? null : (string) $r['source_name'],
            'clicks' => (int) $r['clicks'],
            'sales' => (int) $r['sales'],
            'income' => (float) $r['income'],
        ], $this->fetchAll($stmt, 'Late sales history clicks query failed'));
    }

    /**
     * The delay from click to first counted sale of the clicks of
     * [$from, $to) that converted, by traffic source and LagCurve bucket;
     * bucket -1 holds the sales later than the horizon. A click is one sale
     * here as in every report (de.leads), and its delay is from its visit
     * the reports count it at, never below 0.
     *
     * @param array<string, mixed> $filters
     * @return list<array{id: ?int, name: ?string, bucket: int, sales: int}>
     */
    private function lateSalesLags(array $filters, int $from, int $to, int $horizon): array
    {
        [$where, $binds, $types, $shown] = $this->filtered($filters);
        $where[] = 'de.click_time >= ?';
        $where[] = 'de.click_time < ?';
        $where[] = 'de.leads > 0';
        $where[] = $shown->counted('cl');
        array_push($binds, $from, $to);
        $types .= 'ii';
        // One row per converted click, at one level so the account tie and
        // the filters are read where they stand (AccountScopedJoinTest), and
        // read unbuffered: the history window can hold many clicks, and only
        // the counts by source and bucket are kept.
        $stmt = $this->prepare("SELECT ref.ppc_network_id AS source_id, ref.ppc_network_name AS source_name,
                GREATEST(MIN(CAST(cl.conv_time AS SIGNED)) - CAST(de.click_time AS SIGNED), 0) AS lag_seconds
            FROM {$shown->table()} de
            {$shown->logs('INNER', 'cl')} AND cl.reverses_conv_id IS NULL
            LEFT JOIN 202_ppc_networks ref ON de.ppc_network_id = ref.ppc_network_id AND ref.user_id = de.user_id
            WHERE " . implode(' AND ', $where) . '
            GROUP BY de.click_id, de.click_time, ref.ppc_network_id, ref.ppc_network_name');
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Late sales delay query failed');

        $sourceId = $sourceName = $lag = null;
        if (!$stmt->bind_result($sourceId, $sourceName, $lag)) {
            $stmt->close();
            throw new DatabaseException('Late sales delay query failed');
        }
        $counts = [];
        try {
            while (($fetched = $stmt->fetch()) !== null) {
                if ($fetched === false) {
                    throw new DatabaseException('Late sales delay query failed');
                }
                $bucket = LagCurve::bucketOf((int) $lag, $horizon);
                $id = $sourceId === null ? null : (int) $sourceId;
                $key = ($id === null ? 'none' : (string) $id) . ':' . $bucket;
                if (!isset($counts[$key])) {
                    $counts[$key] = ['id' => $id, 'name' => $id === null ? null : (string) $sourceName, 'bucket' => $bucket, 'sales' => 0];
                }
                $counts[$key]['sales']++;
            }
        } finally {
            $stmt->free_result();
            $stmt->close();
        }

        return array_values($counts);
    }

    public function daypart(array $params): array
    {
        return $this->atOneMoment(fn (): array => $this->daypartNow($params));
    }

    private function daypartNow(array $params): array
    {
        ReportFilter::rejectUnknown($params, self::reportParams('daypart'));
        $sortBy = self::sortField($params, 'hour_of_day', self::DAYPART_ALLOWED_SORTS);
        $sortDir = self::sortDirection($params, 'ASC');

        $timezone = $this->accountTimezone();

        [$where, $binds, $types, $shown] = $this->filtered($params, $timezone);
        $ledger = $this->ledger($params, $shown, $timezone);
        if ($ledger !== null) {
            $binds = [...$ledger->binds, ...$binds];
            $types = $ledger->types . $types;
        }

        $whereClause = 'WHERE ' . implode(' AND ', $where);

        // The account's hour (LocalTime). CONVERT_TZ() was NULL on a server
        // without MySQL's zone tables, and the fallback then counted UTC hours.
        $hourSql = 'HOUR(' . LocalTime::datetimeSql('de.click_time', $timezone) . ')';
        $sql = "SELECT
                de.hour_of_day,
                " . self::metricsSelect(self::readBack($ledger)) . "
            FROM " . self::summedClicks($ledger, $shown, "$whereClause GROUP BY hour_of_day", "$hourSql as hour_of_day,");

        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Daypart query failed');
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            throw new DatabaseException('Daypart query failed');
        }

        $rowsByHour = [];
        for ($hour = 0; $hour <= 23; $hour++) {
            $rowsByHour[$hour] = $this->zeroPartRow('hour_of_day', $hour);
        }

        while ($row = $result->fetch_assoc()) {
            $hour = (int)($row['hour_of_day'] ?? -1);
            if ($hour < 0 || $hour > 23) {
                continue;
            }
            $rowsByHour[$hour] = $this->hydratePartRow('hour_of_day', $hour, $row);
        }
        $stmt->close();

        $rows = array_values($rowsByHour);
        $this->sortPartRows($rows, 'hour_of_day', $sortBy, $sortDir);

        return [
            'data' => $rows,
            'timezone' => $timezone,
        ] + $this->reportMoney($params, $ledger) + $this->ledgerMeta($ledger, $timezone);
    }

    public function weekpart(array $params): array
    {
        return $this->atOneMoment(fn (): array => $this->weekpartNow($params));
    }

    private function weekpartNow(array $params): array
    {
        ReportFilter::rejectUnknown($params, self::reportParams('weekpart'));
        $sortBy = self::sortField($params, 'day_of_week', self::WEEKPART_ALLOWED_SORTS);
        $sortDir = self::sortDirection($params, 'ASC');

        $timezone = $this->accountTimezone();

        [$where, $binds, $types, $shown] = $this->filtered($params, $timezone);
        $ledger = $this->ledger($params, $shown, $timezone);
        if ($ledger !== null) {
            $binds = [...$ledger->binds, ...$binds];
            $types = $ledger->types . $types;
        }

        $whereClause = 'WHERE ' . implode(' AND ', $where);

        // The account's weekday (LocalTime); WEEKDAY() returns 0=Monday .. 6=Sunday.
        $daySql = 'WEEKDAY(' . LocalTime::datetimeSql('de.click_time', $timezone) . ')';
        $sql = "SELECT
                de.day_of_week,
                " . self::metricsSelect(self::readBack($ledger)) . "
            FROM " . self::summedClicks($ledger, $shown, "$whereClause GROUP BY day_of_week", "$daySql as day_of_week,");

        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Weekpart query failed');
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            throw new DatabaseException('Weekpart query failed');
        }

        $rowsByDay = [];
        for ($day = 0; $day <= 6; $day++) {
            $rowsByDay[$day] = $this->zeroPartRow('day_of_week', $day);
            $rowsByDay[$day]['day_name'] = self::DAY_NAMES[$day];
        }

        while ($row = $result->fetch_assoc()) {
            $day = (int)($row['day_of_week'] ?? -1);
            if ($day < 0 || $day > 6) {
                continue;
            }
            $rowsByDay[$day] = $this->hydratePartRow('day_of_week', $day, $row);
            $rowsByDay[$day]['day_name'] = self::DAY_NAMES[$day];
        }
        $stmt->close();

        $rows = array_values($rowsByDay);
        $this->sortPartRows($rows, 'day_of_week', $sortBy, $sortDir);

        return [
            'data' => $rows,
            'timezone' => $timezone,
        ] + $this->reportMoney($params, $ledger) + $this->ledgerMeta($ledger, $timezone);
    }

    /**
     * GET /reports/client: a report to hand a client (ClientReport), over a
     * window and the one before it (PreviousWindow), read from the shared summary totals,
     * the campaign breakdown and the daily series, so every figure is the
     * one those reports serve. `data` is the report as fields, `text` the
     * whole of it as plain text, and with html=1 `html` a standalone
     * document. Campaign names are the account's own (an inner join within
     * the account); no customer record is read.
     *
     * With no window it covers last month, whole. `show` is all (the
     * default) or real, the two the report can say it counted. A window
     * within LATE_SALES_HORIZON days of now is read with its late sales
     * (clientReportArrived()), so a month whose last days' sales are still
     * to come is not compared as if they were in.
     *
     * @return array<string, mixed>
     */
    public function clientReport(array $params, ?int $now = null): array
    {
        return $this->atOneMoment(fn (): array => $this->clientReportNow($params, $now));
    }

    private function clientReportNow(array $params, ?int $now = null): array
    {
        ReportFilter::rejectUnknown($params, self::reportParams('client'));
        $options = ClientReportOptions::read($params);
        foreach (ClientReportOptions::PARAMS as $own) {
            unset($params[$own]);
        }
        $show = $params['show'] ?? '';
        if ($show !== '' && $show !== null && $show !== 'all' && $show !== 'real') {
            throw new ValidationException('Invalid show', ['show' => 'A client report counts all clicks or real ones'
                . ' (filtered clicks left out): give show=all or show=real']);
        }
        $counted = $show === 'real' ? 'real' : 'all';
        $windowGiven = false;
        foreach (ReportFilter::WINDOW as $name) {
            $windowGiven = $windowGiven
                || (array_key_exists($name, $params) && $params[$name] !== '' && $params[$name] !== null);
        }
        if (!$windowGiven) {
            $params['period'] = 'lastmonth';
        }
        $timezone = $this->accountTimezone();
        // One clock for both windows and for "so far".
        $now ??= time();
        try {
            $windows = PreviousWindow::of($params, static fn (): string => $timezone, $now);
        } catch (ValidationException $refused) {
            // Said as this report's own need: it has no compare parameter to blame.
            if (!array_key_exists('compare', $refused->getFieldErrors())) {
                throw $refused;
            }
            throw new ValidationException('Invalid window', ['period' => 'A client report covers a window with both ends and'
                . ' compares it with the one before: give a period such as lastmonth or last30, or time_from and time_to']);
        }
        // A window that ends after now is compared with as much of the one
        // before (a named period that ends now already is).
        $windows = PreviousWindow::soFar($windows, $now, new \DateTimeZone($timezone));

        $current = $this->readSummary($windows['current'], includeDetails: false);
        $previous = $this->readSummary($windows['previous'], includeDetails: false);
        $totals = static fn (array $data): array => [
            'cost' => (float) $data['total_cost'],
            'clicks' => (float) $data['total_clicks'],
            'conv' => (float) $data['total_leads'],
            'value' => (float) $data['total_income'],
        ];

        // Every campaign of either window, the most spend first; a campaign
        // past the 500th of a window is left out and `campaigns_truncated`
        // says so.
        $byCampaign = function (array $window): array {
            $answer = $this->breakdown(['breakdown' => 'campaign', 'sort' => 'total_cost', 'limit' => (string) self::BREAKDOWN_MAX_LIMIT] + $window);

            return [$answer['data'], $answer['truncated']];
        };
        [$currentRows, $currentCut] = $byCampaign($windows['current']);
        [$previousRows, $previousCut] = $byCampaign($windows['previous']);
        $campaigns = [];
        foreach ([['c', $currentRows], ['p', $previousRows]] as [$side, $rows]) {
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $campaigns[$id] ??= ['id' => $id, 'name' => (string) $row['name'], 'c' => null, 'p' => null];
                $campaigns[$id][$side] = $totals($row);
            }
        }

        // The window's days so far, in the account's timezone, a day with no
        // traffic as zeros. A series the timeseries cut is not read at all:
        // its missing days would read as days with nothing recorded.
        $zone = new \DateTimeZone($timezone);
        $localDay = static fn (int $t): string => (new \DateTimeImmutable('@' . $t))->setTimezone($zone)->format('Y-m-d');
        $days = [];
        $lastSecond = min($windows['window']['time_to'], $now);
        if ($lastSecond >= $windows['window']['time_from']) {
            $series = $this->timeseries(['interval' => 'day'] + $windows['current']);
            if (!$series['truncated']) {
                $byDay = [];
                foreach ($series['data'] as $row) {
                    $byDay[(string) $row['period']] = $totals($row);
                }
                $day = new \DateTimeImmutable($localDay($windows['window']['time_from']), $zone);
                $last = $localDay($lastSecond);
                for ($i = 0; $i < 2000 && $day->format('Y-m-d') <= $last; $i++, $day = $day->modify('+1 day')) {
                    $date = $day->format('Y-m-d');
                    $days[] = ['date' => $date] + ($byDay[$date] ?? ['cost' => 0.0, 'clicks' => 0.0, 'conv' => 0.0, 'value' => 0.0]);
                }
            }
        }

        $arrived = $this->clientReportArrived(
            array_diff_key($windows['current'], array_flip(ReportFilter::WINDOW)),
            [
                'current' => $windows['window'] + ['clicks' => (int) $current['data']['total_clicks']],
                'previous' => $windows['previous_window'] + ['clicks' => (int) $previous['data']['total_clicks']],
            ],
            $now,
            $timezone
        );
        foreach ($days as $i => $day) {
            $days[$i]['arrived'] = $arrived['days'][$day['date']] ?? 1.0;
        }

        $currency = (string) $current['data']['currency'];
        $otherCurrencies = $current['other_currencies'];
        $previousOtherCurrencies = $previous['other_currencies'];
        $report = ClientReport::build($totals($current['data']), $totals($previous['data']), array_values($campaigns), $days, [
            'currency' => $currency,
            'current' => ['from' => $localDay($windows['window']['time_from']), 'to' => $localDay($windows['window']['time_to'])],
            'previous' => ['from' => $localDay($windows['previous_window']['time_from']), 'to' => $localDay($windows['previous_window']['time_to'])],
            'to_date' => $windows['window']['time_to'] >= $now,
            'campaigns_truncated' => ['current' => $currentCut, 'previous' => $previousCut],
            'other_currencies' => $otherCurrencies,
            'previous_other_currencies' => $previousOtherCurrencies,
            'goal' => $options['goal'],
            'target' => $options['target'],
            'conversion_word' => $options['conversion_word'],
            'arrived' => ['current' => $arrived['current'], 'previous' => $arrived['previous']],
            'clicks_counted' => $counted,
            'sale_value_spread' => $this->saleValueSpread($windows['current'], $timezone),
        ]);
        $people = ['client' => $options['client'], 'prepared_by' => $options['prepared_by']];

        return [
            'data' => $report,
            'client' => $options['client'] === '' ? null : $options['client'],
            'prepared_by' => $options['prepared_by'] === '' ? null : $options['prepared_by'],
            'text' => ClientReportText::render($report, $people),
        ] + ($options['html'] ? ['html' => ClientReportHtml::document($report, $people)] : []) + [
            'window' => $windows['window'],
            'previous_window' => $windows['previous_window'],
            'campaigns_truncated' => $currentCut || $previousCut,
            'late_sales' => $arrived['curve'],
            'timezone' => $timezone,
            'currency' => $currency,
            'other_currencies' => $otherCurrencies,
            'previous_other_currencies' => $previousOtherCurrencies,
            'unmatched_conversions' => $this->unmatchedConversions($windows['current']),
        ] + array_intersect_key($current, ['spend_ledger' => true]);
    }

    /**
     * 1 + the squared coefficient of variation of a sale's value over the
     * window's converted clicks (one sale per click, its income the sale's
     * value): n·Σv² / (Σv)². The client report's revenue test rests its noise
     * on it (ClientReport). Null when no sale had a value.
     *
     * @param array<string, mixed> $window the report's filters and window
     */
    private function saleValueSpread(array $window, string $timezone): ?float
    {
        [$where, $binds, $types, $shown] = $this->filtered($window, $timezone);
        $where[] = 'de.leads > 0';
        $currencies = $this->currencies($window, $shown, $timezone);
        $income = $currencies?->incomeSql() ?? 'de.income';
        if ($currencies !== null) {
            $binds = [...$currencies->binds, ...$binds];
            $types = $currencies->types . $types;
        }
        $stmt = $this->prepare("SELECT COUNT(*) AS sales, SUM($income) AS total, SUM($income * $income) AS squares
            FROM {$shown->table()} de {$currencies?->join} WHERE " . implode(' AND ', $where));
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Client report sale values query failed');
        $row = $this->fetchAll($stmt, 'Client report sale values query failed')[0] ?? null;
        if ($row === null) {
            throw new DatabaseException('Client report sale values query answered no row');
        }
        return WindowArrival::saleValueSpread((int) $row['sales'], (float) $row['total'], (float) $row['squares']);
    }

    /**
     * How much of each window's sales has arrived by $now: a click older
     * than LATE_SALES_HORIZON days has had all of its sales (the late-sales
     * curve's "final"), a newer one the account's delay curve at its age
     * (LateSalesEstimate::arrived()), and a window's share is its clicks'
     * average. The curve is the account's, measured on the converted clicks
     * of the LATE_SALES_HISTORY days before the horizon and leaning on the
     * 'days' preset by LateSalesEstimate::SHRINK sales' worth. Nothing is
     * read when both windows ended before the horizon.
     *
     * @param array<string, mixed> $filters the report's filters, no window
     * @param array{current: array{time_from: int, time_to: int, clicks: int},
     *   previous: array{time_from: int, time_to: int, clicks: int}} $windows
     * @return array{current: float, previous: float, days: array<string, float>, curve: ?array<string, mixed>}
     */
    private function clientReportArrived(array $filters, array $windows, int $now, string $timezone): array
    {
        $horizon = self::LATE_SALES_HORIZON;
        $edge = $now - $horizon * 86400;
        $answer = ['current' => 1.0, 'previous' => 1.0, 'days' => [], 'curve' => null];
        if (min($windows['current']['time_to'], $now) < $edge && min($windows['previous']['time_to'], $now) < $edge) {
            return $answer;
        }

        $buckets = [];
        foreach ($this->lateSalesLags($filters, $edge - self::LATE_SALES_HISTORY * 86400, $edge, $horizon) as $row) {
            if ($row['bucket'] >= 0) {
                $buckets[$row['bucket']] = ($buckets[$row['bucket']] ?? 0) + $row['sales'];
            }
        }
        ['curve' => $curve, 'measured' => $measured, 'weight' => $weight]
            = WindowArrival::curve($buckets, $horizon, self::LATE_SALES_FALLBACK);
        $answer['curve'] = [
            'horizon_days' => $horizon,
            'measured_sales' => $measured,
            'measured_weight' => round($weight, 3),
            'fallback_curve' => self::LATE_SALES_FALLBACK,
            'history_window' => ['from' => $edge - self::LATE_SALES_HISTORY * 86400, 'to' => $edge],
        ];

        foreach (['current', 'previous'] as $side) {
            $w = $windows[$side];
            $to = min($w['time_to'], $now);
            $from = max($w['time_from'], $edge);
            if ($to < $from || $w['clicks'] <= 0) {
                continue;
            }
            $byDay = [];
            $recentClicks = 0;
            $recentArrived = 0.0;
            foreach ($this->lateSalesHours($filters, $from, $to, $timezone) as $row) {
                $hour = [$row['hour'] * 3600, $row['clicks']];
                $byDay[$row['day']][] = $hour;
                $recentClicks += $row['clicks'];
                $recentArrived += $row['clicks'] * LateSalesEstimate::arrived($curve, [$hour], $now);
            }
            $answer[$side] = WindowArrival::windowShare($w['clicks'], $recentClicks, $recentArrived);
            if ($side === 'current') {
                foreach ($byDay as $day => $hours) {
                    $answer['days'][(string) $day] = LateSalesEstimate::arrived($curve, $hours, $now);
                }
            }
        }

        return $answer;
    }

    /**
     * GET /reports/bot-clicks: every click in the window scored for how likely
     * it is a bot (BotClickModel), what the likely ones cost, the addresses
     * and placements to exclude, and a review request for one ad platform
     * (BotClickAnswer). Without a window it reads the last 30 days.
     *
     * The clicks are read one address at a time, in time order, without
     * buffering, so memory follows the flagged addresses, not the clicks;
     * BOT_CLICKS_MAX bounds the read itself.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function botClicks(array $params): array
    {
        return $this->atOneMoment(fn (): array => $this->botClicksNow($params));
    }

    private function botClicksNow(array $params): array
    {
        ReportFilter::rejectUnknown($params, self::reportParams('bot_clicks'));
        $options = BotClickAnswer::options($params);
        $scoped = BotClickAnswer::trafficSourceScoped($params);
        foreach (BotClickAnswer::PARAMS as $name) {
            unset($params[$name]);
        }
        $windowParam = null;
        foreach (ReportFilter::WINDOW as $name) {
            $given = array_key_exists($name, $params) && $params[$name] !== '' && $params[$name] !== null;
            if ($windowParam === null && $given) {
                $windowParam = $name;
            }
        }
        if ($windowParam === null) {
            $params['period'] = 'last30';
        }

        $timezone = $this->accountTimezone();
        $currency = $this->accountCurrency();
        [$where, $binds, $types, $shown] = $this->filtered($params, $timezone);
        if (!$shown->isPlain()) {
            // The model scores clicks: a row that is an outcome and no click is none.
            $where[] = 'de.clicks > 0';
        }
        $whereClause = 'WHERE ' . implode(' AND ', $where);

        $stmt = $this->prepare("SELECT COUNT(*) AS clicks FROM {$shown->table()} de $whereClause");
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Bot click count failed');
        $counted = $this->fetchAll($stmt, 'Bot click count failed');
        $count = $counted[0]['clicks'] ?? null;
        if (!is_int($count) && !(is_string($count) && ctype_digit($count))) {
            throw new DatabaseException('Bot click count failed');
        }
        if ((int) $count > self::BOT_CLICKS_MAX) {
            throw new ValidationException('Too many clicks to score', [
                $windowParam ?? 'period' => sprintf(
                    '%d clicks in this window; at most %d are scored at once. Choose a shorter window, or narrow it'
                    . ' with a filter such as ppc_account_id.',
                    (int) $count,
                    self::BOT_CLICKS_MAX
                ),
            ]);
        }

        $money = $this->ledger($params, $shown, $timezone);
        $ledger = $money?->costOnly();
        $cost = $ledger?->costSql() ?? 'de.cost';
        if ($ledger !== null) {
            $binds = [...$ledger->binds, ...$binds];
            $types = $ledger->types . $types;
        }
        $place = $options['place_by'];
        [$placeJoin, $placeName] = match ($place) {
            'referer' => [
                'LEFT JOIN 202_site_urls psu ON psu.site_url_id = de.click_referer_site_url_id'
                . ' LEFT JOIN 202_site_domains pl ON pl.site_domain_id = psu.site_domain_id',
                'pl.site_domain_host',
            ],
            'c1' => ['LEFT JOIN 202_tracking_c1 pl ON pl.c1_id = de.c1_id', 'pl.c1'],
            'c2' => ['LEFT JOIN 202_tracking_c2 pl ON pl.c2_id = de.c2_id', 'pl.c2'],
            'c3' => ['LEFT JOIN 202_tracking_c3 pl ON pl.c3_id = de.c3_id', 'pl.c3'],
            'c4' => ['LEFT JOIN 202_tracking_c4 pl ON pl.c4_id = de.c4_id', 'pl.c4'],
            'utm_source' => ['LEFT JOIN 202_utm_source pl ON pl.utm_source_id = de.utm_source_id', 'pl.utm_source'],
            'utm_medium' => ['LEFT JOIN 202_utm_medium pl ON pl.utm_medium_id = de.utm_medium_id', 'pl.utm_medium'],
            'utm_content' => [
                'LEFT JOIN 202_utm_content pl ON pl.utm_content_id = de.utm_content_id',
                'pl.utm_content',
            ],
            'utm_term' => ['LEFT JOIN 202_utm_term pl ON pl.utm_term_id = de.utm_term_id', 'pl.utm_term'],
        };

        // Clicks come one address at a time, in time order: by the address's
        // text, since 202_ips can hold one address in more than one row.
        // The ad click id index answers "did this click carry one", which the
        // review request offers to share; the id itself stays hashed.
        $sql = "SELECT
                " . IpAddressSql::address('bip', 'bi6') . " AS address,
                de.click_time,
                " . LocalTime::secondsSql('de.click_time', $timezone) . " AS local_seconds,
                de.leads,
                $cost AS click_cost,
                de.click_bot,
                de.click_filtered,
                de.landing_page_id,
                de.click_out,
                fr.filter_reason,
                isp.isp_name,
                co.country_code,
                $placeName AS place,
                uc.utm_campaign,
                kw.keyword,
                EXISTS (SELECT 1 FROM 202_clicks_ad_ids ai WHERE ai.click_id = de.click_id) AS has_click_id
            FROM {$shown->table()} de
            {$ledger?->join}
            LEFT JOIN 202_ips bip ON bip.ip_id = de.ip_id
            " . IpAddressSql::join('bip', 'bi6') . "
            LEFT JOIN 202_clicks_filter_reason fr ON fr.click_id = de.click_id
            LEFT JOIN 202_locations_isp isp ON isp.isp_id = de.isp_id
            LEFT JOIN 202_locations_country co ON co.country_id = de.country_id
            $placeJoin
            LEFT JOIN 202_utm_campaign uc ON uc.utm_campaign_id = de.utm_campaign_id
            LEFT JOIN 202_keywords kw ON kw.keyword_id = de.keyword_id
            $whereClause
            ORDER BY address, de.click_time, de.click_id";

        $model = new BotClickModel($options['targets'], $options['cpc']);
        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Bot click query failed');
        $address = $clickTime = $localSeconds = $leads = $clickCost = $bot = $filtered = null;
        $landingPageId = $clickOut = $reason = $ispName = $countryCode = null;
        $placeValue = $campaign = $keyword = $hasClickId = null;
        $bound = $stmt->bind_result(
            $address,
            $clickTime,
            $localSeconds,
            $leads,
            $clickCost,
            $bot,
            $filtered,
            $landingPageId,
            $clickOut,
            $reason,
            $ispName,
            $countryCode,
            $placeValue,
            $campaign,
            $keyword,
            $hasClickId
        );
        if (!$bound) {
            $stmt->close();
            throw new DatabaseException('Bot click query failed');
        }
        $currentAddress = null;
        while (true) {
            $fetched = $stmt->fetch();
            if ($fetched === null) {
                break;
            }
            if ($fetched === false) {
                $stmt->close();
                throw new DatabaseException('Bot click query failed');
            }
            $text = is_string($address) ? $address : '';
            if ($currentAddress !== $text) {
                if ($currentAddress !== null) {
                    $model->endAddress();
                }
                $currentAddress = $text;
                $model->startAddress($text, $text !== '' && !BotClickModel::isMasked($text));
            }
            $costReadable = $clickCost === null || is_numeric($clickCost);
            if (!is_numeric($localSeconds) || !is_numeric($clickTime) || !$costReadable) {
                $stmt->close();
                throw new DatabaseException('Bot click row is not readable');
            }
            if ($reason === ClickFilterVerdict::SIGN_IN_ADDRESS) {
                $model->ownClick();

                continue;
            }
            $local = (int) $localSeconds;
            $onLanding = is_numeric($landingPageId) && (int) $landingPageId > 0;
            $model->click([
                't' => (int) $clickTime,
                'day' => gmdate('Y-m-d', $local),
                'country' => is_string($countryCode) ? strtoupper($countryCode) : '',
                'isp' => is_string($ispName) ? $ispName : '',
                'place' => is_string($placeValue) ? $placeValue : '',
                'conv' => is_numeric($leads) && (int) $leads > 0,
                'cost' => $clickCost === null ? 0.0 : (float) $clickCost,
                'bot' => (int) $bot === 1,
                'listed' => $reason === ClickFilterVerdict::FILTER_LIST,
                'crawler' => $reason === ClickFilterVerdict::CRAWLER_RANGE,
                'clicked_out' => $onLanding ? (int) $clickOut > 0 : null,
                'campaign' => is_string($campaign) ? $campaign : '',
                'keyword' => is_string($keyword) ? $keyword : '',
                'click_id' => (int) $hasClickId === 1,
                'filtered' => (int) $filtered === 1,
            ]);
        }
        $stmt->close();
        if ($currentAddress !== null) {
            $model->endAddress();
        }

        return BotClickAnswer::answer($model->result(), $options, $currency, $scoped) + [
            'timezone' => $timezone,
            'period_defaulted' => $windowParam === null,
        ] + $this->reportMoney($params, $money) + $this->ledgerMeta($ledger, $timezone);
    }

    /**
     * GET /reports/hour-by-day: each hour of each weekday (the account's,
     * LocalTime), its sales credited to the hour of the click, judged by
     * the hour-by-day model (HourByDayAnswer): the odds it misses the target, a
     * bid adjustment, the hours to switch off, and a schedule to paste into
     * each ad platform. same_every_day reads the hours across the week as
     * one row, for an account too thin to read each day.
     *
     * Without a window it reads the last HourByDayAnswer::DEFAULT_DAYS
     * whole days, so every weekday counts the same number of times and none
     * is today's part-day. Each hour's recent clicks count as the share of
     * their sales already in (hourByDayArrived()), so the last days do not
     * read as worse for the sales still to come.
     *
     * @param array<string, mixed> $params
     * @param ?int $now the moment the report is for; now by default (tests)
     * @return array<string, mixed>
     */
    public function hourByDay(array $params, ?int $now = null): array
    {
        return $this->atOneMoment(fn (): array => $this->hourByDayNow($params, $now));
    }

    private function hourByDayNow(array $params, ?int $now = null): array
    {
        ReportFilter::rejectUnknown($params, self::reportParams('hour_by_day'));
        $options = HourByDayAnswer::options($params);
        foreach (HourByDayAnswer::PARAMS as $own) {
            unset($params[$own]);
        }

        $now ??= time();

        $timezone = $this->accountTimezone();
        $defaulted = true;
        foreach (ReportFilter::WINDOW as $name) {
            if (array_key_exists($name, $params) && $params[$name] !== '' && $params[$name] !== null) {
                $defaulted = false;
            }
        }
        if ($defaulted) {
            [$from, $to] = HourByDayAnswer::defaultWindow($timezone, $now);
            $params['time_from'] = (string) $from;
            $params['time_to'] = (string) $to;
        }

        [$where, $binds, $types, $shown] = $this->filtered($params, $timezone);
        $ledger = $this->ledger($params, $shown, $timezone);
        $sum = self::summed($ledger);
        if ($ledger !== null) {
            $binds = [...$ledger->binds, ...$binds];
            $types = $ledger->types . $types;
        }

        $local = LocalTime::datetimeSql('de.click_time', $timezone);
        // WEEKDAY() is 0 for Monday; one row of hours when the days go together.
        $day = $options['same_every_day'] ? '0' : "WEEKDAY($local)";
        // The first and last click with each exposure: which hours of the
        // week the window reached is counted between them where the
        // campaign began or stopped inside it.
        $cost = $ledger?->costSql() ?? 'de.cost';
        $sql = "SELECT
                $day as day_of_week,
                HOUR($local) as hour_of_day,
                " . self::metricsSelect($sum) . ",
                MIN(CASE WHEN $cost > 0 THEN de.click_time END) as first_cost_at,
                MIN(CASE WHEN de.click_out > 0 THEN de.click_time END) as first_click_through_at,
                MIN(CASE WHEN de.clicks > 0 THEN de.click_time END) as first_click_at,
                MAX(CASE WHEN $cost > 0 THEN de.click_time END) as last_cost_at,
                MAX(CASE WHEN de.click_out > 0 THEN de.click_time END) as last_click_through_at,
                MAX(CASE WHEN de.clicks > 0 THEN de.click_time END) as last_click_at
            FROM {$shown->table()} de
            {$ledger?->join}
            WHERE " . implode(' AND ', $where) . "
            GROUP BY day_of_week, hour_of_day";

        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Hour-by-day query failed');
        $read = $this->fetchAll($stmt, 'Hour-by-day query failed');

        $days = $options['same_every_day'] ? 1 : 7;
        $cells = [];
        for ($d = 0; $d < $days; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $cells[$d][$h] = self::typedMetrics([]);
            }
        }
        $first = ['total_cost' => null, 'total_click_throughs' => null, 'total_clicks' => null];
        $last = $first;
        $firstColumns = ['total_cost' => 'first_cost_at', 'total_click_throughs' => 'first_click_through_at', 'total_clicks' => 'first_click_at'];
        $lastColumns = ['total_cost' => 'last_cost_at', 'total_click_throughs' => 'last_click_through_at', 'total_clicks' => 'last_click_at'];
        foreach ($read as $row) {
            $d = (int) ($row['day_of_week'] ?? -1);
            $h = (int) ($row['hour_of_day'] ?? -1);
            if ($d < 0 || $d >= $days || $h < 0 || $h > 23) {
                throw new DatabaseException("Hour-by-day query answered day {$d}, hour {$h}");
            }
            $cells[$d][$h] = self::typedMetrics($row);
            foreach ([[$firstColumns, true], [$lastColumns, false]] as [$columns, $isFirst]) {
                foreach ($columns as $field => $column) {
                    if (!array_key_exists($column, $row)) {
                        throw new DatabaseException("Hour-by-day query answered no $column");
                    }
                    $at = $row[$column];
                    if ($at === null) {
                        continue;
                    }
                    if (!is_int($at) && !(is_string($at) && preg_match('/^[0-9]{1,10}$/D', $at) === 1)) {
                        throw new DatabaseException("Hour-by-day query answered $column " . var_export($at, true));
                    }
                    if ($isFirst) {
                        $first[$field] = min($first[$field] ?? (int) $at, (int) $at);
                    } else {
                        $last[$field] = max($last[$field] ?? (int) $at, (int) $at);
                    }
                }
            }
        }
        [$from, $to] = ReportFilter::bounds($params, static fn (): string => $timezone);
        $asked = [];
        $exposureIn = function (string $purpose, int $since, int $until) use (&$asked, $params, $timezone): array {
            return $asked["$purpose $since $until"] ??= $this->hourByDayExposureIn($params, $purpose, $since, $until, $timezone);
        };
        // The week is reached from the window's start when the same clicks
        // had that exposure in the week before it (a campaign that runs
        // from 7am every day, a quiet first hour), and from the first click
        // with it when they had none: a campaign that started inside the
        // window says nothing of the hours before it began.
        $zone = new \DateTimeZone($timezone);
        $shiftWeek = static fn (int $at, int $weeks): int => (new \DateTimeImmutable('@' . $at))
            ->setTimezone($zone)->modify(sprintf('%+d weeks', $weeks))->getTimestamp();
        $start = [];
        $began = [];
        foreach ($first as $field => $at) {
            $began[$field] = $at !== null && ($from === null
                || ($at > $from && !$exposureIn('before', max(0, $shiftWeek($from, -1)), $from - 1)[$field]));
            $start[$field] = $at === null ? null : ($began[$field] ? $at : $from);
        }
        // And it is reached to the window's end, unless the campaign stopped
        // inside it: no exposure after its last click, neither after the
        // window nor in the same hours a week earlier, when it was running.
        // Silence in hours it ran a week before is a stop; silence where it
        // was silent then too is its schedule (7am to 11pm, every day).
        // The second now is in has not been reached yet, nor its hour.
        $windowEnd = min($to ?? $now - 1, $now - 1);
        $end = [];
        $stopped = [];
        foreach ($last as $field => $at) {
            $end[$field] = $windowEnd;
            $stopped[$field] = false;
            if ($at === null || $start[$field] === null || $at >= $windowEnd
                || HourByDayCoverage::missing($start[$field], $at, $timezone, $options['same_every_day'])
                    === HourByDayCoverage::missing($start[$field], $windowEnd, $timezone, $options['same_every_day'])) {
                continue;
            }
            $weekEarlier = $shiftWeek($at, -1);
            $ranThen = $exposureIn('existed', $shiftWeek($at, -2), $weekEarlier)[$field];
            if ($ranThen) {
                if (!$exposureIn('week_earlier', $weekEarlier + 1, $shiftWeek($windowEnd, -1))[$field]) {
                    continue;
                }
            } elseif ($to !== null && $to < $now && $exposureIn('after', $to + 1, min($shiftWeek($to, 1), $now))[$field]) {
                continue;
            }
            $end[$field] = $at;
            $stopped[$field] = true;
        }
        $gaps = [];
        if ($from !== null && $from > 0) {
            $prior = $this->hourByDayExposureIn($params, 'prior_grid', $shiftWeek($from, -1), $from - 1, $timezone, $options['same_every_day']);
            foreach ($prior as $cell) {
                $d = (int) $cell['prior_day'];
                $h = (int) $cell['prior_hour'];
                foreach (['total_cost' => 'cost', 'total_click_throughs' => 'click_through', 'total_clicks' => 'click'] as $field => $prefix) {
                    if ((int) $cell[$prefix . '_prior_grid'] === 1 && (float) $cells[$d][$h][$field] <= 0.0) {
                        $gaps[$field][] = [$d, $h];
                    }
                }
            }
        }
        $reach = ['start' => $start, 'began' => $began, 'end' => $end, 'stopped' => $stopped, 'timezone' => $timezone, 'gaps' => $gaps];

        [$arrived, $late] = $this->hourByDayArrived(
            array_diff_key($params, array_flip(ReportFilter::WINDOW)),
            $cells,
            $options['same_every_day'],
            $timezone,
            $from,
            $to,
            $now
        );

        return HourByDayAnswer::answer($cells, $options, $reach, $arrived)
            + [
                'window' => ['from' => $from, 'to' => $to, 'defaulted' => $defaulted],
                'late_sales' => $late,
                'timezone' => $timezone,
            ]
            + $this->reportMoney($params, $ledger) + $this->ledgerMeta($ledger, $timezone);
    }

    /**
     * Whether the report's clicks (its filters, not its window) had cost,
     * click-throughs and clicks from $since to $until, inclusive.
     *
     * @param array<string, mixed> $params the report's filters and window
     * @param string $purpose names the answer's columns (cost_<purpose>, ...)
     * @return array{total_cost: bool, total_click_throughs: bool, total_clicks: bool}|list<array<string, mixed>>
     */
    private function hourByDayExposureIn(array $params, string $purpose, int $since, int $until, string $timezone, ?bool $everyDay = null): array
    {
        if (preg_match('/^[a-z_]+$/D', $purpose) !== 1) {
            throw new \InvalidArgumentException("Hour-by-day: no look-around named $purpose");
        }
        if ($until < $since) {
            return $everyDay !== null ? [] : ['total_cost' => false, 'total_click_throughs' => false, 'total_clicks' => false];
        }
        $earlier = ['time_from' => (string) max(0, $since), 'time_to' => (string) max(0, $until)]
            + array_diff_key($params, array_flip(ReportFilter::WINDOW));
        [$where, $binds, $types, $shown] = $this->filtered($earlier, $timezone);
        $ledger = $this->ledger($earlier, $shown, $timezone)?->costOnly();
        if ($ledger !== null) {
            $binds = [...$ledger->binds, ...$binds];
            $types = $ledger->types . $types;
        }
        $cost = $ledger?->costSql() ?? 'de.cost';
        $select = '';
        $group = '';
        if ($everyDay !== null) {
            $local = LocalTime::datetimeSql('de.click_time', $timezone);
            $day = $everyDay ? '0' : "WEEKDAY($local)";
            $select = "$day AS prior_day, HOUR($local) AS prior_hour, ";
            $group = ' GROUP BY prior_day, prior_hour';
        }
        $stmt = $this->prepare("SELECT $select
                MAX(CASE WHEN $cost > 0 THEN 1 ELSE 0 END) as cost_$purpose,
                MAX(CASE WHEN de.click_out > 0 THEN 1 ELSE 0 END) as click_through_$purpose,
                MAX(CASE WHEN de.clicks > 0 THEN 1 ELSE 0 END) as click_$purpose
            FROM {$shown->table()} de
            {$ledger?->join}
            WHERE " . implode(' AND ', $where) . $group);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, "Hour-by-day look-around ($purpose) failed");
        $rows = $this->fetchAll($stmt, "Hour-by-day look-around ($purpose) failed");
        if ($everyDay !== null) {
            return $rows;
        }
        if (count($rows) !== 1) {
            throw new DatabaseException("Hour-by-day look-around ($purpose) answered " . count($rows) . ' rows');
        }
        $out = [];
        foreach (['total_cost' => "cost_$purpose", 'total_click_throughs' => "click_through_$purpose", 'total_clicks' => "click_$purpose"] as $field => $column) {
            if (!array_key_exists($column, $rows[0])) {
                throw new DatabaseException("Hour-by-day look-around answered no $column");
            }
            $v = $rows[0][$column];
            // NULL: no clicks at all in the stretch.
            if ($v !== null && !in_array((string) $v, ['0', '1'], true)) {
                throw new DatabaseException("Hour-by-day look-around answered $column " . var_export($v, true));
            }
            $out[$field] = (string) $v === '1';
        }

        return $out;
    }

    /**
     * The share of each hour-by-day cell's sales already in: its clicks
     * older than the late-sales horizon count whole, its recent ones by the
     * delay curve at their age (LateSalesEstimate::windowArrived()). The
     * curve is GET /reports/late-sales's for the clicks these filters read,
     * leaning on the account's under the same filters but any traffic
     * source, then on the preset. Shares are by clicks, which the cost of
     * a cell follows closely enough over a window.
     *
     * @param array<string, mixed> $filters the report's filters, no window
     * @param array<int, array<int, array<string, int|float>>> $cells
     * @return array{0: array<int, array<int, float>>, 1: array<string, mixed>}
     */
    private function hourByDayArrived(
        array $filters,
        array $cells,
        bool $sameEveryDay,
        string $timezone,
        ?int $from,
        ?int $to,
        int $now
    ): array {
        $horizon = HourByDayAnswer::LATE_SALES_HORIZON;
        $recentFrom = max($from ?? 0, $now - $horizon * 86400);
        $recentTo = min($to ?? $now, $now);
        $shares = [];
        foreach ($cells as $d => $row) {
            foreach ($row as $h => $cell) {
                $shares[$d][$h] = 1.0;
            }
        }
        $late = [
            'horizon_days' => $horizon, 'curve' => null, 'median_days' => null,
            'hours_adjusted' => 0, 'least_arrived' => 1.0,
        ];
        if ($recentFrom > $recentTo) {
            return [$shares, $late];
        }

        [$where, $binds, $types, $shown] = $this->filtered($filters, $timezone);
        $where[] = 'de.click_time >= ?';
        $where[] = 'de.click_time <= ?';
        array_push($binds, $recentFrom, $recentTo);
        $types .= 'ii';
        $local = LocalTime::datetimeSql('de.click_time', $timezone);
        $day = $sameEveryDay ? '0' : "WEEKDAY($local)";
        $stmt = $this->prepare("SELECT $day AS day_of_week, HOUR($local) AS hour_of_day,
                FLOOR(de.click_time / 3600) AS hour, SUM(de.clicks) AS clicks
            FROM {$shown->table()} de
            WHERE " . implode(' AND ', $where) . '
            GROUP BY hour, day_of_week, hour_of_day');
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Hour-by-day recent clicks query failed');
        $recent = [];
        foreach ($this->fetchAll($stmt, 'Hour-by-day recent clicks query failed') as $r) {
            $d = (int) $r['day_of_week'];
            $h = (int) $r['hour_of_day'];
            if (!isset($shares[$d][$h])) {
                throw new DatabaseException("Hour-by-day recent clicks query answered day {$d}, hour {$h}");
            }
            if ((int) $r['clicks'] > 0) {
                $recent[$d][$h][] = [(int) $r['hour'] * 3600, (int) $r['clicks']];
            }
        }
        if ($recent === []) {
            return [$shares, $late];
        }

        $cohortTo = $now - $horizon * 86400;
        $cohortFrom = $cohortTo - HourByDayAnswer::LATE_SALES_HISTORY * 86400;
        $lags = static function (array $rows): array {
            $byBucket = [];
            foreach ($rows as $row) {
                if ($row['bucket'] >= 0) {
                    $byBucket[$row['bucket']] = ($byBucket[$row['bucket']] ?? 0) + $row['sales'];
                }
            }

            return $byBucket;
        };
        $own = $lags($this->lateSalesLags($filters, $cohortFrom, $cohortTo, $horizon));
        $anySource = array_diff_key($filters, ['ppc_network_id' => true, 'ppc_account_id' => true]);
        $all = $anySource === $filters
            ? $own
            : $lags($this->lateSalesLags($anySource, $cohortFrom, $cohortTo, $horizon));
        [$curve, $basis] = LateSalesEstimate::curveFor($own, $all, $horizon, HourByDayAnswer::LATE_SALES_FALLBACK);
        $late['curve'] = $basis;
        if ($basis === 'preset') {
            // No delay measured on this account: a preset would credit the
            // last days with sales they may never get (an instant pixel has
            // none to come), so they are read as recorded, and the answer
            // says so.
            return [$shares, $late];
        }

        foreach ($recent as $d => $row) {
            foreach ($row as $h => $hours) {
                $older = max(0, (int) $cells[$d][$h]['total_clicks'] - array_sum(array_column($hours, 1)));
                $shares[$d][$h] = LateSalesEstimate::windowArrived($curve, $older, $hours, $now);
            }
        }
        $flat = array_merge(...array_map('array_values', array_values($shares)));
        $late['median_days'] = $curve->daysTo(0.5);
        $late['hours_adjusted'] = count(array_filter($flat, static fn (float $s): bool => $s < 0.995));
        $late['least_arrived'] = round(min($flat), 4);

        return [$shares, $late];
    }

    /**
     * One rotator's figures, in the shape of the Overview's Rotator
     * Breakdown (tracking202/ajax/sort_rotator.php): the rotator's totals,
     * each of its rules, and its default — the clicks no rule matched — over
     * the window and the filters every report takes.
     *
     * Read from 202_dataengine, whose rotator_id and rule_id are the click's
     * 202_clicks_rotator row: the rotator that routed it and the rule that
     * matched. The Overview page (Tracking202\Report\RotatorBreakdown) reads
     * the same row; it used to count from 202_clicks, which found a rule's
     * clicks by 202_clicks.rule_id -- the chosen REDIRECT's id, so another
     * rule's clicks or none -- and a rotator's by 202_clicks.rotator_id,
     * which offrtr.php does not set. RotatorBreakdownIntegrationTest holds
     * the page to these figures. Income is the payout of the clicks that
     * converted, cost their CPC. Every rule is listed, a rule without clicks
     * at zero; a rule since deleted that still has clicks in the window is
     * listed after them with `deleted: true`, so the rules and the default
     * add up to the totals.
     */
    public function rotatorStats(int $rotatorId, array $params): array
    {
        return $this->atOneMoment(fn (): array => $this->rotatorStatsNow($rotatorId, $params));
    }

    private function rotatorStatsNow(int $rotatorId, array $params): array
    {
        ReportFilter::rejectUnknown($params, ReportFilter::params());

        $stmt = $this->prepare('SELECT id, name FROM 202_rotators WHERE id = ? AND user_id = ? LIMIT 1');
        $this->bind($stmt, 'ii', $rotatorId, $this->userId);
        $this->execute($stmt, 'Rotator lookup failed');
        $rotator = $this->fetchAll($stmt, 'Rotator lookup failed')[0] ?? null;
        if ($rotator === null) {
            throw new NotFoundException('Rotator not found');
        }

        $stmt = $this->prepare(
            'SELECT ru.id, ru.rule_name, ru.status FROM 202_rotator_rules AS ru WHERE ru.rotator_id = ? '
                . RuleOrder::orderBy('ru')
        );
        $this->bind($stmt, 'i', $rotatorId);
        $this->execute($stmt, 'Rotator rules lookup failed');
        $rules = $this->fetchAll($stmt, 'Rotator rules lookup failed');

        [$where, $binds, $types, $shown] = $this->filtered($params);
        $where[] = 'de.rotator_id = ?';
        $binds[] = $rotatorId;
        $types .= 'i';
        $whereClause = 'WHERE ' . implode(' AND ', $where);
        $ledger = $this->ledger($params, $shown);
        if ($ledger !== null) {
            $binds = [...$ledger->binds, ...$binds];
            $types = $ledger->types . $types;
        }

        // 202_dataengine.rule_id is nullable; a NULL and a 0 group would be
        // two rows keyed 0 below, the second overwriting the first. The
        // totals are the groups' sums added up, on every row.
        $byRuleSql = "$whereClause GROUP BY COALESCE(de.rule_id, 0)";
        $stmt = $this->prepare(
            'SELECT de.rule_id, ' . self::metricsSelect(self::readBack($ledger)) . ', '
            . self::metricsSelect(self::readBack($ledger, 'SUM(de.%s) OVER ()'), 't_')
            . ' FROM ' . self::summedClicks($ledger, $shown, $byRuleSql, 'COALESCE(de.rule_id, 0) AS rule_id,')
        );
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Rotator stats query failed');
        $byRule = [];
        $totals = $this->rowMetrics([]);
        foreach ($this->fetchAll($stmt, 'Rotator stats query failed') as $row) {
            $byRule[(int) $row['rule_id']] = $this->rowMetrics($row);
            $totals = $this->prefixedMetrics($row, 't_');
        }

        $ruleRows = [];
        foreach ($rules as $rule) {
            $id = (int) $rule['id'];
            $ruleRows[] = [
                'rule_id' => $id,
                'rule_name' => (string) $rule['rule_name'],
                'status' => $rule['status'] === null ? null : (int) $rule['status'],
                'deleted' => false,
            ] + ($byRule[$id] ?? $this->rowMetrics([]));
            unset($byRule[$id]);
        }
        $default = $byRule[0] ?? $this->rowMetrics([]);
        unset($byRule[0]);
        ksort($byRule);
        foreach ($byRule as $id => $metrics) {
            $ruleRows[] = ['rule_id' => $id, 'rule_name' => null, 'status' => null, 'deleted' => true] + $metrics;
        }

        return ['data' => [
            'rotator' => ['id' => (int) $rotator['id'], 'name' => (string) $rotator['name']],
            'totals' => $totals,
            'rules' => $ruleRows,
            'default' => $default,
        ], 'currency' => $totals['currency'], 'other_currencies' => $totals['other_currencies'] ?? []] + $this->ledgerMeta($ledger);
    }

    /**
     * GET /reports/geo: how sure each country, region or city's results
     * are, and what to do about each (Prosper202\Report\Geo\GeoConfidence):
     * its cost per sale (or return on spend) shrunk toward the account's, a
     * 10th-90th percentile range, the chance it beats the target, a class (scale,
     * keep, early, pull, exclude), a bid change, and lists to paste into
     * Google Ads, Microsoft Advertising, Meta and TikTok.
     *
     * A location's cost, sales and income are the breakdown's for the same
     * window and filters, spend-ledger cost included. Locations with neither
     * cost nor a sale have nothing to judge and are left out; those GeoIP
     * could not place (no location recorded, an Unknown country, region or
     * city, or one in no known country) are judged nowhere and summed under
     * `unplaced`, as the model leaves them out. A location with sales and
     * no cost is set aside as early (GeoConfidence::judge()). A
     * region or city is named with its country, the way ad platforms list
     * them.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function geo(array $params, ?int $now = null, bool $includeObservations = false): array
    {
        return $this->atOneMoment(fn (): array => $this->geoNow($params, $now, $includeObservations));
    }

    private function geoNow(array $params, ?int $now = null, bool $includeObservations = false): array
    {
        ReportFilter::rejectUnknown($params, self::reportParams('geo'));
        $level = $params['level'] ?? '';
        if ($level === '') {
            $level = 'country';
        }
        if (!is_string($level) || !isset(self::GEO_LEVELS[$level])) {
            throw new ValidationException('Invalid level', ['level' => 'Valid values: ' . implode(', ', array_keys(self::GEO_LEVELS))]);
        }
        $metric = $params['metric'] ?? '';
        if ($metric === '') {
            $metric = 'cpa';
        }
        if (!is_string($metric) || !in_array($metric, GeoConfidence::METRICS, true)) {
            throw new ValidationException('Invalid metric', ['metric' => 'Valid values: cpa (cost per sale), roas (income per unit of cost)']);
        }
        $target = self::geoTarget($params, $metric);
        $maxIncrease = QueryInt::param($params, 'max_increase', 50, 10, 300, 'the largest bid increase, in percent');
        $compare = $params['compare'] ?? '';
        if ($compare !== '' && $compare !== 'previous') {
            throw new ValidationException('Invalid compare', ['compare' => 'Valid: previous (each location\'s class in the window before)']);
        }
        $filters = array_diff_key($params, array_flip(self::GEO_PARAMS));
        $now ??= time();
        $curves = $this->geoCurves($filters, $now);
        $windows = $compare === 'previous' ? PreviousWindow::of($filters, fn (): string => $this->accountTimezone()) : null;
        $currency = $this->accountCurrency();

        [$placed, $unplaced, $judged, $because, $ledger, $basis, $observations] = $this->geoJudged(
            $level,
            $windows['current'] ?? $filters,
            $metric,
            $target,
            $maxIncrease,
            $currency,
            $curves,
            $now,
            $includeObservations
        );

        $previous = null;
        $previousClass = [];
        if ($windows !== null) {
            // Judged against this window's target, so a class that moved says the location moved, not the average.
            try {
                if ($windows['previous_window']['time_from'] < 1) {
                    throw new ValidationException('Invalid compare', [
                        'compare' => 'The window before starts before 1970, so it has nothing to judge.',
                    ]);
                }
                [$thenPlaced, , $thenJudged, $thenBecause] = $this->geoJudged(
                    $level,
                    $windows['previous'],
                    $metric,
                    $target ?? ($judged === null ? null : (float) $judged['model']['target']),
                    $maxIncrease,
                    $currency,
                    $curves,
                    $now
                );
            } catch (ValidationException $then) {
                // This window passed with the same asks, so only the window before is refused: a reason, not a 422.
                $thenJudged = null;
                $thenBecause = rtrim(implode(' ', $then->getFieldErrors()) ?: $then->getMessage(), '.') . '.';
            }
            if ($thenJudged !== null) {
                foreach ($thenJudged['rows'] as $key => $j) {
                    $previousClass[self::geoId($thenPlaced[(string) $key])] = $j['class'];
                }
            }
            $previous = $windows['previous_window'] + [
                'judged' => $thenJudged !== null,
                'not_judged_because' => $thenBecause,
                'classes' => $thenJudged === null ? null : self::geoRounded($thenJudged['totals']['classes'], 2),
            ];
        }

        // A list is pasted into one traffic source account's campaigns, so it
        // is given only where the figures are that account's alone.
        $withheld = $basis['traffic_source_accounts'] > 1
            ? "These figures pool the cost of {$basis['traffic_source_accounts']} traffic source accounts, so a list"
                . " pasted into one would carry the others' results: filter to one traffic source account for its lists."
            : null;
        $data = [];
        if ($judged === null) {
            foreach ($placed as $row) {
                $data[] = $row + array_fill_keys(self::GEO_JUDGEMENT_FIELDS, null)
                    + ($windows === null ? [] : ['previous_class' => $previousClass[self::geoId($row)] ?? null]);
            }
        } else {
            foreach ($judged['rows'] as $key => $j) {
                $row = $placed[(string) $key];
                $data[] = $row + self::geoJudgement($j)
                    + ($windows === null ? [] : ['previous_class' => $previousClass[self::geoId($row)] ?? null]);
            }
        }

        // Internal evidence for the write planner only. The public report
        // never includes per-click identities or revisions.
        if ($includeObservations) {
            foreach ($data as &$row) {
                $row['observations'] = $observations[self::geoId($row)] ?? [];
            }
            unset($row);
        }

        return [
            'data' => $data,
            'level' => $level,
            'available_levels' => array_keys(self::GEO_LEVELS),
            'judged' => $judged !== null,
            'not_judged_because' => $because,
            // The cap as asked, in percent, beside bid adjustments served as fractions.
            'model' => $judged === null ? null : ['max_increase' => $maxIncrease] + self::geoRounded($judged['model'], 6),
            'totals' => $judged === null ? null : self::geoRounded($judged['totals'], 2),
            'unplaced' => $unplaced,
            'cost_basis' => $basis,
            'late_sales' => [
                'as_of' => $now,
                'horizon_days' => self::LATE_SALES_HORIZON,
                'history_days' => self::LATE_SALES_HISTORY,
                'curve_basis' => $curves['account'][1],
                'sales_measured' => $curves['account'][3],
                'arrived_by' => self::geoArrivedBy($curves['account'][0]),
            ],
            'placement' => self::geoPlacement(dirname(__DIR__, 3), $now),
            'exports' => GeoExports::all($judged === null || $withheld !== null ? [] : array_map(static fn (array $r): array => [
                'location' => $r['location'],
                'class' => $r['class'],
                'bid_adjustment' => $r['bid_adjustment'],
            ], array_filter($data, static fn (array $r): bool => !$r['ambiguous']))),
            'exports_withheld_because' => $judged === null ? null : $withheld,
        ] + ($windows === null ? [] : ['window' => $windows['window'], 'previous' => $previous])
            + $this->reportMoney($filters, $ledger) + $this->ledgerMeta($ledger);
    }

    /** Said beside every location when a proxy nobody listed sends forwarding headers; names no address. */
    public const GEO_PROXY_WARNING = 'Some visits arrive through a proxy that P202_TRUSTED_PROXIES does not list,'
        . ' so those visitors are placed where the proxy is, not where they are. An administrator can see which'
        . ' address and fix it in Account › Settings.';

    /**
     * What decides where a visitor was placed: the age of the GeoIP database
     * clicks are looked up in now (DatabaseStatus::healthFields(), no path)
     * with its warning, and whether a proxy nobody listed is putting visitors
     * at its own address (UnlistedProxySighting). The proxy's address is
     * Settings' to show, to the roles that see every account.
     *
     * @return array{geoip: array<string, mixed>, proxy_warning: ?string}
     */
    public static function geoPlacement(string $root, int $now, string $database = CityDatabase::PATH): array
    {
        $status = CityDatabase::status($database, $now);
        $proxy = UnlistedProxySighting::warning(UnlistedProxySighting::read($root), null, $now);

        return [
            'geoip' => $status->healthFields() + ['warning' => $status->warning()],
            'proxy_warning' => $proxy === null ? null : self::GEO_PROXY_WARNING,
        ];
    }

    /**
     * One window's locations: the placed ones keyed by their order, the
     * unplaced sums, the judgement (null when the account cannot be judged)
     * why not, the spend ledger and where the cost came from (geoCostBasis()).
     * Sales are those kept after refunds, and recent cost counts as the share
     * whose sales have had time (geoArrived()).
     *
     * @param array<string, mixed> $filters the window and the report filters
     * @param array{account: array{0: LagCurve}, sources: array<string, array{0: LagCurve}>} $curves the delay curves geoCurves() read
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, int|float>, 2: ?array<string, mixed>, 3: ?string,
     *   4: ?ReportMoney, 5: array<string, mixed>, 6: array<string, list<string>>}
     */
    private function geoJudged(
        string $level,
        array $filters,
        string $metric,
        ?float $target,
        int $maxIncrease,
        string $currency,
        array $curves,
        int $now,
        bool $includeObservations = false
    ): array {
        [$where, $binds, $types, $shown] = $this->filtered($filters);
        $ledger = $this->ledger($filters, $shown);
        $rows = $this->geoRows($level, $where, $binds, $types, $shown, $ledger, $currency);
        $costs = $ledger?->costOnly();
        $arrived = $this->geoArrived($level, $where, $binds, $types, $shown, $costs, $curves, $now);
        $basis = $this->geoCostBasis($where, $binds, $types, $shown, $costs);

        $placed = [];
        $unverifiedRevenue = false;
        $unplaced = ['locations' => 0, 'total_clicks' => 0, 'total_cost' => 0.0, 'total_leads' => 0,
            'refunded_sales' => 0, 'kept_sales' => 0, 'total_income' => 0.0];
        foreach ($rows as $i => $row) {
            if (self::geoUnplaced($row)) {
                $unplaced['locations']++;
                foreach (['total_clicks', 'total_cost', 'total_leads', 'refunded_sales', 'kept_sales', 'total_income'] as $field) {
                    $unplaced[$field] += $row[$field];
                }
                continue;
            }
            $unverifiedRevenue = $unverifiedRevenue || $row['unverified_revenue'];
            unset($row['unverified_revenue']);
            $placed[(string) $i] = $row;
        }

        $judged = null;
        $because = null;
        $dispersion = $this->geoDispersion($level, $filters, $where, $binds, $types, $shown, $costs, $placed, $curves, $now);
        try {
            if ($basis['on_sales_share'] >= self::GEO_ON_SALES_REFUSE) {
                throw new GeoConfidenceException(null, 'Most of this cost is recorded only on clicks with a sale, as a'
                    . ' cost-per-sale traffic source\'s tracker records it, so every location\'s cost per sale is the same'
                    . ' by construction and says nothing about where to bid. Record cost on every click (a CPC on the'
                    . ' tracker, Update › CPC or the spend ledger), or filter to the sources that do.');
            }
            if ($metric === 'roas' && $unverifiedRevenue) {
                $because = "The locations' recorded income could not be verified in $currency. "
                    . 'Income is listed as recorded. Choose CPA for a judgement based on costs and sale counts.';
            } else {
                $judged = GeoConfidence::judge(
                    // Judged on the sales kept after refunds, each location's
                    // cost counting as the share whose sales have had time.
                    array_map(static fn (string $key, array $row): array => [
                        'key' => $key,
                        'cost' => (float) $row['total_cost'],
                        'sales' => (float) $row['kept_sales'],
                        // Unverified income sets no break-even target under CPA.
                        'income' => $unverifiedRevenue ? 0.0 : (float) $row['total_income'],
                        'arrived' => self::geoArrivedShare((float) $row['total_cost'], $arrived[self::geoId($row)] ?? null),
                    ] + ($level === 'country' ? [] : ['parent' => (string) $row['country_code']]), array_keys($placed), array_values($placed)),
                    $metric,
                    $target,
                    GeoConfidence::fraction($maxIncrease),
                    $dispersion['dispersion']
                );
                $judged['model']['dispersion_blocks'] = $dispersion['blocks'];
                if ($unverifiedRevenue) {
                    $judged['model']['account_roas'] = null;
                    $judged['model']['average_sale_value'] = null;
                }
            }
        } catch (GeoConfidenceException $e) {
            if ($e->getPrevious() !== null) {
                error_log('GET /reports/geo: the locations were listed without odds: '
                    . $e->getPrevious()->getMessage());
            }
            if ($e->field !== null) {
                throw new ValidationException('The locations cannot be judged as asked', [$e->field => $e->reason]);
            }
            $because = $e->reason;
        }

        $observations = $includeObservations && $judged !== null ? $this->geoObservations($level, $where, $binds, $types, $shown, $costs) : [];

        return [$placed, $unplaced, $judged, $because, $ledger, $basis, $observations];
    }

    /** The locations, most sales first, whose days geoDispersion() reads. */
    private const int GEO_DISPERSION_LOCATIONS = 200;

    /** Windows longer than this many days are read by the week for the dispersion. */
    private const int GEO_DISPERSION_DAILY_DAYS = 92;

    /**
     * How much more the locations' sales vary than Poisson
     * (GeoInputs::dispersion()), read from the days of the locations with
     * enough sales to show it (two blocks of GeoInputs::BLOCK_SALES, up to
     * GEO_DISPERSION_LOCATIONS of them), each day's cost counting as the
     * share whose sales have had time by the account's delay curve.
     *
     * @param array<string, mixed> $filters
     * @param list<string> $where
     * @param list<int|string> $binds
     * @param array<string, array<string, mixed>> $placed
     * @param array{account: array{0: LagCurve}} $curves
     * @return array{dispersion: float, blocks: int}
     */
    private function geoDispersion(
        string $level,
        array $filters,
        array $where,
        array $binds,
        string $types,
        ShowRows $shown,
        ?ReportMoney $ledger,
        array $placed,
        array $curves,
        int $now
    ): array {
        $busy = array_filter($placed, static fn (array $r): bool => $r['kept_sales'] >= 2 * GeoInputs::BLOCK_SALES);
        usort($busy, static fn (array $p, array $q): int => $q['kept_sales'] <=> $p['kept_sales']);
        $wanted = [];
        foreach (array_slice($busy, 0, self::GEO_DISPERSION_LOCATIONS) as $r) {
            $wanted[self::geoId($r)] = (int) $r['id'];
        }
        if ($wanted === []) {
            return GeoInputs::dispersion([]);
        }
        $lv = self::GEO_LEVELS[$level];
        [$from, $to] = ReportFilter::bounds($filters, fn (): string => $this->accountTimezone());
        $span = $from === null || $to === null ? PHP_INT_MAX : $to - $from;
        $bucket = $span <= self::GEO_DISPERSION_DAILY_DAYS * 86400 ? 86400 : 7 * 86400;
        $cost = $ledger?->costSql() ?? 'de.cost';
        if ($ledger !== null) {
            $binds = [...$ledger->binds, ...$binds];
            $types = $ledger->types . $types;
        }
        $ids = array_values(array_unique($wanted));
        $where[] = "de.{$lv['id']} IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')';
        $binds = [...$binds, ...$ids];
        $types .= str_repeat('i', count($ids));
        $age = 'GREATEST(' . $now . ' - CAST(de.click_time AS SIGNED), 0)';
        $region = 'NULL';
        $regionJoin = '';
        if ($level === 'city') {
            [$regionJoin, $region] = self::geoCityRegion('gcity', 'gcountry');
            $regionJoin = "LEFT JOIN 202_locations_city gcity ON gcity.city_id = de.city_id
            LEFT JOIN 202_locations_country gcountry ON gcountry.country_id = gcity.main_country_id
            $regionJoin";
        }
        // Grouped by the region under a name no column has: a GROUP BY takes a
        // column of the clicks before a selected name.
        $stmt = $this->prepare("SELECT de.{$lv['id']} AS location_id, $region AS place_region_id,
                FLOOR(de.click_time / $bucket) AS bucket, SUM($cost) AS cost, SUM(de.leads) AS sales,
                SUM($cost * $age) / NULLIF(SUM($cost), 0) / 86400 AS mean_age_days
            FROM {$shown->table()} de
            {$ledger?->join}
            $regionJoin
            WHERE " . implode(' AND ', $where) . '
            GROUP BY location_id, place_region_id, bucket
            ORDER BY location_id, place_region_id, bucket');
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Geo dispersion query failed');

        $days = [];
        foreach ($this->fetchAll($stmt, 'Geo dispersion query failed') as $r) {
            if (!is_numeric($r['cost'] ?? null) || !is_numeric($r['sales'] ?? null)) {
                throw new DatabaseException('Geo dispersion cost or sales is not a number');
            }
            $id = self::geoId(['id' => (int) $r['location_id'], 'region_id' => $r['place_region_id'] === null ? null : (int) $r['place_region_id']]);
            if (!isset($wanted[$id])) {
                continue;
            }
            $days[$id][] = [
                'exposure' => (float) $r['cost'] * $curves['account'][0]->at((float) ($r['mean_age_days'] ?? 0.0)),
                'sales' => (float) $r['sales'],
            ];
        }

        return GeoInputs::dispersion($days);
    }

    /**
     * The delay curves late sales measures, over the clicks that had the
     * whole horizon to convert (LATE_SALES_HISTORY days of them, ending
     * LATE_SALES_HORIZON days before $now), with the report filters but
     * not its window: the account's and each traffic source's.
     *
     * @param array<string, mixed> $filters
     * @return array{account: array{0: LagCurve, 1: string, 2: float, 3: int, 4: int},
     *   sources: array<string, array{0: LagCurve, 1: string, 2: float, 3: int}>}
     */
    private function geoCurves(array $filters, int $now): array
    {
        $cohortTo = $now - self::LATE_SALES_HORIZON * 86400;
        $cohortFrom = $cohortTo - self::LATE_SALES_HISTORY * 86400;
        $sources = [];
        $lags = $this->lateSalesLags(
            array_diff_key($filters, array_flip(ReportFilter::WINDOW)),
            $cohortFrom,
            $cohortTo,
            self::LATE_SALES_HORIZON
        );
        foreach ($lags as $row) {
            $key = $row['id'] === null ? 'none' : (string) $row['id'];
            $sources[$key] ??= ['lags' => [], 'after_horizon' => 0];
            if ($row['bucket'] < 0) {
                $sources[$key]['after_horizon'] += $row['sales'];
            } else {
                $sources[$key]['lags'][$row['bucket']] = $row['sales'];
            }
        }

        return LateSalesEstimate::curves($sources, self::LATE_SALES_HORIZON, self::LATE_SALES_FALLBACK);
    }

    /**
     * Each location's cost younger than the horizon (`recent`) and the part
     * of it whose sales have had time to arrive (`exposure`), by its level's
     * click column: Σ cost × the share its traffic source's curve has in by
     * the click's age. The cost is summed by LagCurve bucket, inside which
     * the curve is linear, so the cost-weighted mean age gives that sum
     * exactly. Read unbuffered: locations × sources × buckets can be many
     * rows, and only two sums a location are kept.
     *
     * @param list<string> $where the window's and filters' terms
     * @param list<int|string> $binds
     * @param array{account: array{0: LagCurve}, sources: array<string, array{0: LagCurve}>} $curves
     * @return array<string, array{recent: float, exposure: float}> keyed by geoId()
     */
    private function geoArrived(
        string $level,
        array $where,
        array $binds,
        string $types,
        ShowRows $shown,
        ?ReportMoney $ledger,
        array $curves,
        int $now
    ): array {
        $lv = self::GEO_LEVELS[$level];
        $cost = $ledger?->costSql() ?? 'de.cost';
        if ($ledger !== null) {
            $binds = [...$ledger->binds, ...$binds];
            $types = $ledger->types . $types;
        }
        $where[] = 'de.click_time > ?';
        $binds[] = $now - self::LATE_SALES_HORIZON * 86400;
        $types .= 'i';
        $age = 'GREATEST(' . $now . ' - CAST(de.click_time AS SIGNED), 0)';
        $hourly = LagCurve::HOURLY_DAYS * 86400;
        $dailyFrom = LagCurve::HOURLY_DAYS * 24 - LagCurve::HOURLY_DAYS;

        // dimensionJoin('ppc_network') as a LEFT JOIN, as lateSalesLags()
        // keys its curves (AccountScopedJoinTest).
        $region = 'NULL';
        $regionJoin = '';
        if ($level === 'city') {
            [$regionJoin, $region] = self::geoCityRegion('gcity', 'gcountry');
            $regionJoin = "LEFT JOIN 202_locations_city gcity ON gcity.city_id = de.city_id
            LEFT JOIN 202_locations_country gcountry ON gcountry.country_id = gcity.main_country_id
            $regionJoin";
        }
        $stmt = $this->prepare("SELECT de.{$lv['id']} AS location_id, $region AS place_region_id, ref.ppc_network_id AS source_id,
                CASE WHEN $age < $hourly THEN FLOOR($age / 3600) ELSE $dailyFrom + FLOOR($age / 86400) END AS bucket,
                SUM($cost) AS cost, SUM($cost * $age) / NULLIF(SUM($cost), 0) / 86400 AS mean_age_days
            FROM {$shown->table()} de
            {$ledger?->join}
            LEFT JOIN 202_ppc_networks ref ON de.ppc_network_id = ref.ppc_network_id AND ref.user_id = de.user_id
            $regionJoin
            WHERE " . implode(' AND ', $where) . '
            GROUP BY location_id, place_region_id, source_id, bucket');
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Geo late sales query failed');

        $locationId = $regionId = $sourceId = $bucket = $rowCost = $rowAgeDays = null;
        if (!$stmt->bind_result($locationId, $regionId, $sourceId, $bucket, $rowCost, $rowAgeDays)) {
            $stmt->close();
            throw new DatabaseException('Geo late sales query failed');
        }
        $out = [];
        try {
            while (($fetched = $stmt->fetch()) !== null) {
                if ($fetched === false) {
                    throw new DatabaseException('Geo late sales query failed');
                }
                $c = (float) $rowCost;
                if (!($c > 0.0)) {
                    continue;
                }
                $curve = $curves['sources'][$sourceId === null ? 'none' : (string) (int) $sourceId][0] ?? $curves['account'][0];
                $id = self::geoId(['id' => (int) $locationId, 'region_id' => $regionId === null ? null : (int) $regionId]);
                $out[$id] ??= ['recent' => 0.0, 'exposure' => 0.0];
                $out[$id]['recent'] += $c;
                $out[$id]['exposure'] += $c * $curve->at((float) $rowAgeDays);
            }
        } finally {
            $stmt->free_result();
            $stmt->close();
        }

        return $out;
    }

    /**
     * The share of a location's cost whose sales have had time to arrive:
     * its cost older than the horizon counts whole, its recent cost as its
     * exposure. 1 when it has no cost.
     *
     * @param ?array{recent: float, exposure: float} $recent
     */
    private static function geoArrivedShare(float $cost, ?array $recent): float
    {
        return GeoInputs::arrivedShare($cost, $recent);
    }

    /**
     * How much of a click's sales the account's curve has in by each of a
     * few days after it, as the answer says it.
     *
     * @return list<array{days: int, share: float}>
     */
    private static function geoArrivedBy(LagCurve $curve): array
    {
        return array_map(
            static fn (int $days): array => ['days' => $days, 'share' => round($curve->at((float) $days), 4)],
            [1, 3, 7, 14, self::LATE_SALES_HORIZON]
        );
    }

    /** Clicks a traffic source account needs, all at one CPC, before its cost reads as one fixed price. */
    private const int GEO_FLAT_MIN_CLICKS = 10;

    /** A share of the cost at or above which, carried only by clicks with a sale, no location is judged. */
    private const float GEO_ON_SALES_REFUSE = 0.5;

    /**
     * Where the window's cost came from, by traffic source account: the
     * share read from the spend ledger (an ad's hour of spend split evenly
     * over its clicks), the share from accounts whose every click in the
     * window carried one CPC (a fixed CPC on the tracker, or Update CPC),
     * and the share from accounts whose cost sits only on clicks with a
     * sale (a cost-per-sale source's tracker), where every location's cost
     * per sale is the same by construction. The first two price each
     * location by its clicks, not by what the platform charged there.
     *
     * @param list<string> $where
     * @param list<int|string> $binds
     * @return array<string, mixed>
     */
    private function geoCostBasis(array $where, array $binds, string $types, ShowRows $shown, ?ReportMoney $ledger): array
    {
        $cost = $ledger?->costSql() ?? 'de.cost';
        $fromLedger = $ledger?->fromLedgerSql() ?? '0';
        if ($ledger !== null) {
            $binds = [...$ledger->binds, ...$binds];
            $types = $ledger->types . $types;
        }
        $own = "de.clicks > 0 AND de.cost > 0 AND NOT $fromLedger";
        $stmt = $this->prepare("SELECT de.ppc_account_id AS account_id, ref.ppc_account_name AS account_name,
                SUM($cost) AS cost,
                SUM(CASE WHEN $fromLedger THEN $cost ELSE 0 END) AS ledger_cost,
                SUM(CASE WHEN NOT $fromLedger THEN de.cost ELSE 0 END) AS own_cost,
                SUM(CASE WHEN NOT $fromLedger AND de.leads > 0 THEN de.cost ELSE 0 END) AS own_cost_on_sales,
                SUM(de.clicks) AS clicks,
                SUM(CASE WHEN de.leads > 0 THEN de.clicks ELSE 0 END) AS sale_clicks,
                SUM(CASE WHEN $own THEN de.clicks ELSE 0 END) AS priced_clicks,
                MIN(CASE WHEN $own THEN ROUND(de.cost / de.clicks, 5) END) AS low_cpc,
                MAX(CASE WHEN $own THEN ROUND(de.cost / de.clicks, 5) END) AS high_cpc
            FROM {$shown->table()} de
            {$ledger?->join}
            LEFT JOIN 202_ppc_accounts ref ON de.ppc_account_id = ref.ppc_account_id AND ref.user_id = de.user_id
            WHERE " . implode(' AND ', $where) . '
            GROUP BY de.ppc_account_id, ref.ppc_account_name');
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Geo cost basis query failed');

        $total = $ledgerCost = $flatCost = $onSalesCost = 0.0;
        $flat = $onSales = [];
        $paying = 0;
        foreach ($this->fetchAll($stmt, 'Geo cost basis query failed') as $r) {
            foreach (['cost', 'ledger_cost', 'own_cost', 'own_cost_on_sales', 'clicks', 'sale_clicks', 'priced_clicks'] as $field) {
                if (!is_numeric($r[$field] ?? null)) {
                    throw new DatabaseException("Geo cost basis $field is not a number");
                }
            }
            $total += (float) $r['cost'];
            $paying += (float) $r['cost'] > 0.0 ? 1 : 0;
            $ledgerCost += (float) $r['ledger_cost'];
            $account = [
                'id' => (int) $r['account_id'] > 0 ? (int) $r['account_id'] : null,
                'name' => $r['account_name'] === null ? null : ResponseSanitizer::cleanRowFields(['n' => $r['account_name']], ['n'])['n'],
            ];
            $ownCost = (float) $r['own_cost'];
            $clicks = (int) $r['clicks'];
            if ($ownCost > 0.0 && (float) $r['own_cost_on_sales'] >= 0.99 * $ownCost && (int) $r['sale_clicks'] * 2 <= $clicks) {
                $onSalesCost += $ownCost;
                $onSales[] = $account + ['cost' => round($ownCost, 2)];
            } elseif ((int) $r['priced_clicks'] >= self::GEO_FLAT_MIN_CLICKS && $r['low_cpc'] !== null
                && (float) $r['low_cpc'] === (float) $r['high_cpc']) {
                $flatCost += $ownCost;
                $flat[] = $account + ['cpc' => round((float) $r['low_cpc'], 5), 'cost' => round($ownCost, 2)];
            }
        }
        $share = static fn (float $part): float => GeoInputs::share($part, $total);

        return [
            'ledger_share' => $share($ledgerCost),
            'flat_cpc_share' => $share($flatCost),
            'on_sales_share' => $share($onSalesCost),
            'flat_cpc_accounts' => $flat,
            'on_sales_accounts' => $onSales,
            'traffic_source_accounts' => $paying,
        ];
    }

    /**
     * A placed location's identity across windows: its level's id (location
     * rows are the install's), with its region's for a city.
     */
    private static function geoId(array $row): string
    {
        return $row['region_id'] === null ? (string) $row['id'] : "{$row['id']}:{$row['region_id']}";
    }

    /** What GeoConfidence adds to each location, as GET /reports/geo serves it. */
    private const array GEO_JUDGEMENT_FIELDS = [
        'class', 'bid_adjustment', 'chance_beats_target', 'estimate', 'estimate_low', 'estimate_high',
        'seen', 'performance', 'spend_not_earning', 'share_of_spend', 'sale_value', 'stop_at', 'call_at', 'call_toward',
        'arrived', 'sales_to_come',
    ];

    /**
     * One location's judgement, rounded as served: chances and shares to 4
     * places, the rest to 4 (a ratio) or 2 (money).
     *
     * @param array<string, mixed> $j
     * @return array<string, mixed>
     */
    private static function geoJudgement(array $j): array
    {
        $out = [];
        foreach (self::GEO_JUDGEMENT_FIELDS as $field) {
            $value = $j[$field];
            $out[$field] = match (true) {
                !is_float($value) => $value,
                in_array($field, ['spend_not_earning', 'stop_at', 'call_at', 'sales_to_come'], true) => round($value, 2),
                default => round($value, 4),
            };
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function geoRounded(array $values, int $places): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = self::geoRounded($value, $places);
            } elseif (is_float($value)) {
                $values[$key] = round($value, $places);
            }
        }

        return $values;
    }

    /**
     * The target to beat: a cost per sale for cpa, a return (income per unit
     * of cost, 2 = twice the cost back) for roas. Absent or '' is the
     * account's own. Anything that is not a number above 0 is a 422 naming
     * it, never the account's (CLAUDE.md #4).
     *
     * @param array<string, mixed> $params
     */
    private static function geoTarget(array $params, string $metric): ?float
    {
        if (!array_key_exists('target', $params) || $params['target'] === '' || $params['target'] === null) {
            return null;
        }
        $value = $params['target'];
        $text = is_string($value) ? trim($value) : (is_int($value) || is_float($value) ? (string) $value : '');
        if (preg_match('/^[0-9]{1,12}(\.[0-9]{1,6})?$/D', $text) !== 1 || (float) $text <= 0.0) {
            $what = $metric === 'cpa' ? 'the cost per sale to beat, like 25' : 'the return to beat, income per unit of cost, like 2.5';
            throw new ValidationException('Invalid target', ['target' => "A number above 0: $what"]);
        }

        return (float) $text;
    }

    /**
     * A location GeoIP could not place, so no ad platform can target it: no
     * location row, an unknown name, or (a region or city too) no known
     * country.
     */
    private static function geoUnplaced(array $row): bool
    {
        if (in_array(trim((string) $row['name']), self::GEO_UNPLACED_NAMES, true)) {
            return true;
        }

        return in_array(strtolower((string) $row['country_code']), ['', 'non'], true);
    }

    /**
     * The join to a city click's region and the region id it is kept under,
     * for a city at $city whose country is at $country. Only a placed city
     * (not one geoUnplaced() sets aside) is parted by region, and only by a
     * known region of its own country: the clicks with none, an unknown
     * one or one whose row is gone are one row, its region id null.
     *
     * @return array{0: string, 1: string} the LEFT JOIN of `rg`, and the region id expression
     */
    private static function geoCityRegion(string $city, string $country): array
    {
        $unplaced = implode(', ', array_map(static fn (string $n): string => "'$n'", self::GEO_UNPLACED_NAMES));

        return [
            "LEFT JOIN 202_locations_region rg ON rg.region_id = de.region_id AND rg.main_country_id = $city.main_country_id"
                . " AND TRIM(rg.region_name) NOT IN ($unplaced) AND TRIM($city.city_name) NOT IN ($unplaced)"
                . " AND LOWER(COALESCE($country.country_code, '')) NOT IN ('', 'non')",
            'CASE WHEN rg.region_id IS NOT NULL THEN de.region_id END',
        ];
    }

    private static function geoRefundedSaleSql(ShowRows $shown): string
    {
        return 'CASE WHEN de.leads > 0 AND de.income <= 0 AND (SELECT MAX('
            . $shown->counted('rl') . ') ' . $shown->logsOf('rl') . ' AND rl.reverses_conv_id IS NOT NULL) = 1'
            . ' THEN de.leads ELSE 0 END';
    }

    /**
     * Stable matched report observations with the grouping used by geoRows.
     * The revision is independent of the report level and filter spelling,
     * and of `show`: it is of each stored click behind a row, so one click
     * is one observation wherever its outcomes count.
     *
     * @param list<string> $where
     * @param list<int|string> $binds
     * @return array<string, list<string>>
     */
    private function geoObservations(
        string $level,
        array $where,
        array $binds,
        string $types,
        ShowRows $shown,
        ?ReportMoney $ledger
    ): array {
        $location = self::GEO_LEVELS[$level];
        $joins = '';
        $region = 'NULL';
        if ($level === 'city') {
            [$regionJoin, $region] = self::geoCityRegion('ref', 'c');
            $joins = ' JOIN 202_locations_city ref ON ref.city_id = de.city_id'
                . ' LEFT JOIN 202_locations_country c ON c.country_id = ref.main_country_id ' . $regionJoin;
        }
        $cost = $ledger?->costSql() ?? 'de.cost';
        $stored = ShowRows::plain();
        $refunds = self::geoRefundedSaleSql($stored);
        $place = "de.{$location['id']} AS location_id, $region AS region_id";
        $filter = implode(' AND ', $where);
        $ledgerBinds = $ledger?->binds ?? [];
        $ledgerTypes = $ledger?->types ?? '';
        if ($shown->isPlain()) {
            $columns = $place;
            $from = "{$stored->table()} de {$ledger?->join} $joins WHERE $filter";
            $binds = [...$ledgerBinds, ...$binds];
            $types = $ledgerTypes . $types;
        } else {
            $columns = 'report.location_id, report.region_id';
            $from = "(SELECT $place, de.user_id, {$shown->sourceClick('de')} AS source_click_id
                    FROM {$shown->table()} de {$shown->sourceJoin('de')} $joins WHERE $filter) report
                INNER JOIN {$stored->table()} de ON de.click_id = report.source_click_id AND de.user_id = report.user_id
                {$ledger?->join}";
            $binds = [...$binds, ...$ledgerBinds];
            $types .= $ledgerTypes;
        }
        $sql = "SELECT $columns,
                SHA2(CONCAT_WS(':', de.click_id, de.click_time, COALESCE(de.country_id, 0),
                    COALESCE(de.region_id, 0), COALESCE(de.city_id, 0), de.clicks,
                    CAST(COALESCE($cost, 0) AS DECIMAL(35,5)), COALESCE(de.leads, 0),
                    CAST(COALESCE(de.income, 0) AS DECIMAL(35,5)), $refunds), 256) AS revision
            FROM $from
            LIMIT 50001";
        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Could not read Geo Confidence observations');
        $rows = $this->fetchAll($stmt, 'Could not read Geo Confidence observations');
        if (count($rows) > 50000) {
            throw new ValidationException('Too many observations', [
                'report' => 'Narrow the report window or filters to at most 50,000 tracked observations per Google Ads plan.',
            ]);
        }
        $byLocation = [];
        foreach ($rows as $row) {
            if (!is_string($row['revision']) || strlen($row['revision']) !== 64) {
                throw new DatabaseException('A Geo Confidence observation has no readable revision.');
            }
            $key = self::geoId(['id' => $row['location_id'], 'region_id' => $row['region_id']]);
            $byLocation[$key][] = $row['revision'];
        }
        foreach ($byLocation as &$revisions) {
            sort($revisions, SORT_STRING);
        }
        unset($revisions);

        return $byLocation;
    }

    /**
     * Each location of $level with cost or a sale in the window: its id,
     * name, country, the export name (`location`) and metricsSelect()'s
     * figures, typed, costliest first. Location rows are the install's, not
     * an account's (every account's clicks share them), so the join needs no
     * account tie; the clicks are the account's by $where. The join is a
     * LEFT JOIN so clicks with no location row (id 0, a row gone) come back
     * as one nameless row, which geoUnplaced() counts.
     *
     * @param list<string> $where
     * @param list<int|string> $binds
     * @return list<array<string, mixed>>
     */
    private function geoRows(
        string $level,
        array $where,
        array $binds,
        string $types,
        ShowRows $shown,
        ?ReportMoney $ledger,
        string $revenueCurrency
    ): array {
        $lv = self::GEO_LEVELS[$level];
        $sum = self::summed($ledger);
        if ($ledger !== null) {
            $binds = [...$ledger->binds, ...$binds];
            $types = $ledger->types . $types;
        }
        if ($level === 'country') {
            $country = "ref.country_code AS country_code,\n                NULL AS country_name,";
            $countryJoin = '';
            $group = 'ref.country_id, ref.country_name, ref.country_code';
        } else {
            $country = "c.country_code AS country_code,\n                c.country_name AS country_name,";
            $countryJoin = 'LEFT JOIN 202_locations_country c ON c.country_id = ref.main_country_id';
            $group = "ref.{$lv['id']}, ref.{$lv['name']}, c.country_code, c.country_name";
        }
        // A city row is kept by name and country, so Springfield, Illinois
        // and Springfield, Missouri share one: the click's region parts them.
        $region = "NULL AS city_region_id,\n                NULL AS region_name,";
        if ($level === 'city') {
            [$regionJoin, $regionId] = self::geoCityRegion('ref', 'c');
            $region = "$regionId AS city_region_id,\n                rg.region_name AS region_name,";
            $countryJoin .= "\n            $regionJoin";
            // By its alias: MariaDB does not match the expression to its GROUP BY copy.
            $group .= ', city_region_id, rg.region_name';
        }
        [$cost, $leads, $income] = array_map(
            $sum ?? static fn (string $column): string => "SUM(de.$column)",
            ['cost', 'leads', 'income']
        );

        $counted = $shown->counted('cl');
        // A zero net payment can still include counted sales and refunds.
        // Compare each click's complete counted money to the reported income.
        $revenueEvidence = "MAX(COALESCE((SELECT CASE
                WHEN SUM(cl.click_payout) = COALESCE(de.income, 0)
                 AND MIN(COALESCE(cl.currency, '')) = MAX(COALESCE(cl.currency, ''))
                 AND MIN(COALESCE(cl.currency, '')) = ?
                 THEN 0 ELSE 1 END
                {$shown->logsOf('cl')}
                  AND cl.click_payout <> 0 AND $counted
                GROUP BY cl.user_id), COALESCE(de.income, 0) <> 0)) AS unverified_revenue,";
        $binds = [$revenueCurrency, ...$binds];
        $types = 's' . $types;

        // A sale whose counted value a counted refund took to nothing: the
        // click stays a lead (ClickValueCalculator rule 5), but no sale was kept.
        // Whether a reversal counts is a value over the click's own reversals,
        // so the rows read are chosen by the tied WHERE alone.
        $refunded = 'SUM(' . self::geoRefundedSaleSql($shown) . ')';
        $sql = "SELECT
                ref.{$lv['id']} AS id,
                ref.{$lv['name']} AS name,
                $country
                $revenueEvidence
                $region
                " . self::metricsSelect($sum) . ",
                $refunded AS refunded_sales
            FROM {$shown->table()} de
            {$ledger?->join}
            LEFT JOIN {$lv['table']} ref ON de.{$lv['id']} = ref.{$lv['id']}
            $countryJoin
            WHERE " . implode(' AND ', $where) . "
            GROUP BY $group
            HAVING $cost > 0 OR $leads > 0 OR $income > 0
            ORDER BY total_cost DESC, id ASC, city_region_id ASC
            LIMIT ?";
        $binds[] = self::GEO_MAX_LOCATIONS + 1;
        $types .= 'i';

        $located = $this->prepare($sql);
        $this->bind($located, $types, ...$binds);
        $this->execute($located, 'Geo query failed');
        $fetched = $this->fetchAll($located, 'Geo query failed');
        if (count($fetched) > self::GEO_MAX_LOCATIONS) {
            throw new ValidationException('Too many locations', ['level' => 'More than ' . self::GEO_MAX_LOCATIONS
                . " {$level} rows have cost or sales: narrow the window or the filters, or ask for a coarser level"]);
        }

        $regioned = $level === 'city' ? $this->geoCountriesWithRegions() : [];
        $rows = [];
        foreach ($fetched as $row) {
            $row = ResponseSanitizer::cleanRowFields($row, ['name', 'country_name', 'region_name']);
            $name = (string) $row['name'];
            $countryName = $row['country_name'] === null ? '' : trim((string) $row['country_name']);
            $regionName = $row['region_name'] === null ? '' : trim((string) $row['region_name']);
            $inRegion = in_array($regionName, self::GEO_UNPLACED_NAMES, true) ? $name : "$name, $regionName";
            $location = $level === 'country' || in_array($countryName, self::GEO_UNPLACED_NAMES, true)
                ? $name
                : "$inRegion, $countryName";
            $metrics = $this->rowMetrics($row);
            $refundedSales = $row['refunded_sales'];
            if (!is_int($refundedSales) && !(is_string($refundedSales) && is_numeric($refundedSales))
                || (float) $refundedSales < 0.0 || floor((float) $refundedSales) !== (float) $refundedSales) {
                throw new DatabaseException('Geo refunded sales is not a count');
            }
            $refundedSales = (int) $refundedSales;
            $regionId = $level === 'city' && $row['city_region_id'] !== null ? (int) $row['city_region_id'] : null;
            $rows[] = [
                'id' => (int) $row['id'],
                'name' => $name,
                'country_code' => $row['country_code'] === null ? null : strtoupper((string) $row['country_code']),
                'country_name' => $level === 'country' ? null : ($row['country_name'] === null ? null : $countryName),
                'region_id' => $regionId,
                'region_name' => $level === 'city' && $row['region_name'] !== null ? $regionName : null,
                'location' => $location,
                // One city row holds every city of its name in its country,
                // so with no region a list cannot say which.
                'ambiguous' => $level === 'city' && $regionId === null
                    && isset($regioned[strtoupper((string) $row['country_code'])]),
                'unverified_revenue' => (bool) $row['unverified_revenue'],
            ] + $metrics + [
                'refunded_sales' => $refundedSales,
                'kept_sales' => $metrics['total_leads'] - $refundedSales,
            ];
        }

        return $rows;
    }

    /**
     * The country codes (upper case) with a named region in the install's
     * location rows: a city there whose click carries no region may be any
     * city of its name. Location rows are the install's, not an account's.
     *
     * @return array<string, true>
     */
    private function geoCountriesWithRegions(): array
    {
        $unplaced = implode(', ', array_map(static fn (string $n): string => "'$n'", self::GEO_UNPLACED_NAMES));
        $stmt = $this->prepare("SELECT DISTINCT UPPER(c.country_code) AS country_code
            FROM 202_locations_region r
            JOIN 202_locations_country c ON c.country_id = r.main_country_id
            WHERE TRIM(r.region_name) NOT IN ($unplaced)");
        $this->execute($stmt, 'Geo region countries query failed');
        $out = [];
        foreach ($this->fetchAll($stmt, 'Geo region countries query failed') as $r) {
            $out[(string) $r['country_code']] = true;
        }

        return $out;
    }

    /**
     * What this report reads its money from beside the clicks (ReportMoney),
     * over the window its WHERE covers: the spend ledger's cost
     * (Prosper202\Spend\LedgerCost) and the income by currency
     * (Prosper202\DataEngine\ClickCurrencies). Null when neither has a part
     * there, and the report is then the statement it always was.
     *
     * @param array<string, mixed> $params already through rejectUnknown()
     */
    private function ledger(array $params, ShowRows $shown, ?string $timezone = null): ?ReportMoney
    {
        [$from, $to] = ReportFilter::bounds($params, fn (): string => $timezone ?? $this->accountTimezone());
        $conn = new Connection($this->db);
        $currency = $this->rowCurrency = $this->accountCurrency();

        return ReportMoney::of(
            $this->ledgerFor !== null
                ? ($this->ledgerFor)($from, $to)
                : LedgerCost::forReport($conn, $this->userId, $from, $to, $currency),
            ClickCurrencies::forReport($conn, $this->userId, $currency, $from, $to, $shown)
        );
    }

    /**
     * Every read of one answer from one snapshot: which currencies the
     * window holds is read before the figures it splits.
     *
     * @template T
     * @param callable(): T $read
     * @return T
     */
    private function atOneMoment(callable $read): mixed
    {
        return (new Connection($this->db))->atOneMoment($read);
    }

    /** The income's part of ledger() alone, for a read that costs nothing from the spend ledger. */
    private function currencies(array $params, ShowRows $shown, ?string $timezone = null): ?ClickCurrencies
    {
        [$from, $to] = ReportFilter::bounds($params, fn (): string => $timezone ?? $this->accountTimezone());

        return ClickCurrencies::forReport(new Connection($this->db), $this->userId, $this->accountCurrency(), $from, $to, $shown);
    }

    /** metricsSelect()'s sums as $ledger reads them; null (its own sums) when it has no part. */
    private static function summed(?ReportMoney $ledger): ?ReportSums
    {
        return $ledger?->sums();
    }

    /**
     * `spend_ledger` beside a report whose cost read the ledger: how far
     * its spend reaches and what it holds that no click carries. Nothing
     * when the ledger had no part.
     *
     * @return array<string, mixed>
     */
    private function ledgerMeta(?ReportMoney $ledger, ?string $timezone = null): array
    {
        $meta = $ledger?->spendMeta($timezone ?? $this->accountTimezone());

        return $meta === null ? [] : ['spend_ledger' => $meta];
    }

    /**
     * Every row of an executed statement; a false get_result() is an error,
     * never an empty answer (CLAUDE.md #1). Closes the statement.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchAll(\mysqli_stmt $stmt, string $message): array
    {
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            throw new DatabaseException($message);
        }
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();

        return $rows;
    }

    /**
     * The clicks $rest selects (its joins, WHERE and GROUP BY) added up, to
     * be read as `de`: $select, and the five sums every metric is made of.
     * Over the clicks themselves metricsSelect() repeats each SUM() in every
     * metric that uses it, and the server adds up every repeat. Income in
     * other currencies than the account's is added up beside them.
     */
    private static function summedClicks(?ReportMoney $ledger, ShowRows $shown, string $rest, string $select = ''): string
    {
        return "(SELECT $select
                    SUM(de.clicks) AS clicks, SUM(de.click_out) AS click_out, SUM(de.leads) AS leads,
                    SUM(" . ($ledger?->incomeSql() ?? 'de.income') . ") AS income,
                    SUM(" . ($ledger?->costSql() ?? 'de.cost') . ") AS cost" . ($ledger?->currencies?->columns() ?? '') . "
                FROM {$shown->table()} de
                {$ledger?->join}
                $rest) de";
    }

    /** metricsSelect()'s sums, read from summedClicks()'s columns: each as $form has it. */
    private static function readBack(?ReportMoney $ledger, string $form = 'de.%s'): ReportSums
    {
        $of = static fn (string $column): string => sprintf($form, $column);

        return new ReportSums($of, $ledger?->currencies, $of);
    }

    /**
     * METRIC_FIELDS as every report computes them, from the sums of five
     * 202_dataengine columns: SUM(de.<column>) by default, which is the text
     * the reports that spell it out hold (ReportMetricsAreOneFormulaTest), or
     * whatever $sum names as that sum, each alias then taking $prefix. Any
     * $sum is still the columns' DECIMAL sum, so the division and its
     * rounding are the database's.
     *
     * Where the window earned in other currencies too (ReportSums), income is
     * the account's currency's, each other currency's sums follow, and a
     * group holding an amount in one has no net, EPC or ROI: NULL, since
     * nothing here converts.
     *
     * @param ?callable(string): string $sum
     */
    private static function metricsSelect(?callable $sum = null, string $prefix = ''): string
    {
        $sum ??= static fn (string $column): string => "SUM(de.$column)";
        [$clicks, $out, $leads, $income, $cost] = array_map($sum, ['clicks', 'click_out', 'leads', 'income', 'cost']);
        $net = "$income - $cost";
        $epc = "CASE WHEN $clicks > 0 THEN $income / $clicks ELSE 0 END";
        $roi = "CASE WHEN $cost > 0 THEN ($income - $cost) / $cost * 100 ELSE 0 END";
        $others = '';
        if ($sum instanceof ReportSums) {
            [$net, $epc, $roi] = array_map($sum->inOneCurrency(...), [$net, $epc, $roi]);
            $others = $sum->otherColumns($prefix);
        }

        return "$clicks as {$prefix}total_clicks,
                $out as {$prefix}total_click_throughs,
                $leads as {$prefix}total_leads,
                $income as {$prefix}total_income,
                $cost as {$prefix}total_cost,
                $net as {$prefix}total_net,
                $epc as {$prefix}epc,
                CASE WHEN $clicks > 0 THEN $cost / $clicks ELSE 0 END as {$prefix}avg_cpc,
                CASE WHEN $out > 0 THEN $leads / $out * 100 ELSE 0 END as {$prefix}conv_rate,
                $roi as {$prefix}roi,
                CASE WHEN $leads > 0 THEN $cost / $leads ELSE 0 END as {$prefix}cpa$others";
    }

    /**
     * The metric columns as every report serves them: counts as integers,
     * money and ratios as numbers, never the numeric strings MySQL hands
     * back for a SUM or a DECIMAL. A missing or NULL metric is 0 (a SUM over
     * no rows); anything that is not a number is an error, not a 0.
     *
     * Income is in the account's currency. A row that earned in another too
     * lists it as `other_currencies`, and its net, EPC and ROI are null where
     * that is an amount: the figure would subtract across currencies.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function typedMetrics(array $row): array
    {
        $out = [];
        $others = ClickCurrencies::others($row);
        $mixed = ClickCurrencies::hasMoney($others);
        foreach (self::METRIC_FIELDS as $field) {
            $value = $row[$field] ?? 0;
            if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
                throw new DatabaseException("Report metric $field is not a number");
            }
            $out[$field] = in_array($field, self::INTEGER_METRIC_FIELDS, true) ? (int) $value : (float) $value;
            if ($mixed && in_array($field, self::ONE_CURRENCY_METRIC_FIELDS, true)) {
                $out[$field] = null;
            }
        }

        return $others === [] ? $out : $out + ['other_currencies' => RevenueCurrencies::forAnswer($others)];
    }

    /**
     * typedMetrics() as a report's row states them: with the currency its
     * money is in, the account's.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function rowMetrics(array $row): array
    {
        $metrics = self::typedMetrics($row);
        $others = array_splice($metrics, count(self::METRIC_FIELDS));

        return $metrics + ['currency' => $this->rowCurrency ??= $this->accountCurrency()] + $others;
    }

    /** A sort by a metric that can be NULL puts those rows last, either way, when the window has other currencies. */
    private static function metricOrder(?ReportSums $sums, string $field, string $dir): string
    {
        // By the condition itself: MariaDB refuses an aggregate's alias inside an ORDER BY expression.
        $null = in_array($field, self::ONE_CURRENCY_METRIC_FIELDS, true) ? $sums?->mixedSql() : null;

        return ($null === null ? '' : "$null, ") . "$field $dir";
    }

    /**
     * The account's rows, narrowed by the window and the filters.
     *
     * @param ?string $timezone the account's timezone when the caller has
     *   already read it; otherwise it is read only if a bound needs it
     * @return array{0: list<string>, 1: list<int|string>, 2: string, 3: ShowRows} WHERE terms, binds, bind types,
     *   and what the report reads as 202_dataengine `de`
     */
    private function filtered(array $params, ?string $timezone = null): array
    {
        $where = ['de.user_id = ?'];
        $binds = [$this->userId];
        $types = 'i';
        ReportFilter::apply(
            $params,
            fn (): string => $timezone ?? $this->accountTimezone(),
            $where,
            $binds,
            $types
        );
        $shown = ShowRows::of(new Connection($this->db), $this->userId, ReportFilter::shows($params));

        return [$where, $binds, $types, $shown];
    }

    /**
     * A sort column from the list; '' or absent is the default. Anything
     * else is a 422 naming the valid ones: an unknown breakdown sort used to
     * become total_clicks without a word, so `sort=cpa` came back ranked by
     * clicks and read as ranked by CPA.
     *
     * @param list<string> $allowed
     */
    private static function sortField(array $params, string $default, array $allowed): string
    {
        $sort = $params['sort'] ?? '';
        if ($sort === '') {
            return $default;
        }
        if (!is_string($sort) || !in_array($sort, $allowed, true)) {
            throw new ValidationException('Invalid sort field', ['sort' => 'Valid values: ' . implode(', ', $allowed)]);
        }

        return $sort;
    }

    /** ASC or DESC, either case; '' or absent is the default. */
    private static function sortDirection(array $params, string $default): string
    {
        $dir = $params['sort_dir'] ?? '';
        if ($dir === '') {
            return $default;
        }
        $dir = is_string($dir) ? strtoupper($dir) : '';
        if ($dir !== 'ASC' && $dir !== 'DESC') {
            throw new ValidationException('Invalid sort_dir', ['sort_dir' => 'Valid values: ASC, DESC']);
        }

        return $dir;
    }

    /**
     * A paging number in [$min, $max]; '' or absent is the default. A value
     * out of range is refused rather than clamped: limit=1000 came back as
     * 500 rows that read as all of them.
     */
    private static function wholeNumber(
        array $params,
        string $name,
        int $default,
        int $min,
        int $max,
        string $what
    ): int {
        $value = $params[$name] ?? '';
        if ($value === '') {
            return $default;
        }
        $text = is_int($value) ? (string) $value : (is_string($value) ? $value : '');
        if (preg_match('/^[0-9]{1,18}$/D', $text) !== 1 || (int) $text < $min || (int) $text > $max) {
            $range = $max === PHP_INT_MAX ? "$min or more" : "$min to $max";
            throw new ValidationException('Invalid ' . $name, [$name => "A whole number, $range: $what"]);
        }

        return (int) $text;
    }

    private function zeroPartRow(string $keyName, int $keyValue): array
    {
        return [$keyName => $keyValue] + $this->rowMetrics([]);
    }

    private function hydratePartRow(string $keyName, int $keyValue, array $row): array
    {
        return [$keyName => $keyValue] + $this->rowMetrics($row);
    }

    private function sortPartRows(array &$rows, string $keyName, string $sortBy, string $sortDir): void
    {
        usort($rows, function (array $a, array $b) use ($keyName, $sortBy, $sortDir): int {
            if ($sortBy === $keyName) {
                $cmp = ((int)$a[$keyName]) <=> ((int)$b[$keyName]);
                return $sortDir === 'DESC' ? -$cmp : $cmp;
            }

            // A figure that is null (another currency's money) is last either way.
            $none = ($a[$sortBy] === null) <=> ($b[$sortBy] === null);
            if ($none !== 0) {
                return $none;
            }
            $cmp = ((float)$a[$sortBy]) <=> ((float)$b[$sortBy]);
            if ($cmp !== 0) {
                return $sortDir === 'DESC' ? -$cmp : $cmp;
            }

            return ((int)$a[$keyName]) <=> ((int)$b[$keyName]);
        });
    }
}
