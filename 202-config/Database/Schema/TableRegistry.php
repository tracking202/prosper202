<?php
declare(strict_types=1);

namespace Prosper202\Database\Schema;

/**
 * Registry of all table names in the Prosper202 database.
 * Use these constants instead of magic strings to prevent typos and enable IDE auto-completion.
 */
final class TableRegistry
{
    // Core tables
    public const string VERSION = '202_version';
    public const string SCHEMA_REPAIRS = '202_schema_repairs';
    public const string SESSIONS = '202_sessions';
    public const string CRONJOBS = '202_cronjobs';
    public const string CRONJOB_LOGS = '202_cronjob_logs';
    public const string MYSQL_ERRORS = '202_mysql_errors';
    public const string DELAYED_SQLS = '202_delayed_sqls';
    public const string OFFERS = '202_offers';
    public const string FILTERS = '202_filters';
    public const string SYNC_JOBS = '202_sync_jobs';
    public const string SYNC_JOB_EVENTS = '202_sync_job_events';
    public const string SYNC_JOB_ITEMS = '202_sync_job_items';
    public const string CHANGE_LOG = '202_change_log';
    public const string DELETED_LOG = '202_deleted_log';
    public const string SYNC_AUDIT = '202_sync_audit';

    // The append-only audit log (Prosper202\Audit)
    public const string AUDIT_LOG = '202_audit_log';
    public const string AUDIT_CHAIN = '202_audit_chain';
    public const string AUDIT_STATE = '202_audit_state';

    // Product analytics for the portal (202-config/Messaging/MessagingService.class.php)
    public const string MESSAGING_SYNC = '202_messaging_sync';
    public const string MESSAGING_EVENTS = '202_messaging_events';
    public const string MESSAGING_ATTRIBUTES = '202_messaging_attributes';

    // User tables
    public const string USERS = '202_users';
    public const string USERS_PREF = '202_users_pref';
    public const string USERS_LOG = '202_users_log';
    public const string USER_ROLE = '202_user_role';
    public const string PUBLISHER_GRANTS = '202_publisher_grants';
    public const string ROLES = '202_roles';
    public const string PERMISSIONS = '202_permissions';
    public const string ROLE_PERMISSION = '202_role_permission';
    public const string API_KEYS = '202_api_keys';
    public const string AUTH_KEYS = '202_auth_keys';
    public const string CLICK_FILTER_SETTINGS = '202_click_filter_settings';
    public const string CLICK_FILTER_ENTRIES = '202_click_filter_entries';
    public const string IPQS_SCORES = '202_ipqs_scores';
    public const string IPQS_PROGRESS = '202_ipqs_progress';
    public const string API_KEY_ACTIVITY = '202_api_key_activity';
    public const string API_KEY_REVOCATIONS = '202_api_key_revocations';
    public const string ALERT_SETTINGS = '202_alert_settings';
    public const string PROPOSAL_NOTICES = '202_proposal_notices';
    public const string WEEKLY_BRIEFS = '202_weekly_briefs';
    public const string ALERT_STATE = '202_alert_state';
    public const string ALERT_LOG = '202_alert_log';
    // The hourly check of the links visitors are sent to (Prosper202\Links\LinkWatch)
    public const string LINK_CHECKS = '202_link_checks';
    public const string LINK_RULE_SWITCHES = '202_link_rule_switches';
    public const string CURRENCY_CHANGES = '202_currency_changes';
    public const string USER_DATA_FEEDBACK = 'user_data_feedback';

    // Click tables
    public const string CLICKS = '202_clicks';
    public const string CLICKS_ADVANCE = '202_clicks_advance';
    public const string CLICKS_COUNTER = '202_clicks_counter';
    public const string CLICKS_RECORD = '202_clicks_record';
    public const string CLICKS_SITE = '202_clicks_site';
    public const string CLICKS_SPY = '202_clicks_spy';
    public const string CLICKS_TRACKING = '202_clicks_tracking';
    public const string CLICKS_VARIABLE = '202_clicks_variable';
    public const string CLICKS_ROTATOR = '202_clicks_rotator';
    public const string CLICKS_TOTAL = '202_clicks_total';
    public const string CLICK_LATEST_VISITS = '202_click_latest_visits';
    public const string CLICK_CONSENT_REFUSALS = '202_click_consent_refusals';
    public const string CLICK_CONSENT_STATES = '202_click_consent_states';
    public const string IP_RETENTION = '202_ip_retention';
    public const string PRIVACY_REQUESTS = '202_privacy_requests';
    public const string CLICK_OPENAI_REFS = '202_click_openai_refs';
    public const string CLICK_REQUEST_FLAGS = '202_click_request_flags';
    public const string CLICK_AGENTS = '202_click_agents';
    public const string CONSENT_RECORDS = '202_consent_records';
    public const string CONSENT_NOTICES = '202_consent_notices';
    public const string PURLINK_EXIT_ORDER = '202_purlink_exit_order';
    public const string PURLINK_PIXEL_FIRES = '202_purlink_pixel_fires';
    public const string RECLICK_BACKFILL = '202_reclick_backfill';
    public const string CLICKS_FILTER_REASON = '202_clicks_filter_reason';
    public const string REPEAT_VISIT_OUTCOMES = '202_repeat_visit_outcomes';
    public const string REPEAT_VISIT_SUPERSEDED = '202_repeat_visit_superseded';
    public const string REPEAT_VISIT_BACKFILL = '202_repeat_visit_backfill';
    public const string CLICKS_PUBLISHER = '202_clicks_publisher';
    public const string CLICKS_AD_IDS = '202_clicks_ad_ids';

    // Tracking tables
    public const string TRACKING_C1 = '202_tracking_c1';
    public const string TRACKING_C2 = '202_tracking_c2';
    public const string TRACKING_C3 = '202_tracking_c3';
    public const string TRACKING_C4 = '202_tracking_c4';
    public const string TRACKERS = '202_trackers';
    public const string CPA_TRACKERS = '202_cpa_trackers';
    public const string KEYWORDS = '202_keywords';
    public const string GOOGLE = '202_google';
    public const string BING = '202_bing';
    public const string FACEBOOK = '202_facebook';
    public const string UTM_CAMPAIGN = '202_utm_campaign';
    public const string UTM_CONTENT = '202_utm_content';
    public const string UTM_MEDIUM = '202_utm_medium';
    public const string UTM_SOURCE = '202_utm_source';
    public const string UTM_TERM = '202_utm_term';
    public const string CUSTOM_VARIABLES = '202_custom_variables';
    public const string PPC_NETWORK_VARIABLES = '202_ppc_network_variables';
    public const string VARIABLE_SETS = '202_variable_sets';
    public const string VARIABLE_SETS2 = '202_variable_sets2';

    // Campaign tables
    public const string AFF_CAMPAIGNS = '202_aff_campaigns';
    public const string AFF_NETWORKS = '202_aff_networks';
    public const string PPC_ACCOUNTS = '202_ppc_accounts';
    public const string PPC_NETWORKS = '202_ppc_networks';
    public const string PPC_ACCOUNT_PIXELS = '202_ppc_account_pixels';
    public const string LANDING_PAGES = '202_landing_pages';
    public const string LANDING_PAGE_CHECKS = '202_landing_page_checks';
    public const string LANDING_PAGE_LAST_SEEN = '202_landing_page_last_seen';
    public const string LANDING_PAGE_SPLIT_TESTS = '202_landing_page_split_tests';
    public const string LANDING_PAGE_AI_STEPS = '202_landing_page_ai_steps';
    public const string TEXT_ADS = '202_text_ads';
    public const string CAMPAIGN_ECONOMICS = '202_campaign_economics';

    // Attribution tables
    public const string ATTRIBUTION_MODELS = '202_attribution_models';
    public const string ATTRIBUTION_JOURNEYS = '202_attribution_journeys';
    public const string ATTRIBUTION_JOURNEY_META = '202_attribution_journey_meta';
    public const string ATTRIBUTION_CREDITS = '202_attribution_credits';
    public const string ATTRIBUTION_AUDIT = '202_attribution_audit';
    public const string ATTRIBUTION_EXPORTS = '202_attribution_exports';
    public const string ATTRIBUTION_ROLLUP = '202_attribution_rollup';
    public const string ATTRIBUTION_ROLLUP_STATE = '202_attribution_rollup_state';
    public const string ATTRIBUTION_ROLLUP_OVERRIDES = '202_attribution_rollup_overrides';
    public const string ATTRIBUTION_ROLLUP_DIRTY = '202_attribution_rollup_dirty';
    public const string ATTRIBUTION_ROLLUP_DIRTY_CLICKS = '202_attribution_rollup_dirty_clicks';
    public const string CONVERSION_LOGS = '202_conversion_logs';
    public const string PROVIDER_RECEIPT_CLAIMS = '202_provider_receipt_claims';
    public const string PROVIDER_PAYMENT_ALIASES = '202_provider_payment_aliases';

    // Conversion ledger (ConversionTables)
    public const string ATTRIBUTION_PENDING = '202_attribution_pending';
    public const string ATTRIBUTION_BACKFILL = '202_attribution_backfill';
    public const string CONVERSION_UPLOADS = '202_conversion_uploads';
    public const string NOTIFICATION_PENDING = '202_notification_pending';
    public const string NOTIFICATION_ACK_COUNTERS = '202_notification_ack_counters';
    public const string NOTIFICATION_CORRECTION_URLS = '202_notification_correction_urls';
    public const string OUTBOX = '202_outbox';
    public const string DELIVERY_RECEIVERS = '202_delivery_receivers';
    public const string SLACK_NOTICES = '202_slack_notices';
    public const string OFFLINE_CONVERSION_FEEDS = '202_offline_conversion_feeds';
    public const string OFFLINE_CONVERSION_NAMES = '202_offline_conversion_names';
    public const string LEGACY_GOOGLE_FEED_FETCHES = '202_legacy_google_feed_fetches';
    public const string POSTBACK_AUTH = '202_postback_auth';
    public const string SAVED_POSTBACKS = '202_saved_postbacks';
    public const string REFUSED_SALES = '202_refused_sales';
    // Hashed emails and phone numbers sent with a sale (Prosper202\Conversion\ContactHashes)
    public const string CONVERSION_CONTACT_HASHES = '202_conversion_contact_hashes';
    public const string DESTINATIONS = '202_destinations';
    public const string GOOGLE_ADS_GEO_RECEIPTS = '202_google_ads_geo_receipts';
    public const string DESTINATION_DELIVERIES = '202_destination_deliveries';
    public const string DESTINATION_VERDICTS = '202_destination_verdicts';
    public const string AD_CONNECTIONS = '202_ad_connections';
    public const string INBOUND_LOG = '202_inbound_log';
    public const string INBOUND_LOG_PRUNE = '202_inbound_log_prune';
    // Server postbacks answered before they were recorded (Prosper202\Conversion\PostbackQueue)
    public const string POSTBACK_QUEUE = '202_postback_queue';
    public const string HELD_PAYMENT_NOTIFICATIONS = '202_held_payment_notifications';
    // What a payment platform's own ids stand for (Prosper202\PaymentNotification\PaymentReferences)
    public const string PAYMENT_REFERENCES = '202_payment_references';
    public const string SHOPIFY_PENDING_REFUNDS = '202_shopify_pending_refunds';
    public const string SHOPIFY_REFUND_TRANSACTIONS = '202_shopify_refund_transactions';
    public const string EXCHANGE_RATES = '202_exchange_rates';

    // Deployment-wide secrets (SecretTables): owned by the installation, not
    // by any user
    public const string DEPLOYMENT_SECRETS = '202_deployment_secrets';
    public const string GEOIP_REFRESH = '202_geoip_refresh';
    public const string LICENCE_ANSWERS = '202_licence_answers';
    public const string HOST_SURVEY = '202_host_survey';
    public const string LICENCE_ENTITLEMENT = '202_licence_entitlement';
    public const string LICENCE_REVOCATIONS = '202_licence_revocations';
    public const string EGRESS_PROXY = '202_egress_proxy';
    public const string SIGN_IN_PAGE = '202_sign_in_page';
    public const string BACKUP_SETTINGS = '202_backup_settings';
    public const string BACKUP_RUNS = '202_backup_runs';
    // Each account's integration secrets, sealed (Prosper202\Security\IntegrationSecretStore), and their changes
    public const string INTEGRATION_SECRETS = '202_integration_secrets';
    public const string INTEGRATION_SECRET_EVENTS = '202_integration_secret_events';

    // Extensions (ExtensionTables)
    public const string EXTENSIONS = '202_extensions';
    public const string EXTENSION_VERSIONS = '202_extension_versions';
    public const string EXTENSION_EVENTS = '202_extension_events';

    // Identity graph (IdentityTables)
    public const string IDENTITY_KEYS = '202_identity_keys';
    public const string IDENTITY_VISITORS = '202_identity_visitors';
    public const string IDENTITY_SIGNALS = '202_identity_signals';
    public const string IDENTITY_OBSERVATIONS = '202_identity_observations';
    public const string IDENTITY_MERGES = '202_identity_merges';
    public const string CLICKS_VISITOR = '202_clicks_visitor';

    // LTV tables (customer identity, revenue ledger, subscriptions)
    public const string CUSTOMERS = '202_customers';
    public const string CUSTOMER_ALIASES = '202_customer_aliases';
    public const string CUSTOMER_FIELDS = '202_customer_fields';
    public const string CUSTOMER_FIELD_VALUES = '202_customer_field_values';
    public const string REVENUE_RECEIPTS = '202_revenue_receipts';
    public const string REVENUE_REFERENCE_REPAIRS = '202_revenue_reference_repairs';
    public const string REVENUE_EVENTS = '202_revenue_events';
    public const string REVENUE_LINE_ITEMS = '202_revenue_line_items';
    public const string PRODUCTS = '202_products';
    public const string SUBSCRIPTIONS = '202_subscriptions';
    public const string LTV_INTEGRATIONS = '202_ltv_integrations';
    public const string LTV_WEBHOOKS = '202_ltv_webhooks';
    public const string LTV_WEBHOOK_DELIVERIES = '202_ltv_webhook_deliveries';
    public const string PERSONALIZATION_TOKENS = '202_personalization_tokens';
    public const string OFFER_TESTS = '202_offer_tests';
    public const string OFFER_DECISIONS = '202_offer_decisions';
    public const string OFFER_POOLS = '202_offer_pools';
    public const string OFFER_EXPOSURES = '202_offer_exposures';
    public const string OFFER_TRANSITIONS = '202_offer_transitions';
    public const string OFFER_RECOMMENDATIONS = '202_offer_recommendations';
    public const string ENGAGEMENT_EVENTS = '202_engagement_events';
    public const string COMPANIES = '202_companies';
    public const string PAYBACK_LEARNING = '202_payback_learning';

    // Rotator tables
    public const string ROTATORS = '202_rotators';
    public const string ROTATOR_RULES = '202_rotator_rules';
    public const string ROTATOR_RULES_CRITERIA = '202_rotator_rules_criteria';
    public const string ROTATOR_RULES_REDIRECTS = '202_rotator_rules_redirects';
    public const string ROTATIONS = '202_rotations';

    // Ad network tables
    public const string AD_NETWORK_FEEDS = '202_ad_network_feeds';
    public const string AD_NETWORK_ADS = '202_ad_network_ads';
    public const string AD_NETWORK_TITLES = '202_ad_network_titles';
    public const string AD_NETWORK_BODIES = '202_ad_network_bodies';
    public const string AD_FEED_CONTENTAD_TOKENS = '202_ad_feed_contentad_tokens';
    public const string AD_FEED_OUTBRAIN_TOKENS = '202_ad_feed_outbrain_tokens';
    public const string AD_FEED_TABOOLA_TOKENS = '202_ad_feed_taboola_tokens';
    public const string AD_FEED_CUSTOM_TOKENS = '202_ad_feed_custom_tokens';
    public const string AD_FEED_REVCONTENT_TOKENS = '202_ad_feed_revcontent_tokens';
    public const string AD_FEED_FACEBOOK_TOKENS = '202_ad_feed_facebook_tokens';

    // Export tables
    public const string EXPORT_ADGROUPS = '202_export_adgroups';
    public const string EXPORT_CAMPAIGNS = '202_export_campaigns';
    public const string EXPORT_KEYWORDS = '202_export_keywords';
    public const string EXPORT_SESSIONS = '202_export_sessions';
    public const string EXPORT_TEXTADS = '202_export_textads';

    // Location tables
    public const string IPS = '202_ips';
    public const string IPS_V6 = '202_ips_v6';
    public const string LAST_IPS = '202_last_ips';
    public const string LOCATIONS_CITY = '202_locations_city';
    public const string LOCATIONS_COUNTRY = '202_locations_country';
    public const string LOCATIONS_REGION = '202_locations_region';
    public const string LOCATIONS_ISP = '202_locations_isp';

    // Device/browser tables
    public const string BROWSERS = '202_browsers';
    public const string PLATFORMS = '202_platforms';
    public const string DEVICE_TYPES = '202_device_types';
    public const string DEVICE_MODELS = '202_device_models';
    public const string PIXEL_TYPES = '202_pixel_types';

    // Site tables
    public const string SITE_DOMAINS = '202_site_domains';
    public const string SITE_URLS = '202_site_urls';

    // Forecast tables
    public const string FORECAST_EVENTS = '202_forecast_events';

    // Tracking checks (Prosper202\Setup\TrackingCheck): what each account's own test click and postback found
    public const string SETUP_CHECKS = '202_setup_checks';

    // Review plans: saved checks of chosen reports, run on a schedule
    public const string REVIEW_PLANS = '202_review_plans';
    public const string REVIEW_PLAN_CHECKS = '202_review_plan_checks';
    public const string REVIEW_PLAN_RUNS = '202_review_plan_runs';

    // What each account's own fatigue history taught its fatigue report (Prosper202\Report\Fatigue\Learning)
    public const string FATIGUE_LEARNING = '202_fatigue_learning';
    // Values learned from each account's own data in place of expert
    // defaults (Prosper202\Learning), and each change of them
    public const string LEARNED_SETTINGS = '202_learned_settings';
    public const string LEARNED_SETTING_HISTORY = '202_learned_setting_history';
    // Signed updates of the media buyer skills that ship with the app
    // (Prosper202\Skills\SkillUpdateStore), one row per skill
    public const string SKILL_UPDATES = '202_skill_updates';

    // App measurement (AppTables): the registry both platforms share, and
    // the Apple signal source's postbacks and SKAN encodings
    public const string APP_REGISTRATIONS = '202_app_registrations';
    public const string APP_POSTBACKS = '202_app_postbacks';
    public const string APP_SKAN_ENCODINGS = '202_app_skan_encodings';
    public const string APP_SKAN_ENCODING_HISTORY = '202_app_skan_encoding_history';
    // and the Android signal source's installs
    public const string APP_INSTALLS = '202_app_installs';
    // and the Play Integrity service-account credentials (PR 6)
    public const string APP_INTEGRITY_CREDENTIALS = '202_app_integrity_credentials';

    // Goals engine (GoalTables): definitions and their versions, campaign
    // payouts, and per-subject events, progress and outcomes
    public const string GOALS = '202_goals';
    public const string GOAL_VERSIONS = '202_goal_versions';
    public const string CAMPAIGN_GOALS = '202_campaign_goals';
    public const string GOAL_SUBJECTS = '202_goal_subjects';
    public const string PURLINK_GOAL_SUBJECTS = '202_purlink_goal_subjects';
    public const string GOAL_EVENTS = '202_goal_events';
    public const string GOAL_PROGRESS = '202_goal_progress';
    public const string GOAL_OUTCOMES = '202_goal_outcomes';

    // Data engine tables
    public const string DATAENGINE = '202_dataengine';
    public const string DATAENGINE_JOB = '202_dataengine_job';
    public const string DIRTY_HOURS = '202_dirty_hours';
    public const string SORT_BREAKDOWNS = '202_sort_breakdowns';
    public const string CHARTS = '202_charts';

    // Spend ledger: what each ad platform billed, per ad per hour
    public const string SPEND_LEDGER = '202_spend_ledger';
    public const string AD_SPEND_SYNC = '202_ad_spend_sync';
    public const string AD_PLATFORM_CONVERSIONS = '202_ad_platform_conversions';

    // DNI tables
    public const string DNI_NETWORKS = '202_dni_networks';

    // The address lists AI assistants' operators publish (Prosper202\Click\AssistantRangeStore)
    public const string ASSISTANT_RANGES = '202_assistant_ranges';
    // Home's Special offers as last fetched, and the ones a user hid (Prosper202\Home\OfferStore)
    public const string HOME_OFFERS = '202_home_offers';
    public const string HOME_OFFER_ANSWERS = '202_home_offer_answers';

    // Bot202 Facebook Pixel tables
    public const string BOT202_FACEBOOK_PIXEL_ASSISTANT = '202_bot202_facebook_pixel_assistant';
    public const string BOT202_FACEBOOK_PIXEL_CONTENT_TYPE = '202_bot202_facebook_pixel_content_type';
    public const string BOT202_FACEBOOK_PIXEL_CLICK_EVENTS = '202_bot202_facebook_pixel_click_events';
    // What each traffic source's outbound click is worth, from the cron job (Prosper202\Click\FacebookPixelValues)
    public const string BOT202_FACEBOOK_PIXEL_VALUES = '202_bot202_facebook_pixel_values';

    // Shared benchmarks (BenchmarkTables): each account's switches, group and what it sent
    public const string BENCHMARK_SETTINGS = '202_benchmark_settings';
    public const string BENCHMARK_TOOLS = '202_benchmark_tools';
    public const string BENCHMARK_SENDS = '202_benchmark_sends';
    public const string BENCHMARK_READS = '202_benchmark_reads';
    public const string BENCHMARK_SOURCE_KINDS = '202_benchmark_source_kinds';

    // ChatGPT Ads pixel on a landing page
    public const string LANDING_PAGE_OPENAI_PIXEL = '202_landing_page_openai_pixel';

    // What an AI agent acting through the API may change or spend, and its decisions
    public const string AGENT_GUARD = '202_agent_guard';
    public const string AGENT_GUARD_LOG = '202_agent_guard_log';

    // Referral signing keys and the signed event ledger (ReferralTables)
    public const string REFERRAL_KEYS = '202_referral_keys';
    public const string LEDGER_STATE = '202_ledger_state';
    public const string LEDGER_RECORDS = '202_ledger_records';
    public const string LEDGER_ENTRIES = '202_ledger_entries';
    public const string LEDGER_CHECKPOINTS = '202_ledger_checkpoints';
    public const string REFERRAL_SETTINGS = '202_referral_settings';
    public const string REFERRAL_INSTALL = '202_referral_install';
    public const string REFERRAL_CLAIMS = '202_referral_claims';
    public const string REFERRAL_DOCUMENTS = '202_referral_documents';
    public const string REFERRAL_MERCHANT_KEYS = '202_referral_merchant_keys';
    public const string REFERRAL_REGISTRY = '202_referral_registry';

    // What an AI agent proposed, changed and tried on an account (Prosper202\Agent\Journal)
    public const string AGENT_JOURNAL = '202_agent_journal';
    public const string AGENT_GUARD_PAUSES = '202_agent_guard_pauses';

    // An edge in front of the install (Prosper202\Edge)
    public const string EDGE_KEYS = '202_edge_keys';
    public const string EDGE_CLICKS = '202_edge_clicks';
    public const string EDGE_STATE = '202_edge_state';
    public const string EDGE_REFUSALS = '202_edge_refusals';
    public const string EDGE_DELIVERIES = '202_edge_deliveries';
    public const string EDGE_CONFIG = '202_edge_config';
    public const string EDGE_CONFIG_CHANGES = '202_edge_config_changes';

    /**
     * Get all table names as an array.
     *
     * @return array<string>
     */
    public static function getAllTables(): array
    {
        $reflection = new \ReflectionClass(self::class);
        return array_values($reflection->getConstants());
    }

    /**
     * Check if a table name is valid.
     */
    public static function isValidTable(string $tableName): bool
    {
        return in_array($tableName, self::getAllTables(), true);
    }
}
