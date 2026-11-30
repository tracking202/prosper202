<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\AccountZone;
use Prosper202\Report\LocalDay;
use Prosper202\Report\LocalTime;
use Tests\Support\Property;

/**
 * A name AccountZone calls a zone is one every reader can use: PHP opens
 * it, LocalTime lists its offsets and LocalDay finds its days
 * (documentation/invariants/time.md, TIME-12).
 *
 * A PHP built on the system's zone files (Debian's and Ubuntu's) lists
 * every file in the zone directory, `leapseconds` and `tzdata.zi` among
 * them, and `new DateTimeZone()` throws for those: stored as an account's
 * zone, either failed every report the account opened.
 */
final class AccountZoneOpensTest extends TestCase
{
    public function testEveryListedNameIsAZoneExactlyWhenPhpOpensIt(): void
    {
        $zones = 0;
        $checked = Property::exhaust(
            'isZone() is true for a listed name exactly when PHP opens it',
            \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),
            static function (string $name) use (&$zones): void {
                try {
                    new \DateTimeZone($name);
                    $opens = true;
                } catch (\Exception) {
                    $opens = false;
                }
                self::assertSame($opens, AccountZone::isZone($name), $name);
                self::assertSame($opens ? $name : 'UTC', AccountZone::normalize($name), $name);
                if ($opens) {
                    $zones++;
                    self::assertNotSame([], LocalTime::offsets($name, 1_796_000_000));
                    self::assertLessThan(LocalDay::end(2026, 11, 29, $name), LocalDay::start(2026, 11, 29, $name));
                }
            }
        );
        self::assertGreaterThan(400, $checked);
        self::assertGreaterThan(400, $zones);
    }

    public function testANameThatIsNotListedIsNotAZone(): void
    {
        foreach (['leapseconds.bak', 'america/new_york', '+05:30', 'Z', '', ' UTC', "UTC\n", 'UTC ', '../UTC', 'Mars/Olympus'] as $name) {
            self::assertFalse(AccountZone::isZone($name), var_export($name, true));
        }
    }
}
