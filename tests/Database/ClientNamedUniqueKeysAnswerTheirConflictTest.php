<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;

/**
 * A name a request chooses and a UNIQUE key holds (a model's name, a
 * sign-in name, a customer field key) is checked before the write and
 * answered "taken". Two requests with one name both pass that check, and
 * the second meets the key: unless its writer handles the duplicate key
 * (errno 1062) as the same answer, it is a server failure
 * (documentation/invariants/seq-c-attribution.md, SEQC-M11, SEQC-U01).
 *
 * Every text column in a UNIQUE or PRIMARY key (UniqueKeyCollationTest's
 * scan) is listed here once: as a name a request chooses, with the file
 * whose writer answers the duplicate key, or with why no request chooses
 * it. A new key is a decision. This is a floor: it asks that the writer's
 * file handles errno 1062, not that every write of the column goes through
 * that handler; the explorations named in the catalogue execute the races.
 */
final class ClientNamedUniqueKeysAnswerTheirConflictTest extends TestCase
{
    /** table.column => the file whose writer answers a duplicate key as the name taken */
    private const CHOSEN_BY_A_REQUEST = [
        '202_attribution_models.model_slug' => 'api/v3/Controllers/AttributionController.php',
        '202_users.user_name' => 'api/v3/Controllers/UsersController.php',
        '202_customer_fields.field_key' => '202-config/Ltv/MysqlCustomerFieldRepository.php',
        '202_companies.normalized_name' => '202-config/Ltv/MysqlCompanyRepository.php',
        '202_companies.domain' => '202-config/Ltv/MysqlCompanyRepository.php',
        '202_goals.live_name' => '202-config/Goals/MysqlGoalRepository.php',
        '202_app_registrations.app_key' => 'api/v3/Controllers/AppRegistrationsController.php',
    ];

    private const FIXED = 'a fixed word or a value this code generates; no request chooses it';
    private const DEDUPE = 'an id another system or the click sent, written by an upsert or a dedupe: a duplicate is a replay, not a name taken';
    private const LEGACY = 'a legacy table no request path names a value of';

    /** table.column => why no request chooses it as a name */
    private const NOT_CHOSEN_BY_A_REQUEST = [
        '202_ad_platform_conversions.account_ref' => self::DEDUPE,
        '202_ad_platform_conversions.ad_ref' => self::DEDUPE,
        '202_ad_platform_conversions.platform' => self::FIXED,
        '202_alert_log.alert_kind' => self::FIXED,
        '202_alert_state.alert_kind' => self::FIXED,
        '202_app_installs.install_uuid' => self::DEDUPE,
        '202_app_postbacks.dedupe_hash' => self::DEDUPE,
        '202_app_registrations.app_token' => self::FIXED,
        '202_app_registrations.platform' => self::FIXED,
        '202_app_skan_encodings.coarse_value' => self::FIXED,
        '202_bing.msclkid' => self::LEGACY,
        '202_conversion_logs.dedupe_key' => self::DEDUPE,
        '202_customer_aliases.alias_type' => self::FIXED,
        '202_deployment_secrets.secret_name' => self::FIXED,
        '202_destination_deliveries.kind' => self::FIXED,
        '202_exchange_rates.from_currency' => 'a currency code the rate cache writes by upsert',
        '202_exchange_rates.to_currency' => 'a currency code the rate cache writes by upsert',
        '202_facebook.fbclid' => self::LEGACY,
        '202_goal_events.event_id' => self::DEDUPE,
        '202_goal_events.subject_type' => self::FIXED,
        '202_goal_outcomes.event_id' => self::DEDUPE,
        '202_goal_outcomes.subject_type' => self::FIXED,
        '202_goal_progress.subject_type' => self::FIXED,
        '202_goal_subjects.subject_type' => self::FIXED,
        '202_goals.builtin' => self::FIXED,
        '202_goals.scope' => self::FIXED,
        '202_google.gclid' => self::LEGACY,
        '202_held_payment_notifications.dedupe' => self::DEDUPE,
        '202_identity_observations.signal_hash' => self::FIXED,
        '202_identity_observations.signal_type' => self::FIXED,
        '202_identity_signals.signal_hash' => self::FIXED,
        '202_identity_signals.signal_type' => self::FIXED,
        '202_integration_secrets.secret_name' => self::FIXED,
        '202_legacy_google_feed_fetches.conversion_name' => self::LEGACY,
        '202_licence_answers.key_sha256' => self::FIXED,
        '202_notification_pending.kind' => self::FIXED,
        '202_offer_recommendations.surface' => self::FIXED,
        '202_offline_conversion_names.platform' => 'a fixed word; the names are written by an upsert per platform',
        '202_pixel_types.pixel_type' => self::LEGACY,
        '202_products.external_product_id' => self::DEDUPE,
        '202_revenue_events.idempotency_key' => self::DEDUPE,
        '202_sessions.session_id' => self::FIXED,
        '202_shopify_pending_refunds.refund_id' => self::DEDUPE,
        '202_shopify_refund_transactions.transaction_id' => self::DEDUPE,
        '202_spend_ledger.account_ref' => self::DEDUPE,
        '202_spend_ledger.ad_ref' => self::DEDUPE,
        '202_spend_ledger.platform' => self::FIXED,
        '202_subscriptions.external_sub_id' => self::DEDUPE,
        '202_sync_audit.job_uuid' => self::FIXED,
        '202_sync_jobs.job_uuid' => self::FIXED,
        '202_variable_sets2.variables' => self::LEGACY,
    ];

    public function testEveryKeyTextColumnIsListedOnce(): void
    {
        $found = array_keys(UniqueKeyCollationTest::keyTextColumns());
        $listed = [...array_keys(self::CHOSEN_BY_A_REQUEST), ...array_keys(self::NOT_CHOSEN_BY_A_REQUEST)];
        self::assertSame([], array_values(array_intersect(array_keys(self::CHOSEN_BY_A_REQUEST), array_keys(self::NOT_CHOSEN_BY_A_REQUEST))), 'listed twice');
        sort($found);
        sort($listed);
        self::assertSame($found, $listed, 'A text column in a UNIQUE or PRIMARY key is not listed here (or a listed one is gone). '
            . 'If a request chooses its value and a check answers "taken", handle errno 1062 in its writer as that answer and list the file; '
            . 'otherwise list it with why no request chooses it.');
    }

    public function testEveryChosenNamesWriterAnswersADuplicateKey(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (self::CHOSEN_BY_A_REQUEST as $column => $file) {
            $source = (string) file_get_contents($root . '/' . $file);
            $handles = preg_match('/isMysqlError\(\s*\$\w+\s*,\s*1062\b/', $source) === 1
                || preg_match('/function\s+duplicateKeyConflictMessage\s*\(\s*\)\s*:\s*\?string\s*\{[^}]*?\breturn\s+[\'"]/s', $source) === 1;
            self::assertTrue($handles, "$column: $file does not answer errno 1062 (isMysqlError(\$e, 1062, …) or a duplicateKeyConflictMessage() that names one)");
        }
    }
}
