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
 * A report of real or filtered clicks has a repeat visit's outcomes on the
 * click ShowRows counts them on, so each amount is split there, in the
 * currency its own ledger row recorded. On a real click they stand beside a
 * value of its own from before the ledger, which has no counted row: that is
 * what is left of the report's income (restSql()).
 *
 * forReport() answers null when the window holds no such money: the report
 * then runs the statement it always did (ReportCurrenciesIntegrationTest,
 * PageCurrenciesIntegrationTest, CarriedCurrenciesIntegrationTest).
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
     * @param string $join a LEFT JOIN onto the report's rows
     * @param list<int|string> $binds the join's, which come before the report's own
     * @param list<string> $currencies the other currencies, NONE last when some amounts have none recorded
     * @param array<string, list<string>> $stored the values the ledger holds for each of them
     * @param ?CarriedValues $carried the clicks whose values from before the ledger are in some of them
     * @param string $income one report row's income in every currency
     * @param string $leads one report row's leads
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
        private readonly ?CarriedValues $carried,
        private readonly string $income,
        private readonly string $leads,
        private readonly ShowRows $shown,
    ) {
    }

    /**
     * The split of [$from, $to] (inclusive, null for no bound) of $userId's
     * clicks, or null when every amount in it is in $accountCurrency. $row is
     * the alias the report gives 202_dataengine; a report that reads another
     * table by it names that table's income and leads.
     *
     * $shown is what the report reads its rows from (ShowRows::plain() when
     * its `show` narrows nothing), and $income and $leads are those rows'.
     */
    public static function forReport(
        Connection $conn,
        int $userId,
        string $accountCurrency,
        ?int $from,
        ?int $to,
        ShowRows $shown,
        string $row = 'de',
        ?string $income = null,
        ?string $leads = null
    ): ?self {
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
        if ($stored !== []) {
            // Which of them the window's clicks hold counted money or sales in.
            // Superseded and rejected rows alone leave the report as it was.
            [$keys, $keyBinds, $keyTypes] = self::shownKeys($userId, array_merge(...array_values($stored)), $from, $to, $shown);
            $stmt = $conn->prepareRead(
                'SELECT DISTINCT cl.currency FROM ' . self::ledgerOf($keys, $userId, $shown) . ' WHERE ' . $counted
            );
            $conn->bind($stmt, $keyTypes . 'i', [...$keyBinds, $userId]);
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
        $combined = $shown->combinesClicks();
        if ($inCounted !== [] || ($combined && $carried !== null)) {
            $all = array_merge(...array_values($inCounted));
            $ownSum = $all === [] ? 'SUM(cl.click_payout)'
                : 'SUM(IF(cl.currency IN (' . implode(', ', array_fill(0, count($all), '?')) . '), 0, cl.click_payout))';
            // Beside a value from before the ledger, outcomes moved there in any currency.
            [$keys, $keyBinds, $keyTypes] = self::shownKeys($userId, $all, $from, $to, $shown, $carried !== null);
            $click = $shown->isPlain() ? 'cl.click_id' : 'k.click_id';
            $parts[] = "SELECT $click, $ownSum AS own_amount, " . implode(', ', $columns) . ($carried === null ? '' : ', NULL AS carried')
                . ($combined ? ', SUM(cl.click_payout) AS counted_amount, SUM(cl.click_id = k.click_id) > 0 AS recorded' : '')
                . ' FROM ' . self::ledgerOf($keys, $userId, $shown) . " WHERE $counted GROUP BY $click";
            $binds = [...$all, ...$binds, ...$keyBinds, $userId];
            $types = str_repeat('s', 3 * count($all)) . $keyTypes . 'i';
        }
        if ($carried !== null) {
            // A click here holds no counted row of its own.
            $none = [];
            foreach (array_keys($stored) as $name) {
                array_push($none, '0 AS ' . self::AMOUNT . $name, '0 AS ' . self::CONVERSIONS . $name);
            }
            $parts[] = 'SELECT cv.click_id, 0 AS own_amount, ' . implode(', ', $none) . ', cv.carried'
                . ($combined ? ', NULL AS counted_amount, 0 AS recorded' : '') . " FROM ({$carried->sql}) cv";
            array_push($binds, ...$carried->binds);
            $types .= $carried->types;
        }
        if ($combined && count($parts) > 1) {
            // One row a click, or the join would repeat the report's.
            $sums = [];
            foreach (array_keys($stored) as $name) {
                foreach ([self::AMOUNT, self::CONVERSIONS] as $prefix) {
                    $sums[] = "SUM(p.$prefix$name) AS $prefix$name";
                }
            }
            $parts = ['SELECT p.click_id, SUM(p.own_amount) AS own_amount, ' . implode(', ', $sums) . ', MAX(p.carried) AS carried,'
                . ' SUM(p.counted_amount) AS counted_amount, MAX(p.recorded) AS recorded'
                . ' FROM (' . implode(' UNION ALL ', $parts) . ') p GROUP BY p.click_id'];
        }
        $width = 2 + 2 * count($stored) + (int) ($carried !== null) + ($combined ? 2 : 0);
        $table = count($parts) > 1 ? implode(' UNION ALL ', $parts) : self::builtOnce($parts[0], $width);

        $names = array_map('strval', array_keys($stored));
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
            $carried,
            $income ?? "$row.income",
            $leads ?? "$row.leads",
            $shown
        );
    }

    /** One report row's income in the account's currency, for SUM(). */
    public function incomeSql(): string
    {
        $own = self::ALIAS . '.own_amount';
        if ($this->shown->combinesClicks()) {
            $own .= ' + ' . ($this->carried === null ? $this->restSql() : 'IF(' . self::ALIAS . '.carried IS NULL, ' . $this->restSql() . ', 0)');
        }

        return 'IF(' . self::ALIAS . '.click_id IS NULL, ' . $this->income . ', ' . $own . ')';
    }

    /**
     * On a click whose outcomes are combined with other clicks', the part of
     * its income no counted row holds: its value from before the ledger, when
     * the outcomes moved to it left that counted. 0 on a click with a counted
     * row of its own, whose value the ledger holds whole.
     */
    private function restSql(): string
    {
        return 'IF(' . self::ALIAS . '.recorded = 1, 0, ' . $this->income . ' - COALESCE(' . self::ALIAS . '.counted_amount, 0))';
    }

    /** One report row's value for $column, one of columnNames(), for SUM(). */
    public function columnSql(string $column): string
    {
        $joined = self::ALIAS . '.' . $column;
        foreach ([self::AMOUNT => $this->income, self::CONVERSIONS => $this->leads] as $prefix => $whole) {
            if (str_starts_with($column, $prefix) && in_array(substr($column, strlen($prefix)), $this->carried->currencies ?? [], true)) {
                if ($this->shown->combinesClicks()) {
                    $rest = $this->restSql();
                    $whole = "$joined + " . ($prefix === self::AMOUNT ? $rest
                        : 'IF(' . self::ALIAS . ".counted_amount IS NULL, $whole, $rest <> 0)");
                }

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
     * A click from before the ledger has no part ($alias.click_id is NULL) and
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
                $sums[$column] = 'SUM(' . (in_array($currency, $this->carried->currencies ?? [], true) ? "IF($alias.click_id IS NULL, {$own($column)}, $part)" : $part) . ')';
            }
        }

        return $sums;
    }

    /**
     * For partsTable(), whose part for a value from before the ledger is no
     * ledger row: the currency of each such value that is not in the
     * account's, by click_id, as inSql() reads it. Null when there is none.
     *
     * @return ?array{0: string, 1: string, 2: list<int|string>} SQL, its bind types and its binds
     */
    public function carriedTable(): ?array
    {
        if ($this->carried === null) {
            return null;
        }
        $case = '';
        $values = [];
        foreach ($this->carried->currencies as $name) {
            $case .= " WHEN '$name' THEN ?";
            $values[] = $this->stored[$name][0];
        }

        return [
            "SELECT cv.click_id, CASE cv.carried$case END AS currency FROM ({$this->carried->sql}) cv",
            str_repeat('s', count($values)) . $this->carried->types,
            [...$values, ...$this->carried->binds],
        ];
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
    public static function rowsOf(string $table, string $alias, ShowRows $shown): string
    {
        return "202_dataengine w STRAIGHT_JOIN ($table) $alias ON $alias.click_id = w.click_id"
            . ' STRAIGHT_JOIN ' . $shown->table() . ' de ON de.click_id = w.click_id AND de.click_time = w.click_time AND de.user_id = w.user_id';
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
     * The clicks of [$from, $to] on which rows in $currencies may count, by
     * ledgerOf()'s reading of them; more is no harm. In a report that counts
     * outcomes on another click than their own, the clicks they were moved
     * to as well, by those clicks' own visits; for any currency when $anyMoved.
     *
     * @param list<string> $currencies
     * @return array{0: string, 1: list<int|string>, 2: string}
     */
    private static function shownKeys(int $userId, array $currencies, ?int $from, ?int $to, ShowRows $shown, bool $anyMoved = false): array
    {
        [$sql, $binds, $types] = $currencies === [] ? ['', [], ''] : self::keys($userId, $currencies, $from, $to);
        $held = $anyMoved ? [] : $currencies;
        $moved = $shown->movedKeys('o', $held === [] ? '1 = 1' : 'o.currency IN (' . implode(', ', array_fill(0, count($held), '?')) . ')', $from !== null, $to !== null);
        if ($moved === '') {
            return [$sql, $binds, $types];
        }

        $bounds = array_values(array_filter([$from, $to], is_int(...)));
        if ($from !== null) {
            $bounds = [...$bounds, ...$bounds];
        }

        return [
            ($sql === '' ? '' : $sql . ' UNION ') . $moved,
            [...$binds, $userId, ...$held, ...$bounds],
            $types . 'i' . str_repeat('s', count($held)) . str_repeat('i', count($bounds)),
        ];
    }

    /**
     * The clicks of $keys (k) with the ledger rows (cl) that count on each in
     * the report's rows, up to a WHERE. One bind after $keys', the account.
     */
    private static function ledgerOf(string $keys, int $userId, ShowRows $shown): string
    {
        if ($shown->isPlain()) {
            return "($keys) k INNER JOIN 202_conversion_logs cl ON cl.click_id = k.click_id AND cl.user_id = ?";
        }

        return "(SELECT kk.click_id, $userId AS user_id FROM (SELECT kk.click_id, " . $shown->outcomeClick('kk.click_id') . ' AS counted_on'
            . " FROM ($keys) kk " . $shown->outcomeJoin('kk.click_id', (string) $userId) . ') kk WHERE kk.counted_on = kk.click_id) k '
            . $shown->logs('INNER', 'cl', 'k') . ' AND cl.user_id = ?';
    }

    /**
     * The clicks with a ledger row in one of $currencies whose visit is in
     * the window: by the click's time on the ledger row
     * (user_currency_click_time), and by its latest visit where it was
     * clicked again after the row was written, since a report holds a click
     * at its latest visit.
     *
     * @param list<string> $currencies
     * @return array{0: string, 1: list<int|string>, 2: string}
     */
    private static function keys(int $userId, array $currencies, ?int $from, ?int $to): array
    {
        $in = 'o.user_id = ? AND o.currency IN (' . implode(', ', array_fill(0, count($currencies), '?')) . ')';
        $sql = "SELECT o.click_id FROM 202_conversion_logs o WHERE $in";
        $binds = [$userId, ...$currencies];
        $types = 'i' . str_repeat('s', count($currencies));
        if ($to !== null) {
            $sql .= ' AND o.click_time <= ?';
            $binds[] = $to;
            $types .= 'i';
        }
        if ($from === null) {
            return [self::builtOnce($sql . ' GROUP BY o.click_id', 1), $binds, $types];
        }
        $sql .= ' AND o.click_time >= ?';
        $binds[] = $from;
        $types .= 'i';

        $sql .= ' UNION SELECT o.click_id FROM 202_conversion_logs o'
            . ' INNER JOIN 202_click_latest_visits lv ON lv.click_id = o.click_id'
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
