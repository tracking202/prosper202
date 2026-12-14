<?php

declare(strict_types=1);

namespace Tests\Report\ClientReport;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ClientReport\CampaignVerdicts;
use Prosper202\Report\ClientReport\ClientReport;

/**
 * The tests behind "cut this campaign" and "grow that one": the exact
 * binomial tails, Holm's step-down, and, by a seeded simulation of reports
 * over campaigns that are in truth alike, how often one is called anyway.
 */
final class CampaignVerdictsTest extends TestCase
{
    public function testBinomialTailsAreExact(): void
    {
        // Binomial(10, 1/2): P(X <= 2) = P(X >= 8) = 56 / 1024.
        self::assertEqualsWithDelta(56 / 1024, CampaignVerdicts::binomialTail(2, 10, 0.5, false), 1e-12);
        self::assertEqualsWithDelta(56 / 1024, CampaignVerdicts::binomialTail(8, 10, 0.5, true), 1e-12);
        self::assertEqualsWithDelta(112 / 1024, CampaignVerdicts::binomialTwoSided(2, 10, 0.5), 1e-12);
        self::assertSame(1.0, CampaignVerdicts::binomialTwoSided(5, 10, 0.5));
        self::assertSame(1.0, CampaignVerdicts::binomialTail(0, 7, 0.3, true));
        self::assertSame(0.0, CampaignVerdicts::binomialTail(8, 7, 0.3, true));

        // Either side of the mode, far into the tail, against the terms summed.
        $cases = [[3, 400, 0.02, false], [20, 400, 0.02, true], [0, 50, 0.1, false], [140, 1000, 0.1, true]];
        $cases[] = [61, 1000, 0.1, false];
        foreach ($cases as [$k, $n, $q, $upper]) {
            $sum = 0.0;
            foreach ($upper ? range($k, $n) : range(0, $k) as $j) {
                $sum += CampaignVerdicts::binomialPmf($j, $n, $q);
            }
            $tail = CampaignVerdicts::binomialTail($k, $n, $q, $upper);
            self::assertEqualsWithDelta($sum, $tail, $sum * 1e-9 + 1e-300, "$k of $n at $q");
        }
    }

    public function testHolmStepsDownAndStopsAtTheFirstThatFails(): void
    {
        $called = CampaignVerdicts::holm(['a' => 0.01, 'b' => 0.04, 'c' => 0.03, 'd' => 0.005]);

        // 0.005 <= .05/4, 0.01 <= .05/3, 0.03 > .05/2: the last two are not called.
        self::assertSame(['a' => true, 'b' => false, 'c' => false, 'd' => true], $called);
        self::assertSame(['x' => true], CampaignVerdicts::holm(['x' => 0.049]));
    }

    /**
     * Reports over 20 campaigns that convert alike (Poisson conversions at
     * one rate per dollar, spend between $200 and $2,000): a campaign is
     * called better or worse than the rest in under 5% of them, on cost per
     * conversion and on return (sale values exponential, then log-normal
     * with a spread of 4.2). Measured: 4.0%, 1.5%, 3.1%, 0.3% and 2.1% of
     * 2,000 reports. Each campaign tested on its own at 5% called one in about
     * 43% of them.
     */
    public function testCampaignsThatAreAlikeAreRarelyCalled(): void
    {
        $scenarios = [['cpa', 'exp', 0.02], ['cpa', 'exp', 0.003], ['roas', 'exp', 0.02], ['roas', 'exp', 0.003]];
        $scenarios[] = ['roas', 'lognormal', 0.02];
        foreach ($scenarios as [$goal, $values, $rate]) {
            $called = self::simulate($goal, $values, $rate, 1.0, 2000);
            $what = "$goal, $values values, $rate conversions per dollar: " . json_encode($called);
            self::assertLessThanOrEqual(0.05, $called['any'], $what);
        }
    }

    /** One campaign truly 0.4 times or twice the rest is still named (measured: 41%, 45% and 27% of 600 reports). */
    public function testACampaignThatTrulyDiffersIsNamed(): void
    {
        $named = static fn (string $goal, float $effect): float
            => self::simulate($goal, 'exp', 0.02, $effect, 600)['named'];
        self::assertGreaterThanOrEqual(0.35, $named('cpa', 0.4), 'cpa, 0.4 times the rest');
        self::assertGreaterThanOrEqual(0.4, $named('cpa', 2.0), 'cpa, twice the rest');
        self::assertGreaterThanOrEqual(0.2, $named('roas', 2.0), 'roas, twice the rest');
    }

    /**
     * @return array{any: float, named: float} the share of reports that call
     *   any campaign, and that call the first one (the one at $effect times)
     */
    private static function simulate(string $goal, string $values, float $rate, float $effect, int $reports): array
    {
        mt_srand(608);
        $uniform = static fn (): float => max(1e-12, mt_rand() / mt_getrandmax());
        $gauss = static fn (): float => sqrt(-2 * log($uniform())) * cos(2 * M_PI * $uniform());
        $poisson = static function (float $lambda) use ($uniform): int {
            $limit = exp(-$lambda);
            $k = -1;
            for ($p = 1.0; $p > $limit; $k++) {
                $p *= $uniform();
            }

            return $k;
        };
        $any = 0;
        $named = 0;
        for ($r = 0; $r < $reports; $r++) {
            $campaigns = [];
            $total = ['cost' => 0.0, 'clicks' => 0.0, 'conv' => 0.0, 'value' => 0.0];
            $squares = 0.0;
            for ($i = 0; $i < 20; $i++) {
                $cost = (float) (200 + mt_rand(0, 1800));
                $conv = $poisson($cost * $rate * ($i === 0 ? $effect : 1.0));
                $value = 0.0;
                for ($j = 0; $goal === 'roas' && $j < $conv; $j++) {
                    $v = $values === 'lognormal' ? 150 * exp(1.2 * $gauss() - 0.72) : -log($uniform()) * 150;
                    $value += $v;
                    $squares += $v * $v;
                }
                $t = ['cost' => $cost, 'clicks' => $cost, 'conv' => (float) $conv, 'value' => $value];
                foreach ($total as $k => $_) {
                    $total[$k] += $t[$k];
                }
                $campaigns[] = ['name' => 'C' . $i, 'id' => $i + 1, 'c' => $t, 'p' => null];
            }
            $report = ClientReport::build($total, null, $campaigns, [], [
                'currency' => 'USD',
                'current' => ['from' => '2026-11-01', 'to' => '2026-11-30'],
                'previous' => null,
                'goal' => $goal,
                'sale_value_spread' => $total['value'] > 0
                    ? max(1.0, $squares * $total['conv'] / $total['value'] ** 2)
                    : null,
            ]);
            $isVerdict = static fn (array $s): bool => in_array($s['id'], ['cut_campaign', 'grow_campaign'], true);
            $verdicts = array_filter($report['next_steps'], $isVerdict);
            $any += $verdicts === [] ? 0 : 1;
            foreach ($verdicts as $step) {
                if (preg_match('/ C0( |$)/', $step['title']) === 1) {
                    $named++;
                    break;
                }
            }
        }

        return ['any' => $any / $reports, 'named' => $named / $reports];
    }
}
