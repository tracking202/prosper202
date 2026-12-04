<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

use Prosper202\Benchmarks\Definitions\PaybackLifetime;

/**
 * The shared payback.lifetime benchmark read back into the churn curve as
 * a prior, while the account's own history is short.
 *
 * The benchmark's median churn of each band (renewal 1, 2-3, 4-12) is the
 * hazard of each renewal of the band, as PaybackLifetimeFigures counts it.
 * A pseudo cohort of N subscribers is followed through those renewals: at
 * renewal k, N S(k-1) h(k) leave (k payments, churned), and N S(12) are
 * still billing after the twelfth (13 payments, censored). Its cells are
 * added to the account's own life table before the sBG curve is fitted, so
 * the benchmark weighs as N more subscribers and no more.
 *
 * N is MONTHS months of the account's own new monthly subscribers (its
 * intake over the last INTAKE_MONTHS months, or over its whole history when
 * shorter, at least MIN_INTAKE_DAYS), the contract's cap of about three
 * months of own data, faded linearly from FADE_FROM_MONTHS of history to
 * nothing at FADE_TO_MONTHS, and never more than the benchmark's own spread
 * stands for (spreadCount()). The fit uses it only while the account's own
 * backtests are too few to choose a curve on (PaybackLearner::fit()). The bands stop at the first one the benchmark
 * leaves null; without churn of renewal 1 there is no prior.
 *
 * Nothing is read here: the benchmark comes in through the fit's options
 * (PaybackLearningRefresh reads it), and a fit without one is the fit as it
 * was.
 */
final class PaybackBenchmarkPrior
{
    /** Months of the account's own new subscribers the benchmark weighs as, at most. */
    public const float MONTHS = 3.0;

    /** History, in months, up to which the benchmark has its full weight. */
    public const float FADE_FROM_MONTHS = 6.0;

    /** History, in months, from which the benchmark has none. */
    public const float FADE_TO_MONTHS = 12.0;

    /** Months the intake is measured over (fewer when the history is shorter). */
    public const float INTAKE_MONTHS = 3.0;

    /** The shortest span an intake is measured over. */
    public const int MIN_INTAKE_DAYS = 7;

    /** Renewals the pseudo cohort is followed through (the benchmark's bands reach 12). */
    public const int RENEWALS = 12;

    /**
     * Whether a refit blends a benchmark it read into the curve. Off: on the
     * sealed simulation the blend widened the miss of the 80% range on
     * small books, so the benchmark is read and shown (shown()), not blended.
     */
    public const bool BLEND_BY_DEFAULT = false;

    /**
     * @param array<string, mixed> $benchmark stats, period, group_level (BenchmarkPriorSource::prior()), and
     *     for the simulation study only: months, fade_from, fade_to
     */
    private function __construct(
        public readonly array $hazards,
        public readonly float $subscribers,
        public readonly float $months,
        public readonly float $intake,
        public readonly ?string $period,
        public readonly ?string $groupLevel
    ) {
    }

    /**
     * The prior for $h, or null when $options carry no benchmark, the
     * benchmark has no churn of renewal 1, or its weight comes to nothing.
     *
     * @param array<string, mixed> $options PaybackLearner options
     */
    public static function of(History $h, array $options): ?self
    {
        $benchmark = $options['benchmark'] ?? null;
        if ($benchmark === null) {
            return null;
        }
        if (!is_array($benchmark) || !array_key_exists('stats', $benchmark) || !is_array($benchmark['stats'])) {
            throw new \InvalidArgumentException('A benchmark prior needs the benchmark\'s stats');
        }
        $hazards = self::hazards($benchmark['stats']);
        if ($hazards === []) {
            return null;
        }
        $months = self::number($benchmark, 'months', self::MONTHS);
        $fadeFrom = self::number($benchmark, 'fade_from', self::FADE_FROM_MONTHS);
        $fadeTo = self::number($benchmark, 'fade_to', self::FADE_TO_MONTHS);
        if ($months < 0 || $months > self::MONTHS || $fadeTo < $fadeFrom) {
            throw new \InvalidArgumentException('A benchmark prior weighs 0 to ' . self::MONTHS . ' months and fades forward');
        }
        $length = self::historyMonths($h);
        if ($length === null) {
            return null;
        }
        $fade = $length <= $fadeFrom ? 1.0 : ($length >= $fadeTo ? 0.0 : ($fadeTo - $length) / ($fadeTo - $fadeFrom));
        $intake = self::intake($h, $length);
        $subscribers = $months * $fade * $intake;
        if (($benchmark['spread_cap'] ?? true) !== false) {
            $subscribers = min($subscribers, self::spreadCount($benchmark['stats']));
        }
        if (!($subscribers > 0)) {
            return null;
        }
        $weight = $subscribers / $intake;

        return new self(
            $hazards,
            $subscribers,
            $weight,
            $intake,
            isset($benchmark['period']) ? (string) $benchmark['period'] : null,
            isset($benchmark['group_level']) ? (string) $benchmark['group_level'] : null
        );
    }

    /**
     * The hazard of renewals 1, 2, ... from the benchmark's median churn of
     * each band, up to the first band it leaves null.
     *
     * @param array<string, mixed> $stats dotted field => {p25, p50, p75} or null
     * @return list<float>
     */
    public static function hazards(array $stats): array
    {
        $out = [];
        foreach (PaybackLifetimeFigures::BANDS as $band => [$from, $to]) {
            $field = 'churn.' . $band;
            $stat = $stats[$field] ?? null;
            if ($stat === null) {
                break;
            }
            if (!is_array($stat) || !isset($stat['p50']) || !is_numeric($stat['p50'])) {
                throw new \InvalidArgumentException("The benchmark's $field has no median");
            }
            $p50 = (float) $stat['p50'];
            [$min, $max] = [0.0, PaybackLifetime::CHURN_MAX];
            if ($p50 < $min || $p50 > $max) {
                throw new \InvalidArgumentException("The benchmark's $field median $p50 is outside [$min, $max]");
            }
            for ($k = $from; $k <= $to; $k++) {
                $out[] = $p50;
            }
        }

        return $out;
    }

    /**
     * What a benchmark read and not blended shows: the median churn of each
     * band it gives, up to the first null one, checked as hazards() checks it.
     *
     * @param array<string, mixed> $benchmark stats, period, group_level
     * @return array{period: ?string, group_level: ?string, churn: array<string, float>}
     */
    public static function shown(array $benchmark): array
    {
        $stats = $benchmark['stats'] ?? null;
        if (!is_array($stats)) {
            throw new \InvalidArgumentException('The benchmark has no stats');
        }
        $hazards = self::hazards($stats);
        $churn = [];
        foreach (PaybackLifetimeFigures::BANDS as $band => [$from]) {
            if (!array_key_exists($from - 1, $hazards)) {
                break;
            }
            $churn[(string) $band] = $hazards[$from - 1];
        }
        if ($churn === []) {
            throw new \InvalidArgumentException("The benchmark's churn.1 is null");
        }

        return [
            'period' => is_string($benchmark['period'] ?? null) ? $benchmark['period'] : null,
            'group_level' => is_string($benchmark['group_level'] ?? null) ? $benchmark['group_level'] : null,
            'churn' => $churn,
        ];
    }

    /**
     * The most subscribers the benchmark can stand for: how far businesses
     * differ in churn at the first renewal (p25 to p75, a normal's 1.349
     * standard deviations) read as a beta distribution's prior sample size,
     * p(1 - p) / variance - 1. A benchmark whose businesses differ widely
     * says little about any one of them; INF when they do not differ.
     *
     * @param array<string, mixed> $stats
     */
    public static function spreadCount(array $stats): float
    {
        $stat = $stats['churn.1'] ?? null;
        if (!is_array($stat) || !isset($stat['p25'], $stat['p50'], $stat['p75'])
            || !is_numeric($stat['p25']) || !is_numeric($stat['p50']) || !is_numeric($stat['p75'])) {
            throw new \InvalidArgumentException("The benchmark's churn.1 has no p25, p50 and p75");
        }
        [$p25, $p50, $p75] = [(float) $stat['p25'], (float) $stat['p50'], (float) $stat['p75']];
        if ($p25 > $p50 || $p50 > $p75) {
            throw new \InvalidArgumentException("The benchmark's churn.1 percentiles are out of order");
        }
        $sd = ($p75 - $p25) / 1.3489795003921634;
        if ($sd <= 0.0) {
            return INF;
        }

        return max(0.0, $p50 * (1 - $p50) / ($sd * $sd) - 1);
    }

    /**
     * The step from a subscriber's first payment to the later ones, from
     * the benchmark: revenue kept at month 12 over the share of subscribers
     * its churn keeps through eleven renewals. Null when the benchmark has
     * no revenue_kept_12, its churn stops short of renewal 11, or the
     * account has seen a step of its own (a start month whose second month
     * has ended, as Subscriptions::revenueCurve() measures it).
     *
     * @param array<string, mixed> $stats
     */
    public function revenueStep(History $h, array $stats): ?float
    {
        $kept = $stats['revenue_kept_12'] ?? null;
        if ($kept === null || count($this->hazards) < 11) {
            return null;
        }
        if (!is_array($kept) || !isset($kept['p50']) || !is_numeric($kept['p50'])) {
            throw new \InvalidArgumentException("The benchmark's revenue_kept_12 has no median");
        }
        $nowBlock = History::block($h->now);
        foreach ($h->subStart as $i => $start) {
            if (!$h->subAnnual[$i] && History::block($start) + 3 <= $nowBlock && Subscriptions::observe($h, $i)['payments'] >= 2) {
                return null;
            }
        }
        $survive = 1.0;
        for ($k = 0; $k < 11; $k++) {
            $survive *= 1 - $this->hazards[$k];
        }

        return $survive > 0 ? max(0.2, min(5.0, (float) $kept['p50'] / $survive)) : null;
    }

    /** Adds the pseudo cohort to $table (a copy of the account's own life table). */
    public function addTo(LifeTable $table): void
    {
        $alive = $this->subscribers;
        foreach ($this->hazards as $i => $hazard) {
            $k = $i + 1;
            $left = $alive * $hazard;
            if ($left > 0) {
                $table->add($k, true, 0, $left);
            }
            $alive -= $left;
        }
        if ($alive > 0) {
            $table->add(count($this->hazards) + 1, false, 0, $alive);
        }
    }

    /** The account's own life table with the pseudo cohort added. */
    public function blended(LifeTable $own): LifeTable
    {
        $table = new LifeTable();
        foreach ($own->cells() as $cell) {
            $table->add($cell['payments'], $cell['churned'], $cell['entered'], $cell['count']);
        }
        $this->addTo($table);

        return $table;
    }

    /** @return array{tool: string, period: ?string, group_level: ?string, months: float, subscribers: float, renewals: int} */
    public function describe(): array
    {
        return [
            'tool' => PaybackLifetime::TOOL,
            'period' => $this->period,
            'group_level' => $this->groupLevel,
            'months' => round($this->months, 2),
            'subscribers' => round($this->subscribers, 1),
            'renewals' => count($this->hazards),
        ];
    }

    /**
     * Why the benchmark in $options is not blended in for $h (of() is
     * null), null when it is or none came.
     *
     * @param array<string, mixed> $options
     */
    public static function whyNot(History $h, array $options): ?string
    {
        if (($options['benchmark'] ?? null) === null || self::of($h, $options) !== null) {
            return null;
        }

        if (self::hazards($options['benchmark']['stats']) === []) {
            return 'it has no churn of the first renewal for your group';
        }
        $length = self::historyMonths($h);
        if ($length === null) {
            return 'the account has no monthly subscriptions';
        }
        if ($length >= self::number($options['benchmark'], 'fade_to', self::FADE_TO_MONTHS)) {
            return sprintf('your own history is %d months long, enough on its own', (int) floor($length));
        }

        return 'no new monthly subscriptions in the last ' . (int) self::INTAKE_MONTHS . ' months to weigh it against';
    }

    /**
     * What the account is told about the shared benchmark in its model's
     * notes, from the model's prior; null when payback sharing is off (or
     * the model predates the benchmark).
     *
     * @param array<string, mixed> $prior PaybackLearner::fit()'s model['prior']
     * @return ?array{state: string, sentence: string}
     */
    public static function described(array $prior): ?array
    {
        $use = $prior['benchmark'] ?? null;
        $read = $prior['benchmark_read'] ?? null;
        if (is_array($use)) {
            $what = sprintf('the shared benchmark (%s, %s)', self::levelWords($use['group_level'] ?? null), $use['period'] ?? 'period unknown');
            $weight = sprintf('weighing as %s months of your new subscribers (%s)',
                rtrim(rtrim(number_format((float) $use['months'], 1, '.', ''), '0'), '.'),
                number_format((float) $use['subscribers'], 0));
            if ($use['in_chosen_curve'] ?? false) {
                return ['state' => 'used', 'sentence' => 'Churn is fitted with ' . $what . ' as a prior, ' . $weight
                    . ', since your own renewals are still few; its weight fades from ' . (int) self::FADE_FROM_MONTHS
                    . ' to ' . (int) self::FADE_TO_MONTHS . ' months of history.'];
            }

            return ['state' => 'not_chosen', 'sentence' => ucfirst($what) . ' was blended into the falling curve, ' . $weight
                . ', and the backtest chose the constant rate from your own renewals instead.'];
        }
        if (!is_array($read)) {
            return null;
        }
        $shown = $read['shown'] ?? null;
        if (is_array($shown) && is_array($shown['churn'] ?? null)) {
            $words = [];
            foreach ($shown['churn'] as $band => $p50) {
                $words[] = sprintf('%s%% %s', rtrim(rtrim(number_format(100 * (float) $p50, 1, '.', ''), '0'), '.'),
                    (string) $band === '1' ? 'at the first renewal' : 'at renewals ' . $band);
            }

            return ['state' => 'shown', 'sentence' => sprintf('The shared benchmark (%s, %s) gives median churn of %s; it is shown here and not blended into your churn curve.',
                self::levelWords($shown['group_level'] ?? null), $shown['period'] ?? 'period unknown', implode(', ', $words))];
        }
        if (($read['reason'] ?? null) === null) {
            $why = $prior['benchmark_unused'] ?? null;

            return ['state' => 'not_used', 'sentence' => 'The shared benchmark was read and not used'
                . (is_string($why) ? ': ' . $why . '.' : '.')];
        }

        return ['state' => 'none', 'sentence' => 'No shared benchmark is used: ' . rtrim((string) $read['words'], '.') . '.'];
    }

    private static function levelWords(?string $level): string
    {
        return match ($level) {
            'cell' => 'your business type, region, kind of traffic and price band',
            'business_type' => 'your business type',
            'all' => 'all businesses',
            default => 'its group',
        };
    }

    /** Months since the account's first monthly subscription began, null with none. */
    public static function historyMonths(History $h): ?float
    {
        $first = null;
        foreach ($h->subStart as $i => $start) {
            if (!$h->subAnnual[$i]) {
                $first = $first === null ? $start : min($first, $start);
            }
        }

        return $first === null ? null : max(0, $h->now - $first) / History::MONTH_SECONDS;
    }

    /** New monthly subscriptions a month, over the last INTAKE_MONTHS (or the history, at least MIN_INTAKE_DAYS). */
    public static function intake(History $h, float $length): float
    {
        $span = max(self::MIN_INTAKE_DAYS * 86400 / History::MONTH_SECONDS, min(self::INTAKE_MONTHS, $length));
        $from = $h->now - $span * History::MONTH_SECONDS;
        $n = 0;
        foreach ($h->subStart as $i => $start) {
            if (!$h->subAnnual[$i] && $start >= $from && $start <= $h->now) {
                $n++;
            }
        }

        return $n / $span;
    }

    /** @param array<string, mixed> $benchmark */
    private static function number(array $benchmark, string $key, float $default): float
    {
        if (!array_key_exists($key, $benchmark)) {
            return $default;
        }
        if (!is_int($benchmark[$key]) && !is_float($benchmark[$key])) {
            throw new \InvalidArgumentException("A benchmark prior's $key must be a number");
        }

        return (float) $benchmark[$key];
    }
}
