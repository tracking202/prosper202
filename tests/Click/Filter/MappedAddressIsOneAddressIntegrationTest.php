<?php

declare(strict_types=1);

namespace Tests\Click\Filter;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\Filter\AddressRange;
use Prosper202\Click\Filter\ClickFilterTester;
use Prosper202\Click\Filter\ClickFilterVerdict;
use Prosper202\Database\Connection;
use Prosper202\Http\VisitorIp;
use Prosper202\Repository\Mysql\MysqlLocationRepository;

/**
 * An IPv4 visitor a dual-stack listener reports as `::ffff:a.b.c.d` is one
 * address with the same visitor reported as `a.b.c.d`
 * (documentation/invariants/click.md, CLICK-22): the click path and the
 * address test answer alike for it, and rows stored in the mapped form
 * before 1.9.81 are still matched: a sign-in through the readers, the
 * repeat check's memory through the 1.9.81 rung, which moves it.
 *
 * @group integration
 */
final class MappedAddressIsOneAddressIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const OWNER = 5831;
    private const OTHER = 5832;
    private const V4 = '198.51.100.93';
    private const MAPPED = '::ffff:198.51.100.93';
    /** An address with no IPv4 row before the rung makes one. */
    private const LONE_V4 = '198.51.100.94';

    /** @var array<string, mixed> */
    private array $server = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        if (!class_exists('FILTER', false)) {
            $src = (string) file_get_contents(dirname(__DIR__, 3) . '/202-config/connect2.php');
            $start = strpos($src, "\nclass FILTER\n");
            $end = strpos($src, "\nfunction rotateTrackerUrl(");
            self::assertIsInt($start, 'class FILTER not found in connect2.php');
            self::assertIsInt($end);
            eval(substr($src, $start, $end - $start));
        }
        self::cleanUp();
        self::user(self::OWNER);
        self::user(self::OTHER);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        $this->server = $_SERVER;
        foreach (['202_last_ips', '202_ipqs_scores', '202_click_filter_entries', '202_click_filter_settings', '202_users_pref'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::OWNER . ', ' . self::OTHER . ')');
        }
        self::q('UPDATE 202_users SET user_last_login_ip_id = 0 WHERE user_id IN (' . self::OWNER . ', ' . self::OTHER . ')');
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
    }

    private static function cleanUp(): void
    {
        $users = self::OWNER . ', ' . self::OTHER;
        foreach (['202_last_ips', '202_ipqs_scores', '202_click_filter_entries', '202_click_filter_settings', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
        self::q("DELETE FROM 202_ips WHERE ip_address = '" . self::LONE_V4 . "'");
    }

    private static function ipId(string $address): int
    {
        return (new MysqlLocationRepository(new Connection(self::$db)))->findOrCreateIp($address);
    }

    /** The click path's verdict for a click whose REMOTE_ADDR is $arrived, stored as the click path stores it. */
    private static function click(string $arrived): ClickFilterVerdict
    {
        $_SERVER = ['REMOTE_ADDR' => $arrived, 'REQUEST_METHOD' => 'GET'];
        $address = VisitorIp::fromServer($_SERVER);
        self::assertSame(self::V4, $address, 'the click path reads the visitor as its IPv4 address');

        return \FILTER::verdict(self::$db, self::ipId($address), self::OWNER);
    }

    /** @return iterable<string, array{string, string}> */
    public static function forms(): iterable
    {
        foreach (['IPv4' => self::V4, 'mapped' => self::MAPPED] as $storedName => $stored) {
            foreach (['IPv4' => self::V4, 'mapped' => self::MAPPED] as $arrivedName => $arrived) {
                yield "signed in as $storedName, clicked as $arrivedName" => [$stored, $arrived];
            }
        }
    }

    /** @dataProvider forms */
    public function testASignInStoredInEitherFormFiltersAClickInEitherAndTheTestSaysSo(string $stored, string $arrived): void
    {
        self::q('UPDATE 202_users SET user_last_login_ip_id = ' . self::ipId($stored) . ' WHERE user_id = ' . self::OWNER);

        $verdict = self::click($arrived);
        self::assertTrue($verdict->filtered);
        self::assertSame(ClickFilterVerdict::SIGN_IN_ADDRESS, $verdict->reason);

        $packed = AddressRange::packedForMatch($arrived);
        self::assertIsString($packed);
        $tested = (new ClickFilterTester(new Connection(self::$db)))->test(self::OWNER, $packed);
        self::assertSame(self::V4, $tested['ip']);
        self::assertTrue($tested['checks']['sign_in_address']['matches']);
        self::assertSame([true, 'sign_in_address'], [$tested['filtered'], $tested['reason']]);
    }

    public function testTheRungMovesTheRepeatMemoryAndScoresOfAMappedAddressToItsIpv4Row(): void
    {
        $mapped = self::ipId(self::MAPPED);
        $v4 = self::ipId(self::V4);
        $loneMapped = self::ipId('::ffff:' . self::LONE_V4);
        $now = time();
        self::q('INSERT INTO 202_last_ips (user_id, ip_id, time) VALUES (' . self::OWNER . ", $mapped, $now), (" . self::OTHER . ", $loneMapped, $now)");
        // OWNER has a score under each form: the IPv4 row's is kept. OTHER's moves.
        self::q('INSERT INTO 202_ipqs_scores (user_id, ip_id, fraud_score, scored_at) VALUES (' . self::OWNER . ", $mapped, 90, $now), ("
            . self::OWNER . ", $v4, 10, $now), (" . self::OTHER . ", $mapped, 55, $now)");
        self::assertSame([], self::rows("SELECT 1 FROM 202_ips WHERE ip_address = '" . self::LONE_V4 . "'"), 'no IPv4 row of the lone address before the rung');

        require_once dirname(__DIR__, 3) . '/202-config/functions-upgrade.php';
        $held = $GLOBALS['db'] ?? null;
        $GLOBALS['db'] = self::$db;
        try {
            self::assertTrue(_upgrade_unmapped_address_rows());
            $after = self::state();
            self::assertTrue(_upgrade_unmapped_address_rows(), 'a re-run');
            self::assertSame($after, self::state(), 'a re-run moves nothing');
        } finally {
            if ($held === null) {
                unset($GLOBALS['db']);
            } else {
                $GLOBALS['db'] = $held;
            }
        }

        $lone = self::rows("SELECT ip_id FROM 202_ips WHERE ip_address = '" . self::LONE_V4 . "'");
        self::assertCount(1, $lone, 'the lone address has an IPv4 row');
        $ownerScores = [[(string) self::OWNER, (string) $mapped, '90'], [(string) self::OWNER, (string) $v4, '10']];
        usort($ownerScores, static fn (array $a, array $b): int => (int) $a[1] <=> (int) $b[1]);
        self::assertSame([
            'last_ips' => [[(string) self::OWNER, (string) $v4], [(string) self::OTHER, $lone[0][0]]],
            'scores' => [...$ownerScores, [(string) self::OTHER, (string) $v4, '55']],
        ], $after);

        // The click after the upgrade, stored as IPv4, is the repeat the mapped row remembered.
        $verdict = self::click(self::MAPPED);
        self::assertTrue($verdict->filtered);
        self::assertSame(ClickFilterVerdict::REPEAT_VISIT, $verdict->reason);
    }

    /** @return array{last_ips: list<list<string>>, scores: list<list<string>>} */
    private static function state(): array
    {
        $users = self::OWNER . ', ' . self::OTHER;

        return [
            'last_ips' => self::rows("SELECT user_id, ip_id FROM 202_last_ips WHERE user_id IN ($users) ORDER BY user_id, ip_id"),
            'scores' => self::rows("SELECT user_id, ip_id, fraud_score FROM 202_ipqs_scores WHERE user_id IN ($users) ORDER BY user_id, ip_id"),
        ];
    }

    /** @return list<list<string>> */
    private static function rows(string $sql): array
    {
        $result = self::$db->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result);

        return array_map(static fn (array $row): array => array_map('strval', $row), $result->fetch_all(MYSQLI_NUM));
    }
}
