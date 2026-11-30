<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\MysqlSubscriptionRepository;
use Tests\Support\Property;

/**
 * The two pure rules a subscription's numbers come from, on every member of
 * a finite domain:
 *
 *  - normalizeMrr(): one billing period has one MRR however it is written
 *    (7 days and 1 week, 12 months and 1 year), a month's amount is its own
 *    MRR, and MRR never falls as the amount rises;
 *  - advancePeriod(): the next period boundary is after the one it advances,
 *    for every interval and count, at every six hours of four years (month
 *    ends and a leap day among them) and whichever zone PHP runs in, so
 *    upsert()'s default period can never end before it starts.
 */
final class SubscriptionPeriodsAndMrrTest extends TestCase
{
    /** Amounts in hundred-thousandths, the column's unit. */
    private const AMOUNTS = [0, 1, 7, 99, 100, 999, 1000, 4999, 12345, 100000, 999999, 1000000, 4750000, 123456789];

    public function testOnePeriodHasOneMrrHoweverItIsWritten(): void
    {
        $domain = [];
        foreach (self::AMOUNTS as $units) {
            foreach ([1, 2, 3, 4, 13, 52] as $count) {
                $domain[] = [$units / 100000, $count];
            }
        }
        $checked = Property::exhaust(
            'n weeks are 7n days and n years are 12n months',
            $domain,
            static function (array $case): void {
                [$amount, $count] = $case;
                self::assertSame(
                    MysqlSubscriptionRepository::normalizeMrr($amount, 'week', $count),
                    MysqlSubscriptionRepository::normalizeMrr($amount, 'day', 7 * $count)
                );
                self::assertSame(
                    MysqlSubscriptionRepository::normalizeMrr($amount, 'year', $count),
                    MysqlSubscriptionRepository::normalizeMrr($amount, 'month', 12 * $count)
                );
                self::assertSame(round($amount, 5), MysqlSubscriptionRepository::normalizeMrr($amount, 'month', 1));
                self::assertGreaterThanOrEqual(0.0, MysqlSubscriptionRepository::normalizeMrr($amount, 'day', $count));
            }
        );
        self::assertSame(count(self::AMOUNTS) * 6, $checked);
        // The average month is 30.4375 days: 1.00 a day is that much a month.
        self::assertSame(30.4375, MysqlSubscriptionRepository::normalizeMrr(1.0, 'day', 1));
        self::assertSame(43.48214, MysqlSubscriptionRepository::normalizeMrr(10.0, 'week', 1));
    }

    public function testMrrNeverFallsAsTheAmountRises(): void
    {
        foreach (['day', 'week', 'month', 'year'] as $interval) {
            foreach ([1, 3, 12] as $count) {
                $last = -1.0;
                foreach (self::AMOUNTS as $units) {
                    $mrr = MysqlSubscriptionRepository::normalizeMrr($units / 100000, $interval, $count);
                    self::assertGreaterThanOrEqual($last, $mrr, "$interval x $count at $units");
                    $last = $mrr;
                }
            }
        }
    }

    public function testTheNextPeriodBoundaryIsAfterTheOneItAdvances(): void
    {
        $zone = date_default_timezone_get();
        try {
            $checked = 0;
            foreach (['UTC', 'America/New_York', 'Asia/Kolkata', 'Australia/Lord_Howe', 'Pacific/Apia'] as $name) {
                date_default_timezone_set($name);
                $checked += Property::exhaust(
                    'advancePeriod() answers a later time, in ' . $name,
                    (static function (): \Generator {
                        // 2023-01-01 to 2027-01-01, every six hours: 2024-02-29 and every month end.
                        for ($from = 1672531200; $from <= 1798761600; $from += 21600) {
                            yield $from;
                        }
                    })(),
                    static function (int $from): void {
                        foreach (['day', 'week', 'month', 'year'] as $interval) {
                            foreach ([1, 3, 12] as $count) {
                                $next = MysqlSubscriptionRepository::advancePeriod($from, $interval, $count);
                                self::assertGreaterThan($from, $next, "$interval x $count");
                                // No more than the longest such span, and a day's slack for a clock change.
                                $longest = ['day' => 86400, 'week' => 604800, 'month' => 31 * 86400, 'year' => 366 * 86400];
                                self::assertLessThanOrEqual($from + $count * $longest[$interval] + 86400, $next);
                            }
                        }
                    }
                );
            }
        } finally {
            date_default_timezone_set($zone);
        }
        self::assertSame(5 * 5845, $checked);
    }
}
