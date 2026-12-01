<?php

declare(strict_types=1);

namespace Tests\Ltv;

use Api\V3\Controllers\LtvController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\CalendarDate;
use Prosper202\Ltv\LtvInputException;
use Prosper202\Ltv\MysqlCustomerFieldRepository;

/**
 * A date custom field is a calendar date: the value written, the value a
 * filter compares with, and the date shown back are the same whatever PHP's
 * zone is (documentation/invariants/time.md, TIME-23). The API never sets
 * PHP's zone, so it was the server's php.ini: 2026-10-07 was stored as
 * 1791356400 under Los Angeles and 1791331200 under UTC.
 */
final class CalendarDateTest extends TestCase
{
    private const ZONES = ['America/Los_Angeles', 'Pacific/Auckland', 'Asia/Kolkata', 'UTC'];

    /** @return array{0: ?string, 1: ?float, 2: ?int} */
    private static function written(mixed $value): array
    {
        $repo = (new \ReflectionClass(MysqlCustomerFieldRepository::class))->newInstanceWithoutConstructor();
        $coerce = new \ReflectionMethod(MysqlCustomerFieldRepository::class, 'coerce');

        return $coerce->invoke($repo, 'date', 'renews', null, $value);
    }

    private static function filtered(mixed $value): float
    {
        $controller = (new \ReflectionClass(LtvController::class))->newInstanceWithoutConstructor();
        $coerce = new \ReflectionMethod(LtvController::class, 'coerceFilterValue');

        return $coerce->invoke($controller, 'date', 'cf.renews.min', $value);
    }

    public function testADateIsItsUtcMidnightUnderEveryPhpZone(): void
    {
        $before = date_default_timezone_get();
        try {
            foreach (self::ZONES as $zone) {
                date_default_timezone_set($zone);
                foreach (['2026-10-07', ' 2026-10-07 ', 'Oct 7 2026', '2026-10-07T23:30:00-05:00', '1791331200', 1791331200] as $sent) {
                    $shown = var_export($sent, true);
                    self::assertSame([null, null, 1791331200], self::written($sent), "php.ini $zone, written $shown");
                    self::assertSame(1791331200.0, self::filtered($sent), "php.ini $zone, filter $shown");
                }
                self::assertSame('2026-10-07', CalendarDate::text(1791331200), "php.ini $zone, shown");
                self::assertSame('1970-01-01', CalendarDate::text(0));
            }
        } finally {
            date_default_timezone_set($before);
        }
    }

    public function testWhatNamesNoDateIsRefusedNamingTheField(): void
    {
        foreach (['2026-02-30', 'abc', '', '-1', '1.5', '1791331201', 1791331201, -86400, true, 1.0] as $sent) {
            $shown = var_export($sent, true);
            self::assertNull(CalendarDate::fromInput($sent), $shown);
            try {
                self::written($sent);
                self::fail("written $shown");
            } catch (LtvInputException $e) {
                self::assertSame('custom_fields.renews', $e->field);
                self::assertStringContainsString('YYYY-MM-DD', $e->getMessage());
            }
            try {
                self::filtered($sent);
                self::fail("filter $shown");
            } catch (ValidationException $e) {
                self::assertSame(['cf.renews.min'], array_keys($e->getFieldErrors()));
            }
        }
    }
}
