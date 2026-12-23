<?php

declare(strict_types=1);

namespace Prosper202\Conversion\Ledger;

use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickCurrencies;

/**
 * The clicks whose value is from before the ledger and not in the account's
 * currency, with the currency it is in.
 *
 * Such a click is a lead with no ledger row but its pre_ledger ones, if any,
 * and those do not count (LedgerReportSql::countedPredicate()): its value is
 * 202_clicks' alone until its next conversion carries it in as a
 * legacy_baseline row. Its currency here is the one that row is then given
 * (MysqlConversionLedger::carriedCurrency()), so a report says the same of
 * it before and after:
 *
 *  - its newest pre_ledger row's, '' when that recorded none;
 *  - with no row at all, none when the account holds rows with none
 *    recorded, else the account's at the click (RowCurrency::inForceAt()).
 *
 * A click in the account's own currency is not here: a report's row is in
 * that unless this or a counted row says another.
 */
final class CarriedValues
{
    /** A value with no currency recorded, as `carried` names it. */
    public const string NONE = 'none';

    /**
     * @param string $sql a SELECT of click_id, at most one row a click, and carried: a currency code, or NONE
     * @param list<int|string> $binds
     * @param list<string> $currencies the values `carried` takes, each on a click at least
     */
    private function __construct(
        public readonly string $sql,
        public readonly array $binds,
        public readonly string $types,
        public readonly array $currencies,
    ) {
    }

    /**
     * Those of the clicks whose visit is in [$from, $to] (inclusive, null for
     * no bound), or null when there is none. A caller joins its own rows of
     * the window: a click visited again after it is here too.
     *
     * @param list<string> $recorded RowCurrency::recorded()
     * @param list<string> $own the codes that are the account's own
     */
    public static function among(Connection $conn, int $userId, array $recorded, array $own, ?int $from, ?int $to): ?self
    {
        $parts = [];
        $binds = [];
        $types = '';

        $others = [];
        foreach ($recorded as $stored) {
            if (!in_array(RowCurrency::read($stored), $own, true)) {
                $others[] = $stored;
            }
        }
        if ($others !== []) {
            // Read by user_currency_click_time, as ClickCurrencies reads the counted rows.
            $code = self::nameOf('p.currency', $others);
            $in = implode(', ', array_fill(0, count($others), '?'));
            // An outer join, not NOT EXISTS: MariaDB answers that by reading every account's ledger once.
            $newer = ' LEFT JOIN 202_conversion_logs n ON n.click_id = p.click_id AND n.user_id = p.user_id'
                . " AND (n.superseded_reason IS NULL OR n.superseded_reason <> 'pre_ledger' OR n.conv_id > p.conv_id)";
            $part = "SELECT p.click_id, $code[0] AS carried FROM 202_conversion_logs p";
            $where = "$newer WHERE p.user_id = ? AND p.currency IN ($in) AND p.superseded_reason = 'pre_ledger' AND n.conv_id IS NULL";
            $upTo = $to === null ? '' : ' AND p.click_time <= ?';
            $parts[] = $part . $where . $upTo . ($from === null ? '' : ' AND p.click_time >= ?');
            array_push($binds, ...$code[1], ...[$userId, ...$others], ...($to === null ? [] : [$to]), ...($from === null ? [] : [$from]));
            $types .= str_repeat('s', count($code[1])) . 'i' . str_repeat('s', count($others)) . ($to === null ? '' : 'i') . ($from === null ? '' : 'i');
            if ($from !== null) {
                // Clicked again in the window after the row was written.
                $parts[] = $part . ' INNER JOIN 202_click_latest_visits lv ON lv.click_id = p.click_id'
                    . $where . ' AND p.click_time < ? AND lv.click_time >= ?' . ($to === null ? '' : ' AND lv.click_time <= ?');
                array_push($binds, ...$code[1], ...[$userId, ...$others], ...[$from, $from], ...($to === null ? [] : [$to]));
                $types .= str_repeat('s', count($code[1])) . 'i' . str_repeat('s', count($others)) . 'ii' . ($to === null ? '' : 'i');
            }
        }

        $spans = in_array(RowCurrency::UNKNOWN, $recorded, true)
            ? [['from' => $from, 'to' => $to, 'currency' => RowCurrency::UNKNOWN]]
            : RowCurrency::inForceDuring($conn, $userId, $from, $to);
        $case = '';
        $range = [];
        $caseBinds = [];
        $rangeBinds = [];
        foreach ($spans as $span) {
            if (in_array($span['currency'], $own, true)) {
                continue;
            }
            $at = [];
            $times = [];
            foreach (['>=' => $span['from'], '<=' => $span['to']] as $sign => $time) {
                if ($time !== null) {
                    $at[] = "%s $sign ?";
                    $times[] = $time;
                }
            }
            $at = $at === [] ? '1 = 1' : implode(' AND ', $at);
            $case .= ' WHEN ' . str_replace('%s', 'MAX(d.click_time)', $at) . " THEN '" . self::name($span['currency']) . "'";
            $range[] = '(' . str_replace('%s', 'd.click_time', $at) . ')';
            array_push($caseBinds, ...$times);
            array_push($rangeBinds, ...$times);
        }
        if ($range !== []) {
            $parts[] = "SELECT d.click_id, CASE$case END AS carried FROM 202_dataengine d"
                . ' LEFT JOIN 202_conversion_logs m ON m.click_id = d.click_id AND m.user_id = d.user_id'
                . ' WHERE d.user_id = ? AND d.leads > 0 AND (' . implode(' OR ', $range) . ') AND m.conv_id IS NULL'
                . ' GROUP BY d.click_id';
            array_push($binds, ...$caseBinds, ...[$userId], ...$rangeBinds);
            $types .= str_repeat('i', count($caseBinds) + 1 + count($rangeBinds));
        }
        if ($parts === []) {
            return null;
        }

        $sql = count($parts) > 1 ? implode(' UNION ALL ', $parts) : ClickCurrencies::builtOnce($parts[0], 2);
        $stmt = $conn->prepareRead("SELECT DISTINCT k.carried FROM ($sql) k");
        $conn->bind($stmt, $types, $binds);
        $currencies = array_map(static fn (array $row): string => (string) $row['carried'], $conn->fetchAll($stmt));

        return $currencies === [] ? null : new self($sql, $binds, $types, $currencies);
    }

    /** A code as `carried` names it. */
    public static function name(string $code): string
    {
        return $code === RowCurrency::UNKNOWN ? self::NONE : $code;
    }

    /**
     * $column's name(), for a column holding one of $stored.
     *
     * @param list<string> $stored
     * @return array{0: string, 1: list<string>}
     */
    private static function nameOf(string $column, array $stored): array
    {
        $sql = "CASE $column";
        foreach ($stored as $value) {
            // A code read() passed, so letters alone.
            $sql .= " WHEN ? THEN '" . self::name(RowCurrency::read($value)) . "'";
        }

        return [$sql . ' END', $stored];
    }
}
