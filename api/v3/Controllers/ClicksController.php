<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\ReportFilter;
use Api\V3\Support\StatementHelpers;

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
                cfr.filter_reason, cfr.entry_id AS filter_entry_id';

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
            LEFT JOIN 202_clicks_filter_reason cfr ON c.click_id = cfr.click_id';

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
    private const LIST_PARAMS = ['limit', 'offset', 'click_lead', 'click_bot', 'filter_reason'];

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

        // The account's condition is written in each statement.
        $where = ['1 = 1'];
        $binds = [$this->userId];
        $types = 'i';

        ReportFilter::apply($params, fn (): string => $this->accountTimezone(), $where, $binds, $types, self::FILTER_COLUMNS);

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
                $where[] = 'c.click_bot = 0 AND cfr.click_id IS NULL';
            } else {
                $where[] = 'c.click_bot = 0 AND cfr.filter_reason = ?';
                $binds[] = $reason;
                $types .= 's';
            }
        }

        $filters = implode(' AND ', $where);

        $countJoins = self::FILTER_JOINS . (array_key_exists('filter_reason', $params) ? self::REASON_JOIN : '');
        $countJoins = self::joinsRead($countJoins, $filters);
        $countSql = 'SELECT COUNT(*) as total FROM 202_clicks c ' . $countJoins
            . " WHERE c.user_id = ? AND $filters";
        $stmt = $this->prepare($countSql);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Count query failed');
        $total = (int)$this->resultOf($stmt, 'Count query failed')->fetch_assoc()['total'];
        $stmt->close();

        // Only for a page in the newer half of the matches: finding the time
        // of a later one reads about as much as sorting them all.
        $from = ($offset + $limit) * 2 <= $total
            ? $this->lastClickTime($countJoins, $filters, $types, $binds, $offset + $limit)
            : null;
        $page = $this->page($countJoins, $filters, $types, $binds, $limit, $offset, $from);
        if ($from !== null && count($page) < $limit) {
            // Clicks left the list since that time was read.
            $page = $this->page($countJoins, $filters, $types, $binds, $limit, $offset, null);
        }

        $rows = [];
        foreach ($page as $row) {
            // Resolved names derive from the visitor (user agent, IP): strip
            // control/bidi characters and cap length before serving them.
            $rows[] = self::adClickIds(
                self::numbers(\Api\V3\Support\ResponseSanitizer::cleanRowFields($row, self::VISITOR_FIELDS))
            );
        }

        return [
            'data' => $rows,
            'pagination' => ['total' => $total, 'limit' => $limit, 'offset' => $offset],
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
        $row = self::filterReason($row);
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
        if ($stored === null) {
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
        foreach (['click_payout', 'ledger_value'] as $money) {
            if (isset($click[$money]) && is_numeric($click[$money])) {
                $click[$money] = (float) $click[$money];
            }
        }

        return ['data' => $rows, 'click' => $click];
    }
}
