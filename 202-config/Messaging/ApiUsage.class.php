<?php

declare(strict_types=1);

require_once __DIR__ . '/Analytics.class.php';

/**
 * Product analytics for the v3 API, which the CLI, `p202 mcp` and the hosted
 * AI connector all go through: which kind of client a user works with (once
 * a day per client), and the setup milestones a create through the API
 * reaches, the same names the web pages record. Analytics tier, so nothing is
 * recorded without consent. Never carries a request body, a name, a URL or an
 * address; never throws into the request.
 */
final class ApiUsage
{
    public const CLIENT_CLI = 'cli';                    // the Go CLI and `p202 mcp`
    public const CLIENT_AI_CONNECTOR = 'ai_connector';  // a hosted AI app connected through AiConnect
    public const CLIENT_API = 'api';                    // any other API key

    /** Successful writes that are setup milestones: [method, path pattern, event]. */
    private const MILESTONES = [
        ['POST', '#^/campaigns$#', 'aff_campaign_added'],
        ['POST', '#^/aff-networks$#', 'aff_network_added'],
        ['POST', '#^/ppc-networks$#', 'traffic_source_added'],
        ['POST', '#^/trackers$#', 'tracker_created'],
        ['POST', '#^/rotators$#', 'rotator_created'],
        ['POST', '#^/landing-pages$#', 'landing_page_added'],
        ['POST', '#^/text-ads$#', 'text_ad_added'],
        ['POST', '#^/goals$#', 'goal_created'],
        ['POST', '#^/(attribution/)?apps$#', 'mobile_app_registered'],
        ['POST', '#^/sync/jobs$#', 'sync_job_created'],
        ['PUT', '#^/users/\d+/click-filter$#', 'click_filter_changed'],
        ['POST', '#^/users/\d+/click-filter/entries$#', 'click_filter_changed'],
        ['PUT', '#^/users/\d+/click-filter/entries/\d+$#', 'click_filter_changed'],
    ];

    /** The milestone a successful request is, or null. */
    public static function milestoneFor(string $method, string $path): ?string
    {
        $method = strtoupper($method);
        $path = '/' . trim($path, '/');
        foreach (self::MILESTONES as [$m, $pattern, $event]) {
            if ($m === $method && preg_match($pattern, $path) === 1) {
                return $event;
            }
        }
        return null;
    }

    /** The client kind from what the request already established. */
    public static function clientKind(bool $aiConnection, string $userAgent): string
    {
        if ($aiConnection) {
            return self::CLIENT_AI_CONNECTOR;
        }
        if (str_starts_with($userAgent, 'p202-cli/')) {
            return self::CLIENT_CLI;
        }
        return self::CLIENT_API;
    }

    /**
     * The APCu key that says api_used was recorded today. APCu is shared by
     * every install a PHP server runs, and two may share a directory but not
     * a database (or the reverse), so the key names both.
     */
    public static function dayKey(mysqli $db, int $userId, string $client, string $day): string
    {
        $database = $GLOBALS['dbname'] ?? null;
        if (!is_string($database) || $database === '') {
            $found = $db->query('SELECT DATABASE()');
            if (!($found instanceof mysqli_result)) {
                throw new \RuntimeException('the database name could not be read');
            }
            $database = (string) ($found->fetch_row()[0] ?? '');
            $found->free();
            if ($database === '') {
                throw new \RuntimeException('no database is selected');
            }
        }

        return 'p202_api_used:' . md5(dirname(__DIR__, 2) . "\0" . $database) . ':' . $userId . ':' . $client . ':' . $day;
    }

    /**
     * Record what a finished request means: api_used once per day per
     * client, and its milestone when it was a real (not dry-run, not staged)
     * successful write.
     */
    /**
     * @param callable(): string $clientKind read only for a successful request (it may query)
     */
    public static function record(mysqli $db, int $userId, callable $clientKind, string $method, string $path, int $status, bool $preview): void
    {
        if ($userId <= 0 || $status < 200 || $status >= 300) {
            return;
        }
        try {
            $milestone = $preview ? null : self::milestoneFor($method, $path);
            // api_used once a day per client: after the first request of the
            // day an APCu key lets a request with no milestone skip the
            // consent and event queries. $clientKind is clientKind(), so an
            // AI connection is told first, then the CLI by its User-Agent.
            $client = $clientKind();
            $dayKey = self::dayKey($db, $userId, $client, date('Y-m-d'));
            $apcu = function_exists('apcu_fetch') && (bool) ini_get('apc.enabled');
            if ($milestone === null && $apcu && apcu_fetch($dayKey) !== false) {
                return;
            }
            if (!ConsentPolicy::analyticsAllowed($db, $userId)) {
                return;
            }
            $service = new MessagingService($db, $userId, []);
            $meta = ['client' => $client];
            // Today in PHP's zone, the day dayKey() names.
            if (!$service->hasEventSince('api_used', \Prosper202\Report\LocalDay::startOf(time(), date_default_timezone_get()), $meta)) {
                $service->recordEvent('api_used', $meta, 'analytics');
            }
            if ($apcu) {
                apcu_store($dayKey, 1, 86400);
            }
            if ($milestone !== null) {
                $service->recordEvent($milestone, ['via' => $client], 'analytics');
            }
        } catch (\Throwable $e) {
            error_log('[Analytics] API usage not recorded: ' . $e->getMessage());
        }
    }
}
