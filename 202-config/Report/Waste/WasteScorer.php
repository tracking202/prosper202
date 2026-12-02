<?php

declare(strict_types=1);

namespace Prosper202\Report\Waste;

use Prosper202\Statistics\GammaPoisson;

/**
 * The odds that each row of a breakdown is losing money, and what to do
 * about the ones that surely are.
 *
 * Every row is scored with GammaPoisson against its target cost per
 * conversion (WasteModel):
 *  - sure_over_target: the chance its true cost per conversion is above the
 *    target, as a whole percent (99 at most: nothing here is certain);
 *  - action: cut when it has no conversions or earns under 30% of its
 *    target, else bid down by the share it misses (10% to 90%, in fives);
 *    null with bid_adjust for a row within its target;
 *  - sure: the odds its verdict rests on. A cut is judged against the
 *    target, a bid-down against the target plus 25%, so a row a little over
 *    the line is not called overpriced on noise;
 *  - verdict: waste (overspent and 90% sure), watch (overspent and 70%
 *    sure), winner (90% sure it beats the target by 25%, with 2 or more
 *    conversions), else ok;
 *  - overspend: what it spent beyond what its sales allow at the target.
 *    The report's wasted total adds the overspend of the waste rows only.
 *  - spend_to_be_sure: what it would have to spend with its conversions so
 *    far for the model to be 90% sure, the number a row still under
 *    judgement needs.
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

    /** Words a phrase negative never stands on alone. */
    private const array STOP_WORDS = [
        'a', 'an', 'and', 'the', 'of', 'for', 'to', 'in', 'on', 'at', 'by', 'with', 'from', 'or', 'is', 'are', 'be',
        'it', 'my', 'me', 'i', 'you', 'your', 'our', 'we', 'how', 'what', 'where', 'when', 'which', 'who', 'why',
        'can', 'do', 'does', 'near', 'vs', 'best', 'top', 'buy', 'get',
    ];
    /** A word or pair must recur in this many rows to be a phrase negative. */
    private const int DRAIN_MIN_ROWS = 3;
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
     * @param list<array<string, mixed>> $rows breakdown rows: id, name, total_clicks, total_leads, total_income, total_cost
     * @return list<array<string, mixed>>
     */
    public function score(array $rows): array
    {
        $scored = [];
        foreach ($rows as $row) {
            $cost = self::figure($row, 'total_cost');
            $conversions = self::figure($row, 'total_leads');
            if ($cost <= 0.0 && $conversions <= 0.0) {
                continue;
            }
            $scored[] = $row + $this->judge($cost, $conversions, self::figure($row, 'total_income'));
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
     * One row's figures judged.
     *
     * @return array{verdict: string, sure: int, sure_over_target: int, odds: float, action: ?string,
     *   bid_adjust: ?int, overspend: float, est_cpa: float, target_cpa: float, spend_to_be_sure: float}
     */
    public function judge(float $cost, float $conversions, float $income): array
    {
        $m = $this->model;
        $target = $m->targetCostFor($conversions, $income);
        $prior = WasteModel::PRIOR_CONVERSIONS;
        $priorSpend = $m->priorCpa * $prior;

        $overTarget = GammaPoisson::chanceCostAbove($conversions, $cost, $target, $prior, $priorSpend);
        $overMargin = GammaPoisson::chanceCostAbove($conversions, $cost, $target * WasteModel::BID_MARGIN, $prior, $priorSpend);
        $beatsMargin = 1.0 - GammaPoisson::chanceCostAbove($conversions, $cost, $target / WasteModel::BID_MARGIN, $prior, $priorSpend);
        $overspend = $m->overspend($cost, $conversions, $income);

        $share = $m->allowedSpend($conversions, $income) / max(1e-9, $cost);
        if ($conversions <= 0.0 || $share < WasteModel::CUT_SHARE) {
            $action = self::ACTION_CUT;
            $adjust = -100;
            $odds = $overTarget;
        } else {
            $action = self::ACTION_BID_DOWN;
            // Halves round up (-12.5 to -10), not away from zero as round() would.
            $adjust = (int) max(-90, min(-10, floor(($share - 1.0) * 100.0 / 5.0 + 0.5) * 5));
            $odds = $overMargin;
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
            'sure' => self::percent($odds),
            'sure_over_target' => self::percent($overTarget),
            'odds' => $odds,
            'action' => $action,
            'bid_adjust' => $adjust,
            'overspend' => round($overspend, 2),
            'est_cpa' => round(GammaPoisson::shrunkCost($conversions, $cost, $prior, $priorSpend), 2),
            'target_cpa' => round($target, 2),
            'spend_to_be_sure' => round(
                GammaPoisson::spendToBeSure($conversions, $target, $prior, $priorSpend, WasteModel::WASTE_SURENESS),
                2
            ),
        ];
    }

    /**
     * Words and pairs of words that recur in three or more rows whose spend,
     * together, earned under a quarter of what it cost, and that the model is
     * 90% sure lose money: phrase negatives that block every search
     * containing them. A pair is left out when a single word in it already
     * covers as many rows. The biggest overspend first, fifteen at most.
     * Their overspend overlaps the rows' own, so it is never added to them.
     *
     * @param list<array<string, mixed>> $rows breakdown rows of search terms or keywords
     * @return list<array{phrase: string, rows: int, total_cost: float, total_leads: float, total_income: float,
     *   overspend: float, sure: int, examples: list<string>}>
     */
    public function wordDrains(array $rows): array
    {
        $stop = array_flip(self::STOP_WORDS);
        $grams = [];
        foreach ($rows as $row) {
            $name = $row['name'] ?? null;
            if (!is_string($name) || $name === '') {
                continue;
            }
            $clean = preg_replace("/[^\\p{L}\\p{N}\\s'-]/u", ' ', mb_strtolower($name, 'UTF-8'));
            if ($clean === null) {
                continue; // not valid UTF-8: no words to read
            }
            $tokens = array_values(array_filter(
                preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [],
                static fn (string $w): bool => mb_strlen($w, 'UTF-8') > 1 && !isset($stop[$w])
            ));
            $own = array_fill_keys($tokens, true);
            for ($i = 0; $i + 1 < count($tokens); $i++) {
                $own[$tokens[$i] . ' ' . $tokens[$i + 1]] = true;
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
            if ($g['rows'] < self::DRAIN_MIN_ROWS || $g['cost'] <= 0.0) {
                continue;
            }
            $target = $m->targetCostFor($g['conv'], $g['income']);
            $odds = GammaPoisson::chanceCostAbove($g['conv'], $g['cost'], $target, $prior, $m->priorCpa * $prior);
            $overspend = $m->overspend($g['cost'], $g['conv'], $g['income']);
            $earns = $m->allowedSpend($g['conv'], $g['income']);
            if ($odds < WasteModel::WASTE_SURENESS || $overspend <= 0.0 || $earns >= self::DRAIN_MAX_SHARE * $g['cost']) {
                continue;
            }
            $drains[] = [
                'phrase' => (string) $phrase,
                'rows' => $g['rows'],
                'total_cost' => round($g['cost'], 2),
                'total_leads' => $g['conv'],
                'total_income' => round($g['income'], 2),
                'overspend' => round($overspend, 2),
                'sure' => self::percent($odds),
                'examples' => $g['examples'],
            ];
        }
        usort($drains, static fn (array $a, array $b): int => [$b['overspend'], $a['phrase']] <=> [$a['overspend'], $b['phrase']]);

        $kept = [];
        foreach ($drains as $drain) {
            if (str_contains($drain['phrase'], ' ')) {
                $words = explode(' ', $drain['phrase']);
                foreach ($kept as $k) {
                    if (!str_contains($k['phrase'], ' ') && in_array($k['phrase'], $words, true) && $k['rows'] >= $drain['rows']) {
                        continue 2;
                    }
                }
            }
            $kept[] = $drain;
            if (count($kept) === self::DRAIN_MAX) {
                break;
            }
        }

        return $kept;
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
