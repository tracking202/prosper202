<?php

declare(strict_types=1);

namespace Tests\Install;

use PHPUnit\Framework\TestCase;
use Prosper202\Whmcs\Client;
use Prosper202\Whmcs\Refused;
use Prosper202\Whmcs\Whmcs;
use Tests\Support\ScratchDir;
use WHMCS\Database\Capsule;
use WHMCS\Service\Addon;

/**
 * The WHMCS module (build/whmcs) from its own entry points, with stand-ins for WHMCS and for the partner API, which it
 * calls
 * over HTTP. It has not run in a real WHMCS.
 */
final class WhmcsModuleTest extends TestCase
{
    private const DEPLOYMENT = 'dep_00000000000000000000000000000001';
    private const HOST = 'hst_0123456789abcdef0123456789abcdef';

    private static string $directory = '';
    private static int $port = 0;
    /** @var resource|null */
    private static $server = null;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/whmcs/whmcs.php';
        require_once __DIR__ . '/../../build/whmcs/modules/servers/prosper202/hooks.php';
        self::$directory = sys_get_temp_dir() . '/p202-whmcs-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir(self::$directory, 0700));
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        self::$port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/../fixtures/whmcs/partner-api.php'],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'w'],
                2 => ['file', self::$directory . '/server.log', 'a'],
            ],
            $pipes,
            null,
            ['P202_API_STATE' => self::$directory . '/state.json'] + getenv()
        );
        self::assertIsResource($process);
        self::$server = $process;
        for ($i = 0; !($up = @fsockopen('127.0.0.1', self::$port)); $i++) {
            self::assertLessThan(100, $i, (string) file_get_contents(self::$directory . '/server.log'));
            usleep(50_000);
        }
        fclose($up);
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server, 9);
            proc_close(self::$server);
        }
        self::$server = null;
        ScratchDir::remove(self::$directory);
    }

    protected function setUp(): void
    {
        $pdo = Capsule::$pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE tblconfiguration (setting TEXT, value TEXT)');
        $pdo->exec('CREATE TABLE tblservers (
            id INTEGER PRIMARY KEY, name TEXT, hostname TEXT, secure TEXT, port TEXT, password TEXT, type TEXT
        )');
        $pdo->exec('CREATE TABLE tblhosting (
            id INTEGER PRIMARY KEY, userid INTEGER, server INTEGER, domain TEXT, username TEXT, domainstatus TEXT
        )');
        $pdo->exec('CREATE TABLE tblhostingaddons (
            id INTEGER PRIMARY KEY, hostingid INTEGER, server INTEGER, status TEXT
        )');
        $pdo->exec("INSERT INTO tblconfiguration VALUES ('SystemURL', 'https://Billing.example.com/whmcs/')");
        $pdo->exec(
            "INSERT INTO tblservers VALUES (1, 'Web 1', 'Web1.example.com', 'on', '', 'x', 'cpanel'),
                (2, 'Prosper202', '127.0.0.1', '', '"
            . self::$port
            . "', '"
            . strrev('p202p_test_secret')
            . "', 'prosper202')"
        );
        $pdo->exec("INSERT INTO tblhosting VALUES (71, 55, 1, 'Track.Customer.com', '', 'Pending')");
        $pdo->exec("INSERT INTO tblhostingaddons VALUES (4821, 71, 2, 'Pending')");
        $this->store(['hosts' => [
            [
                'host_id' => self::HOST,
                'label' => 'web1.example.com',
                'address' => null,
                'whm' => false,
                'status' => 'active',
            ],
            [
                'host_id' => 'hst_' . str_repeat('f', 32),
                'label' => 'web2.example.com',
                'address' => null,
                'whm' => true,
                'status' => 'active',
            ],
            [
                'host_id' => 'hst_' . str_repeat('e', 32),
                'label' => 'web1.example.com',
                'address' => null,
                'whm' => true,
                'status' => 'revoked',
            ],
        ], 'deployments' => [], 'keys' => [], 'calls' => [], 'looks' => [],
            'credentials' => ['p202p_test_secret' => [time() - 86400, time() + 89 * 86400]]]);
        Addon::$welcomed = \WhmcsStandIn::$activity = \WhmcsStandIn::$calls = [];
    }

    protected function tearDown(): void
    {
        $logged = implode("\n", array_merge(\WhmcsStandIn::$calls, \WhmcsStandIn::$activity));
        foreach (array_keys($this->api()['credentials']) as $credential) {
            self::assertStringNotContainsString($credential, $logged, 'the credential is in a log');
        }
        Capsule::$pdo = null;
    }

    private function api(): array
    {
        return json_decode((string) file_get_contents(self::$directory . '/state.json'), true, 32, JSON_THROW_ON_ERROR);
    }

    private function store(array $state): void
    {
        file_put_contents(self::$directory . '/state.json', json_encode($state, JSON_THROW_ON_ERROR));
    }

    /** What happens on the server's side. */
    private function deployment(array $change): void
    {
        $state = $this->api();
        $state['deployments'][array_key_last($state['deployments'])] = $change + end($state['deployments']);
        $this->store($state);
    }

    private function service(string $status, string $username = 'customer129'): void
    {
        Capsule::$pdo?->exec("UPDATE tblhosting SET domainstatus = '$status', username = '$username' WHERE id = 71");
    }

    private function addon(string $status): void
    {
        Capsule::$pdo?->exec("UPDATE tblhostingaddons SET status = '$status' WHERE id = 4821");
    }

    private function statusOf(): string
    {
        return (string) Capsule::$pdo?->query('SELECT status FROM tblhostingaddons WHERE id = 4821')->fetchColumn();
    }

    private function cron(): void
    {
        (\WhmcsStandIn::$hooks['AfterCronJob'])();
    }

    private function create(): string
    {
        return Addon::run(4821, 'CreateAccount', 'Active');
    }

    private function running(): void
    {
        $this->service('Active');
        $this->create();
        $this->deployment(['state' => 'active', 'url' => 'https://track.customer.com/p202']);
        $this->cron();
        self::assertSame('Active', $this->statusOf());
    }

    /** @return list<string> */
    private function made(): array
    {
        return array_values(array_filter(
            $this->api()['calls'],
            static fn (string $call): bool => str_starts_with($call, 'POST')
        ));
    }

    public function testTheInstallIsAskedForWhenTheAccountIsThereAndTheAddonIsActiveWhenItRuns(): void
    {
        $first = $this->create();
        self::assertStringContainsString(
            'Not finished yet: waiting: the cPanel account is not there yet (its service is Pending)',
            $first
        );
        $this->cron();
        self::assertSame([], $this->api()['calls'], 'nothing is asked for before the account is there');

        $this->service('Active');
        $this->cron();
        self::assertSame(['POST /v1/deployments'], $this->made());
        $is = $this->api()['deployments'][self::DEPLOYMENT];
        self::assertSame([
            'whmcs:billing.example.com/whmcs:addon:4821', 'whmcs:billing.example.com/whmcs:addon:4821',
            self::HOST, 'track.customer.com',
            'partner-standard', 'customer129', 'p202',
        ], [
            $is['external_ref'],
            $is['customer_ref'],
            $is['host_id'],
            $is['tracking_domain'],
            $is['plan_code'],
            $is['cpanel_username'],
            $is['folder'],
        ]);

        foreach (['requested', 'provisioning', 'verifying'] as $state) {
            $this->deployment(['state' => $state]);
            $this->cron();
            self::assertSame('Pending', $this->statusOf(), $state);
            self::assertStringStartsWith('Not finished yet: ', $this->create());
            self::assertSame(['Pending', []], [$this->statusOf(), Addon::$welcomed], $state);
        }
        $this->deployment(['state' => 'active', 'url' => 'https://track.customer.com/p202']);
        $this->cron();
        $this->cron();
        self::assertSame(['Active', [4821]], [$this->statusOf(), Addon::$welcomed], 'once');
        self::assertCount(1, $this->made());
        $calls = count($this->api()['calls']);
        $this->cron();
        self::assertCount($calls, $this->api()['calls'], 'one that runs is not read again and again');
    }

    public function testARequestWhoseAnswerWasLostIsTheSameRequestAgain(): void
    {
        $this->service('Active');
        $this->store(['lose' => 'POST'] + $this->api());
        self::assertStringContainsString('did not give a usable answer', $this->create());
        self::assertCount(1, $this->api()['deployments']);
        // What it would now be written with is another domain.
        Capsule::$pdo?->exec("UPDATE tblhosting SET domain = 'other.customer.com'");
        self::assertStringContainsString('the server has been asked', $this->create());
        self::assertSame(['track.customer.com'], array_column($this->api()['deployments'], 'tracking_domain'));
    }

    public function testAnOrderEndedWhileItsAnswerWasLostIsEndedAtProsper202Too(): void
    {
        $this->service('Active');
        $this->store(['lose' => 'POST'] + $this->api());
        $this->create();
        $this->service('Terminated');
        self::assertSame('success', Addon::run(4821, 'TerminateAccount', 'Terminated'));
        self::assertSame(['terminated'], array_column($this->api()['deployments'], 'state'));
    }

    public function testAnInstallThatStoppedSaysWhyAndCreateHasItDoneAgain(): void
    {
        $this->service('Active');
        $this->create();
        $this->deployment(['state' => 'provisioning', 'last_error' => 'the folder p202 is there already']);
        $this->cron();
        $this->cron();
        self::assertSame(
            [
                'Prosper202: add-on 4821: the server is installing Prosper202, and it stopped: '
                    . 'the folder p202 is there already',
            ],
            \WhmcsStandIn::$activity,
            'said once'
        );
        self::assertNotContains(
            'POST /v1/deployments/' . self::DEPLOYMENT . '/retry',
            $this->made(),
            'and not tried again by itself'
        );
        self::assertStringContainsString('Not finished yet: the server is installing Prosper202.', $this->create());
        self::assertContains('POST /v1/deployments/' . self::DEPLOYMENT . '/retry', $this->made());
    }

    public function testTheHostIsTheCpanelServerByItsNameAndNoOther(): void
    {
        $this->service('Active');
        foreach (
            ["UPDATE tblservers SET hostname = 'web9.example.com', name = 'Web 9' WHERE id = 1"
                => 'None of your Prosper202 hosts is called web9.example.com',
            'UPDATE tblhosting SET server = 0' => 'The cPanel service has no server in WHMCS'] as $sql => $said
        ) {
            Capsule::$pdo?->exec($sql);
            self::assertStringContainsString($said, $this->create());
        }
        self::assertSame([], $this->made());
        $answer = Addon::run(4821, 'CreateAccount', 'Active', ['configoption1' => self::HOST]);
        self::assertStringContainsString('the server has been asked', $answer, 'unless it is set on the add-on');
    }

    public function testWhatProsper202RefusedIsSaidAndAskedAnewOnceItIsPutRight(): void
    {
        $this->service('Active');
        Capsule::$pdo?->exec("UPDATE tblhosting SET domain = 'nodomain'");
        self::assertSame('Prosper202 answered: tracking_domain must be a lower-case domain name.', $this->create());
        self::assertSame(
            'Prosper202 answered: tracking_domain must be a lower-case domain name.',
            Addon::run(4821, 'AdminServicesTabFields')['Prosper202']
        );
        Capsule::$pdo?->exec("UPDATE tblhosting SET domain = 'track.customer.com'");
        $this->cron();
        self::assertSame(['requested'], array_column($this->api()['deployments'], 'state'));
    }

    public function testSuspendUnsuspendAndTerminateFollowTheAddon(): void
    {
        $this->running();
        foreach (
            [
            ['SuspendAccount', 'Suspended', 'suspended'],
            ['UnsuspendAccount', 'Active', 'active'],
            ['TerminateAccount', 'Terminated', 'terminated'],
            ] as [$action, $status, $state]
        ) {
            self::assertSame('success', Addon::run(4821, $action, $status));
            self::assertSame('success', Addon::run(4821, $action, $status), 'again changes nothing');
            self::assertSame([$state], array_column($this->api()['deployments'], 'state'));
            $made = $this->made();
            $this->cron();
            self::assertSame($made, $this->made(), 'and the cron job has nothing to add');
        }
        self::assertCount(4, $this->made());
    }

    public function testAnOrderAgainAfterItsEndIsANewInstallOfTheSameCustomer(): void
    {
        $this->running();
        Addon::run(4821, 'TerminateAccount', 'Terminated');
        $this->addon('Pending');
        self::assertStringContainsString('Not finished yet', $this->create());
        self::assertSame(
            ['whmcs:billing.example.com/whmcs:addon:4821', 'whmcs:billing.example.com/whmcs:addon:4821:2'],
            array_column($this->api()['deployments'], 'external_ref')
        );
        self::assertCount(1, array_unique(array_column($this->api()['deployments'], 'customer_ref')));

        $this->deployment(['state' => 'terminated']);
        $this->service('Pending');
        $this->create();
        $this->service('Active');
        $this->cron();
        self::assertCount(3, $this->api()['deployments'], 'also when its account had to be waited for');
    }

    public function testAnOrderEndedBeforeAnythingWasAskedForAndPlacedAgainIsFollowed(): void
    {
        $this->create();
        self::assertSame('success', Addon::run(4821, 'TerminateAccount', 'Terminated'));
        $this->addon('Pending');
        $this->create();
        $this->service('Active');
        $this->cron();
        self::assertSame(['requested'], array_column($this->api()['deployments'], 'state'));
    }

    public function testAChangeTheServerCouldNotMakeIsSaidOnce(): void
    {
        $this->running();
        foreach (
            [
            'SuspendAccount' => 'suspended',
            'UnsuspendAccount' => 'active',
            'TerminateAccount' => 'terminated',
            ] as $action => $state
        ) {
            \WhmcsStandIn::$activity = [];
            Addon::run(
                4821,
                $action,
                ['suspended' => 'Suspended', 'active' => 'Active', 'terminated' => 'Terminated'][$state]
            );
            $this->deployment(['last_error' => 'the disk is full']);
            for ($i = 0; $i < 3; $i++) {
                $this->cron();
                Capsule::$pdo?->exec('UPDATE mod_prosper202_installs SET checked_at = checked_at - 3601');
            }
            self::assertSame(
                [
                    "Prosper202: add-on 4821: Prosper202 is $state, but its server could not do the last thing "
                        . 'it was asked: the disk is full',
                ],
                \WhmcsStandIn::$activity
            );
            $this->deployment(['last_error' => null]);
        }
    }

    public function testAServiceStoppedInWhmcsStopsItAndItsReturnUndoesThatAndNothingElse(): void
    {
        $this->running();
        foreach (['Suspended', 'Cancelled', 'Fraud'] as $status) {
            $this->service($status);
            $this->cron();
            self::assertSame(['suspended'], array_column($this->api()['deployments'], 'state'), $status);
            $this->service('Active');
            $this->cron();
            self::assertSame(['active'], array_column($this->api()['deployments'], 'state'));
        }
        self::assertSame([4821], Addon::$welcomed, 'its return is no new order');
        // Suspended by hand: the service's return is not a reason to resume it.
        Addon::run(4821, 'SuspendAccount');
        $this->service('Suspended');
        $this->cron();
        $this->service('Active');
        Capsule::$pdo?->exec('UPDATE mod_prosper202_installs SET checked_at = 0');
        $this->cron();
        self::assertSame(['suspended'], array_column($this->api()['deployments'], 'state'));
        $this->service('Terminated');
        $this->cron();
        self::assertSame(['terminated'], array_column($this->api()['deployments'], 'state'));
    }

    public function testAnAddonDeletedFromWhmcsIsSuspendedWhenItRanAndEndedWhenItNeverDid(): void
    {
        $this->running();
        Capsule::$pdo?->exec('DELETE FROM tblhostingaddons');
        $this->cron();
        $this->cron();
        self::assertSame(
            ['suspended'],
            array_column($this->api()['deployments'], 'state'),
            'the data is the customer\'s'
        );

        $this->setUp();
        $this->service('Active');
        $this->create();
        $this->addon('Cancelled');
        $this->cron();
        self::assertSame(['terminated'], array_column($this->api()['deployments'], 'state'));
    }

    public function testOneThatCannotBeReadDoesNotKeepTheOthersWaiting(): void
    {
        $this->service('Active');
        $this->create();
        Capsule::$pdo?->exec("INSERT INTO tblhostingaddons VALUES (4822, 71, 2, 'Pending')");
        Addon::run(4822, 'CreateAccount', 'Active');
        $this->deployment(['state' => 'active', 'url' => 'https://b.customer.com/p202']);
        $state = $this->api();
        unset($state['deployments'][self::DEPLOYMENT]);
        $this->store($state);
        for ($i = 0; $i < 2; $i++) {
            Capsule::$pdo?->exec('UPDATE mod_prosper202_installs SET checked_at = checked_at - 10');
            \prosper202_follow(1);
        }
        self::assertSame([4822], Addon::$welcomed);
        self::assertStringContainsString(
            'add-on 4821: Prosper202 answered: there is no such deployment',
            implode("\n", \WhmcsStandIn::$activity)
        );
    }

    public function testTheCustomerSeesWhereItStandsAndTheSetUpLinkWhichIsKeptNowhere(): void
    {
        $page = static fn (): array => Addon::run(4821, 'ClientArea')['vars']['prosper202'];
        self::assertSame(['state' => 'coming', 'url' => '', 'link' => ''], $page());
        $this->running();
        foreach (
            [
            'coming' => 'linkcoming',
            'expired' => 'expired',
            'failed' => 'expired',
            'owned' => 'runs',
            ] as $said => $shown
        ) {
            $this->deployment(['link' => ['state' => $said, 'url' => null]]);
            self::assertSame($shown, $page()['state']);
        }
        $this->deployment(['link' => [
            'state' => 'ready',
            'url' => 'https://track.customer.com/p202/claim?t=owner-secret',
        ]]);
        self::assertSame(
            ['state' => 'ready', 'link' => 'https://track.customer.com/p202/claim?t=owner-secret'],
            array_intersect_key($page(), ['state' => 1, 'link' => 1])
        );
        $kept = json_encode(
            [Capsule::$pdo?->query('SELECT * FROM mod_prosper202_installs')->fetchAll(), \WhmcsStandIn::$calls],
            JSON_UNESCAPED_SLASHES
        );
        self::assertStringNotContainsString('owner-secret', (string) $kept);

        self::assertSame('success', Addon::run(4821, 'newlink'));
        self::assertSame('linkcoming', $page()['state']);
        Addon::run(4821, 'SuspendAccount', 'Suspended');
        self::assertSame('off', $page()['state']);
        $this->addon('Active');
        Capsule::$pdo?->exec("UPDATE mod_prosper202_installs SET state = 'active'");
        $this->store(['deployments' => []] + $this->api());
        self::assertSame('runs', $page()['state'], 'a failure is not shown to the customer');
    }

    public function testEveryStateHasItsWordsInTheTemplate(): void
    {
        $template = (string) file_get_contents(
            __DIR__
            . '/../../build/whmcs/modules/servers/prosper202/clientarea.tpl'
        );
        foreach (['ready', 'linkcoming', 'expired', 'runs', 'off', 'unknown'] as $state) {
            self::assertStringContainsString("eq '$state'}", $template);
        }
        preg_match_all('/\{\$[^}]+\}/', $template, $shown);
        self::assertSame(
            ['{$prosper202.link|escape}', '{$prosper202.url|escape}'],
            $shown[0],
            'all that is printed is escaped'
        );
    }

    private function credential(int $server = 2): string
    {
        return strrev((string) Capsule::$pdo?->query("SELECT password FROM tblservers WHERE id = $server")
            ->fetchColumn());
    }

    /** As if the credential had been made so many days ago, for 90. */
    private function aged(int $days): void
    {
        $made = time() - $days * 86400;
        $this->store(['credentials' => ['p202p_test_secret' => [$made, $made + 90 * 86400]]] + $this->api());
    }

    public function testTheCredentialIsReplacedInItsLastThirdAndTheInstallsGoOnWithTheNewOne(): void
    {
        $this->create();
        $this->aged(59);
        $this->cron();
        self::assertSame(['p202p_test_secret', ['GET /v1/credential']], [$this->credential(), $this->api()['looks']]);

        $this->aged(61);
        $this->service('Active');
        $this->cron();
        self::assertSame('p202p_new1_fresh_secret', $this->credential());
        self::assertSame(['POST /v1/deployments'], $this->made(), 'in the same run');
        self::assertCount(1, \WhmcsStandIn::$activity);
        self::assertMatchesRegularExpression(
            '/server 2 has a new credential, good until \d{4}-\d\d-\d\d$/',
            \WhmcsStandIn::$activity[0]
        );

        // The old one ends, and nothing needs it.
        $state = $this->api();
        $state['credentials']['p202p_test_secret'][1] = time() - 1;
        $this->store($state);
        $this->deployment(['state' => 'active']);
        $this->cron();
        self::assertSame(['Active', 'p202p_new1_fresh_secret'], [$this->statusOf(), $this->credential()]);
        self::assertCount(2, $this->api()['credentials'], 'one new one, not one each run');
    }

    public function testALostAnswerIsTheSameNewCredentialNextTimeAndSoIsAServerThatSharesIt(): void
    {
        $this->aged(61);
        Capsule::$pdo?->exec("INSERT INTO tblservers SELECT 3, 'Twin', hostname, secure, port, password, type
            FROM tblservers WHERE id = 2");
        $this->store(['lose' => 'POST'] + $this->api());
        $this->cron();
        self::assertSame('p202p_test_secret', $this->credential(), 'nothing was kept of an answer that did not come');
        self::assertSame('p202p_new1_fresh_secret', $this->credential(3));
        $this->cron();
        self::assertSame('p202p_new1_fresh_secret', $this->credential());
        self::assertCount(2, $this->api()['credentials']);
    }

    public function testANewCredentialThatDoesNotWorkIsNotKept(): void
    {
        $this->aged(61);
        $this->store(['broken' => true] + $this->api());
        $this->cron();
        self::assertSame('p202p_test_secret', $this->credential());
        self::assertSame([], \WhmcsStandIn::$activity, 'the daily run says it');
        (\WhmcsStandIn::$hooks['DailyCronJob'])();
        self::assertStringContainsString(
            'the credential of server 2 could not be looked after: '
                . 'Prosper202 answered: this partner credential has expired',
            implode("\n", \WhmcsStandIn::$activity)
        );
    }

    public function testAPasswordSomebodyChangedMeanwhileIsLeftAlone(): void
    {
        $this->aged(61);
        $state = $this->api();
        $state['credentials']['p202p_new_by_hand'] = [time(), time() + 90 * 86400];
        $this->store($state);
        self::assertFalse(Whmcs::keepCredential(2, 'what it was', 'p202p_new_by_hand'));
        self::assertSame('p202p_test_secret', $this->credential());
    }

    public function testACredentialThatEndedStopsNothingElseAndIsSaidOnceADay(): void
    {
        $this->aged(91);
        $this->cron();
        $this->cron();
        self::assertSame([], \WhmcsStandIn::$activity);
        (\WhmcsStandIn::$hooks['DailyCronJob'])();
        self::assertCount(1, \WhmcsStandIn::$activity);
        self::assertStringContainsString('has expired; ask Prosper202 for a new one', \WhmcsStandIn::$activity[0]);
    }

    public function testAProductOfItsOwnIsRefused(): void
    {
        self::assertStringContainsString(
            'sold as a product add-on',
            Addon::run(4821, 'CreateAccount', 'Active', ['model' => new Addon(4821, false)])
        );
        self::assertSame([], $this->api()['calls']);
    }

    public function testTheConnectionTestReadsTheHosts(): void
    {
        self::assertSame(['success' => true, 'error' => ''], Addon::run(4821, 'TestConnection'));
        $no = Addon::run(4821, 'TestConnection', null, ['serverpassword' => 'p202p_other']);
        self::assertSame([false, 'Prosper202 answered: the credential is not good.'], [$no['success'], $no['error']]);
    }

    /** @return list<array{string, bool, string, string, string}> */
    public static function badServers(): array
    {
        return [
            [
                'https://partners.example.com',
                true,
                '',
                'p202p_x',
                'needs a hostname',
            ], [
                'partners.example.com/x',
                true,
                '',
                'p202p_x',
                'needs a hostname',
            ], ['', true, '', 'p202p_x', 'needs a hostname'],
            [
                'partners.example.com',
                false,
                '',
                'p202p_x',
                'Tick "Secure"',
            ], ['partners.example.com', true, '44x', 'p202p_x', 'port'],
            ['partners.example.com', true, '', 'secret', 'partner credential'], [
                'partners.example.com',
                true,
                '',
                "p202p_x\r\nX: y",
                'partner credential',
            ],
        ];
    }

    /** @dataProvider badServers */
    public function testAServerThatIsSetUpWronglyIsRefusedBeforeAnythingIsSent(
        string $hostname,
        bool $secure,
        string $port,
        string $credential,
        string $said
    ): void {
        $this->expectException(Refused::class);
        $this->expectExceptionMessage($said);
        new Client($hostname, $secure, $port, $credential);
    }
}
