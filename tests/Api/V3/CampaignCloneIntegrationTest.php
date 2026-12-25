<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\CampaignsController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use PHPUnit\Framework\TestCase;

/**
 * POST /campaigns/{id}/clone: every setting of the source a create can write,
 * in one transaction. What POST /campaigns makes of the source's own GET body
 * is what `p202 campaign clone` made before the route existed.
 *
 * @group integration
 */
final class CampaignCloneIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990821;
    private const OTHER = 990822;
    private const TABLES = ['202_aff_campaigns', '202_aff_networks', '202_attribution_models', '202_app_registrations', '202_users'];

    private int $network = 0;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    private static function cleanUp(): void
    {
        self::q('DROP TRIGGER IF EXISTS p202_clone_test');
        foreach (self::TABLES as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
    }

    /** The change feed's directory: without it the API asks 202-config.php, which a checkout has none of. */
    private string $stateDir = '';

    protected function setUp(): void
    {
        self::requireScratch();
        $this->stateDir = sys_get_temp_dir() . '/p202-clone-it-' . bin2hex(random_bytes(4));
        mkdir($this->stateDir, 0700, true);
        putenv('P202_SERVER_STATE_DIR=' . $this->stateDir);
        self::cleanUp();
        self::user(self::USER);
        self::user(self::OTHER);
        $this->network = self::insert('INSERT INTO 202_aff_networks SET user_id = ' . self::USER . ", aff_network_name = 'clones', aff_network_time = 0");
    }

    protected function tearDown(): void
    {
        putenv('P202_SERVER_STATE_DIR');
        \Tests\Support\ScratchDir::remove($this->stateDir);
        if (self::$db !== null) {
            self::q('DROP TRIGGER IF EXISTS p202_clone_test');
        }
    }

    private function campaigns(int $user = self::USER): CampaignsController
    {
        return new CampaignsController(self::$db, $user);
    }

    /**
     * A campaign with no field left at its default.
     *
     * @param array<string, mixed> $extra
     */
    private function source(array $extra = []): int
    {
        $model = self::insert('INSERT INTO 202_attribution_models SET user_id = ' . self::USER . ", model_name = 'clone', model_slug = 'clone',"
            . " model_type = 'linear', weighting_config = '{}', created_at = 0, updated_at = 0");
        $app = self::insert('INSERT INTO 202_app_registrations SET user_id = ' . self::USER . ", platform = 'android', app_key = 'com.clone.test',"
            . " app_name = 'clone', app_token = 'clone-test-990821', created_at = 0, updated_at = 0");

        return (int) $this->campaigns()->create($extra + [
            'aff_campaign_name' => 'Boots',
            'aff_campaign_url' => 'https://o.example/1?s=[[subid]]',
            'aff_campaign_url_2' => 'https://o.example/2',
            'aff_campaign_url_3' => 'https://o.example/3',
            'aff_campaign_url_4' => 'https://o.example/4',
            'aff_campaign_url_5' => 'https://o.example/5',
            'aff_campaign_payout' => 12.5,
            'aff_campaign_currency' => 'EUR',
            'aff_campaign_foreign_payout' => 3.25,
            'aff_network_id' => $this->network,
            'aff_campaign_cloaking' => 1,
            'aff_campaign_rotate' => 1,
            'payout_mode' => 'accumulate',
            'identity_signals' => '0',
            'app_registration_id' => $app,
            'attribution_model_id' => $model,
        ])['data']['aff_campaign_id'];
    }

    /**
     * The record without what no two campaigns share.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function settings(array $record): array
    {
        return array_diff_key($record, array_flip(['aff_campaign_id', 'aff_campaign_id_public', 'user_id', 'version', 'etag']));
    }

    private static function stored(): int
    {
        return (int) self::$db->query('SELECT COUNT(*) FROM 202_aff_campaigns WHERE user_id = ' . self::USER)->fetch_row()[0];
    }

    public function testACloneIsWhatCreatingACampaignFromTheSourcesOwnRecordMakes(): void
    {
        $id = $this->source();
        $source = $this->campaigns()->get($id)['data'];

        $clone = $this->campaigns()->cloneCampaign($id, [], false)['data'];
        $composed = $this->campaigns()->create(['aff_campaign_name' => 'Boots (Clone)'] + self::settings($source))['data'];

        self::assertSame(self::settings($composed), self::settings($clone));
        self::assertSame(['aff_campaign_name' => 'Boots (Clone)'] + self::settings($source), self::settings($clone));
        self::assertNotSame($source['aff_campaign_id'], $clone['aff_campaign_id']);
        self::assertGreaterThan(0, (int) $clone['aff_campaign_id_public'], 'the clone can be tracked');
        self::assertNotSame($source['aff_campaign_id_public'], $clone['aff_campaign_id_public']);
        self::assertSame($source, $this->campaigns()->get($id)['data'], 'the source is as it was');
    }

    public function testTheNameIsTheRequestsOrTheSourcesCutToFit(): void
    {
        $id = $this->source(['aff_campaign_name' => str_repeat('é', 50)]);

        self::assertSame('Mine', $this->campaigns()->cloneCampaign($id, ['aff_campaign_name' => 'Mine'], false)['data']['aff_campaign_name']);
        self::assertSame(
            str_repeat('é', 42) . ' (Clone)',
            $this->campaigns()->cloneCampaign($id, [], false)['data']['aff_campaign_name']
        );
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refusedBodies(): array
    {
        return [
            'an unknown key' => [['name' => 'Mine'], 'name'],
            'a field a clone does not take' => [['aff_campaign_payout' => 1], 'aff_campaign_payout'],
            'an empty name' => [['aff_campaign_name' => ''], 'aff_campaign_name'],
            'a null name' => [['aff_campaign_name' => null], 'aff_campaign_name'],
            'a version that is empty' => [['source_version' => ''], 'source_version'],
            'a null version' => [['source_version' => null], 'source_version'],
            'a version that is not one' => [['source_version' => 'latest'], 'source_version'],
            'a name over the limit' => [['aff_campaign_name' => str_repeat('x', 51)], 'aff_campaign_name'],
        ];
    }

    /**
     * @dataProvider refusedBodies
     * @param array<string, mixed> $body
     */
    public function testABodyItCannotUseIsRefusedNamingTheFieldAndStoresNothing(array $body, string $field): void
    {
        $id = $this->source();
        foreach ([false, true] as $dryRun) {
            try {
                $this->campaigns()->cloneCampaign($id, $body, $dryRun);
                self::fail('the body was accepted');
            } catch (ValidationException $e) {
                self::assertSame([$field], array_keys($e->getFieldErrors()));
            }
        }
        self::assertSame(1, self::stored());
    }

    public function testTheDryRunAnswersTheRecordTheCloneIsAndStoresNothing(): void
    {
        $id = $this->source();

        $preview = $this->campaigns()->cloneCampaign($id, [], true)['data'];
        self::assertSame(1, self::stored());
        self::assertSame(
            ['dry_run' => true, 'action' => 'clone', 'resource' => 'campaigns', 'source_id' => $id,
                'source_version' => $this->campaigns()->get($id)['data']['version']],
            array_diff_key($preview, ['record' => 1])
        );

        $clone = $this->campaigns()->cloneCampaign($id, [], false)['data'];
        // MySQL's JSON-bound numbers and PHP's differ only in 0 and 0.0.
        self::assertEquals(self::settings($clone), $preview['record']);
        self::assertSame(gettype($clone['identity_signals']), gettype($preview['record']['identity_signals']));
    }

    public function testACloneThatNamesThePreviewedVersionIsThatCopyOrNone(): void
    {
        $id = $this->source();
        $other = (int) $this->campaigns()->create(['aff_campaign_name' => 'Hats', 'aff_campaign_url' => 'https://o.example/h', 'aff_campaign_payout' => 1,
            'aff_network_id' => $this->network])['data']['aff_campaign_id'];
        $preview = $this->campaigns()->cloneCampaign($id, [], true)['data'];
        $pinned = ['source_version' => $preview['source_version']];

        $this->campaigns()->update($other, ['aff_campaign_payout' => 99]);
        $clone = $this->campaigns()->cloneCampaign($id, $pinned, false)['data'];
        self::assertEquals($preview['record'], self::settings($clone));

        $this->campaigns()->update($id, ['aff_campaign_payout' => 99]);
        $stored = self::stored();
        foreach ([true, false] as $dryRun) {
            try {
                $this->campaigns()->cloneCampaign($id, $pinned, $dryRun);
                self::fail('a copy other than the previewed one was made');
            } catch (ConflictException $e) {
                self::assertStringContainsString("Campaign $id changed after this clone was previewed", $e->getMessage());
                self::assertSame($preview['source_version'], $e->getDetails()['source_version']);
            }
        }
        self::assertSame($stored, self::stored());
        self::assertEquals(99, $this->campaigns()->cloneCampaign($id, [], false)['data']['aff_campaign_payout']);
    }

    /** Reading a campaign gives it the public id it lacks; that is no change to what was previewed. */
    public function testThePreviewedVersionOutlivesTheReadThatGivesAPublicId(): void
    {
        $id = $this->source();
        self::q("UPDATE 202_aff_campaigns SET aff_campaign_id_public = 0 WHERE aff_campaign_id = $id");
        $version = $this->campaigns()->cloneCampaign($id, [], true)['data']['source_version'];
        self::assertSame($version, $this->campaigns()->get($id)['data']['version']);
        self::assertSame(['source_version' => $version], $this->campaigns()->pinnedClone($id, []));
        self::assertSame('Boots (Clone)', $this->campaigns()->cloneCampaign($id, ['source_version' => $version], false)['data']['aff_campaign_name']);
    }

    public function testAnotherAccountsCampaignIsNotFound(): void
    {
        $id = $this->source();
        foreach ([false, true] as $dryRun) {
            try {
                $this->campaigns(self::OTHER)->cloneCampaign($id, [], $dryRun);
                self::fail("another account's campaign was cloned");
            } catch (NotFoundException) {
                self::assertSame(1, self::stored());
            }
        }
    }

    public function testACampaignWhoseCategoryWasRemovedIsRefusedNamingIt(): void
    {
        $id = $this->source();
        self::q('UPDATE 202_aff_networks SET aff_network_deleted = 1 WHERE aff_network_id = ' . $this->network);
        try {
            $this->campaigns()->cloneCampaign($id, [], false);
            self::fail('the clone names a category that was removed');
        } catch (ValidationException $e) {
            self::assertSame(['aff_network_id'], array_keys($e->getFieldErrors()));
        }
        self::assertSame(1, self::stored());
    }

    /**
     * The row is in the table when its public id fails. The create alone
     * leaves it there and says so; the clone takes it back and answers the
     * failure, so a retry makes one campaign and not a second.
     */
    public function testAFailureAfterTheRowIsWrittenLeavesNothing(): void
    {
        $id = $this->source();
        self::q('CREATE TRIGGER p202_clone_test BEFORE UPDATE ON 202_aff_campaigns FOR EACH ROW'
            . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'planted'");
        $feed = $this->changes();
        try {
            $this->campaigns()->cloneCampaign($id, [], false);
            self::fail('the planted failure was not met');
        } catch (WriteCommittedException $e) {
            self::fail('a clone that was rolled back was answered as stored');
        } catch (DatabaseException $e) {
            self::assertSame('Public id assignment failed', $e->getPrevious()?->getMessage());
        }
        self::assertSame(1, self::stored());
        self::assertSame($feed, $this->changes(), 'no change is recorded for a campaign that is not there');

        self::q('DROP TRIGGER p202_clone_test');
        $this->campaigns()->cloneCampaign($id, [], false);
        self::assertSame(2, self::stored());
        self::assertCount(count($feed) + 1, $this->changes(), 'and the clone that landed is recorded');
    }

    /** @return list<mixed> */
    private function changes(): array
    {
        return \Api\V3\Support\ServerStateStore::forInstall(self::$db)->listChanges('campaigns', null, 500, 3600)['data'];
    }

    /** Another write holding one of the account's campaigns does not hold up a clone of a different one. */
    public function testACloneWaitsOnNoOtherCampaign(): void
    {
        $id = $this->source();
        $held = self::insert('INSERT INTO 202_aff_campaigns SET user_id = ' . self::USER . ", aff_campaign_name = 'held', aff_campaign_url = 'x',"
            . ' aff_campaign_payout = 0, aff_campaign_time = 0, aff_campaign_foreign_payout = 0, aff_network_id = ' . $this->network);
        $other = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $other->begin_transaction();
        // By the primary key: MariaDB may take the index on aff_campaign_id, whose end every new campaign's row waits for.
        $other->query("UPDATE 202_aff_campaigns FORCE INDEX (PRIMARY) SET aff_campaign_name = 'locked' WHERE aff_campaign_id = $held");
        self::q('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            self::assertSame('Boots (Clone)', $this->campaigns()->cloneCampaign($id, [], false)['data']['aff_campaign_name']);
        } finally {
            self::q('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $other->rollback();
            $other->close();
        }
    }
}
