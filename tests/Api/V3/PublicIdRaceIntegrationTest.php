<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\RotatorsController;
use Api\V3\Controllers\TrackersController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Setup\PublicIdLock;
use Prosper202\Setup\RotatorPublicId;
use Prosper202\Setup\TrackerPublicId;

/**
 * Two writes cannot both find one public id free (documentation/invariants/
 * schema.md, SCHEMA-23). There is no UNIQUE key (rows sharing an id were
 * made before the check, and their links are in the wild), so every write
 * that checks an id and stores it does so under PublicIdLock, and the check
 * is a locking read.
 *
 * The races are run step by step on two connections: a create whose check
 * has passed and whose write has not run yet, while another create of the
 * same id runs to its end on the other connection. Before the lock both
 * wrote the id.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); it
 * installs the schema there and writes users 6211 and 6212's rows.
 *
 * @group integration
 */
final class PublicIdRaceIntegrationTest extends TestCase
{
    private const int MINE = 6211;
    private const int THEIRS = 6212;

    private static ?\mysqli $db = null;
    private static ?\mysqli $other = null;

    /** @var array<int, int> user => campaign */
    private array $campaign = [];

    private static function connect(): ?\mysqli
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        try {
            return new \mysqli(
                (string) getenv('P202_TEST_DB_HOST'),
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return null;
        }
    }

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        $db = self::connect();
        $other = self::connect();
        if ($db === null || $other === null) {
            return;
        }
        (new SchemaInstaller($db))->install();
        // A lock that is not given up is answered in a second, not fifty.
        $other->query('SET SESSION innodb_lock_wait_timeout = 1');
        self::$db = $db;
        self::$other = $other;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$other?->close();
        }
        self::$db = null;
        self::$other = null;
    }

    private static function cleanUp(): void
    {
        foreach ([self::MINE, self::THEIRS] as $u) {
            self::$db->query("DELETE FROM 202_trackers WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_aff_campaigns WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_rotators WHERE user_id = $u");
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::cleanUp();
        foreach ([self::MINE, self::THEIRS] as $u) {
            self::$db->query("INSERT INTO 202_aff_campaigns SET user_id = $u, aff_network_id = 0, aff_campaign_name = 'race',"
                . " aff_campaign_url = 'https://o.example', aff_campaign_payout = 1, aff_campaign_foreign_payout = 0, aff_campaign_time = 0");
            $this->campaign[$u] = (int) self::$db->insert_id;
        }
    }

    private static function holding(string $column, string $table, int $id): int
    {
        return (int) self::$db->query("SELECT COUNT(*) FROM $table WHERE $column = $id")->fetch_row()[0];
    }

    /**
     * A TrackersController whose create runs $between after its own check
     * has passed and before its write: the moment another request can act.
     */
    private function racing(int $user, callable $between): TrackersController
    {
        return new class (self::$db, $user, $between) extends TrackersController {
            /** @param callable(): void $between */
            public function __construct(\mysqli $db, int $userId, private $between)
            {
                parent::__construct($db, $userId);
            }

            protected function beforeCreate(array $payload): array
            {
                $extras = parent::beforeCreate($payload);
                ($this->between)();

                return $extras;
            }
        };
    }

    public function testTwoCreatesSendingOneTrackerIdWriteItOnce(): void
    {
        $id = 7_770_001;
        $theirs = fn (): array => (new TrackersController(self::$other, self::THEIRS))
            ->create(['aff_campaign_id' => $this->campaign[self::THEIRS], 'tracker_id_public' => $id]);

        try {
            $this->racing(self::MINE, $theirs)->create(['aff_campaign_id' => $this->campaign[self::MINE], 'tracker_id_public' => $id]);
            $this->fail('both creates wrote ' . $id);
        } catch (ValidationException $e) {
            $this->assertStringContainsString("another tracker's public id", $e->getFieldErrors()['tracker_id_public'] ?? '');
        }
        $this->assertSame(1, self::holding('tracker_id_public', '202_trackers', $id));
    }

    public function testADrawnTrackerIdTakenMeanwhileIsAConflictAndNothingIsWritten(): void
    {
        // Theirs sends the id mine drew, between mine's check and its write.
        $mine = new class (self::$db, self::MINE, self::$other, $this->campaign[self::THEIRS]) extends TrackersController {
            public function __construct(\mysqli $db, int $userId, private \mysqli $other, private int $theirCampaign)
            {
                parent::__construct($db, $userId);
            }

            protected function beforeCreate(array $payload): array
            {
                $extras = parent::beforeCreate($payload);
                (new TrackersController($this->other, PublicIdRaceIntegrationTest::theirs()))
                    ->create(['aff_campaign_id' => $this->theirCampaign, 'tracker_id_public' => $extras['tracker_id_public']['value']]);

                return $extras;
            }
        };
        try {
            $mine->create(['aff_campaign_id' => $this->campaign[self::MINE]]);
            $this->fail('both creates wrote the drawn id');
        } catch (ConflictException $e) {
            $this->assertSame('conflict', $e->errorCode());
            $this->assertStringContainsString('nothing was written', $e->getMessage());
        }
        $this->assertSame('0', self::$db->query('SELECT COUNT(*) FROM 202_trackers WHERE user_id = ' . self::MINE)->fetch_row()[0]);
        $this->assertSame('1', self::$db->query('SELECT COUNT(*) FROM 202_trackers WHERE user_id = ' . self::THEIRS)->fetch_row()[0]);
    }

    public static function theirs(): int
    {
        return self::THEIRS;
    }

    public function testAnUpdateToAnIdTakenMeanwhileIsRefused(): void
    {
        $id = 7_770_002;
        $mine = (new TrackersController(self::$db, self::MINE))->create(['aff_campaign_id' => $this->campaign[self::MINE]])['data'];
        $theirs = (new TrackersController(self::$other, self::THEIRS))->create(['aff_campaign_id' => $this->campaign[self::THEIRS]])['data'];

        // Theirs takes the id after my update's own check, before its write.
        $controller = new class (self::$db, self::MINE, self::$other, (int) $theirs['tracker_id'], $id) extends TrackersController {
            public function __construct(\mysqli $db, int $userId, private \mysqli $other, private int $theirTracker, private int $id)
            {
                parent::__construct($db, $userId);
            }

            protected function beforeUpdate(int|string $id, array $payload): array
            {
                $extras = parent::beforeUpdate($id, $payload);
                (new TrackersController($this->other, PublicIdRaceIntegrationTest::theirs()))
                    ->update($this->theirTracker, ['tracker_id_public' => $this->id]);

                return $extras;
            }
        };
        try {
            $controller->update((int) $mine['tracker_id'], ['tracker_id_public' => $id]);
            $this->fail('both trackers hold ' . $id);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('tracker_id_public', $e->getFieldErrors());
        }
        $this->assertSame(1, self::holding('tracker_id_public', '202_trackers', $id));
    }

    /** The check reads past a snapshot the caller's transaction took before an id was committed. */
    public function testTheCheckUnderTheLockSeesAnIdCommittedAfterTheSnapshot(): void
    {
        $id = 7_770_003;
        $conn = new Connection(self::$db);
        $seen = $conn->transaction(function () use ($conn, $id): array {
            self::$db->query('SELECT COUNT(*) FROM 202_trackers')->fetch_row();
            (new TrackersController(self::$other, self::THEIRS))
                ->create(['aff_campaign_id' => $this->campaign[self::THEIRS], 'tracker_id_public' => $id]);
            PublicIdLock::take($conn, PublicIdLock::TRACKER);
            $plain = (int) self::$db->query("SELECT COUNT(*) FROM 202_trackers WHERE tracker_id_public = $id")->fetch_row()[0];

            return [$plain, TrackerPublicId::isTaken(self::$db, $id), RotatorPublicId::isTaken(self::$db, 1)];
        });
        $this->assertSame(0, $seen[0], 'the snapshot does not have it');
        $this->assertTrue($seen[1], 'the check does');
    }

    /** Held by one transaction, the lock stops another write before its check. */
    public function testAWriteWaitsForTheLockBeforeItsCheck(): void
    {
        $conn = new Connection(self::$db);
        $conn->transaction(function () use ($conn): void {
            PublicIdLock::take($conn, PublicIdLock::ROTATOR);
            try {
                (new RotatorsController(self::$other, self::THEIRS))->create(['name' => 'waits', 'public_id' => 7_770_004]);
                $this->fail('a redirector was made while another write held the lock');
            } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
                throw $failed;
            } catch (\Throwable $e) {
                $this->assertTrue(Connection::isMysqlError($e, 1205, 'Lock wait timeout'), get_class($e) . ': ' . $e->getMessage());
            }
            PublicIdLock::take($conn, PublicIdLock::TRACKER);
            try {
                (new TrackersController(self::$other, self::THEIRS))
                    ->create(['aff_campaign_id' => $this->campaign[self::THEIRS], 'tracker_id_public' => 7_770_005]);
                $this->fail('a tracker was made while another write held the lock');
            } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
                throw $failed;
            } catch (\Throwable $e) {
                $this->assertTrue(Connection::isMysqlError($e, 1205, 'Lock wait timeout'), get_class($e) . ': ' . $e->getMessage());
            }
        });
        $this->assertSame(0, self::holding('public_id', '202_rotators', 7_770_004));
        $this->assertSame(0, self::holding('tracker_id_public', '202_trackers', 7_770_005));
    }

    public function testARedirectorSendingAnIdCommittedByAnotherWriteGetsAnother(): void
    {
        $id = 7_770_006;
        $conn = new Connection(self::$db);
        $conn->transaction(function () use ($conn, $id): void {
            PublicIdLock::take($conn, PublicIdLock::ROTATOR);
            $this->assertFalse(RotatorPublicId::isTaken(self::$db, $id));
            self::$db->query("INSERT INTO 202_rotators (public_id, user_id, name) VALUES ($id, " . self::MINE . ", 'mine')");
        });
        $theirs = (new RotatorsController(self::$other, self::THEIRS))->create(['name' => 'theirs', 'public_id' => $id])['data'];
        $this->assertNotSame($id, (int) $theirs['public_id'], 'a taken id sent is replaced');
        $this->assertSame(1, self::holding('public_id', '202_rotators', $id));
    }

    public function testAPageDrawnRedirectorIdFitsTheColumn(): void
    {
        // 2 + 21474836 + a digit is past the signed int: the leading digit is 1.
        $this->assertMatchesRegularExpression('/^121474836[1-9]$/', (string) RotatorPublicId::forPage(self::$db, 21_474_836));
        // No leading digit fits: an id from the API's range.
        $highest = static fn (int $min, int $max): int => $max;
        $this->assertSame(RotatorPublicId::MAX_GENERATED, RotatorPublicId::forPage(self::$db, 300_000_000, $highest));
    }
}
