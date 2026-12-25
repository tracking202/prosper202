<?php

declare(strict_types=1);

namespace Tests\Attribution;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionRollup;
use Prosper202\Attribution\AttributionWorker;
use Prosper202\Attribution\ModelType;
use Prosper202\Click\ClickDeletion;
use Prosper202\Click\ClickRetention;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Privacy\AccountRetention;
use Prosper202\Privacy\RetentionWindows;
use Prosper202\Report\RollupDirty;
use Tests\Attribution\Support\AttributionDatabase;
use Tests\Support\SteppedMysqli;

/**
 * Clicks are deleted while the attribution worker credits one of them and
 * sums its hour, each stopped at every point of the other (SteppedMysqli).
 * Whatever the order, the worker's next run leaves the hour as summing it
 * again would, and no credit is left of a conversion that is gone.
 *
 * A visitor's first click leads to a second one that converts. The worker
 * has the conversion to credit to both; the deletion takes the first click,
 * the second, or the conversion.
 *
 * @group integration
 */
final class ClickDeletionMeetsWorkerIntegrationTest extends TestCase
{
    use AttributionDatabase {
        setUp as private databaseSetUp;
    }

    /** What the deletion and the worker both read or write. */
    private const SHARED = [
        '202_users', '202_clicks', '202_conversion_logs', '202_attribution_journeys', '202_attribution_credits',
        '202_attribution_rollup_dirty',
    ];

    private const DAY = 86400;
    /** Round n's first click is n days after this, and its conversion LATER days after that click: each hour is one round's. */
    private const START = 1_580_040_000;
    private const LATER = 300;

    private const FIRST_OF_OLD = 'the first click, by the scheduled deletion';
    private const FIRST_BY_NAME = 'the first click, by name';
    private const CONVERTING = 'the click that converted, by name';
    private const CONVERSION = 'the conversion, its clicks gone before, by the account\'s own window';

    private SteppedMysqli $deleting;
    private SteppedMysqli $working;
    private int $day = 0;
    /** What the round's deletion leaves nothing of. */
    private string $gone = '';
    /** @var array<int, string> hour => the round it is of */
    private array $rounds = [];

    protected function setUp(): void
    {
        $this->databaseSetUp();
        foreach (['202_users_pref', '202_clicks_visitor'] as $table) {
            self::fixture('TRUNCATE TABLE ' . $table);
        }
        $this->campaign(1);
        $linear = $this->addModel('Linear', ModelType::LINEAR, [], self::LATER + 1);
        self::fixture('INSERT INTO 202_users_pref SET user_id = 1, ' . RetentionWindows::CONVERSIONS . ' = 30');
        $this->deleting = new SteppedMysqli(self::SHARED);
        $this->working = new SteppedMysqli(self::SHARED);

        // Left alone, the worker credits both clicks.
        [, $worker] = $this->round(self::FIRST_OF_OLD, false);
        self::assertNull(self::advance($worker, PHP_INT_MAX));
        self::assertSame([11 => '0.50000000', 12 => '0.50000000'], self::credits(1, $linear));
    }

    protected function tearDown(): void
    {
        if (isset($this->deleting)) {
            $this->deleting->close();
            $this->working->close();
        }
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function orders(): iterable
    {
        foreach ([[self::FIRST_OF_OLD, false], [self::FIRST_BY_NAME, true], [self::CONVERTING, true], [self::CONVERSION, true]] as [$what, $summed]) {
            foreach ([true, false] as $deletionFirst) {
                yield $what . ', its hour ' . ($summed ? 'summed before' : 'not summed yet') . ', '
                    . ($deletionFirst ? 'the deletion' : 'the worker') . ' first' => [$what, $summed, $deletionFirst];
            }
        }
    }

    /**
     * One stops at each of its points in turn, the other runs from there to
     * each of its own, then the first goes on to its end, and the other.
     *
     * @dataProvider orders
     */
    public function testTheHourEndsRightAtEveryPointOfTheOther(string $what, bool $summed, bool $deletionFirst): void
    {
        for ($i = 1; $i === 1 || !$firstDone; $i++) {
            for ($j = 1; $j === 1 || !$secondDone; $j++) {
                [$deletion, $worker] = $this->round($what, $summed);
                [$first, $second] = $deletionFirst ? [$deletion, $worker] : [$worker, $deletion];
                $at = self::advance($first, $i);
                $then = self::advance($second, $j);
                $firstDone = $at === null;
                // One that waits is not asked to go further: it stands where it is until the first is done.
                $secondDone = $then === null || $then === SteppedMysqli::WAITS;
                $this->finish($first, $second, "stopped at $i ($at), the other at $j ($then)");
            }
        }
        $this->assertHoursAreRight();
    }

    public function testClicksOfAnAccountThatIsNotHeldAreNotDeleted(): void
    {
        $this->click(1, 1, self::START);
        $retention = new ClickRetention($this->conn);
        try {
            $this->conn->transaction(static fn (): array => $retention->deleteClicksInTransaction([1]));
            self::fail('deleted');
        } catch (\LogicException $e) {
            self::assertStringContainsString('Clicks of account 1 were to be deleted while', $e->getMessage());
        }
        self::assertSame('1', (string) self::scalar('SELECT COUNT(*) FROM 202_clicks WHERE click_id = 1'));
    }

    public function testAnAccountIsHeldOnlyBeforeTheTransactionReads(): void
    {
        $this->click(1, 1, self::START);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('after their transaction read, and nothing was locked');
        $this->conn->transaction(function (): void {
            $this->conn->fetchOne($this->conn->prepareWrite('SELECT click_id FROM 202_clicks LIMIT 1'));
            RollupDirty::holdAccounts($this->conn, [1]);
        });
    }

    /** @return array{\Fiber<mixed, mixed, mixed, string>, \Fiber<mixed, mixed, mixed, string>} the deletion and the worker, not started */
    private function round(string $what, bool $summed): array
    {
        $day = $this->day++;
        [$first, $second] = [10 * $day + 11, 10 * $day + 12];
        $early = self::START + $day * self::DAY;
        $late = $early + self::LATER * self::DAY;
        $now = $late + ($what === self::CONVERSION ? 32 * self::DAY : 3600 + AttributionRollup::SEAL_SECONDS);
        $this->rounds += [intdiv($early, 3600) => '', intdiv($late, 3600) => ''];
        foreach ([$first => $early, $second => $late] as $id => $time) {
            $this->click($id, 1, $time);
            $this->visit($id, $time, self::cookie('v' . $day));
        }
        // The first click arrives late, in an hour an earlier round had summed.
        RollupDirty::hours($this->conn, 1, intdiv($early, 3600), intdiv($early, 3600));
        if ($summed) {
            $this->attribute($this->conn, $now);
        }
        $conversion = $this->convert($second, '10.00', 't' . $day, $late + 60);
        $this->gone = match ($what) {
            self::FIRST_OF_OLD, self::FIRST_BY_NAME => "SELECT click_id FROM 202_clicks WHERE click_id = $first",
            self::CONVERTING => "SELECT click_id FROM 202_clicks WHERE click_id = $second",
            self::CONVERSION => "SELECT conv_id FROM 202_conversion_logs WHERE conv_id = $conversion",
        };
        if ($what === self::CONVERSION) {
            // The window never takes the newest conversion; this one is not waiting to be credited.
            $this->click($second + 1, 1, $now);
            $newest = $this->convert($second + 1, '1.00');
            self::fixture("DELETE FROM 202_attribution_pending WHERE conv_id = $newest");
            (new ClickRetention($this->conn))->deleteOlderThan($late + 1, PHP_INT_MAX);
        }

        $conn = new Connection($this->deleting);
        $byName = static fn (int $id): array => (new ClickDeletion($conn, new MysqlConversionRepository($conn), new ClickRetention($conn)))->delete(1, [$id]);
        $delete = match ($what) {
            self::FIRST_OF_OLD => static fn (): array => (new ClickRetention($conn))->deleteOlderThan($early + 1, PHP_INT_MAX),
            self::FIRST_BY_NAME => static fn (): array => $byName($first),
            self::CONVERTING => static fn (): array => $byName($second),
            self::CONVERSION => static function () use ($conn, $now): void {
                self::assertSame([], (new AccountRetention($conn))->run($now, INF)['errors']);
            },
        };

        return [new \Fiber($delete), new \Fiber(fn () => $this->attribute(new Connection($this->working), $now))];
    }

    private function attribute(Connection $conn, int $now): void
    {
        (new AttributionWorker($conn, static fn (): int => $now))->run();
    }

    /** Where it stands after $stops more stops; null when it is done. */
    private static function advance(\Fiber $work, int $stops): ?string
    {
        for ($at = null; $stops > 0 && !$work->isTerminated(); $stops--) {
            $at = $work->isStarted() ? $work->resume() : $work->start();
            if ($at === SteppedMysqli::WAITS) {
                break;
            }
        }

        return $work->isTerminated() ? null : $at;
    }

    /** Each to its end, or to a lock the other holds; both waiting is a deadlock. */
    private function finish(\Fiber $first, \Fiber $second, string $order): void
    {
        $waiting = 0;
        for ([$one, $next] = [$first, $second]; !$one->isTerminated() || !$next->isTerminated(); [$one, $next] = [$next, $one]) {
            $waiting = self::advance($one, PHP_INT_MAX) === null ? 0 : $waiting + 1;
            self::assertLessThan(2, $waiting, 'each waits for the other: ' . $order);
        }
        self::assertSame([], self::all($this->gone), 'deleted: ' . $order);
        foreach (array_slice(array_keys($this->rounds), -2) as $hour) {
            $this->rounds[$hour] = (string) preg_replace('/\s+/', ' ', $order);
        }
    }

    private function assertHoursAreRight(): void
    {
        $now = self::START + 2000 * self::DAY;
        $this->attribute($this->conn, $now);
        $left = self::hours();
        foreach (array_keys($this->rounds) as $hour) {
            RollupDirty::hours($this->conn, 1, $hour, $hour);
        }
        (new AttributionRollup($this->conn, static fn (): int => $now))->run(60);
        self::assertSame('0', (string) self::scalar('SELECT COUNT(*) FROM 202_attribution_rollup_dirty'), 'the hours were summed again');
        $right = self::hours();

        $wrong = [];
        foreach ($this->rounds as $hour => $order) {
            if (($left[$hour] ?? null) !== ($right[$hour] ?? null)) {
                $wrong[$order] = $order;
            }
        }
        self::assertSame([], array_values($wrong), count($wrong) . ' of ' . $this->day . ' orders left an hour wrong');
        self::assertSame([], self::all(
            'SELECT x.conv_id FROM (SELECT conv_id FROM 202_attribution_credits UNION SELECT conv_id FROM 202_attribution_journeys) AS x
             LEFT JOIN 202_conversion_logs AS cl ON cl.conv_id = x.conv_id WHERE cl.conv_id IS NULL OR cl.deleted <> 0'
        ), 'credits of conversions that are gone');
    }

    /** @return array<int, list<array<string, mixed>>> hour => its sums */
    private static function hours(): array
    {
        $hours = [];
        foreach (self::all('SELECT * FROM 202_attribution_rollup WHERE user_id = 1 AND grain = 0 ORDER BY bucket, part, dim, model_id, key_null, dim_key') as $row) {
            $hours[(int) $row['bucket']][] = $row;
        }

        return $hours;
    }
}
