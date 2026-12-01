<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\DirtyHours;
use Prosper202\Setup\TrafficSourceOwners;
use Tests\Support\StatementSchedules;
use Tests\Support\SteppedActors;

/**
 * SEQC-D04 for TrafficSourceOwners' two writers of the dirty-hours queue
 * (documentation/invariants/seq-c-queues.md): repair() and split() queue
 * the accounts whose clicks' report rows their change made wrong. Run
 * against the cron job's pass under every order of their statements, a
 * roll-up of a range they queued always reads their change: the queue row
 * is never visible before the change is.
 *
 * MOVED is in TAKER's account and named only by OWNER's account O1, so a
 * repair moves it to OWNER. SHARED is in TAKER's account and named by T1
 * (TAKER's) and O2 (OWNER's), so a split gives OWNER a copy and moves O2 to
 * it.
 *
 * @group integration
 */
final class TrafficSourceOwnersQueueAfterTheirChangeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;
    use SteppedActors;

    private const ADMIN = 873101;
    private const TAKER = 873102;
    private const OWNER = 873103;
    private const MOVED = 873201;
    private const SHARED = 873202;
    private const O1 = 873301;
    private const T1 = 873302;
    private const O2 = 873303;
    /** [ppc_account_id, user, source] */
    private const ACCOUNTS = [[self::O1, self::OWNER, self::MOVED], [self::T1, self::TAKER, self::SHARED], [self::O2, self::OWNER, self::SHARED]];

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            mysqli_report(MYSQLI_REPORT_STRICT);
            self::openActors('pass', 'writer');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
        self::closeActors();
    }

    private string $log = '';
    private string $logWas = '';

    protected function setUp(): void
    {
        self::requireScratch();
        // Each schedule's move logs a line.
        $this->log = (string) tempnam(sys_get_temp_dir(), 'tsq-log-');
        $this->logWas = (string) ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        if ($this->log !== '') {
            ini_set('error_log', $this->logWas);
            unlink($this->log);
            $this->log = '';
        }
    }

    private static function cleanUp(): void
    {
        $users = implode(',', [self::ADMIN, self::TAKER, self::OWNER]);
        self::q("DELETE FROM 202_change_log WHERE entity = 'traffic_source_split'");
        foreach (['202_users_pref', '202_users', '202_dirty_hours'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
        self::q("DELETE v FROM 202_ppc_network_variables AS v INNER JOIN 202_ppc_networks AS n ON n.ppc_network_id = v.ppc_network_id WHERE n.user_id IN ($users)");
        self::q("DELETE FROM 202_ppc_networks WHERE user_id IN ($users) OR ppc_network_id IN (" . self::MOVED . ', ' . self::SHARED . ')');
        self::q('DELETE FROM 202_ppc_accounts WHERE ppc_account_id BETWEEN 873300 AND 873399');
    }

    /** @return callable(): \ArrayObject<string, mixed> */
    private static function fresh(): callable
    {
        return static function (): \ArrayObject {
            self::restActors();
            self::cleanUp();
            foreach ([self::ADMIN, self::TAKER, self::OWNER] as $user) {
                self::user($user);
                self::row('202_users_pref', ['user_id' => $user]);
            }
            foreach ([self::MOVED => 'Moved', self::SHARED => 'Shared'] as $id => $name) {
                self::row('202_ppc_networks', ['ppc_network_id' => $id, 'user_id' => self::TAKER, 'ppc_network_name' => $name, 'ppc_network_time' => 1_000_000_100]);
            }
            foreach (self::ACCOUNTS as [$id, $user, $source]) {
                self::row('202_ppc_accounts', [
                    'ppc_account_id' => $id, 'user_id' => $user, 'ppc_network_id' => $source,
                    'ppc_account_name' => 'Account ' . $id, 'ppc_account_deleted' => 0, 'ppc_account_time' => 1_000_000_010,
                ]);
            }

            return new \ArrayObject(['rolled' => []]);
        };
    }

    /**
     * The cron job's pass, whose roll-up of each range reads, on its own
     * connection, whether the change that queued it is there.
     *
     * @param callable(\mysqli, int): bool $changed the change, asked for the range's traffic source account
     */
    private static function pass(callable $changed): callable
    {
        return static function (\ArrayObject $world) use ($changed): ?array {
            $db = self::actor('pass');

            return (new DirtyHours(new Connection($db)))->pass(static function (array $hour) use ($world, $db, $changed): void {
                $account = (int) $hour['ppc_account_id'];
                $world['rolled'] = [...$world['rolled'], [$account, $changed($db, $account)]];
            });
        };
    }

    private static function stops(string $statement): bool
    {
        return $statement === 'COMMIT'
            || str_contains($statement, '202_dirty_hours')
            || str_contains($statement, '_LOCK(')
            || preg_match('/^\s*(UPDATE|INSERT|DELETE)\b/i', $statement) === 1;
    }

    /** @param callable(\mysqli, int): bool $changed */
    private function exploreAgainstAPass(string $rule, callable $writer, callable $changed, int $queues): void
    {
        $seen = StatementSchedules::explore(
            $rule,
            self::fresh(),
            ['writer' => $writer, 'pass' => self::pass($changed)],
            static function (\ArrayObject $world, array $ended) use ($queues): void {
                self::assertSame(['returned', 'returned'], [$ended['writer'][0], $ended['pass'][0]]);
                foreach ($world['rolled'] as [$account, $saw]) {
                    self::assertTrue($saw, "the pass rolled up account $account's clicks before the change that queued them was visible");
                }
                // What the pass did not roll up is still queued, for the next pass.
                $left = (int) self::$db->query('SELECT COUNT(*) FROM 202_dirty_hours WHERE user_id = ' . self::OWNER)->fetch_row()[0];
                self::assertSame($queues, count($world['rolled']) + $left, 'every queued account is rolled up or left queued');
            },
            null,
            self::stops(...)
        );
        self::assertGreaterThan(5, $seen['schedules']);
    }

    public function testARepairQueuesNoEarlierThanItsMoveIsVisible(): void
    {
        $this->exploreAgainstAPass(
            'a roll-up of an account a repair queued reads the source as moved',
            static fn (\ArrayObject $world): array => (new TrafficSourceOwners(new Connection(self::actor('writer'))))
                ->repair(self::MOVED, self::TAKER, self::OWNER, null, self::ADMIN),
            static fn (\mysqli $db, int $account): bool => $account === self::O1
                && (int) $db->query('SELECT user_id FROM 202_ppc_networks WHERE ppc_network_id = ' . self::MOVED)->fetch_row()[0] === self::OWNER,
            1
        );
    }

    public function testASplitQueuesNoEarlierThanItsMoveIsVisible(): void
    {
        $this->exploreAgainstAPass(
            'a roll-up of an account a split queued reads the account on its copy',
            static fn (\ArrayObject $world): array => (new TrafficSourceOwners(new Connection(self::actor('writer'))))
                ->split(self::SHARED, self::TAKER, [self::OWNER => [self::O2]], self::ADMIN),
            static fn (\mysqli $db, int $account): bool => $account === self::O2
                && (int) $db->query('SELECT ppc_network_id FROM 202_ppc_accounts WHERE ppc_account_id = ' . self::O2)->fetch_row()[0] !== self::SHARED,
            1
        );
    }
}
