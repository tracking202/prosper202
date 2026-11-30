<?php

declare(strict_types=1);

namespace Tests\DataEngine;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\LatestVisit;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickRollupSql;
use Random\Randomizer;
use Tests\Support\Property;
use Tests\Support\Shrink;

/**
 * After any sequence of clicks, re-clicks, cost changes, deletions and
 * rollups, in any order and for two accounts at once, 202_dataengine holds
 * what its clicks' rows say (documentation/invariants/rollup.md, ROLLUP-02).
 *
 * ReClickRollupIntegrationTest holds each rule on a named case. This runs
 * generated sequences of the writers' statements (ClickRollupSql's rollup of
 * one click and of a window, LatestVisit::refresh() after a re-click,
 * ClickRetention::deleteClicks()) and asserts:
 *
 * - after every step, no report row is of a deleted click, of another
 *   account than its click's, or at a time its click has no visit at;
 * - after a click is rolled up by id, it has exactly one row: its latest
 *   visit's, with that visit's cost;
 * - once every hour of both accounts has been rolled up (at the end, and
 *   wherever the sequence says), in an order the sequence chose, the table
 *   is exactly one row a click, at its latest visit; and rolling every hour
 *   up again in another order changes nothing.
 *
 * The expected rows are kept in PHP as the steps are applied, not read back
 * through the rollup's SQL. A re-click here always records the latest visit,
 * as every re-click since 1.9.79 does; a click the 1.9.79 backfill has not
 * reached counts at each visit by design and is not generated.
 *
 * @group integration
 */
final class RollupAfterAnySequenceIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USERS = [990961, 990962];
    private const FIRST_CLICK = 99096000;
    private const HOURS = 5;

    private static int $base = 0;

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            self::cleanUp();
        }
        self::$base = (intdiv(time(), 3600) - 120) * 3600;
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
    }

    private static function cleanUp(): void
    {
        $range = 'click_id BETWEEN ' . self::FIRST_CLICK . ' AND ' . (self::FIRST_CLICK + 999);
        foreach (['202_clicks', '202_clicks_record', '202_click_latest_visits', '202_dataengine'] as $table) {
            self::q("DELETE FROM $table WHERE $range");
        }
        foreach (self::USERS as $user) {
            self::q("DELETE FROM 202_attribution_rollup_dirty WHERE user_id = $user");
        }
    }

    /** @return array{0: string, 1?: int, 2?: int, 3?: int} */
    private static function operation(Randomizer $r, int $n): array
    {
        $roll = $n === 0 ? 0 : $r->getInt(0, 12);

        return match (true) {
            $roll <= 2 => ['click', $r->getInt(0, 1), $r->getInt(0, self::HOURS * 3600 - 1), $r->getInt(0, 9)],
            $roll <= 5 => ['re-click', $r->getInt(0, 99), $r->getInt(0, self::HOURS * 3600 - 1), $r->getInt(0, 9)],
            $roll === 6 => ['cost', $r->getInt(0, 99), $r->getInt(0, 9)],
            $roll <= 8 => ['roll click', $r->getInt(0, 99)],
            $roll <= 10 => ['roll hour', $r->getInt(0, self::HOURS - 1), $r->getInt(0, 1)],
            $roll === 11 => ['delete', $r->getInt(0, 99)],
            default => ['settle'],
        };
    }

    private static function cpc(int $n): string
    {
        return number_format($n * 0.25, 5, '.', '');
    }

    /** Roll one account's hour up, as DataEngine::getSummary() does for a dirty hour. */
    private static function rollHour(int $hour, int $user): void
    {
        $from = self::$base + $hour * 3600;
        $where = '2c.click_time >= ' . $from . ' AND 2c.click_time <= ' . ($from + 3599) . ' AND 2c.user_id = ' . $user;
        self::q(ClickRollupSql::insertSelect('202_dataengine', $where));
        self::q(ClickRollupSql::deleteEarlierVisits('202_dataengine', $where));
    }

    /** @return list<array{int, int, int, string, int}> click, time, account, cost, clicks: the test's report rows */
    private static function reportRows(): array
    {
        $result = self::$db->query('SELECT click_id, click_time, user_id, cost, clicks FROM 202_dataengine WHERE click_id BETWEEN '
            . self::FIRST_CLICK . ' AND ' . (self::FIRST_CLICK + 999) . ' ORDER BY click_id, click_time');
        self::assertInstanceOf(\mysqli_result::class, $result, self::$db->error);

        return array_map(
            static fn (array $r): array => [(int) $r[0], (int) $r[1], (int) $r[2], (string) $r[3], (int) $r[4]],
            $result->fetch_all()
        );
    }

    /**
     * @param array<int, array{user: int, visits: array<int, string>}> $clicks
     * @return list<array{int, int, int, string, int}> one row a click, at its latest visit
     */
    private static function expected(array $clicks): array
    {
        $rows = [];
        ksort($clicks);
        foreach ($clicks as $id => $click) {
            $latest = max(array_keys($click['visits']));
            $rows[] = [$id, $latest, $click['user'], $click['visits'][$latest], 1];
        }

        return $rows;
    }

    public function testTheReportRowsAreTheClicksLatestVisitsAfterAnySequence(): void
    {
        $conn = new Connection(self::requireScratch());
        Property::forAll(
            '202_dataengine is one row a click at its latest visit, whatever came before',
            static function (Randomizer $r): array {
                $ops = [];
                for ($n = $r->getInt(1, 16), $i = 0; $i < $n; $i++) {
                    $ops[] = self::operation($r, $i);
                }

                return $ops;
            },
            static function (array $ops) use ($conn): void {
                self::cleanUp();
                $s = new \ArrayObject(['clicks' => [], 'next' => self::FIRST_CLICK, 'settle' => 0]);
                foreach ($ops as $i => $op) {
                    self::apply($conn, $s, $op, $i);
                }
                self::settle($s, 'at the end');
            },
            60,
            Shrink::list(...)
        );
    }

    /** @param array{0: string, 1?: int, 2?: int, 3?: int} $op */
    private static function apply(Connection $conn, \ArrayObject $s, array $op, int $i): void
    {
        /** @var array<int, array{user: int, visits: array<int, string>}> $clicks */
        $clicks = $s['clicks'];
        $ids = array_keys($clicks);
        $target = $ids === [] ? null : $ids[($op[1] ?? 0) % count($ids)];
        $s['settle'] = ($s['settle'] * 31 + crc32(json_encode($op))) & 0x7FFFFFFF;

        switch ($op[0]) {
            case 'click':
                $id = $s['next'];
                $s['next'] = $id + 1;
                $user = self::USERS[$op[1]];
                $time = self::$base + $op[2];
                self::row('202_clicks', ['click_id' => $id, 'user_id' => $user, 'aff_campaign_id' => 0, 'landing_page_id' => 0,
                    'ppc_account_id' => 0, 'click_cpc' => self::cpc($op[3]), 'click_payout' => '1.00', 'click_time' => $time]);
                self::q("INSERT INTO 202_clicks_record SET click_id = $id, click_id_public = $id");
                $clicks[$id] = ['user' => $user, 'visits' => [$time => self::cpc($op[3])]];
                break;
            case 're-click':
                $time = self::$base + $op[2];
                if ($target === null || isset($clicks[$target]['visits'][$time])) {
                    break;
                }
                self::row('202_clicks', ['click_id' => $target, 'user_id' => $clicks[$target]['user'], 'aff_campaign_id' => 0,
                    'landing_page_id' => 0, 'ppc_account_id' => 0, 'click_cpc' => self::cpc($op[3]), 'click_payout' => '1.00',
                    'click_time' => $time]);
                LatestVisit::refresh($conn, $target);
                $clicks[$target]['visits'][$time] = self::cpc($op[3]);
                break;
            case 'cost':
                if ($target === null) {
                    break;
                }
                self::q('UPDATE 202_clicks SET click_cpc = ' . self::cpc($op[2]) . " WHERE click_id = $target");
                $clicks[$target]['visits'] = array_fill_keys(array_keys($clicks[$target]['visits']), self::cpc($op[2]));
                break;
            case 'roll click':
                if ($target === null) {
                    break;
                }
                ClickRollupSql::rollUpClick($conn, $target);
                $rows = array_values(array_filter(self::reportRows(), static fn (array $r): bool => $r[0] === $target));
                self::assertSame(self::expected([$target => $clicks[$target]]), $rows, "step $i: click $target rolled up by id");
                break;
            case 'roll hour':
                self::rollHour($op[1], self::USERS[$op[2]]);
                break;
            case 'delete':
                if ($target === null) {
                    break;
                }
                (new ClickRetention($conn))->deleteClicks([$target]);
                unset($clicks[$target]);
                break;
        }
        $s['clicks'] = $clicks;

        foreach (self::reportRows() as [$id, $time, $user]) {
            self::assertArrayHasKey($id, $clicks, "step $i ({$op[0]}): a report row of deleted click $id");
            self::assertSame($clicks[$id]['user'], $user, "step $i: click $id is under another account");
            self::assertArrayHasKey($time, $clicks[$id]['visits'], "step $i: click $id has a row at a time it was never at");
        }

        if ($op[0] === 'settle') {
            self::settle($s, "step $i");
        }
    }

    /** Every hour of both accounts rolled up, twice, in two orders the sequence chose. */
    private static function settle(\ArrayObject $s, string $when): void
    {
        $clicks = $s['clicks'];
        $windows = [];
        for ($h = 0; $h < self::HOURS; $h++) {
            foreach (self::USERS as $user) {
                $windows[] = [$h, $user];
            }
        }
        $order = new Randomizer(new \Random\Engine\Mt19937($s['settle']));
        foreach ($order->shuffleArray($windows) as [$h, $user]) {
            self::rollHour($h, $user);
        }
        self::assertSame(self::expected($clicks), self::reportRows(), "$when: after every hour was rolled up");
        foreach ($order->shuffleArray($windows) as [$h, $user]) {
            self::rollHour($h, $user);
        }
        self::assertSame(self::expected($clicks), self::reportRows(), "$when: rolled up again, in another order");
    }
}
