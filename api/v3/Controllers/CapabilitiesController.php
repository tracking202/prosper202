<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Prosper202\License\ClickServerKeyValidator;
use Prosper202\License\Entitlement\LicenceState;
use Prosper202\License\InstallLicence;
use Prosper202\License\LicenceAnswerStore;
use Prosper202\License\MysqlLicenceAnswerStore;
use Prosper202\License\ShellAccessCache;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;

class CapabilitiesController
{
    /**
     * Verdicts already reached in this request, per key, so /capabilities
     * asks my.prosper202.com at most once per key on a cold cache. Holds
     * null for "no confirmed answer" too.
     *
     * @var array<string, bool|null>
     */
    private array $licenceChecks = [];

    /** Set when a licence check here refused only because ClickServer gave no answer. */
    private bool $licenceUnconfirmed = false;

    /** The refusal a gate gives when ClickServer gave no answer and the grace period does not cover the key. */
    public const LICENCE_UNCONFIRMED_MESSAGE = 'This install\'s licence could not be checked with Tracking202. '
        . 'Make sure this server can reach my.prosper202.com over HTTPS; the CLI and AI assistants work again once it can. '
        . 'For help, contact support@tracking202.com or the support chat.';

    /** Where a customer gets or reactivates the free licence, the newsletter included. */
    public const LICENCE_SUPPORT_URL = 'https://my.prosper202.com/api/customers/subscriptions/support';

    /**
     * The refusal when Tracking202 does not accept the install's ClickServer
     * key as an active licence. $what names what is free but needs it ("The
     * Prosper202 CLI is free", ...). The service refuses a key it does not
     * know and, for accounts made since 2026-10-01, a key whose account has
     * no CPM* newsletter subscription; the verdict does not say which, so the
     * message says what to do for both.
     */
    public static function notLicensedMessage(string $what): string
    {
        return $what . ', but it needs an active free ClickServer licence on this install, and Tracking202 '
            . 'did not accept the install\'s ClickServer API key as one. No paid subscription is needed. '
            . 'Get or reactivate your free licence at ' . self::LICENCE_SUPPORT_URL . ' (for accounts made '
            . 'since October 2026 it stays active with a CPM* newsletter subscription), then try again (the '
            . 'install checks a refusal again within five minutes). An install with no ClickServer API key '
            . 'enters a valid one on its api-key-required.php page.';
    }

    /**
     * How long a request that finds another one checking the same key waits
     * for that verdict to land in the cache: a little over the claimant's
     * own timeout (checkKey asks with 4 s).
     */
    public const CLAIM_WAIT_MS = 4500;

    /**
     * A claim older than this belongs to a claimant that has died: twice its
     * own check's budget (4 s), so a slow claimant is never taken for one.
     */
    public const DEAD_CLAIM_SECONDS = 8;

    /**
     * The requests the Go CLI may make without a licence: the API root and
     * /capabilities, so it can explain a refusal, the reads that say what is
     * wrong with an install (health, version, info), /system itself, which
     * no route serves (the router answers it), and the licence, which has to
     * be read and installed without one. Exact paths only; every other
     * route, every other /system write included, is gated.
     */
    public static function isCliGateExempt(string $method, string $path): bool
    {
        $path = rtrim($path, '/');
        if (in_array($path, ['', '/capabilities'], true)) {
            return true;
        }
        return in_array(strtoupper($method), ['GET', 'HEAD'], true)
            && in_array($path, ['/system', '/system/health', '/system/version', '/system/info'], true)
            // An install without a licence is given one here.
            || $path === '/system/licence' && in_array(strtoupper($method), ['GET', 'HEAD', 'POST'], true)
            || $path === '/system/licence/renew' && strtoupper($method) === 'POST';
    }

    /**
     * Whether a request comes from the Go CLI, the only client the licence
     * gate applies to. The legacy PHP CLI (cli/ApiClient.php, "p202-cli/1.0") is
     * deliberately not gated; the Go CLI sends "p202-cli/<version> (Go)".
     *
     * The User-Agent is the client's own claim, so this is a licensing
     * prompt for the product, not an access control: the same API key keeps
     * answering curl, the PHP CLI and the web app whatever the licence says,
     * and a Go CLI build that sent another User-Agent would too. Nothing
     * that must stay closed may rely on it (CLAUDE.md #16).
     */
    public static function isGoCliUserAgent(string $userAgent): bool
    {
        return str_starts_with($userAgent, 'p202-cli/') && str_contains($userAgent, '(Go)');
    }

    public function __construct(
        private readonly \mysqli $db,
        private readonly ?int $userId = null,
    ) {
    }

    public function versions(): array
    {
        return [
            'data' => [
                'preferred' => 'v3',
                'supported' => ['v3'],
            ],
        ];
    }

    public function capabilities(): array
    {
        return $this->document($this->cliAccess());
    }

    /**
     * Each feature's name and whether this install has it, with no licence
     * check: what an extension's manifest may require.
     *
     * @return array<string, bool>
     */
    public function featureSwitches(): array
    {
        return array_map(
            static fn (mixed $feature): bool => $feature !== false,
            $this->document(false)['data']['features']
        );
    }

    /** @return array<string, mixed> */
    private function document(bool $licensed): array
    {
        return [
            'data' => [
                'api_version' => 'v3',
                'entity_support' => $this->entitySupport(),
                'sync_features' => [
                    'diff' => true,
                    'sync_plan' => true,
                    'async_jobs' => true,
                    'incremental' => true,
                    'prune' => true,
                    'force_update' => true,
                    'server_fk_remap' => true,
                ],
                'features' => [
                    // Scoped API keys: creation accepts a scope; every route
                    // enforces <area>:read/<area>:write (see Auth::hasScope).
                    'api_key_scopes' => $this->apiKeyScopesEnabled(),
                    // Idempotency-Key honored on single POST creates across
                    // the operator surface (CRUD entities, conversions,
                    // rotators + rules, attribution models, users).
                    // LTV write endpoints keep their own upsert/dedup
                    // semantics; API-key creation is excluded (secret
                    // responses are never stored for replay).
                    'create_idempotency' => true,
                    // ?dry_run=1 on DELETE previews the delete (record +
                    // cascade counts) without performing it, across the
                    // operator surface: CRUD entities, conversions, rotators
                    // + rules, attribution models, users, API keys, roles.
                    // Unsupported endpoints reject rather than fall through.
                    'delete_dry_run' => true,
                    // Visitor-authored strings (keyword/city/region/ISP/
                    // browser/platform/device names) are stripped of
                    // control and bidirectional characters and length-capped
                    // at serialization (ResponseSanitizer).
                    'response_sanitization' => true,
                    // ?staged=1 on an operator-surface write records it as a
                    // proposal with a server-issued change id instead of
                    // executing; /staged-changes lists, applies, and
                    // discards. Applying re-runs the write in full against
                    // current state and the applier's credentials. The
                    // `stage` scope action mints propose-only keys.
                    'staged_writes' => true,
                    // The UI's Update section as REST, behind the same
                    // role permissions (access_to_update_section, and
                    // delete_individual_subids to delete subids):
                    // POST /clicks/cpc, /conversions/subids,
                    // /conversions/subids/delete, /conversions/subids/reset
                    // and /conversions/uploads, each with ?dry_run=1. Not
                    // stageable.
                    'update_section' => true,
                    // The UI's Setup section's code and per-source settings
                    // as REST, behind its role permissions
                    // (access_to_setup_section; to remove a variable,
                    // remove_traffic_source too): GET /landing-pages/{id}/code
                    // (Get LP Code), GET /conversions/postback-code
                    // (Postback / Pixel), and a traffic source's custom
                    // variables and an account's pixels under
                    // /ppc-networks/{id}/variables and /ppc-accounts/{id}/pixels.
                    'setup_section' => true,
                    // GET and POST /setup/tracking-check: whether tracking
                    // works, and a test click and conversion that show it.
                    // Not stageable.
                    'tracking_check' => true,
                    // GET /setup/progress: how far the account is from its
                    // first conversion, as Home's "Get started" shows it.
                    'setup_progress' => true,
                    // POST /trackers/check-links: Setup › Check Links, links
                    // checked as an ad platform is handed them and held to
                    // the caller's trackers. Reads only (trackers:read).
                    'tracking_link_check' => true,
                    // Account › Settings and the API integrations page's
                    // URLs for this install, behind Admin and the pages'
                    // permissions (access_to_settings,
                    // access_to_api_integrations): GET /system/info,
                    // /system/release-notes (from 1.9.80),
                    // /system/login-log, /system/retention (+ PUT, and
                    // POST /system/retention/delete-before with ?dry_run=1),
                    // /system/isp-lookup (+ PUT), /system/autocron
                    // (+ PUT, from 1.9.80), /system/integrations
                    // (+ POST /system/integrations/record-held).
                    // Not stageable.
                    'administration' => true,
                    // GET /system/traffic-source-owners, and POST
                    // /system/traffic-source-owners/repair and /split: the
                    // traffic sources Setup's rename moved out of their
                    // accounts' user before 1.9.79, and the repair and split
                    // an operator runs. Admin with access_to_settings. Not
                    // stageable.
                    'traffic_source_owners' => true,
                    // PUT /rotators/{id}/rules takes an empty set (every
                    // rule removed) and the redirector's own fields beside
                    // the set, written in one transaction; POST /rotators
                    // takes `rules`, the redirector and its set written
                    // together. A sync writes a redirector this way when
                    // the target advertises it.
                    'rotator_with_rules' => true,
                    // GET /reports/claims: each ad platform's claimed
                    // conversions beside the traffic source's own count
                    // (`p202 report claims`, the connector's report_claims).
                    'report_claims' => true,
                    // GET /reports/channel-mix: what each traffic source's
                    // spend adds to total sales, from the account's weeks
                    // (`p202 report channel-mix`, the connector's
                    // report_channel_mix).
                    'report_channel_mix' => true,
                    // GET /reports/refused-sales: the sales of visitors who
                    // refused tracking, counted by day and campaign with no
                    // visitor kept (`p202 report refused-sales`, the
                    // connector's report_refused_sales).
                    'report_refused_sales' => true,
                    // GET /reports/pacing: this month's spend forecast and
                    // the daily budget that lands it on budget or target
                    // (`p202 report pacing`, the connector's report_pacing).
                    'report_pacing' => true,
                    // GET /reports/skills[/{id}] and POST /reports/skills/check:
                    // the media buyer skills (SKILL.md for an AI assistant)
                    // written for the settings sent, and the format check
                    // (`p202 skill`, the connector's skill_list and skill_show).
                    'report_skills' => true,
                    // GET /reports/skills/updates, POST .../updates/check and
                    // PATCH .../updates/{id}: signed skill updates, what is
                    // served and the admin's check and mode (`p202 skill updates`).
                    'report_skill_updates' => true,
                    // GET /reports/payout?aff_campaign_id=: a campaign's
                    // default payout under the reports' rules (reports:read,
                    // masked for a role without access_to_campaign_data), so
                    // `report losers|winners|breakeven` and `campaign
                    // optimize` run for a role without Setup.
                    'report_payout' => true,
                    // The account's AI agent limits: GET and PUT /agent-guard,
                    // POST /agent-guard/kill and /reset, GET /agent-guard/log,
                    // and POST /agent-guard/check. A write a key they hold
                    // sends is refused with 403 guard_ask, guard_denied or
                    // guard_dry_run when they do not allow it. Not stageable.
                    'agent_guard' => true,
                    // GET /dashboard/attention: the alerts, postback problems
                    // and losing campaigns in one list, dismissed and
                    // restored by item id; GET and PUT
                    // /users/{id}/alert-settings, and GET /users/{id}/alerts.
                    'attention' => true,
                    // GET /reports/weekly-brief, and GET and PUT
                    // /users/{id}/weekly-brief (`p202 brief`).
                    'weekly_brief' => true,
                    // GET /reports/geo: each country's, region's or city's
                    // chance of beating the CPA or ROAS target and the bid
                    // change it earns (`p202 report geo`).
                    'report_geo' => true,
                    // GET /destinations/{id}/google-ads/campaigns and POST
                    // /destinations/{id}/google-ads/geo-bids: the geo
                    // report's changes written to a Google Ads campaign,
                    // previewed with ?dry_run=1 and applied with its plan.
                    'google_ads_geo_bids' => true,
                    // GET /reports/waste: each breakdown row's odds of losing
                    // money, the wasted total, and lists to paste into each
                    // ad platform. `report losers` reads each row's
                    // `sure_over_target` from it, page by page (`offset`).
                    'report_waste' => true,
                    // GET /reports/fatigue: each ad's trend, the odds it is
                    // wearing out, the day it will cost more per sale than
                    // the target and the day its replacement should be live
                    // (access_to_campaign_data).
                    'report_fatigue' => true,
                    // GET /reports/client: a report to hand a client, this
                    // window against the one before, as fields, text and an
                    // HTML document.
                    'report_client' => true,
                    // POST /reports/account-health: a Google Ads export
                    // checked against the account health rules, its waste
                    // judged on a traffic source's tracked sales when one is
                    // named. Stores nothing (reports:read), behind
                    // access_to_campaign_data. Not stageable.
                    'account_health' => true,
                    // GET /reports/bids?aff_campaign_id=: a campaign's target
                    // and most-to-pay cost per sale, click and 1,000 views
                    // from what a customer is worth over a horizon, and
                    // GET|PATCH /campaigns/{id}/economics, the figures the
                    // owner gives it (BidReport). `report breakeven` stays
                    // payout-based: lifetime value is this report's.
                    'report_bids' => true,
                    // GET /campaigns/overview: every campaign with its figures
                    // for a window, the ones with no clicks included.
                    'campaign_overview' => true,
                    // POST /campaigns/{id}/clone: a copy of a campaign's own
                    // settings in one transaction, with ?dry_run=1.
                    'campaign_clone' => true,
                    // POST /campaigns/setup: a campaign's category, traffic source
                    // account, offer, landing page and tracker in one
                    // transaction, with its link; ?dry_run=1.
                    'campaign_setup' => true,
                    // GET /setup/templates, and `template` and `ppc_network` of
                    // POST /campaigns/setup: a traffic source with its tokens
                    // and the network's postback URL.
                    'setup_templates' => true,
                    // GET /reports/late-sales: the recent days' sales still
                    // to come by traffic source, from each source's measured
                    // click-to-sale delay (`p202 report late-sales`).
                    'report_late_sales' => true,
                    // POST /text-ads/check-copy: pasted ad copy, or the
                    // account's saved text ads, checked against each ad
                    // platform's limits and its style and policy rules.
                    // Stores nothing (text-ads:read), behind
                    // access_to_setup_section. Not stageable.
                    'ad_copy_check' => true,
                    // GET /reports/bot-clicks: each click scored for bot
                    // likelihood, what the likely ones cost, a review request
                    // for one ad platform and the addresses and placements
                    // to exclude there.
                    'report_bot_clicks' => true,
                    // GET /reports/hour-by-day: each weekday hour's odds
                    // against a target (the hour-by-day model), bid adjustments,
                    // hours to switch off, and the schedule as text for
                    // Google Ads, Microsoft Advertising, Meta and TikTok.
                    'report_hour_by_day' => true,
                    // /reports/review-plans: saved checks with action points,
                    // run hourly when due and on POST /{id}/run.
                    'review_plans' => true,
                    // /reports/journal: proposals, applied changes and
                    // experiments agents write and look up.
                    'agent_journal' => true,
                    // /referral: signed tokens on links, claims, merchants'
                    // receipts and the hash-chained event ledger.
                    'referral' => true,
                    // /learning: values learned from the account's own data in
                    // place of expert defaults; refresh, hold and release.
                    'learning' => true,
                    // /extensions: signed or acknowledged extensions that run
                    // in their own service, with the extension API's version,
                    // the UI slots and the events they can use.
                    'extensions' => [
                        'extension_api' => \Prosper202\Extension\ExtensionApi::VERSION,
                        'slots' => \Prosper202\Extension\ExtensionApi::SLOTS,
                        'events' => array_keys(\Prosper202\Extension\ExtensionApi::EVENT_SCOPES),
                    ],
                    // App measurement. `app_platforms` is what the registry
                    // (/apps) accepts a registration for. `app_postbacks` is
                    // one entry per platform-signed postback protocol the
                    // receiver verifies and stores: Apple's SKAdNetwork at
                    // /.well-known/skadnetwork/report-attribution/ and
                    // AdAttributionKit at
                    // /.well-known/appattribution/report-attribution/, served
                    // (with signature state and SKAN decoding) under
                    // /apps/postbacks and /apps/report. Each registration's
                    // document is served to its build at runtime via
                    // GET /apps/schema, selected by the X-P202-App-Token
                    // header, so changes need no store resubmission.
                    'app_platforms' => \Api\V3\Apps\AppIdentity::PLATFORMS,
                    'app_postbacks' => \Api\V3\Apps\Apple\Protocols::NAMES,
                    // The Android intake: the SDK's POST /apps/installs and
                    // /apps/installs/{install_uuid}/events (pre-auth, by app
                    // token), the states an install is classified into, and
                    // the operator's reads under /apps/{id}/installs and
                    // /apps/{id}/install-token. Store links carry the click
                    // as [[p202_install_token]].
                    'app_installs' => [
                        'stores' => \Api\V3\Apps\Android\InstallPayload::STORES,
                        'match_states' => \Api\V3\Apps\Android\MatchState::values(),
                        'max_events_per_request' => \Api\V3\Apps\Android\InstallEventsIntake::MAX_EVENTS,
                    ],
                    // Play Integrity, opt-in per Android registration
                    // (integrity_mode), decoded by 202-cronjobs/app-installs.php
                    // with the credential set at /apps/{id}/integrity-credential.
                    'play_integrity' => [
                        'modes' => \Api\V3\Apps\Android\Integrity\IntegrityMode::values(),
                        'states' => \Api\V3\Apps\Android\Integrity\IntegrityState::values(),
                        'token_type' => 'standard',
                        'request_hash' => 'sha256_hex_of_canonical_install_body',
                    ],
                    // Goals: versioned, data-only definitions owned by a
                    // campaign, an app registration or the account, and
                    // evaluated per subject by one specification whose
                    // vectors every evaluator shares
                    // (tests/fixtures/app-sdk-contract/goals/,
                    // format_version below). /goals/evaluate runs it
                    // without writing anything.
                    'goals' => [
                        'scopes' => array_map(static fn (\Prosper202\Goals\GoalScope $s): string => $s->value, \Prosper202\Goals\GoalScope::cases()),
                        'subjects' => [\Prosper202\Goals\GoalSubject::CLICK, \Prosper202\Goals\GoalSubject::INSTALL, \Prosper202\Goals\GoalSubject::PURLINK],
                        'evaluator_format' => 1,
                    ],
                    // Web events (plan §2.2): POST /events keyed by
                    // click_id, `event=` on pixels and postbacks, and
                    // p202.track() on landing pages.
                    'events' => [
                        'max_per_request' => \Api\V3\Controllers\EventsController::MAX_EVENTS,
                        'max_per_subject' => \Prosper202\Goals\GoalEngine::MAX_EVENTS_PER_SUBJECT,
                        'max_properties' => \Prosper202\Goals\GoalEvent::MAX_PROPERTIES,
                        'goal_tokens' => ['[[p202_goal]]', '[[p202_goal_id]]', '[[p202_goal_value]]'],
                    ],
                    // The conversion ledger's reads: GET
                    // /clicks/{id}/conversions explains a click's value row
                    // by row, and GET /conversions filters by click, source
                    // and goal and returns every row's provenance. `sources`
                    // is what the source filter accepts; `match_methods` what
                    // the match_method filter does, the ways a click is found
                    // (GET /conversions/match-methods counts them by campaign);
                    // `not_counted` the reasons a row can be left out of its
                    // click's value.
                    // The dimensions GET /reports/breakdown takes as
                    // `breakdown`, read from ReportsController itself.
                    'report_breakdowns' => ReportsController::breakdownDimensions(),
                    // GET /reports/budget-curves: a spend-to-return curve per
                    // source and today's budget moved where it earns most.
                    'report_budget_curves' => [
                        'group_by' => array_keys(\Api\V3\Controllers\BudgetCurvesController::GROUPS),
                        'goals' => array_keys(\Api\V3\Controllers\BudgetCurvesController::GOALS),
                        'min_days' => \Api\V3\Controllers\BudgetCurvesController::MIN_DAYS,
                        'max_days' => \Api\V3\Controllers\BudgetCurvesController::MAX_DAYS,
                        'max_groups' => \Api\V3\Controllers\BudgetCurvesController::MAX_GROUPS,
                    ],
                    'conversion_ledger' => [
                        'sources' => array_map(static fn (\Prosper202\Conversion\Ledger\ConversionSource $s): string => $s->value, \Prosper202\Conversion\Ledger\ConversionSource::cases()),
                        'match_methods' => \Prosper202\Conversion\Ledger\MatchMethod::values(),
                        'not_counted' => array_map(static fn (\Prosper202\Conversion\Ledger\NotCountedReason $r): string => $r->value, \Prosper202\Conversion\Ledger\NotCountedReason::cases()),
                        'click_breakdown' => true,
                    ],
                ],
                'limits' => [
                    'max_bulk_rows' => $this->maxBulkRows(),
                    'max_job_concurrency' => 5,
                    'max_job_events_page' => 500,
                    'rate_limits' => [
                        'sync_per_minute' => 30,
                        'bulk_upsert_per_minute' => 60,
                    ],
                ],
                // One verdict for both: the Go CLI, `p202 shell` included,
                // needs an active free ClickServer licence (a key Tracking202
                // confirms: ShellAccessCache::admits()), never a paid one.
                'shell' => $licensed,
                'cli' => $licensed,
                'server' => [
                    'build' => $this->resolveBuildVersion(),
                    'commit' => defined('P202_GIT_COMMIT') ? (string)P202_GIT_COMMIT : 'unknown',
                    'environment' => defined('P202_ENV') ? (string)P202_ENV : 'unknown',
                    'timezone_support' => $this->timezoneSupport(),
                ],
            ],
        ];
    }

    /**
     * Scope enforcement always runs; what "enabled" means for clients is
     * whether scoped keys can actually be minted, which needs the scope
     * column on 202_api_keys (fresh installs have it; 1.9.75 backfills).
     */
    private function apiKeyScopesEnabled(): bool
    {
        return \Api\V3\Auth::apiKeyScopeColumnExists($this->db);
    }

    private function entitySupport(): array
    {
        $base = [
            'list' => true,
            'get' => true,
            'create' => true,
            'update' => true,
            'delete' => true,
            'bulk_upsert' => true,
        ];

        return [
            'aff-networks' => $base,
            'ppc-networks' => $base,
            'ppc-accounts' => $base,
            'campaigns' => $base,
            'landing-pages' => $base,
            'text-ads' => $base,
            'forecast-events' => $base,
            'trackers' => $base,
            'apps' => ['bulk_upsert' => false] + $base,
            'app-skan-encodings' => ['bulk_upsert' => false] + $base,
            'app-postbacks' => ['list' => true, 'get' => true, 'create' => false, 'update' => false, 'delete' => false, 'bulk_upsert' => false],
            // Written only by the SDK through the public intake.
            'app-installs' => ['list' => true, 'get' => true, 'create' => false, 'update' => false, 'delete' => false, 'bulk_upsert' => false],
            // DELETE archives: the goal keeps its versions and outcomes.
            'goals' => ['bulk_upsert' => false, 'tracking_plan' => 1] + $base,
        ];
    }

    private function resolveBuildVersion(): string
    {
        // 'unknown' is an install without a version row; a read that fails
        // is the API's 500, as a failed scope-column probe is.
        $result = $this->db->query('SELECT version FROM 202_version LIMIT 1');
        if ($result === false) {
            throw new QueryException(
                'MySQL query failed: ' . $this->db->error . ' [errno ' . $this->db->errno . ']'
            );
        }
        $row = $result->fetch_assoc();
        if ($row === false) {
            throw new QueryException('MySQL fetch failed: SELECT version FROM 202_version');
        }
        return (string)($row['version'] ?? 'unknown');
    }

    /**
     * `named-timezone`: every report reads hours, days, weeks and months in
     * the account's own named zone (user_timezone), daylight saving and
     * half-hour offsets included, on every server. The reports, the report
     * pages and the attribution day buckets convert with
     * Prosper202\Report\LocalTime, from PHP's zone database, so nothing
     * depends on MySQL's time-zone tables or the connection's zone any more.
     *
     * This used to probe CONVERT_TZ() to a named zone and answer
     * `fallback-only` when MySQL had no zone tables — true of the reports
     * then (they fell back to UTC hours), and a falsehood once they stopped
     * asking MySQL: a server without zone tables (Debian's MariaDB among
     * them) told an agent its reports could not read a named zone while
     * they did. The answer is a fact about this code, so it is not probed.
     */
    private function timezoneSupport(): string
    {
        return 'named-timezone';
    }

    private function maxBulkRows(): int
    {
        // Advertise exactly what the bulk endpoint enforces.
        return \Api\V3\Controller::configuredMaxBulkRows();
    }

    /**
     * Whether the Go CLI (and an AI assistant's connection, AiConnect) may
     * run against this install: the ClickServer key is an active free
     * ClickServer licence, i.e. my.prosper202.com answers it "Key valid".
     * A paid subscription is not needed: "valid, not paid" is allowed. The
     * service refuses a key it does not know, and one whose account needs
     * the CPM* newsletter and has none (its 404 with code 403); both are
     * refused here. This is the web sign-in's own question, so the two share
     * the cache and the durable record (ShellAccessCache, QUESTION_VALID).
     *
     * Only an authoritative answer is cached, a refusal included. An allow
     * holds for TTL_SECONDS, a refusal for DENIAL_TTL_SECONDS (five minutes,
     * so a key fixed at Tracking202 is served soon). When ClickServer gives
     * no answer (my.prosper202.com unreachable, an error page), the CLI is
     * licensed only on a valid answer within the grace period
     * (ShellAccessCache::validWithinGrace), and the
     * unanswered check holds off the next for UNKNOWN_TTL_SECONDS so a burst
     * of CLI requests during one pays the connect timeout once. Falls back
     * to the install owner's key when the API user has none, so sub-users of
     * a licensed install are covered. Known residual: a cache
     * directory another local user pre-created is refused (ShellAccessCache::dir,
     * which logs it), and without it nothing is cached, hold-off included.
     */
    public function cliAccess(): bool
    {
        // A broken lookup must never become a denial: an error here (the
        // install's own, not ClickServer's silence) lets the CLI through.
        $this->licenceUnconfirmed = false;
        try {
            return $this->cliAccessVerdict();
        } catch (\Throwable $e) {
            error_log('p202: CLI licence check failed, allowing: ' . $e->getMessage());
            return true;
        }
    }

    private function cliAccessVerdict(): bool
    {
        if ($this->userId === null) {
            // Unreachable from the API (Auth::userId() is an int, and the
            // user-less controller only serves /versions); kept open like
            // every other unknown here rather than as the one silent denial.
            return true;
        }

        // A signed licence this install holds decides first, offline.
        $held = $this->heldLicence();
        if ($held->admits()) {
            return true;
        }
        $settledUntil = $held->settledUntil();

        $customerKey = self::licenceKeyFor($this->db, $this->userId);
        if ($customerKey === null) {
            return true; // the install's key lookup failed: unknown, open
        }
        if ($customerKey === '') {
            return false; // no key on the install is a real "not licensed"
        }

        $cached = ShellAccessCache::readVerdict($customerKey);
        if ($cached !== null) {
            return $cached;
        }
        if (ShellAccessCache::recentlyUnknown($customerKey)) {
            return $this->withinGrace($customerKey, $settledUntil);
        }

        $verdict = $this->checkKey($customerKey);
        if ($verdict === null) {
            // checkKey() recorded the hold-off: no confirmed answer.
            return $this->withinGrace($customerKey, $settledUntil);
        }
        return $verdict;
    }

    /** Whether the last cliAccess() refused for want of an answer from Tracking202 (cliRefusal()'s first case). */
    public function licenceWasUnconfirmed(): bool
    {
        return $this->licenceUnconfirmed;
    }

    /** The CLI gate's refusal: the licence could not be checked, or the key is not an active licence. */
    public function cliRefusal(string $notLicensed): string
    {
        return $this->licenceUnconfirmed ? self::LICENCE_UNCONFIRMED_MESSAGE : $notLicensed;
    }

    /**
     * The verdict with no answer: the grace period, from the durable record.
     * Remembers when it refused for want of an answer (cliRefusal()).
     */
    private function withinGrace(string $customerKey, ?int $settledUntil): bool
    {
        $licensed = ShellAccessCache::validWithinGrace($this->licenceAnswers(), $customerKey, null, $settledUntil);
        if (!$licensed) {
            $this->licenceUnconfirmed = true;
        }
        return $licensed;
    }

    /**
     * The ClickServer key whose licence decides for a user: their own, else
     * the install owner's. The CLI gate above and the AI connection
     * (Api\V3\Support\AiConnect) both ask this, so they cannot disagree on
     * whose licence counts.
     *
     * @return string|null the key; '' when nobody on the install has one;
     *         null when a lookup failed. When the user's own lookup fails,
     *         whether they have a key is unknown, and judging them by the
     *         owner's would be a guess in either direction, so that is null
     *         too.
     */
    public static function licenceKeyFor(\mysqli $db, int $userId): ?string
    {
        $controller = new self($db, $userId);
        $own = $controller->loadClickServerKey();
        if ($own === null || $own !== '') {
            return $own;
        }
        return $controller->loadOwnerClickServerKey();
    }

    /**
     * The account owner's ClickServer key for the requesting user's install.
     * The owner is the lowest user_id on the same install_hash that is active,
     * not deleted and holds a key, which is exactly how the web app resolves
     * the account owner (AUTH::determineAccountOwnerId uses the same WHERE
     * and ORDER BY), so the CLI and the dashboard agree on whose key counts.
     *
     * @return string|null the owner's key; '' when nobody on the install holds
     *         one (not licensed); null when the lookup failed or the user has
     *         no install_hash to find an owner by (unknown, never "no key")
     */
    private function loadOwnerClickServerKey(): ?string
    {
        // Connection::bind (CLAUDE.md #7), not a direct $stmt->bind_param().
        // One string literal, single-quoted SQL strings: StaticSqlSchemaTest
        // prepares it against the installed schema, and '' is a string under
        // every sql_mode where "" is an identifier under ANSI_QUOTES.
        $conn = new Connection($this->db);
        try {
            $stmt = $conn->prepareRead(
                "SELECT u.install_hash,
                        (SELECT o.p202_customer_api_key FROM 202_users o
                          WHERE o.install_hash = u.install_hash
                          AND o.user_deleted != 1 AND o.user_active = 1
                          AND o.p202_customer_api_key IS NOT NULL AND o.p202_customer_api_key != ''
                          ORDER BY o.user_id ASC LIMIT 1) AS owner_key
                 FROM 202_users u WHERE u.user_id = ? LIMIT 1"
            );
        } catch (QueryException) {
            return null;
        }
        try {
            $conn->bind($stmt, 'i', [$this->userId]);
        } catch (QueryException) {
            $stmt->close();
            return null;
        }
        try {
            // Closes the statement when it fails.
            $conn->execute($stmt);
        } catch (QueryException) {
            return null;
        }
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            return null;
        }
        $row = $result->fetch_assoc();
        $stmt->close();
        if (!is_array($row) || trim((string)($row['install_hash'] ?? '')) === '') {
            return null; // no such user, or no install to find an owner on: unknown
        }
        return trim((string)($row['owner_key'] ?? ''));
    }

    /**
     * One licence call per key per request, recording its answer: whether
     * the key admits (ShellAccessCache::admits()), or null when the service
     * gave no answer it confirmed (an outage, or "Key valid" without a
     * boolean paid), which is recorded as the hold-off and nothing else.
     * Short timeouts: this runs on the synchronous request path, so a slow
     * my.prosper202.com must not stall /capabilities for long.
     */
    private function checkKey(string $customerKey): ?bool
    {
        if (array_key_exists($customerKey, $this->licenceChecks)) {
            return $this->licenceChecks[$customerKey];
        }
        // One asker per key across processes: a burst of cold requests would
        // otherwise each pass the cache and the hold-off and each pay the
        // timeouts. The others wait for the claimant to finish
        // (awaitClaimantVerdict) and read what it recorded.
        if (!ShellAccessCache::beginCheck($customerKey)) {
            return $this->licenceChecks[$customerKey] = $this->awaitClaimantVerdict($customerKey);
        }
        try {
            $answer = $this->askLicenceService($customerKey);
            $result = ShellAccessCache::confirmed($answer);
            if ($answer !== null && $result === null) {
                error_log('p202: the licence service said "Key valid" without a boolean paid; '
                    . 'no answer, the grace period decides');
            }
            // The answer is recorded before the claim is released, so a
            // request waiting on it reads the verdict or the hold-off.
            if ($result === null) {
                ShellAccessCache::markUnknown($customerKey);
            } else {
                ShellAccessCache::recordLicence($this->licenceAnswers(), $customerKey, $result);
            }
        } finally {
            $this->releaseClaim($customerKey);
        }
        return $this->licenceChecks[$customerKey] = $result === null ? null : ShellAccessCache::admits($result);
    }

    /**
     * The licence service's answer for a key, short timeouts: this runs on
     * the request path. A seam LicenceCheckClaimTest answers through.
     *
     * @return array{valid: bool, paid: ?bool}|null
     */
    protected function askLicenceService(string $customerKey): ?array
    {
        return ClickServerKeyValidator::check($customerKey, 2, 4);
    }

    /**
     * The durable record of licence answers the grace period reads. A seam
     * the licence tests answer through.
     */
    protected function licenceAnswers(): LicenceAnswerStore
    {
        return new MysqlLicenceAnswerStore($this->db);
    }

    /** The signed licence this install holds, checked. A seam the licence tests answer through. */
    protected function heldLicence(): LicenceState
    {
        return InstallLicence::of($this->db)->state();
    }

    /**
     * Release the claim checkKey() took. A seam LicenceCheckClaimTest
     * watches, to see what is recorded by the moment a waiter can read.
     */
    protected function releaseClaim(string $customerKey): void
    {
        ShellAccessCache::endCheck($customerKey);
    }

    /**
     * What another request recorded for $customerKey, read once it released
     * its claim (checkKey() records the answer first): the verdict (only
     * confirmed answers are recorded), or null when it got no confirmed
     * answer, or when it has not finished within
     * CLAIM_WAIT_MS. When the claim is older than DEAD_CLAIM_SECONDS its
     * claimant has died, and the waiter writes the hold-off itself, so later
     * requests read unknown at once rather than each waiting while the dead
     * claim lasts; a claim younger than that is a slow claimant, whose own
     * answer is still to come, and gets none.
     */
    private function awaitClaimantVerdict(string $customerKey): ?bool
    {
        $deadline = microtime(true) + self::CLAIM_WAIT_MS / 1000;
        do {
            usleep(100_000);
            if (!ShellAccessCache::checkInProgress($customerKey)) {
                return ShellAccessCache::readVerdict($customerKey);
            }
        } while (microtime(true) < $deadline);
        if ((ShellAccessCache::claimAge($customerKey) ?? 0) >= self::DEAD_CLAIM_SECONDS) {
            ShellAccessCache::markUnknown($customerKey);
        }
        return null;
    }

    /**
     * The requesting user's own ClickServer key.
     *
     * @return string|null the key, '' when they have none, null when the
     *         lookup failed (unknown: never read as "no key").
     */
    private function loadClickServerKey(): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT p202_customer_api_key FROM 202_users WHERE user_id = ? LIMIT 1'
        );
        if (!$stmt) {
            return null;
        }
        // Connection::bind checks the bind (CLAUDE.md #7): unchecked, a failed
        // bind would run the query with no user and read as "this user has no
        // key", sending them to the owner's licence in silence.
        $conn = new Connection($this->db);
        try {
            $conn->bind($stmt, 'i', [$this->userId]);
        } catch (QueryException) {
            $stmt->close();
            return null;
        }
        try {
            // Closes the statement when it fails.
            $conn->execute($stmt);
        } catch (QueryException) {
            return null;
        }
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            return null;
        }
        $row = $result->fetch_assoc();
        $stmt->close();
        if (!is_array($row)) {
            // A failed fetch, or no row for an authenticated user: unknown,
            // never "this user has no key" (which would judge them by the
            // owner's key), as loadOwnerClickServerKey() reads it.
            return null;
        }

        return trim((string)($row['p202_customer_api_key'] ?? ''));
    }

}
