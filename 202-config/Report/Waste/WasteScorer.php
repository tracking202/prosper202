<?php

declare(strict_types=1);

namespace Prosper202\Report\Waste;

use Prosper202\Statistics\GammaPoisson;

/**
 * The odds that each row of a breakdown is losing money, and what to do
 * about the ones that surely are.
 *
 * Every row is scored with GammaPoisson against its target cost per
 * conversion (WasteModel). The odds that it is over the target rest on its
 * own figures alone: one conversion on no spend, which makes them the
 * one-sided Poisson test, 1 - P(X <= conversions | spend / target). A row
 * with no spend is 0% sure, one with no conversions is 90% sure from 2.3
 * times its target, and a row truly at its target is called 90% sure at
 * most one time in ten, whatever it spent. est_cpa starts from one
 * conversion at the account's cost per conversion.
 *  - sure_over_target: the chance its true cost per conversion is above the
 *    target, as a whole percent (99 at most: nothing here is certain);
 *  - action: cut when no click of the row converted, here or among the
 *    clicks the report leaves out (`converted_elsewhere`); else bid down by
 *    the share it misses (10% to 90%, in fives). A row that converted is
 *    never cut, so no list that stops traffic names it. Null with
 *    bid_adjust for a row within its target;
 *  - sure: the odds its verdict rests on. A cut is judged against the
 *    target, a bid-down against the target plus 25%, so a row a little over
 *    the line is not called overpriced on noise;
 *  - verdict: waste (overspent and 90% sure), watch (overspent and 70%
 *    sure), winner (90% sure it beats the target by 25%, with 2 or more
 *    conversions), else ok;
 *  - overspend: what it spent beyond what its sales allow at the target.
 *    The report's wasted total adds the overspend of the waste rows only.
 *  - spend_to_be_sure: what it would have to spend with its conversions so
 *    far for the cut or bid-down confidence to reach 90%, rounded up to cents.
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
    /** A phrase negative's rows earn under this share of what they spent. */
    private const float DRAIN_MAX_SHARE = 0.25;

    public function __construct(private readonly WasteModel $model)
    {
    }

    /**
     * Each row with spend or conversions, scored, waste first and then by
     * overspend times its odds. A row with neither has nothing to judge and
     * is left out.
     *
     * @param list<array<string, mixed>> $rows breakdown rows: id, name, total_clicks, total_leads, total_income,
     *     total_cost, and optionally converted_elsewhere (conversions on clicks of the row the report leaves out)
     * @return list<array<string, mixed>>
     */
    public function score(array $rows): array
    {
        $scored = [];
        foreach ($rows as $row) {
            if (!self::judged($row)) {
                continue;
            }
            $scored[] = $row + $this->judge(
                self::figure($row, 'total_cost'),
                self::figure($row, 'total_leads'),
                self::figure($row, 'total_income'),
                self::figure($row, 'converted_elsewhere')
            );
        }
        usort($scored, static function (array $a, array $b): int {
            $wa = $a['verdict'] === self::VERDICT_WASTE;
            $wb = $b['verdict'] === self::VERDICT_WASTE;
            if ($wa !== $wb) {
                return $wa ? -1 : 1;
            }

            return ($b['overspend'] * $b['odds']) <=> ($a['overspend'] * $a['odds']);
        });

        return array_map(static function (array $row): array {
            unset($row['odds']);

            return $row;
        }, $scored);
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
     * One row's figures judged.
     *
     * @return array{verdict: string, sure: int, sure_over_target: int, odds: float, action: ?string,
     *   bid_adjust: ?int, overspend: float, est_cpa: float, target_cpa: float, spend_to_be_sure: float}
     */
    public function judge(float $cost, float $conversions, float $income, float $convertedElsewhere = 0.0): array
    {
        $a = $this->assess($cost, $conversions, $income, $convertedElsewhere);
        $prior = WasteModel::PRIOR_CONVERSIONS;
        $estimatePriorSpend = $this->model->priorCpa * $prior;
        $oddsPriorSpend = self::oddsPriorSpend();

        return [
            'verdict' => $a['verdict'],
            'sure' => self::percent($a['odds']),
            'sure_over_target' => self::percent($a['over_target']),
            'odds' => $a['odds'],
            'action' => $a['action'],
            'bid_adjust' => $a['bid_adjust'],
            'overspend' => $a['overspend'],
            'est_cpa' => round(GammaPoisson::shrunkCost($conversions, $cost, $prior, $estimatePriorSpend), 2),
            'target_cpa' => round($a['target'], 2),
            'spend_to_be_sure' => ceil(GammaPoisson::spendToBeSure(
                $conversions,
                $a['action_target'],
                $prior,
                $oddsPriorSpend,
                WasteModel::WASTE_SURENESS
            ) * 100) / 100,
        ];
    }

    /**
     * The prior spend the odds start from: none. With one prior conversion
     * on no spend, the chance of being over a target is the one-sided
     * Poisson test against it, so the odds come from the row's own figures
     * and a row at its target is called 90% sure at most one time in ten.
     * A prior spend of one conversion at the target called 27% of rows
     * with no conversions 90% sure at 1.3 times their target when every
     * one of them was at it (WasteNullListingRateTest).
     */
    private static function oddsPriorSpend(): float
    {
        return 0.0;
    }

    /**
     * The verdict and what it rests on, without the figures only judge() shows.
     *
     * @return array{verdict: string, odds: float, over_target: float, action: ?string, bid_adjust: ?int,
     *   overspend: float, target: float, action_target: float}
     */
    private function assess(float $cost, float $conversions, float $income, float $convertedElsewhere = 0.0): array
    {
        $m = $this->model;
        $target = $m->targetCostFor($conversions, $income);
        $prior = WasteModel::PRIOR_CONVERSIONS;
        $priorSpend = self::oddsPriorSpend();

        $overTarget = GammaPoisson::chanceCostAbove($conversions, $cost, $target, $prior, $priorSpend);
        // A winner keeps one prior conversion on its target's spend: on no
        // spend, the prior's conversion would call rows at the line winners.
        $beatsMargin = 1.0 - GammaPoisson::chanceCostAbove(
            $conversions,
            $cost,
            $target / WasteModel::BID_MARGIN,
            $prior,
            $target * $prior
        );
        $overspend = $m->overspend($cost, $conversions, $income);

        $share = $m->allowedSpend($conversions, $income) / max(1e-9, $cost);
        // A row that converted anywhere is bid down, never cut: a cut ends
        // up on a list that stops its traffic (an exact negative, an
        // exclusion, a pause).
        if ($conversions <= 0.0 && $convertedElsewhere <= 0.0) {
            $action = self::ACTION_CUT;
            $adjust = -100;
            $actionTarget = $target;
            $odds = $overTarget;
        } else {
            $action = self::ACTION_BID_DOWN;
            // Halves round up (-12.5 to -10), not away from zero as round() would.
            $adjust = (int) max(-90, min(-10, floor(($share - 1.0) * 100.0 / 5.0 + 0.5) * 5));
            $actionTarget = $target * WasteModel::BID_MARGIN;
            $odds = GammaPoisson::chanceCostAbove($conversions, $cost, $actionTarget, $prior, $priorSpend);
        }

        if ($overspend <= 0.0) {
            // Within its target: nothing to cut or bid down.
            $action = null;
            $adjust = null;
        }

        $verdict = match (true) {
            $overspend > 0.0 && $odds >= WasteModel::WASTE_SURENESS => self::VERDICT_WASTE,
            $overspend > 0.0 && $odds >= WasteModel::WATCH_SURENESS => self::VERDICT_WATCH,
            $beatsMargin >= WasteModel::WASTE_SURENESS && $conversions >= 2.0 => self::VERDICT_WINNER,
            default => self::VERDICT_OK,
        };

        return [
            'verdict' => $verdict,
            'odds' => $odds,
            'over_target' => $overTarget,
            'action' => $action,
            'bid_adjust' => $adjust,
            'overspend' => $overspend,
            'target' => $target,
            'action_target' => $actionTarget,
        ];
    }

    /**
     * Words and pairs of words that recur in three or more rows whose spend,
     * together, earned under a quarter of what it cost, and that the model is
     * 90% sure lose money: phrase negatives that block every search
     * containing them. Only cut rows (waste, and no click of them converted)
     * make one, and a word or pair found in any other row is left out: one
     * that is not waste, one bid down because it converted, one never judged
     * (no spend and no conversions), or one in $vetoGrams (gramsOf() of rows
     * whose clicks converted outside the ones judged). The negative would
     * block that row too. A truncated breakdown has none, since the rows past the cut were
     * never read. A pair is left out when a single word in it already
     * covers as many rows. The biggest overspend first, fifteen at most.
     * Their overspend overlaps the rows' own, so it is never added to them.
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
        $grams = [];
        $kept = $vetoGrams;
        foreach ($rows as $row) {
            $cut = false;
            if (self::judged($row)) {
                $a = $this->assess(
                    self::figure($row, 'total_cost'),
                    self::figure($row, 'total_leads'),
                    self::figure($row, 'total_income'),
                    self::figure($row, 'converted_elsewhere')
                );
                $cut = $a['verdict'] === self::VERDICT_WASTE && $a['action'] === self::ACTION_CUT;
            }
            $name = $row['name'] ?? null;
            $own = is_string($name) ? self::gramsOf($name) : [];
            if (!$cut) {
                $kept += $own;
                continue;
            }
            foreach (array_keys($own) as $gram) {
                $gram = (string) $gram;
                $g = $grams[$gram] ?? ['cost' => 0.0, 'conv' => 0.0, 'income' => 0.0, 'rows' => 0, 'examples' => []];
                $g['cost'] += self::figure($row, 'total_cost');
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
        $prior = WasteModel::PRIOR_CONVERSIONS;
        $drains = [];
        foreach ($grams as $phrase => $g) {
            if ($g['rows'] < self::DRAIN_MIN_ROWS || $g['cost'] <= 0.0 || isset($kept[$phrase])) {
                continue;
            }
            $target = $m->targetCostFor($g['conv'], $g['income']);
            $priorSpend = self::oddsPriorSpend();
            $odds = GammaPoisson::chanceCostAbove($g['conv'], $g['cost'], $target, $prior, $priorSpend);
            $overspend = $m->overspend($g['cost'], $g['conv'], $g['income']);
            $earns = $m->allowedSpend($g['conv'], $g['income']);
            if ($odds < WasteModel::WASTE_SURENESS || $overspend <= 0.0 || $earns >= self::DRAIN_MAX_SHARE * $g['cost']) {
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
     * The totals of scored rows: the wasted total (the waste rows'
     * overspend; nothing below 90% sure counts), split into cuts and
     * bid-downs, and what is still being watched.
     *
     * @param list<array<string, mixed>> $scored
     * @return array{wasted: float, wasted_rows: int, cut: float, bid_down: float, watch: float, watch_rows: int,
     *   spend: float, rows: int}
     */
    public static function totals(array $scored): array
    {
        $t = ['wasted' => 0.0, 'wasted_rows' => 0, 'cut' => 0.0, 'bid_down' => 0.0, 'watch' => 0.0, 'watch_rows' => 0, 'spend' => 0.0, 'rows' => count($scored)];
        foreach ($scored as $row) {
            $t['spend'] += self::figure($row, 'total_cost');
            if ($row['verdict'] === self::VERDICT_WASTE) {
                $t['wasted'] += $row['overspend'];
                $t['wasted_rows']++;
                $t[$row['action'] === self::ACTION_CUT ? 'cut' : 'bid_down'] += $row['overspend'];
            } elseif ($row['verdict'] === self::VERDICT_WATCH) {
                $t['watch'] += $row['overspend'];
                $t['watch_rows']++;
            }
        }
        foreach (['wasted', 'cut', 'bid_down', 'watch', 'spend'] as $money) {
            $t[$money] = round($t[$money], 2);
        }

        return $t;
    }

    private static function percent(float $odds): int
    {
        return (int) min(99, floor($odds * 100.0));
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
