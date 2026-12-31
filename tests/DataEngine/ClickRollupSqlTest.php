<?php

declare(strict_types=1);

namespace Tests\DataEngine;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\AdClickIdColumns;
use Prosper202\Click\LatestVisit;
use Prosper202\Database\Tables\ClickTables;
use Prosper202\DataEngine\ClickRollupSql;
use Tests\Support\SourceScan;

/**
 * Tests for the click rollup statement shared by DataEngine::setDirtyHour(),
 * DataEngine::getSummary() and the slim tracking-path engine.
 *
 * The rollup inserts click data into 202_dataengine for report aggregation.
 * If this breaks, clicks exist in the database but reports show zero.
 */
final class ClickRollupSqlTest extends TestCase
{
    private string $sql;

    protected function setUp(): void
    {
        $this->sql = ClickRollupSql::insertSelect('202_dataengine', '2c.click_id=123');
    }

    public function testInsertSelectJoinsAllRequiredTables(): void
    {
        $requiredJoins = [
            '202_clicks',
            '202_clicks_record',
            '202_clicks_advance',
            '202_clicks_tracking',
            '202_clicks_variable',
            '202_clicks_site',
            '202_clicks_rotator',
            '202_google',
            '202_aff_campaigns',
            '202_aff_networks',
            '202_ppc_accounts',
            '202_ppc_networks',
            '202_keywords',
            '202_browsers',
            '202_platforms',
            '202_text_ads',
            '202_locations_country',
            '202_locations_region',
            '202_locations_city',
            '202_locations_isp',
            '202_device_models',
            '202_tracking_c1',
            '202_tracking_c2',
            '202_tracking_c3',
            '202_tracking_c4',
        ];

        foreach ($requiredJoins as $table) {
            self::assertStringContainsString(
                $table,
                $this->sql,
                "Rollup SQL must JOIN $table for complete report aggregation"
            );
        }
    }

    /** A join nothing reads costs a lookup, and a share lock, for every click rolled up. */
    public function testEveryJoinIsReadByAColumnOrAnotherJoin(): void
    {
        $select = substr($this->sql, 0, (int) strpos($this->sql, "\nFROM 202_clicks AS 2c"));
        preg_match_all('/^LEFT OUTER JOIN \S+ AS (\w+) ON (.+)$/m', $this->sql, $joins, PREG_SET_ORDER);
        $unread = [];
        foreach ($joins as [, $alias]) {
            $others = array_filter($joins, static fn (array $j): bool => $j[1] !== $alias);
            $readers = $select . implode("\n", array_column($others, 2));
            if (preg_match('/\b' . $alias . '\./', $readers) !== 1) {
                $unread[] = $alias;
            }
        }
        self::assertSame([], $unread);
        self::assertCount(23, $joins, 'every join was read');
    }

    public function testInsertColumnsMatchSelectColumns(): void
    {
        preg_match('/insert into 202_dataengine\(([^)]+)\)/s', $this->sql, $insertMatch);
        self::assertNotEmpty($insertMatch, 'Must find INSERT INTO 202_dataengine(...)');

        $insertColumns = array_map(
            static fn(string $column): string => preg_replace('/\s+/', '', $column),
            explode(',', $insertMatch[1])
        );

        preg_match('/SELECT\s+(.*?)\nFROM 202_clicks AS 2c\n/s', $this->sql, $selectMatch);
        self::assertNotEmpty($selectMatch, 'Must find the SELECT list');
        $selectExpressions = array_map('trim', explode(",\n", $selectMatch[1]));

        self::assertSame(
            count($insertColumns),
            count($selectExpressions),
            'INSERT column count must equal SELECT expression count'
        );

        // Every SELECT expression must target its INSERT column: either the
        // expression is aliased "AS <column>" or it is a direct
        // "<table>.<column>" reference.
        foreach ($insertColumns as $position => $column) {
            $expression = $selectExpressions[$position];
            $matches = str_ends_with($expression, 'AS ' . $column)
                || str_ends_with(str_replace('`', '', $expression), '.' . $column)
                || str_replace('`', '', $expression) === $column;
            self::assertTrue(
                $matches,
                "SELECT expression '$expression' at position $position does not produce INSERT column '$column'"
            );
        }
    }

    /**
     * Regression test: the legacy getSummary() copy of this SQL listed
     * utm_medium_id before utm_source_id in the INSERT columns while the
     * SELECT still produced source before medium, silently writing each
     * value into the other column.
     */
    public function testUtmColumnsAreAligned(): void
    {
        preg_match('/insert into 202_dataengine\(([^)]+)\)/s', $this->sql, $insertMatch);
        $insertColumns = array_map(
            static fn(string $column): string => preg_replace('/\s+/', '', $column),
            explode(',', $insertMatch[1])
        );

        preg_match('/SELECT\s+(.*?)\nFROM 202_clicks AS 2c\n/s', $this->sql, $selectMatch);
        $selectExpressions = array_map('trim', explode(",\n", $selectMatch[1]));

        $sourcePosition = array_search('utm_source_id', $insertColumns, true);
        $mediumPosition = array_search('utm_medium_id', $insertColumns, true);

        self::assertNotFalse($sourcePosition);
        self::assertNotFalse($mediumPosition);
        self::assertSame('2gg.utm_source_id', $selectExpressions[$sourcePosition]);
        self::assertSame('2gg.utm_medium_id', $selectExpressions[$mediumPosition]);
    }

    public function testUsesOnDuplicateKeyUpdate(): void
    {
        self::assertStringContainsString(
            'on duplicate key update',
            strtolower($this->sql),
            'Must use ON DUPLICATE KEY UPDATE to handle reconversion'
        );
    }

    public function testDuplicateKeyUpdateRefreshesRevenueFields(): void
    {
        $updatedFields = [
            'click_lead', 'click_filtered', 'click_bot', 'click_out',
            'leads', 'payout', 'income', 'cost',
            'landing_page_id', 'aff_campaign_id', 'aff_network_id',
        ];

        foreach ($updatedFields as $field) {
            self::assertStringContainsString(
                "$field=values($field)",
                strtolower($this->sql),
                "ON DUPLICATE KEY UPDATE must refresh $field"
            );
        }
    }

    /**
     * A re-roll converges a row to what a fresh rollup computes: every
     * column the SELECT derives is refreshed, the key alone excepted. The
     * list named fourteen columns, so a row kept the traffic source, text ad
     * and the rest of what its first rollup saw (ClickRollupSql says what
     * that looked like in the reports).
     */
    public function testADuplicateKeyRefreshesEveryColumnButTheKey(): void
    {
        preg_match('/insert into 202_dataengine\(([^)]+)\)/s', $this->sql, $insertMatch);
        $insertColumns = array_map(
            static fn(string $column): string => preg_replace('/\s+/', '', $column),
            explode(',', $insertMatch[1])
        );
        preg_match('/on duplicate key update\s+(.*)$/s', $this->sql, $updateMatch);
        $updated = array_map(
            static fn(string $set): string => preg_replace('/=values\((\w+)\)$/', '', trim($set)),
            explode(",\n", $updateMatch[1])
        );
        foreach (explode(",\n", $updateMatch[1]) as $set) {
            self::assertMatchesRegularExpression(
                '/^(\w+)=values\(\1\)$/',
                trim($set),
                'each column takes its own new value'
            );
        }

        self::assertSame(array_values(array_diff($insertColumns, ['click_id', 'click_time'])), $updated);
        $copied = ['ppc_network_id', 'text_ad_id', 'landing_page_id', 'keyword_id', 'country_id', 'variable_set_id'];
        foreach ($copied as $column) {
            self::assertContains($column, $updated);
        }
        self::assertNotContains('click_id', $updated);
        self::assertNotContains('click_time', $updated);
    }

    public function testIncomeCalculationOnlyCountsLeads(): void
    {
        self::assertStringContainsString(
            'IF (2c.click_lead>0,2c.click_payout,0) AS income',
            $this->sql,
            'Income must be conditional on click_lead > 0'
        );
    }

    public function testCostIsCpcValue(): void
    {
        self::assertStringContainsString(
            '2c.click_cpc AS cost',
            $this->sql,
            'Cost must come from click_cpc'
        );
    }

    public function testTargetTableAndWhereClauseAreUsed(): void
    {
        $sql = ClickRollupSql::insertSelect('202_dataengine_new', '2c.click_time >= 1 AND 2c.click_time <= 2');

        self::assertStringContainsString('insert into 202_dataengine_new(', $sql);
        self::assertStringContainsString('WHERE (2c.click_time >= 1 AND 2c.click_time <= 2) AND ', $sql);
    }

    /**
     * A click has one report row, at its latest visit: the caller's
     * condition is held whole (an OR in it cannot reach past the latest
     * visit's), and an earlier visit writes nothing.
     */
    public function testOnlyEachClicksLatestVisitIsWritten(): void
    {
        $sql = ClickRollupSql::insertSelect('202_dataengine', '2c.click_id=1 OR 2c.click_id=2');

        self::assertStringContainsString(
            "WHERE (2c.click_id=1 OR 2c.click_id=2) AND " . LatestVisit::isLatest('2c') . "\non duplicate key update",
            $sql
        );
    }

    /**
     * The removal that follows the rollup is keyed on the same rows as the
     * rollup: the latest visits the caller's condition names, through the
     * same campaign join, held whole. It deletes, from the table it names,
     * the rows of those clicks before the latest visit their record names,
     * whatever their hour, and of the click's own account.
     */
    public function testTheRemovalOfEarlierVisitsIsKeyedOnTheRollupsLatestVisits(): void
    {
        $where = '2c.click_time >= 1 AND 2c.click_time <= 2 AND 2c.user_id = 5 OR 2ac.aff_campaign_id = 7';
        $sql = ClickRollupSql::deleteEarlierVisits('202_dataengine_new', $where);
        $insert = ClickRollupSql::insertSelect('202_dataengine', $where);

        self::assertStringEndsWith("WHERE ($where) AND " . LatestVisit::isLatest('2c'), $sql);
        self::assertStringContainsString("WHERE ($where) AND " . LatestVisit::isLatest('2c') . "\n", $insert);
        self::assertStringContainsString(
            'STRAIGHT_JOIN 202_dataengine_new AS de ON (de.click_id = 2c.click_id AND de.user_id = 2c.user_id'
                . ' AND de.click_time < lv.click_time)',
            $sql
        );
        self::assertSame(1, substr_count($sql, '202_dataengine'), 'one table is deleted from');
        self::assertStringStartsWith('DELETE de FROM ', $sql);

        preg_match('/^LEFT OUTER JOIN 202_aff_campaigns AS 2ac .*$/m', $sql, $join);
        self::assertNotEmpty($join, 'the removal joins the campaign the condition may name');
        self::assertStringContainsString($join[0] . "\n", $insert);
    }

    /**
     * Read in this order and no other: the latest visits the condition names,
     * their records, their rows. The rollup table is partitioned by
     * click_time, so a click's rows read by its id probe every partition;
     * the server's own order began from the records, and a one-hour rebuild
     * of a partitioned install took 6 s rather than 0.1 s.
     */
    public function testTheRemovalReadsTheLatestVisitsFirst(): void
    {
        $sql = ClickRollupSql::deleteEarlierVisits('202_dataengine', '2c.click_id=1');

        self::assertStringStartsWith(
            "DELETE de FROM 202_clicks AS 2c\n"
                . "STRAIGHT_JOIN 202_click_latest_visits AS lv ON (lv.click_id = 2c.click_id)\n"
                . 'STRAIGHT_JOIN 202_dataengine AS de ON ',
            $sql
        );
    }

    /**
     * Every value is the latest visit's row's own, as the re-click writer
     * and the backfill leave it: no column looks another visit up.
     */
    public function testEveryValueIsTheLatestRowsOwn(): void
    {
        preg_match('/SELECT\s+(.*?)\nFROM 202_clicks AS 2c\n/s', $this->sql, $selectMatch);
        self::assertNotEmpty($selectMatch, 'Must find the SELECT list');

        self::assertStringNotContainsStringIgnoringCase('SELECT', $selectMatch[1], 'no subquery in the SELECT list');
        foreach (['click_filtered', 'click_bot', 'click_lead', 'ppc_account_id'] as $column) {
            self::assertMatchesRegularExpression('/^2c\.`?' . $column . '`?,$/m', $selectMatch[1], $column);
        }
    }

    /** By id: the rollup first, then the removal, both of the one click, on the table named. */
    public function testRollingAClickWritesItsRowBeforeRemovingTheOthers(): void
    {
        $steps = ClickRollupSql::forClick('202_dataengine_new', 42);

        self::assertSame([
            'rollup' => str_replace(
                "\nFROM 202_clicks AS 2c\n",
                "\nFROM 202_clicks AS 2c FORCE INDEX (`click_id`)\n",
                ClickRollupSql::insertSelect('202_dataengine_new', '2c.click_id=42')
            ),
            'removal of the earlier visits\' rows' => ClickRollupSql::deleteEarlierVisitsOfClick('202_dataengine_new', 42),
        ], $steps);
    }

    /** A click its caller has just recorded: the same statement, reading the one visit it names, and no removal. */
    public function testRollingUpANewClickReadsItsOneVisit(): void
    {
        $byId = ClickRollupSql::forClick('202_dataengine_new', 42)['rollup'];
        $new = str_replace('(2c.click_id=42)', '(2c.click_id=42 AND 2c.click_time=1700000000)', $byId);

        self::assertNotSame($byId, $new, 'the by-id statement names its click as read here');
        self::assertSame(['rollup' => $new], ClickRollupSql::forClick('202_dataengine_new', 42, 1700000000));
    }

    /**
     * The per-click removal is the window form's predicate for one click
     * (its condition and isLatest()), begun from the record: the record and
     * the tie of the rollup row to the click's rows and account are the
     * window form's own.
     */
    public function testThePerClickRemovalReadsTheWindowFormsPredicate(): void
    {
        $sql = ClickRollupSql::deleteEarlierVisitsOfClick('202_dataengine', 42);

        self::assertStringStartsWith('DELETE de FROM 202_click_latest_visits AS lv', $sql);
        self::assertStringContainsString('WHERE lv.click_id = 42 AND ' . \Prosper202\Click\LatestVisit::isLatest('2c'), $sql);
        self::assertStringContainsString(
            '202_dataengine AS de ON (de.click_id = 2c.click_id AND de.user_id = 2c.user_id AND de.click_time < lv.click_time)',
            ClickRollupSql::deleteEarlierVisits('202_dataengine', '2c.click_id=42')
        );
        self::assertStringContainsString(
            '202_dataengine AS de ON (de.click_id = 2c.click_id AND de.user_id = 2c.user_id AND de.click_time < lv.click_time)',
            $sql
        );
    }

    /**
     * On MariaDB 10.11 a small 202_clicks was scanned (EXPLAIN type ALL), and
     * the scan's shared locks deadlocked the rollup of one click with the next
     * click's insert, which was rolled back and lost (errno 1213). The rollup
     * of one click is the range statement with 202_clicks read by its key.
     */
    public function testTheRollupOfOneClickReadsTheClickThroughItsKey(): void
    {
        $click = ClickRollupSql::forClick('202_dataengine', 123)['rollup'];

        self::assertStringContainsString(
            "\nFROM 202_clicks AS 2c FORCE INDEX (`click_id`)\nLEFT OUTER JOIN 202_clicks_record AS 2cr",
            $click,
            'The rollup of one click must read 202_clicks through its click_id key'
        );
        self::assertStringContainsString("\nWHERE (2c.click_id=123) AND " . LatestVisit::isLatest('2c') . "\n", $click);
        self::assertSame(
            str_replace(
                "\nFROM 202_clicks AS 2c\n",
                "\nFROM 202_clicks AS 2c FORCE INDEX (`click_id`)\n",
                ClickRollupSql::insertSelect('202_dataengine', '2c.click_id=123')
            ),
            $click,
            'Only the read of 202_clicks differs from the range statement'
        );
    }

    public function testARangeRollupKeepsTheOptimizersChoice(): void
    {
        $sql = ClickRollupSql::insertSelect('202_dataengine', '2c.click_time >= 1 AND 2c.click_time <= 2');

        self::assertStringContainsString("\nFROM 202_clicks AS 2c\nLEFT OUTER JOIN 202_clicks_record AS 2cr", $sql);
        // The one hint is the 202_google row's own key (AdClickIdColumns::rowJoin()), not 202_clicks'.
        $google = AdClickIdColumns::rowJoin('2gg', '2c.click_id');
        self::assertStringContainsString($google, $sql);
        self::assertDoesNotMatchRegularExpression('/\b(FORCE|USE|IGNORE)\s+(INDEX|KEY)\b/i', str_replace($google, '', $sql));
    }

    /**
     * The UTM ids are one 202_google row's, joined once per click: a plain
     * join wrote whichever row came last (GoogleRowsReadOncePerClickIntegrationTest).
     */
    public function testTheUtmIdsAreOneGoogleRowsJoinedOnce(): void
    {
        self::assertSame(1, substr_count($this->sql, AdClickIdColumns::rowJoin('2gg', '2c.click_id')));
        self::assertSame(1, preg_match_all('/\bJOIN\s+`?202_google\b/i', $this->sql));
        self::assertStringNotContainsString('{GOOGLE_ROW}', $this->sql);
    }

    /** A hint naming a key the table lacks fails every rollup: "Key 'click_id' doesn't exist". */
    public function testTheKeyTheHintNamesIsInTheSchema(): void
    {
        self::assertStringContainsString('KEY `click_id` (`click_id`)', ClickTables::clicks()->createStatement);
    }

    /**
     * Every rollup of one click goes through forClick(); insertSelect() is
     * left the ranges. Read from tokens: the argument list of each
     * insertSelect() call in the served tree, to its closing parenthesis. A
     * predicate put in a variable first is not seen.
     */
    public function testNoServedFileRollsUpOneClickThroughTheRangeStatement(): void
    {
        $calls = 0;
        foreach (SourceScan::phpFiles() as $path => $source) {
            $tokens = token_get_all($source);
            foreach ($tokens as $i => $token) {
                if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== 'insertSelect') {
                    continue;
                }
                $before = $i - 1;
                while (is_array($tokens[$before]) && $tokens[$before][0] === T_WHITESPACE) {
                    $before--;
                }
                $j = $i + 1;
                while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                    $j++;
                }
                if ((is_array($tokens[$before]) && $tokens[$before][0] === T_FUNCTION) || $tokens[$j] !== '(') {
                    continue;
                }
                $depth = 0;
                $arguments = '';
                for ($k = $j; $k < count($tokens); $k++) {
                    $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
                    $depth += $text === '(' ? 1 : ($text === ')' ? -1 : 0);
                    $arguments .= $text;
                    if ($depth === 0) {
                        break;
                    }
                }
                $calls++;
                $where = $path . ':' . $token[2];
                self::assertStringNotContainsString(
                    'click_id',
                    $arguments,
                    "$where rolls up one click with insertSelect(); use ClickRollupSql::forClick()"
                );
            }
        }
        self::assertGreaterThanOrEqual(1, $calls, 'the scan found the range rollup DataEngine::getSummary() makes');
    }
}
