<?php

declare(strict_types=1);

namespace Tests\Cron;

use PHPUnit\Framework\TestCase;
use Prosper202\Cron\CronRun;
use Tests\Support\Property;
use Tests\Support\ZoneDatabase;

/**
 * The hourly and minute tiers run once per key, so two runs an hour (a
 * minute) apart must never share one, whatever PHP's zone does in between
 * (documentation/invariants/time.md, TIME-13). The keys were read back off
 * the wall clock with mktime(), which gives both passes through a repeated
 * hour the same keys: where PHP's zone has daylight saving, neither tier ran
 * for the hour after the clocks went back.
 */
final class CronTierKeysTest extends TestCase
{
    private string $zone;

    protected function setUp(): void
    {
        $this->zone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
    }

    /** @return \Generator<array{0: string, 1: int}> zone, instant */
    private static function instants(): \Generator
    {
        foreach (ZoneDatabase::zones() as $name) {
            yield [$name, ZoneDatabase::NOW];
            foreach (ZoneDatabase::changes(new \DateTimeZone($name)) as $ts) {
                foreach ([-7200, -3600, -61, -1, 0, 1, 59, 1800, 3599, 3600] as $d) {
                    if ($ts + $d > 86400) {
                        yield [$name, $ts + $d];
                    }
                }
            }
        }
    }

    public function testRunsAnHourOrAMinuteApartNeverShareAKey(): void
    {
        $checked = Property::exhaust(
            'a tier key belongs to one hour (one minute) of real time',
            self::instants(),
            static function (array $case): void {
                [$name, $t] = $case;
                date_default_timezone_set($name);
                $hour = CronRun::hourKey($t);
                self::assertLessThanOrEqual($t, $hour);
                self::assertGreaterThan($t - 3600, $hour);
                self::assertGreaterThan($hour, CronRun::hourKey($t + 3600), 'the next hour has its own key');
                self::assertGreaterThanOrEqual($hour, CronRun::hourKey($t + 1), 'keys never go back');
                $minute = CronRun::minuteKey($t);
                self::assertLessThanOrEqual($t + 1, $minute);
                self::assertGreaterThan($t - 60, $minute);
                self::assertGreaterThan($minute, CronRun::minuteKey($t + 60), 'the next minute has its own key');
                self::assertGreaterThan($minute, CronRun::minuteKey($t + 3600), 'the same minute an hour on has its own key');
            }
        );
        self::assertGreaterThan(200_000, $checked);
    }

    /** Off a repeated hour the keys are the ones the tiers always wrote, so no run is repeated on upgrade. */
    public function testTheKeysAreTheWallClocksWhereItDoesNotRepeat(): void
    {
        Property::exhaust(
            'the keys are the hour and minute mktime() names',
            ZoneDatabase::zones(),
            static function (string $name): void {
                date_default_timezone_set($name);
                for ($t = ZoneDatabase::NOW - 86400; $t < ZoneDatabase::NOW; $t += 977) {
                    $parts = array_map(intval(...), explode(' ', date('G i n j Y', $t)));
                    self::assertSame(mktime($parts[0], 0, 0, $parts[2], $parts[3], $parts[4]), CronRun::hourKey($t), "$name at $t");
                    self::assertSame(mktime($parts[0], $parts[1], 1, $parts[2], $parts[3], $parts[4]), CronRun::minuteKey($t), "$name at $t");
                }
            }
        );
    }

    public function testTheHourNewYorkRepeats(): void
    {
        date_default_timezone_set('America/New_York');
        $second = (new \DateTimeImmutable('2026-11-01 01:30:00 EST'))->getTimestamp();
        $first = $second - 3600;
        self::assertSame(date('Y-m-d H:i', $first), date('Y-m-d H:i', $second), 'the wall clock reads the same');
        self::assertSame($second - 1800, CronRun::hourKey($second));
        self::assertSame($first - 1800, CronRun::hourKey($first));
        self::assertSame($second + 1, CronRun::minuteKey($second));
        self::assertSame($first + 1, CronRun::minuteKey($first));
    }
}
