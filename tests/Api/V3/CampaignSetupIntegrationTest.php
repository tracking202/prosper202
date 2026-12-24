<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\CampaignsController;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\ServerStateStore;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;

/**
 * POST /campaigns/setup against a real server: the parts are made and joined
 * in one transaction, and a failure in any of them leaves nothing.
 *
 * @group integration
 */
final class CampaignSetupIntegrationTest extends TestCase
{
    private const int ME = 6041;
    private const int OTHER = 6042;
    private const array SERVER = ['HTTP_HOST' => 'track.example', 'SERVER_NAME' => 'track.example', 'HTTPS' => 'on', 'SERVER_PORT' => '443', 'SCRIPT_NAME' => '/api/v3/index.php'];
    private const array TABLES = ['202_aff_networks', '202_ppc_networks', '202_ppc_accounts', '202_aff_campaigns', '202_landing_pages', '202_trackers', '202_text_ads'];

    /** The change feeds of the parts, in the order they are made. */
    private const array ENTITIES = ['aff-networks', 'ppc-accounts', 'campaigns', 'landing-pages', 'trackers'];

    private static ?\mysqli $db = null;
    private static int $source = 0;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        self::$db = new \mysqli(
            $host,
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        (new SchemaInstaller(self::$db))->install();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
        }
        self::$db = null;
    }

    /** The change feed's directory: without it the API asks 202-config.php, which a checkout has none of. */
    private string $stateDir = '';

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        $this->stateDir = sys_get_temp_dir() . '/p202-setup-it-' . bin2hex(random_bytes(4));
        mkdir($this->stateDir, 0700, true);
        putenv('P202_SERVER_STATE_DIR=' . $this->stateDir);
        self::cleanUp();
        self::$source = self::insert('202_ppc_networks', "user_id = " . self::ME . ", ppc_network_name = 'src', ppc_network_time = 0");
    }

    protected function tearDown(): void
    {
        putenv('P202_SERVER_STATE_DIR');
        \Tests\Support\ScratchDir::remove($this->stateDir);
    }

    private static function cleanUp(): void
    {
        self::$db->query('DROP TRIGGER IF EXISTS setup_fails');
        self::$db->query('DELETE v FROM 202_ppc_network_variables v JOIN 202_ppc_networks n ON n.ppc_network_id = v.ppc_network_id'
            . ' WHERE n.user_id IN (' . self::ME . ', ' . self::OTHER . ')');
        foreach (self::TABLES as $table) {
            self::$db->query("DELETE FROM $table WHERE user_id IN (" . self::ME . ', ' . self::OTHER . ')');
        }
    }

    private static function insert(string $table, string $set): int
    {
        self::$db->query("INSERT INTO $table SET $set");

        return (int) self::$db->insert_id;
    }

    private static function category(int $user = self::ME): int
    {
        return self::insert('202_aff_networks', "user_id = $user, aff_network_name = 'c', aff_network_time = 0");
    }

    private static function campaign(int $network, int $user = self::ME): int
    {
        return self::insert('202_aff_campaigns', "user_id = $user, aff_network_id = $network, aff_campaign_name = 'o',"
            . " aff_campaign_url = 'https://o.example', aff_campaign_payout = 1, aff_campaign_foreign_payout = 0, aff_campaign_time = 0");
    }

    private static function page(int $campaign, int $type = 0, int $user = self::ME): int
    {
        return self::insert('202_landing_pages', "user_id = $user, aff_campaign_id = $campaign, landing_page_nickname = 'p',"
            . " landing_page_url = 'https://p.example/x', landing_page_type = $type, landing_page_time = 0");
    }

    /** @return array<string, int> */
    private static function counts(): array
    {
        $counts = [];
        foreach (self::TABLES as $table) {
            $counts[$table] = (int) self::$db->query("SELECT COUNT(*) FROM $table WHERE user_id = " . self::ME)->fetch_row()[0];
        }
        $counts['variables'] = (int) self::$db->query('SELECT COUNT(*) FROM 202_ppc_network_variables')->fetch_row()[0];

        return $counts;
    }

    /** @return array<string, mixed> */
    private static function allNew(): array
    {
        return [
            'aff_network' => ['aff_network_name' => 'New category'],
            'ppc_account' => ['ppc_account_name' => 'New account', 'ppc_network_id' => self::$source],
            'campaign' => ['aff_campaign_name' => 'New offer', 'aff_campaign_url' => 'https://offer.example/?s=[[subid]]', 'aff_campaign_payout' => 12.5],
            'landing_page' => ['landing_page_nickname' => 'New page', 'landing_page_url' => 'https://lp.example/a'],
            'tracker' => ['click_cpc' => 0.25],
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function setUpCampaign(array $body, bool $dryRun = false): array
    {
        return (new CampaignsController(self::$db, self::ME))->setup($body, $dryRun, self::SERVER)['data'];
    }

    public function testFiveNewPartsAreMadeJoinedAndLinked(): void
    {
        $made = $this->setUpCampaign(self::allNew());

        self::assertSame(['aff_network', 'ppc_account', 'campaign', 'landing_page', 'tracker'], $made['created']);
        self::assertSame(['campaigns', 'aff-networks', 'ppc-accounts', 'landing-pages', 'trackers'], CampaignsController::setupAreas(self::allNew()));
        $row = self::$db->query('SELECT t.tracker_id_public, t.click_cpc, a.ppc_account_name, a.ppc_network_id, c.aff_campaign_name, c.aff_campaign_payout,'
            . ' c.aff_campaign_id_public, n.aff_network_name, l.landing_page_nickname, l.aff_campaign_id = c.aff_campaign_id AS page_is_the_campaigns'
            . ' FROM 202_trackers t JOIN 202_ppc_accounts a USING (ppc_account_id) JOIN 202_aff_campaigns c ON c.aff_campaign_id = t.aff_campaign_id'
            . ' JOIN 202_aff_networks n USING (aff_network_id) JOIN 202_landing_pages l ON l.landing_page_id = t.landing_page_id'
            . ' WHERE t.user_id = ' . self::ME . ' AND t.tracker_id = ' . $made['tracker']['tracker_id'])->fetch_assoc();
        self::assertNotNull($row, 'the tracker names every part');
        self::assertSame(
            ['New account', (string) self::$source, 'New offer', 'New category', 'New page', '1'],
            [$row['ppc_account_name'], $row['ppc_network_id'], $row['aff_campaign_name'], $row['aff_network_name'], $row['landing_page_nickname'], $row['page_is_the_campaigns']]
        );
        self::assertEqualsWithDelta(0.25, (float) $row['click_cpc'], 1e-9);
        self::assertGreaterThan(0, (int) $row['aff_campaign_id_public']);
        self::assertSame((int) $row['tracker_id_public'], $made['tracker']['tracker_id_public']);
        self::assertStringStartsWith('https://lp.example/a?t202id=' . $row['tracker_id_public'], $made['link']['direct_url']);
    }

    public function testPartsNamedByIdAreJoinedAndNotMadeAgain(): void
    {
        $network = self::category();
        $campaign = self::campaign($network);
        $page = self::page($campaign);
        $account = self::insert('202_ppc_accounts', 'user_id = ' . self::ME . ', ppc_network_id = ' . self::$source . ", ppc_account_name = 'a', ppc_account_time = 0");
        $before = self::counts();

        $body = ['aff_network' => $network, 'ppc_account' => $account, 'campaign' => (string) $campaign, 'landing_page' => $page];
        $made = $this->setUpCampaign($body);

        self::assertSame(['tracker'], $made['created']);
        self::assertSame(['campaigns', 'trackers'], CampaignsController::setupAreas($body), 'nothing is asked of a part that is only named');
        self::assertSame(['aff_campaign_id' => $campaign], $made['campaign'], 'a part named by id is answered by the id');
        self::assertSame([$campaign, $account, $page], [$made['tracker']['aff_campaign_id'], $made['tracker']['ppc_account_id'], $made['tracker']['landing_page_id']]);
        self::assertSame(array_merge($before, ['202_trackers' => 1]), self::counts());
    }

    public function testADirectLinkNeedsNoAccountOrLandingPage(): void
    {
        $made = $this->setUpCampaign(['campaign' => self::campaign(self::category())]);

        self::assertNull($made['landing_page']);
        self::assertNull($made['ppc_account']);
        self::assertStringContainsString('track.example/tracking202/redirect/dl.php?t202id=' . $made['tracker']['tracker_id_public'], $made['link']['direct_url']);
    }

    /** @return array<string, array{string}> */
    public static function tables(): array
    {
        return ['category' => ['202_aff_networks'], 'traffic source' => ['202_ppc_networks'], 'traffic source variable' => ['202_ppc_network_variables'],
            'account' => ['202_ppc_accounts'], 'campaign' => ['202_aff_campaigns'],
            'landing page' => ['202_landing_pages'], 'tracker' => ['202_trackers']];
    }

    /** @dataProvider tables */
    public function testAFailureInAnyPartLeavesNothing(string $table): void
    {
        $before = self::counts();
        $changes = array_map(self::changes(...), self::ENTITIES);
        $body = self::allNew();
        unset($body['ppc_account']['ppc_network_id']);
        $body['ppc_network'] = ['ppc_network_name' => 'New source', 'variables' => [['name' => 'Ad', 'parameter' => 'ad', 'placeholder' => '{ad}']]];
        self::$db->query("CREATE TRIGGER setup_fails AFTER INSERT ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'planted'");
        try {
            $this->setUpCampaign($body);
            self::fail("a failed insert into $table was answered as a setup");
        } catch (\mysqli_sql_exception $e) {
            self::assertSame('planted', $e->getMessage());
            self::assertSame($before, self::counts());
        } finally {
            self::$db->query('DROP TRIGGER IF EXISTS setup_fails');
        }
        self::assertSame($changes, array_map(self::changes(...), self::ENTITIES), 'and no change record');
        self::assertCount(6, $this->setUpCampaign($body)['created'], 'and the same request then makes all six');
    }

    /** @return list<array<string, mixed>> the change feed of one kind of record */
    private static function changes(string $entity): array
    {
        return ServerStateStore::forInstall(self::$db)->listChanges($entity, null, 500, 3600)['data'];
    }

    public function testADryRunAnswersWhatWouldBeMadeAndStoresNothing(): void
    {
        $before = self::counts();
        $preview = $this->setUpCampaign(self::allNew(), dryRun: true);
        self::assertSame($before, self::counts());
        self::assertSame([true, 'setup', 'campaigns', null], [$preview['dry_run'], $preview['action'], $preview['resource'], $preview['link']]);
        self::assertSame(['aff_network', 'ppc_account', 'campaign', 'landing_page', 'tracker'], $preview['would_create']);
        self::assertArrayNotHasKey('created', $preview);
        self::assertSame([null, null, null, null, null], [$preview['aff_network']['aff_network_id'], $preview['campaign']['aff_campaign_id'],
            $preview['campaign']['aff_network_id'], $preview['tracker']['landing_page_id'], $preview['tracker']['tracker_id_public']]);

        $made = $this->setUpCampaign(self::allNew());
        foreach ($preview['would_create'] as $part) {
            foreach ($preview[$part] as $field => $value) {
                if ($value !== null && !str_ends_with($field, '_time')) {
                    self::assertSame($made[$part][$field], $value, "$part.$field");
                }
            }
        }
    }

    public function testADryRunRefusesWhatTheSetupWould(): void
    {
        $body = self::allNew();
        $body['landing_page']['landing_page_nickname'] = str_repeat('x', 51);
        $this->expectRefusal($body, 'landing_page.landing_page_nickname', dryRun: true);
        $this->expectRefusal($body, 'landing_page.landing_page_nickname');
    }

    /** @param array<string, mixed> $body */
    private function expectRefusal(array $body, string $field, bool $dryRun = false, string $says = ''): void
    {
        $before = self::counts();
        try {
            $this->setUpCampaign($body, $dryRun);
            self::fail('Accepted ' . json_encode($body));
        } catch (ValidationException $e) {
            self::assertSame([$field], array_keys($e->getFieldErrors()), json_encode($e->getFieldErrors()));
            self::assertStringContainsString($says, $e->getFieldErrors()[$field]);
        }
        self::assertSame($before, self::counts(), 'and nothing is left of the parts before it');
    }

    public function testEveryIdMustBeALiveRecordOfTheAccounts(): void
    {
        $mine = self::category();
        $theirs = self::category(self::OTHER);
        $theirCampaign = self::campaign($theirs, self::OTHER);
        $new = self::allNew();
        $this->expectRefusal(['aff_network' => $theirs] + $new, 'aff_network');
        $this->expectRefusal(['campaign' => $theirCampaign], 'campaign');
        $campaign = self::campaign($mine);
        $this->expectRefusal(['campaign' => $campaign, 'landing_page' => self::page($campaign, user: self::OTHER)], 'landing_page');
        $source = self::insert('202_ppc_networks', 'user_id = ' . self::OTHER . ", ppc_network_name = 't', ppc_network_time = 0");
        $account = self::insert('202_ppc_accounts', 'user_id = ' . self::OTHER . ", ppc_network_id = $source, ppc_account_name = 't', ppc_account_time = 0");
        $this->expectRefusal(['campaign' => $campaign, 'ppc_account' => $account], 'ppc_account');
        $this->expectRefusal(['campaign' => $campaign, 'ppc_account' => ['ppc_account_name' => 'x', 'ppc_network_id' => $source]], 'ppc_account.ppc_network_id');
        self::$db->query("UPDATE 202_aff_campaigns SET aff_campaign_deleted = 1 WHERE aff_campaign_id = $campaign");
        $this->expectRefusal(['campaign' => $campaign], 'campaign');
    }

    public function testPartsThatDoNotGoTogetherAreRefused(): void
    {
        $network = self::category();
        $campaign = self::campaign($network);
        $this->expectRefusal(['campaign' => $campaign, 'aff_network' => self::category()], 'aff_network');
        $this->expectRefusal(['campaign' => $campaign, 'aff_network' => ['aff_network_name' => 'x']], 'aff_network');
        $this->expectRefusal(['campaign' => $campaign, 'landing_page' => self::page(self::campaign($network))], 'landing_page');
        $this->expectRefusal(['campaign' => $campaign, 'landing_page' => self::page(0, type: 1)], 'landing_page', says: 'is advanced');
        $this->expectRefusal(['aff_network' => $network, 'landing_page' => self::page($campaign)] + self::allNew(), 'landing_page');
    }

    /**
     * @dataProvider bodies
     * @param array<string, mixed> $change
     */
    public function testABodyItCannotUseIsRefusedNamingTheField(array $change, string $field): void
    {
        $body = array_replace_recursive(self::allNew(), $change);
        $this->expectRefusal(array_filter($body, static fn (mixed $part): bool => $part !== 'gone'), $field);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function bodies(): array
    {
        return [
            'an unknown part' => [['offer' => 1], 'offer'],
            'an unknown field' => [['campaign' => ['name' => 'x']], 'campaign.name'],
            'no campaign' => [['campaign' => 'gone'], 'campaign'],
            'a new campaign with no category' => [['aff_network' => 'gone'], 'aff_network'],
            'a word for an id' => [['ppc_account' => 'mine'], 'ppc_account'],
            'an id of 0' => [['landing_page' => 0], 'landing_page'],
            'true for an id' => [['aff_network' => true], 'aff_network'],
            'an existing tracker' => [['tracker' => 4], 'tracker'],
            'a link the setup fills in' => [['campaign' => ['aff_network_id' => 4]], 'campaign.aff_network_id'],
            'a redirector' => [['tracker' => ['rotator_id' => 4]], 'tracker.rotator_id'],
            'an advanced page' => [['landing_page' => ['landing_page_type' => 1]], 'landing_page.landing_page_type'],
            'two costs' => [['tracker' => ['click_cpa' => 1]], 'tracker.click_cpa'],
        ];
    }

    public function testEachPartsChangeIsRecordedUnderItsOwnNameAfterTheCommit(): void
    {
        $before = array_map(self::changes(...), self::ENTITIES);
        $made = $this->setUpCampaign(self::allNew());
        foreach (self::ENTITIES as $i => $entity) {
            $added = array_slice(self::changes($entity), count($before[$i]));
            self::assertCount(1, $added, $entity);
            self::assertStringContainsString((string) json_encode($made[$made['created'][$i]]['etag']), (string) json_encode($added[0]), $entity);
        }
    }
}
