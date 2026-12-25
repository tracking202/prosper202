<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ShowRows;
use Prosper202\Report\LocalTime;
use Prosper202\Rotator\RuleDestination;
use Prosper202\Rotator\RuleSplitTime;
use Prosper202\Setup\LandingPageSplitTest;

/**
 * A test's versions and where its clicks record which one a visitor got,
 * for every answer that reads a test from its clicks (the split test, the
 * price test). Two kinds of test run in Prosper202:
 *
 *  - a landing page's split test (Setup › Landing Pages): the variant a
 *    visitor was shown is the click's C4, compared case-folded as the C4
 *    lookup compares, on the clicks of that page;
 *  - a redirector rule with more than one destination: rtr.php and
 *    offrtr.php pick one by weight (getSplitTestValue()), and the click
 *    records it as its rule_redirect_id.
 *
 * Each answer is the test (`test`), its versions in Setup's order (`name`,
 * `weight`, a rule's destinations their `id`, and `gone`, what a visitor
 * sent there would miss (null: nothing), and `usable`, whether the redirect
 * sends anyone there; and `key`, the value `group` reads for it), and the SQL that reads them from 202_dataengine `de`:
 * `from`, the test's own clicks (`where`, `binds`, `types`) and the
 * narrowing to clicks that reached a version (`in`), whose figures are
 * grouped by `group`, a version's `key` bound as `key_type`. clicks() and
 * span() read the window and filters as every such answer reads them.
 * `set_at` is the first second all of whose clicks were split as the test
 * is now: when a landing page's variants or weights were last set, and the
 * second after a rule's split was (RuleSplitTime; a click made in the same
 * second may have read the split before it), null for a rule whose split was
 * last set before that was recorded. countedFrom() moves the window's start
 * there, since clicks split another way are no sample of this split, and
 * `weights_known` says whether that was possible. `split_set_at` is the time
 * itself, as stored.
 *
 * @phpstan-type Version array{id?: int, name: string, weight: int, key: string, gone?: ?string, usable?: bool}
 * @phpstan-type Sql array{where: list<string>, binds: list<int|string>, types: string}
 * @phpstan-type Test array{test: array<string, mixed>, versions: list<Version>, group: string, key_type: 'i'|'s', join: string, where: list<string>, binds: list<int|string>, types: string, in: Sql, set_at: ?int, split_set_at: ?int, weights_known: bool}
 */
final class SplitTestVersions
{
    use StatementHelpers;
    use AccountTimezone;

    /**
     * A click that converted and kept a sale: one with a lead whose sales
     * were not all refunded (some revenue stands, or no counted reversal
     * names its sales). The reports' `leads` stays 1 on a click whose sale
     * was refunded in full, which is a sale a version did not make.
     */
    private const KEPT_SALE = '(de.leads > 0 AND (de.income > 0 OR NOT EXISTS (SELECT 1 %s'
        . ' AND r.reverses_conv_id IS NOT NULL AND %s)))';

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId
    ) {
    }

    /**
     * A landing page's split test: its variants, by the click's C4.
     *
     * @return Test
     */
    public function landingPage(int $landingPageId): array
    {
        $stmt = $this->prepare(
            'SELECT landing_page_id, landing_page_nickname FROM 202_landing_pages
              WHERE landing_page_id = ? AND user_id = ? AND landing_page_deleted = 0 LIMIT 1'
        );
        $this->bind($stmt, 'ii', $landingPageId, $this->userId);
        $this->execute($stmt, 'Landing page lookup failed');
        $page = $this->resultOf($stmt, 'Landing page lookup failed')->fetch_assoc();
        $stmt->close();
        if (!is_array($page)) {
            throw new NotFoundException('Landing page not found');
        }
        $store = new LandingPageSplitTest(new Connection($this->db));
        $test = $store->load($this->userId, $landingPageId);
        if ($test === null || $test['variants'] === []) {
            throw new NotFoundException(
                "Landing page $landingPageId has no split test. Set one up under Setup › Landing Pages (Split test)."
            );
        }
        $versions = array_map(static fn (array $v): array => [
            'name' => $v['name'],
            'weight' => $v['weight'],
            'key' => strtolower($v['name']),
        ], $test['variants']);
        $names = array_column($versions, 'key');
        $setAt = $store->variantsSetAt($this->userId, $landingPageId);

        // 202_tracking_c4 is shared by every account; its rows are names,
        // and the click (de.user_id) is what is the account's.
        return [
            'test' => [
                'kind' => 'landing_page',
                'landing_page_id' => $landingPageId,
                'name' => (string) $page['landing_page_nickname'],
                'running' => $test['status'] === 1,
            ],
            'versions' => $versions,
            'group' => 'LOWER(c4.c4)',
            'key_type' => 's',
            'join' => ' JOIN 202_tracking_c4 c4 ON c4.c4_id = de.c4_id',
            'where' => ['de.landing_page_id = ?'],
            'binds' => [$landingPageId],
            'types' => 'i',
            'in' => [
                'where' => ['LOWER(c4.c4) IN (' . implode(', ', array_fill(0, count($names), '?')) . ')'],
                'binds' => $names,
                'types' => str_repeat('s', count($names)),
            ],
            'set_at' => $setAt,
            'split_set_at' => $setAt,
            'weights_known' => true,
        ];
    }

    /**
     * A redirector rule's destinations, by the click's rule_redirect_id.
     *
     * @return Test
     */
    public function rotatorRule(int $rotatorId, int $ruleId): array
    {
        $stmt = $this->prepare(
            'SELECT ro.id, ro.name, ru.rule_name FROM 202_rotators AS ro
               JOIN 202_rotator_rules AS ru ON ru.rotator_id = ro.id
              WHERE ro.id = ? AND ro.user_id = ? AND ru.id = ? LIMIT 1'
        );
        $this->bind($stmt, 'iii', $rotatorId, $this->userId, $ruleId);
        $this->execute($stmt, 'Rotator rule lookup failed');
        $rule = $this->resultOf($stmt, 'Rotator rule lookup failed')->fetch_assoc();
        $stmt->close();
        if (!is_array($rule)) {
            throw new NotFoundException('Rotator rule not found');
        }

        // The destinations, named as Setup › Redirector names them: the
        // destination's own name, else its campaign's or page's (the
        // account's only), else its URL.
        $stmt = $this->prepare(
            'SELECT rr.id, rr.weight, rr.name, rr.redirect_url, rr.auto_monetizer, rr.redirect_campaign, rr.redirect_lp,
                    ca.aff_campaign_id, ca.aff_campaign_name, ca.aff_campaign_deleted,
                    lp.landing_page_id, lp.landing_page_nickname, lp.landing_page_deleted
               FROM 202_rotator_rules_redirects AS rr
               LEFT JOIN 202_aff_campaigns AS ca ON ca.aff_campaign_id = rr.redirect_campaign AND ca.user_id = ?
               LEFT JOIN 202_landing_pages AS lp ON lp.landing_page_id = rr.redirect_lp AND lp.user_id = ?
              WHERE rr.rule_id = ?
              ORDER BY rr.id'
        );
        $this->bind($stmt, 'iii', $this->userId, $this->userId, $ruleId);
        $this->execute($stmt, 'Rotator rule destinations lookup failed');
        $result = $this->resultOf($stmt, 'Rotator rule destinations lookup failed');
        $destinations = [];
        while ($row = $result->fetch_assoc()) {
            $destinations[] = $row;
        }
        $stmt->close();
        if (count($destinations) < 2) {
            throw new NotFoundException(
                "Rule $ruleId sends every visitor to " . ($destinations === [] ? 'no destination' : 'one destination')
                . ': a rule split-tests when it has two destinations or more.'
            );
        }

        $versions = [];
        $taken = [];
        foreach ($destinations as $d) {
            $id = (int) $d['id'];
            $name = '';
            foreach (['name', 'aff_campaign_name', 'landing_page_nickname', 'redirect_url'] as $field) {
                $name = trim((string) ($d[$field] ?? ''));
                // Setup names a URL destination with a link to it (ajax/rotator.php); its name is the URL.
                if ($name !== '' && !($field === 'name' && str_starts_with($name, 'URL: <a href='))) {
                    break;
                }
            }
            if ($name === '' && $d['auto_monetizer'] !== null) {
                $name = 'Auto monetizer';
            }
            $name = $name === '' ? "Destination $id" : mb_substr($name, 0, 80);
            if (isset($taken[$name])) {
                $name .= " (#$id)";
            }
            $taken[$name] = true;
            $versions[] = ['id' => $id, 'name' => $name, 'weight' => RuleSplitTime::weight($d['weight']), 'key' => (string) $id,
                'gone' => self::gone($d), 'usable' => RuleDestination::isUsable($d)];
        }
        $setAt = RuleSplitTime::of(new Connection($this->db), $rotatorId, $ruleId);

        return [
            'test' => [
                'kind' => 'rotator_rule',
                'rotator_id' => $rotatorId,
                'rule_id' => $ruleId,
                'name' => (string) $rule['name'] . ' › ' . (string) $rule['rule_name'],
            ],
            'versions' => $versions,
            'group' => 'de.rule_redirect_id',
            'key_type' => 'i',
            'join' => '',
            'where' => ['de.rotator_id = ?', 'de.rule_id = ?'],
            'binds' => [$rotatorId, $ruleId],
            'types' => 'ii',
            'in' => ['where' => [], 'binds' => [], 'types' => ''],
            'set_at' => $setAt === null ? null : $setAt + 1,
            'split_set_at' => $setAt,
            'weights_known' => $setAt !== null,
        ];
    }

    /**
     * Whether nobody has said when the split the clicks are read by was set:
     * none is recorded ($weightsKnown false), and the reader named no day to
     * count from (time_from 0 is all time).
     *
     * @param array<string, mixed> $params
     */
    public static function undated(bool $weightsKnown, array $params): bool
    {
        return !$weightsKnown && in_array($params['time_from'] ?? '', ['', '0', 0], true);
    }

    /**
     * What a destination no longer has, for the version every visitor would
     * be sent to: null when it is there. The redirect goes on sending
     * visitors to a campaign or page removed in Setup (RuleDestination), so
     * a running split does not stop; sending everyone there is refused.
     *
     * @param array<string, mixed> $d a destination with its joins
     */
    private static function gone(array $d): ?string
    {
        if (!RuleDestination::isUsable($d)) {
            return 'it has no campaign, landing page or URL of this account to send visitors to';
        }
        if (!empty($d['redirect_campaign'])) {
            return (int) $d['aff_campaign_deleted'] === 0 ? null : 'its campaign was removed in Setup';
        }

        return !empty($d['redirect_lp']) && (int) $d['landing_page_deleted'] !== 0
            ? 'its landing page was removed in Setup'
            : null;
    }

    /** The SQL of a click that converted and kept a sale (KEPT_SALE), on the clicks `de` read from $shown. */
    public static function keptSale(ShowRows $shown): string
    {
        return sprintf(self::KEPT_SALE, $shown->logsOf('r'), $shown->counted('r'));
    }

    /**
     * Where the test's clicks are counted from: the time its variants or
     * weights were last set, when the window asked for starts before it
     * (or has no start); null when the window stands as asked.
     *
     * @param Test $t
     * @param array<string, mixed> $params
     */
    public function countedFrom(array $t, array $params): ?int
    {
        [$from] = ReportFilter::bounds($params, fn (): string => $this->accountTimezone());

        return $t['set_at'] !== null && ($from === null || $from < $t['set_at']) ? $t['set_at'] : null;
    }

    /**
     * What the test's clicks cost, over the window as span() reads it.
     *
     * @param array<string, mixed> $params
     */
    public function cost(array $params, ?int $countedFrom): SplitTestCost
    {
        [$from, $to] = ReportFilter::bounds($params, fn (): string => $this->accountTimezone());

        return SplitTestCost::over(new Connection($this->db), $this->userId, $countedFrom ?? $from, $to);
    }

    /**
     * The account's clicks, narrowed by the window and the reports' filters
     * (ReportFilter), `show` being `real` unless asked, since a filtered or
     * bot click is no visitor a version won or lost. Nor is an outcome of a
     * repeat visit with no real click to count on (ShowRows): it is left out,
     * since a version's sales are counted per visitor. $own are the answer's
     * own parameters, which are no filter.
     *
     * @param array<string, mixed> $params already through rejectUnknown()
     * @param list<string> $own
     * @return array{0: list<string>, 1: list<int|string>, 2: string, 3: ShowRows} the fourth is what `de` is read from
     */
    public function clicks(array $params, array $own): array
    {
        $params = array_diff_key($params, array_flip($own));
        if (!array_key_exists('show', $params)) {
            $params['show'] = 'real';
        }
        $where = ['de.user_id = ?'];
        $binds = [$this->userId];
        $types = 'i';
        ReportFilter::apply($params, fn (): string => $this->accountTimezone(), $where, $binds, $types);
        $shown = ShowRows::of(new Connection($this->db), $this->userId, ReportFilter::shows($params));
        if (!$shown->isPlain()) {
            $where[] = 'de.clicks > 0';
        }

        return [$where, $binds, $types, $shown];
    }

    /**
     * The test's clicks narrowed to the versions keyed $keys: the FROM,
     * WHERE, binds and types span() reads.
     *
     * @param Test $t
     * @param list<string> $where the test's clicks, clicks()'s narrowed by the test's own `where`
     * @param list<int|string> $binds
     * @param list<string> $keys never none
     * @return array{0: string, 1: list<string>, 2: list<int|string>, 3: string}
     */
    public function testedClicks(array $t, ShowRows $shown, array $where, array $binds, string $types, array $keys): array
    {
        if ($keys === []) {
            throw new \LogicException('No version to narrow the clicks to');
        }
        $values = $t['key_type'] === 'i' ? array_map('intval', $keys) : $keys;

        return [
            $shown->table() . ' de' . $t['join'],
            [...$where, $t['group'] . ' IN (' . implode(', ', array_fill(0, count($keys), '?')) . ')'],
            [...$binds, ...$values],
            $types . str_repeat($t['key_type'], count($keys)),
        ];
    }

    /**
     * The test's clicks by day, in the account's zone, and by the version
     * they reached, oldest day first (SteadySplit reads them).
     *
     * @param Test $t
     * @param list<string> $where the test's clicks, clicks()'s narrowed by the test's own `where`
     * @param list<int|string> $binds
     * @return array<string, array<array-key, int>>
     */
    public function byDay(array $t, ShowRows $shown, array $where, array $binds, string $types): array
    {
        $day = 'DATE(' . LocalTime::datetimeSql('de.click_time', $this->accountTimezone()) . ')';
        $stmt = $this->prepare("SELECT $day AS day, {$t['group']} AS version_key, COUNT(*) AS visitors FROM {$shown->table()} de{$t['join']} WHERE "
            . implode(' AND ', $where) . ' GROUP BY day, version_key ORDER BY day');
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Split test query failed');
        $result = $this->resultOf($stmt, 'Split test query failed');
        $days = [];
        while ($row = $result->fetch_assoc()) {
            $days[(string) $row['day']][(string) $row['version_key']] = (int) $row['visitors'];
        }
        $stmt->close();

        return $days;
    }

    /**
     * When the clicks' first click in the window came, when the window ends
     * (now, at the latest), how many of them came in its last 7 days, and
     * when it starts ($countedFrom, else the window's; null: with the first
     * click).
     * The clicks are testedClicks()'s, the versions under test only: a
     * click outside the test or on a version at weight 0 is no visitor the
     * test still needs.
     *
     * @param array{0: string, 1: list<string>, 2: list<int|string>, 3: string}|null $clicks none when no version is tested
     * @param array<string, mixed> $params
     * @return array{0: ?int, 1: int, 2: int, 3: ?int}
     */
    public function span(?array $clicks, array $params, ?int $countedFrom): array
    {
        [$start, $to] = ReportFilter::bounds($params, fn (): string => $this->accountTimezone());
        $start = $countedFrom ?? $start;
        $end = min(time(), $to ?? PHP_INT_MAX);
        if ($clicks === null) {
            return [null, $end, 0, $start];
        }
        [$from, $where, $binds, $types] = $clicks;
        $stmt = $this->prepare(
            "SELECT MIN(de.click_time) AS first_click, COALESCE(SUM(de.click_time >= ?), 0) AS recent
               FROM $from WHERE " . implode(' AND ', $where)
        );
        $this->bind($stmt, 'i' . $types, $end - 7 * 86400, ...$binds);
        $this->execute($stmt, 'Split test query failed');
        $row = $this->resultOf($stmt, 'Split test query failed')->fetch_assoc();
        $stmt->close();
        if (!is_array($row) || !is_numeric($row['recent'])) {
            throw new DatabaseException('Split test query failed');
        }

        return [$row['first_click'] === null ? null : (int) $row['first_click'], $end, (int) $row['recent'], $start];
    }

    /**
     * A percent parameter: digits with at most two decimals, $default when
     * absent or empty; anything else is refused naming the parameter.
     *
     * @param array<string, mixed> $params
     */
    public static function percent(array $params, string $name, float $default, string $what): float
    {
        if (!array_key_exists($name, $params) || $params[$name] === '') {
            return $default;
        }
        $value = $params[$name];
        $text = is_int($value) || is_float($value) ? (string) $value : (is_string($value) ? $value : '');
        if (preg_match('/^[0-9]{1,4}(\.[0-9]{1,2})?$/D', $text) !== 1) {
            throw new ValidationException("Invalid $name", [$name => ucfirst($what)]);
        }

        return (float) $text;
    }
}
