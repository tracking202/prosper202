<?php

declare(strict_types=1);

namespace Tests\Report\ClientReport;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ClientReport\ClientReportFormat;

final class ClientReportFormatTest extends TestCase
{
    public function testMoneyKeepsCentsUnderAHundredAndDropsThemOnRoundOrLargeSums(): void
    {
        $usd = new ClientReportFormat('USD');
        self::assertSame('$12.50', $usd->money(12.5));
        self::assertSame('$200', $usd->money(200.0));
        self::assertSame('$150.25', $usd->money(150.25));
        self::assertSame('$1,235', $usd->money(1234.56));
        self::assertSame('-$3.00', $usd->money(-3.0));
        self::assertSame('$0.00', $usd->money(-1e-13), 'a rounded zero has no sign');
        self::assertSame('–', $usd->money(null));
        self::assertSame('–', $usd->money(INF));
        self::assertSame('€9.99', (new ClientReportFormat('EUR'))->money(9.99));
        self::assertSame('CHF 9.99', (new ClientReportFormat('CHF'))->money(9.99), 'a currency with no symbol is named');
    }

    public function testAnAmountUnderADollarKeepsThreeSignificantFigures(): void
    {
        $usd = new ClientReportFormat('USD');
        self::assertSame(['$0.003', '$0.0025', '$0.045', '$0.05', '$0.45', '$0.333', '$0.50', '$0.00125'], array_map(
            static fn (float $x): string => $usd->money($x),
            [0.003, 0.0025, 0.045, 0.05, 0.45, 1 / 3, 0.5, 0.00125]
        ));
        self::assertSame('-$0.001', $usd->money(-0.001));
        self::assertSame(['0.004%', '0.345%', '0.1%'], [ClientReportFormat::percent(0.00004), ClientReportFormat::percent(0.00345), ClientReportFormat::percent(0.001)]);
        self::assertSame(['0.50x', '0.103x'], [ClientReportFormat::times(0.5), ClientReportFormat::times(0.103)]);
    }

    public function testTwoDifferentFiguresSaidSideBySideNeverReadTheSame(): void
    {
        $usd = new ClientReportFormat('USD');
        self::assertSame(['$0.003', '$0.0025'], $usd->moneyPair(0.003, 0.0025));
        self::assertSame(['$0.045', '$0.05'], $usd->moneyPair(0.045, 0.05));
        self::assertSame(['$5.00', '$5.00'], $usd->moneyPair(5.0, 5.0), 'equal figures gain no digits');
        self::assertSame(['$12.50', '–'], $usd->moneyPair(12.5, null));
        self::assertSame(['0.1%', '0.103%'], ClientReportFormat::percentPair(0.001, 0.00103));
        self::assertSame(['1.001x', '1.004x'], ClientReportFormat::timesPair(1.001, 1.004));
        mt_srand(608);
        for ($i = 0; $i < 5000; $i++) {
            // A figure from 0.0000001 up, against one 0.1% to 3% away.
            $a = mt_rand(1, 10 ** 7) / 10 ** mt_rand(2, 7);
            $b = $a * (1 + (mt_rand(0, 1) * 2 - 1) * mt_rand(10, 300) / 10000);
            [$x, $y] = $usd->moneyPair($a, $b);
            self::assertNotSame($x, $y, "$a against $b");
            [$x, $y] = ClientReportFormat::percentPair($a / 1000, $b / 1000);
            self::assertNotSame($x, $y, "$a% against $b%");
            [$x, $y] = ClientReportFormat::timesPair($a, $b);
            self::assertNotSame($x, $y, "{$a}x against {$b}x");
        }
    }

    public function testRatesAndChangesAreWrittenAsPeopleSayThem(): void
    {
        self::assertSame('3.45%', ClientReportFormat::percent(0.0345));
        self::assertSame('25%', ClientReportFormat::percent(0.25));
        self::assertSame('12.5%', ClientReportFormat::percent(0.125));
        self::assertSame('2.50x', ClientReportFormat::times(2.5));
        self::assertSame('12.3x', ClientReportFormat::times(12.34));
        self::assertSame('1,235', ClientReportFormat::count(1234.6));
        self::assertSame('up 12%', ClientReportFormat::change(0.12));
        self::assertSame('down 4.5%', ClientReportFormat::change(-0.045));
        self::assertSame('flat', ClientReportFormat::change(0.001));
        self::assertSame('new', ClientReportFormat::change(null, true));
        self::assertSame('', ClientReportFormat::change(null));
        self::assertSame('an 8%', ClientReportFormat::aPercent(8));
        self::assertSame('an 80%', ClientReportFormat::aPercent(80));
        self::assertSame('an 11%', ClientReportFormat::aPercent(11));
        self::assertSame('a 5%', ClientReportFormat::aPercent(5));
    }

    public function testWindowsAreNamedByTheirShape(): void
    {
        self::assertSame('November 2026', ClientReportFormat::range('2026-11-01', '2026-11-30'));
        self::assertSame('February 2028', ClientReportFormat::range('2028-02-01', '2028-02-29'));
        self::assertSame('Feb 1 to 28, 2028', ClientReportFormat::range('2028-02-01', '2028-02-28'), 'not the whole of a leap February');
        self::assertSame('2026', ClientReportFormat::range('2026-01-01', '2026-12-31'));
        self::assertSame('Nov 3 to 9, 2026', ClientReportFormat::range('2026-11-03', '2026-11-09'));
        self::assertSame('Oct 28 to Nov 3, 2026', ClientReportFormat::range('2026-10-28', '2026-11-03'));
        self::assertSame('Dec 29, 2026 to Jan 4, 2027', ClientReportFormat::range('2026-12-29', '2027-01-04'));
        self::assertSame('Nov 3, 2026', ClientReportFormat::range('2026-11-03', '2026-11-03'));
        self::assertSame('Oct 30 to Nov 2', ClientReportFormat::span('2026-10-30', '2026-11-02'));
        self::assertSame('Nov 3 to 5', ClientReportFormat::span('2026-11-03', '2026-11-05'));
        self::assertSame(30, ClientReportFormat::days('2026-11-01', '2026-11-30'));
        self::assertSame(1, ClientReportFormat::days('2026-03-08', '2026-03-08'));
    }

    public function testADateThatIsNotOneIsRefusedNotRolledOver(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ClientReportFormat::range('2026-02-30', '2026-03-01');
    }
}
