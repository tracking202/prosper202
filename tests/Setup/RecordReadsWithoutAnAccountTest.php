<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Tests\Support\AssembledStrings;
use Tests\Support\SourceScan;

/**
 * A tracking check's click and conversion belong to an account nobody has
 * (Prosper202\Setup\TestAccount), so every statement that reads one account's
 * records leaves them out. This holds the rest: each statement that takes
 * clicks, conversions or what is derived from them and queued for them,
 * without comparing user_id with one account in its own text and without
 * being handed the row's key.
 *
 * READS_EVERY_ACCOUNT lists those that read across accounts, and why a test
 * record in them does no harm. SCOPED_WHERE_BUILT lists the files whose
 * WHERE is put together at run time, where this cannot see the account:
 * TrackingCheckServedIntegrationTest compares their answers before and after
 * a check. A statement added to either is a consumer to look at: may it show,
 * send or learn from a test conversion?
 *
 * Not seen: a statement handed a row's key (what chose the key is a read of
 * its own), a string that does not open with the statement's verb, and SQL
 * put together outside one expression.
 */
final class RecordReadsWithoutAnAccountTest extends TestCase
{
    private const RECORDS = '202_clicks\w*|202_conversion_logs|202_dataengine|202_revenue_events|202_customers'
        . '|202_attribution_(?:credits|journeys|journey_meta|rollup)|202_identity_\w+|202_inbound_log'
        . '|202_goal_(?:events|outcomes)|202_notification_pending|202_destination_deliveries';

    private const KEYS = 'click_id|click_id_public|conv_id|reverses_conv_id|customer_id|inbound_id|visitor_key|merge_id'
        . '|notification_id|delivery_id|subject_id|model_id|outcome_id|event_row_id';

    /** file => [statements, why a test record in them does no harm] */
    private const READS_EVERY_ACCOUNT = [
        '202-account/administration.php' => [1, 'the time of a click the operator picks as a retention cut-off'],
        '202-config/Attribution/AttributionWorker.php' => [1, 'the queue of merged visitors, each worked under its own account; a test account is worked as a deleted one'],
        '202-config/Attribution/ConversionBackfill.php' => [2, 'queues old conversions for the worker, which works each under its own account'],
        '202-config/Bridge/PaidConfirmation.php' => [1, 'asks whether a column exists'],
        '202-config/Click/AdClickIdIndex.php' => [2, 'clicks carrying one ad platform id, and the index of them; a test click carries none'],
        '202-config/Click/ClickRetention.php' => [1, 'which accounts have clicks old enough to delete; test clicks are deleted with the rest'],
        '202-config/Click/ClicksRecorded.php' => [1, 'the last click id given out, for the number of clicks this install recorded; a test click took one'],
        '202-config/Click/FirstVisit.php' => [1, 'a conversion row\'s first visit, compared with that row\'s account; a test conversion\'s source is not asked'],
        '202-config/Click/PublisherCredit.php' => [1, 'a subquery of clicks one publisher is credited with; the caller compares the account, and a test link credits nobody'],
        '202-config/Click/PurLinkPaidCarryOver.php' => [2, 'the purlink rows of an old upgrade; a test link has no landing page'],
        '202-config/Click/ReClickBackfill.php' => [2, 'fills a column of old clicks'],
        '202-config/Consent/ConsentState.php' => [1, 'asks whether a column exists'],
        '202-config/Click/RepeatVisitBackfill.php' => [2, 'old repeat visits, each worked out under its own account; a test account\'s are in no other\'s report'],
        '202-config/Conversion/ConversionLog.php' => [1, 'the columns; list() adds the account'],
        '202-config/Conversion/Ledger/CarriedValues.php' => [1, 'the start of a statement; the WHERE added to it names the account'],
        '202-config/Conversion/Ledger/ConfirmedBy.php' => [2, 'asks whether a column exists'],
        '202-config/Conversion/Ledger/ConsentWithheld.php' => [2, 'asks whether a column exists'],
        '202-config/Conversion/Ledger/ExplicitZeroPayout.php' => [1, 'asks whether a column exists'],
        '202-config/Conversion/Ledger/IngestionTime.php' => [1, 'asks whether a column exists'],
        '202-config/Conversion/Ledger/ReversalCap.php' => [1, 'asks whether a column exists'],
        '202-config/Conversion/Ledger/RowCurrency.php' => [1, 'asks whether a column exists'],
        '202-config/Conversion/PostbackAuth/SavedPostbackSchema.php' => [2, 'asks whether a column exists'],
        '202-config/Destinations/DestinationQueue.php' => [3, 'the queue sent from, which destinations have rows due, and whether the queue has a column; a test account has no destination, so nothing of its is queued'],
        '202-config/Edge/EdgeDelivery.php' => [1, 'whether an edge delivery\'s request is still in the inbound log; its note goes with it'],
        '202-config/Edge/EdgeLedger.php' => [1, 'edge ids whose click is deleted, to forget them; a test click has no edge id'],
        '202-config/Identity/IdentityKeys.php' => [1, 'every account\'s keys, each replaced under its own, a test account\'s among them'],
        '202-config/Identity/VisitorWithdrawal.php' => [3, 'withdrawn visitors, each erased under the account the row names'],
        '202-config/Install/InstallCheck.php' => [1, 'the first click of each account; a test account\'s is left out'],
        '202-config/Ltv/Cohort/CohortMeasures.php' => [1, 'an id to split a walk over clicks at; the walk compares the account'],
        '202-config/Ltv/LtvMaintenance.php' => [3, 'which customers and accounts to refresh, each under its own; a test conversion names no customer'],
        '202-config/Ltv/MysqlCustomerCrmRepository.php' => [1, 'erases one person\'s signal wherever it is'],
        '202-config/Ltv/Payback/Learning/PaybackLearningStore.php' => [1, 'accounts of 202_users, which a test account is not in'],
        '202-config/Notifications/NotificationOutbox.php' => [1, 'asks whether a column exists'],
        '202-config/Notifications/NotificationSchema.php' => [3, 'whether its columns exist, and each account\'s own receipt counter; nothing of a test account is queued'],
        '202-config/Notifications/OutboxBacklog.php' => [1, 'the same queue; a caller asking for one account adds it'],
        '202-config/Privacy/AccountRetention.php' => [1, 'the newest conversion id, which is kept whoever owns it'],
        '202-config/Privacy/VisitorPrivacy.php' => [1, 'the accounts with an identity key, each asked for the visitor under its own'],
        '202-config/Referral/EventLedger.php' => [3, 'two highest ids, and conversions joined to 202_users, which a test account is not in'],
        '202-config/Security/PlaceholderSecret.php' => [1, 'which accounts\' identity keys are placeholders'],
        '202-config/class-dataengine.php' => [1, 'the hours to roll up, each for every account'],
        '202-config/functions-tracking202.php' => [2, 'the start of a count and of the page it counts; query() adds the account'],
        '202-config/functions-upgrade.php' => [10, 'upgrade steps over whole tables'],
        '202-config/upgrade.php' => [1, 'the oldest click, to say how long an upgrade takes'],
        '202-cronjobs/attribution-worker.php' => [1, 'the queue of merged visitors, made due again'],
        '202-cronjobs/index.php' => [1, 'empties Spy of old rows'],
        'api/v3/Controllers/AdministrationController.php' => [2, 'the clicks a retention cut-off would delete, test clicks included'],
        'api/v3/Support/ReportFilter.php' => [1, 'a subquery of clicks one publisher is credited with; the report compares the account'],
    ];

    /** @var list<string> */
    private const SCOPED_WHERE_BUILT = [
        '202-config/Attribution/AttributionReports.php',
        '202-config/Attribution/AttributionRollup.php',
        '202-config/Click/ClickDeletion.php',
        '202-config/Click/MysqlClickRepository.php', // keepUnrecordedVerdict(): the one click it is given, by FirstVisit::of()
        '202-config/Click/RepeatVisitOutcomes.php',
        '202-config/Conversion/ConversionLog.php',
        '202-config/Conversion/Ledger/LedgerReportSql.php',
        '202-config/Conversion/Ledger/MysqlConversionLedger.php',
        '202-config/Conversion/Ledger/RevenueCurrencies.php',
        '202-config/Conversion/Ledger/RowCurrency.php',
        '202-config/Conversion/MysqlConversionRepository.php',
        '202-config/DataEngine/ClickCurrencies.php',
        '202-config/DataEngine/ShowRows.php',
        '202-config/Destinations/RefundRate.php',
        '202-config/Goals/MysqlGoalRepository.php',
        '202-config/InboundLog/InboundLog.php',
        '202-config/Ltv/LtvCurrencies.php', // customers(): the account it was made for, in every table of it
        '202-config/Ltv/MysqlCompanyRepository.php',
        '202-config/Ltv/MysqlLtvRepository.php',
        '202-config/Notifications/NotificationOutbox.php', // the queue sent from; a test account has no traffic source, so nothing of its is queued
        '202-config/Report/MysqlReportRepository.php',
        '202-config/Setup/TrafficSourceOwners.php',
        '202-config/Update/CpcUpdate.php',
        '202-config/functions-ui-overview.php',
        '202-config/migrations/run_ltv_backfill.php',
        'api/v3/Apps/Android/InstallReport.php',
        'api/v3/Controllers/ClicksController.php',
        'api/v3/Controllers/ConversionsController.php',
        'api/v3/Controllers/DestinationsController.php',
        'api/v3/Controllers/ReportsController.php',
        'tracking202/Report/ReportPrefsStore.php',
    ];

    public function testEveryReadAcrossAccountsIsListed(): void
    {
        [$every] = self::scan();
        $listed = array_map(static fn (array $entry): int => $entry[0], self::READS_EVERY_ACCOUNT);
        ksort($listed);
        self::assertSame($listed, array_map('count', $every), "Statements reading records of every account:\n" . print_r($every, true));
    }

    public function testEveryFileThatBuildsItsAccountConditionIsListed(): void
    {
        [, $built] = self::scan();
        self::assertSame(self::SCOPED_WHERE_BUILT, array_keys($built), "Statements whose account cannot be read here:\n" . print_r($built, true));
        foreach (self::SCOPED_WHERE_BUILT as $file) {
            self::assertMatchesRegularExpression('/user_id`?\s*(?:=|IN\b)/i', (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file), $file . ' compares no user_id at all');
        }
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function statements(): array
    {
        return [
            'no account' => ['"SELECT COUNT(*) FROM 202_clicks"', 'every'],
            'every account by time' => ['"SELECT click_id FROM `202_clicks` WHERE click_time < " . $before', 'every'],
            'accounts grouped' => ['"SELECT user_id, COUNT(*) FROM 202_conversion_logs GROUP BY user_id"', 'every'],
            'joined on the account only' => ['"SELECT c.click_id FROM 202_clicks c JOIN 202_users u ON u.user_id = c.user_id"', 'every'],
            'one account' => ['"SELECT click_id FROM 202_clicks WHERE user_id = ?"', null],
            'one account, joined into the text' => ['"SELECT click_id FROM 202_clicks" . " WHERE user_id = \'" . $id . "\'"', null],
            'one row by its key' => ['"SELECT click_time FROM 202_clicks WHERE click_id = ?"', null],
            'built' => ['"SELECT SUM(de.leads) FROM 202_dataengine de WHERE " . $where', 'built'],
            'built, whole clause' => ['"SELECT SUM(de.leads) FROM 202_dataengine de $where"', 'built'],
            'a value hole on the left' => ['"SELECT click_id FROM 202_clicks_ad_ids WHERE " . $id . " <> \'\'"', 'every'],
            'an update' => ['"UPDATE 202_conversion_logs SET currency = ?"', 'every'],
            'a delete' => ['"DELETE FROM 202_clicks_spy WHERE click_time < $from"', 'every'],
            'another table' => ['"SELECT * FROM 202_users"', null],
        ];
    }

    /** @dataProvider statements */
    public function testEachShapeIsReadForWhatItIs(string $expression, ?string $kind): void
    {
        $kinds = [];
        foreach (AssembledStrings::of('<?php $sql = ' . $expression . ';') as $string) {
            $kinds[] = self::kind($string['text']);
        }
        self::assertSame([$kind], array_values(array_unique($kinds)));
    }

    /** @return array{0: array<string, list<string>>, 1: array<string, list<string>>} */
    private static function scan(): array
    {
        static $found = null;
        if ($found !== null) {
            return $found;
        }
        $found = [[], []];
        $root = dirname(__DIR__, 2) . '/';
        foreach (SourceScan::phpFiles() as $path => $source) {
            $file = str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
            if (preg_match('#^(?:tests/|202-config/(?:Database/Tables|PHPStan)/)#', $file) === 1) {
                continue;
            }
            foreach (AssembledStrings::of($source) as $string) {
                $kind = self::kind($string['text']);
                if ($kind !== null) {
                    $found[$kind === 'every' ? 0 : 1][$file][] = $string['line'] . ': '
                        . str_replace("\0", '~', substr((string) preg_replace('/\s+/', ' ', $string['text']), 0, 200));
                }
            }
        }
        ksort($found[0]);
        ksort($found[1]);

        return $found;
    }

    /** 'every' for a read across accounts, 'built' for one whose condition is not in the text, null for the rest. */
    private static function kind(string $text): ?string
    {
        $sql = (string) preg_replace('/\s+/', ' ', str_replace('`', '', $text));
        if (preg_match('/^\s*\(?\s*(?:SELECT|WITH|INSERT|REPLACE|UPDATE|DELETE)\b/i', $sql) !== 1
            || preg_match('/\b(?:FROM|JOIN|UPDATE)\s+(?:' . self::RECORDS . ')\b/i', $sql) !== 1
            || preg_match('/user_id\s*(?:=|<=>|IN\s*\()\s*(?:\?|\0|\d|\'|\(|%d)/i', $sql) === 1
            || preg_match('/(?<![a-z_])(?:' . self::KEYS . ')\s*(?:=|IN\s*\()\s*(?:\?|\0|\'|\d)/i', $sql) === 1) {
            return null;
        }
        // A hole where a value stands is a value; any other after the tables may be the condition.
        $from = (string) preg_replace('/^.*?\b(?:FROM|UPDATE)\b/i', '', $sql);
        $from = (string) preg_replace("/\\0\\s*<>/", '', $from);
        $from = (string) preg_replace('/(?:[=<>]|LIMIT|BETWEEN|BETWEEN (?:\?|\0) AND)\s*\'?\0\'?/i', '', (string) preg_replace('/BETWEEN\s*\0\s*AND\s*\0/i', '', $from));

        return str_contains($from, "\0") ? 'built' : 'every';
    }
}
