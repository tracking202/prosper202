<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Api\V3\Support\ReportFilter;
use Api\V3\Support\ResponseSanitizer;
use Api\V3\Support\StatementHelpers;
use Prosper202\Database\Connection;
use Prosper202\Report\Fatigue\FatigueModel;
use Prosper202\Report\Fatigue\Learning\FatigueLearner;
use Prosper202\Report\Fatigue\Learning\FatigueLearning;
use Prosper202\Report\Fatigue\Learning\FatigueLearningLock;
use Prosper202\Report\Fatigue\Learning\FatigueLearningStore;
use Prosper202\Report\Fatigue\Learning\FatigueReplay;
use Prosper202\Report\LocalTime;
use Prosper202\Spend\LedgerCost;

/**
 * GET /reports/fatigue: which ads are wearing out, how fast, when each will
 * cost more per sale than the target, and when its replacement should be
 * live (FatigueModel, on the install's own data).
 *
 * An ad is read one of two ways (`by`):
 *  - `ad`: the spend ledger's ads (202_spend_ledger), whose platform reports
 *    impressions, clicks and spend per hour. The rate is clicks per
 *    impression, as in FatigueModel, and an ad's sales are the conversions of
 *    the clicks whose traffic source variable `ad_id` names it (LedgerCost::
 *    sets(), the tie the reports cost clicks by). The ledger's rows cannot be
 *    narrowed by a campaign or any other click filter, so only the window
 *    and `show` (which narrows the sales) are taken.
 *  - `utm_content`, `c1`..`c4`, `text_ad`: the value the click carried,
 *    joined as GET /reports/breakdown joins that dimension. No impressions
 *    exist here, so the rate is sales per click: an ad's exposures are its
 *    Prosper202 clicks and its events its sales, and its cost per sale is
 *    its cost per click over that rate. Every report filter applies.
 *
 * Absent `by` is `ad` when the ledger holds impressions in the window and
 * nothing but the window and `show` is asked, else `utm_content`; the answer
 * says which (`by`, `by_is_default`).
 */
final class FatigueController
{
    use StatementHelpers;
    use AccountTimezone;

    /** Ads read at most, those with the most exposures in the window; `truncated` says there were more. */
    public const int ADS_MAX = 500;

    /** The window when none is asked: 30 days, room for the 28-day trend and the launch rate at its start. */
    public const string DEFAULT_PERIOD = 'last30';

    /**
     * The click dimensions an ad can be read by, joined as ReportsController
     * ::BREAKDOWNS joins them (FatigueControllerTest holds the two equal):
     * `table` as `ref` on de.<de_id> = ref.<id>, named ref.<name>; text_ad
     * within the click's own account.
     */
    public const array DIMENSIONS = [
        'utm_content' => [
            'table' => '202_utm_content', 'id' => 'utm_content_id',
            'name' => 'utm_content', 'de_id' => 'utm_content_id',
        ],
        'c1' => ['table' => '202_tracking_c1', 'id' => 'c1_id', 'name' => 'c1', 'de_id' => 'c1_id'],
        'c2' => ['table' => '202_tracking_c2', 'id' => 'c2_id', 'name' => 'c2', 'de_id' => 'c2_id'],
        'c3' => ['table' => '202_tracking_c3', 'id' => 'c3_id', 'name' => 'c3', 'de_id' => 'c3_id'],
        'c4' => ['table' => '202_tracking_c4', 'id' => 'c4_id', 'name' => 'c4', 'de_id' => 'c4_id'],
        'text_ad' => [
            'table' => '202_text_ads', 'id' => 'text_ad_id', 'name' => 'text_ad_name', 'de_id' => 'text_ad_id',
        ],
    ];

    /** Each dimension's join; literal, so the account tie on text_ad is read where it is written (CLAUDE.md #27). */
    private const array JOINS = [
        'utm_content' => 'INNER JOIN 202_utm_content ref ON de.utm_content_id = ref.utm_content_id',
        'c1' => 'INNER JOIN 202_tracking_c1 ref ON de.c1_id = ref.c1_id',
        'c2' => 'INNER JOIN 202_tracking_c2 ref ON de.c2_id = ref.c2_id',
        'c3' => 'INNER JOIN 202_tracking_c3 ref ON de.c3_id = ref.c3_id',
        'c4' => 'INNER JOIN 202_tracking_c4 ref ON de.c4_id = ref.c4_id',
        'text_ad' => 'INNER JOIN 202_text_ads ref ON de.text_ad_id = ref.text_ad_id AND ref.user_id = de.user_id',
    ];

    /** The dimensions whose names a visitor wrote, sanitized on the way out as the breakdown sanitizes them. */
    public const array VISITOR_AUTHORED = ['utm_content', 'c1', 'c2', 'c3', 'c4'];

    /** Every `by`, the ledger's first. */
    public const array BY = ['ad', 'utm_content', 'c1', 'c2', 'c3', 'c4', 'text_ad'];

    /** What the report takes besides the window and the filters. */
    private const array OWN_PARAMS = ['by', 'target', 'lead'];

    /** What `by=ad` takes: the ledger is narrowed by time alone, the sales by show too. */
    private const array LEDGER_PARAMS = ['time_from', 'time_to', 'period', 'show', 'by', 'target', 'lead'];

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function fatigue(array $params): array
    {
        ReportFilter::rejectUnknown($params, [...ReportFilter::params(), ...self::OWN_PARAMS]);
        $target = self::target($params);
        $lead = QueryInt::param(
            $params,
            'lead',
            FatigueModel::DEFAULT_LEAD,
            0,
            FatigueModel::MAX_LEAD,
            'days to get a new ad live'
        );
        $by = $params['by'] ?? '';
        if ($by !== '' && !in_array($by, self::BY, true)) {
            throw new ValidationException('Invalid by', ['by' => 'Valid values: ' . implode(', ', self::BY)]);
        }
        $windowGiven = false;
        foreach (ReportFilter::WINDOW as $name) {
            $windowGiven = $windowGiven || (($params[$name] ?? '') !== '');
        }
        if (!$windowGiven) {
            $params['period'] = self::DEFAULT_PERIOD;
        }

        $timezone = $this->accountTimezone();
        [$from, $to] = ReportFilter::bounds($params, static fn (): string => $timezone);
        // Today is left out: its sales are still coming in, and the model
        // counts today as the day after its last (the crossing and the
        // refresh dates are counted from it).
        $todayStart = self::todayStart($timezone);
        if ($from !== null && $from >= $todayStart) {
            $field = ($params['period'] ?? '') !== '' && ($params['time_from'] ?? '') === '' ? 'period' : 'time_from';
            throw new ValidationException('The window starts today', [
                $field => 'Today is left out while its sales come in: start the window yesterday or earlier'
                    . ' (period=last30 reads the 30 days before today)',
            ]);
        }
        $todayLeftOut = $to === null || $to >= $todayStart;
        if ($todayLeftOut) {
            $params['time_to'] = (string) ($todayStart - 1);
            [$from, $to] = ReportFilter::bounds($params, static fn (): string => $timezone);
        }
        $currency = (new ReportsController($this->db, $this->userId))->accountCurrency();
        $byIsDefault = $by === '';
        if ($byIsDefault) {
            $useLedger = $this->clickFiltersAsked($params) === [] && $this->ledgerHasImpressions($currency, $from, $to);
            $by = $useLedger ? 'ad' : 'utm_content';
        }

        if ($by === 'ad') {
            $asked = $this->clickFiltersAsked($params);
            if ($asked !== []) {
                throw new ValidationException(
                    'by=ad cannot filter by ' . implode(', ', $asked),
                    array_fill_keys($asked, 'The spend ledger\'s ads are read by the window and show alone;'
                        . ' use a click dimension (by=utm_content, c1..c4, text_ad) to filter by it')
                );
            }
            $read = $this->ledgerAds($params, $timezone, $currency, $from, $to);
            if ($read['data']['has_conv']) {
                $read['meta'] += $this->settledDays($todayStart, $timezone, $read['data']['last'], false);
            }
        } else {
            $read = $this->clickAds($params, $timezone, $currency, $by);
            $read['meta'] += $this->settledDays($todayStart, $timezone, $read['data']['last'], true);
        }

        // What the account's own history taught the report: learned from
        // the ledger's ads (clicks per impression), so applied to them alone.
        $stored = $by === 'ad'
            ? (new FatigueLearningStore(new Connection($this->db)))->find($this->userId, FatigueLearningStore::LEDGER)
            : null;
        $learned = $stored['learned'] ?? null;

        // The ledger's events are its clicks, all in on the day: only the
        // sales of the newest days are still to come.
        $settledDay = $read['meta']['settled_day'] ?? null;
        $model = FatigueLearning::annotate(FatigueModel::analyze($read['data'], FatigueLearning::options($learned) + [
            'target' => $target,
            'lead' => $lead,
            'events' => $by === 'ad' ? 'clicks' : 'sales',
            'settled' => $by === 'ad' ? null : $settledDay,
            'salesSettled' => $settledDay,
        ]), $learned);
        unset($read['meta']['settled_day']);

        return self::present($model, $read['data'], $read['ids'], $by) + [
            'learning' => FatigueLearningView::block($by === 'ad', $stored),
            'by' => $by,
            'by_is_default' => $byIsDefault,
            'measure' => $by === 'ad'
                ? ['exposures' => 'impressions', 'events' => 'clicks', 'rate' => 'click_rate']
                : ['exposures' => 'clicks', 'events' => 'sales', 'rate' => 'sales_per_click'],
            'timezone' => $timezone,
            'currency' => $currency,
            'ads_read' => count($read['data']['ads']),
            'ads_max' => self::ADS_MAX,
            'truncated' => $read['truncated'],
            'today_left_out' => $todayLeftOut,
        ] + $read['meta'];
    }

    /** Days of the ledger a learning reads: the days it replays and the window each read covers. */
    public const int LEARNING_DAYS = FatigueLearner::HISTORY_DAYS + FatigueReplay::WINDOW;

    /**
     * POST /reports/fatigue/learn: learn the account's fatigue settings from
     * its ledger now (the hourly cron does so weekly), and answer the
     * `learning` block GET /reports/fatigue then shows. One learning per
     * account runs at a time: while another holds the account's lock, 409
     * names it.
     *
     * @param array<string, mixed> $payload nothing is taken
     * @return array<string, mixed>
     */
    public function learn(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, [], 'the fatigue learning');
        $conn = new Connection($this->db);
        $store = new FatigueLearningStore($conn);
        $run = $this->learnExclusive($conn, $store, time());
        if ($run['ran'] === false) {
            throw new ConflictException(
                'A fatigue learning for this account is already running (lock ' . $run['lock']
                . ($run['holder'] === null ? '' : ', held by database connection ' . $run['holder'])
                . '); try again once it ends, in up to a few minutes.',
                ['job' => 'fatigue_learning', 'lock' => $run['lock'], 'holder_connection_id' => $run['holder']]
            );
        }

        return ['learning' => FatigueLearningView::block(true, $store->find($this->userId, FatigueLearningStore::LEDGER))];
    }

    /**
     * learnInto() under the account's lock (FatigueLearningLock), so the API
     * and the cron job never learn one account at once.
     *
     * @return array{ran: true, result: bool}|array{ran: false, lock: string, holder: ?int}
     */
    public function learnExclusive(Connection $conn, FatigueLearningStore $store, int $now): array
    {
        return FatigueLearningLock::run($conn, $this->userId, fn (): bool => $this->learnInto($store, $now));
    }

    /**
     * Learn from the ledger's ads over the LEARNING_DAYS before today,
     * pooled with the install's other accounts' latest observations
     * (FatigueLearningStore::observations()), and store the answer; false
     * when the ledger holds no ad with impressions then (nothing is stored).
     */
    public function learnInto(FatigueLearningStore $store, int $now): bool
    {
        $timezone = $this->accountTimezone();
        $todayStart = self::todayStart($timezone);
        $zone = new \DateTimeZone($timezone);
        $from = (new \DateTimeImmutable('@' . $todayStart))->setTimezone($zone)
            ->modify('-' . self::LEARNING_DAYS . ' days')->getTimestamp();
        $params = ['time_from' => (string) $from, 'time_to' => (string) ($todayStart - 1)];
        $currency = (new ReportsController($this->db, $this->userId))->accountCurrency();
        $read = $this->ledgerAds($params, $timezone, $currency, $from, $todayStart - 1);
        $data = $read['data'];
        if ($data['ads'] === []) {
            return false;
        }
        // The forecasts are graded against the target the report takes when none is given.
        $target = FatigueModel::reads($data)['target'];
        // Pooled with the install's other accounts' latest observations (FatigueInstallPool).
        $seen = FatigueLearner::observe($data, $target);
        $learned = FatigueLearner::conclude($seen, $store->observations(FatigueLearningStore::LEDGER, $this->userId), $this->userId);
        $store->save($this->userId, FatigueLearningStore::LEDGER, $learned, $data['first'], $data['last'], $now);

        return true;
    }

    /** Sales a lag is measured from at the least; fewer, and DEFAULT_LAG stands. */
    public const int LAG_SAMPLE_MIN = 20;

    /** The lag assumed when too few sales measure one: two days. */
    public const int DEFAULT_LAG = 172800;

    /** The longest lag waited for: a week, so a slow account keeps a window to read. */
    public const int MAX_LAG = 604800;

    /**
     * The last day whose sales are all in, by sales per click (a sale sits on
     * its click's day, and arrives later): the day whose end, plus the time
     * nine in ten of the account's sales of the last 90 days took to arrive,
     * is past. The newest days, fitted with sales still to come, slope every
     * ad down; read for cost per sale, they raise it.
     *
     * @return array<string, mixed> settled_day (the model's day number, taken out before answering), sales_settled_through, sales_lag_hours, sales_lag_measured
     */
    private function settledDays(int $todayStart, string $timezone, int $last, bool $eventsAreSales): array
    {
        $now = time();
        $stmt = $this->prepare('SELECT COUNT(*) AS n FROM 202_conversion_logs WHERE user_id = ? AND deleted = 0'
            . ' AND reverses_conv_id IS NULL AND conv_time >= ? AND conv_time < ? AND conv_time >= click_time');
        $since = $now - 90 * 86400;
        $this->bind($stmt, 'iii', $this->userId, $since, $now);
        $this->execute($stmt, 'Counting the account\'s sales failed');
        $count = $this->resultOf($stmt, 'Counting the account\'s sales failed')->fetch_assoc();
        $stmt->close();
        if ($count === null) {
            throw new DatabaseException('Counting the account\'s sales answered no row');
        }
        $n = (int) $count['n'];
        $lag = self::DEFAULT_LAG;
        $measured = $n >= self::LAG_SAMPLE_MIN;
        if ($measured) {
            $stmt = $this->prepare('SELECT conv_time - click_time AS lag_seconds FROM 202_conversion_logs'
                . ' WHERE user_id = ? AND deleted = 0 AND reverses_conv_id IS NULL AND conv_time >= ? AND conv_time < ? AND conv_time >= click_time'
                . ' ORDER BY lag_seconds LIMIT 1 OFFSET ' . (int) floor(0.9 * ($n - 1)));
            $this->bind($stmt, 'iii', $this->userId, $since, $now);
            $this->execute($stmt, 'Measuring the account\'s sale lag failed');
            $row = $this->resultOf($stmt, 'Measuring the account\'s sale lag failed')->fetch_assoc();
            $stmt->close();
            if ($row === null) {
                throw new DatabaseException('Measuring the account\'s sale lag answered no row');
            }
            $lag = (int) $row['lag_seconds'];
        }
        $lag = min(self::MAX_LAG, max(0, $lag));
        // Today's day number; yesterday ends at $todayStart, each day before a day earlier.
        $date = (new \DateTimeImmutable('@' . $todayStart))->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d');
        $midnight = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
        if ($midnight === false) {
            throw new \LogicException("Today's date in $timezone could not be read");
        }
        $today = intdiv($midnight->getTimestamp(), 86400);
        $behind = max(0, (int) ceil(($lag - ($now - $todayStart)) / 86400));
        $settled = $today - 1 - $behind;

        return [
            'settled_day' => $settled,
            'sales_settled_through' => gmdate('Y-m-d', $settled * 86400),
            'sales_lag_hours' => round($lag / 3600, 1),
            'sales_lag_measured' => $measured,
        ] + ($settled < $last ? [
            'sales_settled_note' => 'Days after ' . gmdate('Y-m-d', $settled * 86400) . ' are left out of each'
                . ($eventsAreSales
                    ? ' ad\'s trend and 7-day figures'
                    : ' ad\'s sales per click, cost per sale and the target (its clicks are all read)')
                . ' while their sales come in: ' . ($measured
                    ? 'nine in ten of the account\'s sales arrive within ' . self::hours($lag) . ' of the click.'
                    : 'too few sales measure how long they take, so two days are allowed.'),
        ] : []);
    }

    private static function hours(int $seconds): string
    {
        if ($seconds < 5400) {
            return max(1, (int) round($seconds / 60)) . ' minutes';
        }

        return round($seconds / 3600) . ' hours';
    }

    /** The first second of today in $timezone (CLAUDE.md #26: a day's midnight). */
    private static function todayStart(string $timezone): int
    {
        $zone = new \DateTimeZone($timezone);
        $today = (new \DateTimeImmutable('now', $zone))->format('Y-m-d');
        $midnight = \DateTimeImmutable::createFromFormat('!Y-m-d', $today, $zone);
        if ($midnight === false) {
            throw new \LogicException("Today's midnight in $timezone could not be read");
        }

        return $midnight->getTimestamp();
    }

    /**
     * Every parameter given that only the click rows can serve: the
     * filters, less `show`.
     *
     * @param array<string, mixed> $params
     * @return list<string>
     */
    private function clickFiltersAsked(array $params): array
    {
        $asked = [];
        foreach ($params as $name => $value) {
            if ($value !== '' && $value !== null && !in_array((string) $name, self::LEDGER_PARAMS, true)) {
                $asked[] = (string) $name;
            }
        }

        return $asked;
    }

    /**
     * The target cost per sale: a positive amount, or null for the model's
     * own (the account's average cost per sale and 20%).
     *
     * @param array<string, mixed> $params
     */
    private static function target(array $params): ?float
    {
        $value = $params['target'] ?? '';
        if ($value === '' || $value === null) {
            return null;
        }
        $text = is_int($value) ? (string) $value : (is_string($value) ? $value : '');
        if (preg_match('/^[0-9]{1,12}(\.[0-9]{1,6})?$/D', $text) !== 1 || (float) $text <= 0) {
            throw new ValidationException('Invalid target', [
                'target' => 'A cost per sale above 0, in the account\'s currency, like 40 or 12.50',
            ]);
        }

        return (float) $text;
    }

    private function ledgerHasImpressions(string $currency, ?int $from, ?int $to): bool
    {
        $stmt = $this->prepare('SELECT 1 AS held FROM 202_spend_ledger WHERE user_id = ? AND currency = ?'
            . ' AND hour_start >= ? AND hour_start <= ? AND impressions > 0 LIMIT 1');
        [$lo, $hi] = LedgerCost::hours($from, $to);
        $this->bind($stmt, 'isii', $this->userId, $currency, $lo, $hi);
        $this->execute($stmt, 'Reading the spend ledger failed');
        $held = $this->resultOf($stmt, 'Reading the spend ledger failed')->fetch_assoc();
        $stmt->close();

        return $held !== null;
    }

    /**
     * The ledger's ads, a day each in the account's zone: impressions,
     * platform clicks and spend in the account's currency, and the sales of
     * the clicks that carried the ad.
     *
     * @param array<string, mixed> $params
     * @return array{data: array<string, mixed>, ids: array<string, ?int>, truncated: bool, meta: array<string, mixed>}
     */
    private function ledgerAds(array $params, string $timezone, string $currency, ?int $from, ?int $to): array
    {
        [$lo, $hi] = LedgerCost::hours($from, $to);
        $stmt = $this->prepare('SELECT ad_ref, SUM(impressions) AS n FROM 202_spend_ledger'
            . ' WHERE user_id = ? AND currency = ? AND hour_start >= ? AND hour_start <= ?'
            . ' GROUP BY ad_ref HAVING SUM(impressions) > 0 ORDER BY n DESC, ad_ref ASC LIMIT ' . (self::ADS_MAX + 1));
        $this->bind($stmt, 'isii', $this->userId, $currency, $lo, $hi);
        $this->execute($stmt, 'Reading the spend ledger\'s ads failed');
        $refs = [];
        $result = $this->resultOf($stmt, 'Reading the spend ledger\'s ads failed');
        while ($row = $result->fetch_assoc()) {
            $refs[] = (string) $row['ad_ref'];
        }
        $stmt->close();
        $truncated = count($refs) > self::ADS_MAX;
        $refs = array_slice($refs, 0, self::ADS_MAX);

        $stmt = $this->prepare('SELECT COUNT(*) AS n FROM 202_spend_ledger'
            . ' WHERE user_id = ? AND currency <> ? AND hour_start >= ? AND hour_start <= ?');
        $this->bind($stmt, 'isii', $this->userId, $currency, $lo, $hi);
        $this->execute($stmt, 'Counting the spend ledger\'s other currencies failed');
        $other = $this->resultOf($stmt, 'Counting the spend ledger\'s other currencies failed')->fetch_assoc();
        $stmt->close();
        if ($other === null) {
            throw new DatabaseException('Counting the spend ledger\'s other currencies answered no row');
        }

        $byAd = [];
        $platform = [];
        $day = LocalTime::secondsSql('l.hour_start', $timezone) . ' DIV 86400';
        foreach (array_chunk($refs, 500) as $chunk) {
            $stmt = $this->prepare("SELECT l.ad_ref, MIN(l.platform) AS platform, $day AS d,"
                . ' SUM(l.impressions) AS impr, SUM(l.platform_clicks) AS clicks, SUM(l.spend) AS spend'
                . ' FROM 202_spend_ledger l'
                . ' WHERE l.user_id = ? AND l.currency = ? AND l.hour_start >= ? AND l.hour_start <= ?'
                . ' AND l.ad_ref IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')'
                . ' GROUP BY l.ad_ref, d ORDER BY l.ad_ref, d');
            $this->bind($stmt, 'isii' . str_repeat('s', count($chunk)), $this->userId, $currency, $lo, $hi, ...$chunk);
            $this->execute($stmt, 'Reading the spend ledger\'s days failed');
            $result = $this->resultOf($stmt, 'Reading the spend ledger\'s days failed');
            while ($row = $result->fetch_assoc()) {
                $ref = (string) $row['ad_ref'];
                $platform[$ref] = (string) $row['platform'];
                $byAd[$ref][(int) $row['d']] = [
                    'd' => (int) $row['d'],
                    'impr' => self::count($row['impr'], 'impressions'),
                    'clicks' => self::count($row['clicks'], 'clicks'),
                    'spend' => self::amount($row['spend'], 'spend'),
                    'conv' => 0,
                    'revenue' => 0.0,
                ];
            }
            $stmt->close();
        }

        // The sales of each ad's clicks: the variable sets that carry it.
        $conn = new Connection($this->db);
        $sets = $refs === [] ? [] : LedgerCost::sets($conn, $this->userId, $currency, $lo, $hi);
        $adOfKey = [];
        foreach ($refs as $ref) {
            $adOfKey[LedgerCost::tieKey($ref)] = $ref;
        }
        $adOfSet = [];
        foreach ($sets as $set) {
            $ref = $adOfKey[LedgerCost::tieKey($set['ad_ref'])] ?? null;
            if ($ref !== null) {
                $adOfSet[$set['set_no'] . ':' . $set['network_id']] = $ref;
            }
        }
        $sales = 0;
        if ($adOfSet !== []) {
            $where = ['de.user_id = ?'];
            $binds = [$this->userId];
            $types = 'i';
            ReportFilter::apply($params, static fn (): string => $timezone, $where, $binds, $types);
            $clickDay = LocalTime::secondsSql('de.click_time', $timezone) . ' DIV 86400';
            foreach (array_chunk(array_keys($adOfSet), 500) as $chunk) {
                // Whole numbers only, from sets(): the pairs are written in.
                $pairs = implode(', ', array_map(static function (string $key): string {
                    [$set, $network] = explode(':', $key);

                    return '(' . (int) $set . ', ' . (int) $network . ')';
                }, $chunk));
                $stmt = $this->prepare('SELECT CAST(de.variable_set_id AS UNSIGNED) AS set_no,'
                    . ' de.ppc_network_id AS network_id,'
                    . " $clickDay AS d, SUM(de.leads) AS sales, SUM(de.income) AS revenue"
                    . ' FROM 202_dataengine de WHERE ' . implode(' AND ', $where)
                    . " AND (CAST(de.variable_set_id AS UNSIGNED), de.ppc_network_id) IN ($pairs)"
                    . ' GROUP BY set_no, network_id, d');
                $this->bind($stmt, $types, ...$binds);
                $this->execute($stmt, 'Reading the ads\' sales failed');
                $result = $this->resultOf($stmt, 'Reading the ads\' sales failed');
                while ($row = $result->fetch_assoc()) {
                    $ref = $adOfSet[$row['set_no'] . ':' . $row['network_id']] ?? null;
                    $d = (int) $row['d'];
                    // A sale on a day the ledger has no row for the ad has no rate to sit beside.
                    if ($ref !== null && isset($byAd[$ref][$d])) {
                        $byAd[$ref][$d]['conv'] += self::count($row['sales'], 'sales');
                        $byAd[$ref][$d]['revenue'] += self::amount($row['revenue'], 'revenue');
                        $sales += self::count($row['sales'], 'sales');
                    }
                }
                $stmt->close();
            }
        }

        // An ad no set carries has no sales that can be counted: its zero is not a zero.
        $tied = array_flip(array_values($adOfSet));
        $ads = [];
        $ids = [];
        $untied = 0;
        foreach ($refs as $ref) {
            if (!isset($byAd[$ref])) {
                continue;
            }
            $ads[] = ['name' => $ref, 'has_conv' => isset($tied[$ref]), 'days' => array_values($byAd[$ref])];
            $ids[$ref] = null;
            $untied += isset($tied[$ref]) ? 0 : 1;
        }
        $meta = [
            'sales_tied' => $adOfSet !== [],
            'sales_note' => $adOfSet !== []
                ? 'An ad\'s sales are those of the clicks whose traffic source variable ad_id names it.'
                : 'No click carries one of these ads in its ad_id variable, so no sale is tied to an ad:'
                    . ' costs per sale and the target are not judged.'
                    . ' Add ad_id={ad_id} to the traffic source\'s tracking template.',
            'platforms' => array_values(array_unique(array_values($platform))),
        ];
        if ($adOfSet !== [] && $untied > 0) {
            $meta['ads_without_sales'] = $untied;
            $meta['ads_without_sales_note'] = 'No click carries these ads in its ad_id variable: their sales,'
                . ' cost per sale and crossing are null, and they are left out of the average cost per sale.';
        }
        if ((int) $other['n'] > 0) {
            $meta['other_currency_rows'] = (int) $other['n'];
            $meta['other_currency_note'] = 'Ledger rows in a currency other than the account\'s are not read.';
        }

        return [
            'data' => self::data($ads, self::anySpend($ads), $adOfSet !== []),
            'ids' => $ids,
            'truncated' => $truncated,
            'meta' => $meta,
        ];
    }

    /**
     * The values of one click dimension, a day each in the account's zone:
     * clicks, sales and cost (the spend ledger's where it reaches, as every
     * report costs clicks).
     *
     * @param array<string, mixed> $params
     * @return array{data: array<string, mixed>, ids: array<string, ?int>, truncated: bool, meta: array<string, mixed>}
     */
    private function clickAds(array $params, string $timezone, string $currency, string $by): array
    {
        $dim = self::DIMENSIONS[$by];
        $join = self::JOINS[$by];
        $where = ['de.user_id = ?'];
        $binds = [$this->userId];
        $types = 'i';
        ReportFilter::apply($params, static fn (): string => $timezone, $where, $binds, $types);
        $whereClause = implode(' AND ', $where);

        $stmt = $this->prepare("SELECT ref.{$dim['id']} AS id, SUM(de.clicks) AS n FROM 202_dataengine de $join"
            . " WHERE $whereClause GROUP BY ref.{$dim['id']} HAVING SUM(de.clicks) > 0"
            . " ORDER BY n DESC, ref.{$dim['id']} ASC LIMIT " . (self::ADS_MAX + 1));
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Reading the ads failed');
        $top = [];
        $result = $this->resultOf($stmt, 'Reading the ads failed');
        while ($row = $result->fetch_assoc()) {
            $top[] = (int) $row['id'];
        }
        $stmt->close();
        $truncated = count($top) > self::ADS_MAX;
        $top = array_slice($top, 0, self::ADS_MAX);

        [$from, $to] = ReportFilter::bounds($params, static fn (): string => $timezone);
        $ledger = $top === []
            ? null
            : LedgerCost::forReport(new Connection($this->db), $this->userId, $from, $to, $currency);
        $cost = $ledger === null ? 'de.cost' : $ledger->costSql();
        $day = LocalTime::secondsSql('de.click_time', $timezone) . ' DIV 86400';
        $byId = [];
        $names = [];
        foreach (array_chunk($top, 500) as $chunk) {
            $stmt = $this->prepare("SELECT ref.{$dim['id']} AS id, ref.{$dim['name']} AS name, $day AS d,"
                . " SUM(de.clicks) AS impr, SUM(de.leads) AS clicks, SUM($cost) AS spend, SUM(de.income) AS revenue"
                . " FROM 202_dataengine de {$ledger?->join} $join"
                . " WHERE $whereClause AND ref.{$dim['id']} IN ("
                . implode(', ', array_fill(0, count($chunk), '?')) . ')'
                . " GROUP BY ref.{$dim['id']}, ref.{$dim['name']}, d ORDER BY ref.{$dim['id']}, d");
            $this->bind(
                $stmt,
                ($ledger?->types ?? '') . $types . str_repeat('i', count($chunk)),
                ...[...($ledger?->binds ?? []), ...$binds, ...$chunk]
            );
            $this->execute($stmt, 'Reading the ads\' days failed');
            $result = $this->resultOf($stmt, 'Reading the ads\' days failed');
            while ($row = $result->fetch_assoc()) {
                $id = (int) $row['id'];
                $names[$id] = $row['name'] === null ? '' : (string) $row['name'];
                $sales = self::count($row['clicks'], 'sales');
                $byId[$id][] = [
                    'd' => (int) $row['d'],
                    'impr' => self::count($row['impr'], 'clicks'),
                    'clicks' => $sales,
                    'spend' => self::amount($row['spend'], 'cost'),
                    'conv' => $sales,
                    'revenue' => self::amount($row['revenue'], 'revenue'),
                ];
            }
            $stmt->close();
        }

        $ads = [];
        $ids = [];
        $sanitize = in_array($by, self::VISITOR_AUTHORED, true);
        foreach ($top as $id) {
            if (!isset($byId[$id])) {
                continue;
            }
            $name = $names[$id];
            if ($sanitize) {
                $name = (string) ResponseSanitizer::cleanVisitorString($name);
            }
            // Two values the sanitizer reads alike stay two ads: the name is
            // the key the model sorts by, the id is kept beside it.
            $key = $name;
            for ($n = 2; isset($ids[$key]); $n++) {
                $key = "$name ($n)";
            }
            $ads[] = ['name' => $key, 'days' => $byId[$id]];
            $ids[$key] = $id;
        }

        return [
            'data' => self::data($ads, self::anySpend($ads), true),
            'ids' => $ids,
            'truncated' => $truncated,
            'meta' => $ledger === null ? [] : ['spend_ledger' => $ledger->meta($timezone)],
        ];
    }

    /**
     * The model's input: the ads, and the first and last day any of them has.
     *
     * @param list<array{name: string, days: list<array<string, int|float>>}> $ads
     * @return array<string, mixed>
     */
    private static function data(array $ads, bool $hasSpend, bool $hasConv): array
    {
        $first = null;
        $last = null;
        foreach ($ads as $ad) {
            foreach ($ad['days'] as $day) {
                $first = $first === null ? $day['d'] : min($first, $day['d']);
                $last = $last === null ? $day['d'] : max($last, $day['d']);
            }
        }

        return [
            'ads' => $ads, 'has_spend' => $hasSpend, 'has_conv' => $hasConv,
            'first' => $first ?? 0, 'last' => $last ?? 0,
        ];
    }

    /**
     * Whether any day cost anything: with no cost read at all there is no
     * cost per sale and no target, rather than costs of 0.
     *
     * @param list<array{name: string, days: list<array<string, int|float>>}> $ads
     */
    private static function anySpend(array $ads): bool
    {
        foreach ($ads as $ad) {
            foreach ($ad['days'] as $day) {
                if (($day['spend'] ?? 0) > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A SUM of counts, which is never anything but a whole number (CLAUDE.md #4). */
    private static function count(mixed $value, string $what): int
    {
        if ($value === null) {
            return 0;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]+(\.0+)?$/D', $value) === 1) {
            return (int) $value;
        }
        throw new DatabaseException("The ads' $what summed to something that is not a count");
    }

    private static function amount(mixed $value, string $what): float
    {
        if ($value === null) {
            return 0.0;
        }
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return (float) $value;
        }
        throw new DatabaseException("The ads' $what summed to something that is not an amount");
    }

    /**
     * The model's answer in the API's names: days as dates, every figure
     * JSON can carry (an infinite or undefined one is null), and a crossing
     * past the horizon as a null day count.
     *
     * @param array<string, mixed> $model FatigueModel::analyze()'s answer
     * @param array<string, mixed> $data its input
     * @param array<string, ?int> $ids each ad's dimension id by name
     * @return array{data: list<array<string, mixed>>, summary: array<string, mixed>,
     *     first_day: ?string, last_day: ?string, target: ?float, target_is_auto: bool, target_basis: ?string,
     *     revenue_per_sale: ?float, lead_days: int}
     */
    public static function present(array $model, array $data, array $ids, string $by): array
    {
        $num = static fn (mixed $v): ?float => (is_int($v) || is_float($v)) && is_finite((float) $v)
            ? (float) $v
            : null;
        $date = static fn (mixed $d): ?string => is_int($d) || (is_float($d) && is_finite($d))
            ? gmdate('Y-m-d', (int) $d * 86400)
            : null;
        $days = static fn (mixed $v): ?int => is_int($v) ? $v : null;
        $hasSpend = (bool) $data['has_spend'];
        $hasConv = (bool) $data['has_conv'];
        $statuses = array_fill_keys(array_keys(FatigueModel::RANK), 0);

        $rows = [];
        foreach ($model['ads'] as $a) {
            $statuses[$a['status']]++;
            $cross = null;
            if ($a['crossIn'] !== null) {
                $cross = [
                    'in_days' => $days($a['crossIn']),
                    'earliest_in_days' => $days($a['crossLo']),
                    'latest_in_days' => $days($a['crossHi']),
                    'date' => $date($a['crossDate']),
                    // The range the account's own past forecasts call for (learning), beside the model's.
                    'learned' => isset($a['warn']) ? [
                        'in_days' => (int) $a['warn']['in'],
                        'earliest_in_days' => (int) $a['warn']['lo'],
                        'latest_in_days' => $days($a['warn']['hi']),
                    ] : null,
                ];
            }
            $rows[] = [
                'name' => $a['name'],
                'id' => $ids[$a['name']] ?? null,
                'status' => $a['status'],
                'why' => $a['why'],
                'first_day' => $date($a['first']),
                'last_day' => $date($a['last']),
                'active_days' => (int) $a['activeDays'],
                'exposures' => (int) $a['impr'],
                'events' => (int) $a['clicks'],
                'spend' => $hasSpend ? $num($a['spend']) : null,
                'sales' => $hasConv && ($a['hasConv'] ?? true) ? (int) $a['conv'] : null,
                'exposures_7d' => (int) $a['impr7'],
                'events_7d' => (int) $a['clicks7'],
                'spend_7d' => $hasSpend ? $num($a['spend7']) : null,
                'sales_7d' => $hasConv && ($a['hasConv'] ?? true) ? (int) $a['conv7'] : null,
                'rate_at_launch' => $num($a['launchCtr']),
                // False: the ad ran before the range, and its "launch" is its first days in it.
                'launched_in_window' => (bool) $a['launched'],
                'rate_7d' => $num($a['ctr7']),
                'rate_now' => $num($a['ctrNow'] ?? null),
                'change_per_week' => $num($a['week'] ?? null),
                'change_per_week_low' => $num($a['weekLo'] ?? null),
                'change_per_week_high' => $num($a['weekHi'] ?? null),
                'chance_falling' => $num($a['pDown'] ?? null),
                'drop_since_launch' => $num($a['drop'] ?? null),
                'cost_per_sale_7d' => $num($a['cpa7']),
                'cost_per_sale_now' => $num($a['cpaNow'] ?? null),
                'crosses_target' => $cross,
                'new_ad_live_by' => $date($a['startBy']),
                'vs_account_per_week' => $num($a['relWeek'] ?? null),
                'chance_faster_than_account' => $num($a['pFaster'] ?? null),
                'falling_with_account' => (bool) ($a['withAccount'] ?? false),
            ];
        }
        $common = $model['common'];
        $empty = $data['ads'] === [];

        return [
            'data' => $rows,
            'summary' => [
                'ads' => count($rows),
                'judged' => (int) $model['mature'],
                'tired' => (int) $model['tired'],
                'worn' => (int) $model['worn'],
                'statuses' => $statuses,
                'all_falling' => (bool) $model['allFalling'],
                'account_change_per_week' => $common === null ? null : $num($common['week']),
                'account_chance_falling' => $common === null ? null : $num($common['pDown']),
                'avg_cost_per_sale' => $num($model['avgCpa']),
                'spend_7d' => $hasSpend ? $num($model['spend7']) : null,
                'spend_tired_7d' => $hasSpend ? $num($model['spendTired7']) : null,
                'wear_cost_7d' => $num($model['wearCost7']),
            ],
            'first_day' => $empty ? null : $date($data['first']),
            'last_day' => $empty ? null : $date($data['last']),
            'target' => $num($model['target']),
            'target_is_auto' => (bool) $model['targetAuto'],
            'target_basis' => $model['targetBasis'],
            'revenue_per_sale' => $num($model['revenuePerSale']),
            'lead_days' => (int) $model['lead'],
        ];
    }
}
