<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\CampaignFigures;
use PHPUnit\Framework\TestCase;
use Prosper202\Report\LateSales\LateSalesEstimate;

/**
 * A role without access_to_campaign_data reads GET /reports/late-sales with
 * the keys api/v3/index.php masks: every count and money figure, at every
 * depth, is null, and only the ratios and descriptors below keep a number.
 */
final class LateSalesMaskTest extends TestCase
{
    /** Numbers that are not counts or money. */
    private const array KEPT = [
        'cpa_seen', 'cpa_expected', 'roi_seen', 'roi_expected', 'share', 'share_arrived', 'curve_share_arrived',
        'median_days', 'days_to_80', 'days_to_90', 'history_sales_per_click', 'days', 'ppc_network_id',
    ];

    public function testEveryCountAndMoneyFigureIsHidden(): void
    {
        $now = 1796212800;
        $todayStart = $now - 12 * 3600;
        $answer = LateSalesEstimate::build(['2026-12-01', '2026-12-02'], ['7' => [
            'id' => 7,
            'name' => 'Source 7',
            'days' => [
                '2026-12-01' => ['clicks' => 1000, 'cost' => 100.0, 'income' => 400.0, 'sales' => 10],
                '2026-12-02' => ['clicks' => 600, 'cost' => 60.0, 'income' => 40.0, 'sales' => 1],
            ],
            'hours' => [
                '2026-12-01' => [[$todayStart - 86400, 500], [$todayStart - 3600, 500]],
                '2026-12-02' => [[$todayStart, 300], [$now - 1800, 300]],
            ],
            'lags' => [0 => 20, 30 => 5],
            'after_horizon' => 1,
            'history_clicks' => 900,
            'history_sales' => 26,
            'history_income' => 195.0,
        ]], $now, 30, 'days');

        $masked = CampaignFigures::mask($answer, [...CampaignFigures::REPORT, ...CampaignFigures::LATE_SALES]);

        self::assertTrue($masked['masked']);
        $shown = [];
        $hidden = [];
        $walk = static function (array $original, array $node, string $path) use (&$walk, &$shown, &$hidden): void {
            foreach ($original as $key => $value) {
                $at = $path . '.' . $key;
                if (is_array($value)) {
                    $walk($value, $node[$key], $at);
                } elseif (is_int($value) || is_float($value)) {
                    if (is_string($key) && in_array($key, self::KEPT, true)) {
                        continue;
                    }
                    $node[$key] === null ? $hidden[] = $at : $shown[] = $at;
                }
            }
        };
        $walk($answer, $masked, '');

        self::assertSame([], $shown, 'a count or money figure is shown to a role without campaign data');
        self::assertContains('.sources.0.curve.history_clicks', $hidden);
        self::assertContains('.curve.history_clicks', $hidden);
        self::assertContains('.sources.0.days.0.income_expected', $hidden);
        self::assertContains('.sources.0.curve.own_weight', $hidden);
    }
}
