<?php

declare(strict_types=1);

namespace Prosper202\Report\Geo;

use Prosper202\Statistics\GammaPoisson;

/**
 * How sure each location's results are: a geo opportunity finder run on
 * the account's own clicks, cost, sales and income by country, region or
 * city.
 *
 * Each location's sales per unit of cost is shrunk toward the account's
 * (empirical-Bayes gamma-Poisson): after C sales on cost S, with a prior
 * worth a0 sales at the account's rate R, the rate is Gamma(C + a0,
 * S + a0 / R). a0 is the prior strength that best explains how far the
 * locations spread around the account's rate (maximum marginal likelihood
 * of the negative binomial, searched on a log grid from 1 to 200), less
 * sure by the account rate's own uncertainty (1 / (1 / strength + 1 / C)).
 *
 * Each location is then sorted by the chance its true cost per sale (or
 * return on spend) beats the target:
 *  - scale: 80% sure or more (in judge(), that it beats the target by at
 *    least EDGE); a bid increase of how far it beats the target, from 10% up
 *    to the largest increase allowed (in judge(), only as far as the next
 *    unit of spend still beats it: see breakEvenChange());
 *  - exclude: 90% sure it misses, and its estimate at least twice the target
 *    cost (or half the target return);
 *  - pull: 80% sure it misses (in judge(), by at least EDGE); a bid cut of
 *    how far it misses, 10% to 90% (in judge(), as breakEvenChange() has it);
 *  - early: less spend than one sale at the target (or no cost recorded at
 *    all, judge()), so too soon to say;
 *  - keep: the rest.
 * The engine's 'win' (beats the target but already shown for most searches)
 * needs impression share, which no click carries, so every sure winner here
 * is 'scale'.
 *
 * model() is a port of a JavaScript model and, for the same inputs, answers
 * what that model answers (GeoConfidenceTest holds it to the model's own
 * output). judge(), which a report calls, adds what the model did not have
 * and which no location's figures can override (each threshold says what it
 * guarantees where it is defined):
 *  - an account with fewer than MIN_ACCOUNT_SALES sales has every location
 *    early: the centre every location is shrunk to is itself unsure;
 *  - the prior is worth at least MIN_PRIOR_SALES sales, so a young or
 *    diverse account does not leave a gamma with its mass piled at 0;
 *  - under roas a location's sale value is a point (the inputs are sums, so
 *    nothing says how its sales vary), so one with fewer than VALUE_SALES
 *    sales is never scaled (where it is 80% sure to beat the target at all,
 *    it is early with no chance,
 *    estimate or range, as they rest on that value), is judged at the
 *    higher of its own sale value and the account's (a pull back or
 *    exclusion then holds even if its few sales are worth what they
 *    seemed), and counts in the account's average sale value at that
 *    average, not at its own. A location past VALUE_SALES with one large
 *    sale among them still counts at its own value;
 *  - a location is scaled or pulled back only when 80% sure it beats or
 *    misses the target by EDGE, not merely at all (chance_beats_target
 *    stays the chance of beating it at all, so a keep can show 80% or
 *    more: likely ahead, by less than a bid change is worth);
 *  - a bid change is sized by breakEvenChange(), not by how far the
 *    location beats or misses the target;
 *  - under roas the doubt in a location's sale value widens its chance and
 *    range (SALE_VALUE_CV2), where the model held the value to a point;
 *  - with no target set and income in the locations, the target is
 *    break-even (income over sales under cpa, 1 under roas), not the
 *    account's average, which in an account earning more than it spends
 *    pulled back locations that make money; with no income it is the
 *    account's own;
 *  - where every location names a parent (a city its country), each is
 *    shrunk toward its parent's rate, left out of it, and each parent toward
 *    the account's (nestedPriors()), not every location toward the account;
 *  - sales and cost are divided by the dispersion it is handed
 *    (quasi-Poisson; GeoInputs::dispersion() measures it from the days), so
 *    sales that vary more than Poisson from day to day are not read as
 *    surer than they are.
 *
 * Pure arithmetic with no I/O.
 */
final class GeoConfidence
{
    /** The classes, in the order the rows are sorted. */
    public const array CLASSES = ['scale', 'keep', 'early', 'pull', 'exclude'];

    public const array METRICS = ['cpa', 'roas'];

    /** Sure enough to move a bid. */
    public const float SURE = 0.8;

    /** Sure enough, and far enough off, to stop showing there. */
    public const float SURE_TO_EXCLUDE = 0.9;

    /** The range a location's estimate is given with: its 10th and 90th percentiles. */
    public const float LOW = 0.1;
    public const float HIGH = 0.9;

    /** Sales' worth of the account's average sale value each location's own leans on (ROAS). */
    public const float VALUE_PRIOR_SALES = 5.0;

    /**
     * judge(), roas: how far one sale's value strays from its location's,
     * as a squared coefficient of variation: 1, a sale as likely to be worth
     * half or double the average as order values typically are. Nothing in
     * the sums says it, so it is assumed. A location's sale value, leaning
     * on the account's by VALUE_PRIOR_SALES, is then unsure by a squared CV
     * of SALE_VALUE_CV2 / (its sales + VALUE_PRIOR_SALES), and its return's
     * gamma takes the shape whose squared CV is that plus its rate's, the
     * mean kept. Held to a point, the value made a return's chance read
     * surer than it was: on simulated accounts, locations read as 65% sure
     * beat the target 51% of the time (58% with the doubt), and in accounts
     * whose locations were alike a third fewer were scaled or pulled back.
     */
    public const float SALE_VALUE_CV2 = 1.0;

    /**
     * judge(): below this many sales in the account every location is early.
     * The account's rate is the centre each location is shrunk to and the
     * default target; on fewer than 10 sales it is unsure by more than ±30%
     * (1/√10), three times the smallest bid change, and one location's luck
     * is most of the account's figure. A target set by hand does not lift
     * it, since the centre is the account's either way.
     */
    public const int MIN_ACCOUNT_SALES = 10;

    /**
     * judge(): the least the prior is worth, in sales. The fitted strength
     * can be 1 (a diverse account) and the account rate's own doubt lowers
     * it further (to 0.5 on one sale), and a gamma of shape under 1 puts its
     * mass near 0: a location at the target cost with no sale read as 92%
     * sure to miss, though no sale on that spend happens 37% of the time at
     * the target. With 5, at the account's own cost per sale a location with
     * no sale is pulled back only after about 1.7 targets of spend (no sale
     * there 18% of the time at the target) and excluded only after 5 (0.7%);
     * and 2 sales on next to no cost are not a sure winner (76%).
     */
    public const float MIN_PRIOR_SALES = 5.0;

    /**
     * judge(), roas: the sales a location needs before its own sale value
     * can make it a winner or set the account's default target; twice the
     * VALUE_PRIOR_SALES it leans on, so its own sales outweigh the account's
     * two to one and a single sale is at most a tenth of them.
     */
    public const float VALUE_SALES = 10.0;

    /**
     * judge(): how far past the target a location has to be, 80% sure, to
     * be scaled or pulled back: half the smallest bid change, the edge from
     * which that change is closer to right than leaving the bid alone. Each
     * location is tested on its own against a prior capped at STRENGTH_MAX,
     * so where the locations are in truth alike many come out 80% sure to
     * beat or miss the target by chance: on 50 alike locations over 20
     * draws 14% were told to move their bid 10%, half of them the wrong
     * way; with this edge 0.3% are. Raising the cap instead lets the many
     * alike locations shrink away the one that really differs (measured on
     * random sales: with the cap at 1,000, a location half as dear again on
     * 67 sales was called in 0 of 20 draws, against 16 here), and a larger
     * edge does too (0 of 20 at the full MIN_CHANGE). GeoConfidenceTest
     * holds the alike locations to almost no calls and, on fixed sales, the
     * one that differs to its call in every draw.
     */
    public const float EDGE = self::MIN_CHANGE / 2.0;

    /** The prior strengths searched, in sales: a log grid of GRID_STEPS + 1 points. */
    public const float STRENGTH_MIN = 1.0;
    public const float STRENGTH_MAX = 200.0;
    public const int GRID_STEPS = 80;

    /** A bid increase asked in percent (50) as judge() takes it (0.5). */
    public static function fraction(int $percent): float
    {
        return $percent / 100;
    }

    /**
     * call_at is searched up to this many times the account's spend: past
     * it the spend would remake the account's target, so it is null.
     */
    public const float MAX_TEST_ACCOUNTS = 1.0;

    /**
     * Up to this many locations, stop_at is checked against the prior the
     * account would then have, not only the one it has. A location spending
     * on without sales can cross the account's average, where the spread
     * narrows and the prior grows (from 14 to 200 sales in one account of
     * seven), and the stop read on today's prior came early: in 2,000
     * random accounts of 3 to 9 locations 8 stops in 2,049 needed up to
     * 36% more spend. In 450 accounts of 10 to 80 none did: with more
     * locations one location's spend hardly moves the spread, and each
     * check costs a pass over every location (0.8s a judge at 200).
     */
    public const int EXACT_PRIOR_LOCATIONS = 20;

    /** The smallest bid change worth making, and the largest cut. */
    public const float MIN_CHANGE = 0.1;
    public const float MAX_CUT = 0.9;

    private function __construct()
    {
    }

    /**
     * Every placed location judged, none refused for its own figures: a
     * location with no cost (or a cost below 0, a credit larger than its
     * charges) says nothing about what a sale costs there, so it is set
     * aside as early, with no chance, estimate or bid, and left out of the
     * account's rate and target; a location whose income is below 0 (its
     * corrections larger than its sales) is judged as earning none, and its
     * seen return shows the figure as it is. The rest go to model().
     *
     * A location may carry `arrived`, the share of its cost's eventual
     * sales that has had time to come in (arrived()): its rate, the
     * account's and the account's own target are then per unit of cost
     * whose sales are in, and `sales_to_come` is its estimate of the rest.
     *
     * A location may carry `parent`, its country: when every location
     * does, each is shrunk toward its country's rate (the country's own
     * shrunk toward the account's, its own sales left out) in place of the
     * account's (nestedPriors()).
     *
     * @param list<array{key: string, cost: float, sales: float, income: float, arrived?: float, parent?: string}> $locations
     * @param string $metric cpa (cost per sale) or roas (income per unit of cost)
     * @param ?float $target the cost per sale or return to beat; when null
     *   break-even where the account has income (income pays the cost: a
     *   cost per sale of the average sale value, a return of 1), else the
     *   account's own cost per sale (model.target_basis says which)
     * @param float $maxIncrease the largest bid increase, 0.1 = +10%
     * @param float $dispersion how much more a location's sales vary than
     *   Poisson (quasi-Poisson, at least 1): its sales and cost count as
     *   that many times fewer (GeoInputs::dispersion() reads it)
     * @return array{
     *     model: array<string, mixed>,
     *     rows: array<string, array<string, mixed>>,
     *     totals: array<string, mixed>
     * } rows keyed by the location's key, in sort order
     * @throws GeoConfidenceException when the locations cannot be judged
     */
    public static function judge(array $locations, string $metric, ?float $target, float $maxIncrease, float $dispersion = 1.0): array
    {
        if (!is_finite($dispersion) || $dispersion < 1.0) {
            throw new \InvalidArgumentException("The dispersion must be 1 or more; got $dispersion");
        }
        $paid = $noCost = [];
        $sales = $observedIncome = 0.0;
        foreach ($locations as $l) {
            foreach (['cost', 'sales', 'income'] as $field) {
                if (!is_finite((float) $l[$field])) {
                    throw new \InvalidArgumentException("A location's $field must be finite");
                }
            }
            $sales += max(0.0, (float) $l['sales']);
            if (!($l['cost'] > 0.0) || $l['sales'] < 0.0) {
                $noCost[] = $l;
                continue;
            }
            $observedIncome += (float) $l['income'];
            $paid[] = ['income' => max(0.0, (float) $l['income'])] + $l;
        }
        if ($paid !== [] && $sales > 0.0 && array_sum(array_column($paid, 'sales')) <= 0.0) {
            throw new GeoConfidenceException(null, 'Only locations with no cost recorded have sales, so nothing says'
                . ' what a sale costs: record cost (Update › CPC or the spend ledger) or pick another window.');
        }
        if ($paid === [] && $sales > 0.0) {
            throw new GeoConfidenceException(null, 'There is no cost in these locations, so nothing says what a sale'
                . ' costs: record cost (Update › CPC or the spend ledger) or pick another window.');
        }
        try {
            $judged = self::run($paid, $metric, $target, $maxIncrease, true, $dispersion);
        } catch (GeoConfidenceException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            throw new GeoConfidenceException(
                null,
                'The odds could not be worked out for these figures, so the locations are listed without them.',
                $e
            );
        }

        $rows = $judged['rows'];
        $noCostSales = 0.0;
        foreach ($noCost as $l) {
            $lSales = max(0.0, (float) $l['sales']);
            $noCostSales += $lSales;
            $rows[$l['key']] = [
                'class' => 'early',
                'bid_adjustment' => 0.0,
                'chance_beats_target' => null,
                'estimate' => null,
                'estimate_low' => null,
                'estimate_high' => null,
                'seen' => null,
                'performance' => null,
                'spend_not_earning' => 0.0,
                'share_of_spend' => null,
                'sale_value' => null,
                'stop_at' => null,
                'call_at' => null,
                'call_toward' => null,
                'arrived' => null,
                'sales_to_come' => null,
            ];
            $judged['totals']['classes']['early']['locations']++;
            $judged['totals']['classes']['early']['cost'] += (float) $l['cost'];
            $judged['totals']['classes']['early']['sales'] += $lSales;
        }
        foreach ($locations as $l) {
            if ($metric === 'roas' && $l['income'] < 0.0 && isset($judged['rows'][$l['key']])) {
                $rows[$l['key']]['seen'] = $l['income'] / $l['cost'];
            }
        }
        $order = array_flip(self::CLASSES);
        $costs = array_column($locations, 'cost', 'key');
        uksort($rows, static fn (string|int $p, string|int $q): int =>
            ($order[$rows[$p]['class']] <=> $order[$rows[$q]['class']])
            ?: ($costs[$q] <=> $costs[$p])
            ?: strcmp((string) $p, (string) $q));
        $judged['model']['account_roas'] = $observedIncome / array_sum(array_column($paid, 'cost'));
        $judged['rows'] = $rows;
        $judged['totals']['no_cost'] = ['locations' => count($noCost), 'sales' => $noCostSales];

        return $judged;
    }

    /**
     * The JavaScript model as it runs, on locations that all carry cost,
     * sales and income at or above 0 (GeoConfidenceTest holds it to the
     * model's own output). judge() is what a report calls: it adds the
     * floors in the class's docblock, which this leaves out.
     *
     * @param list<array{key: string, cost: float, sales: float, income: float}> $locations
     *     every placed location, with cost, sales and income at or above 0
     * @param string $metric cpa (cost per sale) or roas (income per unit of cost)
     * @param ?float $target the cost per sale or return to beat; the account's own when null
     * @param float $maxIncrease the largest bid increase, 0.1 = +10%
     * @return array{
     *     model: array<string, mixed>,
     *     rows: array<string, array<string, mixed>>,
     *     totals: array<string, mixed>
     * } rows keyed by the location's key, in sort order
     * @throws GeoConfidenceException when the locations cannot be judged
     */
    public static function model(array $locations, string $metric, ?float $target, float $maxIncrease): array
    {
        return self::run($locations, $metric, $target, $maxIncrease, false, 1.0);
    }

    /**
     * The model, with judge()'s floors ($floors) or as ported.
     *
     * @param list<array{key: string, cost: float, sales: float, income: float}> $locations
     * @return array{
     *     model: array<string, mixed>,
     *     rows: array<string, array<string, mixed>>,
     *     totals: array<string, mixed>
     * }
     * @throws GeoConfidenceException when the locations cannot be judged
     */
    private static function run(
        array $locations,
        string $metric,
        ?float $target,
        float $maxIncrease,
        bool $floors,
        float $phi
    ): array {
        if (!in_array($metric, self::METRICS, true)) {
            throw new \InvalidArgumentException("No metric named $metric");
        }
        if (!is_finite($maxIncrease) || $maxIncrease < self::MIN_CHANGE || $maxIncrease > 10.0) {
            throw new \InvalidArgumentException("The largest increase must be from 0.1 to 10; got $maxIncrease");
        }
        if ($target !== null && (!is_finite($target) || $target <= 0.0)) {
            throw new \InvalidArgumentException("The target must be above 0; got $target");
        }
        $spend = $exposed = $sales = $value = $valueSales = $valueIncome = 0.0;
        $exposure = [];
        foreach ($locations as $l) {
            foreach (['cost', 'sales', 'income'] as $field) {
                if (!is_finite((float) $l[$field]) || $l[$field] < 0) {
                    throw new \InvalidArgumentException("A location's $field must be finite and not negative");
                }
            }
            $arrived = self::arrived($l);
            $exposure[$l['key']] = $l['cost'] * $arrived;
            $exposed += $exposure[$l['key']];
            $spend += $l['cost'];
            $sales += $l['sales'];
            $value += $l['income'];
            if ($l['sales'] >= self::VALUE_SALES) {
                $valueSales += $l['sales'];
                $valueIncome += $l['income'];
            }
        }
        if (!($sales > 0.0)) {
            throw new GeoConfidenceException(null, 'There are no sales in these locations, so every one looks the same: pick a longer window.');
        }
        if (!($spend > 0.0)) {
            throw new GeoConfidenceException(null, 'There is no cost in these locations, so nothing says what a sale costs: record cost (Update › CPC or the spend ledger) or pick another window.');
        }
        if (!($exposed > 0.0)) {
            throw new GeoConfidenceException(null, 'None of this cost has had time to bring its sales in yet, so nothing says what a sale costs: pick a window that ends earlier, or wait.');
        }
        if ($metric === 'roas' && !($value > 0.0)) {
            throw new GeoConfidenceException('metric', 'roas needs income, and these locations have none in this window: use cpa.');
        }

        // Rates are per unit of cost whose sales are in: a click whose sales
        // are still to come counts as the share of its cost that has had time.
        $rate = $sales / $exposed;
        $accountCpa = $exposed / $sales;
        $accountRoas = $value / $exposed;
        $aov = $value / $sales;
        if ($floors && $valueSales > 0.0 && $valueIncome > 0.0) {
            // The sale value of the locations with enough sales to have one.
            $aov = $valueIncome / $valueSales;
        }
        $targetSet = $target !== null;
        $targetBasis = $targetSet ? 'set' : 'account';
        $target ??= $metric === 'cpa' ? $accountCpa : $accountRoas;
        // judge(): with income, a location is worth more spend while it
        // earns more than it costs, so with no target set the bar is
        // break-even, not the account's average, which in an account that
        // earns more than it spends would pull back locations that make
        // money. It stays put as spend moves.
        if ($floors && !$targetSet && $value > 0.0) {
            $target = $metric === 'cpa' ? $value / $sales : 1.0;
            $targetBasis = 'break_even';
        }
        $fixedTarget = $targetBasis !== 'account';

        // judge(): sales that vary $phi times more than Poisson count as
        // $phi times fewer, on as many times less cost (quasi-Poisson).
        $items = array_map(static fn (array $l): array => ['C' => $l['sales'] / $phi, 'E' => $exposure[$l['key']] * $rate / $phi], $locations);
        $a0 = 1.0 / (1.0 / self::strength($items) + $phi / $sales);
        if ($floors) {
            $a0 = max(self::MIN_PRIOR_SALES, $a0);
        }
        $nested = $floors ? self::nestedPriors($locations, $exposure, $rate, $sales, $phi) : null;
        $young = $floors && $sales < self::MIN_ACCOUNT_SALES;
        // The prior the account would have once location $key spent x more
        // with no sale, for stop_at; null where that pass is too dear, or
        // where each location's prior is its country's, which its own spend
        // does not move.
        $priorAt = static fn (string $key): ?\Closure => $nested !== null || count($locations) > self::EXACT_PRIOR_LOCATIONS ? null
            : static function (float $x) use ($locations, $exposure, $key, $sales, $exposed, $phi): float {
                $rate = $sales / ($exposed + $x);
                $moved = array_map(static fn (array $l): array => [
                    'C' => $l['sales'] / $phi,
                    'E' => ($exposure[$l['key']] + ($l['key'] === $key ? $x : 0.0)) * $rate / $phi,
                ], $locations);

                return max(self::MIN_PRIOR_SALES, 1.0 / (1.0 / self::strength($moved) + $phi / $sales));
            };

        $rows = [];
        $unitQuantiles = [];
        $winners = ['sales' => 0.0, 'exposure' => 0.0, 'cost' => 0.0, 'income' => 0.0];
        foreach ($locations as $l) {
            $s = (float) $l['cost'];
            $e = $exposure[$l['key']];
            $c = (float) $l['sales'];
            $v = (float) $l['income'];
            $prior = $nested[$l['key']] ?? ['a0' => $a0, 'rate' => $rate];
            $a = $c / $phi + $prior['a0'];
            $b = $e / $phi + $prior['a0'] / $prior['rate'];
            $locRate = $a / $b;
            $locAov = $metric === 'roas' ? ($v + self::VALUE_PRIOR_SALES * $aov) / ($c + self::VALUE_PRIOR_SALES) : $aov;
            $fewSales = $floors && $metric === 'roas' && $c < self::VALUE_SALES;
            if ($fewSales) {
                $locAov = max($locAov, $aov);
            }
            // The gamma the chance and range read: the rate's, or under roas
            // in judge() one as wide as the rate's and the sale value's doubt.
            $shape = $a;
            $scale = $b;
            if ($floors && $metric === 'roas') {
                $shape = 1.0 / (1.0 / $a + self::SALE_VALUE_CV2 / ($c + self::VALUE_PRIOR_SALES));
                $scale = $shape / $locRate;
            }
            // Locations with as many sales share a shape, so the bisection runs once a shape.
            $unit = $unitQuantiles[sprintf('%.17g', $shape)] ??= [self::quantile(self::LOW, $shape, 1.0), self::quantile(self::HIGH, $shape, 1.0)];
            $lo = $unit[0] / $scale;
            $hi = $unit[1] / $scale;
            // The rate of sales per unit of cost at which the location is exactly at target.
            $need = $metric === 'cpa' ? 1.0 / $target : $target / $locAov;
            $beat = 1.0 - GammaPoisson::lowerRegularized($shape, $scale * $need);
            $miss = 1.0 - $beat;
            $beatBy = $floors ? 1.0 - GammaPoisson::lowerRegularized($shape, $scale * $need * (1.0 + self::EDGE)) : $beat;
            $missBy = $floors ? GammaPoisson::lowerRegularized($shape, $scale * $need * (1.0 - self::EDGE)) : $miss;
            if ($metric === 'cpa') {
                $estimate = 1.0 / $locRate;
                $estimateLow = 1.0 / $hi;
                $estimateHigh = 1.0 / $lo;
                $seen = $c > 0.0 ? $s / $c : null;
                $performance = $target / $estimate;
                $deep = $estimate >= 2.0 * $target;
                $early = $e < $target;
                $lost = $s - $s * $locRate * $target;
            } else {
                $estimate = $locRate * $locAov;
                $estimateLow = $lo * $locAov;
                $estimateHigh = $hi * $locAov;
                $seen = $s > 0.0 ? $v / $s : null;
                $performance = $estimate / $target;
                $deep = $estimate <= $target / 2.0;
                $early = $e * $target < $aov;
                $lost = $s - $s * $locRate * $locAov / $target;
            }

            $adjustment = 0.0;
            // A winner on a sale value too few sales show: the figures rest on that value, so none is given.
            $heldBack = $fewSales && $beat >= self::SURE;
            if ($heldBack) {
                $beat = $estimate = $estimateLow = $estimateHigh = $performance = $locAov = null;
                $lost = 0.0;
            }
            if ($young || $heldBack) {
                $class = 'early';
            } elseif ($beatBy >= self::SURE) {
                $class = 'scale';
                $adjustment = max(self::MIN_CHANGE, min($maxIncrease, self::round5(self::change($performance, $floors))));
            } elseif ($miss >= self::SURE_TO_EXCLUDE && $deep) {
                $class = 'exclude';
            } elseif ($missBy >= self::SURE) {
                $class = 'pull';
                $adjustment = min(-self::MIN_CHANGE, max(-self::MAX_CUT, self::round5(self::change($performance, $floors))));
            } elseif ($early) {
                $class = 'early';
            } else {
                $class = 'keep';
            }

            [$stopAt, $callAt, $callToward] = $floors && !$young && !$heldBack && ($class === 'keep' || $class === 'early')
                ? self::testSpend($c, $s, $e, $prior['a0'], $need, $exposed, $sales, $fixedTarget, $metric === 'roas',
                    $priorAt($l['key']), $phi, $nested === null ? null : $prior['rate'])
                : [null, null, null];

            $rows[$l['key']] = [
                'class' => $class,
                'bid_adjustment' => $adjustment,
                'chance_beats_target' => $beat,
                'estimate' => $estimate,
                'estimate_low' => $estimateLow,
                'estimate_high' => $estimateHigh,
                'seen' => $seen,
                'performance' => $performance,
                'spend_not_earning' => max(0.0, $lost),
                'share_of_spend' => $s / $spend,
                'sale_value' => $metric === 'roas' ? $locAov : null,
                'stop_at' => $stopAt,
                'call_at' => $callAt,
                'call_toward' => $callToward,
                'arrived' => $s > 0.0 ? $e / $s : 1.0,
                'sales_to_come' => $locRate * ($s - $e),
            ];
            if ($floors && $class === 'scale') {
                $winners['sales'] += $c;
                $winners['exposure'] += $e;
                $winners['cost'] += $s;
                $winners['income'] += $v;
            }
        }

        $order = array_flip(self::CLASSES);
        $costs = array_column($locations, 'cost', 'key');
        uksort($rows, static fn (string|int $p, string|int $q): int =>
            ($order[$rows[$p]['class']] <=> $order[$rows[$q]['class']])
            ?: ($costs[$q] <=> $costs[$p])
            ?: strcmp((string) $p, (string) $q));

        return [
            'model' => [
                'metric' => $metric,
                'target' => $target,
                'target_set' => $targetSet,
                'target_basis' => $targetBasis,
                'account_cpa' => $accountCpa,
                'account_roas' => $accountRoas,
                'sales_per_cost' => $rate,
                'average_sale_value' => $aov,
                'prior_sales' => $a0,
                'shrunk_toward' => $nested === null ? 'account' : 'country',
                'dispersion' => $phi,
                'max_increase' => $maxIncrease,
                'min_account_sales' => $floors ? self::MIN_ACCOUNT_SALES : null,
                'account_sales' => $sales,
                'arrived' => $spend > 0.0 ? $exposed / $spend : 1.0,
                'range' => ['low' => self::LOW, 'high' => self::HIGH],
            ],
            'rows' => $rows,
            'totals' => self::totals($rows, $locations)
                + ['move_to_scale' => $floors ? self::moveToScale($rows, $locations, $winners, $a0, $rate, $aov, $metric, $phi) : null],
        ];
    }

    /**
     * judge()'s bid change for a location at $performance (above 1 beats
     * the target): (performance - 1) / performance, the change after which
     * the next unit of spend there earns the target, when what spend brings
     * in rises more slowly than spend the further it moves from today's
     * (value c * (p * a - p * a^2 / 2) for a change a, whose best a is this).
     * A location 50% ahead gets a third more, not half, since the clicks a
     * higher bid adds are dearer than those it has; one at two thirds of
     * the target is cut by half, not a third, since the clicks a lower bid
     * drops are its dearest. Scored by that value on simulated accounts
     * whose truth was known, it made 5% to 9% more than performance - 1
     * across the worlds tried, cost per sale and return alike, with the
     * same locations called; where returns were taken to fall twice as fast
     * it made from 6% less to 13% more.
     */
    public static function breakEvenChange(float $performance): float
    {
        return ($performance - 1.0) / $performance;
    }

    /** The bid change before rounding and the limits: judge()'s, or the model's as ported. */
    private static function change(float $performance, bool $floors): float
    {
        return $floors ? self::breakEvenChange($performance) : $performance - 1.0;
    }

    /**
     * The share of a location's eventual sales its cost has had time to
     * bring in (`arrived`, 0 to 1, cost-weighted; 1 when not given): a click
     * of an hour ago counts as the part of its cost whose sales are in.
     */
    private static function arrived(array $l): float
    {
        if (!array_key_exists('arrived', $l)) {
            return 1.0;
        }
        $arrived = $l['arrived'];
        if (!is_float($arrived) && !is_int($arrived) || !is_finite((float) $arrived) || $arrived < 0 || $arrived > 1) {
            throw new \InvalidArgumentException("A location's arrived share must be a number from 0 to 1");
        }

        return (float) $arrived;
    }

    /**
     * A location not yet called: the spend at which, with no more sales, it
     * is pulled back (stop_at), and the spend by which, at its likely pace
     * (sales per unit of cost at its estimate), it is called either way
     * (call_at), and which way that pace calls it (call_toward: scale or
     * pull). Both spends are the location's total, not the spend to add,
     * and null past MAX_TEST_ACCOUNTS times the account's spend.
     *
     * Spend x more at pace p moves what judge() reads: the location's rate
     * is Gamma(C + px + a0, S + x + a0 / rate'), with the account's rate'
     * = (sales + px) / (spend + x), and an account target moves with it, so
     * the rate at target becomes (need spend + px) / (spend + x) (exact
     * under cpa, and under roas while the sale value holds). The prior's
     * strength is held, so a location the account's spread then reads as
     * apart is called sooner, not later. Under roas the gamma is widened by
     * the sale value's doubt as judge() widens it, on the sales by then.
     * The stop is then checked on the prior the account would have there
     * ($priorAt, up to EXACT_PRIOR_LOCATIONS locations) and moved out to
     * where that prior pulls it back, since a location crossing the
     * account's average narrows its spread and strengthens the prior.
     *
     * @return array{0: ?float, 1: ?float, 2: ?string}
     */
    private static function testSpend(
        float $c,
        float $paid,
        float $s,
        float $a0,
        float $need,
        float $spend,
        float $sales,
        bool $targetSet,
        bool $valueDoubt,
        ?\Closure $priorAt,
        float $phi,
        ?float $priorRate
    ): array {
        $a = $c / $phi + $a0;
        $b = $s / $phi + $a0 / ($priorRate ?? $sales / $spend);
        $cap = self::MAX_TEST_ACCOUNTS * $spend;
        $at = static function (float $p, float $x, ?float $prior = null) use ($c, $s, $a0, $need, $spend, $sales, $targetSet, $valueDoubt, $phi, $priorRate): array {
            $prior ??= $a0;
            $rate = $priorRate ?? ($sales + $p * $x) / ($spend + $x);
            $shape = ($c + $p * $x) / $phi + $prior;
            $scale = ($s + $x) / $phi + $prior / $rate;
            if ($valueDoubt) {
                $wide = 1.0 / (1.0 / $shape + self::SALE_VALUE_CV2 / ($c + $p * $x + self::VALUE_PRIOR_SALES));
                $scale *= $wide / $shape;
                $shape = $wide;
            }

            return [
                $shape,
                $scale,
                $targetSet ? $need : ($need * $spend + $p * $x) / ($spend + $x),
            ];
        };
        $missed = static function (float $x, ?float $prior = null) use ($at): bool {
            [$shape, $scale, $n] = $at(0.0, $x, $prior);

            return GammaPoisson::lowerRegularized($shape, $scale * $n * (1.0 - self::EDGE)) >= self::SURE;
        };
        $stop = $missed(0.0) ? 0.0 : ($missed($cap) ? self::firstTrue($missed, 0.0, $cap) : null);
        if ($stop !== null && $priorAt !== null) {
            $exact = static fn (float $x): bool => $missed($x, $priorAt($x));
            if (!$exact($stop)) {
                $lo = $stop;
                $hi = $stop;
                do {
                    $lo = $hi;
                    $hi = min($cap, max($hi * 1.25, $hi + 0.01));
                } while ($hi < $cap && !$exact($hi));
                $stop = $exact($hi) ? self::firstTrue($exact, $lo, $hi) : null;
            }
        }
        $stopAt = $stop === null ? null : $paid + $stop;

        $pace = $a / $b;
        $up = $pace > $need * (1.0 + self::EDGE);
        if (!$up && !($pace < $need * (1.0 - self::EDGE))) {
            return [$stopAt, null, null];
        }
        $called = static function (float $x) use ($at, $pace, $up): bool {
            [$shape, $scale, $n] = $at($pace, $x);

            return $up
                ? 1.0 - GammaPoisson::lowerRegularized($shape, $scale * $n * (1.0 + self::EDGE)) >= self::SURE
                : GammaPoisson::lowerRegularized($shape, $scale * $n * (1.0 - self::EDGE)) >= self::SURE;
        };
        // As the target moves toward the location the call can come and go:
        // the first spend that calls it is found on a log scale, then halved.
        $lo = 0.0;
        $x = max(0.01, $spend * 1e-4);
        while ($x < $cap && !$called($x)) {
            $lo = $x;
            $x *= 1.5;
        }
        if ($x >= $cap) {
            if (!$called($cap)) {
                return [$stopAt, null, null];
            }
            $x = $cap;
        }

        return [$stopAt, $paid + self::firstTrue($called, $lo, $x), $up ? 'scale' : 'pull'];
    }

    /**
     * The smallest x in (lo, hi] where $true holds, to a cent or 1e-4 of hi,
     * given that it holds at hi and from there on below it to its first.
     *
     * @param callable(float): bool $true
     */
    private static function firstTrue(callable $true, float $lo, float $hi): float
    {
        for ($i = 0; $i < 60 && $hi - $lo > max(0.01, $hi * 1e-4); $i++) {
            $mid = ($lo + $hi) / 2.0;
            if ($true($mid)) {
                $hi = $mid;
            } else {
                $lo = $mid;
            }
        }

        return $hi;
    }

    /**
     * What the spend on the locations to pull back or exclude would likely
     * have bought at the winners' pace: their sales (and, under roas, their
     * income) beside what it bought, with a 10th-90th percentile range. The
     * winners' rate is pooled as each location's is, Gamma(their sales +
     * a0, their cost + a0 / account rate), and their sale value leans on
     * the account's by VALUE_PRIOR_SALES. At today's pace: more spend in a
     * location usually costs more per sale. Null with no winner or nothing
     * to move.
     *
     * @param array<string, array<string, mixed>> $rows
     * @param list<array{key: string, cost: float, sales: float, income: float}> $locations
     * @param array{sales: float, exposure: float, cost: float, income: float} $winners
     * @return ?array<string, float|null>
     */
    private static function moveToScale(
        array $rows,
        array $locations,
        array $winners,
        float $a0,
        float $rate,
        float $aov,
        string $metric,
        float $phi
    ): ?array {
        $moved = ['cost' => 0.0, 'sales' => 0.0, 'to_come' => 0.0, 'income' => 0.0, 'income_to_come' => 0.0];
        foreach ($locations as $l) {
            $class = $rows[$l['key']]['class'];
            if ($class === 'pull' || $class === 'exclude') {
                $moved['cost'] += $l['cost'];
                $moved['sales'] += $l['sales'];
                $moved['to_come'] += $rows[$l['key']]['sales_to_come'];
                $moved['income_to_come'] += $rows[$l['key']]['sales_to_come'] * ($rows[$l['key']]['sale_value'] ?? 0.0);
                $moved['income'] += $l['income'];
            }
        }
        if (!($winners['cost'] > 0.0) || !($moved['cost'] > 0.0)) {
            return null;
        }
        $a = $winners['sales'] / $phi + $a0;
        $b = $winners['exposure'] / $phi + $a0 / $rate;
        $value = $metric === 'roas'
            ? ($winners['income'] + self::VALUE_PRIOR_SALES * $aov) / ($winners['sales'] + self::VALUE_PRIOR_SALES)
            : null;
        $sales = [$a / $b, self::quantile(self::LOW, $a, $b), self::quantile(self::HIGH, $a, $b)];
        $sales = array_map(static fn (float $r): float => $r * $moved['cost'], $sales);

        return [
            'spend' => $moved['cost'],
            'sales' => $moved['sales'],
            'sales_to_come' => $moved['to_come'],
            'income' => $metric === 'roas' ? $moved['income'] : null,
            'income_to_come' => $metric === 'roas' ? $moved['income_to_come'] : null,
            'likely_sales' => $sales[0],
            'likely_sales_low' => $sales[1],
            'likely_sales_high' => $sales[2],
            'likely_income' => $value === null ? null : $sales[0] * $value,
            'likely_income_low' => $value === null ? null : $sales[1] * $value,
            'likely_income_high' => $value === null ? null : $sales[2] * $value,
        ];
    }

    /**
     * The quantile p of Gamma(shape a, rate b): bisection, 80 halvings of
     * [0, max(1, a + 10√a + 10) / b]. b only scales it (the quantile at rate
     * b is the one at rate 1 over b), which judge() leans on.
     */
    public static function quantile(float $p, float $a, float $b): float
    {
        $lo = 0.0;
        $hi = max(1.0, $a + 10.0 * sqrt($a) + 10.0) / $b;
        for ($i = 0; $i < 80; $i++) {
            $mid = ($lo + $hi) / 2.0;
            if (GammaPoisson::lowerRegularized($a, $mid * $b) < $p) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return ($lo + $hi) / 2.0;
    }

    /**
     * judge(): each location's prior when every location names its country
     * (`parent`): its country's rate, that country's sales and cost less
     * the location's own shrunk toward the account's rate (prior strength
     * fitted over the countries as strength() fits locations), and a
     * strength fitted over the locations against those rates, less sure by
     * the country rate's own doubt (its shape). Leaving the location's own
     * sales out of its country's keeps them from counting twice, so a
     * country's only city leans on the account, as if it had no country.
     * Null when any location names none. In units of $phi.
     *
     * @param list<array{key: string, cost: float, sales: float, income: float, parent?: string}> $locations
     * @param array<string, float> $exposure
     * @return ?array<string, array{a0: float, rate: float}>
     */
    private static function nestedPriors(array $locations, array $exposure, float $rate, float $sales, float $phi): ?array
    {
        $countries = [];
        foreach ($locations as $l) {
            if (!isset($l['parent']) || !is_string($l['parent']) || $l['parent'] === '') {
                return null;
            }
            $countries[$l['parent']] ??= ['C' => 0.0, 'E' => 0.0];
            $countries[$l['parent']]['C'] += $l['sales'] / $phi;
            $countries[$l['parent']]['E'] += $exposure[$l['key']] / $phi;
        }
        $top = array_map(static fn (array $g): array => ['C' => $g['C'], 'E' => $g['E'] * $rate], array_values($countries));
        $aTop = max(self::MIN_PRIOR_SALES, 1.0 / (1.0 / self::strength($top) + $phi / $sales));

        $centres = $items = [];
        foreach ($locations as $l) {
            $g = $countries[$l['parent']];
            $c = $l['sales'] / $phi;
            $e = $exposure[$l['key']] / $phi;
            $shape = max(0.0, $g['C'] - $c) + $aTop;
            $centre = $shape / (max(0.0, $g['E'] - $e) + $aTop / $rate);
            $centres[$l['key']] = [$shape, $centre];
            $items[] = ['C' => $c, 'E' => $e * $centre];
        }
        $strength = self::strength($items);

        return array_map(static fn (array $sc): array => [
            'a0' => max(self::MIN_PRIOR_SALES, 1.0 / (1.0 / $strength + 1.0 / $sc[0])),
            'rate' => $sc[1],
        ], $centres);
    }

    /**
     * The prior strength, in sales, with the largest marginal likelihood of
     * the locations' sales (negative binomial with mean E), on a log grid.
     * Unlike a moments estimate it is not ruled by the biggest locations, so
     * a long tail of small bad ones counts.
     *
     * @param list<array{C: float, E: float}> $items
     */
    public static function strength(array $items): float
    {
        $best = self::STRENGTH_MAX;
        $bestL = -INF;
        for ($k = 0; $k <= self::GRID_STEPS; $k++) {
            $a = self::STRENGTH_MIN * (self::STRENGTH_MAX / self::STRENGTH_MIN) ** ($k / self::GRID_STEPS);
            $l = 0.0;
            $lnGammaA = GammaPoisson::lnGamma($a);
            $lnGammaCA = [];
            foreach ($items as $it) {
                if ($it['E'] > 0.0) {
                    $l += ($lnGammaCA[sprintf('%.17g', $it['C'])] ??= GammaPoisson::lnGamma($it['C'] + $a)) - $lnGammaA
                        + $a * log($a / ($a + $it['E'])) + $it['C'] * log($it['E'] / ($a + $it['E']));
                }
            }
            if ($l > $bestL + 1e-9) {
                $bestL = $l;
                $best = $a;
            }
        }

        return $best;
    }

    /**
     * Each class's count, cost and sales, the cost of the locations to pull
     * back or exclude and what of it is not earning at the target, and the
     * cost and sales of those to scale.
     *
     * @param array<string, array<string, mixed>> $rows
     * @param list<array{key: string, cost: float, sales: float, income: float}> $locations
     * @return array<string, mixed>
     */
    private static function totals(array $rows, array $locations): array
    {
        $byKey = [];
        foreach ($locations as $l) {
            $byKey[$l['key']] = $l;
        }
        $classes = array_fill_keys(self::CLASSES, ['locations' => 0, 'cost' => 0.0, 'sales' => 0.0]);
        $wasteCost = $wasteNotEarning = 0.0;
        foreach ($rows as $key => $row) {
            $l = $byKey[$key];
            $classes[$row['class']]['locations']++;
            $classes[$row['class']]['cost'] += $l['cost'];
            $classes[$row['class']]['sales'] += $l['sales'];
            if ($row['class'] === 'pull' || $row['class'] === 'exclude') {
                $wasteCost += $l['cost'];
                $wasteNotEarning += $row['spend_not_earning'];
            }
        }

        return [
            'classes' => $classes,
            'pull_and_exclude_cost' => $wasteCost,
            'pull_and_exclude_not_earning' => $wasteNotEarning,
            'scale_cost' => $classes['scale']['cost'],
            'scale_sales' => $classes['scale']['sales'],
        ];
    }

    /** To the nearest 5%, halves away from zero toward +∞ as JavaScript's Math.round does. */
    private static function round5(float $x): float
    {
        return floor($x * 20.0 + 0.5) / 20.0;
    }
}
