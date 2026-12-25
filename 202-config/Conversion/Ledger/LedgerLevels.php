<?php

declare(strict_types=1);

namespace Prosper202\Conversion\Ledger;

use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\DataEngine\LedgerClicks;
use Prosper202\DataEngine\ShowRows;

/**
 * The report levels that split a click by its counted conversions
 * (Transaction ID, Goal / source, Match method), over a report's
 * 202_dataengine rows aliased `$click`: the join, each level's group key and
 * label, and the five sums. Group Overview (ReportSummaryForm) and the REST
 * reports (ReportsController) both read them from here, so a level has the
 * same groups and the same figures in both.
 *
 * Each counted ledger row is a part (LedgerReportSql::partsTable()). Income
 * is the part's own amount; the click's clicks, click-throughs, leads and
 * cost sit on exactly one part of it. So a click with three goal outcomes
 * shows three amounts and is counted once, and every group adds up to its
 * parent. A click with no part is one row, carrying its report row whole; a
 * part with no conv_id is a click's value from before the ledger, beside the
 * outcomes of a repeat visit (partsTable()).
 */
final class LedgerLevels
{
    /** The parts' alias in a report: one join serves every level a report asks for. */
    public const string PART = 'lcp';

    private function __construct()
    {
    }

    /**
     * The parts of the clicks `$clickScope` selects (partsTable()'s
     * argument), joined to their click within its account. $shown and
     * $currencies are what the report reads its rows and its money from, the
     * latter as sums() is given it.
     *
     * @param ?\mysqli $db as sums() takes it
     */
    public static function join(string $click, string $clickScope, ShowRows $shown, ?ClickCurrencies $currencies = null, ?\mysqli $db = null): string
    {
        $p = self::PART;
        $carried = $shown->combinesClicks() ? $currencies?->carriedTable() : null;
        if ($carried !== null) {
            $db ?? throw new \LogicException('The currencies of a report are quoted by its connection');
            $carried = LedgerClicks::inline($db, ...$carried);
        }

        return ' LEFT JOIN ' . LedgerReportSql::partsTable($clickScope, $currencies !== null, $shown, $carried ?? '')
            . " AS $p ON ($p.click_id = $click.click_id AND $p.user_id = $click.user_id) ";
    }

    /**
     * Each level's group key. A key is never empty, never NULL and never
     * shared by two different things (CLAUDE.md #17): a one-letter prefix
     * names the kind, and a transaction id is carried as HEX of its bytes, so
     * neither the column's case-insensitive collation nor trailing-space
     * padding can fold two ids into one group. The label functions below read
     * them back.
     *
     *   transaction   n (a click with no counted row), b (a counted row with
     *                 no transaction id, or a pre-ledger lead whose value is
     *                 its cache), t:<hex of the id>
     *   goal_source   n, g:<goal id>, s:<source>; a pre-ledger lead's cached
     *                 value is s:legacy_baseline, the row its next conversion
     *                 carries it in as
     *   match_method  n, m:<match method>; a pre-ledger lead's cached value
     *                 is m:unknown, as its legacy_baseline row will be
     *
     * @return array{transaction: string, goal_source: string, match_method: string}
     */
    public static function keys(string $click): array
    {
        $p = self::PART;

        return [
            'transaction' => "CASE WHEN $p.conv_id IS NULL THEN IF($click.leads > 0, 'b', 'n')"
                . " WHEN $p.transaction_id IS NULL OR $p.transaction_id = '' THEN 'b'"
                . " ELSE CONCAT('t:', HEX($p.transaction_id)) END",
            'goal_source' => "CASE WHEN $p.conv_id IS NULL THEN IF($click.leads > 0, 's:"
                . ConversionSource::LEGACY_BASELINE->value . "', 'n')"
                . " WHEN $p.goal_id > 0 THEN CONCAT('g:', $p.goal_id)"
                . " ELSE CONCAT('s:', $p.source) END",
            'match_method' => "CASE WHEN $p.conv_id IS NULL THEN IF($click.leads > 0, 'm:"
                . MatchMethod::UNKNOWN->value . "', 'n')"
                . " ELSE CONCAT('m:', $p.match_method) END",
        ];
    }

    /** True on the one part of a click that carries what belongs to the click. */
    public static function carriesTheClick(): string
    {
        $p = self::PART;

        return "($p.click_id IS NULL OR $p.primary_part = 1)";
    }

    /** True where keys() are not `n`: the part is a conversion, or a pre-ledger lead's cached value. */
    public static function converted(string $click): string
    {
        return '(' . self::PART . ".conv_id IS NOT NULL OR $click.leads > 0)";
    }

    /**
     * The five sums every report figure is made from, over the parts. With
     * $currencies, income is the account's currency's alone and the sum of
     * each of ClickCurrencies::columnNames() follows, both by the part's own
     * currency.
     *
     * @param string $cost the click's cost: its own CPC, or the spend ledger's share
     * @param ?\mysqli $db quotes the currencies, which are the ledger's text; needed with $currencies
     * @param ?callable(string): string $own a click's own `income`, or its value for one of those columns: $click's column by default
     * @return array{clicks: string, click_out: string, leads: string, income: string, cost: string, ...<string, string>}
     */
    public static function sums(string $click, string $cost, ?ClickCurrencies $currencies = null, ?\mysqli $db = null, ?callable $own = null): array
    {
        $p = self::PART;
        $whole = self::carriesTheClick();
        $own ??= static fn (string $column): string => "$click.$column";
        $binds = [];
        $partIncome = $currencies?->partIncomeSql($p, $binds) ?? "$p.amount";
        $money = ['income' => "SUM(IF($p.click_id IS NULL, {$own('income')}, $partIncome))"]
            + ($currencies?->partSums($p, $own, $binds) ?? []);
        if ($binds !== []) {
            $db ?? throw new \LogicException('The currencies of a report are quoted by its connection');
            $money = array_combine(array_keys($money), explode(
                "\n",
                LedgerClicks::inline($db, implode("\n", $money), str_repeat('s', count($binds)), $binds)
            ));
        }

        return [
            'clicks' => "SUM(IF($whole, $click.clicks, 0))",
            'click_out' => "SUM(IF($whole, $click.click_out, 0))",
            'leads' => "SUM(IF($whole, $click.leads, 0))",
            'income' => $money['income'],
            'cost' => "SUM(IF($whole, $cost, 0))",
        ] + $money;
    }

    /** The transaction id a key carries, or a bracketed label for the two groups that have none. Plain text. */
    public static function transactionLabel(string $key): string
    {
        if (str_starts_with($key, 't:')) {
            $id = hex2bin(substr($key, 2));

            return $id === false ? '[Unreadable transaction ID]' : $id;
        }

        return $key === 'n' ? '[Not converted]' : '[No transaction ID]';
    }

    /** The goal's name, or the conversion source's. Plain text. */
    public static function goalSourceLabel(string $key, ?string $goalName): string
    {
        if (str_starts_with($key, 'g:')) {
            return 'Goal: ' . ((string) $goalName !== '' ? $goalName : '#' . substr($key, 2) . ' (not found)');
        }
        if (str_starts_with($key, 's:')) {
            return ConversionSource::tryFrom(substr($key, 2))?->label() ?? substr($key, 2);
        }

        return '[Not converted]';
    }

    /** How the click of the conversions in the group was found. Plain text. */
    public static function matchMethodLabel(string $key): string
    {
        if (str_starts_with($key, 'm:')) {
            return MatchMethod::tryFrom(substr($key, 2))?->label() ?? substr($key, 2);
        }

        return '[Not converted]';
    }
}
