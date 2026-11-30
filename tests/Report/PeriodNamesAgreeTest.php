<?php

declare(strict_types=1);

namespace Tests\Report;

use Api\V3\Support\TimeBound;
use PHPUnit\Framework\TestCase;
use Prosper202\User\PreferenceRules;
use Tests\Support\Property;
use Tests\Support\ZoneDatabase;
use Tracking202\Report\ReportFilterInput;
use Tracking202\Report\ReportWindow;

/**
 * One name is one window wherever it is read (documentation/invariants/
 * time.md, TIME-09 and TIME-10): the Go CLI offers exactly the periods the
 * API computes and sends the name for the server to compute, the pages'
 * four lists of range names are one list, and the attribution dashboard's
 * own window function starts each range where the API does.
 */
final class PeriodNamesAgreeTest extends TestCase
{
    private static function goList(string $file, string $pattern): array
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/go-cli/cmd/' . $file);
        self::assertIsString($source);
        self::assertSame(1, preg_match($pattern, $source, $m), "$file no longer declares the list as this test reads it");
        self::assertSame(1, preg_match('/^(?:"[a-z0-9]+"(?:, )?)+$/D', $m[1]), $m[1]);

        return explode('", "', trim($m[1], '"'));
    }

    public function testTheCliOffersThePeriodsTheApiComputes(): void
    {
        self::assertSame(
            TimeBound::PERIODS,
            self::goList('analytics.go', '/^var reportPeriods = \[\]string\{([^}]*)\}$/m')
        );
        self::assertSame(
            PreferenceRules::REPORT_RANGES,
            self::goList('user_prefs.go', '/name: "user_pref_time_predefined", desc: "[^"]*", values: \[\]string\{([^}]*)\}/')
        );
    }

    public function testThePagesListsOfRangeNamesAreOneList(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/functions-ui-partials.php';
        self::assertSame(ReportWindow::PRESETS, PreferenceRules::REPORT_RANGES);
        self::assertSame(ReportWindow::PRESETS, ReportFilterInput::RANGES);
        self::assertSame(ReportWindow::PRESETS, array_keys(p202_report_ranges()));
        self::assertSame([], array_values(array_diff(ReportWindow::PRESETS, TimeBound::PERIODS)), 'every range a page offers is a period of the API');
    }

    /** The attribution dashboard computes its own windows, in PHP's zone, which the page sets to the account's. */
    public function testTheAttributionDashboardsRangesStartWhereTheApisDo(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/functions-attribution-ui.php';
        $default = date_default_timezone_get();
        try {
            $checked = Property::exhaust(
                'p202_attr_window() starts a range at TimeBound::period() and ends it on a day\'s last second',
                (static function (): \Generator {
                    foreach (ZoneDatabase::zones() as $name) {
                        yield [$name, ZoneDatabase::NOW];
                        foreach (ZoneDatabase::changes(new \DateTimeZone($name), 1_577_836_800) as $ts) {
                            yield [$name, $ts - 1];
                            yield [$name, $ts + 18_000];
                            yield [$name, $ts + 93_600];
                        }
                    }
                })(),
                static function (array $case): void {
                    [$name, $now] = $case;
                    date_default_timezone_set($name);
                    foreach (array_keys(p202_attr_ranges()) as $range) {
                        $window = p202_attr_window($range, '', '', $now);
                        [$from, $to] = TimeBound::period($range, static fn (): string => $name, $now);
                        self::assertNull($window['error']);
                        self::assertSame($from, $window['from'], "$range starts");
                        // Ends with a day: the second after is a day's first.
                        self::assertSame($window['to'] + 1, \Prosper202\Report\LocalDay::startOf($window['to'] + 1, $name), "$range ends");
                        self::assertGreaterThanOrEqual(in_array($range, ['yesterday', 'lastmonth'], true) ? $to : $now, $window['to'], "$range holds what the API's does");
                    }
                    $today = date('Y-m-d', $now);
                    $custom = p202_attr_window('custom', $today, $today, $now);
                    self::assertSame(TimeBound::parse(['time_from' => $today], 'time_from', static fn (): string => $name), $custom['from']);
                    self::assertSame(TimeBound::parse(['time_to' => $today], 'time_to', static fn (): string => $name), $custom['to']);
                }
            );
            self::assertGreaterThan(5_000, $checked);
        } finally {
            date_default_timezone_set($default);
        }
    }
}
