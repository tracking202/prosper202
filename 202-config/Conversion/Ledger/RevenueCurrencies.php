<?php

declare(strict_types=1);

namespace Prosper202\Conversion\Ledger;

use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\DataEngine\ShowRows;

/**
 * The revenue of a period that is not in the account's currency, by the
 * currency its ledger rows recorded.
 *
 * A click's value adds its rows' numbers and carries no currency of its
 * own. Nearly always every row is in the account's currency and the value is
 * an amount in it. When it is not — the account's currency was changed, or
 * an amount was recorded as sent in another — a report splits it
 * (DataEngine\ClickCurrencies), and what the period holds in others is said
 * from here.
 *
 * A click's value from before the ledger, which no counted row says, is
 * under the currency CarriedValues reads for it, at the click's time.
 *
 * others() is the account's for the period, whatever else the report
 * filters by.
 * othersOfReportRows() reads the ledger rows of the report's own rows, for
 * a reader whose figures must not speak for clicks its filters left out.
 */
final class RevenueCurrencies
{
    /** The period is the clicks' (the reports'). */
    public const BY_CLICK_TIME = 'click_time';

    /** The period is the conversions'. */
    public const BY_CONVERSION_TIME = 'conv_time';

    private function __construct()
    {
    }

    /**
     * What counts of the account's rows in the period, for each currency
     * that is not $accountCurrency (null: none was recorded), in the order
     * of the codes. Empty when every counted amount is in the account's.
     *
     * @return list<array{currency: ?string, conversions: int, amount: string}>
     */
    public static function others(
        Connection $conn,
        int $userId,
        string $accountCurrency,
        ?int $from,
        ?int $to,
        string $basis = self::BY_CLICK_TIME
    ): array {
        if ($basis !== self::BY_CLICK_TIME && $basis !== self::BY_CONVERSION_TIME) {
            throw new \InvalidArgumentException('"' . $basis . '" is not a time the ledger keeps');
        }
        // The account's currencies first (user_currency_click_time, read by
        // its first two columns), then each other one by its range of the
        // period: `currency <> ?` could not bound the time, and read every
        // row in another currency on every report.
        [$currencies, $carried] = self::otherThan($conn, $userId, $accountCurrency, $from, $to);
        $rows = [];
        if ($carried !== null) {
            $in = ['de.user_id = ?'];
            $values = [$userId];
            foreach (['>=' => $from, '<=' => $to] as $sign => $time) {
                if ($time !== null) {
                    $in[] = "de.click_time $sign ?";
                    $values[] = $time;
                }
            }
            $rows = self::carriedRows($conn, $userId, $carried, $in, $values, str_repeat('i', count($values)));
        }
        if ($currencies === []) {
            return self::fromRows($rows);
        }
        $counted = LedgerReportSql::countedPredicate('cl');
        $sql = 'SELECT cl.currency, SUM(cl.reverses_conv_id IS NULL AND ' . $counted . ') AS conversions,'
            . ' SUM(IF(' . $counted . ', cl.click_payout, 0)) AS amount'
            . ' FROM 202_conversion_logs cl WHERE cl.user_id = ? AND cl.currency IN ('
            . implode(', ', array_fill(0, count($currencies), '?')) . ')';
        $types = 'i' . str_repeat('s', count($currencies));
        $values = [$userId, ...$currencies];
        if ($from !== null) {
            $sql .= ' AND cl.' . $basis . ' >= ?';
            $types .= 'i';
            $values[] = $from;
        }
        if ($to !== null) {
            $sql .= ' AND cl.' . $basis . ' <= ?';
            $types .= 'i';
            $values[] = $to;
        }
        $stmt = $conn->prepareRead($sql . ' GROUP BY cl.currency');
        $conn->bind($stmt, $types, $values);

        return self::fromRows([...$conn->fetchAll($stmt), ...$rows]);
    }

    /**
     * others() for the clicks a report's own terms select: $where is the
     * report's WHERE over its rows (202_dataengine as `de`, the account and
     * the window among the terms), so a report filtered to some campaigns,
     * sources or anything else it filters by is told of their revenue
     * alone, never of the rest of the account's; $shown is what the report
     * reads its rows from. The period is the report rows' click time, as the
     * report's totals count it.
     *
     * @param list<string> $where
     * @param list<int|string> $binds
     * @return list<array{currency: ?string, conversions: int, amount: string}>
     */
    public static function othersOfReportRows(
        Connection $conn,
        int $userId,
        string $accountCurrency,
        array $where,
        array $binds,
        string $types,
        ?ShowRows $shown = null
    ): array {
        if ($where === []) {
            throw new \InvalidArgumentException('A report\'s rows are selected by its account at least');
        }
        if ($shown?->isPlain() === false) {
            // A repeat visit's outcomes count on another click, beside its value from before the ledger.
            return ClickCurrencies::forReport($conn, $userId, $accountCurrency, null, null, shown: $shown)
                ?->totals($conn, $where, $binds, $types) ?? [];
        }
        [$currencies, $carried] = self::otherThan($conn, $userId, $accountCurrency, null, null);
        $rows = $carried === null ? [] : self::carriedRows($conn, $userId, $carried, $where, $binds, $types);
        if ($currencies === []) {
            return self::fromRows($rows);
        }
        $counted = LedgerReportSql::countedPredicate('cl');
        $sql = 'SELECT cl.currency, SUM(cl.reverses_conv_id IS NULL AND ' . $counted . ') AS conversions,'
            . ' SUM(IF(' . $counted . ', cl.click_payout, 0)) AS amount'
            . ' FROM 202_dataengine de'
            . ' INNER JOIN 202_conversion_logs cl ON cl.click_id = de.click_id AND cl.user_id = de.user_id'
            . ' AND cl.currency IN (' . implode(', ', array_fill(0, count($currencies), '?')) . ')'
            . ' WHERE ' . implode(' AND ', $where)
            . ' GROUP BY cl.currency';
        $stmt = $conn->prepareRead($sql);
        $conn->bind($stmt, str_repeat('s', count($currencies)) . $types, [...$currencies, ...$binds]);

        return self::fromRows([...$conn->fetchAll($stmt), ...$rows]);
    }

    /**
     * The currencies the account's rows recorded other than its own ('' for
     * none recorded), and its values from before the ledger in others.
     *
     * @return array{0: list<string>, 1: ?CarriedValues}
     */
    private static function otherThan(Connection $conn, int $userId, string $accountCurrency, ?int $from, ?int $to): array
    {
        $recorded = RowCurrency::recorded($conn, $userId);

        return [
            array_values(array_filter($recorded, static fn (string $currency): bool => $currency !== $accountCurrency)),
            CarriedValues::among($conn, $userId, $recorded, [$accountCurrency], $from, $to),
        ];
    }

    /**
     * What $carried's clicks among the report rows $where selects come to.
     *
     * @param list<string> $where
     * @param list<int|string> $binds
     * @return list<array<string, mixed>> currency, conversions, amount
     */
    private static function carriedRows(Connection $conn, int $userId, CarriedValues $carried, array $where, array $binds, string $types): array
    {
        $stmt = $conn->prepareRead(
            'SELECT cv.carried AS currency, SUM(de.leads) AS conversions, SUM(de.income) AS amount'
            . ' FROM ' . ClickCurrencies::rowsOf($carried->sql, 'cv')
            . ' WHERE de.user_id = ? AND de.leads > 0 AND ' . implode(' AND ', $where) . ' GROUP BY cv.carried'
        );
        $conn->bind($stmt, $carried->types . 'i' . $types, [...$carried->binds, $userId, ...$binds]);

        return $conn->fetchAll($stmt);
    }

    /**
     * In the order of the codes, what has none recorded last.
     *
     * @param list<array<string, mixed>> $rows currency, conversions, amount; a currency can be in several
     * @return list<array{currency: ?string, conversions: int, amount: string}>
     */
    private static function fromRows(array $rows): array
    {
        $sums = [];
        foreach ($rows as $row) {
            $code = RowCurrency::read($row['currency'] ?? null);
            $sums[$code] = [
                ($sums[$code][0] ?? 0) + (int) ($row['conversions'] ?? 0),
                ($sums[$code][1] ?? 0) + Amount::toUnits((string) ($row['amount'] ?? '0')),
            ];
        }
        uksort($sums, static fn (string $a, string $b): int => [$a === '', $a] <=> [$b === '', $b]);
        $others = [];
        foreach ($sums as $code => [$conversions, $units]) {
            if ($conversions === 0 && $units === 0) {
                continue;
            }
            $others[] = [
                'currency' => RowCurrency::forAnswer($code),
                'conversions' => $conversions,
                'amount' => Amount::fromUnits($units),
            ];
        }

        return $others;
    }

    /**
     * The same for an API answer: amounts as numbers.
     *
     * @param list<array{currency: ?string, conversions: int, amount: string}> $others
     * @return list<array{currency: ?string, conversions: int, amount: float}>
     */
    public static function forAnswer(array $others): array
    {
        return array_map(
            static fn (array $o): array => ['currency' => $o['currency'], 'conversions' => $o['conversions'], 'amount' => (float) $o['amount']],
            $others
        );
    }

    /**
     * What a reader is told beside a total, or '' when there is nothing to
     * tell: no amount in another currency, or only sales refunded in full.
     *
     * @param list<array{currency: ?string, conversions: int, amount: string}> $others
     */
    public static function sentence(array $others, string $accountCurrency): string
    {
        if (!ClickCurrencies::hasMoney($others)) {
            return '';
        }

        return 'Not all revenue in this period is in ' . $accountCurrency . '. Your account also recorded '
            . str_replace('; ', ', ', self::list($others)) . '. Nothing converts these amounts to ' . $accountCurrency
            . ', so they are never added to it, and profit is not worked out from income in two currencies.'
            . ' The conversion log shows each conversion in its own currency.';
    }

    /**
     * The same for a place with no room for a sentence beside each figure
     * (a download's cell, a chart's subtitle): "USD 12.50 (1 conversion);
     * 5.00 with no currency recorded (2 conversions)", or '' for none.
     *
     * @param list<array{currency: ?string, conversions: int, amount: string}> $others
     */
    public static function list(array $others): string
    {
        $parts = [];
        foreach ($others as $o) {
            $count = number_format($o['conversions']) . ' conversion' . ($o['conversions'] === 1 ? '' : 's');
            $amount = number_format((float) $o['amount'], 2);
            $parts[] = $o['currency'] !== null
                ? $o['currency'] . ' ' . $amount . ' (' . $count . ')'
                : $amount . ' with no currency recorded (' . $count . ')';
        }

        return implode('; ', $parts);
    }

    /**
     * What a report that is read without its page says of its money, for
     * the account and period it reads: the account's currency, and list()
     * of what the period holds in others ('' when it holds none, and for a
     * user who is not shown money). A download writes them as two columns
     * of every row and a chart as its subtitle.
     *
     * @return array{currency: string, others: string}
     */
    public static function forExport(\mysqli $db, int $userId, int $from, int $to): array
    {
        $conn = new Connection($db);
        $currency = RowCurrency::ofAccount($conn, $userId);
        if (\Prosper202\Report\CampaignDataMask::hidden()) {
            return ['currency' => $currency, 'others' => ''];
        }

        return ['currency' => $currency, 'others' => self::list(self::others($conn, $userId, $currency, $from, $to))];
    }

    /**
     * What a chart says of its money lines in its subtitle, or '' when every
     * amount is in the account's currency (and for a user who is not shown
     * money): short, since on a phone each line of it is taken from the plot.
     */
    public static function chartNote(\mysqli $db, int $userId, int $from, int $to): string
    {
        if (\Prosper202\Report\CampaignDataMask::hidden()) {
            return '';
        }
        $conn = new Connection($db);
        $currency = RowCurrency::ofAccount($conn, $userId);
        $others = self::others($conn, $userId, $currency, $from, $to);
        if (!ClickCurrencies::hasMoney($others)) {
            return '';
        }
        $parts = [];
        foreach ($others as $o) {
            $amount = number_format((float) $o['amount'], 2);
            $parts[] = $o['currency'] !== null ? $o['currency'] . ' ' . $amount : $amount . ' unrecorded';
        }

        return 'Money lines are in ' . $currency . '. Not in them, and unconverted: ' . implode('; ', $parts);
    }

    /**
     * sentence() as the notice a report page shows above its figures, for
     * the account and period the page reads; '' when every amount is in the
     * account's currency, and for a user who is not shown money at all.
     */
    public static function notice(\mysqli $db, int $userId, int $from, int $to): string
    {
        if (\Prosper202\Report\CampaignDataMask::hidden()) {
            return '';
        }
        $conn = new Connection($db);
        $accountCurrency = RowCurrency::ofAccount($conn, $userId);
        $sentence = self::sentence(self::others($conn, $userId, $accountCurrency, $from, $to), $accountCurrency);
        if ($sentence === '') {
            return '';
        }

        return '<div class="alert alert-warning p202-flash" role="alert"><i class="bi bi-exclamation-triangle"></i>'
            . '<div class="p202-flash__body">' . htmlspecialchars($sentence, ENT_QUOTES, 'UTF-8') . '</div></div>';
    }
}
