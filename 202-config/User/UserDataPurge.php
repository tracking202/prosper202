<?php

declare(strict_types=1);

namespace Prosper202\User;

use Api\V3\Apps\AppDataPurge;
use Prosper202\Attribution\ExportFiles;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Click\PublisherCredit;
use Prosper202\Database\Connection;
use Prosper202\Delivery\Outbox;

/**
 * Deleting a user: the soft delete of the 202_users row and the purge of the
 * data that must not outlive it, committed together.
 *
 * Every delete path — Account › User Management, DELETE /api/v3/users/{id}
 * and MysqlUserRepository::softDelete() — goes through deleteUser(), so the
 * cascade is one list rather than three (CLAUDE.md #5; UserDeletionPurgeTest
 * refuses any other writer of user_deleted = 1). The cascade, table by table, and what later PRs add to
 * it, is written down in documentation/features/measurement-rewrite-plan.md
 * §7.2. In short:
 *
 *  - the MTA engine's per-user state (PR 9: models, journeys and their
 *    meta, credits, export jobs, audit, and the outbox rows of the user's
 *    conversions) is deleted; the export jobs' CSV files are removed from
 *    disk once the delete has committed (the rows are the only record of
 *    their names, so the names are read inside the transaction first);
 *  - the identity graph (PR 2) is deleted: the account's hashing and linking
 *    keys, its visitors, signals and merges, and the per-click observations
 *    and visitor keys of the user's clicks — the links that say which
 *    clicks were one person — and the ChatGPT Ads pixel's browser
 *    references their landing pages sent;
 *  - app measurement is purged by AppDataPurge: registrations, SKAN
 *    encodings and Android installs deleted, postbacks released to
 *    unclaimed, the campaigns linked to the registrations unlinked;
 *  - the traffic-source notification outbox rows of the user's conversions
 *    are deleted (PR 5): a deleted account's queued postbacks never go out;
 *    and the correction URLs set on its traffic sources' pixels (PR 11) go
 *    with them;
 *  - the goals engine (PR 4) is deleted: goals and their versions, campaign
 *    payouts, and every subject's events, progress and outcomes — the
 *    ledger rows the outcomes wrote stay, with the clicks;
 *  - the LTV state is deleted: customers (names, emails, CRM fields),
 *    aliases, companies, the revenue ledger and its line items, products,
 *    subscriptions, integrations and webhooks with their secrets, and the
 *    personalization, offer and engagement rows;
 *  - the revenue-upload batch records (the uploaded file names) are deleted;
 *  - the user's REST API keys and remember-me login keys are revoked, and
 *    the addresses they signed in from are forgotten. Sessions already refuse a deleted
 *    user (functions-auth.php reads user_deleted); the API authenticates by
 *    key alone, so before this a deleted user's key kept working — and could
 *    register the very apps whose postbacks the purge had just released;
 *    once the delete commits, the MCP server is asked to stop the watchers of
 *    the user's AI connections (AiWatchers), best effort;
 *  - clicks and conversion rows are KEPT, as they always were: they are the
 *    account's traffic record and other reports aggregate them.
 *
 * All of it runs in one transaction, and any statement that fails rolls the
 * whole delete back and throws: a user marked deleted with half their data
 * still linked is the outcome this refuses.
 */
final class UserDataPurge
{
    /**
     * The MTA engine's per-user state (AttributionTables, plan §6.3–6.4),
     * children before parents: credits and journeys are keyed by conversion
     * and model, not user, so they are reached through the models and the
     * journey meta that name the user, before those go. The outbox rows of
     * the user's conversions go too, and the worker refuses a deleted user's
     * conversion, or it would rebuild the journeys (and a default model) the
     * purge just removed. Every AttributionTables table has a statement
     * here; UserDeletionPurgeTest holds the two lists equal.
     */
    public const MTA_STATEMENTS = [
        'DELETE cr FROM 202_attribution_credits cr JOIN 202_attribution_models m ON m.model_id = cr.model_id WHERE m.user_id = ?',
        'DELETE j FROM 202_attribution_journeys j JOIN 202_attribution_journey_meta jm ON jm.conv_id = j.conv_id WHERE jm.user_id = ?',
        'DELETE FROM 202_attribution_journey_meta WHERE user_id = ?',
        'DELETE p FROM 202_attribution_pending p JOIN 202_conversion_logs c ON c.conv_id = p.conv_id WHERE c.user_id = ?',
        'DELETE FROM 202_attribution_exports WHERE user_id = ?',
        'DELETE FROM 202_attribution_models WHERE user_id = ?',
        'DELETE FROM 202_attribution_audit WHERE user_id = ?',
        // The report rollup (PR 13): sums of the rows above, and the marks
        // and overrides it keeps beside them.
        'DELETE FROM 202_attribution_rollup WHERE user_id = ?',
        'DELETE FROM 202_attribution_rollup_dirty WHERE user_id = ?',
        'DELETE FROM 202_attribution_rollup_dirty_clicks WHERE user_id = ?',
        'DELETE FROM 202_attribution_rollup_overrides WHERE user_id = ?',
        'DELETE FROM 202_attribution_rollup_state WHERE user_id = ?',
    ];

    /** The identity graph's per-user rows; observations first, while the clicks still name the user. */
    private const IDENTITY_STATEMENTS = [
        'DELETE o FROM 202_identity_observations o JOIN 202_clicks c ON c.click_id = o.click_id WHERE c.user_id = ?',
        'DELETE FROM 202_clicks_visitor WHERE user_id = ?',
        'DELETE FROM 202_ip_retention WHERE user_id = ?',
        'DELETE FROM 202_privacy_requests WHERE user_id = ?',
        'DELETE FROM 202_purlink_exit_order WHERE user_id = ?',
        'DELETE FROM 202_purlink_pixel_fires WHERE user_id = ?',
        'DELETE FROM 202_identity_merges WHERE user_id = ?',
        'DELETE FROM 202_identity_signals WHERE user_id = ?',
        'DELETE FROM 202_identity_visitors WHERE user_id = ?',
        'DELETE FROM 202_identity_keys WHERE user_id = ?',
    ];

    /**
     * The goals engine's per-user rows (GoalTables): per-subject state before
     * the definitions it was evaluated against. Every GoalTables table has a
     * statement here; UserDeletionPurgeTest holds the two lists equal.
     */
    public const GOAL_STATEMENTS = [
        'DELETE FROM 202_goal_outcomes WHERE user_id = ?',
        'DELETE FROM 202_goal_progress WHERE user_id = ?',
        'DELETE FROM 202_goal_events WHERE user_id = ?',
        'DELETE FROM 202_goal_subjects WHERE user_id = ?',
        'DELETE FROM 202_purlink_goal_subjects WHERE user_id = ?',
        'DELETE FROM 202_campaign_goals WHERE user_id = ?',
        'DELETE v FROM 202_goal_versions v JOIN 202_goals g ON g.goal_id = v.goal_id WHERE g.user_id = ?',
        'DELETE FROM 202_goals WHERE user_id = ?',
    ];

    /**
     * The LTV state (LtvTables): customers and their CRM fields, aliases,
     * companies, the revenue ledger and its line items, products,
     * subscriptions, the integrations and webhooks (with their signing
     * secrets) and their deliveries, the personalization and offer
     * state, and the payback model fitted from them. Every table carries user_id, so each goes by it; children
     * before the rows they name. Every LtvTables table has a statement here;
     * UserDeletionPurgeTest holds the two lists equal.
     */
    public const LTV_STATEMENTS = [
        'DELETE FROM 202_ltv_webhook_deliveries WHERE user_id = ?',
        'DELETE FROM 202_ltv_webhooks WHERE user_id = ?',
        'DELETE FROM 202_ltv_integrations WHERE user_id = ?',
        'DELETE FROM 202_revenue_line_items WHERE user_id = ?',
        'DELETE FROM 202_revenue_receipts WHERE user_id = ?',
        'DELETE FROM 202_revenue_reference_repairs WHERE user_id = ?',
        'DELETE FROM 202_revenue_events WHERE user_id = ?',
        'DELETE FROM 202_subscriptions WHERE user_id = ?',
        'DELETE FROM 202_personalization_tokens WHERE user_id = ?',
        'DELETE FROM 202_offer_decisions WHERE user_id = ?',
        'DELETE FROM 202_offer_tests WHERE user_id = ?',
        'DELETE FROM 202_offer_pools WHERE user_id = ?',
        'DELETE FROM 202_offer_exposures WHERE user_id = ?',
        'DELETE FROM 202_offer_recommendations WHERE user_id = ?',
        'DELETE FROM 202_offer_transitions WHERE user_id = ?',
        'DELETE FROM 202_engagement_events WHERE user_id = ?',
        'DELETE FROM 202_customer_field_values WHERE user_id = ?',
        'DELETE FROM 202_customer_fields WHERE user_id = ?',
        'DELETE FROM 202_customer_aliases WHERE user_id = ?',
        'DELETE FROM 202_customers WHERE user_id = ?',
        'DELETE FROM 202_companies WHERE user_id = ?',
        'DELETE FROM 202_products WHERE user_id = ?',
        'DELETE FROM 202_payback_learning WHERE user_id = ?',
    ];

    /**
     * The user's revenue-upload batches: the file names they uploaded. The
     * conversion rows the batches wrote stay, with the clicks. And the
     * conversion names their offline conversion files were sent under.
     */
    public const CONVERSION_STATEMENTS = [
        'DELETE FROM 202_conversion_uploads WHERE user_id = ?',
        'DELETE FROM 202_conversion_contact_hashes WHERE user_id = ?',
        'DELETE FROM 202_offline_conversion_names WHERE user_id = ?',
        // The requests the inbound log kept for the account.
        'DELETE FROM 202_inbound_log WHERE user_id = ?',
        'DELETE FROM 202_inbound_log_prune WHERE user_id = ?',
        'DELETE FROM 202_postback_queue WHERE user_id = ?',
        'DELETE FROM 202_held_payment_notifications WHERE user_id = ?',
        'DELETE FROM 202_payment_references WHERE user_id = ?',
        'DELETE FROM 202_shopify_pending_refunds WHERE user_id = ?',
        'DELETE FROM 202_shopify_refund_transactions WHERE user_id = ?',
    ];

    /** Run as Outbox::deleteOf(), by key: a range would hold the gaps other accounts' sales queue their events in. */
    private const OUTBOX_PURGE = 'DELETE FROM 202_outbox WHERE user_id = ?';

    private const ACK_COUNTER_PURGE = 'DELETE FROM 202_notification_ack_counters WHERE user_id = ?';

    /** Queued traffic-source postbacks, where corrections to them would go, the destinations and their deliveries, the ad platform connections and queued Slack and Telegram notices: a deleted account's never go out. */
    private const NOTIFICATION_STATEMENTS = [
        'DELETE FROM 202_notification_pending WHERE user_id = ?',
        self::ACK_COUNTER_PURGE,
        'DELETE FROM 202_notification_correction_urls WHERE user_id = ?',
        'DELETE FROM 202_destination_verdicts WHERE user_id = ?',
        'DELETE FROM 202_destination_deliveries WHERE user_id = ?',
        'DELETE FROM 202_destinations WHERE user_id = ?',
        'DELETE FROM 202_google_ads_geo_receipts WHERE user_id = ?',
        'DELETE FROM 202_provider_receipt_claims WHERE user_id = ?',
        'DELETE FROM 202_provider_payment_aliases WHERE user_id = ?',
        'DELETE FROM 202_ad_connections WHERE user_id = ?',
        // Queued and past deliveries: what waits would go to the account's receivers.
        self::OUTBOX_PURGE,
        // How their receivers answered.
        'DELETE FROM 202_delivery_receivers WHERE user_id = ?',
        // Slack notices still waiting: they would go to the account's webhook.
        'DELETE FROM 202_slack_notices WHERE user_id = ?',
    ];

    /** Taken first in the delete's transaction: see deleteUser(). */
    public const LOCK_USER = 'SELECT user_id FROM 202_users WHERE user_id = ? FOR UPDATE';

    /**
     * What lets the user act at all through the API, and the offline
     * conversion files' fetch URLs, which hand out the user's conversions
     * to whoever holds one; revoked with the rest.
     */
    private const ACCESS_STATEMENTS = [
        'DELETE FROM 202_api_keys WHERE user_id = ?',
        'DELETE FROM 202_api_key_activity WHERE user_id = ?',
        'DELETE FROM 202_api_key_revocations WHERE user_id = ?',
        RememberMeKeys::REVOKE_ALL,
        'DELETE FROM 202_last_ips WHERE user_id = ?',
        'DELETE FROM 202_offline_conversion_feeds WHERE user_id = ?',
        // The postback token and whether postbacks must carry it.
        'DELETE FROM 202_postback_auth WHERE user_id = ?',
        'DELETE FROM 202_saved_postbacks WHERE user_id = ?',
        // The integration secrets the account stored (IntegrationSecretStore), and their changes.
        'DELETE FROM 202_integration_secrets WHERE user_id = ?',
        'DELETE FROM 202_integration_secret_events WHERE user_id = ?',
        // The click filter's settings and address list (the clicks' reasons stay with the clicks).
        'DELETE FROM 202_click_filter_entries WHERE user_id = ?',
        'DELETE FROM 202_click_filter_settings WHERE user_id = ?',
        // Where the outcomes of the account's repeat visits counted, derived from the conversions.
        'DELETE FROM 202_repeat_visit_outcomes WHERE user_id = ?',
        'DELETE FROM 202_repeat_visit_superseded WHERE user_id = ?',
        // IPQualityScore scoring: the visitors' cached address scores, and how far it walked.
        'DELETE FROM 202_ipqs_scores WHERE user_id = ?',
        'DELETE FROM 202_ipqs_progress WHERE user_id = ?',
        // The money-loss alerts' settings and the incidents they were sent for.
        'DELETE FROM 202_alert_settings WHERE user_id = ?',
        'DELETE FROM 202_alert_state WHERE user_id = ?',
        'DELETE FROM 202_alert_log WHERE user_id = ?',
        'DELETE FROM 202_link_checks WHERE user_id = ?',
        'DELETE FROM 202_link_rule_switches WHERE user_id = ?',
        // Whether the user is told of proposed changes, and the ones waiting for a notice.
        'DELETE FROM 202_proposal_notices WHERE user_id = ?',
        // Whether the user gets the weekly brief.
        'DELETE FROM 202_weekly_briefs WHERE user_id = ?',
        // The Home offers the user hid.
        'DELETE FROM 202_home_offer_answers WHERE user_id = ?',
        // The AI agent limits and the log of what they decided.
        'DELETE FROM 202_agent_guard WHERE user_id = ?',
        'DELETE FROM 202_agent_guard_log WHERE user_id = ?',
        // What the account's tracking checks found.
        'DELETE FROM 202_setup_checks WHERE user_id = ?',
        // Review plans: the checks that would otherwise run on the account's
        // behalf every hour, and what they found.
        'DELETE FROM 202_review_plan_runs WHERE user_id = ?',
        'DELETE FROM 202_review_plan_checks WHERE user_id = ?',
        'DELETE FROM 202_review_plans WHERE user_id = ?',
        // Shared benchmarks: the switches, group and contributor id, and
        // the record of what was sent. The deletes stay: deleteUser() queues
        // one for the service first (DeletedUserBenchmarks), retried and its
        // receipt kept after the account is gone.
        'DELETE FROM 202_benchmark_reads WHERE user_id = ?',
        "DELETE FROM 202_benchmark_sends WHERE user_id = ? AND kind = 'contribute'",
        'DELETE FROM 202_benchmark_tools WHERE user_id = ?',
        'DELETE FROM 202_benchmark_settings WHERE user_id = ?',
        'DELETE FROM 202_benchmark_source_kinds WHERE user_id = ?',
        // What the account's fatigue history taught its fatigue report.
        'DELETE FROM 202_fatigue_learning WHERE user_id = ?',
        // Values learned from the account's data, and their changes.
        'DELETE FROM 202_learned_setting_history WHERE user_id = ?',
        'DELETE FROM 202_learned_settings WHERE user_id = ?',
        // What its traffic sources' outbound clicks are worth to the Facebook Pixel Assistant.
        'DELETE FROM 202_bot202_facebook_pixel_values WHERE user_id = ?',
        // Each change of the account's currency.
        'DELETE FROM 202_currency_changes WHERE user_id = ?',
        // The event ledger's records; the chain's commitments stay and say nothing without them.
        'DELETE FROM 202_ledger_records WHERE user_id = ?',
        // The referral switch, the claims signed and the merchants' receipts for the account's clicks.
        'DELETE FROM 202_referral_settings WHERE user_id = ?',
        'DELETE FROM 202_referral_claims WHERE user_id = ?',
        'DELETE FROM 202_referral_documents WHERE user_id = ?',
        // What agents proposed, changed and tried on the account.
        'DELETE FROM 202_agent_journal WHERE user_id = ?',
        'DELETE FROM 202_agent_guard_pauses WHERE user_id = ?',
        // The publishers the account's links credit (the accounts whose
        // links credit the user lose their grants by removeGrantsOfUser()).
        'DELETE FROM 202_publisher_grants WHERE user_id = ?',
        // The extensions the account installed; their keys and webhooks go with the account's own.
        'DELETE FROM 202_extension_versions WHERE user_id = ?',
        'DELETE FROM 202_extension_events WHERE user_id = ?',
        'DELETE FROM 202_extensions WHERE user_id = ?',
    ];

    /** The accounts whose links credit the user, read under lock. */
    public const GRANTING_OWNERS = 'SELECT user_id FROM 202_publisher_grants WHERE publisher_user_id = ? FOR UPDATE';

    /**
     * Every purge statement, in the order deleteUser() runs them.
     *
     * @return list<string>
     */
    public static function statements(): array
    {
        return array_merge(
            self::ACCESS_STATEMENTS,
            self::NOTIFICATION_STATEMENTS,
            self::MTA_STATEMENTS,
            self::IDENTITY_STATEMENTS,
            self::GOAL_STATEMENTS,
            self::LTV_STATEMENTS,
            self::CONVERSION_STATEMENTS
        );
    }

    public function __construct(
        private readonly \mysqli $db,
        private readonly ?ExportFiles $exportFiles = null
    ) {
    }

    /**
     * What deleteUser() does, table by table, for a delete preview
     * (`DELETE /users/{id}?dry_run=1`). Read from the same statement lists,
     * MysqlClickRepository::ACCOUNT_PURGED_TABLES and
     * AppDataPurge::TABLE_ACTIONS that the delete runs, so the preview
     * cannot promise a different cascade from the one that happens.
     *
     * @return list<array{resource: string, action: string, where: string}>
     */
    public static function cascade(int $userId): array
    {
        $cascade = [];
        foreach (self::statements() as $sql) {
            if (preg_match('/^DELETE (?:\w+ )?FROM (\w+)/', $sql, $m) !== 1) {
                throw new \LogicException('Unreadable purge statement: ' . $sql);
            }
            $cascade[] = ['resource' => $m[1], 'action' => 'delete', 'where' => 'belongs to user ' . $userId];
        }
        foreach (MysqlClickRepository::ACCOUNT_PURGED_TABLES as $table) {
            $cascade[] = ['resource' => $table, 'action' => 'delete', 'where' => 'joined to a click of user ' . $userId];
        }
        $cascade[] = [
            'resource' => '202_publisher_grants',
            'action' => 'delete',
            'where' => 'another account\'s links credit user ' . $userId,
        ];
        $cascade[] = [
            'resource' => 'attribution export files',
            'action' => 'removed from disk once the delete commits',
            'where' => 'named by an export row of user ' . $userId,
        ];
        foreach (AppDataPurge::TABLE_ACTIONS as $table => $action) {
            $cascade[] = [
                'resource' => $table,
                'action' => $action === 'release'
                    ? 'release (user_id set to 0, registration_id to NULL; test-signal trust withdrawn)'
                    : $action,
                'where' => 'user_id = ' . $userId,
            ];
        }
        foreach (AppDataPurge::LINK_ACTIONS as $table => $action) {
            $cascade[] = ['resource' => $table, 'action' => $action, 'where' => 'names a registration of user ' . $userId];
        }
        $cascade[] = [
            'resource' => '202_benchmark_sends',
            'action' => 'a delete of everything shared with the benchmarks service queued first (DeletedUserBenchmarks); the deletes and their receipts kept',
            'where' => 'the contributor id of user ' . $userId,
        ];
        $cascade[] = ['resource' => '202_users', 'action' => 'soft delete (user_deleted = 1)', 'where' => 'user_id = ' . $userId];

        return $cascade;
    }

    /**
     * Soft-delete the user and purge their data, atomically.
     *
     * @throws \RuntimeException when any statement fails; nothing is changed
     * @throws \InvalidArgumentException when the id is not positive; nothing is changed
     */
    public function deleteUser(int $userId): void
    {
        if ($userId < 1) {
            throw new \InvalidArgumentException('A user id to delete is positive');
        }

        // Read before the delete, used after it commits: a delete rolled back
        // keeps the user's AI connections watching.
        $watchers = new \Api\V3\Support\AiWatchers();
        try {
            $aiTokens = \Api\V3\Support\AiWatchers::connectionTokens($this->db, $userId);
        } catch (\Throwable $e) {
            error_log('p202 user delete: the AI connection keys of user ' . $userId . ' could not be read: '
                . $e->getMessage());
            $aiTokens = [];
        }

        try {
            $conn = new Connection($this->db);
            [$exportFileNames, $unlinked] = $conn->transaction(function () use ($userId, $conn): array {
                // The user row is locked first, before anything is purged. The
                // attribution worker reads user_deleted with a shared lock on
                // that row before it writes a conversion's journey and credits,
                // so the two serialize: a worker already holding it finishes and
                // commits, and the purge below then deletes what it wrote; a
                // worker that comes after waits for this commit and reads the
                // user as deleted. Taken last (with the soft delete), the lock
                // let a worker write between the purge's DELETEs and its commit,
                // and those rows outlived the user.
                $this->run(self::LOCK_USER, $userId);
                // Read inside the transaction, before the rows that hold them go.
                $exportFileNames = $this->exportFileNames($userId);
                // What the account shared goes from the benchmarks service too.
                \Prosper202\Benchmarks\DeletedUserBenchmarks::queueDelete($conn, $userId, time());
                foreach (self::statements() as $sql) {
                    if ($sql === self::OUTBOX_PURGE) {
                        // Last, below.
                        continue;
                    }
                    try {
                        $this->run($sql, $userId);
                    } catch (\Throwable $error) {
                        if ($sql !== self::ACK_COUNTER_PURGE || !Connection::isMysqlError($error, 1146, "doesn't exist")) {
                            throw $error;
                        }
                    }
                }
                $this->removeGrantsOfUser($conn, $userId);
                // The clicks' browser references, by the click writer (ClickRowsWrittenOnlyByTheWriterTest).
                (new MysqlClickRepository($conn))->purgeAccount($userId);
                $unlinked = (new AppDataPurge($this->db))->purgeUser($userId);
                // Every open session of the user ends with the delete
                // (SessionGeneration), so a row restored by hand stays signed out.
                $this->run(
                    'UPDATE 202_users SET user_deleted = 1,'
                        . ' user_session_generation = user_session_generation + 1 WHERE user_id = ?',
                    $userId
                );
                // Last: with the newest delivery of all gone, other accounts' sales wait to queue theirs until this commits.
                self::purgeOutbox($conn, $userId);

                return [$exportFileNames, $unlinked];
            });
        } catch (\Throwable $e) {
            throw new \RuntimeException('User ' . $userId . ' was not deleted: ' . $e->getMessage(), 0, $e);
        }

        // An event queued by a sale that was still committing.
        try {
            self::purgeOutbox($conn, $userId);
        } catch (\Throwable $e) {
            error_log('p202 user delete: user ' . $userId . ' was deleted, but not every delivery queued for them: ' . $e->getMessage());
        }

        // Best effort: the deleted keys already read nothing.
        if (!$watchers->stopAllOf($aiTokens)) {
            error_log('p202 user delete: user ' . $userId . ' was deleted, but the MCP server did not confirm that'
                . ' the watchers of their AI connections stopped');
        }

        // The campaigns the purge unlinked from the deleted registrations
        // go in the change feed, after the commit. The user IS deleted by
        // now, so a feed that cannot be written is logged by name rather
        // than thrown as "not deleted" (CLAUDE.md #13).
        foreach ($unlinked as $ownerId => $campaignIds) {
            try {
                (new \Api\V3\Controllers\CampaignsController($this->db, $ownerId))->recordLinkChanges($campaignIds);
            } catch (\Throwable $e) {
                error_log('p202 user delete: user ' . $userId . ' was deleted, but the change feed did not record the unlink of campaigns '
                    . implode(', ', $campaignIds) . ': ' . $e->getMessage());
            }
        }

        // The files go only once the rows that named them are gone for good:
        // removed first, a rolled-back delete would leave export rows whose
        // downloads find nothing. A file that cannot be removed does not undo
        // a committed delete; it is logged by name so it can be found.
        $files = $this->exportFiles ?? new ExportFiles();
        foreach ($exportFileNames as $name) {
            try {
                if (!$files->remove($name)) {
                    error_log('UserDataPurge: attribution export file ' . $name . ' of deleted user ' . $userId . ' could not be removed');
                }
            } catch (\Throwable $e) {
                error_log('UserDataPurge: an attribution export file of deleted user ' . $userId . ' was not removed: ' . $e->getMessage());
            }
        }
    }

    /**
     * Each grant another account's links hold for the user, removed by its
     * owner and the user, as Get Links removes one.
     */
    private function removeGrantsOfUser(Connection $conn, int $userId): void
    {
        $stmt = $conn->prepareWrite(self::GRANTING_OWNERS);
        $conn->bind($stmt, 'i', [$userId]);
        $grants = new PublisherCredit($conn);
        foreach ($conn->fetchAll($stmt) as $row) {
            $grants->revoke((int) $row['user_id'], $userId);
        }
    }

    /**
     * The stored names of the user's export files.
     *
     * @return list<string>
     */
    private function exportFileNames(int $userId): array
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareWrite('SELECT file_path FROM 202_attribution_exports WHERE user_id = ? AND file_path IS NOT NULL');
        $conn->bind($stmt, 'i', [$userId]);

        return array_map(static fn (array $row): string => (string) $row['file_path'], $conn->fetchAll($stmt));
    }

    private static function purgeOutbox(Connection $conn, int $userId): void
    {
        foreach (Outbox::CHANNELS as $channel) {
            (new Outbox($conn))->deleteOf($userId, $channel);
        }
    }

    private function run(string $sql, int $userId): void
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareWrite($sql);
        $conn->bind($stmt, 'i', [$userId]);
        $conn->executeUpdate($stmt);
    }
}
