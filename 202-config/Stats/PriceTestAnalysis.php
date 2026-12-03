<?php

declare(strict_types=1);

namespace Prosper202\Stats;

/**
 * Which price wins a price test on revenue per visitor: for each price, the
 * chance it really earns the most per visitor and the revenue per visitor
 * given up by keeping it if it does not (expected loss), refunds and the
 * cost of a sale taken off; a verdict (clear, safe or open); and, while it
 * is open, how much more traffic would settle it if the rates seen so far
 * hold.
 *
 * The method is the published price test calculator's, ported step for
 * step so the same numbers give the same answer in the calculator and in
 * the app (PriceTestAnalysisParityTest runs both): each price's buyer rate
 * has a Beta(1 + buyers, 1 + visitors - buyers) posterior, a refund count a
 * Beta(1 + refunds, 1 + buyers - refunds) one (a stated refund rate is taken
 * as known), and a seeded Monte Carlo draws revenue per visitor as
 * rate x (price x (1 - refund share) - cost per sale).
 *
 * What the app adds is what the calculator cannot know from a paste: what a refund
 * gave back. A price whose `refund_each` is set (the average amount a
 * refunded buyer got back, from the ledger) draws
 * rate x (price - refund share x refund_each - cost per sale), so a partial
 * refund costs what it cost; without it a refund gives back the price, as in
 * the calculator.
 *
 * @phpstan-type Price array{name: string, price: float, visitors: int, buyers: int, refunds?: int|null, refund_rate?: float|null, refund_each?: float|null}
 */
final class PriceTestAnalysis
{
    public const DEFAULT_CONFIDENCE = 0.95;
    public const DEFAULT_TOLERANCE = 0.01;
    public const DEFAULT_DRAWS = 40000;
    public const MORE_DRAWS = 6000;
    public const MAX_PRICES = 10;
    /** A price with fewer sales than this is named in `few_sales`. */
    public const FEW_SALES = 10;
    /** The traffic multiples the search for "how much more" tries, in order. */
    public const MORE_FACTORS = [1.25, 1.5, 2, 3, 4, 6, 8, 12, 16, 24, 32];

    /** Verdict kinds. */
    public const VERDICTS = ['clear', 'safe', 'open'];

    private function __construct()
    {
    }

    /**
     * @param list<Price> $prices in the order to compare them (cheapest first reads best)
     * @param array{confidence?: float, tolerance?: float, cost_per_sale?: float, draws?: int, monthly_visitors?: float|null, visitors_per_day?: float|null, search_more?: bool} $options
     *   confidence: how sure "clear" must be (0.95); tolerance: the share of
     *   the pick's revenue per visitor a "safe" pick may risk (0.01);
     *   cost_per_sale: what each sale costs to make (0); monthly_visitors:
     *   to say the expected loss a month; visitors_per_day: to say how many
     *   days more traffic takes; search_more: whether to search for how
     *   much more traffic an open test needs (true)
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
        $searchMore = $options['search_more'] ?? true;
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
            $rows[] = [
                'name' => $name, 'price' => $price, 'n' => $n, 'c' => $c,
                'refunds' => $refunds, 'rate' => $rate, 'each' => $each,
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

        // How much more traffic until the call can be made, if the rates seen
        // so far hold: every count scaled by the first multiple that settles it.
        $more = null;
        if ($verdict['kind'] === 'open' && $searchMore) {
            $more = ['factor' => null];
            foreach (self::MORE_FACTORS as $m) {
                $scaled = array_map(static fn (array $r): array => [
                    'n' => $r['n'] * $m, 'c' => $r['c'] * $m,
                    'refunds' => $r['refunds'] !== null ? $r['refunds'] * $m : null,
                ] + $r, $rows);
                $cs = self::core($scaled, $cost, self::MORE_DRAWS, $seed + (int) round($m * 100), false);
                $vs = self::verdictOf($cs, $conf, $tol);
                if ($vs['kind'] !== 'open') {
                    $extra = (int) ceil(($m - 1) * $N);
                    $more = [
                        'factor' => $m,
                        'more_visitors' => $extra,
                        'more_visitors_per_price' => (int) ceil(($m - 1) * $N / $k),
                        'pick' => $rows[$vs['pick']]['name'],
                        'more_days' => $daily !== null ? (int) ceil(($m - 1) * $N / $daily) : null,
                    ];
                    break;
                }
            }
        }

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
                'kind' => $verdict['kind'],
                'pick' => $rows[$verdict['pick']]['name'],
                'price' => $rows[$verdict['pick']]['price'],
                'summary' => '',
            ],
            'more' => $more,
            'few_sales' => $few,
            'warnings' => $warnings,
            'settings' => [
                'confidence' => $conf,
                'tolerance' => $tol,
                'cost_per_sale' => $cost,
                'draws' => $draws,
                'monthly_visitors' => $monthly,
                'visitors_per_day' => $daily,
            ],
        ];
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
            $a['verdict'] = self::tooEarly();
            $a['more'] = null;

            return $a;
        }
        $a['verdict']['price'] = round($a['verdict']['price'], 2);
        if (is_array($a['more'])) {
            $a['more']['more_visitors'] = null;
            $a['more']['more_visitors_per_price'] = null;
            if (isset($a['more']['more_days'])) {
                $a['more']['more_days'] = (int) self::figures((float) $a['more']['more_days'], 1);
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
            $row['verdict'] = self::tooEarly();
            $row['differs'] = false;

            return $row;
        }
        $row['verdict']['price'] = round($row['verdict']['price'], 2);
        $row['verdict']['summary'] = self::summary([
            'prices' => array_map(static fn (array $p): array => $p + ['price' => $priceOf[$p['name']] ?? 0.0], $row['prices']),
            'verdict' => $row['verdict'],
            'more' => null,
            'settings' => ['tolerance' => $tolerance],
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

    /** @return array{kind: string, pick: null, price: null, summary: string} */
    private static function tooEarly(): array
    {
        return [
            'kind' => 'open',
            'pick' => null,
            'price' => null,
            'summary' => 'Too early to call: the test needs more buyers before it can say which price earns the most per visitor.',
        ];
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
        $A = [];
        foreach ($rows as $r) {
            $counted = $r['refunds'] !== null;
            $A[] = [
                'a' => 1 + $r['c'], 'b' => 1 + $r['n'] - $r['c'],
                'ra' => $counted ? 1 + $r['refunds'] : null,
                'rb' => $counted ? 1 + $r['c'] - $r['refunds'] : null,
                'rate' => $r['rate'] ?? 0.0,
                'price' => $r['price'], 'each' => $r['each'],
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
                $s[$j] = $a['each'] === null
                    ? $th * ($a['price'] * (1 - $rf) - $cost)
                    : $th * ($a['price'] - $rf * $a['each'] - $cost);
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

    /** The calculator's beta draw: its normal approximation is kept inside [0, 1]. */
    private static function beta(SeededRandom $rng, float $a, float $b): float
    {
        return min(1.0, max(0.0, $rng->beta($a, $b)));
    }

    /**
     * The pick is the price with the least expected loss; the call is clear
     * when it is best with the confidence asked, safe when what it risks is
     * within the tolerance of what it earns, and open otherwise.
     *
     * @param array{p_best: list<float>, exp_loss: list<float>, means: list<float>} $c
     * @return array{pick: int, kind: string, means: list<float>}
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
        $kind = $c['p_best'][$pick] >= $conf ? 'clear' : ($c['exp_loss'][$pick] <= $tol * $scale ? 'safe' : 'open');

        return ['pick' => $pick, 'kind' => $kind, 'means' => $c['means']];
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
        $by = [];
        foreach ($a['prices'] as $p) {
            $by[$p['name']] = $p;
        }
        $pick = $by[$a['verdict']['pick']];
        $label = self::label($pick);
        $chance = self::percent($pick['chance_best']);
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
        $text = 'Too early to call: ' . $label . ' leads with ' . $article . $chance
            . ' chance of earning the most per visitor.';
        $more = $a['more'];
        if (is_array($more) && $more['factor'] !== null) {
            $text .= $more['more_days'] !== null
                ? ' About '
                    . ($more['more_days'] === 1 ? '1 more day' : number_format($more['more_days']) . ' more days')
                    . ' at the current traffic should settle it, if the rates hold.'
                : ' About ' . rtrim(rtrim(number_format((float) $more['factor'], 2), '0'), '.')
                    . ' times the visitors so far should settle it, if the rates hold.';
        } elseif (is_array($more)) {
            $text .= ' The prices earn so nearly the same that even 32 times the visitors so far may not settle it:'
                . ' pick on other grounds.';
        }

        return $text;
    }

    /** A price's name, with its price when the name is not already the price. */
    private static function label(array $p): string
    {
        $price = rtrim(rtrim(number_format((float) $p['price'], 2, '.', ''), '0'), '.');

        return str_contains((string) $p['name'], $price) ? (string) $p['name'] : $p['name'] . ' (' . $price . ')';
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
