<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\PayloadKeys;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\RequestFlagsRetention;
use Prosper202\Click\TrackingBaseUrl;
use Prosper202\Click\UnsavedClickRedirects;
use Prosper202\Database\Connection;
use Prosper202\GeoIp\CityDatabase;
use Prosper202\GeoIp\RefreshStore;
use Prosper202\HostSurvey\HostProbe;
use Prosper202\HostSurvey\HostSurvey;
use Prosper202\HostSurvey\HostValues;
use Prosper202\HostSurvey\ValueRefused;
use Prosper202\InboundLog\InboundLog;
use Prosper202\PaymentNotification\CurrencyMismatch;
use Prosper202\PaymentNotification\HeldNotifications;
use Prosper202\PaymentNotification\HeldReplay;
use Prosper202\PaymentNotification\JVZoo\JVZooKey;
use Prosper202\PaymentNotification\JVZoo\JVZooRole;
use Prosper202\PaymentNotification\JVZoo\RolelessTraffic;
use Prosper202\PaymentNotification\Zaxaa\ZaxaaSignature;
use Prosper202\PaymentNotification\PayKickstart\PayKickstartKeys;
use Prosper202\Destinations\GeoReceiptSchema;
use Prosper202\PaymentNotification\ProviderReceiptSchema;
use Prosper202\PaymentNotification\Shopify\ShopifyWebhookSecret;
use Prosper202\Release\ReleaseNotes;
use Prosper202\Security\IntegrationSecretStore;
use Prosper202\User\SignInOutcome;

/**
 * Account › Settings (202-account/administration.php) and the endpoint URLs
 * of Account › API integrations (202-account/api-integrations.php), for this
 * install, as REST:
 *
 * - GET  /system/info                     what the page's tiles and System and
 *                                         PHP limits panels show
 * - GET  /system/login-log                the sign-in attempts it lists
 * - GET  /system/retention                automatic click-data deletion, how
 *   PUT  /system/retention                long clicks' request headers are
 *                                         kept, and a one-off deletion
 *                                         already scheduled
 * - POST /system/retention/delete-before  schedule the one-off deletion
 *                                         (`?dry_run=1` previews it)
 * - GET  /system/isp-lookup               the MaxMind ISP and carrier lookup
 *   PUT  /system/isp-lookup               switch
 * - GET  /system/host-survey              whether this install tells Tracking202
 *   PUT  /system/host-survey              what it runs on, and the values
 * - GET  /system/integrations             the IPN / postback URLs to paste
 *                                         into ClickBank, JVZoo, Zaxaa,
 *                                         PayKickstart and Shopify
 * - POST /system/integrations/record-held record the caller's notifications
 *                                         held for their currency
 *
 * The role permissions are the pages' (access_to_settings, and
 * access_to_api_integrations for the integrations), checked by the routes on
 * top of the /system group's Admin requirement; api/v3/index.php holds that
 * and AdministrationRoutesPermissionTest pins it (CLAUDE.md #5).
 *
 * Which preferences row each setting lives on is the reader's, not the
 * page's. The cron job reads automatic deletion, the one-off deletion and
 * the request headers' retention from user 1's row only
 * (202-cronjobs/index.php, AutoOptimizeDatabase(), ClearOldClicks() and
 * PruneRequestFlags()), so they are read and written there: a value on any
 * other row is one nothing acts on. ISP lookup is read by the redirects from
 * the row of the tracker's owner, so it is the caller's own, as on the page.
 *
 * Left out, because they call a remote service: AutoCron (the page registers
 * the install with Prosper202's hosted cron service before it stores the
 * switch) and "update available" (the page learns that from a feed on
 * my.tracking202.com). No route here makes a network request.
 */
final class AdministrationController
{
    /**
     * The tables the cron job's deletions remove a click's rows from, by
     * click_id: the list Prosper202\Click\ClickRetention deletes from, which
     * ClearOldClicks() and AutoOptimizeDatabase() in 202-cronjobs/index.php
     * both run, so the preview counts exactly what goes.
     */
    public const CLICK_DATA_TABLES = \Prosper202\Click\ClickRetention::TABLES;

    /** The most days the page's number input accepts (100 years). */
    public const MAX_AUTO_DELETE_DAYS = 36500;

    /** The sign-in attempts the page lists, and the most one request returns. */
    public const LOGIN_LOG_DEFAULT = 50;
    public const LOGIN_LOG_MAX = 500;

    /** The account the installer creates: the cron job reads its row. */
    private const INSTALL_OWNER = 1;

    /** The ISP databases getisp() reads, in the order it tries them. */
    private const ISP_DATABASES = ['GeoIP2-ISP.mmdb', 'GeoIPISP.dat'];

    /**
     * The integrations that receive a notification at a URL of this
     * install, as the Integrations page lists them: key => [name, what the
     * page calls the URL, the script, the preference holding its secret
     * (null: it needs none), the URL's query when it has one]. JVZoo has two
     * URLs, one for each role, verified with the same key (JVZooRole).
     */
    private const INTEGRATIONS = [
        'clickbank' => ['ClickBank', 'INS URL', 'tracking202/static/cb202.php', 'cb_key'],
        'jvzoo' => ['JVZoo', 'Affiliate IPN URL', JVZooRole::SCRIPT, JVZooKey::COLUMN, 'role=affiliate'],
        'jvzoo_vendor' => ['JVZoo', 'Vendor JVZIPN URL', JVZooRole::SCRIPT, JVZooKey::COLUMN, 'role=vendor'],
        'zaxaa' => ['Zaxaa', 'ZPN URL', 'tracking202/static/zpn.php', ZaxaaSignature::COLUMN],
        'paykickstart' => [
            'PayKickstart', 'IPN URL', 'tracking202/static/paykickstart.php', 'paykickstart_ipn_secret_keys',
        ],
        'shopify' => ['Shopify', 'Webhook URL', 'tracking202/static/shopify.php', ShopifyWebhookSecret::NAME],
    ];

    private readonly Connection $conn;

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
        $this->conn = new Connection($this->db);
    }

    // ─── GET /system/info ───────────────────────────────────────────────

    /**
     * The page's tiles (clicks recorded, database size, cron last ran,
     * DataEngine conversion), its System and PHP limits panels, and its GeoIP
     * database panel.
     *
     * @return array{data: array<string, mixed>}
     */
    public function info(?string $memcacheHost = null): array
    {
        if (!defined('PROSPER202_VERSION')) {
            require_once dirname(__DIR__, 3) . '/202-config/version.php';
        }
        $code = (string) PROSPER202_VERSION;

        return $this->guard(function () use ($code, $memcacheHost): array {
            $schemaRow = $this->one('SELECT version FROM 202_version LIMIT 1');
            $schema = $schemaRow === null ? null : (string) $schemaRow['version'];

            $counter = $this->one(
                "SELECT `AUTO_INCREMENT` - 1 AS clicks FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '202_clicks_counter'"
            );
            $size = $this->one(
                'SELECT COALESCE(SUM(data_length + index_length), 0) AS size
                 FROM information_schema.TABLES WHERE table_schema = DATABASE()'
            );
            $cron = $this->one('SELECT last_execution_time FROM 202_cronjob_logs WHERE id = 1 LIMIT 1');
            $engine = $this->one('SELECT COUNT(*) AS total, COALESCE(SUM(processed), 0) AS done FROM 202_dataengine_job');
            $keyword = $this->one('SELECT user_keyword_searched_or_bidded FROM 202_users_pref WHERE user_id = ? LIMIT 1', 'i', [$this->userId]);

            $total = (int) ($engine['total'] ?? 0);
            $done = (int) ($engine['done'] ?? 0);
            $lastRun = $cron === null ? null : (int) $cron['last_execution_time'];
            $now = time();
            $geoip = CityDatabase::status(CityDatabase::PATH, $now);
            $geoipRefresh = (new RefreshStore($this->conn))->read();
            $unsaved = UnsavedClickRedirects::read(dirname(__DIR__, 3));

            return ['data' => [
                'version' => $code,
                'schema_version' => $schema,
                'database_upgrade_needed' => $schema !== $code || ProviderReceiptSchema::needsRepair($this->db)
                    || GeoReceiptSchema::needsRepair($this->db),
                'php_version' => PHP_VERSION,
                'mysql_version' => (string) $this->db->server_info,
                'php_safe_mode' => (bool) ini_get('safe_mode'),
                'memcache' => self::memcache($memcacheHost),
                'php_limits' => [
                    'post_max_size' => (string) ini_get('post_max_size'),
                    'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
                    'max_input_time' => (string) ini_get('max_input_time'),
                    'max_execution_time' => (string) ini_get('max_execution_time'),
                ],
                'clicks_recorded' => $counter === null || $counter['clicks'] === null ? null : max(0, (int) $counter['clicks']),
                'database_size_bytes' => (int) ($size['size'] ?? 0),
                'cron_last_ran_at' => $lastRun,
                'cron_last_ran_seconds_ago' => $lastRun === null ? null : max(0, time() - $lastRun),
                // One task a minute: what the page's "time left" counts.
                'dataengine' => [
                    'tasks_total' => $total,
                    'tasks_done' => $done,
                    'percent_done' => $total === 0 ? 0.0 : round($done / $total * 100, 2),
                    'minutes_left' => max(0, $total - $done),
                ],
                'keyword_preference' => $keyword === null ? null : (string) $keyword['user_keyword_searched_or_bidded'],
                // The file location lookups read, from its own metadata, and
                // its refresh: whether each MaxMind credential is stored, never
                // the credential.
                'geoip_database' => $geoip->toArray(),
                'geoip_refresh' => $geoipRefresh->toArray($geoip, $now),
                // Clicks this web server redirected without saving while the
                // database was out of reach (UnsavedClickRedirects), with the
                // sentence Settings shows, or null.
                'unsaved_click_redirects' => $unsaved + [
                    'warning' => UnsavedClickRedirects::warning($unsaved, $now),
                ],
            ]];
        });
    }

    /**
     * GET /system/release-notes: the installed version's notes, or with
     * `since` those of every version after it, from the file this install
     * ships. An installed version the file has no notes for is said
     * (installed_version_has_notes), never answered with another version's.
     *
     * @param array<string, mixed> $params the query string
     * @return array{data: array<string, mixed>}
     */
    public function releaseNotes(array $params, ?string $file = null, ?string $installed = null): array
    {
        PayloadKeys::refuseUnknown($params, ['since'], 'the release notes');
        $since = $params['since'] ?? null;
        if (array_key_exists('since', $params) && (!is_string($since) || !ReleaseNotes::isVersion($since))) {
            throw new ValidationException('Invalid since', [
                'since' => 'must be a version, three or four numbers with dots and no v, as 1.9.76',
            ]);
        }
        if ($installed === null) {
            if (!defined('PROSPER202_VERSION')) {
                require_once dirname(__DIR__, 3) . '/202-config/version.php';
            }
            $installed = (string) PROSPER202_VERSION;
        }
        $notes = $file === null ? ReleaseNotes::read() : ReleaseNotes::read($file);
        $own = $notes->of($installed);
        $listed = $since === null ? ($own === null ? [] : [$installed => $own]) : $notes->since($since);
        $releases = [];
        foreach ($listed as $version => $changes) {
            $version = (string) $version;
            $releases[] = ['version' => $version, 'installed' => $version === $installed, 'notes' => $changes];
        }

        return ['data' => [
            'installed_version' => $installed,
            'installed_version_has_notes' => $own !== null,
            'latest_version_with_notes' => $notes->latest(),
            'since' => $since,
            'releases' => $releases,
        ]];
    }

    /**
     * Whether a memcache extension is loaded and its server answers, as
     * connect.php decides it for every page (the server is $mchost from
     * 202-config.php, port 11211). For the memcached extension, adding a
     * server contacts nothing, so it is asked for its version instead.
     *
     * @return array{installed: bool, running: bool}
     */
    private static function memcache(?string $host): array
    {
        $host = $host === null || $host === '' ? '127.0.0.1' : $host;
        if (extension_loaded('memcache') && class_exists('Memcache')) {
            $client = new \Memcache();
            $running = @$client->connect($host, 11211, 1);
            if ($running) {
                @$client->close();
            }
            return ['installed' => true, 'running' => (bool) $running];
        }
        if (extension_loaded('memcached') && class_exists('Memcached')) {
            $client = new \Memcached();
            // getVersion() answers 255.255.255 for a server it could not reach.
            $versions = @$client->addServer($host, 11211) ? @$client->getVersion() : false;
            $running = is_array($versions) && array_filter(
                $versions,
                static fn (mixed $v): bool => is_string($v) && $v !== '' && $v !== '255.255.255'
            ) !== [];
            return ['installed' => true, 'running' => $running];
        }
        return ['installed' => false, 'running' => false];
    }

    // ─── GET /system/login-log ──────────────────────────────────────────

    /**
     * Sign-in attempts, newest first: who, when, from which address, and
     * how it ended (status: passed, failed, or not_completed for a right
     * password whose sign-in a database failure stopped, which the throttle
     * does not count; login_success is true for passed alone). Only those
     * columns: the table also holds the attempt's serialized request and, on
     * old installs, the password typed (202-login.php stores "[filtered]"
     * now; rows from before it did not).
     *
     * @param array<string, mixed> $params limit: 1-500, default 50 (what the page shows);
     *                                     status: one outcome's attempts only
     * @return array<string, mixed>
     */
    public function loginLog(array $params): array
    {
        $unknown = array_diff(array_map('strval', array_keys($params)), ['limit', 'status']);
        if ($unknown !== []) {
            throw new ValidationException(
                'Unknown parameter(s): ' . implode(', ', $unknown),
                array_fill_keys($unknown, 'is not accepted here (accepted: limit, status)')
            );
        }
        $limit = self::LOGIN_LOG_DEFAULT;
        if (array_key_exists('limit', $params)) {
            $raw = $params['limit'];
            if (!is_string($raw) || preg_match('/^[1-9][0-9]{0,3}$/D', $raw) !== 1 || (int) $raw > self::LOGIN_LOG_MAX) {
                throw new ValidationException('Invalid limit', ['limit' => 'must be a whole number from 1 to ' . self::LOGIN_LOG_MAX]);
            }
            $limit = (int) $raw;
        }
        $only = null;
        if (array_key_exists('status', $params)) {
            $only = SignInOutcome::fromStatus($params['status']);
            if ($only === null) {
                throw new ValidationException(
                    'Invalid status',
                    ['status' => 'must be one of ' . implode(', ', SignInOutcome::statuses())]
                );
            }
        }

        $rows = $this->guard(fn (): array => $this->all(
            'SELECT login_id, user_name, ip_address, login_time, login_success
             FROM 202_users_log' . ($only === null ? '' : ' WHERE ' . $only->sqlCondition()) . '
             ORDER BY login_id DESC LIMIT ?',
            'i',
            [$limit]
        ));

        return [
            'data' => array_map(static function (array $row): array {
                $outcome = SignInOutcome::fromStored($row['login_success']);

                return [
                    'login_id' => (int) $row['login_id'],
                    'user_name' => (string) $row['user_name'],
                    'ip_address' => (string) $row['ip_address'],
                    'login_time' => (int) $row['login_time'],
                    'login_success' => $outcome === SignInOutcome::Passed,
                    'status' => $outcome?->status() ?? SignInOutcome::UNKNOWN_STATUS,
                ];
            }, $rows),
            'meta' => ['limit' => $limit, 'status' => $only?->status()],
        ];
    }

    // ─── GET|PUT /system/retention ──────────────────────────────────────

    /**
     * Automatic deletion (click data older than auto_delete_days goes, from
     * the first cron run after midnight; 0 keeps it all), how long a click's
     * request headers are kept (request_headers_days, deleted by the hourly
     * cron tier; never longer than the click, which takes them with it), and
     * the one-off deletion scheduled through delete-before, if any: the cron job
     * deletes, in batches, every click all of whose rows were recorded
     * before cutoff_time — or, for an id an earlier version scheduled
     * (cutoff_time null), every click whose id is below through_click_id.
     *
     * @return array{data: array<string, mixed>}
     */
    public function retention(): array
    {
        return ['data' => $this->guard(fn (): array => $this->retentionState($this->ownerPrefs()))];
    }

    /**
     * Set automatic deletion and how long request headers are kept, as the
     * page's Save buttons do: auto_delete_days a whole number of days from 0
     * (keep everything) to 36500, request_headers_days one from 1 to 36500.
     * Either or both; what is not sent stays as it is.
     *
     * @param array<string, mixed> $payload {auto_delete_days?, request_headers_days?}
     * @return array{data: array<string, mixed>}
     */
    public function setRetention(array $payload): array
    {
        PayloadKeys::refuseUnknown(
            $payload,
            ['auto_delete_days', 'request_headers_days'],
            'the retention setting',
            self::NO_PREVIEW
        );
        if (!array_key_exists('auto_delete_days', $payload) && !array_key_exists('request_headers_days', $payload)) {
            throw new ValidationException('auto_delete_days or request_headers_days is required', [
                'auto_delete_days' => 'a whole number of days from 0 (keep every click) to ' . self::MAX_AUTO_DELETE_DAYS,
                'request_headers_days' => 'a whole number of days from ' . RequestFlagsRetention::MIN_DAYS . ' to '
                    . RequestFlagsRetention::MAX_DAYS . ' to keep clicks\' request headers',
            ]);
        }
        $days = null;
        if (array_key_exists('auto_delete_days', $payload)) {
            $days = self::wholeDays($payload['auto_delete_days'], 0, self::MAX_AUTO_DELETE_DAYS);
            if ($days === null) {
                throw new ValidationException('Invalid auto_delete_days', [
                    'auto_delete_days' => 'must be a whole number of days from 0 (keep every click) to ' . self::MAX_AUTO_DELETE_DAYS,
                ]);
            }
        }
        $headerDays = null;
        if (array_key_exists('request_headers_days', $payload)) {
            $headerDays = self::wholeDays(
                $payload['request_headers_days'],
                RequestFlagsRetention::MIN_DAYS,
                RequestFlagsRetention::MAX_DAYS
            );
            if ($headerDays === null) {
                throw new ValidationException('Invalid request_headers_days', [
                    'request_headers_days' => 'must be a whole number of days from ' . RequestFlagsRetention::MIN_DAYS
                        . ' to ' . RequestFlagsRetention::MAX_DAYS,
                ]);
            }
        }

        return ['data' => $this->guard(function () use ($days, $headerDays): array {
            $before = $this->ownerPrefs();
            try {
                $previousHeaderDays = RequestFlagsRetention::days($before['user_request_headers_days'] ?? null);
            } catch (\UnexpectedValueException $e) {
                // An unreadable stored value is replaced by a request that
                // sets it, and refused by one that leaves it, before writing.
                if ($headerDays === null) {
                    throw new ConflictException('the stored request header retention is not a number of days;'
                        . ' send request_headers_days to set it', ['field' => 'request_headers_days'], $e);
                }
                $previousHeaderDays = null;
            }
            // A field not sent binds NULL and keeps its value.
            $stmt = $this->conn->prepareWrite('UPDATE 202_users_pref SET'
                . ' user_auto_database_optimization_days = COALESCE(?, user_auto_database_optimization_days),'
                . ' user_request_headers_days = COALESCE(?, user_request_headers_days) WHERE user_id = ?');
            $this->conn->bind($stmt, 'iii', [$days, $headerDays, self::INSTALL_OWNER]);
            $this->conn->executeUpdate($stmt);
            try {
                $state = $this->retentionState($this->ownerPrefs());
            } catch (\Throwable $e) {
                throw new WriteCommittedException(
                    'the retention setting',
                    $e,
                    'The retention setting was saved, but it could not be read back afterwards. '
                    . 'GET /system/retention shows what is stored.'
                );
            }

            return [
                'previous_auto_delete_days' => (int) ($before['user_auto_database_optimization_days'] ?? 0),
                'previous_request_headers_days' => $previousHeaderDays,
            ] + $state;
        })];
    }

    /**
     * A JSON integer, or a string of digits as the form posts it, from $min
     * to $max; null for anything else. Read before any cast (CLAUDE.md #18):
     * true, 1.5, "30 days" and null are refused, never read as some other
     * number of days.
     */
    private static function wholeDays(mixed $raw, int $min, int $max): ?int
    {
        $digits = is_int($raw) ? (string) $raw : (is_string($raw) ? $raw : null);
        if ($digits === null || preg_match('/^(0|[1-9][0-9]{0,4})$/D', $digits) !== 1) {
            return null;
        }
        $days = (int) $digits;

        return $days < $min || $days > $max ? null : $days;
    }

    // ─── POST /system/retention/delete-before ───────────────────────────

    /**
     * Schedule the deletion of click data from before a day (the page's
     * Advanced › "Delete click data from before"). The page does not delete:
     * it stores a time on user 1's preferences, and the cron job deletes
     * every click all of whose rows were recorded before it, from
     * CLICK_DATA_TABLES, a batch of clicks from every table in one
     * transaction (Prosper202\Click\ClickRetention), for every account on the
     * install. It cannot be undone.
     *
     * The time is midnight that begins `before`, in the caller's time zone.
     * A dry run answers it as cutoff_time with what the cron job would
     * delete before it now, counted by the selection the cron job deletes by
     * (ClickRetention::countOlderThan()): a click re-clicked on or after the
     * day is not in it, and is not deleted. The write carries cutoff_time
     * back and stores it only if it is still the time the day names (the
     * account's zone can change in between), so it never schedules a
     * different cutoff than was previewed.
     *
     * This used to store an id — the newest click recorded at or before the
     * day — and the cron job deleted the clicks below it, which is not the
     * same thing: ids are not in time order (ClickRetention says why), so a
     * click re-clicked after the day went, and the newest click from before
     * it stayed. An id scheduled that way is still honoured; any schedule
     * made here replaces it.
     *
     * @param array<string, mixed> $payload {before: YYYY-MM-DD, cutoff_time: the dry run's}
     * @return array{data: array<string, mixed>}
     */
    public function scheduleDeletion(array $payload, bool $dryRun): array
    {
        PayloadKeys::refuseUnknown($payload, ['before', 'cutoff_time'], 'a scheduled deletion', self::QUERY_NOT_BODY);
        $timezone = $this->accountZone();
        $before = self::day($payload, $timezone);
        $cutoff = $before->getTimestamp();

        if (!$dryRun) {
            if (!array_key_exists('cutoff_time', $payload)) {
                throw new ValidationException('cutoff_time is required', [
                    'cutoff_time' => 'is required to schedule the deletion: send the request with ?dry_run=1 first and confirm the cutoff_time it answers',
                ]);
            }
            $confirmed = $payload['cutoff_time'];
            if (!is_int($confirmed) || $confirmed < 1) {
                throw new ValidationException('Invalid cutoff_time', [
                    'cutoff_time' => 'must be the cutoff_time a dry run answered: a positive whole number',
                ]);
            }
            if ($confirmed !== $cutoff) {
                throw new ConflictException(
                    'cutoff_time ' . $confirmed . ' is not the time ' . $before->format('Y-m-d') . ' begins now (' . $cutoff
                    . ' in ' . $timezone->getName() . '): the account\'s time zone changed after the dry run, or the time is not '
                    . 'the one the dry run answered. Nothing was scheduled. Run the request again with ?dry_run=1 and confirm '
                    . 'the cutoff_time it answers.',
                    ['cutoff_time' => $confirmed, 'current_cutoff_time' => $cutoff]
                );
            }
        }

        $answer = static fn (array $state, array $counts, bool $scheduled) => [
            'dry_run' => $dryRun,
            'scheduled' => $scheduled,
            'before' => $before->format('Y-m-d'),
            'timezone' => $timezone->getName(),
            'cutoff_time' => $cutoff,
            'clicks' => $counts['clicks'],
            'rows' => (object) $counts['rows'],
            'current' => $state['scheduled_deletion'],
        ];

        if ($dryRun) {
            return ['data' => $this->guard(fn (): array => $answer(
                $this->retentionState($this->ownerPrefs()),
                $this->clickRetention()->countOlderThan($cutoff),
                false
            ))];
        }

        return ['data' => $this->guard(function () use ($cutoff, $answer): array {
            // `current` is what was scheduled before this request, as in
            // the dry run's answer.
            $state = $this->retentionState($this->ownerPrefs());
            $scheduled = $this->conn->transaction(function () use ($cutoff): bool {
                // The row the cron reads, locked so two schedules cannot
                // interleave their check and their write.
                $stmt = $this->conn->prepareWrite('SELECT user_delete_data_before FROM 202_users_pref WHERE user_id = ? LIMIT 1 FOR UPDATE');
                $this->conn->bind($stmt, 'i', [self::INSTALL_OWNER]);
                if ($this->conn->fetchOne($stmt) === null) {
                    throw new DatabaseException('the Super user (user 1) has no 202_users_pref row; the cron job reads its settings there');
                }
                // Nothing from before the day: nothing to schedule, as the
                // page says.
                if (!$this->clickRetention()->anyOlderThan($cutoff)) {
                    return false;
                }
                // The time, and no id beside it: an id an earlier version
                // scheduled is replaced, as a new marker replaced it.
                $write = $this->conn->prepareWrite('UPDATE 202_users_pref SET user_delete_data_before = ?, user_delete_data_clickid = NULL WHERE user_id = ?');
                $this->conn->bind($write, 'ii', [$cutoff, self::INSTALL_OWNER]);
                $this->conn->executeUpdate($write);

                return true;
            });
            if (!$scheduled) {
                return $answer($state, ['clicks' => 0, 'rows' => array_fill_keys(self::CLICK_DATA_TABLES, 0)], false);
            }
            // The time is committed: a failure counting the rows must not
            // read as "nothing was scheduled" (CLAUDE.md #13).
            try {
                $counts = $this->clickRetention()->countOlderThan($cutoff);
            } catch (\Throwable $e) {
                throw new WriteCommittedException('the scheduled deletion', $e,
                    'The deletion was scheduled (cutoff_time ' . $cutoff . '), but its rows could not be counted afterwards. '
                    . 'GET /system/retention shows what is scheduled; sending the same request again schedules nothing more.');
            }

            return $answer($state, $counts, true);
        })];
    }

    private function clickRetention(): ClickRetention
    {
        return new ClickRetention($this->conn);
    }

    /**
     * @param array<string, mixed> $prefs user 1's row
     * @return array<string, mixed>
     */
    private function retentionState(array $prefs): array
    {
        ['before' => $cutoff, 'marker' => $marker] = ClickRetention::scheduled($prefs);
        $scheduled = null;
        if ($cutoff !== null) {
            // The day the cutoff falls on in the caller's zone: midnight
            // that begins it when the caller scheduled it; cutoff_time is
            // exact either way.
            $scheduled = [
                'before' => (new \DateTimeImmutable('@' . $cutoff))->setTimezone($this->accountZone())->format('Y-m-d'),
                'cutoff_time' => $cutoff,
                'through_click_id' => null,
                'clicks_remaining' => $this->clickRetention()->clicksOlderThan($cutoff),
            ];
        } elseif ($marker !== null) {
            // An id an earlier version scheduled: the day of the click it
            // names (the newest at or below it, which the deletion keeps),
            // and the clicks below it, each once however many visits a
            // re-click gave it, as ClickRetention counts them.
            $at = $this->one('SELECT click_time FROM 202_clicks WHERE click_id <= ? ORDER BY click_id DESC LIMIT 1', 'i', [$marker]);
            $remaining = $this->one(
                'SELECT COUNT(DISTINCT click_id) AS n FROM 202_clicks WHERE click_id < ?',
                'i',
                [$marker]
            );
            $scheduled = [
                'before' => $at === null ? null : (new \DateTimeImmutable('@' . (int) $at['click_time']))
                    ->setTimezone($this->accountZone())->format('Y-m-d'),
                'cutoff_time' => null,
                'through_click_id' => $marker,
                'clicks_remaining' => (int) ($remaining['n'] ?? 0),
            ];
        }

        return [
            'auto_delete_days' => (int) ($prefs['user_auto_database_optimization_days'] ?? 0),
            'request_headers_days' => RequestFlagsRetention::days($prefs['user_request_headers_days'] ?? null),
            'scheduled_deletion' => $scheduled,
        ];
    }

    /** @return array<string, mixed> user 1's preferences row, the one the cron job reads */
    private function ownerPrefs(): array
    {
        $row = $this->one(
            'SELECT user_auto_database_optimization_days, user_delete_data_before, user_delete_data_clickid,'
                . ' user_request_headers_days FROM 202_users_pref WHERE user_id = ? LIMIT 1',
            'i',
            [self::INSTALL_OWNER]
        );
        if ($row === null) {
            throw new DatabaseException('the Super user (user 1) has no 202_users_pref row; the cron job reads its settings there');
        }

        return $row;
    }

    /**
     * `before` as midnight of that day in $timezone: a real calendar day,
     * written YYYY-MM-DD, not after today (the page's date input stops at
     * today).
     *
     * @param array<string, mixed> $payload
     */
    private static function day(array $payload, \DateTimeZone $timezone): \DateTimeImmutable
    {
        if (!array_key_exists('before', $payload)) {
            throw new ValidationException('before is required', [
                'before' => 'is required: the day, YYYY-MM-DD in the account\'s time zone; click data from before it is deleted',
            ]);
        }
        $raw = $payload['before'];
        $day = is_string($raw) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $raw) === 1
            ? \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $timezone)
            : false;
        if ($day === false || $day->format('Y-m-d') !== $raw) {
            throw new ValidationException('Invalid before', ['before' => 'must be a calendar day written YYYY-MM-DD']);
        }
        $today = (new \DateTimeImmutable('now', $timezone))->format('Y-m-d');
        if ($raw > $today) {
            throw new ValidationException('Invalid before', [
                'before' => 'must not be after today (' . $today . ' in ' . $timezone->getName() . '): every click recorded so far is from before it',
            ]);
        }

        return $day;
    }

    /**
     * The caller's time zone, as the page reads the day after
     * AUTH::set_timezone(). A stored zone PHP does not know is refused,
     * never replaced by UTC: the wrong zone moves the cutoff by hours and
     * deletes clicks nobody chose (UpdateController reads the days of a CPC
     * update the same way).
     */
    private function accountZone(): \DateTimeZone
    {
        $row = $this->guard(fn (): ?array => $this->one('SELECT user_timezone FROM 202_users WHERE user_id = ? LIMIT 1', 'i', [$this->userId]));
        if ($row === null) {
            throw new DatabaseException('the authenticated user ' . $this->userId . ' has no 202_users row');
        }
        $name = trim((string) ($row['user_timezone'] ?? ''));
        if ($name === '') {
            $name = 'UTC';
        }
        if (!\Prosper202\Report\AccountZone::isZone($name)) {
            throw new ConflictException(
                'The account\'s time zone "' . $name . '" is not a zone this server knows, so its days cannot be read. '
                . 'Set user_timezone to an IANA zone such as America/New_York (PUT /users/' . $this->userId . ').'
            );
        }

        return new \DateTimeZone($name);
    }

    // ─── GET|PUT /system/isp-lookup ─────────────────────────────────────

    /**
     * Whether the redirects look up each visitor's ISP and carrier
     * (maxmind_isp on the caller's preferences, which the redirects read for
     * the trackers the caller owns), and whether the database it needs is
     * there.
     *
     * @return array{data: array<string, mixed>}
     */
    public function ispLookup(): array
    {
        return ['data' => $this->guard(fn (): array => $this->ispState())];
    }

    /**
     * Turn ISP lookup on or off, as the page's switch does: on only when
     * an ISP database file is in place.
     *
     * @param array<string, mixed> $payload {enabled: true|false}
     * @return array{data: array<string, mixed>}
     */
    public function setIspLookup(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['enabled'], 'the ISP lookup setting', self::NO_PREVIEW);
        if (!array_key_exists('enabled', $payload) || !is_bool($payload['enabled'])) {
            throw new ValidationException('enabled is required', ['enabled' => 'must be true (look up ISPs) or false']);
        }
        $enabled = $payload['enabled'];
        $database = self::ispDatabase();
        if ($enabled && $database['file'] === null) {
            throw new ValidationException(
                'The ISP database file is not there, so lookup stays off. Upload GeoIP2-ISP.mmdb (or legacy GeoIPISP.dat) to '
                . $database['dir'] . ', then turn it on.',
                ['enabled' => 'needs GeoIP2-ISP.mmdb or GeoIPISP.dat in ' . $database['dir']]
            );
        }

        return ['data' => $this->guard(function () use ($enabled): array {
            $stmt = $this->conn->prepareWrite('UPDATE 202_users_pref SET maxmind_isp = ? WHERE user_id = ?');
            $this->conn->bind($stmt, 'ii', [$enabled ? 1 : 0, $this->userId]);
            $this->conn->executeUpdate($stmt);

            return $this->ispState();
        })];
    }

    /** @return array<string, mixed> */
    private function ispState(): array
    {
        $row = $this->one('SELECT maxmind_isp FROM 202_users_pref WHERE user_id = ? LIMIT 1', 'i', [$this->userId]);
        if ($row === null) {
            throw new DatabaseException('user ' . $this->userId . ' has no 202_users_pref row');
        }
        $database = self::ispDatabase();

        return [
            'enabled' => (int) $row['maxmind_isp'] === 1,
            'database_file' => $database['file'],
            'database_dir' => $database['dir'],
            // The redirects cache their tracker row, the switch with it.
            'takes_effect' => 'within five minutes on live traffic',
        ];
    }

    /**
     * Where getisp() (connect2.php) looks for the ISP database, and which
     * file it would use: P202_GEO_DIR on container deployments, otherwise
     * 202-config/geo.
     *
     * @return array{dir: string, file: ?string}
     */
    private static function ispDatabase(): array
    {
        $dir = getenv('P202_GEO_DIR') ?: dirname(__DIR__, 3) . '/202-config/geo';
        foreach (self::ISP_DATABASES as $file) {
            if (file_exists($dir . '/' . $file)) {
                return ['dir' => $dir, 'file' => $file];
            }
        }

        return ['dir' => $dir, 'file' => null];
    }

    // ─── GET|PUT /system/host-survey ────────────────────────────────────

    /**
     * The hosting survey's answer (Prosper202\HostSurvey\HostSurvey) and the
     * values a yes would send: this server's own, `unknown` where it cannot
     * tell.
     *
     * @return array{data: array<string, mixed>}
     */
    public function hostSurvey(): array
    {
        return ['data' => $this->guard(fn (): array => $this->hostSurveyState())];
    }

    /**
     * Answer it, as the page does. A yes names all four values, the ones GET
     * shows, so that what is agreed to is what was seen; only an `unknown`
     * panel or container may be filled in.
     *
     * @param array<string, mixed> $payload {answer: "yes", values: {panel, container, php, database}} or {answer: "no"}
     * @return array{data: array<string, mixed>}
     */
    public function setHostSurvey(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['answer', 'values'], 'the hosting survey', self::NO_PREVIEW);
        PayloadKeys::refuse(
            PayloadKeys::objectErrors($payload, 'values', array_keys(HostValues::LISTS), 'the values agreed to')
        );
        $answer = $payload['answer'] ?? null;
        if ($answer !== HostSurvey::YES && $answer !== HostSurvey::NO) {
            throw new ValidationException('answer is required', ['answer' => 'must be yes (send the values) or no']);
        }
        $values = null;
        if ($answer === HostSurvey::YES) {
            if (!isset($payload['values'])) {
                throw new ValidationException(
                    'A yes names the values it agrees to send',
                    ['values' => 'must be an object with panel, container, php and database,'
                        . ' as GET /system/host-survey shows them']
                );
            }
            try {
                $values = HostValues::agreed($this->hostValues(), $payload['values']);
            } catch (ValueRefused $e) {
                throw new ValidationException(
                    'A value cannot be agreed to: ' . $e->getMessage(),
                    ['values.' . $e->field => $e->why]
                );
            }
        } elseif (array_key_exists('values', $payload)) {
            throw new ValidationException('A no sends no values', ['values' => 'must be left out when answer is no']);
        }

        return ['data' => $this->guard(function () use ($values): array {
            $survey = new HostSurvey($this->conn);
            $values !== null
                ? $survey->agree($values, $this->userId, time())
                : $survey->decline($this->userId, time());

            return $this->hostSurveyState();
        })];
    }

    /** @return array<string, mixed> */
    private function hostSurveyState(): array
    {
        $read = (new HostSurvey($this->conn))->read();

        return [
            'answer' => $read['answer'],
            'answered_at' => $read['answered_at'],
            'sent_at' => $read['sent_at'],
            'tries' => $read['tries'],
            'agreed_values' => $read['values']?->toArray(),
            'values' => $this->hostValues()->toArray(),
        ];
    }

    private function hostValues(): HostValues
    {
        return (new HostProbe())->values((string) $this->db->server_info);
    }

    // ─── GET /system/integrations ───────────────────────────────────────

    /**
     * The URLs the Integrations page tells you to paste into each network,
     * on the caller's tracking base (TrackingBaseUrl::buildForResponse():
     * the caller's own tracking domain, as the page reads the signed-in
     * user's, or the host this request used, and the install's path — the
     * base the page and the API's tracker links use; the server's own name
     * and port are an address no network reaches behind a proxy), and
     * whether the caller has stored the secret each one is checked with.
     * Never the secret.
     *
     * @param array<string, mixed>|null $server the request ($_SERVER)
     * @return array{data: array<string, mixed>}
     */
    public function integrations(?array $server = null): array
    {
        return ['data' => $this->guard(function () use ($server): array {
            $domain = $this->one('SELECT user_tracking_domain FROM 202_users_pref WHERE user_id = ? LIMIT 1', 'i', [$this->userId]);
            $base = TrackingBaseUrl::buildForResponse((string) ($domain['user_tracking_domain'] ?? ''), $server ?? $_SERVER, dirname(__DIR__, 3));
            $prefs = $this->one(
                'SELECT cb_key, cb_verified, jvzoo_ipn_secret_key, zaxaa_api_signature, user_slack_incoming_webhook,
                        paykickstart_ipn_secret_keys, user_account_currency,
                        jvzoo_roleless_role
                 FROM 202_users_pref WHERE user_id = ? LIMIT 1',
                'i',
                [$this->userId]
            ) ?? [];

            // What the page's payment cards say: the notifications held for their currency, and what
            // JVZoo's 1.9.56 URL received lately. Each is left out when it cannot be read (the table is
            // not there before the upgrade), never served as zero; the URLs are served either way.
            $held = null;
            $noRole = null;
            try {
                $held = (new HeldNotifications($this->db))->counts($this->userId);
            } catch (\Throwable $e) {
                error_log('GET /system/integrations: the held payment notifications could not be read: '
                    . $e->getMessage());
            }
            try {
                $noRole = RolelessTraffic::recent(
                    new InboundLog($this->db),
                    $this->userId,
                    time() - RolelessTraffic::WINDOW
                );
            } catch (\Throwable $e) {
                error_log('GET /system/integrations: the inbound log could not be read: ' . $e->getMessage());
            }
            $readAs = JVZooRole::fromQuery($prefs['jvzoo_roleless_role'] ?? null) ?? JVZooRole::AFFILIATE;

            $list = [];
            foreach (self::INTEGRATIONS as $key => $integration) {
                [$name, $label, $script, $secret] = $integration;
                $query = $integration[4] ?? '';
                $entry = [
                    'integration' => $key,
                    'name' => $name,
                    'label' => $label,
                    'url' => $base . $script . ($query !== '' ? '?' . $query : ''),
                    'secret_stored' => $secret === null ? null : trim((string) ($prefs[$secret] ?? '')) !== '',
                ];
                if ($key === 'clickbank') {
                    $entry['verified'] = (int) ($prefs['cb_verified'] ?? 0) === 1;
                }
                if ($secret === JVZooKey::COLUMN) {
                    // The key the endpoint signs with: one it cannot use is not stored.
                    $jvzooKey = $prefs[$secret] ?? null;
                    $entry['secret_stored'] = JVZooKey::stored(is_string($jvzooKey) ? $jvzooKey : null) !== null;
                }
                if ($secret === ShopifyWebhookSecret::NAME) {
                    // From the sealed store: opened to ask whether it verifies, served only as when it was set.
                    $now = time();
                    $store = new IntegrationSecretStore($this->conn);
                    $entry['secret_stored'] = ShopifyWebhookSecret::accountStores($this->conn, $this->userId);
                    $marker = $store->marker($this->userId, ShopifyWebhookSecret::NAME, $now);
                    $entry['secret_set_at'] = $marker['set_at'] ?? null;
                    $entry['previous_secret_expires_at'] = $marker['previous_expires_at'] ?? null;
                }
                if ($secret === ZaxaaSignature::COLUMN) {
                    $zaxaa = $prefs[$secret] ?? null;
                    $entry['secret_stored'] = ZaxaaSignature::stored(is_string($zaxaa) ? $zaxaa : null) !== null;
                }
                if ($key === 'paykickstart') {
                    // One key for each PayKickstart campaign; never the keys.
                    $keys = $prefs['paykickstart_ipn_secret_keys'] ?? null;
                    $entry['keys_stored'] = count(PayKickstartKeys::stored(is_string($keys) ? $keys : null)['keys']);
                    $entry['secret_stored'] = $entry['keys_stored'] > 0;
                }
                if ($held !== null && in_array($key, HeldReplay::SOURCES, true)) {
                    $entry['held_notifications'] = CurrencyMismatch::held(
                        $held,
                        $key,
                        (string) ($prefs['user_account_currency'] ?? '')
                    );
                }
                if ($key === 'jvzoo' && $noRole !== null) {
                    $entry['no_role_url'] = [
                        'read_as' => $readAs->value,
                        'vendor_no_affiliate' => $noRole->vendorNoAffiliate,
                        'refused' => $noRole->refused,
                        'as_affiliate' => $noRole->asAffiliate,
                        'as_vendor' => $noRole->asVendor,
                        'conflict' => $noRole->conflict,
                        'more' => $noRole->more,
                    ];
                }
                $list[] = $entry;
            }

            return ['base_url' => $base, 'integrations' => $list];
        })];
    }

    // ─── POST /system/integrations/record-held ──────────────────────────

    /**
     * The page's Record button: the caller's held notifications of one
     * integration, stated in the currency the account counts in now, go
     * through the processor (HeldReplay), at most HeldReplay::BATCH a
     * request. Sent twice, each is recorded once.
     *
     * @param array<string, mixed> $payload {integration: paykickstart|shopify|zaxaa}
     * @return array{data: array<string, mixed>}
     */
    public function recordHeld(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['integration'], 'recording held notifications', self::NO_PREVIEW);
        $integration = $payload['integration'] ?? null;
        if (!is_string($integration) || !in_array($integration, HeldReplay::SOURCES, true)) {
            throw new ValidationException('integration is required', [
                'integration' => 'must be one of ' . implode(', ', HeldReplay::SOURCES)
                    . ': the integrations that hold a notification stated in another currency',
            ]);
        }

        return ['data' => $this->guard(fn (): array => ['integration' => $integration]
            + (new HeldReplay($this->db))->replay($this->userId, $integration))];
    }

    // ─── Helpers ────────────────────────────────────────────────────────

    /**
     * @param list<int|string> $values
     * @return array<string, mixed>|null
     */
    private function one(string $sql, string $types = '', array $values = []): ?array
    {
        $stmt = $this->conn->prepareRead($sql);
        if ($types !== '') {
            $this->conn->bind($stmt, $types, $values);
        }

        return $this->conn->fetchOne($stmt);
    }

    /**
     * @param list<int|string> $values
     * @return list<array<string, mixed>>
     */
    private function all(string $sql, string $types, array $values): array
    {
        $stmt = $this->conn->prepareRead($sql);
        $this->conn->bind($stmt, $types, $values);

        return $this->conn->fetchAll($stmt);
    }

    /** A body key that belongs in the query string, said so when it is refused. */
    private const QUERY_NOT_BODY = [
        'dry_run' => 'goes in the query string, not the body: …?dry_run=1 previews; without it the request writes',
    ];

    /**
     * A body dry_run on a setting with no preview. It used to get
     * QUERY_NOT_BODY's "…?dry_run=1 previews", and the query string's
     * dry_run was then ignored, so following the advice changed the setting.
     */
    private const NO_PREVIEW = [
        'dry_run' => 'is not taken: this setting has no preview (?dry_run=1 is refused too); send the request without it to change the setting, and GET it to read the current value',
    ];

    /**
     * A database failure is a 500, never an answer: an unread setting must
     * not read as "off", nor an unread count as "nothing to delete".
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (\Api\V3\HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new DatabaseException('Administration: ' . $e->getMessage(), $e);
        }
    }
}
