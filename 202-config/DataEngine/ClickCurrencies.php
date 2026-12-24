<?php

declare(strict_types=1);

namespace Prosper202\DataEngine;

use Api\V3\Controllers\UsersController;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\CarriedValues;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;

/**
 * A report's income by the currency it was earned in.
 *
 * 202_dataengine keeps one amount a click, the sum of the click's counted
 * conversions whatever their currencies. For an account whose window holds
 * money in another currency than its own, a report joins this: one row for
 * each click with such money, read from the ledger when the report is,
 * holding the click's amount in the account's currency and, for each other
 * currency, its amount and its conversions.
 *
 * The click's one row in the report stays its only row, so its clicks,
 * click-throughs, leads and cost count once whatever it earned in; its
 * income is the account's currency's part (incomeSql()), and each other
 * currency is columns beside it (columns(), read back by others()). Nothing
 * is converted and nothing is added across currencies.
 *
 * A click whose value is from before the ledger has no counted row. Its
 * whole income is in the currency its next conversion would carry it in with
 * (CarriedValues), so it is under that one before and after; the joined row
 * then names it in `carried`, and the amount is the report's row's own.
 *
 * In a report narrowed by `show` the outcomes of a repeat visit count on
 * another click (ShowRows): each amount is then under the click it counts on,
 * and one replaced there is left out. A click with a value from before the
 * ledger can hold such outcomes beside it; `moved_amount` is what those come
 * to, and the rest of the report's row is that value.
 *
 * forReport() answers null when the window holds no such money: the report
 * then runs the statement it always did (ReportCurrenciesIntegrationTest,
 * PageCurrenciesIntegrationTest, CarriedCurrenciesIntegrationTest,
 * RepeatVisitCurrenciesIntegrationTest).
 */
final class ClickCurrencies
{
    /** The joined table's alias in a report. */
    public const string ALIAS = 'oc';

    /** The prefixes of columns()' aliases; the currency, or NONE, follows. */
    private const string AMOUNT = 'other_amount_';
    private const string CONVERSIONS = 'other_conversions_';

    /** An amount with no currency recorded, in a column name. */
    private const string NONE = CarriedValues::NONE;

    /**
     * What the rows counted on click `k` come to when its own value is from
     * before the ledger (it has no row but pre_ledger ones), so that they are
     * a repeat visit's; NULL for any other click.
     */
    private const string MOVED_AMOUNT = "IF(EXISTS (SELECT 1 FROM 202_conversion_logs ow WHERE ow.click_id = k.click_id"
        . " AND ow.user_id = k.user_id AND (ow.superseded_reason IS NULL OR ow.superseded_reason <> 'pre_ledger')),"
        . ' NULL, SUM(cl.click_payout))';

    /**
     * @param string $join a LEFT JOIN onto the report's rows
     * @param list<int|string> $binds the join's, which come before the report's own
     * @param list<string> $currencies the other currencies, NONE last when some amounts have none recorded
     * @param array<string, list<string>> $stored the values the ledger holds for each of them
     * @param list<string> $carried those of $currencies some clicks' values from before the ledger are in
     * @param string $income one report row's income in every currency
     * @param string $leads one report row's leads
     * @param ShowRows $shown what the report reads its rows from
     */
    private function __construct(
        public readonly string $join,
        public readonly array $binds,
        public readonly string $types,
        public readonly array $currencies,
        private readonly array $stored,
        private readonly string $row,
        private readonly string $table,
        private readonly int $userId,
        private readonly array $carried,
        private readonly string $income,
        private readonly string $leads,
        private readonly ShowRows $shown,
    ) {
    }

    /**
     * The split of [$from, $to] (inclusive, null for no bound) of $userId's
     * clicks, or null when every amount in it is in $accountCurrency. $row is
     * the alias the report gives 202_dataengine; a report that reads another
     * table by it names that table's income and leads. $shown is what the
     * report reads its rows from, 202_dataengine itself by default.
     */
    public static function forReport(
        Connection $conn,
        int $userId,
        string $accountCurrency,
        ?int $from,
        ?int $to,
        string $row = 'de',
        ?string $income = null,
        ?string $leads = null,
        ?ShowRows $shown = null
    ): ?self {
        $shown ??= ShowRows::plain();
        if (preg_match('/^[a-z0-9_]+$/D', $row) !== 1) {
            throw new \InvalidArgumentException("Not a table alias: $row");
        }
        $recorded = RowCurrency::recorded($conn, $userId);
        $own = [UsersController::normalizeCurrency($accountCurrency)];
        // An account with no preferences row has its rows stored with no
        // currency (RowCurrency::ofAccount()): those are its own.
        if (in_array(RowCurrency::UNKNOWN, $recorded, true) && RowCurrency::ofAccount($conn, $userId) === RowCurrency::UNKNOWN) {
            $own[] = RowCurrency::UNKNOWN;
        }
        $stored = [];
        foreach ($recorded as $value) {
            if (!in_array(RowCurrency::read($value), $own, true)) {
                $stored[self::name($value)][] = $value;
            }
        }
        $counted = $shown->counted('cl');
        $ledger = ' ' . $shown->logs('INNER', 'cl', 'k');
        if ($stored !== []) {
            // Which of them the window's clicks hold counted money or sales in.
            // Superseded and rejected rows alone leave the report as it was.
            [$keys, $keyBinds, $keyTypes] = self::keys($shown, $userId, array_merge(...array_values($stored)), $from, $to);
            $stmt = $conn->prepareRead("SELECT DISTINCT cl.currency FROM ($keys) k$ledger WHERE $counted");
            $conn->bind($stmt, $keyTypes, $keyBinds);
            $seen = [];
            foreach ($conn->fetchAll($stmt) as $held) {
                $seen[self::name($held['currency'] ?? null)] = true;
            }
            $stored = array_intersect_key($stored, $seen);
        }
        $carried = CarriedValues::among($conn, $userId, $recorded, $own, $from, $to);
        if ($stored === [] && $carried === null) {
            return null;
        }
        $inCounted = $stored;
        foreach ($carried->currencies ?? [] as $name) {
            $stored[$name] ??= [$name === self::NONE ? RowCurrency::UNKNOWN : $name];
        }

        // The codes come from the ledger, whose column any writer that is
        // not this app could fill, so they are bound; a column's name holds
        // only a code read() passed.
        $columns = [];
        $binds = [];
        foreach ($stored as $name => $values) {
            if (!isset($inCounted[$name])) {
                array_push($columns, '0 AS ' . self::AMOUNT . $name, '0 AS ' . self::CONVERSIONS . $name);
                continue;
            }
            $in = 'cl.currency IN (' . implode(', ', array_fill(0, count($values), '?')) . ')';
            $columns[] = "SUM(IF($in, cl.click_payout, 0)) AS " . self::AMOUNT . $name;
            $columns[] = "SUM(cl.reverses_conv_id IS NULL AND $in) AS " . self::CONVERSIONS . $name;
            array_push($binds, ...$values, ...$values);
        }
        $parts = [];
        $types = '';
        $moves = $shown->movesOutcomes();
        if ($inCounted !== [] || $moves) {
            $all = array_merge(...array_values($inCounted));
            $ownSum = $all === [] ? 'SUM(cl.click_payout)'
                : 'SUM(IF(cl.currency IN (' . implode(', ', array_fill(0, count($all), '?')) . '), 0, cl.click_payout))';
            [$keys, $keyBinds, $keyTypes] = self::keys($shown, $userId, $all, $from, $to);
            $parts[] = "SELECT k.click_id, $ownSum AS own_amount, " . implode(', ', $columns) . ($carried === null ? '' : ', NULL AS carried')
                . ($moves ? ', ' . self::MOVED_AMOUNT . ' AS moved_amount' : '')
                . " FROM ($keys) k$ledger WHERE $counted GROUP BY k.click_id, k.user_id";
            $binds = [...$all, ...$binds, ...$keyBinds];
            $types = str_repeat('s', 3 * count($all)) . $keyTypes;
        }
        if ($carried !== null) {
            // A click here holds no counted row of its own, so it is in this
            // part alone unless a repeat visit's outcomes count on it.
            $none = [];
            foreach (array_keys($stored) as $name) {
                array_push($none, '0 AS ' . self::AMOUNT . $name, '0 AS ' . self::CONVERSIONS . $name);
            }
            $parts[] = 'SELECT cv.click_id, 0 AS own_amount, ' . implode(', ', $none) . ', cv.carried'
                . ($moves ? ', NULL AS moved_amount' : '') . " FROM ({$carried->sql}) cv";
            array_push($binds, ...$carried->binds);
            $types .= $carried->types;
        }

        $names = array_map('strval', array_keys($stored));
        $width = 2 + 2 * count($stored) + (int) ($carried !== null) + (int) $moves;
        $table = implode(' UNION ALL ', $parts);
        if ($moves && $carried !== null) {
            // One row for a click in both.
            $sums = ['SUM(pt.own_amount) AS own_amount'];
            foreach ($names as $name) {
                foreach ([self::AMOUNT . $name, self::CONVERSIONS . $name] as $column) {
                    $sums[] = "SUM(pt.$column) AS $column";
                }
            }
            $parts = ['SELECT pt.click_id, ' . implode(', ', $sums) . ', MAX(pt.carried) AS carried,'
                . " MAX(pt.moved_amount) AS moved_amount FROM ($table) pt GROUP BY pt.click_id"];
        }
        if (count($parts) === 1) {
            $table = self::builtOnce($parts[0], $width);
        }
        usort($names, static fn (string $a, string $b): int => [$a === self::NONE, $a] <=> [$b === self::NONE, $b]);

        return new self(
            "LEFT JOIN ($table) " . self::ALIAS . ' ON ' . self::ALIAS . ".click_id = $row.click_id",
            $binds,
            $types,
            $names,
            $stored,
            $row,
            $table,
            $userId,
            $carried->currencies ?? [],
            $income ?? "$row.income",
            $leads ?? "$row.leads",
            $shown
        );
    }

    /** One report row's income in the account's currency, for SUM(). */
    public function incomeSql(): string
    {
        $oc = self::ALIAS;
        $own = "$oc.own_amount";
        if ($this->shown->movesOutcomes()) {
            $own .= " + IF($oc.moved_amount IS NULL" . ($this->carried === [] ? '' : " OR $oc.carried IS NOT NULL")
                . ", 0, $this->income - $oc.moved_amount)";
        }

        return "IF($oc.click_id IS NULL, $this->income, $own)";
    }

    /** One report row's value for $column, one of columnNames(), for SUM(). */
    public function columnSql(string $column): string
    {
        $joined = self::ALIAS . '.' . $column;
        $wholes = [self::AMOUNT => $this->income, self::CONVERSIONS => $this->leads];
        if ($this->shown->movesOutcomes()) {
            // Its value from before the ledger, beside what was moved to it.
            $moved = self::ALIAS . '.moved_amount';
            $wholes = [
                self::AMOUNT => "$this->income - COALESCE($moved, 0) + $joined",
                self::CONVERSIONS => "IF($moved IS NULL, $this->leads, ($this->income <> $moved) + $joined)",
            ];
        }
        foreach ($wholes as $prefix => $whole) {
            if (str_starts_with($column, $prefix) && in_array(substr($column, strlen($prefix)), $this->carried, true)) {
                return 'IF(' . self::ALIAS . ".carried = '" . substr($column, strlen($prefix)) . "', $whole, $joined)";
            }
        }

        return $joined;
    }

    /**
     * The same split over a join of single ledger rows ($alias, with
     * `amount`, `currency`, `reverses_conv_id`; LedgerReportSql::partsTable())
     * in place of whole clicks: the income of one such row in the account's
     * currency, and the sum of each of columnNames(). Each adds its values to
     * $binds, all strings, in the order the two are written.
     *
     * A click from before the ledger has no part ($alias.conv_id is NULL) and
     * its money is in the report's own row: $own names its value for one of
     * columnNames().
     *
     * @param list<string> $binds
     */
    public function partIncomeSql(string $alias, array &$binds): string
    {
        return 'IF(' . $this->inAnySql($alias, $binds) . ", 0, $alias.amount)";
    }

    /**
     * @param callable(string): string $own
     * @param list<string> $binds
     * @return array<string, string>
     */
    public function partSums(string $alias, callable $own, array &$binds): array
    {
        $sums = [];
        foreach ($this->currencies as $currency) {
            $amount = 'IF(' . $this->inSql($currency, $alias, $binds) . ", $alias.amount, 0)";
            $conversions = "IF($alias.reverses_conv_id IS NULL AND " . $this->inSql($currency, $alias, $binds) . ', 1, 0)';
            foreach ([self::AMOUNT . $currency => $amount, self::CONVERSIONS . $currency => $conversions] as $column => $part) {
                $sums[$column] = 'SUM(' . (in_array($currency, $this->carried, true) ? "IF($alias.conv_id IS NULL, {$own($column)}, $part)" : $part) . ')';
            }
        }

        return $sums;
    }

    /**
     * That the ledger row $alias is in $currency (one of $currencies), with
     * its values added to $binds, all strings.
     *
     * @param list<string> $binds
     */
    public function inSql(string $currency, string $alias, array &$binds): string
    {
        return self::in($this->stored[$currency], $alias, $binds);
    }

    /**
     * The same for a row in any of the other currencies.
     *
     * @param list<string> $binds
     */
    public function inAnySql(string $alias, array &$binds): string
    {
        return self::in(array_merge(...array_values($this->stored)), $alias, $binds);
    }

    /**
     * @param list<string> $values
     * @param list<string> $binds
     */
    private static function in(array $values, string $alias, array &$binds): string
    {
        array_push($binds, ...$values);

        return "($alias.currency IN (" . implode(', ', array_fill(0, count($values), '?')) . '))';
    }

    /** One of $currencies as an answer says it: its code, or null for amounts with none recorded. */
    public static function code(string $currency): ?string
    {
        return $currency === self::NONE ? null : $currency;
    }

    /** The column of $currency's amounts, one of $currencies. */
    public static function amountColumn(string $currency): string
    {
        return self::AMOUNT . $currency;
    }

    /**
     * The names of the other currencies' columns: of the joined table, and
     * of a report that selects them under the same names.
     *
     * @return list<string>
     */
    public function columnNames(): array
    {
        $names = [];
        foreach ($this->currencies as $currency) {
            $names[] = self::AMOUNT . $currency;
            $names[] = self::CONVERSIONS . $currency;
        }

        return $names;
    }

    /**
     * The other currencies' sums for a SELECT list, each led by a comma and
     * named with $prefix before its column name. $sum names the sum of one
     * of columnNames(): over the report's rows by default.
     *
     * @param ?callable(string): string $sum
     */
    public function columns(?callable $sum = null, string $prefix = ''): string
    {
        $sum ??= fn (string $column): string => 'SUM(' . $this->columnSql($column) . ')';
        $sql = '';
        foreach ($this->columnNames() as $name) {
            $sql .= ', ' . $sum($name) . " AS $prefix$name";
        }

        return $sql;
    }

    /**
     * True for a group holding an amount in another currency, whose profit
     * and earnings per click are then no amount in any one currency.
     *
     * @param ?callable(string): string $sum as in columns()
     */
    public function mixedSql(?callable $sum = null): string
    {
        $sum ??= fn (string $column): string => 'SUM(' . $this->columnSql($column) . ')';
        $any = [];
        foreach ($this->currencies as $currency) {
            $any[] = 'COALESCE(' . $sum(self::AMOUNT . $currency) . ', 0) <> 0';
        }

        return '(' . implode(' OR ', $any) . ')';
    }

    /**
     * $sql, a derived table of $columns columns with a GROUP BY, for a join
     * by its key, a click's id in the first. MariaDB may fill such a table
     * again for every row it is joined to (split_materialized), which on
     * 200,000 clicks took minutes; a second SELECT, here an empty one, has it
     * built whole and once. Its first column has the id's type: beside a
     * plain NULL MariaDB makes it a decimal.
     */
    public static function builtOnce(string $sql, int $columns): string
    {
        return $sql . ' UNION ALL SELECT CAST(NULL AS UNSIGNED)' . str_repeat(', NULL', $columns - 1) . ' FROM DUAL WHERE 1 = 0';
    }

    /**
     * The report rows (`de`) of the clicks in $table, a derived table with
     * their `click_id`, joined to it as $alias. For a FROM whose WHERE names
     * de.user_id. See totals() for the order.
     */
    public static function rowsOf(string $table, string $alias, ?ShowRows $shown = null): string
    {
        return "202_dataengine w STRAIGHT_JOIN ($table) $alias ON $alias.click_id = w.click_id"
            . ' STRAIGHT_JOIN ' . ($shown ?? ShowRows::plain())->table() . ' de'
            . ' ON de.click_id = w.click_id AND de.click_time = w.click_time AND de.user_id = w.user_id';
    }

    /**
     * What the clicks a report's WHERE selects earned in each other
     * currency, as others() gives a row's. $where reads the report's rows
     * by the alias `de`.
     *
     * 202_dataengine is split by week, so a click looked up there by its id
     * alone is looked up in every week of the window. The window's clicks are
     * walked in the index on (user_id, click_time), which holds their ids,
     * and those in the split are read by id and time.
     *
     * @param list<string> $where
     * @param list<int|string> $binds
     * @return list<array{currency: ?string, conversions: int, amount: string}>
     */
    public function totals(Connection $conn, array $where, array $binds, string $types): array
    {
        if ($where === [] || $this->row !== 'de') {
            throw new \InvalidArgumentException('A report\'s rows are 202_dataengine `de`, selected by its account at least');
        }
        $stmt = $conn->prepareRead(
            'SELECT 1 AS n' . $this->columns() . ' FROM ' . self::rowsOf($this->table, self::ALIAS, $this->shown)
            . ' WHERE de.user_id = ? AND ' . implode(' AND ', $where)
        );
        $conn->bind($stmt, $this->types . 'i' . $types, [...$this->binds, $this->userId, ...$binds]);
        $row = $conn->fetchOne($stmt);
        if ($row === null) {
            throw new \RuntimeException('Summing a report\'s other currencies answered no row');
        }

        return self::others($row);
    }

    /**
     * The other currencies of one report row, from the columns columns()
     * selected, in the order of the codes; [] when it earned in none.
     *
     * @param array<string, mixed> $row
     * @return list<array{currency: ?string, conversions: int, amount: string}>
     */
    public static function others(array $row): array
    {
        $others = [];
        foreach ($row as $column => $value) {
            $column = (string) $column;
            if (!str_starts_with($column, self::AMOUNT)) {
                continue;
            }
            $name = substr($column, strlen(self::AMOUNT));
            $counted = self::CONVERSIONS . $name;
            if (!array_key_exists($counted, $row)) {
                throw new \LogicException("A report row holds $column without $counted");
            }
            $units = Amount::toUnits((string) ($value ?? '0'));
            $conversions = (int) ($row[$counted] ?? 0);
            if ($units === 0 && $conversions === 0) {
                continue;
            }
            $others[] = [
                'currency' => self::code($name),
                'conversions' => $conversions,
                'amount' => Amount::fromUnits($units),
            ];
        }

        return $others;
    }

    /**
     * Whether an `other_currencies` list (others(), or an answer's) holds an
     * amount that is not 0: what leaves a profit or a return unknown. A sale
     * in another currency that was refunded in full is in the list at 0, and
     * an empty list is not the question to ask of it
     * (OtherCurrenciesAreAskedForMoneyTest).
     *
     * @param array<array{amount: float|int|string|null, ...}> $others null under a campaign-data mask
     */
    public static function hasMoney(array $others): bool
    {
        foreach ($others as $other) {
            if (Amount::toUnits($other['amount'] ?? 0) !== 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * $row without the columns columns() selected.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function withoutColumns(array $row): array
    {
        return array_filter($row, static fn (int|string $column): bool => !self::isColumn((string) $column), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Only those columns, of the ones columns() named with $prefix, under
     * their own names.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function ownColumns(array $row, string $prefix): array
    {
        $own = [];
        foreach ($row as $column => $value) {
            $column = (string) $column;
            if (str_starts_with($column, $prefix) && self::isColumn(substr($column, strlen($prefix)))) {
                $own[substr($column, strlen($prefix))] = $value;
            }
        }

        return $own;
    }

    /** Whether $column is one of columns()' names, for a caller building SQL from them. */
    public static function isColumnName(string $column): bool
    {
        return preg_match('/^(?:' . self::AMOUNT . '|' . self::CONVERSIONS . ')(?:[A-Z]{3}|' . self::NONE . ')$/D', $column) === 1;
    }

    /**
     * $sums, a currency's columns as others() reads them, with $row's added.
     *
     * @param array<string, string|int> $sums
     * @param array<string, mixed> $row
     * @return array<string, string|int>
     */
    public static function add(array $sums, array $row): array
    {
        foreach ($row as $column => $value) {
            $column = (string) $column;
            if (str_starts_with($column, self::AMOUNT)) {
                $sums[$column] = Amount::fromUnits(Amount::toUnits((string) ($sums[$column] ?? '0')) + Amount::toUnits((string) ($value ?? '0')));
            } elseif (str_starts_with($column, self::CONVERSIONS)) {
                $sums[$column] = (int) ($sums[$column] ?? 0) + (int) ($value ?? 0);
            }
        }

        return $sums;
    }

    private static function isColumn(string $column): bool
    {
        return str_starts_with($column, self::AMOUNT) || str_starts_with($column, self::CONVERSIONS);
    }

    /**
     * The clicks with a ledger row in one of $currencies whose visit is in
     * the window: by the click's time on the ledger row
     * (user_currency_click_time), and by its latest visit where it was
     * clicked again after the row was written, since a report holds a click
     * at its latest visit. Where $shown moves outcomes, each is a click the
     * rows count on, in the window by its own visit: a sale on a repeat visit
     * is under the real click, and every real click with outcomes moved to it
     * is here, whatever their currency.
     *
     * @param list<string> $currencies
     * @return array{0: string, 1: list<int|string>, 2: string}
     */
    private static function keys(ShowRows $shown, int $userId, array $currencies, ?int $from, ?int $to): array
    {
        [$sql, $binds, $types] = $currencies === [] ? ['', [], ''] : self::ownKeys($shown, $userId, $currencies, $from, $to);
        if (!$shown->movesOutcomes()) {
            return [$from === null ? self::builtOnce($sql . ' GROUP BY o.click_id, o.user_id', 2) : $sql, $binds, $types];
        }
        $moved = 'SELECT rt.click_id, rt.user_id FROM 202_repeat_visit_outcomes rt'
            . ' LEFT JOIN 202_click_latest_visits rlv ON rlv.click_id = rt.click_id'
            . ' WHERE rt.user_id = ? AND rt.is_repeat = 0';
        $binds[] = $userId;
        $types .= 'i';
        if ($to !== null) {
            $moved .= ' AND rt.click_time <= ?';
            $binds[] = $to;
            $types .= 'i';
        }
        if ($from !== null) {
            $moved .= ' AND (rt.click_time >= ? OR rlv.click_time >= ?)';
            array_push($binds, $from, $from);
            $types .= 'ii';
        }

        return [$sql === '' ? self::builtOnce($moved, 2) : "$sql UNION $moved", $binds, $types];
    }

    /**
     * keys() of the clicks whose rows count on themselves.
     *
     * @param non-empty-list<string> $currencies
     * @return array{0: string, 1: list<int|string>, 2: string}
     */
    private static function ownKeys(ShowRows $shown, int $userId, array $currencies, ?int $from, ?int $to): array
    {
        $in = 'o.user_id = ? AND o.currency IN (' . implode(', ', array_fill(0, count($currencies), '?')) . ')';
        $join = '';
        if (!$shown->isPlain()) {
            $join = ' ' . $shown->outcomeJoin('o.click_id', 'o.user_id');
            $in .= ' AND ' . $shown->outcomeClick('o.click_id') . ' = o.click_id';
        }
        $sql = "SELECT o.click_id, o.user_id FROM 202_conversion_logs o$join WHERE $in";
        $binds = [$userId, ...$currencies];
        $types = 'i' . str_repeat('s', count($currencies));
        if ($to !== null) {
            $sql .= ' AND o.click_time <= ?';
            $binds[] = $to;
            $types .= 'i';
        }
        if ($from === null) {
            return [$sql, $binds, $types];
        }
        $sql .= ' AND o.click_time >= ?';
        $binds[] = $from;
        $types .= 'i';

        $sql .= ' UNION SELECT o.click_id, o.user_id FROM 202_conversion_logs o'
            . " INNER JOIN 202_click_latest_visits lv ON lv.click_id = o.click_id$join"
            . " WHERE $in AND o.click_time < ? AND lv.click_time >= ?";
        array_push($binds, $userId, ...$currencies, ...[$from, $from]);
        $types .= 'i' . str_repeat('s', count($currencies)) . 'ii';
        if ($to !== null) {
            $sql .= ' AND lv.click_time <= ?';
            $binds[] = $to;
            $types .= 'i';
        }

        return [$sql, $binds, $types];
    }

    private static function name(mixed $stored): string
    {
        $code = RowCurrency::read($stored);

        return $code === RowCurrency::UNKNOWN ? self::NONE : $code;
    }
}
