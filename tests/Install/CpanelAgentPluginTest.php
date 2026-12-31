<?php

declare(strict_types=1);

namespace Tests\Install;

use PHPUnit\Framework\TestCase;
use Tests\Support\OfflineRun;
use Tests\Support\ScratchDir;

/**
 * The plugin where p202-agent installs: each page is run as cPanel or WHM would, through both of our Perl modules, to a
 * stand-in for the agent. cPanel's own part is tests/Install/fixtures; it is written from its published reference.
 */
final class CpanelAgentPluginTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../build/cpanel';
    private const DEPLOYMENT = 'dep_0123456789abcdef0123456789abcdef';
    private const LINK = 'https://example.com/p202/202-config/claim.php#code=p202own_AAAA';

    private string $root = '';
    /** @var array<string, string> */
    private array $environment = [];

    protected function setUp(): void
    {
        exec('perl -MJSON::PP -e 1 2>&1', $said, $status);
        self::assertSame(0, $status, 'perl is needed: ' . implode("\n", $said));
        $this->root = sys_get_temp_dir() . '/p202-cpanel-agent-' . bin2hex(random_bytes(6));
        foreach (
            [
            'jupiter',
            'whm',
            'web/taken',
            'php',
            'perl/Cpanel/API',
            'perl/Cpanel/Admin/Modules/Prosper202',
            ] as $directory
        ) {
            self::assertTrue(mkdir("{$this->root}/{$directory}", 0700, true));
        }
        $this->place('plugin/agent.live.php', 'jupiter/index.live.php');
        $this->place('plugin/PanelInstall.php', 'jupiter/PanelInstall.php');
        $this->place('plugin/PanelAgent.php', 'jupiter/PanelAgent.php');
        $this->place('whm/index.php', 'whm/index.php');
        $this->place('plugin/PanelAgent.php', 'whm/PanelAgent.php');
        $this->place('perl/Prosper202.pm', 'perl/Cpanel/API/Prosper202.pm');
        $this->place('perl/Panel.pm', 'perl/Cpanel/Admin/Modules/Prosper202/Panel.pm');
        $this->write('php/WHM.php', '<?php final class WHM {
            public static function header(string $title, int $support, int $header): void { echo "<h1>{$title}</h1>"; }
            public static function footer(): void { echo "<footer>"; }
        }');
        $fixtures = __DIR__ . '/fixtures';
        $this->write('php/cpanel.php', strtr(<<<'PHP'
            <?php
            require 'FIXTURES/FakeCpanel.php';
            final class CPANEL {
                private $fake;
                public function __construct() {
                    $this->fake = new Tests\Install\fixtures\FakeCpanel('ROOT/web');
                }
                public function cpanelfeature(string $name): int {
                    return getenv('FAKE_ICON_OFF') ? 0 : 1;
                }
                public function uapi(string $module, string $function, array $arguments = []): array {
                    if ($module !== 'Prosper202') {
                        return $this->fake->uapi($module, $function, $arguments);
                    }
                    $fakes = 'FIXTURES/cpanel-perl';
                    $command = ['perl', '-I', $fakes, '-I', 'ROOT/perl', $fakes . '/uapi.pl', $module, $function];
                    foreach ($arguments as $name => $value) {
                        $command[] = "{$name}={$value}";
                    }
                    $run = proc_open($command, [1 => ['pipe', 'w']], $pipes);
                    $answer = json_decode(stream_get_contents($pipes[1]), true);
                    proc_close($run);
                    return $answer;
                }
                public function __call(string $name, array $arguments): string {
                    return (string) $this->fake->{$name}(...$arguments);
                }
            }
            PHP, ['FIXTURES' => $fixtures, 'ROOT' => $this->root]));
        $this->write('agent', strtr(<<<'SH'
            #!/bin/sh
            printf '%s\n' "$*" >> ROOT/calls
            env > ROOT/environment
            case "$*" in *--action=*) cat ROOT/acted ;; *) cat ROOT/seen ;; esac
            exit $(cat ROOT/status)
            SH, ['ROOT' => $this->root]));
        self::assertTrue(chmod($this->root . '/agent', 0700));
        $this->write('status', '0');
        $this->write('acted', '{"deployment_id":"' . self::DEPLOYMENT . '","state":"requested"}');
        $this->sees([]);
        $this->environment = [
            'PATH' => (string) getenv('PATH'),
            'FAKE_ACCOUNT' => 'ana',
            'FAKE_DOMAINS' => 'example.com,shop.net',
        ];
    }

    protected function tearDown(): void
    {
        ScratchDir::remove($this->root);
    }

    private function write(string $file, string $text): void
    {
        self::assertNotFalse(file_put_contents("{$this->root}/{$file}", $text));
    }

    /** One of the plugin's files, with the server's paths moved below this test's directory. */
    private function place(string $file, string $to): void
    {
        $text = (string) file_get_contents(self::PLUGIN . '/' . $file);
        $this->write($to, strtr($text, [
            "'/usr/local/cpanel/')" => var_export($this->root . '/', true) . ')',
            '/usr/local/cpanel/php/' => $this->root . '/php/',
            '/usr/local/bin/p202-agent' => $this->root . '/agent',
        ]));
    }

    /** @param list<array<string, mixed>> $installs */
    private function sees(array $installs, bool $available = true): void
    {
        $this->write(
            'seen',
            json_encode(['available' => $available, 'installs' => $installs, 'truncated' => false], JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function install(array $with = []): array
    {
        return $with + [
            'deployment_id' => self::DEPLOYMENT, 'cpanel_username' => 'ana', 'state' => 'active',
            'url' => 'https://example.com/p202',
            'problem' => null, 'can_retry' => false, 'owner_link' => ['state' => 'owned', 'url' => null],
        ];
    }

    /** @param array<string, string> $post */
    private function page(array $post = [], string $page = 'jupiter/index.live.php'): string
    {
        $start = '$_POST = json_decode($argv[1], true); require $argv[2];';
        $run = proc_open(
            [
                PHP_BINARY,
                '-d',
                'display_errors=stderr',
                '-d',
                'error_reporting=-1',
                '-r',
                $start,
                '--',
                json_encode($post, JSON_THROW_ON_ERROR),
                "{$this->root}/{$page}",
            ],
            [1 => ['pipe', 'w'], 2 => ['file', "{$this->root}/errors", 'w']],
            $pipes,
            null,
            $this->environment + OfflineRun::variables()
        );
        self::assertIsResource($run);
        $shown = (string) stream_get_contents($pipes[1]);
        self::assertSame(0, proc_close($run), $this->read('errors'));
        self::assertDoesNotMatchRegularExpression('/PHP (Warning|Notice|Deprecated|Fatal)/', $this->read('errors'));

        return $shown;
    }

    private function read(string $file): string
    {
        return is_file("{$this->root}/{$file}") ? (string) file_get_contents("{$this->root}/{$file}") : '';
    }

    public function testAnAccountWithNoneIsOfferedAnInstallAndItsFormAsksTheAgent(): void
    {
        $shown = $this->page();
        self::assertStringContainsString('Install Prosper202</button>', $shown);
        self::assertStringContainsString('<option>shop.net</option>', $shown);
        self::assertStringNotContainsString('refresh', $shown);
        self::assertSame("panel --account=ana\n", $this->read('calls'));
        self::assertDoesNotMatchRegularExpression(
            '/^FAKE_/m',
            $this->read('environment'),
            'the account\'s environment stays outside'
        );

        $this->write('calls', '');
        $this->sees([self::install(['state' => 'requested', 'owner_link' => ['state' => 'none', 'url' => null]])]);
        $shown = $this->page(['act' => 'install', 'domain' => 'shop.net', 'folder' => 'ads']);
        self::assertSame(
            "panel --account=ana --action=install --domain=shop.net --folder=ads\npanel --account=ana\n",
            $this->read('calls')
        );
        self::assertStringContainsString('Waiting to be installed', $shown);
        self::assertStringContainsString(
            'content="20;url=index.live.php"',
            $shown,
            'read again by itself while it is on its way'
        );
        self::assertStringNotContainsString('Install Prosper202</button>', $shown, 'one at a time');
    }

    public function testTheInstallsOwnerGetsTheLinkAndLaterTheAddress(): void
    {
        $this->sees([self::install(['owner_link' => ['state' => 'ready', 'url' => self::LINK]])]);
        $shown = $this->page();
        self::assertStringContainsString('<a href="' . self::LINK . '"', $shown);
        self::assertStringNotContainsString('Open Prosper202', $shown);

        $this->sees([self::install()]);
        $shown = $this->page();
        self::assertStringContainsString('<a href="https://example.com/p202"', $shown);
        self::assertStringContainsString('Open Prosper202', $shown);
        self::assertStringNotContainsString('<form', $shown);

        $this->sees([self::install([
            'url' => 'javascript:alert(1)',
            'owner_link' => ['state' => 'owned', 'url' => 'javascript:alert(2)'],
        ])]);
        self::assertStringNotContainsString('href', $this->page(), 'only an https address is a link');
    }

    public function testAStepThatStoppedAndALinkThatRanOutCanBeAskedForAgain(): void
    {
        $this->sees([self::install([
            'problem' => 'provision: <b>disk full</b>',
            'can_retry' => true,
            'state' => 'provisioning',
            'owner_link' => ['state' => 'none'],
        ])]);
        $shown = $this->page();
        self::assertStringContainsString('Stopped with a problem', $shown);
        self::assertStringContainsString('&lt;b&gt;disk full', $shown);
        self::assertStringContainsString('value="retry"', $shown);
        self::assertStringNotContainsString('refresh', $shown);

        $this->sees([self::install(['owner_link' => ['state' => 'expired', 'url' => null]])]);
        $shown = $this->page();
        self::assertStringContainsString('value="link"', $shown);
        self::assertStringNotContainsString('value="retry"', $shown);

        $this->write('calls', '');
        $this->sees([self::install(['owner_link' => ['state' => 'coming', 'url' => null]])]);
        self::assertStringContainsString('refresh', $this->page(['act' => 'link', 'deployment' => self::DEPLOYMENT]));
        self::assertStringStartsWith(
            'panel --account=ana --action=link --deployment=' . self::DEPLOYMENT . "\n",
            $this->read('calls')
        );
    }

    public function testWhatTheAgentRefusesIsSaidBesideWhatIsThere(): void
    {
        $this->write('acted', '{"error":{"code":"already_installed","message":"This account has a Prosper202."}}');
        $this->sees([self::install()]);
        $shown = $this->page(['act' => 'install', 'domain' => 'example.com', 'folder' => 'p202']);
        self::assertStringContainsString('This account has a Prosper202.', $shown);
        self::assertStringContainsString('Open Prosper202', $shown);

        $this->sees([], false);
        $shown = $this->page();
        self::assertStringContainsString('Your host does not offer Prosper202 on this server.', $shown);
        self::assertStringNotContainsString('<form', $shown);
        self::assertStringNotContainsString('alert-danger', $shown);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function badRequests(): array
    {
        return [
            'another account\'s domain' => [['act' => 'install', 'domain' => 'other.net', 'folder' => 'p202']],
            'a path' => [['act' => 'install', 'domain' => 'example.com', 'folder' => 'a/b']],
            'a folder that is there' => [['act' => 'install', 'domain' => 'example.com', 'folder' => 'taken']],
            'no folder' => [['act' => 'install', 'domain' => 'example.com', 'folder' => '']],
            'an option' => [['act' => 'install', 'domain' => 'example.com', 'folder' => '--account=ben']],
            'no install' => [['act' => 'retry', 'deployment' => 'dep_1']],
            'another act' => [['act' => 'terminate', 'deployment' => self::DEPLOYMENT]],
        ];
    }

    /**
     * @dataProvider badRequests
     * @param array<string, string> $post
     */
    public function testAnythingElseReachesNoAgent(array $post): void
    {
        $this->page($post);
        self::assertSame("panel --account=ana\n", $this->read('calls'));
        self::assertStringNotContainsString('admin error', $this->read('errors'), 'the page itself refused');
    }

    public function testAnAccountThatAsksCpanelItselfGetsNoFurther(): void
    {
        $ask = function (string ...$given): array {
            $fakes = __DIR__ . '/fixtures/cpanel-perl';
            $run = proc_open(
                ['perl', '-I', $fakes, '-I', "{$this->root}/perl", "{$fakes}/uapi.pl", 'Prosper202', 'ask', ...$given],
                [1 => ['pipe', 'w'], 2 => ['file', "{$this->root}/errors", 'w']],
                $pipes,
                null,
                $this->environment + OfflineRun::variables()
            );
            self::assertIsResource($run);
            $said = (string) stream_get_contents($pipes[1]);
            proc_close($run);

            return json_decode($said, true)['cpanelresult']['result'];
        };
        self::assertSame(1, $ask()['status']);
        $this->write('calls', '');
        foreach (
            [
                ['action=install', 'domain=other.net'], [
                    'action=install',
                    "folder=x\n--account=ben",
                ], ['action=--account=ben'],
                ['deployment=$(id)'], ['action=install', 'domain=example.com', 'folder=../..'],
            ] as $given
        ) {
            $answer = $ask(...$given);
            self::assertSame([0, ''], [$answer['status'], $this->read('calls')], implode(' ', $given));
            self::assertStringContainsString('admin error: ', $this->read('errors'));
            self::assertStringNotContainsString(
                'admin error',
                implode('', $answer['errors']),
                'details are for the host'
            );
        }
        $ask('account=ben', 'user=ben');
        self::assertSame("panel --account=ana\n", $this->read('calls'), 'the account is cPanel\'s to say');

        $this->write('calls', '');
        foreach (['FAKE_NO_FEATURE', 'FAKE_DEMO'] as $why) {
            $this->environment[$why] = '1';
            self::assertSame([0, ''], [$ask()['status'], $this->read('calls')], $why);
            self::assertStringNotContainsString(
                'admin error',
                $this->read('errors'),
                'refused before anything runs as root'
            );
            unset($this->environment[$why]);
        }
        $this->write('status', '1');
        self::assertSame(0, $ask()['status'], 'an agent that failed has not answered');
    }

    /** The admin module is reached without the UAPI one too, so it asks for the feature itself. */
    public function testTheModuleThatRunsAsRootAsksForTheFeatureItself(): void
    {
        $module = (string) file_get_contents(self::PLUGIN . '/perl/Panel.pm');
        self::assertMatchesRegularExpression(
            '/sub ASK \{\s+my \( \$self, \$given \) = @_;\s+\$self->cpuser_has_feature_or_die\(\'prosper202\'\);/',
            $module
        );
        $items = json_decode(
            (string) file_get_contents(self::PLUGIN . '/install.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertSame('prosper202', $items[0]['feature']);
    }

    public function testAnAccountWhoseFeatureIsOffIsRefused(): void
    {
        $this->environment['FAKE_ICON_OFF'] = '1';
        self::assertStringContainsString(
            'has not switched Prosper202 on',
            $this->page(['act' => 'install', 'domain' => 'example.com', 'folder' => 'p202'])
        );
        self::assertSame('', $this->read('calls'));
    }

    public function testWhmShowsRootEveryAccountsInstall(): void
    {
        $this->sees([
            self::install(),
            self::install(['cpanel_username' => 'ben<', 'can_retry' => true, 'problem' => 'provision: disk full']),
        ]);
        self::assertSame('Only root may see this page.', $this->page([], 'whm/index.php'));
        $this->environment['REMOTE_USER'] = 'reseller';
        self::assertSame('Only root may see this page.', $this->page([], 'whm/index.php'));
        self::assertSame('', $this->read('calls'));

        $this->environment['REMOTE_USER'] = 'root';
        $shown = $this->page([], 'whm/index.php');
        self::assertSame("panel\n", $this->read('calls'));
        foreach (
            [
            '<td>ana</td>',
            'ben&lt;',
            'disk full',
            'Running',
            'Stopped with a problem',
            'Each install is billed to you',
            ] as $said
        ) {
            self::assertStringContainsString($said, $shown);
        }
        $this->sees([], false);
        self::assertStringContainsString('has not opened it for this server', $this->page([], 'whm/index.php'));

        $this->write('agent', "#!/bin/sh\necho 'Error: run this as root' >&2\nexit 1\n");
        $shown = $this->page([], 'whm/index.php');
        self::assertStringContainsString('<div class="alert alert-danger">Error: run this as root</div>', $shown);
        $this->write(
            'agent',
            "#!/bin/sh\necho 'p202-agent panel: no route to host' >&2\necho '{\"error\":{\"message\":\"Away.\"}}'\n"
        );
        self::assertStringContainsString('Away. p202-agent panel: no route to host', $this->page([], 'whm/index.php'));
    }

    public function testWhmsPageIsRegisteredForThoseWithEveryPrivilege(): void
    {
        $settings = parse_ini_file(self::PLUGIN . '/whm/prosper202.conf', false, INI_SCANNER_RAW);
        self::assertIsArray($settings);
        self::assertSame(['whostmgr', 'root', 'all', '/cgi/prosper202/index.php'], [
            $settings['service'], $settings['user'], $settings['acls'], $settings['url'],
        ]);
    }
}
