<?php

declare(strict_types=1);

namespace Tests\Report\Json;

use PHPUnit\Framework\TestCase;
use Tracking202\Report\Json\FlatReportPayloadBuilder;

/** The report JSON lists what a row earned in other currencies, except to someone not shown campaign figures. */
final class FlatReportOtherCurrenciesTest extends TestCase
{
    public function testARowListsWhatItsMetricsLeaveOut(): void
    {
        $others = [['currency' => 'USD', 'conversions' => 1, 'amount' => '27.00000']];
        $read = static function (array $row, bool $restricted): array {
            $rows = (new \ReflectionMethod(FlatReportPayloadBuilder::class, 'buildRows'))->invoke(null, 'keyword', [$row], $restricted);
            $totals = (new \ReflectionMethod(FlatReportPayloadBuilder::class, 'buildTotals'))->invoke(null, $row, $restricted);

            return [$rows[0]['otherCurrencies'] ?? null, $totals['otherCurrencies'] ?? null];
        };

        self::assertSame([$others, $others], $read(['keyword' => 'shoes', 'other_currencies' => $others], false));
        self::assertSame([null, null], $read(['keyword' => 'shoes', 'other_currencies' => $others], true));
        self::assertSame([null, null], $read(['keyword' => 'shoes', 'other_currencies' => []], false));
        self::assertSame([null, null], $read(['keyword' => 'shoes'], false));
    }
}
