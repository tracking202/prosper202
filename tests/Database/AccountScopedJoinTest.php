<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Ltv\MysqlOfferPoolRepository;
use Prosper202\Ltv\MysqlRecommendationRepository;
use Prosper202\Ltv\OfferSaleSql;
use Tests\Support\FakeMysqliConnection;
use Tests\Support\SqlJoinScan;

/**
 * A row names another account's record only if its own account owns it.
 *
 * Every Setup record — campaign, category, traffic source and its account,
 * landing page, text ad, redirector, tracker — and every other table with a
 * user_id column belongs to one account. Clicks, conversions and the rest
 * name them by id, and before 229df10 nothing stopped a write naming
 * another account's id; those rows remain in installs. A read that joins
 * the named table on its id alone then serves another account's name (a
 * campaign, a landing page URL, an offer URL) inside this account's data,
 * and a write that does worse — values a conversion at another account's
 * payout. e2f274f fixed GET /clicks, 00e1fb6 the reports; this test is what
 * stops the next one.
 *
 * The invariant, per site: a JOIN onto an account-owned table ties that
 * table's user_id to the row it comes from — `ref.user_id = row.user_id`,
 * `= ?`, `= {$userId}`, `USING (… user_id …)`, or in the same query's WHERE
 * — so a row naming another account's record reads as naming nothing and is
 * still counted (ReportsController::dimensionJoin()'s semantics). The same
 * holds for a comma join, and for a subquery (IN, EXISTS, scalar, derived)
 * selecting from such a table: its WHERE must tie it.
 *
 * The account-owned tables are read from the schema (every table definition
 * with a user_id column), so a new table is covered when it is defined.
 *
 * What the scan reads (SqlJoinScan; testTheScannerReadsEverySpellingItClaims()
 * plants each): single- and double-quoted strings, heredocs and nowdocs,
 * concatenation with `.` (what is not a literal is a hole), interpolation,
 * sprintf() formats (a conversion reads as its argument), multi-line SQL,
 * upper or lower case, INNER / LEFT [OUTER] / RIGHT / CROSS / plain JOIN and
 * STRAIGHT_JOIN, `AS alias`, bare aliases, no alias, `backticks`, index
 * hints, parenthesized ON clauses, the tie on either side of `=`, SQL `--`,
 * `#` and `/* *\/` comments (a commented-out tie is no tie).
 *
 * What it refuses by name rather than reads (each fails unless listed below
 * with its reason): a table, alias or ON condition built at runtime (a hole
 * that is not a value — `= {$x}` and `IN ({$ids})` are values), an OR at the
 * top of the condition, a NATURAL join, a join with no ON, USING without
 * user_id, the word JOIN with nothing readable after it, a subquery whose
 * WHERE is built at runtime, and a tied ON clause whose string the next
 * string appends an OR to.
 *
 * What it does not see, and where that is covered instead: a table owned
 * through its parent (no user_id column: rotator rules, traffic-source
 * variables and pixels, goal versions, journeys, credits); a lookup by id
 * that is not a join (`SELECT … FROM 202_aff_campaigns WHERE
 * aff_campaign_id = ?` with an id read from another row — CLAUDE.md #27);
 * the SQL a runtime builder produces, which testRuntimeBuiltSqlIsTied()
 * runs; and a hole after a tied condition whose name says it is the next
 * clause (`$whereClause`, `{$joins}`), which is trusted to be one.
 */
final class AccountScopedJoinTest extends TestCase
{
    /** Never descended into: not the application's PHP. */
    private const PRUNED = ['vendor', 'node_modules', '.git', '.claude', 'tests', 'docs', 'documentation', 'go-cli', 'sdk', '202-css', '202-img', '202-js'];

    /** The schema's own definitions: DDL, no reads. */
    private const SKIPPED_FILES = ['202-config/Database/Tables/', '202-config/PHPStan/'];

    // Why a site in HARMLESS cannot cross accounts. Each names the writer
    // that makes it so; when that writer changes, so must the entry.

    private const LATEST_VISIT = 'one click\'s own rows by its id (`?` or its digits, checked), ordered to its'
        . ' latest visit: the derived table stands where the statement read `202_clicks` as its driving row, and'
        . ' the click\'s owner is what its callers check (p202ClickOwner() returns it, offrtr.php compares it with'
        . ' the redirector\'s)';
    private const OFFER_CLICK = 'tied in its WHERE (`2ac.user_id = 2c.user_id`, the offer\'s account), which the'
        . ' scan cannot read past the latest-visit ORDER BY appended to it';
    private const SAME_CLICK_CONVERSIONS = 'conversions of one click (`x.click_id = row.click_id`, or a reversal of the row): a conversion is recorded only on its own account\'s click (MysqlConversionRepository::recordLocked() locks `click_id = ? AND user_id = ?`), so every row of a click is that click\'s account\'s';
    private const GROUPED_REVERSALS = 'CountedAmount::reversalsJoin(): the reversals are grouped by (user_id, reverses_conv_id) and joined on both, `r.reverses_conv_id = row.conv_id AND r.user_id = row.user_id`, so a reversal counts only against its own account\'s sale';
    private const JOURNEY_TOUCH = 'a credit\'s or journey\'s click: every touch is the conversion\'s own click (recorded only on the account\'s own click) or one JourneyBuilder read from the account\'s own visitor rows (`cv.user_id = ?`), and credits are computed only from journeys';
    private const VISITOR_CLICK = 'the click of the account\'s own visitor row (`cv.user_id = ?`): 202_clicks_visitor is keyed by click_id and written for the click with the click\'s owner (IdentityGraph::attachClick())';
    private const CREDIT_CONVERSION = 'the conversion a credit belongs to; the WHERE returned beside this join (creditSource(), effectiveSource()) is `cl.user_id = ?`';
    private const MODEL_OVERRIDE = 'read only for attribution_model_id, which picks a model only through `om.user_id = cl.user_id` (or `om.user_id = %d`): a campaign names only its own account\'s models (CampaignsController::attributionModelLink(), aff_campaigns.php), so another account\'s campaign selects none; kept the same in AttributionReports::creditSource(), AttributionRollup::effectiveSource() and CURRENT_OVERRIDES_SQL, which RollupMatchesFullComputationTest holds equal';
    private const GUARD_SALES_HISTORY = 'salesHistory(): a derived table of the account\'s own conversions (`cl.user_id = ?`, the account) that is the driving row, joined to nothing; the runtime part is LedgerReportSql::countedPredicate(), whose subqueries read the same click\'s rows';
    private const ROLLUP_GUARD = 'a rollup guard subquery over the rollup\'s own tables, scoped `x.user_id = $u` (the plan\'s account); the runtime parts are integers and integer lists';
    private const RETENTION_SKIP = 'keeps a click id that has any row at or after the retention cutoff, whoever\'s row it is, on purpose: the delete that follows removes the id from every click table without a user_id (ClickRetention::deleteClicks()), so a tie here would let one account\'s expired row take another\'s recent one with it';
    private const RETENTION_DELETE = 'the delete RETENTION_SKIP describes: `ids` is not a table but the bound list'
        . ' of expired click ids, and each goes from every click table whole';
    private const DIRTY_MARKS = 'marks the hours a changed click or conversion sits in, for whichever account owns them: the account read is the row\'s own (its journey meta row by conv_id, the credit\'s model by model_id), and it is the one marked';
    private const RUNTIME_CHECKED = 'built per dimension at runtime; testRuntimeBuiltSqlIsTied() runs the builder for every dimension and scans what it returns';
    private const JOIN_REWRITE = 'str_replace() arguments that turn dimensionJoin()\'s INNER JOIN into a LEFT JOIN for the group report and the grouped timeseries; the join itself is testRuntimeBuiltSqlIsTied()\'s';
    private const GROUP_LEAVES = 'the group report\'s innermost groups, a derived table over summedClicks()\'s, or over'
        . ' ShowRows::table()\'s clicks with filtered()\'s WHERE, which begins `de.user_id = ?` with the account; its joins'
        . ' are dimensionJoin()\'s, which testRuntimeBuiltSqlIsTied() runs';
    private const GEO_LOCATIONS = 'geoRows(): the table is one of GEO_LEVELS\' 202_locations_country,'
        . ' 202_locations_region and 202_locations_city, which have no user_id column (every account\'s clicks'
        . ' share their rows, testTheAccountTablesComeFromTheSchema() holds 202_locations_country to that),'
        . ' joined to the account\'s own clicks (filtered() begins `de.user_id = ?`); GeoConfidenceIntegrationTest'
        . ' runs it beside another account\'s sales in the same country';
    private const SHOWN_ROWS = 'ShowRows::table() is 202_dataengine, or that table joined by click and account to'
        . ' 202_repeat_visit_outcomes, which has every row and the same user_id column';
    private const SHOWN_TIE = 'tied to the row\'s own account (`x.user_id = $row.user_id`), which the scan cannot read'
        . ' beside an alias the caller names; RepeatVisitOutcomesIntegrationTest runs it beside another account';
    private const WASTE_DELAY = 'wasteDelayCurve()\'s converted clicks, a derived table: its WHERE is'
        . ' filtered()\'s, which begins `de.user_id = ?` with the account, and its conversions are joined on'
        . ' `cl.user_id = de.user_id`; WasteExactNegativesIntegrationTest seeds another account\'s sales, on its'
        . ' own clicks and on this account\'s click id, and measures none of them';
    private const SUMMED_CLICKS = 'summedClicks() over ShowRows::table(): the runtime text is the spend ledger\'s join, and the'
        . ' WHERE after it is filtered()\'s, which begins `de.user_id = ?` with the account; testRuntimeBuiltSqlIsTied() runs it';
    private const JOIN_ORDER = 'the SELECT\'s join-order modifier, not a join';
    private const PUBLISHER_CREDIT = 'the publisher a click was credited to, named in the click\'s own account\'s'
        . ' report: 202_clicks_publisher is written only by MysqlClickRepository (ClickRowsWrittenOnlyByTheWriterTest),'
        . ' with the user PublisherCredit::forClick() answered for the click\'s account, a Publisher of its install'
        . ' that the account may grant; the user row is the publisher\'s, not a record the click\'s account owns, so'
        . ' there is no account to tie it to, and only its name is read';
    private const PUBLISHER_GRANT = 'the publishers an account granted (`g.user_id = ?`, the signed-in account in'
        . ' Get Links): a grant names another account\'s user on purpose, a Publisher of the same install that the'
        . ' account made a link for (PublisherCredit::grant() after grantableById()), and only the publisher\'s name'
        . ' is read';
    private const NOT_SQL = 'an exception message ("has no name join"), not SQL';
    private const CALLER_SCOPE = 'the caller\'s click scope over 202_dataengine (the report\'s own user filter); the rows it selects are one click\'s conversions';
    private const INSTALL_REGISTRATION = 'an install\'s registration: InstallIntake::insert() writes registration_id and user_id together from one registration, and no statement updates either';
    private const CLICK_DUPLICATES = 'counts other installs and install conversions on the token\'s click, read only when the click is the registration\'s own account\'s (InstallClassifier::withClick() refuses another\'s first); an install is attributed only to its own account\'s click, and a conversion is recorded only on its own account\'s click';
    private const INSTALL_CLICK = 'an install\'s click: InstallIntake records a click_id only for an attributed install, and InstallClassifier::withClick() attributes only a click of the install\'s own account';
    private const SUBJECT_CLICK = 'a click subject is the account\'s own click: GoalEngine::lockSubject() writes the subject row with the user the subject was read for (clickSubject(): `click_id = ? AND user_id = ?`)';
    private const WHERE_UNREAD = 'tied in its WHERE (`c.user_id = ?`), which the scan cannot read past the optional campaign filter appended to it';
    private const OUTCOME_BY_ID = 'the outcome the derived table `ac` selected, by its primary key; `ac` reads only the account\'s outcomes (`WHERE user_id = ?`)';
    private const OUTCOME_GOAL = 'an outcome\'s goal: the goals engine writes outcomes only for the goals it read for the subject\'s own account (MysqlGoalRepository specs: `g.user_id = ?`)';
    private const POSTBACK_FIRST_COPY = 'the first-copy subquery repeats the outer query\'s WHERE ($cvWhereClause, from buildFilters(), which begins `user_id = ?`)';
    private const POSTBACK_TOTALS = 'the totals\' rows are read by buildFilters()\'s WHERE, which begins `user_id = ?`';
    private const FIELD_OF_VALUE = 'the definition of the account\'s own field value (`v.user_id = ?`): values are written only for a field read for the same account (MysqlCustomerFieldRepository::setValue() takes a row from list()/findByKey())';
    private const FIELD_VALUES_OF_OWN_FIELD = 'values of the account\'s own field (`f.user_id = ?`), written only under the same account (MysqlCustomerFieldRepository::setValue())';
    private const CUSTOMER_FIELD_FILTER = 'a custom-field filter join (`cfv0`…) on the values of the account\'s own customers (`c.user_id = ?` in buildCustomerScope()), with the field id bound';
    private const CUSTOMER_ROWS = 'revenue events and subscriptions of one customer id, which is the account\'s (checked by the outer WHERE or the caller): both are written only for a customer resolved within their account (insertRevenueEvent(), MysqlSubscriptionRepository::upsert() checks customerBelongsToUser())';
    private const EVENT_LINES = 'a revenue event\'s own line items (or a line item\'s event): line items are written only with their event and its user (MysqlCustomerRepository::insertLineItems(), the reversal copies `SELECT user_id … FROM` the original), and the driving rows are the account\'s';
    private const LTV_SPEND = 'the spend subquery\'s WHERE is $spendWhere, built two statements up as `user_id = ?` and time bounds';
    private const CLICK_ROW_COST = '; the runtime join is ClickRowCost::join()\'s, a LEFT JOIN of the click\'s own report'
        . ' row by account, click and time, and of the account\'s own ledger';
    private const LTV_PRODUCT_SCOPE = 'the line items\' WHERE is $pcWhereClause, built above as `li.user_id = ?` and time bounds';
    private const LTV_PRODUCTS = 'the product of the account\'s own line items: a line item names only a product upserted for its account (MysqlCustomerRepository::upsertProduct($userId, …)); $mrrSubquery is the per-product MRR join after it, scoped `s.user_id = ?`';
    private const REVENUE_CONVERSION = 'the conversion of the account\'s own revenue event (`re.user_id = ?` or `r.user_id`): a revenue event is written for its conversion in the same account (MysqlConversionRepository::recordLocked())';
    private const AUTH_KEY = 'the comma join\'s WHERE ties it: `2u.user_id = 2a.user_id`, with `2a.user_id` the signed-in account';
    private const LEDGER_PARTS = 'the counted conversion rows of the report\'s own clicks: LedgerReportSql::partsTable() selects `lp.click_id IN (SELECT s.click_id FROM 202_dataengine s WHERE <the report\'s owner condition and window>)`, its goal join is tied, and a conversion is recorded only on its own account\'s click';
    private const DATA_SCOPE = 'ranks an install-wide region or ISP by the clicks the report reads: `2st.user_id = ` the integer DataScope::userId() returns, or every account\'s for the session that sees every campaign (DataScope); it names nothing an account owns';
    private const LEDGER_CLICKS = '; $table is 202_dataengine or LedgerClicks::table(), one account\'s clicks';
    private const REPORT_AGGREGATE_SCOPE = 'ReportAggregation retains the caller-built account/date/filter WHERE; '
        . 'ReportIntegrationTest and LegacyReportAccountScopeIntegrationTest execute its account-scoped readers, '
        . 'and testReportAggregationKeepsTheCallersScopeBeforeLabelJoins() checks both output aliases';
    private const INSTALL_LICENCE_KEY = 'the install\'s licence key, read across the users of one install on purpose: the lowest active user on the requesting user\'s install_hash that holds a key, as AUTH::determineAccountOwnerId() resolves it for the web app; the key only asks my.prosper202.com whether the install is licensed for the Go CLI, and nothing of that row is answered to the caller';
    private const UPGRADE = 'an upgrade or migration step over every account\'s rows: it serves nothing on one account\'s behalf';
    private const OWNERSHIP_REPORT = 'finds, on purpose, the traffic sources whose accounts are another user\'s'
        . ' (`pa.user_id <> pn.user_id`): the install-wide report GET /system/traffic-source-owners serves only to an'
        . ' Admin with access_to_settings (TrafficSourceOwnersRoutesTest), and the repair moves a source only to a user'
        . ' its accounts name';
    private const FIRST_VISIT = 'one click\'s own rows by its id (`?` or its digits, checked), ordered to its'
        . ' first visit, standing where the statement read `202_clicks` as its driving row; each caller ties it to'
        . ' an account: `fv.user_id = ?` (LastClickFromAddress::find()), `c.user_id = ?`'
        . ' (TrafficSourcePixels::clickTokens()), the click locked and every row of it one account\'s'
        . ' (MysqlClickRepository::firstVisitArrival(), after recordReClick()\'s lockClick($clickId, $userId) and'
        . ' accountsClickFirstTime(), or repairVisits()\'s count of the accounts), `fv.user_id = ` the owner of'
        . ' the click\'s latest visit, the account the conversion is recorded for (p202ClickSourceSql(), for'
        . ' gpb.php and upx.php)';
    private const ROLLUP_TABLE = 'the rollup table the caller names (202_dataengine, or 202_dataengine_new in the'
        . ' upgrade), tied in the same ON (`de.user_id = 2c.user_id`): the scan cannot read a table name to check it'
        . ' against';
    private const PAYBACK_MONTH = 'the month expression, LocalTime::datetimeSql() over `re.occurred_at`: a'
        . ' column of the CTE\'s own row, whose WHERE is `re.user_id = ?` with its subscription join tied, not a table';
    private const COHORT_MONTH = 'a month expression, LocalTime::datetimeSql() over a column of the row\'s own'
        . ' derived table (`cu`, the account\'s paying customers: `c.user_id = ?`) or its tied revenue join, not a table';
    private const ENGAGEMENT_LATEST = 'the subquery\'s WHERE is `cu2.user_id = ?`, the account; its runtime part is'
        . ' LatestVisit::isLatest(\'c\'), a NOT EXISTS over the click\'s own record in 202_click_latest_visits, which'
        . ' has no account';
    private const OFFER_SALE_RUNTIME = 'the conversion joins its revenue event by account and conversion ID. '
        . 'OfferSaleSql only narrows the joined sale, with its subqueries tied to that sale\'s account and click. '
        . 'testOfferSaleRuntimeQueriesAreTied() checks the complete statements';
    private const OFFER_SALE_ALIAS = 'the outer alias is limited to cl and sale. Each read matches its '
        . 'account and either click or conversion ID, checked for both aliases by testOfferSaleRuntimeQueriesAreTied()';

    /**
     * Category (b): reads that join an account-owned table without tying
     * it, and cannot show or use another account's row — each with why.
     * Keyed file => "kind | table | condition" (testEveryAllowlistedSiteStillExists()
     * keeps the list honest: an entry that matches nothing must go).
     *
     * @var array<string, array<string, string>>
     */
    private const HARMLESS = [
        '202-config/Audit/AuditLog.php' => [
            'no user_id tie | 202_audit_chain | c.audit_id = l.audit_id' =>
                'seal(): the lines of the whole install that have no entry in the chain; one whose user_id was changed since has one',
            'no user_id tie | 202_audit_chain | c.audit_id = l.audit_id #2' => 'unsealed(): the same lines, counted',
            'no user_id tie | 202_audit_log | l.audit_id = c.audit_id' =>
                'verify(), an administrator\'s: a line whose user_id is not its entry\'s is what it reports',
        ],
        '202-config/Audit/WriteStatement.php' => [
            'no table after JOIN | ? | JOIN' => 'a list of SQL words, not a statement',
            'no table after JOIN | ? | JOIN #2' => 'a list of SQL words, not a statement',
            'no table after JOIN | ? | STRAIGHT_JOIN' => 'a list of SQL words, not a statement',
        ],
        '202-config/Identity/VisitorWithdrawal.php' => [
            'no user_id tie | 202_clicks_visitor | cv.click_id = r.click_id' =>
                'the cron over every account\'s refusals, which have no account of their own: this row supplies it (IdentityGraph::attachClick() writes it for the click\'s owner)',
        ],
        'api/v3/Support/GoalFunnel.php' => [
            'condition built at runtime | 202_purlink_goal_subjects | o.subject_type = \'purlink\' AND pls.subject_id = o.subject_id AND pls.user_id = o.user_id {{$shown->outcomeJoin("($own)", \'o.user_id\')}}' =>
                'tied `pls.user_id = o.user_id`; the runtime text is another join, tied to o.user_id',
            'subquery with runtime text before its WHERE | 202_goal_outcomes | {$shown->outcomeJoin("($own)", \'o.user_id\')}' =>
                'the driving row, scoped `o.user_id = ?` in its WHERE; the runtime join is tied to o.user_id',
        ],
        '202-config/User/RevokedKeys.php' => [
            'no user_id tie | 202_users | u.user_id = r.revoked_by' =>
                'the name of who revoked the key: its own user, or an admin who may manage them, told to that user on purpose; revoked_by is written by RevokedKeys::revoke() only',
        ],
        '202-config/Notifications/NotificationSchema.php' => [
            'no user_id tie | 202_notification_pending | acknowledgement_sequence IS NOT NULL' =>
                'NotificationSchema::repair() groups the outbox by user_id and upserts each maximum into that account’s own counter, keyed by user_id',
        ],
        'api/v3/Controllers/PriceTestsController.php' => [
            'subquery table built at runtime | {$shown->table()} | AS refund_unverified FROM {{$shown->table()}} de {{$t[\'join\']}} {$join} {{$shown->logs(\'LEFT\', \'l\')}} AND {$counted} WHERE {$where} GROUP BY' =>
                self::SHOWN_ROWS . '; SplitTestVersions binds the owner in clicks(), and report breakdown joins are shared lookup tables',
        ],
        '202-config/Click/FacebookPixelValues.php' => [
            'condition built at runtime | 202_conversion_logs | cl.click_id = de.click_id AND cl.user_id = de.user_id AND cl.currency IN ( {$in} ) AND {LedgerReportSql::countedPredicate(\'cl\')}' =>
                'the conversion is tied to the rollup click and its owner; the runtime parts, placeholders and the counted predicate, only narrow its ledger rows',
        ],
        '202-config/Alerts/ClickIdsMissingDetector.php' => [
            'condition built at runtime | 202_clicks | c.user_id = ? AND c.click_time >= ? AND c.click_time < ?'
                . ' AND c.click_filtered = 0 AND {LatestVisit::isLatest(\'c\')}' =>
                'the driving table, scoped `c.user_id = ?` to the account; the runtime part is'
                . ' LatestVisit::isLatest(\'c\'), a NOT EXISTS over the click\'s own record in'
                . ' 202_click_latest_visits, and the traffic source join is tied `a.user_id = c.user_id`',
        ],
        'api/v3/Controllers/SplitTestsController.php' => [
            'subquery table built at runtime | {$shown->table()} | AS income_currency FROM {{$shown->table()}} de {$join} WHERE {implode(\' AND \', $where)} ) click_figures GROUP BY version_key' =>
                self::SHOWN_ROWS . '; versionRows() joins at most the shared C4 names, and both callers bind the click owner through SplitTestVersions::clicks()',
        ],
        '202-config/Edge/ConfigChanges.php' => [
            'subquery table built at runtime | {TableRegistry::DEPLOYMENT_SECRETS} | SELECT 1 FROM {{TableRegistry::DEPLOYMENT_SECRETS}} WHERE secret_name = \'{2}\' )'
                => '202_deployment_secrets holds the install\'s own keys; asked whether the edge\'s is there',
        ],
        '202-config/Edge/EdgeSnapshot.php' => [
            'no user_id tie | 202_rotators | rt.id = ru.rotator_id'
                => 'the redirector the rule is part of, which names its account: 202_rotator_rules has no user_id, and the campaign and page are tied to rt.user_id',
        ],
        '202-config/Edge/EdgeDelivery.php' => [
            'no user_id tie | 202_inbound_log | l.inbound_id = 202_edge_deliveries.inbound_id AND l.replay_done = 1' =>
                'the row the note was written for, by this install: whether it was recorded since, whoever\'s it is',
            'subquery without a WHERE | 202_inbound_log | 202_inbound_log' =>
                'the hourly prune: every note whose row is gone, over every account; it reads no column but the id',
        ],
        '202-config/Click/AdClickIdIndex.php' => [
            'no user_id tie | 202_clicks | v.click_id = x.click_id AND v.click_time >= ?' =>
                'clicksWith(): asks only whether the click an index row names was visited in the window, before'
                . ' the row limit; it reads no column of the click. The index is every account\'s, on purpose (an'
                . ' id under its own name may find any account\'s click), and ClickByAdClickId reads the click\'s'
                . ' owner afterwards, which gpb.php holds to that account\'s postback authentication',
            'no user_id tie | 202_clicks | c.click_id BETWEEN {$from} AND {$to} AND c.click_time >= {$since}' =>
                'backfillSql(): the 1.9.80 upgrade fills the index for every account\'s clicks of the last 30 days,'
                . ' and a click\'s rows are keyed by its own id: no row of one account names another\'s',
        ],
        '202-config/Click/ClickPathReads.php' => [
            'no user_id tie | 202_ppc_networks | '
                . 'other.ppc_network_id = ppc.ppc_network_id AND other.user_id <> ppc.user_id' =>
                'finds, on purpose, that the account\'s own traffic source account (`ppc.user_id = ?`) names a'
                . ' source in another user\'s account, for the server log\'s line about a click stored without'
                . ' its custom variables (UnrecordedSourceVariables): it reads that source\'s id, its user\'s id'
                . ' and its variables\' names to count the values a click came with, records none of them and'
                . ' answers nothing to the visitor',
        ],
        '202-config/Repository/Mysql/MysqlLookupBatch.php' => [
            'subquery table built at runtime | $table | AS id FROM {$table} WHERE {$where} LIMIT 1 )' =>
                'one of the lookup tables the class\'s fill() calls name (keywords, c1-c4, UTM and custom values, addresses,'
                . ' places, URLs), which hold no account\'s rows; joined to nothing',
        ],
        '202-config/DataEngine/ReportAggregation.php' => [
            'subquery table built at runtime | $table | SELECT * FROM {$table} AS `2st` {$where} ) AS `2st`'
                => self::REPORT_AGGREGATE_SCOPE . self::LEDGER_CLICKS,
            'subquery table built at runtime | $table | SELECT {implode(\', \', $select)} FROM {$table}'
                . ' AS {$alias} {$where} {($groups === [] ? \'\' : \' GROUP BY \'.implode(\', \', $groups))}'
                . ' ) AS {$resultAlias}'
                => self::REPORT_AGGREGATE_SCOPE . self::LEDGER_CLICKS,
        ],
        '202-config/Spend/ClickRowCost.php' => [
            'condition built at runtime | 202_dataengine | slde.user_id = {$c}.user_id AND slde.click_id = {$c}.click_id'
                . ' AND slde.click_time = {$c}.click_time {$this->ledger?->join}' =>
                'the report row is tied to the click\'s own account; the runtime parts are the click\'s alias and'
                . ' LedgerCost::forReport()\'s join, which ties the variable sets to the account\'s own traffic sources',
        ],
        '202-config/Edge/EdgeLedger.php' => [
            'no user_id tie | 202_clicks | c.click_id = r.click_id'
                => 'the retention run\'s, of every account: whether any row of the receipt\'s click is left; nothing of it is read',
        ],
        '202-config/DataEngine/LedgerClicks.php' => [
            'subquery table built at runtime | self::table(null, $shown) | SELECT {$select} FROM {self::table(null, $shown)} AS de {$joins}'
                . ' WHERE de.user_id = {$userId} AND'
                => 'self::table(null, …) is 202_dataengine or ShowRows::table() over it, read for one account (de.user_id = the account) in the window; the'
                . ' ledger join is LedgerCost::forReport()\'s, which ties the variable sets to the account\'s'
                . ' own traffic sources, and the currency join ClickCurrencies::forReport()\'s, of the account\'s own'
                . ' conversions; LedgerPagesIntegrationTest and PageCurrenciesIntegrationTest run them beside another'
                . ' account\'s ledger, sales and clicks',
        ],
        '202-config/DataEngine/ClickCurrencies.php' => [
            'table built at runtime | $shown->table() | . click_id STRAIGHT_JOIN {$shown->table()} de ON de.click_id = w.click_id AND'
                => self::SHOWN_ROWS . '; tied in the same ON clause, `de.user_id = w.user_id`',
        ],
        '202-config/DataEngine/ShowRows.php' => [
            'subquery table built at runtime | LedgerClicks::TABLE | SELECT {implode(\', \', $select)} FROM {LedgerClicks::TABLE} AS d {$this->columnJoin(\'d\')} )'
                => self::SHOWN_ROWS . '; the statement it stands in names the account',
            'no ON clause | 202_repeat_visit_outcomes | LEFT JOIN 202_repeat_visit_outcomes AS {{$click}} _rv ON {{$click}} _rv.click_id = {$click}.' => self::SHOWN_TIE,
            'no user_id tie | 202_repeat_visit_outcomes | own_rv.click_id = {$click}.click_id AND own_rv.user_id = {$click}.user_id AND own_rv.is_repeat = 1' => self::SHOWN_TIE,
            'alias built at runtime | 202_conversion_logs | $log' => self::SHOWN_TIE,
            'alias built at runtime | 202_conversion_logs | $log #2' => self::SHOWN_TIE,
            'alias built at runtime | 202_conversion_logs | $log #3' => self::SHOWN_TIE,
            'no ON clause | 202_repeat_visit_outcomes | LEFT JOIN 202_repeat_visit_outcomes {{$row}} _mv ON {{$row}} _mv.counted_click_id = {$row}.click_id' => self::SHOWN_TIE,
            'no ON clause | 202_repeat_visit_outcomes | LEFT JOIN 202_repeat_visit_outcomes {{$row}} _mv ON {{$row}} _mv.click_id = {$row}.click_id' => self::SHOWN_TIE,
            'alias built at runtime | 202_repeat_visit_superseded | {$log}' => self::SHOWN_TIE,
        ],
        '202-config/Click/RepeatVisitBackfill.php' => [
            'no user_id tie | 202_conversion_logs | l.click_id = s.click_id' =>
                'asks only whether any conversion is on the click, to choose the clicks the cron job works out'
                . ' (every account\'s, on purpose); RepeatVisitOutcomes then reads each click with its own account',
        ],
        '202-config/Click/RepeatVisitOutcomes.php' => [
            'no user_id tie | 202_dataengine | click_id IN ( {implode(\',\', array_fill(0, count($clickIds), \'?\'))} )' =>
                'the clicks this request has just stored, each under its own account: the account is read from the'
                . ' row, and it is the one whose hours are queued',
        ],
        '202-config/class-dataengine.php' => [
            'subquery table built at runtime | {{$this->overviewTable}} | '
                . 'SELECT * FROM {{{$this->overviewTable}}} AS `2st` {$where} ) AS `2st`' =>
                'the connection-local table was populated with this engine\'s DataScope and exact window, '
                . 'retains user_id, and is filtered again; OverviewTablesIntegrationTest checks every Show mode, '
                . 'reuse and cleanup',
        ],
        '202-config/AgentGuard/GuardState.php' => [
            'condition built at runtime | 202_conversion_logs | cl.user_id = ? AND cl.deleted = 0 AND cl.click_time >= ? AND cl.click_time < ? AND cl.reverses_conv_id IS NULL AND {LedgerReportSql::countedPredicate(\'cl\')}' => self::GUARD_SALES_HISTORY,
            'condition built at runtime | 202_conversion_logs | cl.user_id = ? AND cl.deleted = 0 AND cl.currency = ? AND cl.click_time >= ? AND cl.conv_time <= ? AND {LedgerReportSql::countedPredicate(\'cl\')}' => self::GUARD_SALES_HISTORY,
        ],
        '202-config/Attribution/AttributionReports.php' => [
            'condition built at runtime | 202_clicks | c.click_id = cr.click_id AND c.user_id = cl.user_id AND {$span} AND {LatestVisit::isLatest(\'c\')} {$narrow}' => 'tied in its own text, `c.user_id = cl.user_id`; the range, the latest-visit test and the traffic source (its account in ofSource()) after it are not read',
            'no user_id tie | 202_conversion_logs | cl.conv_id = cr.conv_id' => self::CREDIT_CONVERSION,
            'no user_id tie | 202_aff_campaigns | oc.aff_campaign_id = cl.campaign_id' => self::MODEL_OVERRIDE,
            'no user_id tie | 202_clicks | c.click_id = j.click_id {$joins}' => self::JOURNEY_TOUCH,
            'no user_id tie | 202_clicks | c.click_id = j.click_id' => self::JOURNEY_TOUCH,
            'condition built at runtime | 202_attribution_rollup_state | s.user_id = {$u} AND s.built_through_hour > {(int) $plan[\'maxHour\']} {($effective ? \' AND s.default_model_id = \'.(int) $plan[\'default\'] : \'\')}' => self::ROLLUP_GUARD,
            'condition built at runtime | 202_attribution_rollup_dirty | d.user_id = {$u} AND ( {implode(\' OR \', array_map(static fn (array $r): string => \'(d.hour_from <= \'.(int) $r[1].\' AND d.hour_to >= \'.(int) $r[0].\')\', $plan[\'runs\']))} )' => self::ROLLUP_GUARD,
            'subquery table built at runtime | {$table} | . {{$name}} FROM {{$table}} dn WHERE dn.{{$id}} = g.k {($owned ? \' AND dn.user_id = \'.$userId : \'\')}' => self::RUNTIME_CHECKED,
            'no table after JOIN | ? | no name join' => self::NOT_SQL,
            'no user_id tie | 202_clicks | c.click_id = j.click_id {$joins} #2' => self::JOURNEY_TOUCH,
        ],
        '202-config/Attribution/AttributionRollup.php' => [
            'no user_id tie | 202_clicks | c.click_id = cr.click_id' => self::JOURNEY_TOUCH,
            'no user_id tie | 202_clicks | c.click_id = j.click_id {$joins}' => self::JOURNEY_TOUCH,
            'no user_id tie | 202_clicks | c.click_id = j.click_id' => self::JOURNEY_TOUCH,
            'no user_id tie | 202_clicks | c.click_id = named.click_id' => 'reads only the first and last time of the clicks the hours\' credits and journeys name, to bound the reads that follow, each of which ties its own; a time left out would drop a touch the report counts (JOURNEY_TOUCH)',
            'no user_id tie | 202_conversion_logs | cl.conv_id = cr.conv_id' => self::CREDIT_CONVERSION,
            'no user_id tie | 202_aff_campaigns | oc.aff_campaign_id = cl.campaign_id' => self::MODEL_OVERRIDE,
            'no user_id tie | 202_aff_campaigns | oc.attribution_model_id = om.model_id' => self::MODEL_OVERRIDE,
        ],
        '202-config/Attribution/CountedAmount.php' => [
            'no user_id tie | 202_conversion_logs | reverses_conv_id IS NOT NULL AND deleted = 0 AND payable = 1' => self::GROUPED_REVERSALS,
        ],
        '202-config/Attribution/JourneyBuilder.php' => [
            'no user_id tie | 202_clicks | c.click_id = cv.click_id' => self::VISITOR_CLICK,
        ],
        '202-config/Click/ClickRetention.php' => [
            'no user_id tie | 202_clicks | n.click_id = c.click_id AND n.click_time >= ?' => self::RETENTION_SKIP,
            'table built at runtime | {$table} | AS ids STRAIGHT_JOIN {{$table}} FORCE INDEX ('
                . ' {(self::CLICK_INDEX[$table] ?? \'PRIMARY\')} ) ON ( {{$table}}.click_id' => self::RETENTION_DELETE,
            'no user_id tie | 202_clicks | other.click_id = c.click_id AND other.user_id <> c.user_id' => 'deleteBatchOfAccount(): looks for another account\'s row of the click on purpose, to leave that click alone',
        ],
        '202-config/Click/FirstVisit.php' => [
            'no user_id tie | 202_clicks | fv.click_id = {{$clickId}}' => self::FIRST_VISIT,
            'no user_id tie | 202_clicks | click_id IN ( {$in} )' => 'FirstVisit::ofMany(): the grouped subquery'
                . ' reads only click_id and MIN(click_time) of the named clicks, whatever their account, as of() does;'
                . ' the row returned is fv, kept only by `WHERE fv.user_id = ?` (the account), so another account\'s'
                . ' first visit reads as naming nothing (OpenAiStrategyIntegrationTest::testBatchLooksAnswerAsOneLookAtATimeDid)',
            'no user_id tie | 202_clicks | c.click_id = cl.click_id' => 'FirstVisit::sourceForConversion() returns'
                . ' only pa.ppc_account_id. The LEFT JOIN requires pa.user_id to match both c.user_id and cl.user_id.'
                . ' A first visit outside that account returns NULL. Filtering visits first would substitute a re-click.',
        ],
        '202-config/Click/LatestVisit.php' => [
            'condition built at runtime | 202_clicks | lv.click_id = {{$clickId}}'
                . ' {($times === \'\' ? \'\' : \'AND lv.click_time BETWEEN ? AND ? \')}'
                . ' {self::orderBy(\'lv\', \'lvr\')}' => self::LATEST_VISIT,
            'no user_id tie | 202_clicks | lead_visit.click_id = {$clicks}.click_id AND lead_visit.user_id ='
                . ' {$clicks}.user_id AND lead_visit.click_lead = 1' => 'anyVisitIsLead(): tied, to the caller\'s'
                . ' row\'s own user_id, which the scan reads as an interpolation; it reads only that click\'s rows',
        ],
        '202-config/Click/PublisherCredit.php' => [
            'no user_id tie | 202_users | p.user_id = g.publisher_user_id' => self::PUBLISHER_GRANT,
        ],
        '202-config/Conversion/Ledger/LedgerLevels.php' => [
            'table built at runtime | LedgerReportSql::partsTable($clickScope, $currencies !== null, $shown, $carried ?? \'\') | LEFT JOIN {LedgerReportSql::partsTable($clickScope, $currencies !== null, $shown, $carried ?? \'\')} AS {$p} ON ( {$p}.click_id = {$click}.click_id' => self::LEDGER_PARTS,
        ],
        '202-config/Conversion/Ledger/LedgerReportSql.php' => [
            'alias built at runtime | 202_conversion_logs | $t' => self::SAME_CLICK_CONVERSIONS,
            'alias built at runtime | 202_conversion_logs | $b' => self::SAME_CLICK_CONVERSIONS,
            'subquery with runtime text before its WHERE | 202_conversion_logs | $goalId' => self::SAME_CLICK_CONVERSIONS,
            'condition built at runtime | 202_dataengine | {$clickScope}' => self::CALLER_SCOPE,
            'condition built at runtime | 202_dataengine | {$clickScope} #2' =>
                'the caller\'s click scope over 202_dataengine, whose conversions ShowRows::logs() ties by click and account',
        ],
        '202-config/DataEngine/ClickRollupSql.php' => [
            'table built at runtime | $table | click_id ) STRAIGHT_JOIN {$table} AS de ON ( de.click_id = `2c`.'
                => self::ROLLUP_TABLE,
            'table built at runtime | $table | click_id ) STRAIGHT_JOIN {$table} AS de ON ( de.click_id = `2c`. #2'
                => self::ROLLUP_TABLE,
            'no user_id tie | 202_clicks | `2c`.click_id = lv.click_id' => 'deleteEarlierVisitsOfClick(): the'
                . ' click\'s rows from its record in 202_click_latest_visits, which has no account; the click is the'
                . ' one the caller rolls up, and the rollup table is tied to its rows\' account',
        ],
        '202-config/Goals/GoalEngine.php' => [
            'no user_id tie | 202_clicks | c.click_id = i.click_id' => self::INSTALL_CLICK,
            'no user_id tie | 202_clicks | c.click_id = s.subject_id' => self::SUBJECT_CLICK,
        ],
        '202-config/Goals/WebEvents.php' => [
            'no user_id tie | 202_clicks | c.click_id = o.click_id' => self::WHERE_UNREAD,
            'no user_id tie | 202_clicks | c.click_id = o.click_id #2' => self::WHERE_UNREAD,
        ],
        '202-config/Ltv/MysqlCustomerCrmRepository.php' => [
            'no user_id tie | 202_customer_fields | f.field_id = v.field_id' => self::FIELD_OF_VALUE,
            'no user_id tie | 202_revenue_events | customer_id = ?' => self::CUSTOMER_ROWS,
            'no user_id tie | 202_subscriptions | customer_id = ?' => self::CUSTOMER_ROWS,
        ],
        '202-config/Ltv/MysqlCompanyRepository.php' => [
            'table built at runtime | $cur->customers(\'cu\') | co LEFT JOIN {$cur->customers(\'cu\')} ON cu.company_id = co.company_id AND cu' => 'LtvCurrencies::customers() answers 202_customers, whole or as a subquery of the account\'s rows, and the ON goes on to cu.user_id = co.user_id; testRuntimeBuiltSqlIsTied() scans both forms',
        ],
        '202-config/Ltv/MysqlLtvRepository.php' => [
            'subquery with runtime text before its WHERE | 202_clicks | {$cost->join()}' => self::LTV_SPEND . self::CLICK_ROW_COST,
            'no user_id tie | 202_revenue_line_items | li_s.event_id = re_s.event_id AND li_s.product_id IS NOT NULL' => self::EVENT_LINES,
            'subquery without a WHERE | 202_revenue_line_items | 202_revenue_line_items' => self::LTV_PRODUCT_SCOPE,
            'condition built at runtime | 202_products | p.product_id = t.product_id {{$mrrSubquery}}' => self::LTV_PRODUCTS,
            'alias built at runtime | 202_customer_field_values | {$alias}' => self::CUSTOMER_FIELD_FILTER,
        ],
        '202-config/Ltv/MysqlEngagementRepository.php' => [
            'condition built at runtime | 202_customers | cu2.user_id = ? AND cu2.company IS NOT NULL AND'
                . ' cu2.company <> \'\' AND cu2.merged_into_customer_id IS NULL AND {LatestVisit::isLatest(\'c\')}'
                => self::ENGAGEMENT_LATEST,
            'condition built at runtime | 202_customers | cu2.user_id = ? AND cu2.company = ? AND'
                . ' cu2.merged_into_customer_id IS NULL AND {LatestVisit::isLatest(\'c\')}' => self::ENGAGEMENT_LATEST,
            'subquery table built at runtime | {$cur->customers(\'cu1\')} | AS avg_video_pct FROM {{$cur->customers(\'cu1\')}}'
                . ' WHERE cu1.user_id = ? AND cu1.company' => 'the account\'s own customers, named by LtvCurrencies::customers(),'
                . ' which testRuntimeBuiltSqlIsTied() runs',
        ],
        '202-config/Ltv/MysqlOfferPoolRepository.php' => [
            'condition built at runtime | 202_revenue_events | re.user_id = ? AND re.occurred_at <= ?'
                . " AND re.source IN ( 'conversion' , 'import' ) AND re.event_type IN ( 'purchase' , 'one_time' )"
                . ' AND re.amount > 0 AND {OfferSaleSql::original()}'
                => self::OFFER_SALE_RUNTIME,
            'condition built at runtime | 202_conversion_logs | cl.user_id = re.user_id AND cl.conv_id = re.conv_id'
                . " {self::SALE_JOIN} {OfferSaleSql::original('sale')} {self::ORIGINAL_EVENT_JOIN} AND original.occurred_at <= ? AND original.event_type IN ( 'purchase…"
                => self::OFFER_SALE_RUNTIME,
            'condition built at runtime | 202_conversion_logs | cl.user_id = re.user_id AND cl.conv_id = re.conv_id'
                . " {self::SALE_JOIN} {OfferSaleSql::original('sale')} {self::ORIGINAL_EVENT_JOIN} AND original.event_type IN ( 'purchase' , 'one_time' ) AND original.…"
                => self::OFFER_SALE_RUNTIME,
            'condition built at runtime | 202_conversion_logs | rev.user_id = re.user_id AND rev.reverses_conv_id = re.conv_id'
                . ' AND rev.click_id = cl.click_id AND rev.superseded_by IS NULL AND {{$live}} AND credit.currency = re.currency AND credit.occurred_at <= ?…'
                => 'the credit is tied to its original sale by account, conversion and click before the counted ledger predicate',
        ],
        '202-config/Ltv/MysqlRecommendationRepository.php' => [
            'condition built at runtime | 202_conversion_logs | cl.conv_id = re.conv_id AND cl.user_id = re.user_id AND {OfferSaleSql::original()} AND cl.campaign_id = r.campaign_id'
                => self::OFFER_SALE_RUNTIME,
            'subquery with runtime text before its WHERE | 202_revenue_events | OfferSaleSql::original()'
                => 'the first-order subquery scopes re.user_id to the requested account, and its conversion join is tied before the sale predicate',
            'condition built at runtime | 202_conversion_logs | cl.conv_id = re.conv_id AND cl.user_id = re.user_id AND {OfferSaleSql::original()}'
                => self::OFFER_SALE_RUNTIME,
            'condition built at runtime | 202_conversion_logs | cl.conv_id = re.conv_id AND cl.user_id = re.user_id AND {OfferSaleSql::original()} #2'
                => self::OFFER_SALE_RUNTIME,
            'condition built at runtime | 202_conversion_logs | cl.conv_id = re.conv_id AND cl.user_id = re.user_id AND {OfferSaleSql::original()} #3'
                => self::OFFER_SALE_RUNTIME,
            'condition built at runtime | 202_conversion_logs | cl.conv_id = re.conv_id AND cl.user_id = re.user_id AND {OfferSaleSql::original()} #4'
                => self::OFFER_SALE_RUNTIME,
        ],
        '202-config/Ltv/OfferSaleSql.php' => [
            'no user_id tie | 202_clicks | any_visit.user_id = {$alias}.user_id AND any_visit.click_id = {$alias}.click_id'
                => self::OFFER_SALE_ALIAS,
            'no user_id tie | 202_revenue_events | retained_purchase.user_id = {$alias}.user_id AND retained_purchase.conv_id = {$alias}.conv_id'
                . ' AND retained_purchase.amount > 0 AND retained_purchase.event_type IN ( \'purchase\' , \'one_time\' , \'renewal…'
                => self::OFFER_SALE_ALIAS,
            'no user_id tie | 202_clicks | old_visit.user_id = {$alias}.user_id AND old_visit.click_id = {$alias}.click_id AND old_visit.click_lead = 1'
                => self::OFFER_SALE_ALIAS,
            'no user_id tie | 202_conversion_logs | managed.user_id = {$alias}.user_id AND managed.click_id = {$alias}.click_id AND COALESCE ( managed.superseded_reason , \'\' ) <> \'pre_ledger\''
                => self::OFFER_SALE_ALIAS,
            'no user_id tie | 202_conversion_logs | carry.user_id = {$alias}.user_id AND carry.click_id = {$alias}.click_id AND carry.conv_id = {$alias}.superseded_by'
                . ' AND carry.source = \'legacy_baseline\' AND carry.deleted = 0 AND carry.payable = 1 AND…' => self::OFFER_SALE_ALIAS,
        ],
        '202-config/Ltv/Payback/PaybackMeasures.php' => [
            'condition built at runtime | 202_subscriptions | ps.customer_id = c.customer_id AND ps.user_id = c.user_id'
                . ' AND ( {$payerStatus} ) IN ( \'active\' , \'past_due\' ) AND ps.mrr > 0' => self::RUNTIME_CHECKED,
            'condition built at runtime | 202_subscriptions | ts.customer_id = c.customer_id AND ts.user_id = c.user_id'
                . ' AND ( {$trialStatus} ) = \'trialing\'' => self::RUNTIME_CHECKED,
            'subquery table built at runtime | $local | ( YEAR_MONTH FROM {$local} ) AS ym , MAX ( re.amount )'
                => self::PAYBACK_MONTH,
            'condition built at runtime | 202_clicks | ck.click_id = c.first_click_id AND ck.user_id = c.user_id'
                . ' AND {LatestVisit::isLatest(\'ck\')} {$dim[\'join\']}' => self::RUNTIME_CHECKED,
        ],
        '202-config/Ltv/Cohort/CohortMeasures.php' => [
            'condition built at runtime | 202_clicks | ck.click_id = p.first_click_id AND ck.user_id = p.user_id AND ck.click_time = p.latest_time AND ck.click_time BETWEEN ? AND ? {{$dimension[\'join\']}}'
                => 'The staged customer and click match by account and click ID before the source dimension is joined.',
            'condition built at runtime | 202_clicks | ck.click_id = p.first_click_id AND ck.user_id = p.user_id {{$dimension[\'join\']}}'
                => 'The legacy source read probes the staged first click and ties it to the staged account.',
            'subquery with runtime text before its WHERE | 202_clicks | {$dimension[\'join\']}'
                => 'The compact first-click range also binds the account and joins each staged customer to a click of that account.',
            'subquery table built at runtime | $first | ( YEAR_MONTH FROM {$first} ) AS cohort_ym , EXTRACT ( YEAR_MONTH FROM {$last} )' => self::COHORT_MONTH,
            'subquery table built at runtime | $last | ( YEAR_MONTH FROM {$last} ) AS last_ym , COUNT ( * ) AS customers' => self::COHORT_MONTH,
            'subquery table built at runtime | $first | ( YEAR_MONTH FROM {$first} ) AS cohort_ym , EXTRACT ( YEAR_MONTH FROM {$occurred} )' => self::COHORT_MONTH,
            'subquery table built at runtime | $occurred | ( YEAR_MONTH FROM {$occurred} ) AS ym , COALESCE ( SUM ( CASE WHEN' => self::COHORT_MONTH,
            'subquery table built at runtime | $first | ( YEAR_MONTH FROM {$first} ) AS first_month , EXTRACT ( YEAR_MONTH FROM {$last} )' => self::COHORT_MONTH,
            'subquery table built at runtime | $last | ( YEAR_MONTH FROM {$last} ) AS last_month FROM ( {$paying} ) cu WHERE cu' => self::COHORT_MONTH,
            'subquery table built at runtime | $occurred | ( YEAR_MONTH FROM {$occurred} ) AS ym , m.bucket , COALESCE (' => self::COHORT_MONTH,
            'subquery table built at runtime | $paid | ( YEAR_MONTH FROM {$paid} ) AS ym FROM 202_revenue_events pr INNER JOIN 202_customers c' => self::COHORT_MONTH,
        ],
        '202-config/Ltv/MysqlPersonalizationRepository.php' => [
            'no user_id tie | 202_customer_field_values | v.field_id = f.field_id AND v.customer_id = ?' => self::FIELD_VALUES_OF_OWN_FIELD,
        ],
        '202-config/Ltv/MysqlSubscriptionRepository.php' => [
            'no user_id tie | 202_subscriptions | customer_id = ?' => self::CUSTOMER_ROWS,
        ],
        '202-config/Report/MysqlReportRepository.php' => [
            'table built at runtime | {$bd[\'table\']} | INNER JOIN {{$bd[\'table\']}} ref ON {$on}' => self::RUNTIME_CHECKED,
        ],
        '202-config/Report/RollupDirty.php' => [
            'no user_id tie | 202_attribution_models | m.model_id = cr.model_id' => self::DIRTY_MARKS,
            'no user_id tie | 202_attribution_journey_meta | jm.conv_id = j.conv_id' => self::DIRTY_MARKS,
        ],
        '202-config/Rotator/SeenValues.php' => [
            'table built at runtime | $lookup | AS seen STRAIGHT_JOIN {$lookup}'
                . ' ON ( {$idColumn} = seen.id ) WHERE {$value}' => self::RUNTIME_CHECKED,
        ],
        '202-config/Setup/TrafficSourceOwners.php' => [
            'no user_id tie | 202_ppc_networks | pn.ppc_network_id = pa.ppc_network_id' => self::OWNERSHIP_REPORT,
        ],
        '202-config/Update/SubidBatch.php' => [
            'no user_id tie | 202_conversion_logs | cl.click_id = c.click_id AND cl.deleted = 0' => self::SAME_CLICK_CONVERSIONS,
            'no user_id tie | 202_conversion_logs | cl.click_id = c.click_id AND cl.deleted = 0 #2' => self::SAME_CLICK_CONVERSIONS,
            'no user_id tie | 202_conversion_logs | cl.click_id = c.click_id AND cl.deleted = 0 #3' => self::SAME_CLICK_CONVERSIONS,
        ],
        '202-config/functions-auth.php' => [
            'comma join | 202_users | SELECT * FROM 202_auth_keys `2a` , 202_users `2u` WHERE `2a`.expires > UNIX_TIMESTAMP' => self::AUTH_KEY,
        ],
        '202-config/functions-ui-overview.php' => [
            'condition built at runtime | 202_dataengine | {$scope}'
                . ' AND d.click_time >= ? AND d.click_time <= ?' => self::RUNTIME_CHECKED,
            'table built at runtime | $lookup | AS seen STRAIGHT_JOIN {$lookup}'
                . ' ON ( {$idColumn} = seen.id ) ORDER BY' => self::RUNTIME_CHECKED,
        ],
        '202-config/functions-upgrade.php' => [
            'no user_id tie | 202_conversion_logs | transaction_id IS NOT NULL' => self::UPGRADE,
            'subquery without a WHERE | 202_users_pref | 202_users_pref' => self::UPGRADE,
            'no user_id tie | 202_users | CAST ( p.`install_hash` AS BINARY ) = CAST ( o.`install_hash` AS BINARY )'
                . ' AND p.`user_id` <> o.`user_id`' => self::UPGRADE . '; it pairs each granting account with the'
                . ' Publishers of its install, the credit paid 1.9.56 and 1.9.80 gave',
        ],
        '202-config/migrations/run_ltv_backfill.php' => [
            'no user_id tie | 202_revenue_events | re.conv_id = cl.conv_id' => self::UPGRADE,
        ],
        'api/v3/Apps/Android/InstallIntake.php' => [
            'no user_id tie | 202_app_registrations | r.registration_id = i.registration_id' => self::INSTALL_REGISTRATION,
            'no user_id tie | 202_app_installs | click_id = ? AND match_state = \'attributed\' AND install_row_id <> ?' => self::CLICK_DUPLICATES,
            'no user_id tie | 202_conversion_logs | click_id = ? AND dedupe_key = \'install\'' => self::CLICK_DUPLICATES,
        ],
        'api/v3/Apps/Android/Integrity/IntegrityVerifier.php' => [
            'no user_id tie | 202_app_registrations | r.registration_id = i.registration_id' => self::INSTALL_REGISTRATION,
            'no user_id tie | 202_app_registrations | r.registration_id = i.registration_id #2' => self::INSTALL_REGISTRATION,
        ],
        'api/v3/Apps/Android/Integrity/UnverifiableInstalls.php' => [
            'no user_id tie | 202_app_registrations | r.registration_id = 202_app_installs.registration_id' => self::INSTALL_REGISTRATION,
        ],
        'api/v3/Apps/Android/LockedInstall.php' => [
            'no user_id tie | 202_app_registrations | r.registration_id = i.registration_id' => self::INSTALL_REGISTRATION,
        ],
        'api/v3/Apps/Android/OrphanedPendingClicks.php' => [
            'no user_id tie | 202_app_registrations | r.registration_id = 202_app_installs.registration_id' => self::INSTALL_REGISTRATION,
        ],
        'api/v3/Apps/Android/PendingClickSettler.php' => [
            'no user_id tie | 202_app_registrations | r.registration_id = i.registration_id' => self::INSTALL_REGISTRATION,
        ],
        'api/v3/Controllers/CapabilitiesController.php' => [
            'no user_id tie | 202_users | o.install_hash = u.install_hash AND o.user_deleted != 1 AND o.user_active = 1 AND o.p202_customer_api_key IS NOT NULL AND o.p202_customer_api_key != \'\'' => self::INSTALL_LICENCE_KEY,
        ],
        'api/v3/Controllers/AppNotificationsController.php' => [
            'no user_id tie | 202_goal_outcomes | o.outcome_id = ac.outcome_id' => self::OUTCOME_BY_ID,
            'no user_id tie | 202_goals | g.goal_id = o.goal_id' => self::OUTCOME_GOAL,
        ],
        'api/v3/Controllers/AppPostbacksController.php' => [
            'subquery with runtime text before its WHERE | 202_app_postbacks | $trusted' => self::POSTBACK_FIRST_COPY,
            'condition built at runtime | 202_app_postbacks | {$whereSql}' => self::POSTBACK_TOTALS,
        ],
        'api/v3/Controllers/ReportsController.php' => [
            'subquery table built at runtime | {$shown->table()} | AS source_click_id FROM {{$shown->table()}} de {{$shown->sourceJoin(\'de\')}} {$joins} WHERE {$filter} ) report INNER JOIN {{$stored->table()}}' =>
                self::SHOWN_ROWS . '; the WHERE is geo()\'s, scoped `de.user_id = ?`',
            'table built at runtime | {$stored->table()} | report INNER JOIN {{$stored->table()}} de ON de.click_id = report.source_click_id AND' =>
                'geoObservations(): 202_dataengine by its stored name, tied `de.user_id = report.user_id`',
            'subquery table built at runtime | {$shown->table()} | . leads FROM {{$shown->table()}} de {$whereClause} ) , parts AS ( SELECT ld.'
                => self::SHOWN_ROWS . '; the first-order CTE uses filtered(), which binds de.user_id before adding the report filters',
            'subquery with runtime text before its WHERE | 202_conversion_logs | {$shown->outcomeJoin(\'l.click_id\', \'l.user_id\')}'
                => 'Platform Claims reads the account\'s own ledger rows (l.user_id bound to the account) and joins them to the report row by click and account; the runtime join is tied to l.user_id.',
            'no table after JOIN | ? | INNER JOIN' => self::JOIN_REWRITE,
            'subquery table built at runtime | $clicks | {implode(\', \', array_map(static fn (string $sum, string $column): string'
                . ' => "$sum AS $column", $sums, array_keys($sums)))} {$others} FROM {$clicks} {implode("\\n ", $joins)} {$rest}'
                . ' GROUP BY {implode(…' => self::GROUP_LEAVES,
            'subquery table built at runtime | {$shown->table()} | cost {($ledger?->currencies?->columns() ?? \'\')} FROM'
                . ' {{$shown->table()}} de {{$ledger?->join}} {$rest} ) de' => self::SUMMED_CLICKS,
            'no table after JOIN | ? | STRAIGHT_JOIN' => self::JOIN_ORDER,
            'no table after JOIN | ? | LEFT JOIN' => self::JOIN_REWRITE,
            'no table after JOIN | ? | INNER JOIN #2' => self::JOIN_REWRITE,
            'no table after JOIN | ? | LEFT JOIN #2' => self::JOIN_REWRITE,
            'table built at runtime | {$bd[\'table\']} | INNER JOIN {{$bd[\'table\']}} ref ON {$on}' => self::RUNTIME_CHECKED,
            'no user_id tie | 202_users | ref.user_id = cp.publisher_user_id' => self::PUBLISHER_CREDIT,
            'table built at runtime | {$lv[\'table\']} | {{$ledger?->join}} LEFT JOIN {{$lv[\'table\']}} ref'
                . ' ON de.{{$lv[\'id\']}} = ref.{{$lv[\'id\']}} {$countryJoin}' => self::GEO_LOCATIONS,
            'subquery table built at runtime | {$shown->table()} | AS lag_seconds FROM {{$shown->table()}} de'
                . ' {{$shown->logs(\'INNER\', \'cl\')}} AND cl.reverses_conv_id IS NULL WHERE {implode(\' AND \', $where)}' => self::WASTE_DELAY,
        ],
        'tracking202/Report/ReportPrefsStore.php' => [
            'condition built at runtime | 202_dataengine | {$scope} AND `2st`.click_time >= ? '
                . 'AND `2st`.click_time <= ? AND `2st`.{$column} IN ( {$marks} )' => self::DATA_SCOPE,
        ],
        'tracking202/Report/RotatorBreakdown.php' => [
            'subquery with runtime text before its WHERE | 202_clicks | $cost->join()' =>
                'its WHERE begins `c.user_id = ?` and the window, and the Show filter only appends AND conditions'
                . self::CLICK_ROW_COST . '; $shown->columnJoin() is ShowRows\'s, tied to the click\'s own account'
                . '; counted.user_id is tied to the rotator\'s owner; RotatorBreakdownIntegrationTest checks foreign IDs',
        ],
        'tracking202/ajax/click_history.php' => [
            'no user_id tie | 202_conversion_logs | cvl.click_id = `2c`.click_id' => self::SAME_CLICK_CONVERSIONS,
        ],
        'tracking202/ajax/ltv_products.php' => [
            'no user_id tie | 202_revenue_events | re.event_id = li.event_id' => self::EVENT_LINES,
        ],
        'tracking202/redirect/off.php' => [
            'no user_id tie | 202_clicks | `2c`.click_id = `2cr`.click_id' => self::OFFER_CLICK,
        ],
    ];

    /** @var array<string, true>|null */
    private static ?array $tables = null;

    /** @var array<string, list<array{line: int, key: string}>>|null */
    private static ?array $tree = null;

    /** @return array<string, true> lower-case name => true, for every table definition with a user_id column */
    public static function accountTables(): array
    {
        if (self::$tables !== null) {
            return self::$tables;
        }
        $root = dirname(__DIR__, 2);
        $tables = [];
        $files = glob($root . '/202-config/Database/Tables/*Tables.php');
        if ($files === false || $files === []) {
            throw new \RuntimeException('no table definitions under 202-config/Database/Tables');
        }
        foreach ($files as $file) {
            $class = 'Prosper202\\Database\\Tables\\' . basename($file, '.php');
            foreach ($class::getDefinitions() as $definition) {
                if (preg_match('/^\s*`user_id`\s/m', $definition->createStatement) === 1) {
                    $tables[strtolower($definition->tableName)] = true;
                }
            }
        }

        return self::$tables = $tables;
    }

    /**
     * Every finding that is not a tie, for one PHP source, in source order.
     *
     * @return list<array{line: int, kind: string, table: string, detail: string, key: string}>
     */
    public static function scan(string $source): array
    {
        $chains = SqlJoinScan::chains($source);
        $out = [];
        foreach ($chains as $i => $chain) {
            foreach (SqlJoinScan::findings($chain['text'], $chain['holes'], self::accountTables()) as $f) {
                if ($f['kind'] === 'tied' && ($f['open'] ?? false) && isset($chains[$i + 1])) {
                    // The condition ran to the end of its string: an OR the
                    // next string starts with widens it.
                    $next = SqlJoinScan::sqlTokens($chains[$i + 1]['text'], $chains[$i + 1]['holes']);
                    if ($next !== [] && in_array($next[0]['u'], ['OR', 'XOR', '||'], true)) {
                        $f['kind'] = 'OR appended by the next string';
                    }
                }
                if ($f['kind'] === 'tied') {
                    continue;
                }
                $out[] = [
                    'line' => $chain['line'],
                    'kind' => $f['kind'],
                    'table' => $f['table'],
                    'detail' => $f['detail'],
                    'key' => $f['kind'] . ' | ' . $f['table'] . ' | ' . $f['detail'],
                ];
            }
        }

        return $out;
    }

    /** @return array<string, list<array{line: int, key: string}>> repo-relative file => its findings */
    public static function treeFindings(): array
    {
        if (self::$tree !== null) {
            return self::$tree;
        }
        $root = dirname(__DIR__, 2);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            \Tests\Support\SourceScan::tree($root),
            static fn (\SplFileInfo $f): bool => !in_array($f->getFilename(), self::PRUNED, true)
        ));
        $files = [];
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
        sort($files);
        $out = [];
        foreach ($files as $path) {
            foreach (self::SKIPPED_FILES as $skipped) {
                if (str_starts_with($path, $skipped)) {
                    continue 2;
                }
            }
            $source = file_get_contents($root . '/' . $path);
            if ($source === false) {
                throw new \RuntimeException("Could not read $path");
            }
            if (stripos($source, 'join') === false && stripos($source, 'from') === false && stripos($source, 'update') === false) {
                continue;
            }
            // The same text twice in a file is two sites: the second is
            // keyed "… #2", so a new copy of an allowlisted join is new.
            $seen = [];
            foreach (self::scan($source) as $f) {
                $n = $seen[$f['key']] = ($seen[$f['key']] ?? 0) + 1;
                $out[$path][] = ['line' => $f['line'], 'key' => $f['key'] . ($n > 1 ? " #$n" : '')];
            }
        }

        return self::$tree = $out;
    }

    public function testTheAccountTablesComeFromTheSchema(): void
    {
        $tables = self::accountTables();
        foreach (['202_aff_campaigns', '202_aff_networks', '202_ppc_networks', '202_ppc_accounts', '202_landing_pages', '202_text_ads', '202_rotators', '202_trackers', '202_clicks', '202_conversion_logs', '202_customers'] as $table) {
            self::assertArrayHasKey($table, $tables, "$table has a user_id column");
        }
        foreach (['202_clicks_advance', '202_keywords', '202_locations_country', '202_rotator_rules'] as $table) {
            self::assertArrayNotHasKey($table, $tables, "$table has no user_id column");
        }
        self::assertGreaterThan(60, count($tables));
    }

    public function testEveryReadOfAnAccountTableFromAnotherRowIsTiedToItsAccount(): void
    {
        $unexpected = [];
        foreach (self::treeFindings() as $file => $findings) {
            foreach ($findings as $f) {
                if (!isset(self::HARMLESS[$file][$f['key']])) {
                    $unexpected[] = "  $file:{$f['line']}  {$f['key']}";
                }
            }
        }
        self::assertSame([], $unexpected, sprintf(
            "These reads join a table that belongs to an account without tying it to the row's account:\n%s\n"
            . "A row can name another account's record by id (nothing stopped a write naming one before 229df10),\n"
            . "so add `AND ref.user_id = row.user_id` (or `= ?` with the account) to the ON clause, as\n"
            . "ReportsController::dimensionJoin() does: such a row then reads as naming nothing and is still counted.\n"
            . 'If the read cannot cross accounts, or the scan cannot read it, list it in HARMLESS with the reason.',
            implode("\n", $unexpected)
        ));
    }

    public function testEveryAllowlistedSiteStillExists(): void
    {
        $tree = self::treeFindings();
        $stale = [];
        foreach (self::HARMLESS as $file => $keys) {
            $present = array_column($tree[$file] ?? [], 'key');
            foreach (array_keys($keys) as $key) {
                if (!in_array($key, $present, true)) {
                    $stale[] = "  HARMLESS: $file  $key";
                }
            }
        }
        self::assertSame([], $stale, "These entries match no site any more — remove them:\n" . implode("\n", $stale));
    }

    /**
     * The joins built at runtime (allowlisted above as unreadable) are run
     * here: every dimension's SQL, scanned as the database receives it.
     */
    public function testRuntimeBuiltSqlIsTied(): void
    {
        $checked = 0;
        $reports = new \ReflectionClass(\Api\V3\Controllers\ReportsController::class);
        $join = $reports->getMethod('dimensionJoin');
        foreach (array_keys($reports->getConstant('BREAKDOWNS')) as $dimension) {
            $sql = 'SELECT 1 FROM 202_dataengine de ' . $join->invoke(null, $dimension) . ' WHERE de.user_id = ?';
            if ($dimension === 'publisher') {
                // PUBLISHER_CREDIT: the one join onto a user who is not the click's account.
                self::assertSame(
                    [['no user_id tie', '202_users', 'ref.user_id = cp.publisher_user_id']],
                    array_map(
                        static fn (array $f): array => [$f['kind'], $f['table'], $f['detail']],
                        SqlJoinScan::findings($sql, [], self::accountTables())
                    )
                );
                continue;
            }
            $checked += $this->assertTied($sql, "ReportsController::dimensionJoin('$dimension')");
            $by = 'de.user_id, de.' . $reports->getConstant('BREAKDOWNS')[$dimension]['de_id'];
            $summed = $reports->getMethod('summedClicks')
                ->invoke(null, null, \Prosper202\DataEngine\ShowRows::plain(), "WHERE de.user_id = ? GROUP BY $by", "$by,");
            $checked += $this->assertTied(
                "SELECT 1 FROM $summed " . $join->invoke(null, $dimension),
                "ReportsController::summedClicks() by '$dimension'"
            );
        }
        $checked += $this->assertTied(
            'SELECT 1 FROM 202_dataengine de ' . \Api\V3\Support\ReportDimension::variable('var:x', [1])->join . ' WHERE de.user_id = ?',
            'ReportDimension::variable()'
        );
        foreach (\Prosper202\Report\MysqlReportRepository::dimensions() as $dimension) {
            $sql = 'SELECT 1 FROM 202_dataengine de ' . \Prosper202\Report\MysqlReportRepository::dimensionJoin($dimension) . ' WHERE de.user_id = ?';
            $checked += $this->assertTied($sql, "MysqlReportRepository::dimensionJoin('$dimension')");
        }
        foreach (\Prosper202\Attribution\AttributionReports::dimensions() as $dimension) {
            [, , $joins] = \Prosper202\Attribution\AttributionReports::dimensionSql($dimension, 'c.click_time', 'UTC');
            $checked += $this->assertTied("SELECT 1 FROM 202_clicks c $joins WHERE c.user_id = ?", "AttributionReports::dimensionSql('$dimension')");
            $name = \Prosper202\Attribution\AttributionReports::nameSql($dimension, 7);
            $checked += $this->assertTied("SELECT $name FROM (SELECT 1 AS k, 1 AS named) g", "AttributionReports::nameSql('$dimension')");
        }
        $paybackClass = \Prosper202\Ltv\Payback\PaybackMeasures::class;
        $payback = new \ReflectionMethod($paybackClass, 'source');
        $measures = (new \ReflectionClass($paybackClass))->newInstanceWithoutConstructor();
        foreach ($paybackClass::SOURCES as $dimension) {
            [$joins] = $payback->invoke($measures, $dimension);
            $sql = "SELECT 1 FROM 202_customers c $joins WHERE c.user_id = ?";
            $checked += $this->assertTied($sql, "PaybackMeasures::source('$dimension')");
        }
        $currencies = (new \ReflectionClass(\Prosper202\Ltv\LtvCurrencies::class));
        foreach ([false, true] as $mixed) {
            $cur = $currencies->newInstanceWithoutConstructor();
            $currencies->getConstructor()->invoke($cur, new \Prosper202\Database\Connection(new \Tests\Support\FakeMysqliConnection()), 7, 'EUR', ['EUR'], $mixed);
            $from = $cur->customers('cu');
            self::assertStringContainsString($mixed ? 'WHERE cx.user_id = 7) cu' : '202_customers cu', $from);
            $this->assertTied("SELECT 1 FROM 202_companies co LEFT JOIN $from ON cu.company_id = co.company_id AND cu.user_id = co.user_id WHERE co.user_id = ?", 'LtvCurrencies::customers()');
        }
        $cohorts = new \ReflectionMethod(\Prosper202\Ltv\Cohort\CohortMeasures::class, 'source');
        $measures = (new \ReflectionClass(\Prosper202\Ltv\Cohort\CohortMeasures::class))->newInstanceWithoutConstructor();
        foreach (\Prosper202\Ltv\Cohort\CohortMeasures::SOURCES as $dimension) {
            [$joins] = $cohorts->invoke($measures, $dimension, 7);
            $checked += $this->assertTied("SELECT 1 FROM 202_customers cu $joins WHERE cu.user_id = ?", "CohortMeasures::source('$dimension')");
        }
        self::assertGreaterThanOrEqual(23, $checked, 'the account dimensions of all five builders were read');

        // The Overview's lists drawn from the clicks: every lookup they join
        // must be install-wide; only the grouped click subquery reads an account table.
        require_once dirname(__DIR__, 2) . '/202-config/functions-ui-overview.php';
        $lists = 0;
        foreach (array_keys(P202_OVERVIEW_SEEN_LISTS) as $name) {
            foreach ([false, true] as $everyAccount) {
                $sql = p202_overview_seen_list_sql($name, $everyAccount);
                $scope = $everyAccount ? 'd.user_id != 0' : 'd.user_id = ?';
                self::assertStringContainsString($scope, $sql);
                // The explicit all-account scope is intentional; check its other reads as a tenant scope.
                $scanned = $everyAccount ? str_replace($scope, 'd.user_id = ?', $sql) : $sql;
                self::assertSame(
                    1,
                    $this->assertTied($scanned, "p202_overview_seen_list_sql('$name')"),
                    'only the scoped click subquery reads an account-owned table'
                );
                self::assertStringContainsString(' STRAIGHT_JOIN ', $sql, "p202_overview_seen_list_sql('$name') was read");
                $lists++;
            }
        }
        self::assertGreaterThanOrEqual(8, $lists, 'every seen list was read');

        // Setup › Redirectors' suggestions, read the same way: the account's
        // grouped report rows, then lookups no account owns.
        $suggested = 0;
        foreach (\Prosper202\Rotator\SeenValues::types() as $type) {
            $sql = \Prosper202\Rotator\SeenValues::sql($type, 20);
            self::assertStringContainsString('d.user_id = ?', $sql);
            self::assertSame(
                1,
                $this->assertTied($sql, "SeenValues::sql('$type')"),
                'only the scoped click subquery reads an account-owned table'
            );
            $suggested++;
        }
        self::assertGreaterThanOrEqual(11, $suggested, 'every suggested type was read');
    }

    public function testOfferSaleRuntimeQueriesAreTied(): void
    {
        foreach (['cl', 'sale'] as $alias) {
            $sql = "SELECT 1 FROM 202_conversion_logs $alias WHERE " . OfferSaleSql::original($alias);
            self::assertSame(5, $this->assertTied($sql, "OfferSaleSql::original('$alias')"));
        }

        $db = new FakeMysqliConnection();
        $conn = new Connection($db);
        $pools = new MysqlOfferPoolRepository($conn);
        (new \ReflectionMethod($pools, 'history'))->invoke($pools, 7, 42, 0, 1_700_000_000, 1_699_999_999);
        (new \ReflectionMethod($pools, 'sales'))->invoke($pools, 7, 1_700_000_000, [], 1_699_999_999);
        (new \ReflectionMethod($pools, 'transitions'))->invoke($pools, 7, [8], 1_699_999_999);
        self::assertStringContainsString('re.user_id = candidates.user_id', $db->preparedSql[0]);

        $recommendations = new MysqlRecommendationRepository($conn);
        $recommendations->stampRecommendationConversions(7);
        $recommendations->rebuildTransitions(7, 1_700_000_000);
        (new \ReflectionMethod($recommendations, 'convertedCampaigns'))->invoke($recommendations, 7, 42);
        (new \ReflectionMethod($recommendations, 'campaignBaselines'))->invoke($recommendations, 7, [1]);
        (new \ReflectionMethod($recommendations, 'topAccountCampaign'))->invoke($recommendations, 7, [], 1_700_000_000);

        $queries = array_filter($db->preparedSql, static fn (string $sql): bool => str_contains($sql, 'carry.source'));
        self::assertCount(9, $queries, 'every recommendation query that uses the original sale was read');
        foreach ($queries as $index => $sql) {
            self::assertGreaterThan(0, $this->assertTied($sql, "offer sale query $index"));
        }
    }

    public function testReportAggregationKeepsTheCallersScopeBeforeLabelJoins(): void
    {
        foreach (['2st', '2c'] as $alias) {
            $where = ' WHERE 2st.user_id = ? AND 2st.click_time >= ? AND 2st.click_time <= ?';
            $source = \Prosper202\DataEngine\ReportAggregation::byDimensions(
                '2st',
                ['user_id', 'aff_campaign_id'],
                $where,
                resultAlias: $alias
            );
            $sql = "SELECT $alias.clicks" . $source . ' LEFT JOIN 202_aff_campaigns ac'
                . " ON ac.aff_campaign_id=$alias.aff_campaign_id AND ac.user_id=$alias.user_id";
            self::assertStringContainsString($where . ' GROUP BY', $sql);
            self::assertGreaterThan(0, $this->assertTied($sql, $alias));
        }
        $where = ' WHERE 2st.user_id = ? AND 2st.click_time >= ? AND 2st.click_time <= ?';
        $source = \Prosper202\DataEngine\ReportAggregation::byHour($where, 'Asia/Kolkata');
        self::assertStringContainsString($where . ') AS 2st', $source);
        self::assertGreaterThan(
            0,
            $this->assertTied('SELECT clicks' . $source, 'fractional timezone fallback')
        );
    }

    /** @return int how many account-table reads the SQL holds, all tied */
    private function assertTied(string $sql, string $label): int
    {
        $findings = SqlJoinScan::findings($sql, [], self::accountTables());
        foreach ($findings as $f) {
            self::assertSame('tied', $f['kind'], "$label: {$f['table']} — {$f['detail']}");
        }

        return count($findings);
    }

    /**
     * Each spelling the scan claims to read, planted untied (it must be
     * reported) and tied (it must not), and each it refuses.
     *
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function spellings(): array
    {
        $j = 'LEFT JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = c.aff_campaign_id';
        $tie = ' AND ac.user_id = c.user_id';
        $none = [];
        $untied = ['no user_id tie'];

        return [
            'single-quoted' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c $j';", $untied],
            'single-quoted, tied' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c $j$tie';", $none],
            'tie reversed' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c $j AND c.user_id = ac.user_id';", $none],
            'double-quoted with interpolation' => ["<?php \$s = \"SELECT 1 FROM 202_clicks c $j WHERE c.click_id = {\$id}\";", $untied],
            'tied to an interpolated user id' => ["<?php \$s = \"SELECT 1 FROM 202_clicks c $j AND ac.user_id = '{\$mysql['user_id']}'\";", $none],
            'tied to a bound value' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c $j AND ac.user_id = ?';", $none],
            'tied to a value not named as a user' => ["<?php \$s = \"SELECT 1 FROM 202_clicks c $j AND ac.user_id = {\$other}\";", $untied],
            'tied to itself' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c $j AND ac.user_id = ac.user_id';", $untied],
            'tie not exact' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c $j AND ac.user_id = c.user_id + 0';", $untied],
            'tie as IN' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c $j AND ac.user_id IN (1, 2)';", $untied],
            'heredoc' => ["<?php \$s = <<<SQL\nSELECT 1\nFROM 202_clicks c\n$j\nSQL;\n", $untied],
            'heredoc, tied' => ["<?php \$s = <<<SQL\nSELECT 1\nFROM 202_clicks c\n$j\n  AND ac.user_id = {\$userId}\nSQL;\n", $none],
            'nowdoc' => ["<?php \$s = <<<'SQL'\nSELECT 1 FROM 202_clicks c $j\nSQL;\n", $untied],
            'concatenated' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c ' . self::COLS . ' $j' . \"\\n\";", $untied],
            'concatenated tie' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c $j' . ' AND ac.user_id = ' . (int) \$userId;", $none],
            'multi-line' => ["<?php \$s = 'SELECT 1\n  FROM 202_clicks c\n  LEFT JOIN 202_aff_campaigns ac\n    ON ac.aff_campaign_id = c.aff_campaign_id\n  WHERE 1';", $untied],
            'lower case' => ["<?php \$s = 'select 1 from 202_clicks c left join 202_aff_campaigns ac on ac.aff_campaign_id = c.aff_campaign_id';", $untied],
            'INNER JOIN' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c INNER JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = c.aff_campaign_id';", $untied],
            'plain JOIN' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = c.aff_campaign_id';", $untied],
            'LEFT OUTER JOIN' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c LEFT OUTER JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = c.aff_campaign_id';", $untied],
            'RIGHT JOIN' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c RIGHT JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = c.aff_campaign_id';", $untied],
            'STRAIGHT_JOIN' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c STRAIGHT_JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = c.aff_campaign_id';", $untied],
            'AS alias' => ["<?php \$s = 'SELECT 1 FROM 202_clicks AS c2 LEFT JOIN 202_aff_campaigns AS ac2 ON (c2.aff_campaign_id = ac2.aff_campaign_id)';", $untied],
            'AS alias, tied' => ["<?php \$s = 'SELECT 1 FROM 202_clicks AS c2 LEFT JOIN 202_aff_campaigns AS ac2 ON (c2.aff_campaign_id = ac2.aff_campaign_id AND ac2.user_id = c2.user_id)';", $none],
            'a digit-led alias (the legacy 2c)' => ["<?php \$s = 'SELECT 1 FROM 202_clicks 2c LEFT JOIN 202_aff_campaigns 2ac ON (2c.aff_campaign_id = 2ac.aff_campaign_id)';", $untied],
            'a digit-led alias, tied' => ["<?php \$s = 'SELECT 1 FROM 202_clicks 2c LEFT JOIN 202_aff_campaigns 2ac ON (2c.aff_campaign_id = 2ac.aff_campaign_id AND 2ac.user_id = 2c.user_id)';", $none],
            'no alias' => ["<?php \$s = 'SELECT 1 FROM 202_clicks LEFT JOIN 202_aff_campaigns ON 202_aff_campaigns.aff_campaign_id = 202_clicks.aff_campaign_id';", $untied],
            'no alias, tied' => ["<?php \$s = 'SELECT 1 FROM 202_clicks LEFT JOIN 202_aff_campaigns ON 202_aff_campaigns.aff_campaign_id = 202_clicks.aff_campaign_id AND 202_aff_campaigns.user_id = 202_clicks.user_id';", $none],
            'backticks' => ["<?php \$s = 'SELECT 1 FROM `202_clicks` AS `c` LEFT JOIN `202_aff_campaigns` AS `ac` ON (`ac`.`aff_campaign_id` = `c`.`aff_campaign_id`)';", $untied],
            'backticks, tied' => ["<?php \$s = 'SELECT 1 FROM `202_clicks` AS `c` LEFT JOIN `202_aff_campaigns` AS `ac` ON (`ac`.`aff_campaign_id` = `c`.`aff_campaign_id` AND `ac`.`user_id` = `c`.`user_id`)';", $none],
            'index hint' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c LEFT JOIN 202_aff_campaigns ac USE INDEX (user_id) ON ac.aff_campaign_id = c.aff_campaign_id';", $untied],
            'tied in the WHERE' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = c.aff_campaign_id WHERE ac.user_id = ? AND c.click_id = ?';", $none],
            'WHERE with an OR' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = c.aff_campaign_id WHERE ac.user_id = ? OR c.click_id = ?';", $untied],
            'USING' => ["<?php \$s = 'SELECT 1 FROM 202_trackers LEFT JOIN 202_aff_campaigns USING (aff_campaign_id)';", ['USING without user_id']],
            'USING, tied' => ["<?php \$s = 'SELECT 1 FROM 202_trackers LEFT JOIN 202_aff_campaigns USING (aff_campaign_id, user_id)';", $none],
            'sprintf, tied' => ["<?php \$s = sprintf('SELECT 1 FROM 202_clicks c $j AND ac.user_id = %d', \$userId);", $none],
            'sprintf, positional, tied' => ["<?php \$s = sprintf('SELECT %1\$s FROM 202_clicks c $j AND ac.user_id = %2\$d', \$cols, \$userId);", $none],
            'sprintf, not a user' => ["<?php \$s = sprintf('SELECT 1 FROM 202_clicks c $j AND ac.user_id = %d', \$campaignId);", $untied],
            'comma join' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c, 202_aff_campaigns ac WHERE ac.aff_campaign_id = c.aff_campaign_id';", ['comma join']],
            'IN subquery' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c WHERE c.aff_campaign_id IN (SELECT aff_campaign_id FROM 202_aff_campaigns WHERE aff_network_id = 3)';", $untied],
            'IN subquery, tied' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c WHERE c.aff_campaign_id IN (SELECT aff_campaign_id FROM 202_aff_campaigns WHERE user_id = ? AND aff_network_id = 3)';", $none],
            'correlated subquery' => ["<?php \$s = 'SELECT (SELECT ac.aff_campaign_name FROM 202_aff_campaigns ac WHERE ac.aff_campaign_id = c.aff_campaign_id) FROM 202_clicks c';", $untied],
            'correlated subquery, tied' => ["<?php \$s = 'SELECT (SELECT ac.aff_campaign_name FROM 202_aff_campaigns ac WHERE ac.aff_campaign_id = c.aff_campaign_id AND ac.user_id = c.user_id) FROM 202_clicks c';", $none],
            'derived table' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c JOIN (SELECT aff_campaign_id FROM 202_aff_campaigns GROUP BY aff_campaign_id) d ON d.aff_campaign_id = c.aff_campaign_id';", ['subquery without a WHERE']],
            'multi-table UPDATE' => ["<?php \$s = 'UPDATE 202_clicks c, 202_aff_campaigns ac SET c.click_payout = ac.aff_campaign_payout WHERE ac.aff_campaign_id = c.aff_campaign_id';", ['comma join']],
            'UPDATE JOIN' => ["<?php \$s = 'UPDATE 202_clicks c JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = c.aff_campaign_id SET c.click_payout = ac.aff_campaign_payout';", $untied],
            'a table built at runtime' => ["<?php \$s = \"SELECT 1 FROM 202_clicks c LEFT JOIN {\$table} ac ON ac.id = c.x\";", ['table built at runtime']],
            'a quoted table built at runtime' => ["<?php \$s = \"SELECT 1 FROM 202_clicks c LEFT JOIN `\$table` ac ON ac.id = c.x\";", ['table built at runtime']],
            'a name finished at runtime' => ["<?php \$s = \"SELECT 1 FROM 202_clicks c LEFT JOIN 202_{\$type} ac ON ac.id = c.x\";", ['table built at runtime']],
            'a name that cannot be an account table' => ["<?php \$s = \"SELECT 1 FROM 202_clicks_tracking ct JOIN 202_tracking_{\$c} t ON t.id = ct.x\";", $none],
            'an alias built at runtime' => ["<?php \$s = \"SELECT 1 FROM 202_clicks c LEFT JOIN 202_aff_campaigns {\$a} ON {\$a}.aff_campaign_id = c.x\";", ['alias built at runtime']],
            'a condition built at runtime' => ["<?php \$s = \"SELECT 1 FROM 202_clicks c $j{\$more}\";", ['condition built at runtime']],
            'a runtime part beside the tie' => ["<?php \$s = \"SELECT 1 FROM 202_clicks c $j$tie {\$more}\";", ['condition built at runtime']],
            'the next clause named' => ["<?php \$s = \"SELECT 1 FROM 202_clicks c $j$tie {\$whereClause}\";", $none],
            'an OR at the top' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c $j$tie OR 1 = 1';", ['OR at the top of the condition']],
            'an OR around the tie' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c LEFT JOIN 202_aff_campaigns ac ON (ac.aff_campaign_id = c.x OR ac.user_id = c.user_id)';", ['OR at the top of the condition']],
            'LEFT( does not end the condition' => ["<?php \$s = \"SELECT 1 FROM 202_clicks c $j$tie AND LEFT(ac.n, 1) = 'a' OR 1\";", ['OR at the top of the condition']],
            'an OR the next string appends' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c $j$tie';\n\$s .= ' OR 1 = 1';", ['OR appended by the next string']],
            'NATURAL JOIN' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c NATURAL JOIN 202_aff_campaigns';", ['NATURAL join']],
            'no ON' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c CROSS JOIN 202_aff_campaigns ac WHERE 1';", ['no ON clause']],
            'JOIN with nothing after it' => ["<?php \$s = str_replace('INNER JOIN', 'LEFT JOIN', \$sql);", ['no table after JOIN', 'no table after JOIN']],
            'a subquery WHERE built at runtime' => ["<?php \$s = \"SELECT 1 FROM 202_clicks c WHERE c.x IN (SELECT aff_campaign_id FROM 202_aff_campaigns WHERE {\$scope})\";", ['condition built at runtime']],
            'a commented-out tie (--)' => ["<?php \$s = \"SELECT 1 FROM 202_clicks c $j -- AND ac.user_id = c.user_id\n WHERE 1\";", $untied],
            'a commented-out tie (/* */)' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c $j /* AND ac.user_id = c.user_id */';", $untied],
            'not an account table' => ["<?php \$s = 'SELECT 1 FROM 202_clicks c LEFT JOIN 202_keywords k ON k.keyword_id = c.keyword_id';", $none],
            'an array key is not SQL' => ["<?php \$a = ['join' => 1, \$b['join']];", $none],
            'a literal \\x01 is text, not a hole' => ["<?php \$r = \"\\x01(\" . \$p . \")\\x01i\"; \$s = 'SELECT 1 FROM 202_clicks c $j';", $untied],
            'a literal \\x01 and \\x02 in the SQL' => ["<?php \$s = \"SELECT 1 FROM 202_clicks c $j WHERE c.x = '\\x01\\x02'\";", $untied],
            'a quote between PHP blocks is not a string' => ["<?php if (1) { ?>\"<?php } \$s = 'SELECT 1 FROM 202_clicks c $j';", $untied],
        ];
    }

    /**
     * @dataProvider spellings
     * @param list<string> $kinds
     */
    public function testTheScannerReadsEverySpellingItClaims(string $php, array $kinds): void
    {
        self::assertSame($kinds, array_column(self::scan($php), 'kind'), $php);
    }
}
