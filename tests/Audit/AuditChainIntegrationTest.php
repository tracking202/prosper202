<?php

declare(strict_types=1);

namespace Tests\Audit;

use PHPUnit\Framework\TestCase;
use Prosper202\Audit\AuditContext;
use Prosper202\Audit\AuditLog;
use Prosper202\Audit\AuditRecord;
use Prosper202\Audit\AuditRetention;
use Prosper202\Database\Connection;

/**
 * The hash chain over the audit log: every line gets one entry, in the order
 * they were committed, and a line or entry changed later shows.
 *
 * @group integration
 */
final class AuditChainIntegrationTest extends TestCase
{
    use AuditScratch;

    private const NOW = 1_800_000_000;

    private function log(int $lines, int $now = self::NOW, int $user = 7001): AuditLog
    {
        $log = new AuditLog(new Connection(self::$db));
        for ($i = 0; $i < $lines; $i++) {
            $log->append(self::person($user), AuditRecord::of('trackers', $i + 1, 'update', ['click_cpc']), $now);
        }

        return $log;
    }

    private function seal(AuditLog $log, int $now = self::NOW): int
    {
        return $log->seal($now + 60, static fn (): int => $now)['sealed'];
    }

    public function testEachLineIsSealedOnceAndTheChainVerifies(): void
    {
        $log = $this->log(1203);
        self::assertSame(1203, $log->verify()['unsealed']);
        self::assertSame(1203, $this->seal($log));
        self::assertSame(0, $this->seal($log));
        self::assertSame(0, $this->seal($log, self::NOW + 90_000), 'the daily sweep finds nothing new');
        $found = $log->verify();
        self::assertTrue($found['intact'], implode("\n", $found['problems']));
        self::assertSame([1203, 1203, 0, 0], [$found['entries'], $found['records'], $found['removed'], $found['unsealed']]);
        self::assertSame($log->hashOf(1203), $found['head']);
    }

    public function testALineCommittedLateIsSealedAfterThoseWithHigherIds(): void
    {
        $late = self::open();
        $late->begin_transaction();
        AuditLog::insert(new Connection($late), self::person(7001), [AuditRecord::of('trackers', 1, 'delete')], self::NOW);
        $log = $this->log(3);
        self::assertSame(3, $this->seal($log));
        self::assertTrue($late->commit());
        self::assertSame(1, $this->seal($log, self::NOW + 5));
        $entries = $log->entries(7001, [], 3, true, 10);
        self::assertSame([[4, 'delete']], array_map(static fn (array $e): array => [$e['seq'], $e['action']], $entries), 'the cursor does not miss it');
        self::assertTrue($log->verify()['intact']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function tampering(): iterable
    {
        yield 'a line changed' => ["UPDATE 202_audit_log SET actor_user_id = 7002 WHERE entity_id = '3'", 'the line of entry 3 was changed'];
        yield 'a line moved to another account' => ["UPDATE 202_audit_log SET user_id = 7002 WHERE entity_id = '3'", 'the line of entry 3 was changed'];
        yield 'a line removed' => ["DELETE FROM 202_audit_log WHERE entity_id = '3'", 'the line of entry 3 is gone'];
        yield 'an entry removed' => ['DELETE FROM 202_audit_chain WHERE seq = 3', 'entry 3 is missing'];
        yield 'an entry changed' => ['UPDATE 202_audit_chain SET sealed_at = sealed_at + 1 WHERE seq = 3', 'entry 3 was changed'];
        yield 'the last entries removed' => ['DELETE FROM 202_audit_chain WHERE seq > 3', 'the chain ends at entry 3, not at entry 5'];
    }

    /** @dataProvider tampering */
    public function testWhatIsChangedAfterwardsShows(string $sql, string $problem): void
    {
        $log = $this->log(5);
        $this->seal($log);
        self::q($sql);
        self::assertGreaterThan(0, self::$db->affected_rows);
        $found = $log->verify();
        self::assertFalse($found['intact']);
        self::assertStringContainsString($problem, implode("\n", $found['problems']));
    }

    public function testRetentionRemovesOldLinesOnlyWhenItIsSetAndTheChainStillVerifies(): void
    {
        $log = $this->log(4, self::NOW - 40 * 86400);
        $this->seal($log, self::NOW - 40 * 86400);
        $this->log(2);
        $this->seal($log);
        $retention = new AuditRetention(new Connection(self::$db));
        $clock = static fn (): int => self::NOW;
        self::assertSame(0, $retention->run(self::NOW + 60, $clock), 'off keeps every line');
        try {
            $retention->setDays(5, self::person(7001));
            self::fail('five days was taken');
        } catch (\InvalidArgumentException) {
        }
        $retention->setDays(30, self::person(7001), self::NOW);
        self::assertSame(4, $retention->run(self::NOW + 60, $clock));
        self::assertSame(0, $retention->run(self::NOW + 60, $clock));
        $this->seal($log);
        $found = $log->verify();
        self::assertTrue($found['intact'], implode("\n", $found['problems']));
        self::assertSame([8, 4, 4], [$found['entries'], $found['records'], $found['removed']]);
        $said = $log->entries(null, ['entity' => 'audit-log'], 0, true, 10);
        self::assertSame(['update', 'remove'], array_column($said, 'action'));
        self::assertSame('4', ((array) $said[1]['details'])['rows']);
        // A line gone that retention had no reason to remove still shows.
        self::q("DELETE FROM 202_audit_log WHERE entity = 'trackers'");
        self::assertFalse($log->verify()['intact']);
    }

    public function testTwoSealersAtOnceMakeOneChain(): void
    {
        $log = $this->log(700);
        $script = 'require "vendor/autoload.php"; mysqli_report(MYSQLI_REPORT_STRICT);'
            . '$db = new mysqli(getenv("P202_TEST_DB_HOST"), getenv("P202_TEST_DB_USER"), getenv("P202_TEST_DB_PASS"), getenv("P202_TEST_DB_NAME"), (int) getenv("P202_TEST_DB_PORT"));'
            . 'echo (new Prosper202\Audit\AuditLog(new Prosper202\Database\Connection($db)))->seal(time() + 20)["sealed"];';
        $running = [];
        for ($i = 0; $i < 4; $i++) {
            $running[] = [proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2)), $pipes];
        }
        $sealed = 0;
        foreach ($running as [$proc, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($proc), $out . $err);
            $sealed += (int) $out;
        }
        self::assertSame(700, $sealed);
        self::assertTrue($log->verify()['intact']);
    }

    public function testSealersThatAllFindNoStateRowDoNotDeadlock(): void
    {
        $script = 'require "vendor/autoload.php"; mysqli_report(MYSQLI_REPORT_STRICT);'
            . '$db = new mysqli(getenv("P202_TEST_DB_HOST"), getenv("P202_TEST_DB_USER"), getenv("P202_TEST_DB_PASS"), getenv("P202_TEST_DB_NAME"), (int) getenv("P202_TEST_DB_PORT"));'
            . '$log = new Prosper202\Audit\AuditLog(new Prosper202\Database\Connection($db)); time_sleep_until((float) $argv[1]); $log->seal(time() + 20);';
        for ($round = 0; $round < 8; $round++) {
            self::q('DELETE FROM 202_audit_state');
            $running = [];
            $at = (string) (microtime(true) + 0.4);
            for ($i = 0; $i < 4; $i++) {
                $running[] = [proc_open([PHP_BINARY, '-r', $script, $at], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2)), $pipes];
            }
            foreach ($running as [$proc, $pipes]) {
                $said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                self::assertSame(0, proc_close($proc), $said);
            }
        }
    }

    public function testAnAccountIsAnsweredItsOwnEntriesByCursor(): void
    {
        $log = $this->log(3);
        $this->log(2, user: 7002);
        $log->append(AuditContext::system(), AuditRecord::of('schema', null, 'upgrade'), self::NOW);
        $this->seal($log);
        $first = $log->entries(7001, [], 0, false, 2);
        self::assertSame([3, 2], array_column($first, 'seq'));
        self::assertSame([1], array_column($log->entries(7001, [], 2, false, 2), 'seq'));
        self::assertSame([4, 5], array_column($log->entries(7002, [], 0, true, 9), 'seq'));
        self::assertCount(6, $log->entries(null, [], 0, true, 9));
        self::assertSame([2], array_column($log->entries(7001, ['entity' => 'trackers', 'entity_id' => '2', 'time_from' => self::NOW, 'time_to' => self::NOW], 0, true, 9), 'seq'));
        self::assertSame([], $log->entries(7001, ['time_to' => self::NOW - 1], 0, true, 9));
    }
}
