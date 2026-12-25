<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Api\V3\Controllers\UsersController;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;

/**
 * Keeps an account's customer revenue in its own currency apart from what
 * its events and subscriptions recorded in others.
 *
 * 202_customers sums every event and active subscription of a customer
 * whatever its currency. Where the account has another, customers() stands in
 * for that table with the other currencies taken off its three sums, and
 * by*() reads what was taken off. An account with one currency runs one
 * lookup for each of the two tables (their user_currency keys) and the
 * statements it always ran.
 *
 * What of() answers holds until the next sale is recorded. Every caller
 * reads it, and all it reads with it, inside Connection::atOneMoment()
 * (LtvReadsAtOneMomentTest).
 */
final class LtvCurrencies
{
    /** What an entry of other_currencies holds, by the column of 202_customers it is taken from. */
    private const array SUMS = ['total_revenue', 'refunded_amount', 'mrr'];

    private const string REFUNDED = "SUM(CASE WHEN event_type IN ('refund', 'chargeback') THEN -amount ELSE 0 END)";

    /** The columns customers() answers beside the sums: what the LTV reads name. */
    private const string COLUMNS = 'cx.customer_id, cx.user_id, cx.merged_into_customer_id, cx.primary_ref, cx.first_name, cx.last_name,
            cx.email, cx.company, cx.company_id, cx.city, cx.region, cx.country, cx.status, cx.first_seen_time,
            cx.last_activity_time, cx.first_click_id, cx.order_count, cx.active_subscription_count, cx.updated_at';

    /** $ownCodes as SQL literals: UsersController's codes, so nothing in them needs escaping. */
    private readonly string $own;

    private function __construct(
        private readonly Connection $conn,
        private readonly int $userId,
        /** The account's currency, which every sum is in. */
        public readonly string $currency,
        /** @var list<string> what a row in the account's currency records */
        private readonly array $ownCodes,
        private readonly bool $mixed,
    ) {
        $this->own = "'" . implode("', '", $ownCodes) . "'";
    }

    public static function of(Connection $conn, int $userId): self
    {
        $known = RowCurrency::ofAccount($conn, $userId);
        $currency = UsersController::normalizeCurrency($known);
        // An account with no preferences row has its rows stored with none.
        $own = $known === RowCurrency::UNKNOWN ? [$currency, ''] : [$currency];
        $mixed = false;
        foreach ([
            'SELECT currency FROM 202_revenue_events WHERE user_id = ? GROUP BY user_id, currency',
            'SELECT currency FROM 202_subscriptions WHERE user_id = ? GROUP BY user_id, currency',
        ] as $sql) {
            $stmt = $conn->prepareRead($sql);
            $conn->bind($stmt, 'i', [$userId]);
            foreach ($conn->fetchAll($stmt) as $row) {
                $mixed = $mixed || !in_array(RowCurrency::read($row['currency']), $own, true);
            }
        }

        return new self($conn, $userId, $currency, $own, $mixed);
    }

    /** Whether any of the account's events or subscriptions is in another currency. */
    public function mixed(): bool
    {
        return $this->mixed;
    }

    /** $amount where the row $alias is in the account's currency, else NULL; $amount itself with one currency. */
    public function own(string $amount, string $alias): string
    {
        return $this->mixed ? "CASE WHEN $alias.currency IN ({$this->own}) THEN $amount END" : $amount;
    }

    /** The rows of $alias, a table with a currency column, that are in another currency. No binds. */
    public function foreign(string $alias): string
    {
        return "$alias.currency NOT IN ({$this->own})";
    }

    /** 202_customers under $alias, for a FROM or a JOIN, its sums in the account's currency. No binds. */
    public function customers(string $alias): string
    {
        if (!$this->mixed) {
            return "202_customers $alias";
        }
        $other = $this->otherAmounts();

        return '(SELECT ' . self::COLUMNS . ',
            cx.total_revenue - COALESCE(ox.total_revenue, 0) AS total_revenue,
            cx.refunded_amount - COALESCE(ox.refunded_amount, 0) AS refunded_amount,
            cx.mrr - COALESCE(ox.mrr, 0) AS mrr
        FROM 202_customers cx
        LEFT JOIN (SELECT customer_id, SUM(total_revenue) AS total_revenue, SUM(refunded_amount) AS refunded_amount, SUM(mrr) AS mrr
                   FROM (' . $other . ") per_currency GROUP BY customer_id) ox ON ox.customer_id = cx.customer_id
        WHERE cx.user_id = {$this->userId}) $alias";
    }

    /** Each customer's sums in each other currency. $more narrows both parts. */
    private function otherAmounts(string $more = ''): string
    {
        $of = "user_id = {$this->userId} AND currency NOT IN ({$this->own})$more";

        return 'SELECT customer_id, currency, SUM(amount) AS total_revenue, ' . self::REFUNDED . ' AS refunded_amount, 0 AS mrr'
            . " FROM 202_revenue_events WHERE $of GROUP BY customer_id, currency"
            . ' UNION ALL SELECT customer_id, currency, 0, 0, SUM(mrr)'
            . " FROM 202_subscriptions WHERE $of AND status = 'active' GROUP BY customer_id, currency";
    }

    /**
     * What the customers `c` that $from and $where select earned in other
     * currencies, by the value of $key.
     *
     * @param string $from from `202_customers c` on, as the report joins it
     * @param list<mixed> $binds
     * @return array<string, list<array{currency: ?string, total_revenue: float, refunded_amount: float, mrr: float}>>
     */
    public function byKey(string $key, string $from, string $where, string $types, array $binds): array
    {
        if (!$this->mixed) {
            return [];
        }

        return $this->others(
            "SELECT $key AS k, ox.currency, SUM(ox.total_revenue) AS total_revenue,
                    SUM(ox.refunded_amount) AS refunded_amount, SUM(ox.mrr) AS mrr
             FROM $from INNER JOIN (" . $this->otherAmounts() . ") ox ON ox.customer_id = c.customer_id
             $where GROUP BY k, ox.currency",
            $types,
            $binds
        );
    }

    /**
     * The same for the customers named.
     *
     * @param list<int> $ids
     * @return array<string, list<array{currency: ?string, total_revenue: float, refunded_amount: float, mrr: float}>>
     */
    public function byCustomer(array $ids): array
    {
        if (!$this->mixed || $ids === []) {
            return [];
        }
        $in = ' AND customer_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';

        return $this->others(
            'SELECT customer_id AS k, currency, SUM(total_revenue) AS total_revenue, SUM(refunded_amount) AS refunded_amount, SUM(mrr) AS mrr'
            . ' FROM (' . $this->otherAmounts($in) . ') ox GROUP BY customer_id, currency',
            str_repeat('i', 2 * count($ids)),
            [...$ids, ...$ids]
        );
    }

    /**
     * Rows of k, currency and any of SUMS as other_currencies lists them, by
     * k; a row in the account's own is in none. An entry that comes to nothing (a sale refunded in full, with no
     * other sum) is still listed for its refund.
     *
     * $more is a second such statement, whose sums go into the same entries.
     *
     * @param list<mixed> $binds
     * @param array{0: string, 1: string, 2: list<mixed>}|null $more
     * @return array<string, list<array<string, mixed>>>
     */
    public function others(string $sql, string $types, array $binds, ?array $more = null): array
    {
        $rows = $this->rows($sql, $types, $binds);
        if ($more !== null) {
            $rows = [...$rows, ...$this->rows(...$more)];
        }

        return $this->listed($rows);
    }

    /**
     * others() of rows a caller read with its own.
     *
     * @param iterable<array<string, mixed>> $rows k, currency and any of SUMS
     * @return array<string, list<array<string, mixed>>>
     */
    public function listed(iterable $rows): array
    {
        $units = [];
        foreach ($rows as $row) {
            // Two stored spellings of one currency are one currency.
            $code = RowCurrency::read($row['currency']);
            if (in_array($code, $this->ownCodes, true)) {
                continue;
            }
            foreach (array_intersect(self::SUMS, array_keys($row)) as $sum) {
                $units[(string) $row['k']][$code][$sum] = ($units[(string) $row['k']][$code][$sum] ?? 0) + self::units($row[$sum]);
            }
        }
        $out = [];
        foreach ($units as $k => $codes) {
            uksort($codes, static fn (string $a, string $b): int => [$a === '', $a] <=> [$b === '', $b]);
            foreach ($codes as $code => $sums) {
                if (array_filter($sums) !== []) {
                    $out[(string) $k][] = ['currency' => RowCurrency::forAnswer($code)]
                        + array_map(static fn (int $sum): float => (float) Amount::fromUnits($sum), $sums);
                }
            }
        }

        return $out;
    }

    /**
     * @param list<mixed> $binds
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, string $types, array $binds): array
    {
        $stmt = $this->conn->prepareRead($sql);
        $this->conn->bind($stmt, $types, $binds);

        return $this->conn->fetchAll($stmt);
    }

    /** A sum's five decimals as units. An evenly split MRR has more, and is rounded to them. */
    private static function units(mixed $sum): int
    {
        return (int) round((float) $sum * 100000);
    }

    /**
     * $row stating its currency, and what it earned in others when it did.
     *
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $others
     * @param list<string> $perRevenue figures worked out from all of its revenue: null while part is in another currency
     * @return array<string, mixed>
     */
    public function stated(array $row, array $others, array $perRevenue = []): array
    {
        $row['currency'] = $this->currency;
        if ($others === []) {
            return $row;
        }
        if (self::hold($others, 'total_revenue')) {
            foreach ($perRevenue as $figure) {
                $row[$figure] = null;
            }
        }
        $row['other_currencies'] = $others;

        return $row;
    }

    /**
     * Whether an entry holds an amount of $sum.
     *
     * @param list<array<string, mixed>> $others
     */
    public static function hold(array $others, string $sum): bool
    {
        foreach ($others as $other) {
            if ((float) ($other[$sum] ?? 0) !== 0.0) {
                return true;
            }
        }

        return false;
    }

    /**
     * One customer's 202_customers row, as customers() answers it, with what
     * they earned in other currencies: one statement reads the stored sums
     * and what is taken from them.
     *
     * @param string $columns of 202_customers, unqualified, customer_id and SUMS among them
     * @return array<string, mixed>|null null for no such customer of the account
     */
    public function customer(string $columns, int $customerId): ?array
    {
        $row = "SELECT $columns FROM 202_customers WHERE customer_id = ? AND user_id = ?";
        if (!$this->mixed) {
            $row = $this->rows("$row LIMIT 1", 'ii', [$customerId, $this->userId])[0] ?? null;

            return $row === null ? null : $this->stated(LtvNumbers::decimals($row, self::SUMS), []);
        }
        $rows = $this->rows(
            "SELECT c.*, ox.currency AS other_currency, ox.total_revenue AS other_total_revenue,
                    ox.refunded_amount AS other_refunded_amount, ox.mrr AS other_mrr
             FROM ($row) c
             LEFT JOIN (" . $this->otherAmounts(' AND customer_id = ?') . ') ox ON ox.customer_id = c.customer_id',
            'iiii',
            [$customerId, $this->userId, $customerId, $customerId]
        );
        if ($rows === []) {
            return null;
        }
        $others = [];
        foreach ($rows as $row) {
            if ($row['other_currency'] !== null) {
                $others[] = ['k' => '', 'currency' => $row['other_currency'], 'total_revenue' => $row['other_total_revenue'],
                    'refunded_amount' => $row['other_refunded_amount'], 'mrr' => $row['other_mrr']];
            }
        }
        $customer = array_diff_key($rows[0], array_flip(['other_currency', 'other_total_revenue', 'other_refunded_amount', 'other_mrr']));

        return $this->split(LtvNumbers::decimals($customer, self::SUMS), $this->listed($others)[''] ?? []);
    }

    /**
     * A 202_customers row read whole, as customers() would have answered it.
     * $others were read by the statement that read $row.
     *
     * @param array<string, mixed> $row with SUMS as numbers
     * @param list<array<string, mixed>> $others
     * @return array<string, mixed>
     */
    private function split(array $row, array $others): array
    {
        foreach ($others === [] ? [] : self::SUMS as $sum) {
            $units = self::units($row[$sum]) - array_sum(array_map(static fn (array $o): int => self::units($o[$sum]), $others));
            $row[$sum] = (float) Amount::fromUnits($units);
        }

        return $this->stated($row, $others);
    }
}
