<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Admin\Chart;
use Prosper202\OrderAttribution\Report\Csv;
use Prosper202\OrderAttribution\Report\Query;
use Prosper202\OrderAttribution\Report\Range;

final class ReportTest extends TestCase
{
    public function testPresetsAreWholeDaysOnTheStoresCalendar(): void
    {
        $now = new DateTimeImmutable('2024-03-31 23:30:00', new DateTimeZone('Europe/Berlin'));
        $want = array(
            'today' => array('2024-03-31', '2024-03-31'), 'yesterday' => array('2024-03-30', '2024-03-30'),
            '7days' => array('2024-03-25', '2024-03-31'), '30days' => array('2024-03-02', '2024-03-31'),
            'month' => array('2024-03-01', '2024-03-31'), 'last_month' => array('2024-02-01', '2024-02-29'), 'year' => array('2024-01-01', '2024-03-31'),
        );
        foreach ($want as $preset => $days) {
            $range = Range::preset($preset, $now);
            $this->assertSame($days, array($range->from, $range->to), $preset);
        }
        $this->assertSame(90, Range::preset('90days', $now)->days());
    }

    public function testBoundsFollowTheClockChange(): void
    {
        $zone = new DateTimeZone('Europe/Berlin');
        $this->assertSame(array('2024-03-30 23:00:00', '2024-03-31 22:00:00'), Range::bounds('2024-03-31', '2024-03-31', $zone), 'the day that has 23 hours');
        $this->assertSame(array('2024-10-26 22:00:00', '2024-10-27 23:00:00'), Range::bounds('2024-10-27', '2024-10-27', $zone), 'the day that has 25 hours');
        // In Santiago this day begins at 01:00: its midnight does not exist.
        $this->assertSame('2024-09-08 04:00:00', Range::bounds('2024-09-08', '2024-09-08', new DateTimeZone('America/Santiago'))[0]);
    }

    /** @dataProvider wrongDays */
    public function testDaysThatMakeNoSpanAreRefused(string $from, string $to): void
    {
        $this->assertNull(Range::custom($from, $to));
    }

    public static function wrongDays(): array
    {
        return array(array('2024-02-30', '2024-03-01'), array('2024-03-02', '2024-03-01'), array('', '2024-03-01'), array('2024-3-1', '2024-03-02'), array('2010-01-01', '2024-03-01'), array("2024-03-01' OR 1=1", '2024-03-02'));
    }

    public function testEveryDayOfASpanHasABar(): void
    {
        foreach (array(array('2024-01-31', '2024-03-02', 'day'), array('2023-12-20', '2024-04-30', 'week'), array('2022-02-10', '2024-04-30', 'month')) as $one) {
            $range = Range::custom($one[0], $one[1]);
            $this->assertSame($one[2], $range->barSize());
            $bars = $range->bars(0);
            $this->assertCount($range->days(), $bars);
            $this->assertSame(array($one[0], $one[1]), array(array_keys($bars)[0], array_keys($bars)[count($bars) - 1]));
            foreach ($bars as $day => $bar) {
                $this->assertLessThanOrEqual($day, $bar);
            }
        }
    }

    public function testAMomentTellsDaysApartInEveryZone(): void
    {
        foreach (array('UTC' => 13, 'America/New_York' => 13, 'Asia/Kolkata' => 15, 'Asia/Kathmandu' => 16) as $zone => $length) {
            $this->assertSame($length, Query::momentLength(new DateTimeZone($zone), '2024-01-01 00:00:00', '2024-12-31 00:00:00'), $zone);
        }
    }

    public function testACellCannotRunAsAFormula(): void
    {
        foreach (array('=1+1', '+1+1', '-1+1', '@SUM(A1)', "\t=1", "\r=1", '|cmd', '%0A=1') as $bad) {
            $this->assertSame("'", Csv::harmless($bad)[0], json_encode($bad));
        }
        foreach (array('-12.50', '+3', '0', 'Spring sale', '20987654321') as $fine) {
            $this->assertSame($fine, Csv::harmless($fine));
        }
    }

    public function testWhatIsWrittenReadsBackTheSame(): void
    {
        $cells = array('Blue "mug", video', "two\nlines", '', '12.50', 'ünïcode', ' spaced ');
        $read = iterator_to_array(Csv::parse(Csv::line($cells) . Csv::line(array('a', 'b')), ','));
        $this->assertSame(array(1 => $cells, 3 => array('a', 'b')), $read, 'the second row begins on the third line');
    }

    public function testTheAxisHasAFewRoundLines(): void
    {
        foreach (array(1, 3, 7, 10, 99, 100, 101, 12345, 999999, 52000000) as $top) {
            $step = Chart::step($top);
            $lines = ceil($top / $step);
            $this->assertLessThanOrEqual(5, $lines, (string) $top);
            $this->assertTrue($top < 3 || $lines >= 2, (string) $top);
            $this->assertMatchesRegularExpression('/^(1|2|25|5)0*$/', (string) $step);
        }
    }
}
