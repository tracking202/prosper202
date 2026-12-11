<?php

declare(strict_types=1);

namespace Tests\Report\Geo;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Geo\GeoConfidence;
use Prosper202\Report\Geo\MoveHeadline;

/**
 * The likely figure is what the moved spend would eventually buy, so the
 * headline names what the spend has bought so far and what is still to come.
 */
final class MoveHeadlineTest extends TestCase
{
    /**
     * Four winners and twelve middling locations all arrived, and three
     * losers whose cost is mostly recent (a quarter of its sales in).
     *
     * @return array<string, mixed>
     */
    private static function moved(string $metric, float $loserArrived): array
    {
        $locations = [];
        for ($i = 0; $i < 4; $i++) {
            $locations[] = ['key' => "win$i", 'cost' => 15000.0, 'sales' => 450.0, 'income' => 22500.0, 'arrived' => 1.0];
        }
        for ($i = 0; $i < 12; $i++) {
            $locations[] = ['key' => "mid$i", 'cost' => 18000.0, 'sales' => 390.0, 'income' => 19500.0, 'arrived' => 1.0];
        }
        for ($i = 0; $i < 3; $i++) {
            $locations[] = ['key' => "lose$i", 'cost' => 4000.0, 'sales' => 6.0, 'income' => 300.0, 'arrived' => $loserArrived];
        }
        $moved = GeoConfidence::judge($locations, $metric, null, 0.5)['totals']['move_to_scale'];
        self::assertNotNull($moved, 'the case has winners and losers');

        // Rounded as GET /reports/geo serves totals.
        return array_map(static fn (mixed $v): mixed => is_float($v) ? round($v, 2) : $v, $moved);
    }

    private static function money(float $amount): string
    {
        return '$' . number_format($amount, 2);
    }

    public function testCpaNamesTheSalesStillToComeBesideWhatWasBought(): void
    {
        $moved = self::moved('cpa', 0.25);
        self::assertGreaterThan(100.0, $moved['sales_to_come']);
        self::assertSame(
            '$12,000.00 went to the 3 locations to pull back or exclude and bought 18 sales (about 106 more still to come).'
            . ' Spent where your winners are, it would likely have bought 359 (349 to 370).',
            MoveHeadline::html($moved, 'cpa', 3, self::money(...))
        );
    }

    public function testRoasNamesTheIncomeStillToComeBesideWhatWasEarned(): void
    {
        $moved = self::moved('roas', 0.25);
        $html = MoveHeadline::html($moved, 'roas', 3, self::money(...));
        self::assertStringContainsString(
            'and earned $900.00 (about ' . self::money($moved['income_to_come']) . ' more still to come). Spent where',
            $html
        );
        self::assertStringStartsWith('$5,28', self::money($moved['income_to_come']));
        self::assertStringContainsString('it would likely have earned ' . self::money($moved['likely_income']) . ' (', $html);
    }

    public function testNothingStillToComeAddsNothing(): void
    {
        foreach (['cpa', 'roas'] as $metric) {
            $html = MoveHeadline::html(self::moved($metric, 1.0), $metric, 3, self::money(...));
            self::assertStringNotContainsString('still to come', $html, $metric);
        }
        $base = ['spend' => 100.0, 'sales' => 1.0, 'likely_sales' => 3.0, 'likely_sales_low' => 2.0, 'likely_sales_high' => 4.0,
            'income' => 50.0, 'likely_income' => 150.0, 'likely_income_low' => 100.0, 'likely_income_high' => 200.0];
        self::assertStringContainsString(
            'location to pull back or exclude and bought 1 sale. Spent',
            MoveHeadline::html($base + ['sales_to_come' => 0.49], 'cpa', 1, self::money(...))
        );
        self::assertStringContainsString(
            'bought 1 sale (about 1 more still to come).',
            MoveHeadline::html($base + ['sales_to_come' => 0.5], 'cpa', 1, self::money(...))
        );
        self::assertStringContainsString(
            'earned $50.00. Spent',
            MoveHeadline::html($base + ['income_to_come' => 0.49], 'roas', 1, self::money(...))
        );
    }

    public function testThePageShowsThisHeadline(): void
    {
        $page = (string) file_get_contents(dirname(__DIR__, 3) . '/tracking202/analyze/geo_confidence.php');
        self::assertSame(1, substr_count($page, 'MoveHeadline::html($moved, $metric, $pulled, $money)'));
        self::assertStringNotContainsString('would likely have', $page, 'the page keeps no copy of its own');
    }
}
