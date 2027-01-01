<?php

declare(strict_types=1);

namespace Tests\Attribution;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionReports;
use Prosper202\Attribution\AttributionRollup;
use Prosper202\Attribution\AttributionWorker;
use Prosper202\Attribution\DefaultModel;
use Prosper202\Attribution\ModelRepository;
use Prosper202\Attribution\ModelType;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\LatestVisit;
use Prosper202\Report\RollupDirty;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Tests\Attribution\Support\AttributionDatabase;

/**
 * The report rollup returns the full computation's answer, byte for byte
 * (plan §7.3, "a performance fix must be shown to return the same answer";
 * CLAUDE.md, Verify your assumptions).
 *
 * Differential: every breakdown is computed twice — by AttributionReports
 * with the rollup, and by the same class with it switched off, which is the
 * full computation the reports ran before PR 13 — and the two results are
 * compared with assertSame over every row, name, sum and total.
 *
 * - Randomized tenants (fixed seeds, so a failure reproduces): sparse (a
 *   handful of conversions over two years), medium and dense, with
 *   multi-touch journeys, bots, clicks that exist twice, credits whose click
 *   is gone, dimension values that are NULL, 0 or nameless, per-campaign
 *   model overrides (to an active and to an inactive model), a second
 *   account in the same hours, and the newest hours not summed yet. Every
 *   dimension, the effective model, an explicit model and a comparison;
 *   ranges that start and end mid-hour, on hour and UTC-day boundaries,
 *   inside one hour, and past the summed frontier; the day dimension in the
 *   account's zone (202_users.user_timezone): UTC, India (+05:30), Nepal
 *   (+05:45), St John's (−03:30, with DST), Kiritimati (+14:00), New York
 *   and Lord Howe (a 30-minute DST shift), the sparse tenant's two years
 *   crossing every one of their changes, and a tenant laid across a New
 *   York and a Lord Howe change of its own. The connection is left at
 *   +07:00, a zone no account is in: neither computation may read it.
 *   P202_ROLLUP_DIFF_SCALE multiplies the tenants' sizes.
 * - Changes after the rollup was summed, through the real writers: a
 *   retraction, a replacement, a partial reversal, a revival, a conversion
 *   recorded for an old hour, a model's config changed, a model switched
 *   off, a campaign override set, the default changed, one click rewritten
 *   and a CPC range update. Each is compared while the hours are dirty (the
 *   report computes them exactly) and after the rollup re-summed them.
 *
 * - A click its conversion's journey lost but a credit still names, both
 *   rewritten and marked (its credit's hour is marked when it is resolved)
 *   and made young (its credit's hour stays dirty); and both click-data
 *   deletions, the hours they touch marked in their transactions.
 *
 * Every comparison that covers summed hours also asserts the rollup served
 * some, or a report that silently fell back to the full computation would
 * pass it.
 *
 * The journey metrics (AttributionReports::journeyMetrics(), the rollup's
 * journey part) are compared the same way, over the same tenants, ranges
 * and changes, with served hours asserted separately: the tenants carry
 * truncated and unidentified journeys, first touches from minutes to forty
 * days before the conversion and after it, journeys missing their first or
 * last position, and converting clicks with no clicks_advance row, with a
 * browser id that has no row, with browser id 0 that has one, two ids of
 * one name and an id named 'Unknown'. A rollup summed before it kept the
 * journey part is shown to be read in full until it is summed again.
 *
 * - Tenants selling in several currencies, with sales another account now
 *   owns: every figure is what one plain statement a dimension sums per
 *   currency, from the credits, from the rollup, from one built part of the
 *   way with hours marked in it, and from one summed before its rows named
 *   a currency, before and after the worker has read what that was.
 *
 * @group integration
 */
final class RollupMatchesFullComputationTest extends TestCase
{
    use AttributionDatabase {
        setUp as private databaseSetUp;
    }

    private const EXTRA_RESET = [
        '202_clicks_tracking', '202_device_models', '202_device_types', '202_keywords', '202_locations_country',
        '202_landing_pages', '202_users_pref', '202_tracking_c1', '202_tracking_c2', '202_tracking_c3', '202_tracking_c4',
    ];

    /** The account zones the day dimension is compared in. */
    private const TIME_ZONES = [
        'UTC', 'Asia/Kolkata', 'Asia/Kathmandu', 'America/St_Johns', 'Pacific/Kiritimati',
        'America/New_York', 'Australia/Lord_Howe',
    ];

    private int $comparisons = 0;
    /** @var array<string, int> dimension => comparisons whose page the rollup's rows chose */
    private array $pagesChosen = [];

    protected function setUp(): void
    {
        $this->databaseSetUp();
        foreach (self::EXTRA_RESET as $t) {
            if (self::$db->query('TRUNCATE TABLE ' . $t) !== true) {
                throw new \RuntimeException('reset failed: ' . $t . ': ' . self::$db->error);
            }
        }
        // A connection zone no account is in.
        self::$db->query("SET time_zone = '+07:00'");
    }

    protected function tearDown(): void
    {
        self::$db?->query("SET time_zone = 'SYSTEM'");
    }

    /** The account's zone, the one its day dimension is read in. */
    private static function accountZone(int $userId, string $zone): void
    {
        self::fixture("UPDATE 202_users SET user_timezone = '$zone' WHERE user_id = $userId");
        self::assertSame($zone, self::scalar("SELECT user_timezone FROM 202_users WHERE user_id = $userId"));
    }

    /** @return array<string, array{0: int, 1: array<string, int>}> */
    public static function tenants(): array
    {
        $scale = max(1, (int) (getenv('P202_ROLLUP_DIFF_SCALE') ?: 1));

        return [
            'sparse: 7 conversions over two years' => [11, ['conversions' => 7, 'span' => 700 * 86400, 'campaigns' => 4]],
            'medium: 300 conversions over 45 days' => [23, ['conversions' => 300 * $scale, 'span' => 45 * 86400, 'campaigns' => 8]],
            'dense: 900 conversions over 3 days' => [37, ['conversions' => 900 * $scale, 'span' => 3 * 86400, 'campaigns' => 6]],
        ];
    }

    /**
     * @dataProvider tenants
     * @param array<string, int> $cfg
     */
    public function testRandomizedTenantsReadTheSameFromTheRollup(int $seed, array $cfg): void
    {
        $t = $this->generate($seed, $cfg);
        $this->assertEachClickCountsOnce($t, $cfg['conversions'] >= 300);
        $this->buildRollup($t['now']);
        $built = (int) self::scalar('SELECT built_through_hour FROM 202_attribution_rollup_state WHERE user_id = 1');
        self::assertGreaterThan(intdiv($t['first'], 3600), $built, 'the rollup summed the tenant\'s hours');
        self::assertLessThan(intdiv($t['last'], 3600), $built, 'and left its newest hours unsummed, which reports compute exactly');

        $ranges = $this->ranges($seed, $t['first'], $t['last'], $built);
        $variants = [
            'effective' => [null, null],
            'first touch' => [$t['models']['first'], null],
            'linear vs default' => [$t['models']['linear'], $t['models']['default']],
            'effective vs first touch' => [null, $t['models']['first']],
        ];
        $served = 0;
        $servedIn = array_fill_keys(self::TIME_ZONES, 0);
        $clicksServed = array_fill_keys([...AttributionReports::dimensions(), ...self::TIME_ZONES], 0);
        $default = $t['models']['default'];
        foreach ($ranges as $label => [$from, $to]) {
            foreach (AttributionReports::dimensions() as $dim) {
                foreach ($variants as $variant => [$model, $compare]) {
                    $served += $this->assertSameAnswer("$label, $dim, $variant", 1, $model, $compare, $t['models']['default'], $dim, $from, $to);
                }
                $clicksServed[$dim] += $this->assertSameClicks("$label, $dim", $default, $dim, $from, $to);
            }
            foreach (self::TIME_ZONES as $tz) {
                self::accountZone(1, $tz);
                foreach ($variants as $variant => [$model, $compare]) {
                    $servedIn[$tz] += $this->assertSameAnswer("$label, day in $tz, $variant", 1, $model, $compare, $t['models']['default'], 'day', $from, $to);
                }
                $clicksServed[$tz] += $this->assertSameClicks("$label, day in $tz", $default, 'day', $from, $to);
            }
            self::accountZone(1, 'UTC');
        }
        foreach ($servedIn as $tz => $hours) {
            self::assertGreaterThan(0, $hours, "the rollup served the day dimension's hours in $tz, or its comparison there proves nothing");
        }
        foreach ($clicksServed as $by => $hours) {
            self::assertGreaterThan(0, $hours, "the rollup served the click cohort's clicks by $by");
        }
        self::assertSame(['c1', 'c2', 'c3', 'c4', 'keyword'], $this->dimensionsPagedInSql());
        // The other account, in the same hours, reads only its own rows.
        $served += $this->assertSameAnswer('the other account', 2, null, null, $t['models']['other'], 'campaign', $t['first'] - 7200, $t['last'] + 7200);
        self::assertGreaterThan(0, $served, 'the rollup served hours; a comparison of the full computation with itself proves nothing');

        if ($cfg['conversions'] >= 300) {
            // The shapes the journey comparisons are for are in the data.
            $all = (new AttributionReports($this->conn, false))->journeyMetrics(1, $t['first'] - 7200, $t['last'] + 7200);
            self::assertSame([], array_keys(array_filter($all['time_to_convert'], static fn (int $n): bool => $n === 0)), 'every time-to-convert bucket is populated');
            self::assertGreaterThan(0, $all['truncated']);
            self::assertGreaterThan(0, $all['unidentified']);
            $browsers = array_column($all['one_touch_by_browser'], 'browser');
            foreach (['Unknown', 'Browser zero', 'Browser 4', 'Browser 1'] as $name) {
                self::assertContains($name, $browsers);
            }
            self::assertGreaterThan(0, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_journey_meta jm JOIN 202_attribution_journeys j ON j.conv_id = jm.conv_id AND j.position = 0 WHERE jm.user_id = 1 AND j.click_time > jm.conv_time'), 'a conversion dated before its first touch');
            self::assertGreaterThan(0, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_journey_meta jm WHERE jm.user_id = 1 AND NOT EXISTS (SELECT 1 FROM 202_attribution_journeys j WHERE j.conv_id = jm.conv_id AND j.position = 0)'), 'a journey missing its first position');
            self::assertGreaterThan(0, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_journey_meta jm WHERE jm.user_id = 1 AND jm.touches > 1 AND NOT EXISTS (SELECT 1 FROM 202_attribution_journeys j WHERE j.conv_id = jm.conv_id AND j.position + 1 = jm.touches)'), 'a journey missing its last position');
            self::assertGreaterThan(0, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_journey_meta jm JOIN 202_attribution_journeys j ON j.conv_id = jm.conv_id AND j.position + 1 = jm.touches JOIN 202_clicks_advance ca ON ca.click_id = j.click_id WHERE jm.user_id = 1 AND ca.browser_id IN (7, 8)'), 'a converting click whose browser has no row');
        }

        $journeysServed = 0;
        foreach ($ranges as $label => [$from, $to]) {
            $journeysServed += $this->assertSameJourneys("$label, journey metrics", 1, $from, $to);
        }
        $journeysServed += $this->assertSameJourneys('the other account, journey metrics', 2, $t['first'] - 7200, $t['last'] + 7200);
        self::assertGreaterThan(0, $journeysServed, 'the rollup served journey hours');
        $full = (new AttributionReports($this->conn));
        $full->breakdownAll(1, null, null, $t['models']['default'], 'keyword', $t['first'] - 7200, $t['last'] + 7200);
        self::assertGreaterThan(0, $full->lastServedHours(), 'the whole range is read from the rollup where it is summed');
    }

    /** @return array<string, array{0: int, 1: array<string, mixed>}> */
    public static function mixedTenants(): array
    {
        $scale = max(1, (int) (getenv('P202_ROLLUP_DIFF_SCALE') ?: 1));

        return [
            'one sale in fifty is foreign' => [41, ['conversions' => 300 * $scale, 'span' => 45 * 86400, 'campaigns' => 8, 'foreign' => 2]],
            'half are' => [43, ['conversions' => 300 * $scale, 'span' => 20 * 86400, 'campaigns' => 6, 'foreign' => 50]],
        ];
    }

    /**
     * @dataProvider mixedTenants
     * @param array<string, int> $cfg
     */
    public function testRandomizedTenantsInSeveralCurrenciesReadWhatAPlainSumSays(int $seed, array $cfg): void
    {
        $t = $this->generate($seed, $cfg);
        self::fixture("INSERT INTO 202_users_pref SET user_id = 1, user_account_currency = 'EUR'");
        self::accountZone(1, 'UTC');
        foreach (['202_conversion_logs', '202_attribution_journey_meta'] as $table) {
            self::fixture("UPDATE $table SET user_id = 2 WHERE user_id = 1 AND conv_id % 29 = 0");
        }
        self::assertGreaterThan(2, (int) self::scalar('SELECT COUNT(DISTINCT currency) FROM 202_conversion_logs WHERE user_id = 1'));
        $this->buildRollup($t['now']);
        $built = (int) self::scalar('SELECT built_through_hour FROM 202_attribution_rollup_state WHERE user_id = 1');
        $ranges = array_intersect_key($this->ranges($seed, $t['first'], $t['last'], $built), array_flip(['everything', 'hour aligned', 'across the summed frontier', 'random 0', 'random 1']));

        self::assertGreaterThan(0, $this->comparePlainly('built', $t, $ranges));

        self::fixture('CREATE TEMPORARY TABLE before_currency AS SELECT user_id, part, dim, model_id, grain, bucket, key_null, dim_key, SUM(n) AS n,
            SUM(credit) AS credit, SUM(revenue) AS revenue, SUM(cost) AS cost FROM 202_attribution_rollup GROUP BY user_id, part, dim, model_id, grain, bucket, key_null, dim_key');
        mt_srand($seed);
        for ($i = 0; $i < 6; $i++) {
            $hour = mt_rand(intdiv($t['first'], 3600), $built - 1);
            self::fixture("INSERT INTO 202_attribution_rollup_dirty (user_id, hour_from, hour_to) VALUES (1, $hour, " . ($hour + mt_rand(0, 40)) . ')');
        }
        $half = intdiv(intdiv($t['first'], 3600) + $built, 2);
        self::fixture("DELETE FROM 202_attribution_rollup WHERE user_id = 1 AND bucket >= IF(grain = 0, $half, $half DIV 24)");
        self::fixture("UPDATE 202_attribution_rollup_state SET built_through_hour = $half WHERE user_id = 1");
        self::assertGreaterThan(0, $this->comparePlainly('built part of the way', $t, $ranges));

        self::fixture('DELETE FROM 202_attribution_rollup');
        self::fixture('DELETE FROM 202_attribution_rollup_dirty');
        self::fixture('INSERT INTO 202_attribution_rollup (user_id, part, dim, model_id, grain, bucket, key_null, dim_key, n, credit, revenue, cost) SELECT * FROM before_currency');
        self::fixture('DROP TEMPORARY TABLE before_currency');
        self::fixture("UPDATE 202_attribution_rollup_state SET built_through_hour = $built, unlabelled_currency = NULL WHERE user_id = 1");
        $this->comparePlainly('summed before the column', $t, $ranges);
        (new AttributionRollup($this->conn, static fn (): int => $t['now']))->sync(1);
        self::assertSame('EUR', self::scalar('SELECT unlabelled_currency FROM 202_attribution_rollup_state WHERE user_id = 1'));
        $this->comparePlainly('and said to be EUR', $t, $ranges);
        $this->buildRollup($t['now']);
        self::assertGreaterThan(0, $this->comparePlainly('and its other hours summed again', $t, $ranges));
        self::assertGreaterThan(0, (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_rollup WHERE user_id = 1 AND part = 4 AND currency = '?'"), 'not every hour was summed again');
    }

    /**
     * @param array{models: array<string, int>} $t
     * @param array<string, array{0: int, 1: int}> $ranges
     * @return int hours the rollup served
     */
    private function comparePlainly(string $context, array $t, array $ranges): int
    {
        $served = 0;
        ['first' => $first, 'linear' => $linear, 'default' => $default] = $t['models'];
        foreach ($ranges as $label => [$from, $to]) {
            foreach (['campaign' => 'c.aff_campaign_id', 'traffic_source' => 'c.ppc_account_id', 'keyword' => 'COALESCE(ca.keyword_id, 0)', 'day' => 'cr.conv_time DIV 86400'] as $dim => $key) {
                foreach ([[$first, $linear], [$linear, $default]] as [$model, $compare]) {
                    foreach ([true, false] as $rollup) {
                        $reports = new AttributionReports($this->conn, $rollup);
                        $all = $reports->breakdownAll(1, $model, $compare, $default, $dim, $from, $to);
                        $served += $reports->lastServedHours();
                        foreach (['' => $model, 'compare_' => $compare] as $prefix => $of) {
                            self::assertSame($this->plainSums($of, $key, "cr.conv_time BETWEEN $from AND $to"), self::sumsOf($all, $prefix, $dim),
                                "$context, $label, $dim, model $of, " . ($rollup ? 'rollup' : 'credits'));
                        }
                    }
                }
                if ($dim !== 'day') {
                    $all = (new AttributionReports($this->conn))->breakdownAll(1, $first, $linear, $default, $dim, $from, $to, AttributionReports::COHORT_CLICK);
                    self::assertSame($this->plainSums($linear, $key, "c.click_time BETWEEN $from AND $to"), self::sumsOf($all, 'compare_', $dim), "$context, $label, $dim, by click");
                }
            }
        }

        return $served;
    }

    /**
     * What each group and the totals ('all') are credited with in each
     * currency: one statement over the credits, their sales and their
     * clicks' last rows. The totals need no click unless the range is one of
     * clicks.
     *
     * @return array<string, array<string, array{0: int, 1: string}>>
     */
    private function plainSums(int $model, string $key, string $range): array
    {
        $last = '(SELECT c1.* FROM 202_clicks c1 WHERE NOT EXISTS (SELECT 1 FROM 202_clicks c2 WHERE c2.click_id = c1.click_id AND c2.click_time > c1.click_time)) c';
        $sales = "FROM 202_attribution_credits cr JOIN 202_conversion_logs cl ON cl.conv_id = cr.conv_id AND cl.user_id = 1";
        $clicks = "$sales JOIN $last ON c.click_id = cr.click_id AND c.user_id = 1 LEFT JOIN 202_clicks_advance ca ON ca.click_id = c.click_id";
        $out = [];
        foreach ([$key => $clicks, "'all'" => str_starts_with($range, 'c.') ? $clicks : $sales] as $by => $source) {
            foreach (self::all("SELECT $by AS k, cl.currency, SUM(cr.credit) AS credit, SUM(cr.revenue) AS revenue $source WHERE cr.model_id = $model AND $range GROUP BY k, cl.currency") as $r) {
                $out[(string) $r['k']][(string) $r['currency']] = [self::credit($r['credit']), (string) $r['revenue']];
            }
        }

        return self::sorted($out);
    }

    /**
     * An answer's figures in plainSums()'s shape: the account's own currency
     * is what the other currencies leave of a row's conversions.
     *
     * @param array<string, mixed> $all
     * @return array<string, array<string, array{0: int, 1: string}>>
     */
    private static function sumsOf(array $all, string $prefix, string $dim): array
    {
        $out = [];
        foreach ([...$all['rows'], ['key' => 'all'] + $all['totals']] as $row) {
            $key = $dim === 'day' && $row['key'] !== 'all' ? (string) intdiv((int) strtotime($row['key'] . ' UTC'), 86400) : (string) $row['key'];
            $own = self::credit($row[$prefix . 'attributed_conversions']);
            foreach ($row[$prefix . 'other_currencies'] ?? [] as $other) {
                $out[$key][(string) $other['currency']] = [self::credit($other['attributed_conversions']), $other['attributed_revenue']];
                $own -= self::credit($other['attributed_conversions']);
            }
            if ($own !== 0) {
                $out[$key]['EUR'] = [$own, $row[$prefix . 'attributed_revenue']];
            } else {
                self::assertSame('0.00000', $row[$prefix . 'attributed_revenue'], 'revenue with no credit');
            }
        }

        return self::sorted($out);
    }

    /**
     * @param array<string, array<string, mixed>> $sums
     * @return array<string, array<string, mixed>>
     */
    private static function sorted(array $sums): array
    {
        array_walk($sums, static fn (array &$by): bool => ksort($by));
        ksort($sums);

        return $sums;
    }

    public function testATimeZoneOffTheHourSplitsOnlyTheHourThatStraddlesMidnight(): void
    {
        // 2025-01-10 18:00 UTC is 23:30 in India: the hour 18:00–19:00 UTC
        // is on two of the account's dates, the hours either side on one.
        $t = $this->generate(5, ['conversions' => 40, 'span' => 3 * 86400, 'campaigns' => 3], 1_736_400_000);
        $this->buildRollup($t['now']);
        $straddling = intdiv(1_736_532_000, 3600);
        self::assertSame([$straddling], AttributionRollup::hoursAcrossLocalDates('Asia/Kolkata', $straddling - 2, $straddling + 2));
        self::assertSame([], AttributionRollup::hoursAcrossLocalDates('UTC', $straddling - 2, $straddling + 2));

        // And the plan computes exactly that hour, and serves the rest.
        self::accountZone(1, 'Asia/Kolkata');
        $window = [$t['first'] - 7200, $t['last'] + 7200];
        $reports = new AttributionReports($this->conn, true);
        $plan = (new \ReflectionMethod(AttributionReports::class, 'rollupPlan'))
            ->invoke($reports, 1, true, [AttributionRollup::EFFECTIVE], $t['models']['default'], 'day', ...[...$window, 'Asia/Kolkata']);
        self::assertIsArray($plan);
        $planned = [];
        foreach ($plan['runs'] as [$a, $b]) {
            $planned = array_merge($planned, range($a, $b));
        }
        self::assertNotContains($straddling, $planned, 'the hour on two dates is computed exactly');
        self::assertContains($straddling - 1, $planned);
        self::assertContains($straddling + 1, $planned);
        self::assertSame([], array_values(array_intersect(
            $planned,
            AttributionRollup::hoursAcrossLocalDates('Asia/Kolkata', $plan['runs'][0][0], $plan['maxHour'])
        )), 'no planned hour is on two dates');
        self::assertGreaterThan(0, $this->assertSameAnswer('India', 1, null, $t['models']['first'], $t['models']['default'], 'day', ...$window));
    }

    /** @return array<string, array{0: string, 1: string}> zone, the UTC instant its offset changes */
    public static function changesOfOffset(): array
    {
        return [
            // An hour on the hour: no UTC hour is on two dates.
            'New York springs forward' => ['America/New_York', '2025-03-09T07:00:00Z'],
            // Half an hour at 02:00 local, 15:30 UTC: the hour 15:00–16:00
            // UTC has two offsets.
            'Lord Howe springs forward' => ['Australia/Lord_Howe', '2025-10-04T15:30:00Z'],
            'New York falls back' => ['America/New_York', '2025-11-02T06:00:00Z'],
        ];
    }

    /**
     * A tenant laid across a change of offset of its own, read with ranges
     * that start and end on either side of it and inside its hour.
     *
     * @dataProvider changesOfOffset
     */
    public function testTheDayAcrossAChangeOfOffsetIsTheFullComputations(string $zone, string $utc): void
    {
        $change = (new \DateTimeImmutable($utc))->getTimestamp();
        $offsets = array_column(\Prosper202\Report\LocalTime::offsets($zone, $change + 86400), 0);
        self::assertContains($change, $offsets, "$zone changes its offset at $utc");
        $t = $this->generate(41, ['conversions' => 120, 'span' => 4 * 86400, 'campaigns' => 3], $change - 2 * 86400);
        $this->buildRollup($t['now']);
        self::accountZone(1, $zone);
        $served = 0;
        foreach ([
            'the four days' => [$t['first'] - 7200, $t['last'] + 7200],
            'from the day before' => [$change - 86400 - 1800, $change + 86400],
            'from inside the hour of the change' => [$change - 1200, $change + 2 * 86400 + 17],
            'ending inside it' => [$change - 3 * 86400, $change + 600],
        ] as $label => [$from, $to]) {
            foreach ([[null, null], [$t['models']['first'], null], [$t['models']['linear'], $t['models']['default']]] as [$m, $c]) {
                $served += $this->assertSameAnswer("$zone, $label", 1, $m, $c, $t['models']['default'], 'day', $from, $to);
            }
        }
        self::assertGreaterThan(0, $served, "$zone: the rollup served hours");
    }

    public function testARollupSummedBeforeItKeptTheJourneyPartIsReadInFullUntilSummedAgain(): void
    {
        $t = $this->generate(19, ['conversions' => 120, 'span' => 6 * 86400, 'campaigns' => 4]);
        $this->buildRollup($t['now']);
        $window = [$t['first'] - 7200, $t['last'] + 7200];
        self::assertGreaterThan(0, $this->assertSameJourneys('summed', 1, ...$window));

        // What a rollup summed before this part existed holds: every other
        // part, no journey rows and no marker.
        self::fixture('DELETE FROM 202_attribution_rollup WHERE user_id = 1 AND part = ' . AttributionRollup::PART_JOURNEYS);
        self::assertSame(0, $this->assertSameJourneys('without the journey part', 1, ...$window), 'the journey counts are computed in full');
        self::assertGreaterThan(0, (new AttributionReports($this->conn))->breakdownAll(1, null, null, $t['models']['default'], 'campaign', ...$window)['totals']['conversions']);

        // The next run marks every built hour, and each is summed again.
        $built = (int) self::scalar('SELECT built_through_hour FROM 202_attribution_rollup_state WHERE user_id = 1');
        $rollup = new AttributionRollup($this->conn, static fn (): int => $t['now']);
        $rollup->sync(1);
        self::assertSame(1, (int) self::scalar('SELECT ' . AttributionRollup::journeysMarkerSql(1)));
        self::assertSame(1, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_rollup_dirty WHERE user_id = 1 AND hour_from = 0 AND hour_to = ' . ($built - 1)), 'every built hour is marked');
        self::assertSame(0, $this->assertSameJourneys('marked, not summed again', 1, ...$window), 'no clean hour lacks journey rows');
        $this->buildRollup($t['now']);
        self::assertGreaterThan(0, $this->assertSameJourneys('summed again', 1, ...$window));
        $rollup->sync(1);
        self::assertSame(0, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_rollup_dirty WHERE user_id = 1 AND hour_from = 0'), 'a rollup that keeps the part is not marked again');
    }

    /**
     * A page is cut from every group, whichever part of the report knows it:
     * the ones only the compared model credits, only assist or only cost
     * tie with one that earned exactly 0, above one that lost money.
     */
    public function testAPageIsCutFromTheGroupsOfEveryPart(): void
    {
        $start = 1_700_006_400; // a UTC midnight, long sealed: the worker's own rollup pass sums it
        $firstTouch = $this->addModel('First', ModelType::FIRST_TOUCH);
        $this->campaign(1, 'accumulate');
        // c1 => when its one click was made, from the window's start; 11 and 16 are one person's, before it.
        $madeAt = [11 => -7_200, 16 => -3_600, 9 => 90_000, 8 => 100_000, 13 => 110_000, 14 => 120_000, 15 => 130_000];
        foreach ($madeAt as $c1 => $seconds) {
            $this->click($c1, 1, $start + $seconds);
            $this->bulk('202_clicks_tracking', ['click_id', 'c1_id', 'c2_id', 'c3_id', 'c4_id'], [[$c1, $c1, 0, 0, 0]]);
            $this->visit($c1, $start + $seconds, self::cookie($c1 === 11 || $c1 === 16 ? 'one' : "person $c1"));
        }
        $this->convert(16, '10', 'T16', $start + 3_600);
        $this->convert(9, '0', 'T9', $start + 93_600);
        $this->convert(8, '-5', 'T8', $start + 103_600);
        $this->work();

        $default = $this->defaultModelId();
        $window = [$start, $start + 2 * 86400 - 1];
        $reports = new AttributionReports($this->conn, true, 1);
        $orders = [
            [null, null, ['16', '11', '13', '14', '15', '9', '8'], 'last touch: 11 only assists'],
            [$firstTouch, $default, ['11', '13', '14', '15', '16', '9', '8'], 'only the compared model credits 16'],
        ];
        foreach ($orders as [$model, $compare, $order, $label]) {
            $by = [1, $model, $compare, $default, 'c1', ...$window];
            $whole = (new AttributionReports($this->conn, false))->breakdownAll(...$by);
            self::assertSame($order, array_column($whole['rows'], 'key'), $label);
            $earned = ['10.00000', '0.00000', '0.00000', '0.00000', '0.00000', '0.00000', '-5.00000'];
            self::assertSame($earned, array_column($whole['rows'], 'attributed_revenue'), $label);
            foreach ($whole['rows'] as $n => $row) {
                $page = ['rows' => [$row], 'totals' => $whole['totals'], 'groups' => 7];
                self::assertSame($page, $reports->breakdown(...[...$by, 1, $n]), "$label, row $n");
            }
            self::assertSame(48, $reports->lastServedHours(), $label);
            $this->assertSamePages($label, $whole, $by);
        }
        self::assertSame(['c1'], $this->dimensionsPagedInSql());

        // From as many values as the clicks of the range carry: 9, 8, 13, 14 and 15.
        $page = ['keys' => null, 'limit' => 3, 'offset' => 0];
        foreach ([5 => 7, 6 => null] as $pagedFrom => $groups) {
            $reports = new AttributionReports($this->conn, true, $pagedFrom);
            $parts = (new \ReflectionMethod($reports, 'rolledParts'))
                ->invoke($reports, 1, [null, null, $default], 'c1', $window[0], $window[1], null, (new \ReflectionMethod($reports, 'ownCurrencies'))->invoke($reports, 1), true, $page);
            self::assertSame($groups, $parts['groups'], "paged from $pagedFrom values");
        }
    }

    /**
     * As testEachJourneyStatementRefusesAPlanTheRollupMovedUnder(), for the
     * statements of a page of the breakdown.
     */
    public function testEachBreakdownStatementRefusesAPlanTheRollupMovedUnder(): void
    {
        $t = $this->generate(31, ['conversions' => 60, 'span' => 4 * 86400, 'campaigns' => 3]);
        $reports = new AttributionReports($this->conn, true);
        $call = static fn (string $method, mixed ...$args): mixed
            => (new \ReflectionMethod(AttributionReports::class, $method))->invoke($reports, ...$args);
        // Whole days, all summed: only such a range's page is chosen in SQL.
        $window = [(intdiv($t['first'], 86400) + 1) * 86400, (intdiv($t['last'], 86400) - 3) * 86400 - 1];
        $dirty = 'INSERT INTO 202_attribution_rollup_dirty (user_id, hour_from, hour_to) VALUES (1, %1$d, %1$d)';
        $linear = $t['models']['linear'];
        $moves = [
            'a planned hour marked dirty' => [true, fn (array $p) => self::fixture(sprintf($dirty, $p['runs'][0][0]))],
            'a changed click unresolved' => [true, fn () => self::fixture(
                'INSERT INTO 202_attribution_rollup_dirty_clicks (user_id, click_id) VALUES (1, 1)'
            )],
            'the frontier moved back' => [true, fn (array $p) => self::fixture(
                'UPDATE 202_attribution_rollup_state SET built_through_hour = ' . $p['maxHour'] . ' WHERE user_id = 1'
            )],
            'an override set' => [false, fn () => self::fixture(
                "UPDATE 202_aff_campaigns SET attribution_model_id = $linear WHERE aff_campaign_id = 1"
            )],
        ];
        foreach ($moves as $label => [$movesEverything, $move]) {
            self::fixture('DELETE FROM 202_attribution_rollup_dirty');
            self::fixture('DELETE FROM 202_attribution_rollup_dirty_clicks');
            $this->buildRollup($t['now']);
            $models = [AttributionRollup::EFFECTIVE];
            $plan = $call('rollupPlan', 1, true, $models, $t['models']['default'], 'c1', ...$window);
            self::assertIsArray($plan, "$label: a plan is made");
            $own = $call('ownCurrencies', 1); $un = $call('unlabelledCurrency', 1, $own);
            $statements = [
                'pageByRevenue' => [$plan, null, null, $own, $un, 3, 0],
                'rolledCredits' => [$plan, null, $own, $un],
                'rolledCost' => [$plan],
                'rolledAssists' => [$plan],
            ];
            foreach ($statements as $method => $args) {
                self::assertNotNull($call($method, ...$args), "$label: before the move $method() reads");
            }
            self::assertCount(3, $call('pageByRevenue', ...$statements['pageByRevenue'])['keys']);
            $move($plan);
            foreach ($statements as $method => $args) {
                if ($movesEverything || $args !== [$plan]) {
                    self::assertNull($call($method, ...$args), "$label: $method() refuses the plan");
                }
            }
            self::fixture('DELETE FROM 202_attribution_rollup WHERE user_id = 1');
            self::fixture('DELETE FROM 202_attribution_rollup_state WHERE user_id = 1');
        }
    }

    /**
     * The window between planning and reading, made deterministic: a plan is
     * made, the rollup moves under it, and each of the journey statements
     * must refuse to answer from it (its own guard, in its own snapshot).
     * No differential run can see a missing guard, since nothing moves
     * between the two there.
     */
    public function testEachJourneyStatementRefusesAPlanTheRollupMovedUnder(): void
    {
        $t = $this->generate(29, ['conversions' => 60, 'span' => 4 * 86400, 'campaigns' => 3]);
        $this->buildRollup($t['now']);
        $reports = new AttributionReports($this->conn, true);
        $call = static fn (string $method, mixed ...$args): mixed => (new \ReflectionMethod(AttributionReports::class, $method))->invoke($reports, ...$args);
        $window = [$t['first'] - 7200, $t['last'] + 7200];
        $moves = [
            'a planned hour marked dirty' => fn (array $plan) => self::fixture('INSERT INTO 202_attribution_rollup_dirty (user_id, hour_from, hour_to) VALUES (1, ' . $plan['runs'][0][0] . ', ' . $plan['runs'][0][0] . ')'),
            'a changed click unresolved' => fn () => self::fixture('INSERT INTO 202_attribution_rollup_dirty_clicks (user_id, click_id) VALUES (1, 1)'),
            'the journey part no longer kept' => fn () => self::fixture('DELETE FROM 202_attribution_rollup WHERE user_id = 1 AND grain = ' . AttributionRollup::GRAIN_MARKER),
            'the frontier moved back' => fn (array $plan) => self::fixture('UPDATE 202_attribution_rollup_state SET built_through_hour = ' . $plan['maxHour'] . ' WHERE user_id = 1'),
        ];
        foreach ($moves as $label => $move) {
            self::fixture('DELETE FROM 202_attribution_rollup_dirty');
            self::fixture('DELETE FROM 202_attribution_rollup_dirty_clicks');
            $this->buildRollup($t['now']);
            (new AttributionRollup($this->conn, static fn (): int => $t['now']))->sync(1);
            $plan = $call('rollupPlan', 1, false, [AttributionRollup::EFFECTIVE], 0, 'journeys', ...$window);
            self::assertIsArray($plan, "$label: a plan is made");
            self::assertNotNull($call('rolledJourneyTallies', $plan), "$label: before the move the tallies read");
            self::assertNotNull($call('rolledJourneyBrowsers', $plan), "$label: before the move the browsers read");
            $move($plan);
            self::assertNull($call('rolledJourneyTallies', $plan), "$label: the tallies refuse the plan");
            self::assertNull($call('rolledJourneyBrowsers', $plan), "$label: the browsers refuse the plan");
            self::fixture('DELETE FROM 202_attribution_rollup WHERE user_id = 1');
            self::fixture('DELETE FROM 202_attribution_rollup_state WHERE user_id = 1');
        }
    }

    public function testChangesAfterTheRollupWasSummedAreReadExactlyUntilItIsSummedAgain(): void
    {
        $base = 1_700_000_000; // long sealed: the worker's own rollup pass sums it
        $this->campaign(1, 'replace');
        $this->campaign(2, 'accumulate');
        $this->campaign(3);
        $first = $this->addModel('First', ModelType::FIRST_TOUCH);
        $linear = $this->addModel('Linear', ModelType::LINEAR);
        $default = $this->defaultModelId();
        $clicks = [];
        for ($i = 1; $i <= 30; $i++) {
            $time = $base + $i * 5_417;
            $this->click($i, 1 + $i % 3, $time, sprintf('0.%02d', $i));
            $this->visit($i, $time, self::cookie('p' . ($i % 7)));
            $clicks[$i] = $time;
        }
        $convs = [];
        foreach ([5, 9, 14, 20, 26, 29] as $n => $c) {
            $convs[$c] = $this->convert($c, (string) (10 + $n), 'T' . $c, $clicks[$c] + 1_800);
        }
        $this->work();
        $window = [$base - 3_000, $base + 40 * 5_417];
        $this->compareAll('summed', $window, $first, $linear, true);

        $worker = new AttributionWorker($this->conn);
        $processOutbox = function () use ($worker): void {
            foreach (self::all('SELECT conv_id, reason, enqueue_seq FROM 202_attribution_pending') as $p) {
                $this->conn->transaction(function () use ($worker, $p): void {
                    $worker->processConversion((int) $p['conv_id'], (string) $p['reason']);
                    self::$db->query('DELETE FROM 202_attribution_pending WHERE conv_id = ' . (int) $p['conv_id']);
                });
            }
        };
        $journeysMoved = [];
        $step = function (string $label, callable $change) use ($processOutbox, $window, $first, $linear, &$journeysMoved): void {
            $before = $this->fullComputation($window, $first, $linear);
            $change();
            $processOutbox();
            $after = $this->fullComputation($window, $first, $linear);
            self::assertNotSame($before, $after, "$label changes what the reports answer, or comparing after it proves nothing");
            if ($before['journeys'] !== $after['journeys']) {
                $journeysMoved[] = $label;
            }
            $this->compareAll("$label (dirty)", $window, $first, $linear, false);
            (new AttributionRollup($this->conn))->run(60);
            self::assertSame(0, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_rollup_dirty WHERE user_id = 1'), "$label: every dirty hour was summed again");
            self::assertSame(0, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_rollup_dirty_clicks WHERE user_id = 1'), "$label: every changed click was resolved");
            $this->compareAll("$label (summed again)", $window, $first, $linear, true);
        };

        $step('a retraction', fn () => $this->ledger->softDelete($convs[9], 1));
        $step('a replacement', fn () => $this->convert(14, '99', 'T14b', $clicks[14] + 7_200));
        $step('a partial reversal', fn () => $this->ledger->record(1, ['click_id' => 20, 'source' => 'postback', 'transaction_id' => 'T20', 'payout' => '-4'], \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID));
        // A non-payable reversal nets nothing, as the ledger says (the click
        // keeps its value; CountedAmount reads payable = 1 reversals only):
        // the reports must not move, from the rollup or the full computation.
        $before = $this->fullComputation($window, $first, $linear);
        $nonPayable = $this->ledger->record(1, ['click_id' => 26, 'source' => 'postback', 'transaction_id' => 'T26', 'payout' => '-5', 'payable' => false], \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID);
        self::assertGreaterThan(0, $nonPayable['convId']);
        self::assertSame('0', (string) self::scalar("SELECT payable FROM 202_conversion_logs WHERE conv_id = {$nonPayable['convId']} AND reverses_conv_id = {$convs[26]}"), 'the row is a non-payable reversal of T26');
        $processOutbox();
        self::assertSame($before, $this->fullComputation($window, $first, $linear), 'a non-payable reversal changes no report');
        $this->compareAll('a non-payable reversal (dirty)', $window, $first, $linear, false);
        (new AttributionRollup($this->conn))->run(60);
        $this->compareAll('a non-payable reversal (summed again)', $window, $first, $linear, true);
        self::assertSame($before, $this->fullComputation($window, $first, $linear), 'nor after the rollup sums the hour again');
        $step('a revival', function () use ($convs): void {
            self::$db->query('UPDATE 202_conversion_logs SET deleted = 0 WHERE conv_id = ' . $convs[9]);
            (new MysqlConversionLedger($this->conn))->enqueue([$convs[9]], 'counted_state');
        });
        $step('a conversion for an old hour', fn () => $this->convert(2, '7', 'T2', $clicks[2] + 60));
        $step('a model\'s config changed', function () use ($linear): void {
            (new ModelRepository($this->conn))->update(1, $linear, 'Linear', 'linear', ModelType::TIME_DECAY, ['half_life_hours' => 5.0], 30, 'active', false, true);
            $w = new AttributionWorker($this->conn);
            $w->fanOutModelRecomputes();
        });
        // Campaign 3 holds most of the conversions, on multi-touch journeys.
        $step('a campaign override set', fn () => self::$db->query("UPDATE 202_aff_campaigns SET attribution_model_id = $first WHERE aff_campaign_id = 3"));
        $step('the default changed', function () use ($first): void {
            self::$db->query('UPDATE 202_attribution_models SET is_default = NULL WHERE user_id = 1');
            self::$db->query("UPDATE 202_attribution_models SET is_default = 1 WHERE model_id = $first");
        });
        $once = function () use ($window): array {
            $all = (new AttributionReports($this->conn, false))
                ->breakdownAll(1, null, null, $this->defaultModelId(), 'campaign', ...$window);
            $revenue = array_map(self::units(...), array_column($all['rows'], 'attributed_revenue'));

            return [array_sum(array_column($all['rows'], 'clicks')), array_sum($revenue)];
        };
        $beforeRewrite = $once();
        $step('one click rewritten', function () use ($clicks): void {
            // What a rotator re-click does to an existing click (rtr.php):
            // the click row again, now, and its keyword, country and browser
            // replaced (a browser the journey metrics name). Each statement
            // is checked: an unchecked one that fails is a change that
            // never happened, compared as though it had.
            $q = static function (string $sql): void {
                if (self::$db->query($sql) !== true) {
                    throw new \RuntimeException('the rewrite failed: ' . self::$db->error);
                }
            };
            $q("INSERT INTO 202_browsers SET browser_id = 3, browser_name = 'Rewritten browser'");
            $this->conn->transaction(function () use ($clicks, $q): void {
                $q('INSERT INTO 202_clicks SET click_id = 14, user_id = 1, aff_campaign_id = 3, ppc_account_id = 0, click_payout = 0, click_cpc = 0.5, click_lead = 0, click_filtered = 0, click_bot = 0, click_time = ' . ($clicks[14] + 90_000));
                $q('REPLACE INTO 202_clicks_advance SET click_id = 14, keyword_id = 77, ip_id = 0, country_id = 3, region_id = 0, city_id = 0, device_id = 0, browser_id = 3, platform_id = 0');
                LatestVisit::refresh($this->conn, 14);
                RollupDirty::click($this->conn, 1, 14);
            });
            self::assertSame('77', self::scalar('SELECT keyword_id FROM 202_clicks_advance WHERE click_id = 14'));
        });
        $visits = (int) self::scalar('SELECT COUNT(*) FROM 202_clicks WHERE click_id = 14');
        self::assertSame(2, $visits, 'click 14 has two visits');
        self::assertSame($beforeRewrite, $once(), 'the re-clicked click is counted once, and its credits once');
        $step('a CPC range update', function () use ($base): void {
            $this->conn->transaction(function () use ($base): void {
                self::$db->query('UPDATE 202_clicks SET click_cpc = 0.77 WHERE user_id = 1 AND click_time BETWEEN ' . ($base + 20_000) . ' AND ' . ($base + 60_000));
                RollupDirty::timeRange($this->conn, 1, $base + 20_000, $base + 60_000);
            });
        });
        // The journey comparisons above proved something only where the
        // change moved the journey metrics: the counts (a conversion gone,
        // back, added, moved to another hour; the converting click's
        // browser) or, for the reversal, the amount the recent list shows.
        // Model, override, default and cost changes move no journey.
        self::assertSame(['a retraction', 'a replacement', 'a partial reversal', 'a revival', 'a conversion for an old hour', 'one click rewritten'], $journeysMoved);
        // A conversion dated before its own click, which is young: the hour
        // of the conversion is summed but left dirty while its journey holds
        // a click younger than the seal, because the redirects that rewrite a
        // young click do not mark it (RollupDirty::HOT_PATH_SECONDS).
        $young = time() - 60;
        $this->click(40, 1, $young);
        $this->visit(40, $young, self::cookie('p1'));
        $this->convert(40, '5', 'T40', $base + 30_000);
        $processOutbox();
        (new AttributionRollup($this->conn))->run(60);
        $hour = intdiv($base + 30_000, 3600);
        self::assertGreaterThan(0, (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_rollup_dirty WHERE user_id = 1 AND hour_from <= $hour AND hour_to >= $hour"), 'the hour holding a young touch stays dirty');
        $this->compareAll('a conversion dated before its young click', $window, $first, $linear, true);
        $before = $this->fullComputation($window, $first, $linear);
        self::$db->query('UPDATE 202_clicks SET aff_campaign_id = 2 WHERE click_id = 40'); // what off.php does, unmarked
        self::assertNotSame($before, $this->fullComputation($window, $first, $linear), 'the young click\'s campaign moved the reports');
        $this->compareAll('a young click rewritten without a mark', $window, $first, $linear, true);

        // The default is the first-touch model now; switch the linear one
        // off (its credits and its rollup rows go in one transaction).
        (new ModelRepository($this->conn))->update(1, $linear, 'Linear', 'linear', ModelType::TIME_DECAY, ['half_life_hours' => 5.0], 30, 'inactive', false, false);
        self::assertSame(0, (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_rollup WHERE model_id = $linear"));
        $this->compareAll('a model switched off', $window, $default, $first, true);
    }

    /**
     * Click-data retention (ClickRetention, the cron job's two deletions)
     * deletes clicks with every row keyed by them while their conversions,
     * journeys and credits stay — and the rollup had summed those clicks
     * into the hours of their own rows and of the conversions whose journeys
     * hold them. The deletion marks those hours in its transactions: while
     * they are marked the reports compute them exactly, and once re-summed
     * the rollup is the full computation over the clicks that remain. The
     * tenant's ids are not in time order (a conversion's clicks are created
     * together), so the scheduled deletion — by id — takes clicks from all
     * over the span, and the automatic one — by time — leaves some small ids.
     */
    public function testClickRetentionLeavesTheRollupExact(): void
    {
        $seed = 23;
        $t = $this->generate($seed, ['conversions' => 300, 'span' => 45 * 86400, 'campaigns' => 8]);
        $this->buildRollup($t['now']);
        $built = (int) self::scalar('SELECT built_through_hour FROM 202_attribution_rollup_state WHERE user_id = 1');
        $all = $this->ranges($seed, $t['first'], $t['last'], $built);
        $ranges = array_intersect_key($all, array_flip(['everything', 'UTC days', 'across the summed frontier', 'random 0', 'random 1', 'random 2']));
        $models = $t['models'];
        $variants = [
            'effective' => [null, null],
            'first touch' => [$models['first'], null],
            'linear vs default' => [$models['linear'], $models['default']],
        ];
        $compare = function (string $label) use ($ranges, $variants, $models): array {
            $served = 0;
            $journeysServed = 0;
            foreach ($ranges as $rangeLabel => [$from, $to]) {
                $journeysServed += $this->assertSameJourneys("$label, $rangeLabel, journey metrics", 1, $from, $to);
                foreach (AttributionReports::dimensions() as $dim) {
                    foreach ($variants as $variant => [$m, $c]) {
                        $served += $this->assertSameAnswer("$label, $rangeLabel, $dim, $variant", 1, $m, $c, $models['default'], $dim, $from, $to);
                    }
                }
                self::accountZone(1, 'Asia/Kolkata');
                $served += $this->assertSameAnswer("$label, $rangeLabel, day in India", 1, null, $models['first'], $models['default'], 'day', $from, $to);
                self::accountZone(1, 'UTC');
            }
            $served += $this->assertSameAnswer("$label, the other account", 2, null, null, $models['other'], 'campaign', $ranges['everything'][0], $ranges['everything'][1]);

            return [$served, $journeysServed];
        };
        $window = $ranges['everything'];
        $full = fn (): array => [
            (new AttributionReports($this->conn, false))->breakdownAll(1, null, null, $models['default'], 'campaign', ...$window),
            (new AttributionReports($this->conn, false))->journeyMetrics(1, ...$window),
        ];

        $maxId = (int) self::scalar('SELECT MAX(click_id) FROM 202_clicks');
        $deletions = [
            'the automatic deletion' => fn (ClickRetention $r): array => $r->deleteOlderThan($t['first'] + intdiv($t['last'] - $t['first'], 3), PHP_INT_MAX),
            'the scheduled deletion' => fn (ClickRetention $r): array => $r->deleteBelow(intdiv($maxId, 2), PHP_INT_MAX),
        ];
        foreach ($deletions as $label => $delete) {
            $before = $full();
            $clicksBefore = (int) self::scalar('SELECT COUNT(DISTINCT click_id) FROM 202_clicks');
            $marksBefore = (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_rollup_dirty WHERE user_id = 1');
            $report = $delete(new ClickRetention($this->conn, 37));
            self::assertTrue($report['complete'], "$label ran to the end");
            self::assertGreaterThan(1, $report['batches'], "$label went in batches");
            self::assertSame($clicksBefore - $report['clicks'], (int) self::scalar('SELECT COUNT(DISTINCT click_id) FROM 202_clicks'));
            self::assertGreaterThan(30, $report['clicks'], "$label deleted clicks");
            self::assertNotSame($before, $full(), "$label changes what the reports answer, or comparing after it proves nothing");
            self::assertGreaterThan($marksBefore, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_rollup_dirty WHERE user_id = 1'), "$label marked the rollup");

            [$served] = $compare("$label (marked)");
            self::assertGreaterThan(0, $served, "$label: the rollup still served the hours it was not marked in");

            $this->buildRollup($t['now']);
            [$served, $journeysServed] = $compare("$label (summed again)");
            self::assertGreaterThan(0, $served, "$label: the rollup served hours once summed again");
            self::assertGreaterThan(0, $journeysServed, "$label: and journey hours");
        }
        self::assertSame(0, (int) self::scalar('SELECT COUNT(*) FROM 202_clicks_advance ca LEFT JOIN 202_clicks c ON c.click_id = ca.click_id WHERE c.click_id IS NULL AND ca.click_id < ' . intdiv($maxId, 2)), 'no clicks_advance row outlived its click below the marker');
    }

    /**
     * A credited click its conversion's journey does not hold — a journey
     * that lost a position keeps that position's credits, and the tenants
     * carry such journeys — in a conversion hour apart from the click's own
     * hours, and in no other journey. Null when the tenant has none.
     *
     * @return array{click: int, conv_time: int, campaign: int}|null
     */
    private function creditOutsideItsJourney(int $beforeTime): ?array
    {
        $rows = self::all(
            "SELECT cr.click_id, cr.conv_time, MIN(c.aff_campaign_id) AS campaign
             FROM 202_attribution_credits cr
             JOIN 202_attribution_models m ON m.model_id = cr.model_id AND m.user_id = 1
             JOIN 202_clicks c ON c.click_id = cr.click_id
             WHERE cr.conv_time < $beforeTime
               AND NOT EXISTS (SELECT 1 FROM 202_attribution_journeys j WHERE j.click_id = cr.click_id)
               AND NOT EXISTS (SELECT 1 FROM 202_clicks h WHERE h.click_id = cr.click_id AND h.click_time DIV 3600 = cr.conv_time DIV 3600)
             GROUP BY cr.click_id, cr.conv_time
             ORDER BY cr.click_id LIMIT 1"
        );

        return $rows === [] ? null : ['click' => (int) $rows[0]['click_id'], 'conv_time' => (int) $rows[0]['conv_time'], 'campaign' => (int) $rows[0]['campaign']];
    }

    /** @return int hours the rollup served, over every variant */
    private function compareAround(string $label, array $models, int $time): int
    {
        $served = 0;
        $window = [$time - 3 * 86400, $time + 3 * 86400];
        foreach (['campaign', 'traffic_source', 'day'] as $dim) {
            foreach ([[null, null], [$models['first'], null], [$models['linear'], $models['default']]] as [$m, $c]) {
                $served += $this->assertSameAnswer("$label, $dim", 1, $m, $c, $models['default'], $dim, ...$window);
            }
        }

        return $served;
    }

    /**
     * The sums are written into the insert as the server gave them, so a
     * refund's sign, the smallest and the largest amounts, and every row on
     * both sides of an insert's end are stored as a GROUP BY reads them.
     */
    public function testTheSumsAreStoredAsTheServerGaveThem(): void
    {
        $t = $this->generate(37, ['conversions' => 400, 'span' => 2 * 86400, 'campaigns' => 6]);
        $set = static fn (string $to, int $every) => self::fixture(
            "UPDATE 202_attribution_credits SET $to WHERE conv_id % $every = 0"
        );
        $set('revenue = -revenue', 3);
        $set('revenue = -0.00001, credit = 0.00000001', 5);
        $set('revenue = 999999.99999, credit = 9.99999999', 7);
        self::fixture('UPDATE 202_clicks SET click_cpc = 99.99999 WHERE click_id % 9 = 0');
        [$from, $to] = [intdiv($t['first'], 3600), intdiv($t['last'], 3600)];
        $rollup = new AttributionRollup($this->conn, static fn (): int => $t['now']);
        $this->conn->transaction(static fn () => $rollup->buildHours(1, $from, $to, $t['models']['default']));

        $models = implode(', ', [$t['models']['default'], $t['models']['first'], $t['models']['linear']]);
        $stored = static fn (int $part, int $dim, string $of): array => self::all(
            'SELECT model_id AS m, bucket AS b, dim_key AS k, SUM(n) AS n, SUM(credit) AS credit,'
            . ' SUM(revenue) AS revenue, SUM(cost) AS cost FROM 202_attribution_rollup'
            . " WHERE user_id = 1 AND grain = 0 AND part = $part AND dim = $dim AND model_id IN ($of)"
            . ' GROUP BY m, b, k ORDER BY m, b, k'
        );
        $summed = static fn (string $m, string $time, string $key, string $sums, string $of): array => self::all(
            "SELECT $m AS m, $time DIV 3600 AS b, COALESCE(ca.$key, 0) AS k, COUNT(*) AS n, $sums $of"
            . ' GROUP BY m, b, k ORDER BY m, b, k'
        );
        $keyword = AttributionRollup::DIMENSION_CODES['keyword'];
        $credits = $summed(
            'cr.model_id',
            'cr.conv_time',
            'keyword_id',
            'SUM(cr.credit) AS credit, SUM(cr.revenue) AS revenue, 0.00000 AS cost',
            'FROM 202_attribution_credits cr JOIN 202_clicks c ON c.click_id = cr.click_id'
            . ' LEFT JOIN 202_clicks_advance ca ON ca.click_id = c.click_id'
            . " WHERE cr.model_id IN ($models) AND " . LatestVisit::isLatest('c')
        );
        self::assertSame($credits, $stored(AttributionRollup::PART_CREDITS, $keyword, $models));
        self::assertSame($summed(
            '0',
            'c.click_time',
            'keyword_id',
            '0.00000000 AS credit, 0.00000 AS revenue, SUM(c.click_cpc) AS cost',
            'FROM 202_clicks c LEFT JOIN 202_clicks_advance ca ON ca.click_id = c.click_id'
            . ' WHERE c.user_id = 1 AND c.click_bot = 0 AND ' . LatestVisit::isLatest('c')
        ), $stored(AttributionRollup::PART_COST, $keyword, '0'));
        // The browsers of the converting clicks are gathered last, so they end the last insert.
        self::assertSame($summed(
            '0',
            'jm.conv_time',
            'browser_id',
            '0.00000000 AS credit, 0.00000 AS revenue, 0.00000 AS cost',
            'FROM 202_attribution_journey_meta jm'
            . ' JOIN 202_attribution_journeys j ON j.conv_id = jm.conv_id AND j.position + 1 = jm.touches'
            . ' LEFT JOIN 202_clicks_advance ca ON ca.click_id = j.click_id WHERE jm.user_id = 1'
        ), $stored(AttributionRollup::PART_JOURNEYS, AttributionRollup::JOURNEY_BROWSER, '0'));

        $written = (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_rollup WHERE user_id = 1 AND grain = 0');
        self::assertGreaterThan(5000, $written, 'the build takes many inserts');
        $revenue = array_column($credits, 'revenue');
        self::assertLessThan(0, min(array_map(floatval(...), $revenue)), 'an hour whose sum is a refund');
        self::assertContains('-0.00001', $revenue);
        self::assertContains('999999.99999', $revenue);
    }

    /**
     * A changed click is resolved into the hours of everything the rollup
     * summed it into: its own rows, the conversions whose journeys hold it,
     * and the conversions whose credits name it. Read from the journeys
     * alone, the hour of a credit whose journey lost the click stayed clean,
     * and once the click was resolved the rollup served that hour stale.
     */
    public function testAResolvedClickMarksTheHourOfACreditItsJourneyLost(): void
    {
        $t = $this->generate(23, ['conversions' => 300, 'span' => 45 * 86400, 'campaigns' => 8]);
        $this->buildRollup($t['now']);
        $built = (int) self::scalar('SELECT built_through_hour FROM 202_attribution_rollup_state WHERE user_id = 1');
        $x = $this->creditOutsideItsJourney(($built - 72) * 3600);
        self::assertNotNull($x, 'the tenant has a credit whose journey lost its click, in an hour the rollup summed');
        $hour = intdiv($x['conv_time'], 3600);
        self::assertSame(0, (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_rollup_dirty WHERE user_id = 1 AND hour_from <= $hour AND hour_to >= $hour"), 'its conversion hour is clean');
        self::assertGreaterThan(0, $this->compareAround('summed', $t['models'], $x['conv_time']), 'the rollup serves that hour');

        $before = $this->fullComputation([$x['conv_time'] - 3 * 86400, $x['conv_time'] + 3 * 86400], $t['models']['first'], $t['models']['linear']);
        // What off.php does to a click leaving its landing page: it takes a
        // campaign, marked in the same transaction.
        $this->conn->transaction(function () use ($x): void {
            self::fixture('UPDATE 202_clicks SET aff_campaign_id = ' . ($x['campaign'] === 1 ? 2 : 1) . ' WHERE click_id = ' . $x['click']);
            RollupDirty::click($this->conn, 1, $x['click']);
        });
        self::assertNotSame($before, $this->fullComputation([$x['conv_time'] - 3 * 86400, $x['conv_time'] + 3 * 86400], $t['models']['first'], $t['models']['linear']), 'the credit moved to another campaign');

        $resolved = (new AttributionRollup($this->conn, static fn (): int => $t['now']))->resolveDirtyClicks(PHP_INT_MAX);
        self::assertSame(1, $resolved);
        self::assertGreaterThan(0, (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_rollup_dirty WHERE user_id = 1 AND hour_from <= $hour AND hour_to >= $hour"), 'the credit\'s conversion hour is marked');
        $this->compareAround('resolved', $t['models'], $x['conv_time']);
        $this->buildRollup($t['now']);
        self::assertGreaterThan(0, $this->compareAround('summed again', $t['models'], $x['conv_time']), 'the rollup serves it again');
    }

    /**
     * An hour whose rows hold a click younger than the seal is summed but
     * left dirty, because the redirects rewrite a young click without a
     * mark (RollupDirty::HOT_PATH_SECONDS). The credits hold clicks too: a
     * young click a credit names, outside its journey, must keep the
     * conversion's hour dirty as one in the journey does.
     */
    public function testAnHourWhoseCreditNamesAYoungClickStaysDirty(): void
    {
        $t = $this->generate(23, ['conversions' => 300, 'span' => 45 * 86400, 'campaigns' => 8]);
        $x = $this->creditOutsideItsJourney($t['now'] - AttributionRollup::SEAL_SECONDS - 3 * 86400);
        self::assertNotNull($x, 'the tenant has a credit whose journey lost its click');
        // The click is recorded again a minute before the rollup's clock: young.
        self::fixture('UPDATE 202_clicks SET click_time = ' . ($t['now'] - 60) . ' WHERE click_id = ' . $x['click']);
        $this->buildRollup($t['now']);
        $hour = intdiv($x['conv_time'], 3600);
        $built = (int) self::scalar('SELECT built_through_hour FROM 202_attribution_rollup_state WHERE user_id = 1');
        self::assertLessThan($built, $hour, 'the conversion hour was summed');
        self::assertGreaterThan(0, (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_rollup_dirty WHERE user_id = 1 AND hour_from <= $hour AND hour_to >= $hour"), 'and left dirty: a credit there names a young click');

        // What off.php does to a young click, unmarked.
        $before = $this->fullComputation([$x['conv_time'] - 3 * 86400, $x['conv_time'] + 3 * 86400], $t['models']['first'], $t['models']['linear']);
        self::fixture('UPDATE 202_clicks SET aff_campaign_id = ' . ($x['campaign'] === 1 ? 2 : 1) . ' WHERE click_id = ' . $x['click']);
        self::assertNotSame($before, $this->fullComputation([$x['conv_time'] - 3 * 86400, $x['conv_time'] + 3 * 86400], $t['models']['first'], $t['models']['linear']), 'the young click\'s campaign moved the reports');
        $this->compareAround('a young credited click rewritten without a mark', $t['models'], $x['conv_time']);
    }

    /**
     * An account with only its default, last-touch model: the touches before
     * the converting click are credited by nothing, and the rollup counts
     * them only as assists, in the conversion's hour — days after their own.
     * Deleting them changes that hour, which only the journey says.
     */
    public function testClickRetentionMarksTheHourOfAnAssistNothingCredits(): void
    {
        $base = 1_700_000_000;
        $this->campaign(1);
        $this->campaign(2);
        $default = $this->defaultModelId();
        for ($i = 1; $i <= 6; $i++) {
            $time = $base + $i * 86_400;
            // Campaign 2's clicks are the three deleted: its only assists.
            $this->click($i, $i <= 3 ? 2 : 1, $time, '0.25');
            $this->visit($i, $time, self::cookie('one person'));
        }
        $this->convert(6, '40', 'T6', $base + 6 * 86_400 + 3_600);
        $this->work();
        self::assertSame([1, 2, 3, 4, 5, 6], self::journeyClicks((int) self::scalar('SELECT MAX(conv_id) FROM 202_conversion_logs')));
        self::assertSame(1, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_credits'), 'last touch credits the converting click alone');
        $window = [$base, $base + 8 * 86_400];
        $this->compareAll('summed', $window, $default, $default, true);
        $before = $this->fullComputation($window, $default, $default);

        $assists = static fn (array $full): array => array_column($full['breakdowns'][0]['rows'], 'assisted_conversions', 'key');
        self::assertSame(1, $assists($before)['2'] ?? null, 'campaign 2 assisted the conversion');
        $report = (new ClickRetention($this->conn))->deleteBelow(4, PHP_INT_MAX);
        self::assertSame(3, $report['clicks']);
        self::assertArrayNotHasKey('2', $assists($this->fullComputation($window, $default, $default)), 'and with its clicks gone it assists nothing');
        $this->compareAll('three assists deleted (marked)', $window, $default, $default, false);
        (new AttributionRollup($this->conn))->run(60);
        self::assertSame(0, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_rollup_dirty WHERE user_id = 1'), 'every marked hour was summed again');
        $this->compareAll('three assists deleted (summed again)', $window, $default, $default, true);
    }

    // --- comparison ---

    /**
     * Every dimension, effective and explicit, under the account's current
     * default (what the API passes).
     *
     * @param array{0: int, 1: int} $window
     */
    private function compareAll(string $label, array $window, int $model, int $other, bool $expectServed): void
    {
        $default = $this->defaultModelId();
        $served = 0;
        $ranges = [
            'whole window' => $window,
            'mid-hour edges' => [$window[0] + 4_321, $window[1] - 2_345],
        ];
        $journeysServed = 0;
        $clicksServed = 0;
        foreach ($ranges as $rangeLabel => [$from, $to]) {
            $journeysServed += $this->assertSameJourneys("$label, $rangeLabel, journey metrics", 1, $from, $to);
            foreach (AttributionReports::dimensions() as $dim) {
                foreach ([[null, null], [$model, $other], [null, $model]] as [$m, $c]) {
                    $served += $this->assertSameAnswer("$label, $rangeLabel, $dim", 1, $m, $c, $default, $dim, $from, $to);
                }
                $clicksServed += $this->assertSameClicks("$label, $rangeLabel, $dim", $default, $dim, $from, $to);
            }
            self::accountZone(1, 'Asia/Kolkata');
            $served += $this->assertSameAnswer("$label, $rangeLabel, day in India", 1, null, $model, $default, 'day', $from, $to);
            self::accountZone(1, 'UTC');
        }
        if ($expectServed) {
            self::assertGreaterThan(0, $served, "$label: the rollup served hours");
            self::assertGreaterThan(0, $journeysServed, "$label: the rollup served journey hours");
            self::assertGreaterThan(0, $clicksServed, "$label: the rollup served the click cohort's clicks");
        }
    }

    /**
     * Every breakdown of the window computed in full, for telling whether a
     * change moved anything.
     *
     * @param array{0: int, 1: int} $window
     * @return array{breakdowns: list<array<string, mixed>>, journeys: array<string, mixed>}
     */
    private function fullComputation(array $window, int $model, int $other): array
    {
        $full = new AttributionReports($this->conn, false);
        $out = [];
        foreach (AttributionReports::dimensions() as $dim) {
            foreach ([[null, null], [$model, $other]] as [$m, $c]) {
                $out[] = $full->breakdownAll(1, $m, $c, $this->defaultModelId(), $dim, $window[0], $window[1]);
            }
        }

        return ['breakdowns' => $out, 'journeys' => $full->journeyMetrics(1, $window[0], $window[1])];
    }

    /** @return int hours the rollup served */
    private function assertSameAnswer(string $context, int $userId, ?int $model, ?int $compare, int $default, string $dim, int $from, int $to): int
    {
        $expected = (new AttributionReports($this->conn, false))->breakdownAll($userId, $model, $compare, $default, $dim, $from, $to);
        $reports = new AttributionReports($this->conn, true);
        $actual = $reports->breakdownAll($userId, $model, $compare, $default, $dim, $from, $to);
        self::assertSame($expected, $actual, "$context [$from, $to]");
        $this->comparisons++;
        $served = $reports->lastServedHours();
        if (in_array($dim, ['keyword', 'c1', 'c2', 'c3', 'c4', 'campaign'], true)) {
            $by = [$userId, $model, $compare, $default, $dim, $from, $to];
            $this->assertSamePages("$context [$from, $to]", $expected, $by);
        }

        return $served;
    }

    /**
     * Pages of the breakdown, and some of its rows by key, against the whole
     * report cut in PHP. Most groups earn nothing, so a page's edge falls
     * among ties.
     *
     * @param array{rows: list<array<string, mixed>>, totals: array<string, mixed>} $whole
     * @param array{0: int, 1: int|null, 2: int|null, 3: int, 4: string, 5: int, 6: int} $by
     */
    private function assertSamePages(string $context, array $whole, array $by): void
    {
        $reports = new AttributionReports($this->conn, true, 1);
        $groups = count($whole['rows']);
        foreach ([[3, 2], [2, $groups]] as [$limit, $offset]) {
            $rows = array_slice($whole['rows'], $offset, $limit);
            self::assertSame(
                ['rows' => $rows, 'totals' => $whole['totals'], 'groups' => $groups],
                $reports->breakdown(...[...$by, $limit, $offset]),
                "$context, $limit rows from $offset"
            );
        }
        $named = array_slice($whole['rows'], 1, 2);
        // Two of the report's keys, one it does not have, and its first row's spelled as no id is.
        $keys = [...array_column($named, 'key'), '987654', '0' . ($whole['rows'][0]['key'] ?? '1')];
        self::assertSame(
            ['rows' => $named, 'totals' => $whole['totals'], 'groups' => count($named)],
            $reports->breakdown(...[...$by, 5, 0, AttributionReports::COHORT_CONVERSION, $keys]),
            "$context, rows by key"
        );
        if ($by[1] === null && $by[2] === null) {
            $parts = (new \ReflectionMethod($reports, 'rolledParts'))
                ->invoke($reports, $by[0], [$by[1], $by[2], $by[3]], $by[4], $by[5], $by[6], null, (new \ReflectionMethod($reports, 'ownCurrencies'))->invoke($reports, $by[0]), true, ['keys' => null, 'limit' => 4, 'offset' => 0]);
            $this->pagesChosen[$by[4]] = ($this->pagesChosen[$by[4]] ?? 0) + (int) isset($parts['groups']);
        }
    }

    /** @return list<string> */
    private function dimensionsPagedInSql(): array
    {
        $dimensions = array_keys(array_filter($this->pagesChosen));
        sort($dimensions);

        return $dimensions;
    }

    /**
     * The click cohort under the default model, whose clicks and cost read
     * the rollup though its credits cannot.
     *
     * @return int hours the rollup served
     */
    private function assertSameClicks(string $context, int $default, string $dim, int $from, int $to): int
    {
        $by = [1, null, null, $default, $dim, $from, $to, AttributionReports::COHORT_CLICK];
        $reports = new AttributionReports($this->conn, true);
        self::assertSame(
            (new AttributionReports($this->conn, false))->breakdownAll(...$by),
            $reports->breakdownAll(...$by),
            "$context, by click [$from, $to]"
        );
        $this->comparisons++;

        return $reports->lastServedHours();
    }

    /** @return int hours the rollup served */
    private function assertSameJourneys(string $context, int $userId, int $from, int $to): int
    {
        $expected = (new AttributionReports($this->conn, false))->journeyMetrics($userId, $from, $to);
        $reports = new AttributionReports($this->conn, true);
        $actual = $reports->journeyMetrics($userId, $from, $to);
        self::assertSame($expected, $actual, "$context [$from, $to]");
        $this->comparisons++;

        return $reports->lastServedHours();
    }

    /**
     * Every click of the tenant counted once by the cost side, however many
     * visits generate() gave it: the re-clicked clicks' earlier rows are not
     * counted, and their credits are counted once, as the credit rows hold
     * them.
     *
     * @param array{first: int, last: int, now: int, models: array<string, int>} $t
     */
    private function assertEachClickCountsOnce(array $t, bool $reClicked): void
    {
        $visits = (int) self::scalar('SELECT COUNT(*) FROM 202_clicks WHERE user_id = 1 AND click_bot = 0');
        $clicks = (int) self::scalar(
            'SELECT COUNT(DISTINCT click_id) FROM 202_clicks WHERE user_id = 1 AND click_bot = 0'
        );
        // Two visits in one second are both latest: none in the tenants.
        $ties = 'SELECT COUNT(*) FROM (SELECT click_id FROM 202_clicks'
            . ' GROUP BY click_id, click_time HAVING COUNT(*) > 1) t';
        self::assertSame(0, (int) self::scalar($ties));
        if ($reClicked) {
            self::assertGreaterThan($clicks, $visits, 'the tenant re-clicks some of its clicks');
        }
        $window = [$t['first'] - 7200, $t['last'] + 7200];
        $linear = $t['models']['linear'];
        $all = (new AttributionReports($this->conn, false))
            ->breakdownAll(1, $linear, null, $t['models']['default'], 'campaign', ...$window);
        self::assertSame($clicks, array_sum(array_column($all['rows'], 'clicks')), 'each click is counted once');
        $credited = (string) self::scalar("SELECT COALESCE(SUM(cr.revenue), 0) FROM 202_attribution_credits cr
            WHERE cr.model_id = $linear AND cr.conv_time BETWEEN {$window[0]} AND {$window[1]}
              AND EXISTS (SELECT 1 FROM 202_clicks c WHERE c.click_id = cr.click_id)");
        $revenue = array_map(self::units(...), array_column($all['rows'], 'attributed_revenue'));
        self::assertSame(self::units($credited), array_sum($revenue), 'each credit is counted once');
    }

    /** A DECIMAL(…, 5) amount as an exact count of its smallest unit. */
    private static function units(string $amount): int
    {
        self::assertMatchesRegularExpression('/^-?\d+\.\d{5}$/D', $amount);

        return (int) str_replace('.', '', $amount);
    }

    // --- data ---

    private function buildRollup(int $now): void
    {
        // Until nothing new is summed. An hour whose journeys hold a click
        // younger than the seal is re-summed and left dirty on every pass
        // (the data has a click row dated after its conversion), so the
        // passes settle at a constant count rather than zero.
        $rollup = new AttributionRollup($this->conn, static fn (): int => $now);
        $previous = -1;
        for ($i = 0; $i < 200; $i++) {
            $report = $rollup->run(3600);
            if ($report->hoursBuilt === 0 && $report->clicksResolved === 0 && $report->hoursRebuilt === $previous) {
                return;
            }
            $previous = $report->hoursRebuilt;
        }
        self::fail('the rollup did not settle');
    }

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    private function ranges(int $seed, int $first, int $last, int $builtHour): array
    {
        mt_srand($seed * 7 + 1);
        $span = max(1, $last - $first);
        $h = intdiv($first, 3600) + 1;
        $d = intdiv($first, 86400) + 1;
        $ranges = [
            'everything' => [$first - 7200, $last + 7200],
            'hour aligned' => [$h * 3600, ($h + 30) * 3600 - 1],
            'UTC days' => [$d * 86400, ($d + 2) * 86400 - 1],
            'one second either side of an hour' => [$h * 3600 - 1, ($h + 5) * 3600],
            'inside one hour' => [$h * 3600 + 100, $h * 3600 + 3000],
            'across the summed frontier' => [$builtHour * 3600 - 5 * 86400 - 17, $last + 60],
            'only unsummed hours' => [$builtHour * 3600 + 1, $last + 60],
        ];
        for ($i = 0; $i < 6; $i++) {
            $from = $first - 3600 + mt_rand(0, $span);
            $ranges["random $i"] = [$from, $from + mt_rand(1, $span)];
        }

        return $ranges;
    }

    /**
     * A tenant (user 1) and a neighbour (user 2), written directly: the
     * rollup sums whatever the tables hold, so the shapes the writers can
     * leave — and a few they should not, like a credit whose click is gone —
     * are all here.
     *
     * @param array<string, int> $cfg
     * @return array{first: int, last: int, now: int, models: array<string, int>}
     */
    private function generate(int $seed, array $cfg, ?int $base = null): array
    {
        mt_srand($seed);
        $base ??= 1_735_000_000 + mt_rand(0, 3_599_999);
        $span = $cfg['span'];
        $campaigns = $cfg['campaigns'];

        $repo = new ModelRepository($this->conn);
        $models = [
            'default' => $this->defaultModelId(),
            'first' => $this->addModel('First', ModelType::FIRST_TOUCH),
            'linear' => $this->addModel('Linear', ModelType::LINEAR),
            'off' => $repo->insert(1, 'Off', 'off', ModelType::FIRST_TOUCH, [], 30, 'inactive', false),
        ];
        self::fixture("INSERT INTO 202_users SET user_id=2, user_name='other', user_email='x@example.test', user_time_register=1, user_deleted=0, user_active=1");
        $models['other'] = DefaultModel::ensureFor($this->conn, 2);

        for ($c = 1; $c <= $campaigns; $c++) {
            $override = match ($c) {
                2 => $models['first'],
                3 => $models['off'],
                4 => $models['linear'],
                default => null,
            };
            $this->campaign($c, 'accumulate', $override);
        }
        self::fixture("INSERT INTO 202_aff_campaigns SET aff_campaign_id=900, user_id=2, aff_network_id=1, aff_campaign_name='Other', aff_campaign_url='http://x', aff_campaign_payout=1, aff_campaign_time=1, aff_campaign_foreign_payout=1");
        $this->bulk('202_ppc_accounts', ['ppc_account_id', 'user_id', 'ppc_network_id', 'ppc_account_name'], array_map(static fn (int $i): array => [$i, 1, 1, "'Source $i'"], range(1, 4)));
        $this->bulk('202_landing_pages', ['landing_page_id', 'user_id', 'landing_page_nickname'], array_map(static fn (int $i): array => [$i, 1, "'Page $i'"], range(1, 3)));
        $this->bulk('202_keywords', ['keyword_id', 'keyword'], array_map(static fn (int $i): array => [$i, "'kw $i'"], range(1, 38)));
        $this->bulk('202_locations_country', ['country_id', 'country_code', 'country_name'], array_map(static fn (int $i): array => [$i, "'C$i'", "'Country $i'"], range(1, 12)));
        $this->bulk('202_device_types', ['type_id', 'type_name'], array_map(static fn (int $i): array => [$i, "'Type $i'"], range(1, 3)));
        $this->bulk('202_device_models', ['device_id', 'device_name', 'device_type'], array_map(static fn (int $i): array => [$i, "'Model $i'", 1 + $i % 4], range(1, 6)));
        foreach (['c1', 'c2', 'c3', 'c4'] as $cn) {
            $this->bulk("202_tracking_$cn", ["{$cn}_id", $cn], array_map(static fn (int $i): array => [$i, "'$cn value $i'"], range(1, 5)));
        }
        // Browsers 7 and 8 have no row; 4 and 5 share a name; 6 is named
        // what a missing one reads as; 0 has a row (which only a session
        // that keeps an explicit 0 can insert).
        $this->bulk('202_browsers', ['browser_id', 'browser_name'], [[1, "'Browser 1'"], [2, "'Browser 2'"], [3, "'Browser 3'"], [4, "'Browser 4'"], [5, "'Browser 4'"], [6, "'Unknown'"]]);
        self::$db->query("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_AUTO_VALUE_ON_ZERO'");
        $zero = self::$db->query("INSERT INTO 202_browsers SET browser_id = 0, browser_name = 'Browser zero'");
        self::$db->query("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
        self::assertTrue($zero, 'browser 0 inserted: ' . self::$db->error);
        self::assertSame('Browser zero', self::scalar('SELECT browser_name FROM 202_browsers WHERE browser_id = 0'));

        $clickId = 0;
        $convId = 0;
        $clickRows = [];
        $advance = [];
        $tracking = [];
        $convRows = [];
        $meta = [];
        $journeys = [];
        $credits = [];
        $campaignOf = [];
        $newClick = function (int $user, int $time) use (&$clickId, &$clickRows, &$advance, &$tracking, &$campaignOf, $campaigns): int {
            $id = ++$clickId;
            $campaign = $user === 2 ? 900 : mt_rand(1, $campaigns + 1); // campaign $campaigns+1 has no row
            $row = [$id, $user, $campaign, mt_rand(0, 5), mt_rand(0, 4), sprintf("'%.5f'", mt_rand(0, 99_999) / 100_000), mt_rand(0, 19) === 0 ? 1 : 0, $time];
            $clickRows[] = $row;
            $campaignOf[$id] = $campaign;
            if (mt_rand(0, 49) === 0) {
                // The same click_id twice, as a rotator re-click leaves it.
                $again = $row;
                $again[2] = mt_rand(1, $campaigns);
                $again[7] = $time + mt_rand(0, 90_000);
                $clickRows[] = $again;
            }
            if (mt_rand(0, 9) > 0) {
                $advance[] = [$id, mt_rand(0, 40), mt_rand(0, 13), mt_rand(0, 7), mt_rand(0, 8)];
            }
            if (mt_rand(0, 4) > 0) {
                $tracking[] = [$id, mt_rand(0, 6), mt_rand(0, 6), mt_rand(0, 6), mt_rand(0, 6)];
            }

            return $id;
        };

        $first = PHP_INT_MAX;
        $last = 0;
        $plan = [];
        for ($i = 0; $i < $cfg['conversions']; $i++) {
            $plan[] = [1, $base + mt_rand(0, $span)];
        }
        for ($i = 0; $i < max(2, intdiv($cfg['conversions'], 10)); $i++) {
            $plan[] = [2, $base + mt_rand(0, $span)];
        }
        foreach ($plan as [$user, $convTime]) {
            $touches = mt_rand(1, 5);
            $times = [];
            for ($k = 0; $k < $touches; $k++) {
                $times[] = $convTime - (mt_rand(0, 3) === 0 ? mt_rand(0, 40 * 86400) : mt_rand(0, 5 * 86400));
            }
            sort($times);
            if (mt_rand(0, 24) === 0) {
                // A conversion dated before its clicks (the first touch after it).
                $times = array_map(static fn (int $tm): int => $tm + 40 * 86400 + mt_rand(1, 7200), $times);
            }
            $ids = array_map(fn (int $tm): int => $newClick($user, $tm), $times);
            if (mt_rand(0, 99) === 0) {
                $ids[0] = 5_000_000 + $clickId; // a touch whose click row is gone
            }
            $id = ++$convId;
            $amount = mt_rand(1, 50_000) / 100;
            $last_click = $ids[$touches - 1];
            $convCampaign = $user === 2 ? 900 : (mt_rand(0, 9) === 0 ? mt_rand(1, $campaigns) : ($campaignOf[$last_click] ?? 1));
            $convRows[] = [$id, $last_click, $convCampaign, sprintf("'%.5f'", $amount), $user, $times[$touches - 1], $convTime, "'d$id'", "'" . $this->currencyOf($seed, $id, $cfg['foreign'] ?? null) . "'"];
            $meta[] = [$id, $user, $convTime, $touches, 30, 1, mt_rand(0, 6) === 0 ? 1 : 0, mt_rand(0, 3) === 0 ? 0 : 1];
            // Now and then a journey missing its first or its last position
            // (what a half-written journey would leave).
            $missing = mt_rand(0, 49) === 0 ? mt_rand(0, 1) * ($touches - 1) : -1;
            foreach ($ids as $pos => $cid) {
                if ($pos !== $missing) {
                    $journeys[] = [$id, $pos, $cid, $times[$pos]];
                }
            }
            $modelFor = $user === 2 ? ['default' => $models['other']] : ['default' => $models['default'], 'first' => $models['first'], 'linear' => $models['linear']];
            foreach ($modelFor as $name => $mid) {
                if ($name === 'default') {
                    $credits[] = [$id, $mid, $last_click, $touches - 1, "'1.00000000'", sprintf("'%.5f'", $amount), $convTime];
                } elseif ($name === 'first') {
                    $credits[] = [$id, $mid, $ids[0], 0, "'1.00000000'", sprintf("'%.5f'", $amount), $convTime];
                } else {
                    foreach (array_unique($ids) as $pos => $cid) {
                        $credits[] = [$id, $mid, $cid, $pos, sprintf("'%.8f'", 1 / $touches), sprintf("'%.5f'", $amount / $touches), $convTime];
                    }
                }
            }
            $first = min($first, $times[0]);
            $last = max($last, $convTime);
        }
        // Clicks nobody converted on: cost only.
        for ($i = 0; $i < intdiv($cfg['conversions'] * 3, 2) + 3; $i++) {
            $newClick(mt_rand(0, 9) === 0 ? 2 : 1, $base + mt_rand(0, $span));
        }

        $this->bulk('202_clicks', ['click_id', 'user_id', 'aff_campaign_id', 'ppc_account_id', 'landing_page_id', 'click_cpc', 'click_bot', 'click_time'], $clickRows);
        // Each re-clicked click's latest visit, as the re-click records it.
        self::fixture('INSERT INTO 202_click_latest_visits (click_id, click_time) SELECT click_id, MAX(click_time)'
            . ' FROM 202_clicks GROUP BY click_id HAVING COUNT(*) > 1');
        $this->bulk('202_clicks_advance', ['click_id', 'keyword_id', 'country_id', 'device_id', 'browser_id'], $advance);
        $this->bulk('202_clicks_tracking', ['click_id', 'c1_id', 'c2_id', 'c3_id', 'c4_id'], $tracking);
        $this->bulk('202_conversion_logs', ['conv_id', 'click_id', 'campaign_id', 'click_payout', 'user_id', 'click_time', 'conv_time', 'dedupe_key', 'currency'], $convRows);
        $this->bulk('202_attribution_journey_meta', ['conv_id', 'user_id', 'conv_time', 'touches', 'built_lookback_days', 'built_at', 'truncated', 'identified'], $meta);
        $this->bulk('202_attribution_journeys', ['conv_id', 'position', 'click_id', 'click_time'], $journeys);
        $this->bulk('202_attribution_credits', ['conv_id', 'model_id', 'click_id', 'position', 'credit', 'revenue', 'conv_time'], $credits);

        foreach ($clickRows as $r) {
            $first = min($first, $r[7]);
            $last = max($last, $r[7]);
        }

        return [
            'first' => $first,
            'last' => $last,
            // Summed up to about six hours before the newest data.
            'now' => $last - 6 * 3600 + AttributionRollup::SEAL_SECONDS,
            'models' => $models,
        ];
    }

    /** A credit as an exact count of its eighth decimal. */
    private static function credit(string $credit): int
    {
        self::assertMatchesRegularExpression('/^\d+\.\d{8}$/D', $credit);

        return (int) str_replace('.', '', $credit);
    }

    /** What a sale was in: EUR, or for $foreign percent of them USD, GBP or not recorded. Not drawn from mt_rand(), whose sequence is the tenant. */
    private function currencyOf(int $seed, int $id, ?int $foreign): string
    {
        $draw = crc32("$seed/$id");

        return match (true) {
            $foreign === null => '',
            $draw % 100 >= $foreign => 'EUR',
            default => ['USD', 'GBP', ''][intdiv($draw, 100) % 3],
        };
    }

    /**
     * @param list<string> $columns
     * @param list<list<int|string>> $rows values already SQL literals
     */
    private function bulk(string $table, array $columns, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            self::fixture("INSERT INTO $table (" . implode(', ', $columns) . ') VALUES '
                . implode(', ', array_map(static fn (array $r): string => '(' . implode(', ', $r) . ')', $chunk)));
        }
    }
}
