<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ClicksController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;

/**
 * GET /clicks reads a page near the top of the list from the time of its last
 * click on. Paging still answers every click once, newest first, when many
 * share a second, and a page is whole when clicks go while it is read.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST and the
 * rest); it installs the schema there and writes user 5902's clicks
 * 971001-971040.
 *
 * @group integration
 */
final class ClickListPagingIntegrationTest extends TestCase
{
    private const USER = 5902;
    private const FIRST = 971001;
    private const CLICKS = 40;
    private const PER_SECOND = 10;

    /** @var (\mysqli&object{sql: list<string>, afterTime: ?\Closure})|null */
    private static ?\mysqli $db = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($db, $sql = null) { return $sql === null ? null : $db->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @new class (
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            ) extends \mysqli {
                /** @var list<string> */
                public array $sql = [];
                /** Run once, between the read of the page's last time and the page's. */
                public ?\Closure $afterTime = null;

                public function prepare(string $query): \mysqli_stmt|false
                {
                    if ($this->afterTime !== null && str_contains($query, 'c.click_time >= ?')) {
                        $run = $this->afterTime;
                        $this->afterTime = null;
                        $run();
                    }
                    $this->sql[] = $query;

                    return parent::prepare($query);
                }
            };
        } catch (\Throwable) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->query('DELETE FROM 202_clicks WHERE user_id = ' . self::USER);
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::assertTrue(self::$db->query('DELETE FROM 202_clicks WHERE user_id = ' . self::USER));
        $start = time() - 3600;
        $rows = [];
        // Written in an order that is neither the list's nor its reverse.
        for ($i = 0; $i < self::CLICKS; $i++) {
            $n = ($i * 7) % self::CLICKS;
            $time = $start + intdiv($n, self::PER_SECOND);
            $rows[] = '(' . (self::FIRST + $n) . ', ' . self::USER . ", 0, 0, $time)";
        }
        self::assertTrue(self::$db->query(
            'INSERT INTO 202_clicks (click_id, user_id, ppc_account_id, click_cpc, click_time) VALUES '
            . implode(', ', $rows)
        ), self::$db->error);
        self::$db->sql = [];
    }

    /** @return list<int> */
    private static function page(int $limit, int $offset): array
    {
        $answer = (new ClicksController(self::$db, self::USER))
            ->list(['limit' => (string) $limit, 'offset' => (string) $offset]);

        return array_map('intval', array_column($answer['data'], 'click_id'));
    }

    /** @return list<int> the click ids, newest first */
    private static function newestFirst(): array
    {
        return range(self::FIRST + self::CLICKS - 1, self::FIRST, -1);
    }

    /** @dataProvider pageSizes */
    public function testPagesTogetherAreEveryClickOnceNewestFirst(int $limit): void
    {
        $seen = [];
        for ($offset = 0; $offset < self::CLICKS; $offset += $limit) {
            $seen = [...$seen, ...self::page($limit, $offset)];
        }

        self::assertSame(self::newestFirst(), $seen);
        self::assertSame([], self::page($limit, self::CLICKS));
    }

    /** @return array<string, array{int}> */
    public static function pageSizes(): array
    {
        return [
            'inside a second' => [3],
            'a whole second' => [self::PER_SECOND],
            'across seconds' => [13],
            'every click' => [self::CLICKS],
        ];
    }

    public function testAPageNearTheTopReadsOnlyTheClicksSinceItsLast(): void
    {
        self::page(5, 0);
        self::assertStringContainsString('c.click_time >= ?', (string) end(self::$db->sql));

        // The first click of the second newest second: the count, the time and
        // one read of the page, which a time one click too new makes two.
        self::$db->sql = [];
        self::page(1, self::PER_SECOND);
        self::assertCount(3, self::$db->sql);

        self::page(5, 30);
        self::assertStringNotContainsString('c.click_time >= ?', (string) end(self::$db->sql));
    }

    public function testAPageIsWholeWhenClicksGoWhileItIsRead(): void
    {
        $gone = array_slice(self::newestFirst(), 0, self::PER_SECOND);
        self::$db->afterTime = static function () use ($gone): void {
            $ids = implode(',', $gone);
            self::assertTrue(self::$db->query("DELETE FROM 202_clicks WHERE click_id IN ($ids)"));
        };

        self::assertSame(array_slice(self::newestFirst(), self::PER_SECOND, 5), self::page(5, 0));
        self::assertNull(self::$db->afterTime, 'the clicks went between the two reads');
    }
}
