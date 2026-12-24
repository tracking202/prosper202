<?php

declare(strict_types=1);

namespace Prosper202\Setup;

use Prosper202\Http\RequestHost;

/**
 * Whether this server is ready for Prosper202, one check at a time. The
 * installer's requirements page, 202-config/preflight.php (JSON) and
 * bin/p202-preflight all show this report. It needs no database and no vendor/.
 *
 * A check that could not run is `not_run` and says why; it is never a pass.
 *
 * @phpstan-type Check array{id: string, group: string, label: string, required: bool, status: string,
 *     observed: string, expected: string, message: string}
 * @phpstan-type Report array{schema_version: int, prosper202_version: string, generated_at: string,
 *     run_by: array{sapi: string, user: string}, url: ?string, verdict: string, checks: list<Check>}
 */
final class Preflight
{
    public const int SCHEMA_VERSION = 1;

    public const string PASS = 'pass';
    public const string WARN = 'warn';
    public const string FAIL = 'fail';
    public const string NOT_RUN = 'not_run';

    /** Every required check ran and none failed. */
    public const string READY = 'ready';
    /** A required check failed. */
    public const string NOT_READY = 'not_ready';
    /** No required check failed, and at least one could not run. */
    public const string INCOMPLETE = 'incomplete';

    public const array REQUIRED_EXTENSIONS = ['mysqli', 'curl', 'json', 'mbstring', 'xml'];

    /** Any one of the extensions answers the check. */
    private const array RECOMMENDED_EXTENSIONS = [
        'php_memcached' => ['PHP Memcache or Memcached', ['memcached', 'memcache'], 'BlazerCache uses it'],
        'php_zip' => ['PHP ZipArchive', ['zip'], 'the 1-Click Upgrade needs it'],
        'php_sodium' => ['PHP sodium', ['sodium'], 'the 1-Click Upgrade checks the release signature with it'],
        'php_openssl' => ['PHP OpenSSL', ['openssl'],
            'Enhanced Account Security and ClickBank sales notifications need it'],
        'php_opcache' => ['PHP OPcache', ['Zend OPcache'], 'without it every click compiles the code again'],
    ];

    private const int MIB = 1048576;
    /** The unpacked release is about 250 MB; an upgrade holds a second copy while it runs. */
    private const int DISK_FLOOR = 256 * self::MIB;
    private const int DISK_ADVISED = 2048 * self::MIB;
    private const int MEMORY_LIMIT_ADVISED = 128 * self::MIB;
    private const int SERVER_MEMORY_ADVISED = 1024 * self::MIB;
    private const int CERTIFICATE_DAYS_ADVISED = 14;

    /** @var list<Check> */
    private array $checks = [];

    /** @param string|null $url where the install will answer, scheme and path included; null when not given */
    public function __construct(private readonly PreflightProbe $probe, private readonly ?string $url)
    {
    }

    /** @return Report */
    public function report(): array
    {
        $this->checks = [];
        $this->php();
        $this->database();
        $this->files();
        $this->capacity();
        $this->address();
        $this->cron();

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'prosper202_version' => PROSPER202_VERSION,
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z', $this->probe->now()),
            'run_by' => ['sapi' => $this->probe->sapi(), 'user' => $this->probe->user() ?? 'unknown'],
            'url' => $this->url,
            'verdict' => self::verdict($this->checks),
            'checks' => $this->checks,
        ];
    }

    /** @param list<Check> $checks */
    public static function verdict(array $checks): string
    {
        $statuses = array_column(array_filter($checks, static fn (array $c): bool => $c['required']), 'status');

        return match (true) {
            in_array(self::FAIL, $statuses, true) => self::NOT_READY,
            $statuses === [] || in_array(self::NOT_RUN, $statuses, true) => self::INCOMPLETE,
            default => self::READY,
        };
    }

    /**
     * Whether Prosper202 cannot be installed here at all. The address is the
     * operator's to finish afterwards, so its checks do not hold the installer.
     *
     * @param list<Check> $checks
     */
    public static function stopsInstall(array $checks): bool
    {
        foreach ($checks as $check) {
            // A database nobody could ask is no database to install into.
            $unusable = $check['id'] === 'database_version' && $check['status'] === self::NOT_RUN;
            if ($unusable || ($check['group'] === 'server' && $check['required'] && $check['status'] === self::FAIL)) {
                return true;
            }
        }

        return false;
    }

    private function php(): void
    {
        $version = $this->probe->phpVersion();
        $supported = version_compare($version, PROSPER202_MIN_PHP_VERSION, '>=');
        $this->version('php_version', 'PHP', $version, PROSPER202_MIN_PHP_VERSION, $supported);

        $missing = array_filter(self::REQUIRED_EXTENSIONS, fn (string $e): bool => !$this->probe->hasExtension($e));
        $this->add(
            'php_extensions',
            'PHP extensions',
            true,
            $missing === [] ? self::PASS : self::FAIL,
            $missing === [] ? 'Installed' : 'Missing: ' . implode(', ', $missing),
            implode(', ', self::REQUIRED_EXTENSIONS),
            $missing === [] ? ''
                : 'Prosper202 does not run without these. Install them for the PHP that serves the site.'
        );
        foreach (self::RECOMMENDED_EXTENSIONS as $id => [$label, $names, $why]) {
            $has = array_filter($names, $this->probe->hasExtension(...)) !== [];
            $message = $has ? '' : 'Recommended: ' . $why . '.';
            $status = $has ? self::PASS : self::WARN;
            $this->add($id, $label, false, $status, $has ? 'Installed' : 'Missing', '', $message);
        }

        $limit = $this->probe->memoryLimit();
        $this->measured(
            'php_memory_limit',
            'PHP memory limit',
            $limit === null ? null : ($limit < 0 ? 'No limit' : self::size($limit)),
            $limit !== null && $limit >= 0 && $limit < self::MEMORY_LIMIT_ADVISED ? self::WARN : self::PASS,
            self::size(self::MEMORY_LIMIT_ADVISED) . ' or more',
            'Large reports can run out of memory. Raise memory_limit in php.ini.',
            'PHP does not say what its memory limit is.'
        );
    }

    private function database(): void
    {
        $answer = $this->probe->database();
        if ($answer === null || $answer['info'] === null) {
            $this->add(
                'database_version',
                'Database',
                true,
                $answer === null ? self::NOT_RUN : self::FAIL,
                $answer === null ? 'Not checked' : 'No connection',
                'MySQL ' . PROSPER202_MIN_MYSQL_VERSION . ' or MariaDB '
                    . PROSPER202_MIN_MARIADB_VERSION . ', or newer',
                $answer === null
                    ? 'No database was named: there is no 202-config.php yet.'
                    : 'The database did not accept the connection: ' . ($answer['error'] ?? 'no reason given')
            );
            $this->measured(
                'database_partitioning',
                'Database partitioning',
                null,
                self::NOT_RUN,
                'Enabled',
                '',
                'It needs a database connection.'
            );

            return;
        }
        $read = database_version_check($answer['info']);
        $this->version('database_version', $read['product'], $read['version'], $read['floor'], $read['error'] === null);
        $this->measured(
            'database_partitioning',
            'Database partitioning',
            $answer['partitioning'] === null ? null : ($answer['partitioning'] ? 'Enabled' : 'Disabled'),
            $answer['partitioning'] === false ? self::WARN : self::PASS,
            'Enabled',
            'Reports over large date ranges are slower without it.',
            'The database did not say whether it partitions tables.'
        );
    }

    private function files(): void
    {
        $vendor = $this->probe->hasDependencies();
        $this->add(
            'dependencies',
            'Bundled libraries (vendor/)',
            true,
            $vendor ? self::PASS : self::FAIL,
            $vendor ? 'Present' : 'Missing',
            'Present',
            $vendor ? '' : 'Install from the release zip, which carries them, or run'
                . ' "composer install --no-dev" in this directory.'
        );

        $configured = $this->probe->isConfigured();
        $label = 'Writable directories';
        if ($this->probe->isRoot() !== false) {
            $this->add(
                'writable_directories',
                $label,
                true,
                self::NOT_RUN,
                'Not checked',
                'Writable by the web server',
                $this->probe->isRoot() === true
                    ? 'Root can write everywhere, so this says nothing about the web server. Run it as the web'
                        . ' server\'s user, for example: sudo -u www-data bin/p202-preflight'
                    : 'PHP cannot say which user it runs as here (the posix extension is missing).'
            );
        } else {
            // Setup writes 202-config.php into the install directory; after that only the 1-Click Upgrade does.
            $root = $this->probe->isWritable('');
            $temp = $this->probe->isWritable('202-config/temp');
            $closed = array_keys(array_filter(['the install directory' => !$root, '202-config/temp' => !$temp]));
            $this->add(
                'writable_directories',
                $label,
                true,
                $closed === [] ? self::PASS : (!$root && !$configured ? self::FAIL : self::WARN),
                $closed === [] ? 'Writable' : 'Not writable: ' . implode(', ', $closed),
                'Writable by the web server',
                $closed === [] ? '' : 'Checked as the user ' . ($this->probe->user() ?? 'unknown') . '. Setup writes'
                    . ' 202-config.php into the install directory and the 1-Click Upgrade replaces the files in it;'
                    . ' exports and downloads go to 202-config/temp.'
            );
        }
    }

    private function capacity(): void
    {
        $free = $this->probe->freeDisk();
        $enough = match (true) {
            $free === null, $free >= self::DISK_ADVISED => self::PASS,
            $free >= self::DISK_FLOOR => self::WARN,
            default => self::FAIL,
        };
        $this->measured(
            'disk_space',
            'Free disk space',
            $free === null ? null : self::size($free),
            $enough,
            self::size(self::DISK_ADVISED) . ' or more',
            'The files, an upgrade and the click data need room. A hosting quota is not seen here.',
            'PHP cannot read the free space on this server.',
            true
        );
        $memory = $this->probe->serverMemory();
        $this->measured(
            'server_memory',
            'Server memory',
            $memory === null ? null : self::size($memory),
            $memory !== null && $memory < self::SERVER_MEMORY_ADVISED ? self::WARN : self::PASS,
            self::size(self::SERVER_MEMORY_ADVISED) . ' or more',
            'A database and PHP on one server this small run out of memory under a click burst.',
            'This server does not say how much memory it has.'
        );
    }

    /** DNS, TLS, and whether the address is served from this directory: one request answers the last two. */
    private function address(): void
    {
        $labels = [
            'dns' => ['Domain name (DNS)', true, 'Resolves'],
            'domain_ownership' => ['The domain serves this install', true, 'It answers with a file written here'],
            'tls' => ['HTTPS certificate', false, 'Valid for ' . self::CERTIFICATE_DAYS_ADVISED . ' days or more'],
        ];
        $say = function (string $id, string $status, string $observed, string $message = '') use ($labels): void {
            [$label, $required, $expected] = $labels[$id];
            $this->add($id, $label, $required, $status, $observed, $expected, $message, 'address');
        };
        $skip = static function (string $why, string ...$ids) use ($say): void {
            foreach ($ids as $id) {
                $say($id, self::NOT_RUN, 'Not checked', $why);
            }
        };

        $parts = $this->url === null ? null : self::url($this->url);
        if ($parts === null) {
            $skip($this->url === null
                ? 'No address was given. Run bin/p202-preflight --url=https://your-domain.com'
                : 'The address given is not a web address.', 'dns', 'domain_ownership', 'tls');

            return;
        }

        if ($parts['ip']) {
            $why = 'This is an address, not a domain name. Tracking links and HTTPS need a domain.';
            $say('dns', self::WARN, $parts['host'], $why);
        } else {
            $found = $this->probe->addresses($parts['host']);
            if ($found['addresses'] === []) {
                if ($found['error'] === null) {
                    $say('dns', self::FAIL, 'No address', $parts['host']
                        . ' has no A or AAAA record. Point it at this server with your DNS provider.');
                } else {
                    $say('dns', self::NOT_RUN, 'Not checked', $found['error']);
                }
                $skip('The domain has to resolve first.', 'domain_ownership', 'tls');

                return;
            }
            $say('dns', self::PASS, implode(', ', array_slice($found['addresses'], 0, 4)));
        }

        $https = $parts['scheme'] === 'https';
        $answer = $this->probe->fetchProof((string) $this->url);
        $message = $answer['message'];
        if ($answer['served'] === true) {
            $say('domain_ownership', self::PASS, 'Served from here');
        } elseif ($answer['served'] === false) {
            $say('domain_ownership', self::FAIL, 'Another answer', $message);
        } else {
            $say('domain_ownership', self::NOT_RUN, 'Not checked', $message);
        }

        if (!$https) {
            $why = 'The address is http. Browsers and ad networks expect tracking links over HTTPS.';
            $say('tls', self::WARN, 'Not used', $why);
        } elseif ($answer['tls_error'] !== null) {
            $say('tls', self::WARN, 'Refused', $answer['tls_error']);
        } elseif ($answer['certificate_expires'] === null) {
            $why = $message !== '' ? $message : 'The certificate could not be read.';
            $say('tls', self::NOT_RUN, 'Not checked', $why);
        } else {
            $days = intdiv($answer['certificate_expires'] - $this->probe->now(), 86400);
            $say(
                'tls',
                $days >= self::CERTIFICATE_DAYS_ADVISED ? self::PASS : self::WARN,
                'Valid until ' . gmdate('Y-m-d', $answer['certificate_expires']),
                $days >= self::CERTIFICATE_DAYS_ADVISED ? '' : 'Renew it, and check that renewal is automatic.'
            );
        }
    }

    private function cron(): void
    {
        $answer = $this->probe->crontab();
        $this->add(
            'cron',
            'Cron jobs',
            false,
            match ($answer['allowed']) {
                true => self::PASS,
                false => self::WARN,
                null => self::NOT_RUN,
            },
            match ($answer['allowed']) {
                true => 'This user can add one',
                false => 'This user cannot add one',
                null => 'Not checked',
            },
            'A job every minute that requests 202-cronjobs/index.php',
            $answer['message']
        );
    }

    /** The one rule for a version: refused below the floor, a pass where CI tests it, a warning in between. */
    private function version(string $id, string $product, string $version, string $floor, bool $supported): void
    {
        $tested = version_is_tested($product, $version);
        $lines = PROSPER202_TESTED_VERSIONS[$product];
        $this->add(
            $id,
            $product,
            true,
            $supported ? ($tested ? self::PASS : self::WARN) : self::FAIL,
            $version === '' ? 'Unknown version' : $version,
            $floor . ' or newer; tested on ' . implode(', ', $lines),
            match (true) {
                !$supported => "Prosper202 requires $product $floor, or newer.",
                !$tested => "Not a version Prosper202 is tested on ($product " . implode(', ', $lines)
                    . '). It should work; a tested one is safer.',
                default => '',
            }
        );
    }

    /** A check that reads one value: null is a value that could not be read. */
    private function measured(
        string $id,
        string $label,
        ?string $observed,
        string $status,
        string $expected,
        string $advice,
        string $unread,
        bool $required = false
    ): void {
        $status = $observed === null ? self::NOT_RUN : $status;
        $message = match ($status) {
            self::NOT_RUN => $unread,
            self::PASS => '',
            default => $advice,
        };
        $this->add($id, $label, $required, $status, $observed ?? 'Not checked', $expected, $message);
    }

    private function add(
        string $id,
        string $label,
        bool $required,
        string $status,
        string $observed,
        string $expected,
        string $message,
        string $group = 'server'
    ): void {
        $this->checks[] = [
            'id' => $id,
            'group' => $group,
            'label' => $label,
            'required' => $required,
            'status' => $status,
            'observed' => $observed,
            'expected' => $expected,
            'message' => $message,
        ];
    }

    /** @return array{scheme: string, host: string, ip: bool}|null */
    public static function url(string $url): ?array
    {
        if (preg_match('~^(https?)://([^/?#@\s]+)(/[^?#\s]*)?$~iD', $url, $m) !== 1) {
            return null;
        }
        $host = RequestHost::parse($m[2]);

        return $host === null ? null : ['scheme' => strtolower($m[1]), 'host' => $host['name'], 'ip' => $host['ip']];
    }

    private static function size(int $bytes): string
    {
        return $bytes >= 1024 * self::MIB
            ? round($bytes / (1024 * self::MIB), 1) . ' GB'
            : intdiv($bytes, self::MIB) . ' MB';
    }
}
