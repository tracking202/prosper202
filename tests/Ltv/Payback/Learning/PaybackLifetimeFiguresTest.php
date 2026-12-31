<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Benchmarks\Definitions\PaybackLifetime;
use Prosper202\Benchmarks\PayloadBuilder;
use Prosper202\Ltv\Payback\Learning\History;
use Prosper202\Ltv\Payback\Learning\PaybackLifetimeFigures;
use Prosper202\Ltv\Payback\Learning\Rng;

/**
 * payback.lifetime's figures, each checked against a count written from
 * the definition's own words on the raw subscriptions (start, end), not
 * through the model's helpers.
 */
final class PaybackLifetimeFiguresTest extends TestCase
{
    private const array SEARCH_AND_SOCIAL = [
        1 => ['name' => 'Search one', 'removed' => false, 'kind' => 'search'],
        2 => ['name' => 'Social one', 'removed' => false, 'kind' => 'social'],
    ];

    private static function book(int $seed = 21): History
    {
        // Churn that falls with tenure (each subscriber's own chance), two traffic sources 2:1.
        $h = SyntheticHistory::subscriptions(1500, static fn (Rng $r): float => 0.03 + 0.2 * $r->uniform() ** 2, 40.0, 30, $seed,
            static fn (int $i): int => $i % 3 === 0 ? 2 : 1);
        $h->subSource['ppc_network'] = $h->subSource['ppc_account'];

        return $h;
    }

    /** @return array<string, array{0: int, 1: int}> band => [left, due] counted from start and end alone */
    private static function counted(History $h): array
    {
        $m = History::MONTH_SECONDS;
        $from = $h->now - (int) round(12 * $m);
        $out = ['1' => [0, 0], '2-3' => [0, 0], '4-12' => [0, 0]];
        foreach ($h->subStart as $i => $start) {
            $end = $h->subEnd[$i];
            for ($k = 1; $k <= 12; $k++) {
                $at = $start + $k * $m;
                if ($at > $h->now) {
                    break;
                }
                // Billing when renewal k came: not ended before the period it would renew.
                if ($end !== 0 && $end < $start + ($k - 1) * $m) {
                    break;
                }
                if ($at < $from) {
                    continue;
                }
                $band = $k === 1 ? '1' : ($k <= 3 ? '2-3' : '4-12');
                $out[$band][1]++;
                if ($end !== 0 && $end < $at) {
                    $out[$band][0]++;
                }
            }
        }

        return $out;
    }

    public function testChurnIsTheShareThatLeftOfTheRenewalsThatCameDueInTheLastTwelveMonths(): void
    {
        $h = self::book();
        $figures = PaybackLifetimeFigures::of($h, self::SEARCH_AND_SOCIAL)['figures'];
        foreach (self::counted($h) as $band => [$left, $due]) {
            self::assertGreaterThanOrEqual(PaybackLifetimeFigures::MIN_DUES, $due);
            self::assertEqualsWithDelta($left / $due, $figures['churn'][$band], 1e-12, "band $band: $left of $due");
        }
        self::assertGreaterThan($figures['churn']['4-12'], $figures['churn']['1'], 'Churn that falls with tenure reads as falling.');
    }

    public function testABandWithTooFewRenewalsDueIsNull(): void
    {
        // Two months of history: no renewal 4 has come, and only a handful of renewal 2.
        $h = SyntheticHistory::subscriptions(30, static fn (Rng $r): float => 0.1, 40.0, 2, 4);
        $figures = PaybackLifetimeFigures::of($h, self::SEARCH_AND_SOCIAL)['figures'];
        self::assertNull($figures['churn']['4-12']);
        self::assertNull($figures['churn']['2-3']);
        self::assertNull($figures['revenue_kept_12'], 'No start month has reached its twelfth.');
    }

    public function testRevenueKeptIsMonthTwelveOverMonthOneOfTheSameStartMonths(): void
    {
        $h = self::book(8);
        $figures = PaybackLifetimeFigures::of($h, self::SEARCH_AND_SOCIAL)['figures'];
        // Every payment is 40, so revenue kept is the share of the qualifying start months' subscriptions that paid a twelfth time.
        $m = History::MONTH_SECONDS;
        $from = $h->now - (int) round(12 * $m);
        $nowBlock = History::block($h->now);
        $started = 0;
        $twelfth = 0;
        foreach ($h->subStart as $i => $start) {
            $c = History::block($start);
            $mid = History::blockStart($c) + 11.5 * $m;
            if ($c + 13 > $nowBlock || $mid < $from || $mid > $h->now) {
                continue;
            }
            $started++;
            $end = $h->subEnd[$i];
            $payments = (int) floor(max(0, ($end !== 0 ? $end : $h->now) - $start) / $m) + 1;
            $twelfth += $payments >= 12 ? 1 : 0;
        }
        self::assertGreaterThanOrEqual(PaybackLifetimeFigures::MIN_STARTS, $started);
        self::assertEqualsWithDelta($twelfth / $started, $figures['revenue_kept_12'], 1e-12);
    }

    public function testTheSourceTypeIsTheKindMostNewPayingCustomersCameFromWhenThePicksDecideIt(): void
    {
        $h = self::book();
        $answer = PaybackLifetimeFigures::of($h, self::SEARCH_AND_SOCIAL);
        self::assertSame('search', $answer['figures']['source_type']);
        self::assertNull($answer['source_type_why']);

        $unpicked = self::SEARCH_AND_SOCIAL;
        $unpicked[2]['kind'] = null;
        // Search has about twice Social's customers: an unpicked Social cannot overturn it.
        self::assertSame('search', PaybackLifetimeFigures::of($h, $unpicked)['figures']['source_type']);
        $unpicked[1]['kind'] = null;
        $unpicked[2]['kind'] = 'social';
        $answer = PaybackLifetimeFigures::of($h, $unpicked);
        self::assertNull($answer['figures']['source_type'], 'An unpicked Search could be the largest.');
        self::assertStringContainsString('"Search one"', (string) $answer['source_type_why']);
    }

    public function testCountsAndPriceBucketAsTheDefinitionAsks(): void
    {
        $h = self::book();
        $figures = PaybackLifetimeFigures::of($h, self::SEARCH_AND_SOCIAL)['figures'];
        $from = $h->now - (int) round(12 * History::MONTH_SECONDS);
        $customers = [];
        foreach ($h->subStart as $i => $start) {
            if ($start >= $from) {
                $customers[$h->subCustomer[$i]] = true;
            }
        }
        self::assertSame(count($customers), $figures['paying_customers']);
        self::assertSame(365, $figures['days_of_data'], 'Thirty months of history fill the twelve-month window.');
        self::assertEqualsWithDelta(40.0, $figures['monthly_revenue_per_customer'], 1e-9);
        self::assertTrue(PayloadBuilder::enough(new PaybackLifetime(), $figures));
        $bucket = PayloadBuilder::bucket(new PaybackLifetime(), $figures);
        self::assertSame(['source_type' => 'search', 'price_band' => '<50'], $bucket['group']);
        self::assertSame(['1', '2-3', '4-12'], array_map('strval', array_keys($bucket['values']['churn'])));
    }

    public function testAnAccountWithNothingHasNoFigures(): void
    {
        self::assertSame(['figures' => null, 'source_type_why' => null],
            PaybackLifetimeFigures::of(new History(SyntheticHistory::NOW, 'USD'), self::SEARCH_AND_SOCIAL));
    }
}
