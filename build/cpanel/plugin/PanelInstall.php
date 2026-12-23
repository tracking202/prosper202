<?php

declare(strict_types=1);

/**
 * Installs Prosper202 into a cPanel account, run as that account. cPanel makes
 * the database and its user; the release's own p202-bootstrap and p202-install
 * do the rest, so the result is the terminal install's.
 *
 * cPanel runs this file with its own PHP, so it uses nothing newer than PHP 7.4.
 */
final class P202PanelInstall
{
    /** Prosper202\Install\AdminProvisioner::PRIVILEGES; CpanelPluginTest holds the two together. */
    const PRIVILEGES = [
        'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'ALTER', 'INDEX', 'REFERENCES',
        'LOCK TABLES', 'CREATE TEMPORARY TABLES',
    ];
    const LEAST_PHP = 83;

    /** @var object cPanel's CPANEL */
    private $cpanel;
    /** @var string where install.sh put the release */
    private $kept;
    /** @var string '' or, in a test, what stands before /opt */
    private $system;

    /** @param object $cpanel */
    public function __construct($cpanel, string $kept = '/usr/local/prosper202-cpanel', string $system = '')
    {
        $this->cpanel = $cpanel;
        $this->kept = $kept;
        $this->system = $system;
    }

    /** @return array<string, string> domain => its document root */
    public function domains(): array
    {
        $data = $this->call('DomainInfo', 'domains_data', ['format' => 'list'], 'Reading your domains');
        $domains = [];
        foreach ($data as $each) {
            if (is_array($each) && isset($each['domain'], $each['documentroot'])) {
                $domains[(string) $each['domain']] = rtrim((string) $each['documentroot'], '/');
            }
        }

        return $domains;
    }

    /**
     * Install at a domain, or finish an install that stopped there.
     *
     * @return array<string, mixed> p202-install's answer
     */
    public function install(string $domain, string $folder): array
    {
        $target = $this->target($domain, $folder);
        $php = $this->phpOf($domain);
        $url = 'https://' . $domain . ($folder === '' ? '' : '/' . $folder);
        $asked = ['install', '--url=' . $url, '--cron', '--cron-wait=0', '--json'];
        if (is_file($target . '/202-config.php')) {
            return $this->withCronCommand($this->installer($php, $target, $asked), $php, $target);
        }
        if (!is_file($target . '/bin/p202-install')) {
            $this->unpack($php, $target);
        }
        $ready = $this->installer($php, $target, ['preflight', '--json']);
        if (empty($ready['ok'])) {
            return $ready;
        }
        $database = $this->makeDatabase();
        try {
            $answer = $this->installer($php, $target, array_merge($asked, [
                '--db-host=' . $database['host'],
                '--db-name=' . $database['name'],
                '--db-user=' . $database['name'],
            ]), $database['password']);
        } finally {
            // With no configuration naming it, a next run makes another; with one, that run needs this one.
            clearstatcache();
            if (!is_file($target . '/202-config.php')) {
                $this->dropDatabase($database['name']);
            }
        }

        return $this->withCronCommand($answer, $php, $target);
    }

    /**
     * An account that may not run crontab can still add the job in cPanel.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private function withCronCommand(array $answer, string $php, string $target): array
    {
        if (isset($answer['error']['step']) && $answer['error']['step'] === 'cron') {
            $answer['error']['hint'] = 'Add it in cPanel under Cron Jobs, once per minute, with the command: '
                . escapeshellarg($php) . ' ' . escapeshellarg($target . '/202-cronjobs/index.php');
        }

        return $answer;
    }

    /** @return array<string, mixed> p202-install verify's answer */
    public function verify(string $domain, string $folder): array
    {
        $target = $this->target($domain, $folder);
        if (!is_file($target . '/202-config.php')) {
            throw new RuntimeException('Prosper202 is not installed there.');
        }

        return $this->installer($this->phpOf($domain), $target, ['verify', '--cron-wait=0', '--json']);
    }

    private function target(string $domain, string $folder): string
    {
        $domains = $this->domains();
        if (!isset($domains[$domain]) || $domains[$domain] === '' || $domains[$domain][0] !== '/') {
            throw new RuntimeException('That domain is not one of this account\'s.');
        }
        if (preg_match('/\A(?:[a-z0-9][a-z0-9-]{0,62})?\z/', $folder) !== 1) {
            throw new RuntimeException('The folder may hold only small letters, digits and dashes.');
        }

        return $domains[$domain] . ($folder === '' ? '' : '/' . $folder);
    }

    /** The terminal PHP of the version the domain's pages run on. */
    private function phpOf(string $domain): string
    {
        $data = $this->call('LangPHP', 'php_get_vhost_versions', ['vhost' => $domain], 'Reading the domain\'s PHP version');
        $data = isset($data['version']) ? $data : (isset($data[0]) && is_array($data[0]) ? $data[0] : []);
        $version = isset($data['version']) ? (string) $data['version'] : '';
        $places = ['ea' => '/opt/cpanel/ea-php%s/root/usr/bin/php', 'alt' => '/opt/alt/php%s/usr/bin/php'];
        if (preg_match('/\A(ea|alt)-php([0-9]{2,3})\z/', $version, $m) !== 1 || (int) $m[2] < self::LEAST_PHP) {
            throw new RuntimeException(
                "Prosper202 needs PHP 8.3 or newer, and {$domain} runs on " . ($version === '' ? 'an unknown one' : $version)
                    . '. Change it in cPanel under MultiPHP Manager, then try again.'
            );
        }
        $php = $this->system . sprintf($places[$m[1]], $m[2]);
        if (!is_executable($php)) {
            throw new RuntimeException("This account may not run {$version} from a terminal; ask your host.");
        }

        return $php;
    }

    private function unpack(string $php, string $target): void
    {
        $digest = trim((string) @file_get_contents($this->kept . '/current'));
        if (preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1) {
            throw new RuntimeException('Your host has not put a Prosper202 release on this server.');
        }
        $ran = $this->run([
            $php, $this->kept . '/p202-bootstrap', "--zip={$this->kept}/release-{$digest}.zip",
            '--sha256=' . $digest, '--target=' . $target,
        ]);
        if ($ran['status'] !== 0) {
            $said = trim($ran['error']);
            if (strpos($said, 'is not empty') !== false) {
                throw new RuntimeException('There are files at that address already. Name a folder of its own for Prosper202.');
            }
            throw new RuntimeException($said === '' ? 'The release could not be unpacked.' : $said);
        }
    }

    /** @return array{host: string, name: string, password: string} */
    private function makeDatabase(): array
    {
        $limits = $this->call('Mysql', 'get_restrictions', [], 'Reading the database rules');
        $where = $this->call('Mysql', 'locate_server', [], 'Finding the database server');
        $host = !empty($where['is_remote']) && !empty($where['remote_host']) ? (string) $where['remote_host'] : 'localhost';
        $name = (isset($limits['prefix']) ? (string) $limits['prefix'] : '') . 'p202' . bin2hex(random_bytes(2));
        // 192 random bits, with a character of each class a password policy may ask for.
        $password = strtr(base64_encode(random_bytes(24)), '+/', '-_') . 'aA1_';
        $this->call('Mysql', 'create_database', ['name' => $name], 'Making the database');
        try {
            $this->call('Mysql', 'create_user', ['name' => $name, 'password' => $password], 'Making the database user');
            $this->call('Mysql', 'set_privileges_on_database', [
                'user' => $name, 'database' => $name, 'privileges' => implode(',', self::PRIVILEGES),
            ], 'Giving the user its database');
        } catch (RuntimeException $e) {
            $this->dropDatabase($name);
            throw $e;
        }

        return ['host' => $host, 'name' => $name, 'password' => $password];
    }

    /** Only ever a name makeDatabase() made in this request. */
    private function dropDatabase(string $name): void
    {
        foreach (['delete_database', 'delete_user'] as $function) {
            try {
                $this->call('Mysql', $function, ['name' => $name], 'Removing ' . $name);
            } catch (RuntimeException $e) {
                error_log('Prosper202 cPanel: ' . $e->getMessage());
            }
        }
    }

    /**
     * @param array<string, string> $arguments
     * @return array<int|string, mixed>
     */
    private function call(string $module, string $function, array $arguments, string $what): array
    {
        $answer = $this->cpanel->uapi($module, $function, $arguments);
        $result = is_array($answer) && isset($answer['cpanelresult']['result']) ? $answer['cpanelresult']['result'] : null;
        if (!is_array($result) || !isset($result['status'])) {
            throw new RuntimeException("{$what} failed: cPanel gave no answer.");
        }
        if ((int) $result['status'] !== 1) {
            $errors = isset($result['errors']) && is_array($result['errors']) ? implode(' ', $result['errors']) : '';
            throw new RuntimeException("{$what} failed: " . ($errors === '' ? 'cPanel refused it.' : $errors));
        }

        return isset($result['data']) && is_array($result['data']) ? $result['data'] : [];
    }

    /**
     * @param list<string> $arguments
     * @return array<string, mixed>
     */
    private function installer(string $php, string $target, array $arguments, string $password = ''): array
    {
        $ran = $this->run(
            array_merge([$php, $target . '/bin/p202-install'], $arguments),
            $password === '' ? [] : ['P202_DB_PASS' => $password]
        );
        $answer = json_decode($ran['output'], true);
        if (!is_array($answer) || !isset($answer['ok'])) {
            error_log('Prosper202 cPanel: p202-install ended with ' . $ran['status'] . ': ' . $ran['error']);
            throw new RuntimeException('The installer stopped without an answer. Try again; it carries on where it stopped.');
        }

        return $answer;
    }

    /**
     * No shell, and the password only in the environment, which other accounts cannot read.
     *
     * @param list<string> $command
     * @param array<string, string> $environment
     * @return array{status: int, output: string, error: string}
     */
    private function run(array $command, array $environment = []): array
    {
        $home = getenv('HOME');
        $environment += ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'HOME' => $home === false ? '/' : $home];
        // A file, so a long error cannot fill a pipe nobody reads.
        $error = tmpfile();
        $process = $error === false ? false
            : @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $error], $pipes, '/', $environment);
        if (!is_resource($process)) {
            throw new RuntimeException('cPanel could not start PHP for the installer; ask your host.');
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        rewind($error);

        return ['status' => $status, 'output' => (string) $output, 'error' => (string) stream_get_contents($error)];
    }
}
