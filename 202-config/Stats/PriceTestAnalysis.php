<?php

declare(strict_types=1);

namespace Prosper202\Stats;

/**
 * Which price wins a price test on revenue per visitor: for each price, the
 * chance it really earns the most per visitor and the revenue per visitor
 * given up by keeping it if it does not (expected loss), refunds and the
 * cost of a sale taken off; a verdict (clear, safe or open); and a plan:
 * how many visitors would find a difference of `mde` in revenue per
 * visitor, and how many more that is than the test has.
 *
 * The method is the published price test calculator's: each price's buyer
 * rate has a Beta(1 + buyers, 1 + visitors - buyers) posterior (a stated
 * refund rate is taken as known), and a seeded Monte Carlo draws revenue
 * per visitor as rate x (price x (1 - refund share) - cost per sale). The
 * same numbers give the calculator's chances where the app adds nothing to
 * them (PriceTestAnalysisParityTest runs both). What the app changes:
 *
 *  - No call is made, `safe` included, until the prices have 30 buyers
 *    each between them and, when `days` is given, the test has run a week
 *    (the split test's hold, SplitTestAnalysis::MIN_CONVERSIONS and
 *    MIN_DAYS): until then the verdict is open, `held` names the call it
 *    would make and `held_by` what it waits for, and the summary quotes no
 *    chance. Read every day, a test with no hold calls early luck.
 *  - A counted refund share starts from the refund share of every price
 *    together, worth REFUND_PRIOR_BUYERS buyers, not from Beta(1, 1): a
 *    price with a few buyers and no refund among them is not read as
 *    refunding one in (buyers + 2) while the others refund one in fifty.
 *  - A price that is an average sale rather than a price set (`price_sd`,
 *    the standard error of that average) is drawn with that uncertainty,
 *    so versions that sell the same thing at amounts that vary are not
 *    read as priced apart.
 *  - A clear call also needs the split test's sequential test
 *    (SplitTestAnalysis::sequentialP(), a mixture sequential probability
 *    ratio test on the log of one revenue per visitor over another) to find
 *    the pick ahead of every other price at (1 - confidence) / (prices - 1)
 *    each: a posterior chance read every day crosses 95% on luck in a large
 *    share of tests where the prices earn the same, and the sequential
 *    test's false call rate stays at most 1 - confidence however often it
 *    is read (`verdict.sequential_p`). Otherwise the call is safe or open.
 *  - The traffic still needed is sized on `mde`, the smallest difference
 *    in revenue per visitor worth finding, for that sequential test, not on
 *    the difference seen.
 *
 * What the app adds is what the calculator cannot know from a paste: what a refund
 * gave back. A price whose `refund_each` is set (the average amount a
 * refunded buyer got back, from the ledger) draws
 * rate x (price - refund share x refund_each - cost per sale), so a partial
 * refund costs what it cost; without it a refund gives back the price, as in
 * the calculator.
 *
 * @phpstan-type Price array{name: string, price: float, visitors: int, buyers: int, refunds?: int|null, refund_rate?: float|null, refund_each?: float|null, price_sd?: float|null}
 */
final class PriceTestAnalysis
{
    public const DEFAULT_CONFIDENCE = 0.95;
    public const DEFAULT_TOLERANCE = 0.01;
    public const DEFAULT_DRAWS = 40000;
    public const DEFAULT_MDE = 0.10;
    public const MAX_PRICES = 10;
    /** A price with fewer sales than this is named in `few_sales`. */
    public const FEW_SALES = 10;
    /** How many buyers' worth the refund share of every price together counts for in each price's. */
    public const REFUND_PRIOR_BUYERS = 10;
    /** The power the plan sizes the test for. */
    private const POWER = 0.8;
    /** Beyond these, a plan gives no count: the difference is out of reach. */
    public const MAX_PLAN_VISITORS = 1.0e12;
    public const MAX_PLAN_DAYS = 3650.0;

    /** Verdict kinds. */
    public const VERDICTS = ['clear', 'safe', 'open'];

    private function __construct()
    {
    }

    /**
     * @param list<Price> $prices in the order to compare them (cheapest first reads best)
     * @param array{confidence?: float, tolerance?: float, cost_per_sale?: float, draws?: int, monthly_visitors?: float|null, visitors_per_day?: float|null, days?: float|null, mde?: float, split_time_unknown?: bool} $options
     *   confidence: how sure "clear" must be (0.95); tolerance: the share of
     *   the pick's revenue per visitor a "safe" pick may risk (0.01);
     *   cost_per_sale: what each sale costs to make (0); monthly_visitors:
     *   to say the expected loss a month; visitors_per_day: to say how many
     *   days more traffic takes; days: how long the test has run (no call
     *   before a week; unknown when null); mde: the smallest relative
     *   difference in revenue per visitor worth finding (0.10), which the
     *   plan is sized on; split_time_unknown: as SplitTestAnalysis::analyze()
     *   reads it
     * @return array<string, mixed> `problems` (a list) when the numbers cannot be read; else the analysis
     */
    public static function analyze(array $prices, array $options = []): array
    {
        $conf = (float) ($options['confidence'] ?? self::DEFAULT_CONFIDENCE);
        $tol = (float) ($options['tolerance'] ?? self::DEFAULT_TOLERANCE);
        $draws = (int) ($options['draws'] ?? self::DEFAULT_DRAWS);
        $cost = (float) ($options['cost_per_sale'] ?? 0.0);
        $monthly = isset($options['monthly_visitors']) && $options['monthly_visitors'] > 0
            ? (float) $options['monthly_visitors'] : null;
        $daily = isset($options['visitors_per_day']) && $options['visitors_per_day'] > 0
            ? (float) $options['visitors_per_day'] : null;
        $days = isset($options['days']) ? (float) $options['days'] : null;
        $mde = (float) ($options['mde'] ?? self::DEFAULT_MDE);
        if (!(is_finite($mde) && $mde > 0 && $mde <= 10)) {
            throw new \InvalidArgumentException('mde must be above 0 and at most 10');
        }
        if (!($conf > 0.5 && $conf < 1)) {
            throw new \InvalidArgumentException('confidence must be above 0.5 and below 1');
        }
        if (!($tol > 0 && $tol < 1)) {
            throw new \InvalidArgumentException('tolerance must be above 0 and below 1');
        }
        if ($draws < 1000 || $draws > 200000) {
            throw new \InvalidArgumentException('draws must be from 1000 to 200000');
        }
        if (!is_finite($cost) || $cost < 0) {
            throw new \InvalidArgumentException('cost_per_sale must be 0 or more');
        }

        $problems = [];
        if (count($prices) < 2) {
            $problems[] = 'A price test needs at least two prices.';
        }
        if (count($prices) > self::MAX_PRICES) {
            $problems[] = 'A price test has at most ' . self::MAX_PRICES . ' prices.';
        }
        $rows = [];
        $names = [];
        foreach (array_values($prices) as $p) {
            $name = $p['name'];
            if (isset($names[$name])) {
                $problems[] = 'Two prices are named ' . $name . '.';
            }
            $names[$name] = true;
            $n = $p['visitors'];
            $c = $p['buyers'];
            $price = $p['price'];
            $refunds = $p['refunds'] ?? null;
            $rate = $p['refund_rate'] ?? null;
            $each = $p['refund_each'] ?? null;
            $sd = $p['price_sd'] ?? null;
            if ($n < 0 || $c < 0 || ($refunds !== null && $refunds < 0)) {
                throw new \InvalidArgumentException('Visitors, buyers and refunds are counts, never below 0');
            }
            if ($refunds !== null && $rate !== null) {
                throw new \InvalidArgumentException('A price takes a refund count or a refund rate, not both');
            }
            if (!is_finite($price) || $price <= 0) {
                $problems[] = $name . ' has no price above 0.';
            }
            if ($n === 0) {
                $problems[] = $name . ' has no visitors yet.';
            }
            if ($c > $n) {
                $problems[] = $name . ' has more buyers than visitors.';
            }
            if ($refunds !== null && $refunds > $c) {
                $problems[] = $name . ' has more refunds than buyers.';
            }
            if ($rate !== null && !($rate >= 0 && $rate <= 1)) {
                $problems[] = $name . '\'s refund rate is not a share from 0 to 1.';
            }
            if ($each !== null && !(is_finite($each) && $each >= 0)) {
                $problems[] = $name . '\'s refund amount is not 0 or more.';
            }
            if ($sd !== null && !(is_finite($sd) && $sd >= 0)) {
                throw new \InvalidArgumentException('A price\'s standard error is 0 or more');
            }
            $rows[] = [
                'name' => $name, 'price' => $price, 'n' => $n, 'c' => $c,
                'refunds' => $refunds, 'rate' => $rate, 'each' => $each, 'sd' => $sd,
            ];
        }
        if ($problems === []) {
            $sold = array_sum(array_column($rows, 'c'));
            if ($sold === 0) {
                $problems[] = 'No price has a sale yet, so none can be compared on revenue.';
            }
            $above = array_filter($rows, static fn (array $r): bool => $r['price'] > $cost);
            if ($above === []) {
                $problems[] = 'The cost of a sale is at least every price, so every price loses money.';
            }
        }
        if ($problems !== []) {
            return ['problems' => $problems];
        }

        $k = count($rows);
        $N = array_sum(array_column($rows, 'n'));
        $seed = SeededRandom::seedFrom(array_map(
            static fn (array $r): int => $r['n'] * 7 + $r['c'] * 13 + (int) round($r['price'] * 100),
            $rows
        ));
        $core = self::core($rows, $cost, $draws, $seed, true);
        $verdict = self::verdictOf($core, $conf, $tol);
        $sequentialP = self::sequentialP($rows, $cost, $verdict['pick']);
        if ($verdict['kind'] === 'clear' && $sequentialP > 1 - $conf) {
            $verdict['kind'] = $verdict['safe'] ? 'safe' : 'open';
        }
        $kind = $verdict['kind'];
        $heldBy = self::heldFor(array_column($rows, 'c'), $days);
        $held = $kind !== 'open' && $heldBy !== [] ? $kind : null;
        if ($held !== null) {
            $kind = 'open';
        }

        $P = [];
        foreach ($rows as $j => $r) {
            $R = $core['rpv'][$j];
            $C = $core['cr'][$j];
            sort($R);
            sort($C);
            $share = $r['refunds'] !== null ? $r['refunds'] / max(1, $r['c']) : ($r['rate'] ?? 0.0);
            $perSale = self::perSale($r, $share, $cost);
            $P[] = [
                'name' => $r['name'],
                'price' => $r['price'],
                'visitors' => $r['n'],
                'buyers' => $r['c'],
                'refunds' => $r['refunds'],
                'refund_rate' => $r['rate'],
                'refund_share' => $share,
                'refund_each' => $r['each'],
                'buyer_rate' => $r['c'] / $r['n'],
                'buyer_rate_low' => Distributions::quantile($C, 0.05),
                'buyer_rate_high' => Distributions::quantile($C, 0.95),
                'per_sale' => $perSale,
                'revenue_per_visitor_seen' => $r['c'] / $r['n'] * $perSale,
                'revenue_per_visitor' => $verdict['means'][$j],
                'revenue_per_visitor_low' => Distributions::quantile($R, 0.05),
                'revenue_per_visitor_high' => Distributions::quantile($R, 0.95),
                'chance_best' => $core['p_best'][$j],
                'expected_loss' => $core['exp_loss'][$j],
                'loss_per_month' => $monthly !== null ? $core['exp_loss'][$j] * $monthly : null,
                'vs_previous' => null,
            ];
        }
        unset($core);
        // The change in buyers between neighbouring prices.
        for ($j = 1; $j < $k; $j++) {
            $a = $P[$j - 1];
            $b = $P[$j];
            $P[$j]['vs_previous'] = [
                'price_change' => $b['price'] / $a['price'] - 1,
                'buyer_rate_change' => $a['buyer_rate'] > 0 ? $b['buyer_rate'] / $a['buyer_rate'] - 1 : null,
            ];
        }

        $plan = self::plan($rows, $P, $mde, $conf, $daily);

        $few = [];
        foreach ($P as $p) {
            if ($p['buyers'] < self::FEW_SALES) {
                $few[] = $p['name'];
            }
        }
        $ns = array_column($P, 'visitors');
        $warnings = [];
        if ($few !== []) {
            $warnings[] = 'few_sales';
        }
        if (max($ns) > 1.5 * min($ns)) {
            $warnings[] = 'uneven_traffic';
        }

        $out = [
            'prices' => $P,
            'verdict' => [
                'kind' => $kind,
                'pick' => $rows[$verdict['pick']]['name'],
                'price' => $rows[$verdict['pick']]['price'],
                'held' => $held,
                'held_by' => $held !== null ? $heldBy : [],
                'sequential_p' => $sequentialP,
                'summary' => '',
            ],
            'plan' => $plan,
            'few_sales' => $few,
            'warnings' => $warnings,
            'settings' => [
                'confidence' => $conf,
                'tolerance' => $tol,
                'cost_per_sale' => $cost,
                'draws' => $draws,
                'mde' => $mde,
                'monthly_visitors' => $monthly,
                'visitors_per_day' => $daily,
                'days' => $days,
            ],
        ];
        if (($options['split_time_unknown'] ?? false) === true) {
            $out['warnings'][] = 'split_time_unknown';
        }
        $out['verdict']['summary'] = self::summary($out);

        return $out;
    }

    /**
     * Whether the prices have fewer buyers between them than a call waits
     * for when the counts are hidden: the split test's floor
     * (SplitTestAnalysis::shortOfConversions(), 30 for each price).
     *
     * @param list<int> $buyers one per price
     */
    public static function shortOfBuyers(array $buyers): bool
    {
        return SplitTestAnalysis::shortOfConversions($buyers);
    }

    /**
     * A segment's clear call that does not stand once every group read
     * together is counted (PriceTestsController's Holm step-down): held,
     * with no chance quoted, as a call is held for a short run.
     *
     * @param array<string, mixed> $verdict a segment's clear verdict
     * @param list<string> $warnings the row's
     * @return array<string, mixed>
     */
    public static function heldAmongGroups(array $verdict, array $warnings): array
    {
        $verdict['held'] = $verdict['kind'];
        $verdict['kind'] = 'open';
        $verdict['held_by'] = array_values(array_unique([...$verdict['held_by'], 'many_segments']));
        $verdict['summary'] = self::summary([
            'prices' => [['name' => $verdict['pick'], 'price' => $verdict['price'], 'chance_best' => null]],
            'verdict' => $verdict,
            'plan' => null,
            'settings' => [],
            'warnings' => $warnings,
        ]);

        return $verdict;
    }

    /**
     * What a call waits for: `short_run` while the test has run less than a
     * week (unknown days wait for nothing), `few_buyers` while the prices
     * have fewer buyers between them than shortOfBuyers() asks. Buyers are
     * counted between the prices, as the split test counts conversions: a
     * price that sells poorly holds nothing the others cannot settle.
     *
     * @param list<int> $buyers one per price
     * @return list<string>
     */
    public static function heldFor(array $buyers, ?float $days): array
    {
        $heldBy = [];
        if ($days !== null && $days < SplitTestAnalysis::MIN_DAYS) {
            $heldBy[] = 'short_run';
        }
        if (self::shortOfBuyers($buyers)) {
            $heldBy[] = 'few_buyers';
        }

        return $heldBy;
    }

    /**
     * The analysis as a role without campaign data reads it, as
     * SplitTestAnalysis::masked() reads a split test: no count, nothing a
     * count can be worked back from (a rate, a share or an amount that is an
     * exact fraction of one is rounded, the money a month and the traffic
     * still needed are left out), and nothing read from the counts at all
     * while the prices are short of the floor (shortOfBuyers()).
     *
     * @param array<string, mixed> $a an analysis, before CampaignFigures::mask()
     * @return array<string, mixed>
     */
    public static function masked(array $a): array
    {
        if (isset($a['problems'])) {
            return $a;
        }
        $short = self::shortOfBuyers(array_map(static fn (array $p): int => (int) $p['buyers'], $a['prices']));
        foreach ($a['prices'] as &$p) {
            $p = self::maskedPrice($p, $short);
            foreach (['visitors', 'buyers', 'refunds', 'loss_per_month'] as $key) {
                $p[$key] = null;
            }
            if (is_array($p['vs_previous'])) {
                $p['vs_previous'] = [
                    'price_change' => round($p['vs_previous']['price_change'], 2),
                    'buyer_rate_change' => $short ? null : self::places($p['vs_previous']['buyer_rate_change'], 2),
                ];
            }
        }
        unset($p);
        // Which prices are short of 10 buyers says how many they have.
        $a['few_sales'] = [];
        $a['warnings'] = array_values(array_diff($a['warnings'], ['few_sales']));
        $a['settings']['monthly_visitors'] = null;
        $a['settings']['visitors_per_day'] = null;
        if ($short) {
            $a['verdict'] = self::tooEarly($a['warnings']);
            $a['plan'] = null;

            return $a;
        }
        $a['verdict']['price'] = round($a['verdict']['price'], 2);
        $a['verdict']['sequential_p'] = self::pValue($a['verdict']['sequential_p']);
        if (is_array($a['plan'])) {
            $a['plan']['visitors_needed_per_price'] = null;
            $a['plan']['more_visitors'] = null;
            $a['plan']['more_visitors_per_price'] = null;
            if (isset($a['plan']['more_days'])) {
                $a['plan']['more_days'] = (int) self::figures((float) $a['plan']['more_days'], 1);
            }
        }
        $a['verdict']['summary'] = self::summary($a);

        return $a;
    }

    /**
     * A segment's row of a price test (PriceTestsController's segments) as a
     * role without campaign data reads it: as masked() reads the whole test,
     * with nothing read from the counts while the segment or the whole test
     * is short of the floor.
     *
     * @param array<string, mixed> $row a row, before CampaignFigures::mask()
     * @param array<string, float> $priceOf each price's price, by name
     * @return array<string, mixed>
     */
    public static function maskedSegment(array $row, array $priceOf, bool $testShort, float $tolerance): array
    {
        if ($row['problems'] !== [] || !is_array($row['verdict'])) {
            return $row;
        }
        $short = $testShort || self::shortOfBuyers(array_map(static fn (array $v): int => (int) $v['buyers'], $row['versions']));
        foreach ($row['prices'] as &$p) {
            $p = self::maskedPrice($p, $short);
        }
        unset($p);
        if ($short) {
            $row['verdict'] = self::tooEarly($row['warnings']);
            $row['differs'] = false;

            return $row;
        }
        $row['verdict']['price'] = round($row['verdict']['price'], 2);
        $row['verdict']['sequential_p'] = self::pValue($row['verdict']['sequential_p']);
        $row['verdict']['summary'] = self::summary([
            'prices' => array_map(static fn (array $p): array => $p + ['price' => $priceOf[$p['name']] ?? 0.0], $row['prices']),
            'verdict' => $row['verdict'],
            'plan' => null,
            'settings' => ['tolerance' => $tolerance],
            'warnings' => $row['warnings'],
        ]);

        return $row;
    }

    /**
     * One price's figures rounded to what the role needs, or left out when
     * the test is short of the floor. A price and what a refund gave back
     * are amounts the role reads, kept to the cent.
     *
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private static function maskedPrice(array $p, bool $short): array
    {
        foreach (['price', 'refund_each'] as $key) {
            if (array_key_exists($key, $p)) {
                $p[$key] = self::places($p[$key], 2);
            }
        }
        $rules = [
            'buyer_rate' => [4, null], 'buyer_rate_low' => [4, null], 'buyer_rate_high' => [4, null],
            'refund_share' => [2, null], 'per_sale' => [2, null],
            'revenue_per_visitor' => [null, 2], 'revenue_per_visitor_low' => [null, 2], 'revenue_per_visitor_high' => [null, 2],
            'revenue_per_visitor_seen' => [null, 2], 'expected_loss' => [null, 2],
        ];
        foreach ($rules as $key => [$places, $figures]) {
            if (!array_key_exists($key, $p)) {
                continue;
            }
            $x = $p[$key] === null ? null : (float) $p[$key];
            $p[$key] = $short || $x === null ? null
                : ($places !== null ? round($x, $places) : self::figures($x, (int) $figures));
        }
        if (array_key_exists('chance_best', $p)) {
            $x = $p['chance_best'];
            // A chance short of certain is never rounded up to it.
            $p['chance_best'] = $short || $x === null ? null : ($x < 1 ? min(0.99, round($x, 2)) : 1.0);
        }

        return $p;
    }

    /**
     * @param list<string> $warnings
     * @return array{kind: string, pick: null, price: null, held: null, held_by: list<string>, summary: string}
     */
    private static function tooEarly(array $warnings): array
    {
        return [
            'kind' => 'open',
            'pick' => null,
            'price' => null,
            'held' => null,
            'held_by' => [],
            'sequential_p' => null,
            'summary' => SplitTestAnalysis::undated(
                'Too early to call: the test needs more buyers before it can say which price earns the most per visitor.',
                false,
                $warnings
            ),
        ];
    }

    /** A p-value to 2 places, never rounded down: 0.001 reads as 0.01. */
    private static function pValue(mixed $p): ?float
    {
        return $p === null ? null : min(1.0, ceil(round((float) $p * 100, 9)) / 100);
    }

    private static function places(mixed $x, int $places): ?float
    {
        return $x === null ? null : round((float) $x, $places);
    }

    private static function figures(float $x, int $sig): float
    {
        if ($x == 0.0) {
            return $x;
        }

        return round($x, $sig - 1 - (int) floor(log10(abs($x))));
    }

    /**
     * What one sale brings in after refunds and its cost: the calculator's
     * price x (1 - share) - cost, or, with a known refund amount,
     * price - share x refund_each - cost.
     *
     * @param array<string, mixed> $r
     */
    private static function perSale(array $r, float $share, float $cost): float
    {
        return $r['each'] === null
            ? $r['price'] * (1 - $share) - $cost
            : $r['price'] - $share * $r['each'] - $cost;
    }

    /**
     * The Monte Carlo: in each draw, every price's buyer rate (and refund
     * share, when counted) from its posterior, in the calculator's order; the best
     * revenue per visitor of the draw wins it, and every other price loses
     * the gap to it.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{p_best: list<float>, exp_loss: list<float>, means: list<float>, rpv: list<list<float>>, cr: list<list<float>>}
     */
    private static function core(array $rows, float $cost, int $draws, int $seed, bool $keep): array
    {
        $k = count($rows);
        $rng = new SeededRandom($seed);
        [$pa, $pb] = self::refundPrior($rows);
        $A = [];
        foreach ($rows as $r) {
            $counted = $r['refunds'] !== null;
            $A[] = [
                'a' => 1 + $r['c'], 'b' => 1 + $r['n'] - $r['c'],
                'ra' => $counted ? $pa + $r['refunds'] : null,
                'rb' => $counted ? $pb + $r['c'] - $r['refunds'] : null,
                'rate' => $r['rate'] ?? 0.0,
                'price' => $r['price'], 'each' => $r['each'],
                'sd' => ($r['sd'] ?? 0.0) > 0 ? (float) $r['sd'] : null,
            ];
        }
        $wins = array_fill(0, $k, 0);
        $loss = array_fill(0, $k, 0.0);
        $sum = array_fill(0, $k, 0.0);
        $rpv = array_fill(0, $k, []);
        $cr = array_fill(0, $k, []);
        $s = array_fill(0, $k, 0.0);
        for ($d = 0; $d < $draws; $d++) {
            $best = -INF;
            $bi = 0;
            for ($j = 0; $j < $k; $j++) {
                $a = $A[$j];
                $th = self::beta($rng, $a['a'], $a['b']);
                $rf = $a['ra'] !== null ? self::beta($rng, $a['ra'], $a['rb']) : $a['rate'];
                // Drawn last, and only for an average sale, so a stated price
                // draws the calculator's sequence.
                $price = $a['sd'] !== null ? max(0.0, $a['price'] + $a['sd'] * $rng->normal()) : $a['price'];
                $s[$j] = $a['each'] === null
                    ? $th * ($price * (1 - $rf) - $cost)
                    : $th * ($price - $rf * $a['each'] - $cost);
                $sum[$j] += $s[$j];
                if ($keep) {
                    $cr[$j][] = $th;
                    $rpv[$j][] = $s[$j];
                }
                if ($s[$j] > $best) {
                    $best = $s[$j];
                    $bi = $j;
                }
            }
            $wins[$bi]++;
            for ($j = 0; $j < $k; $j++) {
                $loss[$j] += $best - $s[$j];
            }
        }

        return [
            'p_best' => array_map(static fn (int $w): float => $w / $draws, $wins),
            'exp_loss' => array_map(static fn (float $l): float => $l / $draws, $loss),
            'means' => array_map(static fn (float $t): float => $t / $draws, $sum),
            'rpv' => $rpv,
            'cr' => $cr,
        ];
    }

    /**
     * The Beta prior every counted refund share starts from: the share of
     * every price's buyers who refunded, worth REFUND_PRIOR_BUYERS buyers.
     * A price whose few buyers have not refunded yet then reads near the
     * others' share rather than near Beta(1, 1)'s 1 in (buyers + 2), which
     * made every price with no refund look worse the fewer buyers it had.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{0: float, 1: float}
     */
    private static function refundPrior(array $rows): array
    {
        $refunds = 0;
        $buyers = 0;
        foreach ($rows as $r) {
            if ($r['refunds'] !== null) {
                $refunds += $r['refunds'];
                $buyers += $r['c'];
            }
        }
        $share = ($refunds + 0.5) / ($buyers + 1);

        return [self::REFUND_PRIOR_BUYERS * $share, self::REFUND_PRIOR_BUYERS * (1 - $share)];
    }

    /**
     * How many visitors each price needs for a difference of `mde` in
     * revenue per visitor (a ratio of 1 + mde) to be found with 80% power by
     * the sequential test a clear call needs, at the confidence asked split
     * across the comparisons with the best price, and how many more than
     * the test has. Revenue per visitor varies as
     * p(sigma^2 + s^2) - (p s)^2, with p the buyer rate of every price
     * together, s what a sale brings in after refunds and its cost, and
     * sigma^2 what a sale's amount varies by: an average sale's own spread
     * (its standard error squared times its buyers) and the refunds'.
     * Nothing is sized while no price has a buyer or a sale brings nothing,
     * and a size past MAX_PLAN_VISITORS a price is `out_of_reach`: no count
     * is given for it. The days are the slowest price's, each price getting
     * its share of the visitors so far.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $P
     * @return array{mde: float, visitors_needed_per_price: int|null, more_visitors: int|null, more_visitors_per_price: int|null, more_days: int|null, out_of_reach: bool}
     */
    private static function plan(array $rows, array $P, float $mde, float $conf, ?float $daily): array
    {
        $plan = [
            'mde' => $mde, 'visitors_needed_per_price' => null,
            'more_visitors' => null, 'more_visitors_per_price' => null, 'more_days' => null,
            'out_of_reach' => false,
        ];
        $k = count($rows);
        $visitors = array_sum(array_column($rows, 'n'));
        $buyers = array_sum(array_column($rows, 'c'));
        if ($buyers === 0) {
            return $plan;
        }
        $mean = 0.0;
        $spread = 0.0;
        foreach ($rows as $j => $r) {
            $mean += $r['c'] * $P[$j]['per_sale'];
            $refundBack = $r['each'] ?? $r['price'];
            $share = $P[$j]['refund_share'];
            $spread += $r['c'] * (($r['sd'] ?? 0.0) ** 2 * $r['c'] + $share * (1 - $share) * $refundBack ** 2);
        }
        $mean /= $buyers;
        $spread /= $buyers;
        $rate = $buyers / $visitors;
        $perVisitor = $rate * $mean;
        if (!($perVisitor > 0)) {
            return $plan;
        }
        // What one visitor's revenue varies by, over its mean squared: the
        // log of a revenue per visitor over n visitors varies by this over n.
        $relative = ($rate * ($spread + $mean ** 2) - $perVisitor ** 2) / $perVisitor ** 2;
        $need = self::sequentialVisitors($relative, log(1 + $mde), (1 - $conf) / max(1, $k - 1));
        if ($need === null) {
            $plan['out_of_reach'] = true;

            return $plan;
        }
        $short = array_map(static fn (array $r): int => max(0, $need - $r['n']), $rows);
        $more = array_sum($short);
        $plan['visitors_needed_per_price'] = $need;
        $plan['more_visitors'] = $more;
        $plan['more_visitors_per_price'] = max($short);
        if ($daily !== null && $daily > 0) {
            // Each price gets its share of the visitors so far (every price has some).
            $days = 0.0;
            foreach ($rows as $j => $r) {
                $days = max($days, $short[$j] / ($daily * $r['n'] / $visitors));
            }
            $plan['more_days'] = $days > self::MAX_PLAN_DAYS ? null : (int) ceil($days);
            $plan['out_of_reach'] = $days > self::MAX_PLAN_DAYS;
        }

        return $plan;
    }

    /**
     * The visitors each price needs for the sequential test (sequentialP())
     * to find a difference of $delta in log revenue per visitor at level
     * $alpha with POWER: read once at that many, the difference is past the
     * test's boundary with that power, and read every day before, it can
     * only be past it sooner. Null past MAX_PLAN_VISITORS.
     */
    private static function sequentialVisitors(float $relative, float $delta, float $alpha): ?int
    {
        if (!($relative > 0) || !($delta > 0)) {
            return null;
        }
        $zPower = Distributions::inverseNormalCdf(self::POWER);
        $found = static function (float $n) use ($relative, $delta, $alpha, $zPower): bool {
            $v = 2 * $relative / $n;

            return $delta >= (SplitTestAnalysis::boundaryZ($v, $alpha) + $zPower) * sqrt($v);
        };
        $high = 2.0;
        while (!$found($high)) {
            $high *= 2;
            if ($high > 2 * self::MAX_PLAN_VISITORS) {
                return null;
            }
        }
        $low = $high / 2;
        while ($high - $low > 1) {
            $mid = floor(($low + $high) / 2);
            if ($found($mid)) {
                $high = $mid;
            } else {
                $low = $mid;
            }
        }

        return $high > self::MAX_PLAN_VISITORS ? null : (int) $high;
    }

    /** The calculator's beta draw: its normal approximation is kept inside [0, 1]. */
    private static function beta(SeededRandom $rng, float $a, float $b): float
    {
        return min(1.0, max(0.0, $rng->beta($a, $b)));
    }

    /**
     * The pick's sequential p-value against every other price: for each, the
     * split test's mixture SPRT on the log of the pick's revenue per visitor
     * over that price's, times the prices - 1 comparisons (Bonferroni), the
     * largest of them, at most 1; 1 when the pick is not ahead of all.
     * A comparison names the true best whichever price is picked, so a clear
     * call made at p <= 1 - confidence is wrong at most that often.
     *
     * Each revenue per visitor is (buyers + 0.5) / visitors x what a sale
     * brings in (per_sale), half a buyer added so a price with none has a
     * finite estimate; its log varies by ((1 + cv^2) / (buyers + 0.5) - 1 /
     * visitors), cv^2 being what a sale's amount varies by (an average
     * sale's own spread, and the refunds') over its square. A price whose
     * sale brings in nothing earns less than any that brings in something.
     *
     * @param list<array<string, mixed>> $rows
     */
    private static function sequentialP(array $rows, float $cost, int $pick): float
    {
        $k = count($rows);
        $log = [];
        $var = [];
        foreach ($rows as $j => $r) {
            $share = self::refundShareSeen($r);
            $perSale = self::perSale($r, $share, $cost);
            if (!($perSale > 0)) {
                $log[$j] = null;
                $var[$j] = 0.0;
                continue;
            }
            $refundBack = $r['each'] ?? $r['price'];
            $saleVar = ($r['sd'] ?? 0.0) ** 2 * $r['c'] + $share * (1 - $share) * $refundBack ** 2;
            $c = $r['c'] + 0.5;
            $log[$j] = log($c / $r['n'] * $perSale);
            $var[$j] = max(0.0, (1 + $saleVar / $perSale ** 2) / $c - 1 / $r['n']);
        }
        if ($log[$pick] === null) {
            return 1.0;
        }
        $worst = 0.0;
        foreach ($rows as $j => $r) {
            if ($j === $pick || $log[$j] === null) {
                continue;
            }
            $estimate = $log[$pick] - $log[$j];
            $variance = $var[$pick] + $var[$j];
            if (!($estimate > 0) || !($variance > 0)) {
                return 1.0;
            }
            $worst = max($worst, min(1.0, ($k - 1) * SplitTestAnalysis::sequentialP($estimate, $variance)));
        }

        return $worst;
    }

    /** A price's refund share as its counts give it, or its stated rate. */
    private static function refundShareSeen(array $r): float
    {
        return $r['refunds'] !== null ? $r['refunds'] / max(1, $r['c']) : ($r['rate'] ?? 0.0);
    }

    /**
     * The pick is the price with the least expected loss; the call is clear
     * when it is best with the confidence asked, safe when what it risks is
     * within the tolerance of what it earns, and open otherwise.
     *
     * @param array{p_best: list<float>, exp_loss: list<float>, means: list<float>} $c
     * @return array{pick: int, kind: string, safe: bool, means: list<float>}
     */
    private static function verdictOf(array $c, float $conf, float $tol): array
    {
        $pick = 0;
        foreach ($c['exp_loss'] as $j => $l) {
            if ($l < $c['exp_loss'][$pick]) {
                $pick = $j;
            }
        }
        $scale = max(abs($c['means'][$pick]), 1e-9);
        $safe = $c['exp_loss'][$pick] <= $tol * $scale;
        $kind = $c['p_best'][$pick] >= $conf ? 'clear' : ($safe ? 'safe' : 'open');

        return ['pick' => $pick, 'kind' => $kind, 'safe' => $safe, 'means' => $c['means']];
    }

    /**
     * One plain sentence that says what the numbers say and what to do. It
     * names no count of visitors or buyers: a role that may not see a test's
     * figures still reads it (CampaignFigures::PRICE_TEST).
     *
     * @param array<string, mixed> $a
     */
    private static function summary(array $a): string
    {
        return SplitTestAnalysis::undated(self::sentence($a), $a['verdict']['kind'] !== 'open', $a['warnings']);
    }

    /** @param array<string, mixed> $a */
    private static function sentence(array $a): string
    {
        $by = [];
        foreach ($a['prices'] as $p) {
            $by[$p['name']] = $p;
        }
        $pick = $by[$a['verdict']['pick']];
        $label = self::label($pick);
        if (in_array('many_segments', $a['verdict']['held_by'] ?? [], true)) {
            return 'Too early to call in this group: ' . $label . ' is ahead, but not by more than chance gives'
                . ' one of the groups read together. Go by the whole test.';
        }
        $chance = self::percent((float) $pick['chance_best']);
        $article = preg_match('/^(8|1[18](?![0-9]))/', $chance) === 1 ? 'an ' : 'a ';
        if ($a['verdict']['kind'] === 'clear') {
            return $label . ' wins on revenue per visitor: ' . $article . $chance
                . ' chance it earns the most per visitor.';
        }
        if ($a['verdict']['kind'] === 'safe') {
            return $label . ' is the safe pick: it is not certain to earn the most per visitor (' . $article . $chance
                . ' chance), but keeping it risks less than ' . self::percent($a['settings']['tolerance'])
                . ' of what it earns per visitor.';
        }
        $heldBy = $a['verdict']['held_by'] ?? [];
        if (($a['verdict']['held'] ?? null) !== null) {
            $waits = [];
            if (in_array('short_run', $heldBy, true)) {
                $waits[] = 'the test has run a week';
            }
            if (in_array('few_buyers', $heldBy, true)) {
                $waits[] = 'the prices have ' . (SplitTestAnalysis::MIN_CONVERSIONS * count($a['prices'])) . ' buyers between them';
            }
            // No chance is quoted: read every day, an early lead's chance is
            // the luck the hold is there to wait out.
            $text = 'Too early to call: ' . $label . ' is ahead so far. It calls a price once '
                . implode(' and ', $waits) . '.';
        } else {
            $text = 'Too early to call: ' . $label . ' leads with ' . $article . $chance
                . ' chance of earning the most per visitor.';
        }
        $plan = $a['plan'] ?? null;
        // A role without campaign data has the days without the visitors.
        $needsMore = !is_array($plan) ? null
            : ($plan['more_visitors'] !== null ? $plan['more_visitors'] > 0
                : ($plan['more_days'] !== null ? $plan['more_days'] > 0 : null));
        if (is_array($plan) && ($plan['out_of_reach'] ?? false)) {
            return $text . ' Finding a ' . self::mdeText((float) $plan['mde'])
                . ' difference in revenue per visitor is out of reach at this traffic: pick on other grounds'
                . ' or test prices further apart.';
        }
        if ($needsMore !== null) {
            $size = self::mdeText((float) $plan['mde']);
            if ($needsMore) {
                $text .= $plan['more_days'] !== null
                    ? ' Finding a ' . $size . ' difference in revenue per visitor takes about '
                        . ($plan['more_days'] === 1 ? '1 more day' : number_format($plan['more_days']) . ' more days')
                        . ' at the current traffic.'
                    : ' Finding a ' . $size . ' difference in revenue per visitor takes more visitors than it has so far.';
            } elseif (($a['verdict']['held'] ?? null) === null) {
                $text .= ' It has had the visitors to find a ' . $size . ' difference in revenue per visitor,'
                    . ' so the prices most likely earn closer to each other than that: pick on other grounds.';
            }
        }

        return $text;
    }

    /** A price's name, with its price when the name is not already the price. */
    private static function label(array $p): string
    {
        $price = rtrim(rtrim(number_format((float) $p['price'], 2, '.', ''), '0'), '.');

        return str_contains((string) $p['name'], $price) ? (string) $p['name'] : $p['name'] . ' (' . $price . ')';
    }

    /** The difference the plan is sized on, as a percent of up to four decimals. */
    private static function mdeText(float $mde): string
    {
        return rtrim(rtrim(number_format($mde * 100, 4, '.', ','), '0'), '.') . '%';
    }

    private static function percent(float $x): string
    {
        $p = $x * 100;
        // Never round a chance up to a certainty, nor call a sampled one certain.
        if ($p > 99.9 && $p <= 100) {
            return 'more than 99.9%';
        }
        $text = $p > 99 && $p < 100 ? number_format(floor($p * 10) / 10, 1) : number_format($p, abs($p) < 10 ? 1 : 0);

        return (str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text) . '%';
    }
}
