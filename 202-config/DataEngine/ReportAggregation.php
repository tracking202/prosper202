<?php

declare(strict_types=1);

namespace Prosper202\DataEngine;

use InvalidArgumentException;
use Prosper202\Report\LocalTime;

/** Exact metric sums before calendar formatting or dimension-label joins. */
final class ReportAggregation
{
    public const METRICS = ['clicks', 'click_out', 'click_lead', 'leads', 'income', 'cost'];

    /**
     * Build a FROM clause over matching clicks grouped by raw dimension IDs.
     *
     * The caller supplies an internally built WHERE clause using $alias, with
     * account, date and click filters already applied. Labels and final grouping
     * belong outside this source; duplicate or missing labels still merge there.
     *
     * @param list<string> $dimensions Raw dataengine column names.
     * @param list<string> $metrics Columns to sum, excluding dimension columns.
     * @param string $table 202_dataengine, or what stands for it (LedgerClicks::table())
     * @param bool $manyGroups The dimensions can hold about one group per click: group
     *                         them by sorting, not in a temporary table that leaves memory.
     * @param list<string> $others $table's columns of income in other currencies (LedgerClicks::otherColumns())
     */
    public static function byDimensions(
        string $alias,
        array $dimensions,
        string $where,
        array $metrics = self::METRICS,
        ?string $resultAlias = null,
        string $table = LedgerClicks::TABLE,
        bool $manyGroups = false,
        array $others = [],
    ): string {
        return self::grouped($alias, $dimensions, $where, $metrics, [], $resultAlias, $table, $manyGroups, $others);
    }

    /**
     * A FROM clause holding each label once: its sums, its first click and
     * report_group_count, how many labels there are. For a report that can have
     * as many labels as clicks: what divides the sums (MetricsSql::ofSums()) is
     * left to the select outside, so a label is stored with each sum once, not
     * with every SUM() the metrics repeat.
     *
     * The LIMIT keeps the server from merging the inner selects: it sorts a
     * table to group it, but groups a join in a temporary table.
     *
     * @param string $labelSelect the label's SELECT expression
     * @param string $label the name $labelSelect gives it
     * @param string $source a FROM of clicks, or of their sums (byDimensions()), under
     *                       the alias 2st, with the joins the label is read from
     * @param list<string> $others $source's columns of income in other currencies (LedgerClicks::otherColumns())
     */
    public static function byLabel(string $labelSelect, string $label, string $source, array $others = []): string
    {
        $columns = [...self::METRICS, ...self::otherColumns($others)];
        $sums = array_map(static fn (string $column): string => "SUM($column) AS $column", $columns);

        return " FROM (SELECT SQL_BIG_RESULT $label, COUNT(*) OVER () AS report_group_count,"
            . ' MIN(click_time) AS click_time, ' . implode(', ', $sums)
            . " FROM (SELECT $labelSelect, 2st.click_time, 2st." . implode(', 2st.', $columns)
            . $source . " LIMIT 18446744073709551615) AS labelled GROUP BY $label) AS 2st ";
    }

    /**
     * Group UTC hours only when every modeled local-hour boundary aligns.
     *
     * @param list<string> $dimensions Additional raw IDs needed after grouping.
     * @param string $table 202_dataengine, or what stands for it (LedgerClicks::table())
     * @param list<string> $others $table's columns of income in other currencies (LedgerClicks::otherColumns())
     */
    public static function byHour(
        string $where,
        string $timezone,
        array $dimensions = [],
        string $table = LedgerClicks::TABLE,
        array $others = [],
    ): string {
        foreach (LocalTime::offsets($timezone, time()) as [$transition, $offset]) {
            if ($transition % 3600 !== 0 || $offset % 3600 !== 0) {
                // Keep WHERE inside the source so callers can still join labels.
                return ' FROM (SELECT * FROM ' . $table . ' AS 2st ' . $where . ') AS 2st ';
            }
        }

        return self::grouped('2st', $dimensions, $where, self::METRICS, ['2st.click_time DIV 3600'], null, $table, false, $others);
    }

    /**
     * @param list<string> $dimensions
     * @param list<string> $metrics
     * @param list<string> $extraGroups Internal grouping expressions.
     * @param string $table 202_dataengine, or what stands for it (LedgerClicks::table())
     * @param bool $manyGroups as in byDimensions()
     * @param list<string> $others $table's columns of income in other currencies (LedgerClicks::otherColumns())
     */
    private static function grouped(
        string $alias,
        array $dimensions,
        string $where,
        array $metrics,
        array $extraGroups = [],
        ?string $resultAlias = null,
        string $table = LedgerClicks::TABLE,
        bool $manyGroups = false,
        array $others = [],
    ): string {
        $resultAlias ??= $alias;
        if (!in_array($alias, ['2st', '2c'], true) || !in_array($resultAlias, ['2st', '2c'], true)) {
            throw new InvalidArgumentException('Unsupported report table alias.');
        }
        $dimensions = array_values(array_unique($dimensions));
        $select = [];
        $groups = $extraGroups;
        foreach ($dimensions as $column) {
            if (preg_match('/^[a-z][a-z0-9_]*$/D', $column) !== 1 || in_array($column, $metrics, true)) {
                throw new InvalidArgumentException('Invalid report dimension.');
            }
            $select[] = "$alias.$column AS $column";
            $groups[] = "$alias.$column";
        }
        if (!in_array('click_time', $dimensions, true)) {
            $select[] = "MIN($alias.click_time) AS click_time";
        }
        foreach ($metrics as $column) {
            if (!in_array($column, self::METRICS, true)) {
                throw new InvalidArgumentException('Invalid report metric.');
            }
            $select[] = "SUM($alias.$column) AS $column";
        }
        foreach (self::otherColumns($others) as $column) {
            $select[] = "SUM($alias.$column) AS $column";
        }

        if ($manyGroups) {
            $select[0] = 'SQL_BIG_RESULT ' . $select[0];
        }

        return ' FROM (SELECT ' . implode(', ', $select)
            . " FROM $table AS $alias " . $where
            . ($groups === [] ? '' : ' GROUP BY ' . implode(', ', $groups)) . ") AS $resultAlias ";
    }

    /**
     * @param list<string> $others
     * @return list<string>
     */
    private static function otherColumns(array $others): array
    {
        foreach ($others as $column) {
            if (!ClickCurrencies::isColumnName($column)) {
                throw new InvalidArgumentException('Invalid column of another currency.');
            }
        }

        return $others;
    }
}
