<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\PageRows;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\ReportFilter;
use Api\V3\Support\StatementHelpers;
use Prosper202\Click\AgentCatalog;
use Prosper202\Click\ClickDeletion;
use Prosper202\Click\ClickDeletionConflict;
use Prosper202\Click\ClickDeletionRefused;
use Prosper202\Click\ClickId;
use Prosper202\Click\ClickRetention;
use Prosper202\Conversion\BatchInterrupted;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ShowRows;

class ClicksController
{
    use StatementHelpers;
    use AccountTimezone;

    /**
     * What a click is served with: its ids, and the values the Visitors page
     * (tracking202/ajax/click_history.php) shows for them — the campaign,
     * traffic source, landing page and text ad by name, the visitor's IP,
     * keyword, device and location, and the referrer, landing and outbound
     * URLs; and the ad platforms' click ids the click arrived with, as the
     * Visitors download lists them (detailColumns()). The list and the
     * single click share it, so the two cannot drift. A name is joined only
     * when the record is the click's own account's. An IPv6 address is decoded from its 202_ips_v6 row, as
     * Prosper202\DataEngine\IpAddressSql reads it for the Visitors page:
     * served raw it was that row's id ("1").
     */
    private const DETAIL_COLUMNS = '
                c.click_id, c.aff_campaign_id, c.ppc_account_id, c.landing_page_id,
                c.click_cpc, c.click_payout, c.click_lead, c.click_filtered,
                c.click_bot, c.click_alp, c.click_time,
                crot.rotator_id, crot.rule_id, crot.rule_redirect_id,
                cr.click_id_public, cr.click_cloaking, cr.click_in, cr.click_out,
                ca.text_ad_id, ca.keyword_id, ca.ip_id, ca.country_id, ca.region_id, ca.city_id,
                ca.platform_id, ca.browser_id, ca.device_id, ca.isp_id,
                ac.aff_campaign_name, pa.ppc_account_name, pn.ppc_network_name,
                lp.landing_page_nickname, ta.text_ad_name,
                CASE WHEN ip.ip_address REGEXP \'^[0-9]+$\' THEN INET6_NTOA(ip6.ip_address) ELSE ip.ip_address END AS ip_address,
                kw.keyword,
                lc.country_name, lc.country_code, lr.region_name, lci.city_name, li.isp_name,
                p.platform_name, b.browser_name, dm.device_name, dt.type_name AS device_type,
                su_ref.site_url_address AS referer, su_lp.site_url_address AS landing,
                su_out.site_url_address AS outbound,
                cfr.filter_reason, cfr.entry_id AS filter_entry_id,
                cag.agent_id, cag.proof AS agent_proof';

    /** What DETAIL_COLUMNS and DETAIL_JOINS read of the click itself. */
    private const CLICK_COLUMNS = 'c.click_id, c.user_id, c.aff_campaign_id, c.ppc_account_id, c.landing_page_id,
                c.click_cpc, c.click_payout, c.click_lead, c.click_filtered, c.click_bot, c.click_alp, c.click_time';

    private const DETAIL_JOINS = '
            LEFT JOIN 202_clicks_record cr ON c.click_id = cr.click_id
            LEFT JOIN 202_clicks_rotator crot ON c.click_id = crot.click_id
            LEFT JOIN 202_clicks_advance ca ON c.click_id = ca.click_id
            LEFT JOIN 202_clicks_site cs ON c.click_id = cs.click_id
            LEFT JOIN 202_aff_campaigns ac ON c.aff_campaign_id = ac.aff_campaign_id AND ac.user_id = c.user_id
            LEFT JOIN 202_ppc_accounts pa ON c.ppc_account_id = pa.ppc_account_id AND pa.user_id = c.user_id
            LEFT JOIN 202_ppc_networks pn ON pa.ppc_network_id = pn.ppc_network_id AND pn.user_id = c.user_id
            LEFT JOIN 202_landing_pages lp ON c.landing_page_id = lp.landing_page_id AND lp.user_id = c.user_id
            LEFT JOIN 202_text_ads ta ON ca.text_ad_id = ta.text_ad_id AND ta.user_id = c.user_id
            LEFT JOIN 202_ips ip ON ca.ip_id = ip.ip_id
            LEFT JOIN 202_ips_v6 ip6 ON (ip.ip_address REGEXP \'^[0-9]+$\' AND ip6.ip_id = CAST(ip.ip_address AS UNSIGNED))
            LEFT JOIN 202_keywords kw ON ca.keyword_id = kw.keyword_id
            LEFT JOIN 202_locations_country lc ON ca.country_id = lc.country_id
            LEFT JOIN 202_locations_region lr ON ca.region_id = lr.region_id
            LEFT JOIN 202_locations_city lci ON ca.city_id = lci.city_id
            LEFT JOIN 202_locations_isp li ON ca.isp_id = li.isp_id
            LEFT JOIN 202_platforms p ON ca.platform_id = p.platform_id
            LEFT JOIN 202_browsers b ON ca.browser_id = b.browser_id
            LEFT JOIN 202_device_models dm ON ca.device_id = dm.device_id
            LEFT JOIN 202_device_types dt ON dm.device_type = dt.type_id
            LEFT JOIN 202_site_urls su_ref ON cs.click_referer_site_url_id = su_ref.site_url_id
            LEFT JOIN 202_site_urls su_lp ON cs.click_landing_site_url_id = su_lp.site_url_id
            LEFT JOIN 202_site_urls su_out ON cs.click_outbound_site_url_id = su_out.site_url_id
            LEFT JOIN 202_clicks_filter_reason cfr ON c.click_id = cfr.click_id
            LEFT JOIN 202_click_agents cag ON c.click_id = cag.click_id';

    /**
     * Values the visitor (or the visitor's browser) wrote: stripped of
     * control and bidi characters and capped before they are served.
     */
    private const VISITOR_FIELDS = [
        'keyword', 'ip_address', 'referer', 'landing', 'outbound',
        'country_name', 'region_name', 'city_name', 'isp_name',
        'platform_name', 'browser_name', 'device_name', 'device_type',
    ];

    /**
     * The Visitors page's filters, through the reports' one parser
     * (ReportFilter): its logical columns on a click row and the joins in
     * FILTER_JOINS. Every filter the Analyze pages have is served here.
     */
    private const FILTER_COLUMNS = [
        'click_time'                => 'c.click_time',
        'aff_campaign_id'           => 'c.aff_campaign_id',
        'aff_network_id'            => 'ac.aff_network_id',
        'ppc_account_id'            => 'c.ppc_account_id',
        'ppc_network_id'            => 'pa.ppc_network_id',
        'landing_page_id'           => 'c.landing_page_id',
        'country_id'                => 'ca.country_id',
        'text_ad_id'                => 'ca.text_ad_id',
        'region_id'                 => 'ca.region_id',
        'isp_id'                    => 'ca.isp_id',
        'browser_id'                => 'ca.browser_id',
        'platform_id'               => 'ca.platform_id',
        'device_id'                 => 'ca.device_id',
        'click_filtered'            => 'c.click_filtered',
        'click_bot'                 => 'c.click_bot',
        'click_lead'                => 'c.click_lead',
        'keyword_id'                => 'ca.keyword_id',
        'ip_id'                     => 'ca.ip_id',
        'click_referer_site_url_id' => 'cs.click_referer_site_url_id',
        'click_id'                  => 'c.click_id',
        'user_id'                   => 'c.user_id',
    ];

    /** What the count needs for the filters' columns (DETAIL_JOINS has them too). */
    private const FILTER_JOINS = '
            LEFT JOIN 202_clicks_advance ca ON c.click_id = ca.click_id
            LEFT JOIN 202_clicks_site cs ON c.click_id = cs.click_id
            LEFT JOIN 202_aff_campaigns ac ON c.aff_campaign_id = ac.aff_campaign_id AND ac.user_id = c.user_id
            LEFT JOIN 202_ppc_accounts pa ON c.ppc_account_id = pa.ppc_account_id AND pa.user_id = c.user_id';

    /** The count's join for a filter_reason filter, made only when one is asked. */
    private const REASON_JOIN = '
            LEFT JOIN 202_clicks_filter_reason cfr ON c.click_id = cfr.click_id';

    /** Parameters of the list beyond ReportFilter's window and filters. */
    /** The list's filters besides ReportFilter's, which POST /clicks/delete's filter takes too. */
    private const CLICK_FILTER_PARAMS = ['click_lead', 'click_bot', 'filter_reason'];

    private const LIST_PARAMS = ['limit', 'offset', ...self::CLICK_FILTER_PARAMS];

    /**
     * What `filter_reason` answers and the list filters by: the recorded
     * reasons (ClickFilterVerdict::STORED_REASONS), `bot` for a click the bot
     * detector filtered (202_clicks.click_bot, on every click), and, as a
     * filter only, `not_recorded` for a filtered click with neither (one
     * recorded before 1.9.79).
     */
    public const FILTER_REASONS = [
        \Prosper202\Click\Filter\ClickFilterVerdict::SIGN_IN_ADDRESS,
        \Prosper202\Click\Filter\ClickFilterVerdict::CRAWLER_RANGE,
        \Prosper202\Click\Filter\ClickFilterVerdict::REPEAT_VISIT,
        \Prosper202\Click\Filter\ClickFilterVerdict::FILTER_LIST,
        \Prosper202\Click\Filter\ClickFilterVerdict::FRAUD_SCORE,
        'bot',
        'not_recorded',
    ];

    public const MAX_LIMIT = 500;

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
    }

    /**
     * Every parameter GET /clicks takes: the window, the Visitors page's
     * filters, paging, and the lead and bot switches.
     *
     * @return list<string>
     */
    public static function listParams(): array
    {
        return [...ReportFilter::params(self::FILTER_COLUMNS), ...self::LIST_PARAMS];
    }

    public function list(array $params): array
    {
        // A misspelt or malformed filter is refused by name, never ignored:
        // ignored, the list answers for every click while reading as the
        // filtered one (CLAUDE.md #4). The same for a limit or offset out of
        // range, which were clamped.
        ReportFilter::rejectUnknown($params, self::listParams());
        $limit = self::wholeNumber($params, 'limit', 50, 1, self::MAX_LIMIT);
        $offset = self::wholeNumber($params, 'offset', 0, 0, PHP_INT_MAX);

        ['where' => $where, 'binds' => $binds, 'types' => $types, 'joins' => $joins] = $this->selection($params);
        // The account's condition, the first, is written in each statement.
        $filters = implode(' AND ', array_slice($where, 1) ?: ['1 = 1']);
        $joins = self::joinsRead($joins, $filters);
        $stmt = $this->prepare("SELECT COUNT(*) as total FROM 202_clicks c $joins WHERE c.user_id = ? AND $filters");
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Count query failed');
        $total = (int)$this->resultOf($stmt, 'Count query failed')->fetch_assoc()['total'];
        $stmt->close();

        // Only for a page in the newer half of the matches: finding the time
        // of a later one reads about as much as sorting them all.
        $fetch = PageRows::fetchLimit($limit);
        $from = ($offset + $fetch) * 2 <= $total
            ? $this->lastClickTime($joins, $filters, $types, $binds, $offset + $fetch)
            : null;
        $page = $this->page($joins, $filters, $types, $binds, $fetch, $offset, $from);
        if ($from !== null && count($page) < $fetch) {
            // Clicks left the list since that time was read.
            $page = $this->page($joins, $filters, $types, $binds, $fetch, $offset, null);
        }

        $rows = [];
        foreach ($page as $row) {
            // Resolved names derive from the visitor (user agent, IP): strip
            // control/bidi characters and cap length before serving them.
            $rows[] = self::adClickIds(
                self::numbers(\Api\V3\Support\ResponseSanitizer::cleanRowFields($row, self::VISITOR_FIELDS))
            );
        }
        [$rows, $truncated] = PageRows::cut($rows, $limit);

        return [
            'data' => $rows,
            'truncated' => $truncated,
            'pagination' => ['total' => $total, 'limit' => $limit, 'offset' => $offset],
        ];
    }

    /**
     * The account's clicks the Visitors page's filters select: the WHERE
     * GET /clicks counts and lists by, and the joins its count needs. POST
     * /clicks/delete selects by the same rule, so what it deletes is what
     * the list shows for the same filters. With $forDeletion, `window`
     * counts the conditions the window added and `narrowing` those the
     * other filters added (a filter of 0 adds none); without, both are 0.
     *
     * @param array<string, mixed> $params
     * @return array{where: list<string>, binds: list<mixed>, types: string, joins: string, window: int, narrowing: int}
     */
    private function selection(array $params, bool $forDeletion = false): array
    {
        $where = ['c.user_id = ?'];
        $binds = [$this->userId];
        $types = 'i';

        $timezone = fn (): string => $this->accountTimezone();
        $windowWhere = [];
        $windowBinds = [];
        $windowTypes = '';
        if ($forDeletion) {
            ReportFilter::apply(array_intersect_key($params, array_flip(ReportFilter::WINDOW)), $timezone, $windowWhere, $windowBinds, $windowTypes, self::FILTER_COLUMNS);
        }
        // A deletion rechecks the joined credit with the outer locking read.
        // A nested membership query could still read the ledger's earlier snapshot.
        $joinPublisher = $forDeletion && ($params['publisher_id'] ?? '') !== '';
        // So does whether the click is a repeat visit.
        $shown = ShowRows::of(new Connection($this->db), $this->userId, ReportFilter::shows($params));
        ReportFilter::apply(
            $params,
            $timezone,
            $where,
            $binds,
            $types,
            ['click_filtered' => $forDeletion ? $shown->clickFilteredJoined('c') : $shown->clickFiltered('c')] + self::FILTER_COLUMNS,
            $joinPublisher ? 'credit.publisher_user_id' : null
        );

        foreach (['click_lead', 'click_bot'] as $flag) {
            if (array_key_exists($flag, $params)) {
                $value = $params[$flag];
                if ($value !== '0' && $value !== '1' && $value !== 0 && $value !== 1) {
                    throw new ValidationException('Invalid ' . $flag, [$flag => 'Must be 0 or 1']);
                }
                $where[] = "c.$flag = ?";
                $binds[] = (int) $value;
                $types .= 'i';
            }
        }

        if (array_key_exists('filter_reason', $params)) {
            $reason = $params['filter_reason'];
            if (!is_string($reason) || !in_array($reason, self::FILTER_REASONS, true)) {
                throw new ValidationException('Invalid filter_reason', [
                    'filter_reason' => 'Must be one of ' . implode(', ', self::FILTER_REASONS),
                ]);
            }
            $where[] = 'c.click_filtered = 1';
            if ($reason === 'bot') {
                $where[] = 'c.click_bot = 1';
            } elseif ($reason === 'not_recorded') {
                $where[] = "c.click_bot = 0 AND (cfr.click_id IS NULL OR cfr.filter_reason = '"
                    . \Prosper202\Click\Filter\ClickFilterVerdict::NOT_RECORDED . "')";
            } else {
                $where[] = 'c.click_bot = 0 AND cfr.filter_reason = ?';
                $binds[] = $reason;
                $types .= 's';
            }
        }

        return [
            'where' => $where,
            'binds' => $binds,
            'types' => $types,
            'joins' => self::FILTER_JOINS
                . (array_key_exists('filter_reason', $params) ? self::REASON_JOIN : '')
                . ($joinPublisher ? ' LEFT JOIN 202_clicks_publisher credit ON credit.click_id = c.click_id' : '')
                . ($forDeletion ? ' ' . $shown->columnJoin('c') : ''),
            'window' => count($windowWhere),
            'narrowing' => $forDeletion
                ? count($where) - 1 - count($windowWhere) - ReportFilter::unrestrictedChoiceCount($params)
                : 0,
        ];
    }

    /**
     * The oldest click_time among the newest $count matches; null when there
     * are none. With it a page sorts only the clicks since then:
     * user_click_time has no click_id, so ordering by both sorts every match.
     *
     * @param list<mixed> $binds the account first, then the filters'
     */
    private function lastClickTime(string $joins, string $filters, string $types, array $binds, int $count): ?int
    {
        $newest = self::newestSql('c.click_time', $joins, $filters, 'c.click_time DESC');
        $stmt = $this->prepare("SELECT MIN(n.click_time) AS click_time FROM ($newest LIMIT ?) n");
        $this->bind($stmt, $types . 'i', ...[...$binds, $count]);
        $this->execute($stmt, 'List query failed');
        $row = $this->resultOf($stmt, 'List query failed')->fetch_assoc();
        $stmt->close();

        return isset($row['click_time']) ? (int) $row['click_time'] : null;
    }

    /** The account's clicks the filters match, in $order; the account is the first value bound. */
    private static function newestSql(string $columns, string $joins, string $filters, string $order): string
    {
        return "SELECT $columns FROM 202_clicks c $joins
            WHERE c.user_id = ? AND $filters
            ORDER BY $order";
    }

    /**
     * One page of the matches, newest first, from the click_time $from on.
     * The page is cut before its names are read: joined first, every matching
     * click was looked up in all of DETAIL_JOINS, then sorted and dropped.
     * Each join is on a unique key, so none adds a row.
     *
     * @param list<mixed> $binds the account first, then the filters'
     * @return list<array<string, mixed>>
     */
    private function page(
        string $joins,
        string $filters,
        string $types,
        array $binds,
        int $limit,
        int $offset,
        ?int $from
    ): array {
        if ($from !== null) {
            $filters .= ' AND c.click_time >= ?';
            $types .= 'i';
            $binds[] = $from;
        }
        $newest = self::newestSql(self::CLICK_COLUMNS, $joins, $filters, 'c.click_time DESC, c.click_id DESC');
        $stmt = $this->prepare('SELECT ' . self::detailColumns() . "
            FROM ($newest LIMIT ? OFFSET ?) c " . self::DETAIL_JOINS . '
            ORDER BY c.click_time DESC, c.click_id DESC');
        $this->bind($stmt, $types . 'ii', ...[...$binds, $limit, $offset]);
        $this->execute($stmt, 'List query failed');
        $rows = $this->resultOf($stmt, 'List query failed')->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return $rows;
    }

    /**
     * The joins, one to a line, whose alias $where names. Each is on a unique
     * key, so the rest change nothing but the time taken: without MariaDB's
     * table elimination, a lookup in each for every click.
     */
    private static function joinsRead(string $joins, string $where): string
    {
        return implode("\n", array_filter(
            explode("\n", $joins),
            static fn (string $join): bool => preg_match('/ (\w+) ON /', $join, $alias) === 1
                && str_contains($where, "$alias[1].")
        ));
    }

    /**
     * DETAIL_COLUMNS and each ad click id, one value per click
     * (AdClickIdColumns::sql()), never a join to 202_google: that repeats a
     * click once for each of its rows there, past the list's count and
     * through its page.
     */
    private static function detailColumns(): string
    {
        $ids = [];
        foreach (array_keys(\Prosper202\Click\ClickRecord::AD_CLICK_IDS) as $id) {
            $ids[] = \Prosper202\Click\AdClickIdColumns::sql($id, 'c.click_id') . ' AS ' . $id;
        }

        return self::DETAIL_COLUMNS . ', ' . implode(', ', $ids);
    }

    /**
     * The click's money as numbers: click_cpc and click_payout are DECIMAL
     * columns, which mysqli hands back as strings ("12.50000") beside ids
     * that are numbers. Its rotator, rule and redirect are the click's
     * 202_clicks_rotator row: 202_clicks.rule_id holds the redirect's id, not
     * the rule's, and 202_clicks.rotator_id is set only by rtr.php, so a
     * landing page's offer rotator's clicks read as no rotator.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function numbers(array $row): array
    {
        foreach (['click_cpc', 'click_payout'] as $money) {
            if (isset($row[$money]) && is_string($row[$money]) && is_numeric($row[$money])) {
                $row[$money] = (float) $row[$money];
            }
        }
        $row = self::agent(self::filterReason($row));
        // One "none": a click no rotator routed has no 202_clicks_rotator row
        // (null), and a rotator's default is stored as rule 0 and redirect 0.
        foreach (['rotator_id', 'rule_id', 'rule_redirect_id'] as $id) {
            if (array_key_exists($id, $row) && ($row[$id] === null || (int) $row[$id] === 0)) {
                $row[$id] = null;
            } elseif (array_key_exists($id, $row)) {
                $row[$id] = (int) $row[$id];
            }
        }

        return $row;
    }

    /**
     * Why a filtered click is filtered: `bot` for the bot detector's (the
     * click's own flag), the recorded reason, or null for a click filtered
     * before reasons were recorded; null for a counted click.
     * filter_entry_id is the list entry of a `filter_list` click, else null.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function filterReason(array $row): array
    {
        $stored = $row['filter_reason'] ?? null;
        $entry = $row['filter_entry_id'] ?? null;
        $row['filter_reason'] = null;
        $row['filter_entry_id'] = null;
        if ((string) ($row['click_filtered'] ?? '0') !== '1') {
            return $row;
        }
        if ((string) ($row['click_bot'] ?? '0') === '1') {
            $row['filter_reason'] = 'bot';

            return $row;
        }
        // The marker stands for a reason nothing recorded.
        if ($stored === null || $stored === \Prosper202\Click\Filter\ClickFilterVerdict::NOT_RECORDED) {
            return $row;
        }
        if (!in_array($stored, \Prosper202\Click\Filter\ClickFilterVerdict::STORED_REASONS, true)) {
            throw new \UnexpectedValueException('Click ' . (string) ($row['click_id'] ?? '?')
                . "'s filter reason is stored as an unknown value");
        }
        $row['filter_reason'] = $stored;
        if ($stored === \Prosper202\Click\Filter\ClickFilterVerdict::FILTER_LIST && (int) $entry > 0) {
            $row['filter_entry_id'] = (int) $entry;
        }

        return $row;
    }

    /**
     * The AI agent the click came from (Prosper202\Click\AgentCatalog): its
     * id, name, kind and proof (`declared` or `verified`), all null for a
     * click from none.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function agent(array $row): array
    {
        $id = $row['agent_id'] ?? null;
        $proof = $row['agent_proof'] ?? null;
        $none = ['agent_id' => null, 'agent' => null, 'agent_kind' => null, 'agent_proof' => null];
        if ($id === null) {
            return array_merge($row, $none);
        }
        $name = AgentCatalog::name((int) $id);
        $proven = AgentCatalog::PROOFS[(int) $proof] ?? null;
        if ($name === null || $proven === null) {
            throw new \UnexpectedValueException('Click ' . (string) ($row['click_id'] ?? '?')
                . "'s agent is stored as an unknown value");
        }

        return array_merge($row, [
            'agent_id' => (int) $id, 'agent' => $name,
            'agent_kind' => AgentCatalog::kind((int) $id), 'agent_proof' => $proven,
        ]);
    }

    /** A whole number from $min to $max, or the default when absent; anything else is refused. */
    private static function wholeNumber(array $params, string $name, int $default, int $min, int $max): int
    {
        if (!array_key_exists($name, $params) || $params[$name] === '') {
            return $default;
        }
        $value = $params[$name];
        $text = is_int($value) ? (string) $value : (is_string($value) ? $value : '');
        if (preg_match('/^[0-9]{1,18}$/D', $text) !== 1 || (int) $text < $min || (int) $text > $max) {
            $range = $max === PHP_INT_MAX ? "$min or more" : "$min to $max";
            throw new ValidationException('Invalid ' . $name, [$name => "A whole number, $range"]);
        }

        return (int) $text;
    }

    /**
     * A redirector re-click gives the click a second 202_clicks row, at the
     * new visit's time; the click as it is now is its latest row, the one its
     * rotator route, redirect URL and cl.php link are. The list shows each.
     * Two rows in one second (written before 1.9.79) share a time, and the
     * table has nothing else to order them by: the one on the route the click
     * holds now (202_clicks_rotator) is the latest.
     */
    public function get(int $id): array
    {
        $sql = 'SELECT ' . self::detailColumns() . ',
                c.user_id, cr.click_reviewed, ct.c1_id, ct.c2_id, ct.c3_id, ct.c4_id,
                t1.c1, t2.c2, t3.c3, t4.c4
            FROM 202_clicks c ' . self::DETAIL_JOINS . '
            LEFT JOIN 202_clicks_tracking ct ON c.click_id = ct.click_id
            LEFT JOIN 202_tracking_c1 t1 ON ct.c1_id = t1.c1_id
            LEFT JOIN 202_tracking_c2 t2 ON ct.c2_id = t2.c2_id
            LEFT JOIN 202_tracking_c3 t3 ON ct.c3_id = t3.c3_id
            LEFT JOIN 202_tracking_c4 t4 ON ct.c4_id = t4.c4_id
            WHERE c.click_id = ? AND c.user_id = ?
            ' . \Prosper202\Click\LatestVisit::orderBy('c', 'crot') . '
            LIMIT 1';

        $stmt = $this->prepare($sql);
        $this->bind($stmt, 'ii', $id, $this->userId);
        $this->execute($stmt, 'Query failed');
        $row = $this->resultOf($stmt, 'Query failed')->fetch_assoc();
        $stmt->close();

        if (!$row) {
            throw new NotFoundException('Click not found');
        }

        // Resolved names derive from the visitor (user agent, IP): strip
        // control/bidi characters and cap length before serving them.
        $row = \Api\V3\Support\ResponseSanitizer::cleanRowFields($row, [...self::VISITOR_FIELDS, 'c1', 'c2', 'c3', 'c4']);

        return ['data' => self::adClickIds(self::numbers($row))];
    }

    /**
     * The ad platforms' click ids (ClickRecord::AD_CLICK_IDS), null for
     * none: a click stored without one has '', and a redirector's click no
     * 202_google row at all. The visitor wrote them, so they are cleaned as
     * the other visitor fields are, but capped at the widest column's width
     * rather than 512 characters, so no id the click kept is cut on the way
     * out.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function adClickIds(array $row): array
    {
        $names = array_keys(\Prosper202\Click\ClickRecord::AD_CLICK_IDS);
        $row = \Api\V3\Support\ResponseSanitizer::cleanRowFields(
            $row,
            $names,
            max(\Prosper202\Click\ClickRecord::AD_CLICK_IDS)
        );
        foreach ($names as $name) {
            if (array_key_exists($name, $row) && ($row[$name] === null || $row[$name] === '')) {
                $row[$name] = null;
            }
        }

        return $row;
    }

    /**
     * POST /clicks/{id}/not-fraud: IPQualityScore's verdict on the click
     * was wrong (Prosper202\Fraud\FraudVerdictUndo, which Visitors' Not
     * fraud button runs too). 404 for a click that is not the caller's or
     * was not filtered for its fraud score.
     *
     * @param array<array-key, mixed> $payload the body, as decoded
     * @return array{data: array<string, mixed>}
     */
    public function notFraud(int $id, array $payload): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, [], 'a not-fraud request');
        try {
            $undone = (new \Prosper202\Fraud\FraudVerdictUndo(new \Prosper202\Database\Connection($this->db)))->undo($this->userId, $id);
        } catch (\Throwable $e) {
            // Clicks before the failing one may count again already; a repeat takes up where this stopped.
            throw new DatabaseException('Counting the click again failed part way; send the request again', $e);
        }
        if ($undone === null) {
            throw new NotFoundException('No click ' . $id . ' of yours is filtered for its fraud score (filter_reason fraud_score)');
        }

        return ['data' => [
            'click_id' => $id,
            'ip_address' => $undone['address'],
            'clicks_counted' => $undone['clicks'],
            'more_clicks_filtered' => $undone['more'],
            'address_always_counted' => $undone['exempted'],
            'note' => $undone['exempted']
                ? 'The address is on the click filter list as always count, so it is not scored again.'
                : ucfirst((string) $undone['exempt_problem']) . '.',
        ]];
    }

    /**
     * GET /clicks/{id}/conversions: every conversion row of the click, with
     * whether it counts toward the click's value and why not when it does
     * not, and the click's value from its rows beside the figure the
     * reports show (ClickBreakdown). All rows, deleted and superseded ones
     * included, oldest first; a click's rows are few, so it is not paged.
     */
    public function conversions(int $id): array
    {
        $conn = new \Prosper202\Database\Connection($this->db);
        try {
            $breakdown = (new \Prosper202\Conversion\Ledger\ClickBreakdown($conn))->forClick($id, $this->userId);
            $ad = $breakdown === null ? null : (\Prosper202\Spend\ClickAds::of($conn, $this->userId, [$id])[$id] ?? null);
        } catch (\Prosper202\Conversion\Ledger\LedgerIntegrityException $e) {
            // A row the ledger cannot read (an unknown source, a corrupt
            // amount) makes the click's value unexplainable: say which row,
            // never serve a breakdown that silently leaves it out.
            throw new \Api\V3\HttpException('The click\'s conversions cannot be explained: ' . $e->getMessage(), 500, $e);
        } catch (\Prosper202\Database\Exceptions\QueryException $e) {
            throw new DatabaseException('Reading the click\'s conversions failed', $e);
        }
        if ($breakdown === null) {
            throw new NotFoundException('Click not found');
        }

        // The ledger's amounts are exact decimal strings (Amount); the API
        // answers numbers, as GET /clicks does for the same click's figures.
        $rows = array_map(static function (array $row): array {
            foreach (['amount', 'stated_amount'] as $money) {
                if (isset($row[$money]) && is_numeric($row[$money])) {
                    $row[$money] = (float) $row[$money];
                }
            }

            return $row;
        }, $breakdown['rows']);
        $click = $breakdown['click'];
        $click['ad_id'] = $ad;
        foreach (['click_payout', 'ledger_value'] as $money) {
            if (isset($click[$money]) && is_numeric($click[$money])) {
                $click[$money] = (float) $click[$money];
            }
        }

        return ['data' => $rows, 'click' => $click];
    }


    // ─── POST /clicks/delete ────────────────────────────────────────────

    /** What POST /clicks/delete takes in its body. */
    public const DELETE_FIELDS = ['click_ids', 'filter', 'expect_clicks', 'through_click_id', 'selection_hash'];

    private const DELETE_NOTE = 'A click is deleted with all its visits. Reports leave the deleted clicks, conversions and goal'
        . ' outcomes out once the data engine has rebuilt the hours they were in (its cron job).';

    /**
     * Delete clicks of the account with everything they produced
     * (Prosper202\Click\ClickDeletion), named by `click_ids` or selected by
     * `filter`, GET /clicks's filters, which must hold a window and at least
     * one other filter. `?dry_run=1` answers what would be deleted and
     * writes nothing. A filter's delete carries the dry run's `matching` and
     * `through_click_id` and `selection_hash` back as confirmation. The
     * delete acts on the same sorted click IDs the preview listed.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function delete(array $payload, bool $dryRun): array
    {
        PayloadKeys::refuseUnknown($payload, self::DELETE_FIELDS, 'a click deletion', [
            'dry_run' => 'goes in the query string, not the body: POST /clicks/delete?dry_run=1 previews; without it the request deletes',
        ]);
        $hasIds = array_key_exists('click_ids', $payload);
        $hasFilter = array_key_exists('filter', $payload);
        if ($hasIds === $hasFilter) {
            $why = $hasIds ? 'send click_ids or filter, not both' : 'is required: the click ids to delete, or a filter that selects them';
            throw new ValidationException('Invalid click deletion', ['click_ids' => $why]);
        }

        $deletion = $this->clickDeletion();
        $answer = ['dry_run' => $dryRun, 'mode' => $hasIds ? 'click_ids' : 'filter'];
        $selection = null;
        if ($hasIds) {
            foreach (['expect_clicks', 'through_click_id', 'selection_hash'] as $field) {
                if (array_key_exists($field, $payload)) {
                    throw new ValidationException('Invalid click deletion', [$field => 'goes with filter: click_ids name the clicks themselves']);
                }
            }
            $ids = self::deleteIds($payload['click_ids']);
            $owned = $this->deletionRead(fn (): array => $deletion->owned($this->userId, $ids));
            $missing = array_values(array_diff($ids, $owned));
            if ($missing !== []) {
                throw new ValidationException('Invalid click_ids', [
                    'click_ids' => 'not a click of this account: ' . self::idList($missing) . '. Nothing was deleted; find the ids with GET /clicks',
                ]);
            }
            $answer['matching'] = count($ids);
        } else {
            [$filter, $selection] = $this->deleteFilter($payload['filter']);
            $answer['filter'] = $filter;
            $expect = null;
            $through = null;
            $selectionHash = null;
            if (!$dryRun) {
                [$expect, $through, $selectionHash] = self::deleteSnapshot($payload);
            }
            $ids = $this->filterIds($selection, $through);
            $count = count($ids);
            if ($count > ClickDeletion::MAX_CLICKS) {
                throw new ValidationException('Too many clicks', [
                    'filter' => 'more than ' . ClickDeletion::MAX_CLICKS . ' clicks match' . ($through === null ? '' : ' up to click ' . $through)
                        . '; at most ' . ClickDeletion::MAX_CLICKS . ' are deleted a request. Narrow the window or add a filter,'
                        . ' and delete the rest in another request. Nothing was deleted',
                ]);
            }
            if (!$dryRun && ($count !== $expect || $selectionHash !== $this->selectionHash($ids))) {
                $now = $this->filterIds($selection, null);
                $nowCount = count($now) > ClickDeletion::MAX_CLICKS ? 'more than ' . ClickDeletion::MAX_CLICKS : (string) count($now);
                throw new ConflictException(
                    'The clicks this filter selects no longer match the preview. Nothing was deleted. Run the request again'
                    . ' with ?dry_run=1 and confirm the clicks it lists (' . $nowCount . ' now).',
                    ['expect_clicks' => $expect, 'matching' => $count, 'through_click_id' => $through]
                );
            }
            $answer['matching'] = $count;
            $answer['through_click_id'] = $through ?? ($ids === [] ? 0 : $ids[$count - 1]);
        }

        $this->deletionRead(fn () => $deletion->assertVisitsOwned($this->userId, $ids));
        $installs = $this->deletionRead(fn (): array => $deletion->namedByInstalls($this->userId, $ids));
        if ($installs !== []) {
            throw new ValidationException('Clicks with app installs', [
                $hasIds ? 'click_ids' : 'filter' => 'an app install was attributed to click ' . self::idList(array_keys($installs))
                    . '; a click with an install is not deleted here (the install\'s goal outcomes would keep counting what its'
                    . ' conversions paid). Nothing was deleted' . ($hasIds ? ': leave those ids out' : ': name the other clicks with click_ids'),
            ]);
        }

        if ($dryRun) {
            $preview = $this->deletionRead(fn (): array => $deletion->preview($this->userId, $ids));
            if (array_column($preview['clicks'], 'click_id') !== $ids) {
                throw new ConflictException('The click list changed while it was being previewed. Run the request again with ?dry_run=1.');
            }
            if (!$hasIds) {
                $answer['selection_hash'] = $this->selectionHash($ids);
            }

            return ['data' => $answer + [
                'clicks' => $preview['clicks'],
                'would_delete' => $preview['totals'] + ['rows' => $preview['rows']],
                'kept' => $preview['kept'],
                'note' => self::DELETE_NOTE,
            ]];
        }

        set_time_limit(0);
        try {
            $matchesFilter = $selection === null ? null : fn (int $clickId): bool => $this->matchesDeletionFilter($selection, $clickId);
            $done = $deletion->delete($this->userId, $ids, $matchesFilter);
        } catch (ClickDeletionConflict $e) {
            throw new ConflictException($e->getMessage() . ' Nothing was deleted.', ['click_ids' => $e->clickIds], $e);
        } catch (ClickDeletionRefused $e) {
            throw new ConflictException($e->getMessage() . ' Nothing was deleted.', ['click_ids' => array_keys($e->installsByClick)], $e);
        } catch (BatchInterrupted $e) {
            if (!$e->wroteSomething()) {
                throw new DatabaseException('Click deletion stopped at ' . $e->at . ' before any click was deleted', $e);
            }
            // Both modes delete a fixed list: explicit owned IDs, or the
            // same IDs that matched the confirmed preview. Keep their full
            // precision in JSON so clients can use them for an exact retry.
            $details = ['clicks_deleted' => $e->committed, 'remaining_click_ids' => array_map('strval', $e->remainingIds)];
            throw new WriteCommittedException('clicks', $e, 'Deleting stopped at ' . $e->at . ': ' . $e->committed . ' '
                . ($e->committed === 1 ? 'click was' : 'clicks were') . ' deleted before it, with their conversions and goal outcomes,'
                . ' and stay deleted. Preview again using only the remaining click IDs in details.remaining_click_ids.', $details);
        } catch (\Api\V3\HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new DatabaseException('Click deletion failed before any click was deleted', $e);
        }

        return ['data' => $answer + ['deleted' => $done, 'kept' => ClickDeletion::KEPT, 'note' => self::DELETE_NOTE]];
    }

    private function clickDeletion(): ClickDeletion
    {
        $conn = new Connection($this->db);

        return new ClickDeletion($conn, new MysqlConversionRepository($conn), new ClickRetention($conn));
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function deletionRead(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (ClickDeletionConflict $e) {
            throw new ConflictException($e->getMessage() . ' Nothing was deleted.', ['click_ids' => $e->clickIds], $e);
        } catch (\Api\V3\HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new DatabaseException('Click deletion: reading the clicks failed', $e);
        }
    }

    /**
     * click_ids: a list of 1 to MAX_CLICKS click ids, each once.
     *
     * @return list<int>
     */
    private static function deleteIds(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            throw new ValidationException('Invalid click_ids', ['click_ids' => 'must be a list of click ids, such as [940001, 940002]']);
        }
        if (count($value) > ClickDeletion::MAX_CLICKS) {
            throw new ValidationException('Invalid click_ids', [
                'click_ids' => 'holds ' . count($value) . ' ids; at most ' . ClickDeletion::MAX_CLICKS . ' are deleted a request',
            ]);
        }
        $ids = [];
        foreach ($value as $i => $item) {
            $id = ClickId::parse($item);
            if ($id === null) {
                throw new ValidationException('Invalid click_ids', [
                    'click_ids.' . $i => 'must be a click id, a positive whole number; got ' . json_encode($item, JSON_PARTIAL_OUTPUT_ON_ERROR),
                ]);
            }
            if (isset($ids[$id])) {
                throw new ValidationException('Invalid click_ids', ['click_ids.' . $i => 'click ' . $id . ' is listed twice']);
            }
            $ids[$id] = $id;
        }
        $ids = array_values($ids);
        sort($ids);

        return $ids;
    }

    /**
     * filter: GET /clicks's filters but paging, holding a window and at
     * least one filter that narrows it.
     *
     * @return array{0: array<string, string>, 1: array{where: list<string>, binds: list<mixed>, types: string, joins: string, window: int, narrowing: int}}
     */
    private function deleteFilter(mixed $value): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new ValidationException('Invalid filter', ['filter' => 'must be an object of GET /clicks\'s filters, such as {"period": "today", "aff_campaign_id": 12}']);
        }
        $known = [...ReportFilter::params(self::FILTER_COLUMNS), ...self::CLICK_FILTER_PARAMS];
        $errors = [];
        $filter = [];
        foreach ($value as $name => $item) {
            $name = (string) $name;
            if (!in_array($name, $known, true)) {
                $errors['filter.' . $name] = 'is not a filter of GET /clicks. Valid: ' . implode(', ', $known);
                continue;
            }
            if (!is_string($item) && !is_int($item)) {
                $errors['filter.' . $name] = 'takes one value, a string or a whole number; several ids are one string with commas ("1,4")';
                continue;
            }
            $filter[$name] = (string) $item;
        }
        if ($errors !== []) {
            ksort($errors, SORT_NATURAL);
            throw new ValidationException('Invalid filter', $errors);
        }
        try {
            $selection = $this->selection($filter, true);
        } catch (ValidationException $e) {
            $named = [];
            foreach ($e->getFieldErrors() as $field => $why) {
                $named['filter.' . $field] = $why;
            }
            throw new ValidationException('Invalid filter', $named !== [] ? $named : ['filter' => $e->getMessage()], $e);
        }
        if ($selection['window'] < 2) {
            throw new ValidationException('Invalid filter', [
                'filter' => 'needs a window with both bounds: time_from and time_to, or period (such as "today"), so a delete never selects every click',
            ]);
        }
        if ($selection['narrowing'] <= 0) {
            throw new ValidationException('Invalid filter', [
                'filter' => 'needs at least one filter besides the window, such as aff_campaign_id or ip, so a delete never selects every click in it',
            ]);
        }

        return [$filter, $selection];
    }

    /**
     * The count, highest click ID and selection hash of a filter's preview.
     *
     * @return array{0: int, 1: int, 2: string}
     */
    private static function deleteSnapshot(array $payload): array
    {
        $errors = [];
        $read = [];
        foreach (['expect_clicks' => 'matching', 'through_click_id' => 'through_click_id'] as $field => $answer) {
            $value = $payload[$field] ?? null;
            if (is_string($value)) {
                if ($field === 'through_click_id') {
                    $value = $value === '0' ? 0 : ClickId::parse($value);
                } elseif (preg_match('/^(0|[1-9][0-9]{0,17})$/D', $value) === 1) {
                    $value = (int) $value;
                }
            }
            if (is_int($value) && $value >= 0) {
                $read[$field] = $value;
                continue;
            }
            $errors[$field] = array_key_exists($field, $payload)
                ? 'must be the whole number a dry run answered as ' . $answer
                : 'is required to delete by filter: send the request with ?dry_run=1 first, and confirm its ' . $answer . ' here';
        }
        $selectionHash = $payload['selection_hash'] ?? null;
        if (!is_string($selectionHash) || preg_match('/^[0-9a-f]{64}$/D', $selectionHash) !== 1) {
            $errors['selection_hash'] = 'must be the selection_hash the dry run returned';
        }
        if ($errors !== [] || !is_string($selectionHash)) {
            throw new ValidationException('Invalid click deletion', $errors);
        }

        return [$read['expect_clicks'], $read['through_click_id'], $selectionHash];
    }

    /** @param list<int> $ids The account's selected click IDs, sorted ascending. */
    private function selectionHash(array $ids): string
    {
        return hash('sha256', $this->userId . ':' . implode(',', $ids));
    }

    /**
     * The selection's click ids, up to click $through when given, ascending:
     * at most one more than MAX_CLICKS, so a count past it reads as too many.
     *
     * @param array{where: list<string>, binds: list<mixed>, types: string, joins: string} $selection
     * @return list<int>
     */
    private function filterIds(array $selection, ?int $through): array
    {
        [$where, $binds, $types] = self::bounded($selection, $through);
        $binds[] = ClickDeletion::MAX_CLICKS + 1;
        $types .= 'i';
        $stmt = $this->prepare('SELECT DISTINCT c.click_id FROM 202_clicks c ' . $selection['joins'] . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY c.click_id LIMIT ?');
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Click deletion: listing the clicks failed');
        $result = $this->resultOf($stmt, 'Click deletion: listing the clicks failed');
        $ids = [];
        while ($row = $result->fetch_assoc()) {
            $ids[] = (int) $row['click_id'];
        }
        $stmt->close();

        return $ids;
    }

    /**
     * Check whether any current visit of this locked click matches the resolved selection.
     * The locking read uses the latest committed values, even if the ledger already read a snapshot.
     *
     * @param array{where: list<string>, binds: list<mixed>, types: string, joins: string} $selection
     */
    private function matchesDeletionFilter(array $selection, int $clickId): bool
    {
        $stmt = $this->prepare('SELECT 1 FROM 202_clicks c ' . $selection['joins'] . ' WHERE '
            . implode(' AND ', $selection['where']) . ' AND c.click_id = ? LIMIT 1 LOCK IN SHARE MODE');
        $binds = [...$selection['binds'], $clickId];
        $this->bind($stmt, $selection['types'] . 'i', ...$binds);
        $this->execute($stmt, 'Click deletion: rechecking the filter failed');
        $matches = is_array($this->resultOf($stmt, 'Click deletion: rechecking the filter failed')->fetch_assoc());
        $stmt->close();

        return $matches;
    }

    /**
     * @param array{where: list<string>, binds: list<mixed>, types: string} $selection
     * @return array{0: list<string>, 1: list<mixed>, 2: string}
     */
    private static function bounded(array $selection, ?int $through): array
    {
        $where = $selection['where'];
        $binds = $selection['binds'];
        $types = $selection['types'];
        if ($through !== null) {
            $where[] = 'c.click_id <= ?';
            $binds[] = $through;
            $types .= 'i';
        }

        return [$where, $binds, $types];
    }

    /** @param list<int> $ids */
    private static function idList(array $ids): string
    {
        $shown = array_slice($ids, 0, 20);

        return implode(', ', $shown) . (count($ids) > count($shown) ? ' and ' . (count($ids) - count($shown)) . ' more' : '');
    }
}
