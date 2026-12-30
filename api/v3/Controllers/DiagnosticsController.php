<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Support\RedactedError;
use Prosper202\Click\ClicksRecorded;
use Prosper202\Click\ReClickBackfill;
use Prosper202\Click\RepeatVisitBackfill;
use Prosper202\Click\TrackingBaseUrl;
use Prosper202\Click\UnsavedClickRedirects;
use Prosper202\Database\Connection;
use Prosper202\Database\PrereleaseRepair;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Database\TablePartitions;
use Prosper202\GeoIp\CityDatabase;
use Prosper202\GeoIp\RefreshStore;
use Prosper202\HostSurvey\HostProbe;
use Prosper202\Http\TrustedProxies;
use Prosper202\Http\UnlistedProxySighting;
use Prosper202\License\InstallLicence;
use Prosper202\Notifications\OutboxBacklog;
use Prosper202\PaymentNotification\ProviderReceiptSchema;
use Prosper202\Setup\Preflight;
use Prosper202\Setup\PreflightProbe;
use Prosper202\Update\ReleaseFileList;

/**
 * GET /system/diagnostics, and the file Account › Settings downloads: what
 * support asks about an install, for its operator to attach to a ticket.
 *
 * It leaves the install, so it is a list of what goes in, never a dump with
 * parts taken out. Each part is read on its own: one that fails is named in
 * `could_not_read`, since the install it is made on is often a broken one.
 *
 * @phpstan-type Part \Closure(): (array<array-key, mixed>)
 */
final class DiagnosticsController
{
    public const int FORMAT = 1;

    private const int ERRORS = 20;
    private const int LARGEST_TABLES = 15;
    private const int CHANGED_FILES = 50;

    private const string HOLDS = 'Versions, the server\'s settings, how the cron job, reports, GeoIP database and'
        . ' updates stand, the tracking domain, and the last database errors with their values taken out.';
    private const string LEAVES_OUT = 'Passwords, keys, tokens and other secrets, clicks, visitors, sales, campaigns,'
        . ' users, and anyone\'s IP or email address. The PHP error log is not read: look there yourself.';

    private readonly Connection $conn;
    private readonly string $root;

    public function __construct(private readonly \mysqli $db, private readonly int $userId, ?string $root = null)
    {
        $this->conn = new Connection($this->db);
        $this->root = $root ?? dirname(__DIR__, 3);
    }

    /**
     * @param array<string, mixed>|null $server the request ($_SERVER)
     * @return array{data: array<string, mixed>}
     */
    public function bundle(?string $memcacheHost = null, ?array $server = null): array
    {
        require_once $this->root . '/202-config/version.php'; // not loaded on every path the API runs
        $now = time();
        $server ??= $_SERVER;
        $parts = [
            'prosper202' => $this->release(...),
            'database_schema' => $this->schema(...),
            'php' => self::php(...),
            'server' => fn (): array => $this->server($server),
            'requirements' => $this->requirements(...),
            'database' => fn (): array => $this->database($now),
            'memcache' => static fn (): array => AdministrationController::memcache($memcacheHost),
            'cron' => fn (): array => $this->cron($now),
            'reports' => $this->reports(...),
            'geoip' => fn (): array => $this->geoip($now),
            'address' => fn (): array => $this->address($server, $now),
            'clicks' => $this->clicks(...),
            'database_errors' => $this->errors(...),
        ];
        $read = [];
        $failed = [];
        foreach ($parts as $name => $part) {
            try {
                $read[$name] = $part();
            } catch (\Throwable $e) {
                error_log("Diagnostics: the part \"{$name}\" could not be read: " . $e->getMessage());
                $read[$name] = null;
                $failed[] = $name;
            }
        }

        return ['data' => [
            'about' => [
                'format' => self::FORMAT,
                'made_at' => self::at($now),
                'holds' => self::HOLDS,
                'leaves_out' => self::LEAVES_OUT,
            ],
            // A part named here is null below; the PHP error log says why.
            'could_not_read' => $failed,
        ] + $read];
    }

    /** @return array<string, mixed> */
    private function release(): array
    {
        $changed = ReleaseFileList::changed($this->root);

        return [
            'version' => PROSPER202_VERSION,
            'licence' => InstallLicence::of($this->db)->state()->standing->value,
            // null when this install does not carry the list of what was released (a git checkout).
            'files_changed' => $changed === null ? null : count($changed),
            'files_changed_names' => $changed === null ? null : array_slice($changed, 0, self::CHANGED_FILES),
        ];
    }

    /** @return array<string, mixed> */
    private function schema(): array
    {
        $row = $this->one('SELECT version FROM 202_version LIMIT 1');
        $stored = $row === null ? null : (string) $row['version'];
        $here = array_column(
            $this->all('SELECT table_name AS name FROM information_schema.TABLES WHERE table_schema = DATABASE()'),
            'name'
        );

        return [
            'version' => $stored,
            'upgrade_needed' => $stored !== PROSPER202_VERSION
                || PrereleaseRepair::needed($this->db, (string) $stored)
                || ProviderReceiptSchema::needsRepair($this->db),
            'missing_tables' => array_values(array_diff(TableRegistry::getAllTables(), $here)),
        ];
    }

    /** @return array<string, mixed> */
    private static function php(): array
    {
        $extensions = [];
        foreach (get_loaded_extensions() as $extension) {
            $extensions[$extension] = (string) phpversion($extension);
        }
        ksort($extensions, SORT_FLAG_CASE | SORT_STRING);
        $settings = [];
        $asked = ['memory_limit', 'max_execution_time', 'max_input_time', 'max_input_vars', 'post_max_size',
            'upload_max_filesize', 'display_errors', 'log_errors', 'opcache.enable', 'opcache.validate_timestamps',
            'opcache.memory_consumption', 'disable_functions', 'allow_url_fopen'];
        foreach ($asked as $setting) {
            $value = ini_get($setting);
            $settings[$setting] = $value === false ? null : $value;
        }

        return [
            'version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'time_zone' => date_default_timezone_get(),
            'settings' => $settings,
            // Whether, never what: both are paths, which name the hosting account.
            'open_basedir_set' => (string) ini_get('open_basedir') !== '',
            'error_log_set' => (string) ini_get('error_log') !== '',
            'extensions' => $extensions,
        ];
    }

    /**
     * @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    private function server(array $server): array
    {
        $software = $server['SERVER_SOFTWARE'] ?? null;
        $host = (new HostProbe())->values((string) $this->db->server_info);

        return [
            'system' => PHP_OS_FAMILY . ' ' . php_uname('r') . ' ' . php_uname('m'),
            'web_server' => is_string($software) ? substr($software, 0, 200) : null,
            'control_panel' => $host->panel,
            'container' => $host->container,
        ];
    }

    /**
     * The installer's checks, without their messages, which name the server's
     * user, and without the address's, which make requests.
     *
     * @return list<array{check: string, status: string, observed: string}>
     */
    private function requirements(): array
    {
        $report = (new Preflight(new PreflightProbe($this->root, $this->db, false), null))->report();
        $checks = [];
        foreach ($report['checks'] as $check) {
            if ($check['group'] === 'server' && $check['id'] !== 'cron') {
                $checks[] = [
                    'check' => $check['label'],
                    'status' => $check['status'],
                    'observed' => $check['observed'],
                ];
            }
        }

        return $checks;
    }

    /** @return array<string, mixed> */
    private function database(int $now): array
    {
        $settings = $this->one(
            'SELECT @@sql_mode AS sql_mode, @@time_zone AS time_zone, @@max_connections AS max_connections,'
            . ' @@max_allowed_packet AS max_allowed_packet, @@innodb_buffer_pool_size AS innodb_buffer_pool_size,'
            . ' @@innodb_lock_wait_timeout AS innodb_lock_wait_timeout, UNIX_TIMESTAMP() AS clock'
        ) ?? [];
        $clock = (int) ($settings['clock'] ?? 0);
        unset($settings['clock']);
        $size = $this->one(
            'SELECT COUNT(*) AS tables_here, COALESCE(SUM(data_length + index_length), 0) AS size'
            . ' FROM information_schema.TABLES WHERE table_schema = DATABASE()'
        );
        $largest = $this->all(
            'SELECT table_name AS name, table_rows AS rows_estimate, data_length + index_length AS size'
            . ' FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name LIKE \'202\\_%\''
            . ' ORDER BY data_length + index_length DESC, table_name LIMIT ' . self::LARGEST_TABLES
        );
        $partitions = TablePartitions::read($this->db);

        return [
            'version' => (string) $this->db->server_info,
            'settings' => $settings,
            // Seconds the database's clock is ahead of PHP's.
            'clock_ahead_seconds' => $clock - $now,
            'tables' => (int) ($size['tables_here'] ?? 0),
            'size_bytes' => (int) ($size['size'] ?? 0),
            'largest_tables' => array_map(static fn (array $row): array => [
                'table' => (string) $row['name'],
                'rows_estimate' => (int) $row['rows_estimate'],
                'size_bytes' => (int) $row['size'],
            ], $largest),
            'partitions' => $partitions['state'],
            'unpartitioned_tables' => array_column($partitions['unpartitioned'], 'table'),
        ];
    }

    /** @return array<string, mixed> */
    private function cron(int $now): array
    {
        $jobs = [];
        foreach ($this->all('SELECT cronjob_type, cronjob_time FROM 202_cronjobs ORDER BY cronjob_type') as $row) {
            $jobs[(string) $row['cronjob_type']] = self::at((int) $row['cronjob_time']);
        }
        $backlog = OutboxBacklog::read($this->conn, $now);
        $last = $backlog['cron_last_run'];

        return [
            'last_run_at' => $last === null ? null : self::at($last),
            'last_run_seconds_ago' => $last === null ? null : max(0, $now - $last),
            'jobs' => (object) $jobs,
            'traffic_source_postbacks_overdue' => $backlog['overdue'],
        ];
    }

    /** @return array<string, mixed> */
    private function reports(): array
    {
        $tasks = $this->one(
            'SELECT COUNT(*) AS total, COALESCE(SUM(processed), 0) AS done FROM 202_dataengine_job'
        );
        $hours = $this->one('SELECT COUNT(*) AS waiting FROM 202_dirty_hours WHERE processed = 0');

        return [
            'tasks_total' => (int) ($tasks['total'] ?? 0),
            'tasks_done' => (int) ($tasks['done'] ?? 0),
            'hours_waiting' => (int) ($hours['waiting'] ?? 0),
            // null once done.
            'reclick_backfill' => (new ReClickBackfill($this->conn))->progress(),
            'repeat_visit_backfill' => (new RepeatVisitBackfill($this->conn))->progress(),
        ];
    }

    /** @return array<string, mixed> */
    private function geoip(int $now): array
    {
        $installed = CityDatabase::status(CityDatabase::PATH, $now);
        $refresh = (new RefreshStore($this->conn))->read()->toArray($installed, $now);

        return [
            'state' => $installed->state,
            'built_on' => $installed->builtOn(),
            'age_days' => $installed->ageDays,
            'refresh_set_up' => $refresh['configured'],
            'refresh_last_outcome' => $refresh['last_outcome'],
            'refresh_last_attempt_at' => $refresh['last_attempt_at'] === null
                ? null
                : self::at($refresh['last_attempt_at']),
        ];
    }

    /**
     * @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    private function address(array $server, int $now): array
    {
        $row = $this->one('SELECT user_tracking_domain FROM 202_users_pref WHERE user_id = ? LIMIT 1', [$this->userId]);
        $proxy = UnlistedProxySighting::read($this->root);
        $proxies = TrustedProxies::fromEnvironment();

        return [
            'tracking_domain' => (string) ($row['user_tracking_domain'] ?? ''),
            'opened_at' => TrackingBaseUrl::requestOrigin($server) . TrackingBaseUrl::installPath($server, $this->root),
            'base_path' => TrackingBaseUrl::pathSummary(),
            'trusted_proxies' => match (true) {
                getenv(TrustedProxies::ENV) === false => 'not set: Cloudflare\'s',
                $proxies->error() !== null => 'the setting cannot be used',
                $proxies->isEmpty() => 'none',
                default => 'set',
            },
            // A proxy in front of this install that it is not told to trust.
            'unlisted_proxy' => UnlistedProxySighting::warning($proxy, $proxies, $now) !== null,
        ];
    }

    /** @return array<string, mixed> */
    private function clicks(): array
    {
        $unsaved = UnsavedClickRedirects::read($this->root);

        return [
            'recorded' => ClicksRecorded::total($this->conn),
            // Visitors this web server sent on while the database was out of reach.
            'redirected_unsaved' => $unsaved['count'],
            'redirected_unsaved_state' => $unsaved['state'],
            'redirected_unsaved_last_at' => $unsaved['last_at'] === null ? null : self::at($unsaved['last_at']),
        ];
    }

    /** @return list<array{at: string, message: string, statement: string}> */
    private function errors(): array
    {
        return array_map(
            static fn (array $row): array => [
                'at' => self::at((int) $row['mysql_error_time']),
                'message' => RedactedError::message((string) $row['mysql_error_text']),
                'statement' => RedactedError::statement((string) $row['mysql_error_sql']),
            ],
            $this->all(
                'SELECT mysql_error_time, mysql_error_text, mysql_error_sql FROM 202_mysql_errors'
                . ' ORDER BY mysql_error_id DESC LIMIT ' . self::ERRORS
            )
        );
    }

    private static function at(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    /**
     * @param list<int> $values
     * @return array<string, mixed>|null
     */
    private function one(string $sql, array $values = []): ?array
    {
        $stmt = $this->conn->prepareRead($sql);
        if ($values !== []) {
            $this->conn->bind($stmt, str_repeat('i', count($values)), $values);
        }

        return $this->conn->fetchOne($stmt);
    }

    /** @return list<array<string, mixed>> */
    private function all(string $sql): array
    {
        return $this->conn->fetchAll($this->conn->prepareRead($sql));
    }
}
