<?php

declare(strict_types=1);

namespace Tests\DataEngine;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * A report narrowed by `show` reads ShowRows::table(), where a repeat visit's
 * outcomes count on the visitor's real click. One that names 202_dataengine
 * in its own FROM leaves those sales out of show=real while the other reports
 * have them, so every such read is listed here with why it needs none.
 *
 * Not seen: a table name held in a variable or a constant
 * (LedgerClicks::TABLE, the defaults of ReportAggregation).
 */
final class ReportRowsAreReadThroughShowRowsTest extends TestCase
{
    private const DIRECTORIES = ['api/v3/', '202-config/', 'tracking202/', '202-account/', '202-cronjobs/'];

    /** file => [reads, why]. An entry only goes. */
    private const READS = [
        '202-config/Click/RepeatVisitOutcomes.php' => [1, 'whose the clicks just stored are, by click id, whatever is shown'],
        '202-config/Alerts/AccountActivity.php' => [3, 'conversions counted whatever the filter; clicks that are real; today\'s cost of every click'],
        '202-config/Click/FacebookPixelValues.php' => [1, 'what a source\'s outbound clicks earned in a week, over every click, no show'],
        '202-config/Conversion/Ledger/CarriedValues.php' => [1, 'which clicks hold a value from before the ledger, each on its own row'],
        '202-config/Conversion/Ledger/LedgerReportSql.php' => [2, 'one for show=all, one joined through ShowRows::logs()'],
        '202-config/Conversion/Ledger/RevenueCurrencies.php' => [1, 'names the currencies of the account\'s own rows, no show; ClickCurrencies::totals() for the rest'],
        '202-config/Destinations/OpenAiStrategy/AdGroupThemes.php' => [1, 'what the ad groups an account\'s links name brought in, no show'],
        '202-config/Links/WatchedLinks.php' => [
            1,
            'which campaigns, pages and redirectors had a click in the last days, over every click',
        ],
        '202-config/Messaging/OfferProfile.class.php' => [5, 'the account\'s totals over every click, no show'],
        '202-config/Report/MysqlReportRepository.php' => [5, 'no caller, and no show'],
        '202-config/Rotator/SeenValues.php' => [1, 'values seen, by clicks'],
        '202-config/Spend/ClickRowCost.php' => [1, 'what a click\'s ledger share is matched by; costSql() takes the read\'s ShowRows'],
        '202-config/Spend/LedgerCost.php' => [2, 'the clicks an ad\'s spend is shared over: every click'],
        '202-config/Spend/PlatformConversions.php' => [1, 'every sale beside the platform\'s own count, no show'],
        '202-config/functions-tracking202.php' => [4, 'counts a click list and finds its page, narrowed by ShowRows::clickFiltered(), then reads those clicks; the last names the text it looks for'],
        '202-config/functions-ui-overview.php' => [1, 'values seen, by clicks'],
        'tracking202/Report/ReportPrefsStore.php' => [1, 'values seen, by clicks'],
        'tracking202/ajax/click_history.php' => [1, 'a click list, narrowed by ShowRows::clickFiltered()'],
        'tracking202/visitors/download/index.php' => [1, 'a click list, narrowed by ShowRows::clickFiltered()'],
    ];

    /** The upgrade's own statements and the writers of the table. */
    private const NOT_REPORTS = ['202-config/functions-upgrade.php', '202-config/DataEngine/ClickRollupSql.php'];

    private static function reads(string $source): int
    {
        $sql = '';
        foreach (token_get_all($source) as $token) {
            $sql .= is_string($token) ? $token : (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1]);
        }
        // Literals joined across `.` read as the one string they make.
        $sql = (string) preg_replace('/[\'"]\s*\.\s*[\'"]/', '', $sql);

        return preg_match_all('/\b(?:FROM|JOIN|STRAIGHT_JOIN)\s+[`(\s]*202_dataengine\b(?!_)|,\s*`?202_dataengine`?\s+(?:AS\s+)?`?\w+`?\s+WHERE\b/i', $sql);
    }

    public function testEveryDirectReadIsListed(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            $in = array_filter(self::DIRECTORIES, static fn (string $d): bool => str_starts_with($path, $d));
            if ($in === [] || in_array($path, self::NOT_REPORTS, true)) {
                continue;
            }
            $reads = self::reads($source);
            if ($reads > 0) {
                $found[$path] = $reads;
            }
        }
        ksort($found);
        $listed = array_map(static fn (array $e): int => $e[0], self::READS);
        ksort($listed);
        self::assertSame($listed, $found, 'A report reads ShowRows::table(); any other read of 202_dataengine is listed with why.');
    }

    /** @dataProvider spellings */
    public function testTheScanReadsEachSpelling(int $reads, string $source): void
    {
        self::assertSame($reads, self::reads('<?php ' . $source));
    }

    /** @return array<string, array{int, string}> */
    public static function spellings(): array
    {
        return [
            'one literal' => [1, '$q = "SELECT 1 FROM 202_dataengine de";'],
            'backticks' => [1, '$q = "SELECT 1 FROM `202_dataengine` de";'],
            'joined literals' => [1, '$q = "SELECT 1 FROM " . \'202_dataengine de\';'],
            'a join' => [1, '$q = "FROM 202_clicks c INNER JOIN 202_dataengine de ON 1";'],
            'in parentheses' => [1, '$q = "FROM (202_dataengine de JOIN 202_ips i)";'],
            'a comma' => [1, '$q = "FROM 202_ips i, 202_dataengine de WHERE 1";'],
            'a heredoc' => [1, "\$q = <<<SQL\nSELECT 1\nFROM\n  202_dataengine de\nSQL;\n"],
            'lower case' => [1, '$q = "select 1 from 202_dataengine";'],
            'a comment' => [0, '/* FROM 202_dataengine */ $q = 1;'],
            'the job table' => [0, '$q = "SELECT 1 FROM 202_dataengine_job";'],
            'a write' => [0, '$q = "UPDATE 202_dataengine SET leads = 0";'],
        ];
    }
}
