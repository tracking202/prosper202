<?php

declare(strict_types=1);

namespace Tests\Analyze;

use PHPUnit\Framework\TestCase;
use Tracking202\Analyze\AnalyzeReportController;

/**
 * The range the Payback page reads: the reports' shared range when it is long
 * enough to price a customer on, or when this request chose it; otherwise the
 * last 90 days.
 */
final class PaybackWindowTest extends TestCase
{
    private const ZONE = 'America/New_York';

    /** 2026-12-11 15:00 in New York. */
    private const NOW = 1797019200;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/tracking202/analyze/AnalyzeReportController.php';
    }

    public function testTodayInheritedFromTheReportsIsWidenedToTheLast90Days(): void
    {
        $today = $this->day('2026-12-11');
        $window = AnalyzeReportController::paybackWindow(
            ['from' => $today, 'to' => $today + 86399, 'user_pref_time_predefined' => 'today'],
            false,
            self::ZONE,
            self::NOW
        );

        self::assertTrue($window['widened']);
        self::assertSame($this->day('2026-09-13'), $window['from']);
        self::assertSame($this->day('2026-12-12') - 1, $window['to']);
        self::assertSame('', $window['user_pref_time_predefined']);
        self::assertSame(90, (int) round(($window['to'] + 1 - $window['from']) / 86400));
    }

    public function testAMonthOrARangeChosenHereIsKept(): void
    {
        $last30 = ['from' => $this->day('2026-11-11'), 'to' => $this->day('2026-12-11') - 1, 'user_pref_time_predefined' => 'last30'];
        self::assertSame($last30 + ['widened' => false], AnalyzeReportController::paybackWindow($last30, false, self::ZONE, self::NOW));

        // 28 days across the March daylight-saving change are an hour short.
        $fourWeeks = ['from' => $this->day('2026-03-01'), 'to' => $this->day('2026-03-29') - 1, 'user_pref_time_predefined' => ''];
        self::assertFalse(AnalyzeReportController::paybackWindow($fourWeeks, false, self::ZONE, self::NOW)['widened']);

        $today = ['from' => $this->day('2026-12-11'), 'to' => $this->day('2026-12-12') - 1, 'user_pref_time_predefined' => ''];
        self::assertSame($today + ['widened' => false], AnalyzeReportController::paybackWindow($today, true, self::ZONE, self::NOW));
    }

    private function day(string $date): int
    {
        return (new \DateTimeImmutable($date, new \DateTimeZone(self::ZONE)))->getTimestamp();
    }
}
