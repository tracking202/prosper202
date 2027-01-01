<?php

declare(strict_types=1);

namespace Prosper202\Audit;

/**
 * Which tables the audit log watches. Every table of the schema is in
 * ENTITIES or in NOT_AUDITED (AuditCoversEveryTableTest), and one in neither
 * is logged under its own name: a table nobody classified is never silent.
 */
final class AuditTables
{
    /** Kept by what people decide: logged whoever writes it, the system included. */
    public const SETUP = 'setup';
    /** Also filled by visitors, networks and workers: logged only when a signed-in person or a key writes it. */
    public const DATA = 'data';

    /**
     * Table => [entity, the column that names one, kind]. Entities are named
     * as the API's areas and the change feed name them. A null column: the
     * row has no id that may be shown.
     */
    public const ENTITIES = [
        '202_aff_campaigns' => ['campaigns', 'aff_campaign_id', self::SETUP],
        '202_campaign_economics' => ['campaign-economics', 'aff_campaign_id', self::SETUP],
        '202_campaign_goals' => ['campaign-goals', 'campaign_id', self::SETUP],
        '202_aff_networks' => ['aff-networks', 'aff_network_id', self::SETUP],
        '202_ppc_networks' => ['ppc-networks', 'ppc_network_id', self::SETUP],
        '202_ppc_network_variables' => ['ppc-network-variables', 'ppc_variable_id', self::SETUP],
        '202_ppc_accounts' => ['ppc-accounts', 'ppc_account_id', self::SETUP],
        '202_ppc_account_pixels' => ['ppc-account-pixels', 'pixel_id', self::SETUP],
        '202_notification_correction_urls' => ['ppc-account-pixels', 'pixel_id', self::SETUP],
        '202_trackers' => ['trackers', 'tracker_id', self::SETUP],
        '202_landing_pages' => ['landing-pages', 'landing_page_id', self::SETUP],
        '202_landing_page_split_tests' => ['landing-page-split-tests', 'landing_page_id', self::SETUP],
        '202_landing_page_ai_steps' => ['landing-page-ai-steps', 'landing_page_id', self::SETUP],
        '202_landing_page_openai_pixel' => ['landing-pages', 'landing_page_id', self::SETUP],
        '202_bot202_facebook_pixel_assistant' => ['landing-pages', 'landing_page_id', self::SETUP],
        '202_text_ads' => ['text-ads', 'text_ad_id', self::SETUP],
        '202_rotators' => ['rotators', 'id', self::SETUP],
        '202_rotator_rules' => ['rotator-rules', 'id', self::SETUP],
        '202_rotator_rules_criteria' => ['rotator-rules', 'rule_id', self::SETUP],
        '202_rotator_rules_redirects' => ['rotator-rules', 'rule_id', self::SETUP],
        '202_forecast_events' => ['forecast-events', 'event_id', self::SETUP],
        '202_goals' => ['goals', 'goal_id', self::SETUP],
        '202_goal_versions' => ['goals', 'goal_id', self::SETUP],
        '202_filters' => ['filters', 'id', self::SETUP],
        '202_dni_networks' => ['dni-networks', 'id', self::SETUP],
        '202_ad_network_feeds' => ['ad-feeds', 'id', self::SETUP],
        '202_ad_network_ads' => ['ad-feeds', 'feed_id', self::SETUP],
        '202_ad_network_bodies' => ['ad-feeds', 'feed_id', self::SETUP],
        '202_ad_network_titles' => ['ad-feeds', 'feed_id', self::SETUP],
        '202_ad_feed_contentad_tokens' => ['ad-feeds', 'feed_id', self::SETUP],
        '202_ad_feed_custom_tokens' => ['ad-feeds', 'feed_id', self::SETUP],
        '202_ad_feed_facebook_tokens' => ['ad-feeds', 'feed_id', self::SETUP],
        '202_ad_feed_outbrain_tokens' => ['ad-feeds', 'feed_id', self::SETUP],
        '202_ad_feed_revcontent_tokens' => ['ad-feeds', 'feed_id', self::SETUP],
        '202_ad_feed_taboola_tokens' => ['ad-feeds', 'feed_id', self::SETUP],

        '202_users' => ['users', 'user_id', self::SETUP],
        '202_users_pref' => ['user-preferences', 'user_id', self::SETUP],
        '202_user_role' => ['user-roles', 'user_id', self::SETUP],
        '202_roles' => ['roles', 'role_id', self::SETUP],
        '202_role_permission' => ['roles', 'role_id', self::SETUP],
        '202_publisher_grants' => ['publisher-grants', 'publisher_user_id', self::SETUP],
        '202_api_keys' => ['api-keys', null, self::SETUP],
        '202_edge_keys' => ['edge-keys', 'edge_key_id', self::SETUP],

        '202_extensions' => ['extensions', 'installation_id', self::SETUP],
        '202_extension_versions' => ['extensions', 'installation_id', self::SETUP],

        '202_postback_auth' => ['postback-auth', 'user_id', self::SETUP],
        '202_saved_postbacks' => ['saved-postbacks', 'postback_id', self::SETUP],
        '202_integration_secrets' => ['integration-secrets', null, self::SETUP],
        '202_deployment_secrets' => ['deployment-secrets', 'secret_name', self::SETUP],
        '202_egress_proxy' => ['egress-proxy', null, self::SETUP],
        '202_sign_in_page' => ['sign-in-page', null, self::SETUP],
        '202_host_survey' => ['host-survey', null, self::SETUP],
        '202_backup_settings' => ['backups', null, self::SETUP],
        '202_proposal_notices' => ['proposal-notices', 'user_id', self::SETUP],
        '202_weekly_briefs' => ['weekly-brief', 'user_id', self::SETUP],
        '202_identity_keys' => ['identity-keys', 'user_id', self::SETUP],
        '202_destinations' => ['destinations', 'destination_id', self::SETUP],
        '202_ad_connections' => ['ad-connections', 'connection_id', self::SETUP],
        '202_ad_spend_sync' => ['spend-sync', 'connection_id', self::SETUP],
        '202_offline_conversion_feeds' => ['offline-conversion-feeds', 'feed_id', self::SETUP],
        '202_offline_conversion_names' => ['offline-conversion-names', 'aff_campaign_id', self::SETUP],
        '202_agent_guard' => ['agent-guard', 'user_id', self::SETUP],
        '202_alert_settings' => ['alert-settings', 'user_id', self::SETUP],
        '202_click_filter_settings' => ['click-filter', 'user_id', self::SETUP],
        '202_click_filter_entries' => ['click-filter-entries', 'entry_id', self::SETUP],
        '202_benchmark_settings' => ['benchmark-settings', 'user_id', self::SETUP],
        '202_benchmark_tools' => ['benchmark-settings', 'user_id', self::SETUP],
        '202_benchmark_source_kinds' => ['benchmark-settings', 'user_id', self::SETUP],
        '202_review_plans' => ['review-plans', 'plan_id', self::SETUP],
        '202_attribution_models' => ['attribution-models', 'model_id', self::SETUP],
        '202_attribution_rollup_overrides' => ['attribution-overrides', 'campaign_id', self::SETUP],
        '202_attribution_exports' => ['attribution-exports', 'export_id', self::DATA],
        '202_app_registrations' => ['apps', 'registration_id', self::SETUP],
        '202_app_skan_encodings' => ['app-skan-encodings', 'encoding_id', self::SETUP],
        '202_app_integrity_credentials' => ['app-integrity-credentials', 'registration_id', self::SETUP],
        '202_ltv_integrations' => ['ltv-integrations', 'integration_id', self::SETUP],
        '202_ltv_webhooks' => ['ltv-webhooks', 'webhook_id', self::SETUP],
        '202_customer_fields' => ['ltv-customer-fields', 'field_id', self::SETUP],
        '202_offer_pools' => ['ltv-offer-pools', 'user_id', self::SETUP],
        '202_offer_tests' => ['ltv-offer-tests', 'user_id', self::SETUP],

        '202_conversion_logs' => ['conversions', 'conv_id', self::DATA],
        '202_conversion_uploads' => ['conversion-uploads', 'batch_id', self::DATA],
        '202_held_payment_notifications' => ['held-payment-notifications', 'held_id', self::DATA],
        '202_clicks' => ['clicks', 'click_id', self::DATA],
        '202_spend_ledger' => ['spend-ledger', null, self::DATA],
        '202_goal_events' => ['events', 'event_row_id', self::DATA],
        '202_app_postbacks' => ['app-postbacks', 'postback_id', self::DATA],
        '202_app_installs' => ['app-installs', 'install_row_id', self::DATA],
        '202_personalization_tokens' => ['personalization-tokens', 'p13n_id', self::DATA],
        '202_customers' => ['ltv-customers', 'customer_id', self::DATA],
        '202_customer_aliases' => ['ltv-customers', 'customer_id', self::DATA],
        '202_customer_field_values' => ['ltv-customers', 'customer_id', self::DATA],
        '202_companies' => ['ltv-companies', 'company_id', self::DATA],
        '202_revenue_events' => ['ltv-revenue', 'event_id', self::DATA],
        '202_revenue_line_items' => ['ltv-revenue', 'event_id', self::DATA],
        '202_products' => ['ltv-products', 'product_id', self::DATA],
        '202_subscriptions' => ['ltv-subscriptions', 'subscription_id', self::DATA],
        '202_engagement_events' => ['ltv-engagement', 'engagement_id', self::DATA],
        '202_privacy_requests' => ['data-subject-requests', 'request_id', self::DATA],
        '202_agent_journal' => ['agent-journal', 'entry_id', self::DATA],
        '202_referral_settings' => ['referral-settings', 'user_id', self::SETUP],
        '202_referral_install' => ['referral-install', null, self::SETUP],
        '202_referral_keys' => ['referral-keys', 'key_no', self::DATA],
        '202_referral_claims' => ['referral-claims', 'claim_id', self::DATA],
        '202_referral_documents' => ['referral-documents', 'document_id', self::DATA],
        '202_referral_registry' => ['referral-registry', 'referrer_id', self::DATA],
        '202_ledger_state' => ['event-ledger', null, self::DATA],
        // An admin's mode, and an update the cron installs; its daily checks are machine columns.
        '202_skill_updates' => ['skill-updates', 'skill_id', self::SETUP],
    ];

    /** Tables whose AUTO_INCREMENT is not the id ENTITIES names, which is their parent's. */
    public const NAMED_BY_PARENT = [
        '202_rotator_rules_criteria', '202_rotator_rules_redirects', '202_bot202_facebook_pixel_assistant',
        '202_customer_aliases', '202_customer_field_values', '202_revenue_line_items',
        '202_ad_network_ads', '202_ad_network_bodies', '202_ad_network_titles',
        '202_ad_feed_contentad_tokens', '202_ad_feed_custom_tokens', '202_ad_feed_facebook_tokens',
        '202_ad_feed_outbrain_tokens', '202_ad_feed_revcontent_tokens', '202_ad_feed_taboola_tokens',
    ];

    private const RECORDS_OF_IT = 'a log of its own';
    private const DERIVED = 'worked out from rows that are logged or recorded elsewhere';
    private const VISIT = 'part of a visit, written with its click';
    private const QUEUE = 'work waiting or its result, written by the workers';
    private const LOOKUP = 'a list of values seen, added to as they appear';
    private const SIGN_IN = 'sign-in state; sign-ins are in 202_users_log';
    private const UNUSED = 'nothing writes it';

    /** Table => why a write to it is not in the log: nobody signed in writes it, or it is itself the record. */
    public const NOT_AUDITED = [
        '202_audit_log' => 'the log itself',
        '202_audit_chain' => 'the log itself',
        '202_audit_state' => 'the log itself; a change to its setting is recorded by AuditRetention',
        '202_version' => 'the schema version, written by the upgrade',
        '202_schema_repairs' => 'which repairs the upgrade has made, written by it',
        '202_sessions' => self::SIGN_IN,
        '202_auth_keys' => self::SIGN_IN,
        '202_users_log' => self::RECORDS_OF_IT,
        '202_change_log' => self::RECORDS_OF_IT,
        '202_deleted_log' => self::RECORDS_OF_IT,
        '202_sync_audit' => self::RECORDS_OF_IT,
        '202_attribution_audit' => self::RECORDS_OF_IT,
        '202_integration_secret_events' => self::RECORDS_OF_IT,
        '202_agent_guard_log' => self::RECORDS_OF_IT,
        '202_agent_guard_pauses' => self::QUEUE,
        '202_alert_log' => self::RECORDS_OF_IT,
        '202_currency_changes' => self::RECORDS_OF_IT,
        '202_inbound_log' => self::RECORDS_OF_IT,
        '202_inbound_log_prune' => self::RECORDS_OF_IT,
        '202_edge_deliveries' => self::RECORDS_OF_IT,
        '202_edge_refusals' => self::RECORDS_OF_IT,
        '202_edge_config' => self::DERIVED,
        '202_edge_config_changes' => self::QUEUE,
        '202_postback_queue' => self::RECORDS_OF_IT,
        '202_refused_sales' => self::RECORDS_OF_IT,
        '202_conversion_contact_hashes' => self::RECORDS_OF_IT,
        '202_payment_references' => self::RECORDS_OF_IT,
        '202_revenue_reference_repairs' => self::RECORDS_OF_IT,
        '202_setup_checks' => self::RECORDS_OF_IT,
        '202_backup_runs' => self::RECORDS_OF_IT,
        '202_api_key_activity' => self::RECORDS_OF_IT,
        '202_api_key_revocations' => self::RECORDS_OF_IT,
        '202_click_agents' => self::VISIT,
        '202_extension_events' => self::RECORDS_OF_IT,
        '202_mysql_errors' => self::RECORDS_OF_IT,
        '202_learned_setting_history' => self::RECORDS_OF_IT,
        '202_app_skan_encoding_history' => self::RECORDS_OF_IT,
        '202_review_plan_runs' => self::RECORDS_OF_IT,
        '202_consent_records' => self::RECORDS_OF_IT,
        '202_consent_notices' => self::RECORDS_OF_IT,

        '202_ledger_records' => self::RECORDS_OF_IT,
        '202_ledger_entries' => self::RECORDS_OF_IT,
        '202_ledger_checkpoints' => self::RECORDS_OF_IT,

        '202_cronjobs' => self::QUEUE,
        '202_ip_retention' => self::QUEUE,
        '202_cronjob_logs' => self::QUEUE,
        '202_delayed_sqls' => self::QUEUE,
        '202_sync_jobs' => self::QUEUE,
        '202_sync_job_events' => self::QUEUE,
        '202_sync_job_items' => self::QUEUE,
        '202_messaging_sync' => self::QUEUE,
        '202_messaging_events' => self::QUEUE,
        '202_messaging_attributes' => self::QUEUE,
        '202_alert_state' => self::QUEUE,
        '202_link_checks' => self::QUEUE,
        '202_link_rule_switches' => self::QUEUE,
        '202_ipqs_progress' => self::QUEUE,
        '202_ipqs_scores' => self::QUEUE,
        '202_reclick_backfill' => self::QUEUE,
        '202_repeat_visit_backfill' => self::QUEUE,
        '202_attribution_backfill' => self::QUEUE,
        '202_attribution_pending' => self::QUEUE,
        '202_attribution_rollup_state' => self::QUEUE,
        '202_attribution_rollup_dirty' => self::QUEUE,
        '202_attribution_rollup_dirty_clicks' => self::QUEUE,
        '202_dataengine_job' => self::QUEUE,
        '202_dirty_hours' => self::QUEUE,
        '202_notification_pending' => self::QUEUE,
        '202_notification_ack_counters' => self::QUEUE,
        '202_slack_notices' => self::QUEUE,
        '202_destination_deliveries' => self::QUEUE,
        '202_destination_verdicts' => self::QUEUE,
        '202_google_ads_geo_receipts' => self::QUEUE,
        '202_ltv_webhook_deliveries' => self::QUEUE,
        '202_outbox' => self::QUEUE,
        '202_delivery_receivers' => self::QUEUE,
        '202_shopify_pending_refunds' => self::QUEUE,
        '202_shopify_refund_transactions' => self::QUEUE,
        '202_benchmark_sends' => self::QUEUE,
        '202_benchmark_reads' => self::QUEUE,
        '202_geoip_refresh' => self::QUEUE,
        '202_licence_answers' => self::QUEUE,
        '202_licence_entitlement' => self::QUEUE,
        '202_licence_revocations' => self::QUEUE,
        '202_review_plan_checks' => self::QUEUE,
        '202_landing_page_checks' => self::QUEUE,
        '202_landing_page_last_seen' => self::DERIVED,
        '202_bot202_facebook_pixel_values' => self::DERIVED,
        '202_legacy_google_feed_fetches' => self::QUEUE,
        '202_assistant_ranges' => self::QUEUE,
        '202_home_offers' => self::QUEUE,
        '202_exchange_rates' => self::QUEUE,

        '202_attribution_journeys' => self::DERIVED,
        '202_attribution_journey_meta' => self::DERIVED,
        '202_attribution_credits' => self::DERIVED,
        '202_attribution_rollup' => self::DERIVED,
        '202_repeat_visit_outcomes' => self::DERIVED,
        '202_repeat_visit_superseded' => self::DERIVED,
        '202_dataengine' => self::DERIVED,
        '202_sort_breakdowns' => self::DERIVED,
        '202_charts' => 'which chart a page shows; no record changes',
        '202_offers' => 'which offers a person has seen',
        '202_home_offer_answers' => 'which of Home\'s offers a person has hidden',
        '202_rotations' => self::DERIVED,
        '202_learned_settings' => self::DERIVED,
        '202_fatigue_learning' => self::DERIVED,
        '202_payback_learning' => self::DERIVED,
        '202_goal_subjects' => self::DERIVED,
        '202_goal_progress' => self::DERIVED,
        '202_goal_outcomes' => self::DERIVED,
        '202_purlink_goal_subjects' => self::DERIVED,
        '202_provider_receipt_claims' => self::DERIVED,
        '202_provider_payment_aliases' => self::DERIVED,
        '202_revenue_receipts' => self::DERIVED,
        '202_offer_decisions' => self::DERIVED,
        '202_offer_exposures' => self::DERIVED,
        '202_offer_transitions' => self::DERIVED,
        '202_offer_recommendations' => self::DERIVED,
        '202_ad_platform_conversions' => self::DERIVED,

        '202_clicks_advance' => self::VISIT,
        '202_clicks_counter' => self::VISIT,
        '202_clicks_record' => self::VISIT,
        '202_clicks_site' => self::VISIT,
        '202_clicks_spy' => self::VISIT,
        '202_clicks_tracking' => self::VISIT,
        '202_clicks_variable' => self::VISIT,
        '202_clicks_rotator' => self::VISIT,
        '202_clicks_total' => self::VISIT,
        '202_click_latest_visits' => self::VISIT,
        '202_edge_clicks' => self::VISIT,
        '202_edge_state' => self::VISIT,
        '202_click_consent_refusals' => self::VISIT,
        '202_click_openai_refs' => self::VISIT,
        '202_click_request_flags' => self::VISIT,
        '202_clicks_filter_reason' => self::VISIT,
        '202_clicks_publisher' => self::VISIT,
        '202_clicks_ad_ids' => self::VISIT,
        '202_clicks_visitor' => self::VISIT,
        '202_purlink_exit_order' => self::VISIT,
        '202_purlink_pixel_fires' => self::VISIT,
        '202_cpa_trackers' => self::VISIT,
        '202_google' => self::VISIT,
        '202_bing' => self::VISIT,
        '202_facebook' => self::VISIT,
        '202_click_consent_states' => self::VISIT,
        '202_identity_visitors' => self::VISIT,
        '202_identity_signals' => self::VISIT,
        '202_identity_observations' => self::VISIT,
        '202_identity_merges' => self::VISIT,
        '202_last_ips' => self::VISIT,

        '202_tracking_c1' => self::LOOKUP,
        '202_tracking_c2' => self::LOOKUP,
        '202_tracking_c3' => self::LOOKUP,
        '202_tracking_c4' => self::LOOKUP,
        '202_keywords' => self::LOOKUP,
        '202_utm_campaign' => self::LOOKUP,
        '202_utm_content' => self::LOOKUP,
        '202_utm_medium' => self::LOOKUP,
        '202_utm_source' => self::LOOKUP,
        '202_utm_term' => self::LOOKUP,
        '202_custom_variables' => self::LOOKUP,
        '202_variable_sets' => self::LOOKUP,
        '202_variable_sets2' => self::LOOKUP,
        '202_ips' => self::LOOKUP,
        '202_ips_v6' => self::LOOKUP,
        '202_locations_city' => self::LOOKUP,
        '202_locations_country' => self::LOOKUP,
        '202_locations_region' => self::LOOKUP,
        '202_locations_isp' => self::LOOKUP,
        '202_browsers' => self::LOOKUP,
        '202_platforms' => self::LOOKUP,
        '202_device_types' => self::LOOKUP,
        '202_device_models' => self::LOOKUP,
        '202_pixel_types' => self::LOOKUP,
        '202_site_domains' => self::LOOKUP,
        '202_site_urls' => self::LOOKUP,
        '202_permissions' => self::LOOKUP,
        '202_referral_merchant_keys' => self::LOOKUP,
        '202_bot202_facebook_pixel_content_type' => self::LOOKUP,
        '202_bot202_facebook_pixel_click_events' => self::LOOKUP,

        '202_export_adgroups' => self::UNUSED,
        '202_export_campaigns' => self::UNUSED,
        '202_export_keywords' => self::UNUSED,
        '202_export_sessions' => self::UNUSED,
        '202_export_textads' => self::UNUSED,
        'user_data_feedback' => 'answers to the my.prosper202.com survey prompt',
    ];

    /** Rows that are a counter the app moves on by itself beside other writes: table => the id. */
    public const array COUNTERS = ['202_deployment_secrets' => 'api_state_epoch'];

    /**
     * Columns whose change alone is not a change anyone made: when a key was
     * last used, and the filters a report page keeps from its last view.
     */
    public const QUIET_COLUMNS = [
        '202_api_keys' => ['last_used_at', 'last_used_api', 'last_used_client'],
        '202_edge_keys' => ['last_used_at'],
        '202_users' => [
            'user_last_login_ip_id', 'user_hash', 'modal_status', 'vip_perks_status', 'user_session_generation',
        ],
        '202_users_pref' => [
            'user_pref_limit', 'user_pref_show', 'user_pref_time_from', 'user_pref_time_to',
            'user_pref_time_predefined', 'user_pref_adv', 'user_pref_ppc_network_id', 'user_pref_ppc_account_id',
            'user_pref_aff_network_id', 'user_pref_aff_campaign_id', 'user_pref_text_ad_id',
            'user_pref_method_of_promotion', 'user_pref_landing_page_id', 'user_pref_country_id',
            'user_pref_region_id', 'user_pref_device_id', 'user_pref_browser_id', 'user_pref_platform_id',
            'user_pref_isp_id', 'user_pref_subid', 'user_pref_publisher_id', 'user_pref_ip', 'user_pref_referer',
            'user_pref_keyword', 'user_pref_breakdown', 'user_pref_chart', 'user_cpc_or_cpv',
            'user_pref_group_1', 'user_pref_group_2', 'user_pref_group_3', 'user_pref_group_4', 'chart_time_range',
            'cache_time', 'consent_acked_version', 'eu_consent_prompt_seen', 'analytics_geo_is_eu',
        ],
        '202_landing_pages' => ['landing_page_time'],
        '202_rotator_rules' => ['split_set_at'],
        '202_backup_settings' => ['run_requested_at', 'updated_at', 'updated_by'],
        '202_host_survey' => ['tries', 'tried_at', 'sent_at'],
        '202_agent_guard' => ['pauses_due'],
        '202_proposal_notices' => ['waiting', 'waiting_since', 'first_change_id', 'first_expires_at', 'sent_at', 'retry_at'],
        '202_weekly_briefs' => ['next_at', 'tries', 'sent_at', 'problem', 'proposed_id', 'proposed_until'],
        '202_extensions' => ['checked_for', 'health_status', 'health_message', 'health_checked_at', 'webhook_id'],
    ];

    /** The same, for the workers: signed in, a write to one of these is somebody asking for it. */
    public const MACHINE_COLUMNS = [
        '202_attribution_models' => [
            'status', 'status_reason', 'recompute_requested_at', 'recompute_cursor', 'recompute_failures',
            'recompute_error', 'recompute_retry_at', 'updated_at',
        ],
        '202_ad_connections' => ['status', 'last_error', 'checked_at', 'updated_at'],
        '202_ad_spend_sync' => [
            'enabled', 'last_run_at', 'last_complete', 'last_rows', 'last_error', 'last_note', 'left_out', 'left_out_hours',
            'pending_from', 'read_to', 'conversions_from', 'rate_limited', 'key_refusals', 'retry_after', 'backfilled_at',
            'last_success_at', 'updated_at',
        ],
        '202_offline_conversion_feeds' => ['last_fetched_at', 'last_fetch_rows'],
        '202_postback_auth' => ['switch_checked_at', 'switch_evidence_from', 'updated_at'],
        '202_saved_postbacks' => ['switch_checked_at', 'updated_at'],
        '202_skill_updates' => ['checked_at', 'last_problem'],
    ];

    /** What a caller names itself (AuditRecord::of()): writes to files, and acts that are not one table's. */
    public const array NAMED_BY_CALLERS = ['audit-log', 'schema', 'staged-changes', 'sync-jobs'];

    /** @return list<string> every entity a line may be about */
    public static function entities(): array
    {
        $names = array_values(array_unique([...array_column(self::ENTITIES, 0), ...self::NAMED_BY_CALLERS]));
        sort($names);

        return $names;
    }

    /** @param list<array-key> $tables */
    public static function watches(array $tables): bool
    {
        return array_diff(array_map(strval(...), $tables), array_keys(self::NOT_AUDITED)) !== [];
    }

    /**
     * What to log for a write to $table, or null when it is not logged.
     *
     * @param list<string> $columns the columns written, lower-cased
     * @return array{entity: string, id: string|null}|null
     */
    public static function entityOf(string $table, array $columns, string $action, string $actorKind): ?array
    {
        if (isset(self::NOT_AUDITED[$table])) {
            return null;
        }
        [$entity, $id, $kind] = self::ENTITIES[$table]
            ?? [str_replace('_', '-', (string) preg_replace('/\A202_/', '', $table)), null, self::SETUP];
        $signedIn = in_array($actorKind, AuditContext::SIGNED_IN, true);
        if ($kind === self::DATA && !$signedIn) {
            return null;
        }
        if (
            $action === AuditRecord::UPDATE && $columns !== []
            && array_diff($columns, self::QUIET_COLUMNS[$table] ?? [], $signedIn ? [] : self::MACHINE_COLUMNS[$table] ?? []) === []
        ) {
            return null;
        }

        return ['entity' => $entity, 'id' => $id];
    }
}
