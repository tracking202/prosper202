<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controller;
use Api\V3\Controllers\AppRegistrationsController;
use Api\V3\Controllers\CampaignsController;
use Api\V3\Controllers\TrackersController;
use Api\V3\ErrorCode;
use Api\V3\Exception\ConflictException;
use Api\V3\RequestContext;
use PHPUnit\Framework\TestCase;

/**
 * Of two updates sent with one If-Match (or one body `version`), at most one
 * is accepted (documentation/invariants/api.md, API-17).
 *
 * The schedule that lost an update is forced on every CRUD controller: the
 * second request runs whole at the point the first has compared its version
 * and not yet written. update() compared the version with no lock held, so
 * both were answered 200 and the first overwrote the second. The version is
 * now compared under the row's lock, held to the commit: the second request
 * waits for the lock (here it gives up after a second, as the test cannot
 * run it concurrently), and once the first has committed it reads the first
 * one's row and is answered 409 `version_conflict`.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); writes
 * user 7106's records.
 *
 * @group integration
 */
final class OneIfMatchAcceptsOneUpdateIntegrationTest extends TestCase
{
    use CrudResourceFixtures;

    private const USER = 7106;

    private static ?\mysqli $second = null;
    private string $stateDir = '';
    private string|false $savedStateDir = false;

    public static function setUpBeforeClass(): void
    {
        self::connectCrudDatabase();
        if (self::$db !== null) {
            self::$second = mysqli_connect(
                (string) getenv('P202_TEST_DB_HOST'),
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
            self::$second->query("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
            self::$second->query('SET SESSION innodb_lock_wait_timeout = 1');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clearCrudRows();
            self::$db->close();
            self::$db = null;
            self::$second?->close();
            self::$second = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::clearCrudRows();
        $this->savedStateDir = getenv('P202_SERVER_STATE_DIR');
        $this->stateDir = sys_get_temp_dir() . '/p202-if-match-test-' . bin2hex(random_bytes(4));
        mkdir($this->stateDir, 0700, true);
        putenv('P202_SERVER_STATE_DIR=' . $this->stateDir);
    }

    protected function tearDown(): void
    {
        RequestContext::reset();
        putenv($this->savedStateDir === false ? 'P202_SERVER_STATE_DIR' : 'P202_SERVER_STATE_DIR=' . $this->savedStateDir);
        if ($this->stateDir !== '' && is_dir($this->stateDir)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->stateDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->stateDir);
        }
    }

    /**
     * $class with a hook run once right after its If-Match comparison.
     *
     * @param class-string<Controller> $class
     * @return class-string<Controller>
     */
    private static function interleaved(string $class): string
    {
        $name = 'Interleaved' . substr(strrchr($class, '\\') ?: $class, 1);
        $qualified = __NAMESPACE__ . '\\' . $name;
        if (!class_exists($qualified, false)) {
            eval('namespace ' . __NAMESPACE__ . '; final class ' . $name . ' extends \\' . $class
                . ' { public ?\Closure $between = null;'
                . ' protected function assertIfMatchSatisfied(array $currentRow): void {'
                . ' parent::assertIfMatchSatisfied($currentRow);'
                . ' if ($this->between !== null) { $between = $this->between; $this->between = null; $between(); } } }');
        }

        return $qualified;
    }

    /**
     * Two bodies that each change the record, for each resource.
     *
     * @param array<string, mixed> $body
     * @return array{array<string, mixed>, array<string, mixed>}|null
     */
    private static function twoChanges(string $class, array $body): ?array
    {
        if ($class === TrackersController::class) {
            return [['click_cpc' => 0.5], ['click_cpc' => 0.25]];
        }
        foreach (array_keys($body) as $field) {
            if (preg_match('/_(name|nickname)$/', $field) === 1) {
                return [[$field => 'first writer'], [$field => 'second writer']];
            }
        }

        return null;
    }

    public function testTheSecondUpdateOnOneVersionWaitsAndIsThenAConflict(): void
    {
        $checked = [];
        foreach (self::crudResources() as $class => [, $body]) {
            $changes = self::twoChanges($class, $body);
            self::assertNotNull($changes, "$class has a field to change");
            $this->assertOneOfTwoIsAccepted($class, $body, $changes[0], $changes[1], 'if-match');
            $this->assertOneOfTwoIsAccepted($class, $body, $changes[0], $changes[1], 'body');
            $checked[] = $class;
        }
        self::assertCount(9, $checked, 'every CRUD resource was raced');
    }

    public function testACampaignsLinkOnlyUpdateHoldsItsVersionToo(): void
    {
        $resources = self::crudResources();
        [, $body] = $resources[CampaignsController::class];
        [$apps, $appBody] = $resources[AppRegistrationsController::class];
        $app = (int) $apps->create($appBody)['data']['registration_id'];
        $this->assertOneOfTwoIsAccepted(
            CampaignsController::class,
            $body,
            ['app_registration_id' => $app],
            ['app_registration_id' => null],
            'if-match'
        );
    }

    /**
     * @param class-string<Controller> $class
     * @param array<string, mixed> $body
     * @param array<string, mixed> $first
     * @param array<string, mixed> $second
     */
    private function assertOneOfTwoIsAccepted(string $class, array $body, array $first, array $second, string $via): void
    {
        RequestContext::reset();
        $hooked = self::interleaved($class);
        /** @var Controller $a */
        $a = new $hooked(self::$db, self::USER);
        $pk = (string) self::ask($a, 'primaryKey');
        $record = $a->create($body)['data'];
        $id = (int) $record[$pk];
        $label = "$class ($via)";
        if ($via === 'if-match') {
            RequestContext::setHeaders(['If-Match' => $record['etag']]);
        } else {
            $first += ['version' => $record['version']];
            $second += ['version' => $record['version']];
        }

        $during = null;
        $a->between = function () use ($class, $id, $second, &$during): void {
            try {
                (new $class(self::$second, self::USER))->update($id, $second);
                $during = 'accepted';
            } catch (\mysqli_sql_exception $e) {
                $during = $e->getCode() === 1205 ? 'waited' : 'error ' . $e->getCode() . ' ' . $e->getMessage();
            } catch (\Throwable $e) {
                $during = get_class($e) . ' ' . $e->getMessage();
            }
        };
        $a->update($id, $first);
        self::assertSame(
            'waited',
            $during,
            "$label: an update on the same version, run between the first one's check and its write, waits for it"
        );

        // The second request again, now that the first has committed.
        try {
            (new $class(self::$second, self::USER))->update($id, $second);
            self::fail("$label: the second update on one version was accepted after the first");
        } catch (ConflictException $e) {
            self::assertSame(409, $e->getHttpStatus(), $label);
            self::assertSame(ErrorCode::VERSION_CONFLICT, $e->errorCode(), $label);
        }
        RequestContext::reset();
        $stored = (new $class(self::$db, self::USER))->get($id)['data'];
        foreach ($first as $field => $value) {
            if ($field !== 'version') {
                self::assertEquals($value, $stored[$field], "$label: the accepted write is the one stored");
            }
        }
        (new $class(self::$db, self::USER))->delete($id);
    }
}
