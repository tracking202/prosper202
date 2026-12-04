<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use Tests\Report\Fatigue\FatigueRandom;

/**
 * Simulated ad accounts whose ads wear out in known ways, so a fatigue read
 * can be graded against the truth rather than against itself.
 *
 * An account runs a few to many ads at once; ads launch and stop over its
 * life. Each ad's daily rate is its base rate times its own wear (the truth
 * the model is graded on), times what every ad of the account shares (a
 * weekday cycle, date effects, slides, a shared daily swing), times its own
 * day-to-day noise. Wear is steady, time-driven (from launch or from a later
 * day, straight or easing off), exposure-driven (each impression wears the
 * ad), or a short rise. Each kind of account departs from the defaults the
 * model was built on in one way (KINDS).
 *
 * Every draw comes from FatigueRandom, so a seed names one account on every PHP.
 */
final class FatigueSimulator
{
    /** Days of every account before its evaluation period: the most history a learner may read. */
    public const int HISTORY = 180;

    /** Days the reads are graded over, after the history. */
    public const int EVAL = 56;

    /** Days simulated after the evaluation period, for the truth about later crossings alone. */
    public const int AFTER = 90;

    /** The first simulated day (2025-05-01 as days since 1970-01-01). */
    public const int D0 = 20209;

    /**
     * Each kind's departures from the base account. wear: weekly wear rates
     * drawn uniformly between the two; steady: share of ads that never wear;
     * exposure: share of wearing ads worn by impressions rather than days;
     * ads: ads running at once; weekday: the weekday cycle's size (log);
     * holidays: date effects; slides: account-wide slides; noise: an ad's
     * day-to-day swing beyond counting noise; budget: chance a day changes
     * an ad's budget.
     */
    public const array KINDS = [
        'baseline' => [],
        'fast' => ['wear' => [0.15, 0.45]],
        'slow' => ['wear' => [0.02, 0.09], 'steady' => 0.3],
        'exposure' => ['exposure' => 0.9, 'budget' => 0.08],
        'weekday' => ['weekday' => 0.35, 'ads' => [3, 5]],
        'holiday' => ['holidays' => 4],
        'few' => ['ads' => [2, 3]],
        'slides' => ['slides' => 3],
        'noisy' => ['noise' => 0.3, 'shared' => 0.08],
        'steady' => ['steady' => 0.75, 'wear' => [0.08, 0.2]],
    ];

    private const array BASE = [
        'wear' => [0.05, 0.25], 'steady' => 0.4, 'exposure' => 0.1, 'rising' => 0.05,
        'ads' => [6, 12], 'weekday' => 0.06, 'holidays' => 0, 'slides' => 0,
        'noise' => 0.1, 'shared' => 0.04, 'budget' => 0.01,
    ];

    private FatigueRandom $rng;

    private ?float $spare = null;

    private function __construct(int $seed)
    {
        $this->rng = new FatigueRandom($seed);
    }

    /**
     * One account of $kind.
     *
     * @return array{kind: string, seed: int, first: int, eval_start: int, eval_end: int, last: int, target: float,
     *   ads: list<array{name: string, launch: int, wear: string, days: list<array<string, int|float>>,
     *   own: array<int, float>, level: array<int, float>, cpa_scale: float}>,
     *   shared: array<int, float>}
     *   own: the ad's own wear (log multiplier) by day; level: its expected rate without the
     *   account's day effects or noise; cpa_scale: cost per sale = cpa_scale / level
     */
    public static function account(string $kind, int $seed): array
    {
        if (!isset(self::KINDS[$kind])) {
            throw new \InvalidArgumentException("No simulated account kind $kind");
        }
        $p = self::KINDS[$kind] + self::BASE;
        $sim = new self($seed);
        $first = self::D0;
        $evalStart = $first + self::HISTORY;
        $evalEnd = $evalStart + self::EVAL - 1;
        $last = $evalEnd + self::AFTER;

        $shared = $sim->sharedEffects($p, $first, $last);
        $revenue = 0.0;
        $ads = [];
        $running = (int) round($p['ads'][0] + ($p['ads'][1] - $p['ads'][0]) * $sim->u());
        $meanLife = 60.0;
        // The ads running on the first day, each part way through its life.
        for ($i = 0; $i < $running; $i++) {
            $ad = $sim->ad($p, count($ads), $first - (int) floor(40 * $sim->u()), $first, $last);
            if ($ad['days'] !== []) {
                $ads[] = $ad;
            }
        }
        for ($d = $first + 1; $d <= $evalEnd; $d++) {
            if ($sim->u() < $running / $meanLife) {
                $ads[] = $sim->ad($p, count($ads), $d, $first, $last);
            }
        }
        // What a sale brings in: the median ad starts at 0.55 to 0.8 of it.
        $cpas = [];
        foreach ($ads as $ad) {
            $cpas[] = $ad['cpa_scale'] / $ad['level'][$ad['launch']];
        }
        sort($cpas);
        $revenue = $cpas[intdiv(count($cpas), 2)] / (0.55 + 0.25 * $sim->u());

        foreach ($ads as $k => $ad) {
            foreach ($ad['days'] as $j => $row) {
                $d = $row['d'];
                $mu = $row['impr'] * $ad['level'][$d] * exp($shared[$d]) * $sim->gammaMean1($p['noise']);
                $clicks = $sim->poisson($mu);
                $cvr = $ad['cvr'];
                $conv = $sim->poisson($clicks * $cvr);
                $ads[$k]['days'][$j]['clicks'] = $clicks;
                $ads[$k]['days'][$j]['conv'] = $conv;
                $ads[$k]['days'][$j]['revenue'] = round($conv * $revenue, 2);
            }
            unset($ads[$k]['cvr']);
        }

        return [
            'kind' => $kind, 'seed' => $seed, 'first' => $first, 'eval_start' => $evalStart, 'eval_end' => $evalEnd,
            'last' => $last, 'target' => $revenue, 'ads' => $ads, 'shared' => $shared,
        ];
    }

    /**
     * What every ad shares, by day (log): the weekday cycle, date effects (a
     * peak of a day or two, then a slump), slides of a few weeks, and a
     * swing of its own each day.
     *
     * @param array<string, mixed> $p
     * @return array<int, float>
     */
    private function sharedEffects(array $p, int $first, int $last): array
    {
        $week = [];
        for ($w = 0; $w < 7; $w++) {
            $week[$w] = $this->normal();
        }
        $mean = array_sum($week) / 7;
        $sd = sqrt(array_sum(array_map(static fn (float $x): float => ($x - $mean) ** 2, $week)) / 7) ?: 1.0;
        foreach ($week as $w => $x) {
            $week[$w] = $p['weekday'] * ($x - $mean) / $sd;
        }
        $out = [];
        for ($d = $first; $d <= $last; $d++) {
            $out[$d] = $week[($d + 4) % 7] + $p['shared'] * $this->normal();
        }
        $span = $last - $first;
        for ($h = 0; $h < $p['holidays']; $h++) {
            $at = $first + 20 + (int) floor(($span - 40) * $this->u());
            $peak = 0.25 + 0.35 * $this->u();
            $out[$at] += $peak;
            $out[$at + 1] += 0.6 * $peak;
            for ($k = 2; $k <= 8; $k++) {
                $out[$at + $k] -= 0.15 * $peak * (9 - $k) / 7;
            }
        }
        for ($s = 0; $s < $p['slides']; $s++) {
            $at = $first + (int) floor(($span - 30) * $this->u());
            $len = 14 + (int) floor(21 * $this->u());
            $slope = log(1 - (0.03 + 0.07 * $this->u())) / 7 * ($this->u() < 0.75 ? 1 : -0.6);
            for ($d = $at; $d <= $last; $d++) {
                $out[$d] += $slope * min($d - $at, $len);
            }
        }

        return $out;
    }

    /**
     * One ad from $launch (before $first when it was already running) for a
     * life of 3 to 13 weeks.
     *
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private function ad(array $p, int $index, int $launch, int $first, int $last): array
    {
        $life = 21 + (int) floor(70 * $this->u());
        $stop = min($last, $launch + $life - 1);
        $base = 0.012 * exp(0.5 * $this->normal());
        $volume = 12000 * exp(0.7 * $this->normal());
        $cpm = 8 * exp(0.3 * $this->normal());
        $cvr = 0.04 * exp(0.4 * $this->normal());
        $pick = $this->u();
        $weekly = $p['wear'][0] + ($p['wear'][1] - $p['wear'][0]) * $this->u();
        $rate = log(1 - $weekly) / 7;
        if ($pick < $p['steady']) {
            $wear = 'steady';
        } elseif ($pick < $p['steady'] + $p['rising']) {
            $wear = 'rising';
        } elseif ($this->u() < $p['exposure']) {
            $wear = 'exposure';
        } else {
            $wear = 'time';
        }
        $onset = $this->u() < 0.5 ? 0 : 5 + (int) floor(35 * $this->u());
        $ease = $this->u() < 0.4 ? 0.01 + 0.04 * $this->u() : 0.0;
        $rise = log(1 + 0.03 + 0.12 * $this->u()) / 7;
        $riseDays = 14 + (int) floor(14 * $this->u());
        $perImpression = $rate / $volume;

        $days = [];
        $own = [];
        $level = [];
        $cum = 0.0;
        $daily = $volume;
        for ($d = $launch; $d <= $stop; $d++) {
            $age = $d - $launch;
            if ($this->u() < $p['budget']) {
                $daily *= exp(1.4 * $this->u() - 0.7);
            }
            $impr = max(0, (int) round($daily * exp(0.15 * $this->normal())));
            $o = match ($wear) {
                'steady' => 0.0,
                'rising' => $rise * min($age, $riseDays),
                'exposure' => $perImpression * $cum,
                default => $age <= $onset ? 0.0 : ($ease > 0
                    ? $rate * (1 - exp(-$ease * ($age - $onset))) / $ease
                    : $rate * ($age - $onset)),
            };
            $cum += $impr;
            $own[$d] = $o;
            $level[$d] = $base * exp($o);
            if ($d >= $first) {
                $days[] = ['d' => $d, 'impr' => $impr, 'clicks' => 0, 'spend' => round($impr / 1000 * $cpm, 2)];
            }
        }

        return [
            'name' => sprintf('ad%03d', $index), 'launch' => $launch, 'wear' => $wear, 'days' => $days,
            'own' => $own, 'level' => $level, 'cpa_scale' => $cpm / 1000 / $cvr, 'cvr' => $cvr,
        ];
    }

    private function u(): float
    {
        return $this->rng->next();
    }

    /** A standard normal draw (Box and Muller, the second value kept). */
    private function normal(): float
    {
        if ($this->spare !== null) {
            $z = $this->spare;
            $this->spare = null;

            return $z;
        }
        $u = max(1e-12, $this->u());
        $v = $this->u();
        $r = sqrt(-2 * log($u));
        $this->spare = $r * sin(2 * M_PI * $v);

        return $r * cos(2 * M_PI * $v);
    }

    /** A gamma draw with mean 1 and standard deviation $sd (Marsaglia and Tsang). */
    private function gammaMean1(float $sd): float
    {
        if ($sd <= 0) {
            return 1.0;
        }
        $k = 1 / ($sd * $sd);
        $d = $k - 1 / 3;
        $c = 1 / sqrt(9 * $d);
        while (true) {
            $x = $this->normal();
            $v = (1 + $c * $x) ** 3;
            if ($v <= 0) {
                continue;
            }
            $u = $this->u();
            if (log(max(1e-300, $u)) < 0.5 * $x * $x + $d - $d * $v + $d * log($v)) {
                return $d * $v / $k;
            }
        }
    }

    /** A Poisson draw: by multiplication up to 30, a rounded normal above. */
    private function poisson(float $mu): int
    {
        if ($mu <= 0) {
            return 0;
        }
        if ($mu > 30) {
            return max(0, (int) round($mu + sqrt($mu) * $this->normal()));
        }
        $l = exp(-$mu);
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= $this->u();
        } while ($p > $l);

        return $k - 1;
    }
}
