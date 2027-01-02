<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

use Prosper202\Database\PrereleaseRepair;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Database\Tables\AdNetworkTables;
use Prosper202\Database\Tables\AppTables;
use Prosper202\Database\Tables\AttributionTables;
use Prosper202\Database\Tables\CampaignTables;
use Prosper202\Database\Tables\ClickTables;
use Prosper202\Database\Tables\ConversionTables;
use Prosper202\Database\Tables\CoreTables;
use Prosper202\Database\Tables\GoalTables;
use Prosper202\Database\Tables\IdentityTables;
use Prosper202\Database\Tables\LtvTables;
use Prosper202\Database\Tables\MiscTables;
use Prosper202\Database\Tables\RotatorTables;
use Prosper202\Database\Tables\SecretTables;
use Prosper202\Database\Tables\SyncTables;
use Prosper202\Database\Tables\TrackingTables;
use Prosper202\Database\Tables\UserTables;

/**
 * The steps of UPGRADE::ladder() (202-config/functions-upgrade.php) as
 * recipes. The ladder runs the upgrade; this says what it does.
 *
 * A shipped step is one recipe, and its code is frozen: LadderTest holds each
 * to the code it was described from. The newest version's step is a recipe for
 * each table and each data step, PrereleaseRepair::DATA_STEPS included, and
 * LadderTest holds the two lists equal. Tests\Upgrade\PlanIntegrationTest and
 * tests/live/upgrade-equals-install.sh compare a plan with what the ladder did.
 *
 * Steps before DESCRIBED_FROM are listed without what they change.
 */
final class Ladder
{
    /** The oldest version whose steps are written down. */
    public const string DESCRIBED_FROM = '1.9.55';

    /**
     * Each step by the version it ends at, with the versions it takes, in the
     * ladder's order: a database goes down the list once and takes each step
     * that names the version it is at by then.
     */
    public const array STEPS = [
        '1.0.3' => ['1.0.2'], '1.0.4' => ['1.0.3'], '1.0.5' => ['1.0.4'], '1.0.6' => ['1.0.5'], '1.1.0' => ['1.0.6'],
        '1.1.1' => ['1.1.0'], '1.1.2' => ['1.1.1'], '1.2.0' => ['1.1.2'], '1.2.1' => ['1.2.0'], '1.3.0' => ['1.2.1'],
        '1.3.1' => ['1.3.0'], '1.3.2' => ['1.3.1'], '1.4' => ['1.3.2'], '1.4.1' => ['1.4'], '1.4.2' => ['1.4.1'],
        '1.4.3' => ['1.4.2'], '1.5' => ['1.4.3'], '1.5.1' => ['1.5'], '1.6' => ['1.5.1'], '1.6.1' => ['1.6'],
        '1.6.2' => ['1.6.1'], '1.7' => ['1.6.2'], '1.7.1' => ['1.7'], '1.7.2' => ['1.7.1'], '1.7.3' => ['1.7.2'],
        '1.7.4' => ['1.7.3'], '1.7.5' => ['1.7.4'], '1.7.6' => ['1.7.5'], '1.8.0' => ['1.7.6'], '1.8.1' => ['1.8.0'],
        '1.8.2' => ['1.8.1'], '1.8.2.1' => ['1.8.2'], '1.8.2.2' => ['1.8.2.1'], '1.8.3' => ['1.8.2.2'],
        '1.8.3.1' => ['1.8.3'], '1.8.3.2' => ['1.8.3.1'], '1.8.3.3' => ['1.8.3.2'], '1.8.4' => ['1.8.3.3'],
        '1.8.5' => ['1.8.4'], '1.8.6' => ['1.8.5'], '1.8.7' => ['1.8.6'], '1.8.8' => ['1.8.7'], '1.8.9' => ['1.8.8'],
        '1.8.10' => ['1.8.9'], '1.8.11' => ['1.8.10'],
        '1.9.0' => [
            '1.8.11',
            '1.8.12',
            '1.8.13',
            '1.8.14',
            '1.8.15',
            '1.8.16',
        ], '1.9.1' => ['1.9.0'], '1.9.2' => ['1.9.1'],
        '1.9.3' => ['1.9.2'], '1.9.4' => ['1.9.3'], '1.9.5' => ['1.9.4'], '1.9.6' => ['1.9.5'], '1.9.7' => ['1.9.6'],
        '1.9.8' => ['1.9.7'],
        '1.9.9' => ['1.9.8'],
        '1.9.10' => ['1.9.9'],
        '1.9.11' => ['1.9.10'],
        '1.9.12' => ['1.9.11'],
        '1.9.13' => ['1.9.12'], '1.9.14' => ['1.9.13'], '1.9.15' => ['1.9.14'], '1.9.16' => ['1.9.15'],
        '1.9.17' => ['1.9.16'], '1.9.18' => ['1.9.17'], '1.9.19' => ['1.9.18'], '1.9.20' => ['1.9.19'],
        '1.9.21' => ['1.9.20'], '1.9.22' => ['1.9.21'], '1.9.23' => ['1.9.22'], '1.9.24' => ['1.9.23'],
        '1.9.25' => ['1.9.24'], '1.9.26' => ['1.9.25'], '1.9.27' => ['1.9.26'], '1.9.28' => ['1.9.27'],
        '1.9.29' => ['1.9.28'], '1.9.30b' => ['1.9.29', '1.9.30', '1.9.30a', '1.9.30b'],
        '1.9.31' => [
            '1.9.30',
            '1.9.30a',
            '1.9.30b',
        ], '1.9.32' => ['1.9.31'], '1.9.33' => ['1.9.32'], '1.9.34' => ['1.9.33'],
        '1.9.35' => ['1.9.34'], '1.9.36' => ['1.9.35'], '1.9.37' => ['1.9.36'], '1.9.38' => ['1.9.37'],
        '1.9.39' => ['1.9.38'], '1.9.40' => ['1.9.39'], '1.9.41' => ['1.9.40'], '1.9.42' => ['1.9.41'],
        '1.9.43' => ['1.9.42'], '1.9.44' => ['1.9.43'], '1.9.45' => ['1.9.44'], '1.9.46' => ['1.9.45'],
        '1.9.47' => ['1.9.46'], '1.9.48' => ['1.9.47'], '1.9.49' => ['1.9.48'], '1.9.50' => ['1.9.49'],
        '1.9.51' => ['1.9.50'], '1.9.52' => ['1.9.51'], '1.9.53' => ['1.9.52'], '1.9.54' => ['1.9.53'],
        '1.9.55' => ['1.9.54'], '1.9.56' => ['1.9.55'], '1.9.57' => ['1.9.56'], '1.9.58' => ['1.9.57'],
        '1.9.59' => ['1.9.58'], '1.9.60' => ['1.9.59'], '1.9.61' => ['1.9.60'], '1.9.62' => ['1.9.61'],
        '1.9.63' => ['1.9.62'], '1.9.64' => ['1.9.63'], '1.9.65' => ['1.9.64'], '1.9.66' => ['1.9.65'],
        '1.9.67' => ['1.9.66'], '1.9.68' => ['1.9.67'], '1.9.69' => ['1.9.68'], '1.9.70' => ['1.9.69'],
        '1.9.71' => ['1.9.70'], '1.9.72' => ['1.9.71'], '1.9.73' => ['1.9.72'], '1.9.74' => ['1.9.73'],
        '1.9.75' => ['1.9.74'], '1.9.76' => ['1.9.75'], '1.9.77' => ['1.9.76'], '1.9.78' => ['1.9.77'],
        '1.9.79' => ['1.9.78'], '1.9.80' => ['1.9.79'],
    ];

    /** What _upgrade_query() writes beside a change to what the edge redirects by (Edge\ConfigChanges). */
    private const array TELLS_EDGE = [
        TableRegistry::EDGE_CONFIG_CHANGES => 'a row, on an install with an edge, so that it is sent the change',
    ];

    private function __construct()
    {
    }

    /**
     * What the step that takes $version makes before anything else that can be
     * seen, where no whole database of that version has it: with one of these
     * there, the step was begun. None where it makes nothing of its own (an
     * older step made the same), which hides nothing: it is taken either way.
     *
     * @return list<string> a table, `table.column` or `table#key`
     */
    public static function firstMarks(string $version): array
    {
        return [
            '1.9.55' => ['202_dashboard_content'],
            '1.9.56' => [TableRegistry::ATTRIBUTION_MODELS],
            '1.9.59' => [TableRegistry::SYNC_JOBS],
            '1.9.60' => [TableRegistry::CONVERSION_LOGS . '#uniq_click_transaction'],
            '1.9.61' => ['202_messaging_conversations'],
            // The first is the step's own, and gone when it ends.
            '1.9.62' => [TableRegistry::USER_ROLE . '._dedup_id', TableRegistry::USER_ROLE . '#uniq_user_role'],
            '1.9.63' => [TableRegistry::FORECAST_EVENTS],
            '1.9.64' => [TableRegistry::CUSTOMERS],
            '1.9.65' => [TableRegistry::USERS_PREF . '.user_ltv_personalization_fields'],
            '1.9.69' => [TableRegistry::USERS_PREF . '.user_ltv_score_weights'],
            '1.9.71' => [TableRegistry::USERS_PREF . '.user_ltv_rec_fatigue'],
            '1.9.72' => [TableRegistry::USERS_PREF . '.lpo_site_key'],
            '1.9.73' => [TableRegistry::USERS_PREF . '.lpo_ctx_kw'],
            '1.9.75' => [TableRegistry::CONVERSION_LOGS . '.source', TableRegistry::APP_REGISTRATIONS],
            '1.9.76' => [TableRegistry::USERS_PREF . '.user_pref_same_ip_fallback'],
            '1.9.77' => [TableRegistry::API_KEYS . '.label'],
            '1.9.78' => [TableRegistry::CLICK_LATEST_VISITS],
            '1.9.79' => [
                TableRegistry::AFF_CAMPAIGNS . '.aff_campaign_currency_notice',
                TableRegistry::CURRENCY_CHANGES,
            ],
        ][$version] ?? [];
    }

    /**
     * @return list<string> the steps a database at $version takes, each by the version it ends at; none when none
     *        starts there
     */
    public static function path(string $version): array
    {
        $path = [];
        foreach (self::STEPS as $to => $takes) {
            if (in_array($version, $takes, true)) {
                $path[] = $version = (string) $to;
            }
        }

        return $path;
    }

    /** @return list<Recipe> the recipes of the step that ends at $to, in the order they run */
    public static function recipes(string $to): array
    {
        $takes = self::STEPS[$to] ?? throw new \OutOfRangeException('no step ends at version ' . $to);

        return $takes === [PrereleaseRepair::REPLAY_FROM] ? self::newest() : [self::shipped($takes, $to)];
    }

    /** @param list<string> $takes */
    private static function shipped(array $takes, string $to): Recipe
    {
        $changes = null;
        $rewrites = [];
        $loses = false;
        switch ($takes[0]) {
            case '1.9.55':
                $changes = static function (Forecast $f): void {
                    $f->create(FormerTables::dashboardContent());
                    $f->create(FormerTables::dashboardSync());
                    self::baseline($f);
                };
                break;
            case '1.9.56':
                $changes = static function (Forecast $f): void {
                    self::baseline($f);
                    self::each($f->create(...), AttributionTables::getDefinitions());
                    $f->add(CampaignTables::affCampaigns(), 'attribution_model_id');
                    $f->addIndex(CampaignTables::affCampaigns(), 'idx_attribution_model');
                };
                $rewrites = [
                    TableRegistry::PERMISSIONS => 'the two report permissions',
                    TableRegistry::ROLE_PERMISSION => 'who has them',
                    TableRegistry::ATTRIBUTION_MODELS => 'each account\'s default model'];
                break;
            case '1.9.57':
            case '1.9.58':
                $changes = static function (): void {
                };
                break;
            case '1.9.59':
                $changes = static function (Forecast $f): void {
                    self::each($f->create(...), SyncTables::getDefinitions());
                    $f->add(UserTables::apiKeys(), 'scope');
                    $f->addIndex(UserTables::usersLog(), 'throttle_user');
                    $f->addIndex(UserTables::usersLog(), 'throttle_ip');
                };
                break;
            case '1.9.60':
                $changes = static function (Forecast $f): void {
                    self::exactTransactionId($f);
                    $logs = $f->tables()[TableRegistry::CONVERSION_LOGS] ?? null;
                    if (
                        $logs !== null
                        && $f->index(TableRegistry::CONVERSION_LOGS, 'uniq_click_transaction') === null
                    ) {
                        $f->putIndex($logs, new Index('uniq_click_transaction', true, ['click_id', 'transaction_id']));
                        $f->dropIndex(TableRegistry::CONVERSION_LOGS, 'click_id');
                    }
                    $f->addIndex(ClickTables::clicks(), 'user_click_time');
                };
                $rewrites = [
                    TableRegistry::CONVERSION_LOGS => 'a blank transaction id, and one that repeats another on its'
                        . ' click,'
                        . ' become none',
                ];
                $loses = true;
                break;
            case '1.9.61':
                $changes = static function (Forecast $f): void {
                    self::each(
                        $f->create(...),
                        [
                            FormerTables::messagingConversations(),
                            FormerTables::messagingMessages(),
                            CoreTables::messagingSync(),
                            FormerTables::messagingEvents(),
                            FormerTables::messagingAttributes(),
                        ]
                    );
                    self::each($f->dropTable(...), ['202_dashboard_content', '202_dashboard_sync', '202_alerts']);
                };
                break;
            case '1.9.62':
                $changes = static function (Forecast $f): void {
                    $f->dropColumn(TableRegistry::USER_ROLE, '_dedup_id');
                    $f->addIndex(UserTables::userRole(), 'uniq_user_role');
                    $f->changeToDeclared(ConversionTables::conversionLogs(), 'ip');
                    $f->dropIndex(TableRegistry::USER_ROLE, 'user_id');
                };
                $rewrites = [TableRegistry::USER_ROLE => 'a role given twice is kept once'];
                break;
            case '1.9.63':
                $changes = static fn (Forecast $f) => $f->create(MiscTables::forecastEvents());
                break;
            case '1.9.64':
                $changes = static function (Forecast $f): void {
                    self::each($f->create(...), LtvTables::getDefinitions());
                    foreach ([ConversionTables::conversionLogs(), ClickTables::clicksTracking()] as $table) {
                        $f->add($table, 'customer_id');
                        $f->addIndex($table, 'customer_id');
                    }
                    $f->add(UserTables::usersPref(), 'user_ltv_customer_cparam');
                };
                break;
            case '1.9.65':
                $changes = static function (Forecast $f): void {
                    $f->create(LtvTables::personalizationTokens());
                    $f->add(UserTables::usersPref(), 'user_ltv_personalization_fields');
                };
                break;
            case '1.9.66':
                $changes = static fn (Forecast $f) => $f->create(LtvTables::offerTransitions());
                break;
            case '1.9.67':
                $changes = static fn (Forecast $f) => $f->create(LtvTables::engagementEvents());
                break;
            case '1.9.68':
                $changes = static fn (Forecast $f) => $f->add(LtvTables::engagementEvents(), 'event_value');
                break;
            case '1.9.69':
                $changes = static function (Forecast $f): void {
                    $f->create(LtvTables::companies());
                    if (!$f->has(TableRegistry::CUSTOMERS, 'company_id')) {
                        $f->add(LtvTables::customers(), 'company_id');
                        $f->addIndex(LtvTables::customers(), 'user_company');
                    }
                    $f->add(UserTables::usersPref(), 'user_ltv_score_weights');
                };
                break;
            case '1.9.70':
                $changes = static function (Forecast $f): void {
                    foreach (['adjacent_count', 'from_customers', 'last_seen_at'] as $column) {
                        $f->add(LtvTables::offerTransitions(), $column);
                    }
                };
                break;
            case '1.9.71':
                $changes = static function (Forecast $f): void {
                    $f->create(LtvTables::offerRecommendations());
                    $f->add(UserTables::usersPref(), 'user_ltv_rec_fatigue');
                };
                break;
            case '1.9.72':
                $changes = static function (Forecast $f): void {
                    foreach (['lpo_site_key', 'lpo_status', 'lpo_bridge_config'] as $column) {
                        $f->add(UserTables::usersPref(), $column);
                    }
                };
                break;
            case '1.9.73':
                $changes = static fn (Forecast $f) => $f->add(UserTables::usersPref(), 'lpo_ctx_kw');
                break;
            case '1.9.74':
                $changes = static fn (Forecast $f) => $f->add(UserTables::apiKeys(), 'scope');
                break;
            case '1.9.75':
                $changes = static function (Forecast $f): void {
                    self::convergeAll($f, [
                        ...AppTables::getDefinitions(),
                        ...ConversionTables::getDefinitions(),
                        ...IdentityTables::getDefinitions(),
                        ...GoalTables::getDefinitions(),
                        ...SecretTables::getDefinitions(),
                    ]);
                };
                $rewrites = [
                    TableRegistry::CONVERSION_LOGS => 'each row\'s source, its ledger key and its account\'s currency',
                    TableRegistry::POSTBACK_AUTH => 'a row for each account, token not required',
                    TableRegistry::DEPLOYMENT_SECRETS => 'the install\'s own keys',
                    TableRegistry::ATTRIBUTION_BACKFILL => 'where the cron\'s walk of older clicks starts',
                ];
                break;
            case '1.9.76':
                $changes = static function (Forecast $f): void {
                    self::convergeAll($f, [UserTables::usersPref()]);
                    self::each($f->dropTable(...), ['202_messaging_messages', '202_messaging_conversations']);
                };
                break;
            case '1.9.77':
                $changes = static fn (Forecast $f) => self::convergeAll($f, [UserTables::apiKeys()]);
                break;
            case '1.9.78':
                $changes = static function (Forecast $f): void {
                    self::convergeAll($f, [
                        ClickTables::clickLatestVisits(),
                        ClickTables::reClickBackfill(),
                        TrackingTables::google(),
                        UserTables::usersPref(),
                        RotatorTables::rotatorRules(),
                        ConversionTables::conversionLogs(),
                        GoalTables::goalEvents(),
                        SecretTables::geoipRefresh(),
                        ConversionTables::offlineConversionFeeds(),
                        ConversionTables::offlineConversionNames(),
                        AppTables::appInstalls(),
                        SecretTables::deploymentSecrets(),
                        IdentityTables::identityMerges(),
                        UserTables::users(),
                        SecretTables::licenceAnswers(),
                        UserTables::clickFilterSettings(),
                        UserTables::clickFilterEntries(),
                        ClickTables::clicksFilterReason(),
                    ]);
                    $f->setDefault(UserTables::usersPref(), 'user_pref_privacy');
                };
                $rewrites = [
                    TableRegistry::CONVERSION_LOGS => 'each row\'s account\'s currency',
                    TableRegistry::DEPLOYMENT_SECRETS => 'the install\'s own id',
                    TableRegistry::RECLICK_BACKFILL => 'where the cron\'s walk of re-clicked clicks starts',
                    TableRegistry::LICENCE_ANSWERS => 'the licence answers kept on disk',
                ];
                break;
        }

        return new Recipe(
            $to,
            'The step from ' . implode(' or ', $takes) . ' to ' . $to,
            'shipped',
            true,
            $changes,
            $rewrites,
            loses: $loses
        );
    }

    /** @return list<Recipe> */
    private static function newest(): array
    {
        $version = PrereleaseRepair::VERSION;
        // What each says of itself: its id, and the revision that changes when it does something else.
        $data = static fn (string $name): array => [
            'id' => $version . '/data/' . $name,
            'revision' => (string) (PrereleaseRepair::DATA_STEPS[$name]
                ?? throw new \LogicException($name . ' is not one of DATA_STEPS')),
        ];
        $inTables = static fn (string $name): array => ['id' => $version . '/with-tables/' . $name, 'revision' => '1'];
        $pref = UserTables::usersPref(...);

        $recipes = [
            new Recipe(
                ...$data('_upgrade_1956_baseline'),
                title: 'What the free 1.9.56 added and the paid one did not',
                changes: self::baseline(...)
            ),
            new Recipe(
                ...$data('_upgrade_purlink_carryover'),
                title: 'The PurLink clicks paid 1.9.56 was still waiting on',
                changes: static fn (Forecast $f) => $f->create(ClickTables::purLinkExitOrder()),
                rewrites: [TableRegistry::PURLINK_EXIT_ORDER => 'a row for each click still waiting'],
                reads: ['202_clicks_purlink'],
                once: true,
                applies: static fn (Forecast $f): bool => $f->has('202_clicks_purlink')
            ),
            new Recipe(
                ...$data('_upgrade_campaign_currency_notice'),
                title: 'Each campaign\'s currency, and which ones to ask the owner about',
                changes: static fn (Forecast $f) => $f->add(
                    CampaignTables::affCampaigns(),
                    'aff_campaign_currency_notice'
                ),
                rewrites: [TableRegistry::AFF_CAMPAIGNS => 'its currency, and the mark'] + self::TELLS_EDGE,
                once: true
            ),
            new Recipe(
                ...$data('_upgrade_currency_history_start'),
                title: 'Where each account\'s currency history begins',
                changes: static fn (Forecast $f) => $f->create(UserTables::currencyChanges()),
                rewrites: [TableRegistry::CURRENCY_CHANGES => 'a row for each account'],
                once: true,
                remaining: "SELECT COUNT(*) FROM `202_users_pref` p WHERE NOT EXISTS (SELECT 1 FROM"
                    . " `202_currency_changes` c WHERE c.`user_id` = p.`user_id`)"
            ),
            new Recipe(
                ...$data('_upgrade_openai_pixel_type'),
                title: 'The ChatGPT Ads pixel type',
                rewrites: [TableRegistry::PIXEL_TYPES => 'one row, id 7'],
                remaining: 'SELECT 1 - COUNT(*) FROM `202_pixel_types` WHERE `pixel_type_id` = 7'
            ),
            new Recipe(
                ...$data('_upgrade_shopify_secret_into_store'),
                title: 'The Shopify webhook secret, into the encrypted store',
                changes: static function (Forecast $f): void {
                    $f->create(SecretTables::integrationSecrets());
                    $f->create(SecretTables::integrationSecretEvents());
                    $f->dropColumn(TableRegistry::USERS_PREF, 'shopify_webhook_secret');
                },
                rewrites: [TableRegistry::INTEGRATION_SECRETS => 'each account\'s secret, sealed']
            ),
            new Recipe(
                ...$data('_upgrade_publisher_grants'),
                title: 'The publishers each account\'s links may credit',
                changes: static fn (Forecast $f) => $f->create(UserTables::publisherGrants()),
                rewrites: [TableRegistry::PUBLISHER_GRANTS => 'a row for each pair credited until now'],
                once: true
            ),
            new Recipe(
                ...$data('_upgrade_retire_hide_login'),
                title: 'The ad setting that hid nothing',
                rewrites: [TableRegistry::USERS_PREF => 'hide_login becomes show_all'],
                remaining: "SELECT COUNT(*) FROM `202_users_pref` WHERE `user_pref_ad_settings` = 'hide_login'"
            ),
            new Recipe(
                ...$data('_upgrade_postback_auth_table'),
                title: 'Postback authentication, not required of the accounts already here',
                changes: static fn (Forecast $f) => $f->create(ConversionTables::postbackAuth()),
                rewrites: [TableRegistry::POSTBACK_AUTH => 'a row for each account']
            ),
            new Recipe(
                ...$data('_upgrade_schedule_postback_token'),
                title: 'When those accounts start to require the token',
                changes: static function (Forecast $f): void {
                    foreach (
                        [
                            'token_required_from',
                            'mode_chosen_at',
                            'switch_checked_at',
                            'switch_evidence_from',
                        ] as $column
                    ) {
                        $f->add(ConversionTables::postbackAuth(), $column);
                    }
                    $f->create(ConversionTables::inboundLogPrune());
                    $f->add(ConversionTables::inboundLogPrune(), 'capped_through');
                },
                rewrites: [TableRegistry::POSTBACK_AUTH => 'the date, where none is set'],
                remaining: "SELECT COUNT(*) FROM `202_postback_auth` WHERE auth_mode = 'off' AND mode_chosen_at IS"
                    . " NULL AND token_required_from IS NOT NULL AND switch_evidence_from IS NULL"
            ),
            new Recipe(
                ...$data('SavedPostbackSchema::repair'),
                title: 'Saved postbacks',
                changes: static function (Forecast $f): void {
                    $f->converge(ConversionTables::savedPostbacks());
                    $f->converge(ConversionTables::inboundLog());
                }
            ),
            new Recipe(
                ...$data('_upgrade_drop_revcontent_credentials'),
                title: 'The RevContent login nothing uses',
                changes: static function (Forecast $f): void {
                    $f->dropColumn(TableRegistry::USERS_PREF, 'revcontent_user_id');
                    $f->dropColumn(TableRegistry::USERS_PREF, 'revcontent_user_secret');
                }
            ),
            new Recipe(
                ...$data('_upgrade_consent_banner'),
                title: 'The consent banner, off for the accounts already here',
                changes: self::consentBanner(...)
            ),
            new Recipe(
                ...$data('_upgrade_privacy_switches'),
                title: 'The privacy setting, split by purpose',
                changes: static fn (Forecast $f) => self::each(
                    static fn (string $column) => $f->add($pref(), $column),
                    \Prosper202\Http\PrivacyPurpose::columns()
                ),
                rewrites: [
                    TableRegistry::USERS_PREF => 'an empty switch takes what the single setting said',
                ] + self::TELLS_EDGE,
                remaining: 'SELECT COUNT(*) FROM `202_users_pref` WHERE `user_pref_privacy_masking` IS NULL'
                    . ' OR `user_pref_privacy_cookies` IS NULL OR `user_pref_privacy_consent` IS NULL'
            ),
            new Recipe(
                ...$data('OutboxSchema::repair'),
                title: 'The delivery queue, numbered above the old one',
                changes: static fn (Forecast $f) => $f->create(MiscTables::outbox())
            ),
            new Recipe(
                ...$inTables('conversion-ledger'),
                title: 'The conversion ledger\'s own columns and keys',
                changes: self::ledger(...),
                rewrites: [TableRegistry::CONVERSION_LOGS => 'a row without a ledger key gets its source and its key'],
            ),
            new Recipe(
                ...$inTables('ledger-currency'),
                title: 'The currency each conversion was counted in',
                changes: static fn (Forecast $f) => self::each(
                    static fn (string $column) => $f->add(ConversionTables::conversionLogs(), $column),
                    ['currency', 'stated_amount', 'stated_currency', 'currency_basis']
                ),
                rewrites: [
                    TableRegistry::CONVERSION_LOGS => 'a row without a currency takes its account\'s, where that'
                        . ' never changed',
                ],
            ),
            new Recipe(
                ...$inTables('same-ip-fallback'),
                title: 'The same-address fallback, on for the accounts already here',
                changes: self::sameIpFallback(...)
            ),
            new Recipe(
                ...$inTables('withhold-analytics'),
                title: 'Analytics recorded before anyone was asked, never sent',
                changes: static function (Forecast $f): void {
                    if ($f->has(TableRegistry::MESSAGING_EVENTS) && !$f->has(TableRegistry::MESSAGING_EVENTS, 'tier')) {
                        $f->changeToDeclared(CoreTables::messagingEvents(), 'delivery_status');
                    }
                    $f->add(CoreTables::messagingAttributes(), 'withheld');
                },
                rewrites: [
                    TableRegistry::MESSAGING_EVENTS => 'an unsent event is withheld',
                    TableRegistry::MESSAGING_ATTRIBUTES => 'the snapshot is withheld',
                ],
                applies: static fn (Forecast $f): bool => (
                    $f->has(TableRegistry::MESSAGING_EVENTS) && !$f->has(TableRegistry::MESSAGING_EVENTS, 'tier')
                )
                    || (
                        $f->has(TableRegistry::MESSAGING_ATTRIBUTES)
                            && !$f->has(TableRegistry::MESSAGING_ATTRIBUTES, 'consent_version')
                    )
            ),
        ];

        foreach (self::newestStepTables() as $definition) {
            $recipes[] = new Recipe(
                $version . '/table/' . $definition->tableName,
                'The table ' . $definition->tableName,
                substr(hash('sha256', $definition->createStatement), 0, 16),
                false,
                static function (Forecast $f) use ($definition): void {
                    $f->converge($definition);
                    self::afterTable($f, $definition);
                }
            );
        }

        return [
            ...$recipes,
            new Recipe(
                ...$inTables('hash-api-keys'),
                title: 'Each API key, kept as its hash',
                rewrites: [TableRegistry::API_KEYS => 'the hash and the first characters, in place of the key'],
                stopsOldVersion: 'it looks a key up by the key itself, which is no longer stored',
                loses: true,
                remaining: "SELECT COUNT(*) FROM `202_api_keys` WHERE `key_hash` IS NULL AND `api_key` <> ''"
            ),
            new Recipe(
                ...$inTables('essential-events'),
                title: 'Sign-ins and new accounts, marked essential',
                rewrites: [TableRegistry::MESSAGING_EVENTS => 'their tier'],
                remaining: "SELECT COUNT(*) FROM `202_messaging_events` WHERE event_name IN ('login',"
                    . " 'account_created') AND tier <> 'essential'"
            ),
            new Recipe(
                ...$inTables('cron-walks'),
                title: 'Where the cron\'s walks over older clicks start',
                rewrites: [
                    TableRegistry::REPEAT_VISIT_BACKFILL => 'one row',
                    TableRegistry::RECLICK_BACKFILL => 'one row',
                ],
            ),
            new Recipe(
                ...$inTables('click-ad-ids'),
                title: 'Which recent clicks carry an ad click id',
                rewrites: [TableRegistry::CLICKS_AD_IDS => 'a row for each id of a click of the last 30 days'],
                reads: [TableRegistry::CLICKS],
            ),
            new Recipe(
                ...$data('_upgrade_seed_bot202_facebook_pixel_lookups'),
                title: 'The Facebook Pixel Assistant\'s choices',
                rewrites: [
                    TableRegistry::BOT202_FACEBOOK_PIXEL_CONTENT_TYPE => 'the missing ones',
                    TableRegistry::BOT202_FACEBOOK_PIXEL_CLICK_EVENTS => 'the missing ones',
                ]
            ),
            new Recipe(
                ...$data('_upgrade_complete_landing_page_urls'),
                title: 'Landing page addresses saved without https://',
                rewrites: [TableRegistry::LANDING_PAGES => 'such an address is completed'] + self::TELLS_EDGE
            ),
            new Recipe(
                ...$data('_upgrade_trim_rotator_criteria'),
                title: 'Redirector rules saved with stray spaces',
                rewrites: [TableRegistry::ROTATOR_RULES_CRITERIA => 'such a value is trimmed'] + self::TELLS_EDGE
            ),
            new Recipe(
                $version . '/version',
                'The stored version becomes ' . $version,
                '1',
                rewrites: [TableRegistry::VERSION => $version]
            ),
            new Recipe(
                ...$data('SettlementSchema::repair'),
                title: 'The Shopify refund tables, if an early build left them short',
                changes: static function (Forecast $f): void {
                    $f->converge(ConversionTables::shopifyPendingRefunds());
                    $f->converge(ConversionTables::shopifyRefundTransactions());
                }
            ),
            new Recipe(
                ...$data('OpenAiDeliverySchema::repair'),
                title: 'The ChatGPT Ads delivery record, the same way',
                changes: static fn (Forecast $f) => $f->converge(ConversionTables::destinationDeliveries())
            ),
            new Recipe(
                ...$data('NotificationSchema::repair'),
                title: 'The traffic source notices, the same way',
                changes: static function (Forecast $f): void {
                    $f->converge(ConversionTables::notificationPending());
                    $f->converge(ConversionTables::notificationAckCounters());
                    $f->makeIndex(ConversionTables::notificationPending(), 'user_receipt');
                }
            ),
            new Recipe(
                ...$data('IngestionTime::repair'),
                title: 'When each conversion was taken in, the same way',
                changes: static fn (Forecast $f) => $f->add(ConversionTables::conversionLogs(), 'ingested_at')
            ),
            new Recipe(
                ...$data('RollupCurrencySchema::repair'),
                title: 'The report sums, apart by currency',
                changes: static function (Forecast $f): void {
                    if (
                        !in_array(
                            'currency',
                            $f->index(TableRegistry::ATTRIBUTION_ROLLUP, 'PRIMARY')->columns ?? [],
                            true
                        )
                    ) {
                        $f->makeIndex(AttributionTables::attributionRollup(), 'PRIMARY');
                    }
                }
            ),
            new Recipe(
                ...$data('ProviderReceiptSchema::repair'),
                title: 'The payment receipts, if an early build left them short',
                changes: static function (Forecast $f): void {
                    $f->add(ConversionTables::conversionLogs(), 'maxx_paid_confirmed');
                    $f->addIndex(ConversionTables::conversionLogs(), 'provider_receipt');
                    self::each(
                        $f->converge(...),
                        [
                            ConversionTables::providerReceiptClaims(),
                            ConversionTables::providerPaymentAliases(),
                            ConversionTables::heldPaymentNotifications(),
                        ]
                    );
                }
            ),
            new Recipe(
                $version . '/record',
                'That this build\'s step finished here',
                '1',
                rewrites: [TableRegistry::SCHEMA_REPAIRS => 'one row']
            ),
        ];
    }

    /**
     * The tables the newest step leaves as they are: it makes and converges
     * every other one this code declares. What is missing in one of these is
     * mended by no upgrade from REPLAY_FROM on.
     *
     * @return list<SchemaDefinition>
     */
    private static function outsideNewestStep(): array
    {
        return [
            CoreTables::version(),
            CoreTables::sessions(),
            CoreTables::cronjobs(),
            CoreTables::cronjobLogs(),
            CoreTables::mysqlErrors(),
            CoreTables::delayedSqls(),
            CoreTables::offers(),
            CoreTables::filters(),
            CoreTables::userDataFeedback(),
            CoreTables::messagingSync(),
            SyncTables::syncJobs(),
            SyncTables::syncJobEvents(),
            SyncTables::syncJobItems(),
            SyncTables::changeLog(),
            SyncTables::deletedLog(),
            SyncTables::syncAudit(),
            UserTables::users(),
            UserTables::usersLog(),
            UserTables::roles(),
            UserTables::permissions(),
            UserTables::rolePermission(),
            UserTables::userRole(),
            UserTables::authKeys(),
            UserTables::clickFilterSettings(),
            UserTables::clickFilterEntries(),
            ClickTables::clicks(),
            ClickTables::clicksAdvance(),
            ClickTables::clicksCounter(),
            ClickTables::clicksRecord(),
            ClickTables::clicksSite(),
            ClickTables::clicksSpy(),
            ClickTables::clicksTracking(),
            ClickTables::clicksVariable(),
            ClickTables::clicksRotator(),
            ClickTables::clicksTotal(),
            ClickTables::clickLatestVisits(),
            ClickTables::clicksFilterReason(),
            TrackingTables::trackingC1(),
            TrackingTables::trackingC2(),
            TrackingTables::trackingC3(),
            TrackingTables::trackingC4(),
            TrackingTables::cpaTrackers(),
            TrackingTables::keywords(),
            TrackingTables::bing(),
            TrackingTables::facebook(),
            TrackingTables::customVariables(),
            TrackingTables::variableSets(),
            TrackingTables::variableSets2(),
            CampaignTables::affCampaigns(),
            CampaignTables::affNetworks(),
            CampaignTables::ppcAccounts(),
            CampaignTables::ppcAccountPixels(),
            CampaignTables::landingPages(),
            CampaignTables::textAds(),
            ConversionTables::attributionPending(),
            ConversionTables::attributionBackfill(),
            ConversionTables::notificationCorrectionUrls(),
            ConversionTables::attributionRollupDirty(),
            ConversionTables::attributionRollupDirtyClicks(),
            ConversionTables::offlineConversionFeeds(),
            ConversionTables::offlineConversionNames(),
            ConversionTables::savedPostbacks(),
            ConversionTables::inboundLogPrune(),
            IdentityTables::identityVisitors(),
            IdentityTables::identityObservations(),
            IdentityTables::identityMerges(),
            AttributionTables::attributionJourneys(),
            AttributionTables::attributionJourneyMeta(),
            AttributionTables::attributionCredits(),
            AttributionTables::attributionAudit(),
            AttributionTables::attributionExports(),
            AttributionTables::attributionRollupOverrides(),
            LtvTables::customerAliases(),
            LtvTables::customerFields(),
            LtvTables::customerFieldValues(),
            LtvTables::products(),
            LtvTables::revenueLineItems(),
            LtvTables::ltvIntegrations(),
            LtvTables::ltvWebhookDeliveries(),
            LtvTables::personalizationTokens(),
            LtvTables::offerTransitions(),
            LtvTables::offerRecommendations(),
            LtvTables::engagementEvents(),
            LtvTables::companies(),
            RotatorTables::rotations(),
            AdNetworkTables::adNetworkFeeds(),
            AdNetworkTables::adNetworkAds(),
            AdNetworkTables::adNetworkTitles(),
            AdNetworkTables::adNetworkBodies(),
            AdNetworkTables::adFeedContentadTokens(),
            AdNetworkTables::adFeedOutbrainTokens(),
            AdNetworkTables::adFeedTaboolaTokens(),
            AdNetworkTables::adFeedCustomTokens(),
            AdNetworkTables::adFeedRevcontentTokens(),
            AdNetworkTables::adFeedFacebookTokens(),
            AppTables::appRegistrations(),
            AppTables::appPostbacks(),
            AppTables::appSkanEncodings(),
            AppTables::appSkanEncodingHistory(),
            AppTables::appInstalls(),
            AppTables::appIntegrityCredentials(),
            GoalTables::goalVersions(),
            GoalTables::goalSubjects(),
            GoalTables::goalProgress(),
            GoalTables::goalOutcomes(),
            SecretTables::deploymentSecrets(),
            SecretTables::geoipRefresh(),
            SecretTables::licenceAnswers(),
            MiscTables::ips(),
            MiscTables::ipsV6(),
            MiscTables::lastIps(),
            MiscTables::locationsCity(),
            MiscTables::locationsCountry(),
            MiscTables::locationsRegion(),
            MiscTables::locationsIsp(),
            MiscTables::browsers(),
            MiscTables::platforms(),
            MiscTables::deviceTypes(),
            MiscTables::deviceModels(),
            MiscTables::pixelTypes(),
            MiscTables::siteDomains(),
            MiscTables::siteUrls(),
            MiscTables::dataengine(),
            MiscTables::dataengineJob(),
            MiscTables::dirtyHours(),
            MiscTables::sortBreakdowns(),
            MiscTables::charts(),
            MiscTables::exportAdgroups(),
            MiscTables::exportCampaigns(),
            MiscTables::exportKeywords(),
            MiscTables::exportSessions(),
            MiscTables::exportTextads(),
            MiscTables::forecastEvents(),
            MiscTables::dniNetworks(),
            MiscTables::bot202FacebookPixelAssistant(),
        ];
    }

    /** @return list<SchemaDefinition> the tables the newest step makes and converges */
    public static function newestStepTables(): array
    {
        $outside = array_flip(
            array_map(static fn (SchemaDefinition $d): string => $d->tableName, self::outsideNewestStep())
        );

        return array_values(array_filter(
            PrereleaseRepair::definitions(),
            static fn (SchemaDefinition $d): bool => !isset($outside[$d->tableName])
        ));
    }

    /**
     * _upgrade_measurement_tables(): what it does before the tables, the tables, and what it does to some of them
     * after.
     *
     * @param array<SchemaDefinition> $definitions
     */
    private static function convergeAll(Forecast $f, array $definitions): void
    {
        $names = array_map(static fn (SchemaDefinition $d): string => $d->tableName, $definitions);
        if (in_array(TableRegistry::CONVERSION_LOGS, $names, true)) {
            self::ledger($f);
        }
        if (in_array(TableRegistry::USERS_PREF, $names, true)) {
            self::sameIpFallback($f);
            self::consentBanner($f);
        }
        foreach ($definitions as $definition) {
            $f->converge($definition);
            self::afterTable($f, $definition);
        }
    }

    private static function afterTable(Forecast $f, SchemaDefinition $definition): void
    {
        switch ($definition->tableName) {
            case TableRegistry::API_KEYS:
                // ApiKeyStore::widenLabel(), which only the newest step runs: it has the key_hash it runs after.
                $label = $f->column(TableRegistry::API_KEYS, 'label');
                if ($label?->collation !== null && !str_starts_with($label->collation, 'utf8mb4_')) {
                    $f->change(
                        TableRegistry::API_KEYS,
                        Column::fromArray(['type' => 'varchar(100)', 'collation' => 'utf8mb4_general_ci',
                        'nullable' => true,
                        'default' => null] + $label->toArray())
                    );
                }
                break;
            case TableRegistry::OFFER_EXPOSURES:
                $pool = $f->column(TableRegistry::OFFER_EXPOSURES, 'pool');
                if (
                    $pool !== null
                    && $pool->collation !== 'utf8mb4_bin'
                    && $pool->type === 'varchar(40)'
                    && !$pool->nullable
                    && $pool->default === null
                ) {
                    $f->changeToDeclared($definition, 'pool');
                }
                break;
            case TableRegistry::PPC_NETWORK_VARIABLES:
                $network = $f->column(TableRegistry::PPC_NETWORK_VARIABLES, 'ppc_network_id');
                if (
                    $network !== null
                    && !ColumnType::parse($network->type)->fit(ColumnType::parse('mediumint unsigned'))->holds()
                ) {
                    $f->changeToDeclared($definition, 'ppc_network_id', neverNegative: true);
                }
                break;
        }
    }

    /** _upgrade_1956_baseline() */
    private static function baseline(Forecast $f): void
    {
        $f->create(CoreTables::userDataFeedback());
        $password = $f->column(TableRegistry::USERS, 'user_pass');
        if (
            $password !== null
            && preg_match('/\A(?:var)?char\((\d+)\)\z/', $password->type, $width) === 1
            && (int) $width[1] < 255
        ) {
            $f->changeToDeclared(UserTables::users(), 'user_pass');
        }
    }

    private static function exactTransactionId(Forecast $f): void
    {
        if ($f->column(TableRegistry::CONVERSION_LOGS, 'transaction_id')?->collation !== 'utf8mb4_bin') {
            $f->changeToDeclared(ConversionTables::conversionLogs(), 'transaction_id');
        }
    }

    /** _upgrade_conversion_ledger(): a key that is not the ledger's is taken away, which the reconciler never does. */
    private static function ledger(Forecast $f): void
    {
        $logs = ConversionTables::conversionLogs();
        foreach (
            [
                'source', 'source_ref', 'event_name', 'payable', 'reverses_conv_id', 'superseded_by',
                'superseded_reason', 'dedupe_key', 'match_method',
            ] as $column
        ) {
            $f->add($logs, $column);
        }
        $key = $f->column(TableRegistry::CONVERSION_LOGS, 'dedupe_key');
        if ($key !== null && ($key->nullable || $key->collation !== 'utf8mb4_bin')) {
            $f->changeToDeclared($logs, 'dedupe_key');
        }
        self::exactTransactionId($f);
        $f->addIndex($logs, 'click_transaction');
        $f->addIndex($logs, 'uniq_click_dedupe');
        $f->dropIndex(TableRegistry::CONVERSION_LOGS, 'uniq_click_transaction');
        $f->addIndex($logs, 'reverses_conv_id');
        foreach (['payout_mode', 'identity_signals', 'app_registration_id'] as $column) {
            $f->add(CampaignTables::affCampaigns(), $column);
        }
        $f->addIndex(CampaignTables::affCampaigns(), 'app_registration_id');
    }

    /** _upgrade_same_ip_fallback() */
    private static function sameIpFallback(Forecast $f): void
    {
        $f->add(UserTables::usersPref(), 'user_pref_same_ip_fallback');
        $f->setDefault(UserTables::usersPref(), 'user_pref_same_ip_fallback');
    }

    /** _upgrade_consent_banner() */
    private static function consentBanner(Forecast $f): void
    {
        $f->add(UserTables::usersPref(), 'user_pref_consent_banner');
        $f->setDefault(UserTables::usersPref(), 'user_pref_consent_banner');
    }

    /** @param iterable<mixed> $of */
    private static function each(callable $do, iterable $of): void
    {
        foreach ($of as $one) {
            $do($one);
        }
    }
}
