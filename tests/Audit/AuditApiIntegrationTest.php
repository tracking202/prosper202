<?php

declare(strict_types=1);

namespace Tests\Audit;

use Api\V3\Auth;
use Api\V3\AuthException;
use Api\V3\Controllers\AuditController;
use Api\V3\Controllers\StagedChangesController;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\ServerStateStore;
use PHPUnit\Framework\TestCase;
use Prosper202\Audit\AuditLog;
use Prosper202\Audit\AuditRecord;
use Prosper202\Database\Connection;
use Tests\Support\ScratchDir;

/** @group integration */
final class AuditApiIntegrationTest extends TestCase
{
    use AuditScratch;

    private const T0 = 1_790_000_000;

    private function api(int $user, bool $admin): AuditController
    {
        return new AuditController(self::$db, $user, $admin, self::person($user));
    }

    private function seed(): void
    {
        $log = new AuditLog(new Connection(self::$db));
        foreach ([7001, 7002, 7001, 7001, 7002] as $i => $user) {
            $log->append(self::person($user), AuditRecord::of('trackers', $i + 1, $i === 3 ? 'delete' : 'update', ['click_cpc']), self::T0 + $i);
        }
    }

    /** @return list<string|null> */
    private static function ids(array $answer): array
    {
        return array_column($answer['data'], 'entity_id');
    }

    public function testAnAccountReadsItsOwnAndAnAdministratorAny(): void
    {
        $this->seed();
        self::assertSame(['4', '3', '1'], self::ids($this->api(7001, false)->list([])));
        self::assertSame(['5', '2'], self::ids($this->api(7001, true)->list(['user_id' => '7002'])));
        self::assertSame(['1', '2', '3', '4', '5'], self::ids($this->api(7002, true)->list(['user_id' => 'all', 'order' => 'asc'])));
        self::assertSame(['5', '2'], self::ids($this->api(7002, false)->list(['user_id' => '7002'])));
        foreach (['7001', 'all'] as $other) {
            try {
                $this->api(7002, false)->list(['user_id' => $other]);
                self::fail('another account was read');
            } catch (AuthException $e) {
                self::assertStringContainsString('administrator', $e->getMessage());
            }
        }
    }

    public function testPagesCoverEveryEntryOnceWhileMoreAreWritten(): void
    {
        $this->seed();
        $api = $this->api(7001, true);
        $seen = [];
        $cursor = '0';
        for ($page = 0; $cursor !== null && $page < 10; $page++) {
            $answer = $api->list(['user_id' => 'all', 'order' => 'asc', 'limit' => '2', 'cursor' => $cursor]);
            $seen = array_merge($seen, self::ids($answer));
            $cursor = $answer['next_cursor'];
            if ($page === 0) {
                (new AuditLog(new Connection(self::$db)))->append(self::person(7002), AuditRecord::of('trackers', 6, 'update'), self::T0 - 50);
            }
        }
        self::assertSame(['1', '2', '3', '4', '5', '6'], $seen);
    }

    public function testFiltersAndWhatIsRefused(): void
    {
        $this->seed();
        $api = $this->api(7001, false);
        self::assertSame(['4'], self::ids($api->list(['action' => 'delete'])));
        self::assertSame(['3'], self::ids($api->list(['entity' => 'trackers', 'entity_id' => '3'])));
        self::assertSame(['3', '1'], self::ids($api->list(['time_from' => (string) self::T0, 'time_to' => (string) (self::T0 + 2)])));
        self::assertSame([], self::ids($api->list(['surface' => 'cron'])));
        foreach (
            ['entity' => 'tracker', 'action' => 'De lete', 'surface' => 'web', 'order' => 'up', 'limit' => '501', 'cursor' => '-1',
            'actor_user_id' => '7001x', 'time_from' => 'soon', 'entity_id' => ['1'], 'colour' => 'red'] as $name => $value
        ) {
            try {
                $api->list([$name => $value]);
                self::fail("$name was taken");
            } catch (ValidationException $e) {
                self::assertStringContainsString($name, $e->getMessage() . json_encode($e->getFieldErrors(), JSON_THROW_ON_ERROR));
            }
        }
    }

    public function testTheLogIsCheckedAndHowLongItIsKeptIsSetAndLogged(): void
    {
        $this->seed();
        self::assertTrue($this->api(7001, true)->verify([])['data']['intact']);
        self::assertSame(90, $this->api(7001, true)->setSettings(['retention_days' => 90])['data']['retention_days']);
        self::assertSame(1, self::tally('202_audit_log', "entity = 'audit-log' AND action = 'update' AND actor_user_id = 7001"));
        foreach ([29, '90 days', true, null, 36501, -1] as $bad) {
            try {
                $this->api(7001, true)->setSettings(['retention_days' => $bad]);
                self::fail(var_export($bad, true) . ' was taken');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('retention_days', $e->getFieldErrors());
            }
        }
        self::assertSame(90, $this->api(7001, true)->settings()['data']['retention_days']);
    }

    /** A staged change is a file: its line goes first, and without the line there is no change. */
    public function testAStagedChangeIsLoggedOrNotMade(): void
    {
        $dir = sys_get_temp_dir() . '/p202-audit-staged-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700));
        try {
            $db = self::open();
            $staged = new StagedChangesController(new ServerStateStore($dir), Auth::forSignedInUser(7001, self::$db), new \Api\V3\Support\AgentRemovals(static fn (): string => \Api\V3\Support\ScopeRefusal::API_KEY, false, null));
            $staged->auditedBy(static function (AuditRecord $line) use ($db): void {
                (new AuditLog(new Connection($db)))->append(self::person(7001), $line);
            });
            $id = $staged->stage('POST', '/aff-networks', ['aff_network_name' => 'secret-name'], null)['data']['change_id'];
            self::assertContains(['staged-changes', $id, 'stage', 7001, []], self::lines());
            self::assertStringNotContainsString('secret-name', json_encode(self::$db->query('SELECT entity, entity_id, operation, actor_ref, fields, details FROM 202_audit_log')->fetch_all(MYSQLI_ASSOC), JSON_THROW_ON_ERROR));

            $before = count($staged->list([])['data']);
            $staged->auditedBy(static function (): int {
                throw new \RuntimeException('no line');
            });
            foreach ([fn () => $staged->stage('POST', '/aff-networks', ['aff_network_name' => 'b'], null), fn () => $staged->discard($id)] as $act) {
                $said = null;
                try {
                    $act();
                } catch (\RuntimeException $e) {
                    $said = $e->getMessage() . ($e->getPrevious()?->getMessage() ?? '');
                }
                self::assertNotNull($said, 'made without its line');
                self::assertStringContainsString('no line', $said);
            }
            $left = $staged->list([])['data'];
            self::assertCount($before, $left);
            self::assertSame('staged', $left[0]['status']);
        } finally {
            ScratchDir::remove($dir);
        }
    }
}
