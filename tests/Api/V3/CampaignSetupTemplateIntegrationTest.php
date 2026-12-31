<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\CampaignsController;
use Api\V3\Controllers\SetupTemplatesController;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\ServerStateStore;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Setup\SetupTemplates;

/**
 * `template` and the traffic source of POST /campaigns/setup, against a real
 * server: what a template fills in, what it leaves alone, and that a second
 * setup from it makes no second traffic source.
 *
 * @group integration
 */
final class CampaignSetupTemplateIntegrationTest extends TestCase
{
    private const int ME = 6051;
    private const int OTHER = 6052;
    private const array SERVER = ['HTTP_HOST' => 'track.example', 'SERVER_NAME' => 'track.example', 'HTTPS' => 'on', 'SERVER_PORT' => '443', 'SCRIPT_NAME' => '/api/v3/index.php'];
    private const array TABLES = ['202_aff_networks', '202_ppc_networks', '202_ppc_accounts', '202_aff_campaigns', '202_landing_pages', '202_trackers', '202_postback_auth', '202_users'];

    private static ?\mysqli $db = null;
    private string $stateDir = '';

    private static function connect(): \mysqli
    {
        return new \mysqli((string) getenv('P202_TEST_DB_HOST'), (string) getenv('P202_TEST_DB_USER'), (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
    }

    public static function setUpBeforeClass(): void
    {
        if ((string) getenv('P202_TEST_DB_HOST') === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        self::$db = self::connect();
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

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        $this->stateDir = sys_get_temp_dir() . '/p202-setup-template-it-' . bin2hex(random_bytes(4));
        mkdir($this->stateDir, 0700, true);
        putenv('P202_SERVER_STATE_DIR=' . $this->stateDir);
        self::cleanUp();
        self::insert('202_users', 'user_id = ' . self::ME . ", user_name = 'setup6051', user_email = 's6051@x.test', user_pass = 'x', user_timezone = 'UTC', user_time_register = 1");
    }

    protected function tearDown(): void
    {
        putenv('P202_SERVER_STATE_DIR');
        \Tests\Support\ScratchDir::remove($this->stateDir);
    }

    private static function cleanUp(): void
    {
        $ours = 'user_id IN (' . self::ME . ', ' . self::OTHER . ')';
        self::$db->query("DELETE v FROM 202_ppc_network_variables v JOIN 202_ppc_networks n ON n.ppc_network_id = v.ppc_network_id WHERE n.$ours");
        foreach (self::TABLES as $table) {
            self::$db->query("DELETE FROM $table WHERE $ours");
        }
    }

    private static function insert(string $table, string $set): int
    {
        self::$db->query("INSERT INTO $table SET $set");

        return (int) self::$db->insert_id;
    }

    private static function source(string $name, int $user = self::ME): int
    {
        return self::insert('202_ppc_networks', "user_id = $user, ppc_network_name = '$name', ppc_network_time = 0");
    }

    private static function account(int $source, int $user = self::ME): int
    {
        return self::insert('202_ppc_accounts', "user_id = $user, ppc_network_id = $source, ppc_account_name = 'mine', ppc_account_time = 0");
    }

    /** @return array<string, int> */
    private static function counts(): array
    {
        $counts = [];
        foreach (array_diff(self::TABLES, ['202_postback_auth']) as $table) {
            $counts[$table] = (int) self::$db->query("SELECT COUNT(*) FROM $table WHERE user_id = " . self::ME)->fetch_row()[0];
        }

        return $counts;
    }

    /** @return array<string, mixed> */
    private static function body(string $source = 'taboola', string $network = 'clickbank', string $url = 'https://hop.clickbank.net/?affiliate=me&vendor=you'): array
    {
        return ['template' => ['source' => $source, 'network' => $network],
            'campaign' => ['aff_campaign_name' => 'Offer', 'aff_campaign_url' => $url, 'aff_campaign_payout' => 40]];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function setUpCampaign(array $body, bool $dryRun = false): array
    {
        return (new CampaignsController(self::$db, self::ME))->setup($body, $dryRun, self::SERVER)['data'];
    }

    /** @param array<string, mixed> $body */
    private function expectRefusal(array $body, string $field, string $says = ''): void
    {
        $before = self::counts();
        try {
            $this->setUpCampaign($body);
            self::fail('Accepted ' . json_encode($body));
        } catch (ValidationException $e) {
            self::assertSame([$field], array_keys($e->getFieldErrors()), (string) json_encode($e->getFieldErrors()));
            self::assertStringContainsString($says, $e->getFieldErrors()[$field]);
        }
        self::assertSame($before, self::counts());
    }

    public function testATemplateMakesTheSourceTheCategoryAndALinkWithTheTokens(): void
    {
        $made = $this->setUpCampaign(self::body());

        self::assertSame(['aff_network', 'ppc_network', 'ppc_account', 'campaign', 'tracker'], $made['created']);
        self::assertSame([], $made['reused']);
        self::assertSame(['ClickBank', 'Taboola', 'Taboola account'], [
            $made['aff_network']['aff_network_name'], $made['ppc_network']['ppc_network_name'], $made['ppc_account']['ppc_account_name']]);
        self::assertSame('https://hop.clickbank.net/?affiliate=me&vendor=you&tid=[[subid]]', $made['campaign']['aff_campaign_url']);
        self::assertStringEndsWith(
            '&campaign_id={campaign_id}&item_id={campaign_item_id}&site_id={site_id}&site={site}&t202kw=',
            $made['link']['direct_url']
        );
        self::assertSame(['source' => 'taboola', 'network' => 'clickbank', 'missing_variables' => [], 'warnings' => []], $made['template']);
        $stored = self::$db->query('SELECT parameter, placeholder FROM 202_ppc_network_variables WHERE deleted = 0 AND ppc_network_id = '
            . $made['ppc_network']['ppc_network_id'] . ' ORDER BY ppc_variable_id')->fetch_all();
        self::assertSame(
            array_map(static fn (array $v): array => [$v['parameter'], $v['placeholder']], SetupTemplates::sources()['taboola']['variables']),
            $stored
        );
        self::assertSame($stored, array_map(static fn (array $v): array => [$v['parameter'], $v['placeholder']], $made['ppc_network']['variables']));
        self::assertCount(1, ServerStateStore::forInstall(self::$db)->listChanges('ppc-networks', null, 500, 3600)['data'], 'the new source is in the change feed');
    }

    /** Every pair, whole: the link carries the source's tokens and the offer the network's parameter. */
    public function testEveryPairMakesALinkAndAnOfferUrl(): void
    {
        foreach (SetupTemplates::sources() as $source => $from) {
            foreach (SetupTemplates::networks() as $network => $to) {
                $made = $this->setUpCampaign(self::body($source, $network, 'https://o.example/x' . ($to['click_id_parameter'] === null ? '?sub1=[[subid]]' : '')));
                foreach ($from['variables'] as $variable) {
                    self::assertStringContainsString("&{$variable['parameter']}={$variable['placeholder']}", $made['link']['direct_url'], "$source, $network");
                }
                self::assertSame('https://o.example/x?' . ($to['click_id_parameter'] ?? 'sub1') . '=[[subid]]', $made['campaign']['aff_campaign_url'], "$source, $network");
                self::assertSame([], $made['template']['warnings'], "$source, $network");
            }
        }
        self::assertSame(count(SetupTemplates::sources()), self::counts()['202_ppc_networks'], 'one traffic source each, whatever the network');
        self::assertSame(count(SetupTemplates::networks()), self::counts()['202_aff_networks']);
    }

    public function testASecondSetupUsesTheSourceTheFirstMade(): void
    {
        $first = $this->setUpCampaign(self::body());
        $second = $this->setUpCampaign(self::body());

        self::assertSame(['campaign', 'tracker'], $second['created']);
        self::assertSame(['aff_network', 'ppc_network', 'ppc_account'], $second['reused']);
        self::assertSame($first['ppc_network']['ppc_network_id'], $second['ppc_network']['ppc_network_id']);
        self::assertSame($first['ppc_account']['ppc_account_id'], $second['tracker']['ppc_account_id']);
        self::assertSame([], $second['template']['warnings']);
        self::assertSame([1, 1, 1], array_values(array_intersect_key(self::counts(), array_flip(['202_aff_networks', '202_ppc_networks', '202_ppc_accounts']))));
    }

    public function testAnExistingSourceOfTheNameIsUsedUnchangedAndWhatItLacksIsSaid(): void
    {
        $source = self::source('taboola');
        $account = self::account($source);
        self::source('Taboola', self::OTHER);
        $removed = self::source('Taboola');
        self::$db->query("UPDATE 202_ppc_networks SET ppc_network_deleted = 1 WHERE ppc_network_id = $removed");
        self::insert('202_ppc_network_variables', "ppc_network_id = $source, name = 'c', parameter = 'cid', placeholder = '{campaign_id}'");
        self::insert('202_ppc_network_variables', "ppc_network_id = $source, name = 's', parameter = 'site', placeholder = '{site}', deleted = 1");

        $made = $this->setUpCampaign(self::body());

        self::assertSame(['ppc_network_id' => $source], $made['ppc_network']);
        self::assertSame(['ppc_account_id' => $account], $made['ppc_account']);
        self::assertSame(['item_id', 'site_id', 'site'], array_column($made['template']['missing_variables'], 'parameter'));
        self::assertStringContainsString("POST /ppc-networks/$source/variables", $made['template']['warnings'][0]);
        self::assertStringEndsWith('&cid={campaign_id}&t202kw=', $made['link']['direct_url']);
        self::assertSame(1, (int) self::$db->query("SELECT COUNT(*) FROM 202_ppc_network_variables WHERE deleted = 0 AND ppc_network_id = $source")->fetch_row()[0]);
    }

    public function testTwoSourcesOrTwoAccountsLeaveTheChoiceToTheCaller(): void
    {
        $a = self::source('Taboola');
        self::account($a);
        self::account($a);
        $this->expectRefusal(self::body(), 'ppc_account', 'more than one account on this traffic source');
        $b = self::source('Taboola');
        $this->expectRefusal(self::body(), 'ppc_network', "ppc_network_id $a, $b");
        $this->expectRefusal(['ppc_network' => $a] + self::body(), 'ppc_account', 'more than one');
        self::assertSame(['ppc_network' => $b], array_map(static fn (array $part): int => $part['ppc_network_id'],
            array_intersect_key($this->setUpCampaign(['ppc_network' => $b] + self::body()), ['ppc_network' => 1])));
    }

    public function testASourceTheCallerNamesIsNotMadeTwice(): void
    {
        $source = self::source('My source');
        $body = self::body();
        $body['ppc_network'] = ['ppc_network_name' => 'My source'];
        $this->expectRefusal($body, 'ppc_network', "ppc_network_id $source");
        unset($body['template']);
        $this->expectRefusal(['ppc_account' => ['ppc_account_name' => 'a'], 'aff_network' => ['aff_network_name' => 'c']] + $body, 'ppc_network', 'already');
        // The template's own name with variables of the caller's: the source there has others.
        self::source('Taboola');
        $this->expectRefusal(['ppc_network' => ['variables' => []]] + self::body(), 'ppc_network', 'already');
    }

    public function testWhatTheRequestSendsWins(): void
    {
        $category = self::insert('202_aff_networks', 'user_id = ' . self::ME . ", aff_network_name = 'c', aff_network_time = 0");
        $body = self::body(url: 'https://hop.clickbank.net/?tid=abc');
        $body['aff_network'] = $category;
        $body['ppc_network'] = ['ppc_network_name' => 'Native', 'variables' => [['name' => 'Site', 'parameter' => 'c1', 'placeholder' => '{site}']]];
        $body['ppc_account'] = ['ppc_account_name' => 'Buyer 2'];
        $made = $this->setUpCampaign($body);

        self::assertSame(['ppc_network', 'ppc_account', 'campaign', 'tracker'], $made['created']);
        self::assertSame(['Native', 'Buyer 2', $category], [$made['ppc_network']['ppc_network_name'], $made['ppc_account']['ppc_account_name'], $made['campaign']['aff_network_id']]);
        self::assertSame($made['ppc_network']['ppc_network_id'], $made['ppc_account']['ppc_network_id']);
        self::assertSame(['c1'], array_column($made['ppc_network']['variables'], 'parameter'));
        self::assertSame('https://hop.clickbank.net/?tid=abc', $made['campaign']['aff_campaign_url']);
        self::assertCount(1, $made['template']['warnings']);
        self::assertStringContainsString('put [[subid]] in tid', $made['template']['warnings'][0]);

        // An account names its source: none is made for it.
        $again = $this->setUpCampaign(['ppc_account' => $made['ppc_account']['ppc_account_id']] + self::body());
        self::assertNull($again['ppc_network']);
        self::assertCount(3, $again['template']['missing_variables']);
        $own = $this->setUpCampaign(['ppc_account' => ['ppc_account_name' => 'x', 'ppc_network_id' => $made['ppc_network']['ppc_network_id']]] + self::body());
        self::assertSame([null, $made['ppc_network']['ppc_network_id']], [$own['ppc_network'], $own['ppc_account']['ppc_network_id']]);
        self::assertSame(1, self::counts()['202_ppc_networks']);
    }

    public function testAnExistingCampaignKeepsItsUrlAndIsWarnedOf(): void
    {
        $category = self::insert('202_aff_networks', 'user_id = ' . self::ME . ", aff_network_name = 'c', aff_network_time = 0");
        $campaign = self::insert('202_aff_campaigns', 'user_id = ' . self::ME . ", aff_network_id = $category, aff_campaign_name = 'o',"
            . " aff_campaign_url = 'https://o.example/?s1=[[subid]]', aff_campaign_payout = 1, aff_campaign_foreign_payout = 0, aff_campaign_time = 0");
        $made = $this->setUpCampaign(['template' => ['network' => 'clickbank'], 'campaign' => $campaign]);
        self::assertSame(['tracker'], $made['created']);
        self::assertCount(1, $made['template']['warnings']);
        self::assertSame('https://o.example/?s1=[[subid]]', self::$db->query("SELECT aff_campaign_url FROM 202_aff_campaigns WHERE aff_campaign_id = $campaign")->fetch_row()[0]);
        self::assertSame([], $this->setUpCampaign(['template' => ['network' => 'affise'], 'campaign' => $campaign])['template']['warnings']);
    }

    /**
     * @dataProvider refused
     * @param array<string, mixed> $change
     */
    public function testABodyATemplateCannotUseIsRefusedByField(array $change, string $field, string $says): void
    {
        $this->expectRefusal(array_replace(self::body(), $change), $field, $says);
    }

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public static function refused(): array
    {
        $variable = ['name' => 'x', 'parameter' => 'x', 'placeholder' => '{x}'];

        return [
            'an unknown source' => [['template' => ['source' => 'facebok', 'network' => 'clickbank']], 'template.source', 'google, meta, tiktok'],
            'an unknown network' => [['template' => ['network' => 'digistore24']], 'template.network', 'clickbank, everflow'],
            'a list for a name' => [['template' => ['source' => ['google']]], 'template.source', 'no such template'],
            'an unknown side' => [['template' => ['platform' => 'google']], 'template.platform', 'not a field'],
            'neither side' => [['template' => []], 'template', 'Name a source'],
            'a word for the template' => [['template' => 'google'], 'template', 'object'],
            'a network whose parameter is not known' => [['template' => ['network' => 'affise']], 'campaign.aff_campaign_url', 'ask your network'],
            'a variable that breaks the link' => [['ppc_network' => ['variables' => [$variable, ['parameter' => 'a&b'] + $variable]]], 'ppc_network.variables.1.parameter', '&'],
            'a variable with an unknown field' => [['ppc_network' => ['variables' => [['value' => 1] + $variable]]], 'ppc_network.variables.0.value', 'not a field'],
            'too many variables' => [['ppc_network' => ['variables' => array_fill(0, 51, $variable)]], 'ppc_network.variables', 'At most 50'],
            'variables on another part' => [['ppc_account' => ['ppc_account_name' => 'x', 'variables' => []]], 'ppc_account.variables', 'not a field'],
            'a source for a new account twice' => [['ppc_network' => ['ppc_network_name' => 'n'], 'ppc_account' => ['ppc_account_name' => 'x', 'ppc_network_id' => 1]], 'ppc_account.ppc_network_id', 'Leave this out'],
            'a new source beside an account' => [['ppc_network' => ['ppc_network_name' => 'n'], 'ppc_account' => 4], 'ppc_network', 'has its traffic source'],
            'a source and no account' => [['template' => ['network' => 'clickbank'], 'ppc_network' => 4], 'ppc_account', 'Required with a traffic source'],
        ];
    }

    public function testASourceAndAnAccountNamedByIdMustBelongTogetherAndToTheAccount(): void
    {
        $mine = self::source('a');
        $account = self::account($mine);
        $this->expectRefusal(['ppc_network' => self::source('b'), 'ppc_account' => $account] + self::body(), 'ppc_account', "on traffic source $mine");
        $theirs = self::source('t', self::OTHER);
        $this->expectRefusal(['ppc_network' => $theirs] + self::body(), 'ppc_network', 'not one of yours');
    }

    public function testADryRunFillsInTheTemplateAndStoresNothing(): void
    {
        $before = self::counts();
        $preview = $this->setUpCampaign(self::body(), dryRun: true);
        self::assertSame($before, self::counts());
        self::assertSame(0, (int) self::$db->query("SELECT COUNT(*) FROM 202_ppc_network_variables v LEFT JOIN 202_ppc_networks n USING (ppc_network_id) WHERE n.ppc_network_id IS NULL")->fetch_row()[0]);
        self::assertSame(['aff_network', 'ppc_network', 'ppc_account', 'campaign', 'tracker'], $preview['would_create']);
        self::assertSame([null, null, null], [$preview['ppc_network']['ppc_network_id'], $preview['ppc_account']['ppc_network_id'], $preview['ppc_network']['variables'][0]['ppc_variable_id']]);
        self::assertStringEndsWith('tid=[[subid]]', $preview['campaign']['aff_campaign_url']);

        $source = $this->setUpCampaign(self::body())['ppc_network']['ppc_network_id'];
        self::assertSame($source, $this->setUpCampaign(self::body(), dryRun: true)['ppc_network']['ppc_network_id'], 'an id there is already is shown');
    }

    public function testAreasAreAskedForWhatATemplateMayMake(): void
    {
        self::assertSame(['campaigns', 'aff-networks', 'ppc-networks', 'ppc-accounts', 'trackers'], CampaignsController::setupAreas(self::body()));
        self::assertSame(['campaigns', 'trackers'], CampaignsController::setupAreas(['aff_network' => 3, 'ppc_account' => 4] + self::body()));
    }

    /** Another request holds the account's setups back until it ends, then finds the source this one made. */
    public function testTwoSetupsAtOnceMakeOneSource(): void
    {
        $other = self::connect();
        $other->begin_transaction();
        $other->query('SELECT user_id FROM 202_users WHERE user_id = ' . self::ME . ' FOR UPDATE');
        self::$db->query('SET SESSION innodb_lock_wait_timeout = 1');
        $refused = null;
        try {
            $this->setUpCampaign(self::body());
        } catch (\Throwable $e) {
            $refused = $e;
        } finally {
            $other->rollback();
            $other->close();
            self::$db->query('SET SESSION innodb_lock_wait_timeout = 50');
        }
        self::assertNotNull($refused, 'a setup ran beside one that held the account');
        self::assertStringContainsString('Lock wait timeout', $refused->getMessage() . ' ' . $refused->getPrevious()?->getMessage());
        self::assertSame(0, self::counts()['202_ppc_networks']);
        self::assertContains('ppc_network', $this->setUpCampaign(self::body())['created']);
    }

    public function testThePostbackUrlIsTheNetworksWithTheAccountsToken(): void
    {
        $templates = new SetupTemplatesController(self::$db, self::ME);
        $answer = ['data' => $this->setUpCampaign(self::body())];

        $withheld = $templates->withPostback($answer, 'why', self::SERVER)['data']['postback'];
        $bare = 'https://track.example/tracking202/static/gpb.php?amount={affiliate_earnings}&subid={tid}&txid={receipt_id}';
        self::assertSame([$bare, 'why'], [$withheld['url'], $withheld['incomplete']]);
        $skipped = $templates->withPostback($answer, null, self::SERVER + ['HTTP_X_P202_SKIP_INITIALIZATION' => '1'])['data']['postback'];
        self::assertSame($bare, $skipped['url']);
        self::assertStringContainsString('skipped initialization', (string) $skipped['incomplete']);
        self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_postback_auth WHERE user_id = ' . self::ME)->fetch_row()[0], 'and no token is made for a caller who may not have it, or a lookup that asks for none');

        $whole = $templates->withPostback($answer, null, self::SERVER)['data']['postback'];
        self::assertMatchesRegularExpression('#^' . preg_quote($bare, '#') . '&p202_token=[0-9a-f]{32}$#', $whole['url']);
        self::assertNull($whole['incomplete']);
        $listed = $templates->list([], true, self::SERVER)['data'];
        self::assertSame($whole['url'], array_column($listed['networks'], 'postback_url', 'key')['clickbank']);
        self::assertStringNotContainsString('p202_token=', (string) json_encode($templates->list([], false, self::SERVER)));

        $none = $templates->withPostback(['data' => $this->setUpCampaign(['template' => ['source' => 'taboola'], 'aff_network' => ['aff_network_name' => 'x']] + self::body())], null, self::SERVER);
        self::assertNull($none['data']['postback']);
    }
}
