<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\CalendarDate;

/**
 * The 1.9.80 -> 1.9.81 rung stores each date custom field value as the date
 * the customer page showed it as (date() in the account's zone) at that
 * date's midnight in UTC (documentation/invariants/time.md, TIME-23). A
 * value already a UTC midnight is left as it is; a value whose date is
 * before 1970 in UTC is reported and kept; a second run changes nothing.
 *
 * @group integration
 */
final class CustomFieldDatesUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const NY = 990923;
    private const KOLKATA = 990924;
    private const UTC = 990925;

    /** @var list<string>|null */
    private static ?array $versions = null;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $found = self::$db->query('SELECT version FROM 202_version');
        self::$versions = array_column($found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [], 'version');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::clear();
        self::q('DELETE FROM 202_version');
        foreach (self::$versions ?? [] as $version) {
            self::row('202_version', ['version' => $version]);
        }
        self::$db->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::clear();
    }

    private static function clear(): void
    {
        $users = implode(', ', [self::NY, self::KOLKATA, self::UTC]);
        self::q("DELETE FROM 202_customer_field_values WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_customer_fields WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_users WHERE user_id IN ($users)");
    }

    /** @return array<int, string|null> value_id => value_date */
    private static function values(): array
    {
        $users = implode(', ', [self::NY, self::KOLKATA, self::UTC]);
        $out = [];
        foreach (self::$db->query("SELECT customer_id, value_date FROM 202_customer_field_values WHERE user_id IN ($users) ORDER BY customer_id")->fetch_all(MYSQLI_NUM) as [$c, $v]) {
            $out[(int) $c] = $v === null ? null : (string) $v;
        }

        return $out;
    }

    /** @return array{string, string} what the runner printed, and what was logged */
    private static function upgrade(): array
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', '-d', 'date.timezone=Pacific/Auckland', __DIR__ . '/fixtures/ladder-runner.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv()
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");

        return [trim($out), $err];
    }

    public function testEachValueBecomesTheDateThePageShowedAtItsUtcMidnight(): void
    {
        $zones = [self::NY => 'America/New_York', self::KOLKATA => 'Asia/Kolkata', self::UTC => 'UTC'];
        foreach ($zones as $user => $zone) {
            self::user($user, $zone);
            self::q("INSERT INTO 202_customer_fields SET user_id = $user, field_key = 'renews', label = 'Renews',"
                . " field_type = 'date', created_at = 1, updated_at = 1");
        }
        $field = static fn (int $user): int => (int) self::$db->query("SELECT field_id FROM 202_customer_fields WHERE user_id = $user")->fetch_row()[0];
        $at = static fn (string $local, string $zone): int => (new \DateTimeImmutable($local, new \DateTimeZone($zone)))->getTimestamp();
        // customer_id => [account, stored value]
        $rows = [
            1 => [self::NY, $at('2026-10-07 00:00:00', 'America/New_York')],   // the page parsed it in New York
            2 => [self::NY, $at('2026-10-07 00:00:00', 'Pacific/Auckland')], // the API, php.ini Auckland: New York saw 10-06
            3 => [self::KOLKATA, 1791400000],                                   // a time of day sent as a number
            4 => [self::NY, 1791331200],                                        // already a UTC midnight: left alone
            5 => [self::UTC, 1791331200],                                       // an account in UTC: unchanged
            6 => [self::UTC, 1791345600],                                       // a UTC account's time of day: its date
            7 => [self::NY, 3600],                                              // 1969-12-31 in New York: reported, kept
            8 => [self::NY, null],
        ];
        $shown = [];
        foreach ($rows as $customer => [$user, $value]) {
            self::q("INSERT INTO 202_customer_field_values SET user_id = $user, customer_id = 99092$customer, field_id = "
                . $field($user) . ', value_date = ' . ($value === null ? 'NULL' : $value));
            $shown[99092 * 10 + $customer] = $value === null ? null
                : (new \DateTimeImmutable('@' . $value))->setTimezone(new \DateTimeZone($zones[$user]))->format('Y-m-d');
        }
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => '1.9.80']);

        [$out, $err] = self::upgrade();

        self::assertSame('RETURNED true', $out, $err);
        self::assertSame('1.9.81', (string) self::$db->query('SELECT version FROM 202_version')->fetch_row()[0]);
        self::assertStringContainsString('202_customer_field_values', $err, 'the value before 1970 is reported');
        $after = self::values();
        $expected = [];
        foreach ($rows as $customer => [, $value]) {
            $id = 99092 * 10 + $customer;
            $expected[$id] = match ($customer) {
                4, 5 => (string) $value,
                7 => '3600',
                8 => null,
                default => (string) CalendarDate::ofDay((string) $shown[$id]),
            };
        }
        self::assertSame($expected, $after);
        foreach ([1, 2, 3, 6] as $customer) {
            $id = 99092 * 10 + $customer;
            self::assertSame($shown[$id], CalendarDate::text((int) $after[$id]), "customer $customer shows the date it showed");
        }
        self::assertSame(['2026-10-07', '2026-10-06', '2026-10-08'], [$shown[990921], $shown[990922], $shown[990923]]);

        // Again: nothing moves.
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => '1.9.80']);
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertSame($expected, self::values());
    }
}
