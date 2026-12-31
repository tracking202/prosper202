<?php

declare(strict_types=1);

namespace Prosper202\Report\Waste;

use Prosper202\Statistics\RatePrior;

/**
 * The odds that each row of a breakdown is losing money, the money it is
 * expected to waste, and what to do about the rows that surely are.
 *
 * Each row's conversions per unit of spend start from how the breakdown's
 * own rows vary: a density learned from all of them with no shape assumed
 * (RatePrior: a gamma, a log-normal, a heavy tail or a healthy bulk with a
 * few broken rows is read as that), so a row with little spend reads as a
 * typical row and its own traffic moves it. The spend a row's conversions are read against
 * is its matured spend (`matured_cost`): the spend of clicks old enough for
 * their sales to be in, by the account's measured click-to-sale delay; a
 * click from today counts for the share of its sales the delay says are in.
 * A row with no `matured_cost` is read as fully matured.
 *  - sure_over_target: the chance its true cost per conversion is above
 *    its target (WasteModel), a whole percent rounded down, 99 at most,
 *    taken at the low end of what the account's rows allow
 *    (RatePrior::overTarget(): the 10th percentile over the density's
 *    uncertain shape), so a breakdown of few rows does not read surer
 *    than it is;
 *  - overspend: the spend its sales are expected not to pay for at the
 *    target, E[cost × (1 − target × rate)⁺] over the row's posterior: what
 *    it wastes if it is over target, weighted by the chance that it is;
 *  - action: cut when no click of the row converted, here or among the
 *    clicks the report leaves out (`converted_elsewhere`); else bid down by
 *    what the 75th percentile of its rate needs to reach the target, in
 *    fives rounded toward 0, at most 90%. A row that converted is never
 *    cut, so no list that stops traffic names it. Null for a row under 70%
 *    sure to be over target, or whose bid-down rounds to 0;
 *  - verdict: waste for the rows chosen together (select()): each at least
 *    70% sure, with an action, and with matured spend of at least its
 *    target cost per conversion, the largest such set, surest first, whose
 *    rows are expected to be within their target at most 10% of the time;
 *    watch for any other row 70% sure; winner (90% sure it beats the target
 *    by 25%, with 2 or more conversions); else ok;
 *  - sure: the odds the verdict rests on: sure_over_target, or for a winner
 *    the chance it beats the target by 25%;
 *  - est_cpa: the cost per conversion at the row's posterior mean rate;
 *  - spend_to_be_sure (withSpendToBeSure(), for the rows an answer lists):
 *    the matured spend at which, with its conversions so far, its odds of
 *    being over target would reach 90%, rounded up to cents.
 *
 * Ported from the Wasted Spend Finder's engine, which reads an ad
 * platform's export; here the conversions and revenue are Prosper202's own,
 * late sales included.
 */
final class WasteScorer
{
    public const string VERDICT_WASTE = 'waste';
    public const string VERDICT_WATCH = 'watch';
    public const string VERDICT_WINNER = 'winner';
    public const string VERDICT_OK = 'ok';
    public const array VERDICTS = [self::VERDICT_WASTE, self::VERDICT_WATCH, self::VERDICT_WINNER, self::VERDICT_OK];

    public const string ACTION_CUT = 'cut';
    public const string ACTION_BID_DOWN = 'bid_down';

    private const string QUERY_WRAPPERS = '\[\]"“”()';

    /** A Google site operator and its operand, including an attached search wrapper. */
    public const string SITE_OPERATOR_PATTERN = '/(?:\A|(?<=[\s' . self::QUERY_WRAPPERS . ']))\x27?-?site:'
        . '[\["“(]*[^\s' . self::QUERY_WRAPPERS . ']*/iu';

    /** Words a phrase negative never stands on alone. */
    private const array STOP_WORDS = [
        'a', 'an', 'and', 'the', 'of', 'for', 'to', 'in', 'on', 'at', 'by', 'with', 'from', 'or', 'is', 'are', 'be',
        'it', 'my', 'me', 'i', 'you', 'your', 'our', 'we', 'how', 'what', 'where', 'when', 'which', 'who', 'why',
        'can', 'do', 'does', 'near', 'vs', 'best', 'top', 'buy', 'get',
    ];
    /** A word or pair must recur in this many rows to be a phrase negative. */
    private const int DRAIN_MIN_ROWS = 3;
    private const int DRAIN_VOCABULARY_MAX = 32768;
    /** At most this many phrase negatives. */
    private const int DRAIN_MAX = 15;
    /** A phrase negative's rows are expected to earn under this share of what they spent. */
    private const float DRAIN_MAX_SHARE = 0.25;

    /** @var ?array{0: list<array<string, mixed>>, 1: array<int, array<string, mixed>>} the last rows assessed, for score() then wordDrains() */
    private ?array $lastAssessed = null;

    /** Rows are judged by a prior fitted without their fold, so no row's own figures vouch for it. */
    public const int FOLDS = 5;

    /**
     * @param list<RatePrior> $folds each fold's prior, fitted without it (empty: every row is judged by $prior)
     */
    public function __construct(
        private readonly WasteModel $model,
        private readonly RatePrior $prior,
        private readonly array $folds = [],
    ) {
    }

    /**
     * A scorer whose prior is fitted to $rows: every row with spend, by its
     * conversions and matured spend.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function fitted(WasteModel $model, array $rows): self
    {
        $fit = [];
        $byFold = array_fill(0, self::FOLDS, []);
        foreach ($rows as $row) {
            $cost = self::figure($row, 'total_cost');
            if ($cost > 0.0) {
                $pair = [self::figure($row, 'total_leads'), self::matured($row, $cost)];
                $fit[] = $pair;
                $byFold[self::fold($row)][] = $pair;
            }
        }
        $folds = [];
        for ($k = 0; $k < self::FOLDS; $k++) {
            $others = [];
            foreach ($byFold as $j => $pairs) {
                if ($j !== $k) {
                    array_push($others, ...$pairs);
                }
            }
            $folds[] = RatePrior::fit($others, $model->fallbackRate(), $byFold[$k]);
        }

        return new self($model, RatePrior::fit($fit, $model->fallbackRate()), $folds);
    }

    /** @param array<string, mixed> $row */
    private static function fold(array $row): int
    {
        return crc32(serialize([$row['id'] ?? null, $row['name'] ?? null])) % self::FOLDS;
    }

    /** @param array<string, mixed> $row */
    private function priorFor(array $row): RatePrior
    {
        return $this->folds === [] ? $this->prior : $this->folds[self::fold($row)];
    }

    public function prior(): RatePrior
    {
        return $this->prior;
    }

    /** @return array<string, mixed> the prior as an answer states it */
    public function describePrior(): array
    {
        $p = $this->prior;
        [$conversions, $spend] = $p->central();

        return [
            'rows' => $p->rows,
            'conversions_read' => $p->conversions,
            'typical_cpa' => round(1.0 / $p->typicalRate(), 2),
            'spread' => round($p->spread(), 3),
            'conversions' => round($conversions, 3),
            'spend' => round($spend, 2),
        ];
    }

    /**
     * Each row with spend or conversions, scored, waste first and then by
     * expected overspend. A row with neither has nothing to judge and is
     * left out.
     *
     * @param list<array<string, mixed>> $rows breakdown rows: id, name, total_clicks, total_leads, total_income,
     *   total_cost, matured_cost when some of the spend is too recent for its sales to be in, and
     *   optionally converted_elsewhere (conversions on clicks of the row the report leaves out)
     * @return list<array<string, mixed>>
     */
    public function score(array $rows): array
    {
        $scored = [];
        foreach ($this->assessAll($rows) as $i => $a) {
            $scored[] = array_merge($rows[$i], self::present($a));
        }
        usort($scored, static function (array $a, array $b): int {
            $wa = $a['verdict'] === self::VERDICT_WASTE;
            $wb = $b['verdict'] === self::VERDICT_WASTE;
            if ($wa !== $wb) {
                return $wa ? -1 : 1;
            }

            return $b['overspend'] <=> $a['overspend'];
        });

        return $scored;
    }

    /**
     * The rows score() leaves out: no spend and no conversions to judge.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function unjudged(array $rows): array
    {
        return array_values(array_filter($rows, static fn (array $row): bool => !self::judged($row)));
    }

    /** @param array<string, mixed> $row */
    private static function judged(array $row): bool
    {
        return self::figure($row, 'total_cost') > 0.0 || self::figure($row, 'total_leads') > 0.0;
    }

    /**
     * One row's figures judged as if it were the only row (its waste
     * verdict chosen among itself).
     *
     * @return array<string, mixed>
     */
    public function judge(
        float $cost,
        float $conversions,
        float $income,
        float $convertedElsewhere = 0.0,
        ?float $maturedCost = null
    ): array {
        $a = [$this->assess($cost, $conversions, $income, $maturedCost ?? $cost, $this->prior, $convertedElsewhere)];
        self::select($a);

        $row = self::present($a[0]);
        $row['spend_to_be_sure'] = self::spendToBeSure(
            $this->prior,
            $conversions,
            $this->model->targetCostFor($conversions, $income)
        );

        return $row;
    }

    /**
     * A scored row with `spend_to_be_sure`: the matured spend at which, with
     * its conversions so far, its odds of being over target would reach
     * 90% (WasteModel::SURE), rounded up to cents. A search per row, so
     * asked only of the rows an answer lists.
     *
     * @param array<string, mixed> $row a row score() returned
     * @return array<string, mixed>
     */
    public function withSpendToBeSure(array $row): array
    {
        $conversions = self::figure($row, 'total_leads');
        $target = $this->model->targetCostFor($conversions, self::figure($row, 'total_income'));
        $row['spend_to_be_sure'] = self::spendToBeSure($this->priorFor($row), $conversions, $target);

        return $row;
    }

    private static function spendToBeSure(RatePrior $prior, float $conversions, float $target): float
    {
        return ceil($prior->exposureToBeSure($conversions, $target, WasteModel::SURE) * 100.0) / 100.0;
    }

    /**
     * Every judged row of $rows assessed, keyed as $rows is, with the waste
     * verdict chosen across them.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function assessAll(array $rows): array
    {
        if ($this->lastAssessed !== null && $this->lastAssessed[0] === $rows) {
            return $this->lastAssessed[1];
        }
        $assessed = [];
        foreach ($rows as $i => $row) {
            if (!self::judged($row)) {
                continue;
            }
            $cost = self::figure($row, 'total_cost');
            $assessed[$i] = $this->assess(
                $cost,
                self::figure($row, 'total_leads'),
                self::figure($row, 'total_income'),
                self::matured($row, $cost),
                $this->priorFor($row),
                self::figure($row, 'converted_elsewhere')
            );
        }
        self::select($assessed);
        $this->lastAssessed = [$rows, $assessed];

        return $assessed;
    }

    /**
     * The posterior figures of one row, with a verdict that select() may
     * still raise to waste.
     *
     * @return array<string, mixed>
     */
    private function assess(
        float $cost,
        float $conversions,
        float $income,
        float $matured,
        RatePrior $prior,
        float $convertedElsewhere = 0.0
    ): array
    {
        $m = $this->model;
        $target = $m->targetCostFor($conversions, $income);
        $matured = min($cost, max(0.0, $matured));
        $p = $prior;

        [, $shortfall, $over] = $cost > 0.0 ? $p->overTarget($conversions, $matured, $target) : [0.0, 0.0, 0.0];
        $mean = $cost > 0.0 ? $p->meanRate($conversions, $matured) : 0.0;
        // The chance it beats the target by WINNER_MARGIN decides only a
        // winner, so it is read only where one is possible: under watch,
        // with 2 sales, and with a mean rate that leaves the chance able to
        // reach SURE (Markov: P(rate > r) <= mean / r).
        $beats = match (true) {
            $cost <= 0.0 => 1.0,
            $conversions >= 2.0 && $over < WasteModel::WATCH_SURENESS && $mean * $target / WasteModel::WINNER_MARGIN >= WasteModel::SURE
                => 1.0 - $p->chanceRateBelow($conversions, $matured, WasteModel::WINNER_MARGIN / $target),
            default => 0.0,
        };
        $overspend = $cost * $shortfall;

        $action = null;
        $adjust = null;
        if ($cost > 0.0 && $over >= WasteModel::WATCH_SURENESS) {
            // A row that converted anywhere is bid down, never cut: a cut ends
            // up on a list that stops its traffic (an exact negative, an
            // exclusion, a pause).
            if ($conversions <= 0.0 && $convertedElsewhere <= 0.0) {
                [$action, $adjust] = [self::ACTION_CUT, -100];
            } else {
                $share = $target * $p->rateQuantile($conversions, $matured, WasteModel::BID_QUANTILE);
                $step = (int) min(90, 5 * floor(max(0.0, 1.0 - $share) * 100.0 / 5.0 + 1e-9));
                if ($step > 0) {
                    [$action, $adjust] = [self::ACTION_BID_DOWN, -$step];
                }
            }
        }

        $verdict = match (true) {
            $over >= WasteModel::WATCH_SURENESS => self::VERDICT_WATCH,
            $beats >= WasteModel::SURE && $conversions >= 2.0 => self::VERDICT_WINNER,
            default => self::VERDICT_OK,
        };

        return [
            'verdict' => $verdict,
            'over' => $over,
            'beats' => $beats,
            'eligible' => $action !== null && $matured >= $target,
            'action' => $action,
            'bid_adjust' => $adjust,
            'overspend' => $overspend,
            'target' => $target,
            'matured' => $matured,
            'est_cpa' => $cost > 0.0 ? 1.0 / $mean : 0.0,
        ];
    }

    /**
     * Calls waste the largest set of eligible rows, surest first, whose
     * chances of being within their target average at most
     * FALSE_SHARE_MAX: the posterior expected share of the calls that are
     * wrong. A row left out stays watch.
     *
     * @param array<int, array<string, mixed>> $assessed
     */
    private static function select(array &$assessed): void
    {
        $candidates = array_keys(array_filter($assessed, static fn (array $a): bool => $a['eligible']));
        usort($candidates, static fn (int $x, int $y): int
            => [1.0 - $assessed[$x]['over'], -$assessed[$x]['overspend'], $x] <=> [1.0 - $assessed[$y]['over'], -$assessed[$y]['overspend'], $y]);
        $wrong = 0.0;
        foreach ($candidates as $k => $i) {
            $wrong += 1.0 - $assessed[$i]['over'];
            if ($wrong > WasteModel::FALSE_SHARE_MAX * ($k + 1)) {
                break;
            }
            $assessed[$i]['verdict'] = self::VERDICT_WASTE;
        }
    }

    /**
     * An assessment as a row shows it.
     *
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    private static function present(array $a): array
    {
        return [
            'verdict' => $a['verdict'],
            'sure' => self::percent($a['verdict'] === self::VERDICT_WINNER ? $a['beats'] : $a['over']),
            'sure_over_target' => self::percent($a['over']),
            'action' => $a['action'],
            'bid_adjust' => $a['bid_adjust'],
            'overspend' => $a['overspend'],
            'matured_cost' => round($a['matured'], 2),
            'est_cpa' => round($a['est_cpa'], 2),
            'target_cpa' => round($a['target'], 2),
        ];
    }

    /**
     * Words and pairs of words that recur in three or more rows whose
     * spend, together, is expected to earn under a quarter of what it cost,
     * and that the model is 90% sure lose money: phrase negatives that block
     * every search containing them. Only cut rows (waste, and no click of
     * them converted) make one, and a word or pair found in any other row is
     * left out: one that is not waste, one bid down because it converted,
     * one never judged (no spend and no conversions), or one in $vetoGrams
     * (gramsOf() of rows whose clicks converted outside the ones judged).
     * The negative would block that row too. A truncated breakdown has
     * none, since the rows past the cut were never read. A pair is left out
     * when a single word in it already covers as many rows. The biggest
     * expected overspend first, fifteen at most. Their overspend overlaps
     * the rows' own, so it is never added to them. A phrase's rows are
     * judged together under the rows' prior, which is wider than one for a
     * sum of rows: their odds are, if anything, understated.
     *
     * @param list<array<string, mixed>> $rows breakdown rows of search terms or keywords
     * @param bool $truncated whether rows past these exist (the breakdown was cut), or the vetoes could not all be read
     * @param array<string, true> $vetoGrams words and pairs no phrase negative may block (gramsOf())
     * @param array<string, true>|null $candidates vocabulary from wordDrainCandidates(), if already read
     * @return list<array{phrase: string, rows: int, total_cost: float, total_leads: float, total_income: float,
     *   overspend: float, sure: int, examples: list<string>}>
     */
    public function wordDrains(array $rows, bool $truncated = false, array $vetoGrams = [], ?array $candidates = null): array
    {
        if ($truncated || ($candidates ?? self::wordDrainCandidates($rows)) === null) {
            return [];
        }
        $assessed = $this->assessAll($rows);
        $grams = [];
        $kept = $vetoGrams;
        foreach ($rows as $i => $row) {
            $cut = isset($assessed[$i])
                && $assessed[$i]['verdict'] === self::VERDICT_WASTE
                && $assessed[$i]['action'] === self::ACTION_CUT;
            $name = $row['name'] ?? null;
            $own = is_string($name) ? self::gramsOf($name) : [];
            if (!$cut) {
                $kept += $own;
                continue;
            }
            foreach (array_keys($own) as $gram) {
                $gram = (string) $gram;
                $g = $grams[$gram] ?? ['cost' => 0.0, 'matured' => 0.0, 'conv' => 0.0, 'income' => 0.0, 'rows' => 0, 'examples' => []];
                $g['cost'] += self::figure($row, 'total_cost');
                $g['matured'] += $assessed[$i]['matured'];
                $g['conv'] += self::figure($row, 'total_leads');
                $g['income'] += self::figure($row, 'total_income');
                $g['rows']++;
                if (count($g['examples']) < 3) {
                    $g['examples'][] = $name;
                }
                $grams[$gram] = $g;
            }
        }

        $m = $this->model;
        $drains = [];
        foreach ($grams as $phrase => $g) {
            if ($g['rows'] < self::DRAIN_MIN_ROWS || $g['cost'] <= 0.0 || isset($kept[$phrase])) {
                continue;
            }
            $target = $m->targetCostFor($g['conv'], $g['income']);
            [, $shortfall, $odds] = $this->prior->overTarget($g['conv'], $g['matured'], $target);
            $overspend = $g['cost'] * $shortfall;
            // The share of its spend its sales are expected to pay for: target × mean rate.
            $earns = $target * $this->prior->meanRate($g['conv'], $g['matured']);
            if ($odds < WasteModel::SURE || $overspend <= 0.0 || $earns >= self::DRAIN_MAX_SHARE) {
                continue;
            }
            $drains[] = [
                'phrase' => (string) $phrase,
                'rows' => $g['rows'],
                'total_cost' => $g['cost'],
                'total_leads' => $g['conv'],
                'total_income' => $g['income'],
                'overspend' => $overspend,
                'sure' => self::percent($odds),
                'examples' => $g['examples'],
            ];
        }
        usort($drains, static fn (array $a, array $b): int => [$b['overspend'], $a['phrase']] <=> [$a['overspend'], $b['phrase']]);

        $listed = [];
        foreach ($drains as $drain) {
            if (str_contains($drain['phrase'], ' ')) {
                $words = explode(' ', $drain['phrase']);
                foreach ($listed as $k) {
                    if (!str_contains($k['phrase'], ' ') && in_array($k['phrase'], $words, true) && $k['rows'] >= $drain['rows']) {
                        continue 2;
                    }
                }
            }
            $listed[] = $drain;
            if (count($listed) === self::DRAIN_MAX) {
                break;
            }
        }

        return $listed;
    }

    /**
     * Read the complete vocabulary before keeping per-phrase statistics.
     * A bounded result keeps the counters and external vetoes small. When
     * the vocabulary is larger, no phrase can be recommended from a partial read.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, true>|null
     */
    public static function wordDrainCandidates(array $rows): ?array
    {
        $candidates = [];
        foreach ($rows as $row) {
            $name = $row['name'] ?? null;
            if (is_string($name)) {
                $candidates += self::gramsOf($name);
                if (count($candidates) > self::DRAIN_VOCABULARY_MAX) {
                    return null;
                }
            }
        }

        return $candidates;
    }

    /**
     * A name's words and adjacent pairs, lower-cased, stop words and single
     * letters left out: the phrases it could be a drain for, and the ones a
     * phrase negative would block in it.
     *
     * @return array<string, true>
     */
    public static function gramsOf(string $name): array
    {
        // Mask the operand before splitting any wrappers that also delimit the operator.
        $name = preg_replace(
            [self::SITE_OPERATOR_PATTERN, '/[' . self::QUERY_WRAPPERS . ']/u'],
            [' & ', ' '],
            $name
        );
        if ($name === null) {
            return [];
        }
        // These characters distinguish Google Ads negatives, so a pair cannot span them.
        $name = str_replace(['.', '&', '*'], ['', ' & ', ' * '], $name);
        // Isolate those significant symbols before dropping plus tokens, including from conversion vetoes.
        $name = preg_replace('/(?<!\S)\S*\+\S*/u', ' & ', $name);
        if ($name === null) {
            return [];
        }
        $clean = preg_replace("/[^\\p{L}\\p{N}\\s'&*-]/u", ' ', mb_strtolower($name, 'UTF-8'));
        if ($clean === null) {
            return []; // not valid UTF-8: no words to read
        }
        $stop = array_flip(self::STOP_WORDS);
        $own = [];
        $previous = null;
        foreach (preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if (mb_strlen($token, 'UTF-8') <= 1 || str_starts_with($token, '-') || isset($stop[$token])) {
                $previous = null;
                continue;
            }
            $own[$token] = true;
            if ($previous !== null) {
                $own[$previous . ' ' . $token] = true;
            }
            $previous = $token;
        }

        return $own;
    }

    /**
     * The totals of scored rows: the wasted total (the waste rows' expected
     * overspend), split into cuts and bid-downs, what is still being
     * watched, and `false_share`, at most the share of the waste rows
     * expected to be within their target after all (from their whole-percent
     * odds, so rounded against the claim).
     *
     * @param list<array<string, mixed>> $scored
     * @return array{wasted: float, wasted_rows: int, cut: float, bid_down: float, watch: float, watch_rows: int,
     *   spend: float, rows: int, false_share: ?float}
     */
    public static function totals(array $scored): array
    {
        $t = ['wasted' => 0.0, 'wasted_rows' => 0, 'cut' => 0.0, 'bid_down' => 0.0, 'watch' => 0.0, 'watch_rows' => 0, 'spend' => 0.0, 'rows' => count($scored)];
        $wrong = 0.0;
        foreach ($scored as $row) {
            $t['spend'] += self::figure($row, 'total_cost');
            if ($row['verdict'] === self::VERDICT_WASTE) {
                $t['wasted'] += $row['overspend'];
                $t['wasted_rows']++;
                $t[$row['action'] === self::ACTION_CUT ? 'cut' : 'bid_down'] += $row['overspend'];
                $wrong += (100 - (int) $row['sure_over_target']) / 100.0;
            } elseif ($row['verdict'] === self::VERDICT_WATCH) {
                $t['watch'] += $row['overspend'];
                $t['watch_rows']++;
            }
        }
        foreach (['wasted', 'cut', 'bid_down', 'watch', 'spend'] as $money) {
            $t[$money] = round($t[$money], 2);
        }
        $t['false_share'] = $t['wasted_rows'] > 0 ? round($wrong / $t['wasted_rows'], 3) : null;

        return $t;
    }

    private static function percent(float $odds): int
    {
        return (int) min(99, floor($odds * 100.0));
    }

    /**
     * The row's matured spend: `matured_cost` when it carries one, else its
     * whole cost.
     *
     * @param array<string, mixed> $row
     */
    private static function matured(array $row, float $cost): float
    {
        return array_key_exists('matured_cost', $row) ? min($cost, self::figure($row, 'matured_cost')) : $cost;
    }

    /** @param array<string, mixed> $row */
    private static function figure(array $row, string $key): float
    {
        $v = $row[$key] ?? 0;
        if (!is_int($v) && !is_float($v) && !(is_string($v) && is_numeric($v))) {
            throw new \InvalidArgumentException("Row figure $key is not a number");
        }
        $f = (float) $v;
        if (!is_finite($f)) {
            throw new \InvalidArgumentException("Row figure $key is not finite");
        }

        // Refunds can take a row's income below 0: it earned nothing.
        return max(0.0, $f);
    }
}
